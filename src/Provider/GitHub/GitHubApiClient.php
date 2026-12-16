<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RuntimeException;

/** Owns bounded WordPress HTTP transport, redirect validation, and response projection for GitHub. */
final class GitHubApiClient {

	private const API_HOST   = 'api.github.com';
	private const API_ORIGIN = 'https://' . self::API_HOST;
	/** Timeout in seconds for GitHub JSON metadata API requests. */
	private const HTTP_TIMEOUT = 10;
	/** Timeout in seconds for streamed binary release ZIP downloads, matching Branch/Core transport expectations. */
	private const DOWNLOAD_HTTP_TIMEOUT = 120;
	private const RELEASE_ASSET_HOSTS   = array(
		'github-releases.githubusercontent.com',
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
	);

	/** @param null|callable():void $liveness_guard */
	public function __construct( private $liveness_guard = null ) {}

	public function api( string $path ): string {
		return self::API_ORIGIN . $path;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	public function request(
		string $url,
		#[\SensitiveParameter] ?string $token,
		#[\SensitiveParameter] array $headers,
		int $limit,
		?string $filename = null
	): array {
		$headers = array_merge(
			array(
				'Accept'               => 'application/vnd.github+json',
				'User-Agent'           => 'ran-wp-release-updater',
				'X-GitHub-Api-Version' => '2022-11-28',
			),
			$headers
		);
		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$current_url       = $url;
		$credentials_bound = true;
		for ( $redirects = 0; ; ++$redirects ) {
			$this->assert_live();
			$response = self::send( $current_url, $headers, $limit, $filename );
			$this->assert_live();
			$status = self::response_code( $response );
			if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}
			if ( $redirects >= 1 ) {
				throw new GitHubReleaseReadUnavailable( 'The GitHub redirect limit was exceeded.', 0, null, 'redirect_blocked' );
			}
			if ( null !== $filename ) {
				self::reset_stream_target( $filename );
			}

			$redirect_reason = null;
			$next_url        = self::validated_redirect_url( self::response_header( $response, 'location' ), $redirect_reason );
			if ( null === $next_url ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
				throw new GitHubReleaseReadUnavailable( 'The GitHub redirect is unsafe.', 0, null, $redirect_reason ?? 'redirect_blocked' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
			$next_host = strtolower( (string) parse_url( $next_url, PHP_URL_HOST ) );
			if ( self::API_HOST !== $next_host ) {
				$credentials_bound = false;
			}
			if ( ! $credentials_bound ) {
				unset( $headers['Authorization'] );
			}
			$current_url = $next_url;
		}
	}

	/** @param array<string,mixed> $response */
	public static function response_code( array $response ): int {
		if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
			throw new GitHubReleaseReadUnavailable( 'The WordPress HTTP response API is unavailable.' );
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( is_string( $status ) && 1 === preg_match( '/\A[1-5]\d{2}\z/D', $status ) ) {
			$status = (int) $status;
		}
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response status is invalid.', 0, null, 'response_invalid' );
		}
		return $status;
	}

	/** @param array<string,mixed> $response */
	public static function response_header( array $response, string $name ): ?string {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
			throw new GitHubReleaseReadUnavailable( 'The WordPress HTTP response API is unavailable.' );
		}
		$value = wp_remote_retrieve_header( $response, $name );
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : null;
	}

