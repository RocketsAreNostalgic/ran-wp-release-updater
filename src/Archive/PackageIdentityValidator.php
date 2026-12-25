<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Dependency\WordPressHeaders;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\ArchiveSafety;
use RAN\WPReleaseUpdater\V1\Dependency\ZipArchiveInspector;

/** Inspects a locally acquired ZIP; it never extracts or changes the filesystem. */
final class PackageIdentityValidator {

	public const MAX_EXPANDED_ARCHIVE_BYTES = ArchiveScanner::MAX_EXPANDED_ARCHIVE_BYTES;
	public const MAX_ARCHIVE_PATH_BYTES     = ArchiveSafety::MAX_PATH_BYTES;
	private const MAX_HEADER_BYTES          = WordPressHeaders::MAX_BYTES;
	private const PROSPECTIVE_POLICY_KEYS   = array( 'artifact_sha256', 'artifact_size', 'canonical_update_uri', 'maximum_artifact_bytes', 'php_runtime_version', 'target_type', 'version', 'wordpress_runtime_version' );
	private const POLICY_KEYS               = array( 'archive_root', 'configuration_update_uri', 'header_file', 'installed_package_identity', 'maximum_artifact_bytes', 'metadata_name', 'offer_update_uri', 'php_runtime_version', 'provider_code', 'repository_identity', 'repository_locator', 'staged_package_update_uri', 'target_type', 'theme_template', 'wordpress_runtime_version' );
	private ?\Closure $after_open;

	/** @internal The optional callback is a deterministic TOCTOU test seam. */
	public function __construct( ?\Closure $after_open = null ) {
		$this->after_open = $after_open;
	}
	private function __clone(): void {}

