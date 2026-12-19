<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SyncRuntimeCopyScriptTest extends TestCase {

	private string $fixture;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$temp_dir      = realpath( sys_get_temp_dir() );
		$this->fixture = ( is_string( $temp_dir ) ? $temp_dir : sys_get_temp_dir() ) . '/ran-sync-runtime-copy-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary package root for CLI script verification.
		mkdir( $this->fixture, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->remove( $this->fixture );
	}

	public function test_check_mode_accepts_current_repository_runtime_copy(): void {
		$result = $this->run_script( dirname( __DIR__, 2 ), array( '--check' ) );

		self::assertSame( 0, $result['exit'], $result['output'] );
	}

	public function test_sync_recomputes_stale_package_revision_and_preserves_other_manifest_fields(): void {
		$this->create_fixture_package( str_repeat( '0', 64 ) );

		$stale_check = $this->run_script( $this->fixture, array( '--check' ) );
		self::assertSame( 1, $stale_check['exit'] );
		self::assertStringContainsString( 'package_revision is stale', $stale_check['output'] );

		$sync = $this->run_script( $this->fixture );
		self::assertSame( 0, $sync['exit'], $sync['output'] );

		$clean_check = $this->run_script( $this->fixture, array( '--check' ) );
		self::assertSame( 0, $clean_check['exit'], $clean_check['output'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes after CLI synchronization.
		$raw = file_get_contents( $this->fixture . '/runtime-copy.json' );
		self::assertIsString( $raw );
		$decoded = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertSame( $this->expected_revision( $this->fixture ), $decoded['package_revision'] );
		self::assertSame( '1.0.0-beta.99', $decoded['package_version'] );
		self::assertSame( '8.2.0', $decoded['php_floor'] );
		self::assertSame( 'runtime.php', $decoded['runtime_file'] );
		self::assertSame( 15, $decoded['runtime_protocol'] );
		self::assertSame( '6.5.0', $decoded['wordpress_floor'] );
		self::assertStringEndsWith( "\n", $raw );
	}

	public function test_unknown_arguments_exit_with_usage_error(): void {
		$this->create_fixture_package( str_repeat( '0', 64 ) );

		$result = $this->run_script( $this->fixture, array( '--unknown' ) );
		self::assertSame( 2, $result['exit'] );
		self::assertStringContainsString( 'Usage: sync-runtime-copy.php [--check]', $result['output'] );
	}

	public function test_symlinked_manifest_is_rejected(): void {
		$this->create_fixture_package( str_repeat( '0', 64 ) );
		$outside = $this->fixture . '-outside.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move fixture manifest outside the package root to test symlink rejection.
		rename( $this->fixture . '/runtime-copy.json', $outside );
		try {
			if ( ! symlink( $outside, $this->fixture . '/runtime-copy.json' ) ) {
				self::markTestSkipped( 'Symlinks are unavailable on this platform.' );
			}
			$result = $this->run_script( $this->fixture );
			self::assertSame( 1, $result['exit'] );
			self::assertStringContainsString( 'unavailable or unsafe', $result['output'] );
		} finally {
			if ( is_file( $outside ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the external symlink target created by this test.
				unlink( $outside );
			}
		}
	}

	private function create_fixture_package( string $package_revision ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create minimal isolated runtime package directories.
		mkdir( $this->fixture . '/scripts', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create minimal isolated runtime package directories.
		mkdir( $this->fixture . '/src/Runtime', 0700, true );
		copy( dirname( __DIR__, 2 ) . '/scripts/sync-runtime-copy.php', $this->fixture . '/scripts/sync-runtime-copy.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated runtime fixture bytes directly.
		file_put_contents( $this->fixture . '/bootstrap.php', "<?php\n// fixture bootstrap\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated runtime fixture bytes directly.
		file_put_contents( $this->fixture . '/json-manifest.php', "<?php\n// fixture json manifest\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated runtime fixture bytes directly.
		file_put_contents( $this->fixture . '/runtime.php', "<?php\n// fixture runtime\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated runtime fixture bytes directly.
		file_put_contents( $this->fixture . '/src/Runtime/Example.php', "<?php\n// fixture source\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated fixture manifest JSON directly.
		file_put_contents(
			$this->fixture . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit deterministic fixture JSON bytes without requiring WordPress helpers.
			json_encode(
				array(
					'package_revision' => $package_revision,
					'package_version'  => '1.0.0-beta.99',
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 15,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			) . "\n"
		);
	}

	private function expected_revision( string $root ): string {
		$files    = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file instanceof SplFileInfo && $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		$payload = '';
		foreach ( $files as $file ) {
			$payload .= $file . "\0" . hash_file( 'sha256', $root . '/' . $file ) . "\n";
		}

		return hash( 'sha256', $payload );
	}

	/**
	 * @param list<string> $arguments CLI arguments.
	 * @return array{exit: int, output: string}
	 */
	private function run_script( string $root, array $arguments = array() ): array {
		$command = array_merge( array( PHP_BINARY, $root . '/scripts/sync-runtime-copy.php' ), $arguments );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute the repository CLI script in a subprocess to assert exit status and stderr/stdout output.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$root
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] ) . (string) stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipe owned by this test.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close subprocess pipe owned by this test.
		fclose( $pipes[2] );

		return array(
			'exit'   => proc_close( $process ),
			'output' => $output,
		);
	}

	private function remove( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child = $path . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture entries created by this test.
			is_dir( $child ) && ! is_link( $child ) ? $this->remove( $child ) : unlink( $child );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture directory created by this test.
		rmdir( $path );
	}
}
