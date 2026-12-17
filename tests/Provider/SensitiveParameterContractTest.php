<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubApiClient;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubArtifactStore;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubCredentialResolver;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SensitiveParameter;

final class SensitiveParameterContractTest extends TestCase {

	public function test_all_token_and_auth_header_parameters_are_marked_sensitive(): void {
		$expected = array(
			array( GitHubApiClient::class, 'request', 'token' ),
			array( GitHubApiClient::class, 'request', 'headers' ),
			array( GitHubApiClient::class, 'send', 'headers' ),
			array( GitHubReleaseService::class, 'inspect_with_token', 'token' ),
			array( GitHubReleaseService::class, 'acquire_with_token', 'token' ),
			array( GitHubReleaseService::class, 'prospective_proof', 'token' ),
			array( GitHubReleaseService::class, 'release_facts', 'token' ),
			array( GitHubReleaseService::class, 'repository_identity', 'token' ),
			array( ReleaseCustodyService::class, 'download_archive', 'download' ),
			array( ReleaseCustodyService::class, 'prepare_hop1_request', 'download' ),
			array( ReleaseCustodyService::class, 'stream_download', 'current_url' ),
			array( ReleaseCustodyService::class, 'stream_download', 'headers' ),
			array( ReleaseCustodyService::class, 'apply_hop1_authorizer', 'url' ),
			array( ReleaseCustodyService::class, 'apply_hop1_authorizer', 'headers' ),
			array( ReleaseCustodyService::class, 'apply_hop1_authorizer', 'authorize' ),
			array( ReleaseCustodyService::class, 'strip_auth_headers', 'headers' ),
			array( ReleaseCustodyService::class, 'send_stream_request', 'url' ),
			array( ReleaseCustodyService::class, 'send_stream_request', 'headers' ),
			array( ReleaseCustodyService::class, 'signed_url_expired', 'query' ),
			array( ReleaseCustodyService::class, 'unpack_envelope', 'value' ),
			array( ReleaseCustodyService::class, 'validate_download_descriptor', 'value' ),
			array( ReleaseCustodyService::class, 'validated_https_url', 'url' ),
			array( ReleaseCustodyService::class, 'url_origin', 'url' ),
		);

		foreach ( $expected as [$class, $method, $parameter_name] ) {
			$reflection = new ReflectionMethod( $class, $method );
			$matched    = null;
			foreach ( $reflection->getParameters() as $parameter ) {
				if ( $parameter_name === $parameter->getName() ) {
					$matched = $parameter;
					break;
				}
			}
			self::assertNotNull( $matched, sprintf( '%s::%s() must declare $%s.', $class, $method, $parameter_name ) );
			self::assertNotEmpty(
				$matched->getAttributes( SensitiveParameter::class ),
				sprintf( '%s::%s() parameter $%s must carry #[\\SensitiveParameter].', $class, $method, $parameter_name )
			);
		}
	}

	public function test_every_provider_method_with_token_parameter_carries_sensitive_parameter(): void {
		$classes = array(
			GitHubApiClient::class,
			GitHubArtifactStore::class,
			GitHubCredentialResolver::class,
			GitHubReleaseAdapter::class,
			GitHubReleaseService::class,
			ProspectiveReleaseInspection::class,
			ReleaseCustodyAdapter::class,
			ReleaseCustodyService::class,
		);

		foreach ( $classes as $class ) {
			$reflection = new ReflectionClass( $class );
			foreach ( $reflection->getMethods() as $method ) {
				foreach ( $method->getParameters() as $parameter ) {
					$name = $parameter->getName();
					$type = $parameter->getType();
					if ( $type instanceof ReflectionNamedType && GitHubCredentialResolver::class === $type->getName() ) {
						continue;
					}
					if ( 1 !== preg_match( '/token|secret|password|authorization/i', $name ) ) {
						continue;
					}
					self::assertNotEmpty(
						$parameter->getAttributes( SensitiveParameter::class ),
						sprintf( '%s::%s() parameter $%s must carry #[\\SensitiveParameter].', $class, $method->getName(), $name )
					);
				}
			}
		}
	}

