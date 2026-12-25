<?php

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

$ran_wp_release_updater_root  = getenv( 'RAN_UPDATER_WP_ROOT' );
$ran_wp_release_updater_stage = $argv[1] ?? '';
if (
	! is_string( $ran_wp_release_updater_root )
	|| ! is_file( $ran_wp_release_updater_root . '/wp-includes/plugin.php' )
	|| ! in_array( $ran_wp_release_updater_stage, array( 'started', 'completed', 'operation_failed', 'runtime_failed' ), true )
) {
	throw new RuntimeException( 'Require pristine RAN_UPDATER_WP_ROOT and started, completed, operation_failed, or runtime_failed stage.' );
}
require $ran_wp_release_updater_root . '/wp-includes/plugin.php';

if ( 'runtime_failed' === $ran_wp_release_updater_stage ) {
	$ran_wp_release_updater_hook    = 'ran_wp_release_updater_runtime_failed_v1';
	$ran_wp_release_updater_trigger = static function (): void {
		$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new stdClass();
		require dirname( __DIR__, 2 ) . '/bootstrap.php';
	};
} elseif ( 'operation_failed' === $ran_wp_release_updater_stage ) {
	require dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativeFailureCatalog.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativeOfferProjection.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativePackageUpdater.php';
	$ran_wp_release_updater_hook     = 'ran_wp_release_updater_operation_failed_v1';
	$ran_wp_release_updater_instance = ( new ReflectionClass( NativePackageUpdater::class ) )->newInstanceWithoutConstructor();
	foreach (
		array(
			'target_type'        => 'plugin',
			'installed_identity' => 'package/package.php',
		) as $ran_wp_release_updater_property => $ran_wp_release_updater_value
	) {
		( new ReflectionProperty( NativePackageUpdater::class, $ran_wp_release_updater_property ) )->setValue( $ran_wp_release_updater_instance, $ran_wp_release_updater_value );
	}
	$ran_wp_release_updater_method  = new ReflectionMethod( NativePackageUpdater::class, 'emit_operation_failure' );
	$ran_wp_release_updater_trigger = static function () use ( $ran_wp_release_updater_method, $ran_wp_release_updater_instance ): void {
		$ran_wp_release_updater_method->invoke( $ran_wp_release_updater_instance, 'acquisition_failed', 'acquisition_failed', null, 'acquire' );
	};
} else {
	require dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativeFailureCatalog.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativeOfferProjection.php';
	require dirname( __DIR__, 2 ) . '/src/WordPress/NativePackageUpdater.php';
	$ran_wp_release_updater_hook    = 'ran_wp_release_updater_check_' . $ran_wp_release_updater_stage . '_v1';
	$ran_wp_release_updater_method  = new ReflectionMethod( NativePackageUpdater::class, 'observe_check' );
	$ran_wp_release_updater_trigger = static function () use ( $ran_wp_release_updater_method, $ran_wp_release_updater_stage ): void {
		$ran_wp_release_updater_method->invoke( null, $ran_wp_release_updater_stage, array() );
	};
}

add_action( $ran_wp_release_updater_hook, static function (): void {} );
$ran_wp_release_updater_trigger();
if ( false !== current_filter() || doing_action() ) {
	throw new RuntimeException( 'Ordinary observation did not leave the WordPress dispatcher clean.' );
}

$ran_wp_release_updater_failure = new RuntimeException( 'Expected observer failure.' );
add_action(
	$ran_wp_release_updater_hook,
	static function () use ( $ran_wp_release_updater_failure ): void {
		throw $ran_wp_release_updater_failure;
	}
);
try {
	$ran_wp_release_updater_trigger();
} catch ( Throwable $ran_wp_release_updater_caught ) {
	if ( $ran_wp_release_updater_failure !== $ran_wp_release_updater_caught ) {
		throw new RuntimeException( 'The observer exception identity changed.' );
	}
	// Exit this isolated process immediately; an interrupted WordPress dispatcher cannot resume.
	exit( 0 );
}
throw new RuntimeException( 'The updater swallowed a real WordPress dispatcher exception.' );
