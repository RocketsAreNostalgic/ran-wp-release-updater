<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Coordinates release discovery, candidate admission, check observation, and single-target refresh.
 *
 * @internal
 * @phpstan-import-type RejectedCandidate from NativePackageUpdater
 * @phpstan-import-type CheckFault from NativePackageUpdater
 * @phpstan-import-type CheckReport from NativePackageUpdater
 * @phpstan-import-type NativeStatus from NativePackageUpdater
 * @phpstan-import-type LiveTargetState from NativePackageUpdater
 */
final class NativeDiscoveryCoordinator {
	private const PRESERVED_DISCOVERY_FAILURE_CODES = array(
		'rate_limited',
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'plan_feature_unavailable',
	);

	private int $discovery_epoch = 0;

	/**
	 * @param \Closure():LiveTargetState                               $live_state
	 * @param \Closure():bool                                          $ensure_headers_loaded
	 * @param \Closure(string,mixed,bool=):mixed                       $diagnose
	 * @param \Closure('started'|'completed',array<string,mixed>):void $observe_check
	 */
	public function __construct(
		private string $installed_identity,
		private string $update_uri,
		private string $policy,
		private bool $native_discovery_reuse,
		private ?SelectedRuntimeState $selected_runtime_state,
		private ?\Closure $operation_guard,
		private ?\Closure $descriptor_admission,
		private NativeOfferProjection $offer_projection,
		private \Closure $live_state,
		private \Closure $ensure_headers_loaded,
		private \Closure $diagnose,
		private \Closure $observe_check
	) {}

	public function policy(): string {
		return $this->policy;
	}

	public function installed_identity(): string {
		return $this->installed_identity;
	}

	public function update_uri(): string {
		return $this->update_uri;
	}

	public function policy_blocked(): bool {
		return in_array( $this->policy, array( 'disabled', 'forced-off' ), true );
	}

	public function has_operation_guard(): bool {
		return null !== $this->operation_guard;
	}

	public function has_descriptor_admission(): bool {
		return null !== $this->descriptor_admission;
	}

	/**
	 * @phpstan-impure Reads current mutable state from the owning updater.
	 * @return LiveTargetState
	 */
	public function state(): array {
		return ( $this->live_state )();
	}

	/** @phpstan-impure Lazy header loading can mutate headers, binding, and failure state. */
	public function ensure_headers_loaded(): bool {
		return ( $this->ensure_headers_loaded )();
	}

	public function diagnose( string $code, mixed $return_value, bool $record_attempt = false ): mixed {
		return ( $this->diagnose )( $code, $return_value, $record_attempt );
	}

	/**
	 * @phpstan-impure The runtime and host authority can change during callbacks.
	 * @param NativeStatus                                           $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function is_live( array &$status, ?array &$discovery_snapshot ): bool {
		try {
			$allowed = null === $this->operation_guard || true === ( $this->operation_guard )();
		} catch ( \Throwable ) {
			$allowed = false;
		}
		$live = ( ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live() ) && $allowed;
		if ( ! $live ) {
			$this->clear_discovery_snapshot( $status, $discovery_snapshot );
		}
		return $live;
	}

	/**
	 * @phpstan-impure Admission is a live host decision.
	 * @param NativeStatus $status
	 */
	public function descriptor_admitted( IdentityDescriptor $descriptor, array &$status ): bool {
		if ( null === $this->descriptor_admission ) {
			return true;
		}
		$previous_status = $status;
		try {
			return true === ( $this->descriptor_admission )( $descriptor );
		} catch ( \Throwable ) {
			return false;
		} finally {
			$status = $previous_status;
		}
	}

