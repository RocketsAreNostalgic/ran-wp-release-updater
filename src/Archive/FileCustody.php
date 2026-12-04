<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;

/**
 * @internal Never-throwing observations and deletion for owned temporary files.
 *
 * Every probe runs under a scoped error handler, so a host handler that ignores
 * @-suppression never sees the warnings, and an open_basedir restriction makes
 * the observation inconclusive rather than absent.
 */
final class FileCustody {

	/**
	 * @phpstan-impure
	 * @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null
	 */
	public static function identity( string $path ): ?array {
		$observed = self::probe( static fn (): ?array => RegularFileStat::read( $path ) );
		return $observed['restricted'] || ! is_array( $observed['value'] ) ? null : $observed['value'];
	}

	/**
	 * One deletion attempt: a successful unlink() is positive evidence on its own,
	 * because Windows grants deletion and directory listing separately.
	 *
	 * @phpstan-impure
	 */
	public static function delete( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the caller-verified owned file; the scoped probe contains its warnings.
		$observed = self::probe( static fn (): bool => unlink( $path ) );
		return ( true === $observed['value'] && ! $observed['restricted'] ) || self::absent( $path );
	}

	/**
	 * True only with positive evidence that no entry exists at the path.
	 *
	 * @phpstan-impure
	 */
	public static function absent( string $path ): bool {
		$windows = 'Windows' === PHP_OS_FAMILY;
		return self::absent_for( $path, $windows );
	}

	/**
	 * An inaccessible or restricted parent hides an entry from every stat probe,
	 * so absence also needs a traversable parent (POSIX: a failed lookup there
	 * cannot be a permission denial) or a listing without the name (Windows,
	 * compared case-insensitively).
	 *
	 * @phpstan-impure
	 */
	private static function absent_for( string $path, bool $windows ): bool {
		$parent   = dirname( $path );
		$observed = self::probe(
			static function () use ( $path, $parent, $windows ): bool {
				clearstatcache( true, $path );
				clearstatcache( true, $parent );
				if ( false !== lstat( $path ) || file_exists( $path ) || is_link( $path ) || ! is_dir( $parent ) ) {
					return false;
				}
				if ( ! $windows ) {
					return is_executable( $parent );
				}
				$entries = scandir( $parent );
				if ( ! is_array( $entries ) ) {
					return false;
				}
				foreach ( $entries as $entry ) {
					if ( 0 === strcasecmp( $entry, basename( $path ) ) ) {
						return false;
					}
				}
				return true;
			}
		);
		return true === $observed['value'] && ! $observed['restricted'];
	}

	/**
	 * @template T
	 * @param \Closure(): T $operation
	 * @return array{value:T|null,restricted:bool}
	 */
	private static function probe( \Closure $operation ): array {
		$restricted = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- A scoped handler, restored in finally, keeps probe warnings from host handlers and detects open_basedir restrictions.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$restricted ): bool {
				if ( 0 !== ( $severity & ( E_WARNING | E_NOTICE ) ) && str_contains( $message, 'open_basedir' ) ) {
					$restricted = true;
				}
				return true;
			}
		);
		try {
			$value = $operation();
		} catch ( \Throwable ) {
			$value = null;
		} finally {
			restore_error_handler();
		}
		return array(
			'value'      => $value,
			'restricted' => $restricted,
		);
	}
}
