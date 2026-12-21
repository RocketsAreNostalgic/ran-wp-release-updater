<?php

// wp eval-file wraps this fixture before execution, so strict_types cannot lead.

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-theme-upgrader.php';

final class RAN_WP_RELEASE_UPDATER_Test_Integration_Skin extends WP_Upgrader_Skin {

	// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.stringFound -- Preserve this existing WP_Upgrader_Skin override parameter for named-call compatibility.
	public function feedback( $string, ...$args ): void {}
	public function header(): void {}
	public function footer(): void {}
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$plugin_zip = ran_wp_release_updater_test_required_input( 'RAN_UPDATER_PLUGIN_ZIP' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$theme_zip = ran_wp_release_updater_test_required_input( 'RAN_UPDATER_THEME_ZIP' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$output = ran_wp_release_updater_test_required_input( 'RAN_UPDATER_OUTPUT' );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This CLI/eval-file fixture variable is local scenario/process state, not a WordPress request global override.
$mode = ran_wp_release_updater_test_required_input( 'RAN_UPDATER_DISTRIBUTION_MODE' );

if ( 'install' === $mode ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$skin = new RAN_WP_RELEASE_UPDATER_Test_Integration_Skin();
	if ( ! ( new Plugin_Upgrader( $skin ) )->install( $plugin_zip ) ) {
		throw new RuntimeException( 'Plugin_Upgrader could not install the exact consumer ZIP.' );
	}
	if ( ! ( new Theme_Upgrader( $skin ) )->install( $theme_zip ) ) {
		throw new RuntimeException( 'Theme_Upgrader could not install the exact consumer ZIP.' );
	}
	return;
}
if ( 'observe' !== $mode ) {
	throw new RuntimeException( 'Distribution mode is invalid.' );
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress global state observed by this fixture and its native callbacks.
$plugin = $GLOBALS['ran_updater_plugin_handle'] ?? null;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$theme = $GLOBALS['ran_updater_theme_handle'] ?? null;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
if ( ! is_object( $plugin ) || ! is_callable( array( $plugin, 'status' ) ) || ! is_object( $theme ) || ! is_callable( array( $theme, 'status' ) ) || ! is_object( $broker ) || ! is_callable( array( $broker, 'diagnostics' ) ) ) {
	throw new RuntimeException( 'Installed consumer boot did not expose public handles.' );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$credentials_at_boot = $GLOBALS['ran_updater_credential_calls'] ?? null;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$http_at_boot = (int) ( $GLOBALS['ran_updater_http_calls'] ?? 0 );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$plugin_callbacks = ran_wp_release_updater_test_native_callbacks( 'update_plugins_github.com' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$theme_callbacks = ran_wp_release_updater_test_native_callbacks( 'update_themes_github.com' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$runtime_root = WP_PLUGIN_DIR . '/ran-neutral-plugin/vendor/rocketsarenostalgic/wp-release-updater';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/ran-neutral-plugin/ran-neutral-plugin.php', false, false );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$theme_object = wp_get_theme( 'ran-neutral-theme' );
// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The native WordPress update hook includes the hostname github.com. Exercise the native WordPress hostname-specific update hook; its foreign identifier must stay exact.
apply_filters( 'update_plugins_github.com', false, $plugin_data, 'ran-neutral-plugin/ran-neutral-plugin.php', array() );
apply_filters(
	// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The native WordPress update hook includes the hostname github.com. Exercise the native WordPress hostname-specific update hook; its foreign identifier must stay exact.
	'update_themes_github.com',
	false,
	array(
		'Name'        => $theme_object->get( 'Name' ),
		'Version'     => $theme_object->get( 'Version' ),
		'UpdateURI'   => $theme_object->get( 'UpdateURI' ),
		'RequiresWP'  => $theme_object->get( 'RequiresWP' ),
		'RequiresPHP' => $theme_object->get( 'RequiresPHP' ),
	),
	'ran-neutral-theme',
	array()
);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$credentials_after = $GLOBALS['ran_updater_credential_calls'] ?? null;
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$http_after = (int) ( $GLOBALS['ran_updater_http_calls'] ?? 0 );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$diagnostics = $broker->diagnostics();
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$proof = array(
	'boot'                 => array(
		'candidate_count'      => $diagnostics['candidate_count'] ?? null,
		'logical_target_count' => $diagnostics['logical_target_count'] ?? null,
		'credential_callbacks' => $credentials_at_boot,
		'http_callbacks'       => $http_at_boot,
	),
	'callbacks'            => array(
		'plugin_native_callbacks' => count( $plugin_callbacks ),
		'theme_native_callbacks'  => count( $theme_callbacks ),
		'origins'                 => ran_wp_release_updater_test_callback_origins( array_merge( $plugin_callbacks, $theme_callbacks ) ),
		'credential_callbacks'    => $credentials_after,
		'http_callback_delta'     => $http_after - $http_at_boot,
	),
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
	'plugin_manifest_hash' => hash( 'sha256', json_encode( ran_wp_release_updater_test_archive_manifest( $plugin_zip, 'ran-neutral-plugin' ), JSON_THROW_ON_ERROR ) ),
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
	'theme_manifest_hash'  => hash( 'sha256', json_encode( ran_wp_release_updater_test_archive_manifest( $theme_zip, 'ran-neutral-theme' ), JSON_THROW_ON_ERROR ) ),
	'plugin_status'        => $plugin->status(),
	'theme_status'         => $theme->status(),
	'pass'                 => ran_wp_release_updater_test_archive_manifest( $plugin_zip, 'ran-neutral-plugin' ) === ran_wp_release_updater_test_directory_manifest( WP_PLUGIN_DIR . '/ran-neutral-plugin' )
		&& ran_wp_release_updater_test_archive_manifest( $theme_zip, 'ran-neutral-theme' ) === ran_wp_release_updater_test_directory_manifest( get_theme_root() . '/ran-neutral-theme' )
		&& is_plugin_active( 'ran-neutral-plugin/ran-neutral-plugin.php' ) && 'ran-neutral-theme' === get_stylesheet()
		&& 2 === ( $diagnostics['candidate_count'] ?? null ) && 2 === ( $diagnostics['logical_target_count'] ?? null )
		&& 16 === ( $diagnostics['protocol_version'] ?? null )
		&& array(
			'plugin' => 0,
			'theme'  => 0,
		) === $credentials_at_boot && 0 === $http_at_boot
		&& 1 === count( $plugin_callbacks ) && 1 === count( $theme_callbacks )
		&& ran_wp_release_updater_test_origins_are_installed( array_merge( $plugin_callbacks, $theme_callbacks ), $runtime_root )
		&& array(
			'plugin' => 1,
			'theme'  => 1,
		) === $credentials_after && 2 === ( $http_after - $http_at_boot )
		&& 'target_active' === ( $plugin->status()['code'] ?? null ) && 'target_active' === ( $theme->status()['code'] ?? null )
		&& true === ( $plugin->status()['hooks_registered'] ?? null ) && true === ( $theme->status()['hooks_registered'] ?? null )
		&& is_array( $plugin->status()['native'] ?? null ) && is_array( $theme->status()['native'] ?? null )
		&& array_key_exists( 'offered_release_identity', $plugin->status()['native'] )
		&& array_key_exists( 'offered_release_identity', $theme->status()['native'] )
		&& null === ( $plugin->status()['native']['offered_release_identity'] ?? null )
		&& null === ( $theme->status()['native']['offered_release_identity'] ?? null ),
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write the installed-distribution proof result for the parent harness to validate. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The self-contained fixture combines foreign functions/classes with the test harness that exercises them.
function ran_wp_release_updater_test_required_input( string $name ): string {
	$value = getenv( $name );
	if ( ! is_string( $value ) || '' === $value ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
		throw new RuntimeException( $name . ' is required.' );
	}
	return $value;
}
/** @return list<object> */
function ran_wp_release_updater_test_native_callbacks( string $hook ): array {
	$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
	if ( ! $registered instanceof WP_Hook ) {
		return array();
	}
	$found = array();
	foreach ( $registered->callbacks as $priority ) {
		foreach ( $priority as $entry ) {
			$callback = $entry['function'] ?? null;
			if ( is_array( $callback ) && is_object( $callback[0] ) && 'filter_update' === ( $callback[1] ?? null ) ) {
				$found[] = $callback[0];
			}
		}
	}
	return $found;
}
/**
 * @param list<object> $callbacks
 * @return list<string>
 */
function ran_wp_release_updater_test_callback_origins( array $callbacks ): array {
	return array_map( static fn( object $callback ): string => (string) ( new ReflectionClass( $callback ) )->getFileName(), $callbacks );
}
/** @param list<object> $callbacks */
function ran_wp_release_updater_test_origins_are_installed( array $callbacks, string $runtime_root ): bool {
	foreach ( ran_wp_release_updater_test_callback_origins( $callbacks ) as $origin ) {
		if ( ! str_starts_with( $origin, $runtime_root . '/' ) ) {
			return false;
		}
	}
	return array() !== $callbacks;
}
/**
 * @return array<string,array{sha256:string,size:int}>
 */
function ran_wp_release_updater_test_archive_manifest( string $zip, string $root ): array {
	$archive = new ZipArchive();
	if ( true !== $archive->open( $zip ) ) {
		throw new RuntimeException( 'Could not read exact ZIP.' );
	}
	$manifest = array();
	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes this native property name.
	for ( $index = 0; $index < $archive->numFiles; ++$index ) {
		$name = $archive->getNameIndex( $index );
		$stat = $archive->statIndex( $index );
		if ( ! is_string( $name ) || ! is_array( $stat ) || ! str_starts_with( $name, $root . '/' ) ) {
			throw new RuntimeException( 'Consumer ZIP contains an unexpected entry.' );
		}
		if ( str_ends_with( $name, '/' ) ) {
			continue;
		}
		$relative = substr( $name, strlen( $root ) + 1 );
		if ( '' === $relative || str_contains( $relative, '../' ) || isset( $manifest[ $relative ] ) ) {
			throw new RuntimeException( 'Consumer ZIP entry is ambiguous.' );
		}
		if ( ! $archive->getExternalAttributesIndex( $index, $operating_system, $attributes ) ) {
			throw new RuntimeException( 'Consumer ZIP entry attributes cannot be read.' );
		}
		$mode = ( $attributes >> 16 ) & 0170000;
		if ( 0 !== $mode && 0100000 !== $mode ) {
			throw new RuntimeException( 'Consumer ZIP contains a non-regular entry.' );
		}
		$bytes = $archive->getFromIndex( $index );
		if ( ! is_string( $bytes ) ) {
			throw new RuntimeException( 'Could not read ZIP entry.' );
		}
		$manifest[ $relative ] = array(
			'sha256' => hash( 'sha256', $bytes ),
			'size'   => strlen( $bytes ),
		);
	}
	$archive->close();
	ksort( $manifest );
	return $manifest;
}

/**
 * @return array<string,array{sha256:string|false,size:int|false}>
 */
function ran_wp_release_updater_test_directory_manifest( string $root ): array {
	$manifest = array();
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $iterator as $file ) {
		if ( $file->isLink() || ! $file->isFile() ) {
			throw new RuntimeException( 'Installed consumer has a non-regular entry.' );
		}
		$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
		if ( isset( $manifest[ $relative ] ) ) {
			throw new RuntimeException( 'Installed consumer path is ambiguous.' );
		}
		$manifest[ $relative ] = array(
			'sha256' => hash_file( 'sha256', $file->getPathname() ),
			'size'   => $file->getSize(),
		);
	}
	ksort( $manifest );
	return $manifest;
}