	/**
	 * @param array<string,mixed> $policy
	 * @param bool                $digest_verified True only when caller already verified SHA-256 on the exact TemporaryArtifact inode.
	 * @return array{package_root:string,main_file:string}|array{rejections:non-empty-list<array{reason:string,detail:?string}>}|null A package, ordered closed rejection reasons, or null for a failure with no safe reason.
	 */
	public function inspect_prospective( array $policy, string $archive_path, bool $digest_verified = false ): ?array {
		if (
			! IdentityDescriptor::exact_keys( $policy, self::PROSPECTIVE_POLICY_KEYS )
			|| ! IdentityDescriptor::is_sha256( $policy['artifact_sha256'] )
			|| ! is_int( $policy['artifact_size'] ) || $policy['artifact_size'] < 1
			|| ! is_int( $policy['maximum_artifact_bytes'] ) || $policy['maximum_artifact_bytes'] < $policy['artifact_size']
			|| ! in_array( $policy['target_type'], array( 'plugin', 'theme' ), true )
		) {
			return null;
		}
		$facts    = $policy;
		$identity = $this->archive_stat( $archive_path, $facts );
		if ( null === $identity ) {
			return null;
		}
		$open_failure = null;
		$zip          = ZipArchiveInspector::open_checked( $archive_path, $open_failure );
		if ( null === $zip ) {
			return 'zip_unavailable' === $open_failure ? null : self::rejected( 'archive_unreadable' );
		}
		try {
			if ( null !== $this->after_open ) {
				( $this->after_open )( $archive_path );
			}
			if ( ! $this->matches_opened_archive( $archive_path, $facts, $identity, $digest_verified ) ) {
				return null;
			}
			$maximum_expanded_bytes = self::maximum_expanded_bytes( $policy['maximum_artifact_bytes'] );
			$scan                   = ArchiveScanner::scan( $zip, null, $maximum_expanded_bytes );
			$root                   = $scan->root();
			if ( ! $scan->is_valid() || ! is_string( $root ) ) {
				return self::rejected(
					(string) $scan->failure_code(),
					$scan->failure_reason()
				);
			}
			$candidate           = null;
			$pending             = null;
			$candidate_failures  = null;
			$plugin_header_count = 0;
			$theme_name_missing  = false;
			$opposite_detected   = false;
			$expanded_bytes      = 0;
			foreach ( $scan->entries() as $entry ) {
				$parts            = explode( '/', $entry['path'] );
				$is_theme_header  = ! $entry['directory'] && $root . '/style.css' === $entry['path'];
				$is_plugin_header = 2 === count( $parts )
					&& ! $entry['directory']
					&& str_ends_with( $parts[1], '.php' );
				$header           = match ( true ) {
					'theme' === $policy['target_type'] => $is_theme_header ? 'style.css' : null,
					$is_plugin_header                  => $parts[1],
					default                            => null,
				};
				$opposite_header = 'theme' === $policy['target_type'] ? $is_plugin_header : $is_theme_header;
				$expected_size   = $entry['directory'] ? 0 : $entry['size'];
				$capture_bytes   = ( null !== $header || ( ! $opposite_detected && $opposite_header ) ) ? self::MAX_HEADER_BYTES : 0;
				$entry_index     = $entry['index'] ?? null;
				$entry_identity  = is_int( $entry_index )
					? ZipArchiveInspector::stream_entry( $zip, $entry_index, $expected_size, $entry['crc'] ?? null, $maximum_expanded_bytes - $expanded_bytes, $capture_bytes )
					: array(
						'ok'     => false,
						'reason' => 'archive_corrupt',
					);
				if ( ! $entry_identity['ok'] ) {
					return 'archive_expanded_limit' === $entry_identity['reason']
						? self::rejected( 'archive_size_limit', 'archive_expanded_limit' )
						: self::rejected( 'archive_unreadable' );
				}
				$expanded_bytes += $entry_identity['size'];
				if ( null === $header ) {
					if ( ! $opposite_detected && $opposite_header ) {
						$opposite_label    = 'theme' === $policy['target_type'] ? 'Plugin Name' : 'Theme Name';
						$opposite_detected = self::has_non_empty_header( $entry_identity['prefix'], $opposite_label );
					}
					continue;
				}
				$contents = $entry_identity['prefix'];
				if ( 'plugin' === $policy['target_type'] && self::has_plugin_name_header( $contents ) ) {
					++$plugin_header_count;
				}
				$parsed   = self::parse_header( $contents, $policy['target_type'] );
				$metadata = isset( $parsed['headers']['Name'] ) ? $parsed['headers']['Name'] : null;
				if ( 'plugin' === $policy['target_type'] && null === $metadata ) {
					if ( array() !== WordPressHeaders::parse( $contents, array( 'Name' => 'Plugin Name' ) ) ) {
						$pending ??= self::header_rejection( $parsed );
					}
					continue;
				}
				if ( null === $metadata ) {
					if ( 'theme' === $policy['target_type'] && array() === WordPressHeaders::parse( $contents, array( 'Name' => 'Theme Name' ) ) ) {
						$theme_name_missing = true;
						continue;
					}
					$header_failure = self::header_rejection( $parsed );
					if ( 'theme' === $policy['target_type'] && 'header_name_missing' === $header_failure[0] ) {
						$theme_name_missing = true;
						continue;
					}
					return self::rejected( $header_failure[0], $header_failure[1] );
				}
				$uri       = $parsed['headers']['UpdateURI'] ?? '';
				$version   = $parsed['headers']['Version'] ?? '';
				$php       = '' !== ( $parsed['headers']['RequiresPHP'] ?? '' ) ? $parsed['headers']['RequiresPHP'] : null;
				$wordpress = '' !== ( $parsed['headers']['RequiresWP'] ?? '' ) ? $parsed['headers']['RequiresWP'] : null;
				$failures  = array();
				if ( CanonicalUpdateUri::canonicalize( $uri ) !== $policy['canonical_update_uri'] ) {
					$failures[] = array(
						'reason' => 'header_update_uri_mismatch',
						'detail' => self::uri_detail( $uri, $policy['canonical_update_uri'] ),
					);
				}
				if ( 0 !== ReleaseVersion::compare( $version, $policy['version'] ) ) {
					$failures[] = array(
						'reason' => 'header_version_mismatch',
						'detail' => 'found ' . $version . ', expected ' . $policy['version'],
					);
				}
				if ( null !== $php && ! self::meets_php_requirement( $policy['php_runtime_version'], $php ) ) {
					$failures[] = array(
						'reason' => 'header_requires_php_unmet',
						'detail' => $php,
					);
				}
				if ( null !== $wordpress && ! self::meets_wordpress_requirement( $policy['wordpress_runtime_version'], $wordpress ) ) {
					$failures[] = array(
						'reason' => 'header_requires_wp_unmet',
						'detail' => $wordpress,
					);
				}
				if ( array() !== $failures ) {
					if ( 'plugin' === $policy['target_type'] ) {
						$candidate_failures ??= $failures;
						continue;
					}
					return array( 'rejections' => $failures );
				}
				if ( null !== $candidate ) {
					return self::rejected( 'header_plugin_ambiguous' );
				}
				$candidate = array(
					'package_root' => $root,
					'main_file'    => $header,
				);
			}
			if ( $plugin_header_count > 1 ) {
				return self::rejected( 'header_plugin_ambiguous' );
			}
			if ( null !== $candidate_failures ) {
				return array( 'rejections' => $candidate_failures );
			}
			if ( null === $candidate ) {
				if ( null !== $pending ) {
					return self::rejected( $pending[0], $pending[1] );
				}
				if ( $opposite_detected ) {
					return self::rejected( 'package_type_mismatch' );
				}
				if ( $theme_name_missing ) {
					return self::rejected( 'header_name_missing' );
				}
				return self::rejected( 'no_package_header' );
			}
			$outcome = $candidate;
		} finally {
			$zip->close();
		}
		return $this->matches_archive_stat( $archive_path, $facts, $identity ) ? $outcome : null;
	}

