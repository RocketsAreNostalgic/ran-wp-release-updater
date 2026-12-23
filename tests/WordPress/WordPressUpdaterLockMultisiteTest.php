<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class WordPressUpdaterLockMultisiteTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/multisite-lock-stubs.php';
		$GLOBALS['ran_wp_release_updater_test_multisite']                 = true;
		$GLOBALS['ran_wp_release_updater_test_blog_id']                   = 1;
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id']             = 1;
		$GLOBALS['ran_wp_release_updater_test_main_network_id']           = 1;
		$GLOBALS['ran_wp_release_updater_test_current_network_main_site'] = 1;
		$GLOBALS['ran_wp_release_updater_test_network_main_sites']        = array( 1 => 1 );
		$GLOBALS['ran_wp_release_updater_test_cache_events']              = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double declaring cache-only blog switching support.
		$GLOBALS['wp_object_cache'] = new class() {
			public function switch_to_blog( int $blog_id ): void {
				unset( $blog_id );
			}
		};
	}

	public function test_nonstandard_main_site_id_aligns_options_table_and_cache_invalidation(): void {
		$now = 1_700_000_000;
		$db  = $this->multisite_wpdb( 'wp_', true );

		$GLOBALS['ran_wp_release_updater_test_blog_id']                   = 3;
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id']             = 3;
		$GLOBALS['ran_wp_release_updater_test_main_network_id']           = 1;
		$GLOBALS['ran_wp_release_updater_test_current_network_main_site'] = 2;
		$GLOBALS['ran_wp_release_updater_test_network_main_sites']        = array( 1 => 2 );

		$lock  = new WordPressUpdaterLock( $db, static fn (): int => $now );
		$token = $lock->acquire();

		self::assertIsString( $token );
		self::assertSame( array( 'wp_2_options' ), array_values( array_unique( $db->queried_tables ) ) );
		self::assertArrayHasKey( 'wp_2_options', $db->tables );
		self::assertArrayNotHasKey( 'wp_options', $db->tables );
		self::assertSame( 3, $GLOBALS['ran_wp_release_updater_test_cache_blog_id'] );
		self::assertSame(
			array(
				array( 'switch', 2 ),
				array( 'delete', 2, 'auto_updater.lock', 'options' ),
				array( 'delete', 2, 'notoptions', 'options' ),
				array( 'switch', 3 ),
			),
			$GLOBALS['ran_wp_release_updater_test_cache_events']
		);
		self::assertTrue( $lock->verify( $token ) );
		self::assertSame( $token, $lock->current_token() );

		$GLOBALS['ran_wp_release_updater_test_cache_events'] = array();
		self::assertTrue( $lock->release( $token ) );
		self::assertSame( array(), $db->tables['wp_2_options'] );
		self::assertSame(
			array(
				array( 'switch', 2 ),
				array( 'delete', 2, 'auto_updater.lock', 'options' ),
				array( 'delete', 2, 'notoptions', 'options' ),
				array( 'switch', 3 ),
			),
			$GLOBALS['ran_wp_release_updater_test_cache_events']
		);

		// Running directly on main site 2 still uses wp_2_options without switching cache blogs.
		$GLOBALS['ran_wp_release_updater_test_blog_id']       = 2;
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] = 2;
		$GLOBALS['ran_wp_release_updater_test_cache_events']  = array();
		$main_db    = $this->multisite_wpdb( 'wp_', true );
		$main_lock  = new WordPressUpdaterLock( $main_db, static fn (): int => $now );
		$main_token = $main_lock->acquire();
		self::assertIsString( $main_token );
		self::assertSame( array( 'wp_2_options' ), array_values( array_unique( $main_db->queried_tables ) ) );
		self::assertSame(
			array(
				array( 'delete', 2, 'auto_updater.lock', 'options' ),
				array( 'delete', 2, 'notoptions', 'options' ),
			),
			$GLOBALS['ran_wp_release_updater_test_cache_events']
		);
		self::assertTrue( $main_lock->release( $main_token ) );
	}

	public function test_multi_network_uses_main_network_main_site_for_both_table_and_cache(): void {
		$now = 1_700_000_000;
		$db  = $this->multisite_wpdb( 'wp_', true );

		// Secondary network 2 has main site 5, while main network 1 has main site 2.
		$GLOBALS['ran_wp_release_updater_test_blog_id']                   = 5;
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id']             = 5;
		$GLOBALS['ran_wp_release_updater_test_main_network_id']           = 1;
		$GLOBALS['ran_wp_release_updater_test_current_network_main_site'] = 5;
		$GLOBALS['ran_wp_release_updater_test_network_main_sites']        = array(
			1 => 2,
			2 => 5,
		);

		$lock  = new WordPressUpdaterLock( $db, static fn (): int => $now );
		$token = $lock->acquire();

		self::assertIsString( $token );
		self::assertSame( array( 'wp_2_options' ), array_values( array_unique( $db->queried_tables ) ) );
		self::assertArrayNotHasKey( 'wp_5_options', $db->tables );
		self::assertSame(
			array(
				array( 'switch', 2 ),
				array( 'delete', 2, 'auto_updater.lock', 'options' ),
				array( 'delete', 2, 'notoptions', 'options' ),
				array( 'switch', 5 ),
			),
			$GLOBALS['ran_wp_release_updater_test_cache_events']
		);
		self::assertTrue( $lock->release( $token ) );
	}

	public function test_base_prefix_fallback_and_fail_closed_validation_on_multisite(): void {
		$now = 1_700_000_000;

		// Without get_blog_prefix(), base_prefix still targets the canonical non-1 main site.
		$fallback_db                                    = $this->multisite_wpdb( 'wp_', false );
		$GLOBALS['ran_wp_release_updater_test_blog_id'] = 4;
		$GLOBALS['ran_wp_release_updater_test_cache_blog_id']             = 4;
		$GLOBALS['ran_wp_release_updater_test_main_network_id']           = 1;
		$GLOBALS['ran_wp_release_updater_test_current_network_main_site'] = 3;
		$GLOBALS['ran_wp_release_updater_test_network_main_sites']        = array( 1 => 3 );
		$fallback_lock = new WordPressUpdaterLock( $fallback_db, static fn (): int => $now );
		$token         = $fallback_lock->acquire();
		self::assertIsString( $token );
		self::assertSame( array( 'wp_3_options' ), array_values( array_unique( $fallback_db->queried_tables ) ) );
		self::assertTrue( $fallback_lock->release( $token ) );

		// Invalid prefix from get_blog_prefix() fails closed without falling back to $wpdb->options.
		$bad_prefix_db   = $this->multisite_wpdb( 'wp_; DROP TABLE wp_options', true );
		$bad_prefix_lock = new WordPressUpdaterLock( $bad_prefix_db, static fn (): int => $now );
		self::assertNull( $bad_prefix_lock->acquire() );
		self::assertSame( array(), $bad_prefix_db->queried_tables );

		// Unresolvable main site ID (0) fails closed without touching any table.
		$broken_db = $this->multisite_wpdb( 'wp_', true );
		$GLOBALS['ran_wp_release_updater_test_network_main_sites'] = array( 1 => 0 );
		$broken_lock = new WordPressUpdaterLock( $broken_db, static fn (): int => $now );
		self::assertNull( $broken_lock->acquire() );
		self::assertNull( $broken_lock->current_token() );
		self::assertSame( array(), $broken_db->queried_tables );
	}

	/** @return object{queried_tables:list<string>,tables:array<string,array<string,string>>} */
	private function multisite_wpdb( string $base_prefix, bool $with_get_blog_prefix ): object {
		if ( $with_get_blog_prefix ) {
			return new class( $base_prefix ) {
				public string $options    = 'wp_99_options';
				public string $last_error = '';
				/** @var list<string> */
				public array $queried_tables = array();
				/** @var array<string, array<string, string>> */
				public array $tables = array();
				/** @var array<string, array{sql:string,args:list<mixed>}> */
				private array $prepared = array();
				private int $sequence   = 0;

				public function __construct( public string $base_prefix ) {}

				public function get_blog_prefix( int $blog_id ): string {
					return 1 === $blog_id ? $this->base_prefix : $this->base_prefix . $blog_id . '_';
				}

				public function prepare( string $sql, mixed ...$args ): string {
					$key                    = 'q-' . ( ++$this->sequence );
					$this->prepared[ $key ] = array(
						'sql'  => $sql,
						'args' => array_values( $args ),
					);
					return $key;
				}

				public function get_row( string $query ): ?object {
					$entry = $this->prepared[ $query ] ?? null;
					if ( null === $entry ) {
						return null;
					}
					$table                  = (string) $entry['args'][0];
					$name                   = (string) $entry['args'][1];
					$this->queried_tables[] = $table;
					return isset( $this->tables[ $table ][ $name ] ) ? (object) array( 'option_value' => $this->tables[ $table ][ $name ] ) : null;
				}

				public function query( string $query ): int|false {
					$entry = $this->prepared[ $query ] ?? null;
					if ( null === $entry ) {
						return false;
					}
					$table                  = (string) $entry['args'][0];
					$name                   = (string) $entry['args'][1];
					$this->queried_tables[] = $table;
					if ( str_starts_with( $entry['sql'], 'INSERT IGNORE INTO %i' ) ) {
						if ( isset( $this->tables[ $table ][ $name ] ) ) {
							return 0;
						}
						$this->tables[ $table ][ $name ] = (string) $entry['args'][2];
						return 1;
					}
					if ( str_starts_with( $entry['sql'], 'DELETE FROM %i' ) ) {
						$expected = (string) $entry['args'][2];
						if ( ! isset( $this->tables[ $table ][ $name ] ) || ! hash_equals( $expected, $this->tables[ $table ][ $name ] ) ) {
							return 0;
						}
						unset( $this->tables[ $table ][ $name ] );
						return 1;
					}
					return 0;
				}
			};
		}

		return new class( $base_prefix ) {
			public string $options    = 'wp_99_options';
			public string $last_error = '';
			/** @var list<string> */
			public array $queried_tables = array();
			/** @var array<string, array<string, string>> */
			public array $tables = array();
			/** @var array<string, array{sql:string,args:list<mixed>}> */
			private array $prepared = array();
			private int $sequence   = 0;

			public function __construct( public string $base_prefix ) {}

			public function prepare( string $sql, mixed ...$args ): string {
				$key                    = 'q-' . ( ++$this->sequence );
				$this->prepared[ $key ] = array(
					'sql'  => $sql,
					'args' => array_values( $args ),
				);
				return $key;
			}

			public function get_row( string $query ): ?object {
				$entry = $this->prepared[ $query ] ?? null;
				if ( null === $entry ) {
					return null;
				}
				$table                  = (string) $entry['args'][0];
				$name                   = (string) $entry['args'][1];
				$this->queried_tables[] = $table;
				return isset( $this->tables[ $table ][ $name ] ) ? (object) array( 'option_value' => $this->tables[ $table ][ $name ] ) : null;
			}

			public function query( string $query ): int|false {
				$entry = $this->prepared[ $query ] ?? null;
				if ( null === $entry ) {
					return false;
				}
				$table                  = (string) $entry['args'][0];
				$name                   = (string) $entry['args'][1];
				$this->queried_tables[] = $table;
				if ( str_starts_with( $entry['sql'], 'INSERT IGNORE INTO %i' ) ) {
					if ( isset( $this->tables[ $table ][ $name ] ) ) {
						return 0;
					}
					$this->tables[ $table ][ $name ] = (string) $entry['args'][2];
					return 1;
				}
				if ( str_starts_with( $entry['sql'], 'DELETE FROM %i' ) ) {
					$expected = (string) $entry['args'][2];
					if ( ! isset( $this->tables[ $table ][ $name ] ) || ! hash_equals( $expected, $this->tables[ $table ][ $name ] ) ) {
						return 0;
					}
					unset( $this->tables[ $table ][ $name ] );
					return 1;
				}
				return 0;
			}
		};
	}
}
