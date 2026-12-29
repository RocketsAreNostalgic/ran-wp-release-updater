<?php
/**
 * One-way filesystem and subprocess harness for isolated runtime tests.
 *
 * Every helper takes immutable inputs and returns its created path or decoded
 * probe output without mutating caller state or globals. Each test owns its
 * own workspace lifecycle via paired setUp() and tearDown() calls.
 *
 * @package RAN\WPReleaseUpdater\V1\Tests\Support
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Provides pure values-in, results-out helpers for runtime fixture trees and PHP subprocess probes.
 */
final class RuntimeProbeHarness {

	/**
	 * Returns the repository root directory.
	 */
	public static function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Creates a unique 0700 temporary workspace under `.workspaces/runtime-probes/`.
	 */
	public static function create_workspace( string $prefix ): string {
		$path = self::repo_root() . '/.workspaces/runtime-probes/' . $prefix . '-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated 0700 workspace directory outside WordPress.
		mkdir( $path, 0700, true );
		return $path;
	}

	/**
	 * Recursively deletes a fixture file, symlink, or directory tree without following symlinks.
	 */
	public static function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			if ( file_exists( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture file or symlink directly during teardown.
				unlink( $path );
			}
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$child = $path . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				self::remove_tree( $child );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture entry directly without following symlinks.
				unlink( $child );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty isolated fixture directory during teardown.
		rmdir( $path );
	}

