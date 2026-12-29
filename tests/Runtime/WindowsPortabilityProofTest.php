<?php
/**
 * Windows drive-path, provenance, realpath normalization, and case-insensitive custody proofs.
 *
 * @package RAN\WPReleaseUpdater\V1\Tests\Runtime
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Tests\Support\RuntimeProbeHarness;

/**
 * Verifies cross-platform path normalization, runtime reentry, and case-insensitive file custody.
 */
final class WindowsPortabilityProofTest extends TestCase {

	private string $workspace;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->workspace = RuntimeProbeHarness::create_workspace( 'windows-portability-proof' );
		RuntimeProbeHarness::write_file( $this->workspace . '/php-tmp/.keep', '' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		if ( isset( $this->workspace ) ) {
			RuntimeProbeHarness::remove_tree( $this->workspace );
		}
	}

	public function test_checked_in_runtime_identity_activates_and_resolves_plugin_and_theme_on_drive_paths(): void {
		$plugin = RuntimeProbeHarness::write_plugin( $this->workspace . '/plugins', 'example', 'https://github.com/acme/example-plugin' );
		$theme  = RuntimeProbeHarness::write_theme( $this->workspace . '/themes', 'example', 'https://github.com/acme/example-theme' );

		$result = $this->probe(
			array(
				'package' => RuntimeProbeHarness::repo_root(),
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
		self::assertSame( 33, $result['hooks'] );
	}

	public function test_copied_package_bootstrap_verifies_provenance_on_native_paths(): void {
		$copy   = $this->package_copy();
		$plugin = RuntimeProbeHarness::write_plugin( $this->workspace . '/plugins', 'example', 'https://github.com/acme/example-plugin' );
		$theme  = RuntimeProbeHarness::write_theme( $this->workspace . '/themes', 'example', 'https://github.com/acme/example-theme' );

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
		$owned     = RuntimeProbeHarness::write_file( $directory . DIRECTORY_SEPARATOR . 'owned.zip', 'archive' );
		$variant   = RuntimeProbeHarness::write_file( $directory . DIRECTORY_SEPARATOR . 'CASE.ZIP', 'archive' );
		$identity  = \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::read_stat( $owned );
		self::assertIsArray( $identity );
		$artifact = new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact( $owned, (string) hash_file( 'sha256', $owned ), $identity );
		self::assertTrue( $artifact->discard() );
		self::assertFileDoesNotExist( $owned );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::is_absent( $owned ) );
		if ( 'Windows' === PHP_OS_FAMILY || file_exists( $directory . DIRECTORY_SEPARATOR . 'case.zip' ) ) {
			// Names differing only in case are one entry here, so the variant is present.
			self::assertFalse( \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::is_absent( $directory . DIRECTORY_SEPARATOR . 'case.zip' ) );
		}
		$variant_identity = \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::read_stat( $variant );
		self::assertIsArray( $variant_identity );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::delete_owned( $variant, $variant_identity, (string) hash_file( 'sha256', $variant ) ) );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::is_absent( $variant ) );
	}

	public function test_runtime_reentry_normalizes_expected_and_loaded_class_paths_via_realpath(): void {
		$copy      = $this->package_copy();
		$alias_dir = $this->workspace . '/package-link';
		if ( ! function_exists( 'symlink' ) || ! @symlink( $copy, $alias_dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skip only if symlink creation is unsupported on the host OS.
			self::markTestSkipped( 'Symlinks are unavailable in this environment.' );
		}
		try {
			$result = RuntimeProbeHarness::run_probe(
				$this->workspace . '/php-tmp',
				'require_once $data["copy"] . "/src/Contract/CanonicalUpdateUri.php"; $handoff = require $data["alias"] . "/runtime.php"; echo json_encode(array("object" => is_object($handoff), "has_boot" => method_exists($handoff, "boot")));',
				array(
					'copy'  => $copy,
					'alias' => $alias_dir,
				)
			);
			self::assertTrue( $result['object'] );
			self::assertTrue( $result['has_boot'] );
		} finally {
			RuntimeProbeHarness::remove_tree( $alias_dir );
		}
	}

	private function package_copy(): string {
		$source = RuntimeProbeHarness::repo_root();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read checked-in runtime-copy.json version directly.
		$checked_in = json_decode( (string) file_get_contents( $source . DIRECTORY_SEPARATOR . 'runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $checked_in );
		self::assertIsString( $checked_in['package_version'] ?? null );
		return RuntimeProbeHarness::copy_full_runtime( $this->workspace . '/package', $checked_in['package_version'] );
	}

	/**
	 * @param array<string,string> $data
	 * @return array<int|string,mixed>
	 */
	private function probe( array $data ): array {
		$body = <<<'PHP'
define('WP_PLUGIN_DIR', $data['plugins']);
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['windows_portability_hooks'][] = $hook; }
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['windows_portability_hooks'][] = $hook; }
$GLOBALS['windows_portability_hooks'] = array();
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wp_theme_directories'] = array($data['themes']);
$GLOBALS['wp_version'] = '6.8.0';
$registrar = require $data['package'] . '/bootstrap.php';
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$activation = $broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0'));
$plugin = $registrar->plugin($data['plugin'], 'acme/example-plugin', '123456789', 'github');
$theme = $registrar->theme($data['theme'], 'acme/example-theme', '987654321', 'github');
$plugin->register();
$theme->register();
echo json_encode(array('activation' => $activation, 'hooks' => count($GLOBALS['windows_portability_hooks']), 'package' => $data['package'], 'plugin' => $plugin->status(), 'theme' => $theme->status()), JSON_THROW_ON_ERROR);
PHP;
		return RuntimeProbeHarness::run_probe( $this->workspace . '/php-tmp', $body, $data );
	}
}
