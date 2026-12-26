<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * Verifies the refined plugin()/theme() API defaults, Update URI inference,
 * duplicate deduplication, and non-manifest repository_id invariants.
 */
final class RefinedRegistrarApiTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/ran-refined-api-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture plugin/theme tree.
		mkdir( $this->root . '/plugins/example-plugin', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture theme tree.
		mkdir( $this->root . '/themes/example-theme', 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove_tree( $this->root );
	}

	public function test_github_infers_repository_from_update_uri_and_deduplicates_mixed_registrations(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$this->write_theme( 'example-theme', 'https://github.com/acme/example-theme' );

		$res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$p1 = $r->plugin( plugin_file: $data['plugin'], repository_id: '123456789' );
$p2 = $r->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: '123456789' );
$t1 = $r->theme( stylesheet_file: $data['theme'], repository_id: '987654321' );
$queued = [ $p1->register(), $p2->register(), $t1->register() ];
$pre = [ $p1->status()['code'], $p2->status()['code'], $t1->status()['code'] ];
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [
	'queued' => $queued,
	'pre'    => $pre,
	'p1'     => $p1->status()['code'],
	'p2'     => $p2->status()['code'],
	't1'     => $t1->status()['code'],
] );
PHP
		);

		self::assertSame( array( true, true, true ), $res['queued'] );
		self::assertSame( array( 'target_queued', 'target_queued', 'target_queued' ), $res['pre'] );
		self::assertSame( 'target_active', $res['p1'] );
		self::assertSame( 'target_active', $res['p2'] );
		self::assertSame( 'target_active', $res['t1'] );
	}

	public function test_json_manifest_three_line_defaults_repository_and_folder_slug_and_deduplicates(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		$res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$m = $r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' );
$h1 = $m->plugin( $data['plugin'] );
$h2 = $m->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$ok = [ $h1->register(), $h2->register() ];
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'ok' => $ok, 'h1' => $h1->status()['code'], 'h2' => $h2->status()['code'] ] );
PHP
		);

		self::assertSame( array( true, true ), $res['ok'] );
		self::assertSame( 'target_active', $res['h1'] );
		self::assertSame( 'target_active', $res['h2'] );
	}

	public function test_non_manifest_sources_require_repository_id_and_surface_in_site_health(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		$res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$gh = $r->plugin( $data['plugin'] );
$gh_ok = $gh->register();

$custom_obj = new class {
	public function source_identity(): string { return 'gitlab'; }
	public function web_origin(): string { return 'https://gitlab.example.com'; }
	public function list_releases( array $c ): array { unset( $c ); return [ 'ok' => true, 'candidates' => [] ]; }
	public function resolve_release( string $id, ?string $tag = null ): array { unset( $id, $tag ); return [ 'ok' => false, 'code' => 'release_unavailable' ]; }
};
$ws = $r->with_source( $custom_obj )->plugin( $data['plugin'] );
$ws_ok = $ws->register();

$wrs = $r->with_release_source(
	'gitea',
	'https://gitea.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( $data['plugin'] );
$wrs_ok = $wrs->register();

$positional = $r->plugin( $data['plugin'], '123456789' );
$pos_ok = $positional->register();

$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$tests = [];
foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? [] as $cb ) {
	$tests = $cb( $tests );
}
$health = isset( $tests['direct']['ran_wp_release_updater_status']['test'] )
	? ( $tests['direct']['ran_wp_release_updater_status']['test'] )()
	: null;

echo json_encode( [
	'gh'         => [ $gh->status()['declaration_accepted'], $gh->status()['code'], $gh->register() ],
	'ws'         => [ $ws->status()['declaration_accepted'], $ws->status()['code'], $ws->register() ],
	'wrs'        => [ $wrs->status()['declaration_accepted'], $wrs->status()['code'], $wrs->register() ],
	'positional' => [ $positional->status()['declaration_accepted'], $positional->status()['code'], $positional->register() ],
	'late_gh'    => $r->plugin( $data['plugin'] )->register(),
	'health'     => $health,
] );
PHP
		);

		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['gh'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['ws'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['wrs'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['positional'] );
		self::assertFalse( $res['late_gh'] );
		self::assertSame( 'recommended', $res['health']['status'] ?? null );
		self::assertStringContainsString( 'repository_identity_invalid', (string) ( $res['health']['description'] ?? '' ) );
	}

	public function test_empty_strings_and_canonical_update_uri_without_repository_fail_immediately(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		$res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$m = $r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' );
$empty_repo = $m->plugin( plugin_file: $data['plugin'], repository: '', repository_id: 'example-plugin' );
$empty_id   = $m->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: '' );
$custom_uri = $r->json_manifest(
	'https://releases.example.com/acme/example-plugin/releases.json',
	canonical_update_uri: 'https://releases.example.com/custom/path'
)->plugin( $data['plugin'] );
$explicit_subpath = $r->json_manifest(
	'https://releases.example.com/git/acme/example-plugin/releases.json',
	canonical_update_uri: 'https://releases.example.com/acme/example-plugin'
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin' );
$empty_repo->register();
$empty_id->register();
$custom_uri->register();
$explicit_subpath->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$post_oks = [
	$m->plugin( plugin_file: $data['plugin'], repository: '', repository_id: 'example-plugin' )->register(),
	$m->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: '' )->register(),
	$r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json', canonical_update_uri: 'https://releases.example.com/custom/path' )->plugin( $data['plugin'] )->register(),
	$explicit_subpath->register(),
];
echo json_encode( [
	'post_oks'   => $post_oks,
	'empty_repo' => [ $empty_repo->status()['declaration_accepted'], $empty_repo->status()['code'] ],
	'empty_id'   => [ $empty_id->status()['declaration_accepted'], $empty_id->status()['code'] ],
	'custom_uri' => [ $custom_uri->status()['declaration_accepted'], $custom_uri->status()['code'] ],
	'subpath'    => $explicit_subpath->status()['code'],
] );
PHP
		);

		self::assertSame( array( false, false, false, true ), $res['post_oks'] );
		self::assertSame( array( false, 'repository_locator_invalid' ), $res['empty_repo'] );
		self::assertSame( array( false, 'repository_identity_invalid' ), $res['empty_id'] );
		self::assertSame( array( false, 'repository_locator_invalid' ), $res['custom_uri'] );
		self::assertSame( 'target_active', $res['subpath'] );
	}

	public function test_inferred_repository_rejects_wrong_host_extra_path_segments_and_dot_git_suffix(): void {
		$cases = array(
			'wrong host' => 'https://other.example.com/acme/example-plugin',
			'extra path' => 'https://github.com/acme/example-plugin/releases',
			'dot git'    => 'https://github.com/acme/example-plugin.git',
		);
		foreach ( $cases as $label => $update_uri ) {
			$this->write_plugin( 'example-plugin', $update_uri );
			$res = $this->run_probe(
				<<<'PHP'
$r = require $data['bootstrap'];
$h = $r->plugin( plugin_file: $data['plugin'], repository_id: '123456789' );
$ok = $h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'ok' => $ok, 'code' => $h->status()['code'] ] );
PHP
			);
			self::assertTrue( $res['ok'], $label );
			self::assertSame( 'installed_update_uri_mismatch', $res['code'], $label );
		}

		// Also verify .git suffix is rejected on json_manifest() inferred repository.
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin.git' );
		$manifest_res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$h = $r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' )->plugin( $data['plugin'] );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'code' => $h->status()['code'] ] );
PHP
		);
		self::assertSame( 'installed_update_uri_mismatch', $manifest_res['code'] );
	}

	public function test_older_protocol_16_bootstrap_classes_coexist_with_newer_json_manifest_and_runtime(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		$old_copy = $this->copy_runtime_tree( 'older-p16', '0.9.0' );
		// Strip newly added methods from SelectedRuntimeState to simulate an older protocol-16 candidate copy.
		$state_path = $old_copy . '/src/Runtime/SelectedRuntimeState.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read current SelectedRuntimeState source to build an exact older protocol-16 subset.
		$state_src = (string) file_get_contents( $state_path );
		$older_src = (string) preg_replace(
			'/public function (?:record_rejected_target|rejected_targets|set_runtime_version|runtime_version)\b.*?\n\t\}/s',
			'',
			$state_src
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write older protocol-16 SelectedRuntimeState fixture.
		file_put_contents( $state_path, $older_src );

		// 1. When an older protocol-16 copy IS the selected copy, runtime.php handles its narrower SelectedRuntimeState cleanly.
		$elected_old = $this->run_probe(
			<<<'PHP'
$r = require $data['older_bootstrap'];
$h = $r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' )
	->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$ok = $h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$tests = [];
foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? [] as $cb ) {
	$tests = $cb( $tests );
}
$health = isset( $tests['direct']['ran_wp_release_updater_status']['test'] )
	? ( $tests['direct']['ran_wp_release_updater_status']['test'] )()
	: null;
echo json_encode( [
	'has_old_state' => ! method_exists( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::class, 'runtime_version' ),
	'ok'            => $ok,
	'code'          => $h->status()['code'],
	'health_status' => $health['status'] ?? null,
] );
PHP
			,
			array(
				'older_bootstrap' => $old_copy . '/bootstrap.php',
			)
		);
		self::assertTrue( $elected_old['has_old_state'] );
		self::assertTrue( $elected_old['ok'] );
		self::assertSame( 'target_active', $elected_old['code'] );
		self::assertSame( 'good', $elected_old['health_status'] );

		// 2. When a losing copy illegally preloads SelectedRuntimeState before a newer copy wins, activation fails closed.
		$preloaded_losing = $this->run_probe(
			<<<'PHP'
require_once $data['older_state'];
require $data['older_bootstrap'];
require $data['bootstrap'];
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( $act );
PHP
			,
			array(
				'older_state'     => $state_path,
				'older_bootstrap' => $old_copy . '/bootstrap.php',
			)
		);
		self::assertFalse( $preloaded_losing['loaded'] );
		self::assertSame( 'runtime_load_failed', $preloaded_losing['code'] );
	}

	public function test_protocol_conflict_and_failed_check_persist_to_site_health_and_wp_cli(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		// 1. Protocol conflict (e.g. foreign/older-protocol broker already in global slot) surfaces critical Site Health.
		$conflict = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new class {
	public function protocol_version(): int { return 15; }
};
$r = require $data['bootstrap'];
$tests = [];
foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? [] as $cb ) {
	$tests = $cb( $tests );
}
$health = isset( $tests['direct']['ran_wp_release_updater_status']['test'] )
	? ( $tests['direct']['ran_wp_release_updater_status']['test'] )()
	: null;
