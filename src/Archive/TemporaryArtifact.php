<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RuntimeException;

/** A verified temporary archive whose cleanup remains with this object. */
final class TemporaryArtifact {

	public const ERROR_UNAVAILABLE         = 1001;
	public const ERROR_RUNTIME_UNAVAILABLE = 1002;
	public const ERROR_BUSY                = 1003;

	private bool $constructed = false;

	private bool $discard_attempted = false;

	private bool $discarded = false;

	private bool $busy = false;

	private readonly ?\Closure $liveness_guard;

	/** @param array<string, int> $identity */
	public function __construct(
		private string $path,
		private string $sha256,
		private array $identity,
		?callable $liveness_guard = null
	) {
		$this->liveness_guard = null === $liveness_guard ? null : \Closure::fromCallable( $liveness_guard );
		if (
			1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $this->sha256 )
			|| ! isset( $this->identity['size'] )
			|| $this->identity['size'] < 1
			|| ! $this->is_unchanged()
		) {
			throw new \InvalidArgumentException( 'The temporary archive is invalid.' );
		}
		$this->constructed = true;
	}

	/** Returns the observed SHA-256 hex digest computed by the updater on disk. */
	public function sha256(): string {
		return $this->sha256;
	}

	/** Returns the observed byte size verified by the updater on disk. */
	public function size(): int {
		return $this->identity['size'];
	}

	public function __destruct() {
		if ( $this->constructed && ! $this->busy ) {
			$this->discard();
		}
	}

	/** Temporary artifacts cannot be cloned. */
	private function __clone() {}

	/** @throws \LogicException Always: temporary artifacts cannot be serialized. */
	public function __serialize(): array {
		throw new \LogicException( 'Temporary artifacts cannot be serialized.' );
	}

	/** @param array<string, mixed> $data @throws \LogicException Always: temporary artifacts cannot be unserialized. */
	public function __unserialize( array $data ): void {
		throw new \LogicException( 'Temporary artifacts cannot be unserialized.' );
	}

	/** Inspect the exact bytes without transferring cleanup ownership. */
	public function inspect( callable $inspector ): mixed {
		if ( $this->busy ) {
			throw self::busy_exception();
		}
		$this->assert_available();
		$this->assert_runtime_live();

		$this->busy = true;
		try {
			$result = $inspector( $this->path );
		} finally {
			$this->busy = false;
		}

		$this->assert_available();
		$this->assert_runtime_live();

		return $result;
	}

	/**
	 * Copy the verified bytes to a new caller-owned destination path and verify the written SHA-256 digest.
	 *
	 * Rejects stream wrappers, existing paths, and symlinks (including dangling symlinks), creates
	 * the destination exclusively with `0600` permissions on POSIX, verifies exact size and digest
	 * through the open handle, and removes the destination on failure only if its file identity still
	 * matches the file created by this call.
	 *
	 * @throws \InvalidArgumentException When the destination path is empty, contains a NUL byte, or uses a stream wrapper scheme.
	 * @throws RuntimeException          When the copy, digest check, or an artifact custody guard fails.
	 */
	public function copy_to( string $destination ): void {
		if (
			'' === trim( $destination )
			|| str_contains( $destination, "\0" )
			|| 0 !== preg_match( '/\A(?:[[:alnum:]+.-]{2,}:\/\/|data:)/i', $destination )
		) {
			throw new \InvalidArgumentException( 'The copy destination path is invalid.' );
		}
		/** @var array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $created_identity */
		$created_identity = null;
		try {
			$this->inspect(
				function ( string $path ) use ( $destination, &$created_identity ): void {
					$expected_size = $this->identity['size'];
					clearstatcache( true, $destination );
					if ( false !== self::run_silently( static fn (): array|false => lstat( $destination ) ) ) {
						throw new RuntimeException( 'Unable to create artifact copy.' );
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the verified owned artifact read-only inside a scoped warning handler without requiring WordPress filesystem globals.
					$input = self::run_silently( static fn () => fopen( $path, 'rb' ) );
					if ( ! is_resource( $input ) ) {
						throw new RuntimeException( 'Unable to open verified artifact.' );
					}
					$output = false;
					try {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Create the caller destination exclusively with x+b so an existing file is never overwritten and hashing reads the open handle.
						$output = self::run_silently( static fn () => fopen( $destination, 'x+b' ) );
						if ( ! is_resource( $output ) ) {
							throw new RuntimeException( 'Unable to create artifact copy.' );
						}
						$handle_stat = self::run_silently( static fn (): array|false => fstat( $output ) );
						$path_stat   = FileCustody::identity( $destination );
						if (
							! is_array( $handle_stat )
							|| null === $path_stat
							|| 0100000 !== ( (int) $handle_stat['mode'] & 0170000 )
							|| (int) $handle_stat['dev'] !== $path_stat['dev']
							|| (int) $handle_stat['ino'] !== $path_stat['ino']
						) {
							throw new RuntimeException( 'Unable to verify created artifact copy.' );
						}
						$created_identity = $path_stat;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten destination copy permissions before writing private archive bytes, tolerating Windows/ACL hosts.
						self::run_silently( static fn (): bool => chmod( $destination, 0600 ) );
						$tightened_stat = FileCustody::identity( $destination );
						if (
							null === $tightened_stat
							|| $tightened_stat['dev'] !== $created_identity['dev']
							|| $tightened_stat['ino'] !== $created_identity['ino']
						) {
							throw new RuntimeException( 'Unable to verify created artifact copy.' );
						}
						$created_identity = $tightened_stat;

						$copied  = self::run_silently( static fn (): int|false => stream_copy_to_stream( $input, $output, $expected_size + 1 ) );
						$flushed = self::run_silently( static fn (): bool => fflush( $output ) );
						if ( $expected_size !== $copied || true !== $flushed ) {
							throw new RuntimeException( 'Artifact copy size did not match verified size.' );
						}
						if ( true !== self::run_silently( static fn (): bool => rewind( $output ) ) ) {
							throw new RuntimeException( 'Unable to verify artifact copy digest.' );
						}
						$hash_context  = hash_init( 'sha256' );
						$hashed_bytes  = self::run_silently( static fn (): int => hash_update_stream( $hash_context, $output, $expected_size + 1 ) );
						$actual_sha256 = hash_final( $hash_context );
						if ( $expected_size !== $hashed_bytes || ! hash_equals( $this->sha256, $actual_sha256 ) ) {
							throw new RuntimeException( 'Artifact copy did not preserve the verified digest.' );
						}

						$closed = self::run_silently(
							static function () use ( &$output ): bool {
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close and verify the destination stream explicitly before completing the copy.
								$result = is_resource( $output ) ? fclose( $output ) : false;
								$output = false;
								return $result;
							}
						);
						if ( true !== $closed ) {
							throw new RuntimeException( 'Unable to finalize artifact copy.' );
						}
						$final_stat = FileCustody::identity( $destination );
						if (
							null === $final_stat
							|| $final_stat['dev'] !== $created_identity['dev']
							|| $final_stat['ino'] !== $created_identity['ino']
						) {
							throw new RuntimeException( 'Unable to verify created artifact copy.' );
						}
						$created_identity = $final_stat;
					} finally {
						if ( is_resource( $output ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release destination stream deterministically on failure.
							self::run_silently( static fn (): bool => fclose( $output ) );
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release input stream deterministically.
						self::run_silently( static fn (): bool => fclose( $input ) );
					}
				}
			);
		} catch ( \Throwable $failure ) {
			if ( null !== $created_identity ) {
				$current = FileCustody::identity( $destination );
				if (
					null !== $current
					&& $current['dev'] === $created_identity['dev']
					&& $current['ino'] === $created_identity['ino']
					&& ( 0 !== $created_identity['ino'] || $current === $created_identity )
				) {
					FileCustody::delete( $destination );
				}
			}
			throw $failure;
		}
	}

	/**
	 * Run a local filesystem operation under a scoped warning handler so host error handlers never leak warnings.
	 *
	 * @template T
	 * @param \Closure(): T $operation
	 * @return T|false
	 */
	private static function run_silently( \Closure $operation ): mixed {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped handler restored in finally keeps native filesystem warnings from host handlers.
		set_error_handler( static fn (): bool => true );
		try {
			return $operation();
		} catch ( \Throwable ) {
			return false;
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Delete only the exact unchanged file while this object owns it.
	 *
	 * A retry can observe changed filesystem state and return a different result.
	 *
	 * @phpstan-impure
	 */
	public function discard(): bool {
		if ( $this->busy ) {
			throw self::busy_exception();
		}
		if ( $this->discarded ) {
			return true;
		}

		// Cleanup never throws, and a changed or foreign entry is left alone.
		$this->discard_attempted = true;
		$this->discarded         = $this->is_unchanged() ? FileCustody::delete( $this->path ) : FileCustody::absent( $this->path );
		return $this->discarded;
	}

	private function assert_available(): void {
		if ( $this->discard_attempted || ! $this->is_unchanged() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Named integer guard code constant is internal failure data, not HTML output.
			throw new RuntimeException( 'The temporary archive is unavailable.', self::ERROR_UNAVAILABLE );
		}
	}

	private function assert_runtime_live(): void {
		if ( null === $this->liveness_guard ) {
			return;
		}

		try {
			$revocation = ( $this->liveness_guard )();
		} catch ( \Throwable ) {
			$revocation = true;
		}
		if ( null !== $revocation ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Named integer guard code constant is internal failure data, not HTML output.
			throw new RuntimeException( 'The selected runtime is unavailable.', self::ERROR_RUNTIME_UNAVAILABLE );
		}
	}

	private static function busy_exception(): RuntimeException {
		return new RuntimeException( 'The temporary archive is busy.', self::ERROR_BUSY );
	}

	private function is_unchanged(): bool {
		$identity = self::file_identity( $this->path );
		return null !== $identity && $identity === $this->identity;
	}

	/** @return array<string, int>|null */
	private static function file_identity( string $path ): ?array {
		return FileCustody::identity( $path );
	}
}
