<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Dependency\WordPressUpdaterLock as SharedUpdaterLock;
use RAN\WPReleaseUpdater\V1\Dependency\WordPressUpdaterLockException;

/**
 * Coordinates release-update mutations on WordPress Core's auto_updater.lock contract.
 *
 * Delegates single-run CAS acquisition, core_updater.lock guarding, and multisite scope
 * pinning to the synced shared WordPressUpdaterLock primitive while layering standalone
 * multi-item bulk refcounting on top.
 */
final class WordPressUpdaterLock {

	public const OPTION_NAME      = SharedUpdaterLock::OPTION_NAME;
	public const CORE_OPTION_NAME = SharedUpdaterLock::CORE_OPTION_NAME;
	public const STALE_SECONDS    = SharedUpdaterLock::TIMEOUT;

	private const MULTI_RUN_GLOBAL_KEY = 'ran_wp_release_updater_multi_run_locks_v1';

	private SharedUpdaterLock $inner;
	private ?string $last_failure_reason = null;

	public function __construct(
		private object $wpdb,
		?callable $clock = null
	) {
		$this->inner = new SharedUpdaterLock( $wpdb, $clock );
	}

	/** Returns the closed reason from the most recent failed lock operation, or null if none failed. */
	public function last_failure_reason(): ?string {
		return $this->last_failure_reason;
	}

	/**
	 * Parses the integer timestamp prefix from a WordPress Core integer lock
	 * or a 27-digit fractional RAN lock token.
	 */
	public static function parse_timestamp( string $token ): ?int {
		return SharedUpdaterLock::token_timestamp( $token );
	}

	/** Atomically acquires auto_updater.lock, refusing active Core upgrades and reclaiming only expired valid rows. */
	public function acquire(): ?string {
		return $this->run_lock_call( fn (): string => $this->inner->acquire(), null );
	}

	/** Acquires or reuses the verified process-local lock for standalone multi-item bulk upgrades. */
	public function acquire_multi_run(): ?string {
		$this->last_failure_reason = null;
		$locks                     = self::multi_run_map();
		if ( isset( $locks[ $this->wpdb ] ) ) {
			$entry = self::valid_multi_run_entry( $locks[ $this->wpdb ] );
			if ( null === $entry ) {
				unset( $locks[ $this->wpdb ] );
			} elseif ( 0 < $entry['owners'] ) {
				if ( ! $entry['settled'] ) {
					$this->last_failure_reason = 'lock_held';
					return null;
				}
				$owner_ok = true === $this->run_lock_call(
					static fn (): bool => is_callable( array( $entry['owner'], 'verify' ) ) && true === $entry['owner']->verify( $entry['token'] ),
					false
				);
				if ( ! $owner_ok || ! $this->verify( $entry['token'] ) ) {
					unset( $locks[ $this->wpdb ] );
					return null;
				}
				$locks[ $this->wpdb ] = array(
					'token'   => $entry['token'],
					'owners'  => $entry['owners'] + 1,
					'settled' => false,
					'owner'   => $entry['owner'],
				);
				return $entry['token'];
			}
		}

		$token = $this->acquire();
		if ( null === $token ) {
			return null;
		}
		$locks[ $this->wpdb ] = array(
			'token'   => $token,
			'owners'  => 1,
			'settled' => false,
			'owner'   => $this->inner,
		);
		return $token;
	}

	/** Marks the current standalone bulk entry settled so the next sequential item may reuse it. */
	public function mark_multi_run_settled( string $token ): void {
		$locks = self::multi_run_map();
		if ( ! isset( $locks[ $this->wpdb ] ) ) {
			return;
		}
		$entry = self::valid_multi_run_entry( $locks[ $this->wpdb ] );
		if ( null !== $entry && 0 < $entry['owners'] && hash_equals( $entry['token'], $token ) ) {
			$locks[ $this->wpdb ] = array(
				'token'   => $entry['token'],
				'owners'  => $entry['owners'],
				'settled' => true,
				'owner'   => $entry['owner'],
			);
		}
	}

	/** Reads the current active non-expired auto_updater.lock token, or null if absent/invalid. */
	public function current_token(): ?string {
		return $this->run_lock_call( fn (): ?string => $this->inner->current_token(), null );
	}

