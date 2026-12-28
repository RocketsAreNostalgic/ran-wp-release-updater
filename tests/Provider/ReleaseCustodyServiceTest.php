<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

require_once __DIR__ . '/GitHubReleaseSourceTest.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
use RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

final class ReleaseCustodyServiceTest extends TestCase {

	private string $tmp_dir;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->tmp_dir = sys_get_temp_dir() . '/ran-custody-service-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for release custody unit tests.
		mkdir( $this->tmp_dir, 0700, true );
		$GLOBALS['ran_github_requests']         = array();
		$GLOBALS['ran_github_responses']        = array();
		$GLOBALS['ran_github_request_callback'] = null;
		$GLOBALS['ran_github_validate_urls']    = true;
		$GLOBALS['ran_github_temp_directory']   = $this->tmp_dir;
		$GLOBALS['ran_github_temp_paths']       = array();
		$GLOBALS['ran_github_tempnam_callback'] = null;
		$GLOBALS['ran_dns_records_by_host']     = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_github_requests'],
			$GLOBALS['ran_github_responses'],
			$GLOBALS['ran_github_request_callback'],
			$GLOBALS['ran_github_validate_urls'],
			$GLOBALS['ran_github_temp_directory'],
			$GLOBALS['ran_github_temp_paths'],
			$GLOBALS['ran_github_tempnam_callback'],
			$GLOBALS['ran_dns_records_by_host']
		);
		$this->remove_tree( $this->tmp_dir );
	}

	/** @return iterable<string,array{string,?string}> */
	public static function canonical_uri_and_origin_cases(): iterable {
		yield 'multi-label uri' => array( 'https://Bitbucket.org/acme/plugin/', 'https://bitbucket.org/acme/plugin' );
		yield 'nested group uri' => array( 'https://gitlab.example.com/group/sub/plugin', 'https://gitlab.example.com/group/sub/plugin' );
		yield 'single-label localhost rejected' => array( 'https://localhost/acme/plugin', null );
		yield 'single-label intranet rejected' => array( 'https://intranet/acme/plugin', null );
		yield 'explicit 443 port rejected' => array( 'https://github.com:443/acme/plugin', null );
		yield 'non-443 port rejected' => array( 'https://git.example.com:8443/acme/plugin', null );
	}

	#[DataProvider( 'canonical_uri_and_origin_cases' )]
	public function test_canonical_update_uri_rejects_single_label_hosts_and_ports( string $input, ?string $expected ): void {
		self::assertSame( $expected, CanonicalUpdateUri::canonicalize( $input ) );
	}

	/** @return iterable<string,array{string,?string}> */
	public static function origin_cases(): iterable {
		yield 'valid multi-label origin' => array( 'https://Codeberg.ORG', 'https://codeberg.org' );
		yield 'origin with path rejected' => array( 'https://codeberg.org/path', null );
		yield 'origin with port rejected' => array( 'https://codeberg.org:443', null );
		yield 'single-label origin rejected' => array( 'https://localhost', null );
		yield 'ip origin rejected' => array( 'https://192.0.2.1', null );
	}

	#[DataProvider( 'origin_cases' )]
	public function test_canonicalize_origin_enforces_strict_https_multi_label_host( string $input, ?string $expected ): void {
		self::assertSame( $expected, CanonicalUpdateUri::canonicalize_origin( $input ) );
	}

	/** @return iterable<string,array{string,?string}> */
	public static function timestamp_cases(): iterable {
		yield 'canonical utc Z' => array( '2026-12-10T14:25:52Z', '2026-12-10T14:25:52Z' );
		yield 'bitbucket +00:00 with fractional' => array( '2026-12-10T14:25:52.123456+00:00', '2026-12-10T14:25:52Z' );
		yield 'codeberg +01:00 offset' => array( '2026-12-10T14:25:52+01:00', '2026-12-10T13:25:52Z' );
		yield 'gitlab fractional +02:00 offset' => array( '2026-06-18T17:58:37.550+02:00', '2026-06-18T15:58:37Z' );
		yield 'gitlab fractional Z' => array( '2026-06-18T17:58:37.550Z', '2026-06-18T17:58:37Z' );
		yield 'negative offset rollover' => array( '2026-12-10T23:30:00-02:00', '2026-12-11T01:30:00Z' );
		yield 'invalid calendar date' => array( '2026-02-30T10:00:00Z', null );
		yield 'invalid offset hours' => array( '2026-12-10T10:00:00+25:00', null );
		yield 'missing timezone' => array( '2026-12-10T10:00:00', null );
	}

	#[DataProvider( 'timestamp_cases' )]
	public function test_rfc3339_timestamp_normalization( string $raw, ?string $expected ): void {
		self::assertSame( $expected, ReleaseCustodyService::normalize_utc_timestamp( $raw ) );
	}

	public function test_identity_descriptor_nullable_digest_size_commit_and_assurance_caps(): void {
		$base = $this->digestless_descriptor_facts();
		$desc = IdentityDescriptor::create( $base );
		self::assertNull( $desc->to_array()['artifact_sha256'] );
		self::assertNull( $desc->to_array()['artifact_size'] );
		self::assertNull( $desc->to_array()['commit_identity'] );

		$with_observed_commit                    = $base;
		$with_observed_commit['commit_identity'] = str_repeat( 'a', 40 );
		self::assertSame( str_repeat( 'a', 40 ), IdentityDescriptor::create( $with_observed_commit )->to_array()['commit_identity'] );

		$invalid_cases = array(
			'digestless cannot claim immutable'     => array_replace_recursive( $base, array( 'assurance_facts' => array( 'publication_immutable' => true ) ) ),
			'digestless cannot claim provenance'    => array_replace_recursive( $base, array( 'assurance_facts' => array( 'provenance_verified' => true ) ) ),
			'digestless cannot carry sha256'        => array_replace( $base, array( 'artifact_sha256' => str_repeat( 'b', 64 ) ) ),
			'trusted digest requires sha256'        => array_replace_recursive( $base, array( 'assurance_facts' => array( 'trusted_digest_source' => true ) ) ),
			'exact commit requires non-null commit' => array_replace_recursive( $base, array( 'assurance_facts' => array( 'exact_commit_identity' => true ) ) ),
			'zero artifact size rejected'           => array_replace( $base, array( 'artifact_size' => 0 ) ),
		);
		foreach ( $invalid_cases as $label => $facts ) {
			try {
				IdentityDescriptor::create( $facts );
				self::fail( 'Expected InvalidArgumentException for: ' . $label );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_release_rejection_sample_admits_opaque_non_numeric_release_identities(): void {
		self::assertSame( 'v1.2.3', ReleaseRejection::sample( 'v1.2.3', 'v1.2.3', 'tag_not_version' )['release_identity'] );
		self::assertSame( '123456789012345678', ReleaseRejection::sample( '123456789012345678', 'v1.0.0', 'release_draft' )['release_identity'] );
		self::assertNull( ReleaseRejection::sample( 'ghp_SecretToken123456', 'v1.0.0', 'release_draft' )['release_identity'] );
	}

	/** @return iterable<string,array{array<string,string>,string,string}> */
	public static function valid_hop1_auth_headers(): iterable {
		yield 'Bearer' => array( array( 'Authorization' => 'Bearer tok_abc123' ), 'Authorization', 'Bearer tok_abc123' );
		yield 'Basic' => array( array( 'Authorization' => 'Basic dXNlcjpwYXNz' ), 'Authorization', 'Basic dXNlcjpwYXNz' );
		yield 'token' => array( array( 'Authorization' => 'token forgejo_pat_xyz' ), 'Authorization', 'token forgejo_pat_xyz' );
		yield 'Private-Token' => array( array( 'Private-Token' => 'glpat-example123' ), 'Private-Token', 'glpat-example123' );
	}

	/** @param array<string,string> $auth_headers */
	#[DataProvider( 'valid_hop1_auth_headers' )]
	public function test_hop1_auth_allowlist_and_permanent_cross_origin_redirect_stripping(
		array $auth_headers,
		string $expected_header_name,
		string $expected_header_value
	): void {
		$zip_bytes    = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );
		$zip_sha256   = hash( 'sha256', $zip_bytes );
		$auth_invoked = 0;

		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 303 ),
				'headers'  => array( 'location' => 'https://api.bitbucket.org/2.0/hop-same-origin/demo-2.0.0.zip' ),
			),
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://cdn.example-s3.net/presigned/demo-2.0.0.zip' ),
			),
			array(
				'response' => array( 'code' => 307 ),
				'headers'  => array( 'location' => 'https://api.bitbucket.org/2.0/final/demo-2.0.0.zip' ),
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'file'     => $zip_bytes,
			),
		);

		$service = $this->custody_service(
			resolve_release: static function ( string $release_id, ?string $expected_tag ) use ( $auth_headers, &$auth_invoked ): array {
				return array(
					'ok'                  => true,
					'repository_identity' => '{repo-uuid-1}',
					'release_identity'    => $release_id,
					'tag'                 => $expected_tag ?? 'v2.0.0',
					'prerelease'          => false,
					'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
					'commit_identity'     => null,
					'artifact_filename'   => 'demo-2.0.0.zip',
					'artifact_identity'   => 'demo-2.0.0.zip@120:2026-12-10T14:25:52Z',
					'artifact_size'       => null,
					'artifact_sha256'     => null,
					'assurance_facts'     => array(
						'provenance_verified'   => false,
						'publication_immutable' => false,
					),
					'download'            => array(
						'url'              => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
						'allowed_origins'  => array( 'https://api.bitbucket.org' ),
						'redirect_origins' => array( 'https://api.bitbucket.org', 'https://cdn.example-s3.net' ),
						'headers'          => array( 'Accept' => 'application/octet-stream' ),
						'authorize'        => static function () use ( $auth_headers, &$auth_invoked ): array {
							++$auth_invoked;
							return $auth_headers;
						},
					),
				);
			}
		);

		$inspection = $service->inspect( 'v2.0.0', 'v2.0.0' );
		$requests   = $GLOBALS['ran_github_requests'];
		self::assertSame( 1, $auth_invoked );
		self::assertCount( 4, $requests );
		self::assertSame( 0, $requests[0][1]['redirection'] );
		self::assertSame( 'application/octet-stream', $requests[0][1]['headers']['Accept'] ?? null );
		self::assertSame( $expected_header_value, $requests[0][1]['headers'][ $expected_header_name ] ?? null );
		self::assertSame( $expected_header_value, $requests[1][1]['headers'][ $expected_header_name ] ?? null );
		// Cross-origin hop permanently strips auth and Accept headers, even when redirected back to Hop-1 origin.
		self::assertArrayNotHasKey( $expected_header_name, $requests[2][1]['headers'] );
		self::assertArrayNotHasKey( 'Accept', $requests[2][1]['headers'] );
		self::assertArrayNotHasKey( $expected_header_name, $requests[3][1]['headers'] );
		self::assertArrayNotHasKey( 'Accept', $requests[3][1]['headers'] );
		// Post-download prospective inspection binds observed SHA-256 and observed size while keeping digestless assurance honest.
		self::assertSame( $zip_sha256, $inspection['artifact_sha256'] );
		self::assertSame( strlen( $zip_bytes ), $inspection['artifact_size'] );
		self::assertFalse( $inspection['assurance_facts']['trusted_digest_source'] );
		self::assertFalse( $inspection['assurance_facts']['publication_immutable'] );
		self::assertFalse( $inspection['assurance_facts']['provenance_verified'] );
		self::assertNull( $inspection['commit_identity'] );
		self::assertSame( 'demo', $inspection['package_root'] );
		self::assertSame( 'demo.php', $inspection['main_file'] );
		$this->assert_temp_files_cleaned();
	}

	/** @return iterable<string,array{array<string,string>}> */
	public static function rejected_hop1_auth_headers(): iterable {
		yield 'Cookie forbidden' => array( array( 'Cookie' => 'session=abc' ) );
		yield 'Arbitrary header forbidden' => array( array( 'X-Api-Key' => 'secret' ) );
		yield 'Unsupported Authorization scheme' => array( array( 'Authorization' => 'Digest foo' ) );
		yield 'CRLF injection in Authorization' => array( array( 'Authorization' => "Bearer abc\r\nX-Injected: 1" ) );
		yield 'CRLF injection in Private-Token' => array( array( 'Private-Token' => "tok\nnext" ) );
	}

	/** @param array<string,string> $bad_headers */
	#[DataProvider( 'rejected_hop1_auth_headers' )]
	public function test_hop1_authorizer_rejects_disallowed_or_malformed_headers_without_network_io( array $bad_headers ): void {
		$service = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@10:2026-12-10T14:25:52Z',
				'artifact_size'       => null,
				'artifact_sha256'     => null,
				'assurance_facts'     => array(
					'provenance_verified'   => false,
					'publication_immutable' => false,
				),
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
					'authorize'       => static fn (): array => $bad_headers,
				),
			)
		);

		try {
			$service->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected ReleaseFailure for invalid Hop-1 auth headers.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'credential_unavailable', $failure->release_code );
			self::assertSame( 'credential_format_invalid', $failure->fault['reason'] ?? null );
			self::assertSame( 'not_applicable', $failure->cleanup_status );
		}
		self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		self::assertSame( array(), $GLOBALS['ran_github_temp_paths'] );
	}

	public function test_stage_invalid_closure_failure_codes_normalize_to_operation_failed(): void {
		$bad_list = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'   => false,
				'code' => 'package_incompatible',
			)
		);
		try {
			$bad_list->list_releases();
			self::fail( 'Expected ReleaseFailure.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
		}

		$bad_resolve = $this->custody_service(
			resolve_release: static fn (): array => array(
				'ok'   => false,
				'code' => 'release_changed',
			)
		);
		try {
			$bad_resolve->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected ReleaseFailure.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
		}
	}

	/** @return iterable<string,array{array<string,string>}> */
	public static function rejected_static_download_headers(): iterable {
		yield 'X-Api-Key forbidden' => array( array( 'X-Api-Key' => 'SECRET' ) );
		yield 'Job-Token forbidden' => array( array( 'Job-Token' => 'T' ) );
		yield 'User-Agent forbidden' => array( array( 'user-agent' => 'custom' ) );
		yield 'Accept with CRLF' => array( array( 'Accept' => "application/octet-stream\r\nX-Test: 1" ) );
	}

	/**
	 * @param array<string,string> $bad_static_headers
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'rejected_static_download_headers' )]
	public function test_static_download_headers_only_allow_validated_accept( array $bad_static_headers ): void {
		$service = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@10:2026-12-10T14:25:52Z',
				'artifact_size'       => null,
				'artifact_sha256'     => null,
				'assurance_facts'     => array(
					'provenance_verified'   => false,
					'publication_immutable' => false,
				),
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
					'headers'         => $bad_static_headers,
				),
			)
		);

		try {
			$service->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected package_incompatible for disallowed static header.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'package_incompatible', $failure->release_code );
		}
		self::assertSame( array(), $GLOBALS['ran_github_requests'] );
	}

	public function test_http_402_maps_to_closed_plan_feature_unavailable_on_list_and_download(): void {
		$list_402 = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'    => false,
				'code'  => 'plan_feature_unavailable',
				'fault' => array(
					'reason'      => 'plan_feature_unavailable',
					'http_status' => 402,
				),
			)
		);
		try {
			$list_402->list_releases();
			self::fail( 'Expected plan_feature_unavailable.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'plan_feature_unavailable', $failure->release_code );
			self::assertSame( 402, $failure->fault['http_status'] ?? null );
		}

		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 402 ),
				'headers'  => array(),
			),
		);
		$download_402                    = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@10:2026-12-10T14:25:52Z',
				'artifact_size'       => null,
				'artifact_sha256'     => null,
				'assurance_facts'     => array(
					'provenance_verified'   => false,
					'publication_immutable' => false,
				),
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
				),
			)
		);
		try {
			$download_402->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expected plan_feature_unavailable from download HTTP 402.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'plan_feature_unavailable', $failure->release_code );
			self::assertSame( 402, $failure->fault['http_status'] ?? null );
			self::assertSame( 'complete', $failure->cleanup_status );
		}
		$this->assert_temp_files_cleaned();
	}

	public function test_digestless_and_sizeless_native_manual_automatic_opt_in_and_owned_archive_binding(): void {
		$installed_dir = $this->tmp_dir . '/installed/demo';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create installed package fixture directory for unit test.
		mkdir( $installed_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write installed plugin fixture header for unit test.
		file_put_contents(
			$installed_dir . '/demo.php',
			"<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\nUpdate URI: https://bitbucket.org/acme/demo\n*/\n"
		);
		$zip_bytes = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );
		$zip_path  = $this->tmp_dir . '/acquired-demo.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write acquired ZIP fixture for unit test.
		file_put_contents( $zip_path, $zip_bytes );
		$zip_sha256 = hash( 'sha256', $zip_bytes );

		$descriptor = IdentityDescriptor::create( $this->digestless_descriptor_facts() );
		$adapter    = new ControllableReleaseAdapter( $descriptor, $zip_path, $this->tmp_dir );
		$binding    = array(
			'canonical_repository_locator' => 'acme/demo',
			'canonical_update_uri'         => 'https://bitbucket.org/acme/demo',
			'installed_package_identity'   => 'demo/demo.php',
			'maximum_artifact_bytes'       => 52428800,
			'network_id'                   => 1,
			'php_runtime_version'          => '8.2.0',
			'provider_code'                => 'bitbucket',
			'release_channel'              => 'stable',
			'source_identity'              => 'custom:booster-bitbucket',
			'stable_repository_identity'   => '{repo-uuid-1}',
			'target_type'                  => 'plugin',
			'theme_template'               => '',
			'update_policy'                => 'automatic',
			'wordpress_runtime_version'    => '6.8.0',
		);
		$config     = array(
			'headers'                    => array(
				'Author'      => '',
				'Description' => '',
				'Name'        => 'Demo',
				'PluginURI'   => '',
				'RequiresPHP' => '',
				'RequiresWP'  => '',
				'UpdateURI'   => 'https://bitbucket.org/acme/demo',
				'Version'     => '1.0.0',
			),
			'installed_directory'        => $installed_dir,
			'installed_package_identity' => 'demo/demo.php',
			'policy'                     => 'automatic',
			'target_type'                => 'plugin',
			'update_uri'                 => 'https://bitbucket.org/acme/demo',
		);
		$policy     = array(
			'archive_root'               => 'demo',
			'canonical_update_uri'       => 'https://bitbucket.org/acme/demo',
			'header_file'                => 'demo.php',
			'installed_package_identity' => 'demo/demo.php',
			'maximum_artifact_bytes'     => 52428800,
			'metadata_name'              => 'Demo',
			'php_runtime_version'        => '8.2.0',
			'provider_code'              => 'bitbucket',
			'repository_identity'        => '{repo-uuid-1}',
			'repository_locator'         => 'acme/demo',
			'target_type'                => 'plugin',
			'theme_template'             => '',
			'wordpress_runtime_version'  => '6.8.0',
		);

		// 1. Default (allow_mutable_automatic_updates=false): Manual eligible, zero discovery downloads, Automatic false.
		$updater_default = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase( 100 ), $policy );
		self::assertInstanceOf( NativePackageUpdater::class, $updater_default );
		$offer_default = $updater_default->filter_update(
			false,
			array(
				'Version'   => '1.0.0',
				'UpdateURI' => 'https://bitbucket.org/acme/demo',
			),
			'demo/demo.php',
			array()
		);
		self::assertIsArray( $offer_default );
		self::assertSame( '2.0.0', $offer_default['version'] );
		self::assertFalse( $offer_default['autoupdate'] );
		self::assertSame( 0, $adapter->acquire_calls );

		// 2. Opt-in (allow_mutable_automatic_updates=true): Automatic admitted and distinct binding_hash.
		$binding_opt_in = $binding + array( 'allow_mutable_automatic_updates' => true );
		$updater_opt_in = NativePackageUpdater::from_configuration( $config, $binding_opt_in, $adapter, new FakeOptionDatabase( 100 ), $policy );
		self::assertInstanceOf( NativePackageUpdater::class, $updater_opt_in );
		$offer_opt_in = $updater_opt_in->filter_update(
			false,
			array(
				'Version'   => '1.0.0',
				'UpdateURI' => 'https://bitbucket.org/acme/demo',
			),
			'demo/demo.php',
			array()
		);
		self::assertIsArray( $offer_opt_in );
		self::assertTrue( $offer_opt_in['autoupdate'] );
		self::assertNotSame( $offer_default['ran_wp_release_updater_binding_hash'], $offer_opt_in['ran_wp_release_updater_binding_hash'] );

		// 3. PackageIdentityValidator + InstallAttempt zero-copy binding with null digest & null size.
		$validator = new PackageIdentityValidator();
		$validated = $validator->validate( $descriptor, $policy, $zip_path, $zip_sha256, strlen( $zip_bytes ) );
		self::assertTrue( $validated->is_valid() );
		$identity = InstallAttempt::stat_identity( $zip_path, $descriptor, strlen( $zip_bytes ) );
		self::assertIsArray( $identity );
		$receipt = $validated->archive_proof( $descriptor, $zip_sha256, strlen( $zip_bytes ) );
		self::assertIsArray( $receipt );
		self::assertSame( $zip_sha256, $receipt['sha256'] );
		self::assertSame( strlen( $zip_bytes ), $receipt['size'] );
		$attempt = new InstallAttempt();
		$raw     = lstat( $zip_path );
		self::assertIsArray( $raw );
		$artifact = new TemporaryArtifact(
			$zip_path,
			$zip_sha256,
			array(
				'dev'   => (int) $raw['dev'],
				'ino'   => (int) $raw['ino'],
				'mode'  => (int) $raw['mode'],
				'nlink' => (int) $raw['nlink'],
				'uid'   => (int) $raw['uid'],
				'gid'   => (int) $raw['gid'],
				'size'  => (int) $raw['size'],
				'mtime' => (int) $raw['mtime'],
				'ctime' => (int) $raw['ctime'],
			)
		);
		$attempt->begin( $artifact, $zip_path, $identity, $receipt, false );
		self::assertTrue( $attempt->verify_archive_for_extraction( $zip_path, $descriptor ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up fixture archive.
		@unlink( $zip_path );
	}

	public function test_list_releases_preserves_diagnostics_and_sorts_all_items_above_40(): void {
		$items = array();
		for ( $i = 1; $i <= 35; ++$i ) {
			$items[] = array(
				'release_identity'      => 'rel-' . $i,
				'tag'                   => 'v1.0.' . $i,
				'prerelease'            => false,
				'draft'                 => false,
				'publication_immutable' => true,
				'published_at'          => '2026-12-01T00:00:00Z',
				'details_url'           => 'https://bitbucket.org/acme/demo/downloads',
			);
		}
		for ( $i = 1; $i <= 9; ++$i ) {
			$items[] = array(
				'release_identity'      => 'draft-' . $i,
				'tag'                   => 'v1.1.' . $i,
				'prerelease'            => false,
				'draft'                 => true,
				'publication_immutable' => true,
				'published_at'          => '2026-12-01T00:00:00Z',
				'details_url'           => 'https://bitbucket.org/acme/demo/downloads',
			);
		}
		$items[] = array(
			'release_identity'      => 'rel-newest',
			'tag'                   => 'v9.0.0',
			'prerelease'            => false,
			'draft'                 => false,
			'publication_immutable' => true,
			'published_at'          => '2026-12-02T00:00:00Z',
			'details_url'           => 'https://bitbucket.org/acme/demo/downloads',
		);

		$service = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'               => true,
				'candidates'       => $items,
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
			)
		);

		$result = $service->list_releases();
		self::assertSame( 'v9.0.0', $result['candidates'][0]['tag'] );
		self::assertCount( 8, $result['candidates'] );
		self::assertFalse( $result['search_exhausted'] );
		self::assertIsArray( $result['diagnostics'] );
		self::assertSame( 45, $result['diagnostics']['scanned_count'] );
		self::assertSame( 9, $result['diagnostics']['dropped_count'] );
		self::assertCount( 8, $result['diagnostics']['drops'] );
		self::assertTrue( $result['diagnostics']['truncated'] );

		$exhausted = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'               => true,
				'candidates'       => $items,
				'not_modified'     => false,
				'search_exhausted' => true,
			)
		)->list_releases();
		self::assertCount( 8, $exhausted['candidates'] );
		self::assertTrue( $exhausted['search_exhausted'] );
	}

	public function test_custom_resolve_release_derives_assurance_facts_and_rejects_unknown_keys(): void {
		$zip_bytes  = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );
		$zip_sha256 = hash( 'sha256', $zip_bytes );
		$commit     = str_repeat( 'c', 40 );

		// 1. Omitted assurance_facts defaults publication_immutable/provenance_verified to false and derives the rest.
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'file'     => $zip_bytes,
			),
		);
		$omitted                         = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => $commit,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@120',
				'artifact_size'       => strlen( $zip_bytes ),
				'artifact_sha256'     => $zip_sha256,
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
				),
			)
		)->inspect( 'v2.0.0', 'v2.0.0' );
		self::assertSame(
			array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => false,
				'publication_immutable'         => false,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			$omitted['assurance_facts']
		);

		// 2. Explicit publication_immutable/provenance_verified true survive with SHA-256 and cap to false when digestless.
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'file'     => $zip_bytes,
			),
		);
		$immutable                       = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@120',
				'artifact_size'       => strlen( $zip_bytes ),
				'artifact_sha256'     => $zip_sha256,
				'assurance_facts'     => array(
					'publication_immutable' => true,
					'provenance_verified'   => true,
				),
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
				),
			)
		)->inspect( 'v2.0.0', 'v2.0.0' );
		self::assertTrue( $immutable['assurance_facts']['publication_immutable'] );
		self::assertTrue( $immutable['assurance_facts']['provenance_verified'] );
		self::assertFalse( $immutable['assurance_facts']['exact_commit_identity'] );

		// 3. Retired derived keys and non-bool values in assurance_facts are rejected.
		foreach ( array(
			'retired key' => array( 'trusted_digest_source' => true ),
			'non-bool'    => array( 'publication_immutable' => 'yes' ),
			'non-array'   => 'invalid',
		) as $label => $bad_assurance ) {
			$service = $this->custody_service(
				resolve_release: static fn ( string $id, ?string $tag ): array => array(
					'ok'                  => true,
					'repository_identity' => '{repo-uuid-1}',
					'release_identity'    => $id,
					'tag'                 => $tag ?? 'v2.0.0',
					'prerelease'          => false,
					'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
					'commit_identity'     => null,
					'artifact_filename'   => 'demo-2.0.0.zip',
					'artifact_identity'   => 'demo-2.0.0.zip@120',
					'artifact_size'       => null,
					'artifact_sha256'     => null,
					'assurance_facts'     => $bad_assurance,
					'download'            => array(
						'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
						'allowed_origins' => array( 'https://api.bitbucket.org' ),
					),
				)
			);
			try {
				$service->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Expected package_incompatible for: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code, $label );
			}
		}
		$this->assert_temp_files_cleaned();
	}

	public function test_redirect_origins_and_max_redirects_enforce_bounded_cdn_hops(): void {
		$zip = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );

		$service = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@120',
				'artifact_size'       => strlen( $zip ),
				'artifact_sha256'     => hash( 'sha256', $zip ),
				'download'            => array(
					'url'              => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins'  => array( 'https://api.bitbucket.org' ),
					'redirect_origins' => array( 'https://api.bitbucket.org', 'https://cdn.example.test' ),
					'max_redirects'    => 1,
					'headers'          => array(
						'Accept'               => 'application/octet-stream',
						'X-GitHub-Api-Version' => '2026-03-10',
					),
					'authorize'        => static fn (): array => array( 'Authorization' => 'Bearer secret-token' ),
				),
			)
		);

		// 1. Hop-1 carries Accept, X-GitHub-Api-Version, and Authorization; Hop-2 on allowlisted CDN strips all three.
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://cdn.example.test/releases/demo-2.0.0.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '',
				'file'     => $zip,
			),
		);

		$inspection = $service->inspect( 'v2.0.0', 'v2.0.0' );
		self::assertSame( '2.0.0', $inspection['version'] );
		self::assertCount( 2, $GLOBALS['ran_github_requests'] );
		self::assertSame( '2026-03-10', $GLOBALS['ran_github_requests'][0][1]['headers']['X-GitHub-Api-Version'] );
		self::assertSame( 'Bearer secret-token', $GLOBALS['ran_github_requests'][0][1]['headers']['Authorization'] );
		self::assertSame( array( 'User-Agent' => 'ran-wp-release-updater' ), $GLOBALS['ran_github_requests'][1][1]['headers'] );

		// 2. Non-allowlisted hosts and relative Location values are refused without a second request.
		foreach ( array(
			'non-allowlisted host' => 'https://evil.example.test/releases/demo-2.0.0.zip',
			'relative path'        => '/downloads/demo-2.0.0.zip',
			'protocol relative'    => '//cdn.example.test/demo-2.0.0.zip',
		) as $label => $blocked_location ) {
			$GLOBALS['ran_github_requests']  = array();
			$GLOBALS['ran_github_responses'] = array(
				array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'location' => $blocked_location ),
					'body'     => '',
				),
			);
			try {
				$service->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Explicit redirect_origins must refuse: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code, $label );
				self::assertSame( 'redirect_blocked', $failure->fault['reason'] ?? null, $label );
				self::assertSame( 'complete', $failure->cleanup_status, $label );
				self::assertCount( 1, $GLOBALS['ran_github_requests'], $label );
			}
		}

		// 3. Exceeding max_redirects (1) is refused.
		$GLOBALS['ran_github_requests']  = array();
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://cdn.example.test/hop-1.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://cdn.example.test/hop-2.zip' ),
				'body'     => '',
			),
		);
		try {
			$service->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Exceeding max_redirects must be refused.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
			self::assertSame( 'redirect_blocked', $failure->fault['reason'] ?? null );
			self::assertSame( 'complete', $failure->cleanup_status );
		}

		// 4. Out-of-range/null max_redirects and explicit-null/empty/invalid redirect_origins fail closed before HTTP.
		$GLOBALS['ran_github_requests'] = array();
		$invalid_download_overrides     = array(
			'negative max_redirects'       => array( 'max_redirects' => -1 ),
			'max_redirects above 5'        => array( 'max_redirects' => 6 ),
			'string max_redirects'         => array( 'max_redirects' => '1' ),
			'null max_redirects'           => array( 'max_redirects' => null ),
			'null redirect_origins'        => array( 'redirect_origins' => null ),
			'empty redirect_origins'       => array( 'redirect_origins' => array() ),
			'non-443 redirect_origins'     => array( 'redirect_origins' => array( 'https://cdn.example.test:8443' ) ),
			'ip literal redirect_origins'  => array( 'redirect_origins' => array( 'https://1.2.3.4' ) ),
			'more than 8 redirect_origins' => array(
				'redirect_origins' => array(
					'https://a.example.test',
					'https://b.example.test',
					'https://c.example.test',
					'https://d.example.test',
					'https://e.example.test',
					'https://f.example.test',
					'https://g.example.test',
					'https://h.example.test',
					'https://i.example.test',
				),
			),
		);
		foreach ( $invalid_download_overrides as $label => $override ) {
			$bad = $this->custody_service(
				resolve_release: static fn ( string $id, ?string $tag ): array => array(
					'ok'                  => true,
					'repository_identity' => '{repo-uuid-1}',
					'release_identity'    => $id,
					'tag'                 => $tag ?? 'v2.0.0',
					'commit_identity'     => null,
					'artifact_filename'   => 'demo-2.0.0.zip',
					'artifact_identity'   => 'demo-2.0.0.zip@120',
					'artifact_size'       => null,
					'artifact_sha256'     => null,
					'download'            => array_merge(
						array(
							'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
							'allowed_origins' => array( 'https://api.bitbucket.org' ),
						),
						$override
					),
				)
			);
			try {
				$bad->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Invalid download redirect config must fail closed: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code, $label );
			}
		}
		self::assertSame( array(), $GLOBALS['ran_github_requests'] );
		$this->assert_temp_files_cleaned();
	}

	public function test_omitted_redirect_origins_allows_public_https_redirects_with_permanent_auth_stripping_and_guards(): void {
		$zip             = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );
		$authorize_calls = 0;
		$service         = $this->custody_service(
			resolve_release: static function ( string $id, ?string $tag ) use ( $zip, &$authorize_calls ): array {
				return array(
					'ok'                  => true,
					'repository_identity' => '{repo-uuid-1}',
					'release_identity'    => $id,
					'tag'                 => $tag ?? 'v2.0.0',
					'details_url'         => 'https://bitbucket.org/acme/demo/downloads',
					'commit_identity'     => null,
					'artifact_filename'   => 'demo-2.0.0.zip',
					'artifact_identity'   => 'demo-2.0.0.zip@120',
					'artifact_size'       => strlen( $zip ),
					'artifact_sha256'     => hash( 'sha256', $zip ),
					'download'            => array(
						'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
						'allowed_origins' => array( 'https://api.bitbucket.org' ),
						'headers'         => array(
							'Accept'               => 'application/octet-stream',
							'X-GitHub-Api-Version' => '2026-03-10',
						),
						'authorize'       => static function () use ( &$authorize_calls ): array {
							++$authorize_calls;
							return array(
								'Authorization' => 'Bearer secret-token',
								'Private-Token' => 'glpat-secret',
							);
						},
					),
				);
			}
		);

		// 1. Cross-host public HTTPS 302 succeeds, strips credentials/provider headers on Hop 2, and never restores them even if Hop 3 bounces back to the first host.
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://bbuseruploads.s3.amazonaws.com/signed/demo-2.0.0.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://api.bitbucket.org/final/demo-2.0.0.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '',
				'file'     => $zip,
			),
		);

		$inspection = $service->inspect( 'v2.0.0', 'v2.0.0' );
		self::assertSame( '2.0.0', $inspection['version'] );
		self::assertSame( 1, $authorize_calls );
		self::assertCount( 3, $GLOBALS['ran_github_requests'] );
		self::assertSame( 'Bearer secret-token', $GLOBALS['ran_github_requests'][0][1]['headers']['Authorization'] );
		self::assertSame( 'glpat-secret', $GLOBALS['ran_github_requests'][0][1]['headers']['Private-Token'] );
		self::assertSame( 'application/octet-stream', $GLOBALS['ran_github_requests'][0][1]['headers']['Accept'] );
		self::assertSame( '2026-03-10', $GLOBALS['ran_github_requests'][0][1]['headers']['X-GitHub-Api-Version'] );
		self::assertSame( array( 'User-Agent' => 'ran-wp-release-updater' ), $GLOBALS['ran_github_requests'][1][1]['headers'] );
		self::assertSame( array( 'User-Agent' => 'ran-wp-release-updater' ), $GLOBALS['ran_github_requests'][2][1]['headers'] );

		// 2. Same-host redirect preserves headers when redirect_origins is omitted.
		$GLOBALS['ran_github_requests']  = array();
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://api.bitbucket.org/redirected/demo-2.0.0.zip' ),
				'body'     => '',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '',
				'file'     => $zip,
			),
		);
		self::assertSame( '2.0.0', $service->inspect( 'v2.0.0', 'v2.0.0' )['version'] );
		self::assertCount( 2, $GLOBALS['ran_github_requests'] );
		self::assertSame( 'Bearer secret-token', $GLOBALS['ran_github_requests'][1][1]['headers']['Authorization'] );
		self::assertSame( 'glpat-secret', $GLOBALS['ran_github_requests'][1][1]['headers']['Private-Token'] );

		// 3. Unsafe targets (HTTP downgrade, relative URLs, non-443 ports, IP literals, localhost, userinfo, punycode, fragments, and disallowed DNS records) fail closed.
		$dns_fixtures = array(
			'private-a.example.test'          => array( 'A', '10.0.0.1' ),
			'metadata-a.example.test'         => array( 'A', '169.254.169.254' ),
			'mapped-private.example.test'     => array( 'AAAA', '::ffff:10.0.0.1' ),
			'cgnat-start.example.test'        => array( 'A', '100.64.0.1' ),
			'cgnat-metadata.example.test'     => array( 'A', '100.100.100.200' ),
			'cgnat-end.example.test'          => array( 'A', '100.127.255.254' ),
			'multicast-v4.example.test'       => array( 'A', '224.0.0.1' ),
			'multicast-v4-end.example.test'   => array( 'A', '239.255.255.255' ),
			'doc-testnet1.example.test'       => array( 'A', '192.0.2.1' ),
			'doc-testnet2.example.test'       => array( 'A', '198.51.100.1' ),
			'doc-testnet3.example.test'       => array( 'A', '203.0.113.1' ),
			'sixtofour-priv.example.test'     => array( 'AAAA', '2002:0a00:0001::1' ),
			'sixtofour-cgnat.example.test'    => array( 'AAAA', '2002:6440:0001::1' ),
			'sixtofour-mcast.example.test'    => array( 'AAAA', '2002:e000:0001::1' ),
			'sixtofour-doc.example.test'      => array( 'AAAA', '2002:c000:0201::1' ),
			'nat64-priv.example.test'         => array( 'AAAA', '64:ff9b::a00:1' ),
			'nat64-cgnat.example.test'        => array( 'AAAA', '64:ff9b::6440:1' ),
			'multicast-v6.example.test'       => array( 'AAAA', 'ff02::1' ),
			'doc-v6.example.test'             => array( 'AAAA', '2001:db8::1' ),
			'public-below-cgnat.example.test' => array( 'A', '100.63.255.255' ),
			'public-above-cgnat.example.test' => array( 'A', '100.128.0.1' ),
			'public-sixtofour.example.test'   => array( 'AAAA', '2002:5db8:d822::1' ),
			'public-nat64.example.test'       => array( 'AAAA', '64:ff9b::141a:9cd2' ),
		);
		foreach ( $dns_fixtures as $host => list( $type, $addr ) ) {
			$GLOBALS['ran_dns_records_by_host'][ $host ] = array(
				array(
					'type'                        => $type,
					'A' === $type ? 'ip' : 'ipv6' => $addr,
				),
			);
		}
		$blocked_locations = array(
			'http downgrade'      => 'http://cdn.example.test/demo-2.0.0.zip',
			'relative path'       => '/downloads/demo-2.0.0.zip',
			'protocol relative'   => '//cdn.example.test/demo-2.0.0.zip',
			'non-443 port'        => 'https://cdn.example.test:8443/demo-2.0.0.zip',
			'public ipv4 literal' => 'https://93.184.216.34/demo-2.0.0.zip',
			'loopback ipv4'       => 'https://127.0.0.1/demo-2.0.0.zip',
			'ipv6 literal'        => 'https://[2606:4700:4700::1111]/demo-2.0.0.zip',
			'localhost'           => 'https://localhost/demo-2.0.0.zip',
			'userinfo'            => 'https://user:pass@cdn.example.test/demo-2.0.0.zip',
			'punycode host'       => 'https://xn--example-9h2c.test/demo-2.0.0.zip',
			'fragment'            => 'https://cdn.example.test/demo-2.0.0.zip#frag',
			'private dns A'       => 'https://private-a.example.test/demo-2.0.0.zip',
			'link-local metadata' => 'https://metadata-a.example.test/demo-2.0.0.zip',
			'ipv4-mapped private' => 'https://mapped-private.example.test/demo-2.0.0.zip',
			'cgnat start'         => 'https://cgnat-start.example.test/demo-2.0.0.zip',
			'cgnat metadata'      => 'https://cgnat-metadata.example.test/demo-2.0.0.zip',
			'cgnat end'           => 'https://cgnat-end.example.test/demo-2.0.0.zip',
			'ipv4 multicast'      => 'https://multicast-v4.example.test/demo-2.0.0.zip',
			'ipv4 multicast end'  => 'https://multicast-v4-end.example.test/demo-2.0.0.zip',
			'doc test-net-1'      => 'https://doc-testnet1.example.test/demo-2.0.0.zip',
			'doc test-net-2'      => 'https://doc-testnet2.example.test/demo-2.0.0.zip',
			'doc test-net-3'      => 'https://doc-testnet3.example.test/demo-2.0.0.zip',
			'6to4 private ipv4'   => 'https://sixtofour-priv.example.test/demo-2.0.0.zip',
			'6to4 cgnat ipv4'     => 'https://sixtofour-cgnat.example.test/demo-2.0.0.zip',
			'6to4 multicast ipv4' => 'https://sixtofour-mcast.example.test/demo-2.0.0.zip',
			'6to4 doc ipv4'       => 'https://sixtofour-doc.example.test/demo-2.0.0.zip',
			'nat64 private ipv4'  => 'https://nat64-priv.example.test/demo-2.0.0.zip',
			'nat64 cgnat ipv4'    => 'https://nat64-cgnat.example.test/demo-2.0.0.zip',
			'ipv6 multicast'      => 'https://multicast-v6.example.test/demo-2.0.0.zip',
			'ipv6 doc'            => 'https://doc-v6.example.test/demo-2.0.0.zip',
		);
		foreach ( $blocked_locations as $label => $location ) {
			$GLOBALS['ran_github_requests']  = array();
			$GLOBALS['ran_github_responses'] = array(
				array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'location' => $location ),
					'body'     => '',
				),
			);
			try {
				$service->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Unsafe redirect target must fail closed: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code, $label );
				self::assertSame( 'redirect_blocked', $failure->fault['reason'] ?? null, $label );
				self::assertSame( 'complete', $failure->cleanup_status, $label );
				self::assertCount( 1, $GLOBALS['ran_github_requests'], $label );
			}
		}

		// Public boundary addresses adjacent to CGNAT and public-embedded 6to4/NAT64 IPv6 records remain accepted.
		foreach ( array(
			'public below cgnat' => 'https://public-below-cgnat.example.test/demo-2.0.0.zip',
			'public above cgnat' => 'https://public-above-cgnat.example.test/demo-2.0.0.zip',
			'public 6to4'        => 'https://public-sixtofour.example.test/demo-2.0.0.zip',
			'public nat64'       => 'https://public-nat64.example.test/demo-2.0.0.zip',
		) as $label => $allowed_location ) {
			$GLOBALS['ran_github_requests']  = array();
			$GLOBALS['ran_github_responses'] = array(
				array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'location' => $allowed_location ),
					'body'     => '',
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => '',
					'file'     => $zip,
				),
			);
			self::assertSame( '2.0.0', $service->inspect( 'v2.0.0', 'v2.0.0' )['version'], $label );
			self::assertCount( 2, $GLOBALS['ran_github_requests'], $label );
		}

		// 4. Exceeding the default 5-hop cap (a 6th redirect) fails closed before sending a 7th request.
		$GLOBALS['ran_github_requests']  = array();
		$GLOBALS['ran_github_responses'] = array();
		for ( $hop = 1; $hop <= 6; ++$hop ) {
			$GLOBALS['ran_github_responses'][] = array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://hop-' . $hop . '.example.test/demo-2.0.0.zip' ),
				'body'     => '',
			);
		}
		try {
			$service->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'A sixth redirect hop must fail closed under the default 5-hop cap.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
			self::assertSame( 'redirect_blocked', $failure->fault['reason'] ?? null );
			self::assertSame( 'complete', $failure->cleanup_status );
			self::assertCount( 6, $GLOBALS['ran_github_requests'] );
		}

		// 5. Expired signed URL on Hop-2 still reports signed_url_expired when redirect_origins is omitted.
		$GLOBALS['ran_github_requests']  = array();
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => 'https://bbuseruploads.s3.amazonaws.com/signed/demo-2.0.0.zip?X-Amz-Date=20200101T000000Z&X-Amz-Expires=60&X-Amz-Signature=deadbeef' ),
				'body'     => '',
			),
		);
		try {
			$service->inspect( 'v2.0.0', 'v2.0.0' );
			self::fail( 'Expired signed redirect target must fail with signed_url_expired.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
			self::assertSame( 'signed_url_expired', $failure->fault['reason'] ?? null );
			self::assertSame( 'complete', $failure->cleanup_status );
			self::assertCount( 1, $GLOBALS['ran_github_requests'] );
		}

		$this->assert_temp_files_cleaned();
	}

	public function test_download_phase_classifies_403_and_429_rate_limit_headers(): void {
		$service = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@120',
				'artifact_size'       => null,
				'artifact_sha256'     => null,
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
				),
			)
		);

		$cases = array(
			'403 primary zero remaining' => array(
				403,
				array(
					'x-ratelimit-remaining' => '0',
					'x-ratelimit-reset'     => (string) ( time() + 120 ),
				),
				'rate_limited',
			),
			'403 secondary retry-after'  => array(
				403,
				array( 'retry-after' => '45' ),
				'rate_limited_secondary',
			),
			'429 retry-after'            => array(
				429,
				array( 'retry-after' => '90' ),
				'rate_limited',
			),
		);
		foreach ( $cases as $label => $case ) {
			$GLOBALS['ran_github_responses'] = array(
				array(
					'response' => array( 'code' => $case[0] ),
					'headers'  => $case[1],
					'body'     => '',
				),
			);
			try {
				$service->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Expected rate_limited for: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'rate_limited', $failure->release_code, $label );
				self::assertSame( $case[2], $failure->fault['reason'] ?? null, $label );
				self::assertSame( 'complete', $failure->cleanup_status, $label );
				self::assertIsInt( $failure->retry_after, $label );
				self::assertGreaterThan( 0, $failure->retry_after, $label );
			}
		}
		$this->assert_temp_files_cleaned();
	}

	public function test_custom_source_preserves_blocked_by_site_and_credential_missing_fault_reasons(): void {
		foreach (
			array(
				'blocked_by_site'    => array( 'operation_failed', 'blocked_by_site' ),
				'credential_missing' => array( 'credential_unavailable', 'credential_missing' ),
			) as $label => list( $code, $reason )
		) {
			$service = $this->custody_service(
				list_releases: static fn (): array => array(
					'ok'    => false,
					'code'  => $code,
					'fault' => array(
						'reason'             => $reason,
						'credential_present' => false,
					),
				),
				resolve_release: static fn (): array => array(
					'ok'   => false,
					'code' => 'operation_failed',
				)
			);
			try {
				$service->list();
				self::fail( 'Expected failure for ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( $code, $failure->release_code, $label );
				self::assertSame( $reason, $failure->fault['reason'] ?? null, $label );
				self::assertFalse( $failure->fault['credential_present'] ?? null, $label );
			}
		}
	}

	public function test_list_releases_merges_optional_diagnostics_and_rejects_malformed_diagnostics(): void {
		$service = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'               => true,
				'candidates'       => array(),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
				'diagnostics'      => array(
					'scanned_count' => 2,
					'dropped_count' => 1,
					'drops'         => array(
						array(
							'release_identity' => 'v1.9.0',
							'tag'              => 'not-semver',
							'reason'           => 'tag_not_version',
						),
					),
					'truncated'     => false,
				),
			)
		);
		$result  = $service->list_releases();
		self::assertSame(
			array(
				'scanned_count' => 2,
				'dropped_count' => 1,
				'drops'         => array(
					array(
						'release_identity' => 'v1.9.0',
						'tag'              => 'not-semver',
						'reason'           => 'tag_not_version',
					),
				),
				'truncated'     => false,
			),
			$result['diagnostics']
		);

		$bad_diagnostics_cases = array(
			'non-array'               => 'not-an-array',
			'unscreened reason text'  => array(
				'scanned_count' => 1,
				'dropped_count' => 1,
				'drops'         => array(
					array(
						'release_identity' => '1',
						'tag'              => 'v1.0.0',
						'reason'           => 'Bearer unscreened_free_text',
					),
				),
				'truncated'     => false,
			),
			'dropped exceeds scanned' => array(
				'scanned_count' => 1,
				'dropped_count' => 2,
				'drops'         => array(
					array(
						'release_identity' => '1',
						'tag'              => 'v1.0.0',
						'reason'           => 'tag_not_version',
					),
					array(
						'release_identity' => '2',
						'tag'              => 'v1.0.1',
						'reason'           => 'tag_not_version',
					),
				),
				'truncated'     => false,
			),
			'mismatched drop count'   => array(
				'scanned_count' => 3,
				'dropped_count' => 2,
				'drops'         => array(
					array(
						'release_identity' => '1',
						'tag'              => 'v1.0.0',
						'reason'           => 'tag_not_version',
					),
				),
				'truncated'     => false,
			),
			'mismatched truncated'    => array(
				'scanned_count' => 1,
				'dropped_count' => 1,
				'drops'         => array(
					array(
						'release_identity' => '1',
						'tag'              => 'v1.0.0',
						'reason'           => 'tag_not_version',
					),
				),
				'truncated'     => true,
			),
		);
		foreach ( $bad_diagnostics_cases as $label => $bad_diagnostics ) {
			$malformed = $this->custody_service(
				list_releases: static fn (): array => array(
					'ok'               => true,
					'candidates'       => array(),
					'conditional'      => array(
						'etag'          => null,
						'last_modified' => null,
					),
					'not_modified'     => false,
					'rate_limit'       => array(
						'limited'     => false,
						'remaining'   => null,
						'reset_at'    => null,
						'retry_after' => 0,
					),
					'search_exhausted' => false,
					'diagnostics'      => $bad_diagnostics,
				)
			);
			try {
				$malformed->list_releases();
				self::fail( 'Malformed diagnostics must fail closed: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code, $label );
			}
		}

		// scanned_count < dropped_count + count(raw_candidates) must also fail closed instead of silently rewriting counts.
		$understated = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'               => true,
				'candidates'       => array(
					array(
						'release_identity' => 'v2.0.0',
						'tag'              => 'v2.0.0',
						'published_at'     => '2026-12-10T14:25:52Z',
					),
				),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
				'diagnostics'      => array(
					'scanned_count' => 1,
					'dropped_count' => 1,
					'drops'         => array(
						array(
							'release_identity' => '1',
							'tag'              => 'bad',
							'reason'           => 'tag_not_version',
						),
					),
					'truncated'     => false,
				),
			)
		);
		try {
			$understated->list_releases();
			self::fail( 'Understated scanned_count must fail closed.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'operation_failed', $failure->release_code );
		}
	}

	public function test_resolve_release_receives_locked_descriptor_facts_only_on_acquire_installed(): void {
		$zip      = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );
		$captured = array();

		$service = $this->custody_service(
			resolve_release: static function ( string $id, ?string $tag, ?array $locked_facts = null ) use ( $zip, &$captured ): array {
				$captured[] = $locked_facts;
				return array(
					'ok'                  => true,
					'repository_identity' => '{repo-uuid-1}',
					'release_identity'    => $id,
					'tag'                 => $tag ?? 'v2.0.0',
					'commit_identity'     => null,
					'artifact_filename'   => 'demo-2.0.0.zip',
					'artifact_identity'   => 'demo-2.0.0.zip@120',
					'artifact_size'       => strlen( $zip ),
					'artifact_sha256'     => hash( 'sha256', $zip ),
					'download'            => array(
						'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
						'allowed_origins' => array( 'https://api.bitbucket.org' ),
					),
				);
			}
		);

		$descriptor = $service->inspect_installed( 'demo/demo.php', 'v2.0.0', 'v2.0.0' );
		self::assertCount( 1, $captured );
		self::assertNull( $captured[0] );

		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '',
				'file'     => $zip,
			),
		);

		$artifact = $service->acquire_installed( $descriptor );
		try {
			self::assertCount( 2, $captured );
			self::assertIsArray( $captured[1] );
			self::assertSame( 'demo-2.0.0.zip@120', $captured[1]['artifact_identity'] );
			self::assertSame( 'v2.0.0', $captured[1]['release_identity'] );
		} finally {
			$artifact->discard();
		}
		$this->assert_temp_files_cleaned();
	}

	public function test_omitted_optional_fields_use_defaults_while_explicit_null_boolean_fields_fail_closed(): void {
		$zip = $this->build_plugin_zip( 'demo', 'demo.php', '2.0.0', 'https://bitbucket.org/acme/demo' );

		// 1. list_releases(): omitting prerelease, publication_immutable, details_url applies defaults; explicit null drops the candidate.
		$listed = $this->custody_service(
			list_releases: static fn (): array => array(
				'ok'               => true,
				'candidates'       => array(
					array(
						'release_identity' => 'v2.0.0',
						'tag'              => 'v2.0.0',
						'published_at'     => '2026-12-10T14:25:52Z',
					),
					array(
						'release_identity' => 'v2.0.1',
						'tag'              => 'v2.0.1',
						'published_at'     => '2026-12-10T14:25:52Z',
						'prerelease'       => null,
					),
					array(
						'release_identity'      => 'v2.0.2',
						'tag'                   => 'v2.0.2',
						'published_at'          => '2026-12-10T14:25:52Z',
						'publication_immutable' => null,
					),
					array(
						'release_identity' => 'v2.0.3',
						'tag'              => 'v2.0.3',
						'published_at'     => '2026-12-10T14:25:52Z',
						'details_url'      => null,
					),
				),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
			)
		)->list_releases();
		self::assertCount( 1, $listed['candidates'] );
		self::assertSame( 'v2.0.0', $listed['candidates'][0]['release_identity'] );
		self::assertFalse( $listed['candidates'][0]['prerelease'] );
		self::assertFalse( $listed['candidates'][0]['publication_immutable'] );
		self::assertSame( 'https://bitbucket.org/acme/demo', $listed['candidates'][0]['details_url'] );
		self::assertSame( 3, $listed['diagnostics']['dropped_count'] ?? null );

		// 2. resolve_release(): omitting prerelease and assurance_facts.publication_immutable succeeds with defaults.
		$service                         = $this->custody_service(
			resolve_release: static fn ( string $id, ?string $tag ): array => array(
				'ok'                  => true,
				'repository_identity' => '{repo-uuid-1}',
				'release_identity'    => $id,
				'tag'                 => $tag ?? 'v2.0.0',
				'commit_identity'     => null,
				'artifact_filename'   => 'demo-2.0.0.zip',
				'artifact_identity'   => 'demo-2.0.0.zip@120',
				'artifact_size'       => strlen( $zip ),
				'artifact_sha256'     => hash( 'sha256', $zip ),
				'assurance_facts'     => array(),
				'download'            => array(
					'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
					'allowed_origins' => array( 'https://api.bitbucket.org' ),
				),
			)
		);
		$GLOBALS['ran_github_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '',
				'file'     => $zip,
			),
		);

		$installed_facts = $service->inspect_installed( 'demo/demo.php', 'v2.0.0', 'v2.0.0' )->to_array();
		self::assertFalse( $installed_facts['prerelease'] );
		self::assertFalse( $installed_facts['assurance_facts']['publication_immutable'] );
		$facts = $service->inspect( 'v2.0.0', 'v2.0.0' );
		self::assertFalse( $facts['assurance_facts']['publication_immutable'] );

		// 3. resolve_release(): explicit null for prerelease, details_url, or publication_immutable MUST still fail closed (never defaulted).
		foreach (
			array(
				'explicit null prerelease'            => array( 'prerelease' => null ),
				'explicit null details_url'           => array( 'details_url' => null ),
				'explicit null publication_immutable' => array( 'assurance_facts' => array( 'publication_immutable' => null ) ),
			) as $label => $override
		) {
			$bad = $this->custody_service(
				resolve_release: static fn ( string $id, ?string $tag ): array => array_merge(
					array(
						'ok'                  => true,
						'repository_identity' => '{repo-uuid-1}',
						'release_identity'    => $id,
						'tag'                 => $tag ?? 'v2.0.0',
						'commit_identity'     => null,
						'artifact_filename'   => 'demo-2.0.0.zip',
						'artifact_identity'   => 'demo-2.0.0.zip@120',
						'artifact_size'       => strlen( $zip ),
						'artifact_sha256'     => hash( 'sha256', $zip ),
						'download'            => array(
							'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/demo/downloads/demo-2.0.0.zip',
							'allowed_origins' => array( 'https://api.bitbucket.org' ),
						),
					),
					$override
				)
			);
			try {
				$bad->inspect( 'v2.0.0', 'v2.0.0' );
				self::fail( 'Explicit null must fail closed for: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code, $label );
			}
		}
		$this->assert_temp_files_cleaned();
	}

	public function test_custom_source_invalid_argument_exception_wraps_as_operation_failed_while_invalid_release_envelope_preserves_contract(): void {
		$throwing = $this->custody_service(
			resolve_release: static function (): array {
				throw new InvalidArgumentException( 'Internal source bug.' );
			}
		);
		foreach (
			array(
				'inspect'           => static fn () => $throwing->inspect( 'v2.0.0', 'v2.0.0' ),
				'acquire'           => static fn () => $throwing->acquire( 'v2.0.0', 'v2.0.0', null ),
				'inspect_installed' => static fn () => $throwing->inspect_installed( 'demo/demo.php', 'v2.0.0', 'v2.0.0' ),
			) as $label => $call
		) {
			try {
				$call();
				self::fail( 'Expected operation_failed for throwing custom source on: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'operation_failed', $failure->release_code, $label );
			}
		}

		// Custom sources returning invalid_release keep ReleaseFailure with full fault intact across every entry point.
		$custom_envelope = $this->custody_service(
			resolve_release: static fn (): array => array(
				'ok'    => false,
				'code'  => 'invalid_release',
				'fault' => array(
					'reason'      => 'http_422',
					'http_status' => 422,
				),
			)
		);
		foreach (
			array(
				'inspect'           => static fn () => $custom_envelope->inspect( 'v2.0.0', 'v2.0.0' ),
				'acquire'           => static fn () => $custom_envelope->acquire( 'v2.0.0', 'v2.0.0', null ),
				'inspect_installed' => static fn () => $custom_envelope->inspect_installed( 'demo/demo.php', 'v2.0.0', 'v2.0.0' ),
			) as $label => $call
		) {
			try {
				$call();
				self::fail( 'Expected invalid_release ReleaseFailure on: ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'invalid_release', $failure->release_code, $label );
				self::assertSame( 422, $failure->fault['http_status'] ?? null, $label );
				self::assertSame( 'http_422', $failure->fault['reason'] ?? null, $label );
			}
		}

		// Built-in sources returning invalid_release keep ReleaseFailure on inspect()/acquire() and throw InvalidArgumentException on typed callers.
		$builtin = new ReleaseCustodyService(
			array(
				'canonical_repository_locator' => 'acme/demo',
				'canonical_update_uri'         => 'https://github.com/acme/demo',
				'maximum_artifact_bytes'       => 52428800,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'github',
				'release_channel'              => 'stable',
				'source_identity'              => 'builtin:github',
				'stable_repository_identity'   => '99',
				'target_type'                  => 'plugin',
				'web_origin'                   => 'https://github.com',
				'wordpress_runtime_version'    => '6.8.0',
			),
			static fn (): array => array(
				'ok'               => true,
				'candidates'       => array(),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
			),
			static fn (): array => array(
				'ok'   => false,
				'code' => 'invalid_release',
			)
		);
		foreach (
			array(
				'inspect' => static fn () => $builtin->inspect( 'v2.0.0', 'v2.0.0' ),
				'acquire' => static fn () => $builtin->acquire( 'v2.0.0', 'v2.0.0', null ),
			) as $label => $call
		) {
			try {
				$call();
				self::fail( 'Expected invalid_release on builtin ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'invalid_release', $failure->release_code, $label );
			}
		}
		foreach (
			array(
				'inspect_installed' => static fn () => $builtin->inspect_installed( 'demo/demo.php', 'v2.0.0', 'v2.0.0' ),
			) as $label => $call
		) {
			try {
				$call();
				self::fail( 'Expected InvalidArgumentException on builtin ' . $label );
			} catch ( InvalidArgumentException $exception ) {
				self::assertInstanceOf( ReleaseFailure::class, $exception->getPrevious(), $label );
			}
		}
	}

	/** @return array<string,mixed> */
	private function digestless_descriptor_facts(): array {
		return array(
			'artifact_filename'          => 'demo-2.0.0.zip',
			'artifact_identity'          => 'demo-2.0.0.zip@512:2026-12-10T14:25:52Z',
			'artifact_sha256'            => null,
			'artifact_size'              => null,
			'assurance_facts'            => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => false,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => false,
				'publication_immutable'         => false,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => false,
			),
			'canonical_update_uri'       => 'https://bitbucket.org/acme/demo',
			'channel'                    => 'stable',
			'commit_identity'            => null,
			'installed_package_identity' => 'demo/demo.php',
			'prerelease'                 => false,
			'provider_code'              => 'bitbucket',
			'release_identity'           => 'v2.0.0',
			'repository_identity'        => '{repo-uuid-1}',
			'repository_locator'         => 'acme/demo',
			'tag'                        => 'v2.0.0',
			'target_type'                => 'plugin',
			'version'                    => '2.0.0',
		);
	}

	private function custody_service( ?callable $list_releases = null, ?callable $resolve_release = null ): ReleaseCustodyService {
		return new ReleaseCustodyService(
			array(
				'canonical_repository_locator' => 'acme/demo',
				'canonical_update_uri'         => 'https://bitbucket.org/acme/demo',
				'maximum_artifact_bytes'       => 52428800,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'bitbucket',
				'release_channel'              => 'stable',
				'source_identity'              => 'custom:booster-bitbucket',
				'stable_repository_identity'   => '{repo-uuid-1}',
				'target_type'                  => 'plugin',
				'web_origin'                   => 'https://bitbucket.org',
				'wordpress_runtime_version'    => '6.8.0',
			),
			$list_releases ?? static fn (): array => array(
				'ok'               => true,
				'candidates'       => array(),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
			),
			$resolve_release ?? static fn (): array => array(
				'ok'   => false,
				'code' => 'release_unavailable',
			)
		);
	}

	private function build_plugin_zip( string $root, string $main_file, string $version, string $update_uri ): string {
		$zip_file = $this->tmp_dir . '/build-' . bin2hex( random_bytes( 4 ) ) . '.zip';
		$zip      = new \ZipArchive();
		self::assertTrue( true === $zip->open( $zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		$zip->addFromString(
			$root . '/' . $main_file,
			"<?php\n/*\nPlugin Name: Demo\nVersion: {$version}\nUpdate URI: {$update_uri}\n*/\n"
		);
		$zip->close();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read locally built test ZIP fixture bytes.
		$bytes = file_get_contents( $zip_file );
		self::assertIsString( $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local test ZIP fixture.
		unlink( $zip_file );
		return $bytes;
	}

	private function assert_temp_files_cleaned(): void {
		foreach ( $GLOBALS['ran_github_temp_paths'] ?? array() as $path ) {
			if ( is_string( $path ) ) {
				self::assertFileDoesNotExist( $path );
			}
		}
	}

	public function test_allocate_temp_file_uses_random_hex_name_guards_wp_content_fallback_and_cleans_on_shutdown(): void {
		$content_dir = $this->tmp_dir . '/wp-content';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated fake wp-content dir for unit test.
		mkdir( $content_dir, 0700, true );
		$script = $this->tmp_dir . '/temp-guard-probe.php';
		$repo   = dirname( __DIR__, 2 );
		$code   = "<?php\n"
			. "declare(strict_types=1);\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
			. 'define("WP_CONTENT_DIR", ' . var_export( $content_dir, true ) . ");\n"
			. "function get_temp_dir(): string { return WP_CONTENT_DIR . '/'; }\n"
			. "\$GLOBALS['seen_name'] = null;\n"
			. "\$GLOBALS['seen_dir'] = null;\n"
			. "function wp_tempnam(string \$filename = '', string \$dir = ''): string|false {\n"
			. "    \$GLOBALS['seen_name'] = \$filename;\n"
			. "    \$GLOBALS['seen_dir'] = \$dir;\n"
			. "    \$target = rtrim(\$dir !== '' ? \$dir : get_temp_dir(), '/\\\\') . '/' . \$filename;\n"
			. "    file_put_contents(\$target, '');\n"
			. "    return \$target;\n"
			. "}\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
			. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
			. "list(\$path, \$id) = \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::allocate_temp_file('predictable-plugin-1.0.0.zip');\n"
			. "echo json_encode([\n"
			. "    'seen_name' => \$GLOBALS['seen_name'],\n"
			. "    'seen_dir'  => \$GLOBALS['seen_dir'],\n"
			. "    'path'      => \$path,\n"
			. "    'existed'   => is_file(\$path),\n"
			. "], JSON_THROW_ON_ERROR);\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
		file_put_contents( $script, $code );
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess to verify shutdown cleanup and WP_CONTENT_DIR guard.
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$decoded = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertIsString( $decoded['seen_name'] ?? null );
		self::assertStringNotContainsString( 'predictable-plugin', $decoded['seen_name'] );
		self::assertMatchesRegularExpression( '/\Aran-ru-[0-9a-f]{32}\.tmp\z/', $decoded['seen_name'] );
		self::assertTrue( $decoded['existed'] ?? false );

		$guarded = $content_dir . '/ran-wp-release-updater-tmp';
		self::assertDirectoryExists( $guarded );
		self::assertFileExists( $guarded . '/.htaccess' );
		self::assertFileExists( $guarded . '/web.config' );
		self::assertFileExists( $guarded . '/index.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local test fixture guard file.
		self::assertStringContainsString( 'Require all denied', (string) file_get_contents( $guarded . '/.htaccess' ) );
		self::assertIsString( $decoded['path'] ?? null );
		self::assertFileDoesNotExist( $decoded['path'], 'Orphaned temp file must be removed by shutdown cleanup.' );

		// Subprocess 2: Writable nested temp dir beneath read-only WP_CONTENT_DIR succeeds without writing to content root.
		$ro_content = $this->tmp_dir . '/ro-wp-content';
		$nested_tmp = $ro_content . '/uploads/tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated nested temp dir under read-only wp-content.
		mkdir( $nested_tmp, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make wp-content root read-only while leaving nested temp dir writable.
		chmod( $ro_content, 0555 );
		try {
			$nested_script = $this->tmp_dir . '/nested-temp-probe.php';
			$nested_code   = "<?php\n"
				. "declare(strict_types=1);\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'define("WP_CONTENT_DIR", ' . var_export( $ro_content, true ) . ");\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'function get_temp_dir(): string { return ' . var_export( $nested_tmp . '/', true ) . "; }\n"
				. "function wp_tempnam(string \$filename = '', string \$dir = ''): string|false {\n"
				. "    \$target = rtrim(\$dir !== '' ? \$dir : get_temp_dir(), '/\\\\') . '/' . \$filename;\n"
				. "    file_put_contents(\$target, '');\n"
				. "    return \$target;\n"
				. "}\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
				. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
				. "list(\$path, \$id) = \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::allocate_temp_file('nested.zip');\n"
				. "echo json_encode(['path' => \$path], JSON_THROW_ON_ERROR);\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
			file_put_contents( $nested_script, $nested_code );
			$nested_out    = array();
			$nested_status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $nested_script ) . ' 2>&1', $nested_out, $nested_status );
			self::assertSame( 0, $nested_status, implode( "\n", $nested_out ) );
			self::assertDirectoryExists( $nested_tmp . '/ran-wp-release-updater-tmp' );
			self::assertFileExists( $nested_tmp . '/ran-wp-release-updater-tmp/.htaccess' );
			self::assertDirectoryDoesNotExist( $ro_content . '/ran-wp-release-updater-tmp' );

			// Subprocess 3: Dangling symlink at guard file throws and does not create or clobber symlink target.
			$symlink_content = $this->tmp_dir . '/symlink-wp-content';
			$symlink_guarded = $symlink_content . '/ran-wp-release-updater-tmp';
			$outside_target  = $this->tmp_dir . '/outside-target.txt';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp dir for symlink guard test.
			mkdir( $symlink_guarded, 0700, true );
			symlink( $outside_target, $symlink_guarded . '/.htaccess' );
			$sym_script = $this->tmp_dir . '/symlink-guard-probe.php';
			$sym_code   = "<?php\n"
				. "declare(strict_types=1);\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'define("WP_CONTENT_DIR", ' . var_export( $symlink_content, true ) . ");\n"
				. "function get_temp_dir(): string { return WP_CONTENT_DIR . '/'; }\n"
				. "function wp_tempnam(string \$filename = '', string \$dir = ''): string|false { return false; }\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
				. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
				. "try {\n"
				. "    \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::allocate_temp_file('a.zip');\n"
				. "    echo 'UNEXPECTED';\n"
				. "} catch (\\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure \$e) {\n"
				. "    echo \$e->fault['reason'] ?? 'MISSING';\n"
				. "}\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
			file_put_contents( $sym_script, $sym_code );
			$sym_out    = array();
			$sym_status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $sym_script ) . ' 2>&1', $sym_out, $sym_status );
			self::assertSame( 0, $sym_status, implode( "\n", $sym_out ) );
			self::assertSame( 'temp_unwritable', trim( implode( "\n", $sym_out ) ) );
			self::assertFileDoesNotExist( $outside_target );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove dangling symlink before tearDown.
			unlink( $symlink_guarded . '/.htaccess' );

			// Subprocess 4: Overwritten TemporaryArtifact preserved by both discard() and shutdown cleanup.
			$custody_script = $this->tmp_dir . '/custody-shutdown-probe.php';
			$custody_dir    = $this->tmp_dir . '/custody-tmp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp dir for shutdown custody test.
			mkdir( $custody_dir, 0700, true );
			$custody_code = "<?php\n"
				. "declare(strict_types=1);\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'require_once ' . var_export( dirname( __DIR__ ) . '/Support/provider-dns-stub.php', true ) . ";\n"
				. "function wp_http_validate_url(string \$url): string { return \$url; }\n"
				. "function wp_remote_retrieve_response_code(array \$response): int { return (int) (\$response['response']['code'] ?? 0); }\n"
				. "function wp_remote_retrieve_headers(array \$response): array { return \$response['headers'] ?? []; }\n"
				. "function wp_remote_retrieve_header(array \$response, string \$header): string { return ''; }\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'function wp_tempnam(string $filename = "", string $dir = ""): string|false { $p = ' . var_export( $custody_dir, true ) . " . '/' . \$filename; file_put_contents(\$p, ''); return \$p; }\n"
				. "function wp_safe_remote_get(string \$url, array \$args = []): array {\n"
				. "    file_put_contents(\$args['filename'], 'original-archive-bytes');\n"
				. "    return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];\n"
				. "}\n"
				. "function is_wp_error(mixed \$thing): bool { return false; }\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
				. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
				. "\$artifact = \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::download_archive(\n"
				. "    'pkg.zip', null, null,\n"
				. "    ['url' => 'https://downloads.example.test/pkg.zip', 'allowed_origins' => ['https://downloads.example.test'], 'redirect_origins' => ['https://downloads.example.test'], 'max_redirects' => 0, 'headers' => [], 'authorize' => null],\n"
				. "    1024, static function (): void {}, null\n"
				. ");\n"
				. "\$path = null;\n"
				. "\$artifact->inspect(static function (string \$p) use (&\$path): void { \$path = \$p; });\n"
				. "file_put_contents(\$path, 'mutated-in-place-bytes-longer');\n"
				. "\$discarded = \$artifact->discard();\n"
				. "echo json_encode(['path' => \$path, 'discarded' => \$discarded], JSON_THROW_ON_ERROR);\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
			file_put_contents( $custody_script, $custody_code );
			$custody_out    = array();
			$custody_status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $custody_script ) . ' 2>&1', $custody_out, $custody_status );
			self::assertSame( 0, $custody_status, implode( "\n", $custody_out ) );
			$custody_decoded = json_decode( implode( "\n", $custody_out ), true, 512, JSON_THROW_ON_ERROR );
			self::assertIsArray( $custody_decoded );
			self::assertFalse( $custody_decoded['discarded'] ?? true );
			self::assertIsString( $custody_decoded['path'] ?? null );
			self::assertFileExists( $custody_decoded['path'], 'Shutdown cleanup must not bypass TemporaryArtifact unchanged-file custody checks.' );

			// Subprocess 5: Inaccessible peer-owned primary guarded directory falls back to per-account guarded sibling.
			$peer_content = $this->tmp_dir . '/peer-wp-content';
			$peer_primary = $peer_content . '/ran-wp-release-updater-tmp';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp dir to simulate another account's 0700 guarded subdir.
			mkdir( $peer_primary, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulate an existing guarded dir inaccessible to the current account.
			chmod( $peer_primary, 0000 );
			try {
				$peer_script = $this->tmp_dir . '/peer-account-probe.php';
				$peer_code   = "<?php\n"
					. "declare(strict_types=1);\n"
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
					. 'define("WP_CONTENT_DIR", ' . var_export( $peer_content, true ) . ");\n"
					. "function get_temp_dir(): string { return WP_CONTENT_DIR . '/'; }\n"
					. "function wp_tempnam(string \$filename = '', string \$dir = ''): string|false {\n"
					. "    \$target = rtrim(\$dir !== '' ? \$dir : get_temp_dir(), '/\\\\') . '/' . \$filename;\n"
					. "    file_put_contents(\$target, '');\n"
					. "    return \$target;\n"
					. "}\n"
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
					. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
					. "list(\$path, \$id) = \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::allocate_temp_file('peer.zip');\n"
					. "echo json_encode(['dir' => dirname(\$path)], JSON_THROW_ON_ERROR);\n";
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
				file_put_contents( $peer_script, $peer_code );
				$peer_out    = array();
				$peer_status = 0;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess.
				exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $peer_script ) . ' 2>&1', $peer_out, $peer_status );
				self::assertSame( 0, $peer_status, implode( "\n", $peer_out ) );
				$peer_decoded = json_decode( implode( "\n", $peer_out ), true, 512, JSON_THROW_ON_ERROR );
				self::assertIsArray( $peer_decoded );
				self::assertIsString( $peer_decoded['dir'] ?? null );
				self::assertNotSame( realpath( $peer_primary ), realpath( $peer_decoded['dir'] ) );
				self::assertStringStartsWith( 'ran-wp-release-updater-tmp-', basename( $peer_decoded['dir'] ) );
				self::assertFileExists( $peer_decoded['dir'] . '/.htaccess' );
				self::assertFileExists( $peer_decoded['dir'] . '/web.config' );
				self::assertFileExists( $peer_decoded['dir'] . '/index.php' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify web.config hides the exact per-account sibling directory name.
				self::assertStringContainsString( basename( $peer_decoded['dir'] ), (string) file_get_contents( $peer_decoded['dir'] . '/web.config' ) );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions so tearDown can remove fixture tree.
				chmod( $peer_primary, 0700 );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable permissions so tearDown can remove fixture tree.
			chmod( $ro_content, 0700 );
		}
	}

	public function test_download_header_and_hop1_authorizer_allowlists_reject_case_duplicates_and_bad_values(): void {
		$base = array(
			'url'             => 'https://cdn.example.test/releases/pkg.zip',
			'allowed_origins' => array( 'https://cdn.example.test' ),
		);
		$ok   = \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::validate_download_descriptor(
			$base + array(
				'headers' => array(
					'accept'               => 'application/octet-stream',
					'x-github-api-version' => '2026-03-10',
				),
			)
		);
		self::assertSame(
			array(
				'Accept'               => 'application/octet-stream',
				'X-GitHub-Api-Version' => '2026-03-10',
			),
			$ok['headers']
		);

		$bad_headers = array(
			'duplicate case'  => array(
				'Accept' => 'application/octet-stream',
				'accept' => 'application/zip',
			),
			'bad api version' => array( 'X-GitHub-Api-Version' => '2026/03/10' ),
			'control char'    => array( 'Accept' => "application/zip\x07" ),
			'unknown header'  => array( 'X-Custom' => '1' ),
		);
		foreach ( $bad_headers as $label => $headers ) {
			try {
				\RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::validate_download_descriptor( $base + array( 'headers' => $headers ) );
				self::fail( 'Expected package_incompatible for ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'package_incompatible', $failure->release_code, $label );
			}
		}

		$bad_auth = array(
			'duplicate case' => array(
				'Authorization' => 'Bearer abc',
				'authorization' => 'Bearer def',
			),
			'bad scheme'     => array( 'Authorization' => 'Digest abc' ),
			'bad token'      => array( 'Private-Token' => 'has space' ),
			'unknown header' => array( 'X-Api-Key' => 'abc' ),
		);
		foreach ( $bad_auth as $label => $auth_headers ) {
			$descriptor = \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::validate_download_descriptor(
				$base + array( 'authorize' => static fn (): array => $auth_headers )
			);
			try {
				\RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::download_archive(
					'pkg.zip',
					null,
					null,
					$descriptor,
					1024,
					static function (): void {},
					null
				);
				self::fail( 'Expected credential_unavailable for ' . $label );
			} catch ( ReleaseFailure $failure ) {
				self::assertSame( 'credential_unavailable', $failure->release_code, $label );
				self::assertSame( 'credential_format_invalid', $failure->fault['reason'] ?? null, $label );
			}
		}
	}

	public function test_guarded_wp_content_temp_dir_refuses_when_file_mods_disallowed(): void {
		$repo  = dirname( __DIR__, 2 );
		$cases = array(
			'constant_blocks_content_tmp'  => array( 'define("DISALLOW_FILE_MODS", true);', true, 'temp_unwritable' ),
			'helper_blocks_content_tmp'    => array( 'function wp_is_file_mod_allowed(string $ctx): bool { unset($ctx); return false; }', true, 'temp_unwritable' ),
			'constant_allows_external_tmp' => array( 'define("DISALLOW_FILE_MODS", true);', false, 'ok' ),
		);
		foreach ( $cases as $label => list( $setup, $in_dir, $expect ) ) {
			$content_dir = $this->tmp_dir . '/fm-' . $label . '-content';
			$ext_dir     = $this->tmp_dir . '/fm-' . $label . '-ext';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directories for file-mod policy proof.
			mkdir( $content_dir, 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated external temp dir for file-mod policy proof.
			mkdir( $ext_dir, 0700, true );
			$script = $this->tmp_dir . '/fm-' . $label . '.php';
			$code   = "<?php\ndeclare(strict_types=1);\n" . $setup . "\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'define("WP_CONTENT_DIR", ' . var_export( $content_dir, true ) . ");\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
				. 'function get_temp_dir(): string { return ' . var_export( ( $in_dir ? $content_dir : $ext_dir ) . '/', true ) . "; }\n"
				. "function wp_tempnam(string \$f = '', string \$d = ''): string|false { \$t = rtrim('' !== \$d ? \$d : get_temp_dir(), '/\\\\') . '/' . \$f; file_put_contents(\$t, ''); return \$t; }\n"
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled repo path as PHP literal.
				. 'require ' . var_export( $repo . '/runtime.php', true ) . ";\n"
				. "try { list(\$p) = \\RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport::allocate_temp_file('a.zip'); echo is_file(\$p) ? 'ok' : 'missing'; }"
				. " catch (\\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure \$e) { echo \$e->fault['reason'] ?? 'missing'; }\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
			file_put_contents( $script, $code );
			$out    = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated file-mod subprocess proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' 2>&1', $out, $status );
			self::assertSame( 0, $status, $label . ': ' . implode( "\n", $out ) );
			self::assertSame( $expect, trim( implode( "\n", $out ) ), $label );
			self::assertDirectoryDoesNotExist( $content_dir . '/ran-wp-release-updater-tmp', $label );
		}
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated unit-test temp directory.
				rmdir( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated unit-test temp file.
				unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated unit-test temp root directory.
		rmdir( $path );
	}
}
