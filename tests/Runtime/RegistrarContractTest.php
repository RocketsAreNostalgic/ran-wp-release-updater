<?php
/**
 * Consolidated registrar API, custom-source, JSON manifest, and lazy-loading contract tests.
 *
 * Merges the evolutionary registrar suites covering concise registration, unified
 * signatures, duck-typed custom sources, Update URI inference, cutoff deferral,
 * coexistence with older protocol-16 copies, and front-end/admin classmap loading.
 *
 * @package RAN\WPReleaseUpdater\V1\Tests\Runtime
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Tests\Support\RuntimeProbeHarness;

/**
 * Verifies registrar signatures, target validation, cutoffs, custom sources, manifests, and runtime loading.
 */
final class RegistrarContractTest extends TestCase {

	private const EVENT_COLLECTOR_STUB = <<<'PHP'
$GLOBALS['ran_events'] = array();
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
	}
}
PHP;

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = RuntimeProbeHarness::create_workspace( 'registrar-contract' );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		RuntimeProbeHarness::remove_tree( $this->root );
	}

	public function test_shared_folder_lengths_reach_native_registration_for_plugins_and_themes(): void {
		$this->seed_concise_fixtures();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 100, 101, 191 ) as $length ) {
				$result = $this->concise_probe(
					<<<'PHP'
$folder=str_repeat('A',$data['length']);$original=dirname($data[$data['type']]);$destination=dirname($original).'/'.$folder;rename($original,$destination);
$file=$destination.'/'.basename($data[$data['type']]);if($data['type']==='theme')file_put_contents($file,str_replace('Theme Name: Example Theme','Theme Name: Example Theme'."\nTemplate: ".str_repeat('P',$data['length']),file_get_contents($file)));$r=require $data['bootstrap'];
$h=$r->{$data['type']}($file,$data['type']==='plugin'?'acme/example':'acme/example-theme','123456789','github');$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);
$status=$h->status();if($data['type']==='theme')file_put_contents($file,preg_replace('/\nTemplate: P+/', '', file_get_contents($file)));rename($destination,$original);echo json_encode(['code'=>$status['code']]);
PHP,
					array(
						'type'   => $type,
						'length' => $length,
					)
				);
				self::assertSame( 'target_active', $result['code'], $type . ' ' . $length );
			}
		}
	}

	public function test_working_copy_protection_blocks_plugin_and_theme_hooks_with_closed_status(): void {
		$this->seed_concise_fixtures();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$result = $this->concise_probe(
				<<<'PHP'
class WP_Error { public function __construct(public string $code, public string $message) {} public function get_error_code(): string { return $this->code; } }
$r=require $data['bootstrap'];
$h=$r->{$data['type']}($data[$data['type']],$data['type']==='plugin' ? 'acme/example' : 'acme/example-theme','123456789','github');
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);
file_put_contents(dirname($data[$data['type']]).'/.git','gitdir: metadata');
$extra=$data['type']==='plugin' ? ['plugin'=>'plugin/plugin.php'] : ['theme'=>'theme'];
foreach($GLOBALS['p0_1_hooks'] as $hook) { if($hook['hook']==='upgrader_pre_download') { $error=($hook['callback'])(false,'unused',null,$extra); } }
echo json_encode(['error'=>$error->get_error_code(),'status'=>$h->status(),'diagnostics'=>$h->diagnostics()]);
PHP,
				array( 'type' => $type )
			);
			self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result['error'] );
			self::assertSame( 'target_is_working_copy', $result['status']['native']['failure_code'] );
			self::assertContains( array( 'code' => 'target_is_working_copy' ), $result['diagnostics']['diagnostics'] );
		}
	}

	public function test_plugin_theme_and_managed_theme_declarations_activate_without_resolving_credentials(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$calls=0;$registrar=require $data['bootstrap'];$plugin=$registrar->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',static function()use(&$calls){++$calls;return 'secret';});$theme=$registrar->theme($data['theme'],'acme/example-theme','234567890','github','prerelease','automatic');$manager=$registrar->theme($data['manager'],'acme/managed-theme','345678901','github','stable','disabled');$forced=$registrar->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','forced-off',static function()use(&$calls){++$calls;return 'secret';});$plugin->register();$theme->register();$manager->register();$forced->register();$activated=$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode(['activation'=>$activated['code'],'plugin'=>$plugin->status()['code'],'theme'=>$theme->status()['code'],'manager'=>$manager->status()['code'],'forced'=>$forced->status()['code'],'credentials'=>$calls]);
PHP
		);
		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertSame( 'target_active', $result['plugin'] );
		self::assertSame( 'target_active', $result['theme'] );
		self::assertSame( 'target_active', $result['manager'] );
		self::assertSame( 'target_active', $result['forced'] );
		self::assertSame( 0, $result['credentials'] );
	}

	public function test_guarded_registrar_clones_and_callback_identity_are_preserved(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$guard=static fn()=>true;$begin=static fn()=> 'owner';$complete=static function(){};$g=$r->with_operation_guard($guard)->with_native_mutation_callbacks($begin,$complete);$first=$g->plugin($data['plugin'],'acme/example','123456789','github');$duplicate=$g->plugin($data['plugin'],'acme/example','123456789','github');$conflict=$g->with_operation_guard(static fn()=>true)->plugin($data['plugin'],'acme/example','123456789','github');$incomplete=$r->with_operation_guard($guard)->theme($data['theme'],'acme/example-theme','234567890','github');$standalone=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github');foreach([$first,$duplicate,$conflict,$incomplete,$standalone]as$h){$h->register();}$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);echo json_encode(array_map(static fn($h)=>$h->status()['code'],[$first,$duplicate,$conflict,$incomplete,$standalone]));
PHP
		);
		self::assertSame( array( 'target_active', 'target_active', 'target_declaration_conflict', 'target_active', 'target_active' ), $result );
	}

	public function test_theme_directories_retain_values_with_sparse_and_string_keys(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$GLOBALS['wp_theme_directories']=[7=>$data['root'],'ignored'=>null];$registrar=require $data['bootstrap'];$theme=$registrar->theme($data['theme'],'acme/example-theme','234567890','github','stable','automatic');$theme->register();$activated=$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);echo json_encode(['activation'=>$activated['code'],'theme'=>$theme->status()['code'],'keys'=>array_keys($GLOBALS['wp_theme_directories'])]);
PHP
		);
		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertSame( 'target_active', $result['theme'] );
		self::assertSame( array( 7, 'ignored' ), $result['keys'] );
	}

	public function test_invalid_unsupported_and_dot_repository_declarations_stay_passive(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$registrar=require $data['bootstrap'];$unsupported=$registrar->plugin($data['plugin'],'acme/example','123456789','gitlab');$missing=$registrar->plugin($data['root'].'/missing.php','acme/example','123456789','github');$missingUnsupported=$registrar->plugin($data['root'].'/missing.php','acme/example','123456789','gitlab');$invalid=$registrar->plugin($data['plugin'],'bad locator','abc','github','stable','nope');$dot=$registrar->plugin($data['plugin'],'acme/.','123456789','github');$dotdot=$registrar->plugin($data['plugin'],'acme/..','123456789','github');foreach([$unsupported,$missing,$missingUnsupported,$invalid,$dot,$dotdot]as$h){$h->register();}$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$lateInvalid=$registrar->plugin($data['plugin'],'bad locator','abc','github','stable','nope')->register();echo json_encode(['unsupported'=>$unsupported->status()['code'],'missing'=>$missing->status()['code'],'missingUnsupported'=>$missingUnsupported->status()['code'],'invalid_code'=>$invalid->status()['code'],'invalid_accepted'=>$invalid->status()['declaration_accepted'],'invalid_retry'=>$invalid->register(),'dot'=>$dot->status()['code'],'dotdot'=>$dotdot->status()['code'],'late_invalid'=>$lateInvalid,'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP
		);
		self::assertSame( 'unsupported_provider', $result['unsupported'] );
		self::assertSame( 'installed_file_missing', $result['missing'] );
		self::assertSame( 'installed_file_missing', $result['missingUnsupported'] );
		self::assertSame( 'repository_locator_invalid', $result['invalid_code'] );
		self::assertFalse( $result['invalid_accepted'] );
		self::assertFalse( $result['invalid_retry'] );
		self::assertSame( 'repository_locator_invalid', $result['dot'] );
		self::assertSame( 'repository_locator_invalid', $result['dotdot'] );
		self::assertFalse( $result['late_invalid'] );
		self::assertSame( 0, $result['hooks'] );
	}

	public function test_artifact_limit_is_target_local_and_invalid_values_stay_passive(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$first=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',null,83886080);$duplicate=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',null,83886080);$conflict=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',null,104857600);$invalid=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',null,0);$numeric=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',null,'83886080');$fractional=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',null,83886080.5);$boolean=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',null,true);foreach([$first,$duplicate,$conflict,$invalid,$numeric,$fractional,$boolean]as$h){$h->register();}$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode(['first'=>$first->status()['code'],'duplicate'=>$duplicate->status()['code'],'conflict'=>$conflict->status()['code'],'invalid'=>$invalid->status()['code'],'invalid_diagnostics'=>$invalid->diagnostics(),'numeric'=>$numeric->status()['code'],'fractional'=>$fractional->status()['code'],'boolean'=>$boolean->status()['code'],'logical'=>$GLOBALS['ran_wp_release_updater_v1_broker_p16']->diagnostics()['logical_target_count']]);
PHP
		);

		self::assertSame( 'target_active', $result['first'] );
		self::assertSame( 'target_active', $result['duplicate'] );
		self::assertSame( 'target_declaration_conflict', $result['conflict'] );
		self::assertSame( 'maximum_artifact_bytes_invalid', $result['invalid'] );
		self::assertSame(
			array(
				'state'       => 'inactive',
				'diagnostics' => array( array( 'code' => 'maximum_artifact_bytes_invalid' ) ),
			),
			$result['invalid_diagnostics']
		);
		self::assertSame( 'maximum_artifact_bytes_invalid', $result['numeric'] );
		self::assertSame( 'maximum_artifact_bytes_invalid', $result['fractional'] );
		self::assertSame( 'maximum_artifact_bytes_invalid', $result['boolean'] );
		self::assertSame( 1, $result['logical'] );
	}

	public function test_operation_cutoff_defers_only_new_same_type_targets_and_keeps_the_other_type_open(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$calls=0;$resolver=static function()use(&$calls){++$calls;return 'secret';};$r=require $data['bootstrap'];$before=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',$resolver);$before->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);foreach($GLOBALS['p0_1_hooks'] as $registered){if('upgrader_package_options'===$registered['hook']){($registered['callback'])(['hook_extra'=>['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']]);}}$during=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',$resolver);$duplicate=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','manual',$resolver);$conflict=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','automatic',$resolver);$theme=$r->theme($data['manager'],'acme/managed-theme','345678901','github','stable','manual',$resolver);$during->register();$duplicate->register();$conflict->register();$theme->register();echo json_encode(['before'=>$before->status(),'during'=>$during->status(),'duplicate'=>$duplicate->status(),'conflict'=>$conflict->status(),'theme'=>$theme->status(),'deferred_refresh'=>$during->refresh(),'logical'=>$broker->diagnostics()['logical_target_count'],'hooks'=>count($GLOBALS['p0_1_hooks']),'calls'=>$calls,'during_diagnostics'=>$during->diagnostics()]);
PHP
		);

		self::assertSame( 'target_active', $result['before']['code'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['during']['code'] );
		self::assertSame( 'deferred', $result['during']['state'] );
		self::assertFalse( $result['during']['hooks_registered'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['duplicate']['code'] );
		self::assertSame( 'target_declaration_conflict', $result['conflict']['code'] );
		self::assertSame( 'target_active', $result['theme']['code'] );
		self::assertFalse( $result['deferred_refresh'] );
		self::assertSame( 3, $result['logical'] );
		self::assertSame( 33, $result['hooks'] );
		self::assertSame( 0, $result['calls'] );
		self::assertSame(
			array(
				'state'       => 'deferred',
				'diagnostics' => array( array( 'code' => 'declaration_deferred_operation_started' ) ),
			),
			$result['during_diagnostics']
		);
	}

	public function test_c01_two_pre_admitted_plugins_continue_through_the_same_type_cutoff(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$first=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','disabled');$second=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable','disabled');$first->register();$second->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);foreach($GLOBALS['p0_1_hooks'] as $registered){if('update_plugins_github.com'===$registered['hook']){($registered['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'plugin/plugin.php',[]);($registered['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/forced-plugin'],'forced-plugin/main.php',[]);}}$late=$r->plugin($data['late'],'acme/late-plugin','567890123','github','stable','disabled');$late->register();echo json_encode(['first'=>$first->status(),'second'=>$second->status(),'late'=>$late->status(),'hooks'=>count($GLOBALS['p0_1_hooks']),'logical'=>$broker->diagnostics()['logical_target_count']]);
PHP
		);

		self::assertSame( 'target_active', $result['first']['code'] );
		self::assertSame( 'target_active', $result['second']['code'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['late']['code'] );
		self::assertSame( 34, $result['hooks'] );
		self::assertSame( 3, $result['logical'] );
	}

	public function test_c02_declaration_reentered_by_the_first_target_filter_is_deferred_and_does_not_join_later_callbacks(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$first=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','disabled');$first->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$late=null;$runs=0;foreach($GLOBALS['p0_1_hooks'] as $registered){if('update_plugins_github.com'===$registered['hook']){($registered['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'plugin/plugin.php',[]);$late=$r->plugin($data['late'],'acme/late-plugin','567890123','github','stable','disabled');$late->register();($registered['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'plugin/plugin.php',[]);++$runs;}}echo json_encode(['first'=>$first->status(),'late'=>$late->status(),'late_diagnostics'=>$late->diagnostics(),'runs'=>$runs,'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP
		);

		self::assertSame( 'target_active', $result['first']['code'] );
		self::assertSame( 'declaration_deferred_operation_started', $result['late']['code'] );
		self::assertSame( 'deferred', $result['late']['state'] );
		self::assertFalse( $result['late']['hooks_registered'] );
		self::assertSame(
			array(
				'state'       => 'deferred',
				'diagnostics' => array( array( 'code' => 'declaration_deferred_operation_started' ) ),
			),
			$result['late_diagnostics']
		);
		self::assertSame( 1, $result['runs'] );
		self::assertSame( 17, $result['hooks'] );
	}

	public function test_c04_fresh_request_declaration_is_not_deferred_by_a_prior_request_cutoff(): void {
		$this->seed_concise_fixtures();
		$first = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$h=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','disabled');$h->register();$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);foreach($GLOBALS['p0_1_hooks'] as $registered){if('update_plugins_github.com'===$registered['hook']){($registered['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'plugin/plugin.php',[]);}}echo json_encode($h->status());
PHP
		);
		$fresh = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$h=$r->plugin($data['late'],'acme/late-plugin','567890123','github','stable','disabled');$h->register();$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode($h->status());
