<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive;
use RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchiveException;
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

	private ?\Closure $on_discard_attempted = null;

	/** @var array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} */
	private array $identity;

	/** @param array<string, int> $identity */
	public function __construct(
		private string $path,
		private string $sha256 = '',
		array $identity = array(),
		?callable $liveness_guard = null,
		?callable $on_discard_attempted = null
	) {
		$this->liveness_guard       = null === $liveness_guard ? null : \Closure::fromCallable( $liveness_guard );
		$this->on_discard_attempted = null === $on_discard_attempted ? null : \Closure::fromCallable( $on_discard_attempted );
		$observed                   = TemporaryArchive::read_stat( $this->path );
		if (
			1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $this->sha256 )
			|| null === $observed
			|| $observed !== $identity
			|| $observed['size'] < 1
		) {
			throw new \InvalidArgumentException( 'The temporary archive is invalid.' );
		}
		$this->identity    = $observed;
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
	 * Copies verified bytes exclusively (`0600`) to a new destination path and re-verifies SHA-256.
	 *
	 * @throws \InvalidArgumentException Invalid destination path or stream wrapper.
	 * @throws RuntimeException          Copy, digest, or custody guard failure.
	 */
	public function copy_to( string $destination ): void {
		/** @var array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null $created_stat */
		$created_stat = null;
		try {
			$this->inspect(
				function ( string $path ) use ( $destination, &$created_stat ): void {
					$expected_size = $this->identity['size'];
					try {
						$created_stat = TemporaryArchive::copy_to(
							$path,
							$destination,
							$expected_size,
							$this->sha256,
							$expected_size,
							$this->identity
						);
					} catch ( \InvalidArgumentException $error ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal validation message; never rendered as HTML.
						throw new \InvalidArgumentException( 'The copy destination path is invalid.', 0, $error );
					} catch ( TemporaryArchiveException $error ) {
						$message = match ( $error->reason() ) {
							'copy_failed'                                                 => 'Unable to create artifact copy.',
							'read_failed'                                                 => 'Unable to open verified artifact.',
							'archive_size_mismatch', 'archive_size_exceeded', 'archive_empty' => 'Artifact copy size did not match verified size.',
							'digest_mismatch'                                             => 'Artifact copy did not preserve the verified digest.',
							default                                                       => 'Unable to verify created artifact copy.',
						};
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody message; never rendered as HTML.
						throw new RuntimeException( $message, 0, $error );
					}
				}
			);
		} catch ( \Throwable $failure ) {
			if ( null !== $created_stat ) {
				TemporaryArchive::delete_owned( $destination, $created_stat, $this->sha256 );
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
		$callback                = $this->on_discard_attempted;
		if ( null !== $callback ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning handler restored in finally.
			set_error_handler( static fn (): bool => true );
			try {
				$callback();
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Cleanup callbacks must not mask discard().
			} finally {
				restore_error_handler();
			}
		}
		$this->discarded = $this->is_unchanged()
			? TemporaryArchive::delete_owned( $this->path, $this->identity, $this->sha256 )
			: TemporaryArchive::is_absent( $this->path );
		return $this->discarded;
	}

	private function assert_available(): void {
		if ( $this->discard_attempted || ! $this->is_unchanged() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integer error code.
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integer error code.
			throw new RuntimeException( 'The selected runtime is unavailable.', self::ERROR_RUNTIME_UNAVAILABLE );
		}
	}

	private static function busy_exception(): RuntimeException {
		return new RuntimeException( 'The temporary archive is busy.', self::ERROR_BUSY );
	}

	private function is_unchanged(): bool {
		$identity = TemporaryArchive::read_stat( $this->path );
		return null !== $identity && $identity === $this->identity;
	}
}
