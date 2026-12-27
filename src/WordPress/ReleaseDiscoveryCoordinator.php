<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Coordinates passive update checks, read-only checks, single-target refreshes,
 * 304 conditional retries, transient-failure offer preservation, and check observations.
 *
 * @internal Lazily instantiated by NativePackageUpdater on discovery/check paths.
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 * @phpstan-import-type RejectedCandidate from NativePackageUpdater
 * @phpstan-import-type CheckFault from NativePackageUpdater
 * @phpstan-import-type CheckReport from NativePackageUpdater
 * @phpstan-import-type NativeStatus from NativePackageUpdater
 * @phpstan-type DiscoverySnapshot array{descriptor:IdentityDescriptor,installed:string}
 */
final class ReleaseDiscoveryCoordinator {

	private const PRESERVED_DISCOVERY_FAILURE_CODES = array(
		'rate_limited',
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'plan_feature_unavailable',
	);

	private int $epoch = 0;

	/**
	 * @param Closure():array{target_type:string,adapter:ReleaseAdapter,headers:array<string,string>,target_binding:TargetBinding,binding_hash:string,header_failure_code:?string,refresh_epoch:int} $state_reader
	 * @param Closure():bool                                                                                                                                                                            $ensure_headers
	 * @param Closure():bool                                                                                                                                                                            $is_live
	 * @param Closure(IdentityDescriptor):bool                                                                                                                                                          $is_admitted
	 * @param Closure(string):void                                                                                                                                                                      $diagnose
	 * @param Closure('started'|'completed',array<string,mixed>):void                                                                                                                                   $observe_check
	 */
	public function __construct(
		private string $installed_identity,
		private string $update_uri,
		private string $policy,
		private ?SelectedRuntimeState $selected_runtime_state,
		private bool $native_discovery_reuse,
		private NativeOfferProjection $projection,
		private Closure $state_reader,
		private Closure $ensure_headers,
		private Closure $is_live,
		private Closure $is_admitted,
		private Closure $diagnose,
		private Closure $observe_check
	) {}

	public function bump_epoch(): void {
		++$this->epoch;
	}

