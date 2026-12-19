<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;

/** Owns the security-sensitive local copy and identity checks for acquired archives. */
final class OwnedArchiveStore {

	/**
	 * Copies a verified local archive into an updater-owned private directory.
	 *
	 * @param (\Closure(string,string): void)|null $on_allocate
	 * @return array{directory:string,identity:array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int},path:string}|null
	 */
	public function copy(
		string $source,
		IdentityDescriptor $descriptor,
		?\Closure $on_allocate = null,
		?string &$failure_code = null,
		?string &$failure_reason = null,
		bool &$cleanup_failed = false,
		?string $expected_sha256 = null,
		?int $expected_size = null
	): ?array {
		$failure_code   = null;
		$failure_reason = null;
		$cleanup_failed = false;
		$facts          = $descriptor->to_array();
		$target_sha256  = self::resolve_sha256( $facts['artifact_sha256'], $expected_sha256 );
		$target_size    = self::resolve_size( $facts['artifact_size'], $expected_size );
		if ( null === $target_sha256 || null === $target_size ) {
			$failure_code   = 'archive_file_identity_mismatch';
			$failure_reason = 'archive_file_identity_mismatch';
			return null;
		}
		$before = $this->stat_identity( $source, $descriptor, $target_size );
		if ( null === $before ) {
			$failure_code   = 'archive_file_identity_mismatch';
			$failure_reason = 'archive_file_identity_mismatch';
			return null;
		}

		try {
			$suffix = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable ) {
			$failure_code   = 'acquisition_failed';
			$failure_reason = 'temp_unwritable';
			return null;
		}

		$temp_root = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		$directory = rtrim( $temp_root, '/\\' ) . DIRECTORY_SEPARATOR . 'ran-wp-release-updater-' . $suffix;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create owned private directory.
		if ( ! @mkdir( $directory, 0700 ) ) {
			$failure_code   = 'acquisition_failed';
			$failure_reason = 'temp_unwritable';
			return null;
		}
		$path = $directory . DIRECTORY_SEPARATOR . 'package.zip';
		$on_allocate?->__invoke( $path, $directory );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native read stream for verified local archive.
		$input = @fopen( $source, 'rb' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive native write stream for owned copy.
		$output = @fopen( $path, 'x+b' );
		if ( ! is_resource( $input ) || ! is_resource( $output ) ) {
			$output_failed = ! is_resource( $output );
			if ( is_resource( $input ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned native stream.
				fclose( $input );
			}
			if ( is_resource( $output ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned native stream.
				fclose( $output );
			}
			if ( ! $this->remove( $path, $directory ) ) {
				$cleanup_failed = true;
			}
			$failure_code   = 'acquisition_failed';
			$failure_reason = $output_failed ? 'temp_unwritable' : 'archive_unreadable';
			return null;
		}

		$context      = hash_init( 'sha256' );
		$size         = 0;
		$ok           = true;
		$write_failed = false;
		while ( ! feof( $input ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded read from owned native stream.
			$chunk = fread( $input, 65536 );
			if ( ! is_string( $chunk ) || ( '' === $chunk && ! feof( $input ) ) || strlen( $chunk ) > $target_size - $size ) {
				$ok = false;
				break;
			}
			$length = strlen( $chunk );
			for ( $written = 0; $written < $length; ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Bounded write loop to owned native stream.
				$result = fwrite( $output, substr( $chunk, $written ) );
				if ( ! is_int( $result ) || 0 === $result ) {
					$ok           = false;
					$write_failed = true;
					break 2;
				}
				$written += $result;
			}
			$size += $length;
			hash_update( $context, $chunk );
		}
		fflush( $output );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned native stream.
		fclose( $input );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close owned native stream.
		fclose( $output );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort 0600 on owned copy.
		@chmod( $path, 0600 );
		$after = $this->stat_identity( $source, $descriptor, $target_size );
		$copy  = $this->stat_identity( $path, $descriptor, $target_size );
		if (
			! $ok
			|| $size !== $target_size
			|| ! hash_equals( $target_sha256, hash_final( $context ) )
			|| ! is_array( $after )
			|| $after !== $before
			|| null === $copy
		) {
			if ( ! $this->remove( $path, $directory ) ) {
				$cleanup_failed = true;
			}
			$failure_code   = ! $ok || null === $copy ? 'acquisition_failed' : 'archive_file_identity_mismatch';
			$failure_reason = $write_failed || ( $ok && null === $copy )
				? 'temp_unwritable'
				: ( ! $ok ? 'archive_unreadable' : 'archive_file_identity_mismatch' );
			return null;
		}

		return array(
			'directory' => $directory,
			'identity'  => $copy,
			'path'      => $path,
		);
	}

	/**
	 * Removes the owned archive copy and its private directory, returning false if any removal fails or leaves state behind.
	 *
	 * @phpstan-impure
	 */
	public function remove( ?string $path, ?string $directory ): bool {
		$ok = true;
		if ( is_string( $path ) && is_string( $directory ) && hash_equals( $directory . DIRECTORY_SEPARATOR . 'package.zip', $path ) ) {
			clearstatcache( true, $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Inspect exact cleanup entry type.
			$entry = @lstat( $path );
			if ( is_array( $entry ) ) {
				if ( 0040000 === ( $entry['mode'] & 0170000 ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove owned path natively.
					if ( ! @rmdir( $path ) ) {
						$ok = false;
					}
				} else {
					if ( 0100000 === ( $entry['mode'] & 0170000 ) ) {
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode before unlink on Windows.
						@chmod( $path, 0600 );
					}
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove owned archive copy natively.
					if ( ! @unlink( $path ) ) {
						$ok = false;
					}
				}
			}
		}
		if ( is_string( $directory ) ) {
			clearstatcache( true, $directory );
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove owned private directory natively.
				if ( ! @rmdir( $directory ) ) {
					$ok = false;
				}
			} elseif ( file_exists( $directory ) || is_link( $directory ) ) {
				$ok = false;
			}
		}
		if ( is_string( $path ) ) {
			clearstatcache( true, $path );
			if ( file_exists( $path ) || is_link( $path ) ) {
				$ok = false;
			}
		}
		if ( is_string( $directory ) ) {
			clearstatcache( true, $directory );
			if ( file_exists( $directory ) || is_link( $directory ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * @phpstan-impure
	 * @return array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int}|null
	 */
	public function stat_identity( string $path, IdentityDescriptor $descriptor, ?int $expected_size = null ): ?array {
		$facts       = $descriptor->to_array();
		$target_size = self::resolve_size( $facts['artifact_size'], $expected_size );
		$stat        = RegularFileStat::read( $path );
		if ( null === $target_size || null === $stat || $stat['size'] !== $target_size ) {
			return null;
		}

		return array(
			'dev'   => $stat['dev'],
			'ino'   => $stat['ino'],
			'mode'  => $stat['mode'],
			'mtime' => $stat['mtime'],
			'ctime' => $stat['ctime'],
			'size'  => $stat['size'],
		);
	}

	/**
	 * @phpstan-impure
	 * @param array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int} $identity
	 */
	public function same_stat_identity( string $path, IdentityDescriptor $descriptor, array $identity, ?int $expected_size = null ): bool {
		$current = $this->stat_identity( $path, $descriptor, $expected_size );
		return is_array( $current ) && $current === $identity;
	}

	/**
	 * @phpstan-impure
	 * @param array{dev:int,ino:int,mode:int,mtime:int,ctime:int,size:int} $identity
	 */
	public function verify_digest_and_stat( string $path, IdentityDescriptor $descriptor, array $identity, ?string $expected_sha256 = null, ?int $expected_size = null ): bool {
		$facts         = $descriptor->to_array();
		$target_sha256 = self::resolve_sha256( $facts['artifact_sha256'], $expected_sha256 );
		$target_size   = self::resolve_size( $facts['artifact_size'], $expected_size );
		if ( null === $target_sha256 || null === $target_size || ! $this->same_stat_identity( $path, $descriptor, $identity, $target_size ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify owned archive digest before extraction.
		$hash = @hash_file( 'sha256', $path );
		return is_string( $hash )
			&& hash_equals( $target_sha256, $hash )
			&& $this->same_stat_identity( $path, $descriptor, $identity, $target_size );
	}

	private static function resolve_sha256( ?string $descriptor_sha256, ?string $expected_sha256 ): ?string {
		if ( null !== $expected_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $expected_sha256 ) ) {
			return null;
		}
		if ( null !== $descriptor_sha256 ) {
			return null === $expected_sha256 || hash_equals( $descriptor_sha256, $expected_sha256 ) ? $descriptor_sha256 : null;
		}
		return $expected_sha256;
	}

	private static function resolve_size( ?int $descriptor_size, ?int $expected_size ): ?int {
		if ( null !== $expected_size && $expected_size < 1 ) {
			return null;
		}
		if ( null !== $descriptor_size ) {
			return null === $expected_size || $descriptor_size === $expected_size ? $descriptor_size : null;
		}
		return $expected_size;
	}
}