	/** Only a canonical, credential-free URI on the expected host may be echoed. */
	private static function uri_detail( string $uri, string $expected ): ?string {
		$canonical = CanonicalUpdateUri::canonicalize( $uri );
		$host      = static fn ( string $value ): string => (string) strtok( substr( $value, (int) strpos( $value, '//' ) + 2 ), '/' );
		return null !== $canonical && $host( $canonical ) === $host( $expected ) ? $canonical : null;
	}

	/** @return array{rejections:non-empty-list<array{reason:string,detail:?string}>} */
	private static function rejected( string $reason, ?string $detail = null ): array {
		return array(
			'rejections' => array(
				array(
					'reason' => $reason,
					'detail' => $detail,
				),
			),
		);
	}

	private static function valid_header_value( mixed $value ): bool {
		return is_string( $value )
			&& strlen( $value ) <= 500
			&& 1 === preg_match( '//u', $value )
			&& 0 === preg_match( '/[\\p{Cc}\\p{Cf}]/u', $value );
	}

	private static function has_plugin_name_header( string $contents ): bool {
		foreach ( WordPressHeaders::parse( $contents, array( 'Name' => 'Plugin Name' ) )['Name'] ?? array() as $value ) {
			if ( '' !== $value ) {
				return true;
			}
		}
		return false;
	}

