<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Verifies per-target fault containment (#163) and additive protocol-12 runtime failure causes (#169).
 */
final class BrokerIsolationAndRuntimeCausesTest extends TestCase {

	private string $parent;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->parent = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/broker-isolation-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated fixture root for broker tests.
		mkdir( $this->parent, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove( $this->parent );
	}

	/** @return array<string,array{string,string,string,?string,bool}> */
	public static function per_target_fault_cases(): array {
		return array(
			'status throws'                   => array( 'status_throws', 'target_status', 'target_status_threw', 'RuntimeException', true ),
			'status throws anonymous'         => array( 'status_throws_anonymous', 'target_status', 'target_status_threw', 'anonymous', true ),
			'status invalid shape'            => array( 'status_invalid', 'target_status', 'target_status_invalid', null, true ),
			'diagnostics throws'              => array( 'diagnostics_throws', 'target_diagnostics', 'target_diagnostics_threw', 'LogicException', true ),
			'diagnostics invalid shape'       => array( 'diagnostics_invalid', 'target_diagnostics', 'target_diagnostics_invalid', null, true ),
			'refresh throws'                  => array( 'refresh_throws', 'target_refresh', 'target_refresh_threw', 'DomainException', true ),
			'refresh non-bool'                => array( 'refresh_invalid', 'target_refresh', 'target_refresh_invalid', null, true ),
			'post-activation register throws' => array( 'register_throws', 'target_registration', 'target_registration_threw', 'RuntimeException', false ),
			'boot status throws'              => array( 'boot_status_throws', 'target_registration', 'target_status_threw', 'RuntimeException', false ),
			'boot diagnostics throws'         => array( 'boot_diagnostics_throws', 'target_registration', 'target_diagnostics_threw', 'TypeError', false ),
		);
	}

	#[DataProvider( 'per_target_fault_cases' )]
	public function test_single_target_fault_is_contained_while_other_targets_stay_active(
		string $mode,
		string $expected_stage,
		string $expected_reason,
		?string $expected_detail,
		bool $expected_accepted
	): void {
		$copy = $this->copy( 'contain-' . $mode );
		$this->replace_runtime( $copy, $this->dual_target_runtime() );
		$events = array();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled test-fixture global read by the synthetic runtime.
		$GLOBALS['fault_mode'] = $mode;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled test-fixture global read by the synthetic runtime.
		$GLOBALS['trigger_fault'] = false;
		try {
			$broker = new RequestBroker( false, null, false, $this->collector( $events ) );
			$broker->register_candidate( $copy . '/runtime-copy.json' );
			$healthy_id = $broker->register_target( $this->declaration( '/healthy.php', 'acme/healthy', '100' ) )['submission_id'];
			$broken_id  = 'register_throws' === $mode ? 0 : $broker->register_target( $this->declaration( '/broken.php', 'acme/broken', '200' ) )['submission_id'];
			$dup_id     = 'register_throws' === $mode ? null : $broker->register_target( $this->declaration( '/broken.php', 'acme/broken', '200' ) )['submission_id'];
			self::assertTrue( $broker->activate( $this->env() )['loaded'], $mode );
			if ( 'register_throws' === $mode ) {
				$broken_id = $broker->register_target( $this->declaration( '/broken.php', 'acme/broken', '200' ) )['submission_id'];
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Trigger post-activation target fault in synthetic runtime.
			$GLOBALS['trigger_fault'] = true;
			$refresh_broken           = in_array( $mode, array( 'refresh_throws', 'refresh_invalid' ), true ) ? $broker->refresh_target( $broken_id ) : null;
			$broken_diag              = in_array( $mode, array( 'diagnostics_throws', 'diagnostics_invalid' ), true ) ? $broker->target_diagnostics( $broken_id ) : null;
			$broken_status            = $broker->target_status( $broken_id );
			$broken_diag              = $broken_diag ?? $broker->target_diagnostics( $broken_id );

			self::assertSame( 'active', $broker->diagnostics()['state'], $mode );
			self::assertSame( array(), $broker->diagnostics()['diagnostics'], $mode );
			self::assertSame( 'active', $broker->target_status( $healthy_id )['state'], $mode );
			self::assertTrue( $broker->refresh_target( $healthy_id ), $mode );
			self::assertSame( array( 'inactive', $expected_accepted, 'runtime_handoff_invalid' ), array( $broken_status['state'], $broken_status['declaration_accepted'], $broken_status['code'] ), $mode );
			self::assertTrue( RequestProtocolValidator::valid_status( $broken_status ), $mode );
			self::assertTrue( RequestProtocolValidator::valid_diagnostics( $broken_diag, 'inactive' ), $mode );
			self::assertSame( array( 'runtime_handoff_invalid', $expected_reason ), array_column( $broken_diag['diagnostics'], 'code' ), $mode );
			if ( is_int( $dup_id ) ) {
				self::assertSame( 'runtime_handoff_invalid', $broker->target_status( $dup_id )['code'], $mode );
			}
			if ( null !== $refresh_broken ) {
				self::assertFalse( $refresh_broken, $mode );
			}
			self::assertSame( array( $expected_stage, 'runtime_handoff_invalid', $expected_reason, $expected_detail, 'plugin' ), array( $events[0]['stage'], $events[0]['code'], $events[0]['reason'], $events[0]['detail'], $events[0]['target_type'] ), $mode );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize event to verify zero secret/path leakage.
			$serialized = json_encode( $events[0], JSON_THROW_ON_ERROR );
			self::assertStringNotContainsString( 'ghp_', $serialized, $mode );
			self::assertStringNotContainsString( '/var/www/', $serialized, $mode );
		} finally {
			unset( $GLOBALS['fault_mode'], $GLOBALS['trigger_fault'] );
		}
	}

	public function test_duplicate_throw_preserves_accepted_original_and_provenance_boundary_fails_closed(): void {
		$copy = $this->copy( 'provenance-boundary' );
		$this->replace_runtime( $copy, $this->dual_target_runtime() );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled test-fixture global for synthetic runtime.
		$GLOBALS['fault_mode'] = 'status_throws';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled test-fixture global for synthetic runtime.
		$GLOBALS['trigger_fault'] = false;
		try {
			$broker = new RequestBroker( false, null, false );
			$broker->register_candidate( $copy . '/runtime-copy.json' );
			$orig = $broker->register_target( $this->declaration( '/broken.php', 'acme/broken', '200' ) )['submission_id'];
			self::assertTrue( $broker->activate( $this->env() )['loaded'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Trigger throw on duplicate registration.
			$GLOBALS['trigger_fault'] = true;
			$dup                      = $broker->register_target( $this->declaration( '/broken.php', 'acme/broken', '200' ) );
			self::assertFalse( $dup['accepted'] );
			self::assertTrue( $broker->target_status( $orig )['declaration_accepted'] );
			self::assertFalse( $broker->target_status( $dup['submission_id'] )['declaration_accepted'] );
		} finally {
			unset( $GLOBALS['fault_mode'], $GLOBALS['trigger_fault'] );
		}

		foreach ( array( 'mid_call_replace', 'tamper_root', 'tamper_source', 'inactive_handoff_throw' ) as $mode ) {
			$res             = $this->probe(
				'function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); $GLOBALS["fault_mode"]="status_throws"; $GLOBALS["trigger_fault"]=false; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker"]; $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $s=$reg->plugin("/broken.php","acme/broken","200","github"); $f->register(); $s->register(); $b->activate(array("php_version"=>"8.2.0","runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); if ("mid_call_replace"===$data["mode"]) { $GLOBALS["trigger_fault"]=true; $s->status(); $GLOBALS["fault_mode"]="replace_broker_and_throw"; $f->status(); } elseif ("tamper_root"===$data["mode"]) { $GLOBALS["ran_wp_release_updater_v1_broker_provenance"]["root"]="/tmp/x"; $f->status(); } elseif ("tamper_source"===$data["mode"]) { $GLOBALS["ran_wp_release_updater_v1_broker_provenance"]["source"]="/tmp/x/RequestBroker.php"; $f->status(); } else { $GLOBALS["fault_mode"]="inactive_handoff_throw"; $reg->plugin("/third.php","acme/third","300","github")->register(); } echo json_encode(array("broker"=>$b->diagnostics(),"first"=>$f->status(),"second"=>$s->status(),"events"=>$GLOBALS["ev"]));',
				array(
					'copy' => $copy,
					'mode' => $mode,
				)
			);
			$expected_code   = 'inactive_handoff_throw' === $mode ? 'runtime_handoff_invalid' : 'protocol_conflict_inactive';
			$expected_reason = 'inactive_handoff_throw' === $mode ? 'handoff_ownership_invalid' : 'broker_replaced';
			self::assertContains( $res['broker']['state'], array( 'inactive', 'conflict' ), $mode );
			self::assertSame( array( $expected_code, $expected_code ), array( $res['first']['code'], $res['second']['code'] ), $mode );
			self::assertContains( $expected_reason, array_column( $res['events'], 'reason' ), $mode );
		}
	}

	public function test_candidate_selection_and_release_declaration_causes_in_process(): void {
		$candidate_cases = array(
			'wrong_filename'   => array( 'candidate_filename_invalid', null ),
			'missing'          => array( 'candidate_unreadable', null ),
			'symlink_manifest' => array( 'symlink_in_runtime', null ),
			'bad_json'         => array( 'manifest_json_invalid', null ),
			'bad_keys'         => array( 'manifest_keys_invalid', null ),
			'bad_revision'     => array( 'package_revision_invalid', null ),
			'bad_runtime_file' => array( 'runtime_file_invalid', null ),
			'bad_protocol'     => array( 'runtime_protocol_mismatch', 'protocol 11, expected 15' ),
			'bad_version'      => array( 'manifest_version_invalid', 'package_version' ),
			'symlink_src'      => array( 'symlink_in_runtime', null ),
			'missing_runtime'  => array( 'candidate_files_missing', null ),
		);
		foreach ( $candidate_cases as $scenario => [$expected_reason, $expected_detail] ) {
			$target = $this->copy( 'cand-' . $scenario );
			$path   = $this->mutate_candidate( $target, $scenario );
			if ( null === $path ) {
				continue;
			}
			$events = array();
			$broker = new RequestBroker( false, null, false, $this->collector( $events ) );
			self::assertFalse( $broker->register_candidate( $path ), $scenario );
			self::assertSame( array( 'candidate_registration', $expected_reason, $expected_detail ), array( $events[0]['stage'], $events[0]['reason'], $events[0]['detail'] ), $scenario );
		}

		$selection_cases = array(
			'env_keys'          => array( 'runtime_environment_invalid', 'environment_keys_invalid', null, array( 'php_version' => '8.2.0' ) ),
			'env_protocol'      => array( 'runtime_environment_invalid', 'runtime_protocol_mismatch', 'protocol 11, expected 15', $this->env( '8.2.0', '6.8.0', 11 ) ),
			'env_php'           => array( 'runtime_environment_invalid', 'php_version_invalid', null, $this->env( 'bad' ) ),
			'env_wp'            => array( 'runtime_environment_invalid', 'wp_version_invalid', null, $this->env( '8.2.0', 'bad' ) ),
			'no_candidates'     => array( 'runtime_selection_inactive', 'no_candidates', null, $this->env() ),
			'php_floor'         => array( 'runtime_selection_inactive', 'php_floor_unmet', 'php 8.1.0, required 8.2.0', $this->env( '8.1.0' ) ),
			'wp_floor'          => array( 'runtime_selection_inactive', 'wp_floor_unmet', 'wp 6.4.0, required 6.5.0', $this->env( '8.2.0', '6.4.0' ) ),
			'mixed_floors'      => array( 'runtime_selection_inactive', 'environment_floors_unmet', null, $this->env() ),
			'revision_conflict' => array( 'runtime_selection_inactive', 'revision_conflict', 'version 0.1.0-beta.2', $this->env() ),
			'parse_error'       => array( 'runtime_load_failed', 'runtime_parse_error', 'ParseError', $this->env() ),
			'fatal_error'       => array( 'runtime_load_failed', 'runtime_fatal_error', 'TypeError', $this->env() ),
			'load_throws'       => array( 'runtime_load_failed', 'runtime_load_threw', 'RuntimeException', $this->env() ),
			'symlink_entry'     => array( 'runtime_load_failed', 'symlink_in_runtime', null, $this->env() ),
		);
		foreach ( $selection_cases as $scenario => [$expected_code, $expected_reason, $expected_detail, $env] ) {
			$events = array();
			$broker = new RequestBroker( false, null, false, $this->collector( $events ) );
			if ( 'no_candidates' !== $scenario ) {
				$first = $this->copy( 'sel-a-' . $scenario, '0.1.0-beta.2', 'a' );
				if ( 'mixed_floors' === $scenario || 'revision_conflict' === $scenario ) {
					$second = $this->copy( 'sel-b-' . $scenario, 'mixed_floors' === $scenario ? '0.1.0-beta.3' : '0.1.0-beta.2', 'b' );
					if ( 'mixed_floors' === $scenario ) {
						$this->patch_manifest( $first . '/runtime-copy.json', array( 'php_floor' => '9.0.0' ) );
						$this->patch_manifest( $second . '/runtime-copy.json', array( 'wordpress_floor' => '9.0.0' ) );
					}
					$broker->register_candidate( $second . '/runtime-copy.json' );
				} elseif ( 'parse_error' === $scenario ) {
					$this->replace_runtime( $first, "<?php\nthis is invalid syntax (\n" );
				} elseif ( 'fatal_error' === $scenario ) {
					$this->replace_runtime( $first, "<?php\nthrow new TypeError('ghp_1234567890abcdef /var/www/secret');\n" );
				} elseif ( 'load_throws' === $scenario ) {
					$this->replace_runtime( $first, "<?php\nthrow new RuntimeException('https://user:pass@example.com/secret');\n" );
				}
				$broker->register_candidate( $first . '/runtime-copy.json' );
				if ( 'symlink_entry' === $scenario ) {
					$outside = $this->parent . '/outside-entry.php';
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create external runtime target for symlink swap.
					file_put_contents( $outside, "<?php\nreturn new stdClass();\n" );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace runtime.php with symlink.
					unlink( $first . '/runtime.php' );
					if ( ! symlink( $outside, $first . '/runtime.php' ) ) {
						continue;
					}
				}
			}
			$act = $broker->activate( $env );
			self::assertFalse( $act['loaded'], $scenario );
			self::assertSame( array( $expected_code, $expected_reason, $expected_detail ), array( $act['code'], $events[0]['reason'], $events[0]['detail'] ), $scenario );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize event to verify zero path/secret leakage.
			self::assertStringNotContainsString( $this->parent, json_encode( $events[0], JSON_THROW_ON_ERROR ), $scenario );
		}

		$base = array(
			'provider_code'          => 'github',
			'target_type'            => 'plugin',
			'repository_locator'     => 'acme/demo',
			'repository_identity'    => '12345',
			'channel'                => 'stable',
			'credential_resolver'    => null,
			'maximum_artifact_bytes' => 52428800,
			'operation_guard'        => null,
		);
		foreach (
			array(
				'target_type'            => 'widget',
				'provider_code'          => 'INVALID',
				'repository_locator'     => 'bad locator',
				'repository_identity'    => 'bad id',
				'channel'                => 'nightly',
				'maximum_artifact_bytes' => 0,
			) as $field => $value
		) {
			$events = array();
			$broker = new RequestBroker( false, null, false, $this->collector( $events ) );
			$res    = $broker->release_source( array_replace( $base, array( $field => $value ) ) );
			self::assertSame( array( false, 'invalid_configuration', 'release_declaration_invalid', $field ), array( $res['accepted'], $res['code'], $events[0]['reason'], $events[0]['detail'] ), $field );
		}
	}

	public function test_bootstrap_conflicts_and_runtime_detail_screener(): void {
		foreach (
			array(
				'bad_json'       => array( 'manifest_json_invalid', null ),
				'bad_protocol'   => array( 'runtime_protocol_mismatch', 'protocol 11, expected 15' ),
				'bad_version'    => array( 'manifest_version_invalid', 'package_version' ),
				'foreign_broker' => array( 'broker_origin_invalid', null ),
				'state_conflict' => array( 'symbol_conflict', null ),
			) as $scenario => [$expected_reason, $expected_detail]
		) {
			$copy  = $this->copy( 'boot-' . $scenario );
			$extra = array(
				'copy'     => $copy,
				'scenario' => $scenario,
			);
			if ( 'bad_json' === $scenario ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed JSON fixture.
				file_put_contents( $copy . '/runtime-copy.json', '{' );
			} elseif ( 'bad_protocol' === $scenario ) {
				$this->patch_manifest( $copy . '/runtime-copy.json', array( 'runtime_protocol' => 11 ) );
			} elseif ( 'bad_version' === $scenario ) {
				$this->patch_manifest( $copy . '/runtime-copy.json', array( 'package_version' => 'invalid' ) );
			} elseif ( 'state_conflict' === $scenario ) {
				$foreign = $this->parent . '/foreign-state.php';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preload conflicting SelectedRuntimeState.
				file_put_contents( $foreign, "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Runtime; final class SelectedRuntimeState {}\n" );
				$extra['foreign_state'] = $foreign;
			}
			$res = $this->probe(
				'function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); if ("foreign_broker"===$data["scenario"]) { $GLOBALS["ran_wp_release_updater_v1_broker"]=new stdClass(); } if (isset($data["foreign_state"])) { require_once $data["foreign_state"]; } $reg=require $data["copy"]."/bootstrap.php"; echo json_encode(array("state"=>$reg->diagnostics()["state"],"event"=>$GLOBALS["ev"][0]??null));',
				$extra
			);
			self::assertSame( array( 'conflict', 'bootstrap', $expected_reason, $expected_detail ), array( $res['state'], $res['event']['stage'], $res['event']['reason'], $res['event']['detail'] ), $scenario );
		}

		$hostile = array( 'ghp_1234567890abcdefghijklmnopqrstuvwx', 'github_pat_11ABCDEFG_secretvalue', 'Bearer abcd1234', 'Bearer secretTokenValue99', 'https://user:pass@api.github.com/repos/private/repo?sig=abcdef1234567890', hash( 'sha256', 'secret-digest' ), '/var/www/html/wp-content/plugins/private/main.php', '<script>alert(1)</script>', str_repeat( 'a ', 58 ) . 'ghp_1234567890abcdef', 'client_secret' );
		$allowed = array( 'protocol 11, expected 15', 'php 8.1.0, required 8.2.0', 'wp 6.4.0, required 6.5.0', 'version 0.1.0-beta.2', 'package_version', 'repository_identity', 'anonymous', 'RuntimeException', 'UnexpectedValueException' );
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

	public function test_full_copy_causes_hook_containment_and_mixed_protocol_12_compat(): void {
		$copy      = $this->full_copy( 'shared-runtime' );
		$installed = $this->parent . '/installed';
		foreach ( array( 'broken', 'healthy' ) as $slug ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugin fixture directory.
			mkdir( $installed . '/' . $slug, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated plugin header.
			file_put_contents( $installed . '/' . $slug . '/main.php', "<?php\n/*\nPlugin Name: {$slug}\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/{$slug}\n*/\n" );
		}

		// 1. Batched runtime-level release_source causes (proves zero ext-ctype under php -n).
		$rel = $this->probe(
			'function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $out=array(); foreach (array("unsupported"=>array("plugin","acme/broken","12345","gitlab"),"github_identity"=>array("plugin","acme/broken","not-numeric","github"),"github_locator"=>array("plugin","acme/..","12345","github"),"bad_wp"=>array("plugin","acme/broken","12345","github")) as $n=>$a) { $GLOBALS["ev"]=array(); $GLOBALS["wp_version"]="bad_wp"===$n?"invalid":"6.8.0"; $reg->releases(...$a)->list(); $out[$n]=$GLOBALS["ev"][0]??null; } echo json_encode($out);',
			array( 'copy' => $copy )
		);
		self::assertSame( 'unsupported_provider', $rel['unsupported']['code'] );
		self::assertSame( 'unsupported_provider', $rel['unsupported']['reason'] );
		self::assertSame( array( 'release_declaration_invalid', 'repository_identity' ), array( $rel['github_identity']['reason'], $rel['github_identity']['detail'] ) );
		self::assertSame( array( 'release_declaration_invalid', 'repository_locator' ), array( $rel['github_locator']['reason'], $rel['github_locator']['detail'] ) );
		self::assertSame( 'wp_version_invalid', $rel['bad_wp']['reason'] );

		// 2. Symbol conflict + composition causes sharing the same 1 full copy.
		$foreign_iface = $this->parent . '/foreign-iface.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preload conflicting ReleaseAdapter interface.
		file_put_contents( $foreign_iface, "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Contract; interface ReleaseAdapter {}\n" );
		$sym = $this->probe(
			'function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); require_once $data["foreign"]; require $data["copy"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); echo json_encode(array("code"=>$act["code"],"event"=>$GLOBALS["ev"][0]??null));',
			array(
				'copy'    => $copy,
				'foreign' => $foreign_iface,
			)
		);
		self::assertSame( array( 'runtime_load_failed', 'symbol_conflict', null ), array( $sym['code'], $sym['event']['reason'], $sym['event']['detail'] ) );

		foreach (
			array(
				'comp_no_wpdb'  => 'wpdb_unavailable',
				'comp_no_hooks' => 'wordpress_hooks_unavailable',
				'comp_bad_wp'   => 'wp_version_invalid',
				'comp_bad_net'  => 'network_id_invalid',
			) as $scenario => $expected_reason
		) {
			$comp = $this->probe(
				'define("WP_PLUGIN_DIR",$data["installed"]); function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } if ("comp_no_hooks"!==$data["scenario"]) { function add_filter(string $h,mixed $c,int $p=10,int $a=1): void {} } if ("comp_bad_net"===$data["scenario"]) { function get_current_network_id(): int { return 0; } } $GLOBALS["ev"]=array(); $GLOBALS["wpdb"]="comp_no_wpdb"===$data["scenario"]?null:new stdClass(); $GLOBALS["wp_version"]="comp_bad_wp"===$data["scenario"]?"invalid":"6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $reg->plugin($data["installed"]."/broken/main.php","acme/broken","12345","github")->register(); echo json_encode($GLOBALS["ev"][0]??null);',
				array(
					'copy'      => $copy,
					'installed' => $installed,
					'scenario'  => $scenario,
				)
			);
			self::assertSame( array( 'target_composition', $expected_reason ), array( $comp['stage'], $comp['reason'] ), $scenario );
		}

		// 3. Contained target's native hooks make 0 provider HTTP calls while healthy sibling still operates.
		$hooks = $this->probe(
			'define("WP_PLUGIN_DIR",$data["installed"]); define("FS_METHOD","direct"); $GLOBALS["f"]=array(); $GLOBALS["u"]=array(); $GLOBALS["td"]=false; function add_filter(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function add_action(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function do_action(string $t,mixed ...$a): void {} function apply_filters(string $t,mixed $v,mixed ...$a): mixed { foreach ($GLOBALS["f"][$t]??array() as $c) { $v=$c($v,...$a); } return $v; } function delete_site_transient(string $n): bool { unset($n); if ($GLOBALS["td"]) { throw new RuntimeException("ghp_secret"); } return true; } function get_site_transient(string $n): mixed { unset($n); return false; } function set_site_transient(string $n,mixed $v,int $e=0): bool { unset($n,$v,$e); return true; } function wp_safe_remote_get(string $u,array $a=array()): array { unset($a); $GLOBALS["u"][]=$u; return array("response"=>array("code"=>200),"headers"=>array(),"body"=>"[]"); } function is_wp_error(mixed $v): bool { unset($v); return false; } function wp_remote_retrieve_response_code(array $r): int { return $r["response"]["code"]; } function wp_remote_retrieve_body(array $r): string { return $r["body"]; } function wp_remote_retrieve_header(array $r,string $h): string { unset($r,$h); return ""; } function get_current_network_id(): int { return 1; } function wp_cache_delete(string $k,string $g=""): bool { unset($k,$g); return true; } $GLOBALS["wpdb"]=new class { public string $options="wp_options"; private ?string $l=null; public function prepare(string $q,mixed ...$a): string { if (str_starts_with($q,"INSERT IGNORE")) { $this->l=(string)($a[2]??""); } return $q; } public function query(string $q): int { if (str_starts_with($q,"DELETE")) { $this->l=null; } return 1; } public function get_row(string $q,mixed $o=OBJECT): ?array { unset($q,$o); return null===$this->l?null:array("option_value"=>$this->l); } }; $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $b=$reg->plugin($data["installed"]."/broken/main.php","acme/broken","100","github"); $h=$reg->plugin($data["installed"]."/healthy/main.php","acme/healthy","200","github"); $b->register(); $h->register(); $GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $GLOBALS["td"]=true; $ref=$b->refresh(); $GLOBALS["td"]=false; apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/broken"),"broken/main.php",array()); apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/healthy"),"healthy/main.php",array()); echo json_encode(array("ref"=>$ref,"b"=>$b->status(),"bd"=>$b->diagnostics(),"h"=>$h->status(),"u"=>$GLOBALS["u"]));',
			array(
				'copy'      => $copy,
				'installed' => $installed,
			)
		);
		self::assertFalse( $hooks['ref'] );
		self::assertSame( array( 'inactive', 'active' ), array( $hooks['b']['state'], $hooks['h']['state'] ) );
		self::assertTrue( RequestProtocolValidator::valid_diagnostics( $hooks['bd'], 'inactive' ) );
		self::assertCount( 0, array_filter( $hooks['u'], static fn ( string $u ): bool => str_contains( $u, 'acme/broken' ) ) );
		self::assertNotEmpty( array_filter( $hooks['u'], static fn ( string $u ): bool => str_contains( $u, 'acme/healthy' ) ) );

		// 4. Mixed protocol-12 compat: older protocol-12 broker copy (without screen_exception_class/for_target) + new runtime.php with composition throw.
		$old = $this->copy( 'old-p12-broker', '1.0.0-beta.30', 'old' );
		foreach (
			array(
				$old . '/src/Runtime/RequestProtocolValidator.php' => array( 'function screen_exception_class(', 'function screen_runtime_detail(' ),
				$old . '/src/Runtime/SelectedRuntimeState.php'     => array( 'function for_target(', 'function contain_target(' ),
			) as $file => $targets
		) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Strip additive methods from isolated old-broker fixture.
			file_put_contents( $file, str_replace( $targets, array_map( static fn ( string $t ): string => str_replace( 'function ', 'function legacy_', $t ), $targets ), (string) file_get_contents( $file ) ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Strip observer binding from old broker fixture.
		file_put_contents( $old . '/src/Runtime/RequestBroker.php', str_replace( array( '$this->emit_failure( $stage, $code, $reason, $detail, $target_type, $submission_id );', '$this->selected_runtime_state->contain_target( $key )', 'RequestProtocolValidator::screen_exception_class', 'RequestProtocolValidator::screen_runtime_detail' ), array( '', 'true', 'RequestProtocolValidator::legacy_screen_exception_class', 'RequestProtocolValidator::legacy_screen_runtime_detail' ), (string) file_get_contents( $old . '/src/Runtime/RequestBroker.php' ) ) );
		$this->patch_manifest( $old . '/runtime-copy.json', array( 'package_revision' => $this->identity( $old ) ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture runtime.php.
		$rt     = (string) file_get_contents( $copy . '/runtime.php' );
		$needle = 'return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::compose_from_declaration(';
		$rt     = str_replace( $needle, "if ( 'broken/main.php' === \$identity ) { throw new \\RuntimeException( 'ghp_1234567890abcdef' ); }\n\t\t\t" . $needle, $rt, $count );
		self::assertSame( 1, $count );
		$this->replace_runtime( $copy, $rt );

		$mixed = $this->probe(
			'define("WP_PLUGIN_DIR",$data["installed"]); function add_filter(string $h,mixed $c,int $p=10,int $a=1): void {} function add_action(string $h,mixed $c,int $p=10,int $a=1): void {} $GLOBALS["wpdb"]=new stdClass(); $GLOBALS["wp_version"]="6.8.0"; $old=require $data["old"]."/bootstrap.php"; $new=require $data["new"]."/bootstrap.php"; $b=$old->plugin($data["installed"]."/broken/main.php","acme/broken","100","github"); $h=$new->plugin($data["installed"]."/healthy/main.php","acme/healthy","200","github"); $b->register(); $h->register(); $act=$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); echo json_encode(array("loaded"=>$act["loaded"],"broken"=>$b->status(),"healthy"=>$h->status()));',
			array(
				'old'       => $old,
				'new'       => $copy,
				'installed' => $installed,
			)
		);
		self::assertTrue( $mixed['loaded'] );
		self::assertSame( array( 'inactive', 'target_composition_failed' ), array( $mixed['broken']['state'], $mixed['broken']['code'] ) );
		self::assertSame( array( 'active', 'target_active' ), array( $mixed['healthy']['state'], $mixed['healthy']['code'] ) );
	}

	public function test_runtime_failed_listener_exceptions_propagate_across_bootstrap_and_release_source_boundaries(): void {
		$copy = $this->full_copy( 'runtime-failed-propagate' );
		$res  = $this->probe(
			'$GLOBALS["err"]=new RuntimeException("Observer threw."); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { throw $GLOBALS["err"]; } } $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $caught_same=false; try { $reg->releases("plugin","acme/broken","12345","gitlab")->list(); } catch (Throwable $e) { $caught_same=$e===$GLOBALS["err"]; } $conflict_same=false; $GLOBALS["ran_wp_release_updater_v1_broker"]=new stdClass(); try { require $data["copy"]."/bootstrap.php"; } catch (Throwable $e) { $conflict_same=$e===$GLOBALS["err"]; } echo json_encode(array("release_source"=>$caught_same,"bootstrap_conflict"=>$conflict_same,"provenance_cleared"=>!isset($GLOBALS["ran_wp_release_updater_v1_broker_provenance"])));',
			array( 'copy' => $copy )
		);
		self::assertSame(
			array(
				'release_source'     => true,
				'bootstrap_conflict' => true,
				'provenance_cleared' => true,
			),
			$res
		);
	}

	public function test_liveness_survives_mid_request_broker_source_removal_and_unscoped_containment_fails_closed(): void {
		$installed = $this->parent . '/self-update-installed/demo';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugin fixture directory.
		mkdir( $installed, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated plugin header.
		file_put_contents( $installed . '/main.php', "<?php\n/*\nPlugin Name: demo\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/demo\n*/\n" );

		foreach ( array( 'source', 'root' ) as $tamper_field ) {
			$copy = $this->full_copy( 'self-update-' . $tamper_field );
			$res  = $this->probe(
				'define("WP_PLUGIN_DIR",dirname($data["installed"])); define("FS_METHOD","direct"); $GLOBALS["f"]=array(); $GLOBALS["u"]=array(); function add_filter(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function add_action(string $t,mixed $c,int $p=10,int $a=1): void { $GLOBALS["f"][$t][]=$c; } function do_action(string $t,mixed ...$a): void {} function apply_filters(string $t,mixed $v,mixed ...$a): mixed { foreach ($GLOBALS["f"][$t]??array() as $c) { $v=$c($v,...$a); } return $v; } function delete_site_transient(string $n): bool { unset($n); return true; } function get_site_transient(string $n): mixed { unset($n); return false; } function set_site_transient(string $n,mixed $v,int $e=0): bool { unset($n,$v,$e); return true; } function wp_safe_remote_get(string $u,array $a=array()): array { unset($a); $GLOBALS["u"][]=$u; return array("response"=>array("code"=>200),"headers"=>array(),"body"=>"[]"); } function is_wp_error(mixed $v): bool { unset($v); return false; } function wp_remote_retrieve_response_code(array $r): int { return $r["response"]["code"]; } function wp_remote_retrieve_body(array $r): string { return $r["body"]; } function wp_remote_retrieve_header(array $r,string $h): string { unset($r,$h); return ""; } function get_current_network_id(): int { return 1; } function wp_cache_delete(string $k,string $g=""): bool { unset($k,$g); return true; } $GLOBALS["wpdb"]=new class { public string $options="wp_options"; private ?string $l=null; public function prepare(string $q,mixed ...$a): string { if (str_starts_with($q,"INSERT IGNORE")) { $this->l=(string)($a[2]??""); } return $q; } public function query(string $q): int { if (str_starts_with($q,"DELETE")) { $this->l=null; } return 1; } public function get_row(string $q,mixed $o=OBJECT): ?array { unset($q,$o); return null===$this->l?null:array("option_value"=>$this->l); } }; $GLOBALS["wp_version"]="6.8.0"; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker"]; $t=$reg->plugin($data["installed"]."/main.php","acme/demo","100","github"); $t->register(); $b->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $sp=(new ReflectionProperty($b,"selected_runtime_state"))->getValue($b); $pl=new ReflectionMethod($b,"protocol_live"); unlink($data["copy"]."/src/Runtime/RequestBroker.php"); clearstatcache(true); $after_unlink=array("protocol_live"=>$pl->invoke($b),"broker_is_live"=>$sp->broker_is_live(),"state"=>$b->diagnostics()["state"]); apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/demo"),"demo/main.php",array()); $calls_after_unlink=count($GLOBALS["u"]); $GLOBALS["ran_wp_release_updater_v1_broker_provenance"][$data["field"]]="/tmp/tampered"; $after_tamper=array("protocol_live"=>$pl->invoke($b),"broker_is_live"=>$sp->broker_is_live(),"state"=>$b->diagnostics()["state"]); apply_filters("update_plugins_github.com",false,array("Version"=>"1.0.0","UpdateURI"=>"https://github.com/acme/demo"),"demo/main.php",array()); echo json_encode(array("after_unlink"=>$after_unlink,"calls_after_unlink"=>$calls_after_unlink,"after_tamper"=>$after_tamper,"calls_after_tamper"=>count($GLOBALS["u"])));',
				array(
					'copy'      => $copy,
					'installed' => $installed,
					'field'     => $tamper_field,
				)
			);
			self::assertSame(
				array(
					'protocol_live'  => true,
					'broker_is_live' => true,
					'state'          => 'active',
				),
				$res['after_unlink'],
				$tamper_field
			);
			self::assertGreaterThan( 0, $res['calls_after_unlink'], $tamper_field );
			self::assertSame(
				array(
					'protocol_live'  => false,
					'broker_is_live' => false,
					'state'          => 'conflict',
				),
				$res['after_tamper'],
				$tamper_field
			);
			self::assertSame( $res['calls_after_unlink'], $res['calls_after_tamper'], $tamper_field );
		}

		$unscoped = $this->copy( 'unscoped-containment' );
		$this->replace_runtime( $unscoped, $this->dual_target_runtime() );
		$fail_closed = $this->probe(
			'function do_action(string $h,mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $GLOBALS["ev"][]=$a[0]; } } $GLOBALS["ev"]=array(); $GLOBALS["skip_for_target"]=true; $GLOBALS["fault_mode"]="status_throws"; $GLOBALS["trigger_fault"]=false; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker"]; $sp=(new ReflectionProperty($b,"selected_runtime_state"))->getValue($b); $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $s=$reg->plugin("/broken.php","acme/broken","200","github"); $f->register(); $s->register(); $b->activate(array("php_version"=>"8.2.0","runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); $GLOBALS["trigger_fault"]=true; $s->status(); echo json_encode(array("broker"=>$b->diagnostics(),"live"=>$sp->broker_is_live(),"first"=>$f->status(),"second"=>$s->status(),"events"=>$GLOBALS["ev"]));',
			array( 'copy' => $unscoped )
		);
		self::assertSame( 'inactive', $fail_closed['broker']['state'] );
		self::assertFalse( $fail_closed['live'] );
		self::assertSame( array( 'inactive', 'runtime_handoff_invalid' ), array( $fail_closed['first']['state'], $fail_closed['first']['code'] ) );
		self::assertSame( array( 'inactive', 'runtime_handoff_invalid' ), array( $fail_closed['second']['state'], $fail_closed['second']['code'] ) );
		self::assertCount( 1, $fail_closed['events'] );
		self::assertSame( array( 'target_status', 'runtime_handoff_invalid', 'target_status_threw', 'RuntimeException' ), array( $fail_closed['events'][0]['stage'], $fail_closed['events'][0]['code'], $fail_closed['events'][0]['reason'], $fail_closed['events'][0]['detail'] ) );
	}

	public function test_throwing_runtime_failed_observer_settles_broker_activation_and_survives_older_validator_class(): void {
		// B2: a runtime_failed_v1 listener exception during boot containment settles broker state to inactive and propagates through SelectedRuntimeState::activate().
		$copy = $this->copy( 'boot-observer-throw' );
		$this->replace_runtime( $copy, $this->dual_target_runtime() );
		$boot_result = $this->probe(
			'$expected = new RuntimeException("Boot observer boom"); function do_action(string $h,mixed ...$a): void { unset($a); if ("ran_wp_release_updater_runtime_failed_v1"===$h) { throw $GLOBALS["expected_err"]; } } $GLOBALS["expected_err"]=$expected; $GLOBALS["wp_version"]="6.8.0"; $GLOBALS["fault_mode"]="boot_status_throws"; $reg=require $data["copy"]."/bootstrap.php"; $b=$GLOBALS["ran_wp_release_updater_v1_broker"]; $sp=(new ReflectionProperty($b,"selected_runtime_state"))->getValue($b); $f=$reg->plugin("/healthy.php","acme/healthy","100","github"); $s=$reg->plugin("/broken.php","acme/broken","200","github"); $f->register(); $s->register(); $same=false; try { $sp->activate(); } catch (Throwable $e) { $same = ($e === $expected); } $second=$b->activate(array("php_version"=>PHP_VERSION,"runtime_protocol"=>15,"wordpress_version"=>"6.8.0")); echo json_encode(array("same"=>$same,"state"=>$b->diagnostics()["state"],"second_code"=>$second["code"],"live"=>$sp->broker_is_live()));',
			array( 'copy' => $copy )
		);
		self::assertTrue( $boot_result['same'] );
		self::assertSame( 'inactive', $boot_result['state'] );
		self::assertSame( 'runtime_handoff_invalid', $boot_result['second_code'] );
		self::assertFalse( $boot_result['live'] );

		// B3: when an older protocol-13 copy loaded RequestProtocolValidator without mark_observer_error(), a throwing listener still propagates intact.
		$older_validator_result = $this->probe(
			'eval("namespace RAN\\\\WPReleaseUpdater\\\\V1\\\\Runtime; final class RequestProtocolValidator {}"); $expected = new RuntimeException("Legacy validator observer boom"); $GLOBALS["expected_err"] = $expected; function do_action(string $h,mixed ...$a): void { unset($a); if ("ran_wp_release_updater_runtime_failed_v1"===$h) { throw $GLOBALS["expected_err"]; } } $GLOBALS["ran_wp_release_updater_v1_broker"] = new stdClass(); $same = false; $caught_class = null; try { require $data["bootstrap"]; } catch (Throwable $e) { $same = ($e === $expected); $caught_class = $e::class; } echo json_encode(array("same"=>$same,"caught_class"=>$caught_class));',
			array( 'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php' )
		);
		self::assertTrue( $older_validator_result['same'] );
		self::assertSame( 'RuntimeException', $older_validator_result['caught_class'] );
	}

	public function test_broken_copy_exposes_sanitized_package_slug_and_version_without_path_leakage(): void {
		// 1. Direct slug & version screener invariants (including case-sensitive L1 words and M3/P1 credential versions).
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

		// 2. Build a realistic WordPress root tree with plugins, mu-plugins, themes, custom theme dir, sibling-prefix trap, and outside copy.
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

		$make_bundled = function ( string $base_dir, string $version, string $revision, ?string $broken_runtime = null ): string {
			$root = $base_dir . '/vendor/rocketsarenostalgic/wp-release-updater';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create bundled runtime copy fixture.
			mkdir( $root . '/src/Runtime', 0700, true );
			foreach ( array( 'bootstrap.php', 'json-manifest.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
				copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
			}
			$runtime_code = $broken_runtime ?? ( "<?php\n// " . $revision . "\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$s): array { return array('submission_id'=>\$s['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$d): array { unset(\$d); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write synthetic runtime.php fixture.
			file_put_contents( $root . '/runtime.php', $runtime_code );
			$this->write_manifest( $root, $version );
			return $root;
		};

		$healthy_plugin = $make_bundled( $plugins_dir . '/healthy-plugin', '1.0.0', 'healthy' );
		$parse_broken   = $make_bundled( $plugins_dir . '/my-broken-plugin', '2.0.0-beta.3', 'broken-parse', "<?php\nclass Broken { function ( }\n" );
		$boot_broken    = $make_bundled( $plugins_dir . '/boot-crash-plugin', '2.1.0', 'broken-boot', "<?php\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); throw new RuntimeException('/secret/path/leak'); } public function register_target(array \$s): array { return array(); } public function release_source(array \$d): array { return array(); } };\n" );
		$mu_broken      = $make_bundled( $mu_dir . '/my-mu-plugin', '2.2.0', 'mu-broken', "<?php\nclass Broken { function ( }\n" );
		$theme_broken   = $make_bundled( $themes_dir . '/my-broken-theme', '2.3.0', 'theme-broken', "<?php\nclass Broken { function ( }\n" );
		$custom_theme   = $make_bundled( $custom_themes . '/custom-theme-dir', '2.4.0', 'custom-theme', "<?php\nclass Broken { function ( }\n" );
		$outside_broken = $make_bundled( $this->parent . '/outside-site/hidden-dir', '2.5.0', 'outside', "<?php\nclass Broken { function ( }\n" );
		$sibling_trap   = $make_bundled( $evil_sibling . '/sneaky-plugin', '2.6.0', 'sibling-trap', "<?php\nclass Broken { function ( }\n" );
		$hostile_name   = $make_bundled( $plugins_dir . '/ghp_secretplugin', '2.7.0', 'hostile-name', "<?php\nclass Broken { function ( }\n" );
		$rev_conflict_a = $make_bundled( $plugins_dir . '/conflict-plugin-a', '3.0.0', 'rev-a' );
		$rev_conflict_b = $make_bundled( $plugins_dir . '/conflict-plugin-b', '3.0.0', 'rev-b' );
		$bad_candidate  = $make_bundled( $plugins_dir . '/bad-candidate-plugin', '1.5.0', 'bad-cand' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove runtime.php to force candidate_files_missing.
		unlink( $bad_candidate . '/runtime.php' );

		$run_case = function ( array $copies ) use ( $wp_content, $plugins_dir, $mu_dir, $custom_themes ): array {
			return $this->probe(
				'define("WP_CONTENT_DIR", $data["wp_content"]); define("WP_PLUGIN_DIR", $data["plugins"]); define("WPMU_PLUGIN_DIR", $data["mu"]); $GLOBALS["wp_theme_directories"] = array($data["custom_themes"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } $reg = null; foreach ($data["copies"] as $c) { $reg = require $c . "/bootstrap.php"; } $act = $GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 15, "wordpress_version" => "6.8.0")); echo json_encode(array("act" => $act, "diag" => $reg->diagnostics(), "events" => $GLOBALS["ev"]));',
				array(
					'wp_content'    => $wp_content,
					'plugins'       => $plugins_dir,
					'mu'            => $mu_dir,
					'custom_themes' => $custom_themes,
					'copies'        => $copies,
				)
			);
		};

		// Broken newest plugin copy (ParseError during require) exposes slug + version on hook and diagnostics.
		$cases = array(
			'plugin parse error'  => array( array( $healthy_plugin, $parse_broken ), 'runtime_load_failed', 'my-broken-plugin', '2.0.0-beta.3' ),
			'plugin boot threw'   => array( array( $healthy_plugin, $boot_broken ), 'runtime_handoff_invalid', 'boot-crash-plugin', '2.1.0' ),
			'mu-plugin parse'     => array( array( $healthy_plugin, $mu_broken ), 'runtime_load_failed', 'my-mu-plugin', '2.2.0' ),
			'theme parse error'   => array( array( $healthy_plugin, $theme_broken ), 'runtime_load_failed', 'my-broken-theme', '2.3.0' ),
			'custom theme dir'    => array( array( $healthy_plugin, $custom_theme ), 'runtime_load_failed', 'custom-theme-dir', '2.4.0' ),
			'outside WP roots'    => array( array( $healthy_plugin, $outside_broken ), 'runtime_load_failed', null, '2.5.0' ),
			'sibling prefix trap' => array( array( $healthy_plugin, $sibling_trap ), 'runtime_load_failed', null, '2.6.0' ),
			'hostile folder slug' => array( array( $healthy_plugin, $hostile_name ), 'runtime_load_failed', null, '2.7.0' ),
			'revision conflict'   => array( array( $rev_conflict_a, $rev_conflict_b ), 'runtime_selection_inactive', null, '3.0.0' ),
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

		// Invalid candidate emits its sanitized slug on candidate_registration while healthy sibling still activates cleanly.
		$cand_res = $run_case( array( $healthy_plugin, $bad_candidate ) );
		self::assertTrue( $cand_res['act']['loaded'] );
		self::assertSame( 'active', $cand_res['diag']['state'] );
		self::assertNull( $cand_res['diag']['failing_copy_slug'] );
		self::assertNull( $cand_res['diag']['failing_copy_version'] );
		self::assertCount( 1, $cand_res['events'] );
		self::assertSame( 'candidate_registration', $cand_res['events'][0]['stage'] );
		self::assertSame( 'bad-candidate-plugin', $cand_res['events'][0]['copy_slug'] );
		self::assertNull( $cand_res['events'][0]['copy_version'] );

		// M1: Over-64-byte valid SemVer manifests still activate normally (cap only screens emitted diagnostics/events).
		$long_ver_copy = $make_bundled( $plugins_dir . '/long-ver-plugin', '1.0.0-beta.35+build.' . str_repeat( 'a', 44 ) . '.20261220', 'long-ver' );
		$long_ver_res  = $run_case( array( $long_ver_copy ) );
		self::assertTrue( $long_ver_res['act']['loaded'] );
		self::assertSame( 'active', $long_ver_res['diag']['state'] );

		// M3 / P1: Credential-like build/prerelease metadata in copy_version is screened to null on failure.
		$cred_ver_copy = $make_bundled( $plugins_dir . '/cred-ver-plugin', '3.0.0-glpat-abcdefghijklmnopqrst', 'cred-ver', "<?php\nclass Broken { function ( }\n" );
		$cred_ver_res  = $run_case( array( $healthy_plugin, $cred_ver_copy ) );
		self::assertSame( 'cred-ver-plugin', $cred_ver_res['diag']['failing_copy_slug'] );
		self::assertNull( $cred_ver_res['diag']['failing_copy_version'] );
		self::assertNull( $cred_ver_res['events'][0]['copy_version'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Verify credential version metadata never leaks.
		self::assertStringNotContainsString( 'glpat-', json_encode( array( $cred_ver_res['diag'], $cred_ver_res['events'] ), JSON_THROW_ON_ERROR ) );

		// M2a: External broker_replaced conflict does not blame the healthy active copy.
		$replaced_res = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } $reg = require $data["healthy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker"]; $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 15, "wordpress_version" => "6.8.0")); $GLOBALS["ran_wp_release_updater_v1_broker"] = new stdClass(); $diag = $b->diagnostics(); echo json_encode(array("diag" => $diag, "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'healthy' => $healthy_plugin,
			)
		);
		self::assertSame( 'conflict', $replaced_res['diag']['state'] );
		self::assertNull( $replaced_res['diag']['failing_copy_slug'] );
		self::assertNull( $replaced_res['diag']['failing_copy_version'] );
		self::assertSame( 'broker_replaced', $replaced_res['events'][0]['reason'] );
		self::assertNull( $replaced_res['events'][0]['copy_slug'] );
		self::assertNull( $replaced_res['events'][0]['copy_version'] );

		// M2b: Foreign older-protocol broker loaded first blames the foreign plugin, never the later healthy plugin.
		$old14_copy = $make_bundled( $plugins_dir . '/old14-plugin', '1.0.0-beta.14', 'old14' );
		$this->patch_manifest( $old14_copy . '/runtime-copy.json', array( 'runtime_protocol' => 14 ) );
		$old14_res = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } require_once $data["old14"] . "/src/Runtime/RequestBroker.php"; $reg = require $data["healthy"] . "/bootstrap.php"; echo json_encode(array("diag" => $reg->diagnostics(), "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'old14'   => $old14_copy,
				'healthy' => $healthy_plugin,
			)
		);
		self::assertSame( 'conflict', $old14_res['diag']['state'] );
		self::assertSame( 'old14-plugin', $old14_res['diag']['failing_copy_slug'] );
		self::assertSame( '1.0.0-beta.14', $old14_res['diag']['failing_copy_version'] );
		self::assertSame( 'old14-plugin', $old14_res['events'][0]['copy_slug'] );
		self::assertSame( '1.0.0-beta.14', $old14_res['events'][0]['copy_version'] );

		// M2c: Preloaded symbol_conflict blames the preloaded foreign plugin, never the healthy copy.
		$symbol_res = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } require_once $data["old14"] . "/src/Runtime/RuntimeCopySelector.php"; $reg = require $data["healthy"] . "/bootstrap.php"; echo json_encode(array("diag" => $reg->diagnostics(), "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'old14'   => $old14_copy,
				'healthy' => $healthy_plugin,
			)
		);
		self::assertSame( 'conflict', $symbol_res['diag']['state'] );
		self::assertSame( 'symbol_conflict', $symbol_res['events'][0]['reason'] );
		self::assertSame( 'old14-plugin', $symbol_res['diag']['failing_copy_slug'] );
		self::assertSame( 'old14-plugin', $symbol_res['events'][0]['copy_slug'] );

		// P2: Contained target faults preserve the selected copy's slug and version on runtime_failed_v1 while diagnostics stays active/null.
		$contained_copy = $make_bundled( $plugins_dir . '/contained-fault-plugin', '1.9.0', 'contained', $this->dual_target_runtime() );
		$contained_res  = $this->probe(
			'define("WP_PLUGIN_DIR", $data["plugins"]); $GLOBALS["ev"] = array(); $GLOBALS["fault_mode"] = "status_throws"; $GLOBALS["trigger_fault"] = false; function do_action(string $h, mixed ...$a): void { if ("ran_wp_release_updater_runtime_failed_v1" === $h) { $GLOBALS["ev"][] = $a[0]; } } $reg = require $data["copy"] . "/bootstrap.php"; $b = $GLOBALS["ran_wp_release_updater_v1_broker"]; $h = $reg->plugin("/broken.php", "acme/broken", "200", "github"); $h->register(); $b->activate(array("php_version" => PHP_VERSION, "runtime_protocol" => 15, "wordpress_version" => "6.8.0")); $GLOBALS["trigger_fault"] = true; $h->status(); echo json_encode(array("diag" => $b->diagnostics(), "events" => $GLOBALS["ev"]));',
			array(
				'plugins' => $plugins_dir,
				'copy'    => $contained_copy,
			)
		);
		self::assertSame( 'active', $contained_res['diag']['state'] );
		self::assertNull( $contained_res['diag']['failing_copy_slug'] );
		self::assertNull( $contained_res['diag']['failing_copy_version'] );
		self::assertSame( 'target_status', $contained_res['events'][0]['stage'] );
		self::assertSame( 'contained-fault-plugin', $contained_res['events'][0]['copy_slug'] );
		self::assertSame( '1.9.0', $contained_res['events'][0]['copy_version'] );

		// L3: Filesystem root '/' as WP_PLUGIN_DIR never leaks a top-level OS directory segment.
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
		} elseif ( 'symlink_src' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move src outside root to replace with symlink.
			rename( $target . '/src', $outside . '/src' );
			return symlink( $outside . '/src', $target . '/src' ) ? $path : null;
		} elseif ( 'bad_json' === $scenario || 'bad_keys' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed manifest fixture.
			file_put_contents( $path, 'bad_json' === $scenario ? '{' : '{"package_version":"1.0.0"}' );
		} else {
			$patches = array(
				'bad_revision'     => array( 'package_revision' => 'not-a-sha256' ),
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
	private function declaration( string $file, string $repo, string $id ): array {
		return array(
			'target_type'              => 'plugin',
			'installed_file'           => $file,
			'provider_code'            => 'github',
			'repository_locator'       => $repo,
			'repository_identity'      => $id,
			'channel'                  => 'stable',
			'update_policy'            => 'manual',
			'credential_resolver'      => null,
			'maximum_artifact_bytes'   => 52428800,
			'operation_guard'          => null,
			'native_mutation_begin'    => null,
			'native_mutation_complete' => null,
			'descriptor_admission'     => null,
		);
	}

	/** @return array<string,mixed> */
	private function env( string $php = '8.2.0', string $wp = '6.8.0', int $protocol = 15 ): array {
		return array(
			'php_version'       => $php,
			'runtime_protocol'  => $protocol,
			'wordpress_version' => $wp,
		);
	}

	private function dual_target_runtime(): string {
		return <<<'PHP'
<?php
return new class( $ran_wp_release_updater_selected_state ?? null ) {
	private array $handles = array();
	public function __construct( private mixed $state ) {}
	private function compose( array $s ): array {
		$file = (string) ( $s['declaration']['installed_file'] ?? '' ); $broken = '/broken.php' === $file; $mode = $GLOBALS['fault_mode'] ?? '';
		if ( 'inactive_handoff_throw' === $mode ) { throw new RuntimeException( 'Inactive runtime handoff.', 201 ); }
		if ( $broken && 'register_throws' === $mode ) { throw new RuntimeException( 'ghp_secret /var/www/secret <script>' ); }
		$key = hash( 'sha256', $file );
		if ( isset( $this->handles[ $key ] ) ) { return array( 'submission_id' => $s['submission_id'], 'accepted' => true, 'code' => 'target_duplicate', 'target_key' => $key, 'target_handle' => $this->handles[ $key ] ); }
		if ( true !== ( $GLOBALS['skip_for_target'] ?? false ) && is_object( $this->state ) && is_callable( array( $this->state, 'for_target' ) ) ) { $this->state->for_target( $key ); }
		$handle = new class( $broken ) {
			public function __construct( private bool $broken ) {}
			public function status(): array {
				$m = $GLOBALS['fault_mode'] ?? '';
				if ( 'replace_broker_and_throw' === $m ) { $GLOBALS['ran_wp_release_updater_v1_broker'] = new stdClass(); throw new RuntimeException( 'replaced' ); }
				if ( $this->broken && ( true === ( $GLOBALS['trigger_fault'] ?? false ) || 'boot_status_throws' === $m ) ) {
					if ( 'status_throws' === $m || 'boot_status_throws' === $m ) { throw new RuntimeException( 'ghp_1234567890abcdef /var/www/secret <script>' ); }
					if ( 'status_throws_anonymous' === $m ) { throw new class( 'ghp_secret' ) extends RuntimeException {}; }
					if ( 'status_invalid' === $m ) { return array( 'state' => 'broken' ); }
				}
				return array( 'state' => 'active', 'declaration_accepted' => true, 'hooks_registered' => true, 'code' => 'target_active', 'native' => array( 'candidate_header_version' => null, 'candidate_tag' => null, 'candidate_validation_code' => null, 'candidate_version' => null, 'failure_code' => null, 'installed_version' => '1.0.0', 'last_check' => null, 'offered_release_identity' => null, 'offered_version' => null, 'relationship' => null, 'last_native_outcome' => null ) );
			}
			public function diagnostics(): array {
				$m = $GLOBALS['fault_mode'] ?? '';
				if ( $this->broken && ( true === ( $GLOBALS['trigger_fault'] ?? false ) || 'boot_diagnostics_throws' === $m ) ) {
					if ( 'diagnostics_throws' === $m ) { throw new LogicException( 'ghp_secret' ); }
					if ( 'boot_diagnostics_throws' === $m ) { throw new TypeError( 'ghp_secret' ); }
					if ( 'diagnostics_invalid' === $m ) { return array( 'state' => 'active', 'diagnostics' => array( array( 'code' => 'unknown_code', 'extra' => true ) ) ); }
				}
				return array( 'state' => 'active', 'diagnostics' => array() );
			}
			public function refresh(): mixed {
				$m = $GLOBALS['fault_mode'] ?? '';
				return $this->broken && true === ( $GLOBALS['trigger_fault'] ?? false ) && ( 'refresh_throws' === $m || 'refresh_invalid' === $m ) ? ( 'refresh_throws' === $m ? throw new DomainException( 'ghp_secret' ) : 'not-a-bool' ) : true;
			}
		};
		$this->handles[ $key ] = $handle;
		return array( 'submission_id' => $s['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => $key, 'target_handle' => $handle );
	}
	public function boot( array $e, array $s ): array { unset( $e ); return array( 'accepted' => true, 'code' => 'runtime_active', 'results' => array_map( fn( array $v ): array => $this->compose( $v ), $s ) ); }
	public function register_target( array $s ): array { return $this->compose( $s ); }
	public function release_source( array $d ): array { unset( $d ); return array( 'accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null ); }
};
PHP;
	}

	/** @param array<string,mixed> $updates */
	private function patch_manifest( string $path, array $updates ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Mutate isolated fixture manifest bytes.
		file_put_contents( $path, json_encode( array_replace( json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ), $updates ), JSON_THROW_ON_ERROR ) );
	}

	private function copy( string $name, string $version = '0.1.0-beta.2', string $revision = 'a' ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated minimal runtime copy directory.
		mkdir( $root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write minimal runtime stub for selection tests.
		file_put_contents( $root . '/runtime.php', "<?php\n// " . $revision . "\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$s): array { return array('submission_id'=>\$s['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$d): array { unset(\$d); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n" );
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
			'package_revision' => $this->identity( $root ),
			'package_version'  => $version,
			'php_floor'        => '8.2.0',
			'runtime_file'     => 'runtime.php',
			'runtime_protocol' => 15,
			'wordpress_floor'  => '6.5.0',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write manifest bound to fixture content identity.
		file_put_contents( $root . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
	}

	private function replace_runtime( string $root, string $source ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Replace runtime.php in isolated fixture copy.
		file_put_contents( $root . '/runtime.php', $source );
		$this->patch_manifest( $root . '/runtime-copy.json', array( 'package_revision' => $this->identity( $root ) ) );
	}

	private function identity( string $root ): string {
		$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		return hash( 'sha256', implode( '', array_map( static fn ( string $f ): string => $f . "\0" . hash_file( 'sha256', $root . '/' . $f ) . "\n", $files ) ) );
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
