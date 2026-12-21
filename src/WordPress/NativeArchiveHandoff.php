<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\TargetWorkingCopy;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Owns archive acquisition/verification handoff, exact-install execution, pre-install staging gates, and pre-move temp-backup disarming.
 *
 * @internal
 * @phpstan-import-type OwnedCopy from ExactInstallInvocation
 * @phpstan-import-type Finalization from ExactInstallInvocation
 * @phpstan-import-type CheckFault from NativePackageUpdater
 * @phpstan-import-type NativeStatus from NativePackageUpdater
 * @phpstan-import-type LiveTargetState from NativePackageUpdater
 */
final class NativeArchiveHandoff {
	public const EXACT_TOKEN_PREFIX = 'ran-wp-release-updater:exact:v1:';

	private ?\WP_Upgrader $temp_backup_upgrader = null;
	/** @var list<array{upgrader:?\WP_Upgrader,backup:array<string,mixed>}> */
	private array $disarmed_temp_restores      = array();
	private bool $temp_backup_disarm_scheduled = false;

	/**
	 * @param \Closure():LiveTargetState                                                       $live_state
	 * @param \Closure():bool                                                                  $ensure_headers_loaded
	 * @param \Closure(bool):bool                                                              $acquire_mutation_lock
	 * @param \Closure(IdentityDescriptor):void                                                $start_native_attempt
	 * @param \Closure(mixed):void                                                             $observe_wordpress_error
	 * @param \Closure():void                                                                  $schedule_finalization
	 * @param \Closure():bool                                                                  $begin_native_mutation
	 * @param \Closure(mixed,array<string,mixed>):void                                         $admit_theme_error_bridge
	 * @param \Closure(IdentityDescriptor):bool                                                $verify_installed_package
	 * @param \Closure():void                                                                  $finalize_pending_install
	 * @param \Closure(bool,bool,bool):void                                                    $clear_pending
	 * @param \Closure():void                                                                  $disarm_exact_install
	 * @param \Closure(string,bool,?string,?string,?string,?CheckFault):mixed                  $fail_pending
	 * @param \Closure(string,bool,?string,?string,?string,?CheckFault,?string):mixed          $emit_failure
	 * @param \Closure(string,mixed,bool):mixed                                                $diagnose
	 * @param \Closure(\Throwable):bool                                                        $is_observer_error
	 * @param \Closure(string):void                                                            $report_cleanup_failure
	 * @param \Closure(IdentityDescriptor,?OwnedCopy&,?ExactInstallInvocation,?string&,?string&,?CheckFault&):?string $acquire_owned
	 */
	public function __construct(
		private string $installed_directory,
		private string $installed_identity,
		private string $update_uri,
		private string $policy,
		private OwnedArchiveStore $archive_store,
		private PendingInstallState $pending_install,
		private WordPressUpdaterLock $updater_lock,
		private ?\Closure $operation_guard,
		private ?\Closure $native_mutation_begin,
		private NativeOfferProjection $offer_projection,
		private NativeDiscoveryCoordinator $discovery,
		private \Closure $live_state,
		private \Closure $ensure_headers_loaded,
		private \Closure $acquire_mutation_lock,
		private \Closure $start_native_attempt,
		private \Closure $observe_wordpress_error,
		private \Closure $schedule_finalization,
		private \Closure $begin_native_mutation,
		private \Closure $admit_theme_error_bridge,
		private \Closure $verify_installed_package,
		private \Closure $finalize_pending_install,
		private \Closure $clear_pending,
		private \Closure $disarm_exact_install,
		private \Closure $fail_pending,
		private \Closure $emit_failure,
		private \Closure $diagnose,
		private \Closure $is_observer_error,
		private \Closure $report_cleanup_failure,
		private \Closure $acquire_owned
	) {}

	public function remember_upgrader( mixed $upgrader ): void {
		$this->temp_backup_upgrader = $upgrader instanceof \WP_Upgrader ? $upgrader : null;
	}

	public function reset_upgrader(): void {
		$this->temp_backup_upgrader = null;
	}

	public function has_disarmed_temp_restores(): bool {
		return array() !== $this->disarmed_temp_restores;
	}

	/** @phpstan-impure The updater lock row in wp_options may change between reads. */
	public function verify_mutation_lock( ?string $lock_token ): bool {
		if ( null !== $this->native_mutation_begin ) {
			return true;
		}
		return null !== $lock_token && $this->updater_lock->verify( $lock_token );
	}

