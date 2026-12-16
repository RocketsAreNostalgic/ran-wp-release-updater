<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubCredentialResolver;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseReadUnavailable;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

final class GitHubResponseRoutingTest extends TestCase {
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
	}
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		foreach ( $GLOBALS['ran_github_temp_paths'] as $path ) {
			if ( is_string( $path ) && ( is_file( $path ) || is_link( $path ) ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
				@unlink( $path );
			}
		}
	}
	public function test_listing_rate_facts_stop_on_the_first_and_second_page(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 429, null, array( 'retry-after' => '12' ) ) );
		$first                           = $this->service()->list_releases();
		self::assertSame( array(), $first['candidates'] );
		self::assertSame(
			array(
				'limited'     => true,
				'remaining'   => null,
				'reset_at'    => null,
				'retry_after' => 12,
			),
			$first['rate_limit']
		);
		self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		self::assertSame( array(), $GLOBALS['ran_github_responses'] );

		$page = array();
		for ( $id = 1; $id <= 20; ++$id ) {
			$release          = $this->release( $id, 'v1.0.' . $id );
			$release['draft'] = true;
			$page[]           = $release; }
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 200, $page ), $this->response( 429, null, array( 'retry-after' => '13' ) ) );
		$second                          = $this->service()->list_releases();
		self::assertTrue( $second['rate_limit']['limited'] );
		self::assertSame( 13, $second['rate_limit']['retry_after'] );
		self::assertCount( 2, $GLOBALS['ran_github_requests'] );
		self::assertStringContainsString( 'page=2', $GLOBALS['ran_github_requests'][1][0] );
		self::assertSame( array(), $GLOBALS['ran_github_responses'] );
	}
	#[\PHPUnit\Framework\Attributes\DataProvider( 'inspection_rate_provider' )]
	public function test_installed_inspection_rate_failures_stop_at_their_endpoint( string $endpoint, int $requests ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = $this->inspection_rate_responses( $endpoint );
		$this->assert_failure( fn() => $this->service()->inspect_installed( installed_package_identity: 'repository/repository.php', release_identity: '7', expected_tag: 'v1.2.3' ), 'rate_limited', $requests, 60 );
	}
	#[\PHPUnit\Framework\Attributes\DataProvider( 'secondary_retry_headers' )]
	public function test_inspection_recognizes_explicit_secondary_rate_limits( string $retry ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled HTTP response fixture for this inspection.
		$GLOBALS['ran_github_responses'] = array( $this->response( 403, null, array( 'retry-after' => $retry ) ) );
		$this->assert_failure( fn() => $this->service()->inspect_installed( 'repository/repository.php', '7', 'v1.2.3' ), 'rate_limited', 1, null );
	}
	/** @return array<string,array{string}> */
	public static function secondary_retry_headers(): array {
		return array(
			'elapsed delay' => array( '0' ),
			'elapsed date'  => array( 'Wed, 21 Oct 2015 07:28:00 GMT' ),
		);
	}
	/** @return array<string,array{string,int}> */
	public static function inspection_rate_provider(): array {
		return array(
			'repository' => array( 'repository', 1 ),
			'release'    => array( 'release', 2 ),
			'commit'     => array( 'commit', 3 ),
		);
	}
	#[\PHPUnit\Framework\Attributes\DataProvider( 'acquisition_rate_provider' )]
	public function test_installed_acquisition_rate_failures_clean_up_and_stop( string $endpoint, int $requests ): void {
		$descriptor = $this->descriptor();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = $this->acquisition_rate_responses( $endpoint );
		$this->assert_failure( fn() => $this->service()->acquire_installed( $descriptor ), 'rate_limited', $requests, 60, 'complete' );
		$this->assert_temporary_paths_absent();
	}
	/** @return array<string,array{string,int}> */
	public static function acquisition_rate_provider(): array {
		return array(
			'asset API'    => array( 'asset', 2 ),
			'CDN redirect' => array( 'cdn', 3 ),
		);
	}
	public function test_installed_response_acceptance_and_partial_asset_cleanup(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 201, array( 'id' => 99 ) ), $this->response( 201, $this->release( 7, 'v1.2.3' ) ), array_replace( $this->response( 201, null ), array( 'body' => str_repeat( 'a', 40 ) ) ) );
		self::assertInstanceOf( IdentityDescriptor::class, $this->service()->inspect_installed( installed_package_identity: 'repository/repository.php', release_identity: '7', expected_tag: 'v1.2.3' ) );
		self::assertCount( 3, $GLOBALS['ran_github_requests'] );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 204, null ) );
		$this->assert_failure( fn() => $this->service()->inspect_installed( installed_package_identity: 'repository/repository.php', release_identity: '7', expected_tag: 'v1.2.3' ), 'operation_failed', 1 );

		$descriptor = $this->descriptor();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 206, null, array(), 'zip' ) );
		$this->assert_failure( fn() => $this->service()->acquire_installed( $descriptor ), 'package_incompatible', 2, null, 'complete' );
		$this->assert_temporary_paths_absent();
	}

	public function test_streaming_redirect_truncates_redirect_body_before_following_location(): void {
		$descriptor = $this->descriptor();
		$sizes      = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_request_callback'] = static function ( string $url, array $args ) use ( &$sizes ): void {
			if ( isset( $args['filename'] ) && is_string( $args['filename'] ) ) {
				clearstatcache( true, $args['filename'] );
				$sizes[ $url ] = is_file( $args['filename'] ) ? filesize( $args['filename'] ) : null;
			}
		};
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array(
			$this->response( 200, array( 'id' => 99 ) ),
			$this->response( 302, null, array( 'location' => 'https://objects.githubusercontent.com/repository.zip' ), '<html>302 Found redirect body</html>' ),
			$this->response( 200, null, array(), 'zip-data' ),
		);

		$artifact = $this->service()->acquire_installed( $descriptor );
		try {
			self::assertSame( 0, $sizes['https://objects.githubusercontent.com/repository.zip'] ?? null );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect acquired temp artifact bytes directly in test verification.
			$bytes = $artifact->inspect( static fn ( string $path ): string => (string) file_get_contents( $path ) );
			self::assertSame( 'zip-data', $bytes );
		} finally {
			self::assertTrue( $artifact->discard() );
		}
		$this->assert_temporary_paths_absent();
	}

	public function test_metadata_requests_use_short_timeout_and_streamed_downloads_use_extended_timeout(): void {
		$descriptor = $this->descriptor();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array(
			$this->response( 200, array( 'id' => 99 ) ),
			$this->response( 302, null, array( 'location' => 'https://objects.githubusercontent.com/repository.zip' ) ),
			$this->response( 200, null, array(), 'zip-data' ),
		);

		$artifact = $this->service()->acquire_installed( $descriptor );
		try {
			self::assertCount( 3, $GLOBALS['ran_github_requests'] );
			self::assertSame( 10, $GLOBALS['ran_github_requests'][0][1]['timeout'] );
			self::assertArrayNotHasKey( 'filename', $GLOBALS['ran_github_requests'][0][1] );
			self::assertSame( 120, $GLOBALS['ran_github_requests'][1][1]['timeout'] );
			self::assertTrue( $GLOBALS['ran_github_requests'][1][1]['stream'] );
			self::assertSame( 120, $GLOBALS['ran_github_requests'][2][1]['timeout'] );
			self::assertTrue( $GLOBALS['ran_github_requests'][2][1]['stream'] );
		} finally {
			self::assertTrue( $artifact->discard() );
		}
		$this->assert_temporary_paths_absent();
	}
	#[\PHPUnit\Framework\Attributes\DataProvider( 'endpoint_failure_provider' )]
	public function test_endpoint_failures_use_neutral_codes_and_make_no_later_request( string $operation, string $scenario, string $code, int $requests ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = $this->endpoint_responses( $scenario );
		$call                            = 'list' === $operation
			? fn() => $this->service()->list_releases()
			: fn() => $this->service()->inspect_installed( installed_package_identity: 'repository/repository.php', release_identity: '7', expected_tag: 'v1.2.3' );
		$this->assert_failure( $call, $code, $requests );
	}
	/** @return array<string,array{string,string,string,int}> */
	public static function endpoint_failure_provider(): array {
		return array(
			'list 401'             => array( 'list', 'list401', 'repository_access_unavailable', 1 ),
			'list 404'             => array( 'list', 'list404', 'repository_access_unavailable', 1 ),
			'repository 403'       => array( 'inspect', 'repository403', 'repository_access_unavailable', 1 ),
			'repository 404'       => array( 'inspect', 'repository404', 'repository_access_unavailable', 1 ),
			'concrete release 404' => array( 'inspect', 'release404', 'release_unavailable', 2 ),
			'server error'         => array( 'inspect', 'server', 'operation_failed', 1 ),
			'network error'        => array( 'inspect', 'network', 'operation_failed', 1 ),
			'malformed status'     => array( 'inspect', 'malformed', 'operation_failed', 1 ),
			'unsafe redirect'      => array( 'inspect', 'unsafe_redirect', 'operation_failed', 1 ),
			'second redirect'      => array( 'inspect', 'second_redirect', 'operation_failed', 2 ),
		);
	}
	/** @return list<array<string,mixed>> */
	private function inspection_rate_responses( string $endpoint ): array {
		$limited = $this->response( 429, null, array( 'retry-after' => '60' ) );
		return match ( $endpoint ) {
			'repository' => array( $limited ),
			'release' => array( $this->response( 200, array( 'id' => 99 ) ), $limited ),
			'commit' => array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 200, $this->release( 7, 'v1.2.3' ) ), $limited ),
			default => throw new \UnhandledMatchError(),
		};
	}
	/** @return list<array<string,mixed>> */
	private function acquisition_rate_responses( string $endpoint ): array {
		$limited = $this->response( 429, null, array( 'retry-after' => '60' ) );
		return match ( $endpoint ) {
			'asset' => array( $this->response( 200, array( 'id' => 99 ) ), $limited ),
			'cdn' => array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 302, null, array( 'location' => 'https://objects.githubusercontent.com/repository.zip' ) ), $limited ),
			default => throw new \UnhandledMatchError(),
		};
	}
	/** @return list<mixed> */
	private function endpoint_responses( string $scenario ): array {
		return match ( $scenario ) {
			'list401' => array( $this->response( 401, null ) ),
			'list404' => array( $this->response( 404, null ) ),
			'repository403' => array( $this->response( 403, null ) ),
			'repository404' => array( $this->response( 404, null ) ),
			'release404' => array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 404, null ) ),
			'server' => array( $this->response( 500, null ) ),
			'network' => array( new \WP_Error( 'transport', 'offline' ) ),
			'malformed' => array( $this->response( 99, null ) ),
			'unsafe_redirect' => array( $this->response( 302, null, array( 'location' => 'https://example.test/repository.zip' ) ) ),
			'second_redirect' => array( $this->response( 302, null, array( 'location' => 'https://api.github.com/repos/owner/repository' ) ), $this->response( 302, null, array( 'location' => 'https://api.github.com/repos/owner/repository' ) ) ),
			default => throw new \UnhandledMatchError(),
		};
	}
	private function descriptor(): IdentityDescriptor {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled CLI or shared fixture state retains its existing variable identity; this occurrence does not authorize new globals.
		$GLOBALS['ran_github_responses'] = array( $this->response( 200, array( 'id' => 99 ) ), $this->response( 200, $this->release( 7, 'v1.2.3' ) ), array_replace( $this->response( 200, null ), array( 'body' => str_repeat( 'a', 40 ) ) ) );
		return $this->service()->inspect_installed( installed_package_identity: 'repository/repository.php', release_identity: '7', expected_tag: 'v1.2.3' );
	}
	public function test_transport_http_and_credential_fault_classification_never_leaks_secrets(): void {
		$transport_cases = array(
			'timeout code'    => array( new \WP_Error( 'http_request_timeout', 'Timed out fetching https://user:ghp_secret@api.github.com/repos/private' ), 'http_timeout' ),
			'timeout curl 28' => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10000 milliseconds with Bearer ghp_123456' ), 'http_timeout' ),
			'dns curl 6'      => array( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: api.github.com /var/www/secret' ), 'dns_failed' ),
			'tls curl 60'     => array( new \WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem <script>bad</script>' ), 'tls_failed' ),
			'other transport' => array( new \WP_Error( 'http_request_failed', 'Connection refused at /etc/passwd' ), 'transport_other' ),
		);
		foreach ( $transport_cases as $label => list( $error, $expected_reason ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_requests'] = array();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $error );
			try {
				$this->service()->list_releases();
				self::fail( 'Expected transport failure for ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code, $label );
				self::assertIsArray( $failure->fault, $label );
				self::assertSame( $expected_reason, $failure->fault['reason'], $label );
				self::assertNull( $failure->fault['detail'], $label );
			}
		}

		// Expired signed redirect URL vs unsafe redirect host.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
		$GLOBALS['ran_github_responses'] = array( $this->response( 302, null, array( 'location' => 'https://objects.githubusercontent.com/repository.zip?se=2020-01-01T00:00:00Z' ) ) );
		try {
			$this->service()->list_releases();
			self::fail( 'Expected expired signed URL failure.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
			self::assertSame( 'signed_url_expired', $failure->fault['reason'] ?? null );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
		$GLOBALS['ran_github_responses'] = array( $this->response( 302, null, array( 'location' => 'https://example.test/repository.zip' ) ) );
		try {
			$this->service()->list_releases();
			self::fail( 'Expected blocked redirect failure.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
			self::assertSame( 'redirect_blocked', $failure->fault['reason'] ?? null );
		}

		// F02: distinct 401 / 403 / 404 / 422 / 5xx status & credential_present without exposing token.
		$token_value = 'ghp_1234567890abcdefghijklmnopqrstuvwx';
		$with_token  = $this->service( new GitHubCredentialResolver( static fn (): string => $token_value ) );
		$http_cases  = array(
			'401 with token' => array( $with_token, 401, 'repository_access_unavailable', 'http_401', true ),
			'403 no token'   => array( $this->service(), 403, 'repository_access_unavailable', 'http_403', false ),
			'404 with token' => array( $with_token, 404, 'repository_access_unavailable', 'http_404', true ),
			'422 status'     => array( $this->service(), 422, 'operation_failed', 'http_422', false ),
			'503 server err' => array( $this->service(), 503, 'operation_failed', 'http_5xx', false ),
		);
		foreach ( $http_cases as $label => list( $service, $status, $expected_code, $expected_reason, $expected_cred ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
			$GLOBALS['ran_github_responses'] = array( $this->response( $status, null ) );
			try {
				$service->list_releases();
				self::fail( 'Expected HTTP failure for ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( $expected_code, $failure->release_code, $label );
				self::assertIsArray( $failure->fault, $label );
				self::assertSame( $expected_reason, $failure->fault['reason'], $label );
				self::assertSame( $status, $failure->fault['http_status'], $label );
				self::assertSame( $expected_cred, $failure->fault['credential_present'], $label );
				self::assertNull( $failure->fault['detail'], $label );
			}
		}

		// F07 + F11: credential resolver throwing vs invalid format, and operation_failure / post_allocation_failure parity.
		$throwing_service = $this->service(
			new GitHubCredentialResolver(
				static function () use ( $token_value ): never {
					$error = new \RuntimeException( 'Resolver broke with ' . $token_value );
					throw $error;
				}
			)
		);
		try {
			$throwing_service->list_releases();
			self::fail( 'Expected credential_resolver_failed.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'credential_unavailable', $failure->release_code );
			self::assertSame( 'credential_resolver_failed', $failure->fault['reason'] ?? null );
			self::assertNull( $failure->fault['detail'] ?? null );
		}

		$bad_format_service = $this->service( new GitHubCredentialResolver( static fn (): string => "bad token\nwith newline" ) );
		try {
			$bad_format_service->list_releases();
			self::fail( 'Expected credential_format_invalid.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'credential_unavailable', $failure->release_code );
			self::assertSame( 'credential_format_invalid', $failure->fault['reason'] ?? null );
			self::assertNull( $failure->fault['detail'] ?? null );
		}

		$op_method   = new \ReflectionMethod( GitHubReleaseService::class, 'operation_failure' );
		$post_method = new \ReflectionMethod( GitHubReleaseService::class, 'post_allocation_failure' );
		$cred_error  = new GitHubReleaseReadUnavailable( 'Credential format invalid.', 1001, null, 'credential_format_invalid' );
		$op_mapped   = $op_method->invoke( $this->service(), $cred_error );
		$post_mapped = $post_method->invoke( $this->service(), $cred_error, true );
		self::assertInstanceOf( ReleaseFailure::class, $op_mapped );
		self::assertInstanceOf( ReleaseFailure::class, $post_mapped );
		self::assertSame( 'credential_unavailable', $op_mapped->release_code );
		self::assertSame( 'credential_unavailable', $post_mapped->release_code );
		self::assertSame( 'credential_format_invalid', $op_mapped->fault['reason'] ?? null );
		self::assertSame( 'credential_format_invalid', $post_mapped->fault['reason'] ?? null );
	}

	public function test_empty_valid_zip_reaches_caller_with_archive_root_not_single_on_prospective_inspection(): void {
		$empty_bytes                    = "PK\x05\x06" . str_repeat( "\x00", 18 );
		$release                        = $this->release( 7, 'v1.2.3' );
		$release['assets'][0]['digest'] = 'sha256:' . hash( 'sha256', $empty_bytes );
		$release['assets'][0]['size']   = strlen( $empty_bytes );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Controlled shared provider fixture state retains its established global identity.
		$GLOBALS['ran_github_responses'] = array(
			$this->response( 200, array( 'id' => 99 ) ),
			$this->response( 200, $release ),
			array_replace( $this->response( 200, null ), array( 'body' => str_repeat( 'a', 40 ) ) ),
			$this->response( 200, null, array(), $empty_bytes ),
		);
		try {
			$this->service()->inspect_prospective( '7', 'v1.2.3' );
			self::fail( 'Expected empty ZIP inspection to fail with archive_root_not_single.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'package_incompatible', $failure->release_code );
			self::assertSame( 'archive_root_not_single', $failure->rejection_reason );
			self::assertSame(
				array(
					array(
						'reason' => 'archive_root_not_single',
						'detail' => null,
					),
				),
				$failure->rejections
			);
			self::assertSame( 'complete', $failure->cleanup_status );
		}
		$this->assert_temporary_paths_absent();
	}

	private function service( ?GitHubCredentialResolver $credentials = null ): GitHubReleaseService {
		return new GitHubReleaseService(
			array(
				'canonical_repository_locator' => 'owner/repository',
				'canonical_update_uri'         => 'https://github.com/owner/repository',
				'maximum_artifact_bytes'       => 52428800,
				'php_runtime_version'          => '8.2',
				'release_channel'              => 'stable',
				'stable_repository_identity'   => '99',
				'target_type'                  => 'plugin',
				'wordpress_runtime_version'    => '6.8',
			),
			$credentials
		);
	}
	/** @return array<string,mixed> */
	private function release( int $id, string $tag ): array {
		return array(
			'assets'       => array(
				array(
					'digest' => 'sha256:' . hash( 'sha256', 'zip-data' ),
					'id'     => 8,
					'name'   => 'repository.zip',
					'size'   => 8,
					'state'  => 'uploaded',
				),
			),
			'draft'        => false,
			'html_url'     => 'https://github.com/owner/repository/releases/tag/' . $tag,
			'id'           => $id,
			'immutable'    => true,
			'prerelease'   => false,
			'published_at' => '2026-08-22T10:00:00Z',
			'tag_name'     => $tag,
		);
	}
	/**
	 * @return array<string,mixed>
	 * @param array<string,mixed> $headers
	 */
	private function response( int $code, mixed $json, array $headers = array(), ?string $file = null ): array {
		$response = array(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			'body'     => null === $json ? '' : json_encode( $json, JSON_THROW_ON_ERROR ),
			'headers'  => $headers,
			'response' => array( 'code' => $code ),
		);
		if ( null !== $file ) {
			$response['file'] = $file;
		}
		return $response;
	}
	private function assert_failure( callable $call, string $code, int $requests, ?int $retry = null, string $cleanup = 'not_applicable' ): void {
		try {
			$call();
			self::fail( 'Expected a typed provider failure.' ); } catch ( ReleaseFailure $failure ) {
			self::assertSame( $code, $failure->release_code );
			self::assertSame( $retry, $failure->retry_after );
			self::assertSame( $cleanup, $failure->cleanup_status ); }
			self::assertCount( $requests, $GLOBALS['ran_github_requests'] );
			self::assertSame( array(), $GLOBALS['ran_github_responses'] );
	}
	private function assert_temporary_paths_absent(): void {
		self::assertNotEmpty( $GLOBALS['ran_github_temp_paths'] );
		foreach ( $GLOBALS['ran_github_temp_paths'] as $path ) {
			self::assertFileDoesNotExist( $path );
		}
	}
}
