<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Provider\HttpTransferPolicy;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use ReflectionMethod;
use SensitiveParameter;

final class HttpTransferPolicyTest extends TestCase {

	public function test_normalizes_canonical_https_origins_and_extracts_from_urls(): void {
		self::assertSame( 'https://api.github.com', HttpTransferPolicy::normalize_origin( 'HTTPS://API.GitHub.COM' ) );
		self::assertSame( 'https://api.github.com', HttpTransferPolicy::normalize_origin( 'https://api.github.com:443' ) );
		self::assertSame( 'https://api.github.com:8443', HttpTransferPolicy::normalize_origin( 'https://API.GitHub.COM:8443' ) );
		self::assertSame( 'https://xn--bcher-kva.example', HttpTransferPolicy::normalize_origin( 'https://xn--bcher-kva.example' ) );
		self::assertSame( 'https://objects.githubusercontent.com', HttpTransferPolicy::normalize_origin( 'https://objects.githubusercontent.com:443/pkg.zip?email=a@b.test', true ) );
		self::assertSame( 'https://192.0.2.10:8443', HttpTransferPolicy::normalize_origin( 'https://192.0.2.10:8443', false, true ) );
		self::assertSame( 'https://[2001:db8::1]', HttpTransferPolicy::normalize_origin( 'https://[2001:DB8::1]:443', false, true ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function invalid_origin_provider(): array {
		return array(
			'empty'                => array( '', false ),
			'http_scheme'          => array( 'http://api.github.com', false ),
			'path_in_strict_mode'  => array( 'https://api.github.com/', false ),
			'query_in_strict_mode' => array( 'https://api.github.com?x=1', false ),
			'fragment_strict'      => array( 'https://api.github.com#frag', false ),
			'fragment_with_path'   => array( 'https://api.github.com/a#frag', true ),
			'userinfo_password'    => array( 'https://user:secret@api.github.com', false ),
			'empty_userinfo_at'    => array( 'https://@api.github.com', false ),
			'backslash_authority'  => array( 'https://api.github.com\\@evil.test', true ),
			'control_newline'      => array( "https://api.github.com\r\n", false ),
			'space_in_url'         => array( 'https://api.github.com /a', true ),
			'non_ascii_host'       => array( 'https://exämple.test', false ),
			'empty_port'           => array( 'https://api.github.com:', false ),
			'port_zero'            => array( 'https://api.github.com:0', false ),
			'port_leading_zero'    => array( 'https://api.github.com:0443', false ),
			'port_overflow'        => array( 'https://api.github.com:65536', false ),
			'single_label_host'    => array( 'https://localhost', false ),
			'trailing_dot'         => array( 'https://api.github.com.', false ),
			'numeric_tld'          => array( 'https://evil.123', false ),
			'ipv4_by_default'      => array( 'https://192.0.2.10', false ),
			'ipv6_by_default'      => array( 'https://[2001:db8::1]', false ),
			'octal_ip_confusion'   => array( 'https://0177.0.0.1', false ),
			'hex_ip_confusion'     => array( 'https://0x7f.0x0.0x0.0x1', false ),
			'decimal_ip_confusion' => array( 'https://2130706433', false ),
			'overlong_url'         => array( 'https://api.github.com/' . str_repeat( 'a', HttpTransferPolicy::MAX_URL_BYTES ), true ),
		);
	}

	#[DataProvider( 'invalid_origin_provider' )]
	public function test_rejects_invalid_or_hostile_origins( string $candidate, bool $allow_path ): void {
		self::assertNull( HttpTransferPolicy::normalize_origin( $candidate, $allow_path ) );
	}

	public function test_ip_zone_id_invalid_ip_and_single_label_hosts_fail_closed_when_ip_hosts_allowed(): void {
		self::assertNull( HttpTransferPolicy::normalize_origin( 'https://[fe80::1%25eth0]', false, true ) );
		self::assertNull( HttpTransferPolicy::normalize_origin( 'https://0177.0.0.1', false, true ) );
		self::assertNull( HttpTransferPolicy::normalize_origin( 'https://localhost:8443', false, true ) );
	}

	public function test_origin_allowlist_fails_closed_on_empty_or_malformed_entries(): void {
		self::assertNull( HttpTransferPolicy::normalize_allowed_origins( array() ) );
		self::assertNull( HttpTransferPolicy::normalize_allowed_origins( array( 'https://api.github.com', 'http://evil.test' ) ) );
		self::assertNull( HttpTransferPolicy::normalize_allowed_origins( array( 123 ) ) );

		self::assertFalse( HttpTransferPolicy::origin_allowed( 'https://api.github.com/repos/a/b', array() ) );
		self::assertTrue( HttpTransferPolicy::origin_allowed( 'https://API.GitHub.COM:443/repos/a/b', array( 'https://api.github.com' ) ) );
		self::assertFalse( HttpTransferPolicy::origin_allowed( 'https://api.github.com:8443/repos/a/b', array( 'https://api.github.com' ) ) );
		self::assertFalse( HttpTransferPolicy::origin_allowed( 'https://evil.test/repos/a/b', array( 'https://api.github.com' ) ) );
	}

	public function test_strips_auth_headers_case_insensitively_and_drops_malformed_names_or_values(): void {
		self::assertSame(
			array( 'authorization', 'private-token', 'job-token', 'deploy-token', 'proxy-authorization', 'cookie', 'x-api-key', 'x-auth-token', 'x-gitlab-token' ),
			HttpTransferPolicy::SENSITIVE_HEADERS
		);

		$headers = array(
			'Accept'                  => 'application/vnd.github+json',
			'Authorization'           => 'Bearer secret-token',
			'AUTHORIZATION'           => 'token secret-2',
			' authorization '         => 'Basic abc',
			'Authorization: Bearer S' => '',
			'Authorization:'          => 'Bearer S',
			'Authorization :'         => 'S',
			"Authorization\xC2\xA0"   => 'S',
			'Private-Token'           => 'glpat-secret',
			'Job-Token'               => 'glcbt-secret',
			'DEPLOY-TOKEN'            => 'gldt-secret',
			'Proxy-Authorization'     => 'Basic proxy',
			'CoOkIe'                  => 'session=secret',
			'X-Api-Key'               => 'api-key-secret',
			'x-auth-token'            => 'auth-token-secret',
			'X-GitLab-Token'          => 'gitlab-token-secret',
			'X-Custom-Token'          => 'extra-secret',
			"X-Evil\r\nHeader"        => 'injected',
			'X-Injected-Value'        => "x\r\nAuthorization: Bearer S",
			'X-Safe-List'             => array( 'one', 'two' ),
			'X-Unsafe-List'           => array( 'one', "two\r\nAuthorization: Bearer S" ),
			'X-Assoc-Value'           => array( 'a' => 'b' ),
			'User-Agent'              => 'RAN-Booster',
			0                         => 'numeric-key',
		);

		$cleaned = HttpTransferPolicy::strip_auth_headers( $headers, array( 'x-custom-token' ) );

		self::assertSame(
			array(
				'Accept'      => 'application/vnd.github+json',
				'X-Safe-List' => array( 'one', 'two' ),
				'User-Agent'  => 'RAN-Booster',
			),
			$cleaned
		);
	}

	public function test_redirect_status_classification(): void {
		foreach ( array( 301, 302, 303, 307, 308 ) as $status ) {
			self::assertTrue( HttpTransferPolicy::is_redirect_status( $status ) );
		}
		foreach ( array( 200, 300, 304, 305, 401, 404, 500 ) as $status ) {
			self::assertFalse( HttpTransferPolicy::is_redirect_status( $status ) );
		}
	}

	public function test_resolves_allowed_redirects_and_enforces_monotonic_auth_stripping(): void {
		$allowed = array( 'https://api.github.com', 'https://objects.githubusercontent.com' );
		$creds   = array( 'https://api.github.com' );

		// Same credential origin keeps auth when not previously stripped.
		$same = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/repos/a/b/zipball/v1',
			'/repos/a/b/zipball/v2?ref=1',
			$allowed,
			$creds,
			false
		);
		self::assertSame(
			array(
				'url'        => 'https://api.github.com/repos/a/b/zipball/v2?ref=1',
				'origin'     => 'https://api.github.com',
				'strip_auth' => false,
			),
			$same
		);

		// Cross-origin to CDN strips auth.
		$cdn = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/repos/a/b/zipball/v2',
			'https://objects.githubusercontent.com:443/archive.zip?sig=a@b',
			$allowed,
			$creds,
			false
		);
		self::assertSame(
			array(
				'url'        => 'https://objects.githubusercontent.com/archive.zip?sig=a@b',
				'origin'     => 'https://objects.githubusercontent.com',
				'strip_auth' => true,
			),
			$cdn
		);

		// Bounce back to credential origin MUST keep strip_auth = true once stripped (monotonic latch).
		$bounce = HttpTransferPolicy::resolve_redirect(
			'https://objects.githubusercontent.com/archive.zip',
			'https://api.github.com/repos/a/b/zipball/v2',
			$allowed,
			$creds,
			true
		);
		self::assertSame(
			array(
				'url'        => 'https://api.github.com/repos/a/b/zipball/v2',
				'origin'     => 'https://api.github.com',
				'strip_auth' => true,
			),
			$bounce
		);

		// Bounce back to credential origin strips auth even if the caller forgot the monotonic flag.
		$bounce_without_flag = HttpTransferPolicy::resolve_redirect(
			'https://objects.githubusercontent.com/archive.zip',
			'https://api.github.com/repos/a/b/zipball/v2',
			$allowed,
			$creds,
			false
		);
		self::assertSame( true, $bounce_without_flag['strip_auth'] ?? null );

		// Dot segments normalize on absolute and protocol-relative Location values too.
		$abs_dots = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/a',
			'https://api.github.com/a/../b/./c',
			$allowed
		);
		self::assertSame( 'https://api.github.com/b/c', $abs_dots['url'] ?? null );

		$proto_dots = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/a',
			'//objects.githubusercontent.com/x/../y/./z.zip?sig=1',
			$allowed
		);
		self::assertSame( 'https://objects.githubusercontent.com/y/z.zip?sig=1', $proto_dots['url'] ?? null );

