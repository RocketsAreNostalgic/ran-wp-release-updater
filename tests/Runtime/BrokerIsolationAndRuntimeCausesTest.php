<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Verifies per-target fault containment (#163) and additive protocol-12 runtime failure causes (#169).
 */
final class BrokerIsolationAndRuntimeCausesTest extends TestCase {

	private string $parent;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->parent = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/broker-isolation-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated fixture root for subprocess broker tests.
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

		$result = $this->probe(
			<<<'PHP'
$events = array();
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
		throw new RuntimeException( 'Observer error must be suppressed.' );
	}
}
$GLOBALS['captured_events'] = array();
$GLOBALS['fault_mode']      = $data['mode'];
$registrar                  = require $data['copy'] . '/bootstrap.php';
$broker                     = $GLOBALS['ran_wp_release_updater_v1_broker'];
$healthy                    = $registrar->plugin( 'github', '/healthy.php', 'acme/healthy', '100' );
$healthy->register();
if ( 'register_throws' !== $data['mode'] ) {
	$broken    = $registrar->plugin( 'github', '/broken.php', 'acme/broken', '200' );
	$duplicate = $registrar->plugin( 'github', '/broken.php', 'acme/broken', '200' );
	$broken->register();
	$duplicate->register();
}
$activation = $broker->activate(
	array(
		'php_version'       => '8.2.0',
		'runtime_protocol'  => 12,
		'wordpress_version' => '6.8.0',
	)
);
if ( 'register_throws' === $data['mode'] ) {
	$broken     = $registrar->plugin( 'github', '/broken.php', 'acme/broken', '200' );
	$duplicate  = null;
	$reg_result = $broken->register();
} else {
	$reg_result = true;
}
$GLOBALS['trigger_fault'] = true;
$refresh_broken           = null;
if ( in_array( $data['mode'], array( 'status_throws', 'status_throws_anonymous', 'status_invalid' ), true ) ) {
	$broken_status = $broken->status();
	$broken_diag   = $broken->diagnostics();
} elseif ( in_array( $data['mode'], array( 'diagnostics_throws', 'diagnostics_invalid' ), true ) ) {
	$broken_diag   = $broken->diagnostics();
	$broken_status = $broken->status();
} elseif ( in_array( $data['mode'], array( 'refresh_throws', 'refresh_invalid' ), true ) ) {
	$refresh_broken = $broken->refresh();
	$broken_status  = $broken->status();
	$broken_diag    = $broken->diagnostics();
} else {
	$broken_status = $broken->status();
	$broken_diag   = $broken->diagnostics();
}
echo json_encode(
	array(
		'activation'       => $activation,
		'reg_result'       => $reg_result,
		'refresh_broken'   => $refresh_broken,
		'broken_status'    => $broken_status,
		'broken_diag'      => $broken_diag,
		'duplicate_status' => is_object( $duplicate ) ? $duplicate->status() : null,
		'healthy_status'   => $healthy->status(),
		'healthy_diag'     => $healthy->diagnostics(),
		'healthy_refresh'  => $healthy->refresh(),
		'broker'           => $broker->diagnostics(),
		'events'           => $GLOBALS['captured_events'],
	)
);
PHP,
			array(
				'copy' => $copy,
				'mode' => $mode,
			)
		);

		self::assertTrue( $result['activation']['loaded'], $mode );
		self::assertSame( 'active', $result['broker']['state'], $mode );
		self::assertSame( array(), $result['broker']['diagnostics'], $mode );
		self::assertSame( 'active', $result['healthy_status']['state'], $mode );
		self::assertSame( 'target_active', $result['healthy_status']['code'], $mode );
		self::assertSame( 'active', $result['healthy_diag']['state'], $mode );
		self::assertTrue( $result['healthy_refresh'], $mode );

		self::assertSame( 'inactive', $result['broken_status']['state'], $mode );
		self::assertSame( $expected_accepted, $result['broken_status']['declaration_accepted'], $mode );
		self::assertSame( 'runtime_handoff_invalid', $result['broken_status']['code'], $mode );
		self::assertSame( array( 'state', 'declaration_accepted', 'hooks_registered', 'code', 'native' ), array_keys( $result['broken_status'] ), $mode );
		self::assertSame(
			array(
				'state'       => 'inactive',
				'diagnostics' => array(
					array( 'code' => 'runtime_handoff_invalid' ),
					array( 'code' => $expected_reason ),
				),
			),
			$result['broken_diag'],
			$mode
		);
		if ( is_array( $result['duplicate_status'] ) ) {
			self::assertSame( 'inactive', $result['duplicate_status']['state'], $mode );
			self::assertSame( 'runtime_handoff_invalid', $result['duplicate_status']['code'], $mode );
		}
		if ( in_array( $mode, array( 'refresh_throws', 'refresh_invalid' ), true ) ) {
			self::assertFalse( $result['refresh_broken'], $mode );
		}

		self::assertNotEmpty( $result['events'], $mode );
		$event = $result['events'][0];
		self::assertSame( array( 'stage', 'code', 'reason', 'detail', 'target_type', 'submission_id' ), array_keys( $event ), $mode );
		self::assertSame( $expected_stage, $event['stage'], $mode );
		self::assertSame( 'runtime_handoff_invalid', $event['code'], $mode );
		self::assertSame( $expected_reason, $event['reason'], $mode );
		self::assertSame( $expected_detail, $event['detail'], $mode );
		self::assertSame( 'plugin', $event['target_type'], $mode );
		self::assertIsInt( $event['submission_id'], $mode );
		// Ensure secrets in the thrown message never leak.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize event payload strictly to verify redaction across every key.
		$serialized = json_encode( $event, JSON_THROW_ON_ERROR );
		self::assertStringNotContainsString( 'ghp_', $serialized, $mode );
		self::assertStringNotContainsString( '/var/www/', $serialized, $mode );
		self::assertStringNotContainsString( '<script>', $serialized, $mode );
	}

	/** @return array<string,array{string,string,string}> */
	public static function ownership_violation_cases(): array {
		return array(
			'foreign handle swapped post-activation' => array( 'foreign_handle_swap', 'runtime_handoff_invalid', 'target_handle_ownership_invalid' ),
			'wrong-origin target handle on boot'     => array( 'foreign_handle_boot', 'runtime_handoff_invalid', 'target_handle_ownership_invalid' ),
			'extra public method on target handle'   => array( 'extra_method_boot', 'runtime_handoff_invalid', 'target_handle_abi_invalid' ),
			'broker global replaced mid-request'     => array( 'broker_replaced', 'protocol_conflict_inactive', 'broker_replaced' ),
		);
	}

	#[DataProvider( 'ownership_violation_cases' )]
	public function test_genuine_ownership_or_protocol_violation_still_disables_the_entire_runtime(
		string $mode,
		string $expected_code,
		string $expected_reason
	): void {
		$copy         = $this->copy( 'ownership-' . $mode );
		$foreign_file = $this->parent . '/foreign-' . $mode . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create an out-of-root handle class for ownership-violation tests.
		file_put_contents( $foreign_file, "<?php\nfinal class RanForeignTargetHandle { public function status(): array { return array(); } public function diagnostics(): array { return array(); } public function refresh(): bool { return true; } }\n" );

		if ( 'foreign_handle_boot' === $mode ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inject isolated fixture path into synthetic runtime.
			$this->replace_runtime( $copy, "<?php\nrequire_once " . var_export( $foreign_file, true ) . ";\nreturn new class { public function boot(array \$e, array \$s): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$v): array => array('submission_id'=>\$v['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>new RanForeignTargetHandle()), \$s)); } public function register_target(array \$s): array { return array(); } public function release_source(array \$d): array { return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); } };\n" );
		} elseif ( 'extra_method_boot' === $mode ) {
			$this->replace_runtime( $copy, "<?php\nfinal class RanExtraMethodHandle { public function status(): array { return array(); } public function diagnostics(): array { return array(); } public function refresh(): bool { return true; } public function leak(): void {} }\nreturn new class { public function boot(array \$e, array \$s): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(static fn(array \$v): array => array('submission_id'=>\$v['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>new RanExtraMethodHandle()), \$s)); } public function register_target(array \$s): array { return array(); } public function release_source(array \$d): array { return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); } };\n" );
		} else {
			$this->replace_runtime( $copy, $this->dual_target_runtime() );
		}

		$result = $this->probe(
			<<<'PHP'
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
$GLOBALS['captured_events'] = array();
$GLOBALS['fault_mode']      = 'none';
$registrar                  = require $data['copy'] . '/bootstrap.php';
$broker                     = $GLOBALS['ran_wp_release_updater_v1_broker'];
$first                      = $registrar->plugin( 'github', '/healthy.php', 'acme/healthy', '100' );
$second                     = $registrar->plugin( 'github', '/broken.php', 'acme/broken', '200' );
$first->register();
$second->register();
$broker->activate(
	array(
		'php_version'       => '8.2.0',
		'runtime_protocol'  => 12,
		'wordpress_version' => '6.8.0',
	)
);
if ( 'foreign_handle_swap' === $data['mode'] ) {
	require_once $data['foreign'];
	$prop        = new ReflectionProperty( $broker, 'submissions' );
	$submissions = $prop->getValue( $broker );
	$submissions[2]['handle'] = new RanForeignTargetHandle();
	$prop->setValue( $broker, $submissions );
	$second->status();
} elseif ( 'broker_replaced' === $data['mode'] ) {
	$GLOBALS['ran_wp_release_updater_v1_broker'] = new stdClass();
	$second->status();
}
echo json_encode(
	array(
		'broker' => $broker->diagnostics(),
		'first'  => $first->status(),
		'second' => $second->status(),
		'events' => $GLOBALS['captured_events'],
	)
);
PHP,
			array(
				'copy'    => $copy,
				'foreign' => $foreign_file,
				'mode'    => $mode,
			)
		);

		self::assertContains( $result['broker']['state'], array( 'inactive', 'conflict' ), $mode );
		self::assertSame( 'inactive', $result['first']['state'], $mode );
		self::assertSame( $expected_code, $result['first']['code'], $mode );
		self::assertSame( 'inactive', $result['second']['state'], $mode );
		self::assertSame( $expected_code, $result['second']['code'], $mode );
		self::assertContains( $expected_reason, array_column( $result['events'], 'reason' ), $mode );
	}

	/** @return array<string,array{string,string,?string}> */
	public static function candidate_failure_cases(): array {
		return array(
			'wrong filename'      => array( 'wrong_filename', 'candidate_filename_invalid', null ),
			'missing file'        => array( 'missing', 'candidate_unreadable', null ),
			'symlinked manifest'  => array( 'symlink_manifest', 'symlink_in_runtime', null ),
			'invalid json'        => array( 'bad_json', 'manifest_json_invalid', null ),
			'bad manifest keys'   => array( 'bad_keys', 'manifest_keys_invalid', null ),
			'bad revision format' => array( 'bad_revision', 'package_revision_invalid', null ),
			'wrong runtime file'  => array( 'bad_runtime_file', 'runtime_file_invalid', null ),
			'protocol mismatch'   => array( 'bad_protocol', 'runtime_protocol_mismatch', 'protocol 11, expected 12' ),
			'bad package version' => array( 'bad_version', 'manifest_version_invalid', 'package_version' ),
			'symlinked src dir'   => array( 'symlink_src', 'symlink_in_runtime', null ),
			'missing runtime.php' => array( 'missing_runtime', 'candidate_files_missing', null ),
		);
	}

	#[DataProvider( 'candidate_failure_cases' )]
	public function test_candidate_registration_reports_distinct_closed_causes( string $scenario, string $expected_reason, ?string $expected_detail ): void {
		$valid   = $this->copy( 'valid-cand-' . $scenario );
		$target  = $this->copy( 'bad-cand-' . $scenario );
		$outside = $this->parent . '/outside-' . $scenario;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an external symlink destination for candidate validation tests.
		mkdir( $outside, 0700, true );
		$path = $target . '/runtime-copy.json';

		if ( 'wrong_filename' === $scenario ) {
			$path = $target . '/other.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a non-canonical candidate filename fixture.
			file_put_contents( $path, '{}' );
		} elseif ( 'missing' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove manifest to test unreadable candidate reason.
			unlink( $path );
		} elseif ( 'symlink_manifest' === $scenario ) {
			copy( $path, $outside . '/runtime-copy.json' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace manifest with a symlink.
			unlink( $path );
			if ( ! symlink( $outside . '/runtime-copy.json', $path ) ) {
				self::markTestSkipped( 'Symlinks unavailable.' );
			}
		} elseif ( 'bad_json' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed JSON fixture.
			file_put_contents( $path, '{' );
		} elseif ( 'bad_keys' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write manifest with incomplete keys.
			file_put_contents( $path, '{"package_version":"1.0.0"}' );
		} elseif ( 'bad_revision' === $scenario ) {
			$this->patch_manifest( $path, array( 'package_revision' => 'not-a-sha256' ) );
		} elseif ( 'bad_runtime_file' === $scenario ) {
			$this->patch_manifest( $path, array( 'runtime_file' => 'other.php' ) );
		} elseif ( 'bad_protocol' === $scenario ) {
			$this->patch_manifest( $path, array( 'runtime_protocol' => 11 ) );
		} elseif ( 'bad_version' === $scenario ) {
			$this->patch_manifest( $path, array( 'package_version' => 'not-semver' ) );
		} elseif ( 'symlink_src' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move src outside root to replace with a symlink.
			rename( $target . '/src', $outside . '/src' );
			if ( ! symlink( $outside . '/src', $target . '/src' ) ) {
				self::markTestSkipped( 'Symlinks unavailable.' );
			}
		} elseif ( 'missing_runtime' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove runtime.php to test missing files reason.
			unlink( $target . '/runtime.php' );
		}

		$result = $this->probe(
			<<<'PHP'
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
$GLOBALS['captured_events'] = array();
require $data['valid'] . '/bootstrap.php';
$broker   = $GLOBALS['ran_wp_release_updater_v1_broker'];
$accepted = $broker->register_candidate( $data['path'] );
echo json_encode(
	array(
		'accepted'    => $accepted,
		'diagnostics' => $broker->diagnostics()['diagnostics'],
		'events'      => $GLOBALS['captured_events'],
	)
);
PHP,
			array(
				'valid' => $valid,
				'path'  => $path,
			)
		);

		self::assertFalse( $result['accepted'], $scenario );
		self::assertSame( array( array( 'code' => 'candidate_invalid' ) ), $result['diagnostics'], $scenario );
		self::assertCount( 1, $result['events'], $scenario );
		self::assertSame( 'candidate_registration', $result['events'][0]['stage'], $scenario );
		self::assertSame( 'candidate_invalid', $result['events'][0]['code'], $scenario );
		self::assertSame( $expected_reason, $result['events'][0]['reason'], $scenario );
		self::assertSame( $expected_detail, $result['events'][0]['detail'], $scenario );
	}

	/** @return array<string,array{string,string,string,?string}> */
	public static function selection_and_load_cases(): array {
		return array(
			'bad environment keys'  => array( 'env_keys', 'runtime_environment_invalid', 'environment_keys_invalid', null ),
			'env protocol mismatch' => array( 'env_protocol', 'runtime_environment_invalid', 'runtime_protocol_mismatch', 'protocol 11, expected 12' ),
			'bad php version'       => array( 'env_php', 'runtime_environment_invalid', 'php_version_invalid', null ),
			'bad wp version'        => array( 'env_wp', 'runtime_environment_invalid', 'wp_version_invalid', null ),
			'no candidates'         => array( 'no_candidates', 'runtime_selection_inactive', 'no_candidates', null ),
			'php floor unmet'       => array( 'php_floor', 'runtime_selection_inactive', 'php_floor_unmet', 'php 8.1.0, required 8.2.0' ),
			'wp floor unmet'        => array( 'wp_floor', 'runtime_selection_inactive', 'wp_floor_unmet', 'wp 6.4.0, required 6.5.0' ),
			'mixed floors unmet'    => array( 'mixed_floors', 'runtime_selection_inactive', 'environment_floors_unmet', null ),
			'revision conflict'     => array( 'revision_conflict', 'runtime_selection_inactive', 'revision_conflict', 'version 0.1.0-beta.2' ),
			'symbol conflict'       => array( 'symbol_conflict', 'runtime_load_failed', 'symbol_conflict', null ),
			'runtime parse error'   => array( 'parse_error', 'runtime_load_failed', 'runtime_parse_error', 'ParseError' ),
			'runtime fatal error'   => array( 'fatal_error', 'runtime_load_failed', 'runtime_fatal_error', 'TypeError' ),
			'runtime throws'        => array( 'load_throws', 'runtime_load_failed', 'runtime_load_threw', 'RuntimeException' ),
			'symlinked entrypoint'  => array( 'symlink_entry', 'runtime_load_failed', 'symlink_in_runtime', null ),
		);
	}

	#[DataProvider( 'selection_and_load_cases' )]
	public function test_selection_and_runtime_load_report_distinct_closed_causes_without_paths(
		string $scenario,
		string $expected_code,
		string $expected_reason,
		?string $expected_detail
	): void {
		$first  = $this->copy( 'sel-a-' . $scenario, '0.1.0-beta.2', 'a' );
		$second = null;
		$extra  = array( 'first' => $first );

		if ( 'mixed_floors' === $scenario ) {
			$second = $this->copy( 'sel-b-' . $scenario, '0.1.0-beta.3', 'b' );
			$this->patch_manifest( $first . '/runtime-copy.json', array( 'php_floor' => '9.0.0' ) );
			$this->patch_manifest( $second . '/runtime-copy.json', array( 'wordpress_floor' => '9.0.0' ) );
			$extra['second'] = $second;
		} elseif ( 'revision_conflict' === $scenario ) {
			$second          = $this->copy( 'sel-b-' . $scenario, '0.1.0-beta.2', 'b' );
			$extra['second'] = $second;
		} elseif ( 'symbol_conflict' === $scenario ) {
			$full    = $this->full_copy( 'sel-full-' . $scenario );
			$foreign = $this->parent . '/foreign-symbol-' . $scenario;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated duplicate-copy symbol fixture.
			mkdir( $foreign . '/src/Contract', 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preload a conflicting lifecycle interface from a different root.
			file_put_contents( $foreign . '/src/Contract/ReleaseAdapter.php', "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Contract; interface ReleaseAdapter {}\n" );
			$extra['first']   = $full;
			$extra['foreign'] = $foreign . '/src/Contract/ReleaseAdapter.php';
		} elseif ( 'parse_error' === $scenario ) {
			$this->replace_runtime( $first, "<?php\nthis is invalid syntax (\n" );
		} elseif ( 'fatal_error' === $scenario ) {
			$this->replace_runtime( $first, "<?php\nthrow new TypeError('ghp_1234567890abcdef /var/www/secret <script>');\n" );
		} elseif ( 'load_throws' === $scenario ) {
			$this->replace_runtime( $first, "<?php\nthrow new RuntimeException('https://user:pass@example.com/secret?sig=abc');\n" );
		} elseif ( 'symlink_entry' === $scenario ) {
			$outside = $this->parent . '/outside-entry-' . $scenario;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create external symlink target for entrypoint swap test.
			mkdir( $outside, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create external runtime file for swap test.
			file_put_contents( $outside . '/runtime.php', "<?php\nreturn new stdClass();\n" );
			$extra['outside'] = $outside . '/runtime.php';
		}

		$result = $this->probe(
			<<<'PHP'
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
$GLOBALS['captured_events'] = array();
if ( 'no_candidates' === $data['scenario'] ) {
	require_once $data['first'] . '/src/Runtime/RequestBroker.php';
	$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker(
		false,
		null,
		false,
		static function ( string $stage, string $code, string $reason, ?string $detail, ?string $target_type, ?int $submission_id ): void {
			do_action(
				'ran_wp_release_updater_runtime_failed_v1',
				array(
					'stage'         => $stage,
					'code'          => $code,
					'reason'        => $reason,
					'detail'        => $detail,
					'target_type'   => $target_type,
					'submission_id' => $submission_id,
				)
			);
		}
	);
} else {
	if ( isset( $data['foreign'] ) ) {
		require_once $data['foreign'];
	}
	require $data['first'] . '/bootstrap.php';
	if ( isset( $data['second'] ) ) {
		require $data['second'] . '/bootstrap.php';
	}
	$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
	if ( 'symlink_entry' === $data['scenario'] ) {
		unlink( $data['first'] . '/runtime.php' );
		if ( ! symlink( $data['outside'], $data['first'] . '/runtime.php' ) ) {
			echo json_encode( array( 'skipped' => true ) );
			return;
		}
	}
}
$env = match ( $data['scenario'] ) {
	'env_keys' => array( 'php_version' => '8.2.0' ),
	'env_protocol' => array( 'php_version' => '8.2.0', 'runtime_protocol' => 11, 'wordpress_version' => '6.8.0' ),
	'env_php' => array( 'php_version' => 'bad', 'runtime_protocol' => 12, 'wordpress_version' => '6.8.0' ),
	'env_wp' => array( 'php_version' => '8.2.0', 'runtime_protocol' => 12, 'wordpress_version' => 'bad' ),
	'php_floor' => array( 'php_version' => '8.1.0', 'runtime_protocol' => 12, 'wordpress_version' => '6.8.0' ),
	'wp_floor' => array( 'php_version' => '8.2.0', 'runtime_protocol' => 12, 'wordpress_version' => '6.4.0' ),
	default => array( 'php_version' => '8.2.0', 'runtime_protocol' => 12, 'wordpress_version' => '6.8.0' ),
};
$activation = $broker->activate( $env );
echo json_encode(
	array(
		'skipped'    => false,
		'activation' => $activation,
		'events'     => $GLOBALS['captured_events'],
	)
);
PHP,
			array_merge( $extra, array( 'scenario' => $scenario ) )
		);

		if ( true === ( $result['skipped'] ?? false ) ) {
			self::markTestSkipped( 'Symlinks unavailable.' );
		}

		self::assertFalse( $result['activation']['loaded'], $scenario );
		self::assertSame( $expected_code, $result['activation']['code'], $scenario );
		self::assertSame( array( array( 'code' => $expected_code ) ), $result['activation']['diagnostics'], $scenario );
		self::assertCount( 1, $result['events'], $scenario );
		$event = $result['events'][0];
		self::assertSame( $expected_code, $event['code'], $scenario );
		self::assertSame( $expected_reason, $event['reason'], $scenario );
		self::assertSame( $expected_detail, $event['detail'], $scenario );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize event payload to prove zero path/secret leakage.
		$serialized = json_encode( $event, JSON_THROW_ON_ERROR );
		self::assertStringNotContainsString( $this->parent, $serialized, $scenario );
		self::assertStringNotContainsString( 'ghp_', $serialized, $scenario );
		self::assertStringNotContainsString( 'user:pass', $serialized, $scenario );
	}

	/** @return array<string,array{string,string,?string}> */
	public static function bootstrap_conflict_cases(): array {
		return array(
			'manifest json invalid'    => array( 'bad_json', 'manifest_json_invalid', null ),
			'manifest keys invalid'    => array( 'bad_keys', 'manifest_keys_invalid', null ),
			'revision invalid'         => array( 'bad_revision', 'package_revision_invalid', null ),
			'protocol mismatch'        => array( 'bad_protocol', 'runtime_protocol_mismatch', 'protocol 11, expected 12' ),
			'version invalid'          => array( 'bad_version', 'manifest_version_invalid', 'package_version' ),
			'foreign existing broker'  => array( 'foreign_broker', 'broker_origin_invalid', null ),
			'preloaded state conflict' => array( 'state_conflict', 'symbol_conflict', null ),
		);
	}

	#[DataProvider( 'bootstrap_conflict_cases' )]
	public function test_bootstrap_conflicts_report_closed_causes_without_paths( string $scenario, string $expected_reason, ?string $expected_detail ): void {
		$copy  = $this->copy( 'boot-' . $scenario );
		$extra = array( 'copy' => $copy );

		if ( 'bad_json' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write malformed JSON fixture.
			file_put_contents( $copy . '/runtime-copy.json', '{' );
		} elseif ( 'bad_keys' === $scenario ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write incomplete manifest fixture.
			file_put_contents( $copy . '/runtime-copy.json', '{}' );
		} elseif ( 'bad_revision' === $scenario ) {
			$this->patch_manifest( $copy . '/runtime-copy.json', array( 'package_revision' => 'short' ) );
		} elseif ( 'bad_protocol' === $scenario ) {
			$this->patch_manifest( $copy . '/runtime-copy.json', array( 'runtime_protocol' => 11 ) );
		} elseif ( 'bad_version' === $scenario ) {
			$this->patch_manifest( $copy . '/runtime-copy.json', array( 'package_version' => 'invalid' ) );
		} elseif ( 'state_conflict' === $scenario ) {
			$foreign = $this->parent . '/foreign-state-' . $scenario . '.php';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Preload SelectedRuntimeState from a different root.
			file_put_contents( $foreign, "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Runtime; final class SelectedRuntimeState {}\n" );
			$extra['foreign_state'] = $foreign;
		}

		$result = $this->probe(
			<<<'PHP'
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
$GLOBALS['captured_events'] = array();
if ( 'foreign_broker' === $data['scenario'] ) {
	$GLOBALS['ran_wp_release_updater_v1_broker'] = new stdClass();
}
if ( isset( $data['foreign_state'] ) ) {
	require_once $data['foreign_state'];
}
$registrar = require $data['copy'] . '/bootstrap.php';
echo json_encode(
	array(
		'diagnostics' => $registrar->diagnostics(),
		'events'      => $GLOBALS['captured_events'],
	)
);
PHP,
			array_merge( $extra, array( 'scenario' => $scenario ) )
		);

		self::assertSame( 'conflict', $result['diagnostics']['state'], $scenario );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['diagnostics']['diagnostics'], $scenario );
		self::assertCount( 1, $result['events'], $scenario );
		self::assertSame( 'bootstrap', $result['events'][0]['stage'], $scenario );
		self::assertSame( 'protocol_conflict_inactive', $result['events'][0]['code'], $scenario );
		self::assertSame( $expected_reason, $result['events'][0]['reason'], $scenario );
		self::assertSame( $expected_detail, $result['events'][0]['detail'], $scenario );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize event payload to prove zero path leakage.
		self::assertStringNotContainsString( $this->parent, json_encode( $result['events'][0], JSON_THROW_ON_ERROR ), $scenario );
	}

	/** @return array<string,array{string,string,string,?string}> */
	public static function composition_and_release_source_cases(): array {
		return array(
			'missing wpdb on composition'       => array( 'comp_no_wpdb', 'target_composition', 'wpdb_unavailable', null ),
			'missing add_filter on composition' => array( 'comp_no_hooks', 'target_composition', 'wordpress_hooks_unavailable', null ),
			'invalid wp_version on composition' => array( 'comp_bad_wp', 'target_composition', 'wp_version_invalid', null ),
			'invalid network id on composition' => array( 'comp_bad_net', 'target_composition', 'network_id_invalid', null ),
			'release bad target_type'           => array( 'rel_target_type', 'release_source', 'release_declaration_invalid', 'target_type' ),
			'release bad provider_code'         => array( 'rel_provider_code', 'release_source', 'release_declaration_invalid', 'provider_code' ),
			'release bad repository_locator'    => array( 'rel_locator', 'release_source', 'release_declaration_invalid', 'repository_locator' ),
			'release bad repository_identity'   => array( 'rel_identity', 'release_source', 'release_declaration_invalid', 'repository_identity' ),
			'release bad channel'               => array( 'rel_channel', 'release_source', 'release_declaration_invalid', 'channel' ),
			'release bad max bytes'             => array( 'rel_max_bytes', 'release_source', 'release_declaration_invalid', 'maximum_artifact_bytes' ),
			'release unsupported provider'      => array( 'rel_unsupported', 'release_source', 'unsupported_provider', null ),
			'release github bad identity'       => array( 'rel_github_identity', 'release_source', 'release_declaration_invalid', 'repository_identity' ),
			'release github bad locator'        => array( 'rel_github_locator', 'release_source', 'release_declaration_invalid', 'repository_locator' ),
			'release invalid wp_version'        => array( 'rel_bad_wp', 'release_source', 'wp_version_invalid', null ),
		);
	}

	#[DataProvider( 'composition_and_release_source_cases' )]
	public function test_composition_and_release_source_failures_report_specific_causes(
		string $scenario,
		string $expected_stage,
		string $expected_reason,
		?string $expected_detail
	): void {
		$copy      = $this->full_copy( 'comp-' . $scenario );
		$installed = $this->parent . '/installed-' . $scenario;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated installed plugin fixture.
		mkdir( $installed . '/demo', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated installed plugin header.
		file_put_contents( $installed . '/demo/main.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/demo\n*/\n" );

		$result = $this->probe(
			<<<'PHP'
define( 'WP_PLUGIN_DIR', $data['installed'] );
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
if ( 'comp_no_hooks' !== $data['scenario'] ) {
	function add_filter( string $h, mixed $c, int $p = 10, int $a = 1 ): void {}
}
if ( 'comp_bad_net' === $data['scenario'] ) {
	function get_current_network_id(): int { return 0; }
}
$GLOBALS['captured_events'] = array();
$GLOBALS['wpdb']            = 'comp_no_wpdb' === $data['scenario'] ? null : new stdClass();
$GLOBALS['wp_version']      = in_array( $data['scenario'], array( 'comp_bad_wp', 'rel_bad_wp' ), true ) ? 'invalid' : '6.8.0';
$registrar                  = require $data['copy'] . '/bootstrap.php';
$broker                     = $GLOBALS['ran_wp_release_updater_v1_broker'];
$broker->activate(
	array(
		'php_version'       => PHP_VERSION,
		'runtime_protocol'  => 12,
		'wordpress_version' => '6.8.0',
	)
);
if ( str_starts_with( $data['scenario'], 'comp_' ) ) {
	$handle = $registrar->plugin( 'github', $data['installed'] . '/demo/main.php', 'acme/demo', '12345' );
	$handle->register();
	$outcome = $handle->status();
} else {
	$args = match ( $data['scenario'] ) {
		'rel_target_type'     => array( 'github', 'widget', 'acme/demo', '12345', 'stable', null, 52428800 ),
		'rel_provider_code'   => array( 'INVALID', 'plugin', 'acme/demo', '12345', 'stable', null, 52428800 ),
		'rel_locator'         => array( 'github', 'plugin', 'bad locator', '12345', 'stable', null, 52428800 ),
		'rel_identity'        => array( 'github', 'plugin', 'acme/demo', 'bad id', 'stable', null, 52428800 ),
		'rel_channel'         => array( 'github', 'plugin', 'acme/demo', '12345', 'nightly', null, 52428800 ),
		'rel_max_bytes'       => array( 'github', 'plugin', 'acme/demo', '12345', 'stable', null, 0 ),
		'rel_unsupported'     => array( 'gitlab', 'plugin', 'acme/demo', '12345', 'stable', null, 52428800 ),
		'rel_github_identity' => array( 'github', 'plugin', 'acme/demo', 'not-numeric', 'stable', null, 52428800 ),
		'rel_github_locator'  => array( 'github', 'plugin', 'acme/..', '12345', 'stable', null, 52428800 ),
		default               => array( 'github', 'plugin', 'acme/demo', '12345', 'stable', null, 52428800 ),
	};
	$source  = $registrar->releases( ...$args );
	$outcome = $source->list();
}
echo json_encode(
	array(
		'outcome' => $outcome,
		'events'  => $GLOBALS['captured_events'],
	)
);
PHP,
			array(
				'copy'      => $copy,
				'installed' => $installed,
				'scenario'  => $scenario,
			)
		);

		self::assertNotEmpty( $result['events'], $scenario );
		$event = $result['events'][0];
		self::assertSame( $expected_stage, $event['stage'], $scenario );
		self::assertSame( $expected_reason, $event['reason'], $scenario );
		self::assertSame( $expected_detail, $event['detail'], $scenario );
	}

	/** @return array<string,array{string}> */
	public static function hostile_detail_inputs(): array {
		return array(
			'github pat'       => array( 'ghp_1234567890abcdefghijklmnopqrstuvwx' ),
			'fine-grained pat' => array( 'github_pat_11ABCDEFG_secretvalue' ),
			'bearer token'     => array( 'Bearer secretTokenValue99' ),
			'credentialed url' => array( 'https://user:pass@api.github.com/repos/private/repo?sig=abcdef1234567890' ),
			'sha256 digest'    => array( hash( 'sha256', 'secret-digest' ) ),
			'absolute path'    => array( '/var/www/html/wp-content/plugins/private/main.php' ),
			'markup'           => array( '<script>alert(1)</script>' ),
			'secret at bound'  => array( str_repeat( 'a ', 58 ) . 'ghp_1234567890abcdef' ),
		);
	}

	#[DataProvider( 'hostile_detail_inputs' )]
	public function test_runtime_detail_screener_drops_hostile_values_whole_before_and_after_selection( string $candidate ): void {
		$result = $this->probe(
			<<<'PHP'
require_once $data['validator'];
$before = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail( $data['candidate'] );
require_once $data['failure_text'];
$after  = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail( $data['candidate'] );
echo json_encode( array( 'before' => $before, 'after' => $after ) );
PHP,
			array(
				'validator'    => dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php',
				'failure_text' => dirname( __DIR__, 2 ) . '/src/Dependency/FailureText.php',
				'candidate'    => $candidate,
			)
		);

		self::assertNull( $result['before'], 'Pre-selection screener must drop: ' . $candidate );
		self::assertNull( $result['after'], 'Post-selection screener must drop: ' . $candidate );
		self::assertSame( 'RuntimeException', RequestProtocolValidator::screen_exception_class( new \RuntimeException( $candidate ) ) );
		self::assertSame( 'anonymous', RequestProtocolValidator::screen_exception_class( new class( $candidate ) extends \RuntimeException {} ) );
	}

	public function test_runtime_composition_throw_is_contained_to_offending_target_while_peer_activates(): void {
		$copy      = $this->full_copy( 'comp-throw' );
		$installed = $this->parent . '/installed-comp-throw';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create two isolated plugin fixtures.
		mkdir( $installed . '/broken', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create second isolated plugin fixture.
		mkdir( $installed . '/healthy', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write first isolated plugin header.
		file_put_contents( $installed . '/broken/main.php', "<?php\n/*\nPlugin Name: Broken\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/broken\n*/\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write second isolated plugin header.
		file_put_contents( $installed . '/healthy/main.php', "<?php\n/*\nPlugin Name: Healthy\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/healthy\n*/\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture runtime.php to inject a single-target composition throw.
		$runtime = (string) file_get_contents( $copy . '/runtime.php' );
		$needle  = 'return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseAdapter::compose_from_declaration(';
		$runtime = str_replace(
			$needle,
			"if ( 'broken/main.php' === \$identity ) { throw new \\RuntimeException( 'ghp_1234567890abcdef /var/www/secret' ); }\n\t\t\t" . $needle,
			$runtime,
			$count
		);
		self::assertSame( 1, $count );
		$this->replace_runtime( $copy, $runtime );

		$result = $this->probe(
			<<<'PHP'
define( 'WP_PLUGIN_DIR', $data['installed'] );
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['captured_events'][] = $args[0];
	}
}
function add_filter( string $h, mixed $c, int $p = 10, int $a = 1 ): void {}
function add_action( string $h, mixed $c, int $p = 10, int $a = 1 ): void {}
$GLOBALS['captured_events'] = array();
$GLOBALS['wpdb']            = new stdClass();
$GLOBALS['wp_version']      = '6.8.0';
$registrar                  = require $data['copy'] . '/bootstrap.php';
$broken                     = $registrar->plugin( 'github', $data['installed'] . '/broken/main.php', 'acme/broken', '100' );
$healthy                    = $registrar->plugin( 'github', $data['installed'] . '/healthy/main.php', 'acme/healthy', '200' );
$broken->register();
$healthy->register();
$activation = $GLOBALS['ran_wp_release_updater_v1_broker']->activate(
	array(
		'php_version'       => PHP_VERSION,
		'runtime_protocol'  => 12,
		'wordpress_version' => '6.8.0',
	)
);
echo json_encode(
	array(
		'activation' => $activation,
		'broken'     => $broken->status(),
		'healthy'    => $healthy->status(),
		'events'     => $GLOBALS['captured_events'],
	)
);
PHP,
			array(
				'copy'      => $copy,
				'installed' => $installed,
			)
		);

		self::assertTrue( $result['activation']['loaded'] );
		self::assertSame( 'inactive', $result['broken']['state'] );
		self::assertSame( 'target_composition_failed', $result['broken']['code'] );
		self::assertSame( 'active', $result['healthy']['state'] );
		self::assertSame( 'target_active', $result['healthy']['code'] );
		self::assertCount( 1, $result['events'] );
		self::assertSame( 'target_composition', $result['events'][0]['stage'] );
		self::assertSame( 'target_composition_failed', $result['events'][0]['code'] );
		self::assertSame( 'target_composition_threw', $result['events'][0]['reason'] );
		self::assertSame( 'RuntimeException', $result['events'][0]['detail'] );
	}

	private function dual_target_runtime(): string {
		return <<<'PHP'
<?php
final class RanTestTargetHandle {
	public function __construct( private bool $broken ) {}
	public function status(): array {
		if ( $this->broken && ( true === ( $GLOBALS['trigger_fault'] ?? false ) || 'boot_status_throws' === ( $GLOBALS['fault_mode'] ?? '' ) ) ) {
			$mode = $GLOBALS['fault_mode'] ?? '';
			if ( 'status_throws' === $mode || 'boot_status_throws' === $mode ) {
				throw new RuntimeException( 'ghp_1234567890abcdef /var/www/secret <script>alert(1)</script>' );
			}
			if ( 'status_throws_anonymous' === $mode ) {
				throw new class( 'ghp_secret /var/www/secret' ) extends RuntimeException {};
			}
			if ( 'status_invalid' === $mode ) {
				return array( 'state' => 'broken' );
			}
		}
		return array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => array(
				'candidate_header_version'  => null,
				'candidate_tag'             => null,
				'candidate_validation_code' => null,
				'candidate_version'         => null,
				'failure_code'              => null,
				'installed_version'         => '1.0.0',
				'last_check'                => null,
				'offered_release_identity'  => null,
				'offered_version'           => null,
				'relationship'              => null,
				'last_native_outcome'       => null,
			),
		);
	}
	public function diagnostics(): array {
		if ( $this->broken && ( true === ( $GLOBALS['trigger_fault'] ?? false ) || 'boot_diagnostics_throws' === ( $GLOBALS['fault_mode'] ?? '' ) ) ) {
			$mode = $GLOBALS['fault_mode'] ?? '';
			if ( 'diagnostics_throws' === $mode ) {
				throw new LogicException( 'ghp_secret /var/www/secret' );
			}
			if ( 'boot_diagnostics_throws' === $mode ) {
				throw new TypeError( 'ghp_secret /var/www/secret' );
			}
			if ( 'diagnostics_invalid' === $mode ) {
				return array( 'state' => 'active', 'diagnostics' => array( array( 'code' => 'unknown_code', 'extra' => true ) ) );
			}
		}
		return array(
			'state'       => 'active',
			'diagnostics' => array(),
		);
	}
	public function refresh(): mixed {
		if ( $this->broken && true === ( $GLOBALS['trigger_fault'] ?? false ) ) {
			$mode = $GLOBALS['fault_mode'] ?? '';
			if ( 'refresh_throws' === $mode ) {
				throw new DomainException( 'ghp_secret /var/www/secret' );
			}
			if ( 'refresh_invalid' === $mode ) {
				return 'not-a-bool';
			}
		}
		return true;
	}
}
return new class {
	/** @var array<string,object> */
	private array $handles = array();
	private function compose( array $submission ): array {
		$broken = '/broken.php' === ( $submission['declaration']['installed_file'] ?? '' );
		if ( $broken && 'register_throws' === ( $GLOBALS['fault_mode'] ?? '' ) ) {
			throw new RuntimeException( 'ghp_secret /var/www/secret <script>' );
		}
		$key = hash( 'sha256', (string) ( $submission['declaration']['installed_file'] ?? '' ) );
		if ( isset( $this->handles[ $key ] ) ) {
			return array(
				'submission_id' => $submission['submission_id'],
				'accepted'      => true,
				'code'          => 'target_duplicate',
				'target_key'    => $key,
				'target_handle' => $this->handles[ $key ],
			);
		}
		$handle                = new RanTestTargetHandle( $broken );
		$this->handles[ $key ] = $handle;
		return array(
			'submission_id' => $submission['submission_id'],
			'accepted'      => true,
			'code'          => 'target_active',
			'target_key'    => $key,
			'target_handle' => $handle,
		);
	}
	public function boot( array $environment, array $submissions ): array {
		unset( $environment );
		return array(
			'accepted' => true,
			'code'     => 'runtime_active',
			'results'  => array_map( fn( array $s ): array => $this->compose( $s ), $submissions ),
		);
	}
	public function register_target( array $submission ): array {
		return $this->compose( $submission );
	}
	public function release_source( array $declaration ): array {
		unset( $declaration );
		return array(
			'accepted'      => false,
			'code'          => 'provider_unavailable',
			'source_handle' => null,
		);
	}
};
PHP;
	}

	/** @param array<string,mixed> $updates */
	private function patch_manifest( string $path, array $updates ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local fixture manifest bytes for mutation.
		$manifest = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		$manifest = array_replace( $manifest, $updates );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write mutated fixture manifest bytes.
		file_put_contents( $path, json_encode( $manifest, JSON_THROW_ON_ERROR ) );
	}

	private function copy( string $name, string $version = '0.1.0-beta.2', string $revision = 'a' ): string {
		$root = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated minimal runtime copy directory.
		mkdir( $root . '/src/Runtime', 0700, true );
		foreach ( array( 'bootstrap.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/SelectedRuntimeState.php' ) as $file ) {
			copy( dirname( __DIR__, 2 ) . '/' . $file, $root . '/' . $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write minimal runtime stub for selection tests.
		file_put_contents( $root . '/runtime.php', "<?php\n// " . $revision . "\nreturn new class { public function boot(array \$e, array \$s): array { unset(\$e,\$s); return array('accepted'=>true,'code'=>'runtime_active','results'=>array()); } public function register_target(array \$s): array { return array('submission_id'=>\$s['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); } public function release_source(array \$d): array { unset(\$d); return array('accepted'=>false,'code'=>'provider_unavailable','source_handle'=>null); } };\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write manifest bound to fixture content identity.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve exact JSON manifest bytes for isolated runtime fixtures.
			json_encode(
				array(
					'package_revision' => $this->identity( $root ),
					'package_version'  => $version,
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 12,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $root;
	}

	private function full_copy( string $name ): string {
		$source = dirname( __DIR__, 2 );
		$root   = $this->parent . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create full runtime copy fixture directory.
		mkdir( $root, 0700, true );
		copy( $source . '/bootstrap.php', $root . '/bootstrap.php' );
		copy( $source . '/runtime.php', $root . '/runtime.php' );
		$this->copy_directory( $source . '/src', $root . '/src' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write manifest bound to full copy content identity.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve exact JSON manifest bytes for isolated runtime fixtures.
			json_encode(
				array(
					'package_revision' => $this->identity( $root ),
					'package_version'  => '1.0.0-beta.32',
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 12,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $root;
	}

	private function replace_runtime( string $root, string $source ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Replace runtime.php in isolated fixture copy.
		file_put_contents( $root . '/runtime.php', $source );
		$this->patch_manifest( $root . '/runtime-copy.json', array( 'package_revision' => $this->identity( $root ) ) );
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

	private function copy_directory( string $source, string $destination ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Copy nested fixture directories.
		mkdir( $destination, 0700, true );
		$entries = scandir( $source );
		foreach ( $entries ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$from = $source . '/' . $entry;
			$to   = $destination . '/' . $entry;
			is_dir( $from ) ? $this->copy_directory( $from, $to ) : copy( $from, $to );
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
		foreach ( $entries ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$child = $path . '/' . $entry;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly during isolated teardown.
			is_dir( $child ) && ! is_link( $child ) ? $this->remove( $child ) : unlink( $child );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture root during teardown.
		rmdir( $path );
	}
}
