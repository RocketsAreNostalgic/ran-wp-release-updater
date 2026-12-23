<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Dependency\HttpTransferPolicy;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;

final class HttpTransferPolicyDelegationTest extends TestCase {

	public function test_redirect_resolution_enforces_origins_and_monotonic_auth_stripping(): void {
		$origins = array( 'https://api.github.com', 'https://objects.githubusercontent.com' );
		$auth    = array( 'https://api.github.com' );

		$same_origin = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/repos/org/pkg/releases',
			'/repos/org/pkg/releases/1',
			$origins,
			$auth,
			false
		);
		self::assertIsArray( $same_origin );
		self::assertSame( 'https://api.github.com/repos/org/pkg/releases/1', $same_origin['url'] );
		self::assertFalse( $same_origin['strip_auth'] );

		$cross_origin = HttpTransferPolicy::resolve_redirect(
			'https://api.github.com/repos/org/pkg/releases/1',
			'https://objects.githubusercontent.com/assets/release.zip',
			$origins,
			$auth,
			false
		);
		self::assertIsArray( $cross_origin );
		self::assertSame( 'https://objects.githubusercontent.com/assets/release.zip', $cross_origin['url'] );
		self::assertTrue( $cross_origin['strip_auth'] );

		$return_to_auth = HttpTransferPolicy::resolve_redirect(
			'https://objects.githubusercontent.com/assets/release.zip',
			'https://api.github.com/repos/org/pkg/releases/2',
			$origins,
			$auth,
			true
		);
		self::assertIsArray( $return_to_auth );
		self::assertTrue( $return_to_auth['strip_auth'] );

		self::assertNull(
			HttpTransferPolicy::resolve_redirect(
				'https://api.github.com/repos/org/pkg/releases/1',
				'https://evil.example/release.zip',
				$origins,
				$auth,
				false
			)
		);
		self::assertNull(
			HttpTransferPolicy::resolve_redirect(
				'https://api.github.com/repos/org/pkg/releases/1',
				'http://api.github.com/repos/org/pkg/releases/1',
				$origins,
				$auth,
				false
			)
		);
		self::assertNull(
			HttpTransferPolicy::resolve_redirect(
				'https://api.github.com/repos/org/pkg/releases/1',
				'https://user:pass@api.github.com/repos/org/pkg/releases/1',
				$origins,
				$auth,
				false
			)
		);
	}

	public function test_strip_auth_headers_removes_sensitive_headers_case_insensitively(): void {
		$headers = array(
			'Accept'              => 'application/octet-stream',
			'authorization'       => 'Bearer secret-token',
			'PROXY-AUTHORIZATION' => 'Basic abc',
			'Cookie'              => 'session=secret',
			'Private-Token'       => 'glpat-secret',
			'X-GitHub-Token'      => 'ghp_secret',
			'User-Agent'          => 'ran-wp-release-updater',
		);

		$stripped = HttpTransferPolicy::strip_auth_headers( $headers, array( 'x-github-token' ) );
		self::assertSame(
			array(
				'Accept'     => 'application/octet-stream',
				'User-Agent' => 'ran-wp-release-updater',
			),
			$stripped
		);
	}

	public function test_rate_limit_header_parsing_delegates_to_http_transfer_policy(): void {
		$now = time();

		self::assertSame( 45, HttpTransferPolicy::parse_retry_after( '45', $now ) );
		self::assertSame( 60, HttpTransferPolicy::parse_retry_after( gmdate( 'D, d M Y H:i:s', $now + 60 ) . ' GMT', $now ) );
		self::assertSame( 0, HttpTransferPolicy::parse_retry_after( '0', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( '-1', $now ) );
		self::assertNull( HttpTransferPolicy::parse_retry_after( 'not-a-date', $now ) );

		self::assertSame( 90, HttpTransferPolicy::parse_rate_limit_reset( (string) ( $now + 90 ), $now ) );
		self::assertSame( 0, HttpTransferPolicy::parse_rate_limit_reset( (string) ( $now - 5 ), $now ) );
		self::assertNull( HttpTransferPolicy::parse_rate_limit_reset( 'abc', $now ) );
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

	public function test_redirect_status_codes_match_expected_rfc_set(): void {
		foreach ( array( 301, 302, 303, 307, 308 ) as $code ) {
			self::assertTrue( HttpTransferPolicy::is_redirect_status( $code ), (string) $code );
		}
		foreach ( array( 200, 304, 400, 403, 404, 429, 500 ) as $code ) {
			self::assertFalse( HttpTransferPolicy::is_redirect_status( $code ), (string) $code );
		}
	}
}