	/**
	 * Records a failed native upgrade with a temp_backup spec so any unmoved entry in
	 * WP_Upgrader::$temp_restores is pruned before shutdown (genuine moves in $temp_backups are preserved).
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	public function maybe_disarm_pre_move_temp_backup( ?ExactInstallInvocation $exact_install, mixed $result, array $hook_extra, callable $shutdown_callback ): void {
		if ( null !== $exact_install || ! $result instanceof \WP_Error ) {
			return;
		}
		$backup = $hook_extra['temp_backup'] ?? null;
		if ( ! is_array( $backup ) || array() === $backup ) {
			return;
		}
		$this->disarmed_temp_restores[] = array(
			'upgrader' => $this->temp_backup_upgrader,
			'backup'   => $backup,
		);
		if ( ! $this->temp_backup_disarm_scheduled && function_exists( 'add_action' ) ) {
			add_action( 'shutdown', $shutdown_callback, 9, 0 );
			$this->temp_backup_disarm_scheduled = true;
		}
	}

	/** Prunes only disarmed pre-move entries from WP_Upgrader::$temp_restores, preserving any genuine post-move bulk restores. */
	public function prune_disarmed_temp_restores( callable $shutdown_callback, ?\WP_Upgrader $upgrader = null ): void {
		if ( array() === $this->disarmed_temp_restores ) {
			return;
		}
		$on_shutdown = function_exists( 'doing_action' ) && doing_action( 'shutdown' );
		$remaining   = array();
		$grouped     = array();
		$unscoped    = array();
		foreach ( $this->disarmed_temp_restores as $entry ) {
			$owner = $entry['upgrader'];
			if ( null !== $upgrader && null !== $owner && $owner !== $upgrader ) {
				$remaining[] = $entry;
				continue;
			}
			if ( $owner instanceof \WP_Upgrader ) {
				$id = spl_object_id( $owner );
				if ( ! isset( $grouped[ $id ] ) ) {
					$grouped[ $id ] = array(
						'upgrader' => $owner,
						'backups'  => array(),
					);
				}
				$grouped[ $id ]['backups'][] = $entry['backup'];
			} else {
				$unscoped[] = $entry['backup'];
			}
		}
		foreach ( $grouped as $group ) {
			self::prune_upgrader_temp_restores( $group['upgrader'], $group['backups'] );
		}
		if ( array() !== $unscoped ) {
			$candidates = null !== $upgrader ? array( $upgrader ) : self::shutdown_restore_upgraders();
			foreach ( $candidates as $candidate ) {
				self::prune_upgrader_temp_restores( $candidate, $unscoped );
			}
		}
		$this->disarmed_temp_restores = $on_shutdown ? array() : $remaining;
		if ( array() === $this->disarmed_temp_restores && $this->temp_backup_disarm_scheduled ) {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', $shutdown_callback, 9 );
			}
			$this->temp_backup_disarm_scheduled = false;
		}
	}

	/**
	 * @param OwnedCopy|null      $owned
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	public function acquire_owned_archive(
		IdentityDescriptor $descriptor,
		?array &$owned,
		?ExactInstallInvocation $exact = null,
		?string &$failure_reason = null,
		?string &$failure_detail = null,
		?array &$fault = null
	): ?string {
		$state               = $this->state();
		$artifact            = null;
		$failure_reason      = null;
		$failure_detail      = null;
		$fault               = null;
		$on_allocate         = null === $exact ? null : static function ( string $path, string $directory ) use ( $exact ): void {
			$exact->archive_location = array(
				'path'      => $path,
				'directory' => $directory,
			);
		};
		$failure             = 'acquisition_identity_invalid';
		$acquisition_failure = 'acquisition_failed';
		$cleanup_reported    = false;
		$inspected           = false;
		try {
			$artifact        = $state['adapter']->acquire( $descriptor );
			$observed_sha256 = $artifact->sha256();
			$observed_size   = $artifact->size();
			$artifact->inspect(
				function ( string $path ) use ( $descriptor, &$owned, $on_allocate, &$failure, &$failure_reason, $observed_sha256, $observed_size ): void {
					$owned = $this->validated_copy( $path, $descriptor, $on_allocate, $failure, $failure_reason, $observed_sha256, $observed_size );
				}
			);
			$inspected = true;
		} catch ( \Throwable $error ) {
			if ( ( $this->is_observer_error )( $error ) ) {
				if ( null !== $artifact ) {
					self::discard_artifact( $artifact );
				}
				throw $error;
			}
			if ( $error instanceof ReleaseFailure && 'failed' === $error->cleanup_status ) {
				if ( null !== $exact ) {
					$exact->artifact_cleanup_failed = true;
				}
				if ( null !== $artifact ) {
					self::discard_artifact( $artifact );
					$artifact = null;
				}
				( $this->report_cleanup_failure )( 'cleanup_failed' );
				$cleanup_reported = true;
			}
			if ( $error instanceof ReleaseFailure ) {
				$fault = NativeFailureCatalog::check_fault_from_throwable( $error );
				if ( in_array( $error->rejection_reason, array( 'download_digest_mismatch', 'download_size_mismatch' ), true ) ) {
					$acquisition_failure = $error->rejection_reason;
					$failure_reason      = $error->rejection_reason;
					$failure_detail      = $error->rejection_detail;
				} elseif ( null !== $error->rejection_reason ) {
					$failure_reason = $error->rejection_reason;
					$failure_detail = $error->rejection_detail;
				} else {
					$failure_reason = $fault['reason'];
					$failure_detail = $fault['detail'];
				}
			}
		}
		if ( null !== $artifact && ! self::discard_artifact( $artifact ) ) {
			if ( ! $inspected && null !== $exact ) {
				$exact->artifact_cleanup_failed = true;
			}
			if ( ! $cleanup_reported ) {
				( $this->report_cleanup_failure )( 'cleanup_failed' );
			}
		}
		return $inspected ? ( null === $owned ? $failure : null ) : $acquisition_failure;
	}

	/**
	 * Executes the confirmed exact-install filter contract.
	 *
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @return array{matched:false}|array{matched:true,code:string,exact:?ExactInstallInvocation}
	 */
	public function handle_exact_install(
		mixed $result,
		mixed $target_type,
		mixed $installed_identity,
		mixed $release_identity,
		mixed $tag,
		mixed $expected_version,
		mixed $older_intended,
		mixed $confirmation,
		array &$status,
		?array &$discovery_snapshot,
		?ExactInstallInvocation &$exact_install
	): array {
		$state = $this->state();
		if ( null !== $result || $target_type !== $state['target_type'] || $installed_identity !== $this->installed_identity || ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			return array( 'matched' => false );
		}
		if (
			! is_array( $confirmation )
			|| ! is_string( $confirmation['artifact_identity'] ?? null )
			|| '' === $confirmation['artifact_identity']
			|| ! is_string( $confirmation['artifact_sha256'] ?? null )
			|| '' === $confirmation['artifact_sha256']
			|| ! is_string( $confirmation['installed_version'] ?? null )
			|| '' === $confirmation['installed_version']
		) {
			return self::exact_outcome( 'confirmation_changed' );
		}
		/** @var array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmed */
		$confirmed = array(
			'artifact_identity' => $confirmation['artifact_identity'],
			'artifact_sha256'   => $confirmation['artifact_sha256'],
			'installed_version' => $confirmation['installed_version'],
		);
		$pre_error = match ( true ) {
			in_array( $this->policy, array( 'disabled', 'forced-off' ), true ) => 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off',
			null !== $exact_install || $state['native_beginning'] || null !== $state['native_owner'] || $this->pending_install->active() || doing_action( 'shutdown' ) => 'runtime_busy',
			! is_string( $release_identity ) || '' === $release_identity || ! is_string( $tag ) || '' === $tag || ! is_string( $expected_version ) || null === ReleaseVersion::normalize( $expected_version ) => 'invalid_release',
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			TargetWorkingCopy::is_working_copy( $this->installed_directory ) => 'target_is_working_copy',
			! ( $this->ensure_headers_loaded )() => $this->state()['header_failure_code'] ?? 'runtime_package_identity_invalid',
			default => null,
		};
		if ( null !== $pre_error ) {
			return self::exact_outcome( $pre_error );
		}
		$state     = $this->state();
		$installed = NativeTargetValidator::bound_package_version( $this->installed_directory, $state['target_type'], $this->installed_identity, NativeTargetValidator::loaded_headers( $state['headers'] ), $this->update_uri, $state['target_binding'], true );
		if ( $installed !== $confirmed['installed_version'] ) {
			return self::exact_outcome( 'confirmation_changed' );
		}
		if ( null === ReleaseVersion::normalize_header( $installed ) ) {
			return self::exact_outcome( 'runtime_package_identity_invalid' );
		}
		$is_plugin = 'plugin' === $state['target_type'];
		if ( $is_plugin ? ! class_exists( '\\Plugin_Upgrader' ) || ! class_exists( '\\Bulk_Plugin_Upgrader_Skin' ) : ! class_exists( '\\Theme_Upgrader' ) || ! class_exists( '\\Theme_Upgrader_Skin' ) ) {
			return self::exact_outcome( 'wordpress_unavailable' );
		}

		try {
			$exact = ExactInstallInvocation::create( $state['target_type'], self::EXACT_TOKEN_PREFIX . bin2hex( random_bytes( 32 ) ), $installed );
		} catch ( \Throwable ) {
			return self::exact_outcome( 'wordpress_unavailable' );
		}
		$exact_install      = $exact;
		$unwinding_observer = false;
		try {
			$code = $this->install_exact_release( $exact, $release_identity, $tag, $expected_version, true === $older_intended, $confirmed, $status, $discovery_snapshot );
		} catch ( \Throwable $error ) {
			if ( ( $this->is_observer_error )( $error ) ) {
				$unwinding_observer = true;
				throw $error;
			}
			$code = 'unexpected_failure';
		} finally {
			if ( $unwinding_observer ) {
				if ( null === $exact->finalization ) {
					( $this->clear_pending )( true, true, true );
				}
				( $this->disarm_exact_install )();
			} elseif ( ! $this->pending_install->active() ) {
				if ( $exact->lease_claimed && null === $exact->finalization ) {
					( $this->clear_pending )( true, false, false );
				}
				( $this->disarm_exact_install )();
			}
		}
		return self::exact_outcome( $code, $exact );
	}

	/**
	 * Handles the native and exact upgrader_pre_download handoff.
	 *
	 * @param array<string,mixed>                                        $hook_extra
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function pre_download(
		mixed $reply,
		string $package,
		mixed $upgrader,
		array $hook_extra,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?IdentityDescriptor &$attempt_descriptor,
		?array &$discovery_snapshot,
		bool &$queued_multi_run
	): mixed {
		$state = $this->state();
		if ( null !== $state['exact_install'] ) {
			return $this->exact_pre_download( $state['exact_install'], $reply, $package, $upgrader, $hook_extra, $status, $attempt_descriptor, $descriptor, $discovery_snapshot, $queued_multi_run );
		}
		$this->remember_upgrader( $upgrader );
		if ( str_starts_with( $package, self::EXACT_TOKEN_PREFIX ) ) {
			return ( $this->emit_failure )( 'unverified_pre_download', false, 'exact_token_unexpected', null, null, null, null );
		}
		// Every download attempt for this target consumes the authorisation; a later attempt needs a new one.
		$held = $this->offer_projection->consume_authorized_fingerprint();
		if ( in_array( $this->policy, array( 'disabled', 'forced-off' ), true ) ) {
			return $reply instanceof \WP_Error ? $reply : ( $this->emit_failure )( 'policy_blocked', false, 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off', null, null, null, null );
		}
		if ( $state['native_beginning'] || null !== $state['native_owner'] || ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			$fail_closed = null !== $this->operation_guard
				|| $state['native_beginning']
				|| null !== $state['native_owner']
				|| ( false === $reply && str_starts_with( $package, 'ran-wp-release-updater:' ) );
			return $fail_closed ? ( $reply instanceof \WP_Error ? $reply : ( $this->emit_failure )( 'runtime_liveness_lost', false, null, null, null, null, null ) ) : $reply;
		}
		$this->discovery->clear_discovery_snapshot( $status, $discovery_snapshot );
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $state['target_type'], $this->installed_identity ) ) {
			return false !== $reply && ! $reply instanceof \WP_Error ? ( $this->emit_failure )( 'unverified_pre_download_result', false, null, null, null, null, null ) : $reply;
		}
		$multi_run        = $queued_multi_run;
		$queued_multi_run = false;
		if ( false !== $reply && ! $reply instanceof \WP_Error ) {
			return ( $this->emit_failure )( 'unverified_pre_download_result', false, null, null, null, null, null );
		}
		( $this->clear_pending )( true, false, false );
		$working_copy = TargetWorkingCopy::is_working_copy( $this->installed_directory );
		if ( ! ( $this->ensure_headers_loaded )() ) {
			return $reply instanceof \WP_Error ? $reply : ( $this->emit_failure )( $working_copy ? 'target_is_working_copy' : ( $this->state()['header_failure_code'] ?? 'unverified_pre_download' ), false, null, null, null, null, null );
		}
		$state      = $this->state();
		$token      = UpdateTransientMetadataCache::parse_token( $package, $state['binding_hash'], $state['target_binding'] );
		$authorized = $token instanceof IdentityDescriptor && null !== $held && hash_equals( $held, $token->fingerprint_value() );
		$installed  = NativeTargetValidator::loaded_headers( $state['headers'] )['Version'];
		$pre_reason = match ( true ) {
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			! $token instanceof IdentityDescriptor => 'download_token_invalid',
			! $this->discovery->descriptor_admitted( $token, $status ) => 'descriptor_admission_rejected',
			! NativeTargetValidator::download_version_admitted( $token, $installed, $authorized ) => 'download_version_not_admitted',
			! NativeTargetValidator::manual_eligible( $token ) => 'candidate_not_eligible',
			default => null,
		};
		if ( null !== $pre_reason || ! $token instanceof IdentityDescriptor ) {
			return $reply instanceof \WP_Error ? $reply : ( $this->emit_failure )( $working_copy ? 'target_is_working_copy' : 'unverified_pre_download', false, $working_copy ? 'target_is_working_copy' : $pre_reason, null, null, null, null );
		}
		if ( ! ( $this->acquire_mutation_lock )( $multi_run ) ) {
			return $reply instanceof \WP_Error ? $reply : ( $this->emit_failure )( 'binding_fence_lost', false, null, null, null, null, null );
		}
		( $this->start_native_attempt )( $token );
		if ( $reply instanceof \WP_Error ) {
			( $this->observe_wordpress_error )( $reply );
			( $this->clear_pending )( true, false, false );
			return $reply;
		}
		if ( $working_copy ) {
			return ( $this->fail_pending )( 'target_is_working_copy', false, null, null, null, null );
		}
		$refresh_reason = null;
		$refresh_detail = null;
		$refresh_fault  = null;
		$fresh          = $this->refresh_download_binding( $token, $authorized, $status, $attempt_descriptor, $descriptor, $discovery_snapshot, $refresh_reason, $refresh_detail, $refresh_fault );
		if ( is_string( $fresh ) ) {
			return ( $this->fail_pending )( $fresh, false, $refresh_reason, $refresh_detail, null, $refresh_fault );
		}
		/** @var OwnedCopy|null $owned */
		$owned          = null;
		$acquire_reason = null;
		$acquire_detail = null;
		$acquire_fault  = null;
		try {
			$failure = ( $this->acquire_owned )( $fresh, $owned, null, $acquire_reason, $acquire_detail, $acquire_fault );
		} catch ( \Throwable $error ) {
			if ( is_array( $owned ) ) {
				$this->archive_store->remove( $owned['path'], $owned['directory'] );
			}
			( $this->clear_pending )( true, true, ( $this->is_observer_error )( $error ) );
			throw $error;
		}
		if ( null !== $failure || null === $owned ) {
			if ( is_array( $owned ) && is_string( $owned['path'] ?? null ) && is_string( $owned['directory'] ?? null ) ) {
				$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			}
			return ( $this->fail_pending )( $failure ?? 'acquisition_identity_invalid', false, $acquire_reason, $acquire_detail, null, $acquire_fault );
		}
		/** @var OwnedCopy $owned */
		$identity = $owned['identity'];
		if ( ! $this->verify_mutation_lock( $this->state()['lock_token'] ) || ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			return ( $this->fail_pending )( 'binding_fence_lost', false, null, null, null, null );
		}
		try {
			if ( ! $this->archive_store->same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] ) ) {
				throw new InvalidArgumentException( 'The owned archive identity changed.' );
			}
			$proof = $state['validator']->consume_receipt_proof( $owned['proof'], $fresh, $owned['sha256'], $owned['size'] );
		} catch ( \Throwable ) {
			$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			return ( $this->fail_pending )( 'acquisition_identity_invalid', false, null, null, null, null );
		}
		$this->pending_install->begin( $owned['path'], $owned['directory'], $identity, $proof, multi_run: $multi_run );
		( $this->schedule_finalization )();
		return $owned['path'];
	}

	/**
	 * Verifies owned archive custody immediately before WordPress unzips it.
	 *
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function pre_unzip_file( mixed $pre, string $file, array &$status, ?IdentityDescriptor $descriptor, ?array &$discovery_snapshot ): mixed {
		if ( ! $this->pending_install->active() || ! is_string( $this->pending_install->archive() ) || ! hash_equals( $this->pending_install->archive(), $file ) ) {
			return $pre;
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			return ( $this->fail_pending )( 'runtime_liveness_lost', false, null, null, null, null );
		}
		$proof = $this->pending_install->archive_proof();
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->verify_mutation_lock( $this->state()['lock_token'] )
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->discovery->descriptor_admitted( $descriptor, $status )
			|| ! is_array( $this->pending_install->archive_identity() )
			|| ! is_array( $proof )
			|| ! $this->archive_store->verify_digest_and_stat( $file, $descriptor, $this->pending_install->archive_identity(), $proof['sha256'], $proof['size'] )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
		) {
			return ( $this->fail_pending )( 'archive_changed_before_extraction', false, null, null, null, null );
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) || ! $this->pending_install->admit_extraction() ) {
			return ( $this->fail_pending )( 'archive_changed_before_extraction', false, null, null, null, null );
		}
		return $pre;
	}

	/**
	 * Verifies staged package metadata and transitions into native mutation ownership on upgrader_source_selection.
	 *
	 * @param array<string,mixed>                                        $hook_extra
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function source_selection(
		mixed $source,
		mixed $upgrader,
		array $hook_extra,
		array &$status,
		?IdentityDescriptor $descriptor,
		?array &$discovery_snapshot,
		?\WP_Error &$preserved_incoming_error
	): mixed {
		$state = $this->state();
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $state['target_type'], $this->installed_identity ) ) {
			return $source;
		}
		if ( null === $state['exact_install'] && $upgrader instanceof \WP_Upgrader ) {
			$this->remember_upgrader( $upgrader );
		}
		( $this->observe_wordpress_error )( $source );
		if ( $source instanceof \WP_Error ) {
			( $this->clear_pending )( true, false, false );
			$preserved_incoming_error = $source;
			return $source;
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			if ( null === $this->operation_guard && ! $this->pending_install->active() ) {
				return $source;
			}
			return ( $this->fail_pending )( 'runtime_liveness_lost', false, null, null, null, null );
		}
		$loaded_headers = NativeTargetValidator::loaded_headers( $state['headers'] );
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock( $state['lock_token'] )
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->discovery->descriptor_admitted( $descriptor, $status )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
			|| ! is_string( $source )
			|| ! NativeTargetValidator::matches_staged_metadata( $source, (string) $descriptor->to_array()['version'], $state['target_type'], $this->installed_identity, $loaded_headers, $this->update_uri, $state['target_binding'] )
		) {
			return ( $this->fail_pending )( 'staged_package_identity_invalid', false, null, null, null, null );
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) || ! $this->discovery->descriptor_admitted( $descriptor, $status ) ) {
			return ( $this->fail_pending )( 'runtime_liveness_lost', false, null, null, null, null );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			return ( $this->fail_pending )( 'target_is_working_copy', false, null, null, null, null );
		}
		if ( ! $this->pending_install->verify_staging() ) {
			return ( $this->fail_pending )( 'staged_package_identity_invalid', false, null, null, null, null );
		}
		$had_native_owner = null !== $this->state()['native_owner'];
		if ( ! ( $this->begin_native_mutation )() ) {
			$after = $this->state();
			return ( $this->fail_pending )( 'runtime_liveness_lost', ! $had_native_owner && ( null !== $after['native_owner'] || null !== $after['exact_install'] ), null, null, null, null );
		}
		$exact = $this->state()['exact_install'];
		if ( null !== $exact && NativeTargetValidator::bound_package_version( $this->installed_directory, $state['target_type'], $this->installed_identity, $loaded_headers, $this->update_uri, $state['target_binding'], true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return ( $this->fail_pending )( 'confirmation_changed', true, null, null, null, null );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			if ( null !== $exact ) {
				$exact->download_failure = 'target_is_working_copy';
			}
			( $this->diagnose )( 'target_is_working_copy', null, true );
			( $this->clear_pending )( true, true, false );
			return ( $this->emit_failure )( 'target_is_working_copy', true, null, null, null, null, null );
		}
		( $this->admit_theme_error_bridge )( $upgrader, $hook_extra );
		return $source;
	}

	/**
	 * Verifies extraction custody and working-copy/exact confirmation invariants on upgrader_pre_install.
	 *
	 * @param array<string,mixed>                                        $hook_extra
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function pre_install(
		mixed $response,
		array $hook_extra,
		array &$status,
		?IdentityDescriptor $descriptor,
		?array &$discovery_snapshot,
		?\WP_Error &$preserved_incoming_error
	): mixed {
		$state = $this->state();
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $state['target_type'], $this->installed_identity ) ) {
			return $response;
		}
		( $this->observe_wordpress_error )( $response );
		if ( $response instanceof \WP_Error ) {
			( $this->clear_pending )( true, false, false );
			$preserved_incoming_error = $response;
			return $response;
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			if ( null === $this->operation_guard && ! $this->pending_install->active() ) {
				return $response;
			}
			return ( $this->fail_pending )( 'runtime_liveness_lost', false, null, null, null, null );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			return ( $this->fail_pending )( 'target_is_working_copy', false, null, null, null, null );
		}
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock( $this->state()['lock_token'] )
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->discovery->descriptor_admitted( $descriptor, $status )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
		) {
			return ( $this->fail_pending )( 'unverified_pre_install', false, null, null, null, null );
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			return ( $this->fail_pending )( 'runtime_liveness_lost', false, null, null, null, null );
		}
		$exact = $this->state()['exact_install'];
		if ( null !== $exact && NativeTargetValidator::bound_package_version( $this->installed_directory, $state['target_type'], $this->installed_identity, NativeTargetValidator::loaded_headers( $state['headers'] ), $this->update_uri, $state['target_binding'], true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return ( $this->fail_pending )( 'confirmation_changed', false, null, null, null, null );
		}
		return $response;
	}

	/** @return array{status:string,code:string,version:?string,relationship:?string,finalization_pending:bool,finalization:?Finalization} */
	public static function exact_report( string $code, ?ExactInstallInvocation $exact, ?ExactInstallInvocation $active_exact ): array {
		$version      = $exact?->descriptor?->to_array()['version'] ?? null;
		$finalization = $exact?->finalization;
		$pending      = null !== $exact && $exact === $active_exact;
		$code         = match ( true ) {
			'failed' === ( $finalization['archive_cleanup'] ?? null ) => 'cleanup_failed',
			'failed' === ( $finalization['host_completion'] ?? null ) => 'host_completion_failed',
			'failed' === ( $finalization['lease'] ?? null )            => 'lease_release_failed',
			'update_completed' === $code && 'completed' !== ( $finalization['commit'] ?? null ) => 'install_commit_failed',
			default => $code,
		};
		return array(
			'status'               => 'update_completed' === $code ? 'installed' : ( $pending ? 'pending' : ( $exact?->wordpress_started ? 'failed' : 'refused' ) ),
			'code'                 => $code,
			'version'              => $version,
			'relationship'         => null === $version || null === $exact ? null : ReleaseVersion::relationship( $version, $exact->installed_version ),
			'finalization_pending' => $pending,
			'finalization'         => $finalization,
		);
	}

	/**
	 * @phpstan-impure Reads current mutable state from the owning updater.
	 * @return LiveTargetState
	 */
	private function state(): array {
		return ( $this->live_state )();
	}

	/** @return array{matched:true,code:string,exact:?ExactInstallInvocation} */
	private static function exact_outcome( string $code, ?ExactInstallInvocation $exact = null ): array {
		return array(
			'matched' => true,
			'code'    => $code,
			'exact'   => $exact,
		);
	}

	/**
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 * @param CheckFault|null                                            $fault
	 * @param-out CheckFault|null                                        $fault
	 */
	private function refresh_download_binding(
		IdentityDescriptor $token,
		bool $authorized,
		array &$status,
		?IdentityDescriptor &$attempt_descriptor,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		?string &$reason = null,
		?string &$detail = null,
		?array &$fault = null
	): IdentityDescriptor|string {
		$state  = $this->state();
		$reason = null;
		$detail = null;
		$fault  = null;
		try {
			$fresh = $state['adapter']->inspect( $token->release_identity(), (string) $token->to_array()['tag'] );
			NativeTargetValidator::assert_descriptor_binding( $fresh, $state['target_binding'] );
		} catch ( ReleaseFailure $failure ) {
			$fault = NativeFailureCatalog::check_fault_from_throwable( $failure );
			if ( null !== $failure->rejection_reason ) {
				$reason = $failure->rejection_reason;
				$detail = $failure->rejection_detail;
			} else {
				$reason = $fault['reason'];
				$detail = $fault['detail'];
			}
			if ( ! $authorized && NativeFailureCatalog::can_reject_candidate( $failure ) ) {
				return 'release_changed';
			}
			return 'acquisition_failed';
		} catch ( \Throwable ) {
			$reason = 'operation_failed';
			return 'acquisition_failed';
		}
		if ( $attempt_descriptor !== $token || ! $this->verify_mutation_lock( $this->state()['lock_token'] ) ) {
			$reason = 'binding_fence_lost';
			return 'binding_fence_lost';
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			$reason = 'runtime_liveness_lost';
			return 'unverified_pre_download';
		}
		if ( ! $this->discovery->descriptor_admitted( $fresh, $status ) ) {
			$reason = 'descriptor_admission_rejected';
			return 'unverified_pre_download';
		}
		if ( ! NativeTargetValidator::download_version_admitted( $fresh, NativeTargetValidator::loaded_headers( $state['headers'] )['Version'], $authorized ) ) {
			$reason = 'download_version_not_admitted';
			return 'unverified_pre_download';
		}
		if ( ! hash_equals( $token->fingerprint_value(), $fresh->fingerprint_value() ) ) {
			$reason = 'release_changed';
			return 'release_changed';
		}
		$descriptor = $fresh;
		return $fresh;
	}

	/**
	 * @param array<string,mixed>                                        $hook_extra
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	private function exact_pre_download(
		ExactInstallInvocation $exact,
		mixed $reply,
		string $package,
		mixed $upgrader,
		array $hook_extra,
		array &$status,
		?IdentityDescriptor &$attempt_descriptor,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot,
		bool &$queued_multi_run
	): mixed {
		if ( $exact->upgrader !== $upgrader || $exact->download_consumed ) {
			return ( $this->emit_failure )( 'unverified_pre_download', false, null, null, null, null, null );
		}
		$exact->download_consumed = true;
		$state                    = $this->state();
		$token                    = $exact->descriptor;
		$owned                    = $exact->archive;
		$identity                 = $exact->archive_identity;
		if ( null === $token || null === $owned || null === $identity || ! hash_equals( $exact->token, $package ) || ! NativeTargetValidator::matches_operation( $hook_extra, $state['target_type'], $this->installed_identity ) ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		( $this->start_native_attempt )( $token );
		if ( $reply instanceof \WP_Error ) {
			( $this->observe_wordpress_error )( $reply );
			return $reply;
		}
		if ( false !== $reply || ! SelectedRuntimeState::direct_filesystem_available() ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			return $this->exact_download_failure( $exact, 'target_is_working_copy' );
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) || ! $this->verify_mutation_lock( $this->state()['lock_token'] ) ) {
			return $this->exact_download_failure( $exact, 'binding_fence_lost' );
		}
		$refresh_reason = null;
		$refresh_detail = null;
		$refresh_fault  = null;
		$fresh          = $this->refresh_download_binding( $token, true, $status, $attempt_descriptor, $descriptor, $discovery_snapshot, $refresh_reason, $refresh_detail, $refresh_fault );
		if ( is_string( $fresh ) ) {
			return $this->exact_download_failure( $exact, $fresh, $refresh_reason, $refresh_detail, $refresh_fault );
		}
		if ( NativeTargetValidator::bound_package_version( $this->installed_directory, $state['target_type'], $this->installed_identity, NativeTargetValidator::loaded_headers( $state['headers'] ), $this->update_uri, $state['target_binding'], true ) !== $exact->installed_version ) {
			return $this->exact_download_failure( $exact, 'confirmation_changed' );
		}
		if ( ! $this->verify_mutation_lock( $this->state()['lock_token'] ) || ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
			return $this->exact_download_failure( $exact, 'binding_fence_lost' );
		}
		if ( ! $this->archive_store->same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] ) ) {
			return $this->exact_download_failure( $exact, 'acquisition_identity_invalid' );
		}
		try {
			$proof = $state['validator']->consume_receipt_proof( $owned['proof'], $fresh, $owned['sha256'], $owned['size'] );
		} catch ( \Throwable ) {
			return $this->exact_download_failure( $exact, 'acquisition_identity_invalid' );
		}
		$this->pending_install->begin( $owned['path'], $owned['directory'], $identity, $proof, multi_run: $upgrader instanceof \Plugin_Upgrader );
		$exact->archive          = null;
		$exact->archive_location = null;
		$exact->archive_identity = null;
		$queued_multi_run        = false;
		return $owned['path'];
	}

	/**
	 * @param array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmation
	 * @param NativeStatus                                                                    $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null                      $discovery_snapshot
	 */
	private function install_exact_release(
		ExactInstallInvocation $exact,
		string $release_identity,
		string $tag,
		string $expected_version,
		bool $older_intended,
		array $confirmation,
		array &$status,
		?array &$discovery_snapshot
	): string {
		$state = $this->state();
		$this->discovery->begin_operation( $state['target_type'] );
		if ( ! ( $this->acquire_mutation_lock )( false ) ) {
			return 'binding_fence_lost';
		}
		$exact->lease_claimed = true;
		( $this->schedule_finalization )();
		try {
			$descriptor = $state['adapter']->inspect( $release_identity, $tag );
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $state['target_binding'] );
		} catch ( ReleaseFailure $failure ) {
			return 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable';
		} catch ( \Throwable ) {
			return 'release_unavailable';
		}
		$facts             = $descriptor->to_array();
		$exact->descriptor = $descriptor;
		if ( $release_identity !== $facts['release_identity'] || $tag !== $facts['tag'] || 0 !== ReleaseVersion::compare( $expected_version, $facts['version'] ) ) {
			return 'candidate_descriptor_mismatch';
		}
		if (
			! hash_equals( $confirmation['artifact_identity'], $facts['artifact_identity'] )
			|| ( null !== $facts['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $facts['artifact_sha256'] ) )
		) {
			return 'confirmation_changed';
		}
		$relationship = ReleaseVersion::relationship( $facts['version'], $exact->installed_version );
		if ( ! $older_intended && ReleaseVersion::RELATIONSHIP_OLDER === $relationship ) {
			return 'release_older';
		}
		if ( ! NativeTargetValidator::manual_eligible( $descriptor ) || ! $this->discovery->descriptor_admitted( $descriptor, $status ) ) {
			return 'candidate_not_eligible';
		}
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) || ! $this->verify_mutation_lock( $this->state()['lock_token'] ) ) {
			return 'binding_fence_lost';
		}
		$failure = $this->acquire_owned_archive( $descriptor, $exact->archive, $exact );
		if ( null !== $failure || null === $exact->archive ) {
			return $failure ?? 'acquisition_identity_invalid';
		}
		if ( null === $facts['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $exact->archive['sha256'] ) ) {
			$cleanup_failed          = ! $this->archive_store->remove( $exact->archive['path'], $exact->archive['directory'] );
			$exact->archive          = null;
			$exact->archive_location = null;
			if ( $cleanup_failed ) {
				$exact->artifact_cleanup_failed = true;
				( $this->report_cleanup_failure )( 'cleanup_failed' );
			}
			return 'confirmation_changed';
		}
		$exact->archive_identity = $exact->archive['identity'];
		if ( ! $this->discovery->is_live( $status, $discovery_snapshot ) || ! $this->discovery->descriptor_admitted( $descriptor, $status ) || ! $this->verify_mutation_lock( $this->state()['lock_token'] ) ) {
			return 'binding_fence_lost';
		}

		$loaded_headers = NativeTargetValidator::loaded_headers( $state['headers'] );
		$offer          = $this->offer_projection->offer_entry(
			$descriptor,
			$exact->token,
			false,
			$state['target_type'],
			$state['binding_hash'],
			$this->offer_projection->candidate_headers_for( $descriptor, $loaded_headers )
		);
		$result         = $this->run_exact_upgrade( $exact, $offer + array( 'new_version' => $facts['version'] ), $state['target_type'], $status, $discovery_snapshot );
		if ( null === $exact->finalization && $exact->restore_pending() ) {
			return 'backup_restore_pending';
		}
		if (
			! $exact->download_consumed
			|| ! $this->pending_install->completion_observed()
			|| ! is_array( $result )
			|| $result !== $exact->upgrader->result
			|| $result !== $this->pending_install->install_result()
		) {
			return $exact->download_failure ?? 'unverified_install_result';
		}
		try {
			$installed_verified = ( $this->verify_installed_package )( $descriptor );
		} catch ( \Throwable ) {
			$installed_verified = false;
		}
		if ( ! $installed_verified ) {
			return 'unverified_install_result';
		}
		$exact->ready_to_commit = true;
		( $this->finalize_pending_install )();
		return 'update_completed';
	}

	/**
	 * @param array<string,mixed>                                        $offer
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	private function run_exact_upgrade( ExactInstallInvocation $exact, array $offer, string $target_type, array &$status, ?array &$discovery_snapshot ): mixed {
		$transient = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$hook      = 'site_transient_' . $transient;
		$overlay   = function ( mixed $current ) use ( $exact, $offer, $target_type, &$status, &$discovery_snapshot ): mixed {
			if ( $exact->download_consumed || doing_action( 'shutdown' ) || ! $this->discovery->is_live( $status, $discovery_snapshot ) ) {
				return $current;
			}
			$copy             = is_object( $current ) ? get_object_vars( $current ) : array();
			$copy['response'] = is_array( $copy['response'] ?? null ) ? $copy['response'] : array();
			$copy['response'][ $this->installed_identity ] = 'plugin' === $target_type ? (object) $offer : $offer;
			return (object) $copy;
		};
		$this->offer_projection->clear_authorized_offer();
		add_filter( $hook, $overlay, PHP_INT_MAX, 1 );
		try {
			return $exact->run( $this->installed_identity );
		} finally {
			remove_filter( $hook, $overlay, PHP_INT_MAX );
		}
	}

	/** @param CheckFault|null $fault */
	private function exact_download_failure( ExactInstallInvocation $exact, string $code, ?string $reason = null, ?string $detail = null, ?array $fault = null ): mixed {
		$exact->download_failure = $code;
		return ( $this->emit_failure )( $code, true, $reason, $detail, null, $fault, null );
	}

	/**
	 * @param (\Closure(string,string): void)|null $on_allocate
	 * @return OwnedCopy|null
	 */
	private function validated_copy(
		string $path,
		IdentityDescriptor $descriptor,
		?\Closure $on_allocate,
		string &$failure,
		?string &$failure_reason = null,
		?string $observed_sha256 = null,
		?int $observed_size = null
	): ?array {
		$state          = $this->state();
		$failure_reason = null;
		try {
			$proof = $state['validator']->validate( $descriptor, $state['archive_policy'], $path, $observed_sha256, $observed_size );
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! $proof->is_valid() ) {
			$failure        = $proof->code();
			$failure_reason = $proof->reason() ?? $proof->code();
			return null;
		}
		$snapshot      = $proof->to_array();
		$verified_hash = is_string( $snapshot['sha256'] ?? null ) ? $snapshot['sha256'] : $observed_sha256;
		$verified_size = is_int( $snapshot['size'] ?? null ) ? $snapshot['size'] : $observed_size;
		if ( ! is_string( $verified_hash ) || ! is_int( $verified_size ) ) {
			return null;
		}
		$this->offer_projection->remember_candidate_headers( $descriptor, $proof, NativeTargetValidator::loaded_headers( $state['headers'] ) );
		$copy_failure        = null;
		$copy_reason         = null;
		$copy_cleanup_failed = false;
		$copy                = $this->archive_store->copy( $path, $descriptor, $on_allocate, $copy_failure, $copy_reason, $copy_cleanup_failed, $verified_hash, $verified_size );
		if ( $copy_cleanup_failed ) {
			( $this->report_cleanup_failure )( 'cleanup_failed' );
		}
		if ( null === $copy ) {
			if ( is_string( $copy_failure ) ) {
				$failure = $copy_failure;
			}
			if ( is_string( $copy_reason ) ) {
				$failure_reason = $copy_reason;
			}
			return null;
		}
		return array_merge(
			$copy,
			array(
				'proof'  => $proof,
				'sha256' => $verified_hash,
				'size'   => $verified_size,
			)
		);
	}

	private function remove_owned_copy_or_report( string $path, string $directory ): void {
		if ( ! $this->archive_store->remove( $path, $directory ) ) {
			try {
				( $this->report_cleanup_failure )( 'cleanup_failed' );
			} catch ( \Throwable $error ) {
				( $this->clear_pending )( true, false, true );
				throw $error;
			}
		}
	}

	public static function discard_artifact( TemporaryArtifact $artifact ): bool {
		try {
			return $artifact->discard() || $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Removes disarmed backup specs from a single WP_Upgrader instance unless Core actually moved them into $temp_backups.
	 *
	 * @param list<array<string,mixed>> $disarmed_backups
	 */
	private static function prune_upgrader_temp_restores( \WP_Upgrader $upgrader, array $disarmed_backups ): void {
		try {
			$restores_property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_restores' );
			$backups_property  = new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' );
		} catch ( \ReflectionException ) {
			return;
		}
		$temp_restores = $restores_property->getValue( $upgrader );
		$temp_backups  = $backups_property->getValue( $upgrader );
		if ( ! is_array( $temp_restores ) || ! is_array( $temp_backups ) ) {
			return;
		}
		$kept    = array();
		$changed = false;
		foreach ( $temp_restores as $restore ) {
			$should_prune = is_array( $restore )
				&& in_array( $restore, $disarmed_backups, true )
				&& ! in_array( $restore, $temp_backups, true );
			if ( $should_prune ) {
				$changed = true;
				continue;
			}
			$kept[] = $restore;
		}
		if ( ! $changed ) {
			return;
		}
		$restores_property->setValue( $upgrader, $kept );
		if ( array() === $kept && function_exists( 'remove_action' ) ) {
			remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
			if ( array() === $temp_backups ) {
				remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
			}
		}
	}

	/** @return list<\WP_Upgrader> */
	private static function shutdown_restore_upgraders(): array {
		$hook = $GLOBALS['wp_filter']['shutdown'] ?? null;
		if ( ! is_object( $hook ) || ! property_exists( $hook, 'callbacks' ) || ! is_array( $hook->callbacks ) ) {
			return array();
		}
		$priority_callbacks = $hook->callbacks[10] ?? null;
		if ( ! is_array( $priority_callbacks ) ) {
			return array();
		}
		$upgraders = array();
		$seen      = array();
		foreach ( $priority_callbacks as $entry ) {
			$callback = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
			if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof \WP_Upgrader && 'restore_temp_backup' === ( $callback[1] ?? null ) ) {
				$id = spl_object_id( $callback[0] );
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$upgraders[] = $callback[0];
				}
			}
		}
		return $upgraders;
	}
}
