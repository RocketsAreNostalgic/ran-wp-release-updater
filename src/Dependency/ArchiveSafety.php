<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use InvalidArgumentException;

/** Pure path, metadata, and collision rules for ZIP archive inventories. */
final class ArchiveSafety {

	public const MAX_PATH_BYTES                      = 4096;
	public const MAX_COMPONENT_BYTES                 = 255;
	public const MAX_ENTRIES                         = 10000;
	public const DEFAULT_MAX_COMPRESSION_RATIO       = 100;
	public const DEFAULT_COMPRESSION_RATIO_MIN_BYTES = 131072;
	public const DEFAULT_MAX_ENTRY_BYTES             = 67108864;
	public const VCS_MARKERS                         = array( '.git', '.svn', '.hg', '.bzr' );

	private const EXPANDED_SIZE_MULTIPLIER = 4;
	private const ZIP_ENCRYPTION_NONE      = 0; // ZipArchive::EM_NONE, also usable without ext-zip.

	/**
	 * Closed vocabulary returned by entry_count_failure().
	 *
	 * Fixed identifiers only; none carries archive text.
	 */
	public const ENTRY_COUNT_FAILURES = array(
		'archive_empty',
		'archive_entry_limit',
	);

	/**
	 * Closed collision vocabulary returned by collision_failure().
	 *
	 * Fixed identifiers only; none carries archive text. When a non-ASCII entry
	 * path cannot be safely folded, collision_failure() returns a code from
	 * COLLISION_KEY_FAILURES instead.
	 */
	public const COLLISION_FAILURES = array(
		'path_duplicate',
		'file_parent_collision',
	);

	/**
	 * Closed vocabulary assigned to $reason when collision_key() returns null,
	 * and returned by collision_failure() when a non-ASCII path cannot be folded.
	 *
	 * Fixed identifiers only; none carries archive text.
	 */
	public const COLLISION_KEY_FAILURES = array(
		'utf8_normalization_failed',
		'utf8_intl_unavailable',
		'utf8_mbstring_unavailable',
	);

	/**
	 * Closed vocabulary returned by entry_size_failure().
	 *
	 * Fixed identifiers only; none carries archive text.
	 */
	public const ENTRY_SIZE_FAILURES = array(
		'entry_size_invalid',
		'entry_directory_payload',
		'entry_compression_ratio',
	);

	/** Closed vocabulary returned by entry_policy_failure(), including the size rules. */
	public const ENTRY_POLICY_FAILURES = array(
		'entry_policy_metadata_invalid',
		'entry_encrypted',
		...self::ENTRY_SIZE_FAILURES,
		'entry_size_limit',
		'archive_expanded_limit',
	);

	/**
	 * Closed vocabulary returned by path_failure().
	 *
	 * Each value is a fixed identifier chosen by this package. None carries
	 * archive text, so a value is safe to log, display or map without escaping.
	 */
	public const PATH_FAILURES = array(
		'path_empty',
		'path_too_long',
		'path_absolute',
		'path_control_character',
		'path_unsafe_character',
		'path_empty_component',
		'path_dot_segment',
		'component_too_long',
		'component_trailing_dot_or_space',
		'component_reserved_name',
		'path_root_vcs_marker',
	);

	/**
	 * Closed vocabulary returned by entry_type_reason().
	 *
	 * Fixed identifiers only; none carries archive text.
	 */
	public const ENTRY_TYPE_REASONS = array(
		'entry_metadata_unavailable',
		'entry_type_mismatch',
		'entry_type_special',
		'entry_origin_unsupported',
		'entry_volume_label',
	);

