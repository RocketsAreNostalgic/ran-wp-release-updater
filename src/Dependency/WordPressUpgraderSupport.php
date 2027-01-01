<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use InvalidArgumentException;
use ReflectionObject;
use ReflectionProperty;
use Throwable;
use function preg_match;

/**
 * Shared WordPress WP_Upgrader lifecycle helpers without WordPress runtime stubs.
 *
 * Centralizes `.maintenance` inspection, temp-backup reflection recovery,
 * restored-directory checks, upgrader hook cleanup, and removable output-buffer
 * unwinding across WordPress updater packages.
 */
final class WordPressUpgraderSupport {

	/** WordPress Core maintenance mode expiry window in seconds (10 minutes). */
	public const MAINTENANCE_TIMEOUT = 600;

	/**
	 * Report whether WordPress maintenance mode is active, honoring Core's 10-minute `$upgrading` expiry.
	 *
	 * Positively absent `.maintenance` returns false; missing/blank `ABSPATH`, unsearchable or missing
	 * parent directories, `open_basedir` restrictions, stream-wrapper or NUL paths, symlinks, non-regular
	 * entries, unreadable files, and malformed markers fail closed as active.
	 *
	 * @phpstan-impure
	 */
	public static function is_maintenance_active( ?string $maintenance_path = null, ?int $now = null ): bool {
		$path = self::resolve_maintenance_path( $maintenance_path );
		if ( TemporaryArchive::is_absent( $path ) ) {
			return false;
		}
		$marker = self::read_maintenance_marker( $path );
		if ( null === $marker ) {
			return true;
		}
		return ( ( $now ?? time() ) - $marker['timestamp'] ) < self::MAINTENANCE_TIMEOUT;
	}

	/**
	 * Report whether `.maintenance` is a valid regular marker written within the caller's ownership window.
	 *
	 * Fails closed (`false`) when the marker is absent, non-regular, a symlink, unreadable, malformed,
	 * outside `[$window_start, $window_end]`, or no longer matches `$expected_stat` when provided.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $expected_stat
	 * @throws InvalidArgumentException When $window_start < 1 or explicit $window_end < $window_start.
	 * @phpstan-impure
	 */
	public static function is_maintenance_owned(
		int $window_start,
		?int $window_end = null,
		?string $maintenance_path = null,
		?array $expected_stat = null
	): bool {
		if ( $window_start < 1 || ( null !== $window_end && $window_end < $window_start ) ) {
			throw new InvalidArgumentException( 'The maintenance ownership window is invalid.' );
		}
		$end = $window_end ?? time();
		if ( $end < $window_start ) {
			return false;
		}
		$marker = self::read_maintenance_marker( self::resolve_maintenance_path( $maintenance_path ) );
		if ( null === $marker ) {
			return false;
		}
		if ( $marker['timestamp'] < $window_start || $marker['timestamp'] > $end ) {
			return false;
		}
		return null === $expected_stat || $marker['stat'] === $expected_stat;
	}

	/**
	 * Clear `.maintenance` through `$upgrader->maintenance_mode( false )` only while owned by this run's window.
	 *
	 * Preserves `.maintenance` untouched when it was written outside `[$window_start, $window_end]`,
	 * replaced compared to `$expected_stat`, or cannot be verified as a regular local marker.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $expected_stat
	 * @return bool True only when an owned marker was cleared and positively confirmed absent afterward.
	 * @throws InvalidArgumentException When $window_start < 1 or explicit $window_end < $window_start.
	 * @phpstan-impure
	 */
	public static function clear_owned_maintenance(
		object $upgrader,
		int $window_start,
		?int $window_end = null,
		?string $maintenance_path = null,
		?array $expected_stat = null
	): bool {
		if ( ! self::is_maintenance_owned( $window_start, $window_end, $maintenance_path, $expected_stat ) ) {
			return false;
		}
		$callback = array( $upgrader, 'maintenance_mode' );
		if ( ! method_exists( $upgrader, 'maintenance_mode' ) || ! is_callable( $callback ) ) {
			return false;
		}
		try {
			$callback( false );
		} catch ( Throwable ) {
			return false;
		}
		return TemporaryArchive::is_absent( self::resolve_maintenance_path( $maintenance_path ) );
	}