	/** @param array<string,mixed> $response */
	public static function response_body( array $response, int $limit ): string {
		if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
			throw new GitHubReleaseReadUnavailable( 'The WordPress HTTP response API is unavailable.' );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || strlen( $body ) > $limit ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response body is invalid.', 0, null, 'response_invalid' );
		}
		return $body;
	}

	private function assert_live(): void {
		if ( null !== $this->liveness_guard ) {
			( $this->liveness_guard )();
		}
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private static function send( string $url, #[\SensitiveParameter] array $headers, int $limit, ?string $filename ): array {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! function_exists( 'is_wp_error' ) ) {
			throw new GitHubReleaseReadUnavailable( 'WordPress safe HTTP is unavailable.' );
		}
		$args = array(
			'headers'             => $headers,
			'limit_response_size' => PHP_INT_MAX === $limit ? PHP_INT_MAX : $limit + 1,
			'redirection'         => 0,
			'timeout'             => null !== $filename ? self::DOWNLOAD_HTTP_TIMEOUT : self::HTTP_TIMEOUT,
		);
		if ( null !== $filename ) {
			$args['filename'] = $filename;
			$args['stream']   = true;
		}
		$response = wp_safe_remote_get( $url, $args );
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new GitHubReleaseReadUnavailable( 'The GitHub request failed.', 0, null, self::classify_transport_error( $response ) );
		}
		self::response_code( $response );
		if ( null === $filename ) {
			self::response_body( $response, $limit );
		}
		return $response;
	}

	/** Clears any 3xx redirect response bytes written to the stream target before following Location. */
	private static function reset_stream_target( string $filename ): void {
		$stat = RegularFileStat::read( $filename );
		if ( null === $stat ) {
			throw new RuntimeException( 'The GitHub stream target cannot be reset.' );
		}
		if ( 0 === $stat['size'] ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Truncate the verified local stream target in place before following a redirect.
		$handle = @fopen( $filename, 'r+b' );
		if ( ! is_resource( $handle ) ) {
			throw new RuntimeException( 'The GitHub stream target cannot be reset.' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Confirm the opened descriptor matches the verified regular file before truncating in place.
			$open = @fstat( $handle );
			if (
				! is_array( $open )
				|| 0100000 !== ( (int) $open['mode'] & 0170000 )
				|| (int) $open['dev'] !== (int) $stat['dev']
				|| (int) $open['ino'] !== (int) $stat['ino']
				|| ! ftruncate( $handle, 0 )
			) {
				throw new RuntimeException( 'The GitHub stream target cannot be reset.' );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exact native stream opened for redirect target reset.
			fclose( $handle );
			clearstatcache( true, $filename );
		}
	}

	/** Classifies a WordPress HTTP failure into a closed transport reason without echoing raw text. */
	private static function classify_transport_error( mixed $response ): string {
		if ( ! $response instanceof \WP_Error ) {
			return 'transport_other';
		}
		$code    = strtolower( (string) $response->get_error_code() );
		$message = is_callable( array( $response, 'get_error_message' ) ) ? strtolower( (string) $response->get_error_message() ) : '';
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
		return 'transport_other';
	}

	private static function validated_redirect_url( ?string $url, ?string &$reason = null ): ?string {
		$reason = null;
		if (
			null === $url
			|| '' === $url
			|| strlen( $url ) > 4096
			|| 1 === preg_match( '/[\x00-\x1f\x7f]/', $url )
			|| ! function_exists( 'wp_http_validate_url' )
			|| false === wp_http_validate_url( $url )
		) {
			$reason = 'redirect_blocked';
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$parts = parse_url( $url );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| ! is_string( $parts['host'] ?? null )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| isset( $parts['fragment'] )
		) {
			$reason = 'redirect_blocked';
			return null;
		}
		$host = strtolower( $parts['host'] );
		if (
			false !== filter_var( $host, FILTER_VALIDATE_IP )
			|| ( self::API_HOST !== $host && ! in_array( $host, self::RELEASE_ASSET_HOSTS, true ) )
		) {
			$reason = 'redirect_blocked';
			return null;
		}
		if ( self::signed_url_expired( (string) ( $parts['query'] ?? '' ) ) ) {
			$reason = 'signed_url_expired';
			return null;
		}
		return $url;
	}

	private static function signed_url_expired( string $query ): bool {
		if ( '' === $query ) {
			return false;
		}
		$values = array();
		foreach ( explode( '&', $query ) as $pair ) {
			list( $raw_key, $raw_value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$key                         = strtolower( rawurldecode( $raw_key ) );
			if ( ! in_array( $key, array( 'se', 'expires', 'x-amz-date', 'x-amz-expires' ), true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $values ) ) {
				return true;
			}
			$values[ $key ] = rawurldecode( $raw_value );
		}
		if ( array() === $values ) {
			return false;
		}
		$families = ( array_key_exists( 'se', $values ) ? 1 : 0 )
			+ ( array_key_exists( 'expires', $values ) ? 1 : 0 )
			+ ( ( array_key_exists( 'x-amz-date', $values ) || array_key_exists( 'x-amz-expires', $values ) ) ? 1 : 0 );
		if ( 1 !== $families ) {
			return true;
		}
		if ( array_key_exists( 'se', $values ) ) {
			if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z/D', $values['se'] ) ) {
				return true;
			}
			$base       = substr( $values['se'], 0, 19 ) . 'Z';
			$expires_at = self::exact_utc_date( '!Y-m-d\TH:i:s\Z', $base );
			return null === $expires_at || $expires_at <= time();
		}
		if ( array_key_exists( 'expires', $values ) ) {
			return 1 !== preg_match( '/\A\d{1,12}\z/D', $values['expires'] ) || (int) $values['expires'] <= time();
		}
		if (
			! isset( $values['x-amz-date'], $values['x-amz-expires'] )
			|| 1 !== preg_match( '/\A\d{8}T\d{6}Z\z/D', $values['x-amz-date'] )
			|| 1 !== preg_match( '/\A\d{1,7}\z/D', $values['x-amz-expires'] )
		) {
			return true;
		}
		$issued_at = self::exact_utc_date( '!Ymd\THis\Z', $values['x-amz-date'] );
		return null === $issued_at || $issued_at + (int) $values['x-amz-expires'] <= time();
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
}
