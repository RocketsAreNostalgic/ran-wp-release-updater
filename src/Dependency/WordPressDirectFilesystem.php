<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

/**
 * Shared fail-closed direct-filesystem availability probe for WordPress updaters.
 *
 * Refuses non-direct FS_METHOD constants, non-direct $wp_filesystem globals,
 * and non-direct get_filesystem_method() results without triggering interactive
 * credential negotiation.
 */
final class WordPressDirectFilesystem {

	private static ?bool $method_cache = null;

	/** Clear the per-request get_filesystem_method() memoization cache (for isolated tests). */
	public static function reset_cache(): void {
		self::$method_cache = null;
	}

	/** Return true when $filesystem is a WP_Filesystem_Direct instance configured for direct I/O. */
	public static function is_direct_instance( mixed $filesystem ): bool {
		if ( ! is_object( $filesystem ) || ! self::is_instance_of_class( $filesystem, 'WP_Filesystem_Direct' ) ) {
			return false;
		}
		$vars   = get_object_vars( $filesystem );
		$method = array_key_exists( 'method', $vars ) ? $vars['method'] : '';
		return '' === $method || 'direct' === $method;
	}

	/**
	 * Confirm that WordPress is configured for the direct filesystem method only.
	 *
	 * @param bool $require_wordpress            When false, returns true if get_filesystem_method() is absent and no non-direct FS_METHOD or $wp_filesystem is present.
	 * @param bool $memoize_method               When true, caches the get_filesystem_method() result for the remainder of the request.
	 * @param bool $allow_fallback_without_probe When true and get_filesystem_method() is absent, accepts explicit FS_METHOD === 'direct' or an initialized direct $wp_filesystem global.
	 * @phpstan-impure
	 */
	public static function is_available(
		bool $require_wordpress = true,
		bool $memoize_method = false,
		bool $allow_fallback_without_probe = false
	): bool {
		if ( defined( 'FS_METHOD' ) && 'direct' !== constant( 'FS_METHOD' ) ) {
			return false;
		}

		$filesystem = $GLOBALS['wp_filesystem'] ?? null;
		if ( null !== $filesystem && ! self::is_direct_instance( $filesystem ) ) {
			return false;
		}

		if ( ! function_exists( 'get_filesystem_method' ) && defined( 'ABSPATH' ) ) {
			$abspath = constant( 'ABSPATH' );
			if ( is_string( $abspath ) && '' !== trim( $abspath ) ) {
				$file = rtrim( $abspath, '/\\' ) . '/wp-admin/includes/file.php';
				if ( is_file( $file ) && is_readable( $file ) ) {
					require_once $file;
				}
			}
		}

		if ( self::has_function( 'get_filesystem_method' ) ) {
			if ( $memoize_method ) {
				if ( null === self::$method_cache ) {
					self::$method_cache = 'direct' === self::call_function( 'get_filesystem_method' );
				}
				return self::$method_cache;
			}
			return 'direct' === self::call_function( 'get_filesystem_method' );
		}

		if ( ! $require_wordpress ) {
			return true;
		}

		if ( ! $allow_fallback_without_probe ) {
			return false;
		}

		return ( defined( 'FS_METHOD' ) && 'direct' === constant( 'FS_METHOD' ) )
			|| self::is_direct_instance( $filesystem );
	}

	private static function is_instance_of_class( object $value, string $class_name ): bool {
		return is_a( $value, $class_name );
	}

	private static function has_function( string $name ): bool {
		return function_exists( $name );
	}

	private static function call_function( string $name ): mixed {
		return function_exists( $name ) ? $name() : null;
	}
}
