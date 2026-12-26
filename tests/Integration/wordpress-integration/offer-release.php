<?php
/**
 * Installed WordPress harness for ran_wp_release_updater_install_exact_release_v1 scenarios.
 * Prepares the isolated plugin or theme fixture and dispatches to exact-install.php.
 */

$marker_file = (string) getenv( 'RAN_WP_RELEASE_UPDATER_MARKER_FILE' );
$source_root = dirname( $marker_file ) . '/site/wp-content/plugins/ran-wp-release-updater';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for the disposable integration fixture without requiring WordPress filesystem initialization.
if ( ! is_file( $marker_file ) || is_link( $marker_file ) || "RAN_WP_RELEASE_UPDATER_OFFER_RELEASE\n" !== file_get_contents( $marker_file ) || realpath( ABSPATH ) !== realpath( dirname( $marker_file ) . '/site' ) || ! is_file( $source_root . '/bootstrap.php' ) ) {
	throw new RuntimeException( 'The exact-install harness is not inside its owned disposable site.' );
}
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This CLI/eval-file fixture variable is local scenario/process state, not a WordPress request global override.
$type = (string) getenv( 'RAN_WP_RELEASE_UPDATER_OFFER_TYPE' );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This CLI/eval-file fixture variable is local scenario/process state, not a WordPress request global override.
$mode                                  = (string) getenv( 'RAN_WP_RELEASE_UPDATER_OFFER_MODE' );
$ran_wp_release_updater_test_direction = (string) getenv( 'RAN_WP_RELEASE_UPDATER_OFFER_DIRECTION' );
if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! str_starts_with( $mode, 'exact-' ) || ! in_array( $ran_wp_release_updater_test_direction, array( 'same', 'older', 'newer' ), true ) ) {
	throw new RuntimeException( 'Invalid exact-install scenario.' );
}
require_once dirname( __DIR__, 2 ) . '/Support/provider-dns-stub.php';
require_once $source_root . '/bootstrap.php';
foreach ( array( 'file.php', 'misc.php', 'plugin.php', 'theme.php', 'template.php', 'class-wp-upgrader.php', 'class-plugin-upgrader.php', 'class-theme-upgrader.php', 'class-bulk-upgrader-skin.php', 'class-bulk-plugin-upgrader-skin.php' ) as $ran_wp_release_updater_test_file ) {
	require_once ABSPATH . 'wp-admin/includes/' . $ran_wp_release_updater_test_file;
}
$activation = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(
	array(
		'php_version'       => PHP_VERSION,
		'runtime_protocol'  => 16,
		'wordpress_version' => $GLOBALS['wp_version'],
	)
);
if ( 'runtime_active' !== ( $activation['code'] ?? null ) ) {
	throw new RuntimeException( 'The copied updater runtime could not be activated.' );
}
// The test adapter implements the runtime's contract, so it loads once the runtime is active.
require_once dirname( __DIR__, 2 ) . '/Support/ControllableReleaseAdapter.php';
add_filter( 'filesystem_method', static fn (): string => 'direct' );

$ran_wp_release_updater_test_slug     = 'offer-target';
$ran_wp_release_updater_test_uri      = 'https://github.com/exact-fixture/offer-target';
$ran_wp_release_updater_test_identity = 'plugin' === $type ? $ran_wp_release_updater_test_slug . '/offer-target.php' : $ran_wp_release_updater_test_slug;
// The release is 2.0.0. The installed copy has different bytes in every case.
$ran_wp_release_updater_test_installed = match ( $ran_wp_release_updater_test_direction ) {
	'older' => '3.0.0',
	'newer' => '1.0.0',
	default => '2.0.0',
};
$ran_wp_release_updater_test_bytes     = static function ( string $name, string $version, bool $release ) use ( $ran_wp_release_updater_test_uri ): string {
	$php    = $release ? '8.2' : '8.1';
	$wp     = $release ? '6.5' : '6.4';
	$header = "Version: {$version}\nUpdate URI: {$ran_wp_release_updater_test_uri}\nRequires PHP: {$php}\nRequires at least: {$wp}\n*/\n";
	return match ( $name ) {
		'offer-target.php' => "<?php\n/*\nPlugin Name: Offer Target\n{$header}",
		'style.css'        => "/*\nTheme Name: Offer Target\n{$header}",
		default            => "<?php\n",
	};
};
$ran_wp_release_updater_test_directory = ( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root() ) . '/' . $ran_wp_release_updater_test_slug;
$ran_wp_release_updater_test_archive   = WP_CONTENT_DIR . '/uploads/offer-target-2.0.0.zip';
$ran_wp_release_updater_test_zip       = new ZipArchive();
if ( ! wp_mkdir_p( $ran_wp_release_updater_test_directory ) || true !== $ran_wp_release_updater_test_zip->open( $ran_wp_release_updater_test_archive, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'The offer-release fixture could not be created.' );
}
foreach ( 'plugin' === $type ? array( 'offer-target.php' ) : array( 'style.css', 'index.php' ) as $ran_wp_release_updater_test_name ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for the disposable integration fixture; WordPress helpers would alter the boundary under test.
	file_put_contents( $ran_wp_release_updater_test_directory . '/' . $ran_wp_release_updater_test_name, $ran_wp_release_updater_test_bytes( $ran_wp_release_updater_test_name, $ran_wp_release_updater_test_installed, false ) . "// installed\n" );
	$ran_wp_release_updater_test_zip->addFromString( $ran_wp_release_updater_test_slug . '/' . $ran_wp_release_updater_test_name, $ran_wp_release_updater_test_bytes( $ran_wp_release_updater_test_name, '2.0.0', true ) . "// release\n" );
}
$ran_wp_release_updater_test_zip->close();
if ( 'plugin' === $type ) {
	if ( null !== activate_plugin( $ran_wp_release_updater_test_identity ) ) {
		throw new RuntimeException( 'The offer-release plugin could not be activated.' );
	}
} else {
	switch_theme( $ran_wp_release_updater_test_slug );
}
$ran_wp_release_updater_test_path = $ran_wp_release_updater_test_directory . '/' . ( 'plugin' === $type ? 'offer-target.php' : 'index.php' );
require_once __DIR__ . '/exact-install.php';
if ( ! function_exists( 'ran_wp_release_updater_test_install_exact' ) ) {
	throw new RuntimeException( 'The exact-install proof is unavailable.' );
}
ran_wp_release_updater_test_install_exact(
	$type,
	$mode,
	$ran_wp_release_updater_test_direction,
	$ran_wp_release_updater_test_identity,
	$ran_wp_release_updater_test_archive,
	$ran_wp_release_updater_test_path,
	$ran_wp_release_updater_test_installed,
	$source_root
);
