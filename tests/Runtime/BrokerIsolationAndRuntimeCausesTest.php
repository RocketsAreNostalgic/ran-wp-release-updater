<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Verifies failure-observer causes, detail/slug/version redaction, exception propagation,
 * and protocol-16 broker boundary isolation.
 */
final class BrokerIsolationAndRuntimeCausesTest extends TestCase {

	private string $parent;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->parent = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/broker-isolation-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fixture directory outside WordPress.
		mkdir( $this->parent, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove( $this->parent );
	}

	public function test_candidate_selection_and_release_declaration_causes_in_process(): void {
		$candidate_cases = array(
			'wrong_filename'   => array( 'candidate_filename_invalid', null ),
			'missing'          => array( 'candidate_unreadable', null ),
			'symlink_manifest' => array( 'symlink_in_runtime', null ),
			'bad_json'         => array( 'manifest_json_invalid', null ),
			'bad_keys'         => array( 'manifest_keys_invalid', null ),
			'bad_runtime_file' => array( 'runtime_file_invalid', null ),
			'bad_protocol'     => array( 'runtime_protocol_mismatch', 'protocol 11, expected 16' ),
			'bad_version'      => array( 'manifest_version_invalid', 'package_version' ),
			'missing_runtime'  => array( 'candidate_files_missing', null ),
		);
		foreach ( $candidate_cases as $scenario => [$expected_reason, $expected_detail] ) {
			$target = $this->copy( 'cand-' . $scenario );
			$path   = $this->mutate_candidate( $target, $scenario );
			if ( null === $path ) {
				continue;
			}
			$events = array();
			$broker = new RequestBroker( false, null, $this->collector( $events ) );
			self::assertFalse( $broker->register_candidate( $path ), $scenario );
			self::assertSame(
				array( 'candidate_registration', 'runtime_candidate_invalid', $expected_reason, $expected_detail ),
				array( $events[0]['stage'], $events[0]['code'], $events[0]['reason'], $events[0]['detail'] ),
				$scenario
			);
		}

		// Environment & selection causes.
		$valid_copy = $this->copy( 'sel-valid' );
		/** @var array<string,array{0:?string,1:array<string,mixed>,2:string,3:string,4:?string}> $env_cases */
		$env_cases = array(
			'no_candidates'   => array( null, $this->env(), 'runtime_selection_inactive', 'no_candidates', null ),
			'bad_keys'        => array( $valid_copy, array( 'php_version' => '8.2.0' ), 'runtime_environment_invalid', 'environment_keys_invalid', null ),
			'bad_protocol'    => array( $valid_copy, $this->env( '8.2.0', '6.8.0', 11 ), 'runtime_environment_invalid', 'runtime_protocol_mismatch', 'protocol 11, expected 16' ),
			'bad_php'         => array( $valid_copy, $this->env( 'invalid', '6.8.0' ), 'runtime_environment_invalid', 'php_version_invalid', null ),
			'bad_wp'          => array( $valid_copy, $this->env( '8.2.0', 'invalid' ), 'runtime_environment_invalid', 'wp_version_invalid', null ),
			'php_floor_unmet' => array( $valid_copy, $this->env( '8.1.0', '6.8.0' ), 'runtime_selection_inactive', 'php_floor_unmet', 'php 8.1.0, required 8.2.0' ),
			'wp_floor_unmet'  => array( $valid_copy, $this->env( '8.2.0', '6.4.0' ), 'runtime_selection_inactive', 'wp_floor_unmet', 'wp 6.4.0, required 6.5.0' ),
		);
		foreach ( $env_cases as $label => [$copy_dir, $env, $expected_code, $expected_reason, $expected_detail] ) {
			$events = array();
			$broker = new RequestBroker( false, null, $this->collector( $events ) );
			if ( null !== $copy_dir ) {
				$broker->register_candidate( $copy_dir . '/runtime-copy.json' );
			}
			$act = $broker->activate( $env );
			self::assertFalse( $act['loaded'], $label );
			self::assertSame( $expected_code, $act['code'], $label );
			self::assertSame(
				array( 'runtime_selection', $expected_code, $expected_reason, $expected_detail ),
				array( $events[0]['stage'], $events[0]['code'], $events[0]['reason'], $events[0]['detail'] ),
				$label
			);
		}

		// Release-source declaration validation causes.
		$base_release = array(
			'provider_code'          => 'github',
			'target_type'            => 'plugin',
			'repository_locator'     => 'acme/example',
			'repository_identity'    => '123456789',
			'channel'                => 'stable',
			'credential_resolver'    => null,
			'maximum_artifact_bytes' => 52428800,
			'operation_guard'        => null,
		);
		$bad_releases = array(
			'declaration_keys'       => $base_release + array( 'extra' => true ),
			'target_type'            => array_replace( $base_release, array( 'target_type' => 'other' ) ),
			'provider_code'          => array_replace( $base_release, array( 'provider_code' => 'BAD!' ) ),
			'repository_locator'     => array_replace( $base_release, array( 'repository_locator' => '' ) ),
			'repository_identity'    => array_replace( $base_release, array( 'repository_identity' => '' ) ),
			'channel'                => array_replace( $base_release, array( 'channel' => 'nightly' ) ),
			'maximum_artifact_bytes' => array_replace( $base_release, array( 'maximum_artifact_bytes' => 0 ) ),
			'operation_guard'        => array_replace( $base_release, array( 'operation_guard' => 'not_callable' ) ),
			'credential_resolver'    => array_replace( $base_release, array( 'credential_resolver' => 'not_callable' ) ),
			'canonical_update_uri'   => $base_release + array( 'canonical_update_uri' => 'http://insecure.example/repo' ),
			'source'                 => $base_release + array( 'source' => 'invalid' ),
		);
		foreach ( $bad_releases as $field => $decl ) {
			$events = array();
			$broker = new RequestBroker( false, null, $this->collector( $events ) );
			$res    = $broker->release_source( $decl );
			self::assertSame(
				array( false, 'invalid_configuration', 'release_declaration_invalid', RequestProtocolValidator::screen_runtime_detail( $field ) ),
				array( $res['accepted'], $res['code'], $events[0]['reason'], $events[0]['detail'] ),
				$field
			);
		}
	}