PHP
		);

		self::assertSame( 'target_active', $first['code'] );
		self::assertSame( 'target_active', $fresh['code'] );
		self::assertTrue( $fresh['hooks_registered'] );
	}

	public function test_canonical_equivalent_installed_uri_activates_and_mismatch_fails_closed_on_check(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$equal=$r->plugin($data['canonical'],'acme/example','123456789','github','stable','disabled');$different=$r->plugin($data['mismatch'],'acme/example','123456789','github','stable','disabled');$equal->register();$different->register();$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);foreach($GLOBALS['p0_1_hooks'] as $hook){if('update_plugins_github.com'===$hook['hook']){($hook['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'canonical/plugin.php',[]);($hook['callback'])(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'mismatch/plugin.php',[]);}}echo json_encode(['equal'=>$equal->status()['code'],'equal_failure'=>$equal->status()['native']['failure_code'],'different'=>$different->status()['code'],'different_failure'=>$different->status()['native']['failure_code']]);
PHP
		);
		self::assertSame( 'target_active', $result['equal'] );
		self::assertNull( $result['equal_failure'] );
		self::assertSame( 'target_active', $result['different'] );
		self::assertSame( 'installed_update_uri_mismatch', $result['different_failure'] );
	}

	public function test_canonical_duplicate_and_every_declaration_fact_conflict_without_invocation(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$calls=0;$firstResolver=static function()use(&$calls){++$calls;return 'first';};$otherResolver=static function()use(&$calls){++$calls;return 'other';};$r=require $data['bootstrap'];$first=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',$firstResolver);$duplicate=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',$firstResolver);$first->register();$duplicate->register();$conflicts=[];foreach([['gitlab','acme/example','123456789','stable','manual',$firstResolver],['github','acme/other','123456789','stable','manual',$firstResolver],['github','acme/example','987654321','stable','manual',$firstResolver],['github','acme/example','123456789','prerelease','manual',$firstResolver],['github','acme/example','123456789','stable','automatic',$firstResolver],['github','acme/example','123456789','stable','manual',$otherResolver]] as $facts){$h=$r->plugin($data['plugin'],$facts[1],$facts[2],$facts[0],$facts[3],$facts[4],$facts[5]);$h->register();$conflicts[]=$h;}$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$activation=$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode(['activation'=>$activation['code'],'first'=>$first->status()['code'],'duplicate'=>$duplicate->status()['code'],'conflicts'=>array_map(static fn($h)=>$h->status()['code'],$conflicts),'logical'=>$broker->diagnostics()['logical_target_count'],'hooks'=>count($GLOBALS['p0_1_hooks']),'calls'=>$calls]);
PHP
		);

		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertSame( 'target_active', $result['first'] );
		self::assertSame( 'target_active', $result['duplicate'] );
		self::assertSame( array_fill( 0, 6, 'target_declaration_conflict' ), $result['conflicts'] );
		self::assertSame( 1, $result['logical'] );
		self::assertSame( 17, $result['hooks'] );
		self::assertSame( 0, $result['calls'] );
	}

	public function test_resolver_identity_matrix_is_lazy_and_uses_callable_identity_rather_than_behaviour(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
final class P01InvokableResolver { public function __construct(private int &$calls) {} public function __invoke(): string { ++$this->calls; return 'secret'; } }
final class P01StaticResolver { public static int $calls = 0; public static function resolve(): string { ++self::$calls; return 'secret'; } }
final class P01ArrayResolver { public int $calls = 0; public function resolve(): string { ++$this->calls; return 'secret'; } }
$calls=0;$same=new P01InvokableResolver($calls);$different=new P01InvokableResolver($calls);$array=new P01ArrayResolver();$static=[P01StaticResolver::class,'resolve'];$staticString=P01StaticResolver::class.'::resolve';$freshA=static function()use(&$calls):string{++$calls;return 'same';};$freshB=static function()use(&$calls):string{++$calls;return 'same';};foreach(['null','invokable','static','static-string','array','fresh'] as $name){mkdir($data['root'].'/'.$name,0700,true);file_put_contents($data['root'].'/'.$name.'/main.php',"<?php\n/*\nPlugin Name: {$name}\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n*/\n");}$r=require $data['bootstrap'];$handles=[];foreach([['null',null],['null',null],['invokable',$same],['invokable',$same],['invokable',$different],['static',$static],['static',$static],['static-string',$staticString],['static-string',$staticString],['array',[$array,'resolve']],['array',[$array,'resolve']],['fresh',$freshA],['fresh',$freshB]] as [$name,$resolver]){$h=$r->plugin($data['root'].'/'.$name.'/main.php','acme/example','123456789','github','stable','manual',$resolver);$h->register();$handles[]=$h;}$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$activation=$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode(['activation'=>$activation['code'],'codes'=>array_map(static fn($h)=>$h->status()['code'],$handles),'logical'=>$broker->diagnostics()['logical_target_count'],'calls'=>$calls,'static'=>P01StaticResolver::$calls,'array'=>$array->calls,'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP
		);

		self::assertSame( 'runtime_active', $result['activation'] );
		self::assertSame( array( 'target_active', 'target_active', 'target_active', 'target_active', 'target_declaration_conflict', 'target_active', 'target_active', 'target_active', 'target_active', 'target_active', 'target_active', 'target_active', 'target_declaration_conflict' ), $result['codes'] );
		self::assertSame( 6, $result['logical'] );
		self::assertSame( 0, $result['calls'] );
		self::assertSame( 0, $result['static'] );
		self::assertSame( 0, $result['array'] );
		self::assertSame( 102, $result['hooks'] );
	}

	public function test_network_callback_matrix_is_read_once_and_does_not_use_blog_identity(): void {
		$this->seed_concise_fixtures();
		foreach ( array(
			'absent'   => null,
			'one'      => 1,
			'true'     => true,
			'false'    => false,
			'zero'     => 0,
			'negative' => -1,
			'string'   => '1',
			'throw'    => 'throw',
		) as $name => $network ) {
			$result = $this->concise_probe(
				<<<'PHP'
$calls=0;if (null !== $data['network']) { function get_current_network_id(): mixed { ++$GLOBALS['p0_network_calls']; if ('throw' === $GLOBALS['p0_network_value']) throw new RuntimeException('network'); return $GLOBALS['p0_network_value']; } } function get_current_blog_id(): int { return 999; } $GLOBALS['p0_network_calls']=0;$GLOBALS['p0_network_value']=$data['network'];$r=require $data['bootstrap'];$h=$r->plugin($data['plugin'],'acme/example','123456789','github');$h->register();$activation=$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$h->status();echo json_encode(['activation'=>$activation['code'],'target'=>$h->status()['code'],'calls'=>$GLOBALS['p0_network_calls'],'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP,
				array( 'network' => $network )
			);
			self::assertSame( 'runtime_active', $result['activation'], $name );
			self::assertSame( in_array( $name, array( 'absent', 'one' ), true ) ? 'target_active' : 'runtime_environment_invalid', $result['target'], $name );
			self::assertSame( 'absent' === $name ? 0 : 1, $result['calls'], $name );
			self::assertSame( in_array( $name, array( 'absent', 'one' ), true ) ? 17 : 0, $result['hooks'], $name );
		}
	}

	public function test_ambient_network_change_after_activation_does_not_retarget_handle(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
function get_current_network_id(): int { ++$GLOBALS['p0_network_calls']; return $GLOBALS['p0_network_value']; }
$GLOBALS['p0_network_calls']=0;$GLOBALS['p0_network_value']=17;$r=require $data['bootstrap'];$h=$r->plugin($data['plugin'],'acme/example','123456789','github');$h->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);$before=array_keys((new ReflectionProperty($broker,'target_handles'))->getValue($broker));$GLOBALS['p0_network_value']=23;$duplicate=$r->plugin($data['plugin'],'acme/example','123456789','github');$duplicate->register();$after=array_keys((new ReflectionProperty($broker,'target_handles'))->getValue($broker));echo json_encode(['before'=>$before,'after'=>$after,'status'=>$h->status()['code'],'duplicate'=>$duplicate->status()['code'],'calls'=>$GLOBALS['p0_network_calls'],'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP
		);
		self::assertCount( 1, $result['before'] );
		self::assertSame( $result['before'], $result['after'] );
		self::assertSame( 'target_active', $result['status'] );
		self::assertSame( 'target_active', $result['duplicate'] );
		self::assertSame( 1, $result['calls'] );
		self::assertSame( 17, $result['hooks'] );
	}

	public function test_logical_and_real_installed_aliases_share_one_target_handle_and_hook_set(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$actual=$data['root'].'/actual-store/alias';$logical=$data['root'].'/alias';mkdir($actual,0700,true);file_put_contents($actual.'/main.php',"<?php\n/*\nPlugin Name: Alias\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n*/\n");symlink($actual,$logical);$GLOBALS['wp_plugin_paths']=[$logical=>$actual];$r=require $data['bootstrap'];$first=$r->plugin($logical.'/main.php','acme/example','123456789','github');$second=$r->plugin($actual.'/main.php','acme/example','123456789','github');$first->register();$second->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$targets=(new ReflectionProperty($broker,'target_handles'))->getValue($broker);echo json_encode(['first'=>$first->status()['code'],'second'=>$second->status()['code'],'logical'=>$broker->diagnostics()['logical_target_count'],'hooks'=>count($GLOBALS['p0_1_hooks']),'one_handle'=>1===count($targets)]);
PHP
		);

		self::assertSame( 'target_active', $result['first'] );
		self::assertSame( 'target_active', $result['second'] );
		self::assertSame( 1, $result['logical'] );
		self::assertSame( 17, $result['hooks'] );
		self::assertTrue( $result['one_handle'] );
	}

	public function test_rejected_declaration_does_not_reserve_its_canonical_target(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$calls=0;$resolver=static function()use(&$calls){++$calls;return 'secret';};$r=require $data['bootstrap'];$rejected=$r->plugin($data['plugin'],'not a locator','123456789','github','stable','manual',$resolver);$accepted=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',$resolver);$rejected->register();$accepted->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);echo json_encode(['rejected'=>$rejected->status()['code'],'accepted'=>$accepted->status()['code'],'logical'=>$broker->diagnostics()['logical_target_count'],'hooks'=>count($GLOBALS['p0_1_hooks']),'calls'=>$calls]);
PHP
		);

		self::assertSame( 'repository_locator_invalid', $result['rejected'] );
		self::assertSame( 'target_active', $result['accepted'] );
		self::assertSame( 1, $result['logical'] );
		self::assertSame( 17, $result['hooks'] );
		self::assertSame( 0, $result['calls'] );
	}

	public function test_selected_handle_refresh_fails_closed_when_the_broker_identity_changes(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$registrar=require $data['bootstrap'];$plugin=$registrar->plugin($data['plugin'],'acme/example','123456789','github');$plugin->register();$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$GLOBALS['ran_wp_release_updater_v1_broker_p16']=new stdClass();echo json_encode(['refresh'=>$plugin->refresh(),'status'=>$plugin->status(),'diagnostics'=>$plugin->diagnostics()]);
PHP
		);
		self::assertFalse( $result['refresh'] );
		self::assertSame( 'protocol_conflict_inactive', $result['status']['code'] );
		self::assertTrue( $result['status']['hooks_registered'] );
		self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['diagnostics']['diagnostics'] );
	}

	public function test_every_native_callback_and_finalizer_are_passive_after_each_protocol_conflict(): void {
		$this->seed_concise_fixtures();
		foreach ( array( 'stale_global', 'wrong_protocol' ) as $fault ) {
			$result = $this->concise_probe(
				<<<'PHP'
$calls=0;$resolver=static function()use(&$calls){++$calls;return 'secret';};$registrar=require $data['bootstrap'];$handle=$registrar->plugin($data['plugin'],'acme/example','123456789','github','stable','manual',$resolver);$handle->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);
if ('stale_global' === $data['fault']) {$GLOBALS['ran_wp_release_updater_v1_broker_p16']=new stdClass();}
if ('wrong_protocol' === $data['fault']) {$GLOBALS['ran_wp_release_updater_v1_broker_p16']=new class { public function protocol_version(): int { return 1; } };}
$answers=[];$native=null;foreach($GLOBALS['p0_1_hooks'] as $registered){$hook=$registered['hook'];$callback=$registered['callback'];$native=$callback[0];if('update_plugins_github.com'===$hook)$answers[$hook]=$callback(false,['Version'=>'1.0.0','UpdateURI'=>'https://github.com/acme/example'],'plugin/plugin.php',[]);if('plugins_api'===$hook)$answers[$hook]=$callback('info','plugin_information',(object)['slug'=>'ran-wp-release-updater-'.substr(hash('sha256',"plugin\0plugin/plugin.php"),0,24)]);if('auto_update_plugin'===$hook)$answers[$hook]=$callback(true,(object)['plugin'=>'plugin/plugin.php','package'=>'sentinel']);if('upgrader_package_options'===$hook)$answers[$hook]=$callback(['hook_extra'=>['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']]);if('upgrader_pre_download'===$hook)$answers[$hook]=$callback('reply','sentinel',null,['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']);if('upgrader_pre_install'===$hook)$answers[$hook]=$callback('install',['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']);if('pre_unzip_file'===$hook)$answers[$hook]=$callback('unzip','sentinel','destination',[],0.0);if('upgrader_source_selection'===$hook)$answers[$hook]=$callback('source','remote',null,['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']);if('upgrader_install_package_result'===$hook)$answers[$hook]=$callback('result',['plugin'=>'plugin/plugin.php','action'=>'update','type'=>'plugin']);if('upgrader_process_complete'===$hook)$callback(null,['action'=>'update','type'=>'plugin','plugins'=>['plugin/plugin.php']]);}$native->finalize_pending_install();echo json_encode(['answers'=>$answers,'calls'=>$calls,'status'=>$handle->status(),'diagnostics'=>$handle->diagnostics(),'hooks'=>count($GLOBALS['p0_1_hooks'])]);
PHP,
				array( 'fault' => $fault )
			);

			self::assertSame(
				array(
					'update_plugins_github.com'       => false,
					'plugins_api'                     => 'info',
					'auto_update_plugin'              => true,
					'upgrader_package_options'        => array(
						'hook_extra' => array(
							'plugin' => 'plugin/plugin.php',
							'action' => 'update',
							'type'   => 'plugin',
						),
					),
					'upgrader_pre_download'           => 'reply',
					'upgrader_pre_install'            => 'install',
					'pre_unzip_file'                  => 'unzip',
					'upgrader_source_selection'       => 'source',
					'upgrader_install_package_result' => 'result',
				),
				$result['answers'],
				$fault
			);
			self::assertSame( 0, $result['calls'], $fault );
			self::assertSame( 'protocol_conflict_inactive', $result['status']['code'], $fault );
			self::assertTrue( $result['status']['hooks_registered'], $fault );
			self::assertIsArray( $result['status']['native'], $fault );
			self::assertSame(
				array(
					'state'       => 'inactive',
					'diagnostics' => array( array( 'code' => 'protocol_conflict_inactive' ) ),
				),
				$result['diagnostics'],
				$fault
			);
			self::assertSame( 17, $result['hooks'], $fault );
		}
	}

	public function test_native_refresh_false_is_nonterminal_for_an_otherwise_active_handle(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$registrar=require $data['bootstrap'];$handle=$registrar->plugin($data['plugin'],'acme/example','123456789','github');$handle->register();$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol' => 16,'wordpress_version'=>'6.8.0']);$submissions=(new ReflectionProperty($broker,'submissions'))->getValue($broker);$target=$submissions[1]['handle'];(new ReflectionProperty($target,'native'))->setValue($target,new class { public function refresh(): bool{return false;} public function status(): array{return ['candidate_header_version'=>null,'candidate_tag'=>null,'candidate_validation_code'=>null,'candidate_version'=>null,'failure_code'=>null,'installed_version'=>null,'last_check'=>null,'offered_release_identity'=>null,'offered_version'=>null,'relationship'=>null,'last_native_outcome'=>null];} public function diagnostics(): array{return ['state'=>'active','diagnostics'=>[]];} });echo json_encode(['refresh'=>$handle->refresh(),'status'=>$handle->status(),'broker'=>$broker->diagnostics()]);
PHP
		);

		self::assertFalse( $result['refresh'] );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['broker']['state'] );
		self::assertSame( array(), $result['broker']['diagnostics'] );
	}

	public function test_policy_blocked_pre_download_preserves_broker_and_sibling_targets(): void {
		$this->seed_concise_fixtures();
		foreach ( array( 'disabled', 'forced-off' ) as $policy ) {
			$result = $this->concise_probe(
				<<<'PHP'
class WP_Error { public function __construct(public string $code, public string $message) {} public function get_error_code(): string { return $this->code; } }
$r=require $data['bootstrap'];
$blocked=$r->plugin($data['forced'],'acme/forced-plugin','456789012','github','stable',$data['policy']);
$sibling=$r->plugin($data['plugin'],'acme/example','123456789','github','stable','manual');
$blocked->register();
$sibling->register();
$broker=$GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);
$error=null;
foreach($GLOBALS['p0_1_hooks'] as $hook) {
	if($hook['hook']==='upgrader_pre_download') {
		$reply=($hook['callback'])(false,'unused',null,['plugin'=>'forced-plugin/main.php','action'=>'update','type'=>'plugin']);
		if($reply instanceof WP_Error) { $error=$reply->get_error_code(); }
	}
}
echo json_encode([
	'error'=>$error,
	'blocked_status'=>$blocked->status(),
	'blocked_diagnostics'=>$blocked->diagnostics(),
	'sibling_status'=>$sibling->status(),
	'broker'=>$broker->diagnostics(),
	'refreshed'=>$blocked->refresh(),
	'broker_after_refresh'=>$broker->diagnostics(),
]);
PHP,
				array( 'policy' => $policy )
			);

			self::assertSame( 'ran_wp_release_updater_policy_blocked', $result['error'], $policy );
			self::assertSame( 'active', $result['blocked_status']['state'], $policy );
			self::assertSame( 'policy_blocked', $result['blocked_status']['native']['failure_code'], $policy );
			self::assertSame( 'active', $result['blocked_diagnostics']['state'], $policy );
			self::assertContains( array( 'code' => 'policy_blocked' ), $result['blocked_diagnostics']['diagnostics'], $policy );
			self::assertSame( 'active', $result['sibling_status']['state'], $policy );
			self::assertSame( 'target_active', $result['sibling_status']['code'], $policy );
			self::assertSame( 'active', $result['broker']['state'], $policy );
			self::assertSame( array(), $result['broker']['diagnostics'], $policy );
			self::assertTrue( $result['refreshed'], $policy );
			self::assertSame( 'active', $result['broker_after_refresh']['state'], $policy );
		}
	}

	public function test_lexical_rejections_are_stable_and_retained_by_the_handle(): void {
		$this->seed_concise_fixtures();
		$result = $this->concise_probe(
			<<<'PHP'
$r=require $data['bootstrap'];$cases=[['file'=>'relative','provider'=>'github','locator'=>'acme/example','identity'=>'123','channel'=>'stable','policy'=>'manual','code'=>'installed_file_invalid'],['file'=>$data['plugin'],'provider'=>'GitHub','locator'=>'acme/example','identity'=>'123','channel'=>'stable','policy'=>'manual','code'=>'provider_code_invalid'],['file'=>$data['plugin'],'provider'=>'github','locator'=>'bad locator','identity'=>'123','channel'=>'stable','policy'=>'manual','code'=>'repository_locator_invalid'],['file'=>$data['plugin'],'provider'=>'github','locator'=>'acme/example','identity'=>'bad id','channel'=>'stable','policy'=>'manual','code'=>'repository_identity_invalid'],['file'=>$data['plugin'],'provider'=>'github','locator'=>'acme/example','identity'=>'123','channel'=>'nightly','policy'=>'manual','code'=>'release_channel_invalid'],['file'=>$data['plugin'],'provider'=>'github','locator'=>'acme/example','identity'=>'123','channel'=>'stable','policy'=>'nope','code'=>'update_policy_invalid']];$handles=[];foreach($cases as $case){$h=$r->plugin($case['file'],$case['locator'],$case['identity'],$case['provider'],$case['channel'],$case['policy']);$h->register();$handles[]=$h;}$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate(['php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0']);$out=[];foreach($cases as $idx=>$case){$h=$handles[$idx];$late=$r->plugin($case['file'],$case['locator'],$case['identity'],$case['provider'],$case['channel'],$case['policy']);$out[]=[$late->register(),$h->register(),$h->status(),$h->diagnostics()];}echo json_encode($out);
PHP
		);
		$codes  = array( 'installed_file_invalid', 'provider_code_invalid', 'repository_locator_invalid', 'repository_identity_invalid', 'release_channel_invalid', 'update_policy_invalid' );
		foreach ( $result as $index => $row ) {
			self::assertFalse( $row[0] );
			self::assertFalse( $row[1] );
			self::assertSame( $codes[ $index ], $row[2]['code'] );
			self::assertFalse( $row[2]['declaration_accepted'] );
			self::assertFalse( $row[2]['hooks_registered'] );
			self::assertNull( $row[2]['native'] );
			self::assertSame( array( array( 'code' => $codes[ $index ] ) ), $row[3]['diagnostics'] );
		}
	}

	public function test_unified_registrar_signatures_and_default_provider_order(): void {
		$registrar       = require RuntimeProbeHarness::repo_root() . '/bootstrap.php';
		$plugin_params   = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'plugin' ) )->getParameters()
		);
		$theme_params    = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'theme' ) )->getParameters()
		);
		$releases_params = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'releases' ) )->getParameters()
		);

		self::assertSame(
			array(
				array( 'plugin_file', false, null ),
				array( 'repository', true, null ),
				array( 'repository_id', true, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'update_policy', true, 'manual' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
				array( 'show_check_link', true, true ),
				array( 'icons', true, array() ),
				array( 'banners', true, array() ),
			),
			$plugin_params
		);
		self::assertSame(
			array(
				array( 'stylesheet_file', false, null ),
				array( 'repository', true, null ),
				array( 'repository_id', true, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'update_policy', true, 'manual' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
			),
			$theme_params
		);
		self::assertSame(
			array(
				array( 'package_type', false, null ),
				array( 'repository', false, null ),
				array( 'repository_id', false, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
			),
			$releases_params
		);
	}

	public function test_json_manifest_file_declares_no_named_symbols_and_is_lazy_loaded(): void {
		$repo = RuntimeProbeHarness::repo_root();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local source tokens directly.
		$source    = (string) file_get_contents( $repo . '/json-manifest.php' );
		$tokens    = token_get_all( $source );
		$forbidden = array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CONST );
		$count     = count( $tokens );
		for ( $i = 0; $i < $count; ++$i ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}
			self::assertNotContains( $token[0], $forbidden, 'json-manifest.php must not declare classes, interfaces, traits, enums, or constants.' );
			if ( T_FUNCTION === $token[0] ) {
				for ( $j = $i + 1; $j < $count; ++$j ) {
					if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					self::assertSame( '(', $tokens[ $j ], 'json-manifest.php must not declare named functions.' );
					break;
				}
			}
		}

		$plugin = RuntimeProbeHarness::write_plugin( $this->root . '/plugins', 'github-only', 'https://github.com/acme/github-only', '1.0.0', 'github-only.php' );
		$result = $this->custom_source_probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$handle    = $registrar->plugin($data['plugin'], 'acme/github-only', '1001');
$accepted  = $handle->register();
do_action('after_setup_theme');

$included = array_map(static fn (string $f): string => basename($f), get_included_files());
echo json_encode([
	'accepted'          => $accepted,
	'status'            => $handle->status()['code'],
	'manifest_loaded'   => in_array('json-manifest.php', $included, true),
	'stubs_loaded'      => in_array('ide-stubs.php', $included, true),
	'stub_iface_exists' => interface_exists('RAN\\WPReleaseUpdater\\V1\\Stub\\Registrar', false),
], JSON_THROW_ON_ERROR);
PHP,
			array( 'plugin' => $plugin )
		);

		self::assertTrue( $result['accepted'] );
		self::assertSame( 'target_active', $result['status'] );
		self::assertFalse( $result['manifest_loaded'], 'json-manifest.php must stay lazy-loaded for GitHub-only consumers.' );
		self::assertFalse( $result['stubs_loaded'], 'stubs/ide-stubs.php must never be required at runtime.' );
		self::assertFalse( $result['stub_iface_exists'], 'Stub interfaces must never exist at runtime.' );
	}

	public function test_with_source_plain_php_object_omitted_defaults_arg_forwarding_and_duplicate_memoization(): void {
		$plugin = RuntimeProbeHarness::write_plugin( $this->root . '/plugins', 'plain-source', 'https://releases.example.com/acme/plain-source', '1.0.0', 'plain-source.php' );
		$result = $this->custom_source_probe(
			<<<'PHP'
$zip_file = $data['root'] . '/plain-source-2.0.0.zip';
$zip = new ZipArchive();
$zip->open($zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('plain-source/plain-source.php', "<?php\n/*\nPlugin Name: Plain Source\nVersion: 2.0.0\nRequires PHP: 8.2\nRequires at least: 6.5\nUpdate URI: https://releases.example.com/acme/plain-source\n*/\n");
$zip->close();
$GLOBALS['zip_bytes'] = file_get_contents($zip_file);
$GLOBALS['zip_sha']   = hash('sha256', $GLOBALS['zip_bytes']);

final class WP_Error {}
function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
function wp_http_validate_url(string $u): string { return $u; }
function wp_tempnam(string $n): string|false { $p = tempnam(sys_get_temp_dir(), 'ps-'); if (is_string($p)) { chmod($p, 0600); } return $p; }
function wp_remote_retrieve_response_code(array $r): int { return (int) $r['response']['code']; }
function wp_remote_retrieve_header(array $r, string $n): mixed { return $r['headers'][strtolower($n)] ?? ''; }
function wp_safe_remote_get(string $url, array $args): array {
	file_put_contents($args['filename'], $GLOBALS['zip_bytes']);
	chmod($args['filename'], 0600);
	return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
}

final class PlainReleaseHost {
	/** @var list<array<string,mixed>> */
	public array $calls = [];
	public function source_identity(): string { return 'acme_plain'; }
	public function web_origin(): string { return 'https://releases.example.com'; }
	public function list_releases(array $conditional, bool $asset_binding = false): array {
		$this->calls[] = ['op' => 'list', 'asset_binding' => $asset_binding];
		return [
			'ok' => true,
			'candidates' => [
				[
					'release_identity' => 'rel-200',
					'tag' => 'v2.0.0',
					'published_at' => '2026-01-15T12:00:00Z',
					'expected_asset_names' => ['plain-source-2.0.0.zip'],
					'artifact_identity' => 'asset-200',
					'artifact_sha256' => $GLOBALS['zip_sha'],
				],
			],
		];
	}
	public function resolve_release(string $release_id, ?string $expected_tag = null, ?array $locked = null): array {
		$this->calls[] = ['op' => 'resolve', 'id' => $release_id, 'tag' => $expected_tag, 'has_locked' => null !== $locked];
		return [
			'ok' => true,
			'repository_identity' => 'pkg-plain',
			'release_identity' => $release_id,
			'tag' => 'v2.0.0',
			'artifact_filename' => 'plain-source-2.0.0.zip',
			'artifact_identity' => 'asset-200',
			'artifact_size' => strlen($GLOBALS['zip_bytes']),
			'artifact_sha256' => $GLOBALS['zip_sha'],
			'download' => [
				'url' => 'https://releases.example.com/zips/plain-source-2.0.0.zip',
				'allowed_origins' => ['https://releases.example.com'],
			],
		];
	}
}

$registrar = require $data['bootstrap'];
$host      = new PlainReleaseHost();
$h1 = $registrar->with_source($host)->plugin($data['plugin'], 'acme/plain-source', 'pkg-plain');
$h2 = $registrar->with_source($host)->plugin($data['plugin'], 'acme/plain-source', 'pkg-plain');
$other = new PlainReleaseHost();
$h3 = $registrar->with_source($other)->plugin($data['plugin'], 'acme/plain-source', 'pkg-plain');

$r1 = $h1->register();
$r2 = $h2->register();
$r3 = $h3->register();
do_action('after_setup_theme');

$h4 = $registrar->with_source($host)->plugin($data['plugin'], 'acme/plain-source', 'pkg-plain');
$r4 = $h4->register();

$releases  = $registrar->with_source($host)->releases('plugin', 'acme/plain-source', 'pkg-plain');
$listed    = $releases->list();
$inspected = $releases->inspect('rel-200', 'v2.0.0');
$acquired  = $releases->acquire('rel-200', 'v2.0.0', $inspected['value']['fingerprint'] ?? null);
$discarded = $acquired['ok'] ? $acquired['value']['artifact']->discard() : false;

echo json_encode([
	'r1' => $r1, 'r2' => $r2, 'r3' => $r3,
	's1' => $h1->status()['code'], 's2' => $h2->status()['code'],
	'r4' => $r4, 's4' => $h4->status()['code'],
	'logical_targets' => $registrar->diagnostics()['logical_target_count'],
	's3' => $h3->status()['code'],
	'listed_ok' => $listed['ok'],
	'listed_candidate' => $listed['value']['candidates'][0] ?? null,
	'inspected_ok' => $inspected['ok'],
	'inspected_provider' => $inspected['value']['provider_code'] ?? null,
	'acquired_ok' => $acquired['ok'],
	'discarded' => $discarded,
	'calls' => $host->calls,
	'stub_loaded' => interface_exists('RAN\\WPReleaseUpdater\\V1\\Stub\\Registrar', false),
], JSON_THROW_ON_ERROR);
PHP,
			array( 'plugin' => $plugin )
		);

		self::assertTrue( $result['r1'] );
		self::assertTrue( $result['r2'] );
		self::assertTrue( $result['r3'], 'Queued registration succeeds pre-election and conflicts on activation.' );
		self::assertSame( 'target_active', $result['s1'] );
		self::assertSame( 'target_active', $result['s2'], 'WeakMap memoization must share the active target on identical duplicate registration.' );
		self::assertTrue( $result['r4'] );
		self::assertSame( 'target_active', $result['s4'] );
		self::assertSame( 1, $result['logical_targets'] );
		self::assertSame( 'target_declaration_conflict', $result['s3'], 'A distinct source object instance on the same target must conflict on activation.' );
		self::assertTrue( $result['listed_ok'] );
		self::assertFalse( $result['listed_candidate']['publication_immutable'] );
		self::assertFalse( $result['listed_candidate']['prerelease'] );
		self::assertSame( 'https://releases.example.com/acme/plain-source', $result['listed_candidate']['details_url'] );
		self::assertTrue( $result['inspected_ok'] );
		self::assertSame( 'acme_plain', $result['inspected_provider'] );
		self::assertTrue( $result['acquired_ok'] );
		self::assertTrue( $result['discarded'] );
		self::assertSame( true, $result['calls'][0]['asset_binding'], 'list_releases must receive forwarded $asset_binding.' );
		self::assertFalse( $result['stub_loaded'] );
	}

	public function test_with_source_fails_closed_on_malformed_objects_and_explicit_null_defaults(): void {
		$plugin = RuntimeProbeHarness::write_plugin( $this->root . '/plugins', 'bad-source', 'https://releases.example.com/acme/bad-source', '1.0.0', 'bad-source.php' );
		$result = $this->custom_source_probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];

$missing_method = new class() {
	public function source_identity(): string { return 'acme'; }
	public function web_origin(): string { return 'https://releases.example.com'; }
	public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
};
$throwing_identity = new class() {
	public function source_identity(): string { throw new RuntimeException('boom'); }
	public function web_origin(): string { return 'https://releases.example.com'; }
	public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
	public function resolve_release(string $id, ?string $tag = null): array { return ['ok' => false, 'code' => 'release_unavailable']; }
};
$bad_identity = new class() {
	public function source_identity(): string { return 'INVALID SPACE'; }
	public function web_origin(): string { return 'https://releases.example.com'; }
	public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
	public function resolve_release(string $id, ?string $tag = null): array { return ['ok' => false, 'code' => 'release_unavailable']; }
};
$explicit_null_fields = new class() {
	public function source_identity(): string { return 'null_test'; }
	public function web_origin(): string { return 'https://releases.example.com'; }
	public function list_releases(array $c): array {
		return [
			'ok' => true,
			'candidates' => [
				[
					'release_identity' => 'rel-1',
					'tag' => 'v2.0.0',
					'publication_immutable' => null,
					'prerelease' => null,
					'published_at' => '2026-01-15T12:00:00Z',
					'details_url' => null,
				],
			],
		];
	}
	public function resolve_release(string $id, ?string $tag = null): array {
		return [
			'ok' => true,
			'repository_identity' => 'pkg-bad',
			'release_identity' => $id,
			'tag' => 'v2.0.0',
			'prerelease' => null,
			'details_url' => null,
			'artifact_filename' => 'bad-source-2.0.0.zip',
			'artifact_identity' => 'asset-1',
			'download' => [
				'url' => 'https://releases.example.com/zips/bad-source-2.0.0.zip',
				'allowed_origins' => ['https://releases.example.com'],
			],
		];
	}
};

$h_missing = $registrar->with_source($missing_method)->plugin($data['plugin'], 'acme/bad-source', 'pkg-bad');
$h_throw   = $registrar->with_source($throwing_identity)->plugin($data['plugin'], 'acme/bad-source', 'pkg-bad');
$h_bad_id  = $registrar->with_source($bad_identity)->plugin($data['plugin'], 'acme/bad-source', 'pkg-bad');

$h_missing->register();
$h_throw->register();
$h_bad_id->register();
do_action('after_setup_theme');
$r_missing = $h_missing->register();
$r_throw   = $h_throw->register();
$r_bad_id  = $h_bad_id->register();
$r_late    = $registrar->with_source($missing_method)->plugin($data['plugin'], 'acme/bad-source', 'pkg-bad')->register();

$rel_missing = $registrar->with_source($missing_method)->releases('plugin', 'acme/bad-source', 'pkg-bad')->list();
$rel_null    = $registrar->with_source($explicit_null_fields)->releases('plugin', 'acme/bad-source', 'pkg-bad');
$null_list   = $rel_null->list();
$null_insp   = $rel_null->inspect('rel-1', 'v2.0.0');

echo json_encode([
	'r_missing' => $r_missing, 'c_missing' => $h_missing->status()['code'],
	'r_throw' => $r_throw, 'c_throw' => $h_throw->status()['code'],
	'r_bad_id' => $r_bad_id, 'c_bad_id' => $h_bad_id->status()['code'],
	'r_late' => $r_late,
	'rel_missing_code' => $rel_missing['code'],
	'null_list_candidates' => $null_list['value']['candidates'] ?? null,
	'null_list_diagnostics' => $null_list['value']['diagnostics'] ?? null,
	'null_insp_ok' => $null_insp['ok'],
	'null_insp_code' => $null_insp['code'],
], JSON_THROW_ON_ERROR);
PHP,
			array( 'plugin' => $plugin )
		);

		self::assertFalse( $result['r_missing'] );
		self::assertSame( 'declaration_invalid', $result['c_missing'] );
		self::assertFalse( $result['r_throw'] );
		self::assertSame( 'declaration_invalid', $result['c_throw'] );
		self::assertFalse( $result['r_bad_id'] );
		self::assertSame( 'declaration_invalid', $result['c_bad_id'] );
		self::assertFalse( $result['r_late'] );
		self::assertSame( 'invalid_configuration', $result['rel_missing_code'] );
		self::assertSame( array(), $result['null_list_candidates'], 'Explicit null publication_immutable/prerelease/details_url must NOT be defaulted and must be dropped.' );
		self::assertSame( 1, $result['null_list_diagnostics']['dropped_count'] ?? null );
		self::assertFalse( $result['null_insp_ok'], 'Explicit null prerelease/details_url on resolve must fail closed.' );
		self::assertSame( 'package_incompatible', $result['null_insp_code'] );
	}

	public function test_phpstan_extension_stub_types_consumer_bootstrap_calls_at_level_8(): void {
		$repo         = RuntimeProbeHarness::repo_root();
		$consumer_dir = $this->root . '/phpstan-consumer';
		$consumer_php = <<<PHP
<?php

declare(strict_types=1);

\$registrar = require '{$repo}/bootstrap.php';

\$gh = \$registrar->plugin( __FILE__, 'acme/demo', '12345' );
\$gh->register();
\$status = \$gh->status();
\$diag   = \$gh->diagnostics();
\$gh->refresh();

\$theme = \$registrar->theme( __DIR__ . '/style.css', 'acme/theme', '67890' );
\$theme->register();

\$manifest = \$registrar
	->json_manifest( 'https://releases.example.com/acme/demo/releases.json', array( 'https://cdn.example.com' ) )
	->with_allow_mutable_automatic_updates( true )
	->plugin( __FILE__, 'acme/demo', 'pkg-demo' );
\$manifest->register();

\$releases = \$registrar->releases( 'plugin', 'acme/demo', '12345' );
\$listed   = \$releases->list();
\$insp     = \$releases->inspect( 'rel-1', 'v1.0.0' );
\$acq      = \$releases->acquire( 'rel-1', 'v1.0.0' );
\$has      = \$registrar->has_registered_target( 'plugin', 'demo/demo.php' );
\$rdiag    = \$registrar->diagnostics();
unset( \$status, \$diag, \$listed, \$insp, \$acq, \$has, \$rdiag );
PHP;
		$neon         = <<<NEON
includes:
	- {$repo}/stubs/phpstan-extension.neon

parameters:
	level: 8
	paths:
		- {$consumer_dir}/consumer.php
NEON;
		RuntimeProbeHarness::write_file( $consumer_dir . '/consumer.php', $consumer_php );
		RuntimeProbeHarness::write_file( $consumer_dir . '/phpstan.neon', $neon );

		$cmd    = escapeshellarg( PHP_BINARY ) . ' -d memory_limit=512M '
			. escapeshellarg( $repo . '/vendor/bin/phpstan' )
			. ' analyse --no-progress --error-format=json -c '
			. escapeshellarg( $consumer_dir . '/phpstan.neon' );
		$output = array();
		$code   = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run PHPStan consumer verification in isolated subprocess.
		exec( $cmd . ' 2>&1', $output, $code );
		self::assertSame( 0, $code, implode( "\n", $output ) );
	}

	public function test_github_infers_repository_from_update_uri_and_deduplicates_mixed_registrations(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$this->write_api_theme( 'example-theme', 'https://github.com/acme/example-theme' );

		$res = $this->api_probe(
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
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		$res = $this->api_probe(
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
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		$res = $this->api_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$gh = $r->plugin( $data['plugin'] );
$gh->register();

$custom_obj = new class {
	public function source_identity(): string { return 'gitlab'; }
	public function web_origin(): string { return 'https://gitlab.example.com'; }
	public function list_releases( array $c ): array { unset( $c ); return [ 'ok' => true, 'candidates' => [] ]; }
	public function resolve_release( string $id, ?string $tag = null ): array { unset( $id, $tag ); return [ 'ok' => false, 'code' => 'release_unavailable' ]; }
};
$ws = $r->with_source( $custom_obj )->plugin( $data['plugin'] );
$ws->register();

$wrs = $r->with_release_source(
	'gitea',
	'https://gitea.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( $data['plugin'] );
$wrs->register();

$positional = $r->plugin( $data['plugin'], '123456789' );
$positional->register();

$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );

echo json_encode( [
	'gh'         => [ $gh->status()['declaration_accepted'], $gh->status()['code'], $gh->register() ],
	'ws'         => [ $ws->status()['declaration_accepted'], $ws->status()['code'], $ws->register() ],
	'wrs'        => [ $wrs->status()['declaration_accepted'], $wrs->status()['code'], $wrs->register() ],
	'positional' => [ $positional->status()['declaration_accepted'], $positional->status()['code'], $positional->register() ],
	'late_gh'    => $r->plugin( $data['plugin'] )->register(),
	'health'     => $run_site_health(),
] );
PHP
		);

		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['gh'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['ws'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['wrs'] );
		self::assertSame( array( false, 'repository_identity_invalid', false ), $res['positional'] );
		self::assertFalse( $res['late_gh'] );
		self::assertSame( 'recommended', $res['health']['status'] ?? null );
		self::assertStringContainsString( 'repository_identity_invalid', (string) ( $res['health']['description'] ?? '' ) );
	}

	public function test_empty_strings_and_canonical_update_uri_without_repository_fail_immediately(): void {
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		$res = $this->api_probe(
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
foreach ( [ $empty_repo, $empty_id, $custom_uri, $explicit_subpath ] as $h ) {
	$h->register();
}
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$post_oks = [
	$m->plugin( plugin_file: $data['plugin'], repository: '', repository_id: 'example-plugin' )->register(),
	$m->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: '' )->register(),
	$r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json', canonical_update_uri: 'https://releases.example.com/custom/path' )->plugin( $data['plugin'] )->register(),
	$explicit_subpath->register(),
];
echo json_encode( [
	'post_oks'   => $post_oks,
	'empty_repo' => [ $empty_repo->status()['declaration_accepted'], $empty_repo->status()['code'] ],
	'empty_id'   => [ $empty_id->status()['declaration_accepted'], $empty_id->status()['code'] ],
	'custom_uri' => [ $custom_uri->status()['declaration_accepted'], $custom_uri->status()['code'] ],
	'subpath'    => $explicit_subpath->status()['code'],
] );
PHP
		);

		self::assertSame( array( false, false, false, true ), $res['post_oks'] );
		self::assertSame( array( false, 'repository_locator_invalid' ), $res['empty_repo'] );
		self::assertSame( array( false, 'repository_identity_invalid' ), $res['empty_id'] );
		self::assertSame( array( false, 'repository_locator_invalid' ), $res['custom_uri'] );
		self::assertSame( 'target_active', $res['subpath'] );
	}

	public function test_inferred_repository_rejects_wrong_host_extra_path_segments_and_dot_git_suffix(): void {
		$cases = array(
			'wrong host' => 'https://other.example.com/acme/example-plugin',
			'extra path' => 'https://github.com/acme/example-plugin/releases',
			'dot git'    => 'https://github.com/acme/example-plugin.git',
		);
		foreach ( $cases as $label => $update_uri ) {
			$this->write_api_plugin( 'example-plugin', $update_uri );
			$res = $this->api_probe(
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

		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin.git' );
		$manifest_res = $this->api_probe(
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
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		$old_copy   = RuntimeProbeHarness::copy_full_runtime( $this->root . '/older-p16', '0.9.0' );
		$state_path = $old_copy . '/src/Runtime/SelectedRuntimeState.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read current SelectedRuntimeState source to build an exact older protocol-16 subset.
		$state_src = (string) file_get_contents( $state_path );
		$older_src = (string) preg_replace(
			'/public function (?:record_rejected_target|rejected_targets|set_runtime_version|runtime_version)\b.*?\n\t\}/s',
			'',
			$state_src
		);
		RuntimeProbeHarness::write_file( $state_path, $older_src );

		$elected_old = $this->api_probe(
			<<<'PHP'
$r = require $data['older_bootstrap'];
$h = $r->json_manifest( 'https://releases.example.com/acme/example-plugin/releases.json' )
	->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
$ok = $h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$health = $run_site_health();
echo json_encode( [
	'has_old_state' => ! method_exists( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::class, 'runtime_version' ),
	'ok'            => $ok,
	'code'          => $h->status()['code'],
	'health_status' => $health['status'] ?? null,
] );
PHP,
			array( 'older_bootstrap' => $old_copy . '/bootstrap.php' )
		);
		self::assertTrue( $elected_old['has_old_state'] );
		self::assertTrue( $elected_old['ok'] );
		self::assertSame( 'target_active', $elected_old['code'] );
		self::assertSame( 'good', $elected_old['health_status'] );

		$preloaded_losing = $this->api_probe(
			<<<'PHP'
require_once $data['older_state'];
require $data['older_bootstrap'];
require $data['bootstrap'];
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( $act );
PHP,
			array(
				'older_state'     => $state_path,
				'older_bootstrap' => $old_copy . '/bootstrap.php',
			)
		);
		self::assertFalse( $preloaded_losing['loaded'] );
		self::assertSame( 'runtime_load_failed', $preloaded_losing['code'] );
	}

	public function test_protocol_conflict_and_failed_check_persist_to_site_health_and_wp_cli(): void {
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );

		$conflict = $this->api_probe(
			<<<'PHP'
$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new class {
	public function protocol_version(): int { return 15; }
};
require $data['bootstrap'];
echo json_encode( [ 'health' => $run_site_health() ] );
PHP
		);
		self::assertSame( 'critical', $conflict['health']['status'] ?? null );
		self::assertStringContainsString( 'protocol_conflict_inactive', (string) ( $conflict['health']['description'] ?? '' ) );

		$store_file  = RuntimeProbeHarness::write_file( $this->root . '/site-options.json', '{}' );
		$opt_helpers = <<<'PHP'
$GLOBALS['ran_store_file'] = $data['store'];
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
function get_site_transient( string $name ): mixed {
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	$raw = is_array( $all ) && isset( $all['__transients'][ $name ] ) ? $all['__transients'][ $name ] : null;
	if ( ! is_string( $raw ) ) { return false; }
	$decoded = json_decode( $raw, false );
	if ( ! is_object( $decoded ) ) { return false; }
	foreach ( array( 'response', 'no_update', 'checked', 'ran_wp_release_updater_last_check', 'ran_wp_release_updater_metadata_offers', 'ran_wp_release_updater_conditional' ) as $prop ) {
		if ( isset( $decoded->$prop ) && is_object( $decoded->$prop ) ) {
			$decoded->$prop = json_decode( json_encode( $decoded->$prop, JSON_THROW_ON_ERROR ), true );
		}
	}
	return $decoded;
}
function set_site_transient( string $name, mixed $value, int $exp = 0 ): bool {
	unset( $exp );
	$all = json_decode( (string) file_get_contents( $GLOBALS['ran_store_file'] ), true );
	$all = is_array( $all ) ? $all : [];
	$all['__transients'][ $name ] = json_encode( $value, JSON_THROW_ON_ERROR );
	file_put_contents( $GLOBALS['ran_store_file'], json_encode( $all, JSON_THROW_ON_ERROR ) );
	return true;
}
function get_current_blog_id(): int { return 1; }
function do_action( string $tag, mixed ...$args ): void { unset( $tag, $args ); }
$boot_custom = static function ( array $list_reply ) use ( $data ): void {
	$r = require $data['bootstrap'];
	$h = $r->with_release_source(
		'custom', 'https://releases.example.com',
		static fn ( array $c ): array => $list_reply,
		static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
	)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: 'example-plugin' );
	$h->register();
	$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
};
PHP;

		$req1 = $this->api_probe(
			$opt_helpers . <<<'PHP'
$boot_custom( [ 'ok' => false, 'code' => 'repository_access_unavailable' ] );
echo json_encode( [ 'report' => apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', 'example-plugin/example-plugin.php' ) ] );
PHP,
			array( 'store' => $store_file )
		);
		self::assertSame( 'failed', $req1['report']['status'] ?? null );

		$req2 = $this->api_probe(
			$opt_helpers . <<<'PHP'
define( 'WP_CLI', true );
class WP_CLI {
	public static array $commands = [];
	public static array $logs     = [];
	public static function add_command( string $name, callable $cb ): void { self::$commands[ $name ] = $cb; }
	public static function log( string $msg ): void { self::$logs[] = $msg; }
}
$boot_custom( [ 'ok' => true, 'candidates' => [] ] );
( WP_CLI::$commands['ran-release-updater status'] )();
echo json_encode( [ 'health' => $run_site_health(), 'cli' => WP_CLI::$logs ] );
PHP,
			array( 'store' => $store_file )
		);
		self::assertSame( 'recommended', $req2['health']['status'] ?? null );
		self::assertStringContainsString( 'repository_access_unavailable', (string) ( $req2['health']['description'] ?? '' ) );
		self::assertStringContainsString( 'repository_access_unavailable', implode( "\n", $req2['cli'] ) );

		$req3 = $this->api_probe(
			$opt_helpers . <<<'PHP'
$boot_custom( [ 'ok' => true, 'candidates' => [] ] );
apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', 'example-plugin/example-plugin.php' );
echo json_encode( [ 'health' => $run_site_health() ] );
PHP,
			array( 'store' => $store_file )
		);
		self::assertSame( 'good', $req3['health']['status'] ?? null );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect fake option/transient store.
		$persisted_store = json_decode( (string) file_get_contents( $store_file ), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $persisted_store );
		self::assertArrayNotHasKey( 'ran_wp_release_updater_last_check_v1', $persisted_store );
		self::assertArrayHasKey( '__transients', $persisted_store );
	}

	public function test_custom_source_named_json_manifest_still_requires_repository_id_and_cron_registers_site_health(): void {
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		$res = $this->api_probe(
			<<<'PHP'
$r = require $data['bootstrap'];
$h = $r->with_release_source(
	'json_manifest', 'https://releases.example.com',
	static fn ( array $c ): array => [ 'ok' => true, 'candidates' => [] ],
	static fn ( string $id ): array => [ 'ok' => false, 'code' => 'release_unavailable' ]
)->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin' );
$h->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'status' => $h->status() ] );
PHP
		);
		self::assertFalse( $res['status']['declaration_accepted'] ?? true );
		self::assertSame( 'repository_identity_invalid', $res['status']['code'] ?? null );

		$cron = $this->api_probe(
			<<<'PHP'
define( 'DOING_CRON', true );
$r = require $data['bootstrap'];
$r->plugin( plugin_file: $data['plugin'], repository: 'acme/example-plugin', repository_id: '42' )->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'has_health' => isset( $GLOBALS['ran_test_hooks']['site_status_tests'] ) ] );
PHP,
			array(),
			'false'
		);
		self::assertTrue( $cron['has_health'] ?? false );
	}

	public function test_two_copy_json_manifest_loads_from_winner_and_deduplicates_origins_and_github_case(): void {
		$copy_low  = RuntimeProbeHarness::copy_full_runtime( $this->root . '/low-jm', '1.0.0' );
		$copy_high = RuntimeProbeHarness::copy_full_runtime( $this->root . '/high-jm', '1.1.0' );
		RuntimeProbeHarness::write_file( $copy_low . '/json-manifest.php', "<?php throw new RuntimeException('losing-copy-manifest-loaded');\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning copy json-manifest.php to append test sentinel.
		$high_jm = (string) file_get_contents( $copy_high . '/json-manifest.php' );
		RuntimeProbeHarness::write_file( $copy_high . '/json-manifest.php', str_replace( 'declare(strict_types=1);', "declare(strict_types=1);\n\$GLOBALS['ran_winner_jm_loaded'] = true;", $high_jm ) );

		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		$this->write_api_plugin( 'gh-case', 'https://github.com/Acme/GH-Case' );

		$res = $this->api_probe(
			<<<'PHP'
$GLOBALS['ran_winner_jm_loaded'] = false;
$r_low  = require $data['low'] . '/bootstrap.php';
$r_high = require $data['high'] . '/bootstrap.php';

$h1 = $r_low->json_manifest( 'https://releases.example.com/releases.json', [ 'https://CDN-B.example.com', 'https://cdn-a.example.com' ] )->plugin( $data['plugin'] );
$h2 = $r_high->json_manifest( 'https://releases.example.com/releases.json', [ 'https://cdn-a.example.com', 'https://cdn-b.example.com' ] )->plugin( $data['plugin'] );
$h1->register();
$h2->register();

$g1 = $r_low->plugin( $data['plugins'] . '/gh-case/gh-case.php', repository_id: '555' );
$g2 = $r_high->plugin( $data['plugins'] . '/gh-case/gh-case.php', repository: 'acme/gh-case', repository_id: '555' );
$g1->register();
$g2->register();

$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [
	'loaded'    => $act['loaded'],
	'winner_jm' => $GLOBALS['ran_winner_jm_loaded'],
	'h1'        => $h1->status()['code'],
	'h2'        => $h2->status()['code'],
	'g1'        => $g1->status()['code'],
	'g2'        => $g2->status()['code'],
] );
PHP,
			array(
				'low'  => $copy_low,
				'high' => $copy_high,
			)
		);
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['winner_jm'] );
		self::assertSame( 'target_active', $res['h1'] );
		self::assertSame( 'target_active', $res['h2'] );
		self::assertSame( 'target_active', $res['g1'] );
		self::assertSame( 'target_active', $res['g2'] );
	}

	public function test_older_copy_buffers_new_optional_declaration_key_for_elected_newer_validator(): void {
		$copy_low  = RuntimeProbeHarness::copy_full_runtime( $this->root . '/low-opt', '1.0.0' );
		$copy_high = RuntimeProbeHarness::copy_full_runtime( $this->root . '/high-opt', '1.1.0' );
		$val_path  = $copy_high . '/src/Runtime/RequestProtocolValidator.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning copy validator for future-key test fixture.
		$val_src = (string) file_get_contents( $val_path );
		$updated = str_replace(
			'$has_custom = self::validate_optional_source( $value, $keys );',
			"if ( array_key_exists( 'future_1_1_flag', \$value ) ) { \$keys[] = 'future_1_1_flag'; }\n\t\t\$has_custom = self::validate_optional_source( \$value, \$keys );",
			$val_src
		);
		self::assertNotSame( $val_src, $updated );
		RuntimeProbeHarness::write_file( $val_path, $updated );

		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$res = $this->api_probe(
			<<<'PHP'
$r_low  = require $data['low'] . '/bootstrap.php';
$r_high = require $data['high'] . '/bootstrap.php';
$before_loaded = array(
	'validator' => class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false ),
	'state'     => class_exists( \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::class, false ),
);
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$base = array(
	'target_type'              => 'plugin',
	'installed_file'           => $data['plugin'],
	'provider_code'            => 'github',
	'repository_locator'       => 'acme/example-plugin',
	'repository_identity'      => '123',
	'channel'                  => 'stable',
	'update_policy'            => 'manual',
	'credential_resolver'      => null,
	'maximum_artifact_bytes'   => 52428800,
	'operation_guard'          => null,
	'native_mutation_begin'    => null,
	'native_mutation_complete' => null,
	'descriptor_admission'     => null,
);
$good = $broker->register_target( $base + array( 'future_1_1_flag' => true ) );
$bad  = $broker->register_target( $base + array( 'unknown_bogus_key' => true ) );
$act  = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'before_loaded'  => $before_loaded,
	'validator_file' => ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class ) )->getFileName(),
	'good_queued'    => $good['accepted'],
	'good_status'    => $broker->target_status( $good['submission_id'] )['code'],
	'bad_status'     => $broker->target_status( $bad['submission_id'] ),
	'logical_count'  => $broker->diagnostics()['logical_target_count'],
	'loaded'         => $act['loaded'],
) );
PHP,
			array(
				'low'  => $copy_low,
				'high' => $copy_high,
			)
		);
		self::assertSame(
			array(
				'validator' => false,
				'state'     => false,
			),
			$res['before_loaded']
		);
		self::assertSame( realpath( $copy_high . '/src/Runtime/RequestProtocolValidator.php' ), realpath( (string) $res['validator_file'] ) );
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['good_queued'] );
		self::assertSame( 'target_active', $res['good_status'] );
		self::assertSame( 'declaration_invalid', $res['bad_status']['code'] );
		self::assertFalse( $res['bad_status']['declaration_accepted'] );
		self::assertFalse( $res['bad_status']['hooks_registered'] );
		self::assertSame( 1, $res['logical_count'] );
	}

	public function test_json_manifest_coexists_with_pre_hardening_protocol_16_copy_in_both_load_orders(): void {
		$copy_old     = RuntimeProbeHarness::copy_full_runtime( $this->root . '/old-p16', '1.0.0' );
		$copy_new     = RuntimeProbeHarness::copy_full_runtime( $this->root . '/new-p16', '1.1.0' );
		$old_val_path = $copy_old . '/src/Runtime/RequestProtocolValidator.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read copy validator to emulate pre-hardening protocol-16 rule.
		$old_val_src = (string) file_get_contents( $old_val_path );
		$old_val_upd = str_replace(
			"( ! array_key_exists( 'package_root', \$s ) || is_string( \$s['package_root'] ) )",
			"is_string( \$s['package_root'] ?? null )",
			$old_val_src
		);
		self::assertNotSame( $old_val_src, $old_val_upd );
		RuntimeProbeHarness::write_file( $old_val_path, $old_val_upd );

		$new_jm = $copy_new . '/json-manifest.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read winning json-manifest factory for load marker.
		$new_jm_src = (string) file_get_contents( $new_jm );
		RuntimeProbeHarness::write_file( $new_jm, str_replace( 'declare(strict_types=1);', "declare(strict_types=1);\n\$GLOBALS['ran_new_jm_loaded'] = true;", $new_jm_src ) );

		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/example-plugin' );
		foreach ( array( 'old_first', 'new_first' ) as $order ) {
			$res = $this->api_probe(
				<<<'PHP'
$GLOBALS['ran_new_jm_loaded'] = false;
if ( 'old_first' === $data['order'] ) {
	$r_old = require $data['old'] . '/bootstrap.php';
	$r_new = require $data['new'] . '/bootstrap.php';
} else {
	$r_new = require $data['new'] . '/bootstrap.php';
	$r_old = require $data['old'] . '/bootstrap.php';
}
$h_old = $r_old->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'] );
$h_new = $r_new->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'] );
$h_old->register();
$h_new->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded'   => $act['loaded'],
	'new_jm'   => $GLOBALS['ran_new_jm_loaded'],
	'old_code' => $h_old->status()['code'],
	'new_code' => $h_new->status()['code'],
) );
PHP,
				array(
					'old'   => $copy_old,
					'new'   => $copy_new,
					'order' => $order,
				)
			);
			self::assertTrue( $res['loaded'], $order );
			self::assertTrue( $res['new_jm'], $order );
			self::assertSame( 'target_active', $res['old_code'], $order );
			self::assertSame( 'target_active', $res['new_code'], $order );
		}

		$preloaded_validator = $this->api_probe(
			<<<'PHP'
require_once $data['old'] . '/src/Runtime/RequestProtocolValidator.php';
require $data['old'] . '/bootstrap.php';
require $data['new'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( $act );
PHP,
			array(
				'old' => $copy_old,
				'new' => $copy_new,
			)
		);
		self::assertFalse( $preloaded_validator['loaded'] );
		self::assertSame( 'runtime_load_failed', $preloaded_validator['code'] );
	}

	public function test_symlinked_plugin_slug_resolution_and_direct_filesystem_memoization(): void {
		$real_dir = $this->root . '/external-plugins/symlinked-plugin';
		RuntimeProbeHarness::write_file( $real_dir . '/vendor/ran-wp-release-updater/.keep', '' );
		RuntimeProbeHarness::write_file( $this->root . '/plugins/.keep', '' );
		$link_dir = $this->root . '/plugins/symlinked-plugin';
		symlink( $real_dir, $link_dir );

		$res = $this->api_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/RequestProtocolValidator.php';
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
$GLOBALS['wp_plugin_paths'] = array( $data['link_dir'] => $data['real_dir'] );
$slug_from_real = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::copy_slug_from_path( $data['real_dir'] . '/vendor/ran-wp-release-updater' );

$GLOBALS['ran_fs_calls'] = 0;
function get_filesystem_method(): string {
	++$GLOBALS['ran_fs_calls'];
	return 'direct';
}
\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
$a = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$b = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$c = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();

echo json_encode( array(
	'slug'     => $slug_from_real,
	'results'  => array( $a, $b, $c ),
	'fs_calls' => $GLOBALS['ran_fs_calls'],
) );
PHP,
			array(
				'link_dir' => $link_dir,
				'real_dir' => $real_dir,
			)
		);
		self::assertSame( 'symlinked-plugin', $res['slug'] );
		self::assertSame( array( true, true, true ), $res['results'] );
		self::assertSame( 1, $res['fs_calls'] );

		$fallback = $this->api_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