echo json_encode( [ 'health' => $health ] );
PHP
		);
		self::assertSame( 'critical', $conflict['health']['status'] ?? null );
		self::assertStringContainsString( 'protocol_conflict_inactive', (string) ( $conflict['health']['description'] ?? '' ) );

		// 2. Cross-request failure persistence: a failed check in Request 1 surfaces in Site Health and WP-CLI in Request 2, and clears after Request 3 succeeds.
		$store_file = $this->root . '/site-options.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Initialize cross-request fake site option store.
		file_put_contents( $store_file, '{}' );

		$opt_helpers = <<<'PHP'
function get_site_option( string $name, mixed $default = false ): mixed {
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	return is_array( $all ) && array_key_exists( $name, $all ) ? $all[ $name ] : $default;
}
function update_site_option( string $name, mixed $value ): bool {
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	$all = is_array( $all ) ? $all : [];
	$all[ $name ] = $value;
	file_put_contents( $GLOBALS['ran_store_file'], json_encode( $all, JSON_THROW_ON_ERROR ) );
	return true;
}
function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['ran_test_hooks'][ $tag ] ?? [] as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function get_site_transient( string $name ): mixed {
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	$raw = is_array( $all ) && isset( $all['__transients'][ $name ] ) ? $all['__transients'][ $name ] : null;
	if ( ! is_string( $raw ) ) {
		return false;
	}
	$decoded = json_decode( $raw, false );
	if ( ! is_object( $decoded ) ) {
		return false;
	}
	foreach ( array( 'response', 'no_update', 'checked', 'ran_wp_release_updater_last_check', 'ran_wp_release_updater_metadata_offers', 'ran_wp_release_updater_conditional' ) as $prop ) {
		if ( isset( $decoded->$prop ) && is_object( $decoded->$prop ) ) {
			$decoded->$prop = json_decode( json_encode( $decoded->$prop, JSON_THROW_ON_ERROR ), true );
		}
	}
	return $decoded;
}
function set_site_transient( string $name, mixed $value, int $exp = 0 ): bool {
	unset( $exp );
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	$all = is_array( $all ) ? $all : [];
	$all['__transients'][ $name ] = json_encode( $value, JSON_THROW_ON_ERROR );
	file_put_contents( $GLOBALS['ran_store_file'], json_encode( $all, JSON_THROW_ON_ERROR ) );
	return true;
}
function get_current_blog_id(): int { return 1; }
function do_action( string $tag, mixed ...$args ): void { unset( $tag, $args ); }
PHP;

		// Request 1: check fails with repository_access_unavailable.
		$req1 = $this->run_probe(
			"\$GLOBALS['ran_store_file'] = \$data['store'];\n" . $opt_helpers . <<<'PHP'
$r = require $data['bootstrap'];
$h = $r->with_release_source(
	'custom',
	'https://releases.example.com',
	static fn ( array $c ): array => [ 'ok' => false, 'code' => 'repository_access_unavailable' ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$report = apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', 'example-plugin/example-plugin.php' );
echo json_encode( [ 'report' => $report ] );
PHP
			,
			array( 'store' => $store_file )
		);
		self::assertSame( 'failed', $req1['report']['status'] ?? null );

		// Request 2 (cold process, NO check executed): Site Health and WP-CLI still see the persisted failure.
		$req2 = $this->run_probe(
			"\$GLOBALS['ran_store_file'] = \$data['store'];\n" . $opt_helpers . <<<'PHP'
define( 'WP_CLI', true );
class WP_CLI {
	public static array $commands = [];
	public static array $logs     = [];
	public static function add_command( string $name, callable $cb ): void { self::$commands[ $name ] = $cb; }
	public static function log( string $msg ): void { self::$logs[] = $msg; }
}
$r = require $data['bootstrap'];
$h = $r->with_release_source(
	'custom',
	'https://releases.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$tests = [];
foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? [] as $cb ) {
	$tests = $cb( $tests );
}
$health = ( $tests['direct']['ran_wp_release_updater_status']['test'] )();
( WP_CLI::$commands['ran-release-updater status'] )();
echo json_encode( [ 'health' => $health, 'cli' => WP_CLI::$logs ] );
PHP
			,
			array( 'store' => $store_file )
		);
		self::assertSame( 'recommended', $req2['health']['status'] ?? null );
		self::assertStringContainsString( 'repository_access_unavailable', (string) ( $req2['health']['description'] ?? '' ) );
		self::assertStringContainsString( 'repository_access_unavailable', implode( "\n", $req2['cli'] ) );

		// Request 3: healthy check clears the persisted failure so Site Health returns to good.
		$req3 = $this->run_probe(
			"\$GLOBALS['ran_store_file'] = \$data['store'];\n" . $opt_helpers . <<<'PHP'
$r = require $data['bootstrap'];
$h = $r->with_release_source(
	'custom',
	'https://releases.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', 'example-plugin/example-plugin.php' );
$tests = [];
foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? [] as $cb ) {
	$tests = $cb( $tests );
}
echo json_encode( [ 'health' => ( $tests['direct']['ran_wp_release_updater_status']['test'] )() ] );
PHP
			,
			array( 'store' => $store_file )
		);
		self::assertSame( 'good', $req3['health']['status'] ?? null );
		// Verify last-check persistence lives on the update transient sidecar and never creates a permanent wp_options row.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect fake option/transient store.
		$persisted_store = json_decode( (string) file_get_contents( $store_file ), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $persisted_store );
		self::assertArrayNotHasKey( 'ran_wp_release_updater_last_check_v1', $persisted_store );
		self::assertArrayHasKey( '__transients', $persisted_store );
	}

	public function test_custom_source_named_json_manifest_still_requires_repository_id_and_cron_registers_site_health(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		$res = $this->run_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$h = $r->with_release_source(
	'json_manifest',
	'https://releases.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin' );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'status' => $h->status() ] );
