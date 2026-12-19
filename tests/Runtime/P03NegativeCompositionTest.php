<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

final class P03NegativeCompositionTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.3/php-tmp/p03-negative-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->root, 0700, true );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'malformed_installed_package_cases' )]
	public function test_malformed_installed_headers_stay_lazy_on_activate_and_fail_closed_on_update_check(
		string $type,
		string $headers,
		string $expected_code
	): void {
		$file   = 'plugin' === $type ? $this->plugin( $headers ) : $this->theme( $headers );
		$result = $this->probe(
			<<<'PHP'
$credentials = 0;
$registrar = require $data['bootstrap'];
$resolver = static function () use (&$credentials): string { ++$credentials; return 'credential'; };
$handle = 'plugin' === $data['type']
	? $registrar->plugin($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver)
	: $registrar->theme($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver);
$registered = $handle->register();
$activation = $GLOBALS['ran_wp_release_updater_v1_broker']->activate(
	array('php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0')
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
		self::assertSame( 'plugin' === $type ? 18 : 17, $result['hooks'] );
		self::assertFalse( $result['answer'] );
		self::assertSame( $expected_code, $result['status']['native']['failure_code'] );
		self::assertSame( 0, $result['credentials'] );
		self::assertSame( 0, $result['http'] );
		self::assertSame( 0, $result['database'] );
	}

	public function test_header_refresh_failure_keeps_broker_active_and_projects_null_installed_version(): void {
		$file   = $this->plugin( "Plugin Name: Broken\nVersion: 1.0.0\n" );
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$handle    = $registrar->plugin( $data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual' );
$handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$broker->activate(
	array(
		'php_version'       => PHP_VERSION,
		'runtime_protocol'  => 15,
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

	#[\PHPUnit\Framework\Attributes\DataProvider( 'unsupported_filesystem_methods' )]
	public function test_every_unsupported_filesystem_method_is_passive_across_native_callbacks( string $method ): void {
		$result = $this->probe(
			<<<'PHP'
$credentials = 0;
$registrar = require $data['bootstrap'];
$handle = $registrar->plugin(
	$data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual',
	static function () use (&$credentials): string { ++$credentials; return 'credential'; }
);
$handle->register();
$GLOBALS['ran_wp_release_updater_v1_broker']->activate(
	array('php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0')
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
				'installed' => $this->plugin( "Plugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n" ),
				'method'    => $method,
			)
		);

		self::assertSame( 18, $result['hooks'], $method );
		self::assertSame( 0, $result['credentials'], $method );
		self::assertSame( 0, $result['http'], $method );
		self::assertSame( 0, $result['database'], $method );
		self::assertSame( 'target_active', $result['status']['code'], $method );
		self::assertSame( false, $result['answers']['update_plugins_github.com'], $method );
		self::assertSame( 'sentinel', $result['answers']['plugins_api'], $method );
		self::assertFalse( $result['answers']['auto_update_plugin'], $method );
		self::assertFalse( $result['answers']['upgrader_pre_install'], $method );
		self::assertSame( 'unzip', $result['answers']['pre_unzip_file'], $method );
		self::assertFalse( $result['answers']['upgrader_source_selection'], $method );
		self::assertFalse( $result['answers']['upgrader_install_package_result'], $method );
	}

	/** @return array<string,array{string}> */
	public static function unsupported_filesystem_methods(): array {
		return array(
			'ftpext'     => array( 'ftpext' ),
			'ftpsockets' => array( 'ftpsockets' ),
			'ssh2'       => array( 'ssh2' ),
		);
	}

	private function plugin( string $headers ): string {
		$directory = $this->root . '/plugin';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $directory, 0700, true );
		$file = $directory . '/main.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, "<?php\n/*\n{$headers}*/\n" );
		return $file;
	}

	private function theme( string $headers ): string {
		$directory = $this->root . '/theme';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $directory, 0700, true );
		$file = $directory . '/style.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, "/*\n{$headers}*/\n" );
		return $file;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		$runtime           = $this->package_copy();
		$probe             = $this->root . '/probe-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$data['bootstrap'] = $runtime . '/bootstrap.php';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = '<?php define("WP_PLUGIN_DIR", ' . var_export( $this->root, true ) . '); '
			. 'function add_filter(string $hook,mixed $callback,int $priority,int $arguments):void{$GLOBALS["p03_hooks"][]=array("hook"=>$hook,"callback"=>$callback);} '
			. 'function add_action(string $hook,mixed $callback,int $priority,int $arguments):void{$GLOBALS["p03_hooks"][]=array("hook"=>$hook,"callback"=>$callback);} '
			. 'function get_filesystem_method():string{return $GLOBALS["p03_method"];} '
			. 'function wp_remote_get():mixed{++$GLOBALS["p03_http_calls"];return false;} '
			. '$GLOBALS["p03_hooks"]=array();$GLOBALS["p03_http_calls"]=0;$GLOBALS["p03_database_calls"]=0;'
			. '$GLOBALS["wpdb"]=new class { public function __call(string $name,array $arguments): mixed { ++$GLOBALS["p03_database_calls"]; return null; } };'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wp_theme_directories"]=array(' . var_export( $this->root, true ) . ');'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$data=' . var_export( $data, true ) . ';$GLOBALS["p03_method"]=$data["method"]??"direct";';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $probe, $prefix . $body );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec(
			escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->root ) . ' ' . escapeshellarg( $probe ),
			$output,
			$status
		);
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function package_copy(): string {
		$source = dirname( __DIR__, 2 );
		$copy   = $this->root . '/runtime-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $copy, 0700, true );
		copy( $source . '/bootstrap.php', $copy . '/bootstrap.php' );
		copy( $source . '/json-manifest.php', $copy . '/json-manifest.php' );
		copy( $source . '/runtime.php', $copy . '/runtime.php' );
		$this->copy_directory( $source . '/src', $copy . '/src' );
		$files    = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $copy . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $copy ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		$payload = '';
		foreach ( $files as $file ) {
			$payload .= $file . "\0" . hash_file( 'sha256', $copy . '/' . $file ) . "\n";
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents(
			$copy . '/runtime-copy.json',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			json_encode(
				array(
					'package_revision' => hash( 'sha256', $payload ),
					'package_version'  => '0.1.0-beta.3',
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 15,
					'wordpress_floor'  => '6.5.0',
				),
				JSON_THROW_ON_ERROR
			)
		);
		return $copy;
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
			is_dir( $from ) ? $this->copy_directory( $from, $destination . '/' . $name ) : copy( $from, $destination . '/' . $name );
		}
	}
}
