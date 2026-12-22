<?php

declare(strict_types=1);

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Keep global WordPress stubs and namespaced test code in the same isolated fixture. WordPress stubs must be declared in the global namespace used by production calls.
namespace {
	if ( ! class_exists( 'WP_Error' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found -- This stub must occupy the WordPress global class identity used by production calls. The same foreign stub name is reused behind conditional or isolated-process load boundaries.
		final class WP_Error {

			public function __construct( public string $code, public string $message, public mixed $data = '' ) {
			}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_message(): string {
				return $this->message;
			}
			public function get_error_data(): mixed {
				return $this->data;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The self-contained fixture combines foreign functions/classes with the test harness that exercises them. WordPress calls this global stub by its exact foreign function name.
		function is_wp_error( mixed $value ): bool {
			return $value instanceof WP_Error;
		}
	}

	if ( ! function_exists( 'wp_safe_remote_get' ) ) {
		/**
		 * @param array<string,mixed> $args
		 * @return array<string,mixed>|WP_Error
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_safe_remote_get( string $url, array $args ): array|WP_Error {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'][] = array( $url, $args );
			$callback                         = $GLOBALS['ran_github_request_callback'] ?? null;
			if ( is_callable( $callback ) ) {
				$callback( $url, $args );
			}
			$response = array_shift( $GLOBALS['ran_github_responses'] );
			if ( $response instanceof WP_Error ) {
				return $response;
			}
			if ( ! is_array( $response ) ) {
				throw new RuntimeException( 'Unexpected GitHub test request.' );
			}
			if ( isset( $args['filename'], $response['file'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for provider response and archive fixtures; WordPress helpers would alter the boundary under test.
				file_put_contents( $args['filename'], $response['file'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
				chmod( $args['filename'], 0600 );
			}
			if ( isset( $args['filename'], $response['file_size'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The fixture needs the native stream mode and handle, including exclusive creation or archive truncation semantics.
				$handle = fopen( $args['filename'], 'c+b' );
				if ( false === $handle || ! ftruncate( $handle, $response['file_size'] ) ) {
					throw new RuntimeException( 'Could not create the sparse GitHub test response.' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native stream owned by this fixture; WordPress filesystem abstractions do not own process or file handles.
				fclose( $handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
				chmod( $args['filename'], 0600 );
			}
			return $response;
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		/**
		 * @param array<string,mixed> $response
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_remote_retrieve_response_code( array $response ): int|string {
			return $response['response']['code'];
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
		/**
		 * @param array<string,mixed> $response
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_remote_retrieve_header( array $response, string $name ): mixed {
			return $response['headers'][ strtolower( $name ) ] ?? null;
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		/**
		 * @param array<string,mixed> $response
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_remote_retrieve_body( array $response ): string {
			return $response['body'] ?? '';
		}
	}

	if ( ! function_exists( 'wp_http_validate_url' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_http_validate_url( string $url ): string|false {
			return false === ( $GLOBALS['ran_github_validate_urls'] ?? true ) ? false : $url;
		}
	}

	if ( ! function_exists( 'wp_tempnam' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function wp_tempnam( string $filename ): string|false {
			unset( $filename );
			$path = tempnam( $GLOBALS['ran_github_temp_directory'] ?? sys_get_temp_dir(), 'ran-github-test-' );
			if ( is_string( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
				chmod( $path, 0600 );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
				$GLOBALS['ran_github_temp_paths'][] = $path;
				$created                            = $GLOBALS['ran_github_tempnam_callback'] ?? null;
				if ( is_callable( $created ) ) {
					$created( $path );
				}
			}
			return $path;
		}
	}

	if ( ! defined( 'FS_METHOD' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The fixture supplies the WordPress FS_METHOD constant consumed by the filesystem gate.
		define( 'FS_METHOD', 'direct' ); }

	if ( ! function_exists( 'add_filter' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function add_filter( string $hook, mixed $callback, int $priority, int $arguments ): void {
			$GLOBALS['ran_wp_release_updater_test_hooks'][] = array( 'filter', $hook, $callback, $priority, $arguments );
		}
	}

	if ( ! function_exists( 'add_action' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress calls this global stub by its exact foreign function name.
		function add_action( string $hook, mixed $callback, int $priority, int $arguments ): void {
			$GLOBALS['ran_wp_release_updater_test_hooks'][] = array( 'action', $hook, $callback, $priority, $arguments );
		}
	}

	if ( ! function_exists( 'get_current_blog_id' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Exercise the native WordPress site identity seam.
		function get_current_blog_id(): int {
			return is_int( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_blog_id'] : 1;
		}
	}

	if ( ! function_exists( 'do_action' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Exercise the native WordPress observation seam.
		function do_action( string $hook, mixed ...$arguments ): void {
			if ( 'ran_wp_release_updater_operation_failed_v1' === $hook ) {
				$GLOBALS['ran_wp_release_updater_test_operation_failures'][] = array( $hook, ...$arguments );
				if ( true === ( $GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] ?? false ) ) {
					throw new \RuntimeException( 'Operation failure observer failed.' );
				}
				return;
			}
			$GLOBALS['ran_wp_release_updater_test_observations'][] = array( $hook, ...$arguments );
			if ( true === ( $GLOBALS['ran_wp_release_updater_test_observer_throws'] ?? false ) ) {
				throw new \RuntimeException( 'Observer failed.' );
			}
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- This fixture colocates foreign global stubs and namespaced test or injected provider seams. Keep global WordPress stubs and namespaced test code in the same isolated fixture.
namespace RAN\WPReleaseUpdater\V1\Provider {
	function chmod( string $path, int $permissions ): bool {
		if ( ( $GLOBALS['ran_github_chmod_failures'] ?? 0 ) > 0 ) {
			--$GLOBALS['ran_github_chmod_failures'];
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The namespaced test seam delegates to native chmod after the injected permission-failure case.
		return \chmod( $path, $permissions );
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- This fixture colocates foreign global stubs and namespaced test or injected provider seams. Keep global WordPress stubs and namespaced test code in the same isolated fixture.
namespace RAN\WPReleaseUpdater\V1\Archive {
	/** Scoped test seam for the service's synchronous two-attempt cleanup through the shared file custody. */
	function unlink( string $path ): bool {
		if ( ( $GLOBALS['ran_github_unlink_warnings'] ?? 0 ) > 0 ) {
			--$GLOBALS['ran_github_unlink_warnings'];
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Raise the warning a failed native deletion emits so a host error handler can observe it.
			trigger_error( 'unlink(): Operation not permitted', E_USER_WARNING );
			return false;
		}
		if ( ( $GLOBALS['ran_github_unlink_failures'] ?? 0 ) > 0 ) {
			--$GLOBALS['ran_github_unlink_failures'];
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The namespaced test seam delegates to native unlink after the injected deletion-failure case.
		return \unlink( $path );
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- This fixture colocates foreign global stubs and namespaced test or injected provider seams. Keep global WordPress stubs and namespaced test code in the same isolated fixture.
namespace RAN\WPReleaseUpdater\V1\Dependency {
	/**
	 * @return array<int|string,int>|false
	 */
	function lstat( string $path ): array|false {
		if ( ( $GLOBALS['ran_github_lstat_failure_at'] ?? 0 ) > 0 ) {
			--$GLOBALS['ran_github_lstat_failure_at'];
			if ( 0 === $GLOBALS['ran_github_lstat_failure_at'] ) {
				return false;
			}
		}
		return \lstat( $path );
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- This fixture colocates foreign global stubs and namespaced test or injected provider seams. Keep global WordPress stubs and namespaced test code in the same isolated fixture.
namespace RAN\WPReleaseUpdater\V1\Tests\Provider {

	use PHPUnit\Framework\TestCase;
	use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
	use RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock;
	use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
	use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
	use RAN\WPReleaseUpdater\V1\Archive\FileCustody;
	use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubCredentialResolver;
	use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseReadUnavailable;
	use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
	use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
	use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
	use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
	use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;
	use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
	use RuntimeException;

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep the conditional WordPress stub and its test class in the same self-contained fixture.
	final class GitHubReleaseAdapterTest extends TestCase {

		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function setUp(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_temp_paths'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_validate_urls'] = true;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_request_callback'] = null;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_chmod_failures'] = 0;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_lstat_failure_at'] = 0;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_unlink_failures'] = 0;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_unlink_warnings'] = 0;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_temp_directory'] = null;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_tempnam_callback'] = null;
		}

		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function tearDown(): void {
			foreach ( $GLOBALS['ran_github_temp_paths'] as $path ) {
				if ( is_string( $path ) && ( is_file( $path ) || is_link( $path ) ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
					@unlink( $path );
				}
			}
			parent::tearDown();
		}

		public function test_dormant_load_and_construction_perform_no_work(): void {
			$calls    = 0;
			$resolver = new GitHubCredentialResolver(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);

			$adapter = GitHubReleaseSource::create_adapter( target_binding: $this->binding(), credentials: $resolver );

			self::assertInstanceOf( ReleaseCustodyAdapter::class, $adapter );
			self::assertInstanceOf( ReleaseAdapter::class, $adapter );
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		public function test_production_composition_activates_selected_root_and_remains_dormant_until_offer(): void {
			$root = dirname( __DIR__, 2 );
			$GLOBALS['ran_wp_release_updater_test_hooks'] = array();
			require $root . '/bootstrap.php';
			$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
			self::assertSame(
				array(
					'loaded'      => true,
					'state'       => 'active',
					'code'        => 'runtime_active',
					'diagnostics' => array(),
				),
				$broker->activate(
					array(
						'php_version'       => '8.2.0',
						'runtime_protocol'  => 16,
						'wordpress_version' => '6.8.0',
					)
				)
			);

			$calls         = 0;
			$binding       = $this->binding();
			$configuration = array(
				'installed_directory'        => dirname( __DIR__, 2 ) . '/.workspaces/absent-target',
				'headers'                    => array(
					'Author'      => 'Test',
					'Description' => 'Test',
					'Name'        => 'Repository',
					'PluginURI'   => 'https://github.com/owner/repository',
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.8',
					'UpdateURI'   => 'https://github.com/owner/repository',
					'Version'     => '1.0.0',
				),
				'installed_package_identity' => 'repository/repository.php',
				'policy'                     => 'automatic',
				'target_type'                => 'plugin',
				'update_uri'                 => 'https://github.com/owner/repository',
			);
			$updater       = GitHubReleaseSource::register_from_configuration(
				$configuration,
				$binding,
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token'; }
				),
				new class() {},
				archive_policy: array(
					'archive_root'   => 'repository',
					'theme_template' => '',
				),
				selected_runtime_state: null,
				native_discovery_reuse: false
			);

			self::assertNotNull( $updater );
			foreach ( array( WordPressUpdaterLock::class, GitHubCredentialResolver::class, GitHubReleaseSource::class, ReleaseCustodyAdapter::class, '\\RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater' ) as $class ) {
				$class_file = ( new \ReflectionClass( $class ) )->getFileName();
				self::assertIsString( $class_file );
				self::assertSame( $root, dirname( $class_file, str_contains( $class, 'Provider\\GitHub' ) ? 4 : 3 ), $class );
			}
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertCount( 18, $GLOBALS['ran_wp_release_updater_test_hooks'] );
			$updater->register();
			self::assertCount( 18, $GLOBALS['ran_wp_release_updater_test_hooks'] );

			$invalid           = $configuration;
			$invalid['policy'] = 'unsupported';
			self::assertNull( GitHubReleaseSource::register_from_configuration( $invalid, $binding, null, new class() {}, array() ) );
			$facts                  = $binding;
			$facts['provider_code'] = 'gitlab';
			self::assertNull( GitHubReleaseSource::register_from_configuration( $configuration, $facts, null, new class() {}, array() ) );
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertCount( 18, $GLOBALS['ran_wp_release_updater_test_hooks'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_release_source_lists_empty_and_maps_credential_failure_without_http(): void {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress global state observed by this fixture and its native callbacks.
			$GLOBALS['wp_version'] = '6.8.0';
			$registrar             = require dirname( __DIR__, 2 ) . '/bootstrap.php';
			$broker                = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
			self::assertIsObject( $broker );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, $broker );
			self::assertSame(
				'runtime_active',
				$broker->activate(
					array(
						'php_version'       => PHP_VERSION,
						'runtime_protocol'  => 16,
						'wordpress_version' => '6.8.0',
					)
				)['code']
			);
			$source              = $registrar->releases( 'plugin', 'owner/repository', '99', 'github' );
			$invalid_conditional = $source->list( array( 'etag' => 'invalid' ) );
			self::assertSame( 'invalid_configuration', $invalid_conditional['code'] );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			$result                          = $source->list();
			self::assertSame(
				array(
					'ok'             => true,
					'code'           => 'releases_listed',
					'value'          => $result['value'],
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => null,
				),
				$result
			);
			self::assertSame( array(), $result['value']['candidates'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 304, null, array( 'etag' => '"same"' ) ) );
			$not_modified                    = $source->list( array( 'etag' => '"old"' ) );
			self::assertSame( 'releases_not_modified', $not_modified['code'] );
			self::assertTrue( $not_modified['value']['not_modified'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 429, null, array( 'retry-after' => '12' ) ) );
			$limited                         = $source->list();
			self::assertSame(
				array(
					'ok'             => false,
					'code'           => 'rate_limited',
					'value'          => null,
					'retry_after'    => 12,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => array(
						'reason'             => 'rate_limited',
						'detail'             => null,
						'http_status'        => 429,
						'retry_after'        => 12,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => false,
					),
				),
				$limited
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: api.github.com' ) );
			$dns_failure                     = $source->list();
			self::assertSame( 'operation_failed', $dns_failure['code'] );
			self::assertSame( 'dns_failed', $dns_failure['fault']['reason'] ?? null );
			self::assertNull( $dns_failure['fault']['detail'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 403, null, array( 'retry-after' => '8' ) ) );
			self::assertSame( 8, $source->list()['retry_after'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 404, null ) );
			self::assertSame( 'repository_access_unavailable', $source->list()['code'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 404, null ),
			);
			self::assertSame( 'release_unavailable', $source->inspect( '7', 'v1.2.3' )['code'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->response( 404, null ),
			);
			self::assertSame( 'release_unavailable', $source->inspect( '7', 'v1.2.3' )['code'] );
			$calls   = 0;
			$private = $registrar->releases(
				'plugin',
				'owner/repository',
				'99',
				'github',
				'stable',
				static function () use ( &$calls ): string {
					++$calls;
					throw new RuntimeException( 'resolver' );
				}
			);
			self::assertSame( 'invalid_release', $private->inspect( "bad\nrelease", 'v1.2.3' )['code'] );
			self::assertSame( 'invalid_release', $private->acquire( '7', 'v1.2.3', 'v1:' . str_repeat( '0', 64 ) )['code'] );
			self::assertSame( 0, $calls );
			$failure = $private->list();
			self::assertSame( 'credential_unavailable', $failure['code'] );
			self::assertSame( 1, $calls );
			self::assertCount( 11, $GLOBALS['ran_github_requests'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_release_source_maps_asset_and_prospective_archive_failures(): void {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress global state observed by this fixture and its native callbacks.
			$GLOBALS['wp_version'] = '6.8.0';
			$registrar             = require dirname( __DIR__, 2 ) . '/bootstrap.php';
			$broker                = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
			self::assertIsObject( $broker );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, $broker );
			self::assertSame(
				'runtime_active',
				$broker->activate(
					array(
						'php_version'       => PHP_VERSION,
						'runtime_protocol'  => 16,
						'wordpress_version' => '6.8.0',
					)
				)['code']
			);
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$archive = $this->prospective_archive( $header );
			$source  = $registrar->releases( 'plugin', 'owner/repository', '99', 'github' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $source->inspect( '7', 'v1.2.3' );
			self::assertSame( 'release_inspected', $inspection['code'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 404, null ),
			);
			self::assertSame( 'release_unavailable', $source->acquire( '7', 'v1.2.3', $inspection['value']['fingerprint'] )['code'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $source->inspect( '7', 'v1.2.3' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$changed                         = $source->acquire( '7', 'v1.2.3', 'v2:' . str_repeat( '0', 64 ) );
			self::assertSame( 'release_changed', $changed['code'] );
			self::assertSame( 'complete', $changed['cleanup_status'] );
			self::assert_all_temporary_paths_absent();
			$theme                          = $registrar->releases( 'theme', 'owner/repository', '99', 'github' );
			$invalid                        = 'not-a-zip';
			$release                        = $this->release( 7, 'v1.2.3' );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $invalid );
			$release['assets'][0]['size']   = strlen( $invalid );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 200, null, array(), $invalid ),
			);
			$broken                          = $theme->inspect( '7', 'v1.2.3' );
			self::assertSame( 'package_incompatible', $broken['code'] );
			self::assertSame( 'complete', $broken['cleanup_status'] );
			self::assert_all_temporary_paths_absent();
		}

		public function test_public_service_keeps_repository_and_exact_release_failures_distinct(): void {
			$service = $this->public_service();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 404, null ) );
			try {
				$service->inspect( '7', 'v1.2.3' );
				self::fail( 'The repository access failure must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'repository_access_unavailable', $failure->release_code );
				self::assertSame( 'not_applicable', $failure->cleanup_status );
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 404, null ),
			);
			try {
				$service->inspect( '7', 'v1.2.3' );
				self::fail( 'The exact release failure must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'release_unavailable', $failure->release_code );
				self::assertSame( 'not_applicable', $failure->cleanup_status );
			}
		}

		public function test_public_service_rejects_malformed_conditional_before_http(): void {
			try {
				$this->public_service()->list( array( 'etag' => 'invalid' ) );
				self::fail( 'Malformed conditional state must fail before provider work.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'invalid_configuration', $failure->release_code );
			}
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		}

		public function test_public_service_cleans_rate_limited_and_invalid_stream_failures(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$service = $this->public_service();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $service->inspect( '7', 'v1.2.3' );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 429, null, array( 'retry-after' => '30' ) ),
			);
			try {
				$service->acquire( '7', 'v1.2.3', $inspection['fingerprint'] );
				self::fail( 'A streamed rate limit must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'rate_limited', $failure->release_code );
				self::assertSame( 30, $failure->retry_after );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			$this->assert_all_temporary_paths_absent();

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 200, null, array(), 'invalid bytes' ),
			);
			try {
				$service->acquire( '7', 'v1.2.3', $inspection['fingerprint'] );
				self::fail( 'Invalid streamed bytes must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			$this->assert_all_temporary_paths_absent();
		}

		public function test_operation_guard_refuses_anonymous_and_credentialed_access_before_io(): void {
			foreach ( array(
				static fn () => false,
				static fn () => 1,
				static function (): bool {
									throw new \RuntimeException( 'Unavailable.' ); },
			) as $guard ) {
				$calls   = 0;
				$service = GitHubReleaseSource::create_service(
					$this->service_configuration( $this->binding() ),
					new GitHubCredentialResolver(
						static function () use ( &$calls ): string {
							++$calls;
							return 'fixture-token';
						}
					),
					operation_guard: $guard
				);
				try {
					$service->list();
					self::fail( 'Guard must refuse.' );
				} catch ( ReleaseFailure $failure ) {
					self::assertSame( 'runtime_unavailable', $failure->release_code );
				}
				self::assertSame( 0, $calls );
			}
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		}

		public function test_operation_guard_refuses_anonymous_response_after_http_callback(): void {
			$available = true;
			$service   = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				operation_guard: static function () use ( &$available ): bool {
					return $available;
				}
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Existing isolated transport fixture uses this exact request callback identity.
			$GLOBALS['ran_github_request_callback'] = static function () use ( &$available ): void {
				$available = false;
			};
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Existing isolated transport fixture uses this exact response queue identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			try {
				$service->list();
				self::fail( 'Changed guard must refuse.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		}

		public function test_native_adapter_guard_stops_next_provider_http_step(): void {
			$available = true;
			$adapter   = GitHubReleaseSource::create_adapter(
				$this->binding(),
				null,
				static function () use ( &$available ): bool {
					return $available;
				}
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The existing HTTP fixture reads this exact shared response queue.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			$adapter->list_releases();
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
			self::assertStringContainsString( '/releases', $GLOBALS['ran_github_requests'][0][0] );
			$available = false;
			try {
				$adapter->inspect( '7', 'v1.2.3' );
				self::fail( 'Revocation must prevent inspection HTTP.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );

			$available = true;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- The existing HTTP fixture reads this exact shared response queue.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3', false, true );
			$descriptor                      = $adapter->inspect( '7', 'v1.2.3' );
			$count                           = count( $GLOBALS['ran_github_requests'] );
			self::assertSame( 4, $count );
			self::assertStringContainsString( '/commits/', $GLOBALS['ran_github_requests'][3][0] );
			$available = false;
			try {
				$adapter->acquire( $descriptor );
				self::fail( 'Revocation must prevent acquisition HTTP.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertCount( $count, $GLOBALS['ran_github_requests'] );
		}

		public function test_public_service_stops_after_liveness_changes_during_credential_resolution(): void {
			$calls   = 0;
			$service = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				new GitHubCredentialResolver(
					static function (): string {
						return 'private-token'; }
				),
				static function () use ( &$calls ): ?string {
					return ++$calls >= 3 ? 'runtime_unavailable' : null; }
			);
			try {
				$service->list();
				self::fail( 'A revoked runtime must stop before HTTP.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		}

		public function test_origin_guard_refuses_context_change_during_credential_resolution_before_transport(): void {
			$origin  = 17;
			$current = $origin;
			$calls   = 0;
			$service = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				new GitHubCredentialResolver(
					static function () use ( &$current, &$calls ): string {
						++$calls;
						$current = 23;
						return 'fixture-token';
					}
				),
				operation_guard: static function () use ( $origin, &$current ): bool {
					return $origin === $current;
				}
			);
			try {
				$service->list();
				self::fail( 'Changed origin must refuse before transport.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertSame( 1, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		}

		public function test_public_service_stops_after_liveness_changes_during_http_callback(): void {
			$revoked = false;
			$service = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				null,
				static function () use ( &$revoked ): ?string {
					/** @var bool $revoked Mutated by the HTTP callback after this closure is created. */
					return $revoked ? 'runtime_unavailable' : null; }
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_request_callback'] = static function () use ( &$revoked ): void {
				$revoked = true;
			};
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			try {
				$service->list();
				self::fail( 'A revoked runtime must stop after the current HTTP return.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		}

		public function test_native_adapter_stops_after_runtime_revocation_even_when_host_guard_allows(): void {
			$revoked = false;
			$service = GitHubReleaseSource::create_adapter(
				$this->binding(),
				null,
				static fn(): bool => true,
				static function () use ( &$revoked ): ?string {
					/** @var bool $revoked Mutated by the HTTP callback after this closure is created. */
					return $revoked ? 'runtime_unavailable' : null; }
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_request_callback'] = static function () use ( &$revoked ): void {
				$revoked = true;
			};
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			try {
				$service->list_releases();
				self::fail( 'A revoked runtime must stop after the current HTTP return.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
			}
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		}

		public function test_public_service_retries_cleanup_once_and_reports_both_outcomes(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$service = $this->public_service();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $service->inspect( '7', 'v1.2.3' );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_unlink_failures'] = 1;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->invalid_stream_responses();
			try {
				$service->acquire( '7', 'v1.2.3', $inspection['fingerprint'] );
				self::fail( 'Invalid bytes must fail after cleanup retry.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			self::assertSame( 0, $GLOBALS['ran_github_unlink_failures'] );
			$this->assert_all_temporary_paths_absent();

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_unlink_failures'] = 2;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->invalid_stream_responses();
			try {
				$service->acquire( '7', 'v1.2.3', $inspection['fingerprint'] );
				self::fail( 'Invalid bytes must expose an unreleased owned file.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code );
				self::assertSame( 'failed', $failure->cleanup_status );
			}
			self::assertSame( 0, $GLOBALS['ran_github_unlink_failures'] );
			self::assertFileExists( $GLOBALS['ran_github_temp_paths'][ count( $GLOBALS['ran_github_temp_paths'] ) - 1 ] );
		}

		public function test_public_service_reports_temporary_allocation_cleanup_for_inspect_and_acquire(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );

			$service = $this->public_service();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_unlink_failures'] = 0;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $service->inspect( '7', 'v1.2.3' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_lstat_failure_at'] = 2;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			try {
				$service->acquire( '7', 'v1.2.3', $inspection['fingerprint'] );
				self::fail( 'An identity allocation failure must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			$this->assert_all_temporary_paths_absent();

			$service = $this->public_service();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_lstat_failure_at'] = 1;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			try {
				$service->inspect( '7', 'v1.2.3' );
				self::fail( 'An unproven temporary file must be structured.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code );
				self::assertSame( 'failed', $failure->cleanup_status );
			}
			self::assertFileExists( $GLOBALS['ran_github_temp_paths'][ count( $GLOBALS['ran_github_temp_paths'] ) - 1 ] );
		}

		public function test_public_services_resolve_independent_credentials_per_operation(): void {
			$first_calls  = 0;
			$second_calls = 0;
			$first        = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				new GitHubCredentialResolver(
					static function () use ( &$first_calls ): string {
						++$first_calls;
						return 'first-token'; }
				),
				static fn (): ?string => null
			);
			$second       = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				new GitHubCredentialResolver(
					static function () use ( &$second_calls ): string {
						++$second_calls;
						return 'second-token'; }
				),
				static fn (): ?string => null
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ), $this->response( 200, array() ) );
			$first->list();
			$second->list();
			self::assertSame( 1, $first_calls );
			self::assertSame( 1, $second_calls );
			self::assertSame( 'Bearer first-token', $GLOBALS['ran_github_requests'][0][1]['headers']['Authorization'] );
			self::assertSame( 'Bearer second-token', $GLOBALS['ran_github_requests'][1][1]['headers']['Authorization'] );
		}

		public function test_public_service_maps_runtime_loss_during_package_inspection(): void {
			$checks  = 0;
			$service = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				null,
				static function () use ( &$checks ): ?string {
					return ++$checks >= 13 ? 'runtime_unavailable' : null; }
			);
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			try {
				$service->inspect( '7', 'v1.2.3' );
				self::fail( 'Runtime loss after package inspection must suppress the inspection.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			$this->assert_all_temporary_paths_absent();
		}

		public function test_credentials_resolve_once_per_top_level_chain_and_fail_before_http(): void {
			$calls    = 0;
			$resolver = new GitHubCredentialResolver(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);
			$adapter  = GitHubReleaseSource::create_adapter( $this->binding(), $resolver );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $this->release( 1, 'v1.0.0' ) ) ),
			);

			$adapter->list_releases();

			self::assertSame( 1, $calls );
			self::assertSame(
				'Bearer private-token',
				$GLOBALS['ran_github_requests'][0][1]['headers']['Authorization']
			);

			$invalid = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver( static fn (): string => 'bad token' )
			);
			$this->expectException( ReleaseFailure::class );
			try {
				$invalid->list_releases();
			} finally {
				self::assertCount( 1, $GLOBALS['ran_github_requests'] );
			}
		}

		public function test_null_credential_result_uses_anonymous_request(): void {
			$calls   = 0;
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): ?string {
						++$calls;
						return null;
					}
				)
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $this->release( 1, 'v1.0.0' ) ) ),
			);

			$adapter->list_releases();

			self::assertSame( 1, $calls );
			self::assertArrayNotHasKey( 'Authorization', $GLOBALS['ran_github_requests'][0][1]['headers'] );
		}

		public function test_invalid_caller_input_does_not_resolve_credentials_or_call_git_hub(): void {
			$valid = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $valid->inspect( '7' );
			$facts                           = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['artifact_identity'] = 'invalid-asset';
			$invalid_descriptor         = IdentityDescriptor::create( $facts );

			$digestless_facts = $descriptor->to_array();
			unset( $digestless_facts['fingerprint'] );
			$digestless_facts['artifact_sha256']                          = null;
			$digestless_facts['artifact_size']                            = null;
			$digestless_facts['commit_identity']                          = null;
			$digestless_facts['assurance_facts']['trusted_digest_source'] = false;
			$digestless_facts['assurance_facts']['exact_commit_identity'] = false;
			$digestless_facts['assurance_facts']['publication_immutable'] = false;
			$digestless_facts['assurance_facts']['provenance_verified']   = false;
			$digestless_descriptor                                        = IdentityDescriptor::create( $digestless_facts );

			$calls   = 0;
			$service = $this->service(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token';
					}
				)
			);
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token';
					}
				)
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();

			foreach (
			array(
				static fn (): IdentityDescriptor => $adapter->inspect( 'not-a-release' ),
				static fn (): TemporaryArtifact => $adapter->acquire( $invalid_descriptor ),
				static fn (): TemporaryArtifact => $adapter->acquire( $digestless_descriptor ),
				static fn (): ProspectiveReleaseInspection => $service->inspect_prospective( 'not-a-release' ),
			) as $operation
			) {
				try {
					$operation();
					self::fail( 'Invalid caller input unexpectedly reached the request chain.' );
				} catch ( \InvalidArgumentException ) {
					self::addToAssertionCount( 1 );
				}
			}

			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		}

		public function test_prospective_configuration_and_zero_identity_fail_before_credentials_or_http(): void {
			$calls         = 0;
			$resolver      = new GitHubCredentialResolver(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);
			$configuration = $this->service_configuration( $this->binding() );
			$invalid       = array(
				array_replace( $configuration, array( 'stable_repository_identity' => '0' ) ),
				array_replace( $configuration, array( 'canonical_repository_locator' => 'owner' ) ),
				array_replace( $configuration, array( 'canonical_update_uri' => 'https://github.com/other/repository' ) ),
				array_replace( $configuration, array( 'target_type' => 'package' ) ),
				array_replace( $configuration, array( 'release_channel' => 'nightly' ) ),
				array_replace( $configuration, array( 'php_runtime_version' => 'eight.two' ) ),
				array_merge( $configuration, array( 'unexpected' => true ) ),
			);
			foreach ( $invalid as $facts ) {
				try {
					GitHubReleaseSource::create_service( $facts, $resolver );
					self::fail( 'Invalid prospective configuration unexpectedly constructed.' );
				} catch ( \InvalidArgumentException ) {
					self::addToAssertionCount( 1 );
				}
			}

			$service = GitHubReleaseSource::create_service( $configuration, $resolver );
			try {
				$service->inspect_prospective( '0' );
				self::fail( 'GitHub release zero unexpectedly reached provider work.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		public function test_listing_sorts_stable_numeric_identities_and_returns_release_details(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					200,
					array(
						$this->release( 2, 'v1.1.0' ),
						$this->release( 3, 'v2.0.0-beta.1', true ),
						$this->release( 1, 'v1.0.0', false, false ),
					),
					array(
						'etag'          => '"release-list"',
						'last-modified' => 'Fri, 22 Aug 2026 10:00:00 GMT',
					)
				),
			);

			$result = $this->service( $this->binding() )->list( array(), true );

			self::assertSame(
				array( '1.1.0', '1.0.0' ),
				array_column( $result['candidates'], 'version' )
			);
			self::assertSame(
				array( '2', '1' ),
				array_column( $result['candidates'], 'release_identity' )
			);
			self::assertSame(
				array( 'repository.zip' ),
				$result['candidates'][0]['expected_asset_names']
			);
			self::assertSame(
				'https://github.com/owner/repository/releases/tag/v1.1.0',
				$result['candidates'][0]['details_url']
			);
			self::assertSame( '8', $result['candidates'][0]['artifact_identity'] ?? null );
			self::assertSame( hash( 'sha256', 'zip-data' ), $result['candidates'][0]['artifact_sha256'] ?? null );
			self::assertArrayNotHasKey( 'artifact_identity', $result['candidates'][1] );
			self::assertArrayNotHasKey( 'artifact_sha256', $result['candidates'][1] );
			self::assertSame( '"release-list"', $result['conditional']['etag'] );
			self::assertFalse( $result['not_modified'] );
			self::assertFalse( $result['search_exhausted'] );
		}

		public function test_listing_filters_invalid_versions_and_breaks_version_ties_by_identity(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					200,
					array(
						$this->release( 2, 'v1.1.0' ),
						$this->release( 3, 'v1.2' ),
						$this->release( 4, 'v01.2.3' ),
						$this->release( 10, 'v1.1.0' ),
						$this->release( 5, 'invalid' ),
						$this->release( 6, 'v2.0.0' ),
					)
				),
			);

			$result = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();

			self::assertSame( array( '2.0.0', '1.2.0', '1.1.0', '1.1.0' ), array_column( $result['candidates'], 'version' ) );
			self::assertSame( array( '6', '3', '10', '2' ), array_column( $result['candidates'], 'release_identity' ) );
		}

		public function test_listing_accepts_two_part_stable_tags_and_prefers_the_complete_tag_on_a_tie(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					200,
					array(
						$this->release( 1, 'v1.2' ),
						$this->release( 2, 'v1.2.0' ),
						$this->release( 3, '1.3' ),
						$this->release( 4, 'v1.2-beta.1' ),
						$this->release( 5, 'v01.2' ),
						$this->release( 6, 'v1.2.3.4' ),
						$this->release( 7, 'release-1.2' ),
						$this->release( 8, 'v1.2.3-beta.1' ),
						$this->release( 9, 'v1' ),
					)
				),
			);

			$result = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();

			self::assertSame( array( '1.3.0', '1.2.0', '1.2.0' ), array_column( $result['candidates'], 'version' ) );
			self::assertSame( array( '3', '2', '1' ), array_column( $result['candidates'], 'release_identity' ) );
			self::assertSame( array( '1.3', 'v1.2.0', 'v1.2' ), array_column( $result['candidates'], 'tag' ) );
		}

		public function test_two_part_tags_that_normalise_past_the_version_limit_are_filtered(): void {
			$fits    = 'v1' . str_repeat( '0', 95 ) . '.1';
			$too_big = 'v1' . str_repeat( '0', 96 ) . '.1';
			$limit   = 'v1' . str_repeat( '0', 97 ) . '.1';
			self::assertSame( 98, strlen( substr( $fits, 1 ) ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					200,
					array(
						$this->release( 1, $fits ),
						$this->release( 2, $too_big ),
						$this->release( 3, $limit ),
						$this->release( 4, 'v1.0' ),
					)
				),
			);

			$result = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();

			self::assertSame( array( '1', '4' ), array_column( $result['candidates'], 'release_identity' ) );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( $this->release( 9, $too_big ) ) ) );
			$single                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertSame( array(), $single['candidates'] );
			foreach ( $result['candidates'] as $candidate ) {
				self::assertLessThanOrEqual( 100, strlen( $candidate['version'] ) );
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_listing_diagnostics_cross_the_handle_and_missing_digests_remain_inspection_failures(): void {
			$source                = $this->prospective_source( null, 'plugin' );
			$draft                 = $this->release( 6, 'v2.0.0' );
			$draft['draft']        = true;
			$draft['published_at'] = null;
			$release               = $this->release( 7, 'v1.2.3' );
			unset( $release['assets'][0]['digest'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( $draft, $release, $this->release( 8, 'v1.2.4' ) ) ), $this->response( 200, array( 'id' => 99 ) ), $this->response( 200, $release ) );
			$listed                          = $this->prospective_operation( $source, 'list', array() );
			self::assertTrue( $listed['ok'] );
			self::assertSame( array( '8', '7' ), array_column( $listed['value']['candidates'], 'release_identity' ) );
			self::assertSame( '8', $listed['value']['candidates'][0]['artifact_identity'] );
			self::assertSame( hash( 'sha256', 'zip-data' ), $listed['value']['candidates'][0]['artifact_sha256'] );
			self::assertArrayNotHasKey( 'artifact_identity', $listed['value']['candidates'][1] );
			self::assertSame(
				array(
					'scanned_count' => 3,
					'dropped_count' => 1,
					'drops'         => array(
						array(
							'release_identity' => '6',
							'tag'              => 'v2.0.0',
							'reason'           => 'release_draft',
						),
					),
					'truncated'     => false,
				),
				$listed['value']['diagnostics']
			);
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
			$inspected = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame(
				array(
					array(
						'reason' => 'digest_missing',
						'detail' => null,
					),
				),
				$inspected['rejections']
			);
			self::assertCount( 3, $GLOBALS['ran_github_requests'] );
		}

		public function test_listing_reports_drops_without_changing_candidates_or_making_more_requests(): void {
			$draft                 = $this->release( 1, '1.4.0' );
			$draft['draft']        = true;
			$draft['published_at'] = null;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( $draft, $this->release( 2, 'release-next' ), $this->release( 3, 'v1.2' ) ) ) );
			$result                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertSame( array( 'v1.2' ), array_column( $result['candidates'], 'tag' ) );
			self::assertSame(
				array(
					'scanned_count' => 3,
					'dropped_count' => 2,
					'drops'         => array(
						array(
							'release_identity' => '1',
							'tag'              => '1.4.0',
							'reason'           => 'release_draft',
						),
						array(
							'release_identity' => '2',
							'tag'              => 'release-next',
							'reason'           => 'tag_not_version',
						),
					),
					'truncated'     => false,
				),
				$result['diagnostics']
			);
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		}

		public function test_listing_classifies_each_existing_filter_and_bounds_the_sample(): void {
			// GitHub's documented release object has boolean flags, numeric id, tag_name, nullable published_at and assets.
			// https://docs.github.com/en/rest/releases/releases#list-releases
			$cases = array(
				'release_metadata_invalid'    => array( 'id' => 0 ),
				'release_immutable_invalid'   => array( 'immutable' => null ),
				'release_draft'               => array(
					'draft'        => true,
					'published_at' => null,
				),
				'tag_not_version'             => array( 'tag_name' => 'release-next' ),
				'prerelease_not_allowed'      => array( 'prerelease' => true ),
				'release_publication_invalid' => array( 'published_at' => 'yesterday' ),
				'release_page_invalid'        => array( 'html_url' => 'https://other.invalid/release' ),
			);
			foreach ( $cases as $reason => $changes ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( array_replace( $this->release( 1, 'v1.2.3' ), $changes ) ) ) );
				$result                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
				self::assertSame( array(), $result['candidates'], $reason );
				self::assertSame( $reason, $result['diagnostics']['drops'][0]['reason'] );
			}
			$rows = array();
			for ( $index = 1; $index <= 20; ++$index ) {
				$rows[] = $this->release( $index, 'release-next' );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, $rows ), $this->response( 200, $rows ) );
			$result                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertSame( 40, $result['diagnostics']['scanned_count'] );
			self::assertSame( 40, $result['diagnostics']['dropped_count'] );
			self::assertCount( 8, $result['diagnostics']['drops'] );
			self::assertTrue( $result['diagnostics']['truncated'] );
			self::assertTrue( $result['search_exhausted'] );
		}

		public function test_listing_screens_whole_tags_and_does_not_count_duplicate_or_capped_candidates_as_drops(): void {
			foreach ( array( '1.2.3', 'Release-Next', 'v1.2.3+build.1', str_repeat( 'x-', 59 ) . 'xx', 'secret_orchid', 'ghp_abc', 'token_expired', '/private/site', '<tag>', str_repeat( 'x-', 60 ) . 'x', 'https://user:pw@example.invalid' ) as $tag ) {
				$expected       = in_array( $tag, array( '1.2.3', 'Release-Next', 'v1.2.3+build.1', str_repeat( 'x-', 59 ) . 'xx' ), true ) ? $tag : null;
				$draft          = $this->release( 1, $tag );
				$draft['draft'] = true;
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( $draft ) ) );
				$result                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
				self::assertSame( $expected, $result['diagnostics']['drops'][0]['tag'], $tag );
			}
			$rows = array( $this->release( 1, 'v1.0.0' ) );
			for ( $index = 1; $index <= 9; ++$index ) {
				$rows[] = $this->release( $index, 'v1.' . $index . '.0', immutable: false );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, $rows ) );
			$result                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertSame(
				array(
					'scanned_count' => 10,
					'dropped_count' => 0,
					'drops'         => array(),
					'truncated'     => false,
				),
				$result['diagnostics']
			);
			self::assertCount( 8, $result['candidates'] );
			self::assertTrue( $result['search_exhausted'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 304, array() ) );
			self::assertNull( ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases()['diagnostics'] );
		}

		/** @return array<string,array{string,?string}> */
		public static function hostile_tag_provider(): array {
			$sha256 = hash( 'sha256', 'a' );
			return array(
				'credential url'   => array( 'https://user:pw@github.com/o/r/ghp_' . str_repeat( 'a', 36 ) . '?access=1', null ),
				'filesystem path'  => array( '/Users/me/Local Sites/x/wp-content', null ),
				'markup'           => array( '<img src=x onerror=alert(1)>', null ),
				'base64 sha256'    => array( 'ypeBEsobvcr6wjGzmiPcTaeG7/gUfE5yuYB3ha/uSLs=', null ),
				'dashed hex'       => array( implode( '-', str_split( $sha256, 8 ) ), null ),
				'sha1 prefix'      => array( 'sha1:da39a3ee', null ),
				'sha512 prefix'    => array( 'sha512:cf83e135', null ),
				'39 hex'           => array( substr( $sha256, 0, 39 ), null ),
				'long with digest' => array( str_repeat( 'x ', 70 ) . $sha256, null ),
				'ghp bare'         => array( 'ghp_', null ),
				'github pat bare'  => array( 'github_pat_1', null ),
				'jwt start'        => array( 'eyJhbGciOi', null ),
				'aws key id'       => array( 'AKIA1', null ),
				'bearer'           => array( 'Bearer abc', null ),
				'dotted hex'       => array( implode( '.', str_split( $sha256, 8 ) ), null ),
				'unicode hex'      => array( implode( "\u{200B}", str_split( $sha256, 8 ) ), null ),
				'assigned path'    => array( 'x=/etc/passwd', null ),
				'file url'         => array( 'file:///etc/passwd', null ),
				'relative path'    => array( 'var/www/html/wp-config.php', null ),
				'prose password'   => array( 'the password is hunter2', null ),
				'pwd prose'        => array( 'pwd hunter2', null ),
				'ordinary word'    => array( 'tokenizer-1', 'tokenizer-1' ),
			);
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'hostile_tag_provider' )]
		public function test_public_rejection_detail_never_echoes_hostile_publisher_text( string $tag, ?string $detail ): void {
			$source = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 200, $this->release( 7, $tag ) ) );
			$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame( 'package_incompatible', $result['code'] );
			self::assertSame(
				array(
					array(
						'reason' => 'tag_not_version',
						'detail' => $detail,
					),
				),
				$result['rejections']
			);
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_rejection_detail_drops_a_hostile_update_uri(): void {
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://user:pw@github.com/owner/repository?token=abc\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$source  = $this->prospective_source( null, 'plugin' );
			$archive = $this->prospective_archive( $header );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame(
				array(
					array(
						'reason' => 'header_update_uri_mismatch',
						'detail' => null,
					),
				),
				$result['rejections']
			);
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_acquire_carries_the_rejection_reason(): void {
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$initial = $this->prospective_archive( $header );
			$hostile = $this->prospective_archive( $header, array( 'repository/other.php' => str_replace( 'Repository', 'Other', $header ) ) );
			$source  = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $initial );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $hostile );
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertSame( 'package_incompatible', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertSame(
				array(
					array(
						'reason' => 'header_plugin_ambiguous',
						'detail' => null,
					),
				),
				$rejected['rejections']
			);
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'prospective_package_type_provider' )]
		public function test_one_shot_acquisition_runs_the_full_proof_and_returns_a_fresh_fingerprint( string $package_type ): void {
			$calls   = 0;
			$header  = ( 'plugin' === $package_type ? 'Plugin Name: Repository' : 'Theme Name: Repository' )
				. "\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n";
			$archive = 'plugin' === $package_type
				? $this->prospective_archive( "<?php\n/*\n" . $header . '*/' )
				: $this->prospective_theme_archive( $header );
			$source  = $this->prospective_source(
				static function () use ( &$calls ): string {
					++$calls;
					return 'one-shot-token';
				},
				$package_type
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$owned                           = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			self::assertTrue( $owned['ok'] );
			self::assertSame( 'release_acquired', $owned['code'] );
			self::assertSame( 'retained', $owned['cleanup_status'] );
			self::assertSame( 1, $calls );
			self::assertSame(
				array(
					'https://api.github.com/repos/owner/repository',
					'https://api.github.com/repos/owner/repository/releases/7',
					'https://api.github.com/repos/owner/repository/commits/v1.2.3',
					'https://api.github.com/repos/owner/repository/releases/assets/8',
				),
				array_column( $GLOBALS['ran_github_requests'], 0 )
			);
			$inspection = $owned['value']['inspection'];
			self::assertMatchesRegularExpression( '/\Av2:[a-f0-9]{64}\z/D', $inspection['fingerprint'] );
			$facts = $inspection;
			unset( $facts['fingerprint'] );
			self::assertSame( $inspection['fingerprint'], ProspectiveReleaseInspection::create( $facts )->fingerprint_value() );
			self::assertSame( hash( 'sha256', $archive ), $inspection['artifact_sha256'] );
			self::assertSame( '7', $inspection['release_identity'] );
			self::assertSame( 'v1.2.3', $inspection['tag'] );
			$artifact = $owned['value']['artifact'];
			self::assertSame(
				$archive,
				$artifact->inspect(
					static function ( string $path ): string {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes inside the public artifact custody callback.
						$bytes = file_get_contents( $path );
						self::assertIsString( $bytes );
						return $bytes;
					}
				)
			);
			self::assertTrue( $artifact->discard() );
			$this->assert_all_temporary_paths_absent();

			// The reviewed path accepts the one-shot fingerprint for the same unchanged release.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$reviewed                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['fingerprint'] ) );
			self::assertSame( 'release_acquired', $reviewed['code'] );
			self::assertSame( $inspection, $reviewed['value']['inspection'] );
			self::assertTrue( $reviewed['value']['artifact']->discard() );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_one_shot_acquisition_defaults_the_fingerprint_to_null(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$source  = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$owned                           = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3' ) );
			self::assertSame( 'release_acquired', $owned['code'] );
			self::assertTrue( $owned['value']['artifact']->discard() );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_one_shot_acquisition_is_refused_without_terminal_state_by_an_older_selected_runtime(): void {
			$source   = $this->prospective_source();
			$older    = new class() {
				public int $calls = 0;

				/** @return array<string,mixed> */
				public function acquire( string $release_id, string $expected_tag, string $expected_fingerprint ): array {
					++$this->calls;
					return array(
						'release_id'           => $release_id,
						'expected_tag'         => $expected_tag,
						'expected_fingerprint' => $expected_fingerprint,
					);
				}
			};
			$selected = new \ReflectionProperty( $source, 'selected' );
			$real     = $this->prospective_operation( $source, 'list', array() );
			self::assertNotSame( 'runtime_unavailable', $real['code'] );
			$current = $selected->getValue( $source );
			$selected->setValue( $source, $older );
			$refused = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			self::assertFalse( $refused['ok'] );
			self::assertSame( 'invalid_release', $refused['code'] );
			self::assertSame( 'not_applicable', $refused['cleanup_status'] );
			self::assertSame( 0, $older->calls );
			self::assertFalse( ( new \ReflectionProperty( $source, 'terminal' ) )->getValue( $source ) );
			$selected->setValue( $source, $current );
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$owned                           = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			self::assertSame( 'release_acquired', $owned['code'] );
			self::assertTrue( $owned['value']['artifact']->discard() );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_one_shot_cleanup_of_a_vanished_stream_file_keeps_the_rate_limit_under_a_throwing_handler(): void {
			$archive                        = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$release                        = $this->release( 7, 'v1.2.3' );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $archive );
			$release['assets'][0]['size']   = strlen( $archive );
			$source                         = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 429, null, array( 'retry-after' => '30' ) ),
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_request_callback'] = static function ( string $url, array $args ): void {
				if ( isset( $args['filename'] ) && is_string( $args['filename'] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the streamed file before cleanup so the cleanup identity read observes a missing path.
					unlink( $args['filename'] );
				}
			};

			$warnings = 0;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Install a host handler that ignores @-suppression and converts every warning, as some hosts do.
			set_error_handler(
				static function ( int $severity, string $message, string $file, int $line ) use ( &$warnings ): bool {
					++$warnings;
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The host handler fixture rethrows the native warning text as internal failure data, not HTML output.
					throw new \ErrorException( $message, 0, $severity, $file, $line );
				}
			);
			try {
				$limited = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			} finally {
				restore_error_handler();
			}
			// The shared file custody probes intercept their own warnings, so the host handler is never reached.
			self::assertSame( 0, $warnings );
			self::assertFalse( $limited['ok'] );
			self::assertSame( 'rate_limited', $limited['code'] );
			self::assertSame( 30, $limited['retry_after'] );
			self::assertSame( 'complete', $limited['cleanup_status'] );
			self::assertNull( $limited['rejections'] );
			self::assertCount( 1, $GLOBALS['ran_github_temp_paths'] );
			self::assertFileDoesNotExist( $GLOBALS['ran_github_temp_paths'][0] );
		}

		public function test_artifact_store_needs_positive_absence_when_the_parent_becomes_inaccessible(): void {
			if ( 'Windows' === PHP_OS_FAMILY ) {
				self::markTestSkipped( 'POSIX directory search permission is required.' );
			}
			$directory = sys_get_temp_dir() . '/ran-github-hidden-' . bin2hex( random_bytes( 8 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a real parent directory whose permissions the scenario removes.
			self::assertTrue( mkdir( $directory, 0700 ) );
			$path = $directory . '/artifact.zip';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for the hidden archive fixture.
			file_put_contents( $path, 'archive' );
			$identity = FileCustody::identity( $path );
			self::assertIsArray( $identity );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove every permission from the real parent directory to hide the still-present archive.
				chmod( $directory, 0000 );
				clearstatcache();
				if ( file_exists( $path ) ) {
					self::markTestSkipped( 'This process bypasses directory permissions.' );
				}
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Install a host handler that ignores @-suppression and converts every warning, as some hosts do.
				set_error_handler(
					static function ( int $severity, string $message, string $file, int $line ): bool {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The host handler fixture rethrows the native warning text as internal failure data, not HTML output.
						throw new \ErrorException( $message, 0, $severity, $file, $line );
					}
				);
				try {
					$hidden = ReleaseDownloadTransport::remove_temp_file( $path, $identity );
				} finally {
					restore_error_handler();
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the real parent directory permissions after the inaccessible-parent scenario.
				chmod( $directory, 0700 );
				clearstatcache();
				self::assertFalse( $hidden );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes to prove the hidden archive was kept intact.
				self::assertSame( 'archive', file_get_contents( $path ) );
				self::assertTrue( ReleaseDownloadTransport::remove_temp_file( $path, $identity ) );
				self::assertFileDoesNotExist( $path );
			} finally {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort fixture teardown restores the parent before removing it.
				@chmod( $directory, 0700 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario.
				@unlink( $path );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario.
				@rmdir( $directory );
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_one_shot_allocation_reports_failed_cleanup_when_the_temporary_directory_becomes_inaccessible(): void {
			if ( 'Windows' === PHP_OS_FAMILY ) {
				self::markTestSkipped( 'POSIX directory search permission is required.' );
			}
			$directory = sys_get_temp_dir() . '/ran-github-allocation-' . bin2hex( random_bytes( 8 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a real temporary directory whose permissions the scenario removes after allocation.
			self::assertTrue( mkdir( $directory, 0700 ) );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Probe whether this process enforces directory permissions before relying on them.
				chmod( $directory, 0000 );
				clearstatcache();
				$enforced = ! is_executable( $directory );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the probe directory permissions.
				chmod( $directory, 0700 );
				if ( ! $enforced ) {
					self::markTestSkipped( 'This process bypasses directory permissions.' );
				}
				$source = $this->prospective_source( null, 'plugin' );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = array(
					$this->response( 200, array( 'id' => 99 ) ),
					$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
					$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				);
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_temp_directory'] = $directory;
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_tempnam_callback'] = static function () use ( $directory ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make the temporary directory inaccessible immediately after the file is created.
					chmod( $directory, 0000 );
				};
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Install a host handler that ignores @-suppression and converts every warning, as some hosts do.
				set_error_handler(
					static function ( int $severity, string $message, string $file, int $line ): bool {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The host handler fixture rethrows the native warning text as internal failure data, not HTML output.
						throw new \ErrorException( $message, 0, $severity, $file, $line );
					}
				);
				try {
					$result = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
				} finally {
					restore_error_handler();
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the temporary directory after the inaccessible-allocation scenario.
					chmod( $directory, 0700 );
				}
				clearstatcache();
				self::assertFalse( $result['ok'] );
				self::assertSame( 'operation_failed', $result['code'] );
				self::assertSame( 'failed', $result['cleanup_status'] );
				self::assertCount( 1, $GLOBALS['ran_github_temp_paths'] );
				self::assertFileExists( $GLOBALS['ran_github_temp_paths'][0] );
			} finally {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort fixture teardown restores the directory before removing it.
				@chmod( $directory, 0700 );
				foreach ( $GLOBALS['ran_github_temp_paths'] as $path ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario.
					@unlink( $path );
				}
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario.
				@rmdir( $directory );
			}
		}

		/** @return array<string,array{int,string,bool}> */
		public static function throwing_cleanup_provider(): array {
			return array(
				'retry removes'    => array( 1, 'complete', false ),
				'both fail closed' => array( 2, 'failed', true ),
			);
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'throwing_cleanup_provider' )]
		public function test_one_shot_cleanup_survives_a_throwing_host_error_handler_and_keeps_the_rejection( int $warnings, string $cleanup, bool $remains ): void {
			$archive                        = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$release                        = $this->release( 7, 'v1.2.3' );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $archive );
			$release['assets'][0]['size']   = strlen( $archive ) + 5;
			$source                         = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 200, null, array(), $archive ),
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_unlink_warnings'] = $warnings;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Install a host handler that ignores @-suppression and converts every warning, as some hosts do.
			set_error_handler(
				static function ( int $severity, string $message, string $file, int $line ): bool {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The host handler fixture rethrows the native warning text as internal failure data, not HTML output.
					throw new \ErrorException( $message, 0, $severity, $file, $line );
				}
			);
			try {
				$rejected = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			} finally {
				restore_error_handler();
			}
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'package_incompatible', $rejected['code'] );
			self::assertSame( $cleanup, $rejected['cleanup_status'] );
			self::assertSame(
				array(
					array(
						'reason' => 'download_size_mismatch',
						'detail' => 'downloaded ' . strlen( $archive ) . ' bytes, expected ' . ( strlen( $archive ) + 5 ),
					),
				),
				$rejected['rejections']
			);
			self::assertSame( 0, $GLOBALS['ran_github_unlink_warnings'] );
			self::assertCount( 1, $GLOBALS['ran_github_temp_paths'] );
			self::assertSame( $remains, file_exists( $GLOBALS['ran_github_temp_paths'][0] ) );
		}

		/** @return array<string,array{string,array<string,mixed>,string,?string}> */
		public static function one_shot_release_rejection_provider(): array {
			return array(
				'draft'            => array( 'v1.2.3', array( 'draft' => true ), 'release_draft', null ),
				'tag mismatch'     => array( 'v1.2.4', array(), 'tag_mismatch', 'found v1.2.3, expected v1.2.4' ),
				'channel mismatch' => array( 'v1.2.3', array( 'prerelease' => true ), 'prerelease_not_allowed', 'v1.2.3' ),
			);
		}

		/** @param array<string,mixed> $release_changes */
		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'one_shot_release_rejection_provider' )]
		public function test_one_shot_acquisition_rejects_release_facts_before_download( string $expected_tag, array $release_changes, string $reason, ?string $detail ): void {
			$source = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, array_replace( $this->release( 7, 'v1.2.3' ), $release_changes ) ),
			);
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', $expected_tag, null ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'package_incompatible', $rejected['code'] );
			self::assertSame( 'not_applicable', $rejected['cleanup_status'] );
			self::assertNull( $rejected['value'] );
			self::assertSame(
				array(
					array(
						'reason' => $reason,
						'detail' => $detail,
					),
				),
				$rejected['rejections']
			);
			self::assertCount( 2, $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_one_shot_acquisition_discards_an_invalid_package_and_reports_the_reason(): void {
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$hostile = $this->prospective_archive( $header, array( 'repository/other.php' => str_replace( 'Repository', 'Other', $header ) ) );
			$source  = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $hostile );
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', null ) );
			self::assertSame( 'package_incompatible', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertNull( $rejected['value'] );
			self::assertSame(
				array(
					array(
						'reason' => 'header_plugin_ambiguous',
						'detail' => null,
					),
				),
				$rejected['rejections']
			);
			$this->assert_all_temporary_paths_absent();
		}

		public function test_one_shot_acquisition_discards_the_artifact_when_the_final_liveness_check_fails(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$checks  = 0;
			$counted = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				null,
				static function () use ( &$checks ): ?string {
					++$checks;
					return null;
				}
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$counted_result                  = $counted->acquire( '7', 'v1.2.3', null );
			self::assertTrue( $counted_result['artifact']->discard() );
			$total = $checks;
			self::assertGreaterThan( 1, $total );

			$checks  = 0;
			$service = GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				null,
				static function () use ( &$checks, $total ): ?string {
					return ++$checks >= $total ? 'runtime_unavailable' : null;
				}
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			try {
				$service->acquire( '7', 'v1.2.3', null );
				self::fail( 'Runtime loss after the one-shot proof must withhold the artifact.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'runtime_unavailable', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			self::assertSame( $total, $checks );
			self::assertCount( 8, $GLOBALS['ran_github_requests'] );
			$this->assert_all_temporary_paths_absent();
		}

		/** @return array<string,array{string}> */
		public static function malformed_fingerprint_provider(): array {
			return array(
				'empty'           => array( '' ),
				'prefix only'     => array( 'v2:' ),
				'old version'     => array( 'v1:' . str_repeat( '0', 64 ) ),
				'uppercase hex'   => array( 'v2:' . str_repeat( 'A', 64 ) ),
				'short digest'    => array( 'v2:' . str_repeat( '0', 63 ) ),
				'long digest'     => array( 'v2:' . str_repeat( '0', 65 ) ),
				'trailing break'  => array( 'v2:' . str_repeat( '0', 64 ) . "\n" ),
				'unprefixed hash' => array( str_repeat( '0', 64 ) ),
			);
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'malformed_fingerprint_provider' )]
		public function test_service_rejects_a_non_null_malformed_fingerprint_before_network_access( string $fingerprint ): void {
			try {
				$this->public_service()->acquire( '7', 'v1.2.3', $fingerprint );
				self::fail( 'A malformed non-null fingerprint must never mean one-shot acquisition.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'invalid_release', $failure->release_code );
				self::assertSame( 'not_applicable', $failure->cleanup_status );
			}
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_and_selected_sources_reject_non_null_malformed_fingerprints_before_credentials(): void {
			$calls       = 0;
			$source      = $this->prospective_source(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				},
				'plugin'
			);
			$declaration = ( new \ReflectionProperty( $source, 'declaration' ) )->getValue( $source );
			self::assertIsArray( $declaration );
			$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, $broker );
			$selected = $broker->release_source( $declaration )['source_handle'];
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource::class, $selected );
			foreach ( self::malformed_fingerprint_provider() as $row ) {
				foreach ( array( $source, $selected ) as $handle ) {
					$rejected = $this->prospective_operation( $handle, 'acquire', array( '7', 'v1.2.3', $row[0] ) );
					self::assertFalse( $rejected['ok'] );
					self::assertSame( 'invalid_release', $rejected['code'] );
					self::assertSame( 'not_applicable', $rejected['cleanup_status'] );
					self::assertNull( $rejected['rejections'] );
				}
			}
			$invalid_identity = $this->prospective_operation( $selected, 'acquire', array( 'bad release', 'v1.2.3', null ) );
			self::assertSame( 'invalid_release', $invalid_identity['code'] );
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		public function test_service_still_requires_a_non_null_fingerprint_to_match(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			try {
				$this->public_service()->acquire( '7', 'v1.2.3', 'v2:' . str_repeat( '0', 64 ) );
				self::fail( 'A well-formed but different fingerprint must reject.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'release_changed', $failure->release_code );
				self::assertSame( 'complete', $failure->cleanup_status );
			}
			$this->assert_all_temporary_paths_absent();
		}

		public function test_one_shot_acquisition_keeps_the_protocol_and_release_source_method_set(): void {
			$root = dirname( __DIR__, 2 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.json_decode_json_decode -- Read exact local manifest bytes without WordPress filesystem initialization; native JSON preserves the manifest contract.
			$copy = json_decode( (string) file_get_contents( $root . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
			self::assertIsArray( $copy );
			self::assertSame( 16, $copy['runtime_protocol'] );
			self::assertSame( 16, ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class ) )->newInstanceWithoutConstructor()->protocol_version() );
			$methods = array();
			foreach ( ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
				if ( ! $method->isConstructor() ) {
					$methods[] = $method->getName();
				}
			}
			sort( $methods, SORT_STRING );
			self::assertSame( array( 'acquire', 'inspect', 'list' ), $methods );
			foreach ( array( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource::class, ReleaseCustodyService::class ) as $class ) {
				$fingerprint = ( new \ReflectionMethod( $class, 'acquire' ) )->getParameters()[2];
				self::assertTrue( $fingerprint->allowsNull() );
				self::assertTrue( $fingerprint->isDefaultValueAvailable() );
				self::assertNull( $fingerprint->getDefaultValue() );
			}
		}

		public function test_two_part_tag_is_inspected_with_a_matching_two_part_or_complete_header(): void {
			foreach ( array( '1.2', '1.2.0' ) as $header_version ) {
				$archive = $this->prospective_archive(
					"<?php\n/*\nPlugin Name: Repository\nVersion: " . $header_version . "\n"
					. "Update URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/"
				);
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
				$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2', $archive );
				$facts                           = $this->service( $this->binding() )->inspect_prospective( '7', 'v1.2' )->to_array();
				self::assertSame( 'v1.2', $facts['tag'], $header_version );
				self::assertSame( '1.2.0', $facts['version'], $header_version );
			}
		}

		public function test_prerelease_listing_keeps_semver_ordering_within_its_channel(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					200,
					array(
						$this->release( 1, 'v2.0.0-beta.1', true ),
						$this->release( 3, 'v2.0.0', false ),
						$this->release( 2, 'v2.0.0-beta.2', true ),
					)
				),
			);

			$result = ( GitHubReleaseSource::create_adapter( $this->binding( 'prerelease' ) ) )->list_releases();

			self::assertSame(
				array( '2.0.0', '2.0.0-beta.2', '2.0.0-beta.1' ),
				array_column( $result['candidates'], 'version' )
			);
			self::assertSame( array( false, true, true ), array_column( $result['candidates'], 'prerelease' ) );
		}

		public function test_listing_rejects_malformed_members_and_oversized_bodies(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $this->release( 1, 'v1.0.0' ), 'invalid-member' ) ),
			);
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
				self::fail( 'A malformed release-list member must reject the complete response.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'operation_failed', $exception->release_code );
				self::assertCount( 1, $GLOBALS['ran_github_requests'] );
			}

			$oversized         = $this->response( 200, null );
			$oversized['body'] = str_repeat( 'x', 1048577 );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $oversized, $oversized, $oversized, $oversized, $oversized, $this->response( 200, array() ) );
			$listed_after_skip               = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertSame( array(), $listed_after_skip['candidates'] );
			self::assertFalse( $listed_after_skip['not_modified'] );
		}

