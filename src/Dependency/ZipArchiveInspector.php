<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use InvalidArgumentException;
use ZipArchive;

/**
 * Checked local ZIP opening, metadata-first inventory scanning, and bounded entry streaming.
 *
 * Enforces ZipArchive::RDONLY | ZipArchive::CHECKCONS on open, evaluates every entry's path,
 * type attributes, encryption, compression ratio, expanded budget, single-root layout, and
 * collisions before any entry payload is decompressed, and streams entries by exact index
 * with 1-byte overshoot bounding and optional CRC-32 verification.
 */
final class ZipArchiveInspector {

	/** Closed vocabulary returned by open_checked() and verify_readable(). */
	public const OPEN_FAILURES = array(
		'zip_unavailable',
		'zip_not_archive',
		'zip_inconsistent',
		'zip_crc_error',
		'zip_file_missing',
		'zip_open_error',
		'zip_read_error',
		'zip_seek_error',
		'zip_memory_error',
		'zip_exists_error',
		'archive_open_failed',
	);

	/** Closed category codes returned by scan_inventory() on rejection. */
	public const SCAN_FAILURES = array(
		'archive_empty',
		'archive_entry_limit',
		'entry_invalid',
		'path_unsafe',
		'path_collision',
		'entry_type',
		'entry_encrypted',
		'entry_size',
		'expanded_limit',
		'archive_root',
	);

	/** Closed root-layout detail codes returned when scan_inventory() reports archive_root. */
	public const ROOT_DETAILS = array(
		'archive_root_unexpected',
		'archive_root_multiple',
		'archive_root_loose_file',
	);

	/** Closed vocabulary returned by stream_entry() on rejection. */
	public const STREAM_FAILURES = array(
		'archive_corrupt',
		'archive_expanded_limit',
	);

	private const STREAM_CHUNK_BYTES = 65536;

	/**
	 * Open a local ZIP read-only with structural consistency checks (RDONLY | CHECKCONS).
	 *
	 * On error, sets $failure to a fixed identifier from OPEN_FAILURES and returns null.
	 */
	public static function open_checked( string $path, ?string &$failure = null ): ?ZipArchive {
		if ( ! class_exists( ZipArchive::class ) ) {
			$failure = 'zip_unavailable';
			return null;
		}
		if ( '' === $path || str_contains( $path, "\0" ) ) {
			$failure = 'zip_file_missing';
			return null;
		}
		$zip = new ZipArchive();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress open_basedir or filesystem warnings that can expose local archive paths; fail closed on non-true return codes.
		$opened = @$zip->open( $path, ZipArchive::CHECKCONS | ZipArchive::RDONLY );
		if ( true !== $opened ) {
			$failure = match ( $opened ) {
				ZipArchive::ER_NOZIP  => 'zip_not_archive',
				ZipArchive::ER_INCONS => 'zip_inconsistent',
				ZipArchive::ER_CRC    => 'zip_crc_error',
				ZipArchive::ER_NOENT  => 'zip_file_missing',
				ZipArchive::ER_OPEN   => 'zip_open_error',
				ZipArchive::ER_READ   => 'zip_read_error',
				ZipArchive::ER_SEEK   => 'zip_seek_error',
				ZipArchive::ER_MEMORY => 'zip_memory_error',
				ZipArchive::ER_EXISTS => 'zip_exists_error',
				default               => 'archive_open_failed',
			};
			return null;
		}
		$failure = null;
		return $zip;
	}

	/**
	 * Verify that a local ZIP opens cleanly with RDONLY | CHECKCONS and close it immediately.
	 *
	 * Returns null when readable, or a fixed identifier from OPEN_FAILURES on error.
	 */
	public static function verify_readable( string $path ): ?string {
		$failure = null;
		$zip     = self::open_checked( $path, $failure );
		if ( null !== $zip ) {
			$zip->close();
			return null;
		}
		return $failure ?? 'archive_open_failed';
	}