PHP
		);
		self::assertFalse( $res['status']['declaration_accepted'] ?? true );
		self::assertSame( 'repository_identity_invalid', $res['status']['code'] ?? null );

		// Scheduled WP-Cron checks (is_admin() === false, DOING_CRON === true) still attach site_status_tests.
		$script    = $this->root . '/probe-cron-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$cron_data = array(
			'plugins'   => $this->root . '/plugins',
			'themes'    => $this->root . '/themes',
			'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php',
			'plugin'    => $this->root . '/plugins/example-plugin/example-plugin.php',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Pass fixture paths into isolated subprocess.
		$encoded = var_export( json_encode( $cron_data, JSON_THROW_ON_ERROR ), true );
		$code    = "<?php\n"
			. '$data = json_decode(' . $encoded . ", true, 16, JSON_THROW_ON_ERROR);\n"
			. "define('WP_PLUGIN_DIR', \$data['plugins']);\n"
			. "define('FS_METHOD', 'direct');\n"
			. "define('DOING_CRON', true);\n"
			. "\$GLOBALS['wp_theme_directories'] = [\$data['themes']];\n"
			. "\$GLOBALS['wp_version'] = '6.8.0';\n"
			. "\$GLOBALS['wpdb'] = new class { public string \$options = 'wp_options'; public string \$base_prefix = 'wp_'; };\n"
			. "\$GLOBALS['ran_test_hooks'] = [];\n"
			. "function add_filter(string \$h, callable \$c, int \$p = 10, int \$a = 1): bool { \$GLOBALS['ran_test_hooks'][\$h][] = \$c; return true; }\n"
			. "function add_action(string \$h, callable \$c, int \$p = 10, int \$a = 1): bool { return add_filter(\$h, \$c, \$p, \$a); }\n"
			. "function is_admin(): bool { return false; }\n"
			. "function doing_action(string \$h = ''): bool { return false; }\n"
			. "function did_action(string \$h): int { return 0; }\n"
			. "\$r = require \$data['bootstrap'];\n"
			. "\$r->plugin(plugin_file: \$data['plugin'], repository: 'acme/example-plugin', repository_id: '42')->register();\n"
			. "\$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0']);\n"
			. "echo json_encode(['has_health' => isset(\$GLOBALS['ran_test_hooks']['site_status_tests'])]);\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated cron subprocess fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated cron subprocess.
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $out, $status );
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$cron = json_decode( implode( "\n", $out ), true, 16, JSON_THROW_ON_ERROR );
		self::assertTrue( $cron['has_health'] ?? false );
	}

	public function test_two_copy_json_manifest_loads_from_winner_and_deduplicates_origins_and_github_case(): void {
		$copy_low  = $this->copy_runtime_tree( 'low-jm', '1.0.0' );
		$copy_high = $this->copy_runtime_tree( 'high-jm', '1.1.0' );
		// Make the losing copy's json-manifest.php throw if ever required.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Inject sentinel in losing copy json-manifest.php to prove winner-root loading.
		file_put_contents( $copy_low . '/json-manifest.php', "<?php throw new RuntimeException('losing-copy-manifest-loaded');\n" );
		// Record a marker when the winning copy's json-manifest.php is required.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning copy json-manifest.php to append test sentinel.
		$high_jm = (string) file_get_contents( $copy_high . '/json-manifest.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Mark winning copy json-manifest.php execution.
		file_put_contents( $copy_high . '/json-manifest.php', str_replace( 'declare(strict_types=1);', "declare(strict_types=1);\n\$GLOBALS['ran_winner_jm_loaded'] = true;", $high_jm ) );

		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		// Also write a second plugin with mixed-case GitHub Update URI.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated second plugin directory.
		mkdir( $this->root . '/plugins/gh-case', 0700, true );
		$this->write_plugin( 'gh-case', 'https://github.com/Acme/GH-Case' );

		$res = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_winner_jm_loaded'] = false;
$r_low  = require $data['low'] . '/bootstrap.php';
$r_high = require $data['high'] . '/bootstrap.php';

// Register the same json_manifest target via both copies with reversed/mixed-case allowed_download_origins.
$h1 = $r_low->json_manifest( 'https://releases.example.com/releases.json', [ 'https://CDN-B.example.com', 'https://cdn-a.example.com' ] )->plugin( $data['plugin'] );
$h2 = $r_high->json_manifest( 'https://releases.example.com/releases.json', [ 'https://cdn-a.example.com', 'https://cdn-b.example.com' ] )->plugin( $data['plugin'] );
$h1->register();
$h2->register();

// Register mixed-case GitHub Update URI (inferred) alongside explicit lowercase repository.
$g1 = $r_low->plugin( $data['plugins'] . '/gh-case/gh-case.php', repository_id: '555' );
$g2 = $r_high->plugin( $data['plugins'] . '/gh-case/gh-case.php', repository: 'acme/gh-case', repository_id: '555' );
$g1->register();
$g2->register();

$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [
	'loaded'    => $act['loaded'],
	'winner_jm' => $GLOBALS['ran_winner_jm_loaded'],
	'h1'        => $h1->status()['code'],
	'h2'        => $h2->status()['code'],
	'g1'        => $g1->status()['code'],
	'g2'        => $g2->status()['code'],
] );
PHP
			,
			array(
				'low'  => $copy_low,
				'high' => $copy_high,
			)
		);
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['winner_jm'] );
		self::assertSame( 'target_active', $res['h1'] );
		self::assertSame( 'target_active', $res['h2'] );
		self::assertSame( 'target_active', $res['g1'] );
		self::assertSame( 'target_active', $res['g2'] );
	}

	public function test_older_copy_buffers_new_optional_declaration_key_for_elected_newer_validator(): void {
		$copy_low  = $this->copy_runtime_tree( 'low-opt', '1.0.0' );
		$copy_high = $this->copy_runtime_tree( 'high-opt', '1.1.0' );
		// Add a future optional declaration key ONLY in copy_high's RequestProtocolValidator.
		$val_path = $copy_high . '/src/Runtime/RequestProtocolValidator.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning copy validator for future-key test fixture.
		$val_src = (string) file_get_contents( $val_path );
		$updated = str_replace(
			'$has_custom = self::validate_optional_source( $value, $keys );',
			"if ( array_key_exists( 'future_1_1_flag', \$value ) ) { \$keys[] = 'future_1_1_flag'; }\n\t\t\$has_custom = self::validate_optional_source( \$value, \$keys );",
			$val_src
		);
		self::assertNotSame( $val_src, $updated );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write winning copy validator fixture with future optional key.
		file_put_contents( $val_path, $updated );

		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$res = $this->run_probe(
			<<<'PHP'
$r_low  = require $data['low'] . '/bootstrap.php';
$r_high = require $data['high'] . '/bootstrap.php';
$before_loaded = array(
	'validator' => class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false ),
	'state'     => class_exists( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::class, false ),
);
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$base = array(
	'target_type'              => 'plugin',
	'installed_file'           => $data['plugin'],
	'provider_code'            => 'github',
	'repository_locator'       => 'acme/example-plugin',
	'repository_identity'      => '123',
	'channel'                  => 'stable',
	'update_policy'            => 'manual',
	'credential_resolver'      => null,
	'maximum_artifact_bytes'   => 52428800,
	'operation_guard'          => null,
	'native_mutation_begin'    => null,
	'native_mutation_complete' => null,
	'descriptor_admission'     => null,
);
$good = $broker->register_target( $base + array( 'future_1_1_flag' => true ) );
$bad  = $broker->register_target( $base + array( 'unknown_bogus_key' => true ) );
$act  = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'before_loaded'  => $before_loaded,
	'validator_file' => ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class ) )->getFileName(),
	'good_queued'    => $good['accepted'],
	'good_status'    => $broker->target_status( $good['submission_id'] )['code'],
	'bad_status'     => $broker->target_status( $bad['submission_id'] ),
	'logical_count'  => $broker->diagnostics()['logical_target_count'],
	'loaded'         => $act['loaded'],
) );
PHP
			,
			array(
				'low'  => $copy_low,
				'high' => $copy_high,
			)
		);
		self::assertSame(
			array(
				'validator' => false,
				'state'     => false,
			),
			$res['before_loaded']
		);
		self::assertSame( realpath( $copy_high . '/src/Runtime/RequestProtocolValidator.php' ), realpath( (string) $res['validator_file'] ) );
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['good_queued'] );
		self::assertSame( 'target_active', $res['good_status'] );
		self::assertSame( 'declaration_invalid', $res['bad_status']['code'] );
		self::assertFalse( $res['bad_status']['declaration_accepted'] );
		self::assertFalse( $res['bad_status']['hooks_registered'] );
		self::assertSame( 1, $res['logical_count'] );
	}

	public function test_json_manifest_coexists_with_pre_hardening_protocol_16_copy_in_both_load_orders(): void {
		$copy_old = $this->copy_runtime_tree( 'old-p16', '1.0.0' );
		$copy_new = $this->copy_runtime_tree( 'new-p16', '1.1.0' );
		// Simulate an already-released protocol-16 copy whose validator requires source_spec.package_root and loads eagerly.
		$old_val_path = $copy_old . '/src/Runtime/RequestProtocolValidator.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read copy validator to emulate pre-hardening protocol-16 rule.
		$old_val_src = (string) file_get_contents( $old_val_path );
		$old_val_upd = str_replace(
			"( ! array_key_exists( 'package_root', \$s ) || is_string( \$s['package_root'] ) )",
			"is_string( \$s['package_root'] ?? null )",
			$old_val_src
		);
		self::assertNotSame( $old_val_src, $old_val_upd );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write emulated pre-hardening protocol-16 validator.
		file_put_contents( $old_val_path, $old_val_upd );
		// Also mark winning copy's json-manifest.php to prove runtime_root (not caller package_root) is executed.
		$new_jm = $copy_new . '/json-manifest.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning json-manifest factory for load marker.
		$new_jm_src = (string) file_get_contents( $new_jm );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Add load marker to winning json-manifest factory.
		file_put_contents( $new_jm, str_replace( 'declare(strict_types=1);', "declare(strict_types=1);\n\$GLOBALS['ran_new_jm_loaded'] = true;", $new_jm_src ) );

		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		foreach ( array( 'old_first', 'new_first' ) as $order ) {
			$res = $this->run_probe(
				<<<'PHP'
$GLOBALS['ran_new_jm_loaded'] = false;
if ( 'old_first' === $data['order'] ) {
	$r_old = require $data['old'] . '/bootstrap.php';
	$r_new = require $data['new'] . '/bootstrap.php';
} else {
	$r_new = require $data['new'] . '/bootstrap.php';
	$r_old = require $data['old'] . '/bootstrap.php';
}
$h_old = $r_old->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'] );
$h_new = $r_new->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'] );
$h_old->register();
$h_new->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded'    => $act['loaded'],
	'new_jm'    => $GLOBALS['ran_new_jm_loaded'],
	'old_code'  => $h_old->status()['code'],
	'new_code'  => $h_new->status()['code'],
) );
PHP
				,
				array(
					'old'   => $copy_old,
					'new'   => $copy_new,
					'order' => $order,
				)
			);
			self::assertTrue( $res['loaded'], $order );
			self::assertTrue( $res['new_jm'], $order );
			self::assertSame( 'target_active', $res['old_code'], $order );
			self::assertSame( 'target_active', $res['new_code'], $order );
		}

		// Preloading RequestProtocolValidator from a losing registered candidate root before election must fail closed.
		$preloaded_validator = $this->run_probe(
			<<<'PHP'
require_once $data['old'] . '/src/Runtime/RequestProtocolValidator.php';
require $data['old'] . '/bootstrap.php';
require $data['new'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( $act );
PHP
			,
			array(
				'old' => $copy_old,
				'new' => $copy_new,
			)
		);
		self::assertFalse( $preloaded_validator['loaded'] );
		self::assertSame( 'runtime_load_failed', $preloaded_validator['code'] );
	}

	public function test_symlinked_plugin_slug_resolution_and_direct_filesystem_memoization(): void {
		$real_dir = $this->root . '/external-plugins/symlinked-plugin';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real target directory for symlinked plugin slug test.
		mkdir( $real_dir . '/vendor/ran-wp-release-updater', 0700, true );
		$link_dir = $this->root . '/plugins/symlinked-plugin';
		symlink( $real_dir, $link_dir );

		$res = $this->run_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/RequestProtocolValidator.php';
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
$GLOBALS['wp_plugin_paths'] = array( $data['link_dir'] => $data['real_dir'] );
$slug_from_real = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::copy_slug_from_path( $data['real_dir'] . '/vendor/ran-wp-release-updater' );

$GLOBALS['ran_fs_calls'] = 0;
function get_filesystem_method(): string {
	++$GLOBALS['ran_fs_calls'];
	return 'direct';
}
\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
$a = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$b = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$c = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();

echo json_encode( array(
	'slug'     => $slug_from_real,
	'results'  => array( $a, $b, $c ),
	'fs_calls' => $GLOBALS['ran_fs_calls'],
) );
PHP
			,
			array(
				'link_dir' => $link_dir,
				'real_dir' => $real_dir,
			)
		);
		self::assertSame( 'symlinked-plugin', $res['slug'] );
		self::assertSame( array( true, true, true ), $res['results'] );
		self::assertSame( 1, $res['fs_calls'] );

		$fallback = $this->run_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
