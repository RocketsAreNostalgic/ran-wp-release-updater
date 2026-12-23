<?php

declare(strict_types=1);

// WordPress URL check with scripted answers, and requests that WordPress refuses. Loaded only inside separate-process unit tests.

require_once __DIR__ . '/temp-backup-upgrader-stubs.php';

function wp_http_validate_url( string $url ): string|false {
	return true === array_shift( $GLOBALS['ran_wp_release_updater_test_url_answers'] ) ? $url : false;
}

function wp_safe_remote_get(): WP_Error {
	++$GLOBALS['ran_wp_release_updater_test_url_requests'];
	return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

// The JSON manifest source checks that these exist before it sends anything. No response reaches them here.
function wp_remote_retrieve_response_code(): string {
	return '';
}
function wp_remote_retrieve_body(): string {
	return '';
}
function wp_remote_retrieve_header(): string {
	return '';
}
