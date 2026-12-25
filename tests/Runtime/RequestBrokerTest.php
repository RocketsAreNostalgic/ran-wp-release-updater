<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

final class RequestBrokerTest extends TestCase {

	private string $parent;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->parent = dirname( __DIR__, 2 ) . '/.workspaces/p0.1/request-broker-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->parent, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove( $this->parent );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'legacy_protocols' )]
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
			$source = (string) file_get_contents( $legacy . '/' . $file );
			foreach ( 4 === $legacy_protocol ? $names : array() as $snake => $camel ) {
				$source = str_replace( array( 'function ' . $snake . '(', '->' . $snake . '(', "'" . $snake . "'" ), array( 'function ' . $camel . '(', '->' . $camel . '(', "'" . $camel . "'" ), $source );
			}
			$source = str_replace( array( 'PROTOCOL_VERSION = 16;', '$protocol = 16;', 'expected 16', 'ran_wp_release_updater_v1_broker_p16', "'protocol_version'     => 16" ), array( 'PROTOCOL_VERSION = ' . $legacy_protocol . ';', '$protocol = ' . $legacy_protocol . ';', 'expected ' . $legacy_protocol, 'ran_wp_release_updater_v1_broker_p' . $legacy_protocol, "'protocol_version'     => " . $legacy_protocol ), $source );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $legacy . '/' . $file, $source );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$manifest                     = json_decode( (string) file_get_contents( $legacy . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['runtime_protocol'] = $legacy_protocol;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		file_put_contents( $legacy . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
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

	/** @return list<array{int}> */
	public static function legacy_protocols(): array {
		return array( array( 4 ), array( 5 ), array( 6 ), array( 7 ), array( 11 ), array( 13 ) ); }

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local manifest bytes for isolated protocol-enforcement fixture.
		$manifest                     = json_decode( (string) file_get_contents( $bad_copy . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['runtime_protocol'] = 6;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact manifest bytes for isolated protocol-enforcement fixture.
		file_put_contents( $bad_copy . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		$boot = $this->probe(
			'$registrar=require $data["copy"] . "/bootstrap.php"; echo json_encode(array("candidates"=>$registrar->diagnostics()["candidate_count"],"codes"=>array_column($registrar->diagnostics()["diagnostics"],"code")));',
			array( 'copy' => $bad_copy )
		);
		self::assertSame( 0, $boot['candidates'] );
		self::assertSame( array( 'runtime_candidate_invalid' ), $boot['codes'] );
	}

	public function test_guard_and_mutation_callback_declaration_admission(): void {
		$broker      = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker();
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
			self::assertNull( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::declaration_code( $declaration ), $path );
		}

		foreach ( array( 'relative/example.php', 'C:relative/example.php', '/plugins/example.php/', 'C:/plugins/example.php/', '//server', '//server/', '///server/share/example.php', '//server//share/example.php', '//server/share//example.php', '//server/share/example.php/', '//server/./example.php', '//server/share/../example.php', "//server/share/plugins/\x00example.php", 'C://plugins/example.php', 'C:/plugins/../example.php', '/plugins//example.php' ) as $path ) {
			$declaration['installed_file'] = $path;
			self::assertSame( 'installed_file_invalid', \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::declaration_code( $declaration ), $path );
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
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset the observed selection marker between isolated load-order cases, tolerating prior deletion. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@unlink( $this->parent . '/selected.txt' );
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
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset the observed selection marker between isolated load-order cases, tolerating prior deletion. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@unlink( $this->parent . '/selected.txt' );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $foreign, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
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
					'runtime' => dirname( __DIR__, 2 ) . '/runtime.php',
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate an incomplete plugin upload missing a runtime bootstrap file.
				unlink( $broken . '/' . $target_file );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a zero-byte truncated runtime bootstrap file.
				file_put_contents( $broken . '/' . $target_file, '' );
			}
			$result = $this->probe(
				'$events=array(); function do_action(string $hook, mixed $payload=null): void { global $events; $events[]=array("hook"=>$hook,"payload"=>$payload); } $broken=require $data["broken"]."/bootstrap.php"; $handle=$broken->plugin("/missing.php","acme/example","123","github"); $registered=$handle->register(); $inspect=$broken->releases("plugin","acme/example","123","github")->inspect("1","v1.0.0"); $global_before=isset($GLOBALS["ran_wp_release_updater_v1_broker_p16"]); $broken_candidates=$broken->diagnostics()["candidate_count"]; $healthy=require $data["healthy"]."/bootstrap.php"; $act=$GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")); echo json_encode(array("broken_state"=>$broken->diagnostics()["state"],"broken_candidates"=>$broken_candidates,"registered"=>$registered,"status"=>$handle->status()["code"],"inspect"=>$inspect["code"],"global_before"=>$global_before,"healthy_state"=>$healthy->diagnostics()["state"],"healthy_candidates"=>$healthy->diagnostics()["candidate_count"],"act"=>$act,"selected"=>is_file($data["selected"]) ? trim((string) file_get_contents($data["selected"])) : null,"events"=>$events));',
				array(
					'broken'   => $broken,
					'healthy'  => $healthy,
					'selected' => $this->parent . '/selected.txt',
				)
			);
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset selection marker between isolated cases.
			@unlink( $this->parent . '/selected.txt' );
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
		foreach ( array( 'RequestBroker.php', 'RequestProtocolValidator.php', 'SelectedRuntimeState.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove src/Runtime files to simulate an incomplete higher-version copy.
			unlink( $broken . '/src/Runtime/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove src/Runtime and src directories for incomplete-copy regression check.
		rmdir( $broken . '/src/Runtime' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove src directory for incomplete-copy regression check.
		rmdir( $broken . '/src' );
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

	/** @param array<string, string|list<string>> $data
	 * @return array<string, mixed>
	 */
	private function probe( string $body, array $data ): array {
		$file = $this->parent . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		file_put_contents( $file, '<?php $data = ' . var_export( $data, true ) . '; ' . $body );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
			exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->parent ) . ' ' . escapeshellarg( $file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function copy( string $name, string $version, string $revision ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', "<?php\n// " . $revision . "\nfile_put_contents('" . addslashes( $this->parent . '/selected.txt' ) . "', basename(__DIR__));\nreturn new class { public function boot(array \$environment,array \$submissions): array { unset( \$environment ); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$submission): array => array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null), \$submissions)); } public function register_target(array \$submission): array { return array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_version'  => $version,
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 16,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $root;
	}

	/** Replace a copied runtime file for isolated broker failure tests. */
	private function replace_runtime( string $root, string $source ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', $source );
	}

	/** @return array<string,mixed> */
	private function activate( string $copy ): array {
		return $this->probe( 'require $data["copy"] . "/bootstrap.php"; echo json_encode($GLOBALS["ran_wp_release_updater_v1_broker_p16"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>16,"wordpress_version"=>"6.8.0")));', array( 'copy' => $copy ) );
	}

	private function remove( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$fixture_entries = scandir( $path );
		foreach ( $fixture_entries ? $fixture_entries : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child = $path . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			is_dir( $child ) && ! is_link( $child ) ? $this->remove( $child ) : unlink( $child );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		rmdir( $path );
	}
}
