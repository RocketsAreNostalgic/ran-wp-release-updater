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
	$manifest_origin = is_array( $parts ) && '' !== ( $parts['path'] ?? '' )
		&& null === ( $parts['user'] ?? $parts['pass'] ?? $parts['port'] ?? $parts['fragment'] ?? null )
		? CanonicalUpdateUri::canonicalize_origin( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) )
		: null;
	if ( null === $manifest_origin ) {
		return null;
	}
	$origins_map = array( $manifest_origin => true );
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
	if ( null !== $credentials && null === $private_cache ) {
		/** @var WeakMap<Closure,array<string,array{identity:string,web_origin:string,list_releases:Closure,resolve_release:Closure}>> $weak */
		$weak          = new WeakMap();
		$private_cache = $weak;
	}
	$cached_source = null === $credentials ? ( $public_cache[ $cache_key ] ?? null ) : ( $private_cache[ $credentials ][ $cache_key ] ?? null );
	if ( null !== $cached_source ) {
		return $cached_source;
	}

	$valid_token  = static fn ( #[SensitiveParameter] mixed $v ): bool => is_string( $v ) && 1 === preg_match( '/\A[\x21-\x7E]{1,4089}\z/D', $v );
	$err          = static fn ( string $code, string $reason, ?int $http = null, ?bool $cred = null ): array => array(
		'ok'    => false,
		'code'  => $code,
		'fault' => array(
			'reason'             => $reason,
			'http_status'        => $http,
			'credential_present' => $cred,
		),
	);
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
		$req_etag = ReleaseCustodyService::valid_etag( $conditional['etag'] ?? null ) ? $conditional['etag'] : null;
		$req_lm   = ReleaseCustodyService::valid_last_modified( $conditional['last_modified'] ?? null ) ? $conditional['last_modified'] : null;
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
				$failure = ReleaseDownloadTransport::rate_limit_failure( $status, $rate, 403 === $status ? null !== $token : null );
				return array(
					'ok'          => false,
					'code'        => $failure->release_code,
					'retry_after' => $failure->retry_after,
					'fault'       => $failure->fault,
				);
			}
			return match ( true ) {
				in_array( $status, array( 401, 403, 404 ), true ) => $err( 'repository_access_unavailable', 'http_' . $status, $status, null !== $token ),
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

	/**
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>
	 */
	$release_base = static fn ( array $item ): array => array(
		'release_identity'  => $item['id'] ?? null,
		'tag'               => $item['tag'] ?? null,
		'prerelease'        => array_key_exists( 'prerelease', $item ) ? $item['prerelease'] : false,
		'details_url'       => array_key_exists( 'details_url', $item ) ? $item['details_url'] : $effective_details_url,
		'artifact_identity' => array_key_exists( 'asset_id', $item )
			? $item['asset_id']
			: ( is_string( $item['id'] ?? null ) && is_string( $item['filename'] ?? null ) ? 'manifest:' . hash( 'sha256', $item['id'] . "\0" . $item['filename'] ) : null ),
		'artifact_sha256'   => $item['sha256'] ?? null,
	) + ( array_key_exists( 'draft', $item ) ? array( 'draft' => $item['draft'] ) : array() );

	$authorize = null === $credentials ? null : static function ( #[SensitiveParameter] string $url ) use ( $manifest_origin, $credentials, $valid_token, $is_presigned ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Verify exact same-origin match before attaching Hop-1 Bearer auth.
		$u = parse_url( $url );
		if ( ! is_array( $u ) || isset( $u['port'] )
			|| CanonicalUpdateUri::canonicalize_origin( ( $u['scheme'] ?? '' ) . '://' . ( $u['host'] ?? '' ) ) !== $manifest_origin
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
		'list_releases'   => static function ( array $conditional = array() ) use ( $fetch, $release_base ): array {
			$res = $fetch( $conditional );
			if ( true !== $res['ok'] || true === $res['not_modified'] ) {
				return true === $res['ok'] ? $res + array( 'candidates' => array() ) : $res;
			}
			$candidates = array();
			foreach ( $res['data']['releases'] as $item ) {
				$candidates[] = is_array( $item ) ? $release_base( $item ) + array(
					'publication_immutable' => false,
					'published_at'          => $item['published_at'] ?? null,
					'expected_asset_names'  => is_string( $item['filename'] ?? null ) ? array( $item['filename'] ) : array(),
				) : $item;
			}
			return array(
				'ok'          => true,
				'conditional' => $res['conditional'],
				'candidates'  => $candidates,
			);
		},
		/** @return array<string,mixed> */
		'resolve_release' => static function ( string $release_id ) use ( $fetch, $release_base, $origins, $authorize, $err, &$cache ): array {
			$res  = $fetch( null !== $cache['data'] ? array_diff_key( $cache, array( 'data' => 1 ) ) : array() );
			$data = true === $res['ok'] ? ( true === $res['not_modified'] ? $cache['data'] : $res['data'] ) : null;
			if ( ! is_array( $data ) ) {
				return true === $res['ok'] ? $err( 'operation_failed', 'response_invalid' ) : $res;
			}
			foreach ( $data['releases'] as $item ) {
				if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || ! hash_equals( $release_id, $item['id'] ) ) {
					continue;
				}
				$resolved = array(
					'ok'                  => true,
					'repository_identity' => $data['package_id'],
					'commit_identity'     => $item['commit_identity'] ?? null,
					'artifact_filename'   => $item['filename'] ?? null,
					'artifact_size'       => $item['size'] ?? null,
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
				) + $release_base( $item );
				foreach ( array(
					'published_at'   => 'published_at',
					'notes'          => 'release_notes',
					'changelog_html' => 'changelog_html',
				) as $src_key => $dst_key ) {
					if ( is_string( $item[ $src_key ] ?? null ) ) {
						$resolved[ $dst_key ] = $item[ $src_key ];
					}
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
