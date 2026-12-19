<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

final class WindowsPortabilityProofTest extends TestCase {

	private string $workspace;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->workspace = dirname( __DIR__, 2 ) . '/.workspaces/windows-portability-proof-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->workspace . '/plugins/example', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->workspace . '/themes/example', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->workspace . '/php-tmp', 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		if ( isset( $this->workspace ) ) {
			$this->remove( $this->workspace );
		}
	}

	public function test_checked_in_runtime_identity_activates_and_resolves_plugin_and_theme_on_drive_paths(): void {
		$plugin = $this->workspace . '/plugins/example/main.php';
		$theme  = $this->workspace . '/themes/example/style.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $plugin, "<?php\n/*\nPlugin Name: Example Plugin\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example-plugin\n*/\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $theme, "/*\nTheme Name: Example Theme\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example-theme\n*/\n" );

		$result = $this->probe(
			array(
				'package' => dirname( __DIR__, 2 ),
				'plugin'  => $plugin,
				'plugins' => $this->workspace . '/plugins',
				'theme'   => $theme,
				'themes'  => $this->workspace . '/themes',
			)
		);

		$package = str_replace( '\\', '/', $result['package'] );
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::assertMatchesRegularExpression( '/\A[A-Za-z]:\//', $package );
		} else {
			self::assertStringStartsWith( '/', $package );
		}
		self::assertTrue(
			$result['activation']['loaded'],
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode( $result['activation'], JSON_THROW_ON_ERROR )
		);
		self::assertSame( 'target_active', $result['plugin']['code'] );
		self::assertSame( 'target_active', $result['theme']['code'] );
		self::assertSame( 35, $result['hooks'] );
	}

	public function test_copied_package_bootstrap_verifies_provenance_on_native_paths(): void {
		$copy   = $this->package_copy();
		$plugin = $this->workspace . '/plugins/example/main.php';
		$theme  = $this->workspace . '/themes/example/style.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $plugin, "<?php\n/*\nPlugin Name: Example Plugin\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example-plugin\n*/\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $theme, "/*\nTheme Name: Example Theme\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example-theme\n*/\n" );

		$result = $this->probe(
			array(
				'package' => $copy,
				'plugin'  => $plugin,
				'plugins' => $this->workspace . '/plugins',
				'theme'   => $theme,
				'themes'  => $this->workspace . '/themes',
			)
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		self::assertTrue( $result['activation']['loaded'], json_encode( $result['activation'], JSON_THROW_ON_ERROR ) );
		self::assertSame( 'target_active', $result['plugin']['code'] );
		self::assertSame( 'target_active', $result['theme']['code'] );
	}

	public function test_native_file_custody_proves_deletion_and_absence_case_insensitively(): void {
		$directory = $this->workspace . DIRECTORY_SEPARATOR . 'php-tmp';
		$owned     = $directory . DIRECTORY_SEPARATOR . 'owned.zip';
		$variant   = $directory . DIRECTORY_SEPARATOR . 'CASE.ZIP';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for native file custody fixtures.
		file_put_contents( $owned, 'archive' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for native file custody fixtures.
		file_put_contents( $variant, 'archive' );
		$identity = \RAN\WPReleaseUpdater\V1\Archive\FileCustody::identity( $owned );
		self::assertIsArray( $identity );
		$artifact = new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact( $owned, (string) hash_file( 'sha256', $owned ), $identity );
		self::assertTrue( $artifact->discard() );
		self::assertFileDoesNotExist( $owned );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Archive\FileCustody::absent( $owned ) );
		if ( 'Windows' === PHP_OS_FAMILY || file_exists( $directory . DIRECTORY_SEPARATOR . 'case.zip' ) ) {
			// Names differing only in case are one entry here, so the variant is present.
			self::assertFalse( \RAN\WPReleaseUpdater\V1\Archive\FileCustody::absent( $directory . DIRECTORY_SEPARATOR . 'case.zip' ) );
		}
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Archive\FileCustody::delete( $variant ) );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Archive\FileCustody::absent( $variant ) );
	}

	public function test_runtime_reentry_normalizes_expected_and_loaded_class_paths_via_realpath(): void {
		$copy      = $this->package_copy();
		$alias_dir = $this->workspace . '/package-link';
		if ( ! function_exists( 'symlink' ) || ! @symlink( $copy, $alias_dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skip only if symlink creation is unsupported on the host OS.
			self::markTestSkipped( 'Symlinks are unavailable in this environment.' );
		}
		try {
			$script = $this->workspace . '/runtime-realpath.php';
			$code   = '<?php '
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals for the isolated child script.
				. '$copy = ' . var_export( $copy, true ) . '; '
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals for the isolated child script.
				. '$alias = ' . var_export( $alias_dir, true ) . '; '
				. 'require_once $copy . "/src/Contract/CanonicalUpdateUri.php"; '
				. '$handoff = require $alias . "/runtime.php"; '
				. 'echo json_encode(array("object" => is_object($handoff), "has_boot" => method_exists($handoff, "boot")));';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated child probe script.
			file_put_contents( $script, $code );
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run runtime.php reentry in a clean PHP process.
			exec( escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $script ), $output, $status );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			$result = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
			self::assertIsArray( $result );
			self::assertTrue( $result['object'] );
			self::assertTrue( $result['has_boot'] );
		} finally {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink alias during test teardown.
			@unlink( $alias_dir );
		}
	}

	private function package_copy(): string {
		$root = $this->workspace . '/package';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root, 0700, true );
		$source = dirname( __DIR__, 2 );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $file ) {
			copy( $source . DIRECTORY_SEPARATOR . $file, $root . DIRECTORY_SEPARATOR . $file );
		}
		$this->copy_directory( $source . DIRECTORY_SEPARATOR . 'src', $root . DIRECTORY_SEPARATOR . 'src' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$checked_in = json_decode( (string) file_get_contents( $source . DIRECTORY_SEPARATOR . 'runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$root . DIRECTORY_SEPARATOR . 'runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_revision' => $this->identity( $root ),
					'package_version'  => $checked_in['package_version'],
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 15,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);

		return $root;
	}

	private function identity( string $root ): string {
		$files    = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . DIRECTORY_SEPARATOR . 'src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		$payload = '';
		foreach ( $files as $file ) {
			$payload .= $file . "\0" . hash_file( 'sha256', $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $file ) ) . "\n";
		}

		return hash( 'sha256', $payload );
	}

	private function copy_directory( string $source, string $destination ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $destination, 0700, true );
		$fixture_entries = scandir( $source );
		foreach ( $fixture_entries ? $fixture_entries : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$from = $source . DIRECTORY_SEPARATOR . $name;
			$to   = $destination . DIRECTORY_SEPARATOR . $name;
			is_dir( $from ) ? $this->copy_directory( $from, $to ) : copy( $from, $to );
		}
	}

	/**
	 * @param array<string,string> $data
	 * @return array{activation:array<string,mixed>,hooks:int,package:string,plugin:array<string,mixed>,theme:array<string,mixed>}
	 */
	private function probe( array $data ): array {
		$probe = $this->workspace . '/proof.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$probe,
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			'<?php $data = ' . var_export( $data, true ) . <<<'PHP'
;
define('WP_PLUGIN_DIR', $data['plugins']);
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['windows_portability_hooks'][] = $hook; }
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['windows_portability_hooks'][] = $hook; }
$GLOBALS['windows_portability_hooks'] = array();
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wp_theme_directories'] = array($data['themes']);
$GLOBALS['wp_version'] = '6.8.0';
$registrar = require $data['package'] . '/bootstrap.php';
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$activation = $broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0'));
$plugin = $registrar->plugin($data['plugin'], 'acme/example-plugin', '123456789', 'github');
$theme = $registrar->theme($data['theme'], 'acme/example-theme', '987654321', 'github');
$plugin->register();
$theme->register();
echo json_encode(array('activation' => $activation, 'hooks' => count($GLOBALS['windows_portability_hooks']), 'package' => $data['package'], 'plugin' => $plugin->status(), 'theme' => $theme->status()), JSON_THROW_ON_ERROR);
PHP
		);
		$command = escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->workspace . '/php-tmp' ) . ' ' . escapeshellarg( $probe );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );

		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function remove( string $path ): void {
		if ( ! is_dir( $path ) ) {
			if ( file_exists( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
				unlink( $path );
			}
			return;
		}
		$fixture_entries = scandir( $path );
		foreach ( $fixture_entries ? $fixture_entries : array() as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$child = $path . '/' . $name;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
				is_dir( $child ) && ! is_link( $child ) ? $this->remove( $child ) : unlink( $child );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		rmdir( $path );
	}
}
