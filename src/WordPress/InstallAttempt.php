<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Request-local state container for one admitted native or exact package install attempt.
 *
 * Holds archive custody (zero-copy TemporaryArtifact), lock ownership, theme error-bridge
 * state, and pre-move temp-backup disarm records with zero callbacks back to the updater.
 *
 * @internal
 * @phpstan-type ArchiveIdentity array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int}
 * @phpstan-type ArchiveProof array{descriptor_fingerprint:string,sha256:string,size:int,update_uri:string}
 * @phpstan-type AttemptOutcome array{outcome:string,source:string,wordpress_code:string|null}
 */
final class InstallAttempt {

	private bool $active                 = false;
	private bool $extraction_admitted    = false;
	private bool $staging_verified       = false;
	private ?TemporaryArtifact $artifact = null;
	private ?string $archive             = null;
	/** @var ArchiveIdentity|null */
	private ?array $archive_identity = null;
	/** @var ArchiveProof|null */
	private ?array $archive_proof         = null;
	private bool $install_result_captured = false;
	private mixed $install_result         = null;
	private bool $completion_observed     = false;
	private bool $multi_run               = false;

	public ?string $lock_token              = null;
	public bool $lock_owned                 = false;
	public bool $lock_multi_run             = false;
	public bool $lock_deferred_to_shutdown  = false;
	public bool $queued_multi_run           = false;
	public bool $shutdown_scheduled         = false;
	public ?string $native_owner            = null;
	public bool $native_beginning           = false;
	public bool $finalizing                 = false;
	public string $native_outcome           = 'uncertain';
	public ?\Theme_Upgrader $theme_upgrader = null;
	public ?\WP_Error $theme_original_error = null;
	public ?\WP_Error $theme_outgoing_error = null;
	public ?\WP_Error $preserved_error      = null;
	public ?IdentityDescriptor $descriptor  = null;
	/** @var AttemptOutcome|null */
	public ?array $outcome                = null;
	public ?ExactInstallInvocation $exact = null;
	public ?\WP_Upgrader $backup_upgrader = null;
	/** @var array<string,mixed>|null */
	public ?array $pending_temp_backup = null;
	/** @var list<array{upgrader:?\WP_Upgrader,backup:array<string,mixed>}> */
	public array $disarmed_temp_restores      = array();
	public bool $temp_backup_disarm_scheduled = false;
	public bool $crash_guard_scheduled        = false;

	/**
	 * @param ArchiveIdentity $identity
	 * @param ArchiveProof    $archive_proof
	 */
	public function begin( TemporaryArtifact $artifact, string $archive, array $identity, array $archive_proof, bool $multi_run ): void {
		$this->clear_pending();
		$this->active           = true;
		$this->artifact         = $artifact;
		$this->archive          = $archive;
		$this->archive_identity = $identity;
		$this->archive_proof    = $archive_proof;
		$this->multi_run        = $multi_run;
	}

	public function clear_pending(): void {
		$this->active                  = false;
		$this->extraction_admitted     = false;
		$this->staging_verified        = false;
		$this->artifact                = null;
		$this->archive                 = null;
		$this->archive_identity        = null;
		$this->archive_proof           = null;
		$this->install_result_captured = false;
		$this->install_result          = null;
		$this->completion_observed     = false;
		$this->multi_run               = false;
	}

	public function reset_attempt_state( bool $release_lock ): void {
		$this->clear_pending();
		$this->pending_temp_backup = null;
		$this->descriptor          = null;
		$this->outcome             = null;
		$this->native_owner        = null;
		$this->native_outcome      = 'uncertain';
		if ( $release_lock ) {
			$this->lock_token                = null;
			$this->lock_owned                = false;
			$this->lock_multi_run            = false;
			$this->lock_deferred_to_shutdown = false;
		}
	}

	public function is_busy(): bool {
		return null !== $this->exact || $this->native_beginning || null !== $this->native_owner || $this->active;
	}

	public function is_busy_for_refresh(): bool {
		return null !== $this->exact || $this->native_beginning || null !== $this->native_owner || $this->lock_deferred_to_shutdown;
	}

	public function start( IdentityDescriptor $descriptor ): void {
		$this->descriptor = $descriptor;
		$this->outcome    = array(
			'outcome'        => 'uncertain',
			'source'         => 'release_updater',
			'wordpress_code' => null,
		);
	}

