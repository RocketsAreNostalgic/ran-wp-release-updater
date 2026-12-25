<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Dependency;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Exact-token CAS adapter for WordPress's auto_updater.lock with core_updater.lock guarding.
 *
 * Exact-token deletes protect callers from clobbering another owner's lock, while refusing
 * acquisition whenever an unexpired or malformed core_updater.lock row indicates a
 * concurrent WordPress Core upgrade.
 *
 * On multisite, every site shares the main network's main site options table and
 * object-cache scope for auto_updater.lock. On multi-network installs, acquisition
 * also inspects the current network's main site options table for active or malformed
 * core_updater.lock and auto_updater.lock rows. An acquired token retains its table
 * and cache scope until release succeeds, even if the current site or main network
 * changes mid-run.
 */
class WordPressUpdaterLock {

	public const OPTION_NAME       = 'auto_updater.lock';
	public const CORE_OPTION_NAME  = 'core_updater.lock';
	public const TIMEOUT           = 3600;
	public const CORE_TIMEOUT      = 900;
	private const ACQUIRE_ATTEMPTS = 3;

	private ?object $wpdb;
	private ?Closure $clock;

	/** @var array<int|string, array{table: string, site_id: ?int}> Table and cache scope by acquired token. */
	protected array $acquired_scopes = array();

	/** @var array<int|string, array{table: string, site_id: ?int}> Scopes whose DB row was deleted before cache invalidation threw. */
	private array $pending_cache_clears = array();

	/**
	 * @param object|null            $wpdb  Optional wpdb-compatible database handle; defaults to $GLOBALS['wpdb'].
	 * @param (callable(): int)|null $clock Optional Unix timestamp provider; defaults to time().
	 */
	public function __construct( ?object $wpdb = null, ?callable $clock = null ) {
		$this->wpdb  = $wpdb;
		$this->clock = null === $clock ? null : Closure::fromCallable( $clock );
	}

	/** Parse a lock token's positive integer timestamp without float coercion or overflow. */
	public static function token_timestamp( mixed $token ): ?int {
		if ( ! is_string( $token ) || 1 !== \preg_match( '/\A([1-9][0-9]{0,18})(?:\.[0-9]{27})?\z/D', $token, $matches ) ) {
			return null;
		}
		$timestamp = filter_var( $matches[1], FILTER_VALIDATE_INT );
		return is_int( $timestamp ) ? $timestamp : null;
	}

	/**
	 * Return true when $token is a well-formed, unexpired lock token under $timeout seconds.
	 *
	 * @throws InvalidArgumentException When $timeout is not positive.
	 */
	public static function is_live_token( mixed $token, ?int $now = null, int $timeout = self::TIMEOUT ): bool {
		if ( $timeout <= 0 ) {
			throw new InvalidArgumentException( 'Lock timeout must be positive.' );
		}
		$timestamp = self::token_timestamp( $token );
		return null !== $timestamp && $timestamp > ( $now ?? time() ) - $timeout;
	}

