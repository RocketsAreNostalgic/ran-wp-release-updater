<?php
/**
 * Scripted WordPress URL-validation and refused-HTTP stubs for separate-process unit tests.
 */

declare(strict_types=1);

require_once __DIR__ . '/temp-backup-upgrader-stubs.php';

function wp_http_validate_url( string $url ): string|false {
	return true === array_shift( $GLOBALS['ran_wp_release_updater_test_url_answers'] ) ? $url : false;
}

/**
 * @param array<string,mixed> $args
 */
function wp_safe_remote_get( string $url, array $args = array() ): WP_Error {
	unset( $url, $args );
	++$GLOBALS['ran_wp_release_updater_test_url_requests'];
	return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}
}

/**
 * @param array<string,mixed> $response
 */
function wp_remote_retrieve_response_code( array $response ): string {
	unset( $response );
	return '';
}
/**
 * @param array<string,mixed> $response
 */
function wp_remote_retrieve_body( array $response ): string {
	unset( $response );
	return '';
}
/**
 * @param array<string,mixed> $response
 */
function wp_remote_retrieve_header( array $response, string $name ): mixed {
	unset( $response, $name );
	return '';
}
