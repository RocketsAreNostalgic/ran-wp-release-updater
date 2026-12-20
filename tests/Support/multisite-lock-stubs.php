<?php

declare(strict_types=1);

// Isolated WordPress multisite stubs loaded only inside separate-process unit tests.

if ( ! function_exists( 'is_multisite' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes multisite detection through this global function name.
	function is_multisite(): bool {
		return true === ( $GLOBALS['ran_wp_release_updater_test_multisite'] ?? false );
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes the current site ID through this global function name.
	function get_current_blog_id(): int {
		return is_int( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_blog_id'] : 1;
	}
}
if ( ! function_exists( 'get_main_network_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes the main network ID through this global function name.
	function get_main_network_id(): int {
		return is_int( $GLOBALS['ran_wp_release_updater_test_main_network_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_main_network_id'] : 1;
	}
}
if ( ! function_exists( 'get_main_site_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes the main site ID through this global function name.
	function get_main_site_id( ?int $network_id = null ): int {
		$map = is_array( $GLOBALS['ran_wp_release_updater_test_network_main_sites'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_network_main_sites'] : array();
		if ( null !== $network_id && isset( $map[ $network_id ] ) && is_int( $map[ $network_id ] ) ) {
			return $map[ $network_id ];
		}
		return is_int( $GLOBALS['ran_wp_release_updater_test_current_network_main_site'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_current_network_main_site'] : 1;
	}
}
if ( ! function_exists( 'wp_cache_switch_to_blog' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes object-cache blog switching through this global function name.
	function wp_cache_switch_to_blog( int $blog_id ): void {
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id']  = $blog_id;
		$GLOBALS['ran_wp_release_updater_test_cache_events'][] = array( 'switch', $blog_id );
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress exposes object-cache invalidation through this global function name.
	function wp_cache_delete( string $key, string $group = '' ): bool {
		$blog = $GLOBALS['ran_wp_release_updater_test_cache_blog_id'] ?? ( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? 1 );

		$GLOBALS['ran_wp_release_updater_test_cache_events'][] = array( 'delete', $blog, $key, $group );
		return true;
	}
}