		public function test_list_releases_halves_per_page_on_oversized_page_and_skips_oversized_single_release(): void {
			// 1. A >1 MiB per_page=20 response halves to per_page=10 and discovers candidates without failing.
			$oversized         = $this->response( 200, null );
			$oversized['body'] = str_repeat( 'x', 1048577 );
			$first_ten         = array();
			for ( $i = 1; $i <= 10; ++$i ) {
				$first_ten[] = $this->release( 100 + $i, 'v1.0.' . $i );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$oversized,
				$this->response( 200, $first_ten ),
			);
			$listed                          = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertCount( 8, $listed['candidates'] );
			self::assertSame( '110', $listed['candidates'][0]['release_identity'] );
			self::assertStringContainsString( 'per_page=20&page=1', $GLOBALS['ran_github_requests'][0][0] );
			self::assertStringContainsString( 'per_page=10&page=1', $GLOBALS['ran_github_requests'][1][0] );

			// 2. When a single release exceeds 1 MiB, halving reaches per_page=1, skips that release, and discovers the next release.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$oversized,
				$oversized,
				$oversized,
				$oversized,
				$oversized,
				$this->response( 200, array( $this->release( 202, 'v2.0.0' ) ) ),
				$this->response( 200, array() ),
			);
			$listed_skip                     = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertCount( 1, $listed_skip['candidates'] );
			self::assertSame( '202', $listed_skip['candidates'][0]['release_identity'] );
			self::assertStringContainsString( 'per_page=1&page=1', $GLOBALS['ran_github_requests'][4][0] );
			self::assertStringContainsString( 'per_page=1&page=2', $GLOBALS['ran_github_requests'][5][0] );

