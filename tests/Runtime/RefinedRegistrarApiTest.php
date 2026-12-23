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
	'gh'         => [ $gh_ok, $gh->status()['code'] ],
	'ws'         => [ $ws_ok, $ws->status()['code'] ],
	'wrs'        => [ $wrs_ok, $wrs->status()['code'] ],
	'positional' => [ $pos_ok, $positional->status()['code'] ],
	'health'     => $health,
] );
PHP
		);

		self::assertSame( array( false, 'repository_identity_invalid' ), $res['gh'] );
		self::assertSame( array( false, 'repository_identity_invalid' ), $res['ws'] );
		self::assertSame( array( false, 'repository_identity_invalid' ), $res['wrs'] );
		self::assertSame( array( false, 'repository_identity_invalid' ), $res['positional'] );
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
$oks = [ $empty_repo->register(), $empty_id->register(), $custom_uri->register(), $explicit_subpath->register() ];
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [
	'oks'        => $oks,
	'empty_repo' => $empty_repo->status()['code'],
	'empty_id'   => $empty_id->status()['code'],
	'custom_uri' => $custom_uri->status()['code'],
	'subpath'    => $explicit_subpath->status()['code'],
] );
PHP
		);

		self::assertSame( array( false, false, false, true ), $res['oks'] );
		self::assertSame( 'repository_locator_invalid', $res['empty_repo'] );
		self::assertSame( 'repository_identity_invalid', $res['empty_id'] );
		self::assertSame( 'repository_locator_invalid', $res['custom_uri'] );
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
		$repo    = dirname( __DIR__, 2 );
		$old_dir = $this->root . '/older-p16';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create synthetic older protocol-16 bootstrap copy lacking newer helper methods.
		mkdir( $old_dir, 0700, true );
		// Strip newly added methods from SelectedRuntimeState to simulate an older protocol-16 first-loaded copy.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read current SelectedRuntimeState source to build an exact older protocol-16 subset.
		$state_src = (string) file_get_contents( $repo . '/src/Runtime/SelectedRuntimeState.php' );
		$older_src = (string) preg_replace(
			'/public function (?:record_rejected_target|rejected_targets|set_runtime_version|runtime_version)\b.*?\n\t\}/s',
			'',
			$state_src
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write older protocol-16 SelectedRuntimeState fixture.
		file_put_contents( $old_dir . '/SelectedRuntimeState.php', $older_src );

		$res = $this->run_probe(
			<<<'PHP'
require $data['older_state'];
$r = require $data['bootstrap'];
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
			array( 'older_state' => $old_dir . '/SelectedRuntimeState.php' )
		);

		self::assertTrue( $res['has_old_state'] );
		self::assertTrue( $res['ok'] );
		self::assertSame( 'target_active', $res['code'] );
		self::assertSame( 'good', $res['health_status'] );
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
function get_site_transient( string $name ): mixed { unset( $name ); return false; }
function set_site_transient( string $name, mixed $value, int $exp = 0 ): bool { unset( $name, $value, $exp ); return true; }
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
	private function run_probe( string $body, array $extra = array() ): array {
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
			. "function is_admin(): bool { return true; }\n"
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
}
