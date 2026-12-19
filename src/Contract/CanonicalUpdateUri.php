<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

final class CanonicalUpdateUri {

	/** Matches PackageIdentityValidator::parse_header() header value ceiling. */
	public const MAX_URI_BYTES = 500;

	private const BOUNDARY_KEYS = array(
		'archive_preflight',
		'configuration',
		'offer',
		'staged_package',
	);

	/**
	 * @param array<string, mixed> $boundaries
	 */
	public static function canonicalize_boundaries( array $boundaries ): ?string {
		if ( count( $boundaries ) !== count( self::BOUNDARY_KEYS ) ) {
			return null;
		}

		$canonical = null;
		foreach ( self::BOUNDARY_KEYS as $key ) {
			if ( ! array_key_exists( $key, $boundaries ) || ! is_string( $boundaries[ $key ] ) ) {
				return null;
			}

			$current = self::canonicalize( $boundaries[ $key ] );
			if ( null === $current || ( null !== $canonical && ! hash_equals( $canonical, $current ) ) ) {
				return null;
			}

			$canonical = $current;
		}

		return $canonical;
	}

	/**
	 * Canonicalizes a public HTTPS Update URI (`https://<multi-label-host>/<path>`).
	 *
	 * Explicit ports (including `:443`), single-label hosts (such as `localhost`),
	 * IP literals, Punycode (`xn--`), userinfo, query strings, fragments, and dot
	 * path segments are intentionally rejected.
	 */
	public static function canonicalize( string $uri ): ?string {
		if ( '' === $uri
			|| strlen( $uri ) > self::MAX_URI_BYTES
			|| 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $uri )
			|| str_contains( $uri, '\\' )
		) {
			return null;
		}

		if ( 1 !== preg_match(
			'#\A(?<scheme>https)://(?<host>[A-Za-z0-9.-]+)/(?<path>[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*/?)\z#Di',
			$uri,
			$matches
		) ) {
			return null;
		}

		$host = self::canonical_host( $matches['host'] );
		if ( null === $host ) {
			return null;
		}

		$path = $matches['path'];
		foreach ( explode( '/', rtrim( $path, '/' ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}

		return 'https://' . $host . '/' . rtrim( $path, '/' );
	}

	/**
	 * Canonicalizes a strict HTTPS web or API origin (`https://<multi-label-host>`).
	 *
	 * Rejects paths, ports (including `:443`), single-label hosts, IP literals,
	 * Punycode (`xn--`), userinfo, queries, and fragments.
	 */
	public static function canonicalize_origin( string $origin ): ?string {
		if ( '' === $origin
			|| 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $origin )
			|| str_contains( $origin, '\\' )
		) {
			return null;
		}

		if ( 1 !== preg_match( '#\A(?<scheme>https)://(?<host>[A-Za-z0-9.-]+)\z#Di', $origin, $matches ) ) {
			return null;
		}

		$host = self::canonical_host( $matches['host'] );
		return null === $host ? null : 'https://' . $host;
	}

	private static function canonical_host( string $raw_host ): ?string {
		$host = strtolower( $raw_host );
		if ( strlen( $host ) > 253
			|| str_ends_with( $host, '.' )
			|| ! str_contains( $host, '.' )
			|| self::is_numeric_ip_literal( $host )
		) {
			return null;
		}

		foreach ( explode( '.', $host ) as $label ) {
			if ( str_starts_with( $label, 'xn--' )
				|| 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label )
			) {
				return null;
			}
		}

		return $host;
	}

	private static function is_numeric_ip_literal( string $host ): bool {
		return 1 === preg_match(
			'/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}\z/Di',
			$host
		);
	}
}
