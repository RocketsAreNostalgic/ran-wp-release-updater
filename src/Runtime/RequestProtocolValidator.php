<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Dependency\FailureText;

/**
 * Closed failure-code catalog, observer-error tracking, failure screening, and declaration validation.
 *
 * @internal RequestBroker remains the sole owner of request-local lifecycle state.
 */
final class RequestProtocolValidator {

	public const PROTOCOL_VERSION = 16;

	private const CANDIDATE_VALIDATION_CODES = array( 'archive_encrypted', 'archive_entry_limit', 'archive_entry_unreadable', 'archive_file_identity_mismatch', 'archive_header_duplicate', 'archive_header_missing', 'archive_header_unreadable', 'archive_identity_verified', 'archive_metadata_identity_mismatch', 'archive_path_duplicate', 'archive_path_unsafe', 'archive_php_requirement_incompatible', 'archive_root_mismatch', 'archive_size_limit', 'archive_target_policy_invalid', 'archive_unreadable', 'archive_update_uri_mismatch', 'archive_version_mismatch', 'archive_wordpress_requirement_incompatible', 'archive_zip_extension_unavailable', 'candidate_admission_rejected', 'candidate_descriptor_mismatch', 'candidate_inspection_failed', 'candidate_invalid', 'candidate_list_invalid', 'candidate_not_newer', 'candidate_validation_failed', 'credential_unavailable', 'plan_feature_unavailable', 'rate_limited', 'release_list_failed', 'repository_access_unavailable', 'repository_identity_changed', 'search_exhausted' );
	private const FAILURE_CODES              = array( 'acquisition_failed', 'acquisition_identity_invalid', 'archive_changed_before_extraction', 'archive_encrypted', 'archive_entry_limit', 'archive_entry_unreadable', 'archive_file_identity_mismatch', 'archive_header_duplicate', 'archive_header_missing', 'archive_header_unreadable', 'archive_metadata_identity_mismatch', 'archive_path_duplicate', 'archive_path_unsafe', 'archive_php_requirement_incompatible', 'archive_root_mismatch', 'archive_size_limit', 'archive_target_policy_invalid', 'archive_unreadable', 'archive_update_uri_mismatch', 'archive_version_mismatch', 'archive_wordpress_requirement_incompatible', 'archive_zip_extension_unavailable', 'binding_fence_lost', 'descriptor_admission_rejected', 'download_digest_mismatch', 'download_size_mismatch', 'installed_file_changed', 'installed_file_missing', 'installed_file_not_regular', 'installed_file_outside_root', 'installed_file_symlink', 'installed_file_unreadable', 'installed_header_ambiguous', 'installed_header_invalid', 'installed_header_missing', 'installed_requirement_incompatible', 'installed_update_uri_mismatch', 'outcome_uncertain', 'plan_feature_unavailable', 'policy_blocked', 'release_changed', 'runtime_liveness_lost', 'runtime_package_identity_invalid', 'staged_package_identity_invalid', 'target_is_working_copy', 'unverified_install_result', 'unverified_pre_download', 'unverified_pre_download_result', 'unverified_pre_install', 'unverified_pre_unzip_result' );
	private const PRESELECTION_DETAILS       = array( 'anonymous', 'package_version', 'php_floor', 'wordpress_floor', 'declaration_keys', 'target_type', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'maximum_artifact_bytes', 'operation_guard', 'credential_resolver', 'canonical_update_uri', 'source', 'allow_mutable_automatic_updates' );

	/** @var \WeakReference<\Throwable>|null */
	private static ?\WeakReference $observer_error = null;

	public static function mark_observer_error( \Throwable $error ): void {
		self::$observer_error = \WeakReference::create( $error );
	}

	public static function is_observer_error( \Throwable $error ): bool {
		return null !== self::$observer_error && self::$observer_error->get() === $error;
	}

	public static function screen_wordpress_code( string $code ): ?string {
		return FailureText::identifier( $code ) === $code && FailureText::strict( $code, 64 ) === $code ? $code : null;
	}

	public static function is_native_failure_code( string $code ): bool {
		return in_array( $code, self::FAILURE_CODES, true );
	}

	public static function is_candidate_validation_code( string $code ): bool {
		return in_array( $code, self::CANDIDATE_VALIDATION_CODES, true );
	}