	/**
	 * Return the active auto_updater.lock token when valid and unexpired, or null otherwise.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function current_token(): ?string {
		$now    = $this->now();
		$stored = $this->read_lock_value();
		return self::is_live_token( $stored, $now ) ? $stored : null;
	}

	/**
	 * Verify that auto_updater.lock is still present, unexpired, and byte-equal to $token.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function verify( string $token ): bool {
		$now = $this->now();
		if ( ! self::is_live_token( $token, $now ) ) {
			return false;
		}
		$scope  = $this->acquired_scopes[ $token ] ?? $this->canonical_scope();
		$stored = $this->read_option_value( $scope, self::OPTION_NAME );
		return is_string( $stored ) && hash_equals( $token, $stored );
	}

	/**
	 * Atomically acquire an exact auto_updater.lock token, refusing active Core upgrades
	 * and reclaiming only valid expired auto_updater.lock rows.
	 *
	 * @throws WordPressUpdaterLockException When held, malformed, stale takeover fails, or storage fails.
	 */
	public function acquire(): string {
		$now           = $this->now();
		$scope         = $this->canonical_scope();
		$stale_failure = null;
		$this->assert_core_updater_idle( $scope, $now );
		$token = $this->new_token( $now );

		for ( $attempt = 0; $attempt < self::ACQUIRE_ATTEMPTS; ++$attempt ) {
			if ( $this->insert( $token, $scope ) ) {
				return $this->confirm_core_updater_idle_after_insert( $token, $scope, $now );
			}
			$row = $this->read_row( $scope, self::OPTION_NAME );
			if ( null === $row ) {
				$stale_failure = null;
				continue;
			}
			$stored = self::assert_expired_token( self::extract_option_value( $row ), $now, self::TIMEOUT );
			// release() may be overridden, so bind the expired token to the table it was read from for this call only.
			$acquired_scopes                  = $this->acquired_scopes;
			$this->acquired_scopes[ $stored ] = $scope;
			try {
				$released = $this->release( $stored );
			} finally {
				$this->acquired_scopes = $acquired_scopes;
			}
			if ( ! $released ) {
				$stale_failure = 'lock_stale_release_failed';
				continue;
			}
			if ( ( $this->acquired_scopes[ $stored ] ?? null ) === $scope ) {
				unset( $this->acquired_scopes[ $stored ] );
			}
			$this->assert_core_updater_idle( $scope, $now );
			if ( $this->insert( $token, $scope ) ) {
				return $this->confirm_core_updater_idle_after_insert( $token, $scope, $now );
			}
			$stale_failure = 'lock_stale_reinsert_failed';
		}

		if ( null !== $stale_failure ) {
			$row = $this->read_row( $scope, self::OPTION_NAME );
			if ( null !== $row ) {
				self::assert_expired_token( self::extract_option_value( $row ), $now, self::TIMEOUT );
				self::fail( $stale_failure );
			}
			if ( 'lock_stale_reinsert_failed' === $stale_failure ) {
				self::fail( $stale_failure );
			}
		}

		self::fail( 'lock_held' );
	}

	/**
	 * Release auto_updater.lock only when its exact stored token matches.
	 *
	 * A token acquired by this instance is released from its recorded scope; a storage
	 * failure retains that scope so a retry targets the same row. If row deletion
	 * succeeds and cache invalidation throws, retrying release() on the same instance
	 * with the same token still clears the cached option in the original site scope
	 * before returning false.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	public function release( string $token ): bool {
		$scope = $this->acquired_scopes[ $token ] ?? $this->pending_cache_clears[ $token ] ?? $this->canonical_scope();
		if ( null === self::token_timestamp( $token ) ) {
			return false;
		}
		$result = $this->run_database_query(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
				? $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = %s', $scope['table'], self::OPTION_NAME, $token ) )
				: self::fail( 'lock_storage' )
		);
		if ( ! is_int( $result ) || ( 0 !== $result && 1 !== $result ) ) {
			self::fail( 'lock_storage' );
		}
		$this->assert_database();
		if ( function_exists( 'wp_cache_delete' ) && ( 1 === $result || isset( $this->pending_cache_clears[ $token ] ) ) ) {
			$this->pending_cache_clears[ $token ] = $scope;
			$this->run_database_query(
				static function () use ( $scope ): void {
					self::clear_option_cache( $scope['site_id'] );
				}
			);
		}
		unset( $this->acquired_scopes[ $token ], $this->pending_cache_clears[ $token ] );
		return 1 === $result;
	}

	/**
	 * Read the raw stored auto_updater.lock option_value directly from $wpdb, or null when absent.
	 *
	 * While this instance's latest token still owns its row, the read stays in that token's scope.
	 *
	 * @throws WordPressUpdaterLockException On storage or scope resolution failures (lock_storage).
	 */
	protected function read_lock_value(): ?string {
		$held  = array_key_last( $this->acquired_scopes );
		$scope = null !== $held ? ( $this->acquired_scopes[ $held ] ?? null ) : null;
		if ( null !== $scope ) {
			$stored = $this->read_option_value( $scope, self::OPTION_NAME );
			if ( is_string( $stored ) && hash_equals( (string) $held, $stored ) ) {
				return $stored;
			}
		}
		$stored = $this->read_option_value( $this->canonical_scope(), self::OPTION_NAME );
		return is_string( $stored ) ? $stored : null;
	}

