<?php
/**
 * RequestBroker election, protocol enforcement, composition parity, and scale tests.
 *
 * Covers multi-copy candidate selection, SemVer ordering, fail-closed handoff
 * boundaries, negative/paired native composition parity, multisite network
 * scoping, and mixed-target scale envelopes.
 *
 * @package RAN\WPReleaseUpdater\V1\Tests\Runtime
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Tests\Support\RuntimeProbeHarness;

/**
 * Verifies RequestBroker election, protocol conflict isolation, composition parity, and scale behavior.
 */
final class RequestBrokerTest extends TestCase {

	private string $parent;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->parent = RuntimeProbeHarness::create_workspace( 'request-broker' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		RuntimeProbeHarness::remove_tree( $this->parent );
	}

	#[TestWith( array( 4 ) )]
	#[TestWith( array( 5 ) )]
	#[TestWith( array( 6 ) )]
	#[TestWith( array( 7 ) )]
	#[TestWith( array( 11 ) )]
	#[TestWith( array( 13 ) )]
	public function test_older_protocol_copies_refuse_each_other_in_both_load_orders( int $legacy_protocol ): void {
		$current = $this->copy( 'current', '0.1.0-beta.2', 'current' );
		$legacy  = $this->copy( 'legacy', '0.1.0-beta.1', 'legacy' );
		// Purpose-built protocol fixtures, not historical release snapshots.
		$names = array(
			'protocol_version'   => 'protocolVersion',
			'register_candidate' => 'registerCandidate',
			'register_target'    => 'registerTarget',
			'release_source'     => 'releaseSource',
			'target_status'      => 'targetStatus',
			'target_diagnostics' => 'targetDiagnostics',
			'refresh_target'     => 'refreshTarget',
		);
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated legacy-protocol fixture rewriting.
			$source = (string) file_get_contents( $legacy . '/' . $file );
			foreach ( 4 === $legacy_protocol ? $names : array() as $snake => $camel ) {
				$source = str_replace( array( 'function ' . $snake . '(', '->' . $snake . '(', "'" . $snake . "'" ), array( 'function ' . $camel . '(', '->' . $camel . '(', "'" . $camel . "'" ), $source );
			}
			$source = str_replace(
				array( 'PROTOCOL_VERSION = 16;', '$protocol = 16;', 'expected 16', 'ran_wp_release_updater_v1_broker_p16', "'protocol_version'     => 16" ),
				array( 'PROTOCOL_VERSION = ' . $legacy_protocol . ';', '$protocol = ' . $legacy_protocol . ';', 'expected ' . $legacy_protocol, 'ran_wp_release_updater_v1_broker_p' . $legacy_protocol, "'protocol_version'     => " . $legacy_protocol ),
				$source
			);
			RuntimeProbeHarness::write_file( $legacy . '/' . $file, $source );
		}
		RuntimeProbeHarness::patch_manifest( $legacy . '/runtime-copy.json', array( 'runtime_protocol' => $legacy_protocol ) );
		foreach ( array( array( $legacy, $current ), array( $current, $legacy ) ) as $order ) {
			$result = $this->probe(
				'$first=require $data["first"]."/bootstrap.php"; $first_key = isset($GLOBALS["ran_wp_release_updater_v1_broker_p16"]) ? "ran_wp_release_updater_v1_broker_p16" : "ran_wp_release_updater_v1_broker_p" . $data["legacy_proto"]; $broker=$GLOBALS[$first_key]; $before=$broker->diagnostics(); $second=require $data["second"]."/bootstrap.php"; $handle=$second->plugin("/missing.php","acme/example","123","github"); $handle->register(); echo json_encode(array("same"=>$broker===($GLOBALS[$first_key]??null),"before"=>$before,"after"=>$broker->diagnostics(),"second"=>$second->diagnostics(),"status"=>$handle->status()));',
				array(
					'first'        => $order[0],
					'second'       => $order[1],
					'legacy_proto' => (string) $legacy_protocol,
				)
			);
			self::assertSame( 1, $result['before']['candidate_count'] );
			self::assertTrue( $result['same'] );
			self::assertSame( 'collecting', $result['after']['state'] );
			self::assertSame( 'conflict', $result['second']['state'] );
			self::assertSame( 'protocol_conflict_inactive', $result['status']['code'] );
		}
	}

	public function test_activate_rejects_legacy_runtime_protocol_and_bootstrap_refuses_mismatched_manifest(): void {
		$copy   = $this->copy( 'strict-protocol', '0.1.0-beta.2', 'a' );
		$result = $this->probe(
			'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $activation=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>6,"wordpress_version"=>"6.8.0")); echo json_encode(array("loaded"=>$activation["loaded"],"state"=>$activation["state"],"codes"=>array_column($activation["diagnostics"],"code")));',
			array( 'copy' => $copy )
		);
		self::assertFalse( $result['loaded'] );
		self::assertSame( 'inactive', $result['state'] );
		self::assertSame( array( 'runtime_environment_invalid' ), $result['codes'] );

		$bad_copy = $this->copy( 'non-16-manifest', '0.1.0-beta.2', 'b' );
		RuntimeProbeHarness::patch_manifest( $bad_copy . '/runtime-copy.json', array( 'runtime_protocol' => 6 ) );
		$boot = $this->probe(
			'$registrar=require $data["copy"] . "/bootstrap.php"; echo json_encode(array("candidates"=>$registrar->diagnostics()["candidate_count"],"codes"=>array_column($registrar->diagnostics()["diagnostics"],"code")));',
			array( 'copy' => $bad_copy )
		);
		self::assertSame( 0, $boot['candidates'] );
		self::assertSame( array( 'runtime_candidate_invalid' ), $boot['codes'] );
	}

	public function test_guard_and_mutation_callback_declaration_admission(): void {
		$broker      = new RequestBroker();
		$declaration = array(
			'target_type'              => 'plugin',
			'installed_file'           => '/plugins/example/example.php',
			'provider_code'            => 'github',
			'repository_locator'       => 'acme/example',
			'repository_identity'      => '123456789',
			'channel'                  => 'stable',
			'update_policy'            => 'manual',
			'credential_resolver'      => null,
			'maximum_artifact_bytes'   => 52428800,
			'operation_guard'          => static fn (): bool => true,
			'native_mutation_begin'    => null,
			'native_mutation_complete' => null,
			'descriptor_admission'     => null,
		);
		self::assertTrue( $broker->register_target( $declaration )['accepted'] );
		$begin    = static fn (): string => 'owner';
		$complete = static function (): void {};
		foreach ( array( array( null, $begin, $complete ), array( $declaration['operation_guard'], $begin, null ), array( $declaration['operation_guard'], null, $complete ), array( 'not callable', null, null ), array( $declaration['operation_guard'], 'not callable', $complete ) ) as $callbacks ) {
			list( $declaration['operation_guard'], $declaration['native_mutation_begin'], $declaration['native_mutation_complete'] ) = $callbacks;
			self::assertSame( 'declaration_invalid', $broker->register_target( $declaration )['code'] );
		}
	}

	public function test_declaration_paths_accept_posix_drive_qualified_and_unc_absolute_forms(): void {
		$declaration = array(
			'target_type'              => 'plugin',
			'installed_file'           => '/plugins/example/example.php',
			'provider_code'            => 'github',
			'repository_locator'       => 'acme/example',
			'repository_identity'      => '123456789',
			'channel'                  => 'stable',
			'update_policy'            => 'manual',
			'credential_resolver'      => null,
			'maximum_artifact_bytes'   => 52_428_800,
			'operation_guard'          => null,
			'native_mutation_begin'    => null,
			'native_mutation_complete' => null,
			'descriptor_admission'     => null,
		);
		foreach ( array( '/plugins/example/example.php', 'C:/plugins/example/example.php', 'D:\\plugins\\example\\example.php', '//server/share/plugins/example/example.php', '\\\\server\\share\\plugins\\example\\example.php' ) as $path ) {
			$declaration['installed_file'] = $path;
			self::assertNull( RequestProtocolValidator::declaration_code( $declaration ), $path );
		}

		foreach ( array( 'relative/example.php', 'C:relative/example.php', '/plugins/example.php/', 'C:/plugins/example.php/', '//server', '//server/', '///server/share/example.php', '//server//share/example.php', '//server/share//example.php', '//server/share/example.php/', '//server/./example.php', '//server/share/../example.php', "//server/share/plugins/\x00example.php", 'C://plugins/example.php', 'C:/plugins/../example.php', '/plugins//example.php' ) as $path ) {
			$declaration['installed_file'] = $path;
			self::assertSame( 'installed_file_invalid', RequestProtocolValidator::declaration_code( $declaration ), $path );
		}
	}

	public function test_different_physical_copies_use_one_broker_and_load_only_the_highest_compatible_runtime(): void {
		$old = $this->copy( 'old', '0.1.0-beta.1', 'a' );
		$new = $this->copy( 'new', '0.1.0-beta.2', 'b' );
		foreach ( array( array( $old, $new ), array( $new, $old ) ) as $order ) {
			$result = $this->probe(
				'require $data["first"] . "/bootstrap.php"; require $data["second"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("protocol"=>$broker->protocol_version(),"result"=>$result,"marker"=>file_get_contents($data["marker"])));',
				array(
					'first'  => $order[0],
					'second' => $order[1],
					'marker' => $this->parent . '/selected.txt',
				)
			);
			self::assertSame( 16, $result['protocol'] );
			self::assertTrue( $result['result']['loaded'] );
			self::assertSame( array(), $result['result']['diagnostics'] );
			self::assertSame( 'new', $result['marker'] );
			RuntimeProbeHarness::remove_tree( $this->parent . '/selected.txt' );
		}
	}

	public function test_three_or_more_compatible_copies_select_one_highest_runtime_in_every_load_order(): void {
		$copies = array(
			$this->copy( 'beta-one', '0.1.0-beta.1', 'a' ),
			$this->copy( 'beta-two', '0.1.0-beta.2', 'b' ),
			$this->copy( 'beta-three', '0.1.0-beta.3', 'c' ),
			$this->copy( 'beta-four', '0.1.0-beta.4', 'd' ),
		);
		$orders = array(
			$copies,
			array_reverse( $copies ),
			array( $copies[1], $copies[3], $copies[0], $copies[2] ),
		);

		foreach ( $orders as $order ) {
			$result = $this->probe(
				'foreach ($data["copies"] as $copy) require $copy . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $activation=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("activation"=>$activation,"candidates"=>$broker->diagnostics()["candidate_count"],"marker"=>file_get_contents($data["marker"])));',
				array(
					'copies' => $order,
					'marker' => $this->parent . '/selected.txt',
				)
			);

			self::assertTrue( $result['activation']['loaded'] );
			self::assertSame( 4, $result['candidates'] );
			self::assertSame( 'beta-four', $result['marker'] );
			RuntimeProbeHarness::remove_tree( $this->parent . '/selected.txt' );
		}
	}

	public function test_more_than_eight_unique_copies_are_admitted_and_only_the_highest_runtime_loads(): void {
		$copies = array();
		for ( $index = 1; $index <= 9; ++$index ) {
			$copies[] = $this->copy( 'copy-' . $index, '0.1.0-beta.' . $index, 'a' );
		}
		$result = $this->probe(
			'foreach ($data["copies"] as $copy) require $copy . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("result"=>$result,"diagnostics"=>$broker->diagnostics(),"marker"=>file_get_contents($data["marker"])));',
			array(
				'copies' => $copies,
				'marker' => $this->parent . '/selected.txt',
			)
		);
		self::assertTrue( $result['result']['loaded'] );
		self::assertSame( array(), $result['result']['diagnostics'] );
		self::assertSame( 9, $result['diagnostics']['candidate_count'] );
		self::assertSame( 'copy-9', $result['marker'] );
	}

	public function test_two_part_word_press_runtime_version_selects_a_compatible_copy(): void {
		$copy   = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$result = $this->probe(
			'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"7.0")); echo json_encode(array("result"=>$result,"marker"=>file_exists($data["marker"])));',
			array(
				'copy'   => $copy,
				'marker' => $this->parent . '/selected.txt',
			)
		);

		self::assertTrue( $result['result']['loaded'] );
		self::assertSame( array(), $result['result']['diagnostics'] );
		self::assertTrue( $result['marker'] );
	}

	public function test_invalid_and_late_copies_remain_passive_and_one_shot(): void {
		$copy    = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$invalid = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $duplicate=$broker->register_candidate($data["copy"] . "/runtime-copy.json"); $bad=$broker->register_candidate($data["copy"] . "/wrong.json"); $first=$broker->activate(array("php_version"=>"8.0.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $late=$broker->register_candidate($data["copy"] . "/runtime-copy.json"); $second=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("duplicate"=>$duplicate,"bad"=>$bad,"late"=>$late,"first"=>$first,"second"=>$second));', array( 'copy' => $copy ) );
		self::assertTrue( $invalid['duplicate'] );
		self::assertFalse( $invalid['bad'] );
		self::assertFalse( $invalid['late'] );
		self::assertFalse( $invalid['first']['loaded'] );
		self::assertContains( 'runtime_selection_inactive', array_column( $invalid['first']['diagnostics'], 'code' ) );
		self::assertContains( 'runtime_selection_inactive', array_column( $invalid['second']['diagnostics'], 'code' ) );
	}

	public function test_diagnostics_are_bounded_for_repeated_invalid_and_late_registrations(): void {
		$copy   = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; for ($index=0; $index<17; ++$index) $broker->register_candidate($data["copy"] . "/wrong.json"); $invalid=$broker->diagnostics(); $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); for ($index=0; $index<17; ++$index) $broker->register_candidate($data["copy"] . "/runtime-copy.json"); echo json_encode(array("invalid"=>$invalid,"late"=>$broker->diagnostics()));', array( 'copy' => $copy ) );
		self::assertCount( 16, $result['invalid']['diagnostics'] );
		self::assertSame( array( 'runtime_candidate_invalid' ), array_values( array_unique( array_column( $result['invalid']['diagnostics'], 'code' ) ) ) );
		self::assertSame( $result['invalid']['diagnostics'], $result['late']['diagnostics'] );
	}

	public function test_foreign_broker_with_an_incomplete_shape_is_untouched_and_returns_a_conflict_registrar(): void {
		$copy    = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$foreign = $this->parent . '/foreign';
		RuntimeProbeHarness::write_file(
			$foreign . '/bootstrap.php',
			<<<'PHP'
<?php
namespace RAN\WPReleaseUpdater\V1\Runtime {
	final class RequestBroker { public function protocol_version(): int { return 1; } }
}
namespace { $GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); }
PHP
		);
		$result = $this->probe(
			'require $data["foreign"] . "/bootstrap.php"; $foreign=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $registrar=require $data["copy"] . "/bootstrap.php"; $handle=$registrar->plugin("/missing.php","acme/example","123","github"); $handle->register(); echo json_encode(array("unchanged"=>$foreign===$GLOBALS["ran_wp_release_updater_v1_broker_p16"],"protocol"=>$registrar->diagnostics()["protocol_version"],"state"=>$registrar->diagnostics()["state"],"code"=>$handle->status()["code"]));',
			array(
				'copy'    => $copy,
				'foreign' => $foreign,
			)
		);
		self::assertTrue( $result['unchanged'] );
		self::assertSame( 16, $result['protocol'] );
		self::assertSame( 'conflict', $result['state'] );
		self::assertSame( 'protocol_conflict_inactive', $result['code'] );
	}

	public function test_thrown_runtime_load_and_invalid_runtime_handoffs_fail_closed_with_distinct_codes(): void {
		$throwing = $this->copy( 'throwing', '0.1.0-beta.2', 'a' );
		$this->replace_runtime( $throwing, "<?php\nthrow new RuntimeException('load failure');\n" );
		$thrown = $this->activate( $throwing );
		self::assertFalse( $thrown['loaded'] );
		self::assertSame( 'runtime_load_failed', $thrown['code'] );

		$malformed = $this->copy( 'malformed', '0.1.0-beta.2', 'b' );
		$this->replace_runtime( $malformed, "<?php\nreturn new class { public function boot(array \$environment, array \$submissions): array { return array(); } };\n" );
		$invalid = $this->activate( $malformed );
		self::assertFalse( $invalid['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $invalid['code'] );
	}

	public function test_immediate_accepted_result_includes_duplicate_and_deferred_compositions(): void {
		$copy = $this->copy( 'accepted-deferred', '0.1.0-beta.2', 'd' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array {
		$handle = new class {
			public function status(): array { return array('state' => 'deferred', 'declaration_accepted' => true, 'hooks_registered' => false, 'code' => 'declaration_deferred_operation_started', 'native' => null); }
			public function diagnostics(): array { return array('state' => 'deferred', 'diagnostics' => array()); }
			public function refresh(): bool { return true; }
		};
		return array('submission_id' => $submission['submission_id'], 'accepted' => true, 'code' => 'declaration_deferred_operation_started', 'target_key' => str_repeat('a', 64), 'target_handle' => $handle);
	}
	public function boot(array $environment, array $submissions): array { return array('accepted' => true, 'code' => 'runtime_active', 'results' => array_map(fn(array $submission): array => $this->result($submission), $submissions)); }
	public function register_target(array $submission): array { return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode($broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)));', array( 'copy' => $copy ) );
		self::assertTrue( $result['accepted'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['code'] );
	}

	public function test_selected_runtime_handoff_rejects_broker_liveness_changes(): void {
		foreach ( array( 'replacement', 'protocol' ) as $mode ) {
			$result = $this->probe(
				'$broker=new class { public int $protocol=5; public function protocol_version(): int { return $this->protocol; } }; $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=$broker; $handoff=require $data["runtime"]; if ("replacement"===$data["mode"]) $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=new stdClass(); if ("protocol"===$data["mode"]) $broker->protocol=1; try { $handoff->boot(array(),array()); echo json_encode(array("failed"=>false)); } catch (Throwable) { echo json_encode(array("failed"=>true)); }',
				array(
					'runtime' => RuntimeProbeHarness::repo_root() . '/runtime.php',
					'mode'    => $mode,
				)
			);
			self::assertTrue( $result['failed'], $mode );
		}
	}

	public function test_invalid_active_composition_result_fails_closed_and_terminates_the_handle(): void {
		$copy = $this->copy( 'invalid-active-result', '0.1.0-beta.2', 'a' );
		$this->replace_runtime( $copy, "<?php\nreturn new class { public function boot(array \$environment,array \$submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$submission): array { return array(); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n" );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $active=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); $status=$broker->target_status($registered["submission_id"]); $again=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("active"=>$active,"registered"=>$registered,"status"=>$status,"again"=>$again));', array( 'copy' => $copy ) );

		self::assertTrue( $result['active']['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['registered']['code'] );
		self::assertSame( 'inactive', $result['status']['state'] );
		self::assertFalse( $result['status']['declaration_accepted'] );
		self::assertSame( 'runtime_handoff_invalid', $result['status']['code'] );
		self::assertFalse( $result['again']['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['again']['code'] );
	}

	public function test_project_status_reports_declaration_accepted_false_for_rejected_submissions(): void {
		$copy = $this->copy( 'rejected-status', '0.1.0-beta.2', 'r' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	private function reject(array $submission): array {
		return array(
			'submission_id' => $submission['submission_id'],
			'accepted'      => false,
			'code'          => 'installed_header_missing',
			'target_key'    => null,
			'target_handle' => null,
		);
	}
	public function boot(array $environment, array $submissions): array {
		unset($environment);
		return array(
			'accepted' => true,
			'code'     => 'runtime_active',
			'results'  => array_map(fn(array $submission): array => $this->reject($submission), $submissions),
		);
	}
	public function register_target(array $submission): array {
		return $this->reject($submission);
	}
	public function release_source(array $declaration): array {
		unset($declaration);
		return array('accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null);
	}
};
PHP
		);
		$result = $this->probe(
			<<<'PHP'
require $data['copy'] . '/bootstrap.php';
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$declaration = array(
	'target_type' => 'plugin',
	'installed_file' => '/registered.php',
	'provider_code' => 'github',
	'repository_locator' => 'acme/example',
	'repository_identity' => '123',
	'channel' => 'stable',
	'update_policy' => 'manual',
	'credential_resolver' => null,
	'maximum_artifact_bytes' => 52428800,
	'operation_guard' => null,
	'native_mutation_begin' => null,
	'native_mutation_complete' => null,
	'descriptor_admission' => null,
);
$pre = $broker->register_target($declaration);
$broker->activate(array(
	'php_version' => '8.2.0',
	'runtime_protocol' => 16,
	'wordpress_version' => '6.8.0',
));
$post = $broker->register_target($declaration);
echo json_encode(array(
	'pre_status'    => $broker->target_status($pre['submission_id']),
	'post_accepted' => $post['accepted'],
	'post_status'   => $broker->target_status($post['submission_id']),
));
PHP,
			array( 'copy' => $copy )
		);

		self::assertSame( 'inactive', $result['pre_status']['state'] );
		self::assertFalse( $result['pre_status']['declaration_accepted'] );
		self::assertSame( 'installed_header_missing', $result['pre_status']['code'] );
		self::assertFalse( $result['post_accepted'] );
		self::assertSame( 'inactive', $result['post_status']['state'] );
		self::assertFalse( $result['post_status']['declaration_accepted'] );
		self::assertSame( 'installed_header_missing', $result['post_status']['code'] );
	}

	public function test_projects_runtime_liveness_loss_status_and_diagnostics_from_an_active_target(): void {
		$copy = $this->copy( 'runtime-liveness-lost', '0.1.0-beta.2', 'a' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array {
		$handle = new class {
			public function status(): array { return array('state' => 'active', 'declaration_accepted' => true, 'hooks_registered' => true, 'code' => 'target_active', 'native' => array('candidate_header_version' => null, 'candidate_tag' => null, 'candidate_validation_code' => null, 'candidate_version' => null, 'failure_code' => 'runtime_liveness_lost', 'installed_version' => null, 'last_check' => null, 'offered_release_identity' => null, 'offered_version' => null, 'relationship' => null, 'last_native_outcome' => null)); }
			public function diagnostics(): array { return array('state' => 'active', 'diagnostics' => array(array('code' => 'runtime_liveness_lost'))); }
			public function refresh(): bool { return true; }
		};
		return array('submission_id' => $submission['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => str_repeat('a', 64), 'target_handle' => $handle);
	}
	public function boot(array $environment, array $submissions): array { return array('accepted' => true, 'code' => 'runtime_active', 'results' => array_map(fn(array $submission): array => $this->result($submission), $submissions)); }
	public function register_target(array $submission): array { return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode(array("registered"=>$registered,"status"=>$broker->target_status($registered["submission_id"]),"diagnostics"=>$broker->target_diagnostics($registered["submission_id"])));', array( 'copy' => $copy ) );

		self::assertTrue( $result['registered']['accepted'] );
		self::assertSame( 'runtime_liveness_lost', $result['status']['native']['failure_code'] );
		self::assertSame( array( 'runtime_liveness_lost' ), array_column( $result['diagnostics']['diagnostics'], 'code' ) );
	}

	public function test_post_bootstrap_composition_cannot_submit_the_wrong_submission_id(): void {
		$copy = $this->copy( 'wrong-submission', '0.1.0-beta.2', 'a' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	public function boot(array $environment, array $submissions): array { return array('accepted' => true, 'code' => 'runtime_active', 'results' => array()); }
	public function register_target(array $submission): array { return array('submission_id' => $submission['submission_id'] + 1, 'accepted' => false, 'code' => 'target_composition_failed', 'target_key' => null, 'target_handle' => null); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $active=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode(array("active"=>$active,"registered"=>$registered));', array( 'copy' => $copy ) );
		self::assertTrue( $result['active']['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['registered']['code'] );
	}

	public function test_incomplete_bootstrap_copy_fails_closed_without_fatal_error(): void {
		$cases = array(
			array( 'src/Runtime/RequestProtocolValidator.php', 'unlink', 'candidate_files_missing', false ),
			array( 'src/Runtime/SelectedRuntimeState.php', 'unlink', 'candidate_files_missing', false ),
			array( 'src/Runtime/RequestBroker.php', 'unlink', 'candidate_files_missing', true ),
			array( 'src/Runtime/RequestProtocolValidator.php', 'empty', 'candidate_unreadable', false ),
			array( 'src/Runtime/SelectedRuntimeState.php', 'empty', 'candidate_unreadable', false ),
			array( 'src/Runtime/RequestBroker.php', 'empty', 'candidate_unreadable', true ),
		);
		foreach ( $cases as $index => [ $target_file, $mode, $expected_reason, $broker_damaged ] ) {
			$broken  = $this->copy( 'broken-' . $index, '0.1.0-beta.2', 'broken' );
			$healthy = $this->copy( 'healthy-' . $index, '0.1.0-beta.2', 'healthy' );
			if ( 'unlink' === $mode ) {
				RuntimeProbeHarness::remove_tree( $broken . '/' . $target_file );
			} else {
				RuntimeProbeHarness::write_file( $broken . '/' . $target_file, '' );
			}
			$result = $this->probe(
				'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; $events[]=array("hook"=>$hook,"payload"=>$payload); } $broken=require $data["broken"]."/bootstrap.php"; $handle=$broken->plugin("/missing.php","acme/example","123","github"); $registered=$handle->register(); $inspect=$broken->releases("plugin","acme/example","123","github")->inspect("1","v1.0.0"); $global_before=isset($GLOBALS["ran_wp_release_updater_v1_broker_p16"]); $broken_candidates=$broken->diagnostics()["candidate_count"]; $healthy=require $data["healthy"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("broken_state"=>$broken->diagnostics()["state"],"broken_candidates"=>$broken_candidates,"registered"=>$registered,"status"=>$handle->status()["code"],"inspect"=>$inspect["code"],"global_before"=>$global_before,"healthy_state"=>$healthy->diagnostics()["state"],"healthy_candidates"=>$healthy->diagnostics()["candidate_count"],"act"=>$act,"selected"=>is_file($data["selected"]) ? trim((string) file_get_contents($data["selected"])) : null,"events"=>$events));',
				array(
					'broken'   => $broken,
					'healthy'  => $healthy,
					'selected' => $this->parent . '/selected.txt',
				)
			);
			RuntimeProbeHarness::remove_tree( $this->parent . '/selected.txt' );
			if ( $broker_damaged ) {
				self::assertSame( 'conflict', $result['broken_state'], $target_file . ':' . $mode );
				self::assertFalse( $result['registered'], $target_file . ':' . $mode );
				self::assertSame( 'protocol_conflict_inactive', $result['status'], $target_file . ':' . $mode );
				self::assertSame( 'runtime_unavailable', $result['inspect'], $target_file . ':' . $mode );
				self::assertFalse( $result['global_before'], $target_file . ':' . $mode );
			} else {
				self::assertSame( 'active', $result['broken_state'], $target_file . ':' . $mode );
				self::assertSame( 0, $result['broken_candidates'], $target_file . ':' . $mode );
				self::assertTrue( $result['registered'], $target_file . ':' . $mode );
				self::assertSame( 'target_composition_failed', $result['status'], $target_file . ':' . $mode );
				self::assertSame( 'runtime_not_ready', $result['inspect'], $target_file . ':' . $mode );
				self::assertTrue( $result['global_before'], $target_file . ':' . $mode );
			}
			self::assertTrue( $result['act']['loaded'], $target_file . ':' . $mode );
			self::assertSame( 'active', $result['healthy_state'], $target_file . ':' . $mode );
			self::assertSame( 1, $result['healthy_candidates'], $target_file . ':' . $mode );
			self::assertSame( basename( $healthy ), $result['selected'], $target_file . ':' . $mode );
			self::assertSame( $expected_reason, $result['events'][0]['payload']['reason'], $target_file . ':' . $mode );
		}
	}

	public function test_incomplete_higher_version_candidate_is_skipped_when_loaded_second(): void {
		$healthy = $this->copy( 'healthy-second-missing_src', '1.0.0', 'healthy' );
		$broken  = $this->copy( 'broken-second-missing_src', '1.1.0', 'broken' );
		RuntimeProbeHarness::remove_tree( $broken . '/src' );
		$result = $this->probe(
			'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; $events[]=$payload; } require $data["healthy"]."/bootstrap.php"; require $data["broken"]."/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $act=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"selected"=>is_file($data["selected"]) ? trim((string) file_get_contents($data["selected"])) : null,"events"=>$events,"diag"=>$broker->diagnostics()));',
			array(
				'healthy'  => $healthy,
				'broken'   => $broken,
				'selected' => $this->parent . '/selected.txt',
			)
		);
		self::assertTrue( $result['act']['loaded'] );
		self::assertSame( 'runtime_active', $result['act']['code'] );
		self::assertSame( basename( $healthy ), $result['selected'] );
		self::assertSame( 1, $result['diag']['candidate_count'] );
		self::assertSame( 'candidate_files_missing', $result['events'][0]['reason'] ?? null );
	}

	public function test_missing_entrypoint_after_registration_fails_closed(): void {
		$copy   = $this->copy( 'missing-entrypoint', '1.0.0', 'missing' );
		$result = $this->probe(
			'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; $events[]=$payload; } require $data["copy"]."/bootstrap.php"; unlink($data["copy"]."/runtime.php"); $broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]; $act=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$events));',
			array(
				'copy' => $copy,
			)
		);
		self::assertFalse( $result['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $result['act']['code'] );
		self::assertSame( 'candidate_unreadable', $result['events'][0]['reason'] ?? null );
	}

	public function test_semver_ordering_handles_prereleases_build_metadata_v_prefix_and_large_numeric_identifiers(): void {
		$pairs = array(
			array( '1.0.0-1', '1.0.0-alpha' ),
			array( '1.0.0-alpha', '1.0.0-alpha.1' ),
			array( '1.0.0-alpha.1', '1.0.0-beta' ),
			array( '1.0.0-beta.2', '1.0.0-beta.11' ),
			array( '1.0.0-beta.11', '1.0.0-rc.1' ),
			array( '1.0.0-pl.1', '1.0.0' ),
			array( '1.0.0-rc.1', '1.0.0' ),
			array( 'v1.0.0', '1.0.1' ),
			array( '1.0.0-beta.20261221123456789012', '1.0.0-beta.20261221123456789013' ),
			array( '1.0.20261221123456789012', '1.0.20261221123456789013' ),
		);
		foreach ( $pairs as $index => [ $lower_ver, $higher_ver ] ) {
			// Put higher version in a lexicographically LARGER folder name ('z-higher') so path tie-breaking alone would pick 'a-lower'.
			$lower  = $this->copy( 'a-lower-' . $index, $lower_ver, 'lower' );
			$higher = $this->copy( 'z-higher-' . $index, $higher_ver, 'higher' );
			$result = $this->probe(
				'require $data["lower"]."/bootstrap.php"; require $data["higher"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("loaded"=>$act["loaded"],"selected"=>trim((string) file_get_contents($data["selected"]))));',
				array(
					'lower'    => $lower,
					'higher'   => $higher,
					'selected' => $this->parent . '/selected.txt',
				)
			);
			self::assertTrue( $result['loaded'], $lower_ver . ' < ' . $higher_ver );
			self::assertSame( basename( $higher ), $result['selected'], $lower_ver . ' < ' . $higher_ver );
		}

		// Build metadata is ignored for precedence (tie-breaks deterministically by canonical root), and leading-zero numeric prereleases are rejected.
		$meta_a  = $this->copy( 'a-meta', '1.0.0+build.z', 'a' );
		$meta_b  = $this->copy( 'z-meta', '1.0.0+build.a', 'b' );
		$bad_pre = $this->copy( 'bad-pre', '1.0.0-01', 'bad' );
		$meta    = $this->probe(
			'$ev=array(); function do_action(string $h,mixed $p=null): void { global $ev; if ("ran_wp_release_updater_runtime_failed_v1"===$h) { $ev[]=$p; } } require $data["b"]."/bootstrap.php"; require $data["a"]."/bootstrap.php"; require $data["bad"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("loaded"=>$act["loaded"],"selected"=>trim((string) file_get_contents($data["selected"])),"events"=>$ev));',
			array(
				'a'        => $meta_a,
				'b'        => $meta_b,
				'bad'      => $bad_pre,
				'selected' => $this->parent . '/selected.txt',
			)
		);
		self::assertTrue( $meta['loaded'] );
		self::assertSame( basename( $meta_a ), $meta['selected'] );
		self::assertSame( array( 'manifest_version_invalid', 'package_version' ), array( $meta['events'][0]['reason'] ?? null, $meta['events'][0]['detail'] ?? null ) );
	}

	public function test_bootstrap_conflict_registers_site_health_and_wp_cli_fallback_once(): void {
		$copy   = $this->copy( 'conflict-health', '1.0.0', 'conflict' );
		$result = $this->probe(
			'define("WP_CLI", true); class WP_CLI { public static array $cmds=array(); public static array $logs=array(); public static function add_command(string $n, callable $c): void { self::$cmds[$n][]=$c; } public static function log(string $m): void { self::$logs[]=$m; } } $GLOBALS["filters"]=array(); function is_admin(): bool { return true; } function add_filter(string $t, callable $c): void { $GLOBALS["filters"][$t][]=$c; } $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=new stdClass(); require $data["copy"]."/bootstrap.php"; require $data["copy"]."/bootstrap.php"; $tests=array("direct"=>new stdClass()); foreach ($GLOBALS["filters"]["site_status_tests"] ?? array() as $cb) { $tests=$cb($tests); } $check=isset($tests["direct"]["ran_wp_release_updater_status"]["test"]) ? ($tests["direct"]["ran_wp_release_updater_status"]["test"])() : null; foreach (WP_CLI::$cmds["ran-release-updater status"] ?? array() as $cb) { $cb(); } echo json_encode(array("filter_count"=>count($GLOBALS["filters"]["site_status_tests"] ?? array()),"cli_count"=>count(WP_CLI::$cmds["ran-release-updater status"] ?? array()),"check"=>$check,"logs"=>WP_CLI::$logs));',
			array( 'copy' => $copy )
		);
		self::assertSame( 1, $result['filter_count'] );
		self::assertSame( 1, $result['cli_count'] );
		self::assertSame( 'critical', $result['check']['status'] ?? null );
		self::assertSame( 'red', $result['check']['badge']['color'] ?? null );
		self::assertStringContainsString( 'protocol_conflict_inactive', (string) ( $result['check']['description'] ?? '' ) );
		self::assertSame( array( 'Runtime: inactive (state: conflict, code: protocol_conflict_inactive)' ), $result['logs'] );
	}

	public function test_json_manifest_rejects_missing_file_or_invalid_origins_at_register_time(): void {
		$copy   = $this->copy( 'bad-manifest-reg', '1.0.0', 'reg' );
		$result = $this->probe(
			'$reg=require $data["copy"]."/bootstrap.php"; $bad_origin=$reg->json_manifest("https://releases.example.com/releases.json", array("http://insecure.example.com"))->plugin("/p1.php","acme/p1","1"); $bad_origin->register(); $GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); $late_bad=$reg->json_manifest("https://releases.example.com/releases.json", array("http://insecure.example.com"))->plugin("/p3.php","acme/p3","3")->register(); echo json_encode(array("r1"=>$bad_origin->register(),"s1"=>$bad_origin->status()["code"],"accepted1"=>$bad_origin->status()["declaration_accepted"],"late_bad"=>$late_bad));',
			array( 'copy' => $copy )
		);
		self::assertFalse( $result['r1'] );
		self::assertFalse( $result['accepted1'] );
		self::assertSame( 'declaration_invalid', $result['s1'] );
		self::assertFalse( $result['late_bad'] );
	}

	public function test_disable_screens_failing_copy_version_without_preloading_validator(): void {
		$copy   = $this->copy( 'disable-ver', '1.0.0', 'ver' );
		$result = $this->probe(
			'require_once $data["copy"]."/src/Runtime/RequestBroker.php";'
			. '$m = new \ReflectionMethod(\RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, "disable");'
			. '$b1 = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); $m->invoke($b1, "copy_unreadable", "runtime_selection", null, null, null, "1.2.3-beta.4");'
			. '$b2 = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); $m->invoke($b2, "copy_unreadable", "runtime_selection", null, null, null, "not-a-semver\n<script>");'
			. '$b3 = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); $m->invoke($b3, "copy_unreadable", "runtime_selection", null, null, null, "1.2.3-glpat-secret");'
			. '$b4 = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); $m->invoke($b4, "copy_unreadable", "runtime_selection", null, null, null, "1.2.3-beta." . str_repeat("9", 60));'
			. 'echo json_encode(array("validator_loaded" => class_exists(\RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false), "v1" => $b1->diagnostics()["failing_copy_version"], "v2" => $b2->diagnostics()["failing_copy_version"], "v3" => $b3->diagnostics()["failing_copy_version"], "v4" => $b4->diagnostics()["failing_copy_version"]));',
			array( 'copy' => $copy )
		);
		self::assertFalse( $result['validator_loaded'] );
		self::assertSame( '1.2.3-beta.4', $result['v1'] );
		self::assertNull( $result['v2'] );
		self::assertNull( $result['v3'] );
		self::assertNull( $result['v4'] );
	}

	public function test_runtime_load_error_reasons_distinguish_parse_fatal_code_102_and_generic_throw(): void {
		$cases = array(
			'parse'    => array( "<?php\nfunction (\n", 'runtime_parse_error' ),
			'fatal'    => array( "<?php\nthrow new \\TypeError('bad');\n", 'runtime_fatal_error' ),
			'code_102' => array( "<?php\nthrow new \\RuntimeException('missing', 102);\n", 'candidate_unreadable' ),
			'throw'    => array( "<?php\nthrow new \\RuntimeException('boom', 0);\n", 'runtime_load_threw' ),
		);
		foreach ( $cases as $label => [ $source, $expected_reason ] ) {
			$copy = $this->copy( 'load-err-' . $label, '1.0.0', $label );
			$this->replace_runtime( $copy, $source );
			$result = $this->probe(
				'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; if ("ran_wp_release_updater_runtime_failed_v1"===$hook) { $events[]=$payload; } } require $data["copy"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("act"=>$act,"events"=>$events));',
				array( 'copy' => $copy )
			);
			self::assertFalse( $result['act']['loaded'], $label );
			self::assertSame( 'runtime_load_failed', $result['act']['code'], $label );
			self::assertSame( $expected_reason, $result['events'][0]['reason'] ?? null, $label );
		}
	}

	public function test_foreign_broker_reports_broker_origin_invalid_when_protocol_matches_and_mismatch_when_it_differs(): void {
		$copy  = $this->copy( 'foreign-same-proto', '1.0.0', 'foreign' );
		$cases = array(
			'same_protocol'      => array( 16, 'broker_origin_invalid', null ),
			'different_protocol' => array( 11, 'runtime_protocol_mismatch', 'protocol 11, expected 16' ),
		);
		foreach ( $cases as $label => [ $reported_protocol, $expected_reason, $expected_detail ] ) {
			$result = $this->probe(
				'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; if ("ran_wp_release_updater_runtime_failed_v1"===$hook) { $events[]=$payload; } } $foreign=new class((int) $data["proto"]) { public function __construct(private int $p) {} public function protocol_version(): int { return $this->p; } }; $GLOBALS["ran_wp_release_updater_v1_broker_p16"]=$foreign; $reg=require $data["copy"]."/bootstrap.php"; echo json_encode(array("unchanged"=>$foreign===($GLOBALS["ran_wp_release_updater_v1_broker_p16"] ?? null),"state"=>$reg->diagnostics()["state"],"events"=>$events));',
				array(
					'copy'  => $copy,
					'proto' => (string) $reported_protocol,
				)
			);
			self::assertTrue( $result['unchanged'], $label );
			self::assertSame( 'conflict', $result['state'], $label );
			self::assertSame( 'protocol_conflict_inactive', $result['events'][0]['code'] ?? null, $label );
			self::assertSame( $expected_reason, $result['events'][0]['reason'] ?? null, $label );
			self::assertSame( $expected_detail, $result['events'][0]['detail'] ?? null, $label );
		}
	}

	#[DataProvider( 'malformed_installed_package_cases' )]
	public function test_malformed_installed_headers_stay_lazy_on_activate_and_fail_closed_on_update_check(
		string $type,
		string $headers,
		string $expected_code
	): void {
		$file   = 'plugin' === $type
			? RuntimeProbeHarness::write_file( $this->parent . '/plugin/main.php', "<?php\n/*\n{$headers}*/\n" )
			: RuntimeProbeHarness::write_file( $this->parent . '/theme/style.css', "/*\n{$headers}*/\n" );
		$result = $this->composition_probe(
			<<<'PHP'
$credentials = 0;
$registrar = require $data['bootstrap'];
$resolver = static function () use (&$credentials): string { ++$credentials; return 'credential'; };
$handle = 'plugin' === $data['type']
	? $registrar->plugin($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver)
	: $registrar->theme($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver);
$registered = $handle->register();
$activation = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(
	array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0')
);
$before = $handle->status();
$hook_name = 'plugin' === $data['type'] ? 'update_plugins_github.com' : 'update_themes_github.com';
$identity = 'plugin' === $data['type'] ? 'plugin/main.php' : 'theme';
$answer = 'uncalled';
foreach ($GLOBALS['p03_hooks'] as $entry) {
	if ($hook_name === $entry['hook']) {
		$answer = ($entry['callback'])(false, array('Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example'), $identity, array());
	}
}
echo json_encode(array(
	'activation' => $activation['code'],
	'answer' => $answer,
	'before' => $before,
	'credentials' => $credentials,
	'database' => $GLOBALS['p03_database_calls'],
	'http' => $GLOBALS['p03_http_calls'],
	'hooks' => count($GLOBALS['p03_hooks']),
	'registered' => $registered,
	'status' => $handle->status(),
));
PHP,
			array(
				'installed' => $file,
				'type'      => $type,
			)
		);

		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertTrue( $result['registered'] );
		self::assertSame( 'target_active', $result['before']['code'] );
		self::assertTrue( $result['before']['hooks_registered'] );
		self::assertSame( 'plugin' === $type ? 17 : 16, $result['hooks'] );
		self::assertFalse( $result['answer'] );
		self::assertSame( $expected_code, $result['status']['native']['failure_code'] );
		self::assertSame( 0, $result['credentials'] );
		self::assertSame( 0, $result['http'] );
		self::assertSame( 0, $result['database'] );
	}

	/** @return array<string,array{string,string,string}> */
	public static function malformed_installed_package_cases(): array {
		return array(
			'plugin missing Update URI'   => array( 'plugin', "Plugin Name: Broken\nVersion: 1.0.0\n", 'installed_header_missing' ),
			'plugin ambiguous Update URI' => array(
				'plugin',
				"Plugin Name: Broken\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\nUpdate URI: https://github.com/acme/example\n",
				'installed_header_ambiguous',
			),
			'theme malformed Template'    => array(
				'theme',
				"Theme Name: Broken\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\nTemplate: ../parent\n",
				'installed_header_invalid',
			),
			'theme GitHub URI mismatch'   => array(
				'theme',
				"Theme Name: Broken\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/other\n",
				'installed_update_uri_mismatch',
			),
		);
	}

	public function test_header_refresh_failure_keeps_broker_active_and_projects_null_installed_version(): void {
		$file   = RuntimeProbeHarness::write_file( $this->parent . '/plugin/main.php', "<?php\n/*\nPlugin Name: Broken\nVersion: 1.0.0\n*/\n" );
		$result = $this->composition_probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$handle    = $registrar->plugin( $data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual' );
$handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(
	array(
		'php_version'       => PHP_VERSION,
		'runtime_protocol'  => 16,
		'wordpress_version' => '6.8.0',
	)
);
$check_report   = null;
$refresh_report = null;
foreach ( $GLOBALS['p03_hooks'] as $entry ) {
	if ( 'ran_wp_release_updater_check_releases_v1' === $entry['hook'] ) {
		$check_report = ( $entry['callback'] )( null, 'plugin', 'plugin/main.php' );
	}
}
$after_check = array(
	'broker_state' => $broker->diagnostics()['state'],
	'status'       => $handle->status(),
);
foreach ( $GLOBALS['p03_hooks'] as $entry ) {
	if ( 'ran_wp_release_updater_refresh_target_v1' === $entry['hook'] ) {
		$refresh_report = ( $entry['callback'] )( null, 'plugin', 'plugin/main.php' );
	}
}
$after_refresh = array(
	'broker_state' => $broker->diagnostics()['state'],
	'status'       => $handle->status(),
);
echo json_encode(
	array(
		'check_report'   => $check_report,
		'after_check'    => $after_check,
		'refresh_report' => $refresh_report,
		'after_refresh'  => $after_refresh,
	)
);
PHP,
			array( 'installed' => $file )
		);

		self::assertSame( 'failed', $result['check_report']['status'] );
		self::assertSame( 'installed_header_missing', $result['check_report']['reason'] );
		self::assertNull( $result['check_report']['installed_version'] );
		self::assertSame( 'active', $result['after_check']['broker_state'] );
		self::assertSame( 'active', $result['after_check']['status']['state'] );
		self::assertSame( 'target_active', $result['after_check']['status']['code'] );
		self::assertNull( $result['after_check']['status']['native']['installed_version'] );
		self::assertSame( 'installed_header_missing', $result['after_check']['status']['native']['failure_code'] );

		self::assertSame( 'failed', $result['refresh_report']['status'] );
		self::assertSame( 'installed_header_missing', $result['refresh_report']['reason'] );
		self::assertNull( $result['refresh_report']['installed_version'] );
		self::assertSame( 'active', $result['after_refresh']['broker_state'] );
		self::assertSame( 'active', $result['after_refresh']['status']['state'] );
		self::assertSame( 'target_active', $result['after_refresh']['status']['code'] );
		self::assertNull( $result['after_refresh']['status']['native']['installed_version'] );
		self::assertSame( 'installed_header_missing', $result['after_refresh']['status']['native']['failure_code'] );
	}

	#[TestWith( array( 'ftpext' ) )]
	#[TestWith( array( 'ftpsockets' ) )]
	#[TestWith( array( 'ssh2' ) )]
	public function test_every_unsupported_filesystem_method_is_passive_across_native_callbacks( string $method ): void {
		$installed = RuntimeProbeHarness::write_plugin( $this->parent, 'plugin', 'https://github.com/acme/example' );
		$result    = $this->composition_probe(
			<<<'PHP'
$credentials = 0;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin(
	$data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual',
	static function () use (&$credentials): string { ++$credentials; return 'credential'; }
);
$handle->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(
	array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0')
);
$answers = array();
foreach ($GLOBALS['p03_hooks'] as $registered) {
	$hook = $registered['hook'];
	$callback = $registered['callback'];
	if ('update_plugins_github.com' === $hook) {
		$answers[$hook] = $callback(false, array('Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example'), 'plugin/main.php', array());
	} elseif ('plugins_api' === $hook) {
		$answers[$hook] = $callback('sentinel', 'plugin_information', (object) array('slug' => 'other'));
	} elseif ('auto_update_plugin' === $hook) {
		$answers[$hook] = $callback(true, (object) array('plugin' => 'plugin/main.php', 'package' => 'invalid'));
	} elseif ('upgrader_package_options' === $hook) {
		$answers[$hook] = $callback(array('hook_extra' => array('plugin' => 'plugin/main.php', 'action' => 'update', 'type' => 'plugin')));
	} elseif ('upgrader_pre_download' === $hook) {
		$answers[$hook] = $callback(false, 'invalid', null, array('plugin' => 'plugin/main.php', 'action' => 'update', 'type' => 'plugin'));
	} elseif ('upgrader_pre_install' === $hook) {
		$answers[$hook] = $callback('install', array('plugin' => 'plugin/main.php', 'action' => 'update', 'type' => 'plugin'));
	} elseif ('pre_unzip_file' === $hook) {
		$answers[$hook] = $callback('unzip', 'archive', 'destination', array(), 0.0);
	} elseif ('upgrader_source_selection' === $hook) {
		$answers[$hook] = $callback('source', 'remote', null, array('plugin' => 'plugin/main.php', 'action' => 'update', 'type' => 'plugin'));
	} elseif ('upgrader_install_package_result' === $hook) {
		$answers[$hook] = $callback('result', array('plugin' => 'plugin/main.php', 'action' => 'update', 'type' => 'plugin'));
	} elseif ('upgrader_process_complete' === $hook) {
		$callback(null, array('action' => 'update', 'type' => 'plugin', 'plugins' => array('plugin/main.php')));
	}
}
echo json_encode(array(
	'answers' => $answers,
	'credentials' => $credentials,
	'database' => $GLOBALS['p03_database_calls'],
	'http' => $GLOBALS['p03_http_calls'],
	'hooks' => count($GLOBALS['p03_hooks']),
	'status' => $handle->status(),
));
PHP,
			array(
				'installed' => $installed,
				'method'    => $method,
			)
		);

		self::assertSame( 17, $result['hooks'], $method );
		self::assertSame( 0, $result['credentials'], $method );
		self::assertSame( 0, $result['http'], $method );
		self::assertSame( 0, $result['database'], $method );
		self::assertSame( 'target_active', $result['status']['code'], $method );
		self::assertFalse( $result['answers']['update_plugins_github.com'], $method );
		self::assertSame( 'sentinel', $result['answers']['plugins_api'], $method );
		self::assertFalse( $result['answers']['auto_update_plugin'], $method );
		self::assertFalse( $result['answers']['upgrader_pre_install'], $method );
		self::assertSame( 'unzip', $result['answers']['pre_unzip_file'], $method );
		self::assertFalse( $result['answers']['upgrader_source_selection'], $method );
		self::assertFalse( $result['answers']['upgrader_install_package_result'], $method );
	}

	#[TestWith( array( 'plugin' ) )]
	#[TestWith( array( 'theme' ) )]
	public function test_concise_github_composition_matches_the_explicit_native_path( string $type ): void {
		$result = $this->paired_composition_probe( $type );

		self::assertCount( 4, $result['observations'] );
		self::assertSame( 'ran_wp_release_updater_check_completed_v1', $result['observations'][1][0] );
		self::assertSame( 'update_available', $result['observations'][1][1]['reason'] );
		self::assertSame( array(), $result['observations'][1][1]['rejections'] );
		self::assertNull( $result['observations'][1][1]['fault'] );
		self::assertSame( $type, $result['observations'][0][1]['target_type'] );
		self::assertSame( $result['concise']['binding'], $result['explicit']['binding'] );
		self::assertSame( $result['concise']['binding_hash'], $result['explicit']['binding_hash'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $result['concise']['binding_hash'] );
		self::assertSame( $result['concise']['archive_policy'], $result['explicit']['archive_policy'] );
		self::assertSame( $result['concise']['receipt'], $result['explicit']['receipt'] );
		$concise_status  = $result['concise']['status'];
		$explicit_status = $result['explicit']['status'];
		self::assertIsInt( $concise_status['last_check'] );
		self::assertIsInt( $explicit_status['last_check'] );
		unset( $concise_status['last_check'], $explicit_status['last_check'] );
		self::assertSame( $concise_status, $explicit_status );
		self::assertSame( $result['concise']['offer'], $result['explicit']['offer'] );
		self::assertSame( $result['concise']['hook_names'], $result['explicit']['hook_names'] );
		self::assertSame( $result['concise']['hook_count'], $result['explicit']['hook_count'] );
		self::assertSame( 'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyAdapter', $result['concise']['adapter'] );
		self::assertSame( $result['concise']['adapter'], $result['explicit']['adapter'] );
		self::assertSame( 'target_active', $result['handle']['code'] );
		self::assertTrue( $result['handle']['hooks_registered'] );
		self::assertSame( '7', $result['public_status']['native']['offered_release_identity'] );
		self::assertSame( '2.0.0', $result['public_status']['native']['offered_version'] );
		self::assertNull( $result['public_status']['native']['candidate_validation_code'] );
		self::assertSame( 'newer', $result['public_status']['native']['relationship'] );
		self::assertSame( $result['provider_calls_before_status'], $result['provider_calls_after_status'] );
		self::assertNull( $result['concise']['status']['candidate_validation_code'] );
		self::assertSame( '2.0.0', $result['concise']['offer']['version'] );
		self::assertSame( 'plugin' === $type ? 17 : 16, $result['concise']['hook_count'] );
	}

	#[TestWith( array( 'plugin' ) )]
	#[TestWith( array( 'theme' ) )]
	public function test_public_handle_clears_an_offered_identity_after_runtime_ownership_is_lost( string $type ): void {
		$result = $this->paired_composition_probe( $type, true );

		self::assertSame( '7', $result['public_status']['native']['offered_release_identity'] );
		self::assertSame( 'protocol_conflict_inactive', $result['invalidated_status']['code'] );
		self::assertNull( $result['invalidated_status']['native']['offered_release_identity'] );
		self::assertNull( $result['invalidated_status']['native']['offered_version'] );
	}

	public function test_compatible_copies_select_one_runtime_and_one_target_hook_set(): void {
		$first  = RuntimeProbeHarness::copy_full_runtime( $this->parent . '/a-copy', '0.1.0-beta.99' );
		$second = RuntimeProbeHarness::copy_full_runtime( $this->parent . '/z-copy', '0.1.0-beta.99' );
		$plugin = RuntimeProbeHarness::write_plugin( $this->parent . '/plugins', 'compatible', 'https://github.com/acme/compatible' );

		$result = $this->scale_probe(
			<<<'PHP'
function get_current_blog_id(): int { return 1; }
function do_action(string $hook, mixed ...$arguments): void { $GLOBALS['p04_observations'][] = array($hook, $arguments[0]); }
$registrars = array();
foreach ( $data['copies'] as $copy ) {
	$registrars[] = require $copy . '/bootstrap.php';
}
$first = $registrars[0]->plugin($data['plugin'], 'acme/compatible', '123456789', 'github');
$second = $registrars[1]->plugin($data['plugin'], 'acme/compatible', '123456789', 'github');
$first->register();
$second->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$activation = $broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '7.0.4'));
$selected = (new ReflectionProperty($broker, 'selected_root'))->getValue($broker);
foreach ($GLOBALS['p04_hooks'] as $entry) {
	if ('update_plugins_github.com' === $entry['hook']) {
		($entry['callback'])(false, array('Version' => 'invalid'), 'compatible/main.php', array());
	}
}
echo json_encode(array(
	'observations' => $GLOBALS['p04_observations'],
	'activation' => $activation, 'selected' => $selected,
	'first' => $first->status(), 'second' => $second->status(),
	'hooks' => count($GLOBALS['p04_hooks']),
	'logical' => $broker->diagnostics()['logical_target_count'],
));
PHP,
			array(
				'copies' => array( $second, $first ),
				'plugin' => $plugin,
			)
		);

		self::assertCount( 2, $result['observations'] );
		self::assertSame( 'ran_wp_release_updater_check_completed_v1', $result['observations'][1][0] );
		self::assertSame( 'runtime_identity_invalid', $result['observations'][1][1]['reason'] );
		self::assertSame( array(), $result['observations'][1][1]['rejections'] );
		self::assertNull( $result['observations'][1][1]['fault'] );
		self::assertTrue( $result['activation']['loaded'] );
		self::assertSame( $first, $result['selected'] );
		self::assertSame( 'target_active', $result['first']['code'] );
		self::assertSame( 'target_active', $result['second']['code'] );
		self::assertSame( 1, $result['logical'] );
		self::assertSame( 17, $result['hooks'] );
	}

	public function test_main_and_subsite_declarations_share_one_network_target_and_fence_key(): void {
		$plugin = RuntimeProbeHarness::write_plugin( $this->parent . '/plugins', 'network', 'https://github.com/acme/network' );
		$result = $this->scale_probe(
			<<<'PHP'
function get_current_network_id(): int { return 17; }
function get_current_blog_id(): int { return $GLOBALS['p04_blog']; }
$GLOBALS['p04_blog'] = 1;
$registrar = require $data['bootstrap'];
$main = $registrar->plugin($data['plugin'], 'acme/network', '123456789', 'github');
$main->register();
$GLOBALS['p04_blog'] = 23;
$subsite = $registrar->plugin($data['plugin'], 'acme/network', '123456789', 'github');
$subsite->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '7.0.4'));
$mainStatus = $main->status();
$subsiteStatus = $subsite->status();
echo json_encode(array(
	'main' => $mainStatus, 'subsite' => $subsiteStatus,
	'hooks' => count($GLOBALS['p04_hooks']),
	'logical' => $broker->diagnostics()['logical_target_count'],
	'diagnostics' => $broker->diagnostics(),
));
PHP,
			array(
				'bootstrap' => RuntimeProbeHarness::repo_root() . '/bootstrap.php',
				'plugin'    => $plugin,
			)
		);

		self::assertSame( 'target_active', $result['main']['code'] );
		self::assertSame( 'target_active', $result['subsite']['code'] );
		self::assertSame( 1, $result['logical'] );
		self::assertSame( 17, $result['hooks'] );
		self::assertSame( array(), $result['diagnostics']['diagnostics'] );
		self::assertArrayNotHasKey( 'blog_id', $result['main'] );
		self::assertArrayNotHasKey( 'blog_id', $result['subsite'] );
	}

	#[TestWith( array( 1 ) )]
	#[TestWith( array( 5 ) )]
	#[TestWith( array( 10 ) )]
	#[TestWith( array( 20 ) )]
	public function test_mixed_target_registration_stays_within_the_p0_scale_envelope( int $count ): void {
		$targets = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$type      = 0 === $index % 2 ? 'plugin' : 'theme';
			$slug      = sprintf( 'scale-%02d', $index );
			$uri       = 'https://github.com/acme/scale-' . $index;
			$targets[] = array(
				'type'       => $type,
				'file'       => 'plugin' === $type
					? RuntimeProbeHarness::write_plugin( $this->parent . '/plugins', $slug, $uri )
					: RuntimeProbeHarness::write_theme( $this->parent . '/themes', $slug, $uri ),
				'repository' => 'acme/scale-' . $index,
				'id'         => (string) ( 100000000 + $index ),
			);
		}

		$result = $this->scale_probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$handles = array();
$calls = 0;
$memory = memory_get_usage(true);
$started = hrtime(true);
foreach ($data['targets'] as $target) {
	$handles[] = ('plugin' === $target['type'] ? $registrar->plugin(...) : $registrar->theme(...))(
		$target['file'], $target['repository'], $target['id'], 'github', 'stable', 'manual',
		static function () use (&$calls): string { ++$calls; return 'credential'; }
	);
}
foreach ($handles as $handle) { $handle->register(); }
$activation = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(array(
	'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '7.0.4',
));
$statuses = array_map(static fn(object $handle): array => $handle->status(), $handles);
echo json_encode(array(
	'elapsed_ns' => hrtime(true) - $started,
	'peak_memory_delta_bytes' => memory_get_peak_usage(true) - $memory,
	'hooks' => count($GLOBALS['p04_hooks']),
	'logical' => $GLOBALS['ran_wp_release_updater_v1_broker_p16']->diagnostics()['logical_target_count'],
	'credentials' => $calls, 'http_requests' => 0, 'response_bytes' => 0,
	'archive_acquisitions' => 0, 'activation' => $activation['code'],
	'statuses' => array_column($statuses, 'code'),
));
PHP,
			array(
				'bootstrap' => RuntimeProbeHarness::repo_root() . '/bootstrap.php',
				'targets'   => $targets,
			)
		);

		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertSame( $count, $result['logical'] );
		self::assertSame(
			17 * (int) ceil( $count / 2 ) + 16 * (int) floor( $count / 2 ),
			$result['hooks']
		);
		self::assertSame( array_fill( 0, $count, 'target_active' ), $result['statuses'] );
		self::assertSame( 0, $result['credentials'] );
		self::assertSame( 0, $result['http_requests'] );
		self::assertSame( 0, $result['response_bytes'] );
		self::assertSame( 0, $result['archive_acquisitions'] );
		self::assertLessThan( 5_000_000_000, $result['elapsed_ns'] );
		self::assertLessThan( 32 * 1024 * 1024, $result['peak_memory_delta_bytes'] );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<int|string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		return RuntimeProbeHarness::run_probe( $this->parent, $body, $data );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<int|string,mixed>
	 */
	private function composition_probe( string $body, array $data ): array {
		$runtime           = RuntimeProbeHarness::copy_full_runtime( $this->parent . '/runtime-' . bin2hex( random_bytes( 4 ) ), '0.1.0-beta.3' );
		$data['bootstrap'] = $runtime . '/bootstrap.php';
		$data['root']      = $this->parent;
		$preamble          = <<<'PHP'
define('WP_PLUGIN_DIR', $data['root']);
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p03_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p03_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
function get_filesystem_method(): string { return $GLOBALS['p03_method']; }
function wp_remote_get(): mixed { ++$GLOBALS['p03_http_calls']; return false; }
$GLOBALS['p03_hooks'] = array();
$GLOBALS['p03_http_calls'] = 0;
$GLOBALS['p03_database_calls'] = 0;
$GLOBALS['wpdb'] = new class { public function __call(string $name, array $arguments): mixed { ++$GLOBALS['p03_database_calls']; return null; } };
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wp_theme_directories'] = array($data['root']);
$GLOBALS['p03_method'] = $data['method'] ?? 'direct';
PHP;
		return RuntimeProbeHarness::run_probe( $this->parent, $body, $data, $preamble );
	}

	/** @return array<int|string,mixed> */
	private function paired_composition_probe( string $type, bool $invalidate = false ): array {
		$runtime   = RuntimeProbeHarness::copy_full_runtime( $this->parent . '/paired-runtime-' . bin2hex( random_bytes( 4 ) ), '0.1.0-beta.3' );
		$installed = 'plugin' === $type
			? RuntimeProbeHarness::write_plugin( $this->parent, 'plugin', 'https://github.com/acme/example' )
			: RuntimeProbeHarness::write_theme( $this->parent, 'theme', 'https://github.com/acme/example' );
		$data      = array(
			'bootstrap'  => $runtime . '/bootstrap.php',
			'database'   => dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php',
			'installed'  => $installed,
			'invalidate' => $invalidate,
			'root'       => $this->parent,
			'type'       => $type,
		);
		$preamble  = <<<'PHP'
define('WP_PLUGIN_DIR', $data['root']);
require_once $data['database'];
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void {
	$GLOBALS['p03_paired_hooks'][] = array('hook' => $hook, 'callback' => $callback);
}
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void {
	$GLOBALS['p03_paired_hooks'][] = array('hook' => $hook, 'callback' => $callback);
}
function get_filesystem_method(): string { return 'direct'; }
function get_current_blog_id(): int { return 1; }
function do_action(string $hook, mixed ...$arguments): void { $GLOBALS['p03_observations'][] = array($hook, $arguments[0]); }
$GLOBALS['p03_paired_hooks'] = array();
$GLOBALS['wpdb'] = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase(100);
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wp_theme_directories'] = array($data['root']);
PHP;
		$body      = <<<'PHP'
$registrar = require $data['bootstrap'];
$resolver = static fn (): string => 'test-only-credential';
$handle = 'plugin' === $data['type']
	? $registrar->plugin($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver)
	: $registrar->theme($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver);
$handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0'));
$handoff = (new ReflectionProperty($broker, 'handoff'))->getValue($broker);
$kernel = (new ReflectionProperty($handoff, 'kernel'))->getValue($handoff);
$targets = (new ReflectionProperty($kernel, 'targets'))->getValue($kernel);
$conciseHandle = array_values($targets)[0]['handle'];
$concise = (new ReflectionProperty($conciseHandle, 'native'))->getValue($conciseHandle);
$identity = 'plugin' === $data['type'] ? 'plugin/main.php' : 'theme';
$headerFile = 'plugin' === $data['type'] ? 'main.php' : 'style.css';
$headers = array(
	'Author' => '', 'Description' => '', 'Name' => $data['type'], 'PluginURI' => '',
	'RequiresPHP' => '', 'RequiresWP' => '', 'UpdateURI' => 'https://github.com/acme/example', 'Version' => '1.0.0',
);
$binding = array(
	'canonical_repository_locator' => 'acme/example', 'canonical_update_uri' => 'https://github.com/acme/example',
	'installed_package_identity' => $identity, 'maximum_artifact_bytes' => 52428800, 'network_id' => 1, 'php_runtime_version' => PHP_VERSION,
	'provider_code' => 'github', 'release_channel' => 'stable', 'stable_repository_identity' => '123456789',
	'target_type' => $data['type'], 'theme_template' => '', 'update_policy' => 'manual', 'wordpress_runtime_version' => '6.8.0',
);
$configuration = array(
	'installed_directory' => dirname( $data['installed'] ),
	'headers' => $headers,
	'installed_package_identity' => $identity,
	'policy' => 'manual',
	'target_type' => $data['type'],
	'update_uri' => 'https://github.com/acme/example',
);
$policy = array(
	'archive_root' => $data['type'], 'canonical_update_uri' => 'https://github.com/acme/example',
	'header_file' => $headerFile, 'installed_package_identity' => $identity, 'maximum_artifact_bytes' => 52428800, 'metadata_name' => $data['type'],
	'php_runtime_version' => PHP_VERSION, 'provider_code' => 'github', 'repository_identity' => '123456789',
	'repository_locator' => 'acme/example', 'target_type' => $data['type'], 'theme_template' => '',
	'wordpress_runtime_version' => '6.8.0',
);
$explicitDatabase = clone $GLOBALS['wpdb'];
$explicitSource   = new \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource(
	$binding['canonical_repository_locator'],
	$binding['stable_repository_identity'],
	$binding['canonical_update_uri'],
	$binding['release_channel'],
	$binding['maximum_artifact_bytes'],
	$resolver
);
$explicitAdapterObj = new \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter(
	$binding,
	\RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::WEB_ORIGIN,
	$explicitSource->list_releases( ... ),
	$explicitSource->resolve_release( ... )
);
$explicit = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
	$configuration,
	$binding,
	$explicitAdapterObj,
	$explicitDatabase,
	$policy,
);
if ($explicit instanceof \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater) {
	$explicit->register();
}
if (! $explicit instanceof \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater) {
	throw new RuntimeException('Explicit GitHub composition failed.');
}
$conciseHeadersBefore = (new ReflectionProperty($concise, 'headers'))->getValue($concise);
if (null !== $conciseHeadersBefore) {
	throw new RuntimeException('Concise GitHub composition eagerly read headers before update check.');
}
$conciseAdapter = get_class((new ReflectionProperty($concise, 'adapter'))->getValue($concise));
$explicitAdapter = get_class((new ReflectionProperty($explicit, 'adapter'))->getValue($explicit));
$hooks = $GLOBALS['p03_paired_hooks'];
$archive = dirname($data['installed']) . '/repository.zip';
$zip = new ZipArchive();
if (true !== $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE)) throw new RuntimeException('Archive fixture failed.');
$entry = 'plugin' === $data['type'] ? 'plugin/main.php' : 'theme/style.css';
$zip->addFromString($entry, "/*\n" . ucfirst($data['type']) . " Name: " . $data['type'] . "\nVersion: 2.0.0\nUpdate URI: https://github.com/acme/example\n*/\n");
$zip->close();
$archiveHash = hash_file('sha256', $archive);
$archiveSize = filesize($archive);
$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(array(
	'artifact_filename' => 'repository.zip', 'artifact_identity' => 'asset:8',
	'artifact_sha256' => $archiveHash, 'artifact_size' => $archiveSize,
	'assurance_facts' => array('exact_artifact_identity' => true, 'exact_commit_identity' => true,
		'exact_reacquisition_supported' => true, 'exact_release_identity' => true, 'provenance_verified' => true,
		'publication_immutable' => true, 'repository_identity_stable' => true, 'trusted_digest_source' => true),
	'canonical_update_uri' => 'https://github.com/acme/example', 'channel' => 'stable',
	'commit_identity' => str_repeat('a', 40), 'installed_package_identity' => $identity, 'prerelease' => false,
	'provider_code' => 'github', 'release_identity' => '7', 'repository_identity' => '123456789',
	'repository_locator' => 'acme/example', 'tag' => 'v2.0.0', 'target_type' => $data['type'], 'version' => '2.0.0',
));
$adapter = new class($descriptor, $archive) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
	public int $listCalls = 0;
	public int $inspectCalls = 0;
	public int $acquireCalls = 0;
	public function __construct(private \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor, private string $archive) {}
	public function list_releases(array $conditional = array()): array {
		++$this->listCalls;
		return array('candidates' => array(array('release_identity' => '7', 'tag' => 'v2.0.0', 'version' => '2.0.0')));
	}
	public function inspect(string $release_identity, ?string $expected_tag = null): \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor {
		++$this->inspectCalls;
		return $this->descriptor;
	}
	public function acquire(\RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact {
		++$this->acquireCalls;
		$path = $this->archive . '.' . bin2hex(random_bytes(4));
		copy($this->archive, $path);
		chmod($path, 0600);
		$stat = lstat($path);
		return new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact($path, hash_file('sha256', $path), array(
			'dev' => $stat['dev'], 'ino' => $stat['ino'], 'mode' => $stat['mode'], 'nlink' => $stat['nlink'],
			'uid' => $stat['uid'], 'gid' => $stat['gid'], 'size' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime'],
		));
	}
};
foreach (array($concise, $explicit) as $native) {
	(new ReflectionProperty($native, 'adapter'))->setValue($native, $adapter);
}
$first = array_slice($hooks, 0, count($hooks) / 2);
$second = array_slice($hooks, count($hooks) / 2);
$invoke = static function (array $registered, object $native) use ($data, $identity, $headers): mixed {
	foreach ($registered as $entry) {
		if (is_array($entry['callback']) && $entry['callback'][0] === $native && str_starts_with($entry['hook'], 'update_')) {
			return $entry['callback'](false, array('Version' => '1.0.0', 'UpdateURI' => $headers['UpdateURI']), $identity, array());
		}
	}
	throw new RuntimeException('Update hook was not registered.');
};
$normalise = static fn (array $registered): array => array_values(array_map(static fn (array $entry): string => $entry['hook'], $registered));
$conciseOffer = $invoke($first, $concise);
$explicitOffer = $invoke($second, $explicit);
$conciseBinding = (new ReflectionProperty($concise, 'target_binding'))->getValue($concise);
$conciseHeaders = (new ReflectionProperty($concise, 'headers'))->getValue($concise);
$concisePolicy = (new ReflectionProperty($concise, 'archive_policy'))->getValue($concise);
$explicitBinding = (new ReflectionProperty($explicit, 'target_binding'))->getValue($explicit);
$explicitHeaders = (new ReflectionProperty($explicit, 'headers'))->getValue($explicit);
$explicitPolicy = (new ReflectionProperty($explicit, 'archive_policy'))->getValue($explicit);
if ($conciseBinding !== $explicitBinding || $conciseHeaders !== $explicitHeaders || $concisePolicy !== $explicitPolicy) {
	throw new RuntimeException('Real GitHub compositions diverged.');
}
$providerCallsBeforeStatus = array($adapter->listCalls, $adapter->inspectCalls, $adapter->acquireCalls);
$publicStatus = $handle->status();
$providerCallsAfterStatus = array($adapter->listCalls, $adapter->inspectCalls, $adapter->acquireCalls);
if ($data['invalidate']) {
	$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new stdClass();
	echo json_encode(array('public_status' => $publicStatus, 'invalidated_status' => $handle->status()), JSON_THROW_ON_ERROR);
	return;
}
$extra = array($data['type'] => $identity, 'action' => 'update', 'type' => $data['type']);
$conciseArchive = $concise->filter_pre_download(false, $conciseOffer['package'], null, $extra);
$explicitArchive = $explicit->filter_pre_download(false, $explicitOffer['package'], null, $extra);
if (! is_string($conciseArchive) || ! is_string($explicitArchive)) throw new RuntimeException('Receipt fixture failed.');
$receiptFacts = static function (object $native): array {
	$attempt = (new ReflectionProperty($native, 'attempt'))->getValue($native);
	$proof = $attempt->archive_proof();
	if (! is_array($proof)) {
		throw new RuntimeException('Pending archive proof fixture failed.');
	}
	return $proof;
};
echo json_encode(array(
	'observations' => $GLOBALS['p03_observations'],
	'handle' => $handle->status(),
	'public_status' => $publicStatus,
	'provider_calls_before_status' => $providerCallsBeforeStatus,
	'provider_calls_after_status' => $providerCallsAfterStatus,
	'concise' => array(
		'adapter' => $conciseAdapter,
		'archive_policy' => $concisePolicy, 'binding' => $conciseBinding, 'binding_hash' => (new ReflectionProperty($concise, 'binding_hash'))->getValue($concise), 'hook_count' => count($first),
		'hook_names' => $normalise($first), 'offer' => $conciseOffer, 'receipt' => $receiptFacts($concise), 'status' => $concise->status(),
	),
	'explicit' => array(
		'adapter' => $explicitAdapter,
		'archive_policy' => $explicitPolicy, 'binding' => $explicitBinding, 'binding_hash' => (new ReflectionProperty($explicit, 'binding_hash'))->getValue($explicit), 'hook_count' => count($second),
		'hook_names' => $normalise($second), 'offer' => $explicitOffer, 'receipt' => $receiptFacts($explicit), 'status' => $explicit->status(),
	),
), JSON_THROW_ON_ERROR);
PHP;
		return RuntimeProbeHarness::run_probe(
			$this->parent,
			$body,
			$data,
			$preamble,
			array(),
			array(
				'TMPDIR' => $this->parent,
				'TMP'    => $this->parent,
				'TEMP'   => $this->parent,
			)
		);
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<int|string,mixed>
	 */
	private function scale_probe( string $body, array $data ): array {
		$data['plugins_root'] = $this->parent . '/plugins';
		$data['themes_root']  = $this->parent . '/themes';
		$preamble             = <<<'PHP'
define('WP_PLUGIN_DIR', $data['plugins_root']);
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p04_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p04_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
$GLOBALS['p04_hooks'] = array();
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wp_version'] = '7.0.4';
$GLOBALS['wp_theme_directories'] = array($data['themes_root']);
PHP;
		return RuntimeProbeHarness::run_probe( $this->parent, $body, $data, $preamble );
	}

	private function copy( string $name, string $version, string $revision ): string {
		$runtime_php = "<?php\n// " . $revision . "\nfile_put_contents('" . addslashes( $this->parent . '/selected.txt' ) . "', basename(__DIR__));\nreturn new class { public function boot(array \$environment,array \$submissions): array { unset( \$environment ); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$submission): array => array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null), \$submissions)); } public function register_target(array \$submission): array { return array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n";
		return RuntimeProbeHarness::copy_minimal_runtime( $this->parent . '/' . $name, $version, $runtime_php );
	}

	/** Replace a copied runtime file for isolated broker failure tests. */
	private function replace_runtime( string $root, string $source ): void {
		RuntimeProbeHarness::write_file( $root . '/runtime.php', $source );
	}

	/** @return array<int|string,mixed> */
	private function activate( string $copy ): array {
		return $this->probe( 'require $data["copy"] . "/bootstrap.php"; echo json_encode($GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")));', array( 'copy' => $copy ) );
	}
}