	private static function has_non_empty_header( string $contents, string $label ): bool {
		$parsed = WordPressHeaders::parse( $contents, array( 'Name' => $label ) );
		foreach ( $parsed['Name'] ?? array() as $value ) {
			if ( '' !== $value && self::valid_header_value( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array{code?:string,header?:string} $parsed
	 * @return array{string,?string}
	 */
	private static function header_rejection( array $parsed ): array {
		$header = $parsed['header'] ?? 'Name';
		return match ( $parsed['code'] ?? '' ) {
			'installed_header_ambiguous' => array( 'header_duplicate', $header ),
			'installed_header_invalid' => array( 'header_invalid', $header ),
			default => match ( $header ) {
				'Version' => array( 'header_version_missing', null ),
				'UpdateURI' => array( 'header_update_uri_missing', null ),
				default => array( 'header_name_missing', null ),
			},
		};
	}

	/**
	 * @param array<string, mixed> $policy          Exact target and archive policy, not caller-controlled discovery hints.
	 * @param bool                 $digest_verified True only when caller already verified SHA-256 on the exact TemporaryArtifact inode.
	 */
	public function validate(
		IdentityDescriptor $descriptor,
		array $policy,
		string $archive_path,
		?string $observed_sha256 = null,
		?int $observed_size = null,
		bool $digest_verified = false
	): ValidatedPackage {
		$descriptor_facts = $descriptor->to_array();
		if ( ! $this->valid_policy( $descriptor, $policy ) ) {
			return ValidatedPackage::blocked( 'archive_target_policy_invalid' );
		}
		$effective_sha256 = self::resolve_expected_sha256( $descriptor_facts['artifact_sha256'], $observed_sha256 );
		$effective_size   = self::resolve_expected_size( $descriptor_facts['artifact_size'], $observed_size, $policy['maximum_artifact_bytes'] );
		if ( null === $effective_sha256 || null === $effective_size ) {
			return ValidatedPackage::blocked( 'archive_file_identity_mismatch' );
		}
		$effective_facts                    = $descriptor_facts;
		$effective_facts['artifact_sha256'] = $effective_sha256;
		$effective_facts['artifact_size']   = $effective_size;
		$identity                           = $this->archive_stat( $archive_path, $effective_facts );
		if ( null === $identity ) {
			return ValidatedPackage::blocked( 'archive_file_identity_mismatch' );
		}
		$open_failure = null;
		$zip          = ZipArchiveInspector::open_checked( $archive_path, $open_failure );
		if ( null === $zip ) {
			return 'zip_unavailable' === $open_failure
				? ValidatedPackage::blocked( 'archive_zip_extension_unavailable' )
				: ValidatedPackage::blocked( 'archive_unreadable', $open_failure );
		}
		try {
			$outcome = $this->validate_opened_archive( $zip, $descriptor, $effective_facts, $policy, $archive_path, $identity, $digest_verified );
		} finally {
			$zip->close();
		}
		if ( ! $this->matches_archive_stat( $archive_path, $effective_facts, $identity ) ) {
			return ValidatedPackage::blocked( 'archive_file_identity_mismatch' );
		}
		return $outcome instanceof ValidatedPackage ? $outcome : ValidatedPackage::ready( $outcome );
	}

	/**
	 * @param array<string, mixed> $descriptor_facts
	 * @param array<string, mixed> $policy
	 * @param array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int} $identity
	 * @return ValidatedPackage|array{archive_root:string,author:string,description:string,header_file:string,metadata_name:string,package_type:string,package_uri:string,requires_php:string,requires_wp:string,descriptor_fingerprint:string,sha256:string,size:int,update_uri:string}
	 */
	private function validate_opened_archive(
		\ZipArchive $zip,
		IdentityDescriptor $descriptor,
		array $descriptor_facts,
		array $policy,
		string $archive_path,
		array $identity,
		bool $digest_verified = false
	): ValidatedPackage|array {
		if ( null !== $this->after_open ) {
			( $this->after_open )( $archive_path );
		}
		if ( ! $this->matches_opened_archive( $archive_path, $descriptor_facts, $identity, $digest_verified ) ) {
			return ValidatedPackage::blocked( 'archive_file_identity_mismatch' );
		}
		$maximum_expanded_bytes = self::maximum_expanded_bytes( $policy['maximum_artifact_bytes'] );
		$scan                   = ArchiveScanner::scan( $zip, $policy['archive_root'], $maximum_expanded_bytes );
		if ( ! $scan->is_valid() ) {
			return ValidatedPackage::blocked( $scan->failure_code() ?? 'archive_path_unsafe', $scan->failure_reason() );
		}
		$header                  = null;
		$sibling_plugin_detected = false;
		$expanded_bytes          = 0;
		$expected_path           = $policy['archive_root'] . '/' . $policy['header_file'];
		foreach ( $scan->entries() as $entry ) {
			$is_header = hash_equals( $expected_path, $entry['path'] );
			if ( $is_header && ( $entry['directory'] || null !== $header ) ) {
				return ValidatedPackage::blocked( 'archive_header_duplicate' );
			}
			if ( ! $entry['directory'] ) {
				$relative              = substr( $entry['path'], strlen( $policy['archive_root'] ) + 1 );
				$is_sibling_plugin_php = 'plugin' === $policy['target_type']
					&& ! $is_header
					&& ! str_contains( $relative, '/' )
					&& str_ends_with( $relative, '.php' );
				$capture_bytes         = ( $is_header || ( $is_sibling_plugin_php && ! $sibling_plugin_detected ) ) ? self::MAX_HEADER_BYTES : 0;
				$entry_index           = $entry['index'] ?? null;
				$entry_identity        = ( '' !== $relative && is_int( $entry_index ) )
					? ZipArchiveInspector::stream_entry( $zip, $entry_index, $entry['size'], $entry['crc'] ?? null, $maximum_expanded_bytes - $expanded_bytes, $capture_bytes )
					: array(
						'ok'     => false,
						'reason' => 'archive_corrupt',
					);
				if ( ! $entry_identity['ok'] ) {
					return 'archive_expanded_limit' === $entry_identity['reason']
						? ValidatedPackage::blocked( 'archive_size_limit', 'archive_expanded_limit' )
						: ValidatedPackage::blocked( $is_header ? 'archive_header_unreadable' : 'archive_entry_unreadable' );
				}
				$expanded_bytes += $entry_identity['size'];
				if ( $is_header ) {
					$header = $entry_identity['prefix'];
				} elseif ( $is_sibling_plugin_php && ! $sibling_plugin_detected && self::has_plugin_name_header( $entry_identity['prefix'] ) ) {
					$sibling_plugin_detected = true;
				}
			}
		}
		if ( ! is_string( $header ) ) {
			return ValidatedPackage::blocked( 'archive_header_missing' );
		}
		if ( $sibling_plugin_detected ) {
			return ValidatedPackage::blocked( 'archive_header_duplicate', 'header_plugin_ambiguous' );
		}
		$parsed = self::parse_header( $header, $policy['target_type'] );
		if ( 'installed_header_verified' !== $parsed['code'] ) {
			return ValidatedPackage::blocked( self::archive_header_failure_code( $parsed ), self::header_rejection( $parsed )[0] );
		}
		$headers             = $parsed['headers'] ?? array();
		$name                = $headers['Name'] ?? null;
		$uri                 = $headers['UpdateURI'] ?? null;
		$version             = $headers['Version'] ?? null;
		$template            = $headers['Template'] ?? null;
		$requires_php        = '' !== ( $headers['RequiresPHP'] ?? '' ) ? $headers['RequiresPHP'] : null;
		$requires_word_press = '' !== ( $headers['RequiresWP'] ?? '' ) ? $headers['RequiresWP'] : null;
		if (
			null === $name || ! hash_equals( $policy['metadata_name'], $name )
			|| null === $template || ! hash_equals( $policy['theme_template'], $template )
		) {
			return ValidatedPackage::blocked( 'archive_metadata_identity_mismatch' );
		}
		if ( null === $uri || null === CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $uri,
				'configuration'     => $policy['configuration_update_uri'],
				'offer'             => $policy['offer_update_uri'],
				'staged_package'    => $policy['staged_package_update_uri'],
			)
		) ) {
			return ValidatedPackage::blocked( 'archive_update_uri_mismatch' );
		}
		if ( null === $version || 0 !== ReleaseVersion::compare( $version, $descriptor_facts['version'] ) ) {
			return ValidatedPackage::blocked( 'archive_version_mismatch' );
		}
		if ( null !== $requires_php && ! self::meets_php_requirement( $policy['php_runtime_version'], $requires_php ) ) {
			return ValidatedPackage::blocked( 'archive_php_requirement_incompatible' );
		}
		if ( null !== $requires_word_press && ! self::meets_wordpress_requirement( $policy['wordpress_runtime_version'], $requires_word_press ) ) {
			return ValidatedPackage::blocked( 'archive_wordpress_requirement_incompatible' );
		}
		return array(
			'archive_root'           => $policy['archive_root'],
			'author'                 => $headers['Author'] ?? '',
			'description'            => $headers['Description'] ?? '',
			'header_file'            => $policy['header_file'],
			'metadata_name'          => $name,
			'package_type'           => $policy['target_type'],
			'package_uri'            => $headers['PackageURI'] ?? '',
			'requires_php'           => $headers['RequiresPHP'] ?? '',
			'requires_wp'            => $headers['RequiresWP'] ?? '',
			'descriptor_fingerprint' => $descriptor->fingerprint_value(),
			'sha256'                 => $descriptor_facts['artifact_sha256'],
			'size'                   => $descriptor_facts['artifact_size'],
			'update_uri'             => $descriptor_facts['canonical_update_uri'],
		);
	}

	/** @internal Reconciles an optional descriptor SHA-256 against an observed digest. */
	public static function resolve_expected_sha256( ?string $descriptor_sha256, ?string $observed_sha256 ): ?string {
		if ( null !== $observed_sha256 && ! IdentityDescriptor::is_sha256( $observed_sha256 ) ) {
			return null;
		}
		if ( null !== $descriptor_sha256 ) {
			return null === $observed_sha256 || hash_equals( $descriptor_sha256, $observed_sha256 ) ? $descriptor_sha256 : null;
		}
		return $observed_sha256;
	}

	/** @internal Reconciles an optional descriptor byte size against an observed size and ceiling. */
	public static function resolve_expected_size( ?int $descriptor_size, ?int $observed_size, ?int $maximum_bytes = null ): ?int {
		if ( null !== $observed_size && ( $observed_size < 1 || ( null !== $maximum_bytes && $observed_size > $maximum_bytes ) ) ) {
			return null;
		}
		if ( null !== $descriptor_size ) {
			return null === $observed_size || $descriptor_size === $observed_size ? $descriptor_size : null;
		}
		return $observed_size;
	}

	private static function maximum_expanded_bytes( int $maximum_artifact_bytes ): int {
		if ( $maximum_artifact_bytes > intdiv( PHP_INT_MAX, 4 ) ) {
			return PHP_INT_MAX;
		}
		return ArchiveSafety::maximum_expanded_bytes( $maximum_artifact_bytes );
	}

	/** @param array<string, mixed> $policy */
	private function valid_policy( IdentityDescriptor $descriptor, array $policy ): bool {
		if ( ! IdentityDescriptor::exact_keys( $policy, self::POLICY_KEYS ) ) {
			return false;
		}
		$facts = $descriptor->to_array();
		if (
			! is_int( $policy['maximum_artifact_bytes'] ) || $policy['maximum_artifact_bytes'] < 1
			|| ( null !== $facts['artifact_size'] && $facts['artifact_size'] > $policy['maximum_artifact_bytes'] )
		) {
			return false;
		}
		foreach ( array( 'installed_package_identity', 'provider_code', 'repository_identity', 'repository_locator', 'target_type' ) as $key ) {
			if ( ! is_string( $policy[ $key ] ) || ! hash_equals( $facts[ $key ], $policy[ $key ] ) ) {
				return false;
			}
		}
		$is_plugin = 'plugin' === $policy['target_type'];
		if (
			! is_string( $policy['theme_template'] )
			|| ( $is_plugin ? '' !== $policy['theme_template'] : ( '' !== $policy['theme_template'] && ! PackageDirectory::is_valid_name( $policy['theme_template'] ) ) )
			|| ! is_string( $policy['archive_root'] ) || ! PackageDirectory::is_valid_name( $policy['archive_root'] )
			|| ! is_string( $policy['header_file'] )
			|| ( $is_plugin
				? ( $policy['installed_package_identity'] !== $policy['archive_root'] . '/' . $policy['header_file']
					|| ! str_ends_with( $policy['header_file'], '.php' ) || strlen( $policy['header_file'] ) > 104 || str_contains( $policy['header_file'], '/' ) || ! PluginFileIdentifier::is_valid( $policy['header_file'] ) )
				: ( $policy['installed_package_identity'] !== $policy['archive_root'] || 'style.css' !== $policy['header_file'] ) )
			|| ! is_string( $policy['metadata_name'] ) || '' === $policy['metadata_name']
			|| ! is_string( $policy['configuration_update_uri'] ) || ! is_string( $policy['offer_update_uri'] ) || ! is_string( $policy['staged_package_update_uri'] )
		) {
			return false;
		}
		return CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $facts['canonical_update_uri'],
				'configuration'     => $policy['configuration_update_uri'],
				'offer'             => $policy['offer_update_uri'],
				'staged_package'    => $policy['staged_package_update_uri'],
			)
		) === $facts['canonical_update_uri'];
	}