	/**
	 * Refuse acquisition when an unexpired or malformed core_updater.lock row exists in the
	 * canonical scope, or when a multi-network secondary network's main site holds an unexpired
	 * or malformed core_updater.lock or auto_updater.lock row. Expired rows are ignored and
	 * never deleted here.
	 *
	 * @param array{table: string, site_id: ?int} $scope
	 */
	private function assert_core_updater_idle( array $scope, int $now ): void {
		$this->assert_lock_absent_or_expired( $scope, self::CORE_OPTION_NAME, $now, self::CORE_TIMEOUT, 'core_lock_held', 'core_lock_invalid' );
		$secondary = $this->current_network_scope( $scope );
		if ( null !== $secondary ) {
			$this->assert_lock_absent_or_expired( $secondary, self::CORE_OPTION_NAME, $now, self::CORE_TIMEOUT, 'core_lock_held', 'core_lock_invalid' );
			$this->assert_lock_absent_or_expired( $secondary, self::OPTION_NAME, $now, self::TIMEOUT, 'lock_held', 'lock_token_invalid' );
		}
	}

	/** @param array{table: string, site_id: ?int} $scope */
	private function assert_lock_absent_or_expired(
		array $scope,
		string $option_name,
		int $now,
		int $timeout,
		string $held_reason,
		string $invalid_reason
	): void {
		$row = $this->read_row( $scope, $option_name );
		if ( null !== $row ) {
			self::assert_expired_token(
				self::extract_option_value( $row ),
				$now,
				$timeout,
				$held_reason,
				$invalid_reason
			);
		}
	}

	/** @param array{table: string, site_id: ?int} $scope */
	private function confirm_core_updater_idle_after_insert( string $token, array $scope, int $now ): string {
		try {
			$this->assert_core_updater_idle( $scope, $now );
			return $token;
		} catch ( WordPressUpdaterLockException $failure ) {
			try {
				$released = $this->release( $token );
			} catch ( Throwable $release_failure ) {
				self::fail( 'lock_storage', $release_failure );
			}
			if ( ! $released ) {
				self::fail( 'lock_storage', $failure );
			}
			throw $failure;
		}
	}

	private static function assert_expired_token(
		mixed $stored,
		int $now,
		int $timeout,
		string $held_reason = 'lock_held',
		string $invalid_reason = 'lock_token_invalid'
	): string {
		if ( ! is_string( $stored ) || null === self::token_timestamp( $stored ) ) {
			self::fail( $invalid_reason );
		}
		if ( self::is_live_token( $stored, $now, $timeout ) ) {
			self::fail( $held_reason );
		}
		return $stored;
	}

	/**
	 * Resolve the one options table and object-cache site shared by the installation.
	 *
	 * @return array{table: string, site_id: ?int} A null site ID means single-site.
	 */
	private function canonical_scope(): array {
		return $this->run_database_query(
			static function ( object $wpdb ): array {
				$multisite = function_exists( 'is_multisite' ) && (bool) self::call_wp( 'is_multisite' );
				if ( ! $multisite ) {
					$table = property_exists( $wpdb, 'options' ) ? $wpdb->options : null;
					if ( ! is_string( $table ) || 1 !== \preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) {
						self::fail( 'lock_storage' );
					}
					return array(
						'table'   => $table,
						'site_id' => null,
					);
				}

				$network_id = function_exists( 'get_main_network_id' ) ? (int) self::call_wp( 'get_main_network_id' ) : null;
				return self::network_main_scope( $wpdb, $network_id );
			}
		);
	}

