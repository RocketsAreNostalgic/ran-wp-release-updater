<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

/** Check the canonical relative spelling of a WordPress plugin file. */
final class PluginFileIdentifier {

	public const MAX_PATH_BYTES      = 4096;
	public const MAX_COMPONENT_BYTES = 255;

	/**
	 * Validate a relative WordPress plugin file identifier.
	 *
	 * Path depth and filename case are preserved for callers to compare
	 * exactly. Whole-path and component byte limits match ArchiveSafety, and
	 * trailing dots and Windows reserved device names are rejected per segment.
	 */
	public static function is_valid( string $value ): bool {
		if ( '' === $value || strlen( $value ) > self::MAX_PATH_BYTES ) {
			return false;
		}
		$segment = '[A-Za-z0-9][A-Za-z0-9._-]*';
		if ( 1 !== preg_match( '/\A(?:' . $segment . '\/)*' . $segment . '\.[Pp][Hh][Pp]\z/D', $value ) ) {
			return false;
		}
		foreach ( explode( '/', $value ) as $part ) {
			if (
				strlen( $part ) > self::MAX_COMPONENT_BYTES
				|| str_ends_with( $part, '.' )
				|| 0 !== preg_match( '/\A(?:con|prn|aux|nul|(?:com|lpt)[1-9])(?:\.|\z)/iD', $part )
			) {
				return false;
			}
		}

		return true;
	}
}