	/**
	 * @internal Reads the six-field archive stat identity matching the expected byte size.
	 * @phpstan-impure
	 * @return array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int}|null
	 */
	public static function read_archive_identity( string $path, int $expected_size ): ?array {
		$stat = RegularFileStat::read( $path );
		if ( null === $stat || $stat['size'] !== $expected_size ) {
			return null;
		}
		unset( $stat['nlink'], $stat['uid'], $stat['gid'] );
		return $stat;
	}

	/**
	 * @param array<string,mixed> $facts
	 * @return array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int}|null
	 */
	private function archive_stat( string $path, array $facts ): ?array {
		return is_readable( $path ) ? self::read_archive_identity( $path, $facts['artifact_size'] ) : null;
	}

	/**
	 * @phpstan-impure
	 * @param array<string,mixed> $facts
	 * @param array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int} $identity
	 */
	private function matches_opened_archive( string $path, array $facts, array $identity, bool $digest_verified ): bool {
		if ( ! $digest_verified || 0 === $identity['ino'] ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Hash local bytes; failure rejects quietly.
			$digest = @hash_file( 'sha256', $path );
			if ( ! is_string( $digest ) || ! hash_equals( $facts['artifact_sha256'], $digest ) ) {
				return false;
			}
		}
		return $this->matches_archive_stat( $path, $facts, $identity );
	}