	/**
	 * Say which rule rejects an archive entry name, or null when it is admitted.
	 *
	 * Returns the first failing check, in the order of the PATH_FAILURES list
	 * for whole-name checks and then per component from the first component.
	 * Like normalize_path(), this admits ASCII by default. The result is one of
	 * PATH_FAILURES and never contains the name.
	 */
	public static function path_failure( string $name, bool $allow_utf8 = false ): ?string {
		if ( '' === $name ) {
			return 'path_empty';
		}
		if ( strlen( $name ) > self::MAX_PATH_BYTES ) {
			return 'path_too_long';
		}
		if ( str_starts_with( $name, '/' ) ) {
			return 'path_absolute';
		}
		// ASCII control bytes keep precedence over malformed UTF-8, as before UTF-8 admission.
		if ( 0 !== preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
			return 'path_control_character';
		}
		$control = preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $name );
		if ( 1 === $control ) {
			return 'path_control_character';
		}
		if (
			false === $control
			|| ( ! $allow_utf8 && 0 !== preg_match( '/[^\x00-\x7f]/', $name ) )
			|| 0 !== preg_match( '/[\\\\:<>"|?*]/', $name )
		) {
			return 'path_unsafe_character';
		}

		$path = str_ends_with( $name, '/' ) ? substr( $name, 0, -1 ) : $name;
		if ( '' === $path || str_contains( $path, '//' ) ) {
			return 'path_empty_component';
		}
		$parts = explode( '/', $path );
		foreach ( $parts as $component ) {
			$component_failure = self::component_failure( $component );
			if ( null !== $component_failure ) {
				return $component_failure;
			}
		}
		if ( self::is_vcs_marker( $parts[0] ) || ( isset( $parts[1] ) && self::is_vcs_marker( $parts[1] ) ) ) {
			return 'path_root_vcs_marker';
		}