function wp_get_wp_version(): string { return '6.9-beta1'; }
$GLOBALS['wp_version']    = 'invalid';
$wp_ver                   = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::current_wordpress_version();
$versions                 = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::runtime_versions();
$with_const               = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
$GLOBALS['wp_filesystem'] = new stdClass();
$with_foreign_fs          = \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
echo json_encode(
	array(
		'wp_ver'          => $wp_ver,
		'runtime_wp'      => is_array( $versions ) ? $versions[1] : null,
		'with_const'      => $with_const,
		'with_foreign_fs' => $with_foreign_fs,
	)
);
PHP
		);
		self::assertSame( '6.9.0-beta.1', $fallback['wp_ver'] );
		self::assertSame( '6.9.0-beta.1', $fallback['runtime_wp'] );
		self::assertTrue( $fallback['with_const'] );
		self::assertFalse( $fallback['with_foreign_fs'] );
	}

	public function test_custom_source_with_github_provider_keeps_case_sensitive_dedup_and_empty_boot_handles_legacy_state(): void {
		$copy_old   = RuntimeProbeHarness::copy_full_runtime( $this->root . '/old-state', '1.0.0' );
		$state_path = $copy_old . '/src/Runtime/SelectedRuntimeState.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read legacy SelectedRuntimeState fixture.
		$state_src = (string) file_get_contents( $state_path );
		$state_upd = (string) preg_replace( '/public function rejected_targets\(\): array \{.*?\n\t\}/s', '', $state_src );
		self::assertNotSame( $state_src, $state_upd );
		RuntimeProbeHarness::write_file( $state_path, $state_upd );

		$empty = $this->api_probe(
			<<<'PHP'
require $data['old'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'code' => $act['code'] ) );
PHP,
			array( 'old' => $copy_old )
		);
		self::assertTrue( $empty['loaded'] );
		self::assertSame( 'runtime_active', $empty['code'] );

		$this->write_api_plugin( 'example-plugin', 'https://git.example.com/Acme/Package' );
		$conflict = $this->api_probe(
			<<<'PHP'
$r    = require $data['bootstrap'];
$list = static fn (): array => array( 'ok' => true, 'candidates' => array() );
$resv = static fn (): array => array( 'ok' => false, 'code' => 'release_unavailable' );
$src  = $r->with_release_source( 'custom-git', 'https://git.example.com', $list, $resv );
$h1   = $src->plugin( $data['plugin'], repository: 'Acme/Package', repository_id: '55', provider: 'github' );
$h2   = $src->plugin( $data['plugin'], repository: 'acme/package', repository_id: '55', provider: 'github' );
$h1->register();
$h2->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded' => $act['loaded'],
	'h1'     => $h1->status()['code'],
	'h2'     => $h2->status()['code'],
) );
PHP
		);
		self::assertTrue( $conflict['loaded'] );
		self::assertSame( 'target_active', $conflict['h1'] );
		self::assertSame( 'target_declaration_conflict', $conflict['h2'] );
	}

	public function test_symlinked_runtime_entrypoint_loads_lifecycle_and_manifest_from_elected_root(): void {
		$this->write_api_plugin( 'example-plugin', 'https://releases.example.com/acme/package' );

		$in_root_elected = RuntimeProbeHarness::copy_full_runtime( $this->root . '/elected-symlink-in-root', '1.2.0' );
		RuntimeProbeHarness::write_file( $in_root_elected . '/entry/.keep', '' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move runtime.php inside an elected-root subdirectory.
		rename( $in_root_elected . '/runtime.php', $in_root_elected . '/entry/runtime.php' );
		self::assertTrue( symlink( $in_root_elected . '/entry/runtime.php', $in_root_elected . '/runtime.php' ) );

		$in_root = $this->api_probe(
			<<<'PHP'
$r = require $data['copy'] . '/bootstrap.php';
$h = $r->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'], repository: 'acme/package' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array(
	'loaded'       => $act['loaded'],
	'code'         => $act['code'],
	'target'       => $h->status()['code'],
	'updater_file' => ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class ) )->getFileName(),
) );
PHP,
			array( 'copy' => $in_root_elected )
		);
		self::assertTrue( $in_root['loaded'] );
		self::assertSame( 'runtime_active', $in_root['code'] );
		self::assertSame( 'target_active', $in_root['target'] );
		self::assertSame( realpath( $in_root_elected ) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'WordPress' . DIRECTORY_SEPARATOR . 'NativePackageUpdater.php', $in_root['updater_file'] );

		$decoy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/decoy-runtime-target', '1.0.0' );
		RuntimeProbeHarness::write_file( $decoy . '/json-manifest.php', "<?php throw new \\RuntimeException( 'decoy manifest loaded' );\n" );
		foreach ( array( 'runtime.php', 'bootstrap.php', 'json-manifest.php' ) as $escaped_file ) {
			$escaped_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/escaped-' . str_replace( '.', '-', $escaped_file ), '1.2.0' );
			RuntimeProbeHarness::remove_tree( $escaped_copy . '/' . $escaped_file );
			self::assertTrue( symlink( $decoy . '/' . $escaped_file, $escaped_copy . '/' . $escaped_file ), $escaped_file );

			$escaped = $this->api_probe(
				<<<'PHP'
require $data['repo'] . '/tests/bootstrap.php';
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false );
$reg    = $broker->register_candidate( $data['copy'] . '/runtime-copy.json' );
$act    = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
echo json_encode( array( 'reg' => $reg, 'loaded' => $act['loaded'], 'code' => $act['code'] ) );
PHP,
				array(
					'copy' => $escaped_copy,
					'repo' => RuntimeProbeHarness::repo_root(),
				)
			);
			self::assertFalse( $escaped['reg'], $escaped_file );
			self::assertFalse( $escaped['loaded'], $escaped_file );
			self::assertSame( 'runtime_selection_inactive', $escaped['code'], $escaped_file );
		}

		$post_swap = RuntimeProbeHarness::copy_full_runtime( $this->root . '/post-election-manifest-swap', '1.2.0' );
		$swapped   = $this->api_probe(
			<<<'PHP'
$r = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
unlink( $data['copy'] . '/json-manifest.php' );
symlink( $data['decoy'] . '/json-manifest.php', $data['copy'] . '/json-manifest.php' );
$h = $r->json_manifest( 'https://releases.example.com/releases.json' )->plugin( $data['plugin'], repository: 'acme/package' );
$h->register();
echo json_encode( array( 'loaded' => $act['loaded'], 'target' => $h->status()['code'] ) );
PHP,
			array(
				'copy'  => $post_swap,
				'decoy' => $decoy,
			)
		);
		self::assertTrue( $swapped['loaded'] );
		self::assertSame( 'declaration_invalid', $swapped['target'] );
	}

	public function test_lazy_classmap_limits_front_end_loaded_files_beats_composer_and_enforces_containment(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$winner = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-winner', '2.0.0' );
		$losing = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-losing', '1.0.0' );

		foreach ( array(
			'zero_targets'    => 5,
			'explicit_github' => 22,
		) as $mode => $max_files ) {
			$res = $this->api_probe(
				<<<'PHP'
function get_current_network_id(): int { return 1; }
$reg    = require $data['copy'] . '/bootstrap.php';
$handle = null;
$reg_ok = null;
if ( 'explicit_github' === $data['mode'] ) {
	$handle = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
	$reg_ok = $handle->register();
}
foreach ( $GLOBALS['ran_test_hooks']['after_setup_theme'] ?? [] as $cb ) {
	$cb();
}
$real_root = realpath( $data['copy'] );
$loaded    = array_values( array_filter( get_included_files(), static fn ( string $f ): bool => is_string( realpath( $f ) ) && str_starts_with( realpath( $f ), $real_root . DIRECTORY_SEPARATOR ) ) );
$deferred  = [
	'validator' => class_exists( \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false ),
	'scanner'   => class_exists( \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanner::class, false ),
	'artifact'  => class_exists( \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact::class, false ),
	'service'   => class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false ),
	'transport' => class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::class, false ),
	'proj'      => class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	'modal'     => class_exists( \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::class, false ),
	'chrome'    => class_exists( \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome::class, false ),
];
echo json_encode( [
	'count'       => count( $loaded ),
	'deferred'    => $deferred,
	'reg_ok'      => $reg_ok,
	'target_code' => null !== $handle ? ( $handle->status()['code'] ?? null ) : null,
], JSON_THROW_ON_ERROR );
PHP,
				array(
					'copy' => $winner,
					'mode' => $mode,
				),
				'false'
			);
			if ( 'explicit_github' === $mode ) {
				self::assertTrue( $res['reg_ok'] );
				self::assertSame( 'target_active', $res['target_code'] );
			}
			self::assertLessThanOrEqual( $max_files, $res['count'], $mode );
			foreach ( $res['deferred'] as $name => $is_loaded ) {
				self::assertFalse( $is_loaded, $mode . ' must not eagerly load ' . $name );
			}
		}

		$escape_target = RuntimeProbeHarness::write_file( $this->root . '/outside-escape.php', "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Archive;\nfinal class ArchiveScanResult {}\n" );
		$winner_escape = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-escape', '2.1.0' );

		$res_order = $this->api_probe(
			<<<'PHP'
$losing = $data['losing'];
$winner = $data['winner'];
spl_autoload_register(
	static function ( string $symbol ) use ( $losing ): void {
		$prefix = 'RAN\\WPReleaseUpdater\\V1\\';
		if ( str_starts_with( $symbol, $prefix ) ) {
			$path = $losing . '/src/' . str_replace( '\\', '/', substr( $symbol, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $path ) ) {
				require_once $path;
			}
		}
	}
);
require $losing . '/bootstrap.php';
require $winner . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$before = class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false );
$file = ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class ) )->getFileName();
echo json_encode( [
	'loaded'   => $act['loaded'],
	'before'   => $before,
	'actual'   => realpath( (string) $file ),
	'expected' => realpath( $winner . '/src/Provider/ReleaseCustodyService.php' ),
] );
PHP,
			array(
				'losing' => $losing,
				'winner' => $winner,
			),
			'false'
		);
		self::assertTrue( $res_order['loaded'] );
		self::assertFalse( $res_order['before'] );
		self::assertSame( $res_order['expected'], $res_order['actual'] );

		$res_escape = $this->api_probe(
			<<<'PHP'
require $data['winner'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
unlink( $data['winner'] . '/src/Archive/ArchiveScanResult.php' );
symlink( $data['escape'], $data['winner'] . '/src/Archive/ArchiveScanResult.php' );
unlink( $data['winner'] . '/src/Archive/ArchiveScanner.php' );
$escape_code = null;
$escape_msg  = null;
try {
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanResult::class );
} catch ( RuntimeException $error ) {
	$escape_code = $error->getCode();
	$escape_msg  = $error->getMessage();
}
$missing_code = null;
$missing_msg  = null;
try {
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanner::class );
} catch ( RuntimeException $error ) {
	$missing_code = $error->getCode();
	$missing_msg  = $error->getMessage();
}
echo json_encode( [
	'loaded'       => $act['loaded'],
	'escape_code'  => $escape_code,
	'escape_msg'   => $escape_msg,
	'missing_code' => $missing_code,
	'missing_msg'  => $missing_msg,
] );
PHP,
			array(
				'winner' => $winner_escape,
				'escape' => $escape_target,
			),
			'false'
		);
		self::assertTrue( $res_escape['loaded'] );
		self::assertSame( 102, $res_escape['escape_code'] );
		self::assertStringContainsString( 'outside the selected runtime root', (string) $res_escape['escape_msg'] );
		self::assertSame( 102, $res_escape['missing_code'] );
		self::assertStringContainsString( 'missing or unreadable', (string) $res_escape['missing_msg'] );
	}

	public function test_admin_cron_cli_eagerly_loads_catches_truncated_files_and_survives_folder_removal_while_frontend_preloads_on_upgrade_hooks(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		foreach ( array( 'admin', 'cron', 'cli' ) as $context ) {
			$healthy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/eager-ok-' . $context, '2.0.0' );
			$broken  = RuntimeProbeHarness::copy_full_runtime( $this->root . '/eager-broken-' . $context, '2.0.0' );
			RuntimeProbeHarness::write_file( $broken . '/src/Provider/ReleaseCustodyService.php', "<?php\nnamespace RAN\\WPReleaseUpdater\\V1\\Provider;\nclass ReleaseCustodyService { public function (\n" );

			$prefix = match ( $context ) {
				'cron'  => "define('DOING_CRON', true);\n",
				'cli'   => "define('WP_CLI', true);\n",
				default => '',
			};
			$ok_res = $this->api_probe(
				$prefix . <<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$loaded_at_boot = [
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::class, false ),
];
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $data['copy'], FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $data['copy'] );
$saved = null;
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? [] as $cb ) {
	$saved = $cb( (object) [ 'response' => [], 'no_update' => [] ] );
}
echo json_encode( [
	'loaded'         => $act['loaded'],
	'target_code'    => $h->status()['code'],
	'loaded_at_boot' => $loaded_at_boot,
	'saved_object'   => is_object( $saved ),
] );
PHP,
				array( 'copy' => $healthy ),
				'admin' === $context ? 'true' : 'false'
			);
			self::assertTrue( $ok_res['loaded'], $context );
			self::assertSame( 'target_active', $ok_res['target_code'], $context );
			self::assertSame( array( true, true, true, true ), $ok_res['loaded_at_boot'], $context );
			self::assertTrue( $ok_res['saved_object'], $context );

			$fail_res = $this->api_probe(
				$prefix . self::EVENT_COLLECTOR_STUB . <<<'PHP'
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'act' => $act, 'events' => $GLOBALS['ran_events'] ] );
PHP,
				array( 'copy' => $broken ),
				'admin' === $context ? 'true' : 'false'
			);
			self::assertFalse( $fail_res['act']['loaded'], $context );
			self::assertSame( 'runtime_load_failed', $fail_res['act']['code'], $context );
			self::assertSame( 'runtime_parse_error', $fail_res['events'][0]['reason'] ?? null, $context );
		}

		$empty_file_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/eager-empty-admin', '2.0.0' );
		RuntimeProbeHarness::write_file( $empty_file_copy . '/src/Provider/ReleaseCustodyService.php', "<?php\n" );
		$empty_res = $this->api_probe(
			self::EVENT_COLLECTOR_STUB . <<<'PHP'
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
echo json_encode( [ 'act' => $act, 'events' => $GLOBALS['ran_events'] ] );
PHP,
			array( 'copy' => $empty_file_copy )
		);
		self::assertFalse( $empty_res['act']['loaded'] );
		self::assertSame( 'runtime_load_failed', $empty_res['act']['code'] );
		self::assertSame( 'candidate_unreadable', $empty_res['events'][0]['reason'] ?? null );

		foreach ( array( 'upgrader_package_options', 'upgrader_pre_install', 'delete_plugin', 'delete_theme' ) as $hook ) {
			$rest_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/rest-preload-' . $hook, '2.0.0' );
			$rest_res  = $this->api_probe(
				<<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$before = class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false );
$sentinel = array( 'unchanged' => true );
$returned = $sentinel;
foreach ( $GLOBALS['ran_test_hooks'][ $data['hook'] ] ?? [] as $cb ) {
	if ( 'upgrader_pre_install' === $data['hook'] ) {
		$returned = $cb( $returned, array() );
	} elseif ( 'upgrader_package_options' === $data['hook'] ) {
		$returned = $cb( $returned );
	} else {
		$cb( 'example-plugin/example-plugin.php' );
	}
}
$after_hook = [
	class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	class_exists( \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator::class, false ),
];
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $data['copy'], FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $data['copy'] );
$saved = null;
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? [] as $cb ) {
	$saved = $cb( (object) [ 'response' => [], 'no_update' => [] ] );
}
echo json_encode( [
	'loaded'      => $act['loaded'],
	'before'      => $before,
	'after_hook'  => $after_hook,
	'unchanged'   => $sentinel === $returned,
	'saved_ok'    => is_object( $saved ),
] );
PHP,
				array(
					'copy' => $rest_copy,
					'hook' => $hook,
				),
				'false'
			);
			self::assertTrue( $rest_res['loaded'], $hook );
			self::assertFalse( $rest_res['before'], $hook );
			self::assertSame( array( true, true, true ), $rest_res['after_hook'], $hook );
			self::assertTrue( $rest_res['unchanged'], $hook );
			self::assertTrue( $rest_res['saved_ok'], $hook );
		}

		foreach ( array( 'src/Provider/ReleaseCustodyService.php', 'src/Dependency/FailureText.php' ) as $index => $damaged_rel ) {
			$damaged_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/rest-damaged-' . $index, '2.0.0' );
			RuntimeProbeHarness::write_file( $damaged_copy . '/' . $damaged_rel, "<?php\nclass Broken { public function (\n" );
			$damaged_res = $this->api_probe(
				self::EVENT_COLLECTOR_STUB . <<<'PHP'
require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );
$opts = array( 'package' => 'unrelated.zip' );
$resp = true;
foreach ( $GLOBALS['ran_test_hooks']['upgrader_package_options'] ?? [] as $cb ) { $opts = $cb( $opts ); }
foreach ( $GLOBALS['ran_test_hooks']['upgrader_pre_install'] ?? [] as $cb ) { $resp = $cb( $resp, array() ); }
foreach ( $GLOBALS['ran_test_hooks']['delete_plugin'] ?? [] as $cb ) { $cb( 'unrelated/unrelated.php' ); }
echo json_encode( [
	'loaded'       => $act['loaded'],
	'opts_same'    => array( 'package' => 'unrelated.zip' ) === $opts,
	'resp_same'    => true === $resp,
	'other_loaded' => class_exists( \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::class, false )
		&& class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false ),
	'events'       => $GLOBALS['ran_events'],
] );
PHP,
				array( 'copy' => $damaged_copy ),
				'false'
			);
			self::assertTrue( $damaged_res['loaded'], $damaged_rel );
			self::assertTrue( $damaged_res['opts_same'], $damaged_rel );
			self::assertTrue( $damaged_res['resp_same'], $damaged_rel );
			self::assertTrue( $damaged_res['other_loaded'], $damaged_rel );
			self::assertCount( 1, $damaged_res['events'], $damaged_rel );
			self::assertSame( 'runtime_load', $damaged_res['events'][0]['stage'] ?? null, $damaged_rel );
			self::assertSame( 'runtime_load_failed', $damaged_res['events'][0]['code'] ?? null, $damaged_rel );
			self::assertSame( 'runtime_parse_error', $damaged_res['events'][0]['reason'] ?? null, $damaged_rel );
		}
	}

	public function test_quick_start_reuses_preloaded_headers_once_and_refresh_rereads_disk(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );
		$res = $this->api_probe(
			<<<'PHP'
$reg = require $data['bootstrap'];
$h   = $reg->plugin( $data['plugin'], null, '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( [ 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ] );

$src = (string) file_get_contents( $data['plugin'] );
file_put_contents( $data['plugin'], str_replace( 'Version: 1.0.0', 'Version: 1.0.1', $src ) );

$check_cb = $GLOBALS['ran_test_hooks']['ran_wp_release_updater_check_releases_v1'][0] ?? null;
$before_refresh = is_callable( $check_cb ) ? $check_cb( null, 'plugin', 'example-plugin/example-plugin.php' ) : null;

$refreshed     = $h->refresh();
$after_refresh = is_callable( $check_cb ) ? $check_cb( null, 'plugin', 'example-plugin/example-plugin.php' ) : null;

echo json_encode( [
	'loaded'         => $act['loaded'],
	'status_code'    => $h->status()['code'],
	'before_version' => $before_refresh['installed_version'] ?? null,
	'refreshed'      => $refreshed,
	'after_version'  => $after_refresh['installed_version'] ?? null,
] );
PHP
		);
		self::assertTrue( $res['loaded'] );
		self::assertSame( 'target_active', $res['status_code'] );
		self::assertSame( '1.0.0', $res['before_version'] );
		self::assertTrue( $res['refreshed'] );
		self::assertSame( '1.0.1', $res['after_version'] );
	}

	public function test_frontend_lazy_load_fault_revokes_runtime_state_and_fails_closed_without_uncaught_exception(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/example-plugin' );

		$revoke_res = $this->api_probe(
			<<<'PHP'
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/RequestBroker.php';
require_once dirname( $data['bootstrap'] ) . '/src/Runtime/SelectedRuntimeState.php';
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, null, null, true );
$GLOBALS[ \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::global_key() ] = $broker;
$state  = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState( $broker );
$t1     = $state->for_target( 'k1' );
$t2     = $state->for_target( 'k2' );
$t1->revoke( 'runtime_load_failed' );
echo json_encode( array(
	'owner_live' => $state->broker_is_live(),
	't1_live'    => $t1->broker_is_live(),
	't2_live'    => $t2->broker_is_live(),
	'owner_code' => $state->liveness_code(),
	't2_code'    => $t2->liveness_code(),
	'readiness'  => $state->release_readiness_code(),
) );
PHP
		);
		self::assertFalse( $revoke_res['owner_live'] );
		self::assertFalse( $revoke_res['t1_live'] );
		self::assertFalse( $revoke_res['t2_live'] );
		self::assertSame( 'runtime_load_failed', $revoke_res['owner_code'] );
		self::assertSame( 'runtime_load_failed', $revoke_res['t2_code'] );
		self::assertSame( 'runtime_unavailable', $revoke_res['readiness'] );

		$preload_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-revoke-preload', '2.0.0' );
		$preload_res  = $this->api_probe(
			self::EVENT_COLLECTOR_STUB . <<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$deferred_before = ! class_exists( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class, false )
	&& ! class_exists( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::class, false );
is_file( $data['copy'] . '/src/Provider/ReleaseCustodyService.php' );
filesize( $data['copy'] . '/src/Provider/ReleaseCustodyService.php' );
file_put_contents( $data['copy'] . '/src/Provider/ReleaseCustodyService.php', '' );
file_put_contents( $data['copy'] . '/src/Provider/ReleaseDownloadTransport.php', '' );
$opts = array( 'package' => 'unrelated.zip' );
foreach ( $GLOBALS['ran_test_hooks']['upgrader_package_options'] ?? array() as $cb ) { $opts = $cb( $opts ); }
foreach ( $GLOBALS['ran_test_hooks']['delete_plugin'] ?? array() as $cb ) { $cb( 'unrelated/unrelated.php' ); }
$update_result = false;
foreach ( $GLOBALS['ran_test_hooks']['update_plugins_github.com'] ?? array() as $cb ) {
	$update_result = $cb( $update_result, array( 'Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example-plugin' ), 'example-plugin/example-plugin.php', array() );
}
$check_result = null;
foreach ( $GLOBALS['ran_test_hooks']['ran_wp_release_updater_check_releases_v1'] ?? array() as $cb ) {
	$check_result = $cb( $check_result, 'plugin', 'example-plugin/example-plugin.php' );
}
$stored = (object) array( 'response' => array(), 'no_update' => array() );
foreach ( $GLOBALS['ran_test_hooks']['pre_set_site_transient_update_plugins'] ?? array() as $cb ) { $stored = $cb( $stored ); }
$rel_list = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
echo json_encode( array( 'loaded' => $act['loaded'], 'deferred_before' => $deferred_before, 'opts_same' => array( 'package' => 'unrelated.zip' ) === $opts, 'status' => $h->status(), 'diagnostics' => $h->diagnostics(), 'refresh' => $h->refresh(), 'update_result' => $update_result, 'check_result' => $check_result, 'stored_object' => is_object( $stored ), 'rel_list' => $rel_list, 'broker_diag' => $reg->diagnostics(), 'load_events' => array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) ), 'release_events' => array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'release_source' === ( $e['stage'] ?? null ) ) ) ) );
PHP,
			array( 'copy' => $preload_copy ),
			'false'
		);
		self::assertTrue( $preload_res['loaded'] && $preload_res['deferred_before'] && $preload_res['opts_same'] && $preload_res['stored_object'] );
		self::assertSame( array( 'inactive', 'runtime_load_failed', false, false, null, false, 'runtime_unavailable' ), array( $preload_res['status']['state'], $preload_res['status']['code'], $preload_res['refresh'], $preload_res['update_result'], $preload_res['check_result'], $preload_res['rel_list']['ok'], $preload_res['rel_list']['code'] ) );
		self::assertSame( array( array( 'code' => 'runtime_load_failed' ) ), $preload_res['diagnostics']['diagnostics'] );
		self::assertCount( 1, $preload_res['load_events'] );
		self::assertSame( 'inactive', $preload_res['broker_diag']['state'] ?? null );
		self::assertContains( 'runtime_load_failed', array_column( $preload_res['broker_diag']['diagnostics'] ?? array(), 'code' ) );
		self::assertSame( array( 'runtime_load', 'runtime_load_failed', 'candidate_unreadable' ), array( $preload_res['load_events'][0]['stage'], $preload_res['load_events'][0]['code'], $preload_res['load_events'][0]['reason'] ) );
		self::assertSame( 'runtime_not_live', $preload_res['release_events'][0]['reason'] ?? null );

		foreach ( array( 'empty', 'chmod' ) as $mode ) {
			$direct_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-revoke-direct-' . $mode, '2.0.0' );
			$target_file = $direct_copy . '/src/Provider/ReleaseDownloadTransport.php';
			try {
				$direct_res = $this->api_probe(
					self::EVENT_COLLECTOR_STUB . <<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$h   = $reg->plugin( $data['plugin'], 'acme/example-plugin', '42' );
$h->register();
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
if ( 'empty' === $data['mode'] ) {
	file_put_contents( $data['target'], '' );
} else {
	chmod( $data['target'], 0000 );
	if ( is_readable( $data['target'] ) ) {
		chmod( $data['target'], 0600 );
		echo json_encode( array( 'skipped' => true ) );
		exit( 0 );
	}
}
$rel1 = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
$rel2 = $reg->releases( 'plugin', 'acme/example-plugin', '42', 'github' )->list();
$upd  = false;
foreach ( $GLOBALS['ran_test_hooks']['update_plugins_github.com'] ?? array() as $cb ) {
	$upd = $cb( $upd, array( 'Version' => '1.0.0', 'UpdateURI' => 'https://github.com/acme/example-plugin' ), 'example-plugin/example-plugin.php', array() );
}
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'skipped' => false, 'loaded' => $act['loaded'], 'rel1' => $rel1, 'rel2' => $rel2, 'upd' => $upd, 'status' => $h->status(), 'refresh' => $h->refresh(), 'load_events' => $load_events ) );
PHP,
					array(
						'copy'   => $direct_copy,
						'mode'   => $mode,
						'target' => $target_file,
					),
					'false'
				);
				if ( true === ( $direct_res['skipped'] ?? false ) ) {
					continue;
				}
				self::assertTrue( $direct_res['loaded'], $mode );
				self::assertSame( array( false, 'runtime_unavailable', false, 'runtime_unavailable', false, 'inactive', 'runtime_load_failed', false ), array( $direct_res['rel1']['ok'], $direct_res['rel1']['code'], $direct_res['rel2']['ok'], $direct_res['rel2']['code'], $direct_res['upd'], $direct_res['status']['state'], $direct_res['status']['code'], $direct_res['refresh'] ), $mode );
				self::assertCount( 1, $direct_res['load_events'], $mode );
				self::assertSame( 'candidate_unreadable', $direct_res['load_events'][0]['reason'] ?? null, $mode );
			} finally {
				if ( 'chmod' === $mode && is_file( $target_file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions before teardown.
					chmod( $target_file, 0600 );
				}
			}
		}

		$custom_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-revoke-custom', '2.0.0' );
		$custom_res  = $this->api_probe(
			self::EVENT_COLLECTOR_STUB . <<<'PHP'
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
file_put_contents( $data['copy'] . '/src/Contract/CanonicalUpdateUri.php', '' );
$res = $reg->with_release_source(
	'custom', 'https://releases.example.com',
	static fn (): array => array( 'ok' => true, 'candidates' => array() ),
	static fn (): array => array( 'ok' => false, 'code' => 'release_unavailable' )
)->releases( 'plugin', 'acme/example-plugin', 'example-plugin' )->list();
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'res' => $res, 'broker_state' => $reg->diagnostics()['state'], 'load_events' => $load_events ) );
PHP,
			array( 'copy' => $custom_copy ),
			'false'
		);
		self::assertTrue( $custom_res['loaded'] );
		self::assertFalse( $custom_res['res']['ok'] );
		self::assertSame( 'runtime_unavailable', $custom_res['res']['code'] );
		self::assertSame( 'inactive', $custom_res['broker_state'] );
		self::assertCount( 1, $custom_res['load_events'] );

		$dep_copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-revoke-dep', '2.0.0' );
		RuntimeProbeHarness::remove_tree( $dep_copy . '/json-manifest.php' );
		$dep_res = $this->api_probe(
			<<<'PHP'
$GLOBALS['ran_events'] = array();
$GLOBALS['ran_throw']  = null;
function do_action( string $tag, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $tag ) {
		$GLOBALS['ran_events'][] = $args[0];
		if ( null !== $GLOBALS['ran_throw'] ) {
			throw new $GLOBALS['ran_throw']( 'listener boom' );
		}
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$obs = array();
foreach ( array( 'unsupported', 'manifest' ) as $k ) {
	foreach ( array( \RuntimeException::class, \InvalidArgumentException::class ) as $c ) {
		$GLOBALS['ran_events'] = array();
		$GLOBALS['ran_throw']  = $c;
		try {
			( 'manifest' === $k ? $reg->json_manifest( 'https://releases.example.com/manifest.json' )->releases( 'plugin', 'acme/example-plugin', 'example-plugin' ) : $reg->releases( 'plugin', 'acme/example-plugin', 'example-plugin', 'custom' ) )->list();
			$caught = null;
		} catch ( \Throwable $e ) {
			$caught = $e::class;
		}
		$obs[ $k . ':' . $c ] = array( $caught, count( $GLOBALS['ran_events'] ) );
	}
}
$GLOBALS['ran_throw']  = null;
$GLOBALS['ran_events'] = array();
file_put_contents( $data['copy'] . '/src/Dependency/WordPressDirectFilesystem.php', "<?php\nclass Broken { function ( }\n" );
$threw = false;
try {
	\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::direct_filesystem_available();
} catch ( \Throwable ) {
	$threw = true;
}
$load_events = array_values( array_filter( $GLOBALS['ran_events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
echo json_encode( array( 'loaded' => $act['loaded'], 'obs' => $obs, 'threw' => $threw, 'broker_state' => $reg->diagnostics()['state'], 'load_events' => $load_events ) );
PHP,
			array( 'copy' => $dep_copy ),
			'false'
		);
		self::assertTrue( $dep_res['loaded'] );
		self::assertSame(
			array(
				'unsupported:' . \RuntimeException::class => array( \RuntimeException::class, 1 ),
				'unsupported:' . \InvalidArgumentException::class => array( \InvalidArgumentException::class, 1 ),
				'manifest:' . \RuntimeException::class    => array( \RuntimeException::class, 1 ),
				'manifest:' . \InvalidArgumentException::class => array( \InvalidArgumentException::class, 1 ),
			),
			$dep_res['obs']
		);
		self::assertTrue( $dep_res['threw'] );
		self::assertSame( 'inactive', $dep_res['broker_state'] );
		self::assertCount( 1, $dep_res['load_events'] );
		self::assertSame( 'runtime_parse_error', $dep_res['load_events'][0]['reason'] ?? null );
	}

	public function test_bootstrap_after_setup_theme_prefers_wp_get_wp_version_over_tampered_global(): void {
		$copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/bootstrap-wp-getter', '2.0.0' );
		foreach ( array(
			'getter_wins_over_tampered_global' => array( '7.0.0', 'invalid', 'active' ),
			'invalid_getter_fails_closed'      => array( 'invalid', '7.0.0', 'inactive' ),
			'fallback_without_getter'          => array( null, '6.6.0', 'active' ),
		) as $label => list( $getter, $global, $expected ) ) {
			$fn  = null === $getter ? '' : 'function wp_get_wp_version(): string { return (string) $GLOBALS[\'ran_getter_ver\']; }';
			$res = $this->api_probe(
				$fn . '$GLOBALS["ran_getter_ver"]=$data["g"];$GLOBALS["wp_version"]=$data["w"];$r=require $data["c"]."/bootstrap.php";foreach($GLOBALS["ran_test_hooks"]["after_setup_theme"]??[] as $cb){$cb();}$d=$r->diagnostics();echo json_encode(["s"=>$d["state"],"c"=>array_column($d["diagnostics"],"code")]);',
				array(
					'c' => $copy,
					'g' => $getter ?? '',
					'w' => $global,
				),
				'false'
			);
			self::assertSame( $expected, $res['s'], $label );
			if ( 'invalid_getter_fails_closed' === $label ) {
				self::assertContains( 'runtime_environment_invalid', $res['c'] );
			}
		}
	}

	public function test_damaged_lazy_kernel_is_contained_by_frontend_release_source_and_preserves_observer_propagation(): void {
		foreach ( array(
			'parse_error' => array( "<?php\nclass Broken { function ( }\n", 'runtime_parse_error' ),
			'truncated'   => array( '', 'candidate_unreadable' ),
		) as $label => list( $damage, $expected_load_reason ) ) {
			$copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/lazy-kernel-' . $label, '2.0.0' );
			$res  = $this->api_probe(
				<<<'PHP'
$GLOBALS['ran_events'] = array();
$GLOBALS['ran_throw']  = false;
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['ran_events'][] = $args[0];
		if ( $GLOBALS['ran_throw'] && 'release_source' === ( $args[0]['stage'] ?? null ) ) {
			throw new \RuntimeException( 'observer-boom' );
		}
	}
}
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
file_put_contents( $data['copy'] . '/src/Runtime/SelectedRuntimeKernel.php', $data['damage'] );
$src   = $reg->releases( 'plugin', 'acme/acme', '123' );
$first = $src->inspect( '1', 'v1.0.0' );
$next  = $reg->releases( 'plugin', 'acme/acme', '123' )->list();
$GLOBALS['ran_throw'] = true;
$propagated           = null;
try {
	$reg->releases( 'plugin', 'acme/acme', '123' )->list();
} catch ( \RuntimeException $error ) {
	$propagated = $error->getMessage();
}
echo json_encode(
	array(
		'loaded'     => $act['loaded'],
		'first'      => $first['code'],
		'next'       => $next['code'],
		'propagated' => $propagated,
		'events'     => $GLOBALS['ran_events'],
	)
);
PHP,
				array(
					'copy'   => $copy,
					'damage' => $damage,
				),
				'false'
			);
			self::assertTrue( $res['loaded'], $label );
			self::assertSame( 'runtime_unavailable', $res['first'], $label );
			self::assertSame( 'runtime_unavailable', $res['next'], $label );
			self::assertSame( 'observer-boom', $res['propagated'], $label );
			$load_events    = array_values( array_filter( $res['events'], static fn ( array $e ): bool => 'runtime_load_failed' === ( $e['code'] ?? null ) ) );
			$release_events = array_values( array_filter( $res['events'], static fn ( array $e ): bool => 'release_source' === ( $e['stage'] ?? null ) ) );
			self::assertCount( 1, $load_events, $label );
			self::assertSame( $expected_load_reason, $load_events[0]['reason'] ?? null, $label );
			self::assertSame( 'release_source_composition_threw', $release_events[0]['reason'] ?? null, $label );
			self::assertSame( 'runtime_not_live', $release_events[1]['reason'] ?? null, $label );
		}
	}

	public function test_zero_target_activation_captures_network_id_before_deferred_registration(): void {
		$this->write_api_plugin( 'example-plugin', 'https://github.com/acme/net-demo' );
		$copy = RuntimeProbeHarness::copy_full_runtime( $this->root . '/net-capture', '2.0.0' );
		$res  = $this->api_probe(
			<<<'PHP'
$GLOBALS['ran_net_id'] = 1;
function get_current_network_id(): int { return (int) $GLOBALS['ran_net_id']; }
$reg = require $data['copy'] . '/bootstrap.php';
$act = $GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$GLOBALS['ran_net_id'] = 2;
$handle                = $reg->plugin( $data['plugin'], 'acme/net-demo', '42' );
$reg_ok                = $handle->register();
$on_net_2              = $reg->has_registered_target( 'plugin', 'example-plugin/example-plugin.php' );
$GLOBALS['ran_net_id'] = 1;
$on_net_1              = $reg->has_registered_target( 'plugin', 'example-plugin/example-plugin.php' );
echo json_encode(
	array(
		'loaded'   => $act['loaded'],
		'reg_ok'   => $reg_ok,
		'code'     => $handle->status()['code'],
		'on_net_1' => $on_net_1,
		'on_net_2' => $on_net_2,
	)
);
PHP,
			array( 'copy' => $copy ),
			'false'
		);
		self::assertTrue( $res['loaded'] );
		self::assertTrue( $res['reg_ok'] );
		self::assertSame( 'target_active', $res['code'] );
		self::assertTrue( $res['on_net_1'] );
		self::assertFalse( $res['on_net_2'] );
	}

	private function seed_concise_fixtures(): void {
		RuntimeProbeHarness::write_plugin( $this->root, 'plugin', 'https://github.com/acme/example', '1.0.0', 'plugin.php' );
		RuntimeProbeHarness::write_file( $this->root . '/theme/style.css', "/*\nTheme Name: Example Theme\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example-theme\n*/\n" );
		RuntimeProbeHarness::write_theme( $this->root, 'manager-theme', 'https://github.com/acme/managed-theme' );
		RuntimeProbeHarness::write_plugin( $this->root, 'forced-plugin', 'https://github.com/acme/forced-plugin' );
		RuntimeProbeHarness::write_plugin( $this->root, 'late-plugin', 'https://github.com/acme/late-plugin' );
		RuntimeProbeHarness::write_plugin( $this->root, 'canonical', 'HTTPS://GitHub.com/acme/example/', '1.0.0', 'plugin.php' );
		RuntimeProbeHarness::write_plugin( $this->root, 'mismatch', 'https://github.com/acme/other', '1.0.0', 'plugin.php' );
	}

	private function write_api_plugin( string $slug, string $update_uri ): void {
		RuntimeProbeHarness::write_plugin( $this->root . '/plugins', $slug, $update_uri, '1.0.0', $slug . '.php' );
	}

	private function write_api_theme( string $slug, string $update_uri ): void {
		RuntimeProbeHarness::write_theme( $this->root . '/themes', $slug, $update_uri );
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<int|string,mixed>
	 */
	private function concise_probe( string $body, array $extra = array() ): array {
		$data     = array_merge(
			array(
				'bootstrap' => RuntimeProbeHarness::repo_root() . '/bootstrap.php',
				'plugin'    => $this->root . '/plugin/plugin.php',
				'theme'     => $this->root . '/theme/style.css',
				'manager'   => $this->root . '/manager-theme/style.css',
				'forced'    => $this->root . '/forced-plugin/main.php',
				'late'      => $this->root . '/late-plugin/main.php',
				'canonical' => $this->root . '/canonical/plugin.php',
				'mismatch'  => $this->root . '/mismatch/plugin.php',
				'root'      => $this->root,
			),
			$extra
		);
		$preamble = <<<'PHP'
define('WP_PLUGIN_DIR', $data['root']);
function add_filter(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p0_1_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
function add_action(string $hook, mixed $callback, int $priority, int $arguments): void { $GLOBALS['p0_1_hooks'][] = array('hook' => $hook, 'callback' => $callback); }
$GLOBALS['p0_1_hooks'] = array();
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wp_theme_directories'] = array($data['root']);
PHP;
		return RuntimeProbeHarness::run_probe( $this->root, $body, $data, $preamble );
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<int|string,mixed>
	 */
	private function custom_source_probe( string $body, array $extra = array() ): array {
		$data     = array_merge(
			array(
				'bootstrap' => RuntimeProbeHarness::repo_root() . '/bootstrap.php',
				'dns_stub'  => dirname( __DIR__ ) . '/Support/provider-dns-stub.php',
				'plugins'   => $this->root . '/plugins',
				'root'      => $this->root,
			),
			$extra
		);
		$preamble = <<<'PHP'
require_once $data['dns_stub'];
define('WP_PLUGIN_DIR', $data['plugins']);
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['hooks'] = array();
function add_action(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
function do_action(string $tag, mixed ...$args): void { foreach ($GLOBALS['hooks'][$tag] ?? array() as $cb) { $cb(...$args); } }
function did_action(string $tag): int { return 0; }
function doing_action(?string $tag = null): bool { return false; }
function is_multisite(): bool { return false; }
function get_current_network_id(): int { return 1; }
function wp_normalize_path(string $p): string { return str_replace('\\', '/', $p); }
function get_filesystem_method(): string { return 'direct'; }
PHP;
		return RuntimeProbeHarness::run_probe( $this->root, $body, $data, $preamble, array( '-d', 'display_errors=1' ) );
	}

	/**
	 * @param array<string,string> $extra
	 * @return array<int|string,mixed>
	 */
	private function api_probe( string $body, array $extra = array(), string $is_admin_literal = 'true' ): array {
		$data     = array_merge(
			array(
				'bootstrap' => RuntimeProbeHarness::repo_root() . '/bootstrap.php',
				'plugin'    => $this->root . '/plugins/example-plugin/example-plugin.php',
				'theme'     => $this->root . '/themes/example-theme/style.css',
				'plugins'   => $this->root . '/plugins',
				'themes'    => $this->root . '/themes',
			),
			$extra
		);
		$preamble = <<<'PHP'
define('WP_PLUGIN_DIR', $data['plugins']);
define('FS_METHOD', 'direct');
$GLOBALS['wp_theme_directories'] = array($data['themes']);
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wpdb'] = new class { public string $options = 'wp_options'; public string $sitemeta = 'wp_sitemeta'; public string $base_prefix = 'wp_'; };
$GLOBALS['ran_test_hooks'] = array();
function add_filter(string $h, callable $c, int $p = 10, int $a = 1): bool { $GLOBALS['ran_test_hooks'][$h][] = $c; return true; }
function add_action(string $h, callable $c, int $p = 10, int $a = 1): bool { return add_filter($h, $c, $p, $a); }
function doing_action(string $h = ''): bool { return false; }
function did_action(string $h): int { return 0; }
$run_site_health = static function (): ?array {
	$tests = array();
	foreach ( $GLOBALS['ran_test_hooks']['site_status_tests'] ?? array() as $cb ) {
		$tests = $cb( $tests );
	}
	return isset( $tests['direct']['ran_wp_release_updater_status']['test'] )
		? ( $tests['direct']['ran_wp_release_updater_status']['test'] )()
		: null;
};
PHP
			. "\nfunction is_admin(): bool { return " . $is_admin_literal . '; }';
		return RuntimeProbeHarness::run_probe( $this->root, $body, $data, $preamble, array() );
	}
}
