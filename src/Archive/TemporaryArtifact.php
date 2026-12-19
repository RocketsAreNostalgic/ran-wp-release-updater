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
	 * Refuses to overwrite an existing file or symlink (`xb`), verifies exact size and digest,
	 * and removes the created destination if any step or custody guard fails.
	 *
	 * @throws \InvalidArgumentException When the destination path is empty or contains a NUL byte.
	 * @throws RuntimeException          When the copy, digest check, or an artifact custody guard fails.
	 */
	public function copy_to( string $destination ): void {
		if ( '' === trim( $destination ) || str_contains( $destination, "\0" ) ) {
			throw new \InvalidArgumentException( 'The copy destination path is invalid.' );
		}
		$created = false;
		try {
			$this->inspect(
				function ( string $path ) use ( $destination, &$created ): void {
					$expected_size = $this->identity['size'];
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the verified owned artifact read-only without requiring WordPress filesystem globals.
					$input = @fopen( $path, 'rb' );
					if ( false === $input ) {
						throw new RuntimeException( 'Unable to open verified artifact.' );
					}
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Create the caller destination exclusively with xb so an existing file or symlink is never overwritten.
					$output = @fopen( $destination, 'xb' );
					if ( false === $output ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the opened input stream before failing closed.
						fclose( $input );
						throw new RuntimeException( 'Unable to create artifact copy.' );
					}
					$created = true;
					try {
						$copied = stream_copy_to_stream( $input, $output, $expected_size + 1 );
						if ( $expected_size !== $copied || ! fflush( $output ) ) {
							throw new RuntimeException( 'Artifact copy size did not match verified size.' );
						}
					} finally {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release both native file streams deterministically.
						fclose( $input );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release both native file streams deterministically.
						fclose( $output );
					}
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Suppress native warning if the created copy vanished or became unreadable; failure throws below.
					$actual_sha256 = @hash_file( 'sha256', $destination );
					if ( ! is_string( $actual_sha256 ) || ! hash_equals( $this->sha256, $actual_sha256 ) ) {
						throw new RuntimeException( 'Artifact copy did not preserve the verified digest.' );
					}
				}
			);
		} catch ( \Throwable $failure ) {
			if ( $created ) {
				FileCustody::delete( $destination );
			}
			throw $failure;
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
