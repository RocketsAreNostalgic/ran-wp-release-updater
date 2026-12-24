<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * A WordPress updater lock operation failed.
 *
 * The message is fixed per closed reason and never contains a table name,
 * token, or database error text. reason() returns one of REASONS;
 * is_ambiguous() identifies storage failures whose on-disk/database state
 * cannot be assumed clean.
 */
final class WordPressUpdaterLockException extends RuntimeException {

	public const REASONS = array(
		'lock_held',
		'lock_token_invalid',
		'core_lock_held',
		'core_lock_invalid',
		'lock_stale_release_failed',
		'lock_stale_reinsert_failed',
		'lock_storage',
	);

	private const MESSAGES = array(
		'lock_held'                  => 'WordPress updater is already running.',
		'lock_token_invalid'         => 'WordPress updater lock value is invalid.',
		'core_lock_held'             => 'WordPress Core update is already running.',
		'core_lock_invalid'          => 'WordPress Core update lock value is invalid.',
		'lock_stale_release_failed'  => 'WordPress updater is already running.',
		'lock_stale_reinsert_failed' => 'WordPress updater is already running.',
		'lock_storage'               => 'WordPress updater database is unavailable.',
	);

	/**
	 * Construct a fixed-message lock failure with a closed reason.
	 *
	 * @param string         $reason   One of REASONS.
	 * @param Throwable|null $previous Optional underlying failure.
	 * @throws InvalidArgumentException When the reason is outside REASONS.
	 */
	public function __construct( private readonly string $reason, ?Throwable $previous = null ) {
		if ( ! isset( self::MESSAGES[ $reason ] ) ) {
			throw new InvalidArgumentException( 'The updater lock failure reason is not recognised.' );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed message per closed reason carries no token, table, or database error data.
		parent::__construct( self::MESSAGES[ $reason ], 0, $previous );
	}

	/** @return string One of REASONS. */
	public function reason(): string {
		return $this->reason;
	}

	/** Return true when storage state could not be verified and callers must treat the outcome as ambiguous. */
	public function is_ambiguous(): bool {
		return 'lock_storage' === $this->reason;
	}
}