	/**
	 * Verifies that auto_updater.lock is still present, unexpired, and byte-equal
	 * to the expected owner token.
	 */
	public function verify( string $token ): bool {
		return $this->run_lock_call( fn (): bool => $this->inner->verify( $token ), false );
	}

	/** Releases auto_updater.lock only if the stored row byte-matches $token. */
	public function release( string $token ): bool {
		return $this->run_lock_call( fn (): bool => $this->inner->release( $token ), false );
	}

	/**
	 * Decrements the standalone multi-run refcount and deletes the database lock
	 * row once the final owner finishes.
	 */
	public function release_multi_run( string $token ): bool {
		$this->last_failure_reason = null;
		$locks                     = self::multi_run_map();
		if ( isset( $locks[ $this->wpdb ] ) ) {
			$entry = self::valid_multi_run_entry( $locks[ $this->wpdb ] );
			if ( null === $entry ) {
				unset( $locks[ $this->wpdb ] );
			} elseif ( hash_equals( $entry['token'], $token ) ) {
				if ( $entry['owners'] > 1 ) {
					$locks[ $this->wpdb ] = array(
						'token'   => $entry['token'],
						'owners'  => $entry['owners'] - 1,
						'settled' => true,
						'owner'   => $entry['owner'],
					);
					return true;
				}
				// Mark non-reusable (owners => 0) while keeping the original owner reachable if release cleanup throws and is retried through another copy.
				$locks[ $this->wpdb ] = array(
					'token'   => $entry['token'],
					'owners'  => 0,
					'settled' => false,
					'owner'   => $entry['owner'],
				);
				$released             = true === $this->run_lock_call(
					static fn (): bool => is_callable( array( $entry['owner'], 'release' ) ) && true === $entry['owner']->release( $token ),
					false
				);
				if ( $released || null === $this->last_failure_reason ) {
					unset( $locks[ $this->wpdb ] );
				}
				return $released;
			}
		}
		return $this->release( $token );
	}

	/**
	 * @template T
	 * @param \Closure():T $operation
	 * @param T            $fallback
	 * @return T
	 */
	private function run_lock_call( \Closure $operation, mixed $fallback ): mixed {
		$this->last_failure_reason = null;
		try {
			return $operation();
		} catch ( WordPressUpdaterLockException $failure ) {
			$this->last_failure_reason = $failure->reason();
			return $fallback;
		} catch ( \RuntimeException $failure ) {
			// Prefixed and unprefixed copies share the process-local multi-run lock map; extract reason() safely across namespaces.
			$reason                    = method_exists( $failure, 'reason' ) ? $failure->reason() : null;
			$this->last_failure_reason = is_string( $reason ) && '' !== $reason ? $reason : 'lock_storage';
			return $fallback;
		}
	}

	/** @return array{token:string,owners:int,settled:bool,owner:object}|null */
	private static function valid_multi_run_entry( mixed $entry ): ?array {
		if (
			! is_array( $entry )
			|| ! is_string( $entry['token'] ?? null )
			|| '' === $entry['token']
			|| ! is_int( $entry['owners'] ?? null )
			|| 0 > $entry['owners']
			|| ! is_bool( $entry['settled'] ?? null )
			|| ! is_object( $entry['owner'] ?? null )
			|| ! is_callable( array( $entry['owner'], 'verify' ) )
			|| ! is_callable( array( $entry['owner'], 'release' ) )
		) {
			return null;
		}
		return array(
			'token'   => $entry['token'],
			'owners'  => $entry['owners'],
			'settled' => $entry['settled'],
			'owner'   => $entry['owner'],
		);
	}

	/** @return \WeakMap<object, array{token:string,owners:int,settled:bool,owner:object}> */
	private static function multi_run_map(): \WeakMap {
		$existing = $GLOBALS[ self::MULTI_RUN_GLOBAL_KEY ] ?? null;
		if ( $existing instanceof \WeakMap ) {
			/** @var \WeakMap<object, array{token:string,owners:int,settled:bool,owner:object}> $existing */
			return $existing;
		}
		/** @var \WeakMap<object, array{token:string,owners:int,settled:bool,owner:object}> $map */
		$map = new \WeakMap();
		if ( ! array_key_exists( self::MULTI_RUN_GLOBAL_KEY, $GLOBALS ) || null === $existing ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_multi_run_locks_v1.
			$GLOBALS[ self::MULTI_RUN_GLOBAL_KEY ] = $map;
		}
		return $map;
	}
}