		// Omitted credential origins fail closed to strip_auth = true even on same origin.
		$default_strip = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/a/b/c.zip',
			'../next.zip',
			$allowed
		);
		self::assertSame(
			array(
				'url'        => 'https://api.github.com/a/next.zip',
				'origin'     => 'https://api.github.com',
				'strip_auth' => true,
			),
			$default_strip
		);

		// Invalid entry in credential origins fails closed to strip_auth = true even on a same-origin hop.
		$invalid_creds = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/repos/a/b/zipball/v1',
			'/repos/a/b/zipball/v2',
			$allowed,
			array( 'https://api.github.com', 'http://invalid.test' ),
			false
		);
		self::assertSame(
			array(
				'url'        => 'https://api.github.com/repos/a/b/zipball/v2',
				'origin'     => 'https://api.github.com',
				'strip_auth' => true,
			),
			$invalid_creds
		);

		// Protocol-relative and query-only relative redirects resolve cleanly.
		$proto_rel = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/a',
			'//objects.githubusercontent.com/file.zip',
			$allowed
		);
		self::assertSame( 'https://objects.githubusercontent.com/file.zip', $proto_rel['url'] ?? null );

		$query_rel = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/v1/items?page=1',
			'?page=2',
			$allowed
		);
		self::assertSame( 'https://api.github.com/v1/items?page=2', $query_rel['url'] ?? null );

		// Dot segments normalize per RFC 3986 §5.2.4.
		$dots = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/a/b/c/file.zip',
			'./../../d/..',
			$allowed
		);
		self::assertSame( 'https://api.github.com/a/', $dots['url'] ?? null );
	}

	public function test_rejects_disallowed_or_hostile_redirects(): void {
		$allowed = array( 'https://api.github.com', 'https://objects.githubusercontent.com' );

		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', '', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'https://evil.test/a', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', '//evil.test/a', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'http://api.github.com/a', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'https://user@api.github.com/a', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'https://@api.github.com/a', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', '/a#frag', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'https://api.github.com\\@evil.test', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'javascript:alert(1)', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', 'https:relative', $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', '/' . str_repeat( 'a', HttpTransferPolicy::MAX_URL_BYTES ), $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/' . str_repeat( 'a', HttpTransferPolicy::MAX_URL_BYTES - 40 ) . '/x', str_repeat( 'b', 50 ), $allowed ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'https://api.github.com/a', '/ok', array() ) );
		self::assertNull( HttpTransferPolicy::resolve_redirect( 'http://api.github.com/a', '/ok', $allowed ) );
	}

	public function test_parses_retry_after_delta_and_http_date_with_bounds(): void {
		$now = 1700000000; // Tue, 14 Nov 2023 22:13:20 GMT

		self::assertSame( 0, HttpTransferPolicy::parse_retry_after( '0', $now ) );
		self::assertSame( 5, HttpTransferPolicy::parse_retry_after( ' 000000000000000000005 ', $now ) );
		self::assertSame( 120, HttpTransferPolicy::parse_retry_after( '120', $now, 300 ) );
		self::assertSame( 300, HttpTransferPolicy::parse_retry_after( '99999999999999999999999999999', $now, 300 ) );

		self::assertSame( 60, HttpTransferPolicy::parse_retry_after( 'Tue, 14 Nov 2023 22:14:20 GMT', $now, 300 ) );
		self::assertSame( 300, HttpTransferPolicy::parse_retry_after( 'Wed, 15 Nov 2023 22:14:20 GMT', $now, 300 ) );
		self::assertSame( 0, HttpTransferPolicy::parse_retry_after( 'Tue, 14 Nov 2023 22:10:00 GMT', $now, 300 ) );

		// Reject invalid formats, wrong weekday, impossible dates, negative/float/CRLF, negative max.
		self::assertNull( HttpTransferPolicy::parse_retry_after( null, $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( '', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( '-5', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( '1.5', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( "60\r\n", $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( 'Mon, 14 Nov 2023 22:14:20 GMT', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( 'Wed, 31 Feb 2024 22:14:20 GMT', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( 'Tue, 14 Nov 2023 22:14:20 UTC', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( '60', $now, -1 ) );
	}

	public function test_parses_rate_limit_reset_with_bounds_and_overflow_safety(): void {
		$now = 1700000000;

		self::assertSame( 45, HttpTransferPolicy::parse_rate_limit_reset( '1700000045', $now, 300 ) );
		self::assertSame( 300, HttpTransferPolicy::parse_rate_limit_reset( '1700009999', $now, 300 ) );
		self::assertSame( 300, HttpTransferPolicy::parse_rate_limit_reset( '999999999999999999999999999999', $now, 300 ) );
		self::assertSame( 0, HttpTransferPolicy::parse_rate_limit_reset( '1699999000', $now, 300 ) );
		self::assertSame( 0, HttpTransferPolicy::parse_rate_limit_reset( '0', $now, 300 ) );

		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( null, $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( '', $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( '-10', $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( 'abc', $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( "1700000045\n", $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( '1700000045', $now, -1 ) );
	}

	public function test_marks_url_location_and_header_parameters_as_sensitive(): void {
		$checks = array(
			'normalize_origin'           => array( 'value' ),
			'origin_allowed'             => array( 'url' ),
			'strip_auth_headers'         => array( 'headers' ),
			'resolve_redirect'           => array( 'current_url', 'location' ),
			'parse_https_url'            => array( 'url' ),
			'is_safe_url_chars'          => array( 'value' ),
			'normalize_authority'        => array( 'authority' ),
			'resolve_location_candidate' => array( 'current', 'location' ),
			'remove_dot_segments'        => array( 'path' ),
			'safe_header_value'          => array( 'value' ),
		);

		foreach ( $checks as $method_name => $param_names ) {
			$method = new ReflectionMethod( HttpTransferPolicy::class, $method_name );
			$seen   = array();
			foreach ( $method->getParameters() as $param ) {
				if ( in_array( $param->getName(), $param_names, true ) ) {
					$seen[] = $param->getName();
					self::assertNotEmpty(
						$param->getAttributes( SensitiveParameter::class ),
						sprintf( '%s($%s) must carry #[\\SensitiveParameter].', $method_name, $param->getName() )
					);
				}
			}
			self::assertSame( $param_names, $seen, sprintf( '%s() parameter list changed.', $method_name ) );
		}
	}

	public function test_validated_https_url_detects_expired_signed_urls_and_origin_mismatches(): void {
		$origins = array( 'https://objects.githubusercontent.com' );
		$reason  = null;
		$expired = ReleaseDownloadTransport::validated_https_url(
			'https://objects.githubusercontent.com/asset.zip?X-Amz-Date=20200101T000000Z&X-Amz-Expires=60&X-Amz-Signature=deadbeef',
			$origins,
			$reason,
			false
		);
		self::assertNull( $expired );
		self::assertSame( 'signed_url_expired', $reason );

		// Unsigned query strings with coincidental se/expires parameters are not treated as expired signed URLs.
		foreach ( array(
			'https://objects.githubusercontent.com/asset.zip?se=1',
			'https://objects.githubusercontent.com/asset.zip?expires=never',
			'https://objects.githubusercontent.com/asset.zip?session=1&se=en',
		) as $unsigned_url ) {
			$reason = null;
			self::assertSame(
				$unsigned_url,
				ReleaseDownloadTransport::validated_https_url( $unsigned_url, $origins, $reason, false ),
				$unsigned_url
			);
			self::assertNull( $reason, $unsigned_url );
		}

		$reason = null;
		$valid  = ReleaseDownloadTransport::validated_https_url(
			'https://objects.githubusercontent.com/asset.zip?X-Amz-Date=' . gmdate( 'Ymd\THis\Z', time() + 600 ) . '&X-Amz-Expires=300&X-Amz-Signature=deadbeef',
			$origins,
			$reason,
			false
		);
		self::assertIsString( $valid );
		self::assertNull( $reason );

		// GCS V4 signed URLs use X-Goog-Date + X-Goog-Expires + X-Goog-Signature.
		$reason      = null;
		$gcs_expired = ReleaseDownloadTransport::validated_https_url(
			'https://objects.githubusercontent.com/asset.zip?X-Goog-Date=20200101T000000Z&X-Goog-Expires=60&X-Goog-Signature=deadbeef',
			$origins,
			$reason,
			false
		);
		self::assertNull( $gcs_expired );
		self::assertSame( 'signed_url_expired', $reason );

		$reason    = null;
		$gcs_valid = ReleaseDownloadTransport::validated_https_url(
			'https://objects.githubusercontent.com/asset.zip?X-Goog-Date=' . gmdate( 'Ymd\THis\Z', time() + 600 ) . '&X-Goog-Expires=300&X-Goog-Signature=deadbeef',
			$origins,
			$reason,
			false
		);
		self::assertIsString( $gcs_valid );
		self::assertNull( $reason );

		$reason = null;
		self::assertNull(
			ReleaseDownloadTransport::validated_https_url(
				'https://untrusted.example/asset.zip',
				$origins,
				$reason,
				false
			)
		);
		self::assertSame( 'redirect_blocked', $reason );
	}
}