function wp_get_wp_version(): string {
	return '6.9-beta1';
}
$GLOBALS['wp_version']    = 'invalid';
$wp_ver                   = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::current_wordpress_version();
$versions                 = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::runtime_versions();
$with_const               = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$GLOBALS['wp_filesystem'] = new stdClass();
$with_foreign_fs          = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
echo json_encode(
	array(
		'wp_ver'          => $wp_ver,
		'runtime_wp'      => is_array( $versions ) ? $versions[1] : null,
		'with_const'      => $with_const,
		'with_foreign_fs' => $with_foreign_fs,
	)
);
PHP
		);
		self::assertSame( '6.9.0-beta.1', $fallback['wp_ver'] );
		self::assertSame( '6.9.0-beta.1', $fallback['runtime_wp'] );
		self::assertTrue( $fallback['with_const'] );
		self::assertFalse( $fallback['with_foreign_fs'] );
	}

	public function test_custom_source_with_github_provider_keeps_case_sensitive_dedup_and_empty_boot_handles_legacy_state(): void {
		$copy_old = $this->copy_runtime_tree( 'old-state', '1.0.0' );
		$copy_new = $this->copy_runtime_tree( 'new-state', '1.1.0' );
		// Remove rejected_targets() from copy_old's SelectedRuntimeState to emulate an already-loaded pre-hardening copy.
		$state_path = $copy_old . '/src/Runtime/SelectedRuntimeState.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read legacy SelectedRuntimeState fixture.
		$state_src = (string) file_get_contents( $state_path );
		$state_upd = (string) preg_replace( '/public function rejected_targets\(\): array \{.*?\n\t\}/s', '', $state_src );
		self::assertNotSame( $state_src, $state_upd );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write legacy SelectedRuntimeState fixture without rejected_targets().
		file_put_contents( $state_path, $state_upd );

		// 1. Empty boot batch (release-only consumer) with elected legacy SelectedRuntimeState activates cleanly.
		$empty = $this->run_probe(
			<<<'PHP'
require $data['old'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'code' => $act['code'] ) );
PHP
			,
			array(
				'old' => $copy_old,
			)
		);
		self::assertTrue( $empty['loaded'] );
		self::assertSame( 'runtime_active', $empty['code'] );

		// 2. Custom source using provider: 'github' must NOT be treated as built-in GitHub for case-insensitive dedup.
		$this->write_plugin( 'example-plugin', 'https://git.example.com/Acme/Package' );
		$conflict = $this->run_probe(
			<<<'PHP'
$r    = require $data['bootstrap'];
$list = static fn (): array => array( 'ok' => true, 'candidates' => array() );
$resv = static fn (): array => array( 'ok' => false, 'code' => 'release_unavailable' );
$src  = $r->with_release_source( 'custom-git', 'https://git.example.com', $list, $resv );
$h1   = $src->plugin( $data['plugin'], repository: 'Acme/Package', repository_id: '55', provider: 'github' );
$h2   = $src->plugin( $data['plugin'], repository: 'acme/package', repository_id: '55', provider: 'github' );
$h1->register();
$h2->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded' => $act['loaded'],
	'h1'     => $h1->status()['code'],
	'h2'     => $h2->status()['code'],
) );
PHP
		);
		self::assertTrue( $conflict['loaded'] );
		self::assertSame( 'target_active', $conflict['h1'] );
		self::assertSame( 'target_declaration_conflict', $conflict['h2'] );
	}

	public function test_symlinked_runtime_entrypoint_loads_lifecycle_and_manifest_from_elected_root(): void {
		$this->write_plugin( 'example-plugin', 'https://releases.example.com/acme/package' );

		// 1. In-root symlinked runtime.php pointing inside the elected root loads lifecycle & manifest files from the elected root.
		$in_root_elected = $this->copy_runtime_tree( 'elected-symlink-in-root', '1.2.0' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create in-root subdirectory for contained symlink entrypoint test.
		mkdir( $in_root_elected . '/entry', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move runtime.php inside an elected-root subdirectory.
		rename( $in_root_elected . '/runtime.php', $in_root_elected . '/entry/runtime.php' );
		self::assertTrue( symlink( $in_root_elected . '/entry/runtime.php', $in_root_elected . '/runtime.php' ) );

		$in_root = $this->run_probe(
			<<<'PHP'
$r = require $data['copy'] . '/bootstrap.php';
$h = $r->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'], repository: 'acme/package' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded'       => $act['loaded'],
	'code'         => $act['code'],
	'target'       => $h->status()['code'],
	'updater_file' => ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class ) )->getFileName(),
) );
PHP
			,
			array( 'copy' => $in_root_elected )
		);
		self::assertTrue( $in_root['loaded'] );
		self::assertSame( 'runtime_active', $in_root['code'] );
		self::assertSame( 'target_active', $in_root['target'] );
		self::assertSame( realpath( $in_root_elected ) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'WordPress' . DIRECTORY_SEPARATOR . 'NativePackageUpdater.php', $in_root['updater_file'] );

		// 2. Out-of-root symlinked root files (runtime.php, bootstrap.php, json-manifest.php) are refused at election.
		$decoy = $this->copy_runtime_tree( 'decoy-runtime-target', '1.0.0' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plant a throwing decoy manifest outside the elected root.
		file_put_contents( $decoy . '/json-manifest.php', "<?php throw new \\RuntimeException( 'decoy manifest loaded' );\n" );
		foreach ( array( 'runtime.php', 'bootstrap.php', 'json-manifest.php' ) as $escaped_file ) {
			$escaped_copy = $this->copy_runtime_tree( 'escaped-' . str_replace( '.', '-', $escaped_file ), '1.2.0' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace root file with an out-of-root symlink.
			unlink( $escaped_copy . '/' . $escaped_file );
			self::assertTrue( symlink( $decoy . '/' . $escaped_file, $escaped_copy . '/' . $escaped_file ), $escaped_file );

			$escaped = $this->run_probe(
				<<<'PHP'
require $data['repo'] . '/tests/bootstrap.php';
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false );
$reg    = $broker->register_candidate( $data['copy'] . '/runtime-copy.json' );
$act    = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array( 'reg' => $reg, 'loaded' => $act['loaded'], 'code' => $act['code'] ) );
PHP
				,
				array(
					'copy' => $escaped_copy,
					'repo' => dirname( __DIR__, 2 ),
				)
			);
			self::assertFalse( $escaped['reg'], $escaped_file );
			self::assertFalse( $escaped['loaded'], $escaped_file );
			self::assertSame( 'runtime_selection_inactive', $escaped['code'], $escaped_file );
		}

		// 3. Post-election symlink swap on json-manifest.php outside the elected root is refused before require.
		$post_swap = $this->copy_runtime_tree( 'post-election-manifest-swap', '1.2.0' );
		$swapped   = $this->run_probe(
			<<<'PHP'
$r = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
unlink( $data['copy'] . '/json-manifest.php' );
symlink( $data['decoy'] . '/json-manifest.php', $data['copy'] . '/json-manifest.php' );
$h = $r->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'], repository: 'acme/package' );
$h->register();
echo json_encode( array( 'loaded' => $act['loaded'], 'target' => $h->status()['code'] ) );
PHP
			,
			array(
				'copy'  => $post_swap,
				'decoy' => $decoy,
			)
		);
		self::assertTrue( $swapped['loaded'] );
		self::assertSame( 'declaration_invalid', $swapped['target'] );
	}

	private function copy_runtime_tree( string $name, string $version ): string {
		$dest = $this->root . '/' . $name;
		$repo = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated runtime copy directory.
		mkdir( $dest, 0700, true );
		$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php', 'runtime-copy.json' );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $repo . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() && str_ends_with( $file->getFilename(), '.php' ) ) {
				$files[] = str_replace( DIRECTORY_SEPARATOR, '/', substr( $file->getPathname(), strlen( $repo ) + 1 ) );
			}
		}
		foreach ( $files as $rel ) {
			$target = $dest . '/' . $rel;
			if ( ! is_dir( dirname( $target ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create runtime copy subdirectory.
				mkdir( dirname( $target ), 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Copy exact shipped runtime bytes.
			file_put_contents( $target, (string) file_get_contents( $repo . '/' . $rel ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read copied runtime-copy.json.
		$manifest                    = json_decode( (string) file_get_contents( $dest . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['package_version'] = $version;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write test manifest copy.
		file_put_contents( $dest . '/runtime-copy.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		return $dest;
	}

	private function write_plugin( string $slug, string $update_uri ): void {
		$content = "<?php\n/**\n * Plugin Name: Example Plugin\n * Version: 1.0.0\n * Update URI: {$update_uri}\n */\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated plugin header fixture.
		file_put_contents( $this->root . '/plugins/' . $slug . '/' . $slug . '.php', $content );
	}

	private function write_theme( string $slug, string $update_uri ): void {
		$content = "/*\nTheme Name: Example Theme\nVersion: 1.0.0\nUpdate URI: {$update_uri}\n*/\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated theme stylesheet fixture.
		file_put_contents( $this->root . '/themes/' . $slug . '/style.css', $content );
	}

	/**
	 * @param array<string,string> $extra
	 * @return array<string,mixed>
	 */
	private function run_probe( string $body, array $extra = array(), bool $is_admin = true ): array {
		$script = $this->root . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$data   = array_merge(
			array(
				'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php',
				'plugin'    => $this->root . '/plugins/example-plugin/example-plugin.php',
				'theme'     => $this->root . '/themes/example-theme/style.css',
				'plugins'   => $this->root . '/plugins',
				'themes'    => $this->root . '/themes',
			),
			$extra
		);
		$code   = "<?php\n"
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Pass fixture paths into isolated subprocess.
			. '$data = json_decode(' . var_export( json_encode( $data, JSON_THROW_ON_ERROR ), true ) . ", true, 16, JSON_THROW_ON_ERROR);\n"
			. "define('WP_PLUGIN_DIR', \$data['plugins']);\n"
			. "define('FS_METHOD', 'direct');\n"
			. "\$GLOBALS['wp_theme_directories'] = [\$data['themes']];\n"
			. "\$GLOBALS['wp_version'] = '6.8.0';\n"
			. "\$GLOBALS['wpdb'] = new class { public string \$options = 'wp_options'; public string \$sitemeta = 'wp_sitemeta'; public string \$base_prefix = 'wp_'; };\n"
			. "\$GLOBALS['ran_test_hooks'] = [];\n"
			. "function add_filter(string \$h, callable \$c, int \$p = 10, int \$a = 1): bool { \$GLOBALS['ran_test_hooks'][\$h][] = \$c; return true; }\n"
			. "function add_action(string \$h, callable \$c, int \$p = 10, int \$a = 1): bool { return add_filter(\$h, \$c, \$p, \$a); }\n"
			. 'function is_admin(): bool { return ' . ( $is_admin ? 'true' : 'false' ) . "; }\n"
			. "function doing_action(string \$h = ''): bool { return false; }\n"
			. "function did_action(string \$h): int { return 0; }\n"
			. $body . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated bootstrap/broker subprocess.
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $out, $status );
		$raw = implode( "\n", $out );
		self::assertSame( 0, $status, $raw );
		$decoded = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	private function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->remove_tree( $path );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Fixture teardown.
				unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Fixture teardown.
		rmdir( $dir );
	}

	public function test_lazy_classmap_limits_front_end_loaded_files_beats_composer_and_enforces_containment(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$winner = $this->copy_runtime_tree( 'lazy-winner', '2.0.0' );
		$losing = $this->copy_runtime_tree( 'lazy-losing', '1.0.0' );

		// 1. Front-end pageviews (0 targets and 1 explicit GitHub target) load only boot/registration files and defer heavy non-boot classes.
		foreach ( array(
			'zero_targets'    => 5,
			'explicit_github' => 22,
		) as $mode => $max_files ) {
			$script = $this->root . '/lazy-' . $mode . '.php';
			$code   = <<<'PHP'
<?php
define('WP_PLUGIN_DIR', $argv[1]);
define('FS_METHOD', 'direct');
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['hooks'] = [];
function add_filter(string $h, callable $c, int $p = 10, int $a = 1): bool { $GLOBALS['hooks'][$h][$p][] = $c; return true; }
function add_action(string $h, callable $c, int $p = 10, int $a = 1): bool { return add_filter($h, $c, $p, $a); }
function is_admin(): bool { return false; }
function doing_action(string $h = ''): bool { return false; }
function did_action(string $h): int { return 0; }
function get_current_network_id(): int { return 1; }
$root   = $argv[2];
$reg    = require $root . '/bootstrap.php';
$handle = null;
$reg_ok = null;
if ('explicit_github' === $argv[3]) {
	$handle = $reg->plugin($argv[1] . '/example-plugin/example-plugin.php', 'acme/example-plugin', '42');
	$reg_ok = $handle->register();
}
foreach ($GLOBALS['hooks']['after_setup_theme'][PHP_INT_MAX] ?? [] as $cb) { $cb(); }
$real_root = realpath($root);
$loaded    = array_values(array_filter(get_included_files(), static fn (string $f): bool => is_string(realpath($f)) && str_starts_with(realpath($f), $real_root . DIRECTORY_SEPARATOR)));
$deferred  = [
	'validator' => class_exists(\RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false),
	'scanner'   => class_exists(\RAN\WPReleaseUpdater\V1\Archive\ArchiveScanner::class, false),
	'artifact'  => class_exists(\RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact::class, false),
	'service'   => class_exists(\RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false),
	'transport' => class_exists(\RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::class, false),
	'proj'      => class_exists(\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false),
	'modal'     => class_exists(\RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::class, false),
	'chrome'    => class_exists(\RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome::class, false),
];
echo json_encode([
	'count'       => count($loaded),
	'deferred'    => $deferred,
	'reg_ok'      => $reg_ok,
	'target_code' => null !== $handle ? ($handle->status()['code'] ?? null) : null,
], JSON_THROW_ON_ERROR);
PHP;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated front-end lazy-load benchmark fixture.
			file_put_contents( $script, $code );
			$out    = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated front-end lazy-load proof.
			exec(
				escapeshellarg( PHP_BINARY ) . ' '
				. escapeshellarg( $script ) . ' '
				. escapeshellarg( $this->root . '/plugins' ) . ' '
				. escapeshellarg( $winner ) . ' '
				. escapeshellarg( $mode ) . ' 2>&1',
				$out,
				$status
			);
			self::assertSame( 0, $status, implode( "\n", $out ) );
			$res = json_decode( implode( "\n", $out ), true, 16, JSON_THROW_ON_ERROR );
			if ( 'explicit_github' === $mode ) {
				self::assertTrue( $res['reg_ok'] );
				self::assertSame( 'target_active', $res['target_code'] );
			}
			self::assertLessThanOrEqual( $max_files, $res['count'], $mode );
			foreach ( $res['deferred'] as $name => $is_loaded ) {
				self::assertFalse( $is_loaded, $mode . ' must not eagerly load ' . $name );
			}
		}

		// 2. On front-end requests, the prepended selected-root autoloader beats a pre-registered Composer PSR-4 autoloader from a losing copy, and rejects post-activation symlink escapes and missing files distinctly.
		$escape_target = $this->root . '/outside-escape.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write external symlink escape target fixture.
		file_put_contents( $escape_target, "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Archive;\nfinal class ArchiveScanResult {}\n" );
		$winner_escape = $this->copy_runtime_tree( 'lazy-escape', '2.1.0' );

		$res_order = $this->run_probe(
			<<<'PHP'
$losing = $data['losing'];
$winner = $data['winner'];
spl_autoload_register(
	static function ( string $symbol ) use ( $losing ): void {
		$prefix = 'RAN\\WPReleaseUpdater\\V1\\';
		if ( str_starts_with( $symbol, $prefix ) ) {
			$path = $losing . '/src/' . str_replace( '\\', '/', substr( $symbol, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
	}
);
require $losing . '/bootstrap.php';
require $winner . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$before = class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false );
$file = ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class ) )->getFileName();
echo json_encode( [
	'loaded'   => $act['loaded'],
	'before'   => $before,
	'actual'   => realpath( (string) $file ),
	'expected' => realpath( $winner . '/src/Provider/ReleaseCustodyService.php' ),
] );
PHP
			,
			array(
				'losing' => $losing,
				'winner' => $winner,
			),
			false
		);
		self::assertTrue( $res_order['loaded'] );
		self::assertFalse( $res_order['before'] );
		self::assertSame( $res_order['expected'], $res_order['actual'] );

		$res_escape = $this->run_probe(
			<<<'PHP'
require $data['winner'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
unlink( $data['winner'] . '/src/Archive/ArchiveScanResult.php' );
symlink( $data['escape'], $data['winner'] . '/src/Archive/ArchiveScanResult.php' );
unlink( $data['winner'] . '/src/Archive/ArchiveScanner.php' );
$escape_code = null;
$escape_msg  = null;
try {
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanResult::class );
} catch ( RuntimeException $error ) {
	$escape_code = $error->getCode();
	$escape_msg  = $error->getMessage();
}
$missing_code = null;
$missing_msg  = null;
try {
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanner::class );
} catch ( RuntimeException $error ) {
	$missing_code = $error->getCode();
	$missing_msg  = $error->getMessage();
}
echo json_encode( [
	'loaded'       => $act['loaded'],
	'escape_code'  => $escape_code,
	'escape_msg'   => $escape_msg,
	'missing_code' => $missing_code,
	'missing_msg'  => $missing_msg,
] );
PHP
			,
			array(
				'winner' => $winner_escape,
				'escape' => $escape_target,
			),
			false
		);
		self::assertTrue( $res_escape['loaded'] );
		self::assertSame( 102, $res_escape['escape_code'] );
		self::assertStringContainsString( 'outside the selected runtime root', (string) $res_escape['escape_msg'] );
		self::assertSame( 102, $res_escape['missing_code'] );
		self::assertStringContainsString( 'missing or unreadable', (string) $res_escape['missing_msg'] );
	}

	public function test_admin_cron_cli_eagerly_loads_catches_truncated_files_and_survives_folder_removal_while_frontend_preloads_on_upgrade_hooks(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		// 1. Admin, WP-Cron, and WP-CLI requests eagerly load all lifecycle files at activation and catch truncated files with runtime_load_failed / runtime_parse_error.
		foreach ( array( 'admin', 'cron', 'cli' ) as $context ) {
			$healthy = $this->copy_runtime_tree( 'eager-ok-' . $context, '2.0.0' );
			$broken  = $this->copy_runtime_tree( 'eager-broken-' . $context, '2.0.0' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Truncate a non-boot lifecycle file to prove eager startup verification.
			file_put_contents( $broken . '/src/Provider/ReleaseCustodyService.php', "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Provider;\nclass ReleaseCustodyService { public function (\n" );

			$prefix = match ( $context ) {
				'cron'  => "define('DOING_CRON', true);\n",
				'cli'   => "define('WP_CLI', true);\n",
				default => '',
			};
			$ok_res = $this->run_probe(
				$prefix . <<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$loaded_at_boot = [
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::class, false ),
];
// Remove the elected copy folder from disk mid-request and run update/storage filters: must succeed with zero RuntimeException.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $data['copy'], FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $data['copy'] );
$saved = null;
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? [] as $cb ) {
	$saved = $cb( (object) [ 'response' => [], 'no_update' => [] ] );
}
echo json_encode( [
	'loaded'         => $act['loaded'],
	'target_code'    => $h->status()['code'],
	'loaded_at_boot' => $loaded_at_boot,
	'saved_object'   => is_object( $saved ),
] );
PHP
				,
				array( 'copy' => $healthy ),
				'admin' === $context
			);
			self::assertTrue( $ok_res['loaded'], $context );
			self::assertSame( 'target_active', $ok_res['target_code'], $context );
			self::assertSame( array( true, true, true, true ), $ok_res['loaded_at_boot'], $context );
			self::assertTrue( $ok_res['saved_object'], $context );

			$fail_res = $this->run_probe(
				$prefix . <<<'PHP'
$GLOBALS['ran_events'] = [];
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'act' => $act, 'events' => $GLOBALS['ran_events'] ] );
PHP
				,
				array( 'copy' => $broken ),
				'admin' === $context
			);
			self::assertFalse( $fail_res['act']['loaded'], $context );
			self::assertSame( 'runtime_load_failed', $fail_res['act']['code'], $context );
			self::assertSame( 'runtime_parse_error', $fail_res['events'][0]['reason'] ?? null, $context );
		}

		// 2. An empty (zero-byte) lifecycle file on admin fails closed at startup with runtime_load_failed / candidate_unreadable.
		$empty_file_copy = $this->copy_runtime_tree( 'eager-empty-admin', '2.0.0' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write empty lifecycle file fixture.
		file_put_contents( $empty_file_copy . '/src/Provider/ReleaseCustodyService.php', "<?php\n" );
		$empty_res = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_events'] = [];
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'act' => $act, 'events' => $GLOBALS['ran_events'] ] );
PHP
			,
			array( 'copy' => $empty_file_copy ),
			true
		);
		self::assertFalse( $empty_res['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $empty_res['act']['code'] );
		self::assertSame( 'candidate_unreadable', $empty_res['events'][0]['reason'] ?? null );

		// 3. Front-end / REST requests stay lazy at activation, then preload all remaining lifecycle files on upgrader_package_options / upgrader_pre_install / delete_plugin / delete_theme so mid-request folder removal never crashes.
		foreach ( array( 'upgrader_package_options', 'upgrader_pre_install', 'delete_plugin', 'delete_theme' ) as $hook ) {
			$rest_copy = $this->copy_runtime_tree( 'rest-preload-' . $hook, '2.0.0' );
			$rest_res  = $this->run_probe(
				<<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$before = class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false );
$sentinel = array( 'unchanged' => true );
$returned = $sentinel;
foreach ( $GLOBALS['ran_test_hooks'][ $data['hook'] ] ?? [] as $cb ) {
	if ( 'upgrader_pre_install' === $data['hook'] ) {
		$returned = $cb( $returned, array() );
	} elseif ( 'upgrader_package_options' === $data['hook'] ) {
		$returned = $cb( $returned );
	} else {
		$cb( 'example-plugin/example-plugin.php' );
	}
}
$after_hook = [
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false ),
];
// Delete the elected copy folder right after the pre-install/delete hook fires and invoke storage filter cleanly.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $data['copy'], FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $data['copy'] );
$saved = null;
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? [] as $cb ) {
	$saved = $cb( (object) [ 'response' => [], 'no_update' => [] ] );
}
echo json_encode( [
	'loaded'      => $act['loaded'],
	'before'      => $before,
	'after_hook'  => $after_hook,
	'unchanged'   => $sentinel === $returned,
	'saved_ok'    => is_object( $saved ),
] );
PHP
				,
				array(
					'copy' => $rest_copy,
					'hook' => $hook,
				),
				false
			);
			self::assertTrue( $rest_res['loaded'], $hook );
			self::assertFalse( $rest_res['before'], $hook );
			self::assertSame( array( true, true, true ), $rest_res['after_hook'], $hook );
			self::assertTrue( $rest_res['unchanged'], $hook );
			self::assertTrue( $rest_res['saved_ok'], $hook );
		}

		// 4. Truncated lazy lifecycle files on front-end/REST never crash unrelated upgrader/delete hooks: preload continues loading remaining healthy files, returns filter values unchanged, and emits runtime_load_failed once.
		foreach ( array( 'src/Provider/ReleaseCustodyService.php', 'src/Dependency/FailureText.php' ) as $index => $damaged_rel ) {
			$damaged_copy = $this->copy_runtime_tree( 'rest-damaged-' . $index, '2.0.0' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Truncate a lazy lifecycle file for front-end preload fault isolation test.
			file_put_contents( $damaged_copy . '/' . $damaged_rel, "<?php\nclass Broken { public function (\n" );
			$damaged_res = $this->run_probe(
				<<<'PHP'
$GLOBALS['ran_events'] = [];
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$opts = array( 'package' => 'unrelated.zip' );
$resp = true;
foreach ( $GLOBALS['ran_test_hooks']['upgrader_package_options'] ?? [] as $cb ) {
	$opts = $cb( $opts );
}
foreach ( $GLOBALS['ran_test_hooks']['upgrader_pre_install'] ?? [] as $cb ) {
	$resp = $cb( $resp, array() );
}
foreach ( $GLOBALS['ran_test_hooks']['delete_plugin'] ?? [] as $cb ) {
	$cb( 'unrelated/unrelated.php' );
}
echo json_encode( [
	'loaded'       => $act['loaded'],
	'opts_same'    => array( 'package' => 'unrelated.zip' ) === $opts,
	'resp_same'    => true === $resp,
	'other_loaded' => class_exists( \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::class, false )
		&& class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	'events'       => $GLOBALS['ran_events'],
] );
PHP
				,
				array( 'copy' => $damaged_copy ),
				false
			);
			self::assertTrue( $damaged_res['loaded'], $damaged_rel );
			self::assertTrue( $damaged_res['opts_same'], $damaged_rel );
			self::assertTrue( $damaged_res['resp_same'], $damaged_rel );
			self::assertTrue( $damaged_res['other_loaded'], $damaged_rel );
			self::assertCount( 1, $damaged_res['events'], $damaged_rel );
			self::assertSame( 'runtime_load', $damaged_res['events'][0]['stage'] ?? null, $damaged_rel );
			self::assertSame( 'runtime_load_failed', $damaged_res['events'][0]['code'] ?? null, $damaged_rel );
			self::assertSame( 'runtime_parse_error', $damaged_res['events'][0]['reason'] ?? null, $damaged_rel );
		}
	}

	public function test_quick_start_reuses_preloaded_headers_once_and_refresh_rereads_disk(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$res = $this->run_probe(
			<<<'PHP'
$reg = require $data['bootstrap'];
$h   = $reg->plugin( $data['plugin'], null, '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );

// Mutate Version on disk right after boot without calling refresh(): preloaded headers must be reused without a second disk read.
$src = (string) file_get_contents( $data['plugin'] );
file_put_contents( $data['plugin'], str_replace( 'Version: 1.0.0', 'Version: 1.0.1', $src ) );

$check_cb = $GLOBALS['ran_test_hooks']['ran_wp_release_updater_check_releases_v1'][0] ?? null;
$before_refresh = is_callable( $check_cb ) ? $check_cb( null, 'plugin', 'example-plugin/example-plugin.php' ) : null;

// Calling refresh() clears cached headers and re-reads the updated 1.0.1 version from disk.
$refreshed     = $h->refresh();
$after_refresh = is_callable( $check_cb ) ? $check_cb( null, 'plugin', 'example-plugin/example-plugin.php' ) : null;

echo json_encode( [
	'loaded'         => $act['loaded'],
	'status_code'    => $h->status()['code'],
	'before_version' => $before_refresh['installed_version'] ?? null,
	'refreshed'      => $refreshed,
	'after_version'  => $after_refresh['installed_version'] ?? null,
] );
PHP
		);
		self::assertTrue( $res['loaded'] );
		self::assertSame( 'target_active', $res['status_code'] );
		self::assertSame( '1.0.0', $res['before_version'] );
		self::assertTrue( $res['refreshed'] );
		self::assertSame( '1.0.1', $res['after_version'] );
	}

	public function test_frontend_lazy_load_fault_revokes_runtime_state_and_fails_closed_without_uncaught_exception(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		// 1. SelectedRuntimeState::revoke() propagates from a target-scoped child to owner and siblings.
		$revoke_res = $this->run_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/RequestBroker.php';
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, null, null, true );
$GLOBALS[ \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::global_key() ] = $broker;
$state  = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState( $broker );
$t1     = $state->for_target( 'k1' );
$t2     = $state->for_target( 'k2' );
$t1->revoke( 'runtime_load_failed' );
echo json_encode( array(
	'owner_live' => $state->broker_is_live(),
	't1_live'    => $t1->broker_is_live(),
	't2_live'    => $t2->broker_is_live(),
	'owner_code' => $state->liveness_code(),
	't2_code'    => $t2->liveness_code(),
	'readiness'  => $state->release_readiness_code(),
) );
PHP
		);
		self::assertFalse( $revoke_res['owner_live'] );
		self::assertFalse( $revoke_res['t1_live'] );
		self::assertFalse( $revoke_res['t2_live'] );
		self::assertSame( 'runtime_load_failed', $revoke_res['owner_code'] );
		self::assertSame( 'runtime_load_failed', $revoke_res['t2_code'] );
		self::assertSame( 'runtime_unavailable', $revoke_res['readiness'] );

		// 2. Front-end/REST $preload_all fault on a 0-byte deferred file revokes SelectedRuntimeState, emits runtime_load_failed once, and fails closed across WordPress filter callbacks without uncaught RuntimeException(102).
		$preload_copy = $this->copy_runtime_tree( 'lazy-revoke-preload', '2.0.0' );
		$preload_res  = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_events'] = array();
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$deferred_before = ! class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false )
	&& ! class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false );
