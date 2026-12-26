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

		// Custom-version and released-version copies with syntax-damaged FailureText.php never escape activate().
		$custom_broken = $this->full_copy( 'custom-broken-ft', '1.0.0-dev.custom' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Inject parse error into isolated FailureText fixture.
		file_put_contents( $custom_broken . '/src/Dependency/FailureText.php', "<?php\nclass Broken { function ( }\n" );
		$custom_admin = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function is_admin(): bool { return true; } function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } require $data["copy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $act = $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 16, "wordpress_version" => "6.8.0")); echo json_encode(array("act" => $act, "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $custom_broken,
			)
		);
		self::assertSame( 'runtime_load_failed', $custom_admin['act']['code'] );
		self::assertSame( 'runtime_parse_error', $custom_admin['events'][0]['reason'] ?? null );
		self::assertSame( 'ParseError', $custom_admin['events'][0]['detail'] ?? null );
		self::assertSame( '1.0.0-dev.custom', $custom_admin['events'][0]['copy_version'] ?? null );

		$custom_front = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); function is_admin(): bool { return false; } require $data["copy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $act = $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 16, "wordpress_version" => "6.8.0")); echo json_encode(array("act" => $act, "ft_loaded" => class_exists(\RAN\WPReleaseUpdater\V1\Dependency\FailureText::class, false)));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $custom_broken,
			)
		);
		self::assertSame( 'runtime_active', $custom_front['act']['code'] );
		self::assertFalse( $custom_front['ft_loaded'] );

		$partial_broken = $this->full_copy( 'partial-broken', '1.0.0-beta.35' );
		foreach ( array( 'ArchiveSafety.php', 'FailureText.php' ) as $dep ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate partial deploy parse errors in isolated copy.
			file_put_contents( $partial_broken . '/src/Dependency/' . $dep, "<?php\nclass Broken { function ( }\n" );
		}
		$partial_admin = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function is_admin(): bool { return true; } function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } require $data["copy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $act = $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 16, "wordpress_version" => "6.8.0")); echo json_encode(array("act" => $act, "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $partial_broken,
			)
		);
		self::assertSame( 'runtime_load_failed', $partial_admin['act']['code'] );
		self::assertSame( 'ParseError', $partial_admin['events'][0]['detail'] ?? null );
	}

	public function test_single_target_fault_is_contained_while_other_targets_stay_active(): void {
		$copy      = $this->full_copy( 'real-containment' );
		$installed = $this->parent . '/installed-plugins';
		foreach ( array( 'healthy', 'faulting' ) as $slug ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated installed plugin fixtures.
			mkdir( $installed . '/' . $slug, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated plugin header fixtures.
			file_put_contents(
				$installed . '/' . $slug . '/main.php',
				"<?php\n/*\nPlugin Name: " . ucfirst( $slug ) . "\nVersion: 1.0.0\nRequires PHP: 8.2\nRequires at least: 6.5\nUpdate URI: https://github.com/acme/" . $slug . "\n*/\n"
			);
		}
		$real_refresh = $this->probe(
			'define("WP_PLUGIN_DIR",$data["installed"]); define("FS_METHOD","direct"); $GLOBALS["f"]=array(); $GLOBALS["ev"]=array(); $GLOBALS["u"]=array(); $GLOBALS["throw_del"]=false; function add_filter(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function add_action(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function do_action(string $t,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$t) { $GLOBALS["ev"][]=$a[0]; } } function apply_filters(string $t,mixed $v,mixed ...$a): mixed { foreach ($GLOBALS["f"][$t]??array() as $c) { $v=$c($v,...$a); } return $v; } function delete_site_transient(string $n): bool { unset($n); return true; } function get_site_transient(string $n): mixed { unset($n); if ($GLOBALS["throw_del"]) { throw new RuntimeException("ghp_secret"); } return false; } function set_site_transient(string $n,mixed $v,int $e=0): bool { unset($n,$v,$e); return true; } function wp_safe_remote_get(string $u,array $a=array()): array { unset($a); $GLOBALS["u"][]=$u; return array("response"=>array("code"=>200),"headers"=>array(),"body"=>"[]"); } function is_wp_error(mixed $v): bool { unset($v); return false; } function wp_remote_retrieve_response_code(array $r): int { return $r["response"]["code"]; } function wp_remote_retrieve_body(array $r): string { return $r["body"]; } function wp_remote_retrieve_header(array $r,string $h): string { unset($r,$h); return ""; } function get_current_network_id(): int { return 1; } function wp_cache_delete(string $k,string $g=""): bool { unset($k,$g); return true; } $GLOBALS["wpdb"]=new class { public string $options="wp_options"; private ?string $l=null; public function prepare(string $q,mixed ...$a): string { if (str_starts_with($q,"INSERT IGNORE")) { $this->l=(string)($a[2]??""); } return $q; } public function query(string $q): int { if (str_starts_with($q,"DELETE")) { $this->l=null; } return 1; } public function get_row(string $q,mixed $o=OBJECT): ?array { unset($q,$o); return null===$this->l?null:array("option_value"=>$this->l); } }; $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $healthy=$reg->plugin($data["installed"]."/healthy/main.php","acme/healthy","100","github"); $faulting=$reg->plugin($data["installed"]."/faulting/main.php","acme/faulting","200","github"); $healthy->register(); $faulting->register(); $b->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $GLOBALS["throw_del"]=true; $refreshed=$faulting->refresh(); $GLOBALS["throw_del"]=false; $urls_before=count($GLOBALS["u"]); apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/faulting"),"faulting/main.php",array()); $urls_after_faulting=count($GLOBALS["u"]); apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/healthy"),"healthy/main.php",array()); $urls_after_healthy=count($GLOBALS["u"]); echo json_encode(array("refreshed"=>$refreshed,"broker_state"=>$b->diagnostics()["state"],"healthy_status"=>$healthy->status(),"faulting_status"=>$faulting->status(),"faulting_diag"=>$faulting->diagnostics(),"events"=>$GLOBALS["ev"],"urls_before"=>$urls_before,"urls_after_faulting"=>$urls_after_faulting,"urls_after_healthy"=>$urls_after_healthy));',
			array(
				'copy'      => $copy,
				'installed' => $installed,
			)
		);
		self::assertFalse( $real_refresh['refreshed'] );
		self::assertSame( 'active', $real_refresh['broker_state'] );
		self::assertSame( 'active', $real_refresh['healthy_status']['state'] );
		self::assertSame( 'inactive', $real_refresh['faulting_status']['state'] );
		self::assertSame( 'runtime_handoff_invalid', $real_refresh['faulting_status']['code'] );
		self::assertSame( array( array( 'code' => 'runtime_handoff_invalid' ), array( 'code' => 'target_refresh_threw' ) ), $real_refresh['faulting_diag']['diagnostics'] );
		self::assertSame( array( 'target_refresh', 'runtime_handoff_invalid', 'target_refresh_threw', 'RuntimeException' ), array( $real_refresh['events'][0]['stage'], $real_refresh['events'][0]['code'], $real_refresh['events'][0]['reason'], $real_refresh['events'][0]['detail'] ) );
		self::assertSame( $real_refresh['urls_before'], $real_refresh['urls_after_faulting'] );
		self::assertGreaterThan( $real_refresh['urls_after_faulting'], $real_refresh['urls_after_healthy'] );

		// Synthetic fault modes (status/diagnostics/refresh/live registration) contain only the faulting target, while unscoped handles disable the broker.
		$synthetic = $this->copy( 'synthetic-containment' );
		$runtime   = <<<'PHP'
<?php
$state = $ran_wp_release_updater_selected_state;
return new class( $state ) {
	public function __construct( private mixed $state ) {}
	private function make_handle( string $key, bool $faulting ): object {
		$scoped = ( empty( $GLOBALS['skip_for_target'] ) && is_object( $this->state ) && is_callable( array( $this->state, 'for_target' ) ) ) ? $this->state->for_target( $key ) : $this->state;
		return new class( $scoped, $faulting ) {
			public function __construct( private mixed $s, private bool $faulting ) {}
			public function status(): mixed {
				if ( $this->faulting && ! empty( $GLOBALS['trigger_fault'] ) ) {
					if ( 'status_throws' === $GLOBALS['fault_mode'] ) { throw new RuntimeException( 'ghp_secret' ); }
					if ( 'status_invalid' === $GLOBALS['fault_mode'] ) { return 'bad-status'; }
				}
				return array( 'state' => 'active', 'declaration_accepted' => true, 'hooks_registered' => true, 'code' => 'target_active', 'native' => null );
			}
			public function diagnostics(): mixed {
				if ( $this->faulting && ! empty( $GLOBALS['trigger_fault'] ) ) {
					if ( 'diag_throws' === $GLOBALS['fault_mode'] ) { throw new RuntimeException( 'ghp_secret' ); }
					if ( 'diag_invalid' === $GLOBALS['fault_mode'] ) { return 'bad-diag'; }
				}
				return array( 'state' => 'active', 'diagnostics' => array() );
			}
			public function refresh(): mixed {
				if ( $this->faulting && ! empty( $GLOBALS['trigger_fault'] ) ) {
					if ( 'refresh_throws' === $GLOBALS['fault_mode'] ) { throw new RuntimeException( 'ghp_secret' ); }
					if ( 'refresh_invalid' === $GLOBALS['fault_mode'] ) { return 'not-bool'; }
				}
				return true;
			}
		};
	}
	public function boot( array $e, array $subs ): array {
		unset( $e );
		$out = array();
		foreach ( $subs as $s ) {
			$key   = hash( 'sha256', (string) $s['declaration']['installed_file'] );
			$out[] = array( 'submission_id' => $s['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => $key, 'target_handle' => $this->make_handle( $key, str_contains( (string) $s['declaration']['installed_file'], 'broken' ) ) );
		}
		return array( 'accepted' => true, 'code' => 'runtime_active', 'results' => $out );
	}
	public function register_target( array $s ): array {
		if ( 'reg_throws' === ( $GLOBALS['fault_mode'] ?? '' ) && str_contains( (string) $s['declaration']['installed_file'], 'broken' ) ) {
			throw new RuntimeException( 'ghp_secret' );
		}
		$key = hash( 'sha256', (string) $s['declaration']['installed_file'] );
		return array( 'submission_id' => $s['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => $key, 'target_handle' => $this->make_handle( $key, false ) );
	}
	public function release_source( array $d ): array { unset( $d ); return array( 'accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null ); }
};
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated synthetic runtime for fault-containment checks.
		file_put_contents( $synthetic . '/runtime.php', $runtime );
		foreach ( array(
			array( 'status_throws', 'target_status', 'target_status_threw', '$s->status();' ),
			array( 'status_invalid', 'target_status', 'target_status_invalid', '$s->status();' ),
			array( 'diag_throws', 'target_diagnostics', 'target_diagnostics_threw', '$s->diagnostics();' ),
			array( 'diag_invalid', 'target_diagnostics', 'target_diagnostics_invalid', '$s->diagnostics();' ),
			array( 'refresh_throws', 'target_refresh', 'target_refresh_threw', '$s->refresh();' ),
			array( 'refresh_invalid', 'target_refresh', 'target_refresh_invalid', '$s->refresh();' ),
		) as [ $mode, $stage, $reason, $call_expr ] ) {
			$res = $this->probe(
				'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["fault_mode"]=$data["mode"]; $GLOBALS["trigger_fault"]=false; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $s=$reg->plugin("/broken.php","acme/broken","200","github"); $f->register(); $s->register(); $b->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $GLOBALS["trigger_fault"]=true; ' . $call_expr . ' echo json_encode(array("broker"=>$b->diagnostics()["state"],"first"=>$f->status()["state"],"second"=>$s->status(),"events"=>$GLOBALS["ev"]));',
				array(
					'copy' => $synthetic,
					'mode' => $mode,
				)
			);
			self::assertSame( 'active', $res['broker'], $mode );
			self::assertSame( 'active', $res['first'], $mode );
			self::assertSame( array( 'inactive', 'runtime_handoff_invalid' ), array( $res['second']['state'], $res['second']['code'] ), $mode );
			self::assertSame( array( $stage, $reason ), array( $res['events'][0]['stage'], $res['events'][0]['reason'] ), $mode );
		}

		// Live target registration throwing after activation is contained to that target.
		$reg_res = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["fault_mode"]="reg_throws"; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $f->register(); $b->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $late=$reg->plugin("/broken-late.php","acme/broken","200","github"); $ok=$late->register(); echo json_encode(array("ok"=>$ok,"broker"=>$b->diagnostics()["state"],"first"=>$f->status()["state"],"late"=>$late->status(),"events"=>$GLOBALS["ev"]));',
			array( 'copy' => $synthetic )
		);
		self::assertFalse( $reg_res['ok'] );
		self::assertSame( 'active', $reg_res['broker'] );
		self::assertSame( 'active', $reg_res['first'] );
		self::assertSame( array( 'inactive', 'runtime_handoff_invalid' ), array( $reg_res['late']['state'], $reg_res['late']['code'] ) );
		self::assertSame( array( 'target_registration', 'target_registration_threw' ), array( $reg_res['events'][0]['stage'], $reg_res['events'][0]['reason'] ) );

		// Unscoped handle fails closed on the entire broker.
		$unscoped = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["skip_for_target"]=true; $GLOBALS["fault_mode"]="status_throws"; $GLOBALS["trigger_fault"]=false; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $s=$reg->plugin("/broken.php","acme/broken","200","github"); $f->register(); $s->register(); $b->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $GLOBALS["trigger_fault"]=true; $s->status(); echo json_encode(array("broker"=>$b->diagnostics()["state"],"first"=>$f->status()["state"],"second"=>$s->status()["state"]));',
			array( 'copy' => $synthetic )
		);
		self::assertSame( 'inactive', $unscoped['broker'] );
		self::assertSame( 'inactive', $unscoped['first'] );
		self::assertSame( 'inactive', $unscoped['second'] );
	}

	public function test_protocol_15_first_conflict_reports_detail_slug_and_version_and_scrubs_credential_prefixes(): void {
		$plugins_dir = $this->parent . '/wp-plugins-p15';
		$v16_root    = $plugins_dir . '/my-v16-plugin/vendor/rocketsarenostalgic/wp-release-updater';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugin copy root for protocol-15 conflict test.
		mkdir( $v16_root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $v16_root . '/' . $file );
		}
		$this->write_manifest( $v16_root, '2.0.0' );

		// Match real protocol-15 shape: RequestProtocolValidator has no PROTOCOL_VERSION constant, and the live legacy broker reports protocol_version() === 15.
		$res = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); eval("namespace RAN\\\\WPReleaseUpdater\\\\V1\\\\Runtime; final class RequestProtocolValidator {}"); $GLOBALS["ran_wp_release_updater_v1_broker"] = new class { public function protocol_version(): int { return 15; } }; $GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $reg=require $data["copy"]."/bootstrap.php"; echo json_encode(array("diag"=>$reg->diagnostics(),"events"=>$GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $v16_root,
			)
		);
		self::assertSame( 'conflict', $res['diag']['state'] );
		self::assertSame( 'my-v16-plugin', $res['diag']['failing_copy_slug'] );
		self::assertSame( '2.0.0', $res['diag']['failing_copy_version'] );
		self::assertSame( 'runtime_protocol_mismatch', $res['events'][0]['reason'] );
		self::assertSame( 'protocol 15, expected 16', $res['events'][0]['detail'] );
		self::assertSame( 'my-v16-plugin', $res['events'][0]['copy_slug'] );
		self::assertSame( '2.0.0', $res['events'][0]['copy_version'] );

		// Fallback screening must still scrub credential-shaped slugs and versions when protocol 15 loaded first.
		$secret_root = $plugins_dir . '/ghp_FAKEfake0123456789/vendor/rocketsarenostalgic/wp-release-updater';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugin copy root for fallback credential-prefix scrubbing test.
		mkdir( $secret_root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $secret_root . '/' . $file );
		}
		$this->write_manifest( $secret_root, '1.0.0-AKIAFAKEFAKE1234' );
		$scrubbed = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); eval("namespace RAN\\\\WPReleaseUpdater\\\\V1\\\\Runtime; final class RequestProtocolValidator {}"); $GLOBALS["ran_wp_release_updater_v1_broker"] = new class { public function protocol_version(): int { return 15; } }; $GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $reg=require $data["copy"]."/bootstrap.php"; echo json_encode(array("diag"=>$reg->diagnostics(),"events"=>$GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $secret_root,
			)
		);
		self::assertSame( 'conflict', $scrubbed['diag']['state'] );
		self::assertNull( $scrubbed['diag']['failing_copy_slug'] );
		self::assertNull( $scrubbed['diag']['failing_copy_version'] );
		self::assertSame( 'runtime_protocol_mismatch', $scrubbed['events'][0]['reason'] );
		self::assertSame( 'protocol 15, expected 16', $scrubbed['events'][0]['detail'] );
		self::assertNull( $scrubbed['events'][0]['copy_slug'] );
		self::assertNull( $scrubbed['events'][0]['copy_version'] );
	}

	public function test_lifecycle_file_missing_emits_specific_load_reason(): void {
		// 1. Removing a lifecycle file AFTER candidate registration fails closed at runtime_load.
		$copy = $this->full_copy( 'lifecycle-missing-post-reg' );
		$res  = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } require $data["copy"]."/bootstrap.php"; unlink($data["copy"]."/src/Contract/ReleaseVersion.php"); $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$GLOBALS["ev"]));',
			array( 'copy' => $copy )
		);
		self::assertFalse( $res['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $res['act']['code'] );
		self::assertSame( 'candidate_unreadable', $res['events'][0]['reason'] ?? null );

		// 2. A sole copy without optional json-manifest.php activates cleanly, while damaged newest copies (missing lifecycle file, 0-byte manifest/lifecycle, symlink outside root, or unreadable lifecycle file) are skipped pre-election in favor of a healthy older copy.
		$no_manifest = $this->full_copy( 'no-optional-manifest' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Confirm optional json-manifest.php may be omitted (as in GitHub-only consumers).
		unlink( $no_manifest . '/json-manifest.php' );
		$no_manifest_act = $this->probe(
			'require $data["copy"]."/bootstrap.php"; echo json_encode($GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")));',
			array( 'copy' => $no_manifest )
		);
		self::assertTrue( $no_manifest_act['loaded'] );
		self::assertSame( 'runtime_active', $no_manifest_act['code'] );

		$older = $this->full_copy( 'older-healthy' );
		$this->patch_manifest( $older . '/runtime-copy.json', array( 'package_version' => '1.0.0' ) );
		$outside_file = $this->parent . '/outside-target.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create outside-root symlink target for pre-election containment test.
		file_put_contents( $outside_file, "<?php\n// outside\n" );
		$damage_cases = array(
			'missing_lifecycle' => array( 'src/Provider/ReleaseCustodyService.php', 'unlink', 'candidate_files_missing' ),
			'empty_manifest'    => array( 'json-manifest.php', 'empty', 'candidate_unreadable' ),
			'symlink_outside'   => array( 'src/Contract/ReleaseVersion.php', 'symlink', 'candidate_unreadable' ),
			'empty_lifecycle'   => array( 'src/Contract/ReleaseVersion.php', 'empty', 'candidate_unreadable' ),
			'chmod_lifecycle'   => array( 'src/Archive/ArchiveScanner.php', 'chmod', 'candidate_unreadable' ),
		);
		foreach ( $damage_cases as $label => [ $rel_file, $mode, $expected_reason ] ) {
			$newest = $this->full_copy( 'newest-' . $label );
			$this->patch_manifest( $newest . '/runtime-copy.json', array( 'package_version' => '2.0.0' ) );
			$target = $newest . '/' . $rel_file;
			if ( 'unlink' === $mode ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate incomplete newest runtime copy missing a required file.
				unlink( $target );
			} elseif ( 'empty' === $mode ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate zero-byte lifecycle file in newest runtime copy.
				file_put_contents( $target, '' );
			} elseif ( 'symlink' === $mode ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace lifecycle file with a symlink pointing outside the candidate root.
				unlink( $target );
				if ( ! @symlink( $outside_file, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skip symlink case only on hosts denying symlinks.
					continue;
				}
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulate unreadable lifecycle file in newest runtime copy.
				chmod( $target, 0000 );
				if ( is_readable( $target ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions when host ignores 0000 mode (e.g. root).
					chmod( $target, 0600 );
					continue;
				}
			}
			try {
				foreach ( array( 'damaged_first', 'healthy_first' ) as $order ) {
					$fallback = $this->probe(
						'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $first=require $data["first"]."/bootstrap.php"; $second=require $data["second"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$GLOBALS["ev"],"ver_file"=>realpath((string)(new ReflectionClass(\RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class))->getFileName()),"diag"=>$second->diagnostics()));',
						array(
							'first'  => 'damaged_first' === $order ? $newest : $older,
							'second' => 'damaged_first' === $order ? $older : $newest,
						)
					);
					self::assertTrue( $fallback['act']['loaded'], $label . ':' . $order );
					self::assertSame( 'runtime_active', $fallback['act']['code'], $label . ':' . $order );
					self::assertSame( realpath( $older . '/src/Contract/ReleaseVersion.php' ), $fallback['ver_file'], $label . ':' . $order );
					self::assertSame( 1, $fallback['diag']['candidate_count'], $label . ':' . $order );
					self::assertNull( $fallback['diag']['failing_copy_slug'], $label . ':' . $order );
					self::assertSame( $expected_reason, $fallback['events'][0]['reason'] ?? null, $label . ':' . $order );
				}
			} finally {
				if ( 'chmod' === $mode && is_file( $target ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions before teardown.
					chmod( $target, 0600 );
				}
			}
		}

		// 3. When no healthy candidate survives, Site Health and WP-CLI name the damaged copy slug and version.
		$plugins_dir   = $this->parent . '/site-health-plugins';
		$damaged_copy  = $plugins_dir . '/damaged-only-plugin/vendor/rocketsarenostalgic/wp-release-updater';
		$broken_broker = $plugins_dir . '/broken-broker-plugin/vendor/rocketsarenostalgic/wp-release-updater';
		$healthy_peer  = $plugins_dir . '/healthy-peer-plugin/vendor/rocketsarenostalgic/wp-release-updater';
		foreach ( array( $damaged_copy, $broken_broker, $healthy_peer ) as $dest ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create bundled plugin copy root for Site Health tests.
			mkdir( $dest, 0700, true );
			foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $f ) {
				copy( dirname( __DIR__, 2 ) . '/' . $f, $dest . '/' . $f );
			}
			$this->copy_directory( dirname( __DIR__, 2 ) . '/src', $dest . '/src' );
			$this->write_manifest( $dest, $dest === $damaged_copy ? '2.4.0' : '1.2.0' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Zero-byte lifecycle file on the lone damaged candidate.
		file_put_contents( $damaged_copy . '/src/Provider/ReleaseCustodyService.php', '' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove RequestBroker.php on Copy A to trigger bootstrap conflict before healthy Copy B loads.
		unlink( $broken_broker . '/src/Runtime/RequestBroker.php' );

		$lone_health = $this->probe(
			'define("WP_PLUGIN_DIR",$data["plugins"]); define("WP_CLI",true); class WP_CLI { public static array $cmds=array(); public static array $logs=array(); public static function add_command(string $n,callable $c): void { self::$cmds[$n][]=$c; } public static function log(string $m): void { self::$logs[]=$m; } } $GLOBALS["hooks"]=array(); $GLOBALS["wp_version"]="6.8.0"; function is_admin(): bool { return true; } function doing_action(string $h=""): bool { unset($h); return false; } function did_action(string $h): int { unset($h); return 0; } function add_action(string $t,callable $c,int $p=10,int $a=1): void { unset($p,$a); $GLOBALS["hooks"][$t][]=$c; } function add_filter(string $t,callable $c,int $p=10,int $a=1): void { add_action($t,$c,$p,$a); } $reg=require $data["damaged"]."/bootstrap.php"; foreach ($GLOBALS["hooks"]["after_setup_theme"] ?? array() as $cb) { $cb(); } $tests=array(); foreach ($GLOBALS["hooks"]["site_status_tests"] ?? array() as $cb) { $tests=$cb($tests); } $check=isset($tests["direct"]["ran_wp_release_updater_status"]["test"]) ? ($tests["direct"]["ran_wp_release_updater_status"]["test"])() : null; foreach (WP_CLI::$cmds["ran-release-updater status"] ?? array() as $cb) { $cb(); } echo json_encode(array("diag"=>$reg->diagnostics(),"check"=>$check,"logs"=>WP_CLI::$logs));',
			array(
				'plugins' => $plugins_dir,
				'damaged' => $damaged_copy,
			)
		);
		self::assertSame( 'damaged-only-plugin', $lone_health['diag']['failing_copy_slug'] );
		self::assertSame( '2.4.0', $lone_health['diag']['failing_copy_version'] );
		self::assertSame( 'recommended', $lone_health['check']['status'] ?? null );
		self::assertStringContainsString( 'runtime_selection_inactive', (string) ( $lone_health['check']['description'] ?? '' ) );
		self::assertStringContainsString( 'damaged-only-plugin', (string) ( $lone_health['check']['description'] ?? '' ) );
		self::assertStringContainsString( '2.4.0', (string) ( $lone_health['check']['description'] ?? '' ) );
		self::assertStringContainsString( 'damaged-only-plugin 2.4.0', implode( "\n", $lone_health['logs'] ) );

		// 3b. When multiple damaged copies fail registration, broker diagnostics always attribute the highest valid SemVer (including v-prefix and +build) regardless of load order; WP-CLI includes the version even when slug is null; and a foreign object mimicking protocol 16 + active state cannot suppress fallback conflict health.
		$damaged_lo = $this->full_copy( 'damaged-lo' );
		$damaged_hi = $this->full_copy( 'damaged-hi' );
		$this->patch_manifest( $damaged_lo . '/runtime-copy.json', array( 'package_version' => '1.1.0' ) );
		$this->patch_manifest( $damaged_hi . '/runtime-copy.json', array( 'package_version' => 'v2.4.0+build.7' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Zero-byte lifecycle files on both damaged candidates.
		file_put_contents( $damaged_lo . '/src/Provider/ReleaseCustodyService.php', '' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Zero-byte lifecycle files on both damaged candidates.
		file_put_contents( $damaged_hi . '/src/Provider/ReleaseCustodyService.php', '' );
		foreach ( array( array( $damaged_lo, $damaged_hi ), array( $damaged_hi, $damaged_lo ) ) as $pair_idx => $pair ) {
			$cmp_res = $this->probe(
				'define("WP_PLUGIN_DIR",$data["plugins"]); define("WP_CLI",true); class WP_CLI { public static array $cmds=array(); public static array $logs=array(); public static function add_command(string $n,callable $c): void { self::$cmds[$n][]=$c; } public static function log(string $m): void { self::$logs[]=$m; } } $GLOBALS["hooks"]=array(); $GLOBALS["wp_version"]="6.8.0"; function is_admin(): bool { return true; } function doing_action(string $h=""): bool { unset($h); return false; } function did_action(string $h): int { unset($h); return 0; } function add_action(string $t,callable $c,int $p=10,int $a=1): void { unset($p,$a); $GLOBALS["hooks"][$t][]=$c; } function add_filter(string $t,callable $c,int $p=10,int $a=1): void { add_action($t,$c,$p,$a); } $r1=require $data["a"]."/bootstrap.php"; require $data["b"]."/bootstrap.php"; foreach ($GLOBALS["hooks"]["after_setup_theme"] ?? array() as $cb) { $cb(); } foreach (WP_CLI::$cmds["ran-release-updater status"] ?? array() as $cb) { $cb(); } echo json_encode(array("diag"=>$r1->diagnostics(),"logs"=>WP_CLI::$logs));',
				array(
					'plugins' => $plugins_dir,
					'a'       => $pair[0],
					'b'       => $pair[1],
				)
			);
			self::assertNull( $cmp_res['diag']['failing_copy_slug'], 'order:' . $pair_idx );
			self::assertSame( 'v2.4.0+build.7', $cmp_res['diag']['failing_copy_version'], 'order:' . $pair_idx );
		}
		$spoof = $this->probe(
			'define("WP_PLUGIN_DIR",$data["plugins"]); $GLOBALS["hooks"]=array(); function is_admin(): bool { return true; } function add_filter(string $t,callable $c,int $p=10,int $a=1): void { unset($p,$a); $GLOBALS["hooks"][$t][]=$c; } $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=new class { public function protocol_version(): int { return 16; } public function diagnostics(): array { return array("state"=>"active"); } }; require $data["healthy"]."/bootstrap.php"; $tests=array(); foreach ($GLOBALS["hooks"]["site_status_tests"] ?? array() as $cb) { $tests=$cb($tests); } $check=isset($tests["direct"]["ran_wp_release_updater_status"]["test"]) ? ($tests["direct"]["ran_wp_release_updater_status"]["test"])() : null; echo json_encode(array("check"=>$check));',
			array(
				'plugins' => $plugins_dir,
				'healthy' => $healthy_peer,
			)
		);
		self::assertSame( 'critical', $spoof['check']['status'] ?? null );
		self::assertStringContainsString( 'protocol_conflict_inactive', (string) ( $spoof['check']['description'] ?? '' ) );

		// 4. Dynamic $register_health: when Copy A conflicts on missing RequestBroker.php and healthy Copy B later activates (even with 0 targets), Site Health and WP-CLI never stay stuck on protocol_conflict_inactive (in either order).
		foreach ( array( 'broken_first', 'healthy_first' ) as $order ) {
			$dyn = $this->probe(
				'define("WP_PLUGIN_DIR",$data["plugins"]); define("WP_CLI",true); class WP_CLI { public static array $cmds=array(); public static array $logs=array(); public static function add_command(string $n,callable $c): void { self::$cmds[$n][]=$c; } public static function log(string $m): void { self::$logs[]=$m; } } $GLOBALS["hooks"]=array(); $GLOBALS["wp_version"]="6.8.0"; function is_admin(): bool { return true; } function doing_action(string $h=""): bool { unset($h); return false; } function did_action(string $h): int { unset($h); return 0; } function add_action(string $t,callable $c,int $p=10,int $a=1): void { unset($p,$a); $GLOBALS["hooks"][$t][]=$c; } function add_filter(string $t,callable $c,int $p=10,int $a=1): void { add_action($t,$c,$p,$a); } if ("broken_first"===$data["order"]) { require $data["broken"]."/bootstrap.php"; require $data["healthy"]."/bootstrap.php"; foreach ($GLOBALS["hooks"]["after_setup_theme"] ?? array() as $cb) { $cb(); } } else { require $data["healthy"]."/bootstrap.php"; foreach ($GLOBALS["hooks"]["after_setup_theme"] ?? array() as $cb) { $cb(); } $GLOBALS["ran_wp_release_updater_v1_broker"]=new stdClass(); require $data["broken"]."/bootstrap.php"; } $tests=array(); foreach ($GLOBALS["hooks"]["site_status_tests"] ?? array() as $cb) { $tests=$cb($tests); } $check=isset($tests["direct"]["ran_wp_release_updater_status"]["test"]) ? ($tests["direct"]["ran_wp_release_updater_status"]["test"])() : null; foreach (WP_CLI::$cmds["ran-release-updater status"] ?? array() as $cb) { $cb(); } echo json_encode(array("state"=>$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->diagnostics()["state"],"check"=>$check,"logs"=>WP_CLI::$logs));',
				array(
					'plugins' => $plugins_dir,
					'broken'  => $broken_broker,
					'healthy' => $healthy_peer,
					'order'   => $order,
				)
			);
			self::assertSame( 'active', $dyn['state'], $order );
			if ( 'broken_first' === $order ) {
				self::assertSame( 'good', $dyn['check']['status'] ?? null, $order );
			} else {
				self::assertNotSame( 'critical', $dyn['check']['status'] ?? null, $order );
			}
			self::assertStringNotContainsString( 'protocol_conflict_inactive', (string) ( $dyn['check']['description'] ?? '' ), $order );
			self::assertStringNotContainsString( 'protocol_conflict_inactive', implode( "\n", $dyn['logs'] ), $order );
		}
	}

	public function test_preloaded_foreign_origin_classes_fail_closed_at_activation(): void {
		$winner  = $this->full_copy( 'origin-winner' );
		$foreign = $this->full_copy( 'origin-foreign' );
		$this->patch_manifest( $winner . '/runtime-copy.json', array( 'package_version' => '2.0.0' ) );
		$this->patch_manifest( $foreign . '/runtime-copy.json', array( 'package_version' => '1.0.0' ) );

		// 1. Preloaded lifecycle class (ReleaseVersion) from foreign/losing copy fails closed at activation.
		$class_case = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } require_once $data["foreign"]."/src/Contract/ReleaseVersion.php"; require $data["foreign"]."/bootstrap.php"; require $data["winner"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$GLOBALS["ev"]));',
			array(
				'winner'  => $winner,
				'foreign' => $foreign,
			)
		);
		self::assertFalse( $class_case['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $class_case['act']['code'] );
		self::assertSame( 'candidate_unreadable', $class_case['events'][0]['reason'] ?? null );

		// 2. Preloaded lifecycle interface (ReleaseAdapter) from foreign copy fails closed at activation.
		$iface_case = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } require_once $data["foreign"]."/src/Contract/ReleaseAdapter.php"; require $data["winner"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$GLOBALS["ev"]));',
			array(
				'winner'  => $winner,
				'foreign' => $foreign,
			)
		);
		self::assertFalse( $iface_case['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $iface_case['act']['code'] );
		self::assertSame( 'candidate_unreadable', $iface_case['events'][0]['reason'] ?? null );

		// 3. Preloaded SelectedRuntimeState from an unregistered foreign copy fails closed in RequestBroker::run_activation().
		$broker_case = $this->probe(
			'$GLOBALS["ev"]=array(); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } require_once $data["foreign"]."/src/Runtime/SelectedRuntimeState.php"; require $data["winner"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$GLOBALS["ev"]));',
			array(
				'winner'  => $winner,
				'foreign' => $foreign,
			)
		);
		self::assertFalse( $broker_case['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $broker_case['act']['code'] );
		self::assertSame( 'candidate_unreadable', $broker_case['events'][0]['reason'] ?? null );

		// 4. Preloaded lifecycle symbol from the SAME winning copy activates cleanly.
		$same_case = $this->probe(
			'require_once $data["winner"]."/src/Contract/ReleaseVersion.php"; require $data["winner"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act));',
			array( 'winner' => $winner )
		);
		self::assertTrue( $same_case['act']['loaded'] );
		self::assertSame( 'runtime_active', $same_case['act']['code'] );
	}

	private function mutate_candidate( string $target, string $scenario ): string {
		$path = $target . '/runtime-copy.json';
		if ( 'wrong_filename' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create non-canonical filename fixture.
			file_put_contents( $target . '/other.json', '{}' );
			return $target . '/other.json';
		}
		if ( 'missing' === $scenario || 'missing_runtime' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture file.
			unlink( 'missing' === $scenario ? $path : $target . '/runtime.php' );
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

	private function full_copy( string $name, string $version = '1.0.0-beta.32' ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create full runtime copy fixture directory.
		mkdir( $root, 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $f ) {
			copy( dirname( __DIR__, 2 ) . '/' . $f, $root . '/' . $f );
		}
		$this->copy_directory( dirname( __DIR__, 2 ) . '/src', $root . '/src' );
		$this->write_manifest( $root, $version );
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