	public static function screen_runtime_detail( ?string $detail ): ?string {
		if ( null === $detail || '' === $detail || 4096 < strlen( $detail ) ) {
			return null;
		}
		if ( class_exists( FailureText::class, false ) ) {
			return FailureText::strict( $detail, 120 );
		}
		$trimmed = trim( $detail, ' ' );
		$ver     = 'v?(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})(?:-[0-9A-Za-z-]{1,12}(?:\.[0-9A-Za-z-]{1,12}){0,3})?';
		return '' !== $trimmed && 120 >= strlen( $trimmed ) && (
			in_array( $trimmed, self::PRESELECTION_DETAILS, true )
			|| 1 === preg_match( '/\A(?:protocol [0-9]{1,4}, expected 16|(?:php|wp) ' . $ver . ', required ' . $ver . '|version ' . $ver . ')\z/D', $trimmed )
			|| ( 48 >= strlen( $trimmed ) && 1 === preg_match( '/\A(?:[A-Z][A-Za-z]*)?(?:Error|Exception)\z/D', $trimmed ) && ! self::has_secret_word( $trimmed ) )
		) ? $trimmed : null;
	}

	public static function screen_exception_class( \Throwable $error ): ?string {
		$class = $error::class;
		if ( str_contains( $class, "\0" ) || str_contains( $class, '@' ) ) {
			return 'anonymous';
		}
		$sep   = strrpos( $class, '\\' );
		$short = false === $sep ? $class : substr( $class, $sep + 1 );
		return 1 === preg_match( '/\A[A-Za-z_][A-Za-z0-9_]{0,119}\z/D', $short ) ? self::screen_runtime_detail( $short ) : null;
	}

	public static function copy_slug_from_path( ?string $path ): ?string {
		if ( null === $path || '' === $path || str_contains( $path, "\0" ) ) {
			return null;
		}
		$candidates = array();
		$logical    = rtrim( str_replace( '\\', '/', $path ), '/' );
		$real       = realpath( $path );
		if ( is_string( $real ) ) {
			$norm_real    = rtrim( str_replace( '\\', '/', $real ), '/' );
			$candidates[] = $norm_real;
			if ( is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ) {
				foreach ( $GLOBALS['wp_plugin_paths'] as $alias => $target ) {
					if ( ! is_string( $alias ) || ! is_string( $target ) || '' === $alias || '' === $target ) {
						continue;
					}
					$norm_alias = rtrim( str_replace( '\\', '/', $alias ), '/' );
					$targets    = array( rtrim( str_replace( '\\', '/', $target ), '/' ) );
					$real_t     = str_contains( $target, "\0" ) ? false : realpath( $target );
					if ( is_string( $real_t ) ) {
						$targets[] = rtrim( str_replace( '\\', '/', $real_t ), '/' );
					}
					foreach ( array_unique( $targets ) as $norm_target ) {
						if ( $norm_real === $norm_target || str_starts_with( $norm_real, $norm_target . '/' ) ) {
							$candidates[] = $norm_alias . substr( $norm_real, strlen( $norm_target ) );
							break;
						}
					}
				}
			}
		}
		if ( ! in_array( $logical, $candidates, true ) ) {
			$candidates[] = $logical;
		}
		$roots = array_filter(
			array(
				defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null,
				defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null,
				defined( 'WP_CONTENT_DIR' ) && '' !== WP_CONTENT_DIR ? WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'themes' : null,
			),
			static fn ( mixed $v ): bool => is_string( $v ) && '' !== $v
		);
		foreach ( is_array( $GLOBALS['wp_theme_directories'] ?? null ) ? $GLOBALS['wp_theme_directories'] : array() as $dir ) {
			if ( is_string( $dir ) && '' !== $dir ) {
				$roots[] = $dir;
			}
		}
		if ( function_exists( 'get_theme_root' ) ) {
			try {
				$tr = get_theme_root();
				if ( is_string( $tr ) && '' !== $tr ) {
					$roots[] = $tr;
				}
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Treat unavailable theme-root helpers as absent roots.
			}
		}
		$sorted = array();
		foreach ( $roots as $root ) {
			$nl = rtrim( str_replace( '\\', '/', $root ), '/' );
			if ( '' !== $nl ) {
				$sorted[ $nl ] = true;
			}
			$rr = str_contains( $root, "\0" ) ? false : realpath( $root );
			$nr = is_string( $rr ) ? rtrim( str_replace( '\\', '/', $rr ), '/' ) : '';
			if ( '' !== $nr ) {
				$sorted[ $nr ] = true;
			}
		}
		$list = array_keys( $sorted );
		usort( $list, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $candidates as $norm ) {
			foreach ( $list as $root ) {
				$prefix = $root . '/';
				if ( '\\' === DIRECTORY_SEPARATOR ? 0 === stripos( $norm, $prefix ) : str_starts_with( $norm, $prefix ) ) {
					return self::screen_copy_slug( explode( '/', substr( $norm, strlen( $prefix ) ), 2 )[0] );
				}
			}
		}
		return null;
	}