	public function test_runtime_detail_screener_blocks_hostile_strings_and_allows_safe_diagnostics(): void {
		$hostile = array(
			'ghp_1234567890abcdefghijklmnopqrstuvwx',
			'github_pat_11ABCDEFG_secretvalue',
			'Bearer abcd1234',
			'Bearer secretTokenValue99',
			'https://user:pass@api.github.com/repos/private/repo?sig=abcdef1234567890',
			hash( 'sha256', 'secret-digest' ),
			'/var/www/html/wp-content/plugins/private/main.php',
			'<script>alert(1)</script>',
			str_repeat( 'a ', 58 ) . 'ghp_1234567890abcdef',
			'client_secret',
		);
		$allowed = array(
			'protocol 11, expected 16',
			'php 8.1.0, required 8.2.0',
			'wp 6.4.0, required 6.5.0',
			'version 0.1.0-beta.2',
			'package_version',
			'repository_identity',
			'anonymous',
			'RuntimeException',
			'UnexpectedValueException',
		);
		$screen  = $this->probe(
			'require_once $data["v"]; $bh=array_map(static fn(string $x): ?string => \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail($x), $data["h"]); $ba=array_map(static fn(string $x): ?string => \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail($x), $data["a"]); require_once $data["f"]; $ah=array_map(static fn(string $x): ?string => \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail($x), $data["h"]); echo json_encode(array("bh"=>$bh,"ba"=>$ba,"ah"=>$ah));',
			array(
				'v' => dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php',
				'f' => dirname( __DIR__, 2 ) . '/src/Dependency/FailureText.php',
				'h' => $hostile,
				'a' => $allowed,
			)
		);
		foreach ( $hostile as $index => $candidate ) {
			self::assertNull( $screen['bh'][ $index ], 'Pre-selection screener must drop: ' . $candidate );
			self::assertNull( $screen['ah'][ $index ], 'Post-selection screener must drop: ' . $candidate );
		}
		self::assertSame( $allowed, $screen['ba'] );
		self::assertSame( 'anonymous', RequestProtocolValidator::screen_exception_class( new class( 'ghp_secret' ) extends \RuntimeException {} ) );
	}

