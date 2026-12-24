<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure-PHP HTTP transfer policy for HTTPS origin allowlisting, auth-header stripping,
 * fail-closed redirect resolution, and bounded retry/rate-limit delay parsing.
 */
final class HttpTransferPolicy {

	public const MAX_URL_BYTES           = 4096;
	public const DEFAULT_MAX_RETRY_AFTER = 86400;
	public const REDIRECT_STATUSES       = array( 301, 302, 303, 307, 308 );
	public const SENSITIVE_HEADERS       = array( 'authorization', 'private-token', 'job-token', 'deploy-token', 'proxy-authorization', 'cookie', 'x-api-key', 'x-auth-token', 'x-gitlab-token' );

	/**
	 * Normalize an HTTPS origin (`https://host[:port]`, omitting `:443`), or return null.
	 *
	 * Rejects non-HTTPS schemes, userinfo (including bare `@`), fragments, backslashes,
	 * control/non-ASCII bytes, URLs over `MAX_URL_BYTES`, invalid/empty ports, and (when
	 * `$allow_path` is false) any path (including a trailing slash) or query string. IP
	 * literals are rejected unless `$allow_ip_hosts` is true. Single-label hosts such as
	 * `localhost` are always rejected.
	 */
	public static function normalize_origin( #[\SensitiveParameter] string $value, bool $allow_path = false, bool $allow_ip_hosts = false ): ?string {
		$parsed = self::parse_https_url( $value, $allow_ip_hosts );
		if ( null === $parsed || ( ! $allow_path && ( '' !== $parsed['path'] || '' !== $parsed['query'] ) ) ) {
			return null;
		}
		return $parsed['origin'];
	}

	/**
	 * Normalize a non-empty list of strict HTTPS origins, failing closed (`null`) if empty
	 * or if any entry is invalid.
	 *
	 * @param array<mixed> $origins Candidate origin strings.
	 * @return non-empty-list<string>|null
	 */
	public static function normalize_allowed_origins( array $origins, bool $allow_ip_hosts = false ): ?array {
		if ( array() === $origins ) {
			return null;
		}
		$normalized = array();
		foreach ( $origins as $origin ) {
			$canonical = is_string( $origin ) ? self::normalize_origin( $origin, false, $allow_ip_hosts ) : null;
			if ( null === $canonical ) {
				return null;
			}
			$normalized[ $canonical ] = true;
		}
		/** @var non-empty-list<string> $list */
		$list = array_keys( $normalized );
		return $list;
	}

	/**
	 * Report whether an HTTPS URL matches a non-empty allowed-origin list (fail-closed).
	 *
	 * @param array<mixed> $allowed_origins Allowed strict HTTPS origins.
	 */
	public static function origin_allowed( #[\SensitiveParameter] string $url, array $allowed_origins, bool $allow_ip_hosts = false ): bool {
		$allowed = self::normalize_allowed_origins( $allowed_origins, $allow_ip_hosts );
		$origin  = null !== $allowed ? self::normalize_origin( $url, true, $allow_ip_hosts ) : null;
		return null !== $allowed && null !== $origin && in_array( $origin, $allowed, true );
	}