	public function test_exception_stack_traces_redact_sensitive_token_and_authorization_header_arguments(): void {
		$bootstrap = dirname( __DIR__ ) . '/bootstrap.php';
		$sentinel  = 'ghp_SensitiveParameterSentinelToken9876543210';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths and non-secret sentinel literals for the isolated child script; this is not debug output.
		$code = 'require ' . var_export( $bootstrap, true ) . ';'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a controlled non-secret sentinel literal for the isolated child script; this is not debug output.
			. '$sentinel = ' . var_export( $sentinel, true ) . ';'
			. '$service = new \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseService('
			. 'array('
			. "'canonical_repository_locator' => 'owner/repository',"
			. "'canonical_update_uri' => 'https://github.com/owner/repository',"
			. "'maximum_artifact_bytes' => 52428800,"
			. "'php_runtime_version' => '8.2.0',"
			. "'release_channel' => 'stable',"
			. "'stable_repository_identity' => '99',"
			. "'target_type' => 'plugin',"
			. "'wordpress_runtime_version' => '6.8.0',"
			. '),'
			. 'new \\RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubCredentialResolver( static fn (): string => $sentinel )'
			. ');'
			. '$traces = array();'
			. 'try {'
			. '$service->inspect_installed( "repository/repository.php", "7", "v1.2.3" );'
			. '} catch ( \\Throwable $exception ) {'
			. 'for ( $current = $exception; null !== $current; $current = $current->getPrevious() ) {'
			. '$traces[] = array('
			. "'string' => \$current->getTraceAsString(),"
			. "'frames' => array_map( static function ( array \$frame ): array {"
			. 'return array('
			. "'function' => \$frame['function'] ?? '',"
			. "'class' => \$frame['class'] ?? '',"
			. "'args' => array_map( static fn ( mixed \$arg ): string => \$arg instanceof \\SensitiveParameterValue ? 'REDACTED' : get_debug_type( \$arg ) . ':' . ( is_scalar( \$arg ) ? (string) \$arg : '' ), \$frame['args'] ?? array() ),"
			. ');'
			. '}, $current->getTrace() ),'
			. ');'
			. '}'
			. '}'
			. 'echo json_encode( $traces, JSON_THROW_ON_ERROR );';
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run a fresh PHP process with zend.exception_ignore_args=0 to verify real runtime stack-trace redaction independently of host ini settings.
		exec( escapeshellarg( PHP_BINARY ) . ' -d zend.exception_ignore_args=0 -r ' . escapeshellarg( $code ) . ' 2>&1', $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );

		$raw = implode( "\n", $output );
		self::assertStringNotContainsString( $sentinel, $raw );
		$decoded = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertGreaterThanOrEqual( 2, count( $decoded ) );

		$seen_redacted_frames = array();
		foreach ( $decoded as $trace ) {
			self::assertIsArray( $trace );
			self::assertIsString( $trace['string'] ?? null );
			self::assertStringNotContainsString( $sentinel, $trace['string'] );
			foreach ( $trace['frames'] ?? array() as $frame ) {
				if ( ! is_array( $frame ) ) {
					continue;
				}
				$key  = (string) ( $frame['class'] ?? '' ) . '::' . (string) ( $frame['function'] ?? '' );
				$args = is_array( $frame['args'] ?? null ) ? $frame['args'] : array();
				if ( in_array( 'REDACTED', $args, true ) ) {
					$seen_redacted_frames[ $key ] = true;
				}
			}
		}

		foreach (
			array(
				GitHubApiClient::class . '::send',
				GitHubApiClient::class . '::request',
				GitHubReleaseService::class . '::repository_identity',
				GitHubReleaseService::class . '::release_facts',
				GitHubReleaseService::class . '::inspect_with_token',
			) as $frame_name
		) {
			self::assertArrayHasKey( $frame_name, $seen_redacted_frames, 'Expected redacted SensitiveParameterValue argument in frame ' . $frame_name );
		}
	}
}
