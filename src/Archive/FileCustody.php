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

	/** @var 'disk_full'|'permission_denied'|'io_error'|null */
	private static ?string $last_error_category = null;

	/**
	 * Returns the non-sensitive OS failure category recorded by the last custody probe, if any.
	 *
	 * @return 'disk_full'|'permission_denied'|'io_error'|null
	 */
	public static function last_error_category(): ?string {
		return self::$last_error_category;
	}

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete verified owned file under scoped handler.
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
		$restricted                = false;
		self::$last_error_category = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped probe handler restored in finally.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$restricted ): bool {
				if ( 0 !== ( $severity & ( E_WARNING | E_NOTICE | E_USER_WARNING ) ) ) {
					if ( str_contains( $message, 'open_basedir' ) ) {
						$restricted = true;
						return true;
					}
					if ( 1 === preg_match( '/no space left|disk quota/i', $message ) ) {
						self::$last_error_category = 'disk_full';
					} elseif ( 1 === preg_match( '/permission denied|operation not permitted/i', $message ) ) {
						self::$last_error_category = 'permission_denied';
					} elseif ( 1 === preg_match( '/input\/output error|i\/o error/i', $message ) ) {
						self::$last_error_category = 'io_error';
					}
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
