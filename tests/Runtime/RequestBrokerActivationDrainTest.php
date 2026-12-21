<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class RequestBrokerActivationDrainTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/request-broker-activation-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->root, 0700, true );
	}

	public function test_reentrant_activation_and_appended_initial_boot_submission_drain_exactly_once(): void {
		$copy   = $this->package(
			'drain',
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array { return array('submission_id'=>$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); }
	public function boot(array $environment, array $submissions): array { $GLOBALS['p02_inner']=$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate($environment); $GLOBALS['p02_boot_ids']=array_column($submissions,'submission_id'); $GLOBALS['ran_wp_release_updater_v1_broker_p16']->register_target(array('target_type'=>'plugin','installed_file'=>'/during.php','provider_code'=>'github','repository_locator'=>'acme/during','repository_identity'=>'2','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null)); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(fn(array $submission): array=>$this->result($submission),$submissions)); }
	public function register_target(array $submission): array { $GLOBALS['p02_target_ids'][]=$submission['submission_id']; return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); }
};
PHP
		);
		$result = $this->probe(
			<<<'PHP'
require $data['copy'] . '/bootstrap.php';
$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$GLOBALS['p02_target_ids']=array();
$first=$broker->register_target(array('target_type'=>'plugin','installed_file'=>'/first.php','provider_code'=>'github','repository_locator'=>'acme/first','repository_identity'=>'1','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null));
$outer=$broker->activate(array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0'));
$after=$broker->register_target(array('target_type'=>'plugin','installed_file'=>'/after.php','provider_code'=>'github','repository_locator'=>'acme/after','repository_identity'=>'3','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null));
$again=$broker->activate(array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0'));
echo json_encode(array('first'=>$first,'inner'=>$GLOBALS['p02_inner'],'outer'=>$outer,'after'=>$after,'again'=>$again,'boot'=>$GLOBALS['p02_boot_ids'],'targets'=>$GLOBALS['p02_target_ids'],'submissions'=>$broker->diagnostics()['submission_count']));
PHP,
			array( 'copy' => $copy )
		);

		self::assertTrue( $result['first']['accepted'] );
		self::assertFalse( $result['inner']['loaded'] );
		self::assertSame( 'activating', $result['inner']['state'] );
		self::assertSame( 'activation_in_progress', $result['inner']['code'] );
		self::assertTrue( $result['outer']['loaded'] );
		self::assertSame( array( 1 ), $result['boot'] );
		self::assertSame( array( 2, 3 ), $result['targets'] );
		self::assertSame( 3, $result['submissions'] );
		self::assertFalse( $result['after']['accepted'] );
		self::assertSame( 'target_composition_failed', $result['after']['code'] );
		self::assertTrue( $result['again']['loaded'] );
		self::assertSame( 'runtime_active', $result['again']['code'] );
	}

	public function test_chained_submissions_appended_during_activation_drain_all_complete(): void {
		$copy   = $this->package(
			'chained-drain',
			<<<'PHP'
<?php
return new class {
	private function result(array $submission): array { return array('submission_id'=>$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); }
	public function boot(array $environment, array $submissions): array { unset($environment); $GLOBALS['p02_boot_ids']=array_column($submissions,'submission_id'); $GLOBALS['ran_wp_release_updater_v1_broker_p16']->register_target(array('target_type'=>'plugin','installed_file'=>'/second.php','provider_code'=>'github','repository_locator'=>'acme/second','repository_identity'=>'2','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null)); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(fn(array $submission): array=>$this->result($submission),$submissions)); }
	public function register_target(array $submission): array { $GLOBALS['p02_target_ids'][]=$submission['submission_id']; if (2 === $submission['submission_id']) { $GLOBALS['ran_wp_release_updater_v1_broker_p16']->register_target(array('target_type'=>'plugin','installed_file'=>'/third.php','provider_code'=>'github','repository_locator'=>'acme/third','repository_identity'=>'3','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null)); } return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); }
};
PHP
		);
		$result = $this->probe(
			<<<'PHP'
require $data['copy'] . '/bootstrap.php';
$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$GLOBALS['p02_target_ids']=array();
$broker->register_target(array('target_type'=>'plugin','installed_file'=>'/first.php','provider_code'=>'github','repository_locator'=>'acme/first','repository_identity'=>'1','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null));
$activation=$broker->activate(array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0'));
echo json_encode(array('activation'=>$activation,'boot'=>$GLOBALS['p02_boot_ids'],'targets'=>$GLOBALS['p02_target_ids'],'status3'=>$broker->target_status(3)));
PHP,
			array( 'copy' => $copy )
		);

		self::assertTrue( $result['activation']['loaded'] );
		self::assertSame( array( 1 ), $result['boot'] );
		self::assertSame( array( 2, 3 ), $result['targets'] );
		self::assertSame( 'target_composition_failed', $result['status3']['code'] );
		self::assertSame( 'inactive', $result['status3']['state'] );
	}

	public function test_active_candidate_idempotency_and_terminal_inactive_target_and_activation_remain_passive(): void {
		$copy   = $this->package( 'active', $this->runtime() );
		$unseen = $this->package( 'unseen', $this->runtime() );
		$result = $this->probe(
			<<<'PHP'
require $data['copy'] . '/bootstrap.php';
$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$environment=array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0');
$active=$broker->activate($environment);
$candidateCountBefore=$broker->diagnostics()['candidate_count'];
$known=$broker->register_candidate($data['copy'].'/runtime-copy.json');
$unseen=$broker->register_candidate($data['unseen'].'/runtime-copy.json');
$unseenAgain=$broker->register_candidate($data['unseen'].'/runtime-copy.json');
$activeDiagnostics=$broker->diagnostics();
$inactive=new RAN\WPReleaseUpdater\V1\Runtime\RequestBroker();
$inactive->register_candidate($data['copy'].'/runtime-copy.json');
$firstInactive=$inactive->activate(array('php_version'=>array(),'runtime_protocol' => 16,'wordpress_version'=>'6.8.0'));
$knownInactive=$inactive->register_candidate($data['copy'].'/runtime-copy.json');
$targetInactive=$inactive->register_target(array('target_type'=>'plugin','installed_file'=>'/inactive.php','provider_code'=>'github','repository_locator'=>'acme/inactive','repository_identity'=>'4','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null));
$againInactive=$inactive->activate($environment);
echo json_encode(array('active'=>$active,'known'=>$known,'unseen'=>$unseen,'unseen_again'=>$unseenAgain,'candidate_count_before'=>$candidateCountBefore,'candidate_count_after'=>$activeDiagnostics['candidate_count'],'active_diagnostics'=>$activeDiagnostics['diagnostics'],'first_inactive'=>$firstInactive,'known_inactive'=>$knownInactive,'target_inactive'=>$targetInactive,'again_inactive'=>$againInactive,'inactive_diagnostics'=>$inactive->diagnostics()['diagnostics']));
PHP,
			array(
				'copy'   => $copy,
				'unseen' => $unseen,
			)
		);

		self::assertTrue( $result['active']['loaded'] );
		self::assertTrue( $result['known'] );
		self::assertFalse( $result['unseen'] );
		self::assertFalse( $result['unseen_again'] );
		self::assertSame( $result['candidate_count_before'], $result['candidate_count_after'] );
		self::assertSame( array( array( 'code' => 'late_candidate_rejected' ) ), $result['active_diagnostics'] );
		self::assertSame( 'runtime_environment_invalid', $result['first_inactive']['code'] );
		self::assertFalse( $result['known_inactive'] );
		self::assertFalse( $result['target_inactive']['accepted'] );
		self::assertSame( 'runtime_environment_invalid', $result['target_inactive']['code'] );
		self::assertFalse( $result['again_inactive']['loaded'] );
		self::assertSame( 'runtime_environment_invalid', $result['again_inactive']['code'] );
		self::assertSame( array( array( 'code' => 'runtime_environment_invalid' ) ), $result['inactive_diagnostics'] );
	}

	public function test_runtime_load_failure_has_stable_terminal_state_and_projection(): void {
		$load        = $this->package( 'load-failure', "<?php\nthrow new RuntimeException('load');\n" );
		$load_result = $this->probe(
			<<<'PHP'
require $data['load'] . '/bootstrap.php';
$load=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$queued=$load->register_target(array('target_type'=>'plugin','installed_file'=>'/queued.php','provider_code'=>'github','repository_locator'=>'acme/queued','repository_identity'=>'7','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null,'maximum_artifact_bytes'=>52428800,'operation_guard'=>null,'native_mutation_begin'=>null,'native_mutation_complete'=>null,'descriptor_admission'=>null));
$environment=array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0');
$firstLoad=$load->activate($environment);
$statusLoad=$load->target_status($queued['submission_id']);
$againLoad=$load->activate($environment);
echo json_encode(array('first_load'=>$firstLoad,'status_load'=>$statusLoad,'again_load'=>$againLoad));
PHP,
			array( 'load' => $load )
		);
		self::assertSame( 'runtime_load_failed', $load_result['first_load']['code'] );
		self::assertSame( 'runtime_load_failed', $load_result['status_load']['code'] );
		self::assertSame( 'runtime_load_failed', $load_result['again_load']['code'] );
	}

	public function test_queued_registrar_handle_does_not_resubmit_after_terminal_composition_failure(): void {
		$copy   = $this->package( 'terminal-handle', $this->runtime() );
		$result = $this->probe(
			<<<'PHP'
$registrar=require $data['copy'] . '/bootstrap.php';
$handle=$registrar->plugin('/terminal.php','acme/terminal','8','github');
$first=$handle->register();
$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0'));
$second=$handle->register();
echo json_encode(array('first'=>$first,'second'=>$second,'status'=>$handle->status(),'submissions'=>$broker->diagnostics()['submission_count']));
PHP,
			array( 'copy' => $copy )
		);

		self::assertTrue( $result['first'] );
		self::assertFalse( $result['second'] );
		self::assertSame( 'target_composition_failed', $result['status']['code'] );
		self::assertSame( 1, $result['submissions'] );
	}

	public function test_registrar_handle_registers_only_one_submission(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar=require $data['bootstrap'];
$handle=$registrar->plugin('/single.php','acme/single','5','github');
$first=$handle->register();
$second=$handle->register();
echo json_encode(array('first'=>$first,'second'=>$second,'submissions'=>$GLOBALS['ran_wp_release_updater_v1_broker_p16']->diagnostics()['submission_count']));
PHP,
			array( 'bootstrap' => dirname( __DIR__, 2 ) . '/bootstrap.php' )
		);

		self::assertTrue( $result['first'] );
		self::assertTrue( $result['second'] );
		self::assertSame( 1, $result['submissions'] );
	}

	public function test_retained_broker_and_handle_are_passive_after_replacement_and_other_terminal_states_stay_truthful(): void {
		$active               = $this->package( 'retained-active', $this->active_runtime() );
		$unseen               = $this->package( 'retained-unseen', $this->runtime() );
		$load                 = $this->package( 'retained-load', "<?php\nthrow new RuntimeException('load');\n" );
		$composition          = $this->package( 'retained-composition', $this->runtime() );
		$stale                = $this->probe(
			<<<'PHP'
$environment=array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0');
$registrar=require $data['active'] . '/bootstrap.php';$handle=$registrar->plugin('/active.php','acme/active','1','github');$handle->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate($environment);$before=$broker->diagnostics();$GLOBALS['ran_wp_release_updater_v1_broker_p16']=new stdClass();$stale=array('known'=>$broker->register_candidate($data['active'].'/runtime-copy.json'),'unseen'=>$broker->register_candidate($data['unseen'].'/runtime-copy.json'),'target'=>$broker->register_target(array('target_type'=>'plugin','installed_file'=>'/late.php','provider_code'=>'github','repository_locator'=>'acme/late','repository_identity'=>'2','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null)),'refresh'=>$handle->refresh(),'status'=>$handle->status(),'diagnostics'=>$handle->diagnostics(),'again'=>$broker->activate($environment),'counts'=>$broker->diagnostics());
echo json_encode(array('before'=>$before,'stale'=>$stale));
PHP,
			array(
				'active' => $active,
				'unseen' => $unseen,
			)
		);
		$load_terminal        = $this->probe(
			<<<'PHP'
$environment=array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0');
$loadRegistrar=require $data['load'].'/bootstrap.php';$loadHandle=$loadRegistrar->plugin('/load.php','acme/load','3','github');$loadHandle->register();$loadBroker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$loadBroker->activate($environment);$terminal=array('candidate'=>$loadBroker->register_candidate($data['load'].'/runtime-copy.json'),'target'=>$loadBroker->register_target(array('target_type'=>'plugin','installed_file'=>'/after-load.php','provider_code'=>'github','repository_locator'=>'acme/after-load','repository_identity'=>'4','channel'=>'stable','update_policy'=>'manual','credential_resolver'=>null)),'again'=>$loadBroker->activate($environment),'status'=>$loadHandle->status(),'counts'=>$loadBroker->diagnostics());
echo json_encode($terminal);
PHP,
			array( 'load' => $load )
		);
		$composition_terminal = $this->probe(
			<<<'PHP'
$environment=array('php_version'=>'8.2.0','runtime_protocol' => 16,'wordpress_version'=>'6.8.0');
$compositionRegistrar=require $data['composition'].'/bootstrap.php';$compositionHandle=$compositionRegistrar->plugin('/composition.php','acme/composition','5','github');$compositionHandle->register();$compositionBroker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$compositionBroker->activate($environment);$terminal=array('again'=>$compositionHandle->register(),'status'=>$compositionHandle->status(),'diagnostics'=>$compositionHandle->diagnostics(),'candidate'=>$compositionBroker->register_candidate($data['composition'].'/runtime-copy.json'),'activation'=>$compositionBroker->activate($environment),'counts'=>$compositionBroker->diagnostics());
echo json_encode($terminal);
PHP,
			array( 'composition' => $composition )
		);

		self::assertTrue( $stale['before']['activation_attempted'] );
		self::assertFalse( $stale['stale']['known'] );
		self::assertFalse( $stale['stale']['unseen'] );
		self::assertFalse( $stale['stale']['target']['accepted'] );
		self::assertSame( 'protocol_conflict_inactive', $stale['stale']['target']['code'] );
		self::assertFalse( $stale['stale']['refresh'] );
		self::assertSame( 'protocol_conflict_inactive', $stale['stale']['status']['code'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $stale['stale']['diagnostics']['diagnostics'] );
		self::assertSame( 'protocol_conflict_inactive', $stale['stale']['again']['code'] );
		self::assertSame( $stale['before']['candidate_count'], $stale['stale']['counts']['candidate_count'] );
		self::assertSame( $stale['before']['submission_count'], $stale['stale']['counts']['submission_count'] );
		self::assertSame( 'runtime_load_failed', $load_terminal['status']['code'] );
		self::assertFalse( $load_terminal['candidate'] );
		self::assertSame( 'runtime_load_failed', $load_terminal['target']['code'] );
		self::assertSame( 'runtime_load_failed', $load_terminal['again']['code'] );
		self::assertSame( 'target_composition_failed', $composition_terminal['status']['code'] );
		self::assertFalse( $composition_terminal['again'] );
		self::assertTrue( $composition_terminal['candidate'] );
		self::assertTrue( $composition_terminal['activation']['loaded'] );
	}

	public function test_active_handle_projects_update_completed_diagnostics_without_terminalising_the_broker(): void {
		$copy   = $this->package( 'update-completed-diagnostics', $this->update_completed_runtime() );
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['copy'] . '/bootstrap.php';
$handle = $registrar->plugin( '/completed.php', 'acme/completed', '9', 'github' );
$handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate( array( 'php_version' => '8.2.0', 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$diagnostics = $handle->diagnostics();
$status = $handle->status();
$brokerDiagnostics = $broker->diagnostics();
echo json_encode( array( 'diagnostics' => $diagnostics, 'status' => $status, 'broker' => $brokerDiagnostics ) );
PHP,
			array( 'copy' => $copy )
		);

		self::assertSame( array( array( 'code' => 'update_completed' ) ), $result['diagnostics']['diagnostics'] );
		self::assertSame( 'active', $result['status']['state'] );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['broker']['state'] );
		self::assertNotContains( array( 'code' => 'runtime_handoff_invalid' ), $result['broker']['diagnostics'] );
	}

	private function active_runtime(): string {
		return <<<'PHP'
<?php
final class P02ActiveHandle { public function status(): array { return array('state'=>'active','declaration_accepted'=>true,'hooks_registered'=>true,'code'=>'target_active','native'=>array('candidate_header_version'=>null,'candidate_tag'=>null,'candidate_validation_code'=>null,'candidate_version'=>null,'failure_code'=>null,'installed_version'=>null,'last_check'=>null,'offered_release_identity'=>null,'offered_version'=>null,'relationship'=>null,'last_native_outcome'=>null)); } public function diagnostics(): array { return array('state'=>'active','diagnostics'=>array()); } public function refresh(): bool { return true; } }
return new class { private function result(array $s): array { return array('submission_id'=>$s['submission_id'],'accepted'=>true,'code'=>'target_active','target_key'=>str_repeat('a',64),'target_handle'=>new P02ActiveHandle()); } public function boot(array $e,array $s): array { return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(fn(array $v): array=>$this->result($v),$s)); } public function register_target(array $s): array { return $this->result($s); } public function release_source(array $d): array { unset($d); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); } };
PHP;
	}

	public function test_inactive_handle_does_not_expose_a_cached_outcome_without_current_binding_evidence(): void {
		$outcome = array(
			'outcome'            => 'uncertain',
			'source'             => 'release_updater',
			'wordpress_code'     => null,
			'release_identity'   => 'release:2',
			'version'            => '2.0.0',
			'last_observed_step' => null,
			'recorded_at'        => 100,
		);
		$runtime = str_replace( '<?php', '<?php require_once __DIR__ . "/src/Contract/ReleaseVersion.php";', $this->update_completed_runtime() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Export a literal outcome into the isolated executable fixture; this is not debug output.
		$runtime = str_replace( "'last_native_outcome' => null", "'last_native_outcome' => " . var_export( $outcome, true ), $runtime );
		$copy    = $this->package( 'retained-outcome', $runtime );
		$result  = $this->probe(
			<<<'PHP'
$r = require $data['copy'] . '/bootstrap.php';
$h = $r->plugin('/completed.php', 'acme/completed', '9', 'github');
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0']);
$before = $h->status();
$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new stdClass();
echo json_encode(['before' => $before, 'after' => $h->status()]);
PHP,
			array( 'copy' => $copy )
		);
		self::assertSame( $outcome, $result['before']['native']['last_native_outcome'] );
		self::assertSame( 'inactive', $result['after']['state'] );
		self::assertNull( $result['after']['native']['last_native_outcome'] );
	}

	private function update_completed_runtime(): string {
		return <<<'PHP'
<?php
final class P02UpdateCompletedHandle
{
	public function status(): array
	{
		return array(
			'state' => 'active',
			'declaration_accepted' => true,
			'hooks_registered' => true,
			'code' => 'target_active',
			'native' => array(
				'candidate_header_version' => null,
				'candidate_tag' => null,
				'candidate_validation_code' => null,
				'candidate_version' => null,
				'failure_code' => null,
				'installed_version' => null,
				'last_check' => null,
				'offered_release_identity' => null, 'offered_version' => null,
				'relationship' => null,
			'last_native_outcome' => null,
			),
		);
	}

	public function diagnostics(): array
	{
		return array( 'state' => 'active', 'diagnostics' => array( array( 'code' => 'update_completed' ) ) );
	}

	public function refresh(): bool
	{
		return true;
	}
}

return new class {
	private function result( array $submission ): array
	{
		return array(
			'submission_id' => $submission['submission_id'],
			'accepted' => true,
			'code' => 'target_active',
			'target_key' => str_repeat( 'b', 64 ),
			'target_handle' => new P02UpdateCompletedHandle(),
		);
	}

	public function boot( array $environment, array $submissions ): array
	{
		unset( $environment );
		return array( 'accepted' => true, 'code' => 'runtime_active', 'results' => array_map( fn( array $submission ): array => $this->result( $submission ), $submissions ) );
	}

	public function register_target( array $submission ): array
	{
		return $this->result( $submission );
	}

	public function release_source( array $declaration ): array
	{
		unset( $declaration );
		return array( 'accepted' => false, 'code' => 'unsupported_provider', 'source_handle' => null );
	}
};
PHP;
	}

	private function runtime(): string {
		return <<<'PHP'
<?php
return new class {
	private function result(array $submission): array { return array('submission_id'=>$submission['submission_id'],'accepted'=>false,'code'=>'target_composition_failed','target_key'=>null,'target_handle'=>null); }
	public function boot(array $environment, array $submissions): array { unset($environment); return array('accepted'=>true,'code'=>'runtime_active','results'=>array_map(fn(array $submission): array=>$this->result($submission),$submissions)); }
	public function register_target(array $submission): array { return $this->result($submission); }
	public function release_source(array $declaration): array { unset($declaration); return array('accepted'=>false,'code'=>'unsupported_provider','source_handle'=>null); }
};
PHP;
	}

	private function package( string $name, string $runtime ): string {
		$root = $this->root . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root . '/src/Runtime', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Include the real version validator needed by non-null outcome fixtures.
		mkdir( $root . '/src/Contract', 0700, true );
		copy( dirname( __DIR__, 2 ) . '/src/Contract/ReleaseVersion.php', $root . '/src/Contract/ReleaseVersion.php' );
		copy( dirname( __DIR__, 2 ) . '/bootstrap.php', $root . '/bootstrap.php' );
		copy( dirname( __DIR__, 2 ) . '/json-manifest.php', $root . '/json-manifest.php' );
		copy( dirname( __DIR__, 2 ) . '/src/Runtime/RequestBroker.php', $root . '/src/Runtime/RequestBroker.php' );
		copy( dirname( __DIR__, 2 ) . '/src/Runtime/RequestProtocolValidator.php', $root . '/src/Runtime/RequestProtocolValidator.php' );
		copy( dirname( __DIR__, 2 ) . '/src/Runtime/SelectedRuntimeState.php', $root . '/src/Runtime/SelectedRuntimeState.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', $runtime );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$root . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_version'  => '0.1.0-beta.2',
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

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		$file = $this->root . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		file_put_contents( $file, '<?php $data=' . var_export( $data, true ) . ';' . $body );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp' ) . ' ' . escapeshellarg( $file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}
}
