<?php

/**
 * Lazy-loaded, symbol-free JSON manifest release source factory.
 *
 * Declares zero named classes, functions, or constants so older and newer 1.x
 * copies coexist with zero pre-election classload or OPcache overhead.
 */

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

return static function (
	#[SensitiveParameter] string $manifest_url,
	array $allowed_download_origins,
	#[SensitiveParameter] ?Closure $credentials,
	string $repository_id,
	?string $effective_details_url
): ?array {
	/** @var array<string,array{identity:string,web_origin:string,list_releases:Closure,resolve_release:Closure}> $public_cache */
	static $public_cache = array();
	/** @var WeakMap<Closure,array<string,array{identity:string,web_origin:string,list_releases:Closure,resolve_release:Closure}>>|null $private_cache */
	static $private_cache = null;

	if ( '' === $manifest_url || 2048 < strlen( $manifest_url ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $manifest_url ) || str_contains( $manifest_url, '\\' ) || ! array_is_list( $allowed_download_origins ) ) {
		return null;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Derive canonical manifest origin via winning copy's CanonicalUpdateUri.
	$parts           = parse_url( $manifest_url );
	$manifest_origin = is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
		&& is_string( $parts['host'] ?? null ) && is_string( $parts['path'] ?? null ) && '' !== $parts['path']
		&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] ) && ! isset( $parts['fragment'] )
		? CanonicalUpdateUri::canonicalize_origin( 'https://' . $parts['host'] )
		: null;
	if ( null === $manifest_origin ) {
		return null;
	}
	$manifest_host = substr( $manifest_origin, 8 );
	$origins_map   = array( $manifest_origin => true );
	foreach ( $allowed_download_origins as $raw_origin ) {
		$canonical = is_string( $raw_origin ) ? CanonicalUpdateUri::canonicalize_origin( $raw_origin ) : null;
		if ( null === $canonical ) {
			return null;
		}
		$origins_map[ $canonical ] = true;
	}
	$origins = array_keys( $origins_map );
	sort( $origins, SORT_STRING );
	if ( 8 < count( $origins ) ) {
		return null;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical memoization key for duplicate registration identity.
	$cache_key = hash( 'sha256', json_encode( array( $manifest_url, $origins, $repository_id, $effective_details_url ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
	if ( null === $credentials ) {
		if ( isset( $public_cache[ $cache_key ] ) ) {
			return $public_cache[ $cache_key ];
		}
	} else {
		if ( null === $private_cache ) {
			/** @var WeakMap<Closure,array<string,array{identity:string,web_origin:string,list_releases:Closure,resolve_release:Closure}>> $weak */
			$weak          = new WeakMap();
			$private_cache = $weak;
		}
		if ( isset( $private_cache[ $credentials ][ $cache_key ] ) ) {
			return $private_cache[ $credentials ][ $cache_key ];
		}
	}

	$valid_token  = static fn ( #[SensitiveParameter] mixed $v ): bool => is_string( $v ) && 1 === preg_match( '/\A[\x21-\x7E]{1,4089}\z/D', $v );
	$err          = static function ( string $code, string $reason, ?int $http = null, ?int $retry = null, ?bool $cred = null, ?int $reset = null, ?int $remaining = null ): array {
		$fault = array_filter(
			array(
				'reason'             => $reason,
				'http_status'        => $http,
				'retry_after'        => $retry,
				'reset_at'           => $reset,
				'remaining'          => $remaining,
				'credential_present' => $cred,
			),
			static fn ( mixed $v ): bool => null !== $v
		);
		$out   = array(
			'ok'    => false,
			'code'  => $code,
			'fault' => $fault,
		);
		if ( 'rate_limited' === $code ) {
			$out['retry_after'] = $retry;
		}
		return $out;
	};
	$is_presigned = static function ( #[SensitiveParameter] string $query ): bool {
		foreach ( explode( '&', $query ) as $pair ) {
			$name = strtolower( rawurldecode( explode( '=', $pair, 2 )[0] ) );
			if ( str_starts_with( $name, 'x-amz-' ) || str_starts_with( $name, 'x-goog-' )
				|| in_array( $name, array( 'se', 'expires', 'signature', 'sig', 'awsaccesskeyid' ), true ) ) {
				return true;
			}
		}
		return false;
	};

	/** @var array{etag:?string,last_modified:?string,data:?array<string,mixed>} $cache */
	$cache = array(
		'etag'          => null,
		'last_modified' => null,
		'data'          => null,
	);

	/**
	 * @param array<string,mixed> $conditional
	 * @return array<string,mixed>
	 */
	$fetch = static function ( array $conditional ) use ( $manifest_url, $credentials, $repository_id, $valid_token, $err, &$cache ): array {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! function_exists( 'wp_remote_retrieve_response_code' )
			|| ! function_exists( 'wp_remote_retrieve_body' ) || ! function_exists( 'wp_remote_retrieve_header' ) || ! function_exists( 'is_wp_error' ) ) {
			return $err( 'operation_failed', 'transport_other' );
		}
		$refusal = function_exists( 'wp_http_validate_url' ) ? ReleaseDownloadTransport::wordpress_url_refusal( $manifest_url ) : null;
		if ( null !== $refusal ) {
			return $err( 'operation_failed', $refusal );
		}
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'ran-wp-release-updater',
		);
		$token   = null;
		if ( null !== $credentials ) {
			try {
				$token = $credentials();
			} catch ( Throwable ) {
				return $err( 'credential_unavailable', 'credential_resolver_failed' );
			}
			if ( null !== $token ) {
				if ( ! $valid_token( $token ) ) {
					return $err( 'credential_unavailable', 'credential_format_invalid' );
				}
				$headers['Authorization'] = 'Bearer ' . $token;
			}
		}
		$req_etag = is_string( $conditional['etag'] ?? null ) && ReleaseCustodyService::valid_etag( $conditional['etag'] ) ? $conditional['etag'] : null;
		$req_lm   = is_string( $conditional['last_modified'] ?? null ) && ReleaseCustodyService::valid_last_modified( $conditional['last_modified'] ) ? $conditional['last_modified'] : null;
		try {
			$http = ReleaseDownloadTransport::request_bounded( $manifest_url, $headers, 1048576, $conditional );
		} catch ( ReleaseFailure $failure ) {
			return array(
				'ok'    => false,
				'code'  => $failure->release_code,
				'fault' => $failure->fault ?? array( 'reason' => 'transport_other' ),
			);
		}
		$status = $http['status'];
		if ( 304 === $status && ( null !== $req_etag || null !== $req_lm ) ) {
			return array(
				'ok'           => true,
				'not_modified' => true,
				'conditional'  => array(
					'etag'          => $http['conditional']['etag'] ?? $req_etag,
					'last_modified' => $http['conditional']['last_modified'] ?? $req_lm,
				),
			);
		}
		if ( 200 !== $status ) {
			$rate = 403 === $status || 429 === $status ? ReleaseDownloadTransport::classify_rate_limit( $http['response'] ) : null;
			if ( null !== $rate && $rate['limited'] ) {
				return $err( 'rate_limited', 403 === $status && 0 !== $rate['remaining'] ? 'rate_limited_secondary' : 'rate_limited', $status, $rate['retry_after'], 403 === $status ? null !== $token : null, $rate['reset_at'], $rate['remaining'] );
			}
			return match ( true ) {
				in_array( $status, array( 401, 403, 404 ), true ) => $err( 'repository_access_unavailable', 'http_' . $status, $status, null, null !== $token ),
				500 <= $status && 599 >= $status => $err( 'operation_failed', 'http_5xx', $status ),
				default => $err( 'operation_failed', 'response_invalid', $status ),
			};
		}
		try {
			$data = json_decode( $http['body'], true, 64, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			$data = null;
		}
		if ( ! is_array( $data ) || ! is_string( $data['package_id'] ?? null ) || ! is_array( $data['releases'] ?? null ) || ! array_is_list( $data['releases'] ) ) {
			return $err( 'operation_failed', 'response_invalid', 200 );
		}
		if ( ! hash_equals( $repository_id, $data['package_id'] ) ) {
			return $err( 'repository_identity_changed', 'repository_identity_changed' );
		}
		$cache = $http['conditional'] + array( 'data' => $data );
		return array(
			'ok'           => true,
			'not_modified' => false,
			'data'         => $data,
			'conditional'  => $http['conditional'],
		);
	};

	/** @param array<string,mixed> $item */
	$asset_id = static fn ( array $item ): mixed => array_key_exists( 'asset_id', $item )
		? $item['asset_id']
		: ( is_string( $item['id'] ?? null ) && is_string( $item['filename'] ?? null ) ? 'manifest:' . hash( 'sha256', $item['id'] . "\0" . $item['filename'] ) : null );

	$authorize = null === $credentials ? null : static function ( #[SensitiveParameter] string $url ) use ( $manifest_host, $credentials, $valid_token, $is_presigned ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Verify exact same-origin match before attaching Hop-1 Bearer auth.
		$u = parse_url( $url );
		if ( ! is_array( $u ) || 'https' !== strtolower( (string) ( $u['scheme'] ?? '' ) ) || isset( $u['port'] )
			|| ! is_string( $u['host'] ?? null ) || strtolower( $u['host'] ) !== $manifest_host
			|| ( is_string( $u['query'] ?? null ) && '' !== $u['query'] && $is_presigned( $u['query'] ) ) ) {
			return null;
		}
		$token = $credentials();
		return null === $token ? null : array( 'Authorization' => $valid_token( $token ) ? 'Bearer ' . $token : '' );
	};

	$source = array(
		'identity'        => 'json_manifest',
		'web_origin'      => $manifest_origin,
		/**
		 * @param array<string,mixed> $conditional
		 * @return array<string,mixed>
		 */
		'list_releases'   => static function ( array $conditional = array() ) use ( $fetch, $asset_id, $effective_details_url ): array {
			$res = $fetch( $conditional );
			if ( true !== $res['ok'] || true === $res['not_modified'] ) {
				return true === $res['ok'] ? array(
					'ok'           => true,
					'not_modified' => true,
					'candidates'   => array(),
					'conditional'  => $res['conditional'],
				) : $res;
			}
			$candidates = array();
			foreach ( $res['data']['releases'] as $item ) {
				if ( ! is_array( $item ) ) {
					$candidates[] = $item;
					continue;
				}
				$candidate = array(
					'release_identity'      => $item['id'] ?? null,
					'tag'                   => $item['tag'] ?? null,
					'prerelease'            => array_key_exists( 'prerelease', $item ) ? $item['prerelease'] : false,
					'publication_immutable' => false,
					'published_at'          => $item['published_at'] ?? null,
					'details_url'           => array_key_exists( 'details_url', $item ) ? $item['details_url'] : $effective_details_url,
					'expected_asset_names'  => is_string( $item['filename'] ?? null ) ? array( $item['filename'] ) : array(),
					'artifact_identity'     => $asset_id( $item ),
					'artifact_sha256'       => $item['sha256'] ?? null,
				);
				if ( array_key_exists( 'draft', $item ) ) {
					$candidate['draft'] = $item['draft'];
				}
				$candidates[] = $candidate;
			}
			return array(
				'ok'          => true,
				'conditional' => $res['conditional'],
				'candidates'  => $candidates,
			);
		},
		/** @return array<string,mixed> */
		'resolve_release' => static function ( string $release_id ) use ( $fetch, $asset_id, $origins, $authorize, $repository_id, $effective_details_url, $err, &$cache ): array {
			$cond = is_array( $cache['data'] ) ? array(
				'etag'          => $cache['etag'],
				'last_modified' => $cache['last_modified'],
			) : array();
			$res  = $fetch( $cond );
			if ( true !== $res['ok'] ) {
				return $res;
			}
			if ( true === $res['not_modified'] ) {
				if ( ! is_array( $cache['data'] ) || ! is_string( $cache['data']['package_id'] ?? null ) || ! is_array( $cache['data']['releases'] ?? null ) ) {
					return $err( 'operation_failed', 'response_invalid' );
				}
				$data = $cache['data'];
				if ( ! hash_equals( $repository_id, $data['package_id'] ) ) {
					return $err( 'repository_identity_changed', 'repository_identity_changed' );
				}
			} else {
				$data = $res['data'];
			}
			foreach ( $data['releases'] as $item ) {
				if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || ! hash_equals( $release_id, $item['id'] ) ) {
					continue;
				}
				$resolved = array(
					'ok'                  => true,
					'repository_identity' => $data['package_id'],
					'release_identity'    => $item['id'],
					'tag'                 => $item['tag'] ?? null,
					'prerelease'          => array_key_exists( 'prerelease', $item ) ? $item['prerelease'] : false,
					'details_url'         => array_key_exists( 'details_url', $item ) ? $item['details_url'] : $effective_details_url,
					'commit_identity'     => $item['commit_identity'] ?? null,
					'artifact_filename'   => $item['filename'] ?? null,
					'artifact_identity'   => $asset_id( $item ),
					'artifact_size'       => $item['size'] ?? null,
					'artifact_sha256'     => $item['sha256'] ?? null,
					'assurance_facts'     => array(
						'publication_immutable' => false,
						'provenance_verified'   => false,
					),
					'download'            => array(
						'url'              => $item['zip_url'] ?? null,
						'allowed_origins'  => $origins,
						'redirect_origins' => $origins,
						'headers'          => array( 'Accept' => 'application/octet-stream' ),
						'authorize'        => $authorize,
					),
				);
				if ( array_key_exists( 'draft', $item ) ) {
					$resolved['draft'] = $item['draft'];
				}
				if ( is_string( $item['published_at'] ?? null ) ) {
					$resolved['published_at'] = $item['published_at'];
				}
				if ( is_string( $item['notes'] ?? null ) ) {
					$resolved['release_notes'] = $item['notes'];
				}
				if ( is_string( $item['changelog_html'] ?? null ) ) {
					$resolved['changelog_html'] = $item['changelog_html'];
				}
				return $resolved;
			}
			return array(
				'ok'   => false,
				'code' => 'release_unavailable',
			);
		},
	);

	if ( null === $credentials ) {
		if ( 128 <= count( $public_cache ) ) {
			$public_cache = array();
		}
		$public_cache[ $cache_key ] = $source;
	} else {
		$entries                       = $private_cache[ $credentials ] ?? array();
		$entries[ $cache_key ]         = $source;
		$private_cache[ $credentials ] = $entries;
	}
	return $source;
};
