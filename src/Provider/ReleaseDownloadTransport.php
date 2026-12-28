<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

use Closure;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RuntimeException;

/**
 * Updater-owned release download transport, redirect/origin custody, temp-file lifecycle,
 * and HTTP status/rate-limit classification shared across built-in and custom sources.
 *
 * @internal
 * @phpstan-type DownloadDescriptor array{
 *   url:string,
 *   allowed_origins:non-empty-list<string>,
 *   redirect_origins:null|non-empty-list<string>,
 *   max_redirects:int,
 *   headers:array<string,string>,
 *   authorize:?Closure
 * }
 */
final class ReleaseDownloadTransport {

	private const DEFAULT_MAX_REDIRECTS = 5;
	private const METADATA_HTTP_TIMEOUT = 10;
	private const DOWNLOAD_HTTP_TIMEOUT = 120;
	private const GUARDED_TEMP_SUBDIR   = 'ran-wp-release-updater-tmp';

	/** @var array<string,array{identity:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},exact:bool}> */
	private static array $active_temp_files  = array();
	private static bool $shutdown_registered = false;

	/**
	 * Executes a bounded metadata GET request with conditional headers, validated redirect
	 * following, byte-ceiling enforcement, and conditional response-header projection.
	 *
	 * @internal Shared by built-in GitHub and JSON manifest sources.
	 * @param array<string,string> $headers
	 * @param array<string,mixed>  $conditional
	 * @param list<string>         $redirect_origins
	 * @param list<string>         $credential_origins
	 * @param null|callable():void $assert_live
	 * @return array{response:array<string,mixed>,status:int,body:string,conditional:array{etag:?string,last_modified:?string}}
	 */
	public static function request_bounded(
		#[\SensitiveParameter] string $url,
		#[\SensitiveParameter] array $headers,
		int $limit,
		array $conditional = array(),
		int $max_redirects = 0,
		array $redirect_origins = array(),
		array $credential_origins = array(),
		?callable $assert_live = null,
		bool $limit_non_2xx = false
	): array {
		if ( null !== $assert_live ) {
			$assert_live();
		}
		$req_etag = $conditional['etag'] ?? null;
		$req_lm   = $conditional['last_modified'] ?? null;
		if ( is_string( $req_etag ) && ReleaseCustodyService::valid_etag( $req_etag ) ) {
			$headers['If-None-Match'] = $req_etag;
		}
		if ( is_string( $req_lm ) && ReleaseCustodyService::valid_last_modified( $req_lm ) ) {
			$headers['If-Modified-Since'] = $req_lm;
		}
		$current_url          = $url;
		$credentials_stripped = false;
		for ( $redirects = 0; ; ++$redirects ) {
			if ( 0 < $redirects && null !== $assert_live ) {
				$assert_live();
			}
			$response = self::send_http_get( $current_url, $headers, $limit, self::METADATA_HTTP_TIMEOUT );
			if ( null !== $assert_live ) {
				$assert_live();
			}
			$status      = self::response_code( $response );
			$is_redirect = HttpTransferPolicy::is_redirect_status( $status );
			if ( $is_redirect && ( $redirects >= $max_redirects || array() === $redirect_origins ) ) {
				self::operation_failed( 'redirect_blocked', $status );
			}
			if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
				self::operation_failed( 'transport_other' );
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) ) {
				self::operation_failed( 'response_invalid' );
			}
			$is_2xx = 200 <= $status && 299 >= $status;
			$cl     = self::response_header( $response, 'content-length' );
			if ( ( $is_2xx && null !== $cl && 1 === preg_match( '/\A[0-9]+\z/D', trim( $cl ) ) && $limit < (int) trim( $cl ) )
				|| ( ( $is_2xx || $limit_non_2xx ) && strlen( $body ) > $limit ) ) {
				self::operation_failed( 'response_too_large', $status );
			}
			if ( ! $is_redirect ) {
				$raw_etag = self::response_header( $response, 'etag' );
				$raw_lm   = self::response_header( $response, 'last-modified' );
				return array(
					'response'    => $response,
					'status'      => $status,
					'body'        => $body,
					'conditional' => array(
						'etag'          => null !== $raw_etag && ReleaseCustodyService::valid_etag( $raw_etag ) ? $raw_etag : null,
						'last_modified' => null !== $raw_lm && ReleaseCustodyService::valid_last_modified( $raw_lm ) ? $raw_lm : null,
					),
				);
			}
			$resolved = self::resolve_redirect_hop( $current_url, $response, $redirect_origins, $credential_origins, $credentials_stripped );
			if ( $credentials_stripped ) {
				$headers = self::strip_redirect_headers( $headers );
			}
			$current_url = $resolved['url'];
		}
	}

	/**
	 * Validates and normalizes a release download descriptor.
	 *
	 * @return DownloadDescriptor
	 */
	public static function validate_download_descriptor( #[\SensitiveParameter] mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$allowed_keys = array( 'url', 'allowed_origins', 'redirect_origins', 'max_redirects', 'headers', 'authorize' );
		if ( array() !== array_diff( array_keys( $value ), $allowed_keys ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$origins          = self::normalize_origins( $value['allowed_origins'] ?? null );
		$redirect_origins = null;
		if ( array_key_exists( 'redirect_origins', $value ) ) {
			$redirect_origins = self::normalize_origins( $value['redirect_origins'] );
		}
		$max_redirects = self::DEFAULT_MAX_REDIRECTS;
		if ( array_key_exists( 'max_redirects', $value ) ) {
			if ( ! is_int( $value['max_redirects'] ) || 0 > $value['max_redirects'] || self::DEFAULT_MAX_REDIRECTS < $value['max_redirects'] ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$max_redirects = $value['max_redirects'];
		}
		$url        = $value['url'] ?? null;
		$url_reason = null;
		if ( ! is_string( $url ) || null === self::validated_https_url( $url, $origins, $url_reason, false ) ) {
			if ( 'signed_url_expired' === $url_reason ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'signed_url_expired' ) );
			}
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$headers     = array();
		$seen_lower  = array();
		$raw_headers = $value['headers'] ?? array();
		if ( ! is_array( $raw_headers ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$allowed_headers = array(
			'accept'               => array( 'Accept', '/\A[A-Za-z0-9!#$%&\'*+.^_`|~\/,;=\s-]+\z/D' ),
			'x-github-api-version' => array( 'X-GitHub-Api-Version', '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D' ),
		);
		foreach ( $raw_headers as $name => $header_value ) {
			$lower = is_string( $name ) ? strtolower( $name ) : '';
			if (
				! isset( $allowed_headers[ $lower ] ) || isset( $seen_lower[ $lower ] )
				|| ! is_string( $header_value ) || '' === $header_value || 1024 < strlen( $header_value )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $header_value )
				|| 1 !== preg_match( $allowed_headers[ $lower ][1], $header_value )
			) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$seen_lower[ $lower ]                     = true;
			$headers[ $allowed_headers[ $lower ][0] ] = $header_value;
		}
		$authorize = $value['authorize'] ?? null;
		if ( null !== $authorize && ! is_callable( $authorize ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		return array(
			'url'              => $url,
			'allowed_origins'  => $origins,
			'redirect_origins' => $redirect_origins,
			'max_redirects'    => $max_redirects,
			'headers'          => $headers,
			'authorize'        => null === $authorize ? null : Closure::fromCallable( $authorize ),
		);
	}

	/**
	 * Executes updater-owned Hop-1 download and redirect following with auth stripping,
	 * byte ceiling, rate-limit classification, and on-disk SHA-256 verification.
	 *
	 * @param DownloadDescriptor   $download
	 * @param callable():void      $assert_live
	 * @param null|Closure():?string $liveness_guard
	 */
	public static function download_archive(
		string $filename,
		?int $expected_size,
		?string $expected_sha256,
		#[\SensitiveParameter] array $download,
		int $maximum_artifact_bytes,
		callable $assert_live,
		?Closure $liveness_guard
	): TemporaryArtifact {
		list( $current_url, $current_origin, $headers, $credential_present ) = self::prepare_hop1_request( $download );

		$origins  = $download['allowed_origins'];
		$redirect = $download['redirect_origins'];
		$max_red  = $download['max_redirects'];
		$path     = null;
		$initial  = null;
		try {
			list( $path, $initial ) = self::allocate_temp_file( $filename );
			$response               = self::stream_download( $current_url, $current_origin, $origins, $redirect, $max_red, $headers, $maximum_artifact_bytes, $path, $assert_live );
			$status                 = self::response_code( $response );
			$rate_limit             = self::classify_rate_limit( $response );
			if ( $rate_limit['limited'] ) {
				$failure = self::rate_limit_failure( $status, $rate_limit, $credential_present );
				throw $failure;
			}
			self::require_http_success( $status, false, $credential_present );
			list( $identity, $sha256 ) = self::verify_downloaded_file( $path, $maximum_artifact_bytes, $expected_size, $expected_sha256 );
			$assert_live();
			$artifact                         = new TemporaryArtifact(
				$path,
				$sha256,
				$identity,
				$liveness_guard,
				static function () use ( $path ): void {
					unset( self::$active_temp_files[ $path ] );
				}
			);
			self::$active_temp_files[ $path ] = array(
				'identity' => $identity,
				'exact'    => true,
			);
			return $artifact;
		} catch ( \Throwable $exception ) {
			if ( is_string( $path ) && is_array( $initial ) ) {
				$clean = self::remove_temp_file( $path, $initial );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
				throw self::post_allocation_failure( $exception, $clean );
			}
			if ( $exception instanceof ReleaseFailure ) {
				throw $exception;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
	}

	/**
	 * Post-stream byte-ceiling, optional size parity, and on-disk SHA-256 verification.
	 *
	 * @return array{0:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},1:string}
	 */
	public static function verify_downloaded_file(
		string $path,
		int $maximum_artifact_bytes,
		?int $expected_size,
		?string $expected_sha256
	): array {
		$identity = TemporaryArchive::read_stat( $path );
		if ( null === $identity || $identity['size'] < 1 ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( $identity['size'] > $maximum_artifact_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'asset_too_large', $identity['size'] . ' bytes, limit ' . $maximum_artifact_bytes );
		}
		if ( null !== $expected_size && $identity['size'] !== $expected_size ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'download_size_mismatch', 'downloaded ' . $identity['size'] . ' bytes, expected ' . $expected_size );
		}
		$sha256 = hash_file( 'sha256', $path );
		if ( ! is_string( $sha256 ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( null !== $expected_sha256 && ! hash_equals( $expected_sha256, $sha256 ) ) {
			throw ReleaseFailure::rejected( 'download_digest_mismatch' );
		}
		return array( $identity, $sha256 );
	}

	/**
	 * Classifies primary (403 X-RateLimit-Remaining: 0) and secondary (403/429 Retry-After) rate-limit headers.
	 *
	 * @param array<string,mixed> $response
	 * @return array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int}
	 */
	public static function classify_rate_limit( array $response ): array {
		$now          = time();
		$status       = self::response_code( $response );
		$remaining    = self::non_negative_header( self::response_header( $response, 'x-ratelimit-remaining' ) );
		$reset        = self::response_header( $response, 'x-ratelimit-reset' );
		$reset_at     = self::non_negative_header( $reset );
		$retry        = self::response_header( $response, 'retry-after' );
		$parsed_retry = in_array( $status, array( 403, 429 ), true )
			? HttpTransferPolicy::parse_retry_after( $retry, $now, 86400 )
			: null;
		$limited      = 429 === $status
			|| ( 403 === $status && ( null !== $parsed_retry || 0 === $remaining ) );
		$cooldown     = 0;
		if ( $limited ) {
			$delays = array();
			if ( null !== $parsed_retry && $parsed_retry > 0 ) {
				$delays[] = $parsed_retry;
			}
			if ( 0 === $remaining && is_string( $reset ) && 1 === preg_match( '/\A\d+\z/D', $reset ) ) {
				$reset_delay = HttpTransferPolicy::parse_rate_limit_reset( $reset, $now, 86400 );
				if ( null !== $reset_delay && $reset_delay > 0 ) {
					$delays[] = $reset_delay;
				}
			}
			$cooldown = array() === $delays ? null : max( $delays );
		}

		return array(
			'limited'     => $limited,
			'remaining'   => $remaining,
			'reset_at'    => $reset_at,
			'retry_after' => $cooldown,
		);
	}

	/** @param array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int} $rate_limit */
	public static function rate_limit_failure( int $status, array $rate_limit, ?bool $credential_present ): ReleaseFailure {
		return new ReleaseFailure(
			'rate_limited',
			$rate_limit['retry_after'],
			'not_applicable',
			null,
			null,
			null,
			array(),
			array(
				'reason'             => 403 === $status && 0 !== $rate_limit['remaining'] ? 'rate_limited_secondary' : 'rate_limited',
				'http_status'        => $status,
				'retry_after'        => $rate_limit['retry_after'],
				'reset_at'           => $rate_limit['reset_at'],
				'remaining'          => $rate_limit['remaining'],
				'credential_present' => $credential_present,
			)
		);
	}

	/** Shared HTTP status-to-ReleaseFailure classifier for built-in and custom release sources. */
	public static function require_http_success( int $status, bool $missing_is_read_unavailable, ?bool $credential_present ): void {
		if ( 200 <= $status && 299 >= $status ) {
			return;
		}
		list( $code, $reason ) = match ( true ) {
			402 === $status => array( 'plan_feature_unavailable', 'plan_feature_unavailable' ),
			429 === $status => array( 'rate_limited', 'rate_limited' ),
			401 === $status => array( 'repository_access_unavailable', 'http_401' ),
			403 === $status => array( 'repository_access_unavailable', 'http_403' ),
			404 === $status => array( $missing_is_read_unavailable ? 'repository_access_unavailable' : 'release_unavailable', 'http_404' ),
			422 === $status => array( 'operation_failed', 'http_422' ),
			$status >= 500 && $status <= 599 => array( 'operation_failed', 'http_5xx' ),
			default => array( 'operation_failed', 'response_invalid' ),
		};
		$fault   = array(
			'reason'             => $reason,
			'http_status'        => $status,
			'credential_present' => $credential_present,
		);
		$failure = new ReleaseFailure( $code, fault: $fault );
		throw $failure;
	}

	/**
	 * Classifies a WordPress HTTP error into a closed transport fault reason.
	 *
	 * WordPress reports a host it could not look up as an invalid URL, so pass the requested URL to name that cause.
	 * The host is looked up after the failure, so DNS may have changed since the request.
	 */
	public static function classify_transport_error( mixed $response, #[\SensitiveParameter] ?string $url = null ): string {
		if ( ! $response instanceof \WP_Error ) {
			return 'transport_other';
		}
		$code    = strtolower( (string) $response->get_error_code() );
		$message = is_callable( array( $response, 'get_error_message' ) ) ? strtolower( (string) $response->get_error_message() ) : '';
		if (
			'http_request_not_executed' === $code
			|| 1 === preg_match( '/\bwp_http_block_external\b|user\s+has\s+blocked\s+requests\s+through\s+http/', $message )
		) {
			return 'blocked_by_site';
		}
		if (
			str_contains( $code, 'timeout' )
			|| str_contains( $code, 'timed_out' )
			|| 1 === preg_match( '/\bcurl error 28\b|operation timed out|timed out|\btimeout\b/', $message )
		) {
			return 'http_timeout';
		}
		if (
			str_contains( $code, 'dns' )
			|| str_contains( $code, 'resolve' )
			|| 1 === preg_match( '/\bcurl error 6\b|could(?: not|n\'t) resolve host|name or service not known|nodename nor servname|temporary failure in name resolution|getaddrinfo/', $message )
		) {
			return 'dns_failed';
		}
		if (
			str_contains( $code, 'ssl' )
			|| str_contains( $code, 'tls' )
			|| str_contains( $code, 'cert' )
			|| 1 === preg_match( '/\bcurl error (?:35|51|58|59|60|66|77|80|83|90|91)\b|\b(?:ssl|tls)\b|certificate/', $message )
		) {
			return 'tls_failed';
		}
		return null !== $url && 'dns_failed' === self::wordpress_url_refusal( $url ) ? 'dns_failed' : 'transport_other';
	}

	/**
	 * Why a URL is refused, or null when it is accepted.
	 *
	 * WordPress gives the same answer for an unsafe URL and a failed DNS lookup. When the host resolves after a refusal,
	 * WordPress is asked once more so a brief DNS failure doesn't stop the release. Even when WordPress accepts a URL
	 * (including via `http_request_host_is_external`), every resolved DNS `A`/`AAAA` record (including embedded IPv4
	 * prefixes) must also be outside private, reserved, CGNAT (`100.64.0.0/10`), multicast, and documentation ranges.
	 * Falls back to DNS `A`/`AAAA` records when IPv4-only `gethostbyname()` does not resolve so IPv6-only hosts are not
	 * misclassified as `dns_failed`.
	 *
	 * @internal Other copies' `json-manifest.php` also calls this; keep it compatible across `1.x`.
	 */
	public static function wordpress_url_refusal( #[\SensitiveParameter] string $url ): ?string {
		if ( ! function_exists( 'wp_http_validate_url' ) ) {
			return 'redirect_blocked';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Callers have already checked the origin, so the host is a plain name.
		$host = trim( (string) parse_url( $url, PHP_URL_HOST ), '[]' );
		if ( self::wordpress_accepts_url( $url ) ) {
			return self::has_disallowed_dns_record( $host ) ? 'redirect_blocked' : null;
		}
		if ( gethostbyname( $host ) === $host ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe DNS A/AAAA records so IPv6-only hosts are not misclassified as dns_failed.
			$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_A | DNS_AAAA ) : false;
			if ( ! is_array( $records ) || array() === $records ) {
				return 'dns_failed';
			}
		}
		return self::wordpress_accepts_url( $url ) && ! self::has_disallowed_dns_record( $host ) ? null : 'redirect_blocked';
	}

	/** Rejects hosts when any resolved A/AAAA record falls in a private, reserved, CGNAT, multicast, documentation, or disallowed embedded-IPv4 range. */
	private static function has_disallowed_dns_record( string $host ): bool {
		if ( '' === $host || ! function_exists( 'dns_get_record' ) ) {
			return '' === $host;
		}
		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Inspect every resolved A/AAAA record against private, reserved, CGNAT, multicast, documentation, and embedded-IPv4 ranges.
		foreach ( (array) @dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) {
			$ip = is_array( $record ) ? ( $record['ip'] ?? $record['ipv6'] ?? null ) : null;
			if ( ! is_string( $ip ) || '' === $ip ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Inspect packed IPv4 and IPv6 addresses, including embedded IPv4 prefixes.
			$packed = @inet_pton( $ip );
			if ( ! is_string( $packed ) || false === filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
				return true;
			}
			if ( 4 === strlen( $packed ) ) {
				if ( self::is_disallowed_ipv4( $packed ) ) {
					return true;
				}
				continue;
			}
			if ( 16 !== strlen( $packed ) ) {
				return true;
			}
			if ( 0xff === ord( $packed[0] ) || str_starts_with( $packed, "\x20\x01\x0d\xb8" ) ) {
				return true;
			}
			$embedded_v4 = match ( true ) {
				str_starts_with( $packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" ),
				str_starts_with( $packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00" ) => substr( $packed, 12, 4 ),
				str_starts_with( $packed, "\x20\x02" ) => substr( $packed, 2, 4 ),
				default => null,
			};
			if ( null !== $embedded_v4 && self::is_disallowed_ipv4( $embedded_v4 ) ) {
				return true;
			}
		}
		return false;
	}

	/** Rejects packed 4-byte IPv4 addresses in private, reserved, CGNAT, multicast, or documentation ranges. */
	private static function is_disallowed_ipv4( string $packed_v4 ): bool {
		if ( 4 !== strlen( $packed_v4 ) ) {
			return true;
		}
		$v4 = inet_ntop( $packed_v4 );
		if ( false === $v4 || false === filter_var( $v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return true;
		}
		$b0 = ord( $packed_v4[0] );
		$b1 = ord( $packed_v4[1] );
		$b2 = ord( $packed_v4[2] );
		return ( 100 === $b0 && 64 === ( $b1 & 0xC0 ) )
			|| 224 === ( $b0 & 0xF0 )
			|| ( 192 === $b0 && 0 === $b1 && 2 === $b2 )
			|| ( 198 === $b0 && 51 === $b1 && 100 === $b2 )
			|| ( 203 === $b0 && 0 === $b1 && 113 === $b2 );
	}

	/**
	 * Asks WordPress about a URL. It looks the host up each time, so the answer can change.
	 *
	 * @phpstan-impure
	 */
	private static function wordpress_accepts_url( #[\SensitiveParameter] string $url ): bool {
		return false !== wp_http_validate_url( $url );
	}

	/** Checks standard Azure/S3/GCS/generic signed download URL expiry parameters when a signature parameter is present. */
	public static function signed_url_expired( #[\SensitiveParameter] string $query ): bool {
		if ( '' === $query ) {
			return false;
		}
		$has_signature = false;
		$values        = array();
		foreach ( explode( '&', $query ) as $pair ) {
			list( $raw_key, $raw_value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$key                         = strtolower( rawurldecode( $raw_key ) );
			if ( in_array( $key, array( 'sig', 'signature', 'x-amz-signature', 'x-goog-signature' ), true ) ) {
				$has_signature = true;
				continue;
			}
			if ( ! in_array( $key, array( 'se', 'expires', 'x-amz-date', 'x-amz-expires', 'x-goog-date', 'x-goog-expires' ), true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $values ) ) {
				$values[ $key ] = null;
				continue;
			}
			$values[ $key ] = rawurldecode( $raw_value );
		}
		if ( ! $has_signature || array() === $values ) {
			return false;
		}
		if ( in_array( null, $values, true ) ) {
			return true;
		}
		$has_amz  = array_key_exists( 'x-amz-date', $values ) || array_key_exists( 'x-amz-expires', $values );
		$has_goog = array_key_exists( 'x-goog-date', $values ) || array_key_exists( 'x-goog-expires', $values );
		$families = ( array_key_exists( 'se', $values ) ? 1 : 0 )
			+ ( array_key_exists( 'expires', $values ) ? 1 : 0 )
			+ ( $has_amz ? 1 : 0 )
			+ ( $has_goog ? 1 : 0 );
		if ( 1 !== $families ) {
			return true;
		}
		if ( array_key_exists( 'se', $values ) ) {
			$se = $values['se'];
			if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z/D', $se ) ) {
				return true;
			}
			$expires_at = self::exact_utc_date( '!Y-m-d\TH:i:s\Z', substr( $se, 0, 19 ) . 'Z' );
			return null === $expires_at || $expires_at <= time();
		}
		if ( array_key_exists( 'expires', $values ) ) {
			$expires = $values['expires'];
			return 1 !== preg_match( '/\A\d{1,12}\z/D', $expires ) || (int) $expires <= time();
		}
		$date_key    = $has_goog ? 'x-goog-date' : 'x-amz-date';
		$expires_key = $has_goog ? 'x-goog-expires' : 'x-amz-expires';
		if (
			! isset( $values[ $date_key ], $values[ $expires_key ] )
			|| 1 !== preg_match( '/\A\d{8}T\d{6}Z\z/D', $values[ $date_key ] )
			|| 1 !== preg_match( '/\A\d{1,7}\z/D', $values[ $expires_key ] )
		) {
			return true;
		}
		$issued_at = self::exact_utc_date( '!Ymd\THis\Z', $values[ $date_key ] );
		return null === $issued_at || $issued_at + (int) $values[ $expires_key ] <= time();
	}

	/**
	 * Fail-closed check matching WordPress `wp_is_file_mod_allowed()` and `DISALLOW_FILE_MODS`.
	 *
	 * @internal Shared across native mutation preflight and guarded WP_CONTENT_DIR temp allocation.
	 */
	public static function file_mod_allowed( string $context ): bool {
		if ( function_exists( 'wp_is_file_mod_allowed' ) ) {
			return true === wp_is_file_mod_allowed( $context );
		}
		return ! defined( 'DISALLOW_FILE_MODS' ) || ! (bool) constant( 'DISALLOW_FILE_MODS' );
	}

	/**
	 * Shared private temporary-file allocation with random hex naming, guarded WP_CONTENT_DIR
	 * fallback, `0600` tightening, identity verification, and shutdown cleanup registration.
	 *
	 * @return array{0:string,1:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}}
	 */
	public static function allocate_temp_file( string $filename ): array {
		unset( $filename );
		if ( ! function_exists( 'wp_tempnam' ) ) {
			throw new RuntimeException( 'WordPress temporary-file custody is unavailable.' );
		}
		$random_name = 'ran-ru-' . bin2hex( random_bytes( 16 ) ) . '.tmp';
		$guarded_dir = self::guarded_content_temp_dir();
		$path        = null !== $guarded_dir ? wp_tempnam( $random_name, $guarded_dir ) : wp_tempnam( $random_name );
		if ( ! is_string( $path ) || '' === $path ) {
			throw new RuntimeException( 'A private temporary file could not be created.' );
		}
		$created = TemporaryArchive::read_stat( $path );
		if ( null === $created ) {
			$clean = TemporaryArchive::is_absent( $path );
			throw new ReleaseFailure( 'operation_failed', null, $clean ? 'complete' : 'failed' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort 0600 on private temp file.
			@chmod( $path, 0600 );
		} catch ( \Throwable ) {
			clearstatcache( true, $path );
		}
		$identity = TemporaryArchive::read_stat( $path );
		if ( null === $identity ) {
			$clean = self::remove_temp_file( $path, $created );
			throw new ReleaseFailure( 'operation_failed', null, $clean ? 'complete' : 'failed' );
		}
		self::track_temp_file( $path, $identity );
		return array( $path, $identity );
	}

	/**
	 * Shared identity-checked private temporary-file removal; never throws.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $identity
	 */
	public static function remove_temp_file( string $path, array $identity, bool $exact = false ): bool {
		unset( self::$active_temp_files[ $path ] );
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$current = TemporaryArchive::read_stat( $path );
			if ( ! is_array( $current ) ) {
				return TemporaryArchive::is_absent( $path );
			}
			$matches = $exact
				? ( $current === $identity )
				: (
					$current['dev'] === $identity['dev']
					&& $current['ino'] === $identity['ino']
					&& ( 0 !== $identity['ino'] || $current['ctime'] === $identity['ctime'] )
				);
			if ( ! $matches ) {
				return TemporaryArchive::is_absent( $path );
			}
			$expected_sha256 = null;
			if ( 0 === $current['ino'] && $current['size'] > 0 ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning handler keeps remove_temp_file() non-throwing on zero-inode filesystems.
				set_error_handler( static fn (): bool => true );
				try {
					$hashed          = hash_file( 'sha256', $path );
					$expected_sha256 = is_string( $hashed ) ? $hashed : null;
				} catch ( \Throwable ) {
					$expected_sha256 = null;
				} finally {
					restore_error_handler();
				}
			}
			if ( TemporaryArchive::delete_owned( $path, $current, $expected_sha256 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns a deny-guarded subdirectory beneath the resolved temporary directory when WordPress's
	 * temp directory resolves inside WP_CONTENT_DIR, or null when a non-web-served temp directory is active.
	 */
	private static function guarded_content_temp_dir(): ?string {
		if ( ! function_exists( 'get_temp_dir' ) || ! defined( 'WP_CONTENT_DIR' ) || '' === WP_CONTENT_DIR ) {
			return null;
		}
		$temp_dir    = get_temp_dir();
		$content_dir = WP_CONTENT_DIR;
		if ( '' === $temp_dir ) {
			return null;
		}
		$resolved_temp    = realpath( $temp_dir );
		$resolved_content = realpath( $content_dir );
		$norm_temp        = rtrim( str_replace( '\\', '/', false !== $resolved_temp ? $resolved_temp : $temp_dir ), '/' );
		$norm_content     = rtrim( str_replace( '\\', '/', false !== $resolved_content ? $resolved_content : $content_dir ), '/' );
		$is_windows       = 'Windows' === PHP_OS_FAMILY;
		$cmp_temp         = $is_windows ? strtolower( $norm_temp ) : $norm_temp;
		$cmp_content      = $is_windows ? strtolower( $norm_content ) : $norm_content;
		if ( '' === $cmp_content || ( $cmp_temp !== $cmp_content && ! str_starts_with( $cmp_temp, $cmp_content . '/' ) ) ) {
			return null;
		}
		if ( ! self::file_mod_allowed( 'ran_wp_release_updater_temp_dir' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
		}
		$suffix         = '/' . self::GUARDED_TEMP_SUBDIR;
		$account_suffix = self::GUARDED_TEMP_SUBDIR . '-' . self::temp_account_suffix();
		$cmp_suffix     = $is_windows ? strtolower( $suffix ) : $suffix;
		$cmp_account    = '/' . ( $is_windows ? strtolower( $account_suffix ) : $account_suffix );
		if ( str_ends_with( $cmp_temp, $cmp_suffix ) || str_ends_with( $cmp_temp, $cmp_account ) ) {
			self::prepare_guarded_temp_dir( $norm_temp, $is_windows, false );
			return $norm_temp . '/';
		}
		$primary = $norm_temp . $suffix;
		if ( ! self::prepare_guarded_temp_dir( $primary, $is_windows, true ) ) {
			$sibling = $norm_temp . '/' . $account_suffix;
			self::prepare_guarded_temp_dir( $sibling, $is_windows, false );
			return $sibling . '/';
		}
		return $primary . '/';
	}

	private static function prepare_guarded_temp_dir( string $guarded, bool $is_windows, bool $allow_inaccessible_fallback ): bool {
		clearstatcache( true, $guarded );
		if ( is_link( $guarded ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
		}
		if ( ! is_dir( $guarded ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Reject existing non-directory entries and create private deny-guarded temp directory.
			if ( false !== @lstat( $guarded ) || ( ! @mkdir( $guarded, 0700, true ) && ! is_dir( $guarded ) ) ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
			}
		}
		clearstatcache( true, $guarded );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Confirm guarded temp directory is a real directory, not a symlink.
		$guarded_stat = @lstat( $guarded );
		if ( ! is_array( $guarded_stat ) || 0040000 !== ( (int) $guarded_stat['mode'] & 0170000 ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Check native process access to local temp directory without initializing WP_Filesystem.
		$accessible = is_readable( $guarded ) && is_writable( $guarded ) && ( $is_windows || is_executable( $guarded ) );
		if ( ! $accessible ) {
			if ( $allow_inaccessible_fallback ) {
				return false;
			}
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
		}
		self::write_temp_dir_guards( $guarded );
		return true;
	}

	private static function temp_account_suffix(): string {
		if ( function_exists( 'posix_geteuid' ) ) {
			return (string) posix_geteuid();
		}
		return substr( hash( 'sha256', get_current_user() . "\0" . PHP_SAPI ), 0, 8 );
	}

	private static function write_temp_dir_guards( string $directory ): void {
		$segment = basename( $directory );
		$guards  = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><requestFiltering><hiddenSegments><add segment=\"" . $segment . "\" /></hiddenSegments></requestFiltering></security></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $guards as $file => $contents ) {
			$target = $directory . '/' . $file;
			clearstatcache( true, $target );
			if ( is_link( $target ) ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe existing guard entry before reading or rewriting.
			if ( false !== @lstat( $target ) ) {
				$stat = RegularFileStat::read( $target );
				if ( null === $stat ) {
					throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
				}
				if ( strlen( $contents ) === $stat['size'] ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify existing guard bytes without failing open.
					$actual_hash = @hash_file( 'sha256', $target );
					if ( is_string( $actual_hash ) && hash_equals( hash( 'sha256', $contents ), $actual_hash ) ) {
						continue;
					}
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write static web-access deny guard into private temp directory.
			$written = @file_put_contents( $target, $contents );
			clearstatcache( true, $target );
			$final_stat = RegularFileStat::read( $target );
			if ( strlen( $contents ) !== $written || is_link( $target ) || null === $final_stat || strlen( $contents ) !== $final_stat['size'] ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'temp_unwritable' ) );
			}
		}
	}

	/** @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $identity */
	private static function track_temp_file( string $path, array $identity ): void {
		self::$active_temp_files[ $path ] = array(
			'identity' => $identity,
			'exact'    => false,
		);
		if ( self::$shutdown_registered ) {
			return;
		}
		self::$shutdown_registered = true;
		register_shutdown_function(
			static function (): void {
				foreach ( self::$active_temp_files as $tracked_path => $tracked ) {
					self::remove_temp_file( $tracked_path, $tracked['identity'], $tracked['exact'] );
				}
			}
		);
	}

	/** Clears any 3xx redirect response bytes written to the stream target before following Location. */
	public static function reset_stream_target( string $filename ): void {
		$stat = RegularFileStat::read( $filename );
		if ( null === $stat ) {
			throw new RuntimeException( 'The stream target cannot be reset.' );
		}
		if ( 0 === $stat['size'] ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Truncate verified local stream before redirect.
		$handle = @fopen( $filename, 'r+b' );
		if ( ! is_resource( $handle ) ) {
			throw new RuntimeException( 'The stream target cannot be reset.' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify opened descriptor before truncate.
			$open = @fstat( $handle );
			if (
				! is_array( $open )
				|| 0100000 !== ( (int) $open['mode'] & 0170000 )
				|| (int) $open['dev'] !== (int) $stat['dev']
				|| (int) $open['ino'] !== (int) $stat['ino']
				|| ! ftruncate( $handle, 0 )
			) {
				throw new RuntimeException( 'The stream target cannot be reset.' );
			}
			fflush( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native stream opened by this custody layer.
			fclose( $handle );
			clearstatcache( true, $filename );
		}
	}

	/** Shared post-allocation ReleaseFailure normalizer preserving cleanup status. */
	public static function post_allocation_failure( \Throwable $exception, bool $clean ): ReleaseFailure {
		$cleanup = $clean ? 'complete' : 'failed';
		if ( $exception instanceof ReleaseFailure ) {
			return new ReleaseFailure( $exception->release_code, $exception->retry_after, $cleanup, $exception, null, null, $exception->rejections, $exception->fault );
		}
		if ( 1002 === $exception->getCode() ) {
			return new ReleaseFailure( 'runtime_unavailable', null, $cleanup, $exception );
		}
		return new ReleaseFailure( 'operation_failed', null, $cleanup, $exception );
	}

	/** @param array<string,mixed> $response */
	public static function response_code( #[\SensitiveParameter] array $response ): int {
		if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'transport_other' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( is_string( $status ) && 1 === preg_match( '/\A[1-5]\d{2}\z/D', $status ) ) {
			$status = (int) $status;
		}
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		return $status;
	}

	/** @param array<string,mixed> $response */
	public static function response_header( #[\SensitiveParameter] array $response, string $name ): ?string {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'transport_other' ) );
		}
		$value = wp_remote_retrieve_header( $response, $name );
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : null;
	}

	/**
	 * @return non-empty-list<string>
	 */
	private static function normalize_origins( mixed $raw_origins ): array {
		if ( ! is_array( $raw_origins ) || ! array_is_list( $raw_origins ) || array() === $raw_origins || 8 < count( $raw_origins ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$origins = array();
		foreach ( $raw_origins as $origin ) {
			$canonical = is_string( $origin ) ? CanonicalUpdateUri::canonicalize_origin( $origin ) : null;
			if ( null === $canonical || ! hash_equals( $canonical, $origin ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$origins[] = $canonical;
		}
		return $origins;
	}

	/**
	 * Validates the Hop-1 URL and executes the optional Hop-1 authorizer before any temp-file allocation.
	 *
	 * @param DownloadDescriptor $download
	 * @return array{0:string,1:string,2:array<string,string>,3:bool}
	 */
	private static function prepare_hop1_request( #[\SensitiveParameter] array $download ): array {
		$hop1_reason = null;
		$current_url = self::validated_https_url( $download['url'], $download['allowed_origins'], $hop1_reason );
		if ( null === $current_url ) {
			$failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => $hop1_reason ?? 'redirect_blocked' ) );
			throw $failure;
		}
		$current_origin = HttpTransferPolicy::normalize_origin( $current_url, true );
		if ( null === $current_origin ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'redirect_blocked' ) );
		}
		$headers            = array( 'User-Agent' => 'ran-wp-release-updater' ) + $download['headers'];
		$credential_present = false;
		if ( null !== $download['authorize'] ) {
			list( $headers, $credential_present ) = self::apply_hop1_authorizer( $current_url, $headers, $download['authorize'] );
		}
		return array( $current_url, $current_origin, $headers, $credential_present );
	}

	/**
	 * @param non-empty-list<string>      $allowed_origins
	 * @param null|non-empty-list<string> $redirect_origins
	 * @param array<string,string>        $headers
	 * @param callable():void             $assert_live
	 * @return array<string,mixed>
	 */
	private static function stream_download(
		#[\SensitiveParameter] string $current_url,
		string $current_origin,
		array $allowed_origins,
		?array $redirect_origins,
		int $max_redirects,
		#[\SensitiveParameter] array $headers,
		int $limit,
		string $filename,
		callable $assert_live
	): array {
		$credentials_stripped = false;
		for ( $redirects = 0; ; ++$redirects ) {
			$assert_live();
			$response = self::send_stream_request( $current_url, $headers, $limit, $filename );
			$assert_live();
			$status = self::response_code( $response );
			if ( ! HttpTransferPolicy::is_redirect_status( $status ) ) {
				return $response;
			}
			if ( $redirects >= $max_redirects ) {
				self::operation_failed( 'redirect_blocked' );
			}
			self::reset_stream_target( $filename );
			$credential_origins = in_array( $current_origin, $allowed_origins, true ) ? array( $current_origin ) : array();
			$resolved           = self::resolve_redirect_hop( $current_url, $response, $redirect_origins, $credential_origins, $credentials_stripped );
			if ( $credentials_stripped ) {
				$headers = self::strip_auth_headers( $headers );
			}
			$current_url    = $resolved['url'];
			$current_origin = $resolved['origin'];
		}
	}

	/**
	 * Resolves and validates one HTTPS redirect Location hop against an optional explicit
	 * redirect-origin allowlist (or any canonical public port-443 HTTPS origin when null)
	 * and Hop-1 credential origins.
	 *
	 * @param array<string,mixed>         $response
	 * @param null|non-empty-list<string> $redirect_origins
	 * @param list<string>                $credential_origins
	 * @return array{url:string,origin:string}
	 */
	private static function resolve_redirect_hop(
		#[\SensitiveParameter] string $current_url,
		#[\SensitiveParameter] array $response,
		?array $redirect_origins,
		array $credential_origins,
		bool &$credentials_stripped
	): array {
		$location = self::response_header( $response, 'location' );
		if ( null === $location || ! str_starts_with( strtolower( $location ), 'https://' ) ) {
			self::operation_failed( 'redirect_blocked' );
		}
		if ( null === $redirect_origins ) {
			$candidate_origin = HttpTransferPolicy::normalize_origin( $location, true );
			$canonical_origin = null !== $candidate_origin ? CanonicalUpdateUri::canonicalize_origin( $candidate_origin ) : null;
			if ( null === $canonical_origin ) {
				self::operation_failed( 'redirect_blocked' );
			}
			$effective_redirect_origins = array( $canonical_origin );
		} else {
			$effective_redirect_origins = $redirect_origins;
		}
		$resolved        = HttpTransferPolicy::resolve_redirect( $current_url, $location, $effective_redirect_origins, $credential_origins, $credentials_stripped );
		$redirect_reason = null;
		$next_url        = null !== $resolved ? self::validated_https_url( $resolved['url'], $effective_redirect_origins, $redirect_reason ) : null;
		if ( null === $resolved || null === $next_url ) {
			self::operation_failed( $redirect_reason ?? 'redirect_blocked' );
		}
		$credentials_stripped = $resolved['strip_auth'];
		return array(
			'url'    => $next_url,
			'origin' => $resolved['origin'],
		);
	}

	/**
	 * Invokes the one-request Hop-1 authorizer and enforces the strict cross-host header allowlist.
	 *
	 * @param array<string,string> $headers
	 * @return array{0:array<string,string>,1:bool}
	 */
	private static function apply_hop1_authorizer(
		#[\SensitiveParameter] string $url,
		#[\SensitiveParameter] array $headers,
		#[\SensitiveParameter] Closure $authorize
	): array {
		try {
			$auth = $authorize( $url );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'credential_unavailable', null, 'not_applicable', $exception, fault: array( 'reason' => 'credential_resolver_failed' ) );
		}
		if ( null === $auth || array() === $auth ) {
			return array( $headers, false );
		}
		if ( ! is_array( $auth ) || array_is_list( $auth ) ) {
			throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
		}
		$allowed_auth = array(
			'authorization' => array( 'Authorization', '/\A(?:Bearer|Basic|token) [\x21-\x7E]+\z/Di' ),
			'private-token' => array( 'Private-Token', '/\A[\x21-\x7E]+\z/D' ),
		);
		$seen_lower   = array();
		foreach ( $auth as $raw_name => $raw_value ) {
			$lower = is_string( $raw_name ) ? strtolower( $raw_name ) : '';
			if (
				! isset( $allowed_auth[ $lower ] ) || isset( $seen_lower[ $lower ] )
				|| ! is_string( $raw_value ) || '' === $raw_value || 4096 < strlen( $raw_value )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_value )
				|| 1 !== preg_match( $allowed_auth[ $lower ][1], $raw_value )
			) {
				throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
			}
			$seen_lower[ $lower ]                  = true;
			$headers[ $allowed_auth[ $lower ][0] ] = $raw_value;
		}
		return array( $headers, true );
	}

	/**
	 * Strips auth headers via HttpTransferPolicy and keeps only string header values.
	 *
	 * @internal
	 * @param array<string,mixed> $headers
	 * @param list<string>        $extra_names
	 * @return array<string,string>
	 */
	public static function strip_redirect_headers( #[\SensitiveParameter] array $headers, array $extra_names = array() ): array {
		$clean = array();
		foreach ( HttpTransferPolicy::strip_auth_headers( $headers, $extra_names ) as $name => $value ) {
			if ( is_string( $value ) ) {
				$clean[ $name ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * Strips credentials and provider-specific headers permanently when leaving the Hop-1 origin.
	 *
	 * @param array<string,string> $headers
	 * @return array<string,string>
	 */
	private static function strip_auth_headers( #[\SensitiveParameter] array $headers ): array {
		$clean = self::strip_redirect_headers( $headers, array( 'Accept', 'X-GitHub-Api-Version' ) );
		if ( ! isset( $clean['User-Agent'] ) ) {
			$clean['User-Agent'] = 'ran-wp-release-updater';
		}
		return $clean;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private static function send_stream_request( #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, int $limit, string $filename ): array {
		return self::send_http_get( $url, $headers, $limit, self::DOWNLOAD_HTTP_TIMEOUT, $filename );
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private static function send_http_get( #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers, int $limit, int $timeout, ?string $filename = null ): array {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! function_exists( 'is_wp_error' ) ) {
			self::operation_failed( 'transport_other' );
		}
		$args = array(
			'headers'             => $headers,
			'limit_response_size' => PHP_INT_MAX === $limit ? PHP_INT_MAX : $limit + 1,
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'timeout'             => $timeout,
		);
		if ( null !== $filename ) {
			$args['filename'] = $filename;
			$args['stream']   = true;
		}
		$response = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			self::operation_failed( self::classify_transport_error( $response, $url ) );
		}
		self::response_code( $response );
		return $response;
	}

	private static function operation_failed( string $reason, ?int $http_status = null ): never {
		$fault = array( 'reason' => $reason );
		if ( null !== $http_status ) {
			$fault['http_status'] = $http_status;
		}
		$failure = new ReleaseFailure( 'operation_failed', fault: $fault );
		throw $failure;
	}

	/**
	 * @internal Shared HTTPS URL, origin allowlist, and signed-URL expiry check.
	 * @param non-empty-list<string> $allowed_origins
	 */
	public static function validated_https_url( #[\SensitiveParameter] ?string $url, array $allowed_origins, ?string &$reason = null, bool $require_wp_safe_url = true ): ?string {
		$reason = null;
		if ( null === $url || ! HttpTransferPolicy::origin_allowed( $url, $allowed_origins ) ) {
			$reason = 'redirect_blocked';
			return null;
		}
		$reason = $require_wp_safe_url ? self::wordpress_url_refusal( $url ) : null;
		if ( null !== $reason ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Extract query string after strict HTTPS origin validation.
		$query = parse_url( $url, PHP_URL_QUERY );
		if ( is_string( $query ) && self::signed_url_expired( $query ) ) {
			$reason = 'signed_url_expired';
			return null;
		}
		return $url;
	}

	private static function exact_utc_date( string $format, string $value ): ?int {
		$date   = \DateTimeImmutable::createFromFormat( $format, $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if (
			false === $date
			|| ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) )
			|| $date->format( substr( $format, 1 ) ) !== $value
		) {
			return null;
		}
		return $date->getTimestamp();
	}

	private static function non_negative_header( ?string $value ): ?int {
		if ( null === $value || 1 !== preg_match( '/\A\d+\z/D', $value ) ) {
			return null;
		}
		$integer = filter_var( $value, FILTER_VALIDATE_INT );
		return false === $integer ? null : $integer;
	}
}