	/**
	 * @phpstan-impure
	 * @param array<string,mixed> $facts
	 * @param array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int} $identity
	 */
	private function matches_archive_stat( string $path, array $facts, array $identity ): bool {
		return self::read_archive_identity( $path, $facts['artifact_size'] ) === $identity;
	}

	/** @param array{code:string,header?:string} $parsed */
	private static function archive_header_failure_code( array $parsed ): string {
		return match ( $parsed['header'] ?? 'Name' ) {
			'UpdateURI' => 'archive_update_uri_mismatch',
			'Version' => 'archive_version_mismatch',
			'RequiresPHP' => 'archive_php_requirement_incompatible',
			'RequiresWP' => 'archive_wordpress_requirement_incompatible',
			default => 'archive_metadata_identity_mismatch',
		};
	}
	/** @internal Compares a runtime PHP version against `Requires PHP`, matching Core `is_php_version_compatible()`. */
	public static function meets_php_requirement( string $runtime_version, string $required_version ): bool {
		$normalized = ReleaseVersion::normalize_php_version( $runtime_version );
		return null !== $normalized && self::meets_requirement( $normalized, $required_version );
	}

	/** @internal Compares a runtime WordPress version against `Requires at least`, matching Core `is_wp_version_compatible()`. */
	public static function meets_wordpress_requirement( string $runtime_version, string $required_version ): bool {
		$normalized = RuntimeVersion::wordpress( $runtime_version ) ?? ReleaseVersion::normalize_header( $runtime_version );
		return null !== $normalized && self::meets_requirement( explode( '-', $normalized, 2 )[0], $required_version );
	}

