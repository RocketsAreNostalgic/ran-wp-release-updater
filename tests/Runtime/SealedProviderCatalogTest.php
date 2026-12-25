<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

final class SealedProviderCatalogTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 )
			. '/.workspaces/p0.2/php-tmp/sealed-catalog-'
			. bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->root, 0700, true );
	}

	public function test_runtime_ships_only_the_private_github_catalog_and_no_catalog_extension_seam(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$runtime = (string) file_get_contents( dirname( __DIR__, 2 ) . '/runtime.php' );

		self::assertStringContainsString( "'github' => \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource::compose_from_declaration", $runtime );
		self::assertStringContainsString( "'github' => new \\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseSource( \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource::from_release_declaration", $runtime );
		self::assertStringNotContainsString( 'private array $provider_catalog', $runtime );
		self::assertStringNotContainsString( "'synthetic'", $runtime );
		$seams = array(
			'registerProvider',
			'register_provider',
			'setProvider',
			'set_provider',
			'providerCatalog=',
			'provider_catalog=',
			'apply_filters',
			'do_action',
			'getenv(',
			'RAN_WP_RELEASE_UPDATER_PROVIDER',
		);
		foreach ( $seams as $seam ) {
			self::assertStringNotContainsString( $seam, $runtime );
		}
		self::assertStringContainsString( 'spl_autoload_register', $runtime );
		self::assertStringContainsString( '$classmap[ $symbol ]', $runtime );
		self::assertStringContainsString( '$norm_runtime_root', $runtime );
	}

	public function test_higher_version_synthetic_catalog_wins_in_either_physical_load_order_and_owns_only_its_resolver(): void {
		$shipped          = $this->package( 'shipped', '0.1.0-beta.98', false );
		$synthetic        = $this->package( 'synthetic', '0.1.0-beta.99', true );
		$github           = $this->plugin( 'github', 'https://github.com/acme/github' );
		$synthetic_plugin = $this->plugin( 'synthetic', 'https://synthetic.invalid/acme/synthetic' );

		foreach ( array( array( $shipped, $synthetic ), array( $synthetic, $shipped ) ) as $copies ) {
			$result = $this->probe(
				$this->synthetic_probe(),
				array(
					'copies'    => $copies,
					'github'    => $github,
					'synthetic' => $synthetic_plugin,
				)
			);

			self::assertSame( 'runtime_active', $result['activation'] );
			self::assertSame( 'target_active', $result['github']['code'] );
			self::assertSame( 'target_declaration_conflict', $result['conflict']['code'] );
			self::assertSame( 'target_active', $result['synthetic']['code'] );
			self::assertSame( 2, $result['candidate_count'] );
			self::assertSame( $synthetic, $result['selected'] );
			self::assertSame( 0, $result['github_calls'] );
			self::assertSame( 1, $result['synthetic_calls'] );
			self::assertContains( 'update_plugins_synthetic.invalid', $result['hooks'] );
			self::assertContains( 'update_plugins_github.com', $result['hooks'] );
			self::assertSame( array(), $result['github_diagnostics']['diagnostics'] );
			self::assertSame( array(), $result['synthetic_diagnostics']['diagnostics'] );
			self::assertIsInt( $result['synthetic']['native']['last_check'] );
			self::assertGreaterThan( 0, $result['synthetic']['native']['last_check'] );
			self::assertNull( $result['synthetic']['native']['candidate_validation_code'] );
		}
	}

	public function test_shipped_catalog_rejects_synthetic_before_and_after_same_type_cutoff_and_in_fresh_process(): void {
		$shipped = $this->package( 'shipped-only', '0.1.0-beta.98', false );
		$plugin  = $this->plugin( 'synthetic', 'https://synthetic.invalid/acme/synthetic' );

		foreach ( array( false, true ) as $cutoff ) {
			$result = $this->probe(
				$this->shipped_probe(),
				array(
					'copy'   => $shipped,
					'plugin' => $plugin,
					'cutoff' => $cutoff,
				)
			);

			self::assertSame( 'unsupported_provider', $result['before']['code'] );
			self::assertSame( 'unsupported_provider', $result['after']['code'] );
			self::assertSame( 0, $result['calls'] );
			self::assertSame( array(), $result['hooks'] );
		}
	}

	public function test_selected_synthetic_catalog_dispatches_an_isolated_release_source_for_opaque_identifiers_in_either_load_order(): void {
		$shipped   = $this->package( 'release-shipped', '0.1.0-beta.98', false );
		$synthetic = $this->package( 'release-synthetic', '0.1.0-beta.99', true );
		foreach ( array( array( $shipped, $synthetic ), array( $synthetic, $shipped ) ) as $copies ) {
			$result = $this->probe(
				<<<'PHP'
$registrars = array(); foreach ($data['copies'] as $copy) $registrars[] = require $copy . '/bootstrap.php';
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16']; $broker->activate(array('php_version'=>PHP_VERSION,'runtime_protocol'=>16,'wordpress_version'=>'6.8.0'));
$source = $registrars[0]->releases('plugin', 'acme/source', 'opaque_repository_id', 'synthetic');
$list = $source->list();
echo json_encode(array('list'=>$list,'synthetic_calls'=>$GLOBALS['p0_2_synthetic_release_calls'] ?? 0,'github_calls'=>$GLOBALS['p0_2_github_release_calls'] ?? 0));
PHP,
				array( 'copies' => $copies )
			);
			self::assertSame( 'releases_listed', $result['list']['code'] );
			self::assertSame( 1, $result['synthetic_calls'] );
			self::assertSame( 0, $result['github_calls'] );
		}
	}

	private function synthetic_probe(): string {
		return <<<'PHP'
$githubCalls = 0;
$syntheticCalls = 0;
$registrars = array();
foreach ( $data['copies'] as $copy ) {
	$registrars[] = require $copy . '/bootstrap.php';
}
$githubResolver = static function () use ( &$githubCalls ): string {
	++$githubCalls;
	return 'github-secret';
};
$syntheticResolver = static function () use ( &$syntheticCalls ): string {
	++$syntheticCalls;
	return 'synthetic-secret';
};
$github = $registrars[0]->plugin(
	$data['github'], 'acme/github', '123456789', 'github',
	'stable', 'manual', $githubResolver
);
$conflict = $registrars[1]->plugin(
	$data['github'], 'acme/synthetic', '987654321', 'synthetic',
	'stable', 'manual', $syntheticResolver
);
$synthetic = $registrars[1]->plugin(
	$data['synthetic'], 'acme/synthetic', '987654321', 'synthetic',
	'stable', 'manual', $syntheticResolver
);
$github->register();
$conflict->register();
$synthetic->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$activation = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$before = $broker->diagnostics();
foreach ( $GLOBALS['p0_2_hooks'] as $hook ) {
	if ( 'update_plugins_synthetic.invalid' === $hook['hook'] ) {
		( $hook['callback'] )(
			false,
			array( 'Version' => '1.0.0', 'UpdateURI' => 'https://synthetic.invalid/acme/synthetic' ),
			'installed-synthetic/plugin.php',
			array()
		);
	}
}
$selected = ( new ReflectionProperty( $broker, 'selected_root' ) )->getValue( $broker );
echo json_encode( array(
	'activation' => $activation['code'],
	'github' => $github->status(),
	'conflict' => $conflict->status(),
	'synthetic' => $synthetic->status(),
	'candidate_count' => $before['candidate_count'],
	'selected' => $selected,
	'hooks' => array_values( array_unique( array_column( $GLOBALS['p0_2_hooks'], 'hook' ) ) ),
	'github_calls' => $githubCalls,
	'synthetic_calls' => $syntheticCalls,
	'github_diagnostics' => $github->diagnostics(),
	'synthetic_diagnostics' => $synthetic->diagnostics(),
) );
PHP;
	}

	private function shipped_probe(): string {
		return <<<'PHP'
$calls = 0;
$registrar = require $data['copy'] . '/bootstrap.php';
$resolver = static function () use ( &$calls ): string {
	++$calls;
	return 'secret';
};
$before = $registrar->plugin(
	$data['plugin'], 'acme/synthetic', '987654321', 'synthetic',
	'stable', 'manual', $resolver
);
$before->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
if ( $data['cutoff'] ) {
	foreach ( $GLOBALS['p0_2_hooks'] as $hook ) {
		if ( 'upgrader_package_options' === $hook['hook'] ) {
				( $hook['callback'] )( array(
					'hook_extra' => array(
						'plugin' => 'installed-synthetic/plugin.php',
						'action' => 'update',
						'type' => 'plugin',
					),
				) );
		}
	}
}
$after = $registrar->plugin(
	$data['plugin'], 'acme/synthetic', '987654321', 'synthetic',
	'stable', 'manual', $resolver
);
$after->register();
echo json_encode( array( 'before' => $before->status(), 'after' => $after->status(), 'calls' => $calls, 'hooks' => $GLOBALS['p0_2_hooks'] ) );
PHP;
	}

	private function plugin( string $name, string $uri ): string {
		$directory = $this->root . '/installed-' . $name;
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			mkdir( $directory, 0700, true );
		}
		$file = $directory . '/plugin.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, "<?php\n/*\nPlugin Name: {$name}\nVersion: 1.0.0\nUpdate URI: {$uri}\n*/\n" );
		return $file;
	}

	private function package( string $name, string $version, bool $synthetic ): string {
		$source = dirname( __DIR__, 2 );
		$root   = $this->root . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $root . '/src', 0700, true );
		copy( $source . '/bootstrap.php', $root . '/bootstrap.php' );
		copy( $source . '/json-manifest.php', $root . '/json-manifest.php' );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			$relative    = substr( $file->getPathname(), strlen( $source . '/src/' ) );
			$destination = $root . '/src/' . $relative;
			if ( ! is_dir( dirname( $destination ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
				mkdir( dirname( $destination ), 0700, true );
			}
			copy( $file->getPathname(), $destination );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$runtime = (string) file_get_contents( $source . '/runtime.php' );
		if ( $synthetic ) {
			$runtime = str_replace(
				"return 'github' === \$provider_code;",
				"return 'github' === \$provider_code || 'synthetic' === \$provider_code;",
				$runtime,
				$supports_count
			);
			self::assertSame( 1, $supports_count, 'The synthetic fixture must extend supports_builtin_provider().' );
			$target_needle = "compose_from_declaration( \$d, \$resolved, \$header_loader, \$identity, network_id: \$network_id, selected_runtime_state: \$selected_runtime_state, preloaded_headers: \$preloaded_headers ),\n\t\t\t\tdefault  => null,";
			$runtime       = str_replace(
				$target_needle,
				"compose_from_declaration( \$d, \$resolved, \$header_loader, \$identity, network_id: \$network_id, selected_runtime_state: \$selected_runtime_state, preloaded_headers: \$preloaded_headers ),\n" . $this->synthetic_target_arm() . "\n\t\t\t\tdefault  => null,",
				$runtime,
				$target_count
			);
			self::assertSame( 1, $target_count, 'The synthetic fixture must extend compose_builtin_target().' );
			$release_needle = "from_release_declaration( \$d, \$state ), \$state ),\n\t\t\t\tdefault  => null,";
			$runtime        = str_replace(
				$release_needle,
				"from_release_declaration( \$d, \$state ), \$state ),\n" . $this->synthetic_release_arm() . "\n\t\t\t\tdefault  => null,",
				$runtime,
				$release_count
			);
			self::assertSame( 1, $release_count, 'The synthetic fixture must extend compose_builtin_release().' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $root . '/runtime.php', $runtime );
		$manifest = array(
			'package_version'  => $version,
			'php_floor'        => '8.2.0',
			'runtime_file'     => 'runtime.php',
			'runtime_protocol' => 16,
			'wordpress_floor'  => '6.5.0',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		file_put_contents( $root . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		return $root;
	}

	private function synthetic_target_arm(): string {
		return <<<'PHP'
				'synthetic' => ( static function( array $d, array $resolved, \Closure $header_loader, string $identity, int $networkId, mixed $selectedRuntimeState ): array {
		$loaded = $header_loader();
		if ( 'installed_header_verified' !== ( $loaded['code'] ?? null ) || ! is_array( $loaded['headers'] ?? null ) ) {
			return array( 'native' => null, 'code' => is_string( $loaded['code'] ?? null ) ? $loaded['code'] : 'installed_header_invalid' );
		}
		$headers = $loaded['headers'];
		$uri = \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( 'https://synthetic.invalid/' . $d['repository_locator'] );
		if ( $uri !== \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( $headers['UpdateURI'] ) ) {
			return array( 'native' => null, 'code' => 'installed_update_uri_mismatch' );
		}
		$binding = array(
			'canonical_repository_locator' => $d['repository_locator'],
			'canonical_update_uri' => $uri,
			'installed_package_identity' => $identity,
			'maximum_artifact_bytes' => $d['maximum_artifact_bytes'],
			'network_id' => $networkId,
			'php_runtime_version' => PHP_VERSION,
			'provider_code' => 'synthetic',
			'release_channel' => $d['channel'],
			'stable_repository_identity' => $d['repository_identity'],
			'target_type' => $d['target_type'],
			'theme_template' => '',
			'update_policy' => $d['update_policy'],
			'wordpress_runtime_version' => $GLOBALS['wp_version'],
		);
		$config = array(
			'installed_directory' => dirname( $d['installed_file'] ),
			'headers' => array(
				'Author' => '',
				'Description' => '',
				'Name' => $headers['Name'],
				'PluginURI' => '',
				'RequiresPHP' => '',
				'RequiresWP' => '',
				'UpdateURI' => $uri,
				'Version' => $headers['Version'],
			),
			'installed_package_identity' => $identity,
			'policy' => $d['update_policy'],
			'target_type' => 'plugin',
			'update_uri' => $uri,
		);
		$policy = array(
			'archive_root' => $resolved['archive_root'],
			'configuration_update_uri' => $uri,
			'header_file' => $resolved['header_file'],
			'installed_package_identity' => $identity,
			'metadata_name' => $headers['Name'],
			'offer_update_uri' => $uri,
			'php_runtime_version' => PHP_VERSION,
			'provider_code' => 'synthetic',
			'repository_identity' => $d['repository_identity'],
			'repository_locator' => $d['repository_locator'],
			'staged_package_update_uri' => $uri,
			'target_type' => 'plugin',
			'theme_template' => '',
			'wordpress_runtime_version' => $GLOBALS['wp_version'],
		);
		$adapter = new class( $d['credential_resolver'] ) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
			public function __construct( private mixed $resolver ) {}
			public function list_releases( array $conditional = array() ): array {
				unset( $conditional );
				if ( is_callable( $this->resolver ) ) {
					( $this->resolver )();
				}
				return array( 'candidates' => array() );
			}
			public function inspect( string $release_identity, ?string $expected_tag = null ): \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor {
				throw new \RuntimeException( 'Synthetic inspection must not run.' );
			}
			public function acquire( \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor ): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact {
				throw new \RuntimeException( 'Synthetic acquisition must not run.' );
			}
		};
		$native = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
			$config,
			$binding,
			$adapter,
			$GLOBALS['wpdb'],
			$policy,
			null,
			$selectedRuntimeState
		);
		if ( $native instanceof \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater ) {
			$native->register();
		}
		return array( 'native' => $native, 'code' => 'target_composition_failed' );
	} )( $d, $resolved, $header_loader, $identity, $network_id, $selected_runtime_state ),
PHP;
	}

	private function synthetic_release_arm(): string {
		return <<<'PHP'
				'synthetic' => ( static function( array $declaration, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState $state ): object {
			if ('synthetic' !== ($declaration['provider_code'] ?? null) || 'opaque_repository_id' !== ($declaration['repository_identity'] ?? null)) throw new \InvalidArgumentException('Synthetic declaration mismatch.');
			$service = new class {
				public function list(array $conditional=array()): array { unset($conditional); ++$GLOBALS['p0_2_synthetic_release_calls']; return array('candidates'=>array(),'conditional'=>array('etag'=>null,'last_modified'=>null),'diagnostics'=>null,'not_modified'=>false,'rate_limit'=>array('limited'=>false,'remaining'=>null,'reset_at'=>null,'retry_after'=>0),'search_exhausted'=>false); }
				public function inspect(string $releaseId,string $tag): array { ++$GLOBALS['p0_2_synthetic_release_calls']; return array('release'=>$releaseId,'tag'=>$tag); }
				public function acquire(string $releaseId,string $tag,string $fingerprint): array { unset($releaseId,$tag,$fingerprint); throw new \RuntimeException('Synthetic acquisition must not run.'); }
			};
			return new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource($service, $state);
		} )( $d, $state ),
PHP;
	}


	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		$file   = $this->root . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$prefix = <<<'PHP'
<?php
define( 'WP_PLUGIN_DIR', __ROOT__ );
require_once __FAKE_DATABASE__;
function add_filter( string $hook, mixed $callback, int $priority, int $arguments ): void {
	$GLOBALS['p0_2_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
}
function add_action( string $hook, mixed $callback, int $priority, int $arguments ): void {
	$GLOBALS['p0_2_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
}
$GLOBALS['p0_2_hooks'] = array();
$GLOBALS['p0_2_synthetic_release_calls'] = 0;
$GLOBALS['p0_2_github_release_calls'] = 0;
$GLOBALS['wpdb'] = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 );
$GLOBALS['wp_version'] = '6.8.0';
define( 'FS_METHOD', 'direct' );
function get_filesystem_method(): string { return 'direct'; }
$data = __DATA__;
PHP;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__ROOT__', var_export( $this->root, true ), $prefix, $count );
		self::assertSame( 1, $count );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__FAKE_DATABASE__', var_export( dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php', true ), $prefix, $count );
		self::assertSame( 1, $count );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__DATA__', var_export( $data, true ), $prefix, $count );
		self::assertSame( 1, $count );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $prefix . "\n" . $body );

		$temporary = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp';
		$command   = 'TMPDIR=' . escapeshellarg( $temporary )
			. ' TMP=' . escapeshellarg( $temporary )
			. ' TEMP=' . escapeshellarg( $temporary )
			. ' PHPRC=/dev/null PHP_INI_SCAN_DIR= '
			. escapeshellarg( PHP_BINARY )
			. ' -n -d sys_temp_dir=' . escapeshellarg( $temporary )
			. ' ' . escapeshellarg( $file );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}
}