	public function test_full_copy_release_source_causes_under_minimal_php_without_ext_ctype(): void {
		$copy = $this->full_copy( 'shared-runtime' );
		$rel  = $this->probe(
			'function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $out=array(); foreach (array("unsupported"=>array("plugin","acme/broken","12345","gitlab"),"github_identity"=>array("plugin","acme/broken","not-numeric","github"),"github_locator"=>array("plugin","acme/..","12345","github"),"bad_wp"=>array("plugin","acme/broken","12345","github")) as $n=>$a) { $GLOBALS["ev"]=array(); $GLOBALS["wp_version"]="bad_wp"===$n?"invalid":"6.8.0"; $reg->releases(...$a)->list(); $out[$n]=$GLOBALS["ev"][0]??null; } echo json_encode($out);',
			array( 'copy' => $copy )
		);
		self::assertSame( 'unsupported_provider', $rel['unsupported']['reason'] ?? null );
		self::assertSame( array( 'release_declaration_invalid', 'repository_identity' ), array( $rel['github_identity']['reason'] ?? null, $rel['github_identity']['detail'] ?? null ) );
		self::assertSame( array( 'release_declaration_invalid', 'repository_locator' ), array( $rel['github_locator']['reason'] ?? null, $rel['github_locator']['detail'] ?? null ) );
		self::assertSame( 'wp_version_invalid', $rel['bad_wp']['reason'] ?? null );
	}

	public function test_runtime_failed_listener_exceptions_propagate_and_survive_older_validator_class(): void {
		$copy = $this->full_copy( 'runtime-failed-propagate' );
		$res  = $this->probe(
			'$GLOBALS["err"]=new RuntimeException("Observer threw."); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { throw $GLOBALS["err"]; } } $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $caught_same=false; try { $reg->releases("plugin","acme/broken","12345","gitlab")->list(); } catch (Throwable $e) { $caught_same=$e===$GLOBALS["err"]; } $conflict_same=false; $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=new stdClass(); try { require $data["copy"]."/bootstrap.php"; } catch (Throwable $e) { $conflict_same=$e===$GLOBALS["err"]; } echo json_encode(array("release_source"=>$caught_same,"bootstrap_conflict"=>$conflict_same));',
			array( 'copy' => $copy )
		);
		self::assertSame(
			array(
				'release_source'     => true,
				'bootstrap_conflict' => true,
			),
			$res
		);

		$older_validator_result = $this->probe(
			'eval("namespace RAN\\\\WPReleaseUpdater\\\\V1\\\\Runtime; final class RequestProtocolValidator {}"); $expected = new RuntimeException("Legacy validator observer boom"); $GLOBALS["expected_err"] = $expected; function do_action(string $h,mixed ...$a): void { unset($a); if ("ran_wp_release_updater_runtime_failed_v1"===$h) { throw $GLOBALS["expected_err"]; } } $GLOBALS["ran_wp_release_updater_v1_broker_p16"] = new stdClass(); $same = false; $caught_class = null; try { require $data["bootstrap"]; } catch (Throwable $e) { $same = ($e === $expected); $caught_class = $e::class; } echo json_encode(array("same"=>$same,"caught_class"=>$caught_class));',
			array( 'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php' )
		);
		self::assertTrue( $older_validator_result['same'] );
		self::assertSame( 'RuntimeException', $older_validator_result['caught_class'] );
	}

