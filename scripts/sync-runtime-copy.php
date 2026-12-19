<?php
/**
 * Recompute and synchronize runtime-copy.json package_revision from canonical runtime files.
 *
 * Usage: php scripts/sync-runtime-copy.php [--check]
 */

declare(strict_types=1);

/**
 * Recompute or verify runtime-copy.json package_revision for a package root.
 *
 * @param array<int, mixed> $arguments CLI arguments after the script name.
 */
function ran_wp_release_updater_sync_runtime_copy( string $root, array $arguments ): int {
	$check = array( '--check' ) === $arguments;
	if ( ! $check && array() !== $arguments ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Usage: sync-runtime-copy.php [--check]\n" );
		return 2;
	}

	$manifest_path = $root . '/runtime-copy.json';
	$src_root      = $root . '/src';
	if ( is_link( $manifest_path ) || ! is_file( $manifest_path ) || ! is_readable( $manifest_path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json is unavailable or unsafe.\n" );
		return 1;
	}
	if ( is_link( $src_root ) || ! is_dir( $src_root ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Runtime source directory is unavailable or unsafe.\n" );
		return 1;
	}

	$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
	foreach ( $files as $entrypoint ) {
		$entrypoint_path = $root . '/' . $entrypoint;
		if ( is_link( $entrypoint_path ) || ! is_file( $entrypoint_path ) || ! is_readable( $entrypoint_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, "Runtime entrypoint is unavailable or unsafe.\n" );
			return 1;
		}
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $src_root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $iterator as $entry ) {
		if ( ! $entry instanceof SplFileInfo ) {
			continue;
		}
		if ( $entry->isLink() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, "Runtime source tree contains an unsafe symlink.\n" );
			return 1;
		}
		if ( $entry->isFile() && 'php' === $entry->getExtension() ) {
			$files[] = str_replace( '\\', '/', substr( $entry->getPathname(), strlen( $root ) + 1 ) );
		}
	}

	sort( $files, SORT_STRING );
	$payload = '';
	foreach ( $files as $file ) {
		$file_hash = hash_file( 'sha256', $root . '/' . $file );
		if ( ! is_string( $file_hash ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, "Runtime source file could not be hashed.\n" );
			return 1;
		}
		$payload .= $file . "\0" . $file_hash . "\n";
	}
	$expected_revision = hash( 'sha256', $payload );

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local manifest bytes without requiring a WordPress runtime.
	$raw = file_get_contents( $manifest_path );
	if ( ! is_string( $raw ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json could not be read.\n" );
		return 1;
	}

	try {
		$manifest = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
	} catch ( JsonException ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json is not valid JSON.\n" );
		return 1;
	}

	if ( ! is_array( $manifest ) || ! array_key_exists( 'package_revision', $manifest ) || ! is_string( $manifest['package_revision'] ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json does not contain a string package_revision.\n" );
		return 1;
	}

	if ( $check ) {
		if ( ! hash_equals( $expected_revision, $manifest['package_revision'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, 'runtime-copy.json package_revision is stale (expected ' . $expected_revision . ").\n" );
			return 1;
		}
		return 0;
	}

	$manifest['package_revision'] = $expected_revision;
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit deterministic JSON formatting matching the checked-in runtime-copy.json manifest.
		$encoded = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
	} catch ( JsonException ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json could not be encoded.\n" );
		return 1;
	}

	if ( hash_equals( $raw, $encoded ) ) {
		return 0;
	}

	$temporary = tempnam( $root, '.runtime-copy-' );
	if ( ! is_string( $temporary ) || is_link( $temporary ) || ! is_file( $temporary ) || realpath( dirname( $temporary ) ) !== realpath( $root ) ) {
		if ( is_string( $temporary ) && is_file( $temporary ) && ! is_link( $temporary ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort cleanup of the synchronizer temporary file before failing closed.
			@unlink( $temporary );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json temporary file could not be created safely.\n" );
		return 1;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact manifest bytes with an exclusive lock before atomic replacement.
	$written = file_put_contents( $temporary, $encoded, LOCK_EX );
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply standard file permissions before atomic replacement; failures clean up and exit nonzero.
	if ( strlen( $encoded ) !== $written || ! @chmod( $temporary, 0644 ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort cleanup of the synchronizer temporary file before failing closed.
		@unlink( $temporary );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json could not be written.\n" );
		return 1;
	}

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomically replace runtime-copy.json on the local filesystem.
	if ( ! @rename( $temporary, $manifest_path ) ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort cleanup of the synchronizer temporary file before failing closed.
		@unlink( $temporary );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "runtime-copy.json could not be replaced atomically.\n" );
		return 1;
	}

	return 0;
}

exit( (int) ran_wp_release_updater_sync_runtime_copy( dirname( __DIR__ ), array_slice( $argv ?? array(), 1 ) ) );