	/**
	 * Resolve the current network's main-site options table when running on a secondary network
	 * in a multi-network multisite installation, or null on single-site / single-network installs.
	 *
	 * @param array{table: string, site_id: ?int} $canonical_scope
	 * @return array{table: string, site_id: int}|null
	 */
	private function current_network_scope( array $canonical_scope ): ?array {
		if ( null === $canonical_scope['site_id'] ) {
			return null;
		}
		return $this->run_database_query(
			static function ( object $wpdb ) use ( $canonical_scope ): ?array {
				if (
					! ( function_exists( 'is_multisite' ) && (bool) self::call_wp( 'is_multisite' ) )
					|| ! function_exists( 'get_current_network_id' )
					|| ! function_exists( 'get_main_network_id' )
				) {
					return null;
				}
				$current_network = (int) self::call_wp( 'get_current_network_id' );
				$main_network    = (int) self::call_wp( 'get_main_network_id' );
				if ( $current_network < 1 || $main_network < 1 ) {
					self::fail( 'lock_storage' );
				}
				if ( $current_network === $main_network ) {
					return null;
				}
				$secondary = self::network_main_scope( $wpdb, $current_network );
				return $secondary['table'] === $canonical_scope['table'] ? null : $secondary;
			}
		);
	}

	/** @return array{table: string, site_id: int} */
	private static function network_main_scope( object $wpdb, ?int $network_id ): array {
		if ( ! function_exists( 'get_main_site_id' ) ) {
			self::fail( 'lock_storage' );
		}
		// WordPress resolves network 0 to the current network, so refuse non-positive IDs here.
		$site_id = ( null !== $network_id && $network_id < 1 ) ? 0 : (int) self::call_wp( 'get_main_site_id', $network_id );
		$prefix  = null;
		if ( method_exists( $wpdb, 'get_blog_prefix' ) ) {
			$prefix = $wpdb->get_blog_prefix( $site_id );
		} elseif ( property_exists( $wpdb, 'base_prefix' ) && is_string( $wpdb->base_prefix ) ) {
			$prefix = $wpdb->base_prefix . ( 1 === $site_id ? '' : $site_id . '_' );
		}
		if ( $site_id < 1 || ! is_string( $prefix ) || 1 !== \preg_match( '/\A[A-Za-z0-9_]*\z/D', $prefix ) ) {
			self::fail( 'lock_storage' );
		}
		return array(
			'table'   => $prefix . 'options',
			'site_id' => $site_id,
		);
	}