	private static function normalize_requirement_version( string $version ): ?string {
		if ( strlen( $version ) > ReleaseVersion::MAX_LENGTH ) {
			return null;
		}
		if ( 1 === preg_match( '/\A(0|[1-9]\d*)\z/D', $version, $matches ) ) {
			return $matches[1] . '.0.0';
		}
		if ( 1 === preg_match( '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)\.0\z/D', $version, $matches ) ) {
			return $matches[1] . '.' . $matches[2] . '.' . $matches[3];
		}
		return ReleaseVersion::normalize_header( $version );
	}

	private static function meets_requirement( string $runtime_version, string $required_version ): bool {
		$normalized_required = self::normalize_requirement_version( $required_version );
		$comparison          = null !== $normalized_required ? ReleaseVersion::compare( $runtime_version, $normalized_required ) : null;
		return null !== $comparison && $comparison >= 0;
	}

	/**
	 * @internal
	 * @param array<string,string> $raw_headers Values extracted by WordPress Core get_file_data().
	 * @return array{code:string,header?:string,headers?:array<string,string>}
	 */
	public static function validate_extracted_headers( array $raw_headers, string $type ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return array( 'code' => 'installed_header_invalid' );
		}
		$all_keys = array( 'Author', 'Description', 'Name', 'PackageURI', 'RequiresPHP', 'RequiresWP', 'Template', 'UpdateURI', 'Version' );
		$result   = array_fill_keys( $all_keys, '' );
		foreach ( $all_keys as $key ) {
			if ( 'plugin' === $type && 'Template' === $key ) {
				continue;
			}
			$value = $raw_headers[ $key ] ?? '';
			if ( ! self::valid_header_value( $value ) ) {
				return array(
					'code'   => 'installed_header_invalid',
					'header' => $key,
				);
			}
			$result[ $key ] = $value;
		}
		foreach ( array( 'Name', 'Version', 'UpdateURI' ) as $key ) {
			if ( '' === $result[ $key ] ) {
				return array(
					'code'   => 'installed_header_missing',
					'header' => $key,
				);
			}
		}
		if ( null === ReleaseVersion::normalize_header( $result['Version'] ) ) {
			return array(
				'code'   => 'installed_header_invalid',
				'header' => 'Version',
			);
		}
		foreach ( array( 'RequiresPHP', 'RequiresWP' ) as $key ) {
			if ( '' !== $result[ $key ] && null === self::normalize_requirement_version( $result[ $key ] ) ) {
				return array(
					'code'   => 'installed_header_invalid',
					'header' => $key,
				);
			}
		}
		if (
			'theme' === $type
			&& '' !== $result['Template']
			&& ! PackageDirectory::is_valid_name( $result['Template'] )
		) {
			return array(
				'code'   => 'installed_header_invalid',
				'header' => 'Template',
			);
		}
		return array(
			'code'    => 'installed_header_verified',
			'headers' => $result,
		);
	}

	/**
	 * @internal Detect duplicate/ambiguous header declarations across the full 8 KiB WordPress header window.
	 */
	public static function duplicate_header( string $contents, string $type ): ?string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		return WordPressHeaders::first_duplicate( $contents, self::header_labels( $type ) );
	}

	/**
	 * @internal
	 * @return array{code:string,header?:string,headers?:array<string,string>,present?:array<string,bool>}
	 * Shared bounded WordPress header projection aligned with WordPress get_file_data() across the full 8 KiB prefix.
	 */
	public static function parse_header( string $contents, string $type ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return array( 'code' => 'installed_header_invalid' );
		}
		$labels      = self::header_labels( $type );
		$parsed      = WordPressHeaders::parse( $contents, $labels );
		$raw_headers = array();
		$present     = array();
		foreach ( $labels as $key => $label ) {
			unset( $label );
			$matches = $parsed[ $key ] ?? array();
			$count   = count( $matches );
			if ( 1 < $count ) {
				return array(
					'code'   => 'installed_header_ambiguous',
					'header' => $key,
				);
			}
			$raw_headers[ $key ] = 1 === $count ? $matches[0] : '';
			$present[ $key ]     = 1 === $count;
		}
		if ( 'plugin' === $type ) {
			$present['Template'] = false;
			ksort( $present, SORT_STRING );
		}
		$validated = self::validate_extracted_headers( $raw_headers, $type );
		if ( 'installed_header_verified' !== $validated['code'] ) {
			return $validated;
		}
		$validated['present'] = $present;
		return $validated;
	}

	/**
	 * @internal Shared WordPress header label map for plugins and themes.
	 * @return array<string,string>
	 */
	public static function header_labels( string $type ): array {
		$labels = array(
			'Author'      => 'Author',
			'Description' => 'Description',
			'Name'        => 'theme' === $type ? 'Theme Name' : 'Plugin Name',
			'PackageURI'  => 'theme' === $type ? 'Theme URI' : 'Plugin URI',
			'RequiresPHP' => 'Requires PHP',
			'RequiresWP'  => 'Requires at least',
			'UpdateURI'   => 'Update URI',
			'Version'     => 'Version',
		);
		if ( 'theme' === $type ) {
			$labels['Template'] = 'Template';
			ksort( $labels, SORT_STRING );
		}
		return $labels;
	}
}