	public function observe_wordpress_error( mixed $result ): void {
		if ( null === $this->outcome || ! $result instanceof \WP_Error || NativeTargetValidator::is_owned_wp_error( $result ) ) {
			return;
		}
		$this->outcome = array(
			'outcome'        => 'unverified_install_result',
			'source'         => 'wordpress',
			'wordpress_code' => RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() ),
		);
	}

	public function record_failure_code( string $code ): void {
		if (
			null !== $this->outcome
			&& 'release_updater' === $this->outcome['source']
			&& RequestProtocolValidator::is_native_failure_code( $code )
			&& ( 'outcome_uncertain' !== $code || 'uncertain' === $this->outcome['outcome'] )
		) {
			$this->outcome['outcome'] = 'outcome_uncertain' === $code ? 'uncertain' : $code;
		}
	}

	/** @return array{outcome:string,source:string,wordpress_code:string|null,release_identity:string,version:string,last_observed_step:string|null,recorded_at:int}|null */
	public function build_outcome_record(): ?array {
		if ( null === $this->descriptor || null === $this->outcome ) {
			return null;
		}
		return array_merge(
			$this->outcome,
			array(
				'release_identity'   => $this->descriptor->release_identity(),
				'version'            => (string) $this->descriptor->to_array()['version'],
				'last_observed_step' => $this->last_observed_step(),
				'recorded_at'        => time(),
			)
		);
	}

	public function active(): bool {
		return $this->active;
	}
	public function artifact(): ?TemporaryArtifact {
		return $this->artifact;
	}
	public function archive(): ?string {
		return $this->archive;
	}
	/** @return ArchiveIdentity|null */
	public function archive_identity(): ?array {
		return $this->archive_identity;
	}
	/** @return ArchiveProof|null */
	public function archive_proof(): ?array {
		return $this->archive_proof;
	}
	public function extraction_admitted(): bool {
		return $this->extraction_admitted;
	}
	public function staging_verified(): bool {
		return $this->staging_verified;
	}
	public function install_result_captured(): bool {
		return $this->install_result_captured;
	}
	public function install_result(): mixed {
		return $this->install_result;
	}
	public function completion_observed(): bool {
		return $this->completion_observed;
	}
	public function multi_run(): bool {
		return $this->multi_run;
	}

	public function matches_descriptor( IdentityDescriptor $descriptor ): bool {
		if ( null === $this->archive_proof ) {
			return false;
		}
		$facts = $descriptor->to_array();
		return hash_equals( $this->archive_proof['descriptor_fingerprint'], $descriptor->fingerprint_value() )
			&& ( null === $facts['artifact_sha256'] || hash_equals( $this->archive_proof['sha256'], $facts['artifact_sha256'] ) )
			&& ( null === $facts['artifact_size'] || $this->archive_proof['size'] === $facts['artifact_size'] )
			&& hash_equals( $this->archive_proof['update_uri'], $facts['canonical_update_uri'] );
	}

	/** Last observed evidence only; this does not assert that a stage succeeded. */
	public function last_observed_step(): ?string {
		return match ( true ) {
			$this->completion_observed => 'completion_observed',
			$this->install_result_captured => 'install_result_captured',
			$this->staging_verified => 'staging_verified',
			$this->extraction_admitted => 'extraction_admitted',
			$this->active => 'archive_admitted',
			default => null,
		};
	}

	public function admit_extraction(): bool {
		if ( ! $this->active || null === $this->archive || null === $this->archive_identity || null === $this->archive_proof ) {
			return false;
		}
		$this->extraction_admitted = true;
		return true;
	}

	public function verify_staging(): bool {
		if ( ! $this->active || ! $this->extraction_admitted ) {
			return false;
		}
		$this->staging_verified = true;
		return true;
	}

	public function capture_install_result( mixed $result ): bool {
		if ( ! $this->active || ! $this->extraction_admitted ) {
			return false;
		}
		$this->install_result_captured = true;
		$this->install_result          = $result;
		return true;
	}

	public function observe_completion(): void {
		if ( $this->active ) {
			$this->completion_observed = true;
		}
	}

	/**
	 * Verifies file stat identity and SHA-256 digest of the owned archive right before extraction.
	 *
	 * @phpstan-impure
	 */
	public function verify_archive_for_extraction( string $path, IdentityDescriptor $descriptor ): bool {
		if ( ! is_array( $this->archive_identity ) || ! is_array( $this->archive_proof ) || ! $this->matches_descriptor( $descriptor ) ) {
			return false;
		}
		$facts         = $descriptor->to_array();
		$target_sha256 = self::resolve_sha256( $facts['artifact_sha256'], $this->archive_proof['sha256'] );
		$target_size   = self::resolve_size( $facts['artifact_size'], $this->archive_proof['size'] );
		if ( null === $target_sha256 || null === $target_size || ! self::same_stat_identity( $path, $descriptor, $this->archive_identity, $target_size ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify owned archive digest before extraction.
		$hash = @hash_file( 'sha256', $path );
		return is_string( $hash )
			&& hash_equals( $target_sha256, $hash )
			&& self::same_stat_identity( $path, $descriptor, $this->archive_identity, $target_size );
	}

	/**
	 * @phpstan-impure
	 * @return ArchiveIdentity|null
	 */
	public static function stat_identity( string $path, IdentityDescriptor $descriptor, ?int $expected_size = null ): ?array {
		$target_size = self::resolve_size( $descriptor->to_array()['artifact_size'], $expected_size );
		$stat        = RegularFileStat::read( $path );
		if ( null === $target_size || null === $stat || $stat['size'] !== $target_size ) {
			return null;
		}
		return array(
			'dev'   => $stat['dev'],
			'ino'   => $stat['ino'],
			'mode'  => $stat['mode'],
			'mtime' => $stat['mtime'],
			'ctime' => $stat['ctime'],
			'size'  => $stat['size'],
		);
	}

	/**
	 * @phpstan-impure
	 * @param ArchiveIdentity $identity
	 */
	public static function same_stat_identity( string $path, IdentityDescriptor $descriptor, array $identity, ?int $expected_size = null ): bool {
		$current = self::stat_identity( $path, $descriptor, $expected_size );
		return is_array( $current ) && $current === $identity;
	}

	/** @phpstan-impure */
	public static function discard_artifact( TemporaryArtifact $artifact ): bool {
		try {
			return $artifact->discard() || $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Guard Theme_Upgrader result-array error bridge (cf. Core #27365).
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	public function admit_theme_error_bridge( mixed $upgrader, array $hook_extra, string $target_type ): void {
		if (
			! $upgrader instanceof \Theme_Upgrader
			|| ! $this->matches_theme_skin( $upgrader )
			|| ( null === $this->native_owner && $this->exact?->upgrader !== $upgrader )
			|| 'theme' !== $target_type
			|| $this->multi_run
			|| 'update' !== ( $hook_extra['action'] ?? null )
			|| ! function_exists( 'doing_action' )
			|| doing_action( 'wp_maybe_auto_update' )
			|| null !== $this->theme_upgrader
		) {
			return;
		}
		$this->theme_upgrader = $upgrader;
	}

	public function can_bridge_theme_error( \WP_Error $result ): bool {
		$upgrader = $this->theme_upgrader;
		return $upgrader instanceof \Theme_Upgrader
			&& ( null !== $this->native_owner || $this->exact?->upgrader === $upgrader )
			&& $this->active
			&& ! $this->multi_run
			&& $this->matches_theme_skin( $upgrader )
			&& function_exists( 'doing_action' )
			&& ! doing_action( 'wp_maybe_auto_update' )
			&& null === $this->theme_original_error
			&& null === $this->theme_outgoing_error
			&& $upgrader->result === $result;
	}

	public function matches_theme_skin( \Theme_Upgrader $upgrader ): bool {
		return $upgrader->skin instanceof \Theme_Upgrader_Skin
			&& ( ( \Theme_Upgrader::class === get_class( $upgrader ) && \Theme_Upgrader_Skin::class === get_class( $upgrader->skin ) )
			|| ( $this->exact?->upgrader === $upgrader && $this->exact->uses_original_skin() ) );
	}

	public function disarm_theme_error_bridge(): void {
		$this->theme_upgrader       = null;
		$this->theme_original_error = null;
		$this->theme_outgoing_error = null;
	}

	/** Reports whether Core's captured WP_Upgrader still has a pending temp-backup restore or cleanup at shutdown. */
	public function has_pending_core_temp_backup(): bool {
		$upgrader = $this->backup_upgrader;
		if ( ! $upgrader instanceof \WP_Upgrader ) {
			return false;
		}
		if (
			function_exists( 'has_action' )
			&& (
				false !== has_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ) )
				|| false !== has_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ) )
			)
		) {
			return true;
		}
		try {
			$moved = ( new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' ) )->getValue( $upgrader );
			return is_array( $moved ) && array() !== $moved;
		} catch ( \ReflectionException ) {
			return false;
		}
	}

	/**
	 * Records a failed native upgrade with a temp_backup spec so any unmoved entry in
	 * WP_Upgrader::$temp_restores is pruned before shutdown. Returns true when a shutdown hook is needed.
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	public function record_disarmed_temp_backup( mixed $result, array $hook_extra ): bool {
		if ( null !== $this->exact || ! $result instanceof \WP_Error ) {
			return false;
		}
		$backup = $hook_extra['temp_backup'] ?? null;
		if ( ! is_array( $backup ) || array() === $backup ) {
			return false;
		}
		$this->disarmed_temp_restores[] = array(
			'upgrader' => $this->backup_upgrader,
			'backup'   => $backup,
		);
		return ! $this->temp_backup_disarm_scheduled;
	}

	/** Prunes disarmed pre-move entries from WP_Upgrader::$temp_restores; returns true when no disarmed entries remain. */
	public function prune_disarmed_temp_restores( ?\WP_Upgrader $upgrader = null ): bool {
		if ( array() === $this->disarmed_temp_restores ) {
			return false;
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
		return array() === $this->disarmed_temp_restores && $this->temp_backup_disarm_scheduled;
	}

	/** @param list<array<string,mixed>> $disarmed_backups */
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

	private static function resolve_sha256( ?string $descriptor_sha256, ?string $expected_sha256 ): ?string {
		if ( null !== $expected_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $expected_sha256 ) ) {
			return null;
		}
		if ( null !== $descriptor_sha256 ) {
			return null === $expected_sha256 || hash_equals( $descriptor_sha256, $expected_sha256 ) ? $descriptor_sha256 : null;
		}
		return $expected_sha256;
	}

	private static function resolve_size( ?int $descriptor_size, ?int $expected_size ): ?int {
		if ( null !== $expected_size && $expected_size < 1 ) {
			return null;
		}
		if ( null !== $descriptor_size ) {
			return null === $expected_size || $descriptor_size === $expected_size ? $descriptor_size : null;
		}
		return $expected_size;
	}
}