	/**
	 * @param array{table: string, site_id: ?int} $scope
	 * @phpstan-impure
	 */
	private function insert( string $token, array $scope ): bool {
		$result = $this->run_database_query(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
				? $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $scope['table'], self::OPTION_NAME, $token, 'off' ) )
				: self::fail( 'lock_storage' )
		);
		if ( ! is_int( $result ) || ( 0 !== $result && 1 !== $result ) ) {
			self::fail( 'lock_storage' );
		}
		$this->assert_database();
		if ( 0 === $result ) {
			return false;
		}
		$this->acquired_scopes[ $token ] = $scope;
		if ( function_exists( 'wp_cache_delete' ) ) {
			try {
				$this->run_database_query(
					static function () use ( $scope ): void {
						self::clear_option_cache( $scope['site_id'] );
					}
				);
			} catch ( Throwable $cache_failure ) {
				$this->rollback_inserted_token( $token, $scope );
				if ( $cache_failure instanceof WordPressUpdaterLockException && $cache_failure->is_ambiguous() ) {
					throw $cache_failure;
				}
				self::fail( 'lock_storage', $cache_failure );
			}
		}
		return true;
	}

	/**
	 * Best-effort DB-only exact-token rollback when post-insert cache invalidation throws.
	 *
	 * @param array{table: string, site_id: ?int} $scope
	 */
	private function rollback_inserted_token( string $token, array $scope ): void {
		try {
			$deleted = $this->run_database_query(
				static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
					? $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = %s', $scope['table'], self::OPTION_NAME, $token ) )
					: self::fail( 'lock_storage' )
			);
			if ( is_int( $deleted ) && ( 0 === $deleted || 1 === $deleted ) ) {
				$this->assert_database();
				unset( $this->acquired_scopes[ $token ] );
			}
		} catch ( Throwable ) {
			// Retain scope for caller awareness; the original lock_storage exception will be rethrown.
			return;
		}
	}

	/** Drop cached auto_updater.lock state in the site owning the row, then restore the current site's cache. */
	private static function clear_option_cache( ?int $site_id ): void {
		$wp_object_cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( null !== $site_id && ! function_exists( 'get_current_blog_id' ) ) {
			self::fail( 'lock_storage' );
		}
		$current    = null === $site_id ? 0 : (int) self::call_wp( 'get_current_blog_id' );
		$switched   = null !== $site_id && $current !== $site_id;
		$cache_only = function_exists( 'wp_cache_switch_to_blog' ) && is_object( $wp_object_cache ) && method_exists( $wp_object_cache, 'switch_to_blog' );
		if ( $switched && ! $cache_only && ( ! function_exists( 'switch_to_blog' ) || ! function_exists( 'restore_current_blog' ) ) ) {
			self::fail( 'lock_storage' );
		}
		try {
			if ( $switched ) {
				$cache_only ? self::call_wp( 'wp_cache_switch_to_blog', $site_id ) : self::call_wp( 'switch_to_blog', $site_id );
			}
			self::call_wp( 'wp_cache_delete', self::OPTION_NAME, 'options' );
			self::call_wp( 'wp_cache_delete', 'notoptions', 'options' );
		} finally {
			if ( $switched ) {
				$cache_only ? self::call_wp( 'wp_cache_switch_to_blog', $current ) : self::call_wp( 'restore_current_blog' );
			}
		}
	}

	/** @param array{table: string, site_id: ?int} $scope */
	private function read_option_value( array $scope, string $option_name ): mixed {
		$row = $this->read_row( $scope, $option_name );
		return null === $row ? null : self::extract_option_value( $row );
	}

	/**
	 * @param array{table: string, site_id: ?int} $scope
	 * @return object|array<string, mixed>|null
	 */
	private function read_row( array $scope, string $option_name ): object|array|null {
		$row = $this->run_database_query(
			static fn ( object $wpdb ): mixed => method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_row' )
				? $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $scope['table'], $option_name ) )
				: self::fail( 'lock_storage' )
		);
		$this->assert_database();
		if ( null !== $row && ! is_object( $row ) && ! is_array( $row ) ) {
			self::fail( 'lock_storage' );
		}
		return $row;
	}

	/** @param object|array<string, mixed> $row */
	private static function extract_option_value( object|array $row ): mixed {
		return is_object( $row )
			? ( property_exists( $row, 'option_value' ) ? $row->option_value : null )
			: ( array_key_exists( 'option_value', $row ) ? $row['option_value'] : null );
	}

	/**
	 * @template T
	 * @param callable(object): T $query
	 * @return T
	 */
	private function run_database_query( callable $query ): mixed {
		$wpdb = $this->resolve_wpdb();
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		try {
			return $query( $wpdb );
		} catch ( WordPressUpdaterLockException $failure ) {
			if ( $failure->is_ambiguous() ) {
				throw $failure;
			}
			self::fail( 'lock_storage', $failure );
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
	}

	private function resolve_wpdb(): object {
		$wpdb = $this->wpdb ?? ( $GLOBALS['wpdb'] ?? null );
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'get_row' ) ) {
			self::fail( 'lock_storage' );
		}
		return $wpdb;
	}

	private function assert_database(): void {
		$wpdb = $this->resolve_wpdb();
		if ( property_exists( $wpdb, 'last_error' ) && is_string( $wpdb->last_error ) && '' !== trim( $wpdb->last_error ) ) {
			self::fail( 'lock_storage' );
		}
	}

	private function now(): int {
		try {
			$now = null === $this->clock ? time() : ( $this->clock )();
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
		if ( ! is_int( $now ) || $now < 1 ) {
			self::fail( 'lock_storage' );
		}
		return $now;
	}

	private function new_token( int $now ): string {
		try {
			return sprintf( '%d.%09d%09d%09d', $now, random_int( 0, 999999999 ), random_int( 0, 999999999 ), random_int( 0, 999999999 ) );
		} catch ( Throwable $failure ) {
			self::fail( 'lock_storage', $failure );
		}
	}

	private static function call_wp( string $name, mixed ...$args ): mixed {
		return function_exists( $name ) ? $name( ...$args ) : null;
	}

	private static function fail( string $reason, ?Throwable $previous = null ): never {
		throw new WordPressUpdaterLockException( $reason, $previous );
	}
}
