<?php

declare(strict_types=1);


// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$root = dirname( __DIR__ );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$classes = array( 'ArchiveSafety', 'FailureText', 'HttpTransferPolicy', 'TargetWorkingCopy', 'PackageDirectory', 'RepositoryRelativePath', 'InvalidRepositoryPathException', 'RegularFileStat', 'WordPressHeaders', 'RuntimeVersion', 'PluginFileIdentifier' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$check = array_slice( $argv ?? array(), 1 ) === array( '--check' );
if ( ! $check && 0 !== count( array_slice( $argv ?? array(), 1 ) ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
	fwrite( STDERR, "Usage: sync-updater-support.php [--check]\n" );
	exit( 2 );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$from = 'RAN\\UpdaterSupport\\V1';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$to = 'RAN\\WPReleaseUpdater\\V1\\Dependency';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$manifest_path = $root . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/source-manifest.php';
if ( is_link( $manifest_path ) || ! is_file( $manifest_path ) || ! is_readable( $manifest_path ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
	fwrite( STDERR, "Installed updater-support source manifest is unavailable or unsafe.\n" );
	exit( 1 );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$manifest = require $manifest_path;
if ( ! is_array( $manifest ) || ! is_string( $manifest['namespace'] ?? null ) || ! hash_equals( $from, $manifest['namespace'] ) || ! is_array( $manifest['files'] ?? null ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
	fwrite( STDERR, "Installed updater-support source manifest shape is unexpected.\n" );
	exit( 1 );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
$manifest_files = $manifest['files'];
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
foreach ( $classes as $class_name ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$file_name = $class_name . '.php';
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$manifest_entry = $manifest_files[ $file_name ] ?? null;
	if ( ! is_array( $manifest_entry ) || ! is_string( $manifest_entry['sha256'] ?? null ) || ! is_int( $manifest_entry['bytes'] ?? null ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Installed updater-support source manifest is missing {$file_name}.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$source = $root . '/vendor/rocketsarenostalgic/updater-support/src/' . $file_name;
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$target = $root . '/src/Dependency/' . $file_name;
	if ( is_link( $source ) || ! is_file( $source ) || ! is_readable( $source ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Installed updater-support source is unavailable or unsafe.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Read exact local source bytes for namespace-only parity; no WordPress runtime is loaded. Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$canonical = file_get_contents( $source );
	if ( ! is_string( $canonical ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Installed updater-support source could not be read.\n" );
		exit( 1 );
	}
	if ( strlen( $canonical ) !== $manifest_entry['bytes'] || ! hash_equals( $manifest_entry['sha256'], hash( 'sha256', $canonical ) ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Installed updater-support source does not match source-manifest.php for {$file_name}.\n" );
		exit( 1 );
	}
	if ( 1 !== substr_count( $canonical, $from ) || 1 !== substr_count( $canonical, 'namespace ' . $from . ';' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Canonical updater-support namespace shape is unexpected.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$generated = str_replace( $from, $to, $canonical );
	if ( 1 !== substr_count( $generated, $to ) || str_contains( $generated, $from ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Updater-support namespace rewrite is unexpected.\n" );
		exit( 1 );
	}
	if ( $check ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local source bytes for namespace-only parity; no WordPress runtime is loaded.
		if ( is_link( $target ) || ! is_file( $target ) || ! hash_equals( $generated, (string) file_get_contents( $target ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, "Generated updater-support runtime copy is stale.\n" );
			exit( 1 );
		}
		continue;
	}
	if ( is_link( $target ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated updater-support runtime copy is unsafe.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$target_directory = dirname( $target );
	if ( is_link( $target_directory ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated dependency directory is unsafe.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the local directory with the specified native permissions; failure follows the existing rejection path.
	if ( ! is_dir( $target_directory ) && ! mkdir( $target_directory, 0755, true ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated dependency directory could not be created.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$temporary = tempnam( $target_directory, '.updater-support-' );
	if ( ! is_string( $temporary ) || is_link( $temporary ) || ! is_file( $temporary ) || realpath( dirname( $temporary ) ) !== realpath( $target_directory ) ) {
		if ( is_string( $temporary ) && is_file( $temporary ) && ! is_link( $temporary ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort removal of this synchronizer temporary file precedes the existing failure exit; retain quiet cleanup.
			@unlink( $temporary );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated updater-support temporary file could not be created safely.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Write exact generated bytes with the native exclusive lock; the byte count is checked before atomic replacement. Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$written = file_put_contents( $temporary, $generated, LOCK_EX );
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply the required native file permissions; failure follows the existing rejection and cleanup path.
	if ( strlen( $generated ) !== $written || ! @chmod( $temporary, 0644 ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort removal of this synchronizer temporary file precedes the existing failure exit; retain quiet cleanup.
		@unlink( $temporary );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated updater-support runtime copy could not be written.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace the generated copy on the local filesystem; failure triggers cleanup and a nonzero exit.
	if ( ! @rename( $temporary, $target ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort removal of this synchronizer temporary file precedes the existing failure exit; retain quiet cleanup.
		@unlink( $temporary );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated updater-support runtime copy could not be replaced atomically.\n" );
		exit( 1 );
	}
}
if ( $check ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$expected_files = array_map( static fn ( string $name ): string => $name . '.php', $classes );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	$actual_files = glob( $root . '/src/Dependency/*.php' );
	if ( ! is_array( $actual_files ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Generated dependency directory could not be listed.\n" );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
	foreach ( $actual_files as $actual_file ) {
		if ( ! in_array( basename( $actual_file ), $expected_files, true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, 'Unexpected file in src/Dependency/: ' . basename( $actual_file ) . "\n" );
			exit( 1 );
		}
	}
}