	/**
	 * Writes exact fixture bytes to a path, creating missing parent directories with mode 0700.
	 */
	public static function write_file( string $path, string $contents ): string {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture parent directories with 0700 permissions.
			mkdir( $dir, 0700, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact fixture bytes without WordPress filesystem indirection.
		file_put_contents( $path, $contents );
		return $path;
	}

	/**
	 * Writes a WordPress plugin fixture file under `$plugins_dir/$slug/$filename` and returns its path.
	 */
	public static function write_plugin(
		string $plugins_dir,
		string $slug,
		string $update_uri,
		string $version = '1.0.0',
		string $filename = 'main.php',
		string $extra_headers = ''
	): string {
		$headers = "Plugin Name: {$slug}\nVersion: {$version}\n";
		if ( '' !== $update_uri ) {
			$headers .= "Update URI: {$update_uri}\n";
		}
		if ( '' !== $extra_headers ) {
			$headers .= rtrim( $extra_headers, "\n" ) . "\n";
		}
		return self::write_file(
			$plugins_dir . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . $filename,
			"<?php\n/*\n{$headers}*/\n"
		);
	}

	/**
	 * Writes a WordPress theme stylesheet fixture under `$themes_dir/$slug/style.css` and returns its path.
	 */
	public static function write_theme(
		string $themes_dir,
		string $slug,
		string $update_uri,
		string $version = '1.0.0',
		string $extra_headers = ''
	): string {
		$headers = "Theme Name: {$slug}\nVersion: {$version}\n";
		if ( '' !== $update_uri ) {
			$headers .= "Update URI: {$update_uri}\n";
		}
		if ( '' !== $extra_headers ) {
			$headers .= rtrim( $extra_headers, "\n" ) . "\n";
		}
		return self::write_file(
			$themes_dir . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'style.css',
			"/*\n{$headers}*/\n"
		);
	}

	/**
	 * Recursively copies a directory tree using native filesystem operations.
	 */
	public static function copy_directory( string $source, string $destination ): void {
		if ( ! is_dir( $destination ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create destination directory tree for isolated runtime copies.
			mkdir( $destination, 0700, true );
		}
		$entries = scandir( $source );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$from = $source . DIRECTORY_SEPARATOR . $entry;
			$to   = $destination . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $from ) ) {
				self::copy_directory( $from, $to );
			} else {
				copy( $from, $to );
			}
		}
	}

	/**
	 * Writes a canonical protocol `runtime-copy.json` manifest into `$root`.
	 */
	public static function write_manifest(
		string $root,
		string $package_version,
		string $php_floor = '8.2.0',
		int $runtime_protocol = 16,
		string $wordpress_floor = '6.5.0'
	): void {
		$manifest = array(
			'package_version'  => $package_version,
			'php_floor'        => $php_floor,
			'runtime_file'     => 'runtime.php',
			'runtime_protocol' => $runtime_protocol,
			'wordpress_floor'  => $wordpress_floor,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit exact protocol manifest JSON without WordPress helpers.
		self::write_file( $root . DIRECTORY_SEPARATOR . 'runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Merges key updates into an existing `runtime-copy.json` file.
	 *
	 * @param array<string,mixed> $updates
	 */
	public static function patch_manifest( string $manifest_path, array $updates ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local isolated fixture manifest bytes directly.
		$decoded = json_decode( (string) file_get_contents( $manifest_path ), true, 512, JSON_THROW_ON_ERROR );
		Assert::assertIsArray( $decoded );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit exact protocol manifest JSON without WordPress helpers.
		self::write_file( $manifest_path, json_encode( array_replace( $decoded, $updates ), JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Copies the full shipped runtime (`bootstrap.php`, `json-manifest.php`, `runtime.php`, `src/`) and writes its manifest.
	 */
	public static function copy_full_runtime(
		string $destination,
		string $package_version = '1.0.0-beta.32',
		string $php_floor = '8.2.0',
		int $runtime_protocol = 16,
		string $wordpress_floor = '6.5.0'
	): string {
		$source = self::repo_root();
		if ( ! is_dir( $destination ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated full runtime copy root.
			mkdir( $destination, 0700, true );
		}
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $file ) {
			copy( $source . DIRECTORY_SEPARATOR . $file, $destination . DIRECTORY_SEPARATOR . $file );
		}
		self::copy_directory( $source . DIRECTORY_SEPARATOR . 'src', $destination . DIRECTORY_SEPARATOR . 'src' );
		self::write_manifest( $destination, $package_version, $php_floor, $runtime_protocol, $wordpress_floor );
		return $destination;
	}

	/**
	 * Copies minimal bootstrap/broker files (`bootstrap.php`, `json-manifest.php`, `src/Runtime/*`) with a synthetic `runtime.php`.
	 *
	 * @param list<string> $extra_files Optional additional repository-relative files to copy.
	 */
	public static function copy_minimal_runtime(
		string $destination,
		string $package_version,
		string $runtime_php,
		int $runtime_protocol = 16,
		array $extra_files = array()
	): string {
		$source = self::repo_root();
		$files  = array_merge(
			array(
				'bootstrap.php',
				'json-manifest.php',
				'src/Runtime/RequestBroker.php',
				'src/Runtime/RequestProtocolValidator.php',
				'src/Runtime/SelectedRuntimeState.php',
			),
			$extra_files
		);
		foreach ( $files as $relative ) {
			$target = $destination . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
			$dir    = dirname( $target );
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create minimal runtime copy subdirectories.
				mkdir( $dir, 0700, true );
			}
			copy( $source . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative ), $target );
		}
		self::write_file( $destination . DIRECTORY_SEPARATOR . 'runtime.php', $runtime_php );
		self::write_manifest( $destination, $package_version, '8.2.0', $runtime_protocol );
		return $destination;
	}

	/**
	 * Runs a PHP probe script in a clean subprocess and returns its JSON-decoded array output.
	 *
	 * @param array<string,mixed>  $data     Values exposed to the probe script as `$data`.
	 * @param list<string>         $php_args Extra PHP CLI flags (defaults to `array( '-n' )`).
	 * @param array<string,string> $env      Optional environment variable overrides merged with current env.
	 * @return array<int|string,mixed>
	 */
	public static function run_probe(
		string $work_dir,
		string $body,
		array $data = array(),
		string $preamble = '',
		array $php_args = array( '-n' ),
		array $env = array()
	): array {
		$script = $work_dir . DIRECTORY_SEPARATOR . 'probe-' . bin2hex( random_bytes( 6 ) ) . '.php';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$code = "<?php\n\$data = " . var_export( $data, true ) . ";\n";
		if ( '' !== $preamble ) {
			$code .= $preamble . "\n";
		}
		$code .= $body . "\n";
		self::write_file( $script, $code );

		$command       = array_merge(
			array( PHP_BINARY ),
			$php_args,
			array( '-d', 'sys_temp_dir=' . $work_dir, $script )
		);
		$child_env     = array() === $env ? null : array_merge( getenv(), $env );
		$stdout_stream = tmpfile();
		$stderr_stream = tmpfile();
		Assert::assertNotFalse( $stdout_stream, 'Failed to allocate temporary stdout stream for probe.' );
		Assert::assertNotFalse( $stderr_stream, 'Failed to allocate temporary stderr stream for probe.' );

		try {
			$pipes = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute isolated runtime probe in a clean PHP subprocess with array argv.
			$process = proc_open(
				$command,
				array(
					0 => array( 'pipe', 'r' ),
					1 => $stdout_stream,
					2 => $stderr_stream,
				),
				$pipes,
				null,
				$child_env
			);
			Assert::assertTrue( is_resource( $process ), 'Failed to spawn isolated PHP probe process.' );
			if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close unused child stdin pipe immediately.
				fclose( $pipes[0] );
			}
			$exit_code = proc_close( $process );
			rewind( $stdout_stream );
			rewind( $stderr_stream );
			$stdout = (string) stream_get_contents( $stdout_stream );
			$stderr = (string) stream_get_contents( $stderr_stream );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release and delete temporary stdout stream.
			fclose( $stdout_stream );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release and delete temporary stderr stream.
			fclose( $stderr_stream );
		}

		$diagnostic = '' === $stderr ? $stdout : trim( $stdout . "\n" . $stderr );
		Assert::assertSame( 0, $exit_code, $diagnostic );
		$decoded = json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
		Assert::assertIsArray( $decoded );
		return $decoded;
	}
}