	public function begin_operation( string $target_type ): void {
		if ( $this->selected_runtime_state instanceof SelectedRuntimeState ) {
			$this->selected_runtime_state->begin_operation( $target_type );
		}
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param-out null                                                   $discovery_snapshot
	 */
	public function clear_discovery_snapshot( array &$status, ?array &$discovery_snapshot ): void {
		++$this->discovery_epoch;
		$discovery_snapshot                 = null;
		$status['offered_release_identity'] = null;
		$status['offered_version']          = null;
	}

	/** @return NativeStatus */
	public static function empty_status(): array {
		return array(
			'candidate_header_version'  => null,
			'candidate_tag'             => null,
			'candidate_validation_code' => null,
			'candidate_version'         => null,
			'failure_code'              => null,
			'installed_version'         => null,
			'last_check'                => null,
			'offered_release_identity'  => null,
			'offered_version'           => null,
			'relationship'              => null,
		);
	}

	/**
	 * Handles the update_plugins_{host} / update_themes_{host} filter with check observation.
	 *
	 * @param array<string,mixed>                                        $package_data
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function filter_update(
		mixed $update,
		array $package_data,
		string $package_identity,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot
	): mixed {
		if ( ! hash_equals( $this->installed_identity, $package_identity ) ) {
			return $update;
		}
		if ( null !== $this->state()['exact_install'] ) {
			return false;
		}
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			return null === $this->operation_guard ? $update : false;
		}
		$check_id         = null;
		$reason           = 'unexpected_failure';
		$newest_rejection = null;
		$check_fault      = null;
		$result           = $this->checked_update( $update, $package_data, $reason, $check_id, $status, $descriptor, $discovery_snapshot, $newest_rejection, $check_fault );
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			$status = self::empty_status();
			$this->complete_check_observation( $status, $check_id, 'runtime_liveness_lost' );
			return null === $this->operation_guard ? $result : false;
		}
		$this->complete_check_observation( $status, $check_id, $reason, $newest_rejection, $check_fault );
		return null !== $this->operation_guard && ! $this->is_live( $status, $discovery_snapshot ) ? false : $result;
	}

	/**
	 * Read-only release check that reports facts without mutating transients or install state.
	 *
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function filter_check_releases(
		mixed $result,
		mixed $target_type,
		mixed $installed_identity,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot
	): mixed {
		if ( $target_type !== $this->state()['target_type'] || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		$previous            = $status;
		$previous_descriptor = $descriptor;
		$snapshot            = $discovery_snapshot;
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			return $result;
		}
		try {
			return $this->read_only_check( $status, $descriptor, $discovery_snapshot );
		} finally {
			// The check leaves native status, descriptor and reusable discovery as the last native check left them.
			$status = $previous;
			if ( $this->is_live( $status, $discovery_snapshot ) ) {
				$descriptor         = $previous_descriptor;
				$discovery_snapshot = $snapshot;
			} else {
				// A displaced runtime keeps no discovery state, exactly as a native call that finds it displaced.
				$descriptor                         = null;
				$status['offered_release_identity'] = null;
				$status['offered_version']          = null;
			}
		}
	}

	/**
	 * @param array<string,mixed>                                        $package_data
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param RejectedCandidate|null                                     $newest_rejection
	 * @param-out RejectedCandidate|null                                 $newest_rejection
	 * @param CheckFault|null                                            $check_fault
	 * @param-out CheckFault|null                                        $check_fault
	 */
	private function checked_update(
		mixed $update,
		array $package_data,
		string &$reason,
		?string &$check_id,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): mixed {
		$installed    = is_string( $package_data['Version'] ?? null ) ? $package_data['Version'] : '';
		$runtime_uri  = is_string( $package_data['UpdateURI'] ?? null ) ? $package_data['UpdateURI'] : '';
		$evict_cached = false;
		$found        = $this->discover_offer( $installed, $runtime_uri, $reason, $check_id, false, $status, $descriptor, $discovery_snapshot, $evict_cached, $newest_rejection, $check_fault );
		if ( null === $found ) {
			return match ( true ) {
				'policy_disabled' === $reason, 'policy_forced_off' === $reason,
				'candidate_admission_rejected' === $status['candidate_validation_code'] => false,
				default => $update,
			};
		}
		$state                              = $this->state();
		$status['offered_version']          = (string) $found['descriptor']->to_array()['version'];
		$status['offered_release_identity'] = $found['descriptor']->release_identity();
		$reason                             = 'update_available';
		return $this->offer_projection->offer_entry(
			$found['descriptor'],
			$found['token'],
			NativeTargetValidator::automatic_eligible( $found['descriptor'], $this->policy, $state['target_binding'] ),
			$state['target_type'],
			$state['binding_hash']
		);
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @return CheckReport
	 */
	private function read_only_check( array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): array {
		$reason           = 'unexpected_failure';
		$check_id         = null;
		$newest_rejection = null;
		$check_fault      = null;
		$status           = self::empty_status();
		$state            = $this->state();
		if ( null !== $state['exact_install'] || $state['native_beginning'] || null !== $state['native_owner'] || $state['pending_active'] ) {
			return $this->check_report( $status, 'runtime_busy' );
		}
		$headers_loaded              = ( $this->ensure_headers_loaded )();
		$state                       = $this->state();
		$installed                   = $headers_loaded ? NativeTargetValidator::loaded_headers( $state['headers'] )['Version'] : '';
		$status['installed_version'] = '' !== $installed ? $installed : null;
		if ( ! $headers_loaded || null === ReleaseVersion::normalize_header( $installed ) ) {
			$reason   = ! $headers_loaded && null !== $state['header_failure_code'] ? $state['header_failure_code'] : 'runtime_identity_invalid';
			$check_id = $this->start_check_observation( $status );
		} elseif ( 'forced-off' === $this->policy ) {
			$reason   = 'policy_forced_off';
			$check_id = $this->start_check_observation( $status );
		} else {
			$this->begin_operation( $state['target_type'] );
			if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
				$reason   = 'filesystem_unsupported';
				$check_id = $this->start_check_observation( $status );
			} else {
				$status['last_check'] = time();
				// Always discover afresh: a native snapshot must not answer, so every check is observed.
				$discovery_snapshot = null;
				$search_exhausted   = false;
				$found_descriptor   = $this->discover(
					$installed,
					$status,
					$descriptor,
					$discovery_snapshot,
					$reason,
					function () use ( &$check_id, &$status ): void {
						$check_id = $this->start_check_observation( $status );
					},
					$search_exhausted,
					$newest_rejection,
					$check_fault
				);
				if ( $found_descriptor instanceof IdentityDescriptor ) {
					$reason = NativeTargetValidator::manual_eligible( $found_descriptor ) ? 'newer_release_observed' : 'candidate_not_eligible';
				}
			}
		}
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			$status = self::empty_status();
			$this->complete_check_observation( $status, $check_id, 'runtime_liveness_lost' );
			return $this->check_report( $status, 'runtime_liveness_lost' );
		}
		$report = $this->check_report( $status, $reason, null, false, $newest_rejection );
		$this->complete_check_observation( $status, $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			$status = self::empty_status();
			return $this->check_report( $status, 'runtime_liveness_lost' );
		}
		return $report;
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @return CheckReport
	 */
	public function refresh_single_target( array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): array {
		$this->clear_discovery_snapshot( $status, $discovery_snapshot );
		$reason           = 'unexpected_failure';
		$check_id         = null;
		$offered          = false;
		$evict_cached     = false;
		$newest_rejection = null;
		$check_fault      = null;
		$found            = $this->discover_offer( null, null, $reason, $check_id, true, $status, $descriptor, $discovery_snapshot, $evict_cached, $newest_rejection, $check_fault );
		if ( null !== $found && $this->is_live( $status, $discovery_snapshot ) ) {
			$state = $this->state();
			if (
				$this->offer_projection->upsert_target_offer(
					$found['descriptor'],
					$found['token'],
					$status['installed_version'] ?? '',
					$state['target_type'],
					$state['binding_hash'],
					NativeTargetValidator::automatic_eligible( $found['descriptor'], $this->policy, $state['target_binding'] )
				)
			) {
				$offered                            = true;
				$status['offered_version']          = (string) $found['descriptor']->to_array()['version'];
				$status['offered_release_identity'] = $found['descriptor']->release_identity();
				$reason                             = 'update_available';
			} else {
				$reason = 'unexpected_failure';
			}
		} elseif ( $this->is_live( $status, $discovery_snapshot ) && ( $evict_cached || in_array( $reason, array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ), true ) ) ) {
			$this->offer_projection->evict_target_offer( $status['installed_version'] ?? '', $this->state()['target_type'] );
		}
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			$descriptor = null;
			$status     = self::empty_status();
			$this->complete_check_observation( $status, $check_id, 'runtime_liveness_lost' );
			return $this->check_report( $status, 'runtime_liveness_lost', false );
		}
		$report = $this->check_report( $status, $reason, $offered, false, $newest_rejection );
		$this->complete_check_observation( $status, $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->is_live( $status, $discovery_snapshot ) ) {
			$descriptor = null;
			$status     = self::empty_status();
			return $this->check_report( $status, 'runtime_liveness_lost', false );
		}
		return $report;
	}

	/**
	 * @param NativeStatus           $status
	 * @param RejectedCandidate|null $newest_rejection
	 * @return CheckReport
	 */
	public function check_report( array $status, string $reason, ?bool $offered = null, bool $clear_facts = false, ?array $newest_rejection = null ): array {
		$facts   = $clear_facts ? self::empty_status() : $status;
		$payload = NativeFailureCatalog::check_facts( $facts, $reason, $clear_facts ? null : $newest_rejection );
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

	/** @param NativeStatus $status */
	public function start_check_observation( array &$status ): ?string {
		$state = $this->state();
		$facts = $state['target_binding'];
		if ( ! function_exists( 'do_action' ) || ! function_exists( 'get_current_blog_id' ) ) {
			return null;
		}
		foreach ( array(
			'provider_code'              => 32,
			'stable_repository_identity' => 191,
			'installed_package_identity' => 255,
		) as $key => $limit ) {
			if ( strlen( $facts[ $key ] ) > $limit ) {
				return null;
			}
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
	 * @param NativeStatus           $status
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	public function complete_check_observation( array $status, ?string $check_id, string $reason, ?array $newest_rejection = null, ?array $check_fault = null ): void {
		if ( null === $check_id ) {
			return;
		}
		$facts      = NativeFailureCatalog::check_facts( $status, $reason, $newest_rejection );
		$rejections = 'rejected' === $facts['status'] && null !== $newest_rejection ? $newest_rejection['reasons'] : array();
		$fault      = ( 'failed' === $facts['status'] || 'not_modified' === $facts['reason'] ) ? $check_fault : null;
		( $this->observe_check )(
			'completed',
			array(
				'check_id'                  => $check_id,
				'status'                    => $facts['status'],
				'reason'                    => null !== $fault ? $fault['code'] : $facts['reason'],
				'relationship'              => $facts['relationship'],
				'installed_version'         => $facts['installed_version'],
				'candidate_version'         => $facts['candidate_version'],
				'offered_version'           => $facts['offered_version'],
				'candidate_validation_code' => $facts['candidate_validation_code'],
				'rejections'                => $rejections,
				'fault'                     => $fault,
			)
		);
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param (\Closure(): void)|null                                    $on_discovery
	 * @param RejectedCandidate|null                                     $newest_rejection
	 * @param-out RejectedCandidate|null                                 $newest_rejection
	 * @param CheckFault|null                                            $check_fault
	 * @param-out CheckFault|null                                        $check_fault
	 */
	public function discover(
		string $installed,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		string &$reason = '',
		?\Closure $on_discovery = null,
		bool &$search_exhausted = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): ?IdentityDescriptor {
		$newest_rejection     = null;
		$check_fault          = null;
		$reason               = 'release_list_failed';
		$search_exhausted     = false;
		$rejected             = false;
		$normalized_installed = ReleaseVersion::normalize_header( $installed );
		if ( ! is_string( $normalized_installed ) ) {
			return null;
		}
		$reused = $this->reusable_discovery( $normalized_installed, $status, $descriptor, $discovery_snapshot );
		if ( $reused instanceof IdentityDescriptor ) {
			return $reused;
		}
		if ( null !== $on_discovery ) {
			$on_discovery();
		}
		$this->clear_discovery_snapshot( $status, $discovery_snapshot );
		$discovery_epoch = $this->discovery_epoch;
		$state           = $this->state();
		try {
			$listed     = $state['adapter']->list_releases();
			$candidates = $listed['candidates'] ?? null;
		} catch ( \Throwable $failure ) {
			$check_fault                         = NativeFailureCatalog::check_fault_from_throwable( $failure );
			$preserved                           = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
			$reason                              = $preserved ?? 'release_list_failed';
			$status['candidate_validation_code'] = $preserved ?? 'release_list_failed';
			return null;
		}
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 ) {
			$reason                              = 'candidate_invalid';
			$status['candidate_validation_code'] = 'candidate_list_invalid';
			return null;
		}
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || ! is_string( $candidate['release_identity'] ?? null ) || ! is_string( $candidate['tag'] ?? null ) || ! is_string( $candidate['version'] ?? null ) ) {
				$reason                              = 'candidate_invalid';
				$status['candidate_validation_code'] = 'candidate_invalid';
				return null;
			}
			$relationship = ReleaseVersion::relationship( $candidate['version'], $installed );
			if ( $rejected && in_array( $relationship, array( ReleaseVersion::RELATIONSHIP_SAME, ReleaseVersion::RELATIONSHIP_OLDER ), true ) ) {
				// A later non-candidate cannot replace the facts for the retained rejection.
				continue;
			}
			$status['candidate_tag']     = $candidate['tag'];
			$status['candidate_version'] = $candidate['version'];
			$status['relationship']      = $relationship;
			if ( ReleaseVersion::RELATIONSHIP_NEWER !== $status['relationship'] ) {
				if ( ReleaseVersion::RELATIONSHIP_INVALID === $status['relationship'] ) {
					$rejected                            = true;
					$reason                              = 'candidate_invalid';
					$status['candidate_validation_code'] = 'candidate_invalid';
				} else {
					$status['candidate_validation_code'] = 'candidate_not_newer';
				}
				continue;
			}
			$rejected = true;
			$reason   = 'candidate_rejected';
			try {
				$inspected = $this->state()['adapter']->inspect( $candidate['release_identity'], $candidate['tag'] );
				NativeTargetValidator::assert_descriptor_binding( $inspected, $this->state()['target_binding'] );
			} catch ( ReleaseFailure $failure ) {
				if ( NativeFailureCatalog::can_reject_candidate( $failure ) ) {
					$reason                              = 'candidate_rejected';
					$status['candidate_validation_code'] = 'candidate_inspection_failed';
					NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_inspection_failed', $failure );
					continue;
				}
				$preserved                           = in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$reason                              = $preserved ?? 'candidate_inspection_failed';
				$status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$check_fault                         = NativeFailureCatalog::check_fault_from_throwable( $failure );
				return null;
			} catch ( \Throwable $failure ) {
				$check_fault                         = NativeFailureCatalog::check_fault_from_throwable( $failure );
				$reason                              = 'candidate_inspection_failed';
				$status['candidate_validation_code'] = 'candidate_inspection_failed';
				return null;
			}
			$admitted = $this->admit_candidate( $inspected, $candidate, $status, $reason );
			if ( true !== $admitted ) {
				if ( false === $admitted ) {
					NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_admission_rejected' );
					continue;
				}
				return null;
			}
			$newest_rejection                    = null;
			$check_fault                         = null;
			$status['candidate_validation_code'] = null;
			$descriptor                          = $inspected;
			if ( $this->native_discovery_reuse && $this->is_live( $status, $discovery_snapshot ) && $this->discovery_epoch === $discovery_epoch ) {
				$discovery_snapshot = array(
					'descriptor' => $inspected,
					'installed'  => $normalized_installed,
				);
			}
			return $this->is_live( $status, $discovery_snapshot ) ? $inspected : null;
		}
		if ( true === ( $listed['not_modified'] ?? null ) ) {
			if ( ! $rejected ) {
				$reason      = 'not_modified';
				$check_fault = NativeFailureCatalog::check_fault( 'not_modified' );
			}
		} elseif ( false === ( $listed['not_modified'] ?? null ) ) {
			if ( true === ( $listed['search_exhausted'] ?? null ) ) {
				$search_exhausted = true;
				if ( ! $rejected ) {
					$reason                              = 'search_exhausted';
					$status['candidate_validation_code'] = 'search_exhausted';
					$check_fault                         = NativeFailureCatalog::check_fault( 'search_exhausted' );
				}
			} elseif ( ! $rejected && false === ( $listed['search_exhausted'] ?? null ) ) {
				$reason = array() === $candidates ? 'no_candidates' : 'no_newer_candidate';
			}
		}
		return null;
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param RejectedCandidate|null                                     $newest_rejection
	 * @param-out RejectedCandidate|null                                 $newest_rejection
	 * @param CheckFault|null                                            $check_fault
	 * @param-out CheckFault|null                                        $check_fault
	 * @return array{descriptor:IdentityDescriptor,token:string}|null
	 */
	private function discover_offer(
		?string $installed,
		?string $runtime_uri,
		string &$reason,
		?string &$check_id,
		bool $recheck_on_exhausted,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		bool &$evict_cached = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): ?array {
		$this->begin_operation( $this->state()['target_type'] );
		$status           = self::empty_status();
		$newest_rejection = null;
		$check_fault      = null;
		$headers_loaded   = ( $this->ensure_headers_loaded )();
		$state            = $this->state();
		$loaded_headers   = NativeTargetValidator::loaded_headers( $state['headers'] );
		if ( null === $installed ) {
			$installed = $headers_loaded ? $loaded_headers['Version'] : '';
		}
		$status['installed_version'] = '' !== $installed ? $installed : null;
		if (
			! $headers_loaded
			|| null === ReleaseVersion::normalize_header( $installed )
			|| ( null !== $runtime_uri && ! NativeTargetValidator::matches_runtime_uri( $runtime_uri, $loaded_headers, $this->update_uri, $state['target_binding'] ) )
		) {
			$header_code = ! $headers_loaded ? $state['header_failure_code'] : null;
			$reason      = $header_code ?? 'runtime_identity_invalid';
			$check_id    = $this->start_check_observation( $status );
			( $this->diagnose )(
				null !== $header_code && RequestProtocolValidator::is_native_failure_code( $header_code )
					? $header_code
					: 'runtime_package_identity_invalid',
				null
			);
			return null;
		}
		if ( $this->policy_blocked() ) {
			$reason   = 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off';
			$check_id = $this->start_check_observation( $status );
			return null;
		}
		if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
			$reason   = 'filesystem_unsupported';
			$check_id = $this->start_check_observation( $status );
			return null;
		}
		$status['last_check'] = time();
		$search_exhausted     = false;
		$found_descriptor     = $this->discover(
			$installed,
			$status,
			$descriptor,
			$discovery_snapshot,
			$reason,
			function () use ( &$check_id, &$status ): void {
				$check_id = $this->start_check_observation( $status );
			},
			$search_exhausted,
			$newest_rejection,
			$check_fault
		);
		if ( ! $found_descriptor instanceof IdentityDescriptor && $recheck_on_exhausted && $search_exhausted ) {
			$found_descriptor = $this->recheck_cached_offer_on_exhausted_search( $installed, $status, $descriptor, $discovery_snapshot, $reason, $evict_cached, $newest_rejection, $check_fault );
		}
		if ( ! $found_descriptor instanceof IdentityDescriptor ) {
			return null;
		}
		if ( ! NativeTargetValidator::manual_eligible( $found_descriptor ) ) {
			$reason = 'candidate_not_eligible';
			return null;
		}
		$token = UpdateTransientMetadataCache::encode_token( $found_descriptor, $this->state()['binding_hash'], UpdateTransientMetadataCache::METADATA_TOKEN_PREFIX );
		if ( null === $token ) {
			$reason = 'offer_token_unavailable';
			return null;
		}
		return array(
			'descriptor' => $found_descriptor,
			'token'      => $token,
		);
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param RejectedCandidate|null                                     $newest_rejection
	 * @param-out RejectedCandidate|null                                 $newest_rejection
	 * @param CheckFault|null                                            $check_fault
	 * @param-out CheckFault|null                                        $check_fault
	 */
	private function recheck_cached_offer_on_exhausted_search(
		string $installed,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		string &$reason,
		bool &$evict_cached = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): ?IdentityDescriptor {
		$state  = $this->state();
		$cached = $this->offer_projection->cached_offer_descriptor( $state['target_type'], $state['binding_hash'], $state['target_binding'] );
		if ( ! $cached instanceof IdentityDescriptor ) {
			return null;
		}
		$facts        = $cached->to_array();
		$cached_tag   = (string) $facts['tag'];
		$cached_ver   = (string) $facts['version'];
		$relationship = ReleaseVersion::relationship( $cached_ver, $installed );
		if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
			$evict_cached                        = true;
			$status['candidate_validation_code'] = ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : 'candidate_not_newer';
			if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship ) {
				$reason = 'candidate_invalid';
			}
			return null;
		}
		$previous                    = array( $status['candidate_tag'], $status['candidate_version'], $status['candidate_validation_code'], $status['relationship'] );
		$status['candidate_tag']     = $cached_tag;
		$status['candidate_version'] = $cached_ver;
		$status['relationship']      = $relationship;
		try {
			$fresh = $state['adapter']->inspect( $cached->release_identity(), $cached_tag );
			NativeTargetValidator::assert_descriptor_binding( $fresh, $this->state()['target_binding'] );
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) && 'release_unavailable' === $failure->release_code ) {
				list( $status['candidate_tag'], $status['candidate_version'], $status['candidate_validation_code'], $status['relationship'] ) = $previous;
				$evict_cached = true;
				return null;
			}
			if ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) ) {
				$status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_inspection_failed', $failure );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} elseif ( $failure instanceof InvalidArgumentException ) {
				$status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_inspection_failed' );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} else {
				$preserved                           = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$reason                              = $preserved ?? 'candidate_inspection_failed';
				$check_fault                         = NativeFailureCatalog::check_fault_from_throwable( $failure );
			}
			return null;
		}
		$candidate = array(
			'release_identity' => (string) $facts['release_identity'],
			'tag'              => $cached_tag,
			'version'          => $cached_ver,
		);
		$admitted  = $this->admit_candidate( $fresh, $candidate, $status, $reason );
		if ( true !== $admitted ) {
			if ( false === $admitted ) {
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_admission_rejected' );
				$check_fault = null;
			}
			return null;
		}
		$newest_rejection                    = null;
		$check_fault                         = null;
		$status['candidate_validation_code'] = null;
		$descriptor                          = $fresh;
		return $this->is_live( $status, $discovery_snapshot ) ? $fresh : null;
	}

	/**
	 * @param array{release_identity:string,tag:string,version:string} $candidate
	 * @param NativeStatus                                             $status
	 * @return bool|null True when admitted, false when another candidate may be tried, null when discovery must stop.
	 */
	private function admit_candidate( IdentityDescriptor $descriptor, array $candidate, array &$status, string &$reason ): ?bool {
		if ( ! $this->descriptor_admitted( $descriptor, $status ) ) {
			$reason                              = 'candidate_rejected';
			$status['candidate_validation_code'] = 'candidate_admission_rejected';
			return false;
		}
		$facts = $descriptor->to_array();
		if ( ! hash_equals( $candidate['release_identity'], $facts['release_identity'] ) || ! hash_equals( $candidate['tag'], $facts['tag'] ) || 0 !== ReleaseVersion::compare( $candidate['version'], $facts['version'] ) ) {
			$reason                              = 'candidate_descriptor_mismatch';
			$status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return null;
		}
		return true;
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	private function reusable_discovery( string $installed, array &$status, ?IdentityDescriptor &$descriptor, ?array &$discovery_snapshot ): ?IdentityDescriptor {
		if ( ! $this->is_live( $status, $discovery_snapshot ) || ! $this->native_discovery_reuse || ! is_array( $discovery_snapshot ) || $discovery_snapshot['installed'] !== $installed ) {
			return null;
		}
		$cached = $discovery_snapshot['descriptor'];
		if ( ! $this->descriptor_admitted( $cached, $status ) ) {
			$this->clear_discovery_snapshot( $status, $discovery_snapshot );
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
}
