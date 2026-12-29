<?php
/**
 * Theme self-registration timing and theme operation-cutoff deferral tests.
 *
 * @package RAN\WPReleaseUpdater\V1\Tests\Runtime
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Tests\Support\RuntimeProbeHarness;

/**
 * Verifies active-theme registration before `after_setup_theme` and deferral of late theme declarations.
 */
final class ThemeActivationTimingTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = RuntimeProbeHarness::create_workspace( 'theme-activation-timing' );
		RuntimeProbeHarness::write_theme( $this->root, 'active-theme', 'https://github.com/acme/active-theme' );
		RuntimeProbeHarness::write_theme( $this->root, 'inactive-theme', 'https://github.com/acme/inactive-theme' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		RuntimeProbeHarness::remove_tree( $this->root );
	}

	public function test_theme_self_registration_before_the_boundary_activates_and_its_native_callback_starts_the_theme_cutoff(): void {
		$result = $this->probe(
			<<<'PHP'
$active = null;
add_action('after_setup_theme', static function () use ($data, &$active): void {
	$registrar = require $data['bootstrap'];
	$active = $registrar->theme($data['active'], 'acme/active-theme', '123456789', 'github', 'stable', 'disabled');
	$active->register();
}, 10, 0);
do_action('after_setup_theme');
$before = $active->status();
$answer = apply_filters('update_themes_github.com', 'unchanged', array('Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/active-theme'), 'active-theme', array());
$after = $active->status();
$hookCount = 0;
foreach ($GLOBALS['wp_filter'] as $hook) foreach ($hook->callbacks as $callbacks) $hookCount += count($callbacks);
echo json_encode(array('before' => $before, 'after' => $after, 'answer' => $answer, 'hooks' => $hookCount));
PHP
		);

		self::assertSame( 'target_active', $result['before']['code'] );
		self::assertTrue( $result['before']['hooks_registered'] );
		self::assertFalse( $result['answer'] );
		self::assertSame( '1.0.0', $result['after']['native']['installed_version'] );
		self::assertNull( $result['after']['native']['last_check'] );
		self::assertSame( 18, $result['hooks'] );
	}

	public function test_direct_inactive_theme_declaration_after_theme_cutoff_is_deferred_without_native_work_or_hooks(): void {
		$result = $this->probe(
			<<<'PHP'
$active = null;
add_action('after_setup_theme', static function () use ($data, &$active): void {
	$registrar = require $data['bootstrap'];
	$active = $registrar->theme($data['active'], 'acme/active-theme', '123456789', 'github', 'stable', 'disabled');
	$active->register();
}, 10, 0);
do_action('after_setup_theme');
apply_filters('update_themes_github.com', false, array('Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/active-theme'), 'active-theme', array());
$beforeHooks = 0;
foreach ($GLOBALS['wp_filter'] as $hook) foreach ($hook->callbacks as $callbacks) $beforeHooks += count($callbacks);
$calls = 0;
$inactive = (require $data['bootstrap'])->theme($data['inactive'], 'acme/inactive-theme', '987654321', 'github', 'stable', 'manual', static function () use (&$calls): string { ++$calls; return 'secret'; });
$registered = $inactive->register();
$afterHooks = 0;
foreach ($GLOBALS['wp_filter'] as $hook) foreach ($hook->callbacks as $callbacks) $afterHooks += count($callbacks);
echo json_encode(array('registered' => $registered, 'status' => $inactive->status(), 'diagnostics' => $inactive->diagnostics(), 'calls' => $calls, 'before_hooks' => $beforeHooks, 'after_hooks' => $afterHooks));
PHP
		);

		self::assertTrue( $result['registered'] );
		self::assertSame( 'deferred', $result['status']['state'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['status']['code'] );
		self::assertFalse( $result['status']['hooks_registered'] );
		self::assertNull( $result['status']['native'] );
		self::assertSame(
			array(
				'state'       => 'deferred',
				'diagnostics' => array( array( 'code' => 'declaration_deferred_operation_started' ) ),
			),
			$result['diagnostics']
		);
		self::assertSame( 0, $result['calls'] );
		self::assertSame( 18, $result['before_hooks'] );
		self::assertSame( $result['before_hooks'], $result['after_hooks'] );
	}

	/** @return array<int|string,mixed> */
	private function probe( string $body ): array {
		$runtime = RuntimeProbeHarness::copy_full_runtime( $this->root . '/runtime', '0.1.0-beta.2' );
		$data    = array(
			'active'    => $this->root . '/active-theme/style.css',
			'bootstrap' => $runtime . '/bootstrap.php',
			'hooks'     => dirname( __DIR__ ) . '/Support/WordPressHookFixture.php',
			'inactive'  => $this->root . '/inactive-theme/style.css',
			'root'      => $this->root,
		);
		return RuntimeProbeHarness::run_probe(
			$this->root,
			$body,
			$data,
			'define("WP_PLUGIN_DIR", $data["root"]); require $data["hooks"]; $GLOBALS["wpdb"]=new stdClass(); $GLOBALS["wp_theme_directories"]=array($data["root"]); $GLOBALS["wp_version"]="6.8.0";'
		);
	}
}