			// 3. Exhausting the 2 MiB cumulative listing budget preserves discovered candidates with search_exhausted=true.
			$padded_release         = $this->release( 301, 'v3.0.0' );
			$padded_release['body'] = str_repeat( 'a', 680000 );
			$filler_release         = $this->release( 302, 'v3.0.1-beta.1', true );
			$filler_release['body'] = str_repeat( 'b', 680000 );
			$page_a                 = array( $padded_release );
			$page_b                 = array( $filler_release );
			$page_c                 = array( $filler_release );
			for ( $i = 1; $i < 10; ++$i ) {
				$page_a[] = $this->release( 310 + $i, 'v3.0.0-alpha.' . $i, true );
				$page_b[] = $this->release( 320 + $i, 'v3.0.0-beta.' . $i, true );
				$page_c[] = $this->release( 330 + $i, 'v3.0.0-rc.' . $i, true );
			}
			$normal_80k         = $this->release( 399, 'v3.1.0' );
			$normal_80k['body'] = str_repeat( 'c', 80000 );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$oversized,
				$this->response( 200, $page_a ),
				$this->response( 200, $page_b ),
				$this->response( 200, $page_c ),
				$this->response( 200, array( $normal_80k ) ),
				$this->response( 200, array( $normal_80k ) ),
				$this->response( 200, array( $normal_80k ) ),
				$this->response( 200, array( $normal_80k ) ),
			);
			$listed_budget                   = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertTrue( $listed_budget['search_exhausted'] );
			self::assertCount( 1, $listed_budget['candidates'] );
			self::assertSame( '301', $listed_budget['candidates'][0]['release_identity'] );

			// 4. Hitting MAX_LIST_REQUESTS while halving per_page reports search_exhausted=true rather than false.
			$two_prereleases = array(
				$this->release( 401, 'v4.0.0-alpha.1', true ),
				$this->release( 402, 'v4.0.0-alpha.2', true ),
			);
			$responses       = array(
				$oversized, // 1: 20 -> 10
				$oversized, // 2: 10 -> 5
				$oversized, // 3: 5 -> 2
			);
			for ( $i = 4; $i <= 19; ++$i ) {
				$responses[] = $this->response( 200, $two_prereleases ); // 4..19: offset 0..32 (< 40)
			}
			$responses[] = $oversized; // 20: 2 -> 1 at MAX_LIST_REQUESTS
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $responses;
			$listed_cap                      = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			self::assertTrue( $listed_cap['search_exhausted'] );
			self::assertCount( 20, $GLOBALS['ran_github_requests'] );
		}

		public function test_response_containers_distinguish_operation_and_candidate_failures(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, (object) array() ) );
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
				self::fail( 'A JSON object is not a release listing.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code );
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, (object) array() ),
			);
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'An empty release object is not a usable candidate.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code );
			}
		}

		public function test_listing_uses_two_bounded_pages_and_returns_at_most_eight_candidates(): void {
			$credential_calls = 0;
			$service          = $this->service(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$credential_calls ): string {
						++$credential_calls;
						return 'private-token';
					}
				)
			);
			$drafts           = array();
			for ( $index = 1; $index <= 20; ++$index ) {
				$release          = $this->release( $index, 'v1.0.' . $index );
				$release['draft'] = true;
				$drafts[]         = $release;
			}
			$page_two = array();
			for ( $index = 21; $index <= 30; ++$index ) {
				$page_two[] = $this->release( $index, 'v2.0.' . ( $index - 21 ) );
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, $drafts, array( 'etag' => '"page-one"' ) ),
				$this->response( 200, $page_two ),
			);

			$result = $service->list_releases(
				array( 'etag' => '"prior"' )
			);

			self::assertSame( 1, $credential_calls );
			self::assertCount( 2, $GLOBALS['ran_github_requests'] );
			self::assertStringContainsString( 'page=2', $GLOBALS['ran_github_requests'][1][0] );
			self::assertArrayNotHasKey(
				'If-None-Match',
				$GLOBALS['ran_github_requests'][1][1]['headers']
			);
			self::assertCount( 8, $result['candidates'] );
			self::assertTrue( $result['search_exhausted'] );
			// Page one's ETag can't vouch for later pages, so a multi-request scan must not return it.
			self::assertNull( $result['conditional']['etag'] ?? null );
		}

		public function test_conditional_not_modified_and_rate_limit_remain_closed_provider_state(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					304,
					null,
					array(
						'etag'          => '"fresh"',
						'last-modified' => 'Fri, 22 Aug 2026 10:00:00 GMT',
					)
				),
			);

			$result = $adapter->list_releases(
				array(
					'etag'          => '"prior"',
					'last_modified' => 'Thu, 21 Aug 2026 10:00:00 GMT',
				)
			);

			self::assertTrue( $result['not_modified'] );
			self::assertSame( '"fresh"', $result['conditional']['etag'] );
			self::assertSame(
				'"prior"',
				$GLOBALS['ran_github_requests'][0][1]['headers']['If-None-Match']
			);

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response(
					429,
					null,
					array( 'retry-after' => '999999' )
				),
			);
			try {
				$adapter->list_releases();
				self::fail( 'Expected rate_limited ReleaseFailure.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'rate_limited', $failure->release_code );
				self::assertSame( 86400, $failure->retry_after );
				self::assertSame(
					array(
						'reason'             => 'rate_limited',
						'detail'             => null,
						'http_status'        => 429,
						'retry_after'        => 86400,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => false,
					),
					$failure->fault
				);
			}
		}

		public function test_secondary_rate_limit_on_unauthenticated_listing_surfaces_on_check_completed_v1(): void {
			$binding       = $this->binding();
			$configuration = array(
				'installed_directory'        => dirname( __DIR__, 2 ) . '/.workspaces/absent-target',
				'headers'                    => array(
					'Author'      => 'Test',
					'Description' => 'Test',
					'Name'        => 'Repository',
					'PluginURI'   => 'https://github.com/owner/repository',
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.8',
					'UpdateURI'   => 'https://github.com/owner/repository',
					'Version'     => '1.0.0',
				),
				'installed_package_identity' => 'repository/repository.php',
				'policy'                     => 'automatic',
				'target_type'                => 'plugin',
				'update_uri'                 => 'https://github.com/owner/repository',
			);
			$updater       = GitHubReleaseSource::register_from_configuration(
				$configuration,
				$binding,
				null,
				new class() {},
				archive_policy: array(
					'archive_root'   => 'repository',
					'theme_template' => '',
				),
				selected_runtime_state: null,
				native_discovery_reuse: false
			);
			self::assertNotNull( $updater );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses']                     = array(
				$this->response(
					403,
					null,
					array(
						'retry-after'           => '60',
						'x-ratelimit-remaining' => '50',
					)
				),
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => 'https://github.com/owner/repository',
					),
					'repository/repository.php',
					array()
				)
			);

			self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'] );
			$completed = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $completed[0] );
			self::assertSame(
				array( 'check_id', 'status', 'reason', 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code', 'rejections', 'fault' ),
				array_keys( $completed[1] )
			);
			self::assertSame( array(), array_slice( $completed, 2 ) );
			self::assertSame( 'failed', $completed[1]['status'] );
			self::assertSame( 'rate_limited', $completed[1]['reason'] );
			self::assertSame( 'rate_limited', $completed[1]['candidate_validation_code'] );
			self::assertSame( 'rate_limited', $updater->status()['candidate_validation_code'] );
			self::assertSame( array(), $completed[1]['rejections'] );
			self::assertSame(
				array(
					'code'               => 'rate_limited',
					'reason'             => 'rate_limited_secondary',
					'detail'             => null,
					'http_status'        => 403,
					'retry_after'        => 60,
					'reset_at'           => null,
					'remaining'          => 50,
					'credential_present' => false,
				),
				$completed[1]['fault']
			);
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'read_unavailable_status_provider' )]
		public function test_authenticated_authorization_failures_are_not_rate_limits( int $status ): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( $status, null ) );
			$this->expectException( ReleaseFailure::class );
			( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
		}

		/** @return iterable<string,array{0:int}> */
		public static function read_unavailable_status_provider(): iterable {
			yield 'unauthorized' => array( 401 );
			yield 'forbidden' => array( 403 );
			yield 'not found' => array( 404 );
		}

		public function test_transport_and_credential_failures_signal_unavailable_read(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( new \WP_Error( 'transport', 'not connected' ) );
			$this->expectException( ReleaseFailure::class );
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'operation_failed', $exception->release_code );
				throw $exception;
			}
		}

		public function test_invalid_credential_signals_unavailable_read_before_http(): void {
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver( static fn (): string => 'bad token' )
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$adapter->list_releases();
			} finally {
				self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			}
		}

		public function test_non_string_credential_result_signals_unavailable_read_before_http(): void {
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver( static fn (): int => 42 )
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$adapter->list_releases();
			} finally {
				self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			}
		}

		public function test_unavailable_credential_signals_unavailable_read_before_http(): void {
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver(
					static function (): string {
						throw new RuntimeException( 'credential source failed' ); }
				)
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$adapter->list_releases();
			} finally {
				self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			}
		}

		public function test_server_errors_remain_generic_runtime_failures(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 500, null ) );
			$this->expectException( ReleaseFailure::class );
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->list_releases();
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'operation_failed', $exception->release_code );
				throw $exception; }
		}

		public function test_inspection_binds_exact_numeric_repository_release_commit_and_asset(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses(
				7,
				'v1.2.3',
				false,
				true
			);

			$facts = $adapter->inspect( release_identity: '7', expected_tag: 'v1.2.3' )->to_array();

			self::assertSame( '99', $facts['repository_identity'] );
			self::assertSame( '7', $facts['release_identity'] );
			self::assertSame( '8', $facts['artifact_identity'] );
			self::assertSame( str_repeat( 'a', 40 ), $facts['commit_identity'] );
			self::assertSame( hash( 'sha256', 'zip-data' ), $facts['artifact_sha256'] );
			self::assertTrue( $facts['assurance_facts']['publication_immutable'] );
			self::assertFalse( $facts['assurance_facts']['provenance_verified'] );
			self::assertCount( 3, $GLOBALS['ran_github_requests'] );
			self::assertSame( 'application/vnd.github.sha', $GLOBALS['ran_github_requests'][2][1]['headers']['Accept'] );
			self::assertSame( 16385, $GLOBALS['ran_github_requests'][2][1]['limit_response_size'] );
			self::assertSame(
				'https://api.github.com/repos/owner/repository',
				$GLOBALS['ran_github_requests'][0][0]
			);
		}

		public function test_commit_lookup_avoids_large_json_response(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3', false, true );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_request_callback'] = static function ( string $url, array $args ): void {
				if ( str_contains( $url, '/commits/' ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
					$GLOBALS['ran_github_responses'][0]['body'] = 'application/vnd.github.sha' === ( $args['headers']['Accept'] ?? null )
						? str_repeat( 'a', 40 )
						: '{"sha":"' . str_repeat( 'a', 40 ) . '","details":"' . str_repeat( 'x', 17000 ) . '"}';
				}
			};
			$facts                                  = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7' )->to_array();
			self::assertSame( str_repeat( 'a', 40 ), $facts['commit_identity'] );
			self::assertCount( 3, $GLOBALS['ran_github_requests'] );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_sha_response_provider' )]
		public function test_commit_sha_response_rejects_invalid_bytes( string $body ): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3', false, true );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'][2] = $this->raw_response( 200, $body );
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7' );
				self::fail( 'Invalid SHA response must fail.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'operation_failed', $exception->release_code );
			}
		}

		/** @return iterable<string,array{string}> */
		public static function invalid_sha_response_provider(): iterable {
			yield 'empty' => array( '' );
			yield 'short' => array( str_repeat( 'a', 39 ) );
			yield 'non-hex' => array( str_repeat( 'z', 40 ) );
			yield 'oversized' => array( str_repeat( 'a', 16385 ) );
			yield 'extra byte' => array( str_repeat( 'a', 41 ) );
			yield 'json' => array( '{"sha":"' . str_repeat( 'a', 40 ) . '"}' );
		}

		/** @param array<string,string> $headers */
		#[\PHPUnit\Framework\Attributes\DataProvider( 'commit_failure_provider' )]
		public function test_commit_response_preserves_status_mapping( int $status, string $failure, array $headers, ?int $retry ): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3', false, true );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'][2] = $this->response( $status, array( 'message' => str_repeat( 'Error details ', 10 ) ), $headers );
			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7' );
				self::fail( 'Failed commit response must fail inspection.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( $failure, $exception->release_code );
				self::assertSame( $retry, $exception->retry_after );
			}
		}

		/** @return iterable<string,array{int,string,array<string,string>,?int}> */
		public static function commit_failure_provider(): iterable {
			yield 'unauthorized' => array( 401, 'repository_access_unavailable', array(), null );
			yield 'forbidden' => array( 403, 'repository_access_unavailable', array(), null );
			yield 'missing' => array( 404, 'release_unavailable', array(), null );
			yield 'rate limited' => array( 429, 'rate_limited', array( 'retry-after' => '30' ), 30 );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'installed_inspection_failure_provider' )]
		public function test_installed_inspection_maps_endpoint_failures_to_neutral_failures(
			string $scenario,
			string $expected_code,
			int $expected_requests
		): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = match ( $scenario ) {
				'repository_access_denied' => array( $this->response( 401, null ) ),
				'concrete_release_unavailable' => array(
					$this->response( 200, array( 'id' => 99 ) ),
					$this->response( 404, null ),
				),
				'concrete_commit_server_failure' => array(
					$this->response( 200, array( 'id' => 99 ) ),
					$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
					$this->response( 500, null ),
				),
				default => throw new \UnhandledMatchError(),
			};

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'Installed inspection failures must be neutral typed failures.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( $expected_code, $failure->release_code );
				self::assertSame( 'not_applicable', $failure->cleanup_status );
			}

			self::assertCount( $expected_requests, $GLOBALS['ran_github_requests'] );
		}

		/** @return iterable<string,array{0:string,1:string,2:int}> */
		public static function installed_inspection_failure_provider(): iterable {
			yield 'repository access denied' => array(
				'repository_access_denied',
				'repository_access_unavailable',
				1,
			);
			yield 'concrete release unavailable' => array(
				'concrete_release_unavailable',
				'release_unavailable',
				2,
			);
			yield 'concrete commit server failure' => array(
				'concrete_commit_server_failure',
				'operation_failed',
				3,
			);
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_zip_metadata_provider' )]
		public function test_installed_inspection_rejects_invalid_zip_metadata_before_commit_lookup( string $scenario ): void {
			$release = $this->release( 7, 'v1.2.3' );
			switch ( $scenario ) {
				case 'missing_zip':
					$release['assets'] = array();
					break;
				case 'multiple_zip':
					$release['assets'][] = $release['assets'][0];
					break;
				case 'invalid_id':
					$release['assets'][0]['id'] = 0;
					break;
				case 'invalid_size':
					$release['assets'][0]['size'] = 0;
					break;
				case 'missing_digest':
					unset( $release['assets'][0]['digest'] );
					break;
				case 'over_limit':
					$release['assets'][0]['size'] = 52_428_801;
					break;
				case 'not_uploaded':
					$release['assets'][0]['state'] = 'new';
					break;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
			);

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'Invalid ZIP metadata must reject the candidate before commit lookup.' );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code );
				self::assertSame( 'not_applicable', $failure->cleanup_status );
			}

			self::assertSame(
				array(
					'https://api.github.com/repos/owner/repository',
					'https://api.github.com/repos/owner/repository/releases/7',
				),
				array_column( $GLOBALS['ran_github_requests'], 0 )
			);
		}

		/** @return iterable<string,array{0:string}> */
		public static function invalid_zip_metadata_provider(): iterable {
			foreach ( array( 'missing_zip', 'multiple_zip', 'invalid_id', 'invalid_size', 'missing_digest', 'over_limit', 'not_uploaded' ) as $scenario ) {
				yield $scenario => array( $scenario );
			}
		}

		public function test_inspection_treats_missing_concrete_release_as_generic_candidate_failure(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 404, null ),
			);

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'A missing concrete release must fail without credential fallback.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'release_unavailable', $exception->release_code );
			}

			self::assertSame(
				array(
					'https://api.github.com/repos/owner/repository',
					'https://api.github.com/repos/owner/repository/releases/7',
				),
				array_column( $GLOBALS['ran_github_requests'], 0 )
			);
		}

		public function test_inspection_treats_missing_concrete_commit_as_generic_candidate_failure(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->response( 404, null ),
			);

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'A missing concrete commit must fail without credential fallback.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'release_unavailable', $exception->release_code );
			}

			self::assertSame(
				array(
					'https://api.github.com/repos/owner/repository',
					'https://api.github.com/repos/owner/repository/releases/7',
					'https://api.github.com/repos/owner/repository/commits/v1.2.3',
				),
				array_column( $GLOBALS['ran_github_requests'], 0 )
			);
		}

		public function test_inspection_rejects_locator_that_does_not_match_stable_repository_identity(): void {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 100 ) ),
			);

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7' );
				self::fail( 'Expected repository identity mismatch failure.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'repository_identity_changed', $exception->release_code );
				self::assertNull( $exception->rejection_reason );
				self::assertNull( $exception->rejection_detail );
			} finally {
				self::assertCount( 1, $GLOBALS['ran_github_requests'] );
				self::assertSame(
					'https://api.github.com/repos/owner/repository',
					$GLOBALS['ran_github_requests'][0][0]
				);
			}
		}

		public function test_acquisition_rejects_locator_that_does_not_match_stable_repository_identity(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7', 'v1.2.3' );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 100 ) ),
			);

			try {
				$adapter->acquire( $descriptor );
				self::fail( 'Expected repository identity mismatch failure on acquire.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'repository_identity_changed', $exception->release_code );
				self::assertSame( 'not_applicable', $exception->cleanup_status );
				self::assertNull( $exception->retry_after );
			} finally {
				self::assertCount( 1, $GLOBALS['ran_github_requests'] );
				self::assertSame(
					'https://api.github.com/repos/owner/repository',
					$GLOBALS['ran_github_requests'][0][0]
				);
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_release_source_surfaces_repository_identity_changed_on_inspect_and_acquire(): void {
			$source = $this->prospective_source( null, 'plugin' );

			// Matching repository ID succeeds cleanly.
			$archive = $this->prospective_archive( $this->rejection_header() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$ok                              = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $ok['ok'] );
			self::assertSame( 'release_inspected', $ok['code'] );
			$fingerprint = $ok['value']['fingerprint'];

			// Live repository ID mismatch emits repository_identity_changed on inspect.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 100 ) ) );
			$inspect_mismatch                = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame(
				array(
					'ok'             => false,
					'code'           => 'repository_identity_changed',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => array(
						'reason'             => 'repository_identity_changed',
						'detail'             => null,
						'http_status'        => null,
						'retry_after'        => null,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => null,
					),
				),
				$inspect_mismatch
			);

			// Live repository ID mismatch emits repository_identity_changed on acquire.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 100 ) ) );
			$acquire_mismatch                = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $fingerprint ) );
			self::assertSame(
				array(
					'ok'             => false,
					'code'           => 'repository_identity_changed',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => array(
						'reason'             => 'repository_identity_changed',
						'detail'             => null,
						'http_status'        => null,
						'retry_after'        => null,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => null,
					),
				),
				$acquire_mismatch
			);

			// Unrelated malformed repository ID and HTTP 500 remain operation_failed.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => null ) ) );
			$malformed                       = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame( 'operation_failed', $malformed['code'] );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 500, null ) );
			$server_error                    = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame( 'operation_failed', $server_error['code'] );
		}

		public function test_native_check_surfaces_repository_identity_changed_from_github_id_mismatch(): void {
			require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';
			$binding       = $this->binding();
			$configuration = array(
				'installed_directory'        => dirname( __DIR__, 2 ) . '/.workspaces/absent-target',
				'headers'                    => array(
					'Author'      => 'Test',
					'Description' => 'Test',
					'Name'        => 'Repository',
					'PluginURI'   => 'https://github.com/owner/repository',
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.8',
					'UpdateURI'   => 'https://github.com/owner/repository',
					'Version'     => '1.0.0',
				),
				'installed_package_identity' => 'repository/repository.php',
				'policy'                     => 'automatic',
				'target_type'                => 'plugin',
				'update_uri'                 => 'https://github.com/owner/repository',
			);
			$updater       = GitHubReleaseSource::register_from_configuration(
				$configuration,
				$binding,
				null,
				new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 ),
				archive_policy: array(
					'archive_root'   => 'repository',
					'theme_template' => '',
				),
				selected_runtime_state: null,
				native_discovery_reuse: false
			);
			self::assertNotNull( $updater );

			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $this->release( 7, 'v2.0.0' ) ) ),
				$this->response( 200, array( 'id' => 100 ) ),
			);

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => 'https://github.com/owner/repository',
					),
					'repository/repository.php',
					array()
				)
			);

			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_started_v1', $events[0][0] );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame( 'failed', $events[1][1]['status'] );
			self::assertSame( 'repository_identity_changed', $events[1][1]['reason'] );
			self::assertSame( 'repository_identity_changed', $events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );
			self::assertSame( 'repository_identity_changed', $updater->status()['candidate_validation_code'] );
		}

		public function test_native_check_emits_multi_rejection_reasons_from_github_release_service_without_details(): void {
			require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';
			$binding       = $this->binding();
			$configuration = array(
				'installed_directory'        => dirname( __DIR__, 2 ) . '/.workspaces/absent-target',
				'headers'                    => array(
					'Author'      => 'Test',
					'Description' => 'Test',
					'Name'        => 'Repository',
					'PluginURI'   => 'https://github.com/owner/repository',
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.8',
					'UpdateURI'   => 'https://github.com/owner/repository',
					'Version'     => '1.0.0',
				),
				'installed_package_identity' => 'repository/repository.php',
				'policy'                     => 'automatic',
				'target_type'                => 'plugin',
				'update_uri'                 => 'https://github.com/owner/repository',
			);
			$updater       = GitHubReleaseSource::register_from_configuration(
				$configuration,
				$binding,
				null,
				new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 ),
				archive_policy: array(
					'archive_root'   => 'repository',
					'theme_template' => '',
				),
				selected_runtime_state: null,
				native_discovery_reuse: false
			);
			self::assertNotNull( $updater );

			$oversized_release           = $this->release( 9, 'v3.0.0' );
			$oversized_release['assets'] = array(
				array(
					'id'    => 91,
					'name'  => 'repository.zip',
					'size'  => 99999999,
					'state' => 'starter',
				),
			);
			$no_zip_release              = $this->release( 7, 'v2.0.0' );
			$no_zip_release['assets']    = array();

			// 1. Multi-rejection from real ReleaseCustodyService wrapping GitHubReleaseSource captures only closed reason codes from the newest candidate.
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $oversized_release, $no_zip_release ) ),
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $oversized_release ),
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $no_zip_release ),
			);

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => 'https://github.com/owner/repository',
					),
					'repository/repository.php',
					array()
				)
			);

			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame(
				array(
					'check_id',
					'status',
					'reason',
					'relationship',
					'installed_version',
					'candidate_version',
					'offered_version',
					'candidate_validation_code',
					'rejections',
					'fault',
				),
				array_keys( $events[1][1] )
			);
			self::assertSame( 'rejected', $events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $events[1][1]['reason'] );
			self::assertSame( '3.0.0', $events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $events[1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large', 'asset_not_uploaded', 'digest_missing' ), $events[1][1]['rejections'] );
			self::assertNull( $events[1][1]['fault'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );

			// 2. When the newest candidate disappears (HTTP 404 release_unavailable), older 2.0.0 reasons must not leak.
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $oversized_release, $no_zip_release ) ),
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 404, array( 'message' => 'Not Found' ) ),
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $no_zip_release ),
			);

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => 'https://github.com/owner/repository',
					),
					'repository/repository.php',
					array()
				)
			);

			$unavailable_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $unavailable_events );
			self::assertSame( 'rejected', $unavailable_events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $unavailable_events[1][1]['reason'] );
			self::assertSame( '3.0.0', $unavailable_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $unavailable_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $unavailable_events[1], 2 ) );

			// 3. When an older release is valid and offered, the earlier rejected candidate's reasons are cleared.
			$valid_older = $this->release( 7, 'v2.0.0' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $oversized_release, $valid_older ) ),
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $oversized_release ),
				...$this->inspection_responses( 7, 'v2.0.0' ),
			);

			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://github.com/owner/repository',
				),
				'repository/repository.php',
				array()
			);
			self::assertIsArray( $offer );
			self::assertSame( '2.0.0', $offer['version'] );

			$offer_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $offer_events );
			self::assertSame( 'succeeded', $offer_events[1][1]['status'] );
			self::assertSame( 'update_available', $offer_events[1][1]['reason'] );
			self::assertSame( array(), array_slice( $offer_events[1], 2 ) );
		}

		public function test_mutable_release_remains_manual_only_and_prerelease_theme_is_bound(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding( 'prerelease', 'theme' ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses(
				7,
				'v2.0.0-beta.1',
				true,
				false
			);

			$facts = $adapter->inspect( '7' )->to_array();

			self::assertSame( 'theme', $facts['target_type'] );
			self::assertTrue( $facts['prerelease'] );
			self::assertFalse( $facts['assurance_facts']['publication_immutable'] );
			self::assertFalse( $facts['assurance_facts']['provenance_verified'] );
			self::assertTrue( $facts['assurance_facts']['trusted_digest_source'] );
		}

		public function test_inspection_preserves_uppercase_zip_suffix_identity(): void {
			$release                      = $this->release( 7, 'v1.2.3', false, true );
			$release['assets'][0]['name'] = 'Repository.ZIP';
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
			);

			$facts = ( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7' )->to_array();

			self::assertSame( 'Repository.ZIP', $facts['artifact_filename'] );
		}

		public function test_inspection_accepts_native_integer_identity_and_size_boundaries(): void {
			$identity                     = PHP_INT_MAX;
			$release                      = $this->release( $identity, 'v1.2.3', false, true );
			$release['assets'][0]['id']   = $identity;
			$release['assets'][0]['size'] = 52_428_800;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => $identity ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
			);

			$facts = ( GitHubReleaseSource::create_adapter(
				$this->binding( 'stable', 'plugin', (string) $identity )
			) )->inspect( (string) $identity )->to_array();

			self::assertSame( (string) $identity, $facts['repository_identity'] );
			self::assertSame( (string) $identity, $facts['release_identity'] );
			self::assertSame( (string) $identity, $facts['artifact_identity'] );
			self::assertSame( 52_428_800, $facts['artifact_size'] );
		}

		public function test_custom_binding_accepts_its_exact_larger_asset_metadata(): void {
			$limit                        = 52_428_800 + 1;
			$release                      = $this->release( 7, 'v1.2.3' );
			$release['assets'][0]['size'] = $limit;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
			);
			self::assertSame( $limit, ( GitHubReleaseSource::create_adapter( $this->binding( maximum_artifact_bytes: $limit ) ) )->inspect( '7' )->to_array()['artifact_size'] );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_inspection_provider' )]
		public function test_inspection_rejects_changed_or_ambiguous_identity(
			string $failure,
			callable $mutate
		): void {
			$release    = $this->release( 7, 'v1.2.3', false, true );
			$repository = array( 'id' => 99 );
			$commit     = array( 'sha' => str_repeat( 'a', 40 ) );
			$mutate( $repository, $release, $commit );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, $repository ),
				$this->response( 200, $release ),
				$this->raw_response( 200, $commit['sha'] ),
			);

			try {
				( GitHubReleaseSource::create_adapter( $this->binding() ) )->inspect( '7', 'v1.2.3' );
				self::fail( 'Invalid provider metadata must not produce a usable descriptor.' );
			} catch ( ReleaseFailure $exception ) {
				$expected_code = match ( true ) {
					'repository identity changed' === $failure => 'repository_identity_changed',
					str_contains( $failure, 'repository identity' ) || str_contains( $failure, 'commit identity' ) => 'operation_failed',
					default => 'package_incompatible',
				};
				self::assertSame( $expected_code, $exception->release_code );
			}
		}

		/** @return iterable<string,array{0:string,1:callable}> */
		public static function invalid_inspection_provider(): iterable {
			yield 'repository transfer' => array(
				'repository identity changed',
				static function ( array &$repository ): void {
					$repository['id'] = 100;
				},
			);
			yield 'quoted repository identity' => array(
				'repository identity malformed',
				static function ( array &$repository ): void {
					$repository['id'] = '99';
				},
			);
			yield 'release changed' => array(
				'release identity is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['id'] = 9;
				},
			);
			yield 'quoted release identity' => array(
				'release identity is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['id'] = '7';
				},
			);
			yield 'floating release identity' => array(
				'release identity is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['id'] = 7.0;
				},
			);
			yield 'zero release identity' => array(
				'release identity is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['id'] = 0;
				},
			);
			yield 'negative release identity' => array(
				'release identity is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['id'] = -7;
				},
			);
			yield 'wrong release page' => array(
				'release contract is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['html_url'] = 'https://github.com/other/repository/releases/tag/v1.2.3';
				},
			);
			yield 'changed tag' => array(
				'release contract is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['tag_name'] = 'v1.2.4';
				},
			);
			yield 'ambiguous zip' => array(
				'exactly one uploaded ZIP',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][] = $release['assets'][0];
				},
			);
			yield 'missing digest' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['digest'] = null;
				},
			);
			yield 'quoted artifact identity' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['id'] = '8';
				},
			);
			yield 'floating artifact identity' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['id'] = 8.0;
				},
			);
			yield 'zero artifact identity' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['id'] = 0;
				},
			);
			yield 'negative artifact identity' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['id'] = -8;
				},
			);
			yield 'quoted artifact size' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['size'] = '8';
				},
			);
			yield 'floating artifact size' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['size'] = 8.0;
				},
			);
			yield 'zero artifact size' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['size'] = 0;
				},
			);
			yield 'negative artifact size' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['size'] = -8;
				},
			);
			yield 'oversized artifact' => array(
				'ZIP artifact is invalid',
				static function ( array &$repository, array &$release ): void {
					unset( $repository );
					$release['assets'][0]['size'] = 52_428_800 + 1;
				},
			);
			yield 'changed commit' => array(
				'commit identity is invalid',
				static function ( array &$repository, array &$release, array &$commit ): void {
					unset( $repository, $release );
					$commit['sha'] = 'short';
				},
			);
		}

		public function test_private_credential_is_stripped_on_asset_redirect_and_custody_transfers_once(): void {
			$calls   = 0;
			$adapter = GitHubReleaseSource::create_adapter(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token';
					}
				)
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			self::assertSame( 1, $calls );
			self::assertCount( 3, $GLOBALS['ran_github_requests'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response(
					302,
					null,
					array( 'location' => 'https://release-assets.githubusercontent.com/file' )
				),
				$this->response( 200, null, array(), 'zip-data' ),
			);

			$artifact = $adapter->acquire( $descriptor );
			self::assertInstanceOf( TemporaryArtifact::class, $artifact );

			self::assertSame( 2, $calls );
			self::assertCount( 6, $GLOBALS['ran_github_requests'] );
			self::assertSame(
				'Bearer private-token',
				$GLOBALS['ran_github_requests'][4][1]['headers']['Authorization']
			);
			self::assertArrayNotHasKey(
				'Authorization',
				$GLOBALS['ran_github_requests'][5][1]['headers']
			);
			self::assertTrue( $GLOBALS['ran_github_requests'][5][1]['stream'] );
			self::assertSame(
				52_428_800 + 1,
				$GLOBALS['ran_github_requests'][5][1]['limit_response_size']
			);
			self::assertSame( 'zip-data', $artifact->inspect( 'file_get_contents' ) );
			$path = $artifact->inspect( static fn ( string $path ): string => $path );
			self::assertFileExists( $path );
			unset( $artifact );
			self::assertFileDoesNotExist( $path );
		}

		public function test_prospective_inspection_keeps_release_and_descriptor_facts_then_discards(): void {
			$calls   = 0;
			$archive = $this->prospective_archive(
				"<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\n"
				. "Requires PHP: 8.2\nRequires at least: 6.8\n*/"
			);
			$service = $this->service(
				$this->binding(),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token';
					}
				)
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses(
				7,
				'v1.2.3',
				$archive
			);

			$facts = $service->inspect_prospective( release_identity: '7', expected_tag: 'v1.2.3' )->to_array();

			self::assertSame( '7', $facts['release_identity'] );
			self::assertSame( 'v1.2.3', $facts['tag'] );
			self::assertSame( '1.2.3', $facts['version'] );
			self::assertSame( 'repository', $facts['package_root'] );
			self::assertSame( 'repository.php', $facts['main_file'] );
			self::assertArrayHasKey( 'fingerprint', $facts );
			self::assertSame( 1, $calls );
			self::assertCount( 4, $GLOBALS['ran_github_requests'] );
			$this->assert_all_temporary_paths_absent();
		}

		public function test_private_theme_prospective_flow_resolves_once_per_chain_and_discards(): void {
			$calls   = 0;
			$service = $this->service(
				$this->binding( 'stable', 'theme' ),
				new GitHubCredentialResolver(
					static function () use ( &$calls ): string {
						++$calls;
						return 'private-token';
					}
				)
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( $this->release( 7, 'v1.2.3' ) ) ),
			);
			$candidate                       = $service->list_releases()['candidates'][0];
			self::assertSame( 1, $calls );
			self::assertSame( '7', $candidate['release_identity'] );

			$archive = $this->prospective_theme_archive(
				"/*\nTheme Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\n"
				. "Requires PHP: 8.2\nRequires at least: 6.8\n*/"
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses(
				7,
				'v1.2.3',
				$archive
			);

			$facts = $service->inspect_prospective(
				$candidate['release_identity'],
				$candidate['tag']
			)->to_array();

			self::assertSame( 2, $calls );
			self::assertSame( 'theme', $facts['target_type'] );
			self::assertSame( 'repository', $facts['package_root'] );
			self::assertSame( 'style.css', $facts['main_file'] );
			foreach ( $GLOBALS['ran_github_requests'] as $request ) {
				self::assertSame( 'Bearer private-token', $request[1]['headers']['Authorization'] );
			}
			$this->assert_all_temporary_paths_absent();
		}

		public function test_public_plugin_prospective_flow_sends_no_authorization(): void {
			$archive = $this->prospective_archive(
				"<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\n"
				. "Requires PHP: 8.2\nRequires at least: 6.8\n*/"
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );

			$inspection = $this->service( $this->binding() )->inspect_prospective( '7', 'v1.2.3' );

			self::assertSame( 'plugin', $inspection->to_array()['target_type'] );
			foreach ( $GLOBALS['ran_github_requests'] as $request ) {
				self::assertArrayNotHasKey( 'Authorization', $request[1]['headers'] );
			}
			$this->assert_all_temporary_paths_absent();
		}

		public function test_prospective_inspection_rejects_archive_and_still_discards(): void {
			$archive = $this->prospective_archive(
				"<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\n*/",
				array(
					'repository/other.php' => "<?php\n/*\nPlugin Name: Other\nVersion: 1.2.3\n"
						. "Update URI: https://github.com/owner/repository\n*/",
				)
			);
			$service = $this->service( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses(
				7,
				'v1.2.3',
				$archive
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$service->inspect_prospective( '7', 'v1.2.3' );
			} finally {
				$this->assert_all_temporary_paths_absent();
			}
		}

		/** @return list<array{string}> */
		public static function prospective_package_type_provider(): array {
			return array( array( 'plugin' ), array( 'theme' ) );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'prospective_package_type_provider' )]
		public function test_prospective_acquisition_repeats_proof_and_retains_public_custody( string $package_type ): void {
			$calls   = 0;
			$token   = 'inspection-token';
			$header  = ( 'plugin' === $package_type ? 'Plugin Name: Repository' : 'Theme Name: Repository' )
				. "\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n";
			$archive = 'plugin' === $package_type
				? $this->prospective_archive( "<?php\n/*\n" . $header . '*/' )
				: $this->prospective_theme_archive( $header );
			$source  = $this->prospective_source(
				static function () use ( &$calls, &$token ): string {
					++$calls;
					return $token;
				},
				$package_type
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame( 'release_inspected', $inspection['code'] );
			self::assertSame( 'complete', $inspection['cleanup_status'] );
			$this->assert_all_temporary_paths_absent();
			$inspected_path = $GLOBALS['ran_github_temp_paths'][0];
			$token          = 'acquisition-token';
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$owned                           = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertTrue( $owned['ok'] );
			self::assertSame( 'release_acquired', $owned['code'] );
			self::assertSame( 'retained', $owned['cleanup_status'] );
			self::assertSame( $inspection['value'], $owned['value']['inspection'] );
			self::assertSame( 2, $calls );
			self::assertCount( 8, $GLOBALS['ran_github_requests'] );
			foreach ( $GLOBALS['ran_github_requests'] as $index => $request ) {
				self::assertSame( 'Bearer ' . ( $index < 4 ? 'inspection-token' : 'acquisition-token' ), $request[1]['headers']['Authorization'] );
			}
			$artifact = $owned['value']['artifact'];
			$path     = $artifact->inspect( static fn ( string $path ): string => $path );
			self::assertNotSame( $inspected_path, $path );
			self::assertSame(
				$archive,
				$artifact->inspect(
					static function ( string $path ): string {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes inside the public artifact custody callback.
						$bytes = file_get_contents( $path );
						self::assertIsString( $bytes );
						return $bytes;
					}
				)
			);
			unset( $source, $owned );
			self::assertFileExists( $path );
			self::assertTrue( $artifact->discard() );
			self::assertTrue( $artifact->discard() );
			try {
				$artifact->inspect( static fn ( string $path ): string => $path );
				self::fail( 'A discarded public artifact was accepted.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 1001, $failure->getCode() );
			}
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_acquisition_rejects_malformed_fingerprint_before_credential_or_http(): void {
			$calls    = 0;
			$source   = $this->prospective_source(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);
			$rejected = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', 'v1:' . str_repeat( '0', 64 ) ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'invalid_release', $rejected['code'] );
			self::assertSame( 'not_applicable', $rejected['cleanup_status'] );
			self::assertSame( 0, $calls );
			self::assertSame( array(), $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_acquisition_discards_a_changed_archive_proof(): void {
			$calls   = 0;
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$initial = $this->prospective_archive( $header );
			$changed = $this->prospective_archive( $header, array( 'repository/payload.php' => '<?php return true;' ) );
			$source  = $this->prospective_source(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $initial );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $changed );
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'release_changed', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertNull( $rejected['value'] );
			self::assertSame( 2, $calls );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_acquisition_discards_changed_release_facts(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$source  = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			$responses    = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$responses[2] = $this->raw_response( 200, str_repeat( 'b', 40 ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $responses;
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'release_changed', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertNull( $rejected['value'] );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_acquisition_discards_a_changed_hostile_archive(): void {
			$header  = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
			$initial = $this->prospective_archive( $header );
			$hostile = $this->prospective_archive( $header, array( 'repository/other.php' => str_replace( 'Repository', 'Other', $header ) ) );
			$source  = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $initial );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $hostile );
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'package_incompatible', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertNull( $rejected['value'] );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_inspection_fingerprint_binds_runtime_package_and_public_reacquisition(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$source  = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			$facts = $inspection['value'];
			unset( $facts['fingerprint'] );
			$changed_runtime = ProspectiveReleaseInspection::create( array_replace( $facts, array( 'php_runtime_version' => '8.3' ) ) );
			$changed_root    = ProspectiveReleaseInspection::create( array_replace( $facts, array( 'package_root' => 'renamed' ) ) );
			self::assertNotSame( $inspection['value']['fingerprint'], $changed_runtime->fingerprint_value() );
			self::assertNotSame( $inspection['value']['fingerprint'], $changed_root->fingerprint_value() );
			$changed_main = ProspectiveReleaseInspection::create( array_replace( $facts, array( 'main_file' => 'other.php' ) ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$rejected                        = $this->prospective_operation( $source, 'acquire', array( '7', 'v1.2.3', $changed_main->fingerprint_value() ) );
			self::assertFalse( $rejected['ok'] );
			self::assertSame( 'release_changed', $rejected['code'] );
			self::assertSame( 'complete', $rejected['cleanup_status'] );
			self::assertCount( 8, $GLOBALS['ran_github_requests'] );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_prospective_inspection_uses_exact_keys_and_immutable_public_facts(): void {
			$archive = $this->prospective_archive( "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/" );
			$source  = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$inspection                      = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $inspection['ok'] );
			$facts = $inspection['value'];
			unset( $facts['fingerprint'] );
			$model = ProspectiveReleaseInspection::create( $facts );
			self::assertSame( '7', $model->to_array()['release_identity'] );
			self::assertSame( 'v1.2.3', $model->to_array()['tag'] );
			$copy                     = $model->to_array();
			$copy['release_identity'] = 'changed';
			self::assertSame( '7', $model->to_array()['release_identity'] );
			try {
				ProspectiveReleaseInspection::create( array_merge( $facts, array( 'unexpected' => true ) ) );
				self::fail( 'Unknown prospective facts must fail closed.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
			$calls          = 0;
			$private_source = $this->prospective_source(
				static function () use ( &$calls ): string {
					++$calls;
					return 'private-token';
				}
			);
			$requests       = count( $GLOBALS['ran_github_requests'] );
			$rejected       = $this->prospective_operation( $private_source, 'acquire', array( 'release:opaque', 'v1.2.3', $inspection['value']['fingerprint'] ) );
			self::assertSame( 'invalid_release', $rejected['code'] );
			self::assertSame( 0, $calls );
			self::assertCount( $requests, $GLOBALS['ran_github_requests'] );
			$this->assert_all_temporary_paths_absent();
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'unsafe_redirect_provider' )]
		public function test_unsafe_expired_and_excess_redirects_fail_closed( string $location ): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 302, null, array( 'location' => $location ) ),
			);

			$this->expectException( RuntimeException::class );
			try {
				$adapter->acquire( $descriptor );
			} finally {
				$this->assert_all_temporary_paths_absent();
			}
		}

		/** @return iterable<string,array{0:string}> */
		public static function unsafe_redirect_provider(): iterable {
			yield 'external host' => array( 'https://example.invalid/file' );
			yield 'userinfo' => array( 'https://user@release-assets.githubusercontent.com/file' );
			yield 'ip host' => array( 'https://127.0.0.1/file' );
			yield 'fragment' => array( 'https://release-assets.githubusercontent.com/file#fragment' );
			yield 'expired epoch' => array(
				'https://release-assets.githubusercontent.com/file?expires=1',
			);
			yield 'duplicate expiry' => array(
				'https://release-assets.githubusercontent.com/file?expires=4102444800&expires=4102444801',
			);
			yield 'mixed expiry families' => array(
				'https://release-assets.githubusercontent.com/file?expires=4102444800&se=2099-01-01T00:00:00Z',
			);
			yield 'invalid Azure calendar date' => array(
				'https://release-assets.githubusercontent.com/file?se=2099-02-30T00:00:00Z',
			);
			yield 'invalid AWS calendar date' => array(
				'https://release-assets.githubusercontent.com/file?X-Amz-Date=20990230T000000Z&X-Amz-Expires=60',
			);
		}

		public function test_second_redirect_and_downloaded_digest_mismatch_clean_owned_file(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response(
					302,
					null,
					array( 'location' => 'https://release-assets.githubusercontent.com/one' )
				),
				$this->response(
					302,
					null,
					array( 'location' => 'https://objects.githubusercontent.com/two' )
				),
			);

			try {
				$adapter->acquire( $descriptor );
				self::fail( 'A second redirect must fail.' );
			} catch ( RuntimeException ) {
				$this->assert_all_temporary_paths_absent();
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, null, array(), 'changed!' ),
			);
			try {
				$adapter->acquire( $descriptor );
				self::fail( 'Changed downloaded bytes must fail.' );
			} catch ( RuntimeException ) {
				$this->assert_all_temporary_paths_absent();
			}
		}

		public function test_stream_redirect_fails_closed_when_stream_target_cannot_be_reset(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response(
					302,
					null,
					array( 'location' => 'https://release-assets.githubusercontent.com/one' )
				),
				$this->response( 200, null, array(), 'zip-data' ),
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture callback removes the stream target before redirect reset.
			$GLOBALS['ran_github_request_callback'] = static function ( string $url, array $args ): void {
				unset( $url );
				if ( isset( $args['filename'] ) && is_string( $args['filename'] ) && file_exists( $args['filename'] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the owned temp file during the 302 response so reset_stream_target() must fail closed.
					unlink( $args['filename'] );
				}
			};
			try {
				$adapter->acquire( $descriptor );
				self::fail( 'An unresettable stream target must fail closed during redirect handling.' );
			} catch ( ReleaseFailure $error ) {
				self::assertSame( 'operation_failed', $error->release_code );
				$this->assert_all_temporary_paths_absent();
			} finally {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset controlled shared provider fixture callback.
				$GLOBALS['ran_github_request_callback'] = null;
			}
		}

		public function test_prospective_proof_reports_operation_failed_when_zip_extension_is_unavailable(): void {
			$archive                        = $this->prospective_archive(
				"<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\n*/"
			);
			$release                        = $this->release( 7, 'v1.2.3' );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $archive );
			$release['assets'][0]['size']   = strlen( $archive );
			$script                         = tempnam( sys_get_temp_dir(), 'ran-github-nozip-' );
			$payload                        = tempnam( sys_get_temp_dir(), 'ran-github-nozip-data-' );
			self::assertIsString( $script );
			self::assertIsString( $payload );
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize binary archive bytes into an isolated subprocess fixture without altering bytes.
				$encoded = json_encode(
					array(
						'bootstrap' => dirname( __DIR__ ) . '/bootstrap.php',
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Preserve exact binary ZIP fixture bytes across JSON serialization to the isolated subprocess.
						'archive'   => base64_encode( $archive ),
						'release'   => $release,
						'binding'   => $this->service_configuration( $this->binding() ),
					),
					JSON_THROW_ON_ERROR
				);
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture data.
				file_put_contents( $payload, $encoded );
				$code = <<<'PHP'
<?php
declare(strict_types=1);
namespace RAN\WPReleaseUpdater\V1\Archive {
	function class_exists( string $class, bool $autoload = true ): bool {
		return '\\ZipArchive' === $class || 'ZipArchive' === $class ? false : \class_exists( $class, $autoload );
	}
}
namespace {
	$data = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
	require $data['bootstrap'];
	$GLOBALS['ran_nozip_responses'] = array(
		array( 'body' => json_encode( array( 'id' => 99 ), JSON_THROW_ON_ERROR ), 'headers' => array(), 'response' => array( 'code' => 200 ) ),
		array( 'body' => json_encode( $data['release'], JSON_THROW_ON_ERROR ), 'headers' => array(), 'response' => array( 'code' => 200 ) ),
		array( 'body' => str_repeat( 'a', 40 ), 'headers' => array(), 'response' => array( 'code' => 200 ) ),
		array( 'body' => '', 'headers' => array(), 'response' => array( 'code' => 200 ), 'file' => base64_decode( $data['archive'], true ) ),
	);
	function is_wp_error( mixed $value ): bool { unset( $value ); return false; }
	function get_temp_dir(): string { return realpath( sys_get_temp_dir() ) . DIRECTORY_SEPARATOR; }
	function wp_tempnam( string $filename = '' ): string { unset( $filename ); return (string) tempnam( get_temp_dir(), 'ran-nozip-' ); }
	function wp_safe_remote_get( string $url, array $args ): array {
		unset( $url );
		$response = array_shift( $GLOBALS['ran_nozip_responses'] );
		if ( isset( $args['filename'], $response['file'] ) ) {
			file_put_contents( $args['filename'], $response['file'] );
			chmod( $args['filename'], 0600 );
		}
		return $response;
	}
	function wp_remote_retrieve_response_code( array $response ): int { return $response['response']['code']; }
	function wp_remote_retrieve_header( array $response, string $name ): string { unset( $response, $name ); return ''; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	$service = \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::create_service( $data['binding'], null, static fn (): ?string => null );
	try {
		$service->inspect_prospective( '7', 'v1.2.3' );
		echo json_encode( array( 'thrown' => false ) );
	} catch ( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure $failure ) {
		echo json_encode( array( 'thrown' => true, 'code' => $failure->release_code ) );
	}
}
PHP;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
				file_put_contents( $script, $code );
				$output = array();
				$status = 0;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated subprocess simulating missing ZipArchive extension.
				exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $payload ), $output, $status );
				self::assertSame( 0, $status, implode( "\n", $output ) );
				$result = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
				self::assertTrue( $result['thrown'] ?? false );
				self::assertSame( 'operation_failed', $result['code'] ?? null );
			} finally {
				foreach ( array( $script, $payload ) as $cleanup ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown.
					@unlink( $cleanup );
				}
			}
		}

		public function test_acquisition_rate_limit_is_distinct_and_cleans_owned_file(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 429, null, array( 'retry-after' => '30' ) ),
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$adapter->acquire( $descriptor );
			} finally {
				$this->assert_all_temporary_paths_absent();
			}
		}

		public function test_acquisition_asset_not_found_is_generic_and_cleans_owned_file(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 404, null ),
			);

			try {
				$adapter->acquire( $descriptor );
				self::fail( 'A missing release asset must fail.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'release_unavailable', $exception->release_code );
				$this->assert_all_temporary_paths_absent();
			}

			self::assertSame(
				array(
					'https://api.github.com/repos/owner/repository',
					'https://api.github.com/repos/owner/repository/releases/assets/8',
				),
				array_slice( array_column( $GLOBALS['ran_github_requests'], 0 ), 3 )
			);
		}

		public function test_oversized_stream_is_rejected_and_cleaned_before_digesting(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			$oversized                       = $this->response( 200, null );
			$oversized['file_size']          = 52_428_800 + 1;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$oversized,
			);

			$this->expectException( ReleaseFailure::class );
			try {
				$adapter->acquire( $descriptor );
			} finally {
				$this->assert_all_temporary_paths_absent();
			}
		}

		public function test_custom_limit_bounds_the_download_and_rejects_an_over_custom_actual_size(): void {
			$limit   = 83886080;
			$adapter = GitHubReleaseSource::create_adapter( $this->binding( maximum_artifact_bytes: $limit ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			$oversized                       = $this->response( 200, null );
			$oversized['file_size']          = $limit + 1;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $oversized );
			try {
				$adapter->acquire( $descriptor );
				self::fail( 'An over-custom downloaded size was accepted.' );
			} catch ( ReleaseFailure $exception ) {
				self::assertSame( 'package_incompatible', $exception->release_code );
				self::assertSame( $limit + 1, $GLOBALS['ran_github_requests'][4][1]['limit_response_size'] );
			} finally {
				$this->assert_all_temporary_paths_absent(); }
		}

		public function test_maximum_integer_limit_does_not_overflow_the_download_response_limit(): void {
			$service = $this->service( $this->binding( maximum_artifact_bytes: PHP_INT_MAX ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array() ) );
			$service->list_releases();
			self::assertSame( 1048577, $GLOBALS['ran_github_requests'][0][1]['limit_response_size'] );
			// The artifact request is the only request sized from the target limit; invoke its private boundary through acquisition setup below.
			$adapter = GitHubReleaseSource::create_adapter( $this->binding( maximum_artifact_bytes: PHP_INT_MAX ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 500, null ) );
			try {
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The deliberately failing acquisition only sets up the subsequent request-limit observation.
				$adapter->acquire( $descriptor ); } catch ( RuntimeException ) {
				}
				self::assertSame( PHP_INT_MAX, $GLOBALS['ran_github_requests'][5][1]['limit_response_size'] );
		}

		public function test_temporary_artifact_rejects_replacement_and_never_deletes_unowned_bytes(): void {
			$adapter = GitHubReleaseSource::create_adapter( $this->binding() );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = $this->inspection_responses( 7, 'v1.2.3' );
			$descriptor                      = $adapter->inspect( '7' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, null, array(), 'zip-data' ),
			);
			$artifact                        = $adapter->acquire( $descriptor );
			$path                            = $artifact->inspect( static fn ( string $path ): string => $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for provider response and archive fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $path, 'replacement' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
			chmod( $path, 0600 );

			self::assertFalse( $artifact->discard() );
			unset( $artifact );
			self::assertFileExists( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for provider response and archive fixtures without requiring WordPress filesystem initialization.
			self::assertSame( 'replacement', file_get_contents( $path ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			self::assertTrue( unlink( $path ) );
		}

		/** @return array<string,array{string}> */
		public static function rejection_reason_provider(): array {
			$cases = array();
			foreach ( array_keys( \RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection::REASONS ) as $reason ) {
				$cases[ $reason ] = array( $reason );
			}
			return $cases;
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		#[\PHPUnit\Framework\Attributes\DataProvider( 'rejection_reason_provider' )]
		public function test_public_inspection_reports_each_exact_rejection_reason( string $name ): void {
			$case   = $this->rejection_case( $name );
			$source = $this->prospective_source( null, $case['type'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $case['responses'];
			$result                          = $this->prospective_operation( $source, 'inspect', array( '7', $case['expected'] ) );
			self::assertFalse( $result['ok'] );
			self::assertSame( 'package_incompatible', $result['code'] );
			self::assertNull( $result['value'] );
			self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status', 'rejections', 'fault' ), array_keys( $result ) );
			self::assertSame(
				array(
					array(
						'reason' => $name,
						'detail' => $case['detail'],
					),
				),
				$result['rejections']
			);
			self::assertSame( $case['downloaded'] ? 'complete' : 'not_applicable', $result['cleanup_status'] );
			if ( $case['downloaded'] ) {
				$this->assert_all_temporary_paths_absent();
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_theme_inspection_reports_package_type_mismatch_for_plugin_zip_with_plain_style_css(): void {
			$archive = $this->prospective_archive(
				$this->rejection_header(),
				array( 'repository/style.css' => "/* Plain plugin styles */\nbody { color: #111; }\n" )
			);
			$source  = $this->prospective_source( null, 'theme' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertFalse( $result['ok'] );
			self::assertSame( 'package_incompatible', $result['code'] );
			self::assertNull( $result['value'] );
			self::assertSame( 'complete', $result['cleanup_status'] );
			self::assertSame(
				array(
					array(
						'reason' => 'package_type_mismatch',
						'detail' => null,
					),
				),
				$result['rejections']
			);
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_inspection_and_acquisition_report_all_independent_header_rejections_in_check_order(): void {
			$header   = "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.0\n"
				. "Update URI: https://github.com/owner/other\nRequires PHP: 9.0\nRequires at least: 7.9\n*/";
			$archive  = $this->prospective_archive( $header );
			$source   = $this->prospective_source( null, 'plugin' );
			$expected = array(
				array(
					'reason' => 'header_update_uri_mismatch',
					'detail' => 'https://github.com/owner/other',
				),
				array(
					'reason' => 'header_version_mismatch',
					'detail' => 'found 1.2.0, expected 1.2.3',
				),
				array(
					'reason' => 'header_requires_php_unmet',
					'detail' => '9.0',
				),
				array(
					'reason' => 'header_requires_wp_unmet',
					'detail' => '7.9',
				),
			);

			foreach ( array(
				array( 'inspect', array( '7', 'v1.2.3' ) ),
				array( 'acquire', array( '7', 'v1.2.3', null ) ),
			) as [$operation, $arguments] ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
				$result                          = $this->prospective_operation( $source, $operation, $arguments );
				self::assertFalse( $result['ok'], $operation );
				self::assertSame( 'package_incompatible', $result['code'], $operation );
				self::assertSame( 'complete', $result['cleanup_status'], $operation );
				self::assertSame( $expected, $result['rejections'], $operation );
				$this->assert_all_temporary_paths_absent();
			}

			// Hostile Update URI detail is dropped without dropping valid sibling header rejections.
			$hostile_archive = $this->prospective_archive(
				"<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.0\n"
				. "Update URI: https://user:pw@github.com/owner/other?token=abc\nRequires PHP: 9.0\nRequires at least: 7.9\n*/"
			);
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $hostile_archive );
			$screened                        = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			$expected[0]['detail']           = null;
			self::assertSame( $expected, $screened['rejections'] );
			$this->assert_all_temporary_paths_absent();
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_inspection_reports_all_independent_listing_asset_rejections_in_check_order(): void {
			$source = $this->prospective_source( null, 'plugin' );
			$cases  = array(
				'oversized + not uploaded + missing digest' => array(
					static function ( array $asset ): array {
						$asset['size']  = 52428801;
						$asset['state'] = 'starter';
						unset( $asset['digest'] );
						return $asset;
					},
					array(
						array(
							'reason' => 'asset_too_large',
							'detail' => '52428801 bytes, limit 52428800',
						),
						array(
							'reason' => 'asset_not_uploaded',
							'detail' => 'state starter',
						),
						array(
							'reason' => 'digest_missing',
							'detail' => null,
						),
					),
				),
				'oversized + missing digest' => array(
					static function ( array $asset ): array {
						$asset['size'] = 52428801;
						unset( $asset['digest'] );
						return $asset;
					},
					array(
						array(
							'reason' => 'asset_too_large',
							'detail' => '52428801 bytes, limit 52428800',
						),
						array(
							'reason' => 'digest_missing',
							'detail' => null,
						),
					),
				),
				'missing id + oversized + not uploaded + missing digest' => array(
					static function ( array $asset ): array {
						unset( $asset['id'], $asset['digest'] );
						$asset['size']  = 52428801;
						$asset['state'] = 'open';
						return $asset;
					},
					array(
						array(
							'reason' => 'asset_metadata_invalid',
							'detail' => null,
						),
						array(
							'reason' => 'asset_too_large',
							'detail' => '52428801 bytes, limit 52428800',
						),
						array(
							'reason' => 'asset_not_uploaded',
							'detail' => 'state open',
						),
						array(
							'reason' => 'digest_missing',
							'detail' => null,
						),
					),
				),
				'invalid size + not uploaded + missing digest' => array(
					static function ( array $asset ): array {
						$asset['size']  = 0;
						$asset['state'] = 'starter';
						unset( $asset['digest'] );
						return $asset;
					},
					array(
						array(
							'reason' => 'asset_metadata_invalid',
							'detail' => null,
						),
						array(
							'reason' => 'asset_not_uploaded',
							'detail' => 'state starter',
						),
						array(
							'reason' => 'digest_missing',
							'detail' => null,
						),
					),
				),
			);

			foreach ( $cases as $label => [$mutate_asset, $expected] ) {
				$release              = $this->release( 7, 'v1.2.3' );
				$release['assets'][0] = $mutate_asset( $release['assets'][0] );
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_requests'] = array();
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = array(
					$this->response( 200, array( 'id' => 99 ) ),
					$this->response( 200, $release ),
				);
				$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
				self::assertFalse( $result['ok'], $label );
				self::assertSame( 'package_incompatible', $result['code'], $label );
				self::assertSame( 'not_applicable', $result['cleanup_status'], $label );
				self::assertSame( $expected, $result['rejections'], $label );
				self::assertCount( 2, $GLOBALS['ran_github_requests'], $label );
				self::assertSame( array(), $GLOBALS['ran_github_temp_paths'], $label );
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_public_inspection_stops_at_blocking_failures_without_downstream_checks(): void {
			$source = $this->prospective_source( null, 'plugin' );

			// Draft release with broken asset metadata stops at release_draft.
			$draft                       = $this->release( 7, 'v1.2.3' );
			$draft['draft']              = true;
			$draft['assets'][0]['size']  = 52428801;
			$draft['assets'][0]['state'] = 'starter';
			unset( $draft['assets'][0]['digest'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $draft ),
			);
			$draft_result                    = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame(
				array(
					array(
						'reason' => 'release_draft',
						'detail' => null,
					),
				),
				$draft_result['rejections']
			);
			self::assertCount( 2, $GLOBALS['ran_github_requests'] );

			// Multiple ZIP assets with broken asset metadata stop at multiple_package_zips.
			$multi                       = $this->release( 7, 'v1.2.3' );
			$multi['assets'][0]['size']  = 52428801;
			$multi['assets'][0]['state'] = 'starter';
			unset( $multi['assets'][0]['digest'] );
			$multi['assets'][] = array_replace( $multi['assets'][0], array( 'name' => 'other.zip' ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $multi ),
			);
			$multi_result                    = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertSame(
				array(
					array(
						'reason' => 'multiple_package_zips',
						'detail' => '2 ZIP assets',
					),
				),
				$multi_result['rejections']
			);
			self::assertCount( 2, $GLOBALS['ran_github_requests'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_rejection_key_is_always_present_on_default_source(): void {
			$case   = $this->rejection_case( 'multiple_package_zips' );
			$source = $this->prospective_source();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $case['responses'];
			$result                          = $this->prospective_operation( $source, 'inspect', array( '7', $case['expected'] ) );
			self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status', 'rejections', 'fault' ), array_keys( $result ) );
			self::assertSame( 'package_incompatible', $result['code'] );
			self::assertIsArray( $result['rejections'] );
			self::assertSame( 'multiple_package_zips', $result['rejections'][0]['reason'] ?? null );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_opted_in_success_and_unrelated_failure_carry_a_null_rejection(): void {
			$archive = $this->prospective_archive( $this->rejection_header() );
			$source  = $this->prospective_source( null, 'plugin' );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = $this->prospective_inspection_responses( 7, 'v1.2.3', $archive );
			$ok                              = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertTrue( $ok['ok'] );
			self::assertNull( $ok['rejections'] );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 404, null ) );
			$missing                         = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
			self::assertFalse( $missing['ok'] );
			self::assertNotSame( 'package_incompatible', $missing['code'] );
			self::assertNull( $missing['rejections'] );
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_shared_failure_text_corpus_reaches_the_public_opted_in_source_only_when_safe(): void {
			$corpus  = \RAN\WPReleaseUpdater\V1\Tests\Contract\ReleaseRejectionSharedScreenerTest::corpus();
			$source  = $this->prospective_source( null, 'plugin' );
			$case    = $this->rejection_case( 'tag_not_version' );
			$reached = array(
				'hostile'     => 0,
				'strict_only' => 0,
				'benign'      => 0,
			);
			foreach ( array_keys( $reached ) as $group ) {
				foreach ( $corpus[ $group ] as $label => $value ) {
					if ( 1 !== preg_match( '//u', $value ) ) {
						// A JSON provider response cannot carry invalid UTF-8, so no tag can take this shape.
						unset( $corpus[ $group ][ $label ] );
						continue;
					}
					$responses = $case['responses'];
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
					$GLOBALS['ran_github_responses'] = array_replace( $responses, array( 1 => $this->response( 200, $this->release( 7, $value ) ) ) );
					$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
					self::assertFalse( $result['ok'], $group . ' ' . $label );
					self::assertIsArray( $result['rejections'], $group . ' ' . $label );
					self::assertCount( 1, $result['rejections'], $group . ' ' . $label );
					self::assertSame( 'tag_not_version', $result['rejections'][0]['reason'], $group . ' ' . $label );
					self::assertSame( 'benign' === $group ? rtrim( substr( $value, 0, 120 ) ) : null, $result['rejections'][0]['detail'], $group . ' ' . $label );
					++$reached[ $group ];
				}
			}
			self::assertSame( array_map( 'count', array_intersect_key( $corpus, $reached ) ), $reached );
			foreach ( array( 'authorisation hunter2', 'hunter2 authorisation', 'Authorisation: abc', 'hunter2 is the password' ) as $value ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
				$GLOBALS['ran_github_responses'] = array_replace( $case['responses'], array( 1 => $this->response( 200, $this->release( 7, $value ) ) ) );
				$result                          = $this->prospective_operation( $source, 'inspect', array( '7', 'v1.2.3' ) );
				self::assertSame( 'tag_not_version', $result['rejections'][0]['reason'] ?? null, $value );
				self::assertNull( $result['rejections'][0]['detail'], $value );
			}
		}

		private function rejection_header(): string {
			return "<?php\n/*\nPlugin Name: Repository\nVersion: 1.2.3\n"
				. "Update URI: https://github.com/owner/repository\nRequires PHP: 8.2\nRequires at least: 6.8\n*/";
		}

		/**
		 * @return array{type:string,expected:string,detail:?string,downloaded:bool,responses:list<array<string,mixed>>}
		 */
		private function rejection_case( string $name ): array {
			$type       = 'plugin';
			$tag        = 'v1.2.3';
			$expected   = 'v1.2.3';
			$detail     = null;
			$downloaded = true;
			$header     = $this->rejection_header();
			$extra      = array();
			$raw        = null;
			$release_at = static fn ( array $release ): array => $release;
			switch ( $name ) {
				case 'release_draft':
					$downloaded = false;
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'draft' => true ) );
					break;
				case 'tag_not_version':
					$downloaded = false;
					$tag        = 'nightly';
					$detail     = 'nightly';
					break;
				case 'tag_mismatch':
					$downloaded = false;
					$tag        = 'v1.2.4';
					$detail     = 'found v1.2.4, expected v1.2.3';
					break;
				case 'prerelease_not_allowed':
					$downloaded = false;
					$tag        = 'v1.2.3-beta.1';
					$expected   = 'v1.2.3-beta.1';
					$detail     = 'v1.2.3-beta.1';
					break;
				case 'no_package_zip':
					$downloaded = false;
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array() ) );
					break;
				case 'multiple_package_zips':
					$downloaded = false;
					$detail     = '2 ZIP assets';
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array( $r['assets'][0], array_replace( $r['assets'][0], array( 'name' => 'other.zip' ) ) ) ) );
					break;
				case 'asset_not_uploaded':
					$downloaded = false;
					$detail     = 'state starter';
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array( array_replace( $r['assets'][0], array( 'state' => 'starter' ) ) ) ) );
					break;
				case 'asset_metadata_invalid':
					$downloaded = false;
					$release_at = static function ( array $r ): array {
						unset( $r['assets'][0]['id'] );
						return $r;
					};
					break;
				case 'asset_too_large':
					$downloaded = false;
					$detail     = '52428801 bytes, limit 52428800';
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array( array_replace( $r['assets'][0], array( 'size' => 52428801 ) ) ) ) );
					break;
				case 'digest_missing':
					$downloaded = false;
					$release_at = static function ( array $r ): array {
						unset( $r['assets'][0]['digest'] );
						return $r;
					};
					break;
				case 'download_size_mismatch':
					$detail     = '{size}';
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array( array_replace( $r['assets'][0], array( 'size' => $r['assets'][0]['size'] + 1 ) ) ) ) );
					break;
				case 'download_digest_mismatch':
					$release_at = static fn ( array $r ): array => array_replace( $r, array( 'assets' => array( array_replace( $r['assets'][0], array( 'digest' => 'sha256:' . hash( 'sha256', 'other' ) ) ) ) ) );
					break;
				case 'archive_unreadable':
					$raw = 'this is not a ZIP archive';
					break;
				case 'archive_encrypted':
					$raw = $this->prospective_encrypted_archive( $header );
					break;
				case 'archive_entry_limit':
					for ( $index = 1; $index <= \RAN\WPReleaseUpdater\V1\Archive\ArchiveScanner::MAX_ENTRIES; ++$index ) {
						$extra[ 'repository/entry-' . $index ] = '';
					}
					break;
				case 'archive_path_unsafe':
					$extra  = array( 'repository/../evil.php' => '<?php' );
					$detail = 'path_dot_segment';
					break;
				case 'archive_path_duplicate':
					$extra = array(
						'repository/Same.php' => '<?php',
						'repository/same.php' => '<?php',
					);
					break;
				case 'archive_root_mismatch':
					$extra  = array( 'other/readme.txt' => 'x' );
					$detail = 'archive_root_multiple';
					break;
				case 'archive_size_limit':
					$extra  = array( 'repository/zeros.bin' => str_repeat( "\0", 300000 ) );
					$detail = 'entry_compression_ratio';
					break;
				case 'no_package_header':
					$header = "<?php\n// No plugin header here.";
					break;
				case 'package_type_mismatch':
					$header = "<?php\n// Theme functions without a plugin header.";
					$extra  = array(
						'repository/style.css' => "/*\nTheme Name: Repository Theme\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\n*/",
					);
					break;
				case 'header_name_missing':
					$type   = 'theme';
					$header = "/*\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/repository\n*/";
					break;
				case 'header_version_missing':
					$header = str_replace( "Version: 1.2.3\n", '', $header );
					break;
				case 'header_update_uri_missing':
					$header = str_replace( "Update URI: https://github.com/owner/repository\n", '', $header );
					break;
				case 'header_invalid':
					$header = str_replace( 'Version: 1.2.3', 'Version: abc', $header );
					$detail = 'Version';
					break;
				case 'header_duplicate':
					$header = str_replace( "Version: 1.2.3\n", "Plugin Name: Again\nVersion: 1.2.3\n", $header );
					$detail = 'Name';
					break;
				case 'header_plugin_ambiguous':
					$extra = array( 'repository/other.php' => str_replace( 'Repository', 'Other', $header ) );
					break;
				case 'header_version_mismatch':
					$header = str_replace( 'Version: 1.2.3', 'Version: 1.2.0', $header );
					$detail = 'found 1.2.0, expected 1.2.3';
					break;
				case 'header_update_uri_mismatch':
					$header = str_replace( 'owner/repository', 'owner/other', $header );
					$detail = 'https://github.com/owner/other';
					break;
				case 'header_requires_php_unmet':
					$header = str_replace( 'Requires PHP: 8.2', 'Requires PHP: 9.0', $header );
					$detail = '9.0';
					break;
				case 'header_requires_wp_unmet':
					$header = str_replace( 'Requires at least: 6.8', 'Requires at least: 7.9', $header );
					$detail = '7.9';
					break;
				default:
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fixture failure text is not HTML output.
					throw new RuntimeException( 'Unknown rejection fixture ' . $name );
			}
			$archive                        = $raw ?? ( 'theme' === $type ? $this->prospective_theme_archive( $header ) : $this->prospective_archive( $header, $extra ) );
			$release                        = $this->release( 7, $tag );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $archive );
			$release['assets'][0]['size']   = strlen( $archive );
			$release                        = $release_at( $release );
			if ( '{size}' === $detail ) {
				$detail = 'downloaded ' . strlen( $archive ) . ' bytes, expected ' . ( strlen( $archive ) + 1 );
			}
			return array(
				'type'       => $type,
				'expected'   => $expected,
				'detail'     => $detail,
				'downloaded' => $downloaded,
				'responses'  => array(
					$this->response( 200, array( 'id' => 99 ) ),
					$this->response( 200, $release ),
					$this->raw_response( 200, str_repeat( 'a', 40 ) ),
					$this->response( 200, null, array(), $archive ),
				),
			);
		}

		/** @return array<string,mixed> */
		private function binding(
			string $channel = 'stable',
			string $target_type = 'plugin',
			string $repository_identity = '99',
			int $maximum_artifact_bytes = 52428800
		): array {
			return array(
				'canonical_repository_locator' => 'owner/repository',
				'canonical_update_uri'         => 'https://github.com/owner/repository',
				'installed_package_identity'   => 'plugin' === $target_type
					? 'repository/repository.php'
					: 'repository',
				'maximum_artifact_bytes'       => $maximum_artifact_bytes,
				'network_id'                   => 1,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'github',
				'release_channel'              => $channel,
				'stable_repository_identity'   => $repository_identity,
				'target_type'                  => $target_type,
				'theme_template'               => '',
				'update_policy'                => 'automatic',
				'wordpress_runtime_version'    => '6.8.0',
			);
		}

		/** @param array<string,mixed> $binding */
		private function service(
			array $binding,
			?GitHubCredentialResolver $credentials = null
		): ReleaseCustodyService {
			return GitHubReleaseSource::create_service( $this->service_configuration( $binding ), $credentials, liveness_guard: null );
		}

		private function prospective_source( ?callable $credentials = null, string $package_type = 'plugin' ): object {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the WordPress version consumed by the isolated public runtime fixture.
			$GLOBALS['wp_version'] = '6.8.0';
			$registrar             = require dirname( __DIR__, 2 ) . '/bootstrap.php';
			$source                = $registrar->releases( $package_type, 'owner/repository', '99', 'github', 'stable', $credentials, 52428800 );
			$broker                = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, $broker );
			if ( 'active' !== $broker->diagnostics()['state'] ) {
				self::assertSame(
					'runtime_active',
					$broker->activate(
						array(
							'php_version'       => PHP_VERSION,
							'runtime_protocol'  => 16,
							'wordpress_version' => '6.8.0',
						)
					)['code']
				);
			}
			return $source;
		}
		/**
		 * @param list<mixed> $arguments
		 * @return array<array-key,mixed>
		 */
		private function prospective_operation( object $source, string $operation, array $arguments ): array {
			$callback = array( $source, $operation );
			if ( ! is_callable( $callback ) ) {
				throw new RuntimeException( 'The public release source operation is unavailable.' );
			}
			$result = \Closure::fromCallable( $callback )( ...$arguments );
			if ( ! is_array( $result ) ) {
				throw new RuntimeException( 'The public release source result is invalid.' );
			}
			return $result;
		}
		private function public_service(): ReleaseCustodyService {
			return GitHubReleaseSource::create_service(
				$this->service_configuration( $this->binding() ),
				null,
				static fn (): ?string => null
			);
		}

		/** @return list<array<string,mixed>> */
		private function invalid_stream_responses(): array {
			return array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $this->release( 7, 'v1.2.3' ) ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 200, null, array(), 'invalid bytes' ),
			);
		}

		/**
		 * @param array<string,mixed> $binding
		 * @return array<string,mixed>
		 */
		private function service_configuration( array $binding ): array {
			return array(
				'canonical_repository_locator' => $binding['canonical_repository_locator'],
				'canonical_update_uri'         => $binding['canonical_update_uri'],
				'maximum_artifact_bytes'       => $binding['maximum_artifact_bytes'],
				'php_runtime_version'          => $binding['php_runtime_version'],
				'release_channel'              => $binding['release_channel'],
				'stable_repository_identity'   => $binding['stable_repository_identity'],
				'target_type'                  => $binding['target_type'],
				'wordpress_runtime_version'    => $binding['wordpress_runtime_version'],
			);
		}

		/** @return list<array<string,mixed>> */
		private function inspection_responses(
			int $release_identity,
			string $tag,
			bool $prerelease = false,
			bool $immutable = true
		): array {
			return array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response(
					200,
					$this->release(
						$release_identity,
						$tag,
						$prerelease,
						true,
						$immutable
					)
				),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
			);
		}

		/** @return list<array<string,mixed>> */
		private function prospective_inspection_responses(
			int $release_identity,
			string $tag,
			string $archive
		): array {
			$release                        = $this->release( $release_identity, $tag );
			$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $archive );
			$release['assets'][0]['size']   = strlen( $archive );
			return array(
				$this->response( 200, array( 'id' => 99 ) ),
				$this->response( 200, $release ),
				$this->raw_response( 200, str_repeat( 'a', 40 ) ),
				$this->response( 200, null, array(), $archive ),
			);
		}

		/** @param array<string,string> $additional_entries */
		private function prospective_archive( string $header, array $additional_entries = array() ): string {
			$path = tempnam( sys_get_temp_dir(), 'ran-github-prospective-' );
			self::assertIsString( $path );
			$zip = new \ZipArchive();
			self::assertTrue( $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'repository/repository.php', $header ) );
			foreach ( $additional_entries as $name => $contents ) {
				self::assertTrue( $zip->addFromString( $name, $contents ) );
			}
			$zip->close();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for provider response and archive fixtures without requiring WordPress filesystem initialization.
			$archive = file_get_contents( $path );
			self::assertIsString( $archive );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			self::assertTrue( unlink( $path ) );
			return $archive;
		}

		private function prospective_encrypted_archive( string $header ): string {
			$path = tempnam( sys_get_temp_dir(), 'ran-github-prospective-' );
			self::assertIsString( $path );
			$zip = new \ZipArchive();
			self::assertTrue( $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'repository/repository.php', $header ) );
			self::assertTrue( $zip->addFromString( 'repository/secret.txt', 'classified' ) );
			self::assertTrue( $zip->setEncryptionName( 'repository/secret.txt', \ZipArchive::EM_AES_256, 'password' ) );
			$zip->close();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for provider response and archive fixtures without requiring WordPress filesystem initialization.
			$archive = file_get_contents( $path );
			self::assertIsString( $archive );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			self::assertTrue( unlink( $path ) );
			return $archive;
		}

		private function prospective_theme_archive( string $header ): string {
			$path = tempnam( sys_get_temp_dir(), 'ran-github-prospective-' );
			self::assertIsString( $path );
			$zip = new \ZipArchive();
			self::assertTrue( $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'repository/style.css', $header ) );
			$zip->close();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for provider response and archive fixtures without requiring WordPress filesystem initialization.
			$archive = file_get_contents( $path );
			self::assertIsString( $archive );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			self::assertTrue( unlink( $path ) );
			return $archive;
		}

		/** @return array<string,mixed> */
		private function release(
			int $id,
			string $tag,
			bool $prerelease = false,
			bool $full = true,
			bool $immutable = true
		): array {
			$release = array(
				'assets'       => array( array( 'name' => 'repository.zip' ) ),
				'draft'        => false,
				'html_url'     => 'https://github.com/owner/repository/releases/tag/' . $tag,
				'id'           => $id,
				'immutable'    => $immutable,
				'prerelease'   => $prerelease,
				'published_at' => '2026-08-22T10:00:00Z',
				'tag_name'     => $tag,
			);
			if ( ! $full ) {
				return $release;
			}
			$release['assets'] = array(
				array(
					'digest' => 'sha256:' . hash( 'sha256', 'zip-data' ),
					'id'     => 8,
					'name'   => 'repository.zip',
					'size'   => 8,
					'state'  => 'uploaded',
				),
			);
			return $release;
		}

		/** @return array<string,mixed> */
		private function raw_response( int $code, string $body ): array {
			return array(
				'body'     => $body,
				'headers'  => array(),
				'response' => array( 'code' => $code ),
			);
		}

		/**
		 * @return array<string,mixed>
		 * @param array<string,mixed> $headers
		 */
		private function response(
			int|string $code,
			mixed $json,
			array $headers = array(),
			?string $file = null
		): array {
			$response = array(
				'body'     => null === $json
					? ''
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
					: json_encode( $json, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ),
				'headers'  => $headers,
				'response' => array( 'code' => $code ),
			);
			if ( null !== $file ) {
				$response['file'] = $file;
			}
			return $response;
		}

		private function assert_all_temporary_paths_absent(): void {
			self::assertNotEmpty( $GLOBALS['ran_github_temp_paths'] );
			foreach ( $GLOBALS['ran_github_temp_paths'] as $path ) {
				self::assertFileDoesNotExist( $path );
				self::assertFalse( is_link( $path ) );
			}
		}
	}
}
