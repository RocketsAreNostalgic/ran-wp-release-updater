<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * A temporary archive lifecycle step failed.
 *
 * The message is fixed per reason and never contains a path, digest or archive
 * text. reason() is one of the closed REASONS identifiers chosen by this
 * package, so it is safe to log, display or map without escaping.
 */
final class TemporaryArchiveException extends RuntimeException {

	public const REASONS = array(
		'allocation_failed',
		'archive_identity_changed',
		'archive_empty',
		'archive_size_exceeded',
		'archive_size_mismatch',
		'read_failed',
		'copy_failed',
		'digest_mismatch',
		'cleanup_failed',
	);

	private const MESSAGES = array(
		'allocation_failed'        => 'A fresh temporary archive file could not be allocated.',
		'archive_identity_changed' => 'The temporary archive changed or became unavailable.',
		'archive_empty'            => 'The acquired archive file is empty.',
		'archive_size_exceeded'    => 'The acquired archive exceeds the maximum size.',
		'archive_size_mismatch'    => 'The acquired archive size does not match the expected size.',
		'read_failed'              => 'The temporary archive could not be read.',
		'copy_failed'              => 'The temporary archive could not be copied to the destination.',
		'digest_mismatch'          => 'The acquired archive digest does not match the expected digest.',
		'cleanup_failed'           => 'The temporary archive could not be removed.',
	);

	/**
	 * Construct a fixed-message temporary archive failure with a closed reason.
	 *
	 * @param string         $reason   One of REASONS.
	 * @param Throwable|null $previous Optional underlying failure.
	 * @throws InvalidArgumentException When the reason is outside REASONS.
	 */
	public function __construct( private readonly string $reason, ?Throwable $previous = null ) {
		if ( ! isset( self::MESSAGES[ $reason ] ) ) {
			throw new InvalidArgumentException( 'The temporary archive failure reason is not recognised.' );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message per closed reason carries no archive or path data; previous preserves an internal failure chain.
		parent::__construct( self::MESSAGES[ $reason ], 0, $previous );
	}

	/** @return string One of REASONS. */
	public function reason(): string {
		return $this->reason;
	}
}
