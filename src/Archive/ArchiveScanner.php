<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Dependency\ArchiveSafety;
use RAN\WPReleaseUpdater\V1\Dependency\ZipArchiveInspector;

/** Performs the shared bounded, security-sensitive ZIP inventory scan. */
final class ArchiveScanner {

	public const MAX_EXPANDED_ARCHIVE_BYTES = 209715200;
	public const MAX_ENTRIES                = ArchiveSafety::MAX_ENTRIES;

	public static function scan( \ZipArchive $zip, ?string $expected_root = null, ?int $maximum_expanded_bytes = null ): ArchiveScanResult {
		$expanded_limit = $maximum_expanded_bytes ?? self::MAX_EXPANDED_ARCHIVE_BYTES;
		if ( $expanded_limit < 1 ) {
			return ArchiveScanResult::blocked( 'archive_size_limit' );
		}
		if ( null !== $expected_root && '' === $expected_root ) {
			return ArchiveScanResult::blocked( 'archive_root_mismatch', 'archive_root_unexpected' );
		}
		$scan = ZipArchiveInspector::scan_inventory( $zip, $expanded_limit, $expected_root, allow_utf8: true );
		if ( ! $scan['ok'] ) {
			$code = match ( $scan['code'] ) {
				'archive_empty', 'archive_root' => 'archive_root_mismatch',
				'archive_entry_limit'           => 'archive_entry_limit',
				'entry_encrypted'               => 'archive_encrypted',
				'entry_size', 'expanded_limit'  => 'archive_size_limit',
				'path_collision'                => 'path_duplicate' === $scan['detail'] ? 'archive_path_duplicate' : 'archive_path_unsafe',
				default                         => 'archive_path_unsafe',
			};
			return ArchiveScanResult::blocked( $code, $scan['detail'] );
		}
		return ArchiveScanResult::ready( $scan['root'], $scan['entries'] );
	}
}