	public function test_broken_copy_exposes_sanitized_package_slug_and_version_without_path_leakage(): void {
		foreach ( array( 'ran-booster', 'My_Theme', 'acme.plugin-2', 'a', 'asia-travel', 'woocommerce-asiapay', 'honeyjar', 'faiza' ) as $valid_slug ) {
			self::assertSame( $valid_slug, RequestProtocolValidator::screen_copy_slug( $valid_slug ) );
		}
		foreach ( array( null, '', '.', '..', 'a..b', 'a/b', 'a\\b', 'C:/plugins', '/var/www/plugin', 'dir with space', 'ghp_secretplugin', 'github_pat_abc', 'eyJtoken', 'AKIAEXAMPLE', 'AROAEXAMPLE', 'ya29.token', 'shpat_secret', str_repeat( 'a', 129 ) ) as $bad_slug ) {
			self::assertNull( RequestProtocolValidator::screen_copy_slug( $bad_slug ) );
		}
		foreach ( array( '1.0.0', '1.0.0-beta.35', 'v2.3.4-rc.1+build.7' ) as $valid_ver ) {
			self::assertSame( $valid_ver, RequestProtocolValidator::screen_copy_version( $valid_ver ) );
		}
		foreach ( array( null, '', 'not-semver', '1.0.0-01', '/var/www/1.0.0', str_repeat( '1', 65 ), '1.0.0+glpat-EXAMPLE', '1.0.0+AKIAEXAMPLE', '3.0.0-glpat-abcdefghijklmnopqrst', '1.0.0+secret' ) as $bad_ver ) {
			self::assertNull( RequestProtocolValidator::screen_copy_version( $bad_ver ) );
		}

		$wp_content    = $this->parent . '/wp-content';
		$plugins_dir   = $wp_content . '/plugins';
		$mu_dir        = $wp_content . '/mu-plugins';
		$themes_dir    = $wp_content . '/themes';
		$custom_themes = $this->parent . '/extra-themes';
		$evil_sibling  = $wp_content . '/plugins-evil';
		foreach ( array( $plugins_dir, $mu_dir, $themes_dir, $custom_themes, $evil_sibling ) as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated WordPress root directories.
			mkdir( $dir, 0700, true );
		}

		$make_bundled = function ( string $base_dir, string $version, ?string $broken_runtime = null ): string {
			$root = $base_dir . '/vendor/rocketsarenostalgic/wp-release-updater';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create bundled runtime copy fixture.
			mkdir( $root . '/src/Runtime', 0700, true );
			foreach ( array( 'bootstrap.php', 'json-manifest.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
				copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
			}
			$runtime_code = $broken_runtime ?? "<?php\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$s): array { return array('submission_id'=>\$s['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$d): array { unset(\$d); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write synthetic runtime.php fixture.
			file_put_contents( $root . '/runtime.php', $runtime_code );
			$this->write_manifest( $root, $version );
			return $root;
		};

		$healthy_plugin = $make_bundled( $plugins_dir . '/healthy-plugin', '1.0.0' );
		$parse_broken   = $make_bundled( $plugins_dir . '/my-broken-plugin', '2.0.0-beta.3', "<?php\nclass Broken { function ( }\n" );
		$boot_broken    = $make_bundled( $plugins_dir . '/boot-crash-plugin', '2.1.0', "<?php\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); throw new RuntimeException('/secret/path/leak'); } public function register_target(array \$s): array { return array(); } public function release_source(array \$d): array { return array(); } };\n" );
		$mu_broken      = $make_bundled( $mu_dir . '/my-mu-plugin', '2.2.0', "<?php\nclass Broken { function ( }\n" );
		$theme_broken   = $make_bundled( $themes_dir . '/my-broken-theme', '2.3.0', "<?php\nclass Broken { function ( }\n" );
		$custom_theme   = $make_bundled( $custom_themes . '/custom-theme-dir', '2.4.0', "<?php\nclass Broken { function ( }\n" );
		$outside_broken = $make_bundled( $this->parent . '/outside-site/hidden-dir', '2.5.0', "<?php\nclass Broken { function ( }\n" );
		$sibling_trap   = $make_bundled( $evil_sibling . '/sneaky-plugin', '2.6.0', "<?php\nclass Broken { function ( }\n" );
		$hostile_name   = $make_bundled( $plugins_dir . '/ghp_secretplugin', '2.7.0', "<?php\nclass Broken { function ( }\n" );
		$bad_candidate  = $make_bundled( $plugins_dir . '/bad-candidate-plugin', '1.5.0' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove runtime.php to force candidate_files_missing.
		unlink( $bad_candidate . '/runtime.php' );

		$run_case = function ( array $copies ) use ( $wp_content, $plugins_dir, $mu_dir, $custom_themes ): array {
			return $this->probe(
				'define("WP_CONTENT_DIR", $data["wp_content"]); define("WP_PLUGIN_DIR", $data["plugins"]); define("WPMU_PLUGIN_DIR", $data["mu"]); $GLOBALS["wp_theme_directories"] = array($data["custom_themes"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } $reg = null; foreach ($data["copies"] as $c) { $reg = require $c . "/bootstrap.php"; } $act = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 16, "wordpress_version" => "6.8.0")); echo json_encode(array("act" => $act, "diag" => $reg->diagnostics(), "events" => $GLOBALS["ev"]));',
				array(
					'wp_content'    => $wp_content,
					'plugins'       => $plugins_dir,
					'mu'            => $mu_dir,
					'custom_themes' => $custom_themes,
					'copies'        => $copies,
				)
			);
		};

		$cases = array(
			'plugin parse error'  => array( array( $healthy_plugin, $parse_broken ), 'runtime_load_failed', 'my-broken-plugin', '2.0.0-beta.3' ),
			'plugin boot threw'   => array( array( $healthy_plugin, $boot_broken ), 'runtime_handoff_invalid', 'boot-crash-plugin', '2.1.0' ),
			'mu-plugin parse'     => array( array( $healthy_plugin, $mu_broken ), 'runtime_load_failed', 'my-mu-plugin', '2.2.0' ),
			'theme parse error'   => array( array( $healthy_plugin, $theme_broken ), 'runtime_load_failed', 'my-broken-theme', '2.3.0' ),
			'custom theme dir'    => array( array( $healthy_plugin, $custom_theme ), 'runtime_load_failed', 'custom-theme-dir', '2.4.0' ),
			'outside WP roots'    => array( array( $healthy_plugin, $outside_broken ), 'runtime_load_failed', null, '2.5.0' ),
			'sibling prefix trap' => array( array( $healthy_plugin, $sibling_trap ), 'runtime_load_failed', null, '2.6.0' ),
			'hostile folder slug' => array( array( $healthy_plugin, $hostile_name ), 'runtime_load_failed', null, '2.7.0' ),
		);
		foreach ( $cases as $label => [$copies, $expected_code, $expected_slug, $expected_version] ) {
			$res = $run_case( $copies );
			self::assertSame( $expected_code, $res['act']['code'], $label );
			self::assertSame( $expected_slug, $res['diag']['failing_copy_slug'], $label );
			self::assertSame( $expected_version, $res['diag']['failing_copy_version'], $label );
			self::assertNotEmpty( $res['events'], $label );
			$last_event = $res['events'][ count( $res['events'] ) - 1 ];
			self::assertSame( $expected_slug, $last_event['copy_slug'], $label );
			self::assertSame( $expected_version, $last_event['copy_version'], $label );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Verify zero absolute filesystem path leakage across diagnostics and failure events.
			$serialized = json_encode( array( $res['diag'], $res['events'] ), JSON_THROW_ON_ERROR );
			self::assertStringNotContainsString( $this->parent, $serialized, $label );
			self::assertStringNotContainsString( '/secret/path/leak', $serialized, $label );
			self::assertStringNotContainsString( 'ghp_secretplugin', $serialized, $label );
		}

		// Invalid candidate emits sanitized slug while healthy sibling activates cleanly.
		$cand_res = $run_case( array( $healthy_plugin, $bad_candidate ) );
		self::assertTrue( $cand_res['act']['loaded'] );
		self::assertSame( 'active', $cand_res['diag']['state'] );
		self::assertNull( $cand_res['diag']['failing_copy_slug'] );
		self::assertSame( 'bad-candidate-plugin', $cand_res['events'][0]['copy_slug'] );

		// Credential-like prerelease metadata is screened to null on failure.
		$cred_ver_copy = $make_bundled( $plugins_dir . '/cred-ver-plugin', '3.0.0-glpat-abcdefghijklmnopqrst', "<?php\nclass Broken { function ( }\n" );
		$cred_ver_res  = $run_case( array( $healthy_plugin, $cred_ver_copy ) );
		self::assertSame( 'cred-ver-plugin', $cred_ver_res['diag']['failing_copy_slug'] );
		self::assertNull( $cred_ver_res['diag']['failing_copy_version'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Verify credential version metadata never leaks.
		self::assertStringNotContainsString( 'glpat-', json_encode( array( $cred_ver_res['diag'], $cred_ver_res['events'] ), JSON_THROW_ON_ERROR ) );

		// External broker replacement does not blame the healthy active copy.
		$replaced_res = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } $reg = require $data["healthy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 16, "wordpress_version" => "6.8.0")); $GLOBALS["ran_wp_release_updater_v1_broker_p16"] = new stdClass(); $diag = $b->diagnostics(); echo json_encode(array("diag" => $diag, "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'healthy' => $healthy_plugin,
			)
		);
		self::assertSame( 'conflict', $replaced_res['diag']['state'] );
		self::assertNull( $replaced_res['diag']['failing_copy_slug'] );
		self::assertSame( 'broker_replaced', $replaced_res['events'][0]['reason'] );

		// Filesystem root '/' as WP_PLUGIN_DIR never leaks a top-level OS directory segment.
		$root_slash_res = $this->probe(
			'define("WP_PLUGIN_DIR", "/"); require_once $data["v"]; echo json_encode(array("slug" => \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::copy_slug_from_path($data["copy"])));',
			array(
				'v'    => dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php',
				'copy' => $healthy_plugin,
			)
		);
		self::assertNull( $root_slash_res['slug'] );
	}

	private function mutate_candidate( string $target, string $scenario ): ?string {
		$outside = $this->parent . '/out-' . $scenario;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create external symlink target for candidate validation tests.
		mkdir( $outside, 0700, true );
		$path = $target . '/runtime-copy.json';
		if ( 'wrong_filename' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create non-canonical filename fixture.
			file_put_contents( $target . '/other.json', '{}' );
			return $target . '/other.json';
		}
		if ( 'missing' === $scenario || 'missing_runtime' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture file.
			unlink( 'missing' === $scenario ? $path : $target . '/runtime.php' );
		} elseif ( 'symlink_manifest' === $scenario ) {
			copy( $path, $outside . '/runtime-copy.json' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace manifest with symlink.
			unlink( $path );
			return symlink( $outside . '/runtime-copy.json', $path ) ? $path : null;
		} elseif ( 'bad_json' === $scenario || 'bad_keys' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed manifest fixture.
			file_put_contents( $path, 'bad_json' === $scenario ? '{' : '{"package_version":"1.0.0"}' );
		} else {
			$patches = array(
				'bad_runtime_file' => array( 'runtime_file' => 'other.php' ),
				'bad_protocol'     => array( 'runtime_protocol' => 11 ),
				'bad_version'      => array( 'package_version' => 'not-semver' ),
			);
			$this->patch_manifest( $path, $patches[ $scenario ] );
		}
		return $path;
	}

	/**
	 * @param list<array<string,mixed>> $events
	 * @return \Closure(string,string,string,?string,?string,?int):void
	 */
	private function collector( array &$events ): \Closure {
		return static function ( string $stage, string $code, string $reason, ?string $detail, ?string $target_type, ?int $submission_id ) use ( &$events ): void {
			$events[] = array(
				'stage'         => $stage,
				'code'          => $code,
				'reason'        => $reason,
				'detail'        => $detail,
				'target_type'   => $target_type,
				'submission_id' => $submission_id,
			);
		};
	}

	/** @return array<string,mixed> */
	private function env( string $php = '8.2.0', string $wp = '6.8.0', int $protocol = 16 ): array {
		return array(
			'php_version'       => $php,
			'runtime_protocol'  => $protocol,
			'wordpress_version' => $wp,
		);
	}

	/** @param array<string,mixed> $updates */
	private function patch_manifest( string $path, array $updates ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Mutate isolated fixture manifest bytes.
		file_put_contents( $path, json_encode( array_replace( json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ), $updates ), JSON_THROW_ON_ERROR ) );
	}

	private function copy( string $name, string $version = '0.1.0-beta.2' ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated minimal runtime copy directory.
		mkdir( $root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write minimal runtime stub for selection tests.
		file_put_contents( $root . '/runtime.php', "<?php\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$s): array { return array('submission_id'=>\$s['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$d): array { unset(\$d); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n" );
		$this->write_manifest( $root, $version );
		return $root;
	}

	private function full_copy( string $name ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create full runtime copy fixture directory.
		mkdir( $root, 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $f ) {
			copy( dirname( __DIR__, 2 ) . '/' . $f, $root . '/' . $f );
		}
		$this->copy_directory( dirname( __DIR__, 2 ) . '/src', $root . '/src' );
		$this->write_manifest( $root, '1.0.0-beta.32' );
		return $root;
	}

	private function write_manifest( string $root, string $version ): void {
		$manifest = array(
			'package_version'  => $version,
			'php_floor'        => '8.2.0',
			'runtime_file'     => 'runtime.php',
			'runtime_protocol' => 16,
			'wordpress_floor'  => '6.5.0',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write manifest for isolated fixture.
		file_put_contents( $root . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
	}

	private function copy_directory( string $source, string $destination ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Copy nested fixture directories.
		mkdir( $destination, 0700, true );
		$entries = scandir( $source );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				is_dir( $source . '/' . $entry ) ? $this->copy_directory( $source . '/' . $entry, $destination . '/' . $entry ) : copy( $source . '/' . $entry, $destination . '/' . $entry );
			}
		}
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		$file = $this->parent . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script.
		file_put_contents( $file, '<?php $data = ' . var_export( $data, true ) . '; ' . $body );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->parent ) . ' ' . escapeshellarg( $file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function remove( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$child = $path . '/' . $entry;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly during isolated teardown.
				is_dir( $child ) && ! is_link( $child ) ? $this->remove( $child ) : unlink( $child );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture root during teardown.
		rmdir( $path );
	}
}
