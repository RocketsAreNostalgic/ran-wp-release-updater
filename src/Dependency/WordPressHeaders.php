<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use RuntimeException;

/** Extract header occurrences from WordPress plugin PHP and theme CSS bytes. */
final class WordPressHeaders {

	public const MAX_BYTES = 8192;

	/**
	 * Read and parse one local header file on demand, up to MAX_BYTES.
	 *
	 * An unavailable, non-regular, or unreadable file yields null. A readable
	 * file without matching headers yields an empty array. The caller resolves
	 * the installed path and enforces containment and package identity before
	 * calling.
	 *
	 * @param string                $path   Resolved local header file.
	 * @param array<string, string> $labels Result keys mapped to their on-disk labels.
	 * @throws RuntimeException When the header regular expression engine fails.
	 * @phpstan-impure
	 * @return array<string, non-empty-list<string>>|null
	 */
	public static function read( string $path, array $labels ): ?array {
		if ( null === RegularFileStat::read( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open one local read-only handle for the bounded header read. An unavailable file yields null.
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return null;
		}

		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read only the header window from the local handle. A read failure yields null.
			$contents = @fread( $handle, self::MAX_BYTES );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local handle on every exit.
			fclose( $handle );
		}

		return false === $contents ? null : self::parse( $contents, $labels );
	}

	/**
	 * Scan the first 8 KiB using WordPress-style, case-insensitive header labels.
	 *
	 * Each requested key maps to its occurrences in file order. Absent keys are
	 * omitted. Empty values, "0", and identical duplicates are retained.
	 *
	 * @param string                $contents Source bytes.
	 * @param array<string, string> $labels   Result keys mapped to their on-disk labels.
	 * @throws RuntimeException When the header regular expression engine fails.
	 * @return array<string, non-empty-list<string>>
	 */
	public static function parse( string $contents, array $labels ): array {
		$contents = substr( $contents, 0, self::MAX_BYTES );
		$contents = str_replace( array( "\r\n", "\r" ), "\n", $contents );

		$headers = array();
		foreach ( $labels as $key => $label ) {
			$pattern = '/^[ \t]*(?:<\?(?:php)?)?[ \t\/*#@]*'
				. preg_quote( $label, '/' ) . ':(.*?)(?:[ \t\f]*(?:\*\/|\?>)|$)/mi';
			$matched = preg_match_all( $pattern, $contents, $matches );
			if ( false === $matched ) {
				throw new RuntimeException( 'The WordPress header scan failed.' );
			}
			$values = $matches[1] ?? array();
			if ( array() !== $values ) {
				$headers[ $key ] = array_map(
					static fn ( string $value ): string => trim( $value, " \t\v" ),
					$values
				);
			}
		}

		return $headers;
	}

	/**
	 * Return the first requested label key that appears more than once in the first MAX_BYTES, or null.
	 *
	 * Scans the full 8 KiB header window (aligned with WordPress Core get_file_data()) in the
	 * caller's $labels key order rather than stopping at the first comment block.
	 *
	 * @param string                $contents Source bytes.
	 * @param array<string, string> $labels   Result keys mapped to their on-disk labels.
	 * @throws RuntimeException When the header regular expression engine fails.
	 */
	public static function first_duplicate( string $contents, array $labels ): ?string {
		$parsed = self::parse( $contents, $labels );
		foreach ( $labels as $key => $label ) {
			unset( $label );
			if ( 1 < count( $parsed[ $key ] ?? array() ) ) {
				return $key;
			}
		}

		return null;
	}
}
