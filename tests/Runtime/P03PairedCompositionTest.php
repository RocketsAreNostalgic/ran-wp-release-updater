<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class P03PairedCompositionTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.3/php-tmp/p03-paired-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $this->root, 0700, true );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'target_types' )]
	public function test_concise_github_composition_matches_the_explicit_native_path( string $type ): void {
		$result = $this->probe( $type );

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
		self::assertSame( 'plugin' === $type ? 18 : 17, $result['concise']['hook_count'] );
	}

	#[DataProvider( 'target_types' )]
	public function test_public_handle_clears_an_offered_identity_after_runtime_ownership_is_lost( string $type ): void {
		$result = $this->probe( $type, true );

		self::assertSame( '7', $result['public_status']['native']['offered_release_identity'] );
		self::assertSame( 'protocol_conflict_inactive', $result['invalidated_status']['code'] );
		self::assertNull( $result['invalidated_status']['native']['offered_release_identity'] );
		self::assertNull( $result['invalidated_status']['native']['offered_version'] );
	}

	/** @return array<string,array{string}> */
	public static function target_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'theme'  => array( 'theme' ),
		);
	}

	/** @return array<string,mixed> */
	private function probe( string $type, bool $invalidate = false ): array {
		$runtime   = $this->package_copy();
		$installed = $this->installed( $type );
		$probe     = $this->root . '/probe-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$data      = array(
			'bootstrap'  => $runtime . '/bootstrap.php',
			'installed'  => $installed,
			'type'       => $type,
			'invalidate' => $invalidate,
		);
		$prefix    = <<<'PHP'
<?php
define('WP_PLUGIN_DIR', __ROOT__);
require_once __DATABASE__;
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
$GLOBALS['wp_theme_directories'] = array(__ROOT__);
$data = __DATA__;
PHP;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__ROOT__', var_export( $this->root, true ), $prefix, $count );
		self::assertSame( 2, $count );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__DATABASE__', var_export( dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php', true ), $prefix, $count );
		self::assertSame( 1, $count );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__DATA__', var_export( $data, true ), $prefix, $count );
		self::assertSame( 1, $count );
		$body = <<<'PHP'
$registrar = require $data['bootstrap'];
$resolver = static fn (): string => 'test-only-credential';
$handle = 'plugin' === $data['type']
	? $registrar->plugin($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver)
	: $registrar->theme($data['installed'], 'acme/example', '123456789', 'github', 'stable', 'manual', $resolver);
$handle->register();
$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
$broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0'));
$handoff = (new ReflectionProperty($broker, 'handoff'))->getValue($broker);
$targets = (new ReflectionProperty($handoff, 'targets'))->getValue($handoff);
$conciseHandle = array_values($targets)[0]['handle'];
$concise = (new ReflectionProperty($conciseHandle, 'native'))->getValue($conciseHandle);
$identity = 'plugin' === $data['type'] ? 'plugin/main.php' : 'theme';
$headerFile = 'plugin' === $data['type'] ? 'main.php' : 'style.css';
$headers = array(
	'Author' => '', 'Description' => '', 'Name' => 'Example', 'PluginURI' => '',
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
	'archive_root' => $data['type'], 'configuration_update_uri' => 'https://github.com/acme/example',
	'header_file' => $headerFile, 'installed_package_identity' => $identity, 'maximum_artifact_bytes' => 52428800, 'metadata_name' => 'Example',
	'offer_update_uri' => 'https://github.com/acme/example', 'php_runtime_version' => PHP_VERSION,
	'provider_code' => 'github', 'repository_identity' => '123456789', 'repository_locator' => 'acme/example',
	'staged_package_update_uri' => 'https://github.com/acme/example', 'target_type' => $data['type'], 'theme_template' => '',
	'wordpress_runtime_version' => '6.8.0',
);
$explicitDatabase = clone $GLOBALS['wpdb'];
$explicitSource   = new \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource(
	$binding['canonical_repository_locator'],
	$binding['stable_repository_identity'],
	$binding['canonical_update_uri'],
	$binding['release_channel'],
	$binding['maximum_artifact_bytes'],
	new \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubCredentialResolver($resolver)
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
$zip->addFromString($entry, "/*\n" . ucfirst($data['type']) . " Name: Example\nVersion: 2.0.0\nUpdate URI: https://github.com/acme/example\n*/\n");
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
// Both real GitHub compositions have now been captured; fake only acquisition behaviour below.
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $probe, $prefix . "\n" . $body );
		$temporary = dirname( __DIR__, 2 ) . '/.workspaces/p0.3/php-tmp';
		$command   = 'TMPDIR=' . escapeshellarg( $temporary ) . ' TMP=' . escapeshellarg( $temporary )
			. ' TEMP=' . escapeshellarg( $temporary ) . ' '
			. escapeshellarg( PHP_BINARY ) . ' -d sys_temp_dir=' . escapeshellarg( $temporary ) . ' ' . escapeshellarg( $probe );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function installed( string $type ): string {
		$directory = $this->root . '/' . $type;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
		mkdir( $directory, 0700, true );
		$headers = "{$type} Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n";
		if ( 'plugin' === $type ) {
			$file = $directory . '/main.php';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n*/\n" );
			return $file;
		}
		$file = $directory . '/style.css';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, "/*\nTheme Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n*/\n" );
		return $file;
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
		$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $copy . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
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
					'package_version'  => '0.1.0-beta.3',
					'php_floor'        => '8.2.0',
					'runtime_file'     => 'runtime.php',
					'runtime_protocol' => 16,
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