	public static function screen_copy_slug( ?string $slug ): ?string {
		return null !== $slug && '' !== $slug && ! str_contains( $slug, '..' ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $slug ) && ! self::has_credential_prefix( $slug ) ? $slug : null;
	}

	public static function screen_copy_version( ?string $version ): ?string {
		if ( null === $version || '' === $version || 64 < strlen( $version ) || 1 !== preg_match( '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $version, $m ) ) {
			return null;
		}
		foreach ( isset( $m[4] ) ? explode( '.', $m[4] ) : array() as $id ) {
			if ( 1 === preg_match( '/\A[0-9]+\z/D', $id ) && 1 !== preg_match( '/\A(?:0|[1-9]\d*)\z/D', $id ) ) {
				return null;
			}
		}
		return ! self::has_credential_prefix( $version ) && ! self::has_secret_word( $version ) && ( ! class_exists( FailureText::class, false ) || FailureText::strict( $version, 64 ) === $version ) ? $version : null;
	}

	/** @param array<string,mixed> $value */
	public static function declaration_code( array $value ): ?string {
		$keys = array( 'target_type', 'installed_file', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'update_policy', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard', 'native_mutation_begin', 'native_mutation_complete', 'descriptor_admission' );
		if ( array_key_exists( 'allow_mutable_automatic_updates', $value ) ) {
			if ( ! is_bool( $value['allow_mutable_automatic_updates'] ) ) {
				return 'declaration_invalid';
			}
			$keys[] = 'allow_mutable_automatic_updates';
		}
		if ( array_key_exists( 'show_check_link', $value ) ) {
			if ( 'plugin' !== ( $value['target_type'] ?? null ) || ! is_bool( $value['show_check_link'] ) ) {
				return 'declaration_invalid';
			}
			$keys[] = 'show_check_link';
		}
		foreach ( array( 'icons', 'banners' ) as $asset_key ) {
			if ( array_key_exists( $asset_key, $value ) ) {
				if ( 'plugin' !== ( $value['target_type'] ?? null ) || ! self::valid_asset_map( $value[ $asset_key ] ) ) {
					return 'declaration_invalid';
				}
				$keys[] = $asset_key;
			}
		}
		$has_custom = self::validate_optional_source( $value, $keys );
		if ( null === $has_custom || array_keys( $value ) !== $keys || ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true ) ) {
			return 'declaration_invalid';
		}
		$file = $value['installed_file'];
		$norm = is_string( $file ) ? str_replace( '\\', '/', $file ) : '';
		$unc  = str_starts_with( $norm, '//' );
		$up   = $unc ? explode( '/', substr( $norm, 2 ) ) : array();
		if ( ! is_string( $file ) || '' === $file || 4096 < strlen( $file ) || ! ( str_starts_with( $norm, '/' ) || 1 === preg_match( '/\A[A-Za-z]:\//D', $norm ) ) || 1 === preg_match( '/[\x00-\x1f\x7f]/', $file ) || ( ! $unc && str_contains( $norm, '//' ) ) || ( $unc && ( 2 > count( $up ) || in_array( '', $up, true ) ) ) || 1 === preg_match( '#/(?:\.?\.?)(?:/|$)#', $unc ? substr( $norm, 1 ) : $norm ) ) {
			return 'installed_file_invalid';
		}
		$common = self::common_field_error( $value, $has_custom, true );
		if ( null !== $common ) {
			return match ( $common ) {
				'provider_code'          => 'provider_code_invalid',
				'repository_locator'     => 'repository_locator_invalid',
				'repository_identity'    => 'repository_identity_invalid',
				'channel'                => 'release_channel_invalid',
				'maximum_artifact_bytes' => 'maximum_artifact_bytes_invalid',
				'credential_resolver'    => 'credential_resolver_invalid',
				default                  => 'declaration_invalid',
			};
		}
		if ( ! in_array( $value['update_policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true ) ) {
			return 'update_policy_invalid';
		}
		return ( null === $value['native_mutation_begin'] ) !== ( null === $value['native_mutation_complete'] ) || ( null === $value['operation_guard'] && null !== $value['native_mutation_begin'] ) || ( null !== $value['native_mutation_begin'] && ! is_callable( $value['native_mutation_begin'] ) ) || ( null !== $value['native_mutation_complete'] && ! is_callable( $value['native_mutation_complete'] ) ) || ( null !== $value['descriptor_admission'] && ! is_callable( $value['descriptor_admission'] ) )
			? 'declaration_invalid'
			: null;
	}

	/** @param array<string,mixed> $value */
	public static function release_declaration_field( array $value ): ?string {
		$keys = array( 'provider_code', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard' );
		if ( array_key_exists( 'canonical_update_uri', $value ) && ! self::valid_uri( $value['canonical_update_uri'], true ) ) {
			return 'canonical_update_uri';
		}
		$has_custom = self::validate_optional_source( $value, $keys );
		if ( null === $has_custom ) {
			return 'source';
		}
		if ( array_keys( $value ) !== $keys ) {
			return 'declaration_keys';
		}
		if ( ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true ) ) {
			return 'target_type';
		}
		$common = self::common_field_error( $value, $has_custom );
		return 'derived_uri' === $common ? 'repository_locator' : $common;
	}

	public static function opaque( mixed $value, int $limit ): bool {
		return is_string( $value ) && '' !== $value && strlen( $value ) <= $limit && 1 === preg_match( '//u', $value ) && 1 === preg_match( '/\A[^\p{C}\p{Z}\s]+\z/u', $value );
	}

	/**
	 * @param array<string,mixed> $value
	 * @param list<string>        $keys
	 */
	private static function validate_optional_source( array $value, array &$keys ): ?bool {
		if ( array_key_exists( 'canonical_update_uri', $value ) ) {
			if ( ! self::valid_uri( $value['canonical_update_uri'], true ) ) {
				return null;
			}
			$keys[] = 'canonical_update_uri';
		}
		if ( array_key_exists( 'source', $value ) ) {
			$s = $value['source'];
			if ( array_key_exists( 'source_spec', $value ) || ! is_array( $s ) || array_keys( $s ) !== array( 'identity', 'web_origin', 'list_releases', 'resolve_release' ) || ! self::opaque( $s['identity'], 184 ) || ! self::valid_uri( $s['web_origin'], false ) || ! is_callable( $s['list_releases'] ) || ! is_callable( $s['resolve_release'] ) ) {
				return null;
			}
			$keys[] = 'source';
			return true;
		}
		if ( ! array_key_exists( 'source_spec', $value ) ) {
			return false;
		}
		$s    = $value['source_spec'];
		$mode = is_array( $s ) ? ( $s['mode'] ?? null ) : null;
		$ok   = is_array( $s ) && match ( $mode ) {
			'closures' => self::opaque( $s['identity'] ?? null, 184 ) && self::valid_uri( $s['web_origin'] ?? null, false ) && is_callable( $s['list_releases'] ?? null ) && is_callable( $s['resolve_release'] ?? null ),
			'object'   => is_object( $s['object'] ?? null ) && self::opaque( $s['identity'] ?? null, 184 ) && self::valid_uri( $s['web_origin'] ?? null, false ),
			'manifest' => self::valid_manifest_spec( $s ) && ( ! array_key_exists( 'package_root', $s ) || is_string( $s['package_root'] ) ),
			default    => false,
		};
		if ( ! $ok ) {
			return null;
		}
		$keys[] = 'source_spec';
		return true;
	}

	/** @param array<string,mixed> $value */
	private static function common_field_error( array $value, bool $has_custom, bool $allow_deferred_target_defaults = false ): ?string {
		if ( ! is_string( $value['provider_code'] ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value['provider_code'] ) ) {
			return 'provider_code';
		}
		$locator = $value['repository_locator'];
		if ( null === $locator ) {
			// Only null (never '') defers locator inference, and never when canonical_update_uri is explicitly set.
			if ( ! $allow_deferred_target_defaults || array_key_exists( 'canonical_update_uri', $value ) ) {
				return 'repository_locator';
			}
		} elseif ( ! self::opaque( $locator, 512 ) ) {
			return 'repository_locator';
		} elseif ( $has_custom && ! array_key_exists( 'canonical_update_uri', $value ) ) {
			$src    = $value['source'] ?? $value['source_spec'] ?? null;
			$origin = is_array( $src ) ? ( $src['web_origin'] ?? null ) : null;
			if ( ! is_string( $origin ) || ! is_string( $locator ) || ! self::valid_uri( $origin . '/' . $locator, true ) ) {
				return 'derived_uri';
			}
		}
		$identity    = $value['repository_identity'];
		$is_manifest = is_array( $value['source_spec'] ?? null ) && 'manifest' === ( $value['source_spec']['mode'] ?? null );
		if ( null === $identity ) {
			// Only json_manifest() targets may default repository_identity to the installed folder name; all other sources fail closed.
			if ( ! $allow_deferred_target_defaults || ! $is_manifest ) {
				return 'repository_identity';
			}
		} elseif ( ! self::opaque( $identity, 191 ) ) {
			return 'repository_identity';
		}
		if ( ! in_array( $value['channel'], array( 'stable', 'prerelease' ), true ) ) {
			return 'channel';
		}
		if ( ! is_int( $value['maximum_artifact_bytes'] ) || 0 >= $value['maximum_artifact_bytes'] ) {
			return 'maximum_artifact_bytes';
		}
		if ( null !== $value['operation_guard'] && ! is_callable( $value['operation_guard'] ) ) {
			return 'operation_guard';
		}
		return ( $has_custom && null !== $value['credential_resolver'] ) || ( null !== $value['credential_resolver'] && ! is_callable( $value['credential_resolver'] ) )
			? 'credential_resolver'
			: null;
	}

	/** @param array<array-key,mixed> $spec */
	private static function valid_manifest_spec( array $spec ): bool {
		$url     = $spec['manifest_url'] ?? null;
		$origins = $spec['allowed_download_origins'] ?? null;
		if ( ! is_string( $url ) || '' === $url || 2048 < strlen( $url ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $url ) || str_contains( $url, '\\' ) || ! is_array( $origins ) || ! array_is_list( $origins ) || ! self::valid_uri( $spec['web_origin'] ?? null, false ) || ( null !== ( $spec['credentials'] ?? null ) && ! is_callable( $spec['credentials'] ) ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Verify manifest URL origin and path structure post-election.
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! is_string( $parts['host'] ?? null ) || ! is_string( $parts['path'] ?? null ) || '' === $parts['path'] || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['fragment'] ) || strtolower( $parts['host'] ) !== substr( strtolower( (string) $spec['web_origin'] ), 8 ) ) {
			return false;
		}
		$seen = array( strtolower( (string) $spec['web_origin'] ) => true );
		foreach ( $origins as $origin ) {
			if ( ! self::valid_uri( $origin, false ) ) {
				return false;
			}
			$seen[ strtolower( (string) $origin ) ] = true;
		}
		return 8 >= count( $seen );
	}

	private static function valid_asset_map( mixed $value ): bool {
		if ( ! is_array( $value ) || 8 < count( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $url ) {
			if ( ! is_string( $key ) || '' === $key || 32 < strlen( $key ) || ! is_string( $url ) || '' === $url || 2048 < strlen( $url ) ) {
				return false;
			}
		}
		return true;
	}

	private static function valid_uri( mixed $value, bool $require_path ): bool {
		$pattern = $require_path ? '#\Ahttps://(?<host>[A-Za-z0-9.-]+)/(?<path>[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*/?)\z#Di' : '#\Ahttps://(?<host>[A-Za-z0-9.-]+)\z#Di';
		if ( ! is_string( $value ) || '' === $value || ( $require_path ? 500 : 261 ) < strlen( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $value ) || str_contains( $value, '\\' ) || 1 !== preg_match( $pattern, $value, $m ) ) {
			return false;
		}
		if ( null === self::valid_host( $m['host'] ) ) {
			return false;
		}
		return ! $require_path || array() === array_intersect( array( '.', '..' ), explode( '/', rtrim( $m['path'] ?? '', '/' ) ) );
	}

	private static function valid_host( string $raw ): ?string {
		$host = strtolower( $raw );
		if ( 253 < strlen( $host ) || str_ends_with( $host, '.' ) || ! str_contains( $host, '.' ) || 1 === preg_match( '/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}\z/Di', $host ) ) {
			return null;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( str_starts_with( $label, 'xn--' ) || 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label ) ) {
				return null;
			}
		}
		return $host;
	}

	private static function has_credential_prefix( string $value ): bool {
		return 1 === preg_match( '/gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|(?<![a-z0-9])sk-|shp(?:at|ca|pa|ss)_|dop_v1_/i', $value )
			|| 1 === preg_match( '/AKIA|ASIA|AROA|AIDA|ABIA|ACCA|AGPA|ANPA|ANVA|APKA|eyJ|AT(?:BB|CTT3|ATT3)|AIza|ya29\./', $value );
	}

	private static function has_secret_word( string $value ): bool {
		return 1 === preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey/i', $value );
	}
}
