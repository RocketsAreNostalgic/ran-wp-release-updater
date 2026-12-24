<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RAN\WPReleaseUpdater\V1\Dependency\TargetWorkingCopy;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Stateless target-binding, configuration, header, eligibility, and staged-metadata validator.
 *
 * @internal
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 */
final class NativeTargetValidator {
	private const CONFIGURATION_KEYS  = array( 'headers', 'installed_directory', 'installed_package_identity', 'policy', 'target_type', 'update_uri' );
	private const HEADER_KEYS         = array( 'Author', 'Description', 'Name', 'PluginURI', 'RequiresPHP', 'RequiresWP', 'UpdateURI', 'Version' );
	private const TARGET_BINDING_KEYS = array(
		'canonical_repository_locator',
		'canonical_update_uri',
		'installed_package_identity',
		'maximum_artifact_bytes',
		'network_id',
		'php_runtime_version',
		'provider_code',
		'release_channel',
		'stable_repository_identity',
		'target_type',
		'theme_template',
		'update_policy',
		'wordpress_runtime_version',
	);
	private const DESCRIPTOR_PAIRS    = array(
		'installed_package_identity' => 'installed_package_identity',
		'target_type'                => 'target_type',
		'provider_code'              => 'provider_code',
		'channel'                    => 'release_channel',
		'canonical_update_uri'       => 'canonical_update_uri',
		'repository_locator'         => 'canonical_repository_locator',
		'repository_identity'        => 'stable_repository_identity',
	);

