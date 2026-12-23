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

	private SharedUpdaterLock $inner;

	/** @var \WeakMap<object, array{token:string,owners:int,settled:bool,owner:SharedUpdaterLock}>|null */
	private static ?\WeakMap $multi_run_locks = null;

	public function __construct(
		private object $wpdb,
		?callable $clock = null
	) {
		$this->inner = new SharedUpdaterLock( $wpdb, $clock );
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
		try {
			return $this->inner->acquire();
		} catch ( WordPressUpdaterLockException ) {
			return null;
		}
	}

	/** Acquires or reuses the verified process-local lock for standalone multi-item bulk upgrades. */
	public function acquire_multi_run(): ?string {
		$locks = self::multi_run_map();
		if ( isset( $locks[ $this->wpdb ] ) ) {
			$entry = $locks[ $this->wpdb ];
			if ( ! $entry['settled'] ) {
				return null;
			}
			try {
				$valid = $entry['owner']->verify( $entry['token'] );
			} catch ( WordPressUpdaterLockException ) {
				$valid = false;
			}
			if ( ! $valid ) {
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
		$entry = $locks[ $this->wpdb ];
		if ( hash_equals( $entry['token'], $token ) ) {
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
		try {
			return $this->inner->current_token();
		} catch ( WordPressUpdaterLockException ) {
			return null;
		}
	}

	/**
	 * Verifies that auto_updater.lock is still present, unexpired, and byte-equal
	 * to the expected owner token.
	 */
	public function verify( string $token ): bool {
		try {
			return $this->inner->verify( $token );
		} catch ( WordPressUpdaterLockException ) {
			return false;
		}
	}

	/** Releases auto_updater.lock only if the stored row byte-matches $token. */
	public function release( string $token ): bool {
		try {
			return $this->inner->release( $token );
		} catch ( WordPressUpdaterLockException ) {
			return false;
		}
	}

	/**
	 * Decrements the standalone multi-run refcount and deletes the database lock
	 * row once the final owner finishes.
	 */
	public function release_multi_run( string $token ): bool {
		$locks = self::multi_run_map();
		if ( isset( $locks[ $this->wpdb ] ) && hash_equals( $locks[ $this->wpdb ]['token'], $token ) ) {
			$entry = $locks[ $this->wpdb ];
			if ( $entry['owners'] > 1 ) {
				$locks[ $this->wpdb ] = array(
					'token'   => $entry['token'],
					'owners'  => $entry['owners'] - 1,
					'settled' => true,
					'owner'   => $entry['owner'],
				);
				return true;
			}
			unset( $locks[ $this->wpdb ] );
			try {
				return $entry['owner']->release( $token );
			} catch ( WordPressUpdaterLockException ) {
				return false;
			}
		}
		return $this->release( $token );
	}

	/** @return \WeakMap<object, array{token:string,owners:int,settled:bool,owner:SharedUpdaterLock}> */
	private static function multi_run_map(): \WeakMap {
		if ( null === self::$multi_run_locks ) {
			self::$multi_run_locks = new \WeakMap();
		}
		return self::$multi_run_locks;
	}
}
