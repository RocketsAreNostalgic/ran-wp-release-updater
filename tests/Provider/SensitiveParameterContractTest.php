<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;
use RAN\WPReleaseUpdater\V1\Provider\HttpTransferPolicy;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use ReflectionClass;
use ReflectionMethod;
use SensitiveParameter;

final class SensitiveParameterContractTest extends TestCase {

	public function test_all_token_and_auth_header_parameters_are_marked_sensitive(): void {
		$expected = array(
			array( GitHubReleaseSource::class, '__construct', 'credentials' ),
			array( GitHubReleaseSource::class, 'create_service', 'credentials' ),
			array( GitHubReleaseSource::class, 'request_api', 'token' ),
			array( GitHubReleaseSource::class, 'request_api', 'headers' ),
			array( GitHubReleaseSource::class, 'resolve_locked_facts', 'token' ),
			array( GitHubReleaseSource::class, 'resolve_remote_facts', 'token' ),
			array( GitHubReleaseSource::class, 'repository_identity', 'token' ),
			array( GitHubReleaseSource::class, 'download_descriptor', 'token' ),
			array( ReleaseCustodyService::class, 'download_archive', 'download' ),
			array( ReleaseCustodyService::class, 'unpack_envelope', 'value' ),
			array( ReleaseDownloadTransport::class, 'request_bounded', 'url' ),
			array( ReleaseDownloadTransport::class, 'request_bounded', 'headers' ),
			array( ReleaseDownloadTransport::class, 'resolve_redirect_hop', 'current_url' ),
			array( ReleaseDownloadTransport::class, 'resolve_redirect_hop', 'response' ),
			array( ReleaseDownloadTransport::class, 'response_code', 'response' ),
			array( ReleaseDownloadTransport::class, 'response_header', 'response' ),
			array( ReleaseDownloadTransport::class, 'send_http_get', 'url' ),
			array( ReleaseDownloadTransport::class, 'send_http_get', 'headers' ),
			array( ReleaseDownloadTransport::class, 'download_archive', 'download' ),
			array( ReleaseDownloadTransport::class, 'prepare_hop1_request', 'download' ),
			array( ReleaseDownloadTransport::class, 'stream_download', 'current_url' ),
			array( ReleaseDownloadTransport::class, 'stream_download', 'headers' ),
			array( ReleaseDownloadTransport::class, 'apply_hop1_authorizer', 'url' ),
			array( ReleaseDownloadTransport::class, 'apply_hop1_authorizer', 'headers' ),
			array( ReleaseDownloadTransport::class, 'apply_hop1_authorizer', 'authorize' ),
			array( ReleaseDownloadTransport::class, 'strip_auth_headers', 'headers' ),
			array( ReleaseDownloadTransport::class, 'send_stream_request', 'url' ),
			array( ReleaseDownloadTransport::class, 'send_stream_request', 'headers' ),
			array( ReleaseDownloadTransport::class, 'signed_url_expired', 'query' ),
			array( ReleaseDownloadTransport::class, 'validate_download_descriptor', 'value' ),
			array( ReleaseDownloadTransport::class, 'validated_https_url', 'url' ),
			array( ReleaseDownloadTransport::class, 'classify_transport_error', 'url' ),
			array( ReleaseDownloadTransport::class, 'wordpress_url_refusal', 'url' ),
			array( ReleaseDownloadTransport::class, 'wordpress_accepts_url', 'url' ),
			array( HttpTransferPolicy::class, 'normalize_origin', 'value' ),
			array( HttpTransferPolicy::class, 'origin_allowed', 'url' ),
			array( HttpTransferPolicy::class, 'strip_auth_headers', 'headers' ),
			array( HttpTransferPolicy::class, 'resolve_redirect', 'current_url' ),
			array( HttpTransferPolicy::class, 'resolve_redirect', 'location' ),
			array( HttpTransferPolicy::class, 'parse_https_url', 'url' ),
			array( HttpTransferPolicy::class, 'is_safe_url_chars', 'value' ),
			array( HttpTransferPolicy::class, 'normalize_authority', 'authority' ),
			array( HttpTransferPolicy::class, 'resolve_location_candidate', 'current' ),
			array( HttpTransferPolicy::class, 'resolve_location_candidate', 'location' ),
			array( HttpTransferPolicy::class, 'remove_dot_segments', 'path' ),
			array( HttpTransferPolicy::class, 'safe_header_value', 'value' ),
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
			GitHubReleaseSource::class,
			HttpTransferPolicy::class,
			ProspectiveReleaseInspection::class,
			ReleaseCustodyAdapter::class,
			ReleaseCustodyService::class,
			ReleaseDownloadTransport::class,
		);

		foreach ( $classes as $class ) {
			$reflection = new ReflectionClass( $class );
			foreach ( $reflection->getMethods() as $method ) {
				foreach ( $method->getParameters() as $parameter ) {
					$name = $parameter->getName();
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
			. 'function is_wp_error( mixed $v ): bool { unset( $v ); return false; }'
			. 'function wp_http_validate_url( string $url ): string { return $url; }'
			. 'function wp_remote_retrieve_response_code( array $r ): int { return (int) ( $r["response"]["code"] ?? 0 ); }'
			. 'function wp_remote_retrieve_body( array $r ): string { return (string) ( $r["body"] ?? "" ); }'
			. 'function wp_remote_retrieve_header( array $r, string $n ): string { return (string) ( $r["headers"][ strtolower( $n ) ] ?? "" ); }'
			. 'function wp_tempnam( string $f = "" ): string { unset( $f ); $p = tempnam( sys_get_temp_dir(), "ran-sens-" ); chmod( $p, 0600 ); return $p; }'
			. '$GLOBALS["ran_sens_mode"] = "throw";'
			. 'function wp_safe_remote_get( string $url, array $args ): array {'
			. 'unset( $url, $args );'
			. 'if ( "redirect" === $GLOBALS["ran_sens_mode"] ) {'
			. 'return array( "response" => array( "code" => 302 ), "headers" => array( "location" => "https://evil.example.net/download.zip?sig=" . $GLOBALS["ran_sens_sentinel"] ), "body" => "" );'
			. '}'
			. 'throw new \\RuntimeException( "Forced stream transport fault" );'
			. '}'
			. '$GLOBALS["ran_sens_sentinel"] = $sentinel;'
			. '$traces = array();'
			. '$collect = static function ( \\Throwable $exception ) use ( &$traces ): void {'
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
			. '};'
			. 'try {'
			. '\\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::request_bounded( "https://api.github.com/repos/owner/repository", array( "Authorization" => "Bearer " . $sentinel ), 65536 );'
			. '} catch ( \\Throwable $exception ) {'
			. '$collect( $exception );'
			. '}'
			. '$GLOBALS["ran_sens_mode"] = "redirect";'
			. 'try {'
			. '\\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::request_bounded( "https://api.github.com/repos/owner/repository", array( "Authorization" => "Bearer " . $sentinel ), 65536, array(), 1, array( "https://api.github.com" ), array( "https://api.github.com" ) );'
			. '} catch ( \\Throwable $exception ) {'
			. '$collect( $exception );'
			. '}'
			. '$GLOBALS["ran_sens_mode"] = "throw";'
			. 'try {'
			. '\\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::download_archive('
			. '"release.zip", null, null,'
			. 'array('
			. '"url" => "https://api.github.com/repos/owner/repository/releases/assets/1",'
			. '"allowed_origins" => array( "https://api.github.com" ),'
			. '"redirect_origins" => array( "https://api.github.com" ),'
			. '"max_redirects" => 1,'
			. '"headers" => array( "Accept" => "application/octet-stream" ),'
			. '"authorize" => static fn ( string $u ): array => array( "Authorization" => "Bearer " . $sentinel ),'
			. '),'
			. '52428800,'
			. 'static function (): void {},'
			. 'null'
			. ');'
			. '} catch ( \\Throwable $exception ) {'
			. '$collect( $exception );'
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
		self::assertNotEmpty( $decoded );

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
				ReleaseDownloadTransport::class . '::send_http_get',
				ReleaseDownloadTransport::class . '::request_bounded',
				ReleaseDownloadTransport::class . '::resolve_redirect_hop',
				ReleaseDownloadTransport::class . '::send_stream_request',
				ReleaseDownloadTransport::class . '::stream_download',
				ReleaseDownloadTransport::class . '::download_archive',
			) as $frame_name
		) {
			self::assertArrayHasKey( $frame_name, $seen_redacted_frames, 'Expected redacted SensitiveParameterValue argument in frame ' . $frame_name );
		}
	}

	public function test_bootstrap_and_json_manifest_sensitive_parameters_are_marked(): void {
		$repo    = dirname( __DIR__, 2 );
		$factory = require $repo . '/json-manifest.php';
		self::assertInstanceOf( \Closure::class, $factory );

		$factory_params = array();
		foreach ( ( new \ReflectionFunction( $factory ) )->getParameters() as $param ) {
			$factory_params[ $param->getName() ] = $param->getAttributes( SensitiveParameter::class );
		}
		self::assertNotEmpty( $factory_params['manifest_url'] ?? array(), 'json-manifest.php $manifest_url must carry #[\\SensitiveParameter].' );
		self::assertNotEmpty( $factory_params['credentials'] ?? array(), 'json-manifest.php $credentials must carry #[\\SensitiveParameter].' );

		$manifest_source = (string) file_get_contents( $repo . '/json-manifest.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local repo source for attribute contract verification.
		self::assertMatchesRegularExpression( '/\$valid_token\s*=\s*static fn\s*\(\s*#\[\\\\?SensitiveParameter\]/', $manifest_source );
		self::assertMatchesRegularExpression( '/\$is_presigned\s*=\s*static function\s*\(\s*#\[\\\\?SensitiveParameter\]/', $manifest_source );
		self::assertMatchesRegularExpression( '/\$authorize\s*=.*?static function\s*\(\s*#\[\\\\?SensitiveParameter\]/', $manifest_source );

		$bootstrap_source = (string) file_get_contents( $repo . '/bootstrap.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local repo source for attribute contract verification.
		self::assertMatchesRegularExpression( '/function json_manifest\s*\(\s*#\[\\\\?SensitiveParameter\]\s*string \$manifest_url,\s*array \$allowed_download_origins = array\(\),\s*#\[\\\\?SensitiveParameter\]\s*\?callable \$credentials = null/s', $bootstrap_source );
		self::assertMatchesRegularExpression( '/function plugin\s*\([^)]*#\[\\\\?SensitiveParameter\]\s*\?callable \$credentials = null/s', $bootstrap_source );
		self::assertMatchesRegularExpression( '/function theme\s*\([^)]*#\[\\\\?SensitiveParameter\]\s*\?callable \$credentials = null/s', $bootstrap_source );
		self::assertMatchesRegularExpression( '/function releases\s*\([^)]*#\[\\\\?SensitiveParameter\]\s*\?callable \$credentials = null/s', $bootstrap_source );
		self::assertMatchesRegularExpression( '/function target\s*\([^)]*#\[\\\\?SensitiveParameter\]\s*\?callable \$credentials/s', $bootstrap_source );
	}
}
