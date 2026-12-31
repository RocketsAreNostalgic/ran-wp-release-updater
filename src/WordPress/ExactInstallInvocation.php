<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\WordPressUpgraderSupport;

/**
 * Request-local custody, validation, overlay execution, and completion evidence for one exact native upgrade.
 *
 * @internal
 * @phpstan-type ArchiveIdentity array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int}
 * @phpstan-type OwnedCopy array{artifact:TemporaryArtifact,identity:ArchiveIdentity,path:string,proof:ValidatedPackage,sha256:string,size:int}
 * @phpstan-type Finalization array{commit:string,host_completion:string,lease:string,archive_cleanup:string}
 */
final class ExactInstallInvocation {

	private ?IdentityDescriptor $descriptor = null;
	/** @var OwnedCopy|null */
	private ?array $archive               = null;
	private bool $download_consumed       = false;
	private bool $wordpress_started       = false;
	private bool $artifact_cleanup_failed = false;
	private bool $restore_executed        = false;
	private bool $restore_failed          = false;
	private bool $entered_maintenance     = false;
	private ?string $download_failure     = null;
	/** @var Finalization|null */
	private ?array $finalization = null;

	private function __construct(
		public readonly \Plugin_Upgrader|\Theme_Upgrader $upgrader,
		public readonly string $token,
		public readonly string $installed_version,
		private readonly \WP_Upgrader_Skin $skin
	) {}

	public static function create( string $target_type, string $token, string $installed_version ): self {
		if ( 'plugin' === $target_type ) {
			$skin     = new class() extends \Bulk_Plugin_Upgrader_Skin {
				public function flush_output(): void {
					// The operation buffers progress without flushing the caller's response.
				}
			};
			$upgrader = new \Plugin_Upgrader( $skin );
		} else {
			$skin     = new class() extends \Theme_Upgrader_Skin {
				public function feedback( $feedback, ...$args ): void {
					// The stock feedback method calls show_message(), which flushes every buffer.
					unset( $feedback, $args );
				}
			};
			$upgrader = new \Theme_Upgrader( $skin );
		}
		return new self( $upgrader, $token, $installed_version, $skin );
	}

	/** @return array{artifact_identity:string,artifact_sha256:string,installed_version:string}|null */
	public static function parse_confirmation( mixed $confirmation ): ?array {
		if ( ! is_array( $confirmation ) ) {
			return null;
		}
		$parsed = array();
		foreach ( array( 'artifact_identity', 'artifact_sha256', 'installed_version' ) as $key ) {
			if ( ! is_string( $confirmation[ $key ] ?? null ) || '' === $confirmation[ $key ] ) {
				return null;
			}
			$parsed[ $key ] = $confirmation[ $key ];
		}
		return $parsed;
	}

