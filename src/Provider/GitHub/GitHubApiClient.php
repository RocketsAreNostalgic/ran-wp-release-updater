<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;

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
				ReleaseCustodyService::reset_stream_target( $filename );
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
			throw new GitHubReleaseReadUnavailable( 'The GitHub request failed.', 0, null, ReleaseCustodyService::classify_transport_error( $response ) );
		}
		self::response_code( $response );
		if ( null === $filename ) {
			self::response_body( $response, $limit );
		}
		return $response;
	}

	/** Validates a GitHub download redirect Location against HTTPS, host allowlist, and signed-URL expiry. */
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
		if ( ReleaseCustodyService::signed_url_expired( (string) ( $parts['query'] ?? '' ) ) ) {
			$reason = 'signed_url_expired';
			return null;
		}
		return $url;
	}
}