	/**
	 * Restore moved WordPress Core temp backups that Core has not already scheduled in `$temp_restores`.
	 *
	 * When `$only_backup` is provided, only that exact entry is eligible so sibling items on a
	 * shared bulk upgrader are never rolled back or double-restored.
	 *
	 * @param array<array-key, mixed>|null $only_backup
	 * @return bool|null Null when no matching unscheduled backups were moved, true when `restore_temp_backup()` returned `true` and the non-symlink target directory exists (does not prove files moved if Core's backup directory was already missing), false on failure.
	 * @phpstan-impure
	 */
	public static function restore_unscheduled_temp_backups( object $upgrader, ?array $only_backup, string $installed_directory ): ?bool {
		$restore_callback = array( $upgrader, 'restore_temp_backup' );
		if ( ! method_exists( $upgrader, 'restore_temp_backup' ) || ! is_callable( $restore_callback ) ) {
			return null;
		}
		try {
			$backups_prop  = self::find_property( $upgrader, 'temp_backups' );
			$restores_prop = self::find_property( $upgrader, 'temp_restores' );
			$moved         = null !== $backups_prop ? $backups_prop->getValue( $upgrader ) : null;
			$existing      = null !== $restores_prop ? $restores_prop->getValue( $upgrader ) : null;
			if ( null === $restores_prop || ! is_array( $moved ) || ! is_array( $existing ) ) {
				return false;
			}
			$to_restore = array();
			foreach ( $moved as $entry ) {
				if ( is_array( $entry ) && ( null === $only_backup || $entry === $only_backup ) && ! in_array( $entry, $existing, true ) && ! in_array( $entry, $to_restore, true ) ) {
					$to_restore[] = $entry;
				}
			}
			if ( array() === $to_restore ) {
				return null;
			}
			$restores_prop->setValue( $upgrader, $to_restore );
			try {
				$restored = $restore_callback();
			} finally {
				$restores_prop->setValue( $upgrader, $existing );
			}
			return true === $restored && self::restored_directory_exists( $installed_directory );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Detach a handled temp-backup entry from `WP_Upgrader::$temp_backups` while preserving sibling bulk backups.
	 *
	 * @param array<array-key, mixed>|null $only_backup Null only for a dedicated single-target upgrader.
	 */
	public static function detach_temp_backup_entry( object $upgrader, ?array $only_backup, bool $delete ): void {
		try {
			$backups_prop = self::find_property( $upgrader, 'temp_backups' );
			$existing     = null !== $backups_prop ? $backups_prop->getValue( $upgrader ) : null;
			if ( null === $backups_prop || ! is_array( $existing ) || array() === $existing ) {
				return;
			}
			$remaining = null === $only_backup
				? array()
				: array_values( array_filter( $existing, static fn ( mixed $entry ): bool => $entry !== $only_backup ) );
			if ( null !== $only_backup && count( $remaining ) === count( $existing ) ) {
				return;
			}
			$delete_callback = array( $upgrader, 'delete_temp_backup' );
			if ( ! $delete || ! method_exists( $upgrader, 'delete_temp_backup' ) || ! is_callable( $delete_callback ) ) {
				$backups_prop->setValue( $upgrader, $remaining );
				return;
			}
			$backups_prop->setValue( $upgrader, null === $only_backup ? $existing : array( $only_backup ) );
			try {
				$delete_callback();
			} finally {
				$backups_prop->setValue( $upgrader, $remaining );
			}
		} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort backup cleanup during fatal shutdown.
		}
	}

	/**
	 * Confirm that the restored package directory exists on disk as a real (non-symlink) directory.
	 *
	 * @phpstan-impure
	 */
	public static function restored_directory_exists( string $installed_directory ): bool {
		if ( ! self::is_local_path( $installed_directory ) ) {
			return false;
		}
		$path = rtrim( $installed_directory, '/\\' );
		while ( str_ends_with( $path, '/.' ) || str_ends_with( $path, '\\.' ) ) {
			$path = rtrim( substr( $path, 0, -2 ), '/\\' );
		}
		if ( '' === $path ) {
			return false;
		}
		clearstatcache( true, $path );
		return is_dir( $path ) && ! is_link( $path );
	}

	/**
	 * Read the pre-existing `accepted_args` count for `wp_clean_themes_cache` at priority 9 on `upgrader_process_complete`.
	 *
	 * @phpstan-impure
	 */
	public static function theme_cache_action_arguments(): ?int {
		$hook = $GLOBALS['wp_filter']['upgrader_process_complete'] ?? null;
		if ( ! is_object( $hook ) || ! self::is_instance_of_class( $hook, 'WP_Hook' ) ) {
			return null;
		}
		$callbacks = get_object_vars( $hook )['callbacks'] ?? null;
		$args      = is_array( $callbacks ) && is_array( $callbacks[9] ?? null ) && is_array( $callbacks[9]['wp_clean_themes_cache'] ?? null )
			? ( $callbacks[9]['wp_clean_themes_cache']['accepted_args'] ?? null )
			: null;
		return is_int( $args ) ? $args : null;
	}

	/**
	 * Detach `Plugin_Upgrader` or `Theme_Upgrader` filters and restore any pre-existing priority-9 `wp_clean_themes_cache` hook.
	 *
	 * Pass the value captured by `theme_cache_action_arguments()` before running a theme upgrader, or an existing
	 * priority-9 `wp_clean_themes_cache` registration will be removed. Does not touch `wp_clean_plugins_cache`.
	 */
	public static function cleanup_upgrader_hooks( object $upgrader, ?int $theme_cache_args = null ): void {
		if ( self::is_instance_of_class( $upgrader, 'Plugin_Upgrader' ) ) {
			self::remove_upgrader_filter( 'upgrader_pre_install', $upgrader, 'deactivate_plugin_before_upgrade' );
			self::remove_upgrader_filter( 'upgrader_pre_install', $upgrader, 'active_before' );
			self::remove_upgrader_filter( 'upgrader_clear_destination', $upgrader, 'delete_old_plugin' );
			self::remove_upgrader_filter( 'upgrader_post_install', $upgrader, 'active_after' );
			self::remove_upgrader_filter( 'upgrader_source_selection', $upgrader, 'check_package' );
			return;
		}
		if ( ! self::is_instance_of_class( $upgrader, 'Theme_Upgrader' ) ) {
			return;
		}
		self::remove_upgrader_filter( 'upgrader_pre_install', $upgrader, 'current_before' );
		self::remove_upgrader_filter( 'upgrader_post_install', $upgrader, 'current_after' );
		self::remove_upgrader_filter( 'upgrader_clear_destination', $upgrader, 'delete_old_theme' );
		self::remove_upgrader_filter( 'upgrader_source_selection', $upgrader, 'check_package' );
		self::remove_upgrader_filter( 'upgrader_post_install', $upgrader, 'check_parent_theme_filter' );
		if ( null === $theme_cache_args ) {
			self::call_wp( 'remove_action', 'upgrader_process_complete', 'wp_clean_themes_cache', 9 );
		} else {
			self::call_wp( 'add_action', 'upgrader_process_complete', 'wp_clean_themes_cache', 9, $theme_cache_args );
		}
	}

	/** Unwind nested removable output buffers down to `$target_level`, stopping before any non-removable buffer. */
	public static function clean_output_buffers( int $target_level ): void {
		$target_level = max( 0, $target_level );
		while ( ob_get_level() > $target_level ) {
			$status = ob_get_status();
			if ( ! is_int( $status['flags'] ?? null ) || 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
				break;
			}
		}
	}

	private static function resolve_maintenance_path( ?string $maintenance_path ): string {
		if ( null === $maintenance_path ) {
			$abspath = defined( 'ABSPATH' ) ? constant( 'ABSPATH' ) : null;
			return is_string( $abspath ) && '' !== trim( $abspath ) ? rtrim( $abspath, '/\\' ) . '/.maintenance' : '';
		}
		return '' !== trim( $maintenance_path ) ? $maintenance_path : '';
	}

	/**
	 * @return array{stat:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},timestamp:int}|null
	 * @phpstan-impure
	 */
	private static function read_maintenance_marker( string $path ): ?array {
		$stat = TemporaryArchive::read_stat( $path );
		if ( null === $stat || $stat['size'] > 512 ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded read of local .maintenance timestamp without executing PHP.
		$contents = @file_get_contents( $path, false, null, 0, 513 );
		if ( ! is_string( $contents ) || strlen( $contents ) > 512 || 1 !== preg_match( '/\A<\?php\s+\$upgrading\s*=\s*([1-9][0-9]{0,18})\s*;\s*(?:\?>\s*)?\z/', $contents, $matches ) ) {
			return null;
		}
		$raw = $matches[1];
		$max = (string) PHP_INT_MAX;
		if ( strlen( $raw ) > strlen( $max ) || ( strlen( $raw ) === strlen( $max ) && strcmp( $raw, $max ) > 0 ) ) {
			return null;
		}
		return array(
			'stat'      => $stat,
			'timestamp' => (int) $raw,
		);
	}

	private static function is_local_path( string $path ): bool {
		return '' !== $path && ! str_contains( $path, "\0" ) && 0 === preg_match( '/\A(?:[[:alnum:]+.-]{2,}:\/\/|data:)/i', $path );
	}

	private static function find_property( object $instance, string $name ): ?ReflectionProperty {
		$class = new ReflectionObject( $instance );
		while ( false !== $class ) {
			if ( $class->hasProperty( $name ) ) {
				return $class->getProperty( $name );
			}
			$class = $class->getParentClass();
		}
		return null;
	}

	private static function remove_upgrader_filter( string $hook_name, object $upgrader, string $method ): void {
		$callback = array( $upgrader, $method );
		if ( method_exists( $upgrader, $method ) && is_callable( $callback ) ) {
			self::call_wp( 'remove_filter', $hook_name, $callback, 10 );
		}
	}

	private static function is_instance_of_class( object $value, string $class_name ): bool {
		return is_a( $value, $class_name );
	}

	private static function call_wp( string $name, mixed ...$args ): mixed {
		return function_exists( $name ) ? $name( ...$args ) : null;
	}
}