// Warm PHP's stat cache before truncating two deferred files so clearstatcache() and once-only reporting are both exercised.
is_file( $data['copy'] . '/src/Provider/ReleaseCustodyService.php' );
filesize( $data['copy'] . '/src/Provider/ReleaseCustodyService.php' );
file_put_contents( $data['copy'] . '/src/Provider/ReleaseCustodyService.php', '' );
file_put_contents( $data['copy'] . '/src/Provider/ReleaseDownloadTransport.php', '' );
$opts = array( 'package' => 'unrelated.zip' );
foreach ( $GLOBALS['ran_test_hooks']['upgrader_package_options'] ?? array() as $cb ) {
	$opts = $cb( $opts );
}
foreach ( $GLOBALS['ran_test_hooks']['delete_plugin'] ?? array() as $cb ) {
	$cb( 'unrelated/unrelated.php' );
}
$update_result = false;
foreach ( $GLOBALS['ran_test_hooks']['update_plugins_github.com'] ?? array() as $cb ) {
	$update_result = $cb( $update_result, array( 'Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example-plugin' ), 'example-plugin/example-plugin.php', array() );
}
$check_result = null;
foreach ( $GLOBALS['ran_test_hooks']['ran_wp_release_updater_check_releases_v1'] ?? array() as $cb ) {
	$check_result = $cb( $check_result, 'plugin', 'example-plugin/example-plugin.php' );
}
$stored = (object) array( 'response' => array(), 'no_update' => array() );
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? array() as $cb ) {
	$stored = $cb( $stored );
}
$rel_list = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
echo json_encode( array( 'loaded' => $act['loaded'], 'deferred_before' => $deferred_before, 'opts_same' => array( 'package' => 'unrelated.zip' ) === $opts, 'status' => $h->status(), 'diagnostics' => $h->diagnostics(), 'refresh' => $h->refresh(), 'update_result' => $update_result, 'check_result' => $check_result, 'stored_object' => is_object( $stored ), 'rel_list' => $rel_list, 'broker_diag' => $reg->diagnostics(), 'load_events' => array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) ), 'release_events' => array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'release_source' === ( $e['stage'] ?? null ) ) ) ) );
PHP
			,
			array( 'copy' => $preload_copy ),
			false
		);
		self::assertTrue( $preload_res['loaded'] && $preload_res['deferred_before'] && $preload_res['opts_same'] && $preload_res['stored_object'] );
		self::assertSame( array( 'inactive', 'runtime_load_failed', false, false, null, false, 'runtime_unavailable' ), array( $preload_res['status']['state'], $preload_res['status']['code'], $preload_res['refresh'], $preload_res['update_result'], $preload_res['check_result'], $preload_res['rel_list']['ok'], $preload_res['rel_list']['code'] ) );
		self::assertSame( array( array( 'code' => 'runtime_load_failed' ) ), $preload_res['diagnostics']['diagnostics'] );
		self::assertCount( 1, $preload_res['load_events'] );
		self::assertSame( 'inactive', $preload_res['broker_diag']['state'] ?? null );
		self::assertContains( 'runtime_load_failed', array_column( $preload_res['broker_diag']['diagnostics'] ?? array(), 'code' ) );
		self::assertSame( array( 'runtime_load', 'runtime_load_failed', 'candidate_unreadable' ), array( $preload_res['load_events'][0]['stage'], $preload_res['load_events'][0]['code'], $preload_res['load_events'][0]['reason'] ) );
		self::assertSame( 'runtime_not_live', $preload_res['release_events'][0]['reason'] ?? null );

		// 3. Front-end/REST direct $load_symbol fault (without $preload_all) on a 0-byte or unreadable deferred file revokes SelectedRuntimeState and emits runtime_load_failed once without uncaught HTTP 500.
		foreach ( array( 'empty', 'chmod' ) as $mode ) {
			$direct_copy = $this->copy_runtime_tree( 'lazy-revoke-direct-' . $mode, '2.0.0' );
			$target_file = $direct_copy . '/src/Provider/ReleaseDownloadTransport.php';
			try {
				$direct_res = $this->run_probe(
					<<<'PHP'
$GLOBALS['ran_events'] = array();
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
if ( 'empty' === $data['mode'] ) {
	file_put_contents( $data['target'], '' );
} else {
	chmod( $data['target'], 0000 );
	if ( is_readable( $data['target'] ) ) {
		chmod( $data['target'], 0600 );
		echo json_encode( array( 'skipped' => true ) );
		exit( 0 );
	}
}
$rel1 = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
$rel2 = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
$upd  = false;
foreach ( $GLOBALS['ran_test_hooks']['update_plugins_github.com'] ?? array() as $cb ) {
	$upd = $cb( $upd, array( 'Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example-plugin' ), 'example-plugin/example-plugin.php', array() );
}
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'skipped' => false, 'loaded' => $act['loaded'], 'rel1' => $rel1, 'rel2' => $rel2, 'upd' => $upd, 'status' => $h->status(), 'refresh' => $h->refresh(), 'load_events' => $load_events ) );
PHP
					,
					array(
						'copy'   => $direct_copy,
						'mode'   => $mode,
						'target' => $target_file,
					),
					false
				);
				if ( true === ( $direct_res['skipped'] ?? false ) ) {
					continue;
				}
				self::assertTrue( $direct_res['loaded'], $mode );
				self::assertSame( array( false, 'runtime_unavailable', false, 'runtime_unavailable', false, 'inactive', 'runtime_load_failed', false ), array( $direct_res['rel1']['ok'], $direct_res['rel1']['code'], $direct_res['rel2']['ok'], $direct_res['rel2']['code'], $direct_res['upd'], $direct_res['status']['state'], $direct_res['status']['code'], $direct_res['refresh'] ), $mode );
				self::assertCount( 1, $direct_res['load_events'], $mode );
				self::assertSame( 'candidate_unreadable', $direct_res['load_events'][0]['reason'] ?? null, $mode );
			} finally {
				if ( 'chmod' === $mode && is_file( $target_file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions before teardown.
					chmod( $target_file, 0600 );
				}
			}
		}

		// 4. Damaged CanonicalUpdateUri.php is contained in custom-source releases(), listener exceptions on early release_source() failures propagate, and load_dependency() revokes via lazy autoload.
		$custom_copy = $this->copy_runtime_tree( 'lazy-revoke-custom', '2.0.0' );
		$custom_res  = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_events'] = array();
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
file_put_contents( $data['copy'] . '/src/Contract/CanonicalUpdateUri.php', '' );
$res = $reg->with_release_source(
	'custom',
	'https://releases.example.com',
	static fn (): array => array( 'ok' => true, 'candidates' => array() ),
	static fn (): array => array( 'ok' => false, 'code' => 'release_unavailable' )
)->releases( 'plugin', 'acme/example-plugin', 'example-plugin' )->list();
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'res' => $res, 'broker_state' => $reg->diagnostics()['state'], 'load_events' => $load_events ) );
PHP
			,
			array( 'copy' => $custom_copy ),
			false
		);
		self::assertTrue( $custom_res['loaded'] );
		self::assertFalse( $custom_res['res']['ok'] );
		self::assertSame( 'runtime_unavailable', $custom_res['res']['code'] );
		self::assertSame( 'inactive', $custom_res['broker_state'] );
		self::assertCount( 1, $custom_res['load_events'] );

		$dep_copy = $this->copy_runtime_tree( 'lazy-revoke-dep', '2.0.0' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove optional manifest inside isolated test fixture.
		unlink( $dep_copy . '/json-manifest.php' );
		$dep_res = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_events'] = array();
$GLOBALS['ran_throw']  = null;
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
		if ( null !== $GLOBALS['ran_throw'] ) {
			throw new $GLOBALS['ran_throw']( 'listener boom' );
		}
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$obs = array();
foreach ( array( 'unsupported', 'manifest' ) as $k ) {
	foreach ( array( \RuntimeException::class, \InvalidArgumentException::class ) as $c ) {
		$GLOBALS['ran_events'] = array();
		$GLOBALS['ran_throw']  = $c;
		try {
			( 'manifest' === $k ? $reg->json_manifest( 'https://releases.example.com/manifest.json' )->releases( 'plugin', 'acme/example-plugin', 'example-plugin' ) : $reg->releases( 'plugin', 'acme/example-plugin', 'example-plugin', 'custom' ) )->list();
			$caught = null;
		} catch ( \Throwable $e ) {
			$caught = $e::class;
		}
		$obs[ $k . ':' . $c ] = array( $caught, count( $GLOBALS['ran_events'] ) );
	}
}
$GLOBALS['ran_throw']  = null;
$GLOBALS['ran_events'] = array();
file_put_contents( $data['copy'] . '/src/Dependency/WordPressDirectFilesystem.php', "<?php\nclass Broken { function ( }\n" );
$threw = false;
try {
	\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
} catch ( \Throwable ) {
	$threw = true;
}
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'obs' => $obs, 'threw' => $threw, 'broker_state' => $reg->diagnostics()['state'], 'load_events' => $load_events ) );
PHP
			,
			array( 'copy' => $dep_copy ),
			false
		);
		self::assertTrue( $dep_res['loaded'] );
		self::assertSame(
			array(
				'unsupported:' . \RuntimeException::class => array( \RuntimeException::class, 1 ),
				'unsupported:' . \InvalidArgumentException::class => array( \InvalidArgumentException::class, 1 ),
				'manifest:' . \RuntimeException::class    => array( \RuntimeException::class, 1 ),
				'manifest:' . \InvalidArgumentException::class => array( \InvalidArgumentException::class, 1 ),
			),
			$dep_res['obs']
		);
		self::assertTrue( $dep_res['threw'] );
		self::assertSame( 'inactive', $dep_res['broker_state'] );
		self::assertCount( 1, $dep_res['load_events'] );
		self::assertSame( 'runtime_parse_error', $dep_res['load_events'][0]['reason'] ?? null );
	}

	public function test_bootstrap_after_setup_theme_prefers_wp_get_wp_version_over_tampered_global(): void {
		$copy = $this->copy_runtime_tree( 'bootstrap-wp-getter', '2.0.0' );
		foreach ( array(
			'getter_wins_over_tampered_global' => array( '7.0.0', 'invalid', 'active' ),
			'invalid_getter_fails_closed'      => array( 'invalid', '7.0.0', 'inactive' ),
			'fallback_without_getter'          => array( null, '6.6.0', 'active' ),
		) as $label => list( $getter, $global, $expected ) ) {
			$fn  = null === $getter ? '' : 'function wp_get_wp_version(): string { return (string) $GLOBALS[\'ran_getter_ver\']; }';
			$res = $this->run_probe(
				$fn . '$GLOBALS["ran_getter_ver"]=$data["g"];$GLOBALS["wp_version"]=$data["w"];$r=require $data["c"]."/bootstrap.php";foreach($GLOBALS["ran_test_hooks"]["after_setup_theme"]??[] as $cb){$cb();}$d=$r->diagnostics();echo json_encode(["s"=>$d["state"],"c"=>array_column($d["diagnostics"],"code")]);',
				array(
					'c' => $copy,
					'g' => $getter ?? '',
					'w' => $global,
				),
				false
			);
			self::assertSame( $expected, $res['s'], $label );
			if ( 'invalid_getter_fails_closed' === $label ) {
				self::assertContains( 'runtime_environment_invalid', $res['c'] );
			}
		}
	}

	public function test_damaged_lazy_kernel_is_contained_by_frontend_release_source_and_preserves_observer_propagation(): void {
		foreach ( array(
			'parse_error' => array( "<?php\nclass Broken { function ( }\n", 'runtime_parse_error' ),
			'truncated'   => array( '', 'candidate_unreadable' ),
		) as $label => list( $damage, $expected_load_reason ) ) {
			$copy = $this->copy_runtime_tree( 'lazy-kernel-' . $label, '2.0.0' );
			$res  = $this->run_probe(
				<<<'PHP'
$GLOBALS['ran_events'] = array();
$GLOBALS['ran_throw']  = false;
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['ran_events'][] = $args[0];
		if ( $GLOBALS['ran_throw'] && 'release_source' === ( $args[0]['stage'] ?? null ) ) {
			throw new \RuntimeException( 'observer-boom' );
		}
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
file_put_contents( $data['copy'] . '/src/Runtime/SelectedRuntimeKernel.php', $data['damage'] );
$src   = $reg->releases( 'plugin', 'acme/acme', '123' );
$first = $src->inspect( '1', 'v1.0.0' );
$next  = $reg->releases( 'plugin', 'acme/acme', '123' )->list();
$GLOBALS['ran_throw'] = true;
$propagated           = null;
try {
	$reg->releases( 'plugin', 'acme/acme', '123' )->list();
} catch ( \RuntimeException $error ) {
	$propagated = $error->getMessage();
}
echo json_encode(
	array(
		'loaded'     => $act['loaded'],
		'first'      => $first['code'],
		'next'       => $next['code'],
		'propagated' => $propagated,
		'events'     => $GLOBALS['ran_events'],
	)
);
PHP
				,
				array(
					'copy'   => $copy,
					'damage' => $damage,
				),
				false
			);
			self::assertTrue( $res['loaded'], $label );
			self::assertSame( 'runtime_unavailable', $res['first'], $label );
			self::assertSame( 'runtime_unavailable', $res['next'], $label );
			self::assertSame( 'observer-boom', $res['propagated'], $label );
			$load_events    = array_values( array_filter( $res['events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
			$release_events = array_values( array_filter( $res['events'], static fn ( array $e ): bool => 'release_source' === ( $e['stage'] ?? null ) ) );
			self::assertCount( 1, $load_events, $label );
			self::assertSame( $expected_load_reason, $load_events[0]['reason'] ?? null, $label );
			self::assertSame( 'release_source_composition_threw', $release_events[0]['reason'] ?? null, $label );
			self::assertSame( 'runtime_not_live', $release_events[1]['reason'] ?? null, $label );
		}
	}

	public function test_zero_target_activation_captures_network_id_before_deferred_registration(): void {
		$this->write_plugin( 'example-plugin', 'https://github.com/acme/net-demo' );
		$copy = $this->copy_runtime_tree( 'net-capture', '2.0.0' );
		$res  = $this->run_probe(
			<<<'PHP'
$GLOBALS['ran_net_id'] = 1;
function get_current_network_id(): int { return (int) $GLOBALS['ran_net_id']; }
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$GLOBALS['ran_net_id'] = 2;
$handle                = $reg->plugin( $data['plugin'], 'acme/net-demo', '42' );
$reg_ok                = $handle->register();
$on_net_2              = $reg->has_registered_target( 'plugin', 'example-plugin/example-plugin.php' );
$GLOBALS['ran_net_id'] = 1;
$on_net_1              = $reg->has_registered_target( 'plugin', 'example-plugin/example-plugin.php' );
echo json_encode(
	array(
		'loaded'   => $act['loaded'],
		'reg_ok'   => $reg_ok,
		'code'     => $handle->status()['code'],
		'on_net_1' => $on_net_1,
		'on_net_2' => $on_net_2,
	)
);
PHP
			,
			array(
				'copy' => $copy,
			),
			false
		);
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['reg_ok'] );
		self::assertSame( 'target_active', $res['code'] );
		self::assertTrue( $res['on_net_1'] );
		self::assertFalse( $res['on_net_2'] );
	}
}
