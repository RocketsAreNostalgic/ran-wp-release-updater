<?php

declare(strict_types=1);

// WordPress URL check with scripted answers, and requests that WordPress refuses. Loaded only inside separate-process unit tests.

require_once __DIR__ . '/temp-backup-upgrader-stubs.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_http_validate_url( string $url ): string|false {
	return true === array_shift( $GLOBALS['ran_wp_release_updater_test_url_answers'] ) ? $url : false;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_safe_remote_get(): WP_Error {
	++$GLOBALS['ran_wp_release_updater_test_url_requests'];
	return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
}

if ( ! function_exists( 'is_wp_error' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

// The JSON manifest source checks that these exist before it sends anything. No response reaches them here.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_remote_retrieve_response_code(): string {
	return '';
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_remote_retrieve_body(): string {
	return '';
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_remote_retrieve_header(): string {
	return '';
}