		return null;
	}

	/** Report whether a single path segment is a VCS metadata directory or pointer marker (ASCII case-insensitive). */
	public static function is_vcs_marker( string $component ): bool {
		return in_array( strtolower( $component ), self::VCS_MARKERS, true );
	}

	/**
	 * Say which per-component rule rejects a single path segment, or null when it is admitted.
	 *
	 * @internal Shared across archive entry inspection, repository-relative paths, and package
	 *           directory/plugin-file checks. Callers must enforce whole-path separator,
	 *           control/format, UTF-8 validity, and unsafe-character rules separately.
	 *
	 * Returns one of: path_empty_component, path_dot_segment, component_too_long,
	 * component_trailing_dot_or_space, component_reserved_name.
	 */
	public static function component_failure( string $component ): ?string {
		if ( '' === $component ) {
			return 'path_empty_component';
		}
		if ( '.' === $component || '..' === $component ) {
			return 'path_dot_segment';
		}
		if ( strlen( $component ) > self::MAX_COMPONENT_BYTES ) {
			return 'component_too_long';
		}
		if ( str_ends_with( $component, '.' ) || str_ends_with( $component, ' ' ) ) {
			return 'component_trailing_dot_or_space';
		}
		if ( 0 !== preg_match( '/\\A(?:con|prn|aux|nul|conin\\$|conout\\$|(?:com|lpt)[0-9\\x{00B2}\\x{00B3}\\x{00B9}\\x{2070}\\x{2074}-\\x{2079}])(?: *\\.|\\z)/iu', $component ) ) {
			return 'component_reserved_name';
		}

		return null;
	}

	/**
	 * Validate and normalize an archive entry name in one pass.
	 *
	 * On admission, `failure` is null and `entry` holds the normalized path and
	 * directory flag. On rejection, `entry` is null and `failure` is one of
	 * PATH_FAILURES and never contains the name. Preserves ASCII admission by
	 * default; pass allow_utf8: true only after accounting for destination
	 * filesystem equivalences.
	 *
	 * @return array{entry:array{path:string,directory:bool},failure:null}|array{entry:null,failure:string}
	 */
	public static function inspect_path( string $name, bool $allow_utf8 = false ): array {
		$failure = self::path_failure( $name, $allow_utf8 );
		if ( null !== $failure ) {
			return array(
				'entry'   => null,
				'failure' => $failure,
			);
		}

		$directory = str_ends_with( $name, '/' );

		return array(
			'entry'   => array(
				'path'      => $directory ? substr( $name, 0, -1 ) : $name,
				'directory' => $directory,
			),
			'failure' => null,
		);
	}

	/**
	 * Preserve ASCII admission for existing extractors. Opt in to UTF-8 after
	 * accounting for additional filename equivalences on the destination filesystem.
	 *
	 * Prefer inspect_path() when the caller also needs the PATH_FAILURES reason.
	 *
	 * @return array{path:string,directory:bool}|null
	 */
	public static function normalize_path( string $name, bool $allow_utf8 = false ): ?array {
		return self::inspect_path( $name, $allow_utf8 )['entry'];
	}

	/**
	 * Say why an entry's type metadata is rejected, or null when it is admitted.
	 *
	 * The result is one of ENTRY_TYPE_REASONS and never contains archive text.
	 */
	public static function entry_type_reason( ?int $origin_os, ?int $attributes, bool $directory ): ?string {
		if ( null === $origin_os || null === $attributes ) {
			return 'entry_metadata_unavailable';
		}
		if ( 3 === $origin_os || 19 === $origin_os ) {
			$type = ( $attributes >> 16 ) & 0170000;
			if ( ! in_array( $type, array( 0, 0040000, 0100000 ), true ) ) {
				return 'entry_type_special';
			}
			return 0 === $type || ( 0040000 === $type ) === $directory ? null : 'entry_type_mismatch';
		}
		if ( 0 !== $origin_os && 10 !== $origin_os ) {
			return 'entry_origin_unsupported';
		}
		$flags = $attributes & 0xff;
		if ( 0 !== ( $flags & 0x08 ) ) {
			return 'entry_volume_label';
		}
		if ( 0 !== ( $attributes & ( 0x0040 | 0x0400 ) ) ) {
			return 'entry_type_special';
		}
		return 0 === $flags || ( 0 !== ( $flags & 0x10 ) ) === $directory ? null : 'entry_type_mismatch';
	}

	/**
	 * Say why a ZIP entry's declared size or compression ratio is rejected, or null when admitted.
	 *
	 * Rejects negative entry sizes, directory entries declaring non-zero payloads,
	 * and entries at or above $min_ratio_bytes whose uncompressed/compressed ratio exceeds
	 * $max_compression_ratio (including zero compressed size).
	 *
	 * The result is one of ENTRY_SIZE_FAILURES and never contains archive text.
	 *
	 * @throws InvalidArgumentException When caller-supplied ratio bounds are invalid.
	 */
	public static function entry_size_failure(
		int $uncompressed_size,
		int $compressed_size,
		bool $directory,
		int $max_compression_ratio = self::DEFAULT_MAX_COMPRESSION_RATIO,
		int $min_ratio_bytes = self::DEFAULT_COMPRESSION_RATIO_MIN_BYTES
	): ?string {
		if ( $max_compression_ratio < 1 || $min_ratio_bytes < 0 ) {
			throw new InvalidArgumentException( 'The archive compression ratio bounds are invalid.' );
		}
		if ( $uncompressed_size < 0 || $compressed_size < 0 ) {
			return 'entry_size_invalid';
		}
		if ( $directory && 0 !== $uncompressed_size ) {
			return 'entry_directory_payload';
		}
		if ( $uncompressed_size > 0 && $uncompressed_size >= $min_ratio_bytes ) {
			if (
				0 === $compressed_size
				|| ( $compressed_size <= intdiv( PHP_INT_MAX, $max_compression_ratio ) && $uncompressed_size > $max_compression_ratio * $compressed_size )
			) {
				return 'entry_compression_ratio';
			}
		}

		return null;
	}

	/**
	 * Compute the shared expanded-size budget without integer overflow.
	 *
	 * @throws InvalidArgumentException If the artifact limit cannot be scaled.
	 */
	public static function maximum_expanded_bytes( int $maximum_artifact_bytes ): int {
		if ( $maximum_artifact_bytes < 1 || $maximum_artifact_bytes > intdiv( PHP_INT_MAX, self::EXPANDED_SIZE_MULTIPLIER ) ) {
			throw new InvalidArgumentException( 'The maximum artifact size cannot be scaled to an expanded archive limit.' );
		}

		return $maximum_artifact_bytes * self::EXPANDED_SIZE_MULTIPLIER;
	}

	/**
	 * Say why a ZIP entry count is rejected, or null when admitted.
	 *
	 * Empty archives return 'archive_empty'; archives above MAX_ENTRIES return
	 * 'archive_entry_limit'. The result is one of ENTRY_COUNT_FAILURES.
	 *
	 * @throws InvalidArgumentException When $entries is negative.
	 */
	public static function entry_count_failure( int $entries ): ?string {
		if ( $entries < 0 ) {
			throw new InvalidArgumentException( 'The archive entry count must be non-negative.' );
		}
		if ( 0 === $entries ) {
			return 'archive_empty';
		}

		return $entries > self::MAX_ENTRIES ? 'archive_entry_limit' : null;
	}

	/**
	 * Apply the shared ZIP metadata, size, per-entry ceiling, and encryption policy to one entry.
	 *
	 * Pass the size budget left after admitted entries, starting from
	 * maximum_expanded_bytes(). Subtract the entry size after admission.
	 * Validate names, type metadata and actual decompressed bytes separately.
	 *
	 * @param array<string,mixed> $stat Entry metadata from ZipArchive::statIndex().
	 * @throws InvalidArgumentException When $remaining_expanded_bytes is negative or $max_entry_bytes is less than 1.
	 */
	public static function entry_policy_failure(
		array $stat,
		bool $directory,
		int $remaining_expanded_bytes,
		int $max_entry_bytes = self::DEFAULT_MAX_ENTRY_BYTES
	): ?string {
		if ( $remaining_expanded_bytes < 0 ) {
			throw new InvalidArgumentException( 'The remaining expanded archive budget must be non-negative.' );
		}
		if ( $max_entry_bytes < 1 ) {
			throw new InvalidArgumentException( 'The maximum archive entry size must be positive.' );
		}
		if (
			! is_int( $stat['size'] ?? null )
			|| ! is_int( $stat['comp_size'] ?? null )
			|| ! is_int( $stat['encryption_method'] ?? null )
			|| $stat['encryption_method'] < 0
		) {
			return 'entry_policy_metadata_invalid';
		}
		if ( self::ZIP_ENCRYPTION_NONE !== $stat['encryption_method'] ) {
			return 'entry_encrypted';
		}

		$failure = self::entry_size_failure( $stat['size'], $stat['comp_size'], $directory );
		if ( null !== $failure ) {
			return $failure;
		}
		if ( ! $directory && $stat['size'] > $max_entry_bytes ) {
			return 'entry_size_limit';
		}

		return $stat['size'] > $remaining_expanded_bytes ? 'archive_expanded_limit' : null;
	}

	/**
	 * Fold an archive path to a case- and canonical-normalization-insensitive collision key.
	 *
	 * Preserves the ASCII fast path while failing closed with a fixed reason from
	 * COLLISION_KEY_FAILURES when non-ASCII paths cannot be safely case-folded or
	 * canonically normalized for destination collision checks.
	 */
	public static function collision_key( string $path, ?string &$reason = null ): ?string {
		$reason = null;
		if ( 0 === preg_match( '/[^\x00-\x7f]/', $path ) ) {
			return strtolower( $path );
		}

		$has_normalizer = class_exists( \Normalizer::class );
		if ( $has_normalizer ) {
			$normalized = \Normalizer::normalize( $path, \Normalizer::FORM_D );
			if ( ! is_string( $normalized ) ) {
				$reason = 'utf8_normalization_failed';
				return null;
			}
		} else {
			// Without ext-intl, fail closed on combining marks, unassigned codepoints in the
			// host's PCRE Unicode table, Hangul Jamo, CJK Compatibility Ideographs, canonical
			// singletons / composition exclusions, and Kirat Rai compositions whose NFC/NFD
			// equivalence cannot be normalized safely without \Normalizer.
			$needs_intl = preg_match( '/[\p{M}\p{Cn}\x{0374}\x{037E}\x{0387}\x{0958}-\x{095F}\x{09DC}-\x{09DF}\x{0A33}\x{0A36}\x{0A59}-\x{0A5B}\x{0A5E}\x{0B5C}\x{0B5D}\x{0F43}\x{0F4D}\x{0F52}\x{0F57}\x{0F5C}\x{0F69}\x{1100}-\x{11FF}\x{1F71}\x{1F73}\x{1F75}\x{1F77}\x{1F79}\x{1F7B}\x{1F7D}\x{1FBB}\x{1FBE}\x{1FC9}\x{1FCB}\x{1FD3}\x{1FDB}\x{1FE3}\x{1FEB}\x{1FEE}\x{1FEF}\x{1FF9}\x{1FFB}\x{1FFD}\x{2000}\x{2001}\x{2126}\x{212A}\x{212B}\x{2329}\x{232A}\x{2ADC}\x{F900}-\x{FAFF}\x{FB1D}-\x{FB4E}\x{16D63}\x{16D67}-\x{16D6A}\x{1D15E}-\x{1D164}\x{1D1BB}-\x{1D1C0}\x{2F800}-\x{2FA1F}]/u', $path );
			if ( false === $needs_intl ) {
				$reason = 'utf8_normalization_failed';
				return null;
			}
			if ( 1 === $needs_intl ) {
				$reason = 'utf8_intl_unavailable';
				return null;
			}
			$normalized = $path;
		}

		if ( ! function_exists( 'mb_convert_case' ) ) {
			$reason = 'utf8_mbstring_unavailable';
			return null;
		}
		$folded = mb_convert_case( $normalized, MB_CASE_FOLD, 'UTF-8' );

		if ( $has_normalizer ) {
			$folded = \Normalizer::normalize( $folded, \Normalizer::FORM_C );
			if ( ! is_string( $folded ) ) {
				$reason = 'utf8_normalization_failed';
				return null;
			}
		} else {
			// Full case folding can decompose precomposed characters (such as U+0130) into
			// combining sequences or unassigned codepoints that cannot be canonically
			// normalized without \Normalizer.
			$folded_needs_intl = preg_match( '/[\p{M}\p{Cn}]/u', $folded );
			if ( 0 !== $folded_needs_intl ) {
				$reason = false === $folded_needs_intl ? 'utf8_normalization_failed' : 'utf8_intl_unavailable';
				return null;
			}
		}

		if ( substr_count( $folded, '/' ) !== substr_count( $path, '/' ) ) {
			$reason = 'utf8_normalization_failed';
			return null;
		}

		return $folded;
	}

	/**
	 * Detect duplicate paths or file-used-as-parent collisions across normalized entries.
	 *
	 * Folds each entry path with collision_key() so ASCII and UTF-8 case or canonical
	 * normalization equivalents collide consistently. Returns a code from COLLISION_FAILURES,
	 * or from COLLISION_KEY_FAILURES when a non-ASCII path cannot be safely folded.
	 *
	 * @param list<array{path:string,directory:bool}> $entries
	 */
	public static function collision_failure( array $entries ): ?string {
		$entries_by_path = array();
		foreach ( $entries as $entry ) {
			$key_reason = null;
			$folded     = self::collision_key( $entry['path'], $key_reason );
			if ( null === $folded ) {
				return $key_reason ?? 'utf8_normalization_failed';
			}
			$key = $folded . '/';
			if ( isset( $entries_by_path[ $key ] ) ) {
				return 'path_duplicate';
			}
			$entries_by_path[ $key ] = $entry['directory'];
		}
		ksort( $entries_by_path, SORT_STRING );
		$previous_path      = null;
		$previous_directory = true;
		foreach ( $entries_by_path as $path => $directory ) {
			if ( ! $previous_directory && is_string( $previous_path ) && str_starts_with( $path, $previous_path ) ) {
				return 'file_parent_collision';
			}
			$previous_path      = $path;
			$previous_directory = $directory;
		}

		return null;
	}
}
