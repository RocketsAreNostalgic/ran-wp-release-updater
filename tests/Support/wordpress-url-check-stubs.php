<?php

declare(strict_types=1);

// WordPress URL check with scripted answers, loaded only inside separate-process unit tests.

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
function wp_http_validate_url( string $url ): string|false {
	return true === array_shift( $GLOBALS['ran_wp_release_updater_test_url_answers'] ) ? $url : false;
}
