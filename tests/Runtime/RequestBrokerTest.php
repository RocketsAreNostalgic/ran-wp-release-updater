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
		foreach ( array( 'bootstrap.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
			$source = (string) file_get_contents( $legacy . '/' . $file );
			foreach ( 4 === $legacy_protocol ? $names : array() as $snake => $camel ) {
				$source = str_replace( array( 'function ' . $snake . '(', '->' . $snake . '(', "'" . $snake . "'" ), array( 'function ' . $camel . '(', '->' . $camel . '(', "'" . $camel . "'" ), $source );
			}
			$source = str_replace( array( 'array( 6, 7, 8, 9, 10, 11 )', 'array( 5, 6, 7, 8, 9, 10, 11 )' ), 'array( ' . $legacy_protocol . ' )', $source );
			// Keep diagnostic wire keys unchanged while changing the interface generation.
			$source = str_replace( "'protocolVersion'", "'protocol_version'", $source );
			$source = 4 === $legacy_protocol ? str_replace( "array( \$ran_wp_release_updater_broker, 'protocol_version' )", "array( \$ran_wp_release_updater_broker, 'protocolVersion' )", $source ) : $source;
			$source = preg_replace( '/(runtime_protocol|protocol_version)(\x27\s*=>\s*)11\b/', '$1${2}' . $legacy_protocol, $source );
			self::assertIsString( $source );
			$source = str_replace( array( 'return 11;', '11 !==', '11 ===' ), array( 'return ' . $legacy_protocol . ';', $legacy_protocol . ' !==', $legacy_protocol . ' ===' ), $source );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $legacy . '/' . $file, $source );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$manifest                     = json_decode( (string) file_get_contents( $legacy . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['runtime_protocol'] = $legacy_protocol;
		$manifest['package_revision'] = $this->identity( $legacy );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		file_put_contents( $legacy . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		foreach ( array( array( $legacy, $current ), array( $current, $legacy ) ) as $order ) {
			$result = $this->probe(
				'$first=require $data["first"]."/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $before=$broker->diagnostics(); $second=require $data["second"]."/bootstrap.php"; $handle=$second->plugin("github","/missing.php","acme/example","123"); $handle->register(); echo json_encode(array("same"=>$broker===($GLOBALS["ran_wp_release_updater_v1_broker"]??null),"before"=>$before,"after"=>$broker->diagnostics(),"second"=>$second->diagnostics(),"status"=>$handle->status()));',
				array(
					'first'  => $order[0],
					'second' => $order[1],
				)
			);
			self::assertSame( 1, $result['before']['candidate_count'] );
			if ( 4 !== $legacy_protocol ) {
				self::assertSame( 'conflict', $result['after']['state'] );
			} else {
				self::assertTrue( $result['same'] );
			}
			self::assertSame( 'conflict', $result['second']['state'] );
			self::assertSame( 'protocol_conflict_inactive', $result['status']['code'] );
		}
	}

	/** @return list<array{int}> */
	public static function legacy_protocols(): array {
		return array( array( 4 ), array( 5 ), array( 6 ), array( 7 ) ); }

	public function test_activate_rejects_legacy_runtime_protocol_below_11_and_bootstrap_refuses_non_11_copy(): void {
		$copy   = $this->copy( 'strict-protocol', '0.1.0-beta.2', 'a' );
		$result = $this->probe(
			'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $activation=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>6,"wordpress_version"=>"6.8.0")); echo json_encode(array("loaded"=>$activation["loaded"],"state"=>$activation["state"],"codes"=>array_column($activation["diagnostics"],"code")));',
			array( 'copy' => $copy )
		);
		self::assertFalse( $result['loaded'] );
		self::assertSame( 'inactive', $result['state'] );
		self::assertSame( array( 'runtime_environment_invalid' ), $result['codes'] );

		$bad_copy = $this->copy( 'non-11-manifest', '0.1.0-beta.2', 'b' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local manifest bytes for isolated protocol-enforcement fixture.
		$manifest                     = json_decode( (string) file_get_contents( $bad_copy . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['runtime_protocol'] = 6;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact manifest bytes for isolated protocol-enforcement fixture.
		file_put_contents( $bad_copy . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		$boot = $this->probe(
			'$registrar=require $data["copy"] . "/bootstrap.php"; echo json_encode(array("broker_set"=>isset($GLOBALS["ran_wp_release_updater_v1_broker"]),"state"=>$registrar->diagnostics()["state"],"codes"=>array_column($registrar->diagnostics()["diagnostics"],"code")));',
			array( 'copy' => $bad_copy )
		);
		self::assertFalse( $boot['broker_set'] );
		self::assertSame( 'conflict', $boot['state'] );
		self::assertSame( array( 'protocol_conflict_inactive' ), $boot['codes'] );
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
		$broker      = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( activation_boundary_missed: false, selected_runtime_state: null );
		$method      = new \ReflectionMethod( $broker, 'declaration_code' );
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
			self::assertNull( $method->invoke( $broker, $declaration ), $path );
		}

		foreach ( array( 'relative/example.php', 'C:relative/example.php', '/plugins/example.php/', 'C:/plugins/example.php/', '//server', '//server/', '///server/share/example.php', '//server//share/example.php', '//server/share//example.php', '//server/share/example.php/', '//server/./example.php', '//server/share/../example.php', "//server/share/plugins/\x00example.php", 'C://plugins/example.php', 'C:/plugins/../example.php', '/plugins//example.php' ) as $path ) {
			$declaration['installed_file'] = $path;
			self::assertSame( 'installed_file_invalid', $method->invoke( $broker, $declaration ), $path );
		}
	}

	public function test_different_physical_copies_use_one_broker_and_load_only_the_highest_compatible_runtime(): void {
		$old = $this->copy( 'old', '0.1.0-beta.1', 'a' );
		$new = $this->copy( 'new', '0.1.0-beta.2', 'b' );
		foreach ( array( array( $old, $new ), array( $new, $old ) ) as $order ) {
			$result = $this->probe(
				'require $data["first"] . "/bootstrap.php"; require $data["second"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("protocol"=>$broker->protocol_version(),"result"=>$result,"marker"=>file_get_contents($data["marker"])));',
				array(
					'first'  => $order[0],
					'second' => $order[1],
					'marker' => $this->parent . '/selected.txt',
				)
			);
			self::assertSame( 11, $result['protocol'] );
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
				'foreach ($data["copies"] as $copy) require $copy . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $activation=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("activation"=>$activation,"candidates"=>$broker->diagnostics()["candidate_count"],"marker"=>file_get_contents($data["marker"])));',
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
			'foreach ($data["copies"] as $copy) require $copy . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("result"=>$result,"diagnostics"=>$broker->diagnostics(),"marker"=>file_get_contents($data["marker"])));',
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
			'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"7.0")); echo json_encode(array("result"=>$result,"marker"=>file_exists($data["marker"])));',
			array(
				'copy'   => $copy,
				'marker' => $this->parent . '/selected.txt',
			)
		);

		self::assertTrue( $result['result']['loaded'] );
		self::assertSame( array(), $result['result']['diagnostics'] );
		self::assertTrue( $result['marker'] );
	}

	public function test_equal_version_different_revision_fails_closed_without_loading_either_runtime(): void {
		$left  = $this->copy( 'left', '0.1.0-beta.2', 'a' );
		$right = $this->copy( 'right', '0.1.0-beta.2', 'b' );
		foreach ( array( array( $left, $right ), array( $right, $left ) ) as $order ) {
			$result = $this->probe(
				'require $data["first"] . "/bootstrap.php"; require $data["second"] . "/bootstrap.php"; $result=$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("result"=>$result,"marker"=>file_exists($data["marker"])));',
				array(
					'first'  => $order[0],
					'second' => $order[1],
					'marker' => $this->parent . '/selected.txt',
				)
			);
			self::assertFalse( $result['result']['loaded'] );
			self::assertSame( array( 'runtime_selection_inactive' ), array_column( $result['result']['diagnostics'], 'code' ) );
			self::assertFalse( $result['marker'] );
		}
	}

	public function test_invalid_and_late_copies_remain_passive_and_one_shot(): void {
		$copy    = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$invalid = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $duplicate=$broker->register_candidate($data["copy"] . "/runtime-copy.json"); $bad=$broker->register_candidate($data["copy"] . "/wrong.json"); $first=$broker->activate(array("php_version"=>"8.0.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $late=$broker->register_candidate($data["copy"] . "/runtime-copy.json"); $second=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("duplicate"=>$duplicate,"bad"=>$bad,"late"=>$late,"first"=>$first,"second"=>$second));', array( 'copy' => $copy ) );
		self::assertTrue( $invalid['duplicate'] );
		self::assertFalse( $invalid['bad'] );
		self::assertFalse( $invalid['late'] );
		self::assertFalse( $invalid['first']['loaded'] );
		self::assertContains( 'runtime_selection_inactive', array_column( $invalid['first']['diagnostics'], 'code' ) );
		self::assertContains( 'runtime_selection_inactive', array_column( $invalid['second']['diagnostics'], 'code' ) );
	}

	public function test_diagnostics_are_bounded_for_repeated_invalid_and_late_registrations(): void {
		$copy   = $this->copy( 'copy', '0.1.0-beta.2', 'a' );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; for ($index=0; $index<17; ++$index) $broker->register_candidate($data["copy"] . "/wrong.json"); $invalid=$broker->diagnostics(); $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); for ($index=0; $index<17; ++$index) $broker->register_candidate($data["copy"] . "/runtime-copy.json"); echo json_encode(array("invalid"=>$invalid,"late"=>$broker->diagnostics()));', array( 'copy' => $copy ) );
		self::assertCount( 16, $result['invalid']['diagnostics'] );
		self::assertSame( array( 'candidate_invalid' ), array_values( array_unique( array_column( $result['invalid']['diagnostics'], 'code' ) ) ) );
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
namespace { $GLOBALS['ran_wp_release_updater_v1_broker'] = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(); }
PHP
		);
		$result = $this->probe(
			'require $data["foreign"] . "/bootstrap.php"; $foreign=$GLOBALS["ran_wp_release_updater_v1_broker"]; $registrar=require $data["copy"] . "/bootstrap.php"; $handle=$registrar->plugin("github","/missing.php","acme/example","123"); $handle->register(); echo json_encode(array("unchanged"=>$foreign===$GLOBALS["ran_wp_release_updater_v1_broker"],"protocol"=>$registrar->diagnostics()["protocol_version"],"state"=>$registrar->diagnostics()["state"],"code"=>$handle->status()["code"]));',
			array(
				'copy'    => $copy,
				'foreign' => $foreign,
			)
		);
		self::assertTrue( $result['unchanged'] );
		self::assertSame( 11, $result['protocol'] );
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

		$foreign_file = $this->parent . '/foreign-handoff.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $foreign_file, "<?php class P0ForeignHandoff { public function boot(array \$environment, array \$submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$submission): array { return array(); } }\n" );
		$foreign = $this->copy( 'foreign-handoff', '0.1.0-beta.2', 'c' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$this->replace_runtime( $foreign, "<?php\nrequire_once " . var_export( $foreign_file, true ) . ";\nreturn new P0ForeignHandoff();\n" );
		$wrong_origin = $this->activate( $foreign );
		self::assertFalse( $wrong_origin['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $wrong_origin['code'] );
	}

	public function test_wrong_origin_target_handle_during_boot_invalidates_the_handoff(): void {
		$foreign_file = $this->parent . '/foreign-target.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $foreign_file, "<?php class P0ForeignTarget { public function status(): array { return array(); } public function diagnostics(): array { return array(); } public function refresh(): bool { return true; } }\n" );
		$copy = $this->copy( 'foreign-target', '0.1.0-beta.2', 'a' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$this->replace_runtime( $copy, "<?php\nrequire_once " . var_export( $foreign_file, true ) . ";\nreturn new class { public function boot(array \$environment, array \$submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$submission): array => array('submission_id'=>\$submission['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>new P0ForeignTarget()), \$submissions)); } public function register_target(array \$submission): array { return array('submission_id'=>\$submission['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>new P0ForeignTarget()); } };\n" );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode($broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")));', array( 'copy' => $copy ) );
		self::assertFalse( $result['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['code'] );
	}

	public function test_inherited_extra_methods_and_magic_calls_are_rejected(): void {
		foreach ( array(
			'inherited' => 'class P0BaseTarget { public function extra(): void {} } class P0Target extends P0BaseTarget { public function status(): array { $GLOBALS["ran_test_target_called"] = true; return array(); } public function diagnostics(): array { return array(); } public function refresh(): bool { return true; } }',
			'magic'     => 'class P0Target { public function status(): array { $GLOBALS["ran_test_target_called"] = true; return array(); } public function diagnostics(): array { return array(); } public function refresh(): bool { return true; } public function __call(string $name, array $arguments): mixed { return null; } }',
		) as $mode => $target ) {
			$copy = $this->copy( 'reject-' . $mode, '0.1.0-beta.2', substr( $mode, 0, 1 ) );
			$this->replace_runtime( $copy, "<?php\n" . $target . "\nreturn new class { public function boot(array \$environment, array \$submissions): array { \$GLOBALS['ran_test_target_checked'] = true; return array('accepted' => true, 'code' => 'runtime_active', 'results' => array_map(static fn(array \$submission): array => array('submission_id' => \$submission['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => str_repeat('a', 64), 'target_handle' => new P0Target()), \$submissions)); } public function register_target(array \$submission): array { return array('submission_id' => \$submission['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => str_repeat('a', 64), 'target_handle' => new P0Target()); } public function release_source(array \$declaration): array { return array(); } };\n" );
			$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); $result=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $result["booted"]=$GLOBALS["ran_test_target_checked"]??false; $result["target_called"]=$GLOBALS["ran_test_target_called"]??false; echo json_encode($result);', array( 'copy' => $copy ) );
			self::assertTrue( $result['booted'], $mode );
			self::assertFalse( $result['target_called'], $mode );
			self::assertFalse( $result['loaded'], $mode );
			self::assertSame( 'runtime_handoff_invalid', $result['code'], $mode );
		}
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
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'provider_unavailable', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode($broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)));', array( 'copy' => $copy ) );
		self::assertTrue( $result['accepted'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['code'] );
	}

	public function test_selected_runtime_handoff_rejects_broker_liveness_changes(): void {
		foreach ( array( 'replacement', 'protocol' ) as $mode ) {
			$result = $this->probe(
				'$broker=new class { public int $protocol=5; public function protocol_version(): int { return $this->protocol; } }; $GLOBALS["ran_wp_release_updater_v1_broker"]=$broker; $handoff=require $data["runtime"]; if ("replacement"===$data["mode"]) $GLOBALS["ran_wp_release_updater_v1_broker"]=new stdClass(); if ("protocol"===$data["mode"]) $broker->protocol=1; try { $handoff->boot(array(),array()); echo json_encode(array("failed"=>false)); } catch (Throwable) { echo json_encode(array("failed"=>true)); }',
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
		$this->replace_runtime( $copy, "<?php\nreturn new class { public function boot(array \$environment,array \$submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$submission): array { return array(); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); } };\n" );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $active=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); $status=$broker->target_status($registered["submission_id"]); $again=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); echo json_encode(array("active"=>$active,"registered"=>$registered,"status"=>$status,"again"=>$again));', array( 'copy' => $copy ) );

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
		return array('accepted' => false, 'code' => 'provider_unavailable', 'source_handle' => null);
	}
};
PHP
		);
		$result = $this->probe(
			<<<'PHP'
require $data['copy'] . '/bootstrap.php';
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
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
	'runtime_protocol' => 11,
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
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'provider_unavailable', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode(array("registered"=>$registered,"status"=>$broker->target_status($registered["submission_id"]),"diagnostics"=>$broker->target_diagnostics($registered["submission_id"])));', array( 'copy' => $copy ) );

		self::assertTrue( $result['registered']['accepted'] );
		self::assertSame( 'runtime_liveness_lost', $result['status']['native']['failure_code'] );
		self::assertSame( array( 'runtime_liveness_lost' ), array_column( $result['diagnostics']['diagnostics'], 'code' ) );
	}

	public function test_projects_descriptor_admission_refusals_and_rejects_unknown_codes(): void {
		$copy = $this->copy( 'descriptor-refusal', '0.1.0-beta.2', 'a' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array {
		$handle = new class {
			public function status(): array { return array('state' => 'active', 'declaration_accepted' => true, 'hooks_registered' => true, 'code' => 'target_active', 'native' => array('candidate_header_version' => null, 'candidate_tag' => null, 'candidate_validation_code' => $GLOBALS['fixture_candidate_code'], 'candidate_version' => null, 'failure_code' => $GLOBALS['fixture_failure_code'], 'installed_version' => null, 'last_check' => null, 'offered_release_identity' => null, 'offered_version' => null, 'relationship' => null, 'last_native_outcome' => null)); }
			public function diagnostics(): array { return array('state' => 'active', 'diagnostics' => array(array('code' => $GLOBALS['fixture_failure_code']))); }
			public function refresh(): bool { return true; }
		};
		return array('submission_id' => $submission['submission_id'], 'accepted' => true, 'code' => 'target_active', 'target_key' => str_repeat('a', 64), 'target_handle' => $handle);
	}
	public function boot(array $environment, array $submissions): array { return array('accepted' => true, 'code' => 'runtime_active', 'results' => array_map(fn(array $submission): array => $this->result($submission), $submissions)); }
	public function register_target(array $submission): array { return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'provider_unavailable', 'source_handle' => null); }
};
PHP
		);
		foreach ( array( 'valid', 'unknown_candidate', 'unknown_failure' ) as $mode ) {
			$result = $this->probe(
				'$GLOBALS["fixture_candidate_code"]="unknown_candidate"===$data["mode"] ? "unknown_code" : "candidate_admission_rejected"; $GLOBALS["fixture_failure_code"]="unknown_failure"===$data["mode"] ? "unknown_code" : "descriptor_admission_rejected"; require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode(array("registered"=>$registered,"status"=>$broker->target_status($registered["submission_id"]),"diagnostics"=>$broker->target_diagnostics($registered["submission_id"])));',
				array(
					'copy' => $copy,
					'mode' => $mode,
				)
			);

			if ( 'valid' === $mode ) {
				self::assertTrue( $result['registered']['accepted'] );
				self::assertSame( 'candidate_admission_rejected', $result['status']['native']['candidate_validation_code'] );
				self::assertSame( 'descriptor_admission_rejected', $result['status']['native']['failure_code'] );
				self::assertSame( array( 'descriptor_admission_rejected' ), array_column( $result['diagnostics']['diagnostics'], 'code' ) );
			} else {
				self::assertFalse( $result['registered']['accepted'] );
				self::assertSame( 'runtime_handoff_invalid', $result['status']['code'] );
			}
		}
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
	public function release_source(array $declaration): array { unset($declaration); return array('accepted' => false, 'code' => 'provider_unavailable', 'source_handle' => null); }
};
PHP
		);
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $active=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $registered=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); echo json_encode(array("active"=>$active,"registered"=>$registered));', array( 'copy' => $copy ) );
		self::assertTrue( $result['active']['loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['registered']['code'] );
	}

	public function test_release_source_rejects_unknown_operational_outcome_from_the_current_handoff(): void {
		$copy = $this->copy( 'unknown-release-outcome', '0.1.0-beta.2', 'a' );
		$this->replace_runtime( $copy, "<?php\nreturn new class { public function boot(array \$environment,array \$submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$submission): array { return array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'future_release_outcome','source_handle'=>null); } };\n" );
		$result = $this->probe( 'require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $source=$broker->release_source(array("provider_code"=>"github","target_type"=>"plugin","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null)); echo json_encode(array("source"=>$source,"diagnostics"=>$broker->diagnostics()));', array( 'copy' => $copy ) );

		self::assertSame(
			array(
				'accepted'      => false,
				'code'          => 'runtime_unavailable',
				'source_handle' => null,
			),
			$result['source']
		);
		self::assertSame( 'inactive', $result['diagnostics']['state'] );
		self::assertContains( 'runtime_handoff_invalid', array_column( $result['diagnostics']['diagnostics'], 'code' ) );
	}

	#[\PHPUnit\Framework\Attributes\Test]
	public function test_same_protocol_additive_diagnostic_reaches_the_validator_then_fails_closed(): void {
		$copy = $this->copy( 'unknown-current-diagnostic', '0.1.0-beta.2', 'a' );
		$this->replace_runtime(
			$copy,
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array {
		$handle = new class {
			public function status(): array { return array('state'=>'active','declaration_accepted'=>true,'hooks_registered'=>true,'code'=>'target_active','native'=>array('candidate_header_version'=>null,'candidate_tag'=>null,'candidate_validation_code'=>null,'candidate_version'=>null,'failure_code'=>null,'installed_version'=>null,'last_check'=>null,'offered_release_identity'=>null,'offered_version'=>null,'relationship'=>null,'last_native_outcome'=>null)); }
			public function diagnostics(): array { ++$GLOBALS['p03_additive_diagnostic_reads']; return array('state'=>'active','diagnostics'=>array(array('code'=>'future_additive_diagnostic'))); }
			public function refresh(): bool { return true; }
		};
		return array('submission_id'=>$submission['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>$handle);
	}
	public function boot(array $environment,array $submissions): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(fn(array $submission): array=>$this->result($submission),$submissions)); }
	public function register_target(array $submission): array { return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); }
};
PHP
		);
		$result = $this->probe( '$GLOBALS["p03_additive_diagnostic_reads"]=0; require $data["copy"] . "/bootstrap.php"; $broker=$GLOBALS["ran_wp_release_updater_v1_broker"]; $queued=$broker->register_target(array("target_type"=>"plugin","installed_file"=>"/registered.php","provider_code"=>"github","repository_locator"=>"acme/example","repository_identity"=>"123","channel"=>"stable","update_policy"=>"manual","credential_resolver"=>null,"maximum_artifact_bytes"=>52428800,"operation_guard"=>null,"native_mutation_begin"=>null,"native_mutation_complete"=>null,"descriptor_admission"=>null)); $activation=$broker->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")); $diagnostics=$broker->diagnostics(); echo json_encode(array("queued"=>$queued["accepted"],"activation_loaded"=>$activation["loaded"],"activation_code"=>$activation["code"],"state"=>$diagnostics["state"],"codes"=>array_column($diagnostics["diagnostics"],"code"),"reads"=>$GLOBALS["p03_additive_diagnostic_reads"]));', array( 'copy' => $copy ) );

		self::assertTrue( $result['queued'] );
		self::assertSame( 1, $result['reads'] );
		self::assertFalse( $result['activation_loaded'] );
		self::assertSame( 'runtime_handoff_invalid', $result['activation_code'] );
		self::assertSame( 'inactive', $result['state'] );
		self::assertContains( 'runtime_handoff_invalid', $result['codes'] );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root . '/src/Dependency', 0700, true );
		foreach ( array( 'bootstrap.php', 'src/Dependency/RuntimeVersion.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', "<?php\n// " . $revision . "\nfile_put_contents('" . addslashes( $this->parent . '/selected.txt' ) . "', basename(__DIR__));\nreturn new class { public function boot(array \$environment,array \$submissions): array { unset( \$environment ); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$submission): array => array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null), \$submissions)); } public function register_target(array \$submission): array { return array('submission_id'=>\$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$declaration): array { unset(\$declaration); return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); } };\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_revision' => $this->identity( $root ),
					'package_version'  => $version,
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 11,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $root;
	}

	/** Replace a copied runtime and bind its manifest to its new production bytes. */
	private function replace_runtime( string $root, string $source ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', $source );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$copy                     = json_decode( (string) file_get_contents( $root . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$copy['package_revision'] = $this->identity( $root );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		file_put_contents( $root . '/runtime-copy.json', json_encode( $copy, JSON_THROW_ON_ERROR ) );
	}

	/** @return array<string,mixed> */
	private function activate( string $copy ): array {
		return $this->probe( 'require $data["copy"] . "/bootstrap.php"; echo json_encode($GLOBALS["ran_wp_release_updater_v1_broker"]->activate(array("php_version"=>"8.2.0","runtime_protocol"=>11,"wordpress_version"=>"6.8.0")));', array( 'copy' => $copy ) );
	}

	private function identity( string $root ): string {
		$files    = array( 'bootstrap.php', 'runtime.php' );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		$payload = '';
		foreach ( $files as $file ) {
			$payload .= $file . "\0" . hash_file( 'sha256', $root . '/' . $file ) . "\n";
		}

		return hash( 'sha256', $payload );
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
