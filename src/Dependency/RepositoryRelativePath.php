<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

/**
 * Normalize one required repository-relative path.
 *
 * Consumer packages retain optional-value policy, exception mapping, and
 * package-specific slug semantics. This class owns only the shared path-safety
 * rule.
 */
final class RepositoryRelativePath {

	public const MAX_PATH_BYTES      = 4096;
	public const MAX_COMPONENT_BYTES = 255;

	private const MAX_DECODE_PASSES = 8;

	/**
	 * Normalize one non-empty repository-relative path.
	 *
	 * @throws InvalidRepositoryPathException When the path is unsafe or empty;
	 *                                        a \InvalidArgumentException whose message is fixed.
	 */
	public static function normalize( string $value ): string {
		if ( strlen( $value ) > self::MAX_PATH_BYTES ) {
			throw self::invalid( 'path_too_long' );
		}
		if ( 0 !== preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			throw self::invalid( 'path_control_character' );
		}
		$unicode_control = preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value );
		if ( 1 === $unicode_control ) {
			throw self::invalid( 'path_control_character' );
		}
		if ( false === $unicode_control ) {
			throw self::invalid( 'path_unsafe_character' );
		}

		$value = trim( $value );

		if ( '' === $value ) {
			throw self::invalid( 'path_empty' );
		}
		if ( str_starts_with( $value, '/' ) ) {
			throw self::invalid( 'path_absolute' );
		}
		if ( str_contains( $value, '\\' ) ) {
			throw self::invalid( 'path_backslash' );
		}
		if ( 0 !== preg_match( '/^[A-Za-z]:/', $value ) ) {
			throw self::invalid( 'path_drive_letter' );
		}

		if ( str_ends_with( $value, '/' ) ) {
			$value = substr( $value, 0, -1 );
		}

		$segments = explode( '/', $value );
		foreach ( $segments as $index => $segment ) {
			$component_failure = ArchiveSafety::component_failure( $segment );
			if ( null !== $component_failure ) {
				throw self::invalid( $component_failure );
			}

			self::assert_decoded_segment_is_safe( $segment, 0 === $index );

			if ( 0 !== preg_match( '/[:<>"|?*]/', $segment ) ) {
				throw self::invalid( 'path_unsafe_character' );
			}
		}

		return implode( '/', $segments );
	}

	private static function assert_decoded_segment_is_safe( string $segment, bool $first_segment ): void {
		$decoded = $segment;

		for ( $pass = 0; $pass < self::MAX_DECODE_PASSES; ++$pass ) {
			$next = rawurldecode( $decoded );

			if ( $next === $decoded ) {
				return;
			}

			$decoded = $next;

			if ( '.' === $decoded
				|| '..' === $decoded
				|| str_contains( $decoded, '/' )
				|| str_contains( $decoded, '\\' ) ) {
				throw self::invalid( 'path_encoded_traversal' );
			}
			if ( $first_segment && 0 !== preg_match( '/^[A-Za-z]:/', $decoded ) ) {
				throw self::invalid( 'path_encoded_drive_letter' );
			}
			if ( 0 !== preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
				throw self::invalid( 'path_encoded_control_character' );
			}
			$decoded_unicode = preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $decoded );
			if ( 1 === $decoded_unicode ) {
				throw self::invalid( 'path_encoded_control_character' );
			}
			if ( false === $decoded_unicode ) {
				throw self::invalid( 'path_unsafe_character' );
			}
		}

		if ( rawurldecode( $decoded ) !== $decoded ) {
			throw self::invalid( 'path_decode_limit' );
		}
	}

	private static function invalid( string $reason ): InvalidRepositoryPathException {
		return new InvalidRepositoryPathException( $reason );
	}
}
