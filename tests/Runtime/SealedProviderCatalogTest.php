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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for isolated runtime and installed-package fixtures without requiring WordPress filesystem initialization.
		$kernel = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Runtime/SelectedRuntimeKernel.php' );

		self::assertStringContainsString( "'github' => \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource::provider_spec()", $runtime );
		$seams = array(
			'private array $provider_catalog',
			"'synthetic'",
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
			self::assertStringNotContainsString( $seam, $runtime, 'runtime.php: ' . $seam );
			self::assertStringNotContainsString( $seam, $kernel, 'SelectedRuntimeKernel.php: ' . $seam );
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
			$needle  = "'github' => \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource::provider_spec(),\n\t\t\t\tdefault  => null,";
			$runtime = str_replace(
				$needle,
				"'github' => \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource::provider_spec(),\n" . $this->synthetic_provider_arm() . "\n\t\t\t\tdefault  => null,",
				$runtime,
				$count
			);
			self::assertSame( 1, $count, 'The synthetic fixture must extend builtin_provider().' );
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

	private function synthetic_provider_arm(): string {
		return <<<'PHP'
				'synthetic' => array(
					'web_origin'               => 'https://synthetic.invalid',
					'case_insensitive_locator' => false,
					'effective_uri'            => static fn ( array $d ): ?string => is_string( $d['repository_locator'] ?? null ) ? \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( 'https://synthetic.invalid/' . $d['repository_locator'] ) : null,
					'invalid_field'            => static fn (): ?string => null,
					'valid_locator'            => static fn ( mixed $v ): bool => is_string( $v ) && '' !== $v,
					'describe_source'          => static function ( array $d, ?\Closure $liveness, bool $for_target ): array {
						unset( $liveness );
						$uri = is_string( $d['repository_locator'] ?? null ) ? \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( 'https://synthetic.invalid/' . $d['repository_locator'] ) : null;
						if ( null === $uri || ( ! $for_target && 'opaque_repository_id' !== ( $d['repository_identity'] ?? null ) ) ) {
							return array( 'error' => 'declaration_invalid' );
						}
						$resolver = $d['credential_resolver'] ?? null;
						return array(
							'uri'                    => $uri,
							'web_origin'             => 'https://synthetic.invalid',
							'provider_code'          => 'synthetic',
							'source_identity'        => 'builtin:synthetic',
							'list_releases'          => static function () use ( $resolver, $for_target ): array {
								if ( $for_target && is_callable( $resolver ) ) {
									$resolver();
								} else {
									++$GLOBALS['p0_2_synthetic_release_calls'];
								}
								return array(
									'ok'         => true,
									'candidates' => array(),
								);
							},
							'resolve_release'        => static function (): array {
								throw new \RuntimeException( 'Synthetic resolution must not run.' );
							},
							'native_discovery_reuse' => false,
						);
					},
				),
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