	/**
	 * @param array<string,mixed>     $package_data
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 * @return array{0:mixed,1:DiscoveryResult}
	 */
	public function checked_update( mixed $update, array $package_data, mixed $prior_transient, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): array {
		$installed   = is_string( $package_data['Version'] ?? null ) ? $package_data['Version'] : '';
		$runtime_uri = is_string( $package_data['UpdateURI'] ?? null ) ? $package_data['UpdateURI'] : '';
		$epoch       = ( $this->state_reader )()['refresh_epoch'];
		$outcome     = $this->discover_offer( $installed, $runtime_uri, null, true, true, $prior_transient, $status, $descriptor, $discovery_snapshot );
		$snapshot    = ( $this->state_reader )()['refresh_epoch'] === $epoch ? $prior_transient : null;
		if ( null === $outcome->descriptor && 'not_modified' === $outcome->reason ) {
			$cached = $this->resolve_not_modified( $installed, $runtime_uri, false, $snapshot, $outcome, $status, $descriptor, $discovery_snapshot );
			if ( $cached instanceof IdentityDescriptor ) {
				$token = NativeOfferProjection::encode_token( $cached, ( $this->state_reader )()['binding_hash'], NativeOfferProjection::METADATA_TOKEN_PREFIX );
				if ( null !== $token ) {
					return array( $this->build_offer( $cached, $token, $status ), $outcome );
				}
				$this->projection->evict_stored_etag( ( $this->state_reader )()['target_type'] );
				$outcome = $this->discover_offer( $installed, $runtime_uri, $outcome->check_id, true, false, false, $status, $descriptor, $discovery_snapshot );
			}
		} elseif ( null === $outcome->descriptor && self::is_transient_discovery_failure( $outcome->check_fault ) ) {
			$preserved = ( $this->state_reader )()['refresh_epoch'] === $epoch
				? $this->preserve_on_transient_failure( $installed, $outcome, $snapshot, $status )
				: null;
			if ( null !== $preserved ) {
				return array( $preserved, $outcome );
			}
		}
		if ( null === $outcome->descriptor || null === $outcome->token ) {
			if ( ( $outcome->search_exhausted || ! in_array( $outcome->reason, array( 'not_modified', 'no_candidates', 'no_newer_candidate' ), true ) ) && ! self::is_transient_discovery_failure( $outcome->check_fault ) ) {
				$this->projection->clear_pending_etag( true );
			}
			$fallback = ( 'policy_disabled' === $outcome->reason || 'policy_forced_off' === $outcome->reason || 'candidate_admission_rejected' === $status['candidate_validation_code'] ) ? false : $update;
			return array( $fallback, $outcome );
		}
		return array(
			$this->build_offer( $outcome->descriptor, $outcome->token, $status ),
			$outcome->with( descriptor: $outcome->descriptor, reason: 'update_available', token: $outcome->token ),
		);
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 * @return CheckReport
	 */
	public function read_only_check( bool $is_busy, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): array {
		$status = NativePackageUpdater::EMPTY_STATUS;
		if ( $is_busy ) {
			return $this->check_report( 'runtime_busy', $status );
		}
		$outcome = $this->preflight( 'read_only', null, null, null, $status );
		if ( null === $outcome ) {
			$status['last_check'] = time();
			// Always discover afresh: a native snapshot must not answer, so every check is observed.
			$discovery_snapshot = null;
			$outcome            = $this->discover( $status['installed_version'] ?? '', null, true, false, null, $status, $descriptor, $discovery_snapshot );
			if ( $outcome->descriptor instanceof IdentityDescriptor ) {
				$outcome = $outcome->with(
					descriptor: $outcome->descriptor,
					reason: NativeTargetValidator::manual_eligible( $outcome->descriptor ) ? 'newer_release_observed' : 'candidate_not_eligible',
				);
			}
		}
		return $this->finish_check_report( $outcome, $outcome->reason, null, 'none', false, $status, $descriptor );
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 * @return CheckReport
	 */
	public function refresh_single_target( mixed $prior_transient, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): array {
		$this->bump_epoch();
		$discovery_snapshot                 = null;
		$status['offered_release_identity'] = null;
		$status['offered_version']          = null;
		$offered                            = false;
		$epoch                              = ( $this->state_reader )()['refresh_epoch'];
		$outcome                            = $this->discover_offer( null, null, null, true, true, $prior_transient, $status, $descriptor, $discovery_snapshot );
		$snapshot                           = ( $this->state_reader )()['refresh_epoch'] === $epoch ? $prior_transient : null;
		if ( null === $outcome->descriptor && 'not_modified' === $outcome->reason && ( $this->is_live )() ) {
			$this->resolve_not_modified( $status['installed_version'] ?? '', null, true, $snapshot, $outcome, $status, $descriptor, $discovery_snapshot );
		}
		$reason              = $outcome->reason;
		$transient_persisted = false;
		$write_failed        = false;
		$wrote_transient     = false;
		$is_live             = ( $this->is_live )();
		$state               = ( $this->state_reader )();
		$target_type         = $state['target_type'];
		$has_offer           = null !== $outcome->descriptor && null !== $outcome->token;
		if ( $is_live && ( $has_offer || $outcome->evict_cached || in_array( $reason, array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ), true ) ) ) {
			$wrote_transient = true;
			if ( $has_offer ) {
				/** @var IdentityDescriptor $found_descriptor */
				$found_descriptor = $outcome->descriptor;
				/** @var string $found_token */
				$found_token                         = $outcome->token;
				$projected_status                    = $status;
				$projected_status['offered_version'] = (string) $found_descriptor->to_array()['version'];
				$this->projection->stage_check_outcome( $target_type, NativeFailureCatalog::check_facts( $projected_status, 'update_available', $outcome->newest_rejection ), 'update_available', $snapshot );
				$persisted = $this->projection->upsert_target_offer( $found_descriptor, $found_token, $status['installed_version'] ?? '', $target_type, $this->policy, $state['binding_hash'], $state['target_binding'] );
				if ( $persisted ) {
					$offered                            = true;
					$status['offered_version']          = (string) $found_descriptor->to_array()['version'];
					$status['offered_release_identity'] = $found_descriptor->release_identity();
					$reason                             = 'update_available';
				}
			} else {
				$evict_facts = NativeFailureCatalog::check_facts( $status, $reason, $outcome->newest_rejection );
				$evict_fault = 'failed' === $evict_facts['status'] ? $outcome->check_fault : null;
				$this->projection->stage_check_outcome( $target_type, $evict_facts, null !== $evict_fault ? $evict_fault['code'] : $evict_facts['reason'], $snapshot );
				$persisted = $this->projection->evict_target_offer( $status['installed_version'] ?? '', $target_type );
			}
			if ( $persisted ) {
				$transient_persisted = true;
			} else {
				$this->projection->clear_pending_last_check();
				$write_failed = true;
				$reason       = 'unexpected_failure';
			}
		}
		if ( ! $is_live || ( $wrote_transient && ! ( $this->is_live )() ) ) {
			$descriptor = null;
			$status     = NativePackageUpdater::EMPTY_STATUS;
			$this->complete_check_observation( $outcome->check_id, 'runtime_liveness_lost', $status );
			return $this->check_report( 'runtime_liveness_lost', $status, false );
		}
		$persist_mode = ( $transient_persisted || $write_failed || 'filesystem_unsupported' === $reason ) ? 'none' : 'persist';
		return $this->finish_check_report( $outcome, $reason, $offered, $persist_mode, true, $status, $descriptor, false );
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 */
	public function discover( string $installed, ?string $check_id, bool $observe_check, bool $use_conditional, mixed $prior_transient, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): DiscoveryResult {
		$newest_rejection        = null;
		$check_fault             = null;
		$sent_etag               = null;
		$received_etag           = null;
		$sent_offer_fingerprint  = null;
		$reason                  = 'release_list_failed';
		$search_exhausted        = false;
		$saw_not_newer           = false;
		$rejected                = false;
		$skipped_newer_candidate = false;
		$normalized_installed    = ReleaseVersion::normalize_header( $installed );
		if ( ! is_string( $normalized_installed ) ) {
			return new DiscoveryResult( reason: $reason, check_id: $check_id );
		}
		$reused = $this->reusable_discovery( $normalized_installed, $status, $descriptor, $discovery_snapshot );
		if ( $reused instanceof IdentityDescriptor ) {
			return new DiscoveryResult( descriptor: $reused, reason: $reason, check_id: $check_id );
		}
		if ( $observe_check && null === $check_id ) {
			$check_id = $this->start_check_observation( $status );
		}
		$this->bump_epoch();
		$discovery_snapshot                 = null;
		$status['offered_release_identity'] = null;
		$status['offered_version']          = null;
		$discovery_epoch                    = $this->epoch;
		$conditional                        = array();
		$runtime_version                    = NativeOfferProjection::runtime_version( $this->selected_runtime_state );
		$state                              = ( $this->state_reader )();
		if ( $use_conditional ) {
			$stored_conditional = $this->projection->stored_conditional( $state['target_type'], $state['binding_hash'], $normalized_installed, $runtime_version, $prior_transient );
			if ( null !== $stored_conditional ) {
				$sent_etag              = $stored_conditional['etag'];
				$sent_offer_fingerprint = $stored_conditional['offer_fingerprint'];
				$conditional['etag']    = $sent_etag;
			}
		}
		$finish = static function ( string $code, ?IdentityDescriptor $found = null, bool $exhausted = false, ?array $rejection = null, ?array $fault = null ) use ( &$check_id, &$sent_etag, &$received_etag, &$sent_offer_fingerprint ): DiscoveryResult {
			/** @var RejectedCandidate|null $rejection */
			/** @var CheckFault|null $fault */
			return new DiscoveryResult(
				descriptor: $found,
				reason: $code,
				check_id: $check_id,
				search_exhausted: $exhausted,
				newest_rejection: $rejection,
				check_fault: $fault,
				sent_etag: $sent_etag,
				received_etag: $received_etag,
				sent_offer_fingerprint: $sent_offer_fingerprint,
			);
		};
		try {
			$listed     = $state['adapter']->list_releases( $conditional );
			$candidates = $listed['candidates'] ?? null;
		} catch ( \Throwable $failure ) {
			$reason                              = self::preserved_discovery_code( $failure, 'release_list_failed' );
			$status['candidate_validation_code'] = $reason;
			return $finish( $reason, fault: NativeFailureCatalog::check_fault_from_throwable( $failure ) );
		}
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 ) {
			$status['candidate_validation_code'] = 'candidate_list_invalid';
			return $finish( 'candidate_invalid' );
		}
		if ( $use_conditional ) {
			$raw_etag      = is_array( $listed['conditional'] ?? null ) ? ( $listed['conditional']['etag'] ?? null ) : null;
			$received_etag = ReleaseCustodyService::valid_etag( $raw_etag ) ? $raw_etag : null;
		}
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || ! is_string( $candidate['release_identity'] ?? null ) || ! is_string( $candidate['tag'] ?? null ) || ! is_string( $candidate['version'] ?? null ) ) {
				$status['candidate_validation_code'] = 'candidate_invalid';
				return $finish( 'candidate_invalid' );
			}
			$relationship = ReleaseVersion::relationship( $candidate['version'], $installed );
			if ( ReleaseVersion::RELATIONSHIP_SAME === $relationship || ReleaseVersion::RELATIONSHIP_OLDER === $relationship ) {
				$saw_not_newer = true;
				if ( $rejected ) {
					continue;
				}
			}
			$status['candidate_tag']     = $candidate['tag'];
			$status['candidate_version'] = $candidate['version'];
			$status['relationship']      = $relationship;
			if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
				if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship ) {
					$rejected                            = true;
					$skipped_newer_candidate             = true;
					$reason                              = 'candidate_invalid';
					$status['candidate_validation_code'] = 'candidate_invalid';
				} else {
					$status['candidate_validation_code'] = 'candidate_not_newer';
				}
				continue;
			}
			$rejected = true;
			$reason   = 'candidate_rejected';
			$fault    = null;
			$admitted = $this->inspect_and_admit_candidate( $candidate, true, $newest_rejection, $status, $reason, null, $fault );
			if ( 'skip' === $admitted ) {
				$skipped_newer_candidate = true;
				continue;
			}
			if ( ! $admitted instanceof IdentityDescriptor ) {
				return $finish( $reason, rejection: $newest_rejection, fault: $fault );
			}
			$status['candidate_validation_code'] = null;
			$descriptor                          = $admitted;
			if ( $use_conditional ) {
				if ( ! $skipped_newer_candidate && true !== ( $listed['search_exhausted'] ?? null ) && null !== $received_etag ) {
					$this->projection->stage_etag( $received_etag, $state['binding_hash'], $normalized_installed, $admitted->fingerprint_value(), $runtime_version );
				} elseif ( $skipped_newer_candidate || null !== $sent_etag ) {
					$this->projection->clear_pending_etag( true );
				}
			}
			$is_live = ( $this->is_live )();
			if ( $this->native_discovery_reuse && $is_live && $this->epoch === $discovery_epoch ) {
				$discovery_snapshot = array(
					'descriptor' => $admitted,
					'installed'  => $normalized_installed,
				);
			}
			return $finish( $reason, found: $is_live ? $admitted : null );
		}
		if ( true === ( $listed['not_modified'] ?? null ) && ! $rejected ) {
			$reason      = 'not_modified';
			$check_fault = NativeFailureCatalog::check_fault( 'not_modified' );
			if ( $use_conditional && null !== ( $received_etag ?? $sent_etag ) ) {
				$this->projection->stage_etag( $received_etag ?? $sent_etag, $state['binding_hash'], $normalized_installed, $sent_offer_fingerprint, $runtime_version );
			}
		} elseif ( false === ( $listed['not_modified'] ?? null ) ) {
			$list_exhausted = $listed['search_exhausted'] ?? null;
			if ( true === $list_exhausted ) {
				$search_exhausted = true;
				if ( ! $rejected ) {
					if ( $saw_not_newer ) {
						$reason                              = 'no_newer_candidate';
						$status['candidate_validation_code'] = 'candidate_not_newer';
					} else {
						$reason                              = 'search_exhausted';
						$status['candidate_validation_code'] = 'search_exhausted';
						$check_fault                         = NativeFailureCatalog::check_fault( 'search_exhausted' );
					}
				}
				if ( $use_conditional ) {
					$this->projection->clear_pending_etag( null !== $sent_etag );
				}
			} elseif ( ! $rejected && false === $list_exhausted ) {
				$reason = array() === $candidates ? 'no_candidates' : 'no_newer_candidate';
				if ( $use_conditional && null !== $received_etag ) {
					$this->projection->stage_etag( $received_etag, $state['binding_hash'], $normalized_installed, null, $runtime_version );
				} elseif ( $use_conditional && null !== $sent_etag ) {
					$this->projection->clear_pending_etag( true );
				}
			} elseif ( $use_conditional && ( $rejected || null !== $sent_etag ) ) {
				$this->projection->clear_pending_etag( true );
			}
			$search_exhausted = $search_exhausted || ( $rejected && ! $saw_not_newer && 8 === count( $candidates ) );
		}
		return $finish( $reason, exhausted: $search_exhausted, rejection: $newest_rejection, fault: $check_fault );
	}

	/**
	 * @param NativeStatus           $status
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	public function complete_check_observation( ?string $check_id, string $reason, array $status, ?array $newest_rejection = null, ?array $check_fault = null, string $persist_mode = 'none', mixed $prior_transient = null ): void {
		$facts            = NativeFailureCatalog::check_facts( $status, $reason, $newest_rejection );
		$fault            = ( 'failed' === $facts['status'] || 'not_modified' === $facts['reason'] ) ? $check_fault : null;
		$effective_reason = null !== $fault ? $fault['code'] : $facts['reason'];
		$target_type      = ( $this->state_reader )()['target_type'];
		if ( 'stage' === $persist_mode ) {
			$this->projection->stage_check_outcome( $target_type, $facts, $effective_reason, $prior_transient );
		} elseif ( 'persist' === $persist_mode ) {
			NativeOfferProjection::record_check_outcome( $target_type, $this->installed_identity, $facts, $effective_reason );
		}
		if ( null === $check_id ) {
			return;
		}
		( $this->observe_check )(
			'completed',
			array(
				'check_id'                  => $check_id,
				'status'                    => $facts['status'],
				'reason'                    => $effective_reason,
				'relationship'              => $facts['relationship'],
				'installed_version'         => $facts['installed_version'],
				'candidate_version'         => $facts['candidate_version'],
				'offered_version'           => $facts['offered_version'],
				'candidate_validation_code' => $facts['candidate_validation_code'],
				'rejections'                => 'rejected' === $facts['status'] && null !== $newest_rejection ? $newest_rejection['reasons'] : array(),
				'fault'                     => $fault,
			)
		);
	}

	/**
	 * @param NativeStatus           $status
	 * @param RejectedCandidate|null $newest_rejection
	 * @return CheckReport
	 */
	public function check_report( string $reason, array $status, ?bool $offered = null, bool $clear_facts = false, ?array $newest_rejection = null ): array {
		$payload = NativeFailureCatalog::check_facts( $clear_facts ? NativePackageUpdater::EMPTY_STATUS : $status, $reason, $clear_facts ? null : $newest_rejection );
		$report  = array(
			'status'            => $payload['status'],
			'reason'            => $payload['reason'],
			'policy'            => $this->policy,
			'relationship'      => $payload['relationship'],
			'installed_version' => $payload['installed_version'],
			'candidate_version' => $payload['candidate_version'],
		);
		if ( null !== $offered ) {
			$report['offered_version'] = $payload['offered_version'];
		}
		$report['candidate_validation_code'] = $payload['candidate_validation_code'];
		$report['offered']                   = $offered ?? false;
		return $report;
	}

	/**
	 * Shared preflight across read-only and offer-producing discovery flows.
	 *
	 * @param 'read_only'|'offer' $mode
	 * @param NativeStatus        $status
	 */
	private function preflight( string $mode, ?string $installed, ?string $runtime_uri, ?string $check_id, array &$status ): ?DiscoveryResult {
		$is_offer = 'offer' === $mode;
		if ( $is_offer ) {
			$this->selected_runtime_state?->begin_operation( ( $this->state_reader )()['target_type'] );
		}
		$status                      = NativePackageUpdater::EMPTY_STATUS;
		$headers_loaded              = ( $this->ensure_headers )();
		$state                       = ( $this->state_reader )();
		$installed_value             = $installed ?? ( $headers_loaded ? $state['headers']['Version'] : '' );
		$valid_installed             = $headers_loaded && null !== ReleaseVersion::normalize_header( $installed_value );
		$status['installed_version'] = $valid_installed ? $installed_value : null;
		if ( ! $valid_installed || ( $is_offer && null !== $runtime_uri && ! NativeTargetValidator::matches_runtime_uri( $runtime_uri, $state['headers'], $this->update_uri, $state['target_binding'] ) ) ) {
			$reason     = ( ! $headers_loaded ? $state['header_failure_code'] : null ) ?? 'runtime_identity_invalid';
			$check_id ??= $this->start_check_observation( $status );
			if ( $is_offer ) {
				$diag_code = ! $headers_loaded && null !== $state['header_failure_code'] && RequestProtocolValidator::is_native_failure_code( $state['header_failure_code'] )
					? $state['header_failure_code'] : 'runtime_package_identity_invalid';
				( $this->diagnose )( $diag_code );
			}
			return new DiscoveryResult( reason: $reason, check_id: $check_id );
		}
		if ( 'forced-off' === $this->policy || ( $is_offer && 'disabled' === $this->policy ) ) {
			return new DiscoveryResult( reason: 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off', check_id: $check_id ?? $this->start_check_observation( $status ) );
		}
		if ( ! $is_offer ) {
			$this->selected_runtime_state?->begin_operation( $state['target_type'] );
		}
		return SelectedRuntimeState::direct_filesystem_available()
			? null
			: new DiscoveryResult( reason: 'filesystem_unsupported', check_id: $check_id ?? $this->start_check_observation( $status ) );
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 */
	private function discover_offer( ?string $installed, ?string $runtime_uri, ?string $check_id, bool $recheck_on_exhausted, bool $use_conditional, mixed $prior_transient, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): DiscoveryResult {
		$blocked = $this->preflight( 'offer', $installed, $runtime_uri, $check_id, $status );
		if ( null !== $blocked ) {
			return $blocked;
		}
		$effective_installed  = $status['installed_version'] ?? '';
		$status['last_check'] = time();
		$outcome              = $this->discover( $effective_installed, $check_id, true, $use_conditional, $prior_transient, $status, $descriptor, $discovery_snapshot );
		if ( ! $outcome->descriptor instanceof IdentityDescriptor && $recheck_on_exhausted && $outcome->search_exhausted ) {
			$outcome = $this->recheck_cached_offer_on_exhausted_search( $effective_installed, $outcome, $status, $descriptor );
		}
		if ( ! $outcome->descriptor instanceof IdentityDescriptor ) {
			return $outcome;
		}
		$token = NativeTargetValidator::manual_eligible( $outcome->descriptor )
			? NativeOfferProjection::encode_token( $outcome->descriptor, ( $this->state_reader )()['binding_hash'], NativeOfferProjection::METADATA_TOKEN_PREFIX )
			: false;
		if ( ! is_string( $token ) ) {
			if ( $use_conditional ) {
				$this->projection->clear_pending_etag( null !== $outcome->sent_etag );
			}
			return $outcome->with( reason: false === $token ? 'candidate_not_eligible' : 'offer_token_unavailable' );
		}
		return $outcome->with( descriptor: $outcome->descriptor, token: $token );
	}

	/**
	 * Resolves a 304 Not Modified response across both automatic and single-target refresh flows,
	 * running one unconditional retry when the cached offer is missing, invalid, or unadmitted.
	 *
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 */
	private function resolve_not_modified( string $installed, ?string $runtime_uri, bool $is_refresh, mixed $snapshot, DiscoveryResult &$outcome, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): ?IdentityDescriptor {
		$state             = ( $this->state_reader )();
		$cached_descriptor = $this->projection->cached_offer_for_not_modified( $state['target_type'], $state['binding_hash'], $state['target_binding'], $installed, $snapshot );
		$sent_fp           = $outcome->sent_offer_fingerprint;
		$valid_cached      = null !== $cached_descriptor && ( $this->is_admitted )( $cached_descriptor ) && ( null === $sent_fp || hash_equals( $sent_fp, $cached_descriptor->fingerprint_value() ) );
		if ( ( null !== $sent_fp && ! $valid_cached ) || ( null === $sent_fp && null !== $cached_descriptor && ! ( $this->is_admitted )( $cached_descriptor ) ) ) {
			$this->projection->evict_stored_etag( $state['target_type'] );
			$outcome = $this->discover_offer( $is_refresh ? null : $installed, $runtime_uri, $outcome->check_id, true, false, false, $status, $descriptor, $discovery_snapshot );
			return null;
		}
		if ( $is_refresh ) {
			if ( null !== $outcome->received_etag && $outcome->received_etag !== $outcome->sent_etag ) {
				$normalized = ReleaseVersion::normalize_header( $installed );
				if ( is_string( $normalized ) ) {
					$this->projection->persist_etag_only( $state['target_type'], $outcome->received_etag, $state['binding_hash'], $normalized, $sent_fp, NativeOfferProjection::runtime_version( $this->selected_runtime_state ) );
				}
			} else {
				$this->projection->clear_pending_etag();
			}
			return null;
		}
		return $valid_cached ? $cached_descriptor : null;
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 */
	private function recheck_cached_offer_on_exhausted_search( string $installed, DiscoveryResult $prior, array &$status, ?IdentityDescriptor &$descriptor ): DiscoveryResult {
		$state  = ( $this->state_reader )();
		$cached = $this->projection->cached_offer_descriptor( $state['target_type'], $state['binding_hash'], $state['target_binding'] );
		if ( ! $cached instanceof IdentityDescriptor ) {
			return $prior;
		}
		$facts            = $cached->to_array();
		$cached_ver       = (string) $facts['version'];
		$relationship     = ReleaseVersion::relationship( $cached_ver, $installed );
		$newest_rejection = $prior->newest_rejection;
		$reason           = $prior->reason;
		if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
			$status['candidate_validation_code'] = ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : 'candidate_not_newer';
			return $prior->with( reason: ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : $reason, evict_cached: true );
		}
		$previous                    = array( $status['candidate_tag'], $status['candidate_version'], $status['candidate_validation_code'], $status['relationship'] );
		$status['candidate_tag']     = (string) $facts['tag'];
		$status['candidate_version'] = $cached_ver;
		$status['relationship']      = $relationship;
		$candidate                   = array(
			'release_identity' => (string) $facts['release_identity'],
			'tag'              => (string) $facts['tag'],
			'version'          => $cached_ver,
		);
		$fault                       = null;
		$admitted                    = $this->inspect_and_admit_candidate( $candidate, false, $newest_rejection, $status, $reason, $previous, $fault );
		if ( 'evict' === $admitted ) {
			return $prior->with( reason: $reason, evict_cached: true, newest_rejection: $newest_rejection );
		}
		if ( 'skip' === $admitted ) {
			return $prior->with( reason: $reason, newest_rejection: $newest_rejection, clear_fault: true );
		}
		if ( ! $admitted instanceof IdentityDescriptor ) {
			return $prior->with( reason: $reason, newest_rejection: $newest_rejection, check_fault: $fault ?? $prior->check_fault );
		}
		$status['candidate_validation_code'] = null;
		$descriptor                          = $admitted;
		return $prior->with( descriptor: ( $this->is_live )() ? $admitted : null, reason: $reason, clear_fault: true, clear_rejection: true );
	}

	/**
	 * Inspects and admits one candidate across both normal listing and exhausted-search cached-offer rechecks.
	 *
	 * @param array{release_identity:string,tag:string,version:string} $candidate
	 * @param RejectedCandidate|null                                   $newest_rejection
	 * @param NativeStatus                                             $status
	 * @param array{0:?string,1:?string,2:?string,3:?string}|null      $restore_on_unavailable
	 * @param CheckFault|null                                          $fault
	 * @param-out CheckFault|null                                      $fault
	 * @return IdentityDescriptor|'skip'|'evict'|'abort'
	 */
	private function inspect_and_admit_candidate( array $candidate, bool $allow_listed_cache, ?array &$newest_rejection, array &$status, string &$reason, ?array $restore_on_unavailable = null, ?array &$fault = null ): IdentityDescriptor|string {
		$fault = null;
		$state = ( $this->state_reader )();
		try {
			$inspected = $allow_listed_cache && $state['adapter'] instanceof ReleaseCustodyAdapter
				? $state['adapter']->inspect( $candidate['release_identity'], $candidate['tag'], true )
				: $state['adapter']->inspect( $candidate['release_identity'], $candidate['tag'] );
			NativeTargetValidator::assert_descriptor_binding( $inspected, $state['target_binding'] );
		} catch ( \Throwable $failure ) {
			if ( null !== $restore_on_unavailable && $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) && 'release_unavailable' === $failure->release_code ) {
				list( $status['candidate_tag'], $status['candidate_version'], $status['candidate_validation_code'], $status['relationship'] ) = $restore_on_unavailable;
				return 'evict';
			}
			if ( ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) ) || ( null !== $restore_on_unavailable && $failure instanceof InvalidArgumentException ) ) {
				$reason                              = 'candidate_rejected';
				$status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_inspection_failed', $failure instanceof ReleaseFailure ? $failure : null );
				return 'skip';
			}
			$reason                              = self::preserved_discovery_code( $failure, 'candidate_inspection_failed' );
			$status['candidate_validation_code'] = $reason;
			$fault                               = NativeFailureCatalog::check_fault_from_throwable( $failure );
			return 'abort';
		}
		if ( ! ( $this->is_admitted )( $inspected ) ) {
			$reason                              = 'candidate_rejected';
			$status['candidate_validation_code'] = 'candidate_admission_rejected';
			NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_admission_rejected' );
			return 'skip';
		}
		$facts = $inspected->to_array();
		if (
			! hash_equals( $candidate['release_identity'], $facts['release_identity'] )
			|| ! hash_equals( $candidate['tag'], $facts['tag'] )
			|| 0 !== ReleaseVersion::compare( $candidate['version'], $facts['version'] )
		) {
			$reason                              = 'candidate_descriptor_mismatch';
			$status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return 'abort';
		}
		return $inspected;
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @return CheckReport
	 */
	private function finish_check_report( DiscoveryResult $outcome, string $reason, ?bool $offered, string $persist_mode, bool $clear_descriptor_on_loss, array &$status, ?IdentityDescriptor &$descriptor, bool $check_live_before = true ): array {
		if ( $check_live_before && ! ( $this->is_live )() ) {
			$descriptor = $clear_descriptor_on_loss ? null : $descriptor;
			$status     = NativePackageUpdater::EMPTY_STATUS;
			$this->complete_check_observation( $outcome->check_id, 'runtime_liveness_lost', $status );
			return $this->check_report( 'runtime_liveness_lost', $status, null !== $offered ? false : null );
		}
		$report = $this->check_report( $reason, $status, $offered, false, $outcome->newest_rejection );
		$this->complete_check_observation( $outcome->check_id, $reason, $status, $outcome->newest_rejection, $outcome->check_fault, $persist_mode );
		if ( ! ( $this->is_live )() ) {
			$descriptor = $clear_descriptor_on_loss ? null : $descriptor;
			$status     = NativePackageUpdater::EMPTY_STATUS;
			return $this->check_report( 'runtime_liveness_lost', $status, null !== $offered ? false : null );
		}
		return $report;
	}

	/**
	 * Carries forward a validated cached offer and prior ETag across a fresh WordPress transient save
	 * when discovery hits a transient transport or rate-limit failure.
	 *
	 * @param NativeStatus $status
	 * @return array<string,mixed>|null
	 */
	private function preserve_on_transient_failure( string $installed, DiscoveryResult $outcome, mixed $prior_transient, array &$status ): ?array {
		if ( ! ( $this->is_live )() ) {
			$this->projection->clear_pending_etag( true );
			return null;
		}
		$state                = ( $this->state_reader )();
		$normalized_installed = ReleaseVersion::normalize_header( $installed );
		$runtime_version      = NativeOfferProjection::runtime_version( $this->selected_runtime_state );
		$cached_descriptor    = $this->projection->cached_offer_for_not_modified( $state['target_type'], $state['binding_hash'], $state['target_binding'], $installed, $prior_transient );
		if ( $cached_descriptor instanceof IdentityDescriptor && ( $this->is_admitted )( $cached_descriptor ) ) {
			$token = NativeOfferProjection::encode_token( $cached_descriptor, $state['binding_hash'], NativeOfferProjection::METADATA_TOKEN_PREFIX );
			if ( null !== $token ) {
				if ( null !== $outcome->sent_etag && is_string( $normalized_installed ) && ( null === $outcome->sent_offer_fingerprint || hash_equals( $outcome->sent_offer_fingerprint, $cached_descriptor->fingerprint_value() ) ) ) {
					$this->projection->stage_etag( $outcome->sent_etag, $state['binding_hash'], $normalized_installed, $cached_descriptor->fingerprint_value(), $runtime_version );
				}
				return $this->build_offer( $cached_descriptor, $token, $status );
			}
		}
		if ( null === $cached_descriptor && null !== $outcome->sent_etag && null === $outcome->sent_offer_fingerprint && is_string( $normalized_installed ) ) {
			$this->projection->stage_etag( $outcome->sent_etag, $state['binding_hash'], $normalized_installed, null, $runtime_version );
		} else {
			$this->projection->clear_pending_etag( true );
		}
		return null;
	}

	/**
	 * @param NativeStatus $status
	 * @return array<string,mixed>
	 */
	private function build_offer( IdentityDescriptor $descriptor, string $token, array &$status ): array {
		$state                              = ( $this->state_reader )();
		$status['offered_version']          = (string) $descriptor->to_array()['version'];
		$status['offered_release_identity'] = $descriptor->release_identity();
		return $this->projection->offer_entry( $descriptor, $token, NativeTargetValidator::automatic_eligible( $descriptor, $this->policy, $state['target_binding'] ), $state['target_type'], $state['binding_hash'] );
	}

	/** @param NativeStatus $status */
	private function start_check_observation( array &$status ): ?string {
		$state = ( $this->state_reader )();
		$facts = $state['target_binding'];
		if (
			! function_exists( 'do_action' )
			|| ! function_exists( 'get_current_blog_id' )
			|| strlen( $facts['provider_code'] ) > 32
			|| strlen( $facts['stable_repository_identity'] ) > 191
			|| strlen( $facts['installed_package_identity'] ) > 255
		) {
			return null;
		}
		try {
			$blog_id = get_current_blog_id();
			if ( $blog_id < 1 ) {
				return null;
			}
			$check_id = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable ) {
			return null;
		}
		$previous_status = $status;
		try {
			( $this->observe_check )(
				'started',
				array(
					'check_id'            => $check_id,
					'network_id'          => $facts['network_id'],
					'blog_id'             => $blog_id,
					'target_type'         => $state['target_type'],
					'installed_identity'  => $this->installed_identity,
					'provider_code'       => $facts['provider_code'],
					'repository_identity' => $facts['stable_repository_identity'],
					'channel'             => $facts['release_channel'],
					'binding_hash'        => $state['binding_hash'],
				)
			);
		} finally {
			$status = $previous_status;
		}
		return $check_id;
	}

	/**
	 * @param NativeStatus            $status
	 * @param IdentityDescriptor|null $descriptor
	 * @param DiscoverySnapshot|null  $discovery_snapshot
	 */
	private function reusable_discovery( string $installed, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): ?IdentityDescriptor {
		if ( ! ( $this->is_live )() || ! $this->native_discovery_reuse || ! is_array( $discovery_snapshot ) || $discovery_snapshot['installed'] !== $installed ) {
			return null;
		}
		$cached = $discovery_snapshot['descriptor'];
		if ( ! ( $this->is_admitted )( $cached ) ) {
			$this->bump_epoch();
			$discovery_snapshot                  = null;
			$status['offered_release_identity']  = null;
			$status['offered_version']           = null;
			$descriptor                          = null;
			$status['candidate_validation_code'] = 'candidate_admission_rejected';
			return null;
		}
		$facts                               = $cached->to_array();
		$cached_ver                          = (string) $facts['version'];
		$status['candidate_tag']             = (string) $facts['tag'];
		$status['candidate_version']         = $cached_ver;
		$status['candidate_validation_code'] = null;
		$status['relationship']              = ReleaseVersion::relationship( $cached_ver, $installed );
		$descriptor                          = $cached;
		return $cached;
	}

	/** @param CheckFault|null $check_fault */
	private static function is_transient_discovery_failure( ?array $check_fault ): bool {
		return is_array( $check_fault ) && in_array( $check_fault['reason'] ?? null, array( 'rate_limited', 'rate_limited_secondary', 'http_timeout', 'http_5xx', 'dns_failed' ), true );
	}

	private static function preserved_discovery_code( \Throwable $failure, string $fallback ): string {
		return $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : $fallback;
	}
}
