<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

final class SelectedRuntimeActivationBoundaryTest extends TestCase {

	public function test_creator_schedules_once_before_the_activation_boundary_and_activates_at_maximum_priority(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$sameBrokerRegistrar = require $data['bootstrap'];
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$scheduled = isset($GLOBALS['wp_filter']['after_setup_theme']) && $GLOBALS['wp_filter']['after_setup_theme'] instanceof WP_Hook ? count($GLOBALS['wp_filter']['after_setup_theme']->callbacks[PHP_INT_MAX] ?? array()) : 0;
$before = $broker->diagnostics()['state'];
do_action('after_setup_theme');
echo json_encode(array('registrar' => is_object($registrar) && is_object($sameBrokerRegistrar), 'scheduled' => $scheduled, 'before' => $before, 'state' => $broker->diagnostics()['state'], 'code' => $broker->diagnostics()['diagnostics']));
PHP
		);

		self::assertTrue( $result['registrar'] );
		self::assertSame( 1, $result['scheduled'] );
		self::assertSame( 'collecting', $result['before'] );
		self::assertSame( 'active', $result['state'] );
		self::assertSame( array(), $result['code'] );
	}

	public function test_separate_clean_protocol_four_request_selects_only_its_own_broker(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
do_action('after_setup_theme');
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('protocol' => $broker->protocol_version(), 'state' => $registrar->diagnostics()['state'], 'candidates' => $broker->diagnostics()['candidate_count']));
PHP
		);

		self::assertSame( 15, $result['protocol'] );
		self::assertSame( 'active', $result['state'] );
		self::assertSame( 1, $result['candidates'] );
	}

	public function test_bootstrap_during_a_lower_priority_schedules_for_this_hook_run(): void {
		$result = $this->probe(
			<<<'PHP'
add_action('after_setup_theme', static function () use ($data): void { $GLOBALS['p02_registrar'] = require $data['bootstrap']; }, 10, 0);
do_action('after_setup_theme');
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('registrar' => is_object($GLOBALS['p02_registrar'] ?? null), 'state' => $broker->diagnostics()['state'], 'diagnostics' => $broker->diagnostics()['diagnostics']));
PHP
		);

		self::assertTrue( $result['registrar'] );
		self::assertSame( 'active', $result['state'] );
		self::assertSame( array(), $result['diagnostics'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'missed_boundary_cases' )]
	public function test_missed_or_malformed_activation_boundaries_fail_closed_without_scheduling( string $scenario ): void {
		$result = $this->probe(
			match ( $scenario ) {
			'current_maximum' => <<<'PHP'
add_action('after_setup_theme', static function () use ($data): void { $GLOBALS['p02_registrar'] = require $data['bootstrap']; }, PHP_INT_MAX, 0);
do_action('after_setup_theme');
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$callbacks = $GLOBALS['wp_filter']['after_setup_theme']->callbacks[PHP_INT_MAX] ?? array();
echo json_encode(array('state' => $broker->diagnostics()['state'], 'diagnostics' => $broker->diagnostics()['diagnostics'], 'hooks' => 1 < count($callbacks)));
PHP,
			'completed' => <<<'PHP'
do_action('after_setup_theme');
$registrar = require $data['bootstrap'];
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('state' => $broker->diagnostics()['state'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme'])));
PHP,
			'malformed' => <<<'PHP'
$GLOBALS['wp_current_filter'][] = 'after_setup_theme';
$hook = new stdClass();
$GLOBALS['wp_filter']['after_setup_theme'] = $hook;
$registrar = require $data['bootstrap'];
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('state' => $broker->diagnostics()['state'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => $hook !== $GLOBALS['wp_filter']['after_setup_theme']));
PHP,
			'non_integer_priority' => <<<'PHP'
final class P02NonIntegerHook { public function current_priority(): string { return '10'; } }
$GLOBALS['wp_current_filter'][] = 'after_setup_theme';
$GLOBALS['wp_filter']['after_setup_theme'] = new P02NonIntegerHook();
$registrar = require $data['bootstrap'];
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('state' => $broker->diagnostics()['state'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => false));
PHP,
			'throwing_priority' => <<<'PHP'
final class P02ThrowingPriorityHook { public function current_priority(): int { throw new RuntimeException('priority'); } }
$GLOBALS['wp_current_filter'][] = 'after_setup_theme';
$GLOBALS['wp_filter']['after_setup_theme'] = new P02ThrowingPriorityHook();
$registrar = require $data['bootstrap'];
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
echo json_encode(array('state' => $broker->diagnostics()['state'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => false));
PHP,
			default => throw new \UnhandledMatchError(),
			}
		);

		self::assertSame( 'inactive', $result['state'], $scenario );
		self::assertSame( array( array( 'code' => 'activation_boundary_missed' ) ), $result['diagnostics'], $scenario );
		self::assertFalse( $result['hooks'], $scenario );
	}

	/** @return array<string,array{string}> */
	public static function missed_boundary_cases(): array {
		return array(
			'current maximum priority'     => array( 'current_maximum' ),
			'completed hook'               => array( 'completed' ),
			'malformed running hook'       => array( 'malformed' ),
			'non-integer running priority' => array( 'non_integer_priority' ),
			'throwing running priority'    => array( 'throwing_priority' ),
		);
	}

	public function test_compatible_existing_broker_does_not_schedule_another_activation_callback(): void {
		$result = $this->probe(
			<<<'PHP'
require_once dirname($data['bootstrap']) . '/src/Runtime/RequestBroker.php';
$GLOBALS['ran_wp_release_updater_v1_broker'] = new RAN\WPReleaseUpdater\V1\Runtime\RequestBroker();
$registrar = require $data['bootstrap'];
echo json_encode(array('registrar' => is_object($registrar), 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme'])));
PHP
		);

		self::assertTrue( $result['registrar'] );
		self::assertFalse( $result['hooks'] );
	}

	public function test_missed_boundary_makes_the_registrar_handle_inert_with_an_exact_diagnostic(): void {
		$result = $this->probe(
			<<<'PHP'
do_action('after_setup_theme');
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/missing.php', 'acme/example', '123', 'github');
$registered = $handle->register();
echo json_encode(array('registered' => $registered, 'status' => $handle->status(), 'diagnostics' => $handle->diagnostics()));
PHP
		);

		self::assertFalse( $result['registered'] );
		self::assertSame( 'inactive', $result['status']['state'] );
		self::assertFalse( $result['status']['declaration_accepted'] );
		self::assertFalse( $result['status']['hooks_registered'] );
		self::assertSame( 'activation_boundary_missed', $result['status']['code'] );
		self::assertSame( array( array( 'code' => 'activation_boundary_missed' ) ), $result['diagnostics']['diagnostics'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_word_press_versions' )]
	public function test_missing_or_malformed_word_press_version_fails_at_scheduled_activation( mixed $version ): void {
		$result = $this->probe(
			<<<'PHP'
if ('missing' === $data['version']) { unset($GLOBALS['wp_version']); } else { $GLOBALS['wp_version'] = $data['version']; }
$registrar = require $data['bootstrap'];
$before = $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state'];
do_action('after_setup_theme');
echo json_encode(array('before' => $before, 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'state' => $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state']));
PHP,
			array( 'version' => $version )
		);

		self::assertSame( 'collecting', $result['before'] );
		self::assertSame( 'inactive', $result['state'] );
		self::assertSame( array( array( 'code' => 'runtime_environment_invalid' ) ), $result['diagnostics'] );
	}

	/** @return array<string,array{mixed}> */
	public static function invalid_word_press_versions(): array {
		return array(
			'missing'                         => array( 'missing' ),
			'array'                           => array( array() ),
			'unrecognized development suffix' => array( '6.9-beta1-60740-unsafe' ),
			'overlong'                        => array( str_repeat( '1', 101 ) ),
		);
	}

	public function test_word_press_version_normalizer_accepts_only_supported_core_and_existing_sem_ver_forms(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Runtime/RequestBroker.php';
		require_once dirname( __DIR__, 2 ) . '/src/Runtime/SelectedRuntimeState.php';
		foreach ( array(
			'6.9-beta1-60740'      => '6.9.0-beta.1',
			'6.9-beta1'            => '6.9.0-beta.1',
			'6.9-alpha-60740-src'  => '6.9.0-alpha.0',
			'6.9-alpha1'           => '6.9.0-alpha.1',
			'6.9-alpha1-60740'     => '6.9.0-alpha.1',
			'6.9-alpha1-60740-src' => '6.9.0-alpha.1',
			'6.9.1-alpha2-src'     => '6.9.1-alpha.2',
			'6.9-RC1-src'          => '6.9.0-rc.1',
			'6.9-rc1'              => '6.9.0-rc.1',
			'6.9.1-rc1-src'        => '6.9.1-rc.1',
			'6.9.3-src'            => '6.9.3-src',
			'6.9.0-beta.1'         => '6.9.0-beta.1',
			'6.8-beta.1'           => '6.8.0-beta.1',
			'6.9-alpha0'           => '6.9.0-alpha.0',
		) as $input => $expected ) {
			self::assertSame( $expected, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::normalize_word_press_version( $input ), $input );
		}
		self::assertNull( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::normalize_word_press_version( '6.9-beta1-60740-unsafe' ) );
		self::assertNull( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::normalize_word_press_version( str_repeat( '1', 101 ) ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'supported_word_press_development_versions' )]
	public function test_scheduled_activation_normalizes_supported_word_press_development_versions( string $version ): void {
		$result = $this->probe(
			<<<'PHP'
$GLOBALS['wp_version'] = $data['version'];
$registrar = require $data['bootstrap'];
do_action('after_setup_theme');
echo json_encode(array('diagnostics' => $registrar->diagnostics()['diagnostics'], 'state' => $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state']));
PHP,
			array( 'version' => $version )
		);

		self::assertSame( 'active', $result['state'], $version );
		self::assertSame( array(), $result['diagnostics'], $version );
	}

	/** @return array<string,array{string}> */
	public static function supported_word_press_development_versions(): array {
		return array(
			'beta revision'                  => array( '6.9-beta1-60740' ),
			'beta package'                   => array( '6.9-beta1' ),
			'alpha source build'             => array( '6.9-alpha-60740-src' ),
			'numbered alpha'                 => array( '6.9-alpha1' ),
			'numbered alpha revision'        => array( '6.9-alpha1-60740' ),
			'numbered alpha source build'    => array( '6.9-alpha1-60740-src' ),
			'patch numbered alpha'           => array( '6.9.1-alpha2-src' ),
			'release candidate source build' => array( '6.9-RC1-src' ),
			'full SemVer prerelease'         => array( '6.9.0-beta.1' ),
		);
	}

	public function test_scheduled_activation_accepts_debian_and_ubuntu_php_version_suffixes(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Runtime/RequestBroker.php';
		require_once dirname( __DIR__, 2 ) . '/src/Runtime/SelectedRuntimeState.php';
		foreach ( array(
			'8.2.28-0+deb12u1'                      => '8.2.28',
			'8.2.28-1+ubuntu22.04.1+deb.sury.org+1' => '8.2.28',
			'8.3.6-0ubuntu0.24.04.1'                => '8.3.6',
			'8.2.0-2ubuntu1'                        => '8.2.0',
			'8.3.12+deb12u1'                        => '8.3.12',
			'8.2.28~deb12u1'                        => '8.2.28~deb12u1',
			'8.5.7-dev'                             => '8.5.7-dev.0',
			'8.5.7-dev~deb13u1'                     => '8.5.7-dev~deb13u1',
			'8.5.0~alpha4-1'                        => '8.5.0-alpha.4',
			'8.2.0~rc1-1'                           => '8.2.0-rc.1',
			'8.4.0RC1'                              => '8.4.0-rc.1',
			'8.4.0RC1-1+ubuntu24.04.1'              => '8.4.0-rc.1',
			'8.4.0RC0'                              => '8.4.0-rc.0',
			'8.5.7-dev_custom'                      => '8.5.7-dev_custom',
			'not-a-php-version'                     => 'not-a-php-version',
		) as $raw_php => $expected_php ) {
			self::assertSame( $expected_php, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::current_php_version( $raw_php ), $raw_php );
		}

		foreach ( array(
			'8.2.28-0+deb12u1'                      => 'active',
			'8.2.28-1+ubuntu22.04.1+deb.sury.org+1' => 'active',
			'8.2.28-1~deb12u1'                      => 'active',
			'8.3.6-0ubuntu0.24.04.1'                => 'active',
			'8.2.0-2ubuntu1'                        => 'active',
			'8.3.12+deb12u1'                        => 'active',
			'8.2.28~deb12u1'                        => 'inactive',
			'8.5.7-dev'                             => 'active',
			'8.5.0~alpha4-1'                        => 'active',
			'8.2.0~rc1-1'                           => 'inactive',
			'8.2.0RC1'                              => 'inactive',
			'8.2.0-dev'                             => 'inactive',
			'8.4.0RC0'                              => 'active',
			'8.5.7-dev_custom'                      => 'inactive',
			'8.1.29-0+deb12u1'                      => 'inactive',
			'not-a-php-version'                     => 'inactive',
		) as $php_version => $expected_state ) {
			$result = $this->probe(
				<<<'PHP'
$registrar = require $data['bootstrap'];
$activation = $GLOBALS['ran_wp_release_updater_v1_broker']->activate(array(
	'php_version'       => $data['php_version'],
	'runtime_protocol'  => 15,
	'wordpress_version' => '6.9.0-alpha.1',
));
echo json_encode(array('loaded' => $activation['loaded'], 'state' => $activation['state'], 'diagnostics' => $activation['diagnostics']));
PHP,
				array( 'php_version' => $php_version )
			);

			self::assertSame( $expected_state, $result['state'], $php_version );
			self::assertSame( 'active' === $expected_state, $result['loaded'], $php_version );
		}
	}

	public function test_broker_runtime_version_normalization_matches_dependency_runtime_version_exactly(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Dependency/RuntimeVersion.php';
		require_once dirname( __DIR__, 2 ) . '/src/Runtime/SelectedRuntimeState.php';

		$php_inputs = array(
			'8.2',
			'8.2.0',
			'8.3.6-0ubuntu0.24.04.1',
			'8.2.0-2ubuntu1',
			'8.3.12+deb12u1',
			'8.2.28-0+deb12u1',
			'8.2.28-1+ubuntu22.04.1+deb.sury.org+1',
			'8.2.28-1~deb12u1',
			'8.2.28~deb12u1',
			'8.5.7-dev',
			'8.5.7-dev~deb13u1',
			'8.5.0~alpha4-1',
			'8.2.0~rc1-1',
			'8.4.0RC1',
			'8.4.0RC1-1+ubuntu24.04.1',
			'8.4.0RC0',
			'8.5.7-dev_custom',
			'not-a-php-version',
			'',
			'08.2.0',
			'8.2.0-beta.01',
			str_repeat( '1', 101 ),
		);
		foreach ( $php_inputs as $input ) {
			self::assertSame(
				\RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::php( $input ),
				\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::normalize_php_version( $input ),
				'PHP parity mismatch for: ' . $input
			);
		}

		$wordpress_inputs = array(
			'6.5',
			'6.8.0',
			'6.8-beta.1',
			'6.9-beta1-60740',
			'6.9-beta1',
			'6.9-alpha-60740-src',
			'6.9-alpha0',
			'6.9-alpha1',
			'6.9-alpha1-60740',
			'6.9-alpha1-60740-src',
			'6.9.1-alpha2-src',
			'6.9-RC1-src',
			'6.9-rc1',
			'6.9.1-rc1-src',
			'6.9.3-src',
			'6.9.0-beta.1',
			'6.9-beta1-60740-unsafe',
			'6.9-rc01',
			'not-a-wp-version',
			'',
			str_repeat( '1', 101 ),
		);
		foreach ( $wordpress_inputs as $input ) {
			self::assertSame(
				\RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::wordpress( $input ),
				\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::normalize_word_press_version( $input ),
				'WordPress parity mismatch for: ' . $input
			);
		}
	}

	public function test_scheduled_activation_keeps_word_press_prereleases_below_the_stable_floor(): void {
		foreach ( array( '6.5-RC1-60740', '6.5-alpha1', '6.5-alpha1-60740-src' ) as $version ) {
			$result = $this->probe(
				<<<'PHP'
$GLOBALS['wp_version'] = $data['version'];
$registrar = require $data['bootstrap'];
do_action('after_setup_theme');
echo json_encode(array('diagnostics' => $registrar->diagnostics()['diagnostics'], 'state' => $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state']));
PHP,
				array( 'version' => $version )
			);

			self::assertSame( 'inactive', $result['state'], $version );
			self::assertSame( array( array( 'code' => 'runtime_selection_inactive' ) ), $result['diagnostics'], $version );
		}
	}

	public function test_scheduled_activation_registers_a_target_on_a_word_press_beta_build(): void {
		$result = $this->probe(
			<<<'PHP'
$plugins = dirname(__FILE__) . '/plugins';
mkdir($plugins . '/example', 0700, true);
define('WP_PLUGIN_DIR', $plugins);
$file = $plugins . '/example/example.php';
file_put_contents($file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/owner/example\n*/\n");
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wp_version'] = '6.9-beta1-60740';
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin($file, 'owner/example', '123', 'github');
$queued = $handle->register();
do_action('after_setup_theme');
echo json_encode(array('queued' => $queued, 'state' => $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state'], 'status' => $handle->status()));
PHP
		);

		self::assertTrue( $result['queued'] );
		self::assertSame( 'active', $result['state'] );
		self::assertSame( 'target_active', $result['status']['code'] );
	}

	public function test_request_broker_public_abi_has_current_methods(): void {
		$result = $this->probe(
			<<<'PHP'
require_once dirname($data['bootstrap']) . '/src/Runtime/RequestBroker.php';
$methods = get_class_methods(RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class);
$methods = array_values(array_filter($methods, static fn(string $method): bool => '__construct' !== $method));
sort($methods, SORT_STRING);
echo json_encode($methods);
PHP
		);

		self::assertSame( array( 'activate', 'diagnostics', 'has_registered_target', 'protocol_version', 'refresh_target', 'register_candidate', 'register_target', 'release_source', 'target_diagnostics', 'target_status' ), $result );
	}

	public function test_bootstrap_state_stays_with_the_first_protocol_cell_while_the_selected_runtime_comes_from_the_winning_copy(): void {
		$first  = $this->package_copy( 'first', '0.1.0-beta.1' );
		$winner = $this->package_copy( 'winner', '0.1.0-beta.2' );
		$result = $this->probe(
			<<<'PHP'
require $data['first'] . '/bootstrap.php';
require $data['winner'] . '/bootstrap.php';
do_action('after_setup_theme');
$state = new ReflectionClass(RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::class);
$runtime = new ReflectionClass(RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::class);
echo json_encode(array('state_file' => $state->getFileName(), 'runtime_file' => $runtime->getFileName(), 'broker_state' => $GLOBALS['ran_wp_release_updater_v1_broker']->diagnostics()['state']));
PHP,
			array(
				'first'  => $first,
				'winner' => $winner,
			)
		);

		self::assertSame( $first . '/src/Runtime/SelectedRuntimeState.php', $result['state_file'] );
		self::assertSame( $winner . '/src/Contract/CanonicalUpdateUri.php', $result['runtime_file'] );
		self::assertSame( 'active', $result['broker_state'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'reviewed_runtime_fixtures' )]
	public function test_actual_released_runtime_refuses_the_current_generation_in_both_load_orders( string $release ): void {
		$new = $this->package_copy( 'guard-new', '1.0.0-beta.14' );
		$old = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/guard-beta15-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private extracted-runtime fixture root.
		mkdir( $old, 0700, true );
		$this->extract_reviewed_runtime_fixture( $old, $release );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the exact installed-plugin fixture directory.
		mkdir( $old . '/example', 0700 );
		$plugin = $old . '/example/example.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the exact installed-plugin fixture header.
		file_put_contents( $plugin, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n*/\n" );
		foreach ( array( array( $old, $new ), array( $new, $old ) ) as $order ) {
			$result = $this->probe(
				<<<'PHP'
define('WP_PLUGIN_DIR',$data['old']); $GLOBALS['wpdb']=new stdClass(); require $data['first'].'/bootstrap.php'; $broker=$GLOBALS['ran_wp_release_updater_v1_broker']; $r=require $data['second'].'/bootstrap.php'; $h=$r->plugin($data['plugin'],'acme/example','123','github'); $registered=$h->register(); $activation=$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>15,'wordpress_version'=>'6.8.0']); echo json_encode(['registered'=>$registered,'status'=>$h->status(),'activation'=>$activation,'first'=>$broker->diagnostics(),'second'=>$r->diagnostics(),'runtime_loaded'=>class_exists(RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::class,false)]);
PHP,
				array(
					'first'  => $order[0],
					'second' => $order[1],
					'old'    => $old,
					'plugin' => $plugin,
				)
			);
			self::assertFalse( $result['registered'] );
			self::assertFalse( $result['activation']['loaded'] );
			self::assertSame( 'conflict', $result['first']['state'] );
			self::assertSame( 'conflict', $result['second']['state'] );
			self::assertSame( 'protocol_conflict_inactive', $result['status']['code'] );
			self::assertFalse( $result['runtime_loaded'] );
		}
		$control = $this->probe(
			<<<'PHP'
define('WP_PLUGIN_DIR',$data['old']); $GLOBALS['wpdb']=new stdClass(); $r=require $data['new'].'/bootstrap.php'; $h=$r->with_operation_guard(static fn()=>true)->plugin($data['plugin'],'acme/example','123','github'); $registered=$h->register(); $GLOBALS['ran_wp_release_updater_v1_broker']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>15,'wordpress_version'=>'6.8.0']); echo json_encode(['registered'=>$registered,'status'=>$h->status()]);
PHP,
			array(
				'new'    => $new,
				'old'    => $old,
				'plugin' => $plugin,
			)
		);
		self::assertTrue( $control['registered'] );
		self::assertSame( 'target_active', $control['status']['code'] );
	}

	public function test_incompatible_existing_broker_is_untouched_and_returns_an_inactive_conflict_registrar(): void {
		$result = $this->probe(
			<<<'PHP'
$existing = new stdClass();
$GLOBALS['ran_wp_release_updater_v1_broker'] = $existing;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/missing.php', 'acme/example', '123', 'github');
$handle->register();
echo json_encode(array('unchanged' => $existing === $GLOBALS['ran_wp_release_updater_v1_broker'], 'protocol' => $registrar->diagnostics()['protocol_version'], 'state' => $registrar->diagnostics()['state'], 'code' => $handle->status()['code'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme'])));
PHP
		);

		self::assertTrue( $result['unchanged'] );
		self::assertSame( 15, $result['protocol'] );
		self::assertSame( 'conflict', $result['state'] );
		self::assertSame( 'protocol_conflict_inactive', $result['code'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['diagnostics'] );
		self::assertFalse( $result['hooks'] );
	}

	public function test_lookalike_broker_with_the_complete_abi_is_rejected_fail_closed(): void {
		$result = $this->probe(
			<<<'PHP'
$foreignRoot = dirname(__FILE__) . '/foreign-package';
mkdir($foreignRoot . '/src/Runtime', 0700, true);
file_put_contents($foreignRoot . '/src/Runtime/RequestBroker.php', <<<'FOREIGN'
<?php
namespace RAN\WPReleaseUpdater\V1\Runtime;
final class RequestBroker {
	private function called(string $method): void { $GLOBALS['p02_foreign_calls'][$method] = ($GLOBALS['p02_foreign_calls'][$method] ?? 0) + 1; }
	public function protocol_version(): int { $this->called(__FUNCTION__); return 3; }
	public function register_candidate(string $copyFile): bool { $this->called(__FUNCTION__); return true; }
	public function activate(array $environment): array { $this->called(__FUNCTION__); return array(); }
	public function register_target(array $declaration): array { $this->called(__FUNCTION__); return array(); }
	public function release_source(array $declaration): array { $this->called(__FUNCTION__); return array(); }
	public function target_status(int $id): array { $this->called(__FUNCTION__); return array(); }
	public function target_diagnostics(int $id): array { $this->called(__FUNCTION__); return array(); }
	public function refresh_target(int $id): bool { $this->called(__FUNCTION__); return true; }
	public function diagnostics(): array { $this->called(__FUNCTION__); return array('state' => 'active'); }
}
FOREIGN
);
require $foreignRoot . '/src/Runtime/RequestBroker.php';
$existing = new RAN\WPReleaseUpdater\V1\Runtime\RequestBroker();
$GLOBALS['ran_wp_release_updater_v1_broker'] = $existing;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/missing.php', 'acme/example', '123', 'github');
$registered = $handle->register();
$handoff = require dirname($data['bootstrap']) . '/runtime.php';
try { $handoff->boot(array(), array()); $runtime_failed = false; } catch (Throwable) { $runtime_failed = true; }
echo json_encode(array('unchanged' => $existing === $GLOBALS['ran_wp_release_updater_v1_broker'], 'registered' => $registered, 'state' => $registrar->diagnostics()['state'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme']), 'runtime_failed' => $runtime_failed, 'foreign_calls' => $GLOBALS['p02_foreign_calls'] ?? array()));
PHP
		);

		self::assertTrue( $result['unchanged'] );
		self::assertFalse( $result['registered'] );
		self::assertSame( 'conflict', $result['state'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['diagnostics'] );
		self::assertFalse( $result['hooks'] );
		self::assertTrue( $result['runtime_failed'] );
		self::assertSame( array(), $result['foreign_calls'] );
	}

	public function test_preloaded_foreign_broker_class_cannot_create_the_shared_broker(): void {
		$result = $this->probe(
			<<<'PHP'
$foreign = dirname(__FILE__) . '/foreign-broker-class.php';
file_put_contents($foreign, "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Runtime;\nfinal class RequestBroker {}\n");
require $foreign;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/missing.php', 'acme/example', '123', 'github');
$registered = $handle->register();
try { $handoff = require dirname($data['bootstrap']) . '/runtime.php'; $handoff->boot(array(), array()); $runtime_failed = false; } catch (Throwable) { $runtime_failed = true; }
echo json_encode(array('broker_created' => array_key_exists('ran_wp_release_updater_v1_broker', $GLOBALS), 'registered' => $registered, 'state' => $registrar->diagnostics()['state'], 'code' => $handle->status()['code'], 'diagnostics' => $registrar->diagnostics()['diagnostics'], 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme']), 'runtime_failed' => $runtime_failed));
PHP
		);

		self::assertFalse( $result['broker_created'] );
		self::assertFalse( $result['registered'] );
		self::assertSame( 'conflict', $result['state'] );
		self::assertSame( 'protocol_conflict_inactive', $result['code'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['diagnostics'] );
		self::assertFalse( $result['hooks'] );
		self::assertTrue( $result['runtime_failed'] );
	}

	public function test_foreign_protocol_first_stays_untouched_and_scheduled_replacement_terminalizes_the_queued_handle(): void {
		$foreign = $this->probe(
			<<<'PHP'
final class P02ForeignProtocol { public function protocol_version(): int { return 1; } }
$foreign = new P02ForeignProtocol();
$GLOBALS['ran_wp_release_updater_v1_broker'] = $foreign;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/foreign.php', 'acme/foreign', '1', 'github');
echo json_encode(array('same' => $foreign === $GLOBALS['ran_wp_release_updater_v1_broker'], 'registered' => $handle->register(), 'status' => $handle->status(), 'hooks' => isset($GLOBALS['wp_filter']['after_setup_theme'])));
PHP
		);
		self::assertTrue( $foreign['same'] );
		self::assertFalse( $foreign['registered'] );
		self::assertSame( 'protocol_conflict_inactive', $foreign['status']['code'] );
		self::assertFalse( $foreign['hooks'] );

		$replacement = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin('/queued.php', 'acme/queued', '2', 'github');
$registered = $handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$GLOBALS['ran_wp_release_updater_v1_broker'] = new stdClass();
do_action('after_setup_theme');
echo json_encode(array('registered' => $registered, 'state' => $broker->diagnostics()['state'], 'status' => $handle->status(), 'diagnostics' => $handle->diagnostics(), 'again' => $handle->register()));
PHP
		);
		self::assertTrue( $replacement['registered'] );
		self::assertSame( 'conflict', $replacement['state'] );
		self::assertSame( 'protocol_conflict_inactive', $replacement['status']['code'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $replacement['diagnostics']['diagnostics'] );
		self::assertFalse( $replacement['again'] );
	}

	/**
	 * @return array<string,mixed>
	 * @param array<string,string> $extra
	 */
	private function probe( string $body, array $extra = array() ): array {
		$root = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root, 0700, true );
		$file = $root . '/probe.php';
		$data = array_merge(
			array(
				'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php',
				'hooks'     => dirname( __DIR__ ) . '/Support/WordPressHookFixture.php',
			),
			$extra
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = '<?php require ' . var_export( $data['hooks'], true ) . '; $GLOBALS["wp_version"]="6.8.0"; $data=' . var_export( $data, true ) . ';';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $prefix . $body );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp' ) . ' ' . escapeshellarg( $file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	/** @return array<string,array{string}> */
	public static function reviewed_runtime_fixtures(): array {
		return array(
			'protocol 7'  => array( 'beta15' ),
			'protocol 8'  => array( 'beta20' ),
			'protocol 9'  => array( 'protocol9' ),
			'protocol 10' => array( 'protocol10' ),
			'protocol 11' => array( 'protocol11' ),
		);
	}
	private function extract_reviewed_runtime_fixture( string $destination, string $release ): void {
		$revision = match ( $release ) {
			'beta15' => '599185285734b402059c8a205db29b157e5277e1dfb607fc906a2592a9bf9606',
			'beta20' => 'd9e14911e41262d6e5c2aa50742c5d5ed5da578092fbc67e83ac9f6c591f4796',
			'protocol9' => '00366d5688cae53ecb7cbfca296cd99b1b1a121fd1bcdecf4035da14c3413452',
			'protocol10' => '61689a262626989223475f4826b7fc3a299157a07012dd4b0ad97f5f0e4060bd',
			default => 'f918f1734cdb2ede481b265b82c4a91a545c6be072b89111f388ea7c92e6e507',
		};
		$fixture = dirname( __DIR__ ) . '/Fixtures/' . $release . '-runtime/runtime.json.gz.base64';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local immutable fixture text.
		$encoded_fixture = file_get_contents( $fixture );
		self::assertIsString( $encoded_fixture );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the checked ASCII fixture text.
		$compressed = base64_decode( $encoded_fixture, true );
		self::assertIsString( $compressed );
		self::assertSame(
			match ( $release ) {
				'beta15' => 'c11e968c69ffbd936a742c5150707e7483f9eb1c9adf5ee8883260b3c50b9346',
				'beta20' => '7bd2df743b4b8c83996ccad0636a14d814677a2db6bde7e7b2084bc1c77a8452',
				'protocol9' => 'c4c12087bdaeba5c26ad537ce9952d26b5359c7ce08073dc289c4528b940650e',
				'protocol10' => 'ad8d866157f8e64721d216c65d879b715ef2d32fd1af779912dc2041bfc17211',
				default => '2bbcfa9394301fb4af091f5491113fe684309aee6cd469803baa72a04247d926',
			},
			hash( 'sha256', $compressed )
		);
		$json = gzdecode( $compressed );
		self::assertIsString( $json );
		$files = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $files );
		self::assertCount(
			match ( $release ) {
				'beta15' => 36,
				'protocol11' => 45,
				default => 39,
			},
			$files
		);
		$payload = '';
		foreach ( $files as $path => $encoded ) {
			self::assertIsString( $path );
			self::assertMatchesRegularExpression( '~^(?:bootstrap\.php|runtime\.php|runtime-copy\.json|src/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php)$~D', $path );
			self::assertIsString( $encoded );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode checked fixture data.
			$contents = base64_decode( $encoded, true );
			self::assertIsString( $contents );
			if ( 'runtime-copy.json' !== $path ) {
				$payload .= $path . "\0" . hash( 'sha256', $contents ) . "\n";
			}
		}
		self::assertSame( $revision, hash( 'sha256', $payload ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the checked fixture manifest.
		$manifest_bytes = base64_decode( $files['runtime-copy.json'], true );
		self::assertIsString( $manifest_bytes );
		$manifest = json_decode( $manifest_bytes, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame(
			array(
				'package_revision' => $revision,
				'package_version'  => match ( $release ) {
					'beta15' => '1.0.0-beta.15',
					'protocol11' => '1.0.0-beta.28',
					default => '1.0.0-beta.20',
				},
				'php_floor'        => '8.2.0',
				'runtime_file'     => 'runtime.php',
				'runtime_protocol' => match ( $release ) {
					'beta15' => 7,
					'beta20' => 8,
					'protocol9' => 9,
					'protocol10' => 10,
					default => 11,
				},
				'wordpress_floor'  => '6.5.0',
			),
			$manifest
		);
		foreach ( $files as $path => $encoded ) {
			$target = $destination . '/' . $path;
			if ( ! is_dir( dirname( $target ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a private runtime fixture directory.
				mkdir( dirname( $target ), 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Restore exact verified fixture bytes.
			file_put_contents( $target, base64_decode( $encoded, true ) );
		}
	}

	private function package_copy( string $name, string $version ): string {
		$root = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/' . $name . '-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root, 0700, true );
		copy( dirname( __DIR__, 2 ) . '/bootstrap.php', $root . '/bootstrap.php' );
		copy( dirname( __DIR__, 2 ) . '/json-manifest.php', $root . '/json-manifest.php' );
		copy( dirname( __DIR__, 2 ) . '/runtime.php', $root . '/runtime.php' );
		$this->copy_directory( dirname( __DIR__, 2 ) . '/src', $root . '/src' );
		$files    = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_revision' => hash( 'sha256', $payload ),
					'package_version'  => $version,
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 15,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $root;
	}

	private function copy_directory( string $source, string $destination ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $destination, 0700, true );
		$fixture_entries = scandir( $source );
		foreach ( $fixture_entries ? $fixture_entries : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$from = $source . '/' . $name;
			$to   = $destination . '/' . $name;
			is_dir( $from ) ? $this->copy_directory( $from, $to ) : copy( $from, $to );
		}
	}
}