	/**
	 * Strip credential-bearing headers (case-insensitively), invalid HTTP header names,
	 * and headers carrying unsafe non-string or control-byte values.
	 *
	 * Pass custom or provider-specific credential header names via `$extra_names` whenever
	 * an endpoint uses headers outside `SENSITIVE_HEADERS`.
	 *
	 * @param array<mixed, mixed> $headers     Outbound request headers.
	 * @param list<string>        $extra_names Additional custom credential header names to strip.
	 * @return array<string, string|list<string>>
	 */
	public static function strip_auth_headers( #[\SensitiveParameter] array $headers, array $extra_names = array() ): array {
		$blocked = array_fill_keys( self::SENSITIVE_HEADERS, true );
		foreach ( $extra_names as $extra ) {
			$name = strtolower( trim( $extra, " \t\r\n\0\x0B" ) );
			if ( '' !== $name ) {
				$blocked[ $name ] = true;
			}
		}
		$clean = array();
		foreach ( $headers as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== \preg_match( "/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/", $name ) || isset( $blocked[ strtolower( $name ) ] ) ) {
				continue;
			}
			$safe = self::safe_header_value( $value );
			if ( null !== $safe ) {
				$clean[ $name ] = $safe;
			}
		}
		return $clean;
	}

	/** Report whether an HTTP status code is a handled redirect status. */
	public static function is_redirect_status( int $status ): bool {
		return in_array( $status, self::REDIRECT_STATUSES, true );
	}

	/**
	 * Resolve and validate one HTTP redirect hop against explicit origin allowlists.
	 *
	 * Fails closed (`null`) on empty/invalid allowlists, unsafe URLs, or disallowed origins.
	 * Auth stripping is monotonic: once stripped, when `$credential_origins` is empty or
	 * contains any invalid entry (even on same-origin hops), or when either the current or
	 * target origin is outside `$credential_origins`, `strip_auth` is true.
	 *
	 * @param array<mixed> $allowed_redirect_origins Non-empty list of allowed HTTPS redirect origins.
	 * @param array<mixed> $credential_origins       Optional HTTPS origins permitted to retain auth headers.
	 * @return array{url: string, origin: string, strip_auth: bool}|null
	 */
	public static function resolve_redirect( #[\SensitiveParameter] string $current_url, #[\SensitiveParameter] string $location, array $allowed_redirect_origins, array $credential_origins = array(), bool $credentials_already_stripped = false, bool $allow_ip_hosts = false ): ?array {
		$allowed = self::normalize_allowed_origins( $allowed_redirect_origins, $allow_ip_hosts );
		$current = null !== $allowed ? self::parse_https_url( $current_url, $allow_ip_hosts ) : null;
		if ( null === $allowed || null === $current || ! self::is_safe_url_chars( $location ) ) {
			return null;
		}
		$target = self::parse_https_url( self::resolve_location_candidate( $current, $location ), $allow_ip_hosts );
		if ( null === $target || ! in_array( $target['origin'], $allowed, true ) ) {
			return null;
		}
		$normalized_path = '' !== $target['path'] ? self::remove_dot_segments( $target['path'] ) : '';
		$strip_auth      = $credentials_already_stripped;
		if ( ! $strip_auth ) {
			$allowed_creds = self::normalize_allowed_origins( $credential_origins, $allow_ip_hosts );
			$strip_auth    = null === $allowed_creds
				|| ! in_array( $current['origin'], $allowed_creds, true )
				|| ! in_array( $target['origin'], $allowed_creds, true );
		}
		return array(
			'url'        => $target['origin'] . $normalized_path . $target['query'],
			'origin'     => $target['origin'],
			'strip_auth' => $strip_auth,
		);
	}

	/** Parse a bounded `Retry-After` header (delta-seconds or exact RFC 7231 IMF-fixdate). */
	public static function parse_retry_after( ?string $value, ?int $now = null, int $max_seconds = self::DEFAULT_MAX_RETRY_AFTER ): ?int {
		if ( null === $value || $max_seconds < 0 || strlen( $value ) > 128 || 1 !== \preg_match( '/\A[\x20-\x7E]+\z/', $value ) ) {
			return null;
		}
		$trimmed = trim( $value, " \t" );
		if ( 1 === \preg_match( '/\A[0-9]+\z/', $trimmed ) ) {
			return self::clamp_unsigned_decimal( $trimmed, $max_seconds );
		}
		if ( 1 !== \preg_match( '/\A(Mon|Tue|Wed|Thu|Fri|Sat|Sun), ([0-3][0-9]) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) ([0-9]{4}) ([0-2][0-9]):([0-5][0-9]):([0-5][0-9]) GMT\z/', $trimmed ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!D, d M Y H:i:s \G\M\T', $trimmed, new DateTimeZone( 'UTC' ) );
		return $parsed instanceof DateTimeImmutable && $parsed->format( 'D, d M Y H:i:s \G\M\T' ) === $trimmed
			? self::clamp_epoch_delay( $parsed->getTimestamp(), $now ?? time(), $max_seconds )
			: null;
	}

	/** Parse a bounded `X-RateLimit-Reset` Unix epoch timestamp into a wait delay in seconds. */
	public static function parse_rate_limit_reset( ?string $value, ?int $now = null, int $max_seconds = self::DEFAULT_MAX_RETRY_AFTER ): ?int {
		if ( null === $value || $max_seconds < 0 || strlen( $value ) > 64 || 1 !== \preg_match( '/\A[\x20-\x7E]+\z/', $value ) ) {
			return null;
		}
		$trimmed = trim( $value, " \t" );
		if ( 1 !== \preg_match( '/\A[0-9]+\z/', $trimmed ) ) {
			return null;
		}
		$digits  = ltrim( $trimmed, '0' );
		$digits  = '' === $digits ? '0' : $digits;
		$max_int = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $max_int ) || ( strlen( $digits ) === strlen( $max_int ) && strcmp( $digits, $max_int ) > 0 ) ) {
			return $max_seconds;
		}
		return self::clamp_epoch_delay( (int) $digits, $now ?? time(), $max_seconds );
	}

	/** @return array{origin: string, path: string, query: string, url: string}|null */
	private static function parse_https_url( #[\SensitiveParameter] string $url, bool $allow_ip_hosts ): ?array {
		if ( ! self::is_safe_url_chars( $url ) || 1 !== \preg_match( '/\Ahttps:\/\/([^\/?#]+)(\/[^?#]*)?(\?[^#]*)?\z/i', $url, $matches ) || str_contains( $matches[1], '@' ) ) {
			return null;
		}
		$origin = self::normalize_authority( $matches[1], $allow_ip_hosts );
		if ( null === $origin ) {
			return null;
		}
		$path  = $matches[2] ?? '';
		$query = $matches[3] ?? '';
		return array(
			'origin' => $origin,
			'path'   => $path,
			'query'  => $query,
			'url'    => $origin . $path . $query,
		);
	}

	private static function is_safe_url_chars( #[\SensitiveParameter] string $value ): bool {
		return '' !== $value && strlen( $value ) <= self::MAX_URL_BYTES && 1 === \preg_match( '/\A[\x21-\x7E]+\z/', $value ) && ! str_contains( $value, '\\' ) && ! str_contains( $value, '#' );
	}

	private static function normalize_authority( #[\SensitiveParameter] string $authority, bool $allow_ip_hosts ): ?string {
		if ( str_starts_with( $authority, '[' ) ) {
			if ( ! $allow_ip_hosts || 1 !== \preg_match( '/\A\[([^\[\]]+)\](?::([0-9]*))?\z/', $authority, $m ) || str_contains( $m[1], '%' ) || false === filter_var( $m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			$host = '[' . strtolower( $m[1] ) . ']';
		} else {
			if ( 1 !== \preg_match( '/\A([^:\[\]]+)(?::([0-9]*))?\z/', $authority, $m ) ) {
				return null;
			}
			$host = strtolower( $m[1] );
			if ( ! self::is_valid_host( $host, $allow_ip_hosts ) ) {
				return null;
			}
		}
		if ( ! array_key_exists( 2, $m ) ) {
			return 'https://' . $host;
		}
		if ( 1 !== \preg_match( '/\A[1-9][0-9]{0,4}\z/', $m[2] ) || (int) $m[2] > 65535 ) {
			return null;
		}
		return 443 === (int) $m[2] ? 'https://' . $host : 'https://' . $host . ':' . (int) $m[2];
	}

	private static function is_valid_host( string $host, bool $allow_ip_hosts ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $allow_ip_hosts && 1 === \preg_match( '/\A(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*)){3}\z/', $host );
		}
		if ( strlen( $host ) > 253 || ! str_contains( $host, '.' ) || str_starts_with( $host, '.' ) || str_ends_with( $host, '.' ) ) {
			return false;
		}
		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			if ( 1 !== \preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label ) ) {
				return false;
			}
		}
		return 1 === \preg_match( '/\A(?:[a-z]{2,63}|xn--[a-z0-9](?:[a-z0-9-]{0,57}[a-z0-9])?)\z/', $labels[ count( $labels ) - 1 ] );
	}

	/** @param array{origin: string, path: string, query: string, url: string} $current */
	private static function resolve_location_candidate( #[\SensitiveParameter] array $current, #[\SensitiveParameter] string $location ): string {
		if ( str_starts_with( $location, '//' ) ) {
			return 'https:' . $location;
		}
		if ( 1 === \preg_match( '/\A[A-Za-z][A-Za-z0-9+.-]*:/', $location ) ) {
			return $location;
		}
		if ( str_starts_with( $location, '?' ) ) {
			return $current['origin'] . ( '' !== $current['path'] ? $current['path'] : '/' ) . $location;
		}
		$split     = explode( '?', $location, 2 );
		$loc_query = isset( $split[1] ) ? '?' . $split[1] : '';
		$pos       = strrpos( $current['path'], '/' );
		$base_dir  = false === $pos ? '/' : substr( $current['path'], 0, $pos + 1 );
		$merged    = str_starts_with( $split[0], '/' ) ? $split[0] : $base_dir . $split[0];
		return $current['origin'] . self::remove_dot_segments( $merged ) . $loc_query;
	}

	private static function remove_dot_segments( #[\SensitiveParameter] string $path ): string {
		$output   = array();
		$trailing = false;
		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			if ( '.' === $segment ) {
				$trailing = true;
			} elseif ( '..' === $segment ) {
				array_pop( $output );
				$trailing = true;
			} else {
				$output[] = $segment;
				$trailing = false;
			}
		}
		$normalized = '/' . implode( '/', $output );
		return $trailing && '/' !== $normalized ? $normalized . '/' : $normalized;
	}

	/** @return string|list<string>|null */
	private static function safe_header_value( #[\SensitiveParameter] mixed $value ): string|array|null {
		if ( is_string( $value ) ) {
			return 0 === \preg_match( '/[\x00-\x1F\x7F]/', $value ) ? $value : null;
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value ) {
			return null;
		}
		$clean = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || 1 === \preg_match( '/[\x00-\x1F\x7F]/', $item ) ) {
				return null;
			}
			$clean[] = $item;
		}
		return $clean;
	}

	private static function clamp_unsigned_decimal( string $decimal, int $max_seconds ): int {
		$digits  = ltrim( $decimal, '0' );
		$max_str = (string) $max_seconds;
		if ( '' === $digits ) {
			return 0;
		}
		return strlen( $digits ) > strlen( $max_str ) || ( strlen( $digits ) === strlen( $max_str ) && strcmp( $digits, $max_str ) > 0 ) ? $max_seconds : (int) $digits;
	}

	private static function clamp_epoch_delay( int $target_epoch, int $reference_epoch, int $max_seconds ): int {
		if ( $target_epoch <= $reference_epoch ) {
			return 0;
		}
		return $reference_epoch <= PHP_INT_MAX - $max_seconds && $target_epoch >= $reference_epoch + $max_seconds ? $max_seconds : $target_epoch - $reference_epoch;
	}
}