	/**
	 * Scan every entry's metadata before any payload bytes are decompressed.
	 *
	 * Admits ASCII paths by default (pass allow_utf8: true when the caller accounts for
	 * destination filesystem equivalences) and rejects loose top-level files by default.
	 *
	 * @return array{ok:true,root:string,expanded:int,entries:non-empty-list<array{index:int,name:string,path:string,directory:bool,size:int,compressed_size:int,crc:int}>}|array{ok:false,code:string,detail:string}
	 * @throws InvalidArgumentException When $maximum_expanded_bytes < 1, $maximum_entry_bytes < 1, or $expected_root is empty.
	 */
	public static function scan_inventory(
		ZipArchive $zip,
		int $maximum_expanded_bytes,
		?string $expected_root = null,
		bool $allow_utf8 = false,
		bool $allow_loose_root_file = false,
		int $maximum_entry_bytes = ArchiveSafety::DEFAULT_MAX_ENTRY_BYTES
	): array {
		if ( $maximum_expanded_bytes < 1 ) {
			throw new InvalidArgumentException( 'The maximum expanded archive size must be positive.' );
		}
		if ( $maximum_entry_bytes < 1 ) {
			throw new InvalidArgumentException( 'The maximum archive entry size must be positive.' );
		}
		if ( null !== $expected_root && '' === $expected_root ) {
			throw new InvalidArgumentException( 'The expected archive root must be non-empty.' );
		}
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
		$entry_count   = $zip->numFiles;
		$count_failure = ArchiveSafety::entry_count_failure( $entry_count );
		if ( null !== $count_failure ) {
			return self::scan_failure( $count_failure, $count_failure );
		}

		$root              = null;
		$seen              = array();
		$entries           = array();
		$collision_entries = array();
		$expanded          = 0;

		for ( $index = 0; $index < $entry_count; ++$index ) {
			$name = $zip->getNameIndex( $index, ZipArchive::FL_UNCHANGED );
			$stat = $zip->statIndex( $index, ZipArchive::FL_UNCHANGED );
			if ( ! is_string( $name ) ) {
				return self::scan_failure( 'path_unsafe', 'path_empty' );
			}
			$inspected = ArchiveSafety::inspect_path( $name, $allow_utf8 );
			if ( null === $inspected['entry'] ) {
				return self::scan_failure( 'path_unsafe', $inspected['failure'] );
			}
			$normalized     = $inspected['entry']['path'];
			$directory      = $inspected['entry']['directory'];
			$origin         = 0;
			$attributes     = 0;
			$has_attributes = $zip->getExternalAttributesIndex( $index, $origin, $attributes, ZipArchive::FL_UNCHANGED );
			$type_reason    = $has_attributes
				? ArchiveSafety::entry_type_reason( $origin, $attributes, $directory )
				: ArchiveSafety::entry_type_reason( null, null, false );
			if ( null !== $type_reason ) {
				return self::scan_failure( 'entry_type', $type_reason );
			}
			if ( ! is_array( $stat ) ) {
				return self::scan_failure( 'entry_invalid', 'entry_metadata_unavailable' );
			}
			if ( ! is_int( $stat['crc'] ?? null ) ) {
				return self::scan_failure( 'entry_invalid', 'entry_policy_metadata_invalid' );
			}
			$policy_failure = ArchiveSafety::entry_policy_failure( $stat, $directory, $maximum_expanded_bytes - $expanded, $maximum_entry_bytes );
			if ( null !== $policy_failure ) {
				$category = match ( $policy_failure ) {
					'entry_encrypted'                                                      => 'entry_encrypted',
					'archive_expanded_limit', 'entry_compression_ratio', 'entry_size_limit' => 'expanded_limit',
					'entry_directory_payload'                                              => 'entry_size',
					default                                                                => 'entry_invalid',
				};
				return self::scan_failure( $category, $policy_failure );
			}
			if ( ! is_int( $stat['size'] ?? null ) || ! is_int( $stat['comp_size'] ?? null ) ) {
				return self::scan_failure( 'entry_invalid', 'entry_policy_metadata_invalid' );
			}
			$expanded  += $stat['size'];
			$key_reason = null;
			$key        = ArchiveSafety::collision_key( $normalized, $key_reason );
			if ( null === $key ) {
				return self::scan_failure( 'path_unsafe', $key_reason ?? 'path_unsafe_character' );
			}
			if ( isset( $seen[ $key ] ) ) {
				return self::scan_failure( 'path_collision', 'path_duplicate' );
			}
			$seen[ $key ] = true;

			$parts  = explode( '/', $normalized );
			$root ??= $parts[0];
			if ( null !== $expected_root && ! hash_equals( $expected_root, $parts[0] ) ) {
				return self::scan_failure( 'archive_root', 'archive_root_unexpected' );
			}
			if ( ! hash_equals( $root, $parts[0] ) ) {
				return self::scan_failure( 'archive_root', 'archive_root_multiple' );
			}
			if ( ! $allow_loose_root_file && 1 === count( $parts ) && ! $directory ) {
				return self::scan_failure( 'archive_root', 'archive_root_loose_file' );
			}

			$entries[]           = array(
				'index'           => $index,
				'name'            => $name,
				'path'            => $normalized,
				'directory'       => $directory,
				'size'            => $stat['size'],
				'compressed_size' => $stat['comp_size'],
				'crc'             => $stat['crc'],
			);
			$collision_entries[] = array(
				'path'      => $key,
				'directory' => $directory,
			);
		}

		$collision = ArchiveSafety::collision_failure( $collision_entries );
		if ( null !== $collision ) {
			return self::scan_failure( 'path_collision', $collision );
		}
		if ( null === $root || array() === $entries ) {
			return self::scan_failure( 'archive_empty', 'archive_empty' );
		}

		return array(
			'ok'       => true,
			'root'     => $root,
			'expanded' => $expanded,
			'entries'  => $entries,
		);
	}