	/**
	 * Validates an inspected exact-install descriptor against requested release identity, host confirmation, and eligibility.
	 *
	 * @param array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmation
	 */
	public function validate_descriptor( IdentityDescriptor $descriptor, string $release_identity, string $tag, string $expected_version, bool $older_intended, array $confirmation ): ?string {
		$facts            = $descriptor->to_array();
		$this->descriptor = $descriptor;
		if ( $release_identity !== $facts['release_identity'] || $tag !== $facts['tag'] || 0 !== ReleaseVersion::compare( $expected_version, $facts['version'] ) ) {
			return 'candidate_descriptor_mismatch';
		}
		if (
			! hash_equals( $confirmation['artifact_identity'], $facts['artifact_identity'] )
			|| ( null !== $facts['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $facts['artifact_sha256'] ) )
		) {
			return 'confirmation_changed';
		}
		if ( ! $older_intended && ReleaseVersion::RELATIONSHIP_OLDER === ReleaseVersion::relationship( $facts['version'], $this->installed_version ) ) {
			return 'release_older';
		}
		return NativeTargetValidator::manual_eligible( $descriptor ) ? null : 'candidate_not_eligible';
	}

	/** Discards any held pre-acquired archive, recording cleanup failure on the invocation and returning false when discard fails. */
	public function discard_archive(): bool {
		$artifact = $this->take_pending_artifact();
		if ( null === $artifact ) {
			return true;
		}
		$clean                         = InstallAttempt::discard_artifact( $artifact );
		$this->artifact_cleanup_failed = $this->artifact_cleanup_failed || ! $clean;
		return $clean;
	}

	/**
	 * Overlays the exact offer onto Core's update transient for the duration of this upgrade and invokes run().
	 *
	 * @param array<string,mixed> $offer
	 * @param \Closure():bool     $is_live
	 */
	public function run_with_overlay( string $target_type, string $installed_identity, string $installed_directory, array $offer, \Closure $is_live ): mixed {
		$hook    = 'site_transient_' . ( 'plugin' === $target_type ? 'update_plugins' : 'update_themes' );
		$overlay = function ( mixed $current ) use ( $offer, $target_type, $installed_identity, $is_live ): mixed {
			if ( $this->download_consumed || doing_action( 'shutdown' ) || ! $is_live() ) {
				return $current;
			}
			$copy                                    = is_object( $current ) ? get_object_vars( $current ) : array();
			$copy['response']                        = is_array( $copy['response'] ?? null ) ? $copy['response'] : array();
			$copy['response'][ $installed_identity ] = 'plugin' === $target_type ? (object) $offer : $offer;
			return (object) $copy;
		};
		add_filter( $hook, $overlay, PHP_INT_MAX, 1 );
		try {
			return $this->run( $installed_identity, $installed_directory );
		} finally {
			remove_filter( $hook, $overlay, PHP_INT_MAX );
		}
	}

	/**
	 * Builds the closed exact-install report shape from the invocation's finalization evidence.
	 *
	 * @return array{status:string,code:string,version:?string,relationship:?string,finalization_pending:bool,finalization:?Finalization}
	 */
	public static function build_report( string $code, ?self $exact, bool $pending ): array {
		$version      = $exact?->descriptor?->to_array()['version'] ?? null;
		$finalization = $exact?->finalization;
		$code         = match ( true ) {
			'failed' === ( $finalization['archive_cleanup'] ?? null ) => 'cleanup_failed',
			'failed' === ( $finalization['host_completion'] ?? null ) => 'host_completion_failed',
			'failed' === ( $finalization['lease'] ?? null ) => 'lease_release_failed',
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

	public function run( string $identity, string $installed_directory ): mixed {
		$this->wordpress_started = true;
		$level                   = ob_get_level();
		$upgrader                = $this->upgrader;
		$target_type             = $upgrader instanceof \Plugin_Upgrader ? 'plugin' : 'theme';
		$theme_cache_args        = $upgrader instanceof \Theme_Upgrader ? WordPressUpgraderSupport::theme_cache_action_arguments() : null;
		$source_admitted         = false;
		$install_package_error   = null;
		$had_active_maintenance  = defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active();
		// Core's translation upgrader uses its own output-flushing skin. Leave its offers for a later update.
		$defer_translations = static fn (): bool => false;
		$observe_source     = function ( mixed $source, mixed $remote_source = null, mixed $calling_upgrader = null ) use ( $upgrader, &$source_admitted, $had_active_maintenance ): mixed {
			unset( $remote_source );
			if ( $calling_upgrader === $upgrader && ! ( $source instanceof \WP_Error ) ) {
				$source_admitted = true;
				if (
					! $had_active_maintenance
					&& ! ( defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active() )
					&& $upgrader instanceof \Theme_Upgrader
					&& function_exists( 'is_multisite' )
					&& is_multisite()
					&& method_exists( $upgrader, 'maintenance_mode' ) // @phpstan-ignore function.alreadyNarrowedType (Guard against minimal upgrader stubs.)
				) {
					$upgrader->maintenance_mode( true );
					$this->entered_maintenance = true;
				}
			}
			return $source;
		};
		$observe_result     = static function ( mixed $install_result, mixed $hook_extra = null ) use ( $target_type, $identity, &$install_package_error ): mixed {
			if (
				$install_result instanceof \WP_Error
				&& is_array( $hook_extra )
				&& ( $hook_extra[ $target_type ] ?? null ) === $identity
				&& ( ! array_key_exists( 'type', $hook_extra ) || $target_type === $hook_extra['type'] )
				&& ( ! array_key_exists( 'action', $hook_extra ) || 'update' === $hook_extra['action'] )
			) {
				$install_package_error = (string) $install_result->get_error_code();
			}
			return $install_result;
		};
		add_filter( 'async_update_translation', $defer_translations, PHP_INT_MAX, 0 );
		add_filter( 'upgrader_source_selection', $observe_source, PHP_INT_MAX, 3 );
		add_filter( 'upgrader_install_package_result', $observe_result, PHP_INT_MIN, 2 );
		$threw = false;
		ob_start();
		try {
			if ( $upgrader instanceof \Plugin_Upgrader ) {
				$results = $upgrader->bulk_upgrade( array( $identity ) );
				return is_array( $results ) && array( $identity ) === array_keys( $results ) ? $results[ $identity ] : false;
			}
			$upgrade = $upgrader->upgrade( $identity );
			return true === $upgrade ? $upgrader->result : $upgrade;
		} catch ( \Throwable $error ) {
			$threw = true;
			throw $error;
		} finally {
			remove_filter( 'async_update_translation', $defer_translations, PHP_INT_MAX );
			remove_filter( 'upgrader_source_selection', $observe_source, PHP_INT_MAX );
			remove_filter( 'upgrader_install_package_result', $observe_result, PHP_INT_MIN );
			$restore_scheduled = false !== has_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ) );
			$delete_scheduled  = false !== has_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ) );
			remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
			remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
			$backup_move_skipped = ! $source_admitted || in_array( $install_package_error, array( 'fs_no_content_dir', 'fs_temp_backup_mkdir', 'fs_temp_backup_move' ), true );
			if ( ! $backup_move_skipped ) {
				// @phpstan-ignore instanceof.alwaysTrue (Guard against minimal upgrader stubs that do not extend WP_Upgrader.)
				if ( $threw && ! $restore_scheduled && $upgrader instanceof \WP_Upgrader ) {
					$restored               = WordPressUpgraderSupport::restore_unscheduled_temp_backups( $upgrader, null, $installed_directory );
					$this->restore_failed   = $this->restore_failed || false === $restored;
					$this->restore_executed = $this->restore_executed || true === $restored;
				} elseif ( $restore_scheduled ) {
					$this->restore_executed = true;
					try {
						$this->restore_failed = $this->restore_failed || true !== $upgrader->restore_temp_backup() || ! WordPressUpgraderSupport::restored_directory_exists( $installed_directory );
					} catch ( \Throwable ) {
						$this->restore_failed = true;
					}
				}
				if ( $delete_scheduled && ! $this->restore_failed ) {
					try {
						$upgrader->delete_temp_backup();
					} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Do not mask the primary result if backup directory removal throws.
					}
				}
			}
			if ( method_exists( $upgrader, 'maintenance_mode' ) ) { // @phpstan-ignore function.alreadyNarrowedType (Guard against minimal upgrader stubs.)
				$maintenance_enable = match ( true ) {
					! $backup_move_skipped && $this->restore_failed => true,
					! $had_active_maintenance && ( ! $backup_move_skipped || $this->entered_maintenance || ( defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active() ) ) => false,
					default => null,
				};
				if ( null !== $maintenance_enable ) {
					if ( ! $maintenance_enable ) {
						$this->entered_maintenance = false;
					}
					try {
						$upgrader->maintenance_mode( $maintenance_enable );
					} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Do not mask the primary result if maintenance cleanup throws.
					}
				}
			}
			WordPressUpgraderSupport::cleanup_upgrader_hooks( $upgrader, $theme_cache_args );
			WordPressUpgraderSupport::clean_output_buffers( $level );
		}
	}

	/**
	 * Stages the pre-acquired validated archive copy until pre-download handoff or cleanup.
	 *
	 * @param OwnedCopy $owned
	 */
	public function stage_archive( array $owned ): void {
		$this->archive = $owned;
	}

	/** Releases staged archive ownership and returns any pending TemporaryArtifact for custody transfer or discard. */
	public function take_pending_artifact(): ?TemporaryArtifact {
		$artifact      = $this->archive['artifact'] ?? null;
		$this->archive = null;
		return $artifact;
	}

	/**
	 * Consumes the single-use exact download token for its owning upgrader.
	 *
	 * Returns false when the caller is not the owning upgrader or the token was already consumed,
	 * null when staged custody inputs are missing or the token mismatches, or the staged pair.
	 *
	 * @return array{0:IdentityDescriptor,1:OwnedCopy}|false|null
	 */
	public function consume_download( mixed $upgrader, string $package ): array|false|null {
		if ( $this->upgrader !== $upgrader || $this->download_consumed ) {
			return false;
		}
		$this->download_consumed = true;
		return null === $this->descriptor || null === $this->archive || ! hash_equals( $this->token, $package )
			? null : array( $this->descriptor, $this->archive );
	}

	/** Records the first exact-install failure code without letting later fallback errors overwrite it. */
	public function record_failure( string $code ): void {
		$this->download_failure ??= $code;
	}

	public function mark_artifact_cleanup_failed(): void {
		$this->artifact_cleanup_failed = true;
	}

	public function mark_restore_failed(): void {
		$this->restore_failed = true;
	}

	/** Returns false when rollback failed, true when rollback succeeded, or null when no rollback ran. */
	public function restore_state(): ?bool {
		return $this->restore_failed ? false : ( $this->restore_executed ? true : null );
	}

	public function entered_maintenance(): bool {
		return $this->entered_maintenance;
	}

	public function is_finalized(): bool {
		return null !== $this->finalization;
	}

	/** Evaluates post-run rollback and result-matching invariants, returning the failure code or null when ready to verify. */
	public function post_run_failure( mixed $result, bool $attempt_completed ): ?string {
		if ( null === $this->finalization && ( $this->restore_pending() || $this->restore_failed ) ) {
			return 'backup_restore_pending';
		}
		return $this->download_consumed && is_array( $result ) && $result === $this->upgrader->result && $attempt_completed
			? null : ( $this->download_failure ?? 'unverified_install_result' );
	}

	/** Combines archive discard status with prior pre-acquisition cleanup failures for non-verified outcomes. */
	public function archive_cleanup_clean( bool $discard_clean, string $candidate ): bool {
		return $discard_clean && ( 'verified_success' === $candidate || ! $this->artifact_cleanup_failed );
	}

	/** Records the closed finalization evidence once archive, lease, and host completion have settled. */
	public function record_finalization( string $candidate, bool $ready_to_commit, string $host, string $lease, bool $clean ): void {
		$this->finalization = array(
			'commit'          => 'verified_success' === $candidate ? 'completed' : ( $ready_to_commit ? 'failed' : 'not_attempted' ),
			'host_completion' => $host,
			'lease'           => $lease,
			'archive_cleanup' => $clean ? 'clean' : 'failed',
		);
	}

	/** @phpstan-impure The Core hook graph can change during filesystem cleanup. */
	public function restore_pending(): bool {
		return false !== has_action( 'shutdown', array( $this->upgrader, 'restore_temp_backup' ) );
	}

	public function uses_original_skin(): bool {
		return $this->upgrader->skin === $this->skin;
	}
}