	/** @return TargetBinding|null */
	public static function normalize_target_binding( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$allowed_optional = array( 'allow_mutable_automatic_updates', 'source_identity' );
		$extra            = array_diff( array_keys( $value ), self::TARGET_BINDING_KEYS );
		if (
			array() !== array_diff( self::TARGET_BINDING_KEYS, array_keys( $value ) )
			|| array() !== array_diff( $extra, $allowed_optional )
		) {
			return null;
		}
		$allow_mutable   = array_key_exists( 'allow_mutable_automatic_updates', $value ) ? $value['allow_mutable_automatic_updates'] : false;
		$source_identity = array_key_exists( 'source_identity', $value )
			? $value['source_identity']
			: ( is_string( $value['provider_code'] ) ? 'builtin:' . $value['provider_code'] : '' );
		if (
			! is_bool( $allow_mutable )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $source_identity )
			|| ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['installed_package_identity'], 255 )
			|| ! is_int( $value['maximum_artifact_bytes'] )
			|| $value['maximum_artifact_bytes'] < 1
			|| ! is_int( $value['network_id'] )
			|| $value['network_id'] < 1
			|| ! IdentityDescriptor::is_provider_code( $value['provider_code'] )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['canonical_repository_locator'], 512 )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['stable_repository_identity'] )
			|| ! is_string( $value['canonical_update_uri'] )
			|| CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) !== $value['canonical_update_uri']
			|| ! in_array( $value['release_channel'], array( 'stable', 'prerelease' ), true )
			|| ! self::valid_theme_template( $value['target_type'], $value['theme_template'] )
			|| ! in_array( $value['update_policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['php_runtime_version'], 64 )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['wordpress_runtime_version'], 64 )
		) {
			return null;
		}
		$normalized = array(
			'canonical_repository_locator' => $value['canonical_repository_locator'],
			'canonical_update_uri'         => $value['canonical_update_uri'],
			'installed_package_identity'   => $value['installed_package_identity'],
			'maximum_artifact_bytes'       => $value['maximum_artifact_bytes'],
			'network_id'                   => $value['network_id'],
			'php_runtime_version'          => $value['php_runtime_version'],
			'provider_code'                => $value['provider_code'],
			'release_channel'              => $value['release_channel'],
			'stable_repository_identity'   => $value['stable_repository_identity'],
			'target_type'                  => $value['target_type'],
			'theme_template'               => $value['theme_template'],
			'update_policy'                => $value['update_policy'],
			'wordpress_runtime_version'    => $value['wordpress_runtime_version'],
		);
		if ( true === $allow_mutable || 'builtin:' . $value['provider_code'] !== $source_identity ) {
			$normalized['allow_mutable_automatic_updates'] = $allow_mutable;
			$normalized['source_identity']                 = $source_identity;
			ksort( $normalized, SORT_STRING );
		}
		return $normalized;
	}

	/** @param TargetBinding $binding */
	public static function assert_descriptor_binding( IdentityDescriptor $descriptor, array $binding ): IdentityDescriptor {
		$facts = $descriptor->to_array();
		foreach ( self::DESCRIPTOR_PAIRS as $descriptor_key => $binding_key ) {
			if ( ! hash_equals( (string) $facts[ $descriptor_key ], (string) $binding[ $binding_key ] ) ) {
				throw new InvalidArgumentException( 'The descriptor binding is invalid.' );
			}
		}
		if ( null !== $facts['artifact_size'] && $facts['artifact_size'] > $binding['maximum_artifact_bytes'] ) {
			throw new InvalidArgumentException( 'The descriptor exceeds the target artifact limit.' );
		}
		return $descriptor;
	}

	/** @param TargetBinding $facts */
	public static function compute_binding_hash( array $facts ): ?string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
			return hash( 'sha256', json_encode( $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		} catch ( \JsonException ) {
			return null;
		}
	}

	public static function valid_theme_template( string $target_type, mixed $value ): bool {
		return is_string( $value )
			&& (
				( 'plugin' === $target_type && '' === $value )
				|| (
					'theme' === $target_type
					&& ( '' === $value || PackageDirectory::is_valid_name( $value ) )
				)
			);
	}

	/**
	 * @param array<string,mixed> $configuration
	 * @param TargetBinding       $facts
	 */
	public static function valid_configuration( array $configuration, array $facts, bool $lazy_headers = false ): bool {
		$headers  = $configuration['headers'] ?? null;
		$deferred = $lazy_headers && null === $headers;
		if (
			! IdentityDescriptor::exact_keys( $configuration, self::CONFIGURATION_KEYS )
			|| ! is_string( $configuration['installed_directory'] )
			|| ( ! $deferred && ( ! is_array( $headers ) || ! IdentityDescriptor::exact_keys( $headers, self::HEADER_KEYS ) ) )
			|| ! is_string( $configuration['update_uri'] )
			|| ! in_array( $configuration['policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true )
			|| ! self::valid_native_identity( $configuration['target_type'], $configuration['installed_package_identity'] )
		) {
			return false;
		}
		$directory = str_replace( '\\', '/', $configuration['installed_directory'] );
		if ( ! str_starts_with( $directory, '/' ) && 1 !== preg_match( '/\A[A-Za-z]:\//D', $directory ) ) {
			return false;
		}
		if ( $configuration['target_type'] !== $facts['target_type'] || ! hash_equals( $configuration['installed_package_identity'], $facts['installed_package_identity'] ) ) {
			return false;
		}
		if ( $deferred ) {
			return CanonicalUpdateUri::canonicalize_boundaries(
				array(
					'archive_preflight' => $facts['canonical_update_uri'],
					'configuration'     => $configuration['update_uri'],
					'offer'             => $facts['canonical_update_uri'],
					'staged_package'    => $facts['canonical_update_uri'],
				)
			) === $facts['canonical_update_uri'];
		}
		if ( ! is_array( $headers ) ) {
			return false;
		}
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) || strlen( $header ) > 8192 ) {
				return false;
			}
		}
		if ( null === ReleaseVersion::normalize_header( $headers['Version'] ) ) {
			return false;
		}
		return CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $facts['canonical_update_uri'],
				'configuration'     => $configuration['update_uri'],
				'offer'             => $headers['UpdateURI'],
				'staged_package'    => $facts['canonical_update_uri'],
			)
		) === $facts['canonical_update_uri'];
	}

	/**
	 * Loads, normalizes, and verifies lazy installed-package headers against the bound target identity.
	 *
	 * @param \Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $loader
	 * @param TargetBinding                                                                       $target_binding
	 * @return array{ok:true,headers:array<string,string>,target_binding:TargetBinding,binding_hash:string,template:string}|array{ok:false,code:string,raw_update_uri:?string}
	 */
	public static function load_headers( \Closure $loader, string $target_type, string $update_uri, array $target_binding ): array {
		try {
			$result = $loader();
		} catch ( \Throwable ) {
			return array(
				'ok'             => false,
				'code'           => 'installed_header_invalid',
				'raw_update_uri' => null,
			);
		}
		$code    = is_string( $result['code'] ?? null ) ? $result['code'] : 'installed_header_invalid';
		$headers = $result['headers'] ?? null;
		$raw_uri = is_string( $result['raw_update_uri'] ?? null ) && '' !== $result['raw_update_uri']
			? $result['raw_update_uri']
			: ( is_array( $headers ) && is_string( $headers['UpdateURI'] ?? null ) && '' !== $headers['UpdateURI'] ? $headers['UpdateURI'] : null );
		if ( 'installed_header_verified' !== $code || ! is_array( $headers ) ) {
			return array(
				'ok'             => false,
				'code'           => $code,
				'raw_update_uri' => $raw_uri,
			);
		}
		$template = $headers['Template'] ?? '';
		if ( ! self::valid_theme_template( $target_type, $template ) ) {
			return array(
				'ok'             => false,
				'code'           => 'installed_header_invalid',
				'raw_update_uri' => $raw_uri,
			);
		}
		$normalized_headers = array(
			'Author'      => is_string( $headers['Author'] ?? null ) ? $headers['Author'] : '',
			'Description' => is_string( $headers['Description'] ?? null ) ? $headers['Description'] : '',
			'Name'        => is_string( $headers['Name'] ?? null ) ? $headers['Name'] : '',
			'PluginURI'   => is_string( $headers['PluginURI'] ?? null ) && '' !== $headers['PluginURI']
				? $headers['PluginURI']
				: ( is_string( $headers['PackageURI'] ?? null ) ? $headers['PackageURI'] : '' ),
			'RequiresPHP' => is_string( $headers['RequiresPHP'] ?? null ) ? $headers['RequiresPHP'] : '',
			'RequiresWP'  => is_string( $headers['RequiresWP'] ?? null ) ? $headers['RequiresWP'] : '',
			'UpdateURI'   => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
			'Version'     => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : '',
		);
		foreach ( $normalized_headers as $value ) {
			if ( strlen( $value ) > 8192 ) {
				return array(
					'ok'             => false,
					'code'           => 'installed_header_invalid',
					'raw_update_uri' => $raw_uri,
				);
			}
		}
		if ( null === ReleaseVersion::normalize_header( $normalized_headers['Version'] ) ) {
			return array(
				'ok'             => false,
				'code'           => 'installed_header_invalid',
				'raw_update_uri' => $raw_uri,
			);
		}
		if (
			CanonicalUpdateUri::canonicalize_boundaries(
				array(
					'archive_preflight' => $target_binding['canonical_update_uri'],
					'configuration'     => $update_uri,
					'offer'             => $normalized_headers['UpdateURI'],
					'staged_package'    => $target_binding['canonical_update_uri'],
				)
			) !== $update_uri
		) {
			return array(
				'ok'             => false,
				'code'           => 'installed_update_uri_mismatch',
				'raw_update_uri' => $raw_uri,
			);
		}
		$binding                   = $target_binding;
		$binding['theme_template'] = $template;
		$binding_hash              = self::compute_binding_hash( $binding );
		if ( null === $binding_hash ) {
			return array(
				'ok'             => false,
				'code'           => 'installed_header_invalid',
				'raw_update_uri' => $raw_uri,
			);
		}
		return array(
			'ok'             => true,
			'headers'        => $normalized_headers,
			'target_binding' => $binding,
			'binding_hash'   => $binding_hash,
			'template'       => $template,
		);
	}

	/**
	 * @param array<string,string>|null $headers
	 * @return array<string,string>
	 */
	public static function loaded_headers( ?array $headers ): array {
		return is_array( $headers )
			? $headers
			: array(
				'Author'      => '',
				'Description' => '',
				'Name'        => '',
				'PluginURI'   => '',
				'RequiresPHP' => '',
				'RequiresWP'  => '',
				'UpdateURI'   => '',
				'Version'     => '',
			);
	}

	/**
	 * @param array<string,string> $headers
	 * @param TargetBinding        $target_binding
	 */
	public static function matches_runtime_uri( string $runtime_uri, array $headers, string $update_uri, array $target_binding ): bool {
		return CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $target_binding['canonical_update_uri'],
				'configuration'     => $update_uri,
				'offer'             => $runtime_uri,
				'staged_package'    => $headers['UpdateURI'],
			)
		) === $update_uri;
	}

	public static function manual_eligible( IdentityDescriptor $descriptor ): bool {
		$facts = $descriptor->to_array()['assurance_facts'];
		foreach ( array( 'exact_artifact_identity', 'exact_reacquisition_supported', 'exact_release_identity', 'repository_identity_stable' ) as $fact ) {
			if ( true !== $facts[ $fact ] ) {
				return false;
			}
		}
		return true;
	}

	/** @param TargetBinding $target_binding */
	public static function automatic_eligible( IdentityDescriptor $descriptor, string $policy, array $target_binding ): bool {
		if ( 'automatic' !== $policy || ! self::manual_eligible( $descriptor ) ) {
			return false;
		}
		if ( true === ( $target_binding['allow_mutable_automatic_updates'] ?? false ) ) {
			return true;
		}
		$facts = $descriptor->to_array()['assurance_facts'];
		return true === $facts['exact_commit_identity']
			&& true === $facts['trusted_digest_source']
			&& AutomaticEligibility::evaluate( $facts['publication_immutable'], $facts['provenance_verified'] )['eligible'];
	}

	public static function newer_than_installed( IdentityDescriptor $descriptor, string $installed_version ): bool {
		return ReleaseVersion::RELATIONSHIP_NEWER === ReleaseVersion::relationship( $descriptor->to_array()['version'], $installed_version );
	}

	public static function download_version_admitted( IdentityDescriptor $descriptor, string $installed_version, bool $authorized ): bool {
		return self::newer_than_installed( $descriptor, $installed_version )
			|| ( $authorized && ReleaseVersion::RELATIONSHIP_INVALID !== ReleaseVersion::relationship( $descriptor->to_array()['version'], $installed_version ) );
	}

	/**
	 * Confirms a refreshed install-time descriptor matches the offered discovery descriptor,
	 * permitting only the single upgrade from deferred commit_identity (null) to a verified commit hash.
	 */
	public static function descriptor_matches_for_refresh( IdentityDescriptor $offered, IdentityDescriptor $fresh ): bool {
		if ( hash_equals( $offered->fingerprint_value(), $fresh->fingerprint_value() ) ) {
			return true;
		}
		$offered_facts = $offered->to_array();
		$fresh_facts   = $fresh->to_array();
		if (
			null !== $offered_facts['commit_identity']
			|| true === $offered_facts['assurance_facts']['exact_commit_identity']
			|| ! is_string( $fresh_facts['commit_identity'] )
			|| true !== $fresh_facts['assurance_facts']['exact_commit_identity']
		) {
			return false;
		}
		unset( $offered_facts['fingerprint'], $fresh_facts['fingerprint'], $offered_facts['commit_identity'], $fresh_facts['commit_identity'] );
		unset( $offered_facts['assurance_facts']['exact_commit_identity'], $fresh_facts['assurance_facts']['exact_commit_identity'] );
		return $offered_facts === $fresh_facts;
	}

	public static function information_slug( string $target_type, string $installed_identity ): string {
		return 'ran-wp-release-updater-' . substr( hash( 'sha256', $target_type . "\0" . $installed_identity ), 0, 24 );
	}

	public static function package_root( string $target_type, string $installed_identity ): string {
		return 'plugin' === $target_type ? dirname( $installed_identity ) : $installed_identity;
	}

	public static function matches_item_identity( object $item, string $target_type, string $installed_identity ): bool {
		$identity = 'plugin' === $target_type ? ( $item->plugin ?? null ) : ( $item->theme ?? null );
		return is_string( $identity ) && hash_equals( $installed_identity, $identity );
	}

	/** @param array<string,mixed> $extra */
	public static function matches_operation( array $extra, string $target_type, string $installed_identity ): bool {
		$identity = 'plugin' === $target_type ? ( $extra['plugin'] ?? null ) : ( $extra['theme'] ?? null );
		if ( ! is_string( $identity ) || ! hash_equals( $installed_identity, $identity ) ) {
			return false;
		}
		return ( ! array_key_exists( 'action', $extra ) || 'update' === $extra['action'] )
			&& ( ! array_key_exists( 'type', $extra ) || $target_type === $extra['type'] );
	}

	/** @param array<string,mixed> $extra */
	public static function matches_target_identity( array $extra, string $target_type, string $installed_identity ): bool {
		$identity = 'plugin' === $target_type ? ( $extra['plugin'] ?? null ) : ( $extra['theme'] ?? null );
		return is_string( $identity ) && hash_equals( $installed_identity, $identity );
	}

	/** @param array<string,mixed> $extra */
	public static function matches_completion( array $extra, string $target_type, string $installed_identity ): bool {
		if ( 'update' !== ( $extra['action'] ?? null ) || ( $extra['type'] ?? null ) !== $target_type ) {
			return false;
		}
		$key     = 'plugin' === $target_type ? 'plugins' : 'themes';
		$single  = 'plugin' === $target_type ? 'plugin' : 'theme';
		$targets = $extra[ $key ] ?? array( $extra[ $single ] ?? null );
		return is_array( $targets ) && in_array( $installed_identity, $targets, true );
	}

	public static function registered_plugin_symlink_target( string $path, string $target_type, string $installed_identity ): ?string {
		if ( 'plugin' !== $target_type || ! is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ) {
			return null;
		}
		$trimmed  = rtrim( $path, '/\\' );
		$resolved = realpath( $trimmed );
		if ( false === $resolved || ! is_dir( $resolved ) ) {
			return null;
		}
		$normalized_path = str_replace( '\\', '/', $trimmed );
		$parent_resolved = realpath( dirname( $trimmed ) );
		$is_link         = is_link( $trimmed );
		$root            = self::package_root( $target_type, $installed_identity );
		foreach ( $GLOBALS['wp_plugin_paths'] as $logical => $actual ) {
			if ( ! is_string( $logical ) || ! is_string( $actual ) || '' === $logical || '' === $actual ) {
				continue;
			}
			$logical_trimmed = rtrim( $logical, '/\\' );
			$logical_norm    = str_replace( '\\', '/', $logical_trimmed );
			if ( ! hash_equals( $root, basename( $logical_norm ) ) ) {
				continue;
			}
			$actual_resolved = realpath( $actual );
			if ( false === $actual_resolved || $actual_resolved !== $resolved ) {
				continue;
			}
			if ( ! $is_link ) {
				return $actual_resolved;
			}
			$logical_parent = realpath( dirname( $logical_trimmed ) );
			if (
				$normalized_path === $logical_norm
				|| ( false !== $parent_resolved && $parent_resolved === $logical_parent && hash_equals( basename( $logical_norm ), basename( $normalized_path ) ) )
			) {
				return $actual_resolved;
			}
		}
		return null;
	}

	/**
	 * @param array<string,string> $expected_headers
	 * @param TargetBinding        $target_binding
	 */
	public static function bound_package_version(
		string $source,
		string $target_type,
		string $installed_identity,
		array $expected_headers,
		string $update_uri,
		array $target_binding,
		bool $allow_registered_plugin_path = false
	): ?string {
		$source            = rtrim( $source, '/\\' );
		$registered_target = $allow_registered_plugin_path ? self::registered_plugin_symlink_target( $source, $target_type, $installed_identity ) : null;
		$inspect_directory = $registered_target ?? $source;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Stat staged dir without warning leakage.
		$directory = @lstat( $inspect_directory );
		if (
			! is_array( $directory )
			|| 0040000 !== ( $directory['mode'] & 0170000 )
			|| ( null === $registered_target && ! hash_equals( self::package_root( $target_type, $installed_identity ), basename( $inspect_directory ) ) )
		) {
			return null;
		}

		$header = 'plugin' === $target_type ? basename( $installed_identity ) : 'style.css';
		$path   = $inspect_directory . DIRECTORY_SEPARATOR . $header;
		if ( null === RegularFileStat::read( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded local staged header read.
		$contents = @file_get_contents( $path, false, null, 0, 8192 );
		if ( ! is_string( $contents ) ) {
			return null;
		}

		$parsed = PackageIdentityValidator::parse_header( $contents, $target_type );
		if ( 'installed_header_verified' !== $parsed['code'] || ! isset( $parsed['headers'] ) ) {
			return null;
		}

		$headers = $parsed['headers'];
		return hash_equals( $expected_headers['Name'], $headers['Name'] )
			&& hash_equals( $target_binding['theme_template'], $headers['Template'] )
			&& self::matches_runtime_uri( $headers['UpdateURI'], $expected_headers, $update_uri, $target_binding )
			? $headers['Version'] : null;
	}

	/**
	 * @param array<string,string> $expected_headers
	 * @param TargetBinding        $target_binding
	 */
	public static function matches_staged_metadata(
		string $source,
		string $expected_version,
		string $target_type,
		string $installed_identity,
		array $expected_headers,
		string $update_uri,
		array $target_binding,
		bool $allow_registered_plugin_path = false
	): bool {
		$version = self::bound_package_version( $source, $target_type, $installed_identity, $expected_headers, $update_uri, $target_binding, $allow_registered_plugin_path );
		return null !== $version && 0 === ReleaseVersion::compare( $version, $expected_version );
	}

	/**
	 * True when the installed target directory itself (or its matching $wp_plugin_paths alias) is a symlink.
	 *
	 * WordPress Core's temp-backup deletion traverses symlinks into checkout targets, so symlinked
	 * package directories must be refused before mutation.
	 */
	public static function is_symlinked_target_directory( string $installed_directory, string $target_type, string $installed_identity ): bool {
		if ( TargetWorkingCopy::is_symlinked_target( $installed_directory ) ) {
			return true;
		}
		$resolved = 'plugin' === $target_type && is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ? realpath( rtrim( $installed_directory, '/\\' ) ) : false;
		if ( false === $resolved ) {
			return false;
		}
		$root = self::package_root( $target_type, $installed_identity );
		foreach ( $GLOBALS['wp_plugin_paths'] as $logical => $actual ) {
			$logical_trimmed = is_string( $logical ) ? rtrim( $logical, '/\\' ) : '';
			if (
				'' !== $logical_trimmed
				&& is_string( $actual )
				&& '' !== $actual
				&& hash_equals( $root, basename( str_replace( '\\', '/', $logical_trimmed ) ) )
				&& realpath( rtrim( $actual, '/\\' ) ) === $resolved
				&& TargetWorkingCopy::is_symlinked_target( $logical_trimmed )
			) {
				return true;
			}
		}
		return false;
	}

	/** @phpstan-impure The filesystem destination may change between observations. */
	public static function installed_destination_matches( string $destination, string $installed_directory, string $target_type, string $installed_identity ): bool {
		unset( $target_type, $installed_identity );
		$destination = rtrim( $destination, '/\\' );
		$registered  = rtrim( $installed_directory, '/\\' );
		clearstatcache( true, $destination );
		clearstatcache( true, $registered );
		$resolved = realpath( $destination );
		if ( false === $resolved || realpath( $registered ) !== $resolved ) {
			return false;
		}
		// Hosts register the PHP-resolved package path while Core reports it beneath the unresolved plugin or theme
		// root, so compare resolved directories while refusing symlinked leaf target directories.
		return is_dir( $destination ) && ! is_link( $destination );
	}

	public static function valid_native_identity( mixed $type, mixed $identity ): bool {
		if ( ! is_string( $identity ) ) {
			return false;
		}
		if ( 'theme' === $type ) {
			return PackageDirectory::is_valid_name( $identity );
		}
		$parts = explode( '/', $identity );
		return 'plugin' === $type && 2 === count( $parts ) && PackageDirectory::is_valid_name( $parts[0] )
			&& str_ends_with( $parts[1], '.php' ) && strlen( $parts[1] ) <= 104 && PluginFileIdentifier::is_valid( $parts[1] );
	}

	/**
	 * Resolves a mixed-case raw Update URI host hook name when it differs in case from the canonical host.
	 */
	public static function raw_host_hook_name( string $update_uri, string $candidate_uri, string $target_type ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate URL without WordPress helpers.
		$canonical_host = parse_url( $update_uri, PHP_URL_HOST );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate URL without WordPress helpers.
		$raw_host = parse_url( $candidate_uri, PHP_URL_HOST );
		if ( ! is_string( $canonical_host ) || '' === $canonical_host || ! is_string( $raw_host ) || '' === $raw_host ) {
			return null;
		}
		$canonical_key = strtolower( $canonical_host );
		if ( $raw_host === $canonical_key || 0 !== strcasecmp( $raw_host, $canonical_key ) ) {
			return null;
		}
		return ( 'plugin' === $target_type ? 'update_plugins_' : 'update_themes_' ) . $raw_host;
	}

	/**
	 * Validates from_configuration inputs and returns the normalized binding, canonical URI, and binding hash.
	 *
	 * @param array<string,mixed> $configuration
	 * @param array<string,mixed> $target_binding
	 * @param array<string,mixed> $archive_policy
	 * @return array{binding_facts:TargetBinding,uri:string,binding_hash:string}|null
	 */
	public static function validate_configuration_inputs( array $configuration, array $target_binding, array $archive_policy, bool $lazy_headers ): ?array {
		$binding_facts = self::normalize_target_binding( $target_binding );
		if ( null === $binding_facts ) {
			return null;
		}
		if (
			! self::valid_configuration( $configuration, $binding_facts, $lazy_headers )
			|| $configuration['policy'] !== $binding_facts['update_policy']
			|| ! array_key_exists( 'theme_template', $archive_policy )
			|| ! is_string( $archive_policy['theme_template'] )
			|| ! hash_equals( $binding_facts['theme_template'], $archive_policy['theme_template'] )
		) {
			return null;
		}
		$uri = CanonicalUpdateUri::canonicalize( $configuration['update_uri'] );
		if ( ! is_string( $uri ) ) {
			return null;
		}
		$binding_hash = self::compute_binding_hash( $binding_facts );
		if ( null === $binding_hash ) {
			return null;
		}
		return array(
			'binding_facts' => $binding_facts,
			'uri'           => $uri,
			'binding_hash'  => $binding_hash,
		);
	}

	public static function is_owned_wp_error( \WP_Error $error ): bool {
		$code   = (string) $error->get_error_code();
		$prefix = 'ran_wp_release_updater_';
		if ( ! str_starts_with( $code, $prefix ) ) {
			return false;
		}
		$suffix = substr( $code, strlen( $prefix ) );
		return 'confirmation_changed' === $suffix || RequestProtocolValidator::is_native_failure_code( $suffix );
	}
}