	/**
	 * Stream one ZIP entry by exact index with bounded reads, exact expanded-size
	 * and optional CRC-32 verification, and optional bounded prefix capture.
	 *
	 * @return array{ok:true,size:int,prefix:string}|array{ok:false,reason:'archive_corrupt'|'archive_expanded_limit'}
	 * @throws InvalidArgumentException When any index or byte bound is negative.
	 */
	public static function stream_entry(
		ZipArchive $zip,
		int $index,
		int $expected_size,
		?int $expected_crc = null,
		int $maximum_bytes = PHP_INT_MAX,
		int $capture_bytes = 0
	): array {
		if ( $index < 0 || $expected_size < 0 || $maximum_bytes < 0 || $capture_bytes < 0 ) {
			throw new InvalidArgumentException( 'The ZIP entry stream bounds are invalid.' );
		}
		if ( $expected_size > $maximum_bytes ) {
			return self::stream_failure( 'archive_expanded_limit' );
		}
		$stream = $zip->getStreamIndex( $index, ZipArchive::FL_UNCHANGED );
		if ( ! is_resource( $stream ) ) {
			return self::stream_failure( 'archive_corrupt' );
		}

		$read   = 0;
		$prefix = '';
		$hash   = null !== $expected_crc ? hash_init( 'crc32b' ) : null;
		try {
			while ( ! feof( $stream ) ) {
				$remaining = $expected_size - $read;
				$to_read   = $remaining >= self::STREAM_CHUNK_BYTES ? self::STREAM_CHUNK_BYTES : max( 1, $remaining + 1 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded ZIP-entry stream read; suppress libzip CRC warnings and fail closed on false.
				$chunk = @fread( $stream, $to_read );
				if ( false === $chunk || ( '' === $chunk && ! feof( $stream ) ) ) {
					return self::stream_failure( 'archive_corrupt' );
				}
				if ( '' === $chunk ) {
					break;
				}
				$chunk_len = strlen( $chunk );
				if ( $read > $maximum_bytes - $chunk_len ) {
					return self::stream_failure( 'archive_expanded_limit' );
				}
				$read += $chunk_len;
				if ( $read > $expected_size ) {
					return self::stream_failure( 'archive_corrupt' );
				}
				if ( null !== $hash ) {
					hash_update( $hash, $chunk );
				}
				if ( $capture_bytes > 0 && strlen( $prefix ) < $capture_bytes ) {
					$prefix .= substr( $chunk, 0, $capture_bytes - strlen( $prefix ) );
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned native ZIP stream handle.
			fclose( $stream );
		}

		if ( $read !== $expected_size ) {
			return self::stream_failure( 'archive_corrupt' );
		}
		if ( null !== $hash && ! hash_equals( sprintf( '%08x', $expected_crc & 0xffffffff ), hash_final( $hash ) ) ) {
			return self::stream_failure( 'archive_corrupt' );
		}

		return array(
			'ok'     => true,
			'size'   => $read,
			'prefix' => $prefix,
		);
	}

	/** @return array{ok:false,code:string,detail:string} */
	private static function scan_failure( string $code, string $detail ): array {
		return array(
			'ok'     => false,
			'code'   => $code,
			'detail' => $detail,
		);
	}

	/**
	 * @param 'archive_corrupt'|'archive_expanded_limit' $reason
	 * @return array{ok:false,reason:'archive_corrupt'|'archive_expanded_limit'}
	 */
	private static function stream_failure( string $reason ): array {
		return array(
			'ok'     => false,
			'reason' => $reason,
		);
	}
}
