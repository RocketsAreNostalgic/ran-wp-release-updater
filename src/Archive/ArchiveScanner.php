<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Dependency\ArchiveSafety;

/** Performs the shared bounded, security-sensitive ZIP inventory scan. */
final class ArchiveScanner {

	public const MAX_EXPANDED_ARCHIVE_BYTES = 127826407;
	public const MAX_ENTRIES                = ArchiveSafety::MAX_ENTRIES;

	public static function scan( \ZipArchive $zip, ?string $expected_root = null, ?int $maximum_expanded_bytes = null ): ArchiveScanResult {
		$expanded_limit = $maximum_expanded_bytes ?? self::MAX_EXPANDED_ARCHIVE_BYTES;
		if ( $expanded_limit < 1 ) {
			return ArchiveScanResult::blocked( 'archive_size_limit' );
		}
		$count_failure = ArchiveSafety::entry_count_failure( $zip->numFiles ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
		if ( null !== $count_failure ) {
			return ArchiveScanResult::blocked(
				'archive_empty' === $count_failure ? 'archive_root_mismatch' : $count_failure,
				$count_failure
			);
		}

		$root              = null;
		$seen              = array();
		$entries           = array();
		$collision_entries = array();
		$expanded          = 0;

		for ( $index = 0; $index < $zip->numFiles; ++$index ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
			$name = $zip->getNameIndex( $index, \ZipArchive::FL_UNCHANGED );
			$stat = $zip->statIndex( $index, \ZipArchive::FL_UNCHANGED );
			if ( ! is_string( $name ) ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', 'path_empty' );
			}
			$path_failure = ArchiveSafety::path_failure( $name, allow_utf8: true );
			if ( null !== $path_failure ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', $path_failure );
			}
			$directory       = str_ends_with( $name, '/' );
			$normalized_path = $directory ? substr( $name, 0, -1 ) : $name;
			$origin          = 0;
			$attributes      = 0;
			$has_attributes  = $zip->getExternalAttributesIndex( $index, $origin, $attributes, \ZipArchive::FL_UNCHANGED );
			$type_reason     = $has_attributes
				? ArchiveSafety::entry_type_reason( $origin, $attributes, $directory )
				: ArchiveSafety::entry_type_reason( null, null, false );
			if ( null !== $type_reason ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', $type_reason );
			}
			if ( ! is_array( $stat ) ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', 'entry_metadata_unavailable' );
			}
			$policy_failure = ArchiveSafety::entry_policy_failure( $stat, $directory, $expanded_limit - $expanded );
			if ( null !== $policy_failure ) {
				return ArchiveScanResult::blocked(
					match ( $policy_failure ) {
						'entry_encrypted' => 'archive_encrypted',
						'entry_directory_payload', 'entry_compression_ratio', 'archive_expanded_limit' => 'archive_size_limit',
						default => 'archive_path_unsafe',
					},
					$policy_failure
				);
			}
			if ( ! is_int( $stat['size'] ?? null ) || ! is_int( $stat['comp_size'] ?? null ) ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', 'entry_policy_metadata_invalid' );
			}
			$expanded  += $stat['size'];
			$key_reason = null;
			$key        = ArchiveSafety::collision_key( $normalized_path, $key_reason );
			if ( null === $key ) {
				return ArchiveScanResult::blocked( 'archive_path_unsafe', $key_reason );
			}
			if ( isset( $seen[ $key ] ) ) {
				return ArchiveScanResult::blocked( 'archive_path_duplicate', 'path_duplicate' );
			}
			$seen[ $key ] = true;

			$parts  = explode( '/', $normalized_path );
			$root ??= $parts[0];
			if ( null !== $expected_root && ! hash_equals( $expected_root, $parts[0] ) ) {
				return ArchiveScanResult::blocked( 'archive_root_mismatch', 'archive_root_unexpected' );
			}
			if ( ! hash_equals( $root, $parts[0] ) ) {
				return ArchiveScanResult::blocked( 'archive_root_mismatch', 'archive_root_multiple' );
			}
			if ( 1 === count( $parts ) && ! $directory ) {
				return ArchiveScanResult::blocked( 'archive_root_mismatch', 'archive_root_loose_file' );
			}

			$entries[]           = array(
				'name'            => $name,
				'path'            => $normalized_path,
				'directory'       => $directory,
				'size'            => $stat['size'],
				'compressed_size' => $stat['comp_size'],
			);
			$collision_entries[] = array(
				'path'      => $key,
				'directory' => $directory,
			);
		}

		$collision = ArchiveSafety::collision_failure( $collision_entries );
		if ( 'path_duplicate' === $collision ) {
			return ArchiveScanResult::blocked( 'archive_path_duplicate', 'path_duplicate' );
		}
		if ( null !== $collision ) {
			return ArchiveScanResult::blocked( 'archive_path_unsafe', $collision );
		}

		if ( null === $root ) {
			return ArchiveScanResult::blocked( 'archive_root_mismatch', 'archive_empty' );
		}

		return ArchiveScanResult::ready( $root, $entries );
	}
}
