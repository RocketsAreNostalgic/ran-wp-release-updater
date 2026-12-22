<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use RAN\WPReleaseUpdater\V1\Dependency\HttpTransferPolicy;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;

/** Owns bounded WordPress HTTP metadata transport, redirect validation, and response projection for GitHub. */
final class GitHubApiClient {

	private const API_HOST         = 'api.github.com';
	private const API_ORIGIN       = 'https://' . self::API_HOST;
	private const HTTP_TIMEOUT     = 10;
	private const REDIRECT_ORIGINS = array(
		'https://api.github.com',
		'https://github-releases.githubusercontent.com',
		'https://objects.githubusercontent.com',
		'https://release-assets.githubusercontent.com',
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
		int $limit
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

		$current_url          = $url;
		$credentials_stripped = false;
		for ( $redirects = 0; ; ++$redirects ) {
			$this->assert_live();
			$response = self::send( $current_url, $headers, $limit );
			$this->assert_live();
			$status = self::response_code( $response );
			if ( ! HttpTransferPolicy::is_redirect_status( $status ) ) {
				return $response;
			}
			if ( $redirects >= 1 ) {
				throw new GitHubReleaseReadUnavailable( 'The GitHub redirect limit was exceeded.', 0, null, 'redirect_blocked' );
			}

			$location = self::response_header( $response, 'location' );
			if ( null === $location || ! str_starts_with( strtolower( $location ), 'https://' ) ) {
				throw new GitHubReleaseReadUnavailable( 'The GitHub redirect is unsafe.', 0, null, 'redirect_blocked' );
			}
			$resolved        = HttpTransferPolicy::resolve_redirect(
				$current_url,
				$location,
				self::REDIRECT_ORIGINS,
				array( self::API_ORIGIN ),
				$credentials_stripped
			);
			$redirect_reason = null;
			$next_url        = null !== $resolved
				? ReleaseDownloadTransport::validated_https_url( $resolved['url'], self::REDIRECT_ORIGINS, $redirect_reason )
				: null;
			if ( null === $resolved || null === $next_url ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
				throw new GitHubReleaseReadUnavailable( 'The GitHub redirect is unsafe.', 0, null, $redirect_reason ?? 'redirect_blocked' );
			}
			$credentials_stripped = $resolved['strip_auth'];
			if ( $credentials_stripped ) {
				$stripped = HttpTransferPolicy::strip_auth_headers( $headers );
				$headers  = array();
				foreach ( $stripped as $name => $value ) {
					if ( is_string( $value ) ) {
						$headers[ $name ] = $value;
					}
				}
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
		if ( ! is_string( $body ) ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response body is invalid.', 0, null, 'response_invalid' );
		}
		if ( strlen( $body ) > $limit ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response body exceeds the size limit.', 0, null, 'response_too_large' );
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
	private static function send( string $url, #[\SensitiveParameter] array $headers, int $limit ): array {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! function_exists( 'is_wp_error' ) ) {
			throw new GitHubReleaseReadUnavailable( 'WordPress safe HTTP is unavailable.' );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'headers'             => $headers,
				'limit_response_size' => PHP_INT_MAX === $limit ? PHP_INT_MAX : $limit + 1,
				'redirection'         => 0,
				'timeout'             => self::HTTP_TIMEOUT,
			)
		);
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new GitHubReleaseReadUnavailable( 'The GitHub request failed.', 0, null, ReleaseDownloadTransport::classify_transport_error( $response, $url ) );
		}
		self::response_code( $response );
		self::response_body( $response, $limit );
		return $response;
	}
}
