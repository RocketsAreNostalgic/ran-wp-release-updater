<?php

declare(strict_types=1);

if ( ! function_exists( 'delete_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Exercise the native WordPress update-check cache seam.
	function delete_site_transient( string $transient ): bool {
		$GLOBALS['ran_wp_release_updater_test_deleted_transients'][] = $transient;
		unset( $GLOBALS['ran_wp_release_updater_test_site_transients'][ $transient ] );
		return true;
	}
}
if ( ! function_exists( 'get_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Exercise the native WordPress update-check cache read seam.
	function get_site_transient( string $transient ): mixed {
		$value = $GLOBALS['ran_wp_release_updater_test_site_transients'][ $transient ] ?? false;
		if ( is_object( $value ) ) {
			$value = clone $value;
		}
		foreach ( $GLOBALS['ran_wp_release_updater_test_transient_filters'][ 'site_transient_' . $transient ] ?? array() as $callback ) {
			$value = $callback( $value );
		}
		return $value;
	}
}
if ( ! function_exists( 'set_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Exercise the native WordPress update-check cache write seam.
	function set_site_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		$GLOBALS['ran_wp_release_updater_test_set_transients'][] = $transient;
		foreach ( $GLOBALS['ran_wp_release_updater_test_transient_filters'][ 'pre_set_site_transient_' . $transient ] ?? array() as $callback ) {
			$value = $callback( $value );
		}
		$mode = $GLOBALS['ran_wp_release_updater_test_set_transient_mode'] ?? 'write';
		if ( 'fail' === $mode ) {
			return false;
		}
		$GLOBALS['ran_wp_release_updater_test_site_transients'][ $transient ] = is_object( $value ) ? clone $value : $value;
		return 'unchanged' !== $mode;
	}
}
if ( ! function_exists( 'get_filesystem_method' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
	function get_filesystem_method(): string {
		return $GLOBALS['ran_wp_release_updater_test_filesystem_method'] ?? 'direct';
	}
}
