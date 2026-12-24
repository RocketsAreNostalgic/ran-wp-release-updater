<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

/** Detect direct, symlinked, and ancestor version-control working-copy targets. */
final class TargetWorkingCopy {

	/** Direct version-control directory or pointer markers checked on local folders. */
	public const MARKERS = array( '.git', '.svn', '.hg', '.bzr' );

	/** Closed refusal reasons returned by target_refusal(). */
	public const TARGET_REFUSALS = array(
		'target_symlink',
		'target_working_copy',
		'parent_vcs_checkout',
	);

	/**
	 * Report whether a local target folder directly contains a VCS marker.
	 *
	 * Empty paths, paths containing NUL bytes, and stream-wrapper URIs return
	 * false before any filesystem stat call.
	 *
	 * @phpstan-impure
	 */
	public static function is_working_copy( string $folder ): bool {
		if ( ! self::is_safe_local_path( $folder ) ) {
			return false;
		}
		$base = rtrim( $folder, '/\\' );
		foreach ( self::MARKERS as $marker ) {
			$path = $base . DIRECTORY_SEPARATOR . $marker;
			clearstatcache( true, $path );
			if ( file_exists( $path ) || is_link( $path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Report whether the target folder path itself is a symbolic link.
	 *
	 * Strips trailing directory separators and trailing "/." segments before calling
	 * is_link() so symlinked directories are not dereferenced. Empty paths, NUL bytes,
	 * and stream-wrapper URIs return false without touching the filesystem.
	 *
	 * @phpstan-impure
	 */
	public static function is_symlinked_target( string $folder ): bool {
		if ( ! self::is_safe_local_path( $folder ) ) {
			return false;
		}
		$trimmed = self::trim_trailing_separators( $folder );
		return self::run_quietly(
			static function () use ( $trimmed ): bool {
				clearstatcache( true, $trimmed );
				return is_link( $trimmed );
			}
		);
	}

	/**
	 * Report whether any logical or resolved ancestor directory above $folder is a VCS working copy.
	 *
	 * Checks ancestors of $folder, ancestors of realpath($folder), resolved symlinked ancestors,
	 * and any optional $extra_roots (such as ABSPATH) plus their ancestors. Never checks direct
	 * markers inside $folder or realpath($folder) itself.
	 *
	 * @param list<string> $extra_roots Additional local ancestor roots (for example ABSPATH) to inspect.
	 * @phpstan-impure
	 */
	public static function has_ancestor_working_copy( string $folder, array $extra_roots = array() ): bool {
		if ( ! self::is_safe_local_path( $folder ) ) {
			return false;
		}
		clearstatcache( true );
		$trimmed     = self::trim_trailing_separators( $folder );
		$real_target = self::resolve_realpath( $trimmed );
		$queue       = array();

		$parent = dirname( $trimmed );
		if ( '' !== $parent && $parent !== $trimmed ) {
			$queue[] = $parent;
		}
		if ( null !== $real_target ) {
			$real_parent = dirname( $real_target );
			if ( '' !== $real_parent && $real_parent !== $real_target && $real_parent !== $trimmed ) {
				$queue[] = $real_parent;
			}
		}
		foreach ( $extra_roots as $extra ) {
			if ( ! self::is_safe_local_path( $extra ) ) {
				continue;
			}
			$extra_trimmed = self::trim_trailing_separators( $extra );
			if ( '' !== $extra_trimmed ) {
				$queue[] = $extra_trimmed;
			}
		}

		$visited = array();
		while ( array() !== $queue ) {
			$current = array_pop( $queue );
			if ( '' === $current || isset( $visited[ $current ] ) ) {
				continue;
			}
			$visited[ $current ] = true;
			$resolved            = self::resolve_realpath( $current );
			$is_target_self      = $current === $trimmed
				|| ( null !== $real_target && ( $current === $real_target || $resolved === $real_target ) );
			if ( ! $is_target_self && self::run_quietly( static fn (): bool => self::is_working_copy( $current ) ) ) {
				return true;
			}
			if ( null !== $resolved && $resolved !== $current && ! isset( $visited[ $resolved ] ) ) {
				$queue[] = $resolved;
			}
			$next = dirname( $current );
			if ( '' !== $next && $next !== $current && ! isset( $visited[ $next ] ) ) {
				$queue[] = $next;
			}
		}

		return false;
	}

	/**
	 * Evaluate a target folder against the shared symlink, direct working-copy, and ancestor VCS guards.
	 *
	 * Returns null when none of these guards refuse the path (empty, NUL-containing, or
	 * stream-wrapper paths return null without touching the filesystem), or one of TARGET_REFUSALS:
	 * - 'target_symlink' when $folder itself is a symlink (always refused)
	 * - 'target_working_copy' when $folder directly contains a VCS marker (always refused)
	 * - 'parent_vcs_checkout' when !$allow_parent_vcs_checkout and an ancestor is a working copy
	 *
	 * @param list<string> $extra_ancestor_roots Optional extra ancestor roots (for example ABSPATH).
	 * @phpstan-impure
	 */
	public static function target_refusal(
		string $folder,
		bool $allow_parent_vcs_checkout = false,
		array $extra_ancestor_roots = array()
	): ?string {
		if ( self::is_symlinked_target( $folder ) ) {
			return 'target_symlink';
		}
		if ( self::is_working_copy( $folder ) ) {
			return 'target_working_copy';
		}
		if ( ! $allow_parent_vcs_checkout && self::has_ancestor_working_copy( $folder, $extra_ancestor_roots ) ) {
			return 'parent_vcs_checkout';
		}

		return null;
	}

	private static function is_safe_local_path( string $path ): bool {
		return '' !== $path
			&& ! str_contains( $path, "\0" )
			&& 0 === preg_match( '/\A(?:[[:alnum:]+.-]{2,}:\/\/|data:)/i', $path );
	}

	private static function trim_trailing_separators( string $path ): string {
		$trimmed = $path;
		while ( true ) {
			$next = rtrim( $trimmed, '/\\' );
			if ( '' === $next ) {
				return '' === $trimmed ? '' : $trimmed[0];
			}
			if ( 1 === preg_match( '/\A[A-Za-z]:\z/', $next ) && strlen( $trimmed ) > 2 ) {
				return $next . $trimmed[2];
			}
			if ( str_ends_with( $next, '/.' ) || str_ends_with( $next, '\\.' ) ) {
				$trimmed = substr( $next, 0, -1 );
				continue;
			}
			return $next;
		}
	}

	private static function resolve_realpath( string $path ): ?string {
		$resolved = self::run_quietly( static fn (): string|false => realpath( $path ) );
		return is_string( $resolved ) && '' !== $resolved ? self::trim_trailing_separators( $resolved ) : null;
	}

	/**
	 * Suppress expected open_basedir or stat warnings even when a host error handler ignores @.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private static function run_quietly( callable $operation ): mixed {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning containment for ancestor stat/realpath probes above open_basedir; restored in finally.
		set_error_handler( static fn (): bool => true );
		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}
}
