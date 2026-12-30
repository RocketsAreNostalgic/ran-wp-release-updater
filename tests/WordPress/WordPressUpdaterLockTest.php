<?php
/**
 * Unit tests for WordPressUpdaterLock CAS acquisition, renewal, release, and cache invalidation.
 */

declare(strict_types=1);

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Keep global WordPress cache stub and namespaced test code in the same isolated fixture.
namespace {
	if ( ! function_exists( 'wp_cache_delete' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- WordPress exposes object-cache invalidation through this global function name.
		function wp_cache_delete( string $key, string $group = '' ): bool {
			$GLOBALS['ran_wp_release_updater_test_cache_deletes'][] = array( $key, $group );
			$GLOBALS['ran_wp_release_updater_test_cache_events'][]  = array(
				'delete',
				$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] ?? ( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? 1 ),
				$key,
				$group,
			);
			return true;
		}
	}
	if ( ! function_exists( 'is_multisite' ) ) {
		function is_multisite(): bool {
			return true === ( $GLOBALS['ran_wp_release_updater_test_multisite'] ?? false );
		}
	}
	if ( ! function_exists( 'get_current_blog_id' ) ) {
		function get_current_blog_id(): int {
			return is_int( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_blog_id'] : 1;
		}
	}
	if ( ! function_exists( 'get_main_site_id' ) ) {
		function get_main_site_id( ?int $network_id = null ): int {
			unset( $network_id );
			return is_int( $GLOBALS['ran_wp_release_updater_test_main_site_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_main_site_id'] : 1;
		}
	}
	if ( ! function_exists( 'wp_cache_switch_to_blog' ) ) {
		function wp_cache_switch_to_blog( int $blog_id ): void {
			$GLOBALS['ran_wp_release_updater_test_cache_blog_id']  = $blog_id;
			$GLOBALS['ran_wp_release_updater_test_cache_events'][] = array( 'switch', $blog_id );
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- Colocate the global WordPress cache stub with its namespaced unit tests.
namespace RAN\WPReleaseUpdater\V1\Tests\WordPress {

	require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';

	use PHPUnit\Framework\TestCase;
	use RAN\WPReleaseUpdater\V1\Dependency\WordPressUpdaterLock as SharedUpdaterLock;
	use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
	use RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock;

	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Keep the conditional WordPress cache stub and its test class in the same self-contained fixture.
	final class WordPressUpdaterLockTest extends TestCase {

		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function setUp(): void {
			$GLOBALS['ran_wp_release_updater_test_cache_deletes'] = array();
			$GLOBALS['ran_wp_release_updater_test_cache_events']  = array();
			$GLOBALS['ran_wp_release_updater_test_multisite']     = false;
			$GLOBALS['ran_wp_release_updater_test_blog_id']       = 1;
			$GLOBALS['ran_wp_release_updater_test_main_site_id']  = 1;
			$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] = 1;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double declaring cache-only blog switching support.
			$GLOBALS['wp_object_cache'] = new class() {
				public function switch_to_blog( int $blog_id ): void {
					unset( $blog_id );
				}
			};
		}

		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function tearDown(): void {
			$GLOBALS['ran_wp_release_updater_test_multisite']     = false;
			$GLOBALS['ran_wp_release_updater_test_blog_id']       = 1;
			$GLOBALS['ran_wp_release_updater_test_main_site_id']  = 1;
			$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] = 1;
			unset( $GLOBALS['wp_object_cache'] );
		}

		public function test_acquire_writes_fractional_token_with_off_autoload_and_clears_option_cache(): void {
			$database = new FakeOptionDatabase();
			$now      = 1_700_000_000;
			$lock     = new WordPressUpdaterLock( $database, static fn (): int => $now );

			$token = $lock->acquire();
			self::assertIsString( $token );
			self::assertMatchesRegularExpression( '/\A1700000000\.[0-9]{27}\z/D', $token );
			self::assertSame( $now, SharedUpdaterLock::token_timestamp( $token ) );

			$rows = $database->rows();
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $rows );
			self::assertSame( $token, $rows[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
			self::assertSame( 'off', $rows[ WordPressUpdaterLock::OPTION_NAME ]['autoload'] );
			self::assertSame(
				array(
					array( 'auto_updater.lock', 'options' ),
					array( 'notoptions', 'options' ),
				),
				$GLOBALS['ran_wp_release_updater_test_cache_deletes']
			);
			self::assertTrue( $lock->verify( $token ) );
			self::assertSame( $token, $lock->current_token() );

			$GLOBALS['ran_wp_release_updater_test_cache_deletes'] = array();
			self::assertTrue( $lock->release( $token ) );
			self::assertSame( array(), $database->rows() );
			self::assertSame(
				array(
					array( 'auto_updater.lock', 'options' ),
					array( 'notoptions', 'options' ),
				),
				$GLOBALS['ran_wp_release_updater_test_cache_deletes']
			);
			self::assertFalse( $lock->verify( $token ) );
			self::assertNull( $lock->current_token() );
		}

		public function test_active_core_integer_or_fractional_lock_blocks_competing_acquire(): void {
			$now = 1_700_000_000;
			foreach ( array(
				'core integer timestamp'    => (string) $now,
				'3599s boundary still live' => (string) ( $now - WordPressUpdaterLock::STALE_SECONDS + 1 ),
				'fractional ran token'      => $now . '.000000001000000002000000003',
			) as $label => $seeded ) {
				$database = new FakeOptionDatabase();
				$database->seed_option( WordPressUpdaterLock::OPTION_NAME, $seeded, 'off' );
				$lock = new WordPressUpdaterLock( $database, static fn (): int => $now );

				self::assertNull( $lock->acquire(), $label );
				self::assertSame( $seeded, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'], $label );
				self::assertSame( $seeded, $lock->current_token(), $label );
				self::assertTrue( $lock->verify( $seeded ), $label );
			}
		}

		public function test_core_updater_lock_blocks_live_or_corrupt_and_ignores_expired_without_deleting(): void {
			$now = 1_700_000_000;

			$live_db = new FakeOptionDatabase();
			$live_db->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, (string) ( $now - 899 ), 'off' );
			$live_lock = new WordPressUpdaterLock( $live_db, static fn (): int => $now );
			self::assertNull( $live_lock->acquire() );
			self::assertArrayNotHasKey( WordPressUpdaterLock::OPTION_NAME, $live_db->rows() );

			$corrupt_db = new FakeOptionDatabase();
			$corrupt_db->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, 'corrupt', 'off' );
			$corrupt_lock = new WordPressUpdaterLock( $corrupt_db, static fn (): int => $now );
			self::assertNull( $corrupt_lock->acquire() );
			self::assertSame( 'corrupt', $corrupt_db->rows()[ WordPressUpdaterLock::CORE_OPTION_NAME ]['option_value'] );

			$expired_db = new FakeOptionDatabase();
			$expired    = (string) ( $now - 900 );
			$expired_db->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, $expired, 'off' );
			$expired_lock = new WordPressUpdaterLock( $expired_db, static fn (): int => $now );
			$token        = $expired_lock->acquire();
			self::assertIsString( $token );
			self::assertSame( $expired, $expired_db->rows()[ WordPressUpdaterLock::CORE_OPTION_NAME ]['option_value'] );
			self::assertTrue( $expired_lock->release( $token ) );
		}

		public function test_stale_lock_is_reclaimed_atomically_while_corrupt_lock_fails_closed(): void {
			$now      = 1_700_010_000;
			$database = new FakeOptionDatabase();
			$stale    = (string) ( $now - WordPressUpdaterLock::STALE_SECONDS );
			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, $stale, 'off' );

			$lock = new WordPressUpdaterLock( $database, static fn (): int => $now );
			self::assertNull( $lock->current_token() );
			self::assertFalse( $lock->verify( $stale ) );

			$reclaimed = $lock->acquire();
			self::assertIsString( $reclaimed );
			self::assertNotSame( $stale, $reclaimed );
			self::assertSame( $reclaimed, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );

			foreach ( array( '', 'corrupt', '-1', '001700000000', '1700000000.123', '{"lock":1}', "1700000000\n" ) as $corrupt ) {
				$corrupt_db = new FakeOptionDatabase();
				$corrupt_db->seed_option( WordPressUpdaterLock::OPTION_NAME, $corrupt, 'off' );
				$corrupt_lock = new WordPressUpdaterLock( $corrupt_db, static fn (): int => $now );

				self::assertNull( $corrupt_lock->acquire(), 'Corrupt row must fail closed: ' . $corrupt );
				self::assertNull( $corrupt_lock->current_token(), 'Corrupt row must not validate: ' . $corrupt );
				self::assertSame( $corrupt, $corrupt_db->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
			}
		}

		public function test_release_deletes_only_the_exact_owner_token(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$lock     = new WordPressUpdaterLock( $database, static fn (): int => $now );
			$first    = $lock->acquire();
			self::assertIsString( $first );

			$other = $now . '.999999999999999999999999999';
			self::assertFalse( $lock->release( $other ) );
			self::assertSame( $first, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );

			$database->force_option_value( WordPressUpdaterLock::OPTION_NAME, $other );
			self::assertFalse( $lock->verify( $first ) );
			self::assertFalse( $lock->release( $first ) );
			self::assertSame( $other, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
			self::assertTrue( $lock->release( $other ) );
			self::assertSame( array(), $database->rows() );
		}

		public function test_reclaim_retries_when_competing_owner_releases_mid_race(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, (string) $now, 'off' );
			$database->mutate_on_read(
				WordPressUpdaterLock::OPTION_NAME,
				0,
				static function ( FakeOptionDatabase $db ): void {
					$db->delete_option( WordPressUpdaterLock::OPTION_NAME );
				}
			);

			$lock  = new WordPressUpdaterLock( $database, static fn (): int => $now );
			$token = $lock->acquire();
			self::assertIsString( $token );
			self::assertSame( $token, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
		}

		public function test_database_errors_and_invalid_wpdb_fail_closed(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$database->fail_next_with_error( 'Simulated MySQL failure.' );
			$lock = new WordPressUpdaterLock( $database, static fn (): int => $now );

			self::assertNull( $lock->acquire() );
			self::assertSame( array(), $database->rows() );

			$token = $lock->acquire();
			self::assertIsString( $token );
			$database->fail_next_with_error( 'Read failure.' );
			self::assertFalse( $lock->verify( $token ) );

			$database->fail_next_with_error( 'Delete failure.' );
			self::assertFalse( $lock->release( $token ) );
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $database->rows() );

			$invalid_table          = new FakeOptionDatabase();
			$invalid_table->options = 'wp_options; DROP TABLE wp_options';
			$bad_lock               = new WordPressUpdaterLock( $invalid_table, static fn (): int => $now );
			self::assertNull( $bad_lock->acquire() );
			self::assertNull( $bad_lock->current_token() );
			self::assertFalse( $bad_lock->verify( $token ) );
			self::assertFalse( $bad_lock->release( $token ) );

			$missing_methods = new WordPressUpdaterLock( new \stdClass(), static fn (): int => $now );
			self::assertNull( $missing_methods->acquire() );
		}

		public function test_multi_run_shares_lock_only_after_settlement_and_never_with_single_run(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$first    = new WordPressUpdaterLock( $database, static fn (): int => $now );
			$second   = new WordPressUpdaterLock( $database, static fn (): int => $now );

			$token_a = $first->acquire_multi_run();
			self::assertIsString( $token_a );
			// Unsettled multi-run lock blocks overlapping multi-run and single-run acquires.
			self::assertNull( $second->acquire_multi_run() );
			self::assertNull( $second->acquire() );

			$first->mark_multi_run_settled( $token_a );
			// Single-run acquire still fails closed even after settlement.
			self::assertNull( $second->acquire() );
			// Sequential multi-run item reuses the exact verified token.
			$token_b = $second->acquire_multi_run();
			self::assertSame( $token_a, $token_b );

			// First owner releasing keeps the DB lock alive for the second owner.
			self::assertTrue( $first->release_multi_run( $token_a ) );
			self::assertTrue( $second->verify( $token_b ) );
			// Final owner releasing deletes the DB lock row.
			self::assertTrue( $second->release_multi_run( $token_b ) );
			self::assertSame( array(), $database->rows() );
		}

		public function test_failed_multi_run_item_restores_settlement_so_subsequent_bulk_items_proceed(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$item_1   = new WordPressUpdaterLock( $database, static fn (): int => $now );
			$item_2   = new WordPressUpdaterLock( $database, static fn (): int => $now );
			$item_3   = new WordPressUpdaterLock( $database, static fn (): int => $now );

			// Item 1 acquires the bulk lock and settles after install_package completes.
			$token_1 = $item_1->acquire_multi_run();
			self::assertIsString( $token_1 );
			$item_1->mark_multi_run_settled( $token_1 );

			// Item 2 acquires the settled bulk lock, then fails and releases before settling.
			$token_2 = $item_2->acquire_multi_run();
			self::assertSame( $token_1, $token_2 );
			self::assertTrue( $item_2->release_multi_run( $token_2 ) );
			self::assertTrue( $item_1->verify( $token_1 ) );

			// Item 3 must still be able to acquire the shared bulk lock and proceed.
			$token_3 = $item_3->acquire_multi_run();
			self::assertSame( $token_1, $token_3 );
			$item_3->mark_multi_run_settled( $token_3 );

			// Shutdown releases from item 1 and item 3 remove the DB lock cleanly.
			self::assertTrue( $item_1->release_multi_run( $token_1 ) );
			self::assertTrue( $item_3->verify( $token_3 ) );
			self::assertTrue( $item_3->release_multi_run( $token_3 ) );
			self::assertSame( array(), $database->rows() );
		}

		public function test_base_prefix_takes_precedence_over_subsite_options_and_invalid_base_prefix_fails_closed(): void {
			$now          = 1_700_000_000;
			$multisite_db = new class() {
				public string $base_prefix = 'wp_';
				public string $options     = 'wp_2_options';
				public string $last_error  = '';
				/** @var list<string> */
				public array $queried_tables = array();
				/** @var array<string, array<string, string>> */
				public array $tables = array();
				/** @var array<string, array{sql:string,args:list<mixed>}> */
				private array $prepared = array();
				private int $sequence   = 0;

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
					if ( ! isset( $this->tables[ $table ][ $name ] ) ) {
						return null;
					}
					return (object) array( 'option_value' => $this->tables[ $table ][ $name ] );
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

			// Single-site preserves custom $wpdb->options rather than overriding with base_prefix.
			$single_lock  = new WordPressUpdaterLock( $multisite_db, static fn (): int => $now );
			$single_token = $single_lock->acquire();
			self::assertIsString( $single_token );
			self::assertArrayHasKey( 'wp_2_options', $multisite_db->tables );
			self::assertTrue( $single_lock->release( $single_token ) );

			// On multisite, base_prefix / main-site table takes precedence over subsite options, and invalid base_prefix fails closed.
			$GLOBALS['ran_wp_release_updater_test_multisite']    = true;
			$GLOBALS['ran_wp_release_updater_test_blog_id']      = 2;
			$GLOBALS['ran_wp_release_updater_test_main_site_id'] = 1;
			$multisite_db->queried_tables                        = array();
			$lock  = new WordPressUpdaterLock( $multisite_db, static fn (): int => $now );
			$token = $lock->acquire();
			self::assertIsString( $token );
			self::assertArrayHasKey( 'wp_options', $multisite_db->tables );
			self::assertSame( array(), $multisite_db->tables['wp_2_options'] );
			self::assertSame( $token, $multisite_db->tables['wp_options'][ WordPressUpdaterLock::OPTION_NAME ] );
			self::assertTrue( $lock->verify( $token ) );
			self::assertTrue( $lock->release( $token ) );
			self::assertSame( array(), $multisite_db->tables['wp_options'] );
			self::assertSame( array( 'wp_options' ), array_values( array_unique( $multisite_db->queried_tables ) ) );

			// Empty base_prefix is valid and resolves to 'options'.
			$multisite_db->base_prefix    = '';
			$multisite_db->queried_tables = array();
			$empty_prefix_token           = $lock->acquire();
			self::assertIsString( $empty_prefix_token );
			self::assertSame( array( 'options' ), array_values( array_unique( $multisite_db->queried_tables ) ) );
			self::assertTrue( $lock->release( $empty_prefix_token ) );

			// Invalid base_prefix fails closed and never falls back to $wpdb->options.
			$multisite_db->base_prefix    = 'wp_; DROP TABLE wp_options';
			$multisite_db->queried_tables = array();
			self::assertNull( $lock->acquire() );
			self::assertNull( $lock->current_token() );
			self::assertFalse( $lock->verify( $token ) );
			self::assertFalse( $lock->release( $token ) );
			self::assertSame( array(), $multisite_db->queried_tables );
		}

		public function test_multisite_subsite_cache_invalidation_switches_to_main_site_and_restores_current_blog(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$lock     = new WordPressUpdaterLock( $database, static fn (): int => $now );

			$GLOBALS['ran_wp_release_updater_test_multisite']     = true;
			$GLOBALS['ran_wp_release_updater_test_blog_id']       = 2;
			$GLOBALS['ran_wp_release_updater_test_main_site_id']  = 1;
			$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] = 2;
			$GLOBALS['ran_wp_release_updater_test_cache_events']  = array();

			$token = $lock->acquire();
			self::assertIsString( $token );
			self::assertSame( 2, $GLOBALS['ran_wp_release_updater_test_cache_blog_id'] );
			self::assertSame(
				array(
					array( 'switch', 1 ),
					array( 'delete', 1, 'auto_updater.lock', 'options' ),
					array( 'delete', 1, 'notoptions', 'options' ),
					array( 'switch', 2 ),
				),
				$GLOBALS['ran_wp_release_updater_test_cache_events']
			);

			$GLOBALS['ran_wp_release_updater_test_cache_events'] = array();
			self::assertTrue( $lock->release( $token ) );
			self::assertSame( 2, $GLOBALS['ran_wp_release_updater_test_cache_blog_id'] );
			self::assertSame(
				array(
					array( 'switch', 1 ),
					array( 'delete', 1, 'auto_updater.lock', 'options' ),
					array( 'delete', 1, 'notoptions', 'options' ),
					array( 'switch', 2 ),
				),
				$GLOBALS['ran_wp_release_updater_test_cache_events']
			);

			// Main-site operations on multisite invalidate directly without switching blogs.
			$GLOBALS['ran_wp_release_updater_test_blog_id']       = 1;
			$GLOBALS['ran_wp_release_updater_test_cache_blog_id'] = 1;
			$GLOBALS['ran_wp_release_updater_test_cache_events']  = array();
			$main_token = $lock->acquire();
			self::assertIsString( $main_token );
			self::assertSame(
				array(
					array( 'delete', 1, 'auto_updater.lock', 'options' ),
					array( 'delete', 1, 'notoptions', 'options' ),
				),
				$GLOBALS['ran_wp_release_updater_test_cache_events']
			);
			self::assertTrue( $lock->release( $main_token ) );
		}

		public function test_last_failure_reason_distinguishes_lock_and_core_lock_reasons(): void {
			$now      = 1_700_000_000;
			$database = new FakeOptionDatabase();
			$lock     = new WordPressUpdaterLock( $database, static fn (): int => $now );

			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, (string) $now, 'off' );
			self::assertNull( $lock->acquire() );
			self::assertSame( 'lock_held', $lock->last_failure_reason() );

			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, 'corrupted-lock', 'off' );
			self::assertNull( $lock->acquire() );
			self::assertSame( 'lock_token_invalid', $lock->last_failure_reason() );

			$database->delete_option( WordPressUpdaterLock::OPTION_NAME );
			$database->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, (string) $now, 'off' );
			self::assertNull( $lock->acquire() );
			self::assertSame( 'core_lock_held', $lock->last_failure_reason() );

			$database->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, 'corrupted-core-lock', 'off' );
			self::assertNull( $lock->acquire() );
			self::assertSame( 'core_lock_invalid', $lock->last_failure_reason() );

			$database->delete_option( WordPressUpdaterLock::CORE_OPTION_NAME );
			$token = $lock->acquire();
			self::assertIsString( $token );
			self::assertNull( $lock->last_failure_reason() );

			$database->fail_next_with_error( 'Simulated DB read failure.' );
			self::assertFalse( $lock->verify( $token ) );
			self::assertSame( 'lock_storage', $lock->last_failure_reason() );

			$database->fail_next_with_error( 'Simulated DB write failure.' );
			self::assertFalse( $lock->release( $token ) );
			self::assertSame( 'lock_storage', $lock->last_failure_reason() );
			self::assertTrue( $lock->release( $token ) );
			self::assertNull( $lock->last_failure_reason() );
		}

		public function test_shared_multi_run_lock_coordinates_across_prefixed_and_unprefixed_copies(): void {
			$script = tempnam( sys_get_temp_dir(), 'ran-prefixed-lock-' );
			self::assertIsString( $script );
			$code = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
require $root . '/tests/bootstrap.php';
require $root . '/tests/Support/FakeOptionDatabase.php';

// Load a real Strauss/PHP-Scoper-style prefixed copy of WordPressUpdaterLock into the same PHP process.
foreach (
	array(
		'/src/Dependency/WordPressUpdaterLockException.php',
		'/src/Dependency/WordPressUpdaterLock.php',
		'/src/WordPress/WordPressUpdaterLock.php',
	) as $rel
) {
	$src = (string) file_get_contents( $root . $rel );
	$src = preg_replace( '/\A<\?php\s*/', '', $src );
	$src = str_replace( 'declare(strict_types=1);', '', (string) $src );
	$src = str_replace(
		array( 'namespace RAN\\WPReleaseUpdater\\V1\\', 'use RAN\\WPReleaseUpdater\\V1\\' ),
		array( 'namespace AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\', 'use AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\' ),
		$src
	);
	eval( $src );
}

$GLOBALS['ran_cache_clears'] = 0;
$GLOBALS['ran_cache_throw']  = false;
$now      = 1_700_000_000;
$clock    = static fn (): int => $now;
$db       = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase();
$unprefix = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock( $db, $clock );
$prefixed = new \AcmePrefixed\RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock( $db, $clock );

// 1. Unprefixed acquires; prefixed is blocked while unsettled, then reuses once settled, refcounts cleanly.
$t1              = $unprefix->acquire_multi_run();
$blocked_mid     = $prefixed->acquire_multi_run();
$blocked_reason  = $prefixed->last_failure_reason();
$unprefix->mark_multi_run_settled( (string) $t1 );
$t2              = $prefixed->acquire_multi_run();
$rel_prefixed    = $prefixed->release_multi_run( (string) $t2 );
$row_after_first = array_key_exists( 'auto_updater.lock', $db->rows() );
$rel_unprefix    = $unprefix->release_multi_run( (string) $t1 );
$row_after_last  = array_key_exists( 'auto_updater.lock', $db->rows() );

// 2. Reverse direction: prefixed acquires, unprefixed reuses, prefixed releases first, unprefixed releases last with DB fault -> cross-namespace exception caught cleanly.
$p1 = $prefixed->acquire_multi_run();
$prefixed->mark_multi_run_settled( (string) $p1 );
$p2 = $unprefix->acquire_multi_run();
$prefixed->release_multi_run( (string) $p1 );
$db->fail_next_with_error( 'Cross-prefix storage fault.' );
$fault_release = $unprefix->release_multi_run( (string) $p2 );
$fault_reason  = $unprefix->last_failure_reason();
$cleanup_ok    = $unprefix->release( (string) $p2 );

// 3. Stale DB deletion before reuse fails closed and evicts the WeakMap entry.
$s1 = $unprefix->acquire_multi_run();
$unprefix->mark_multi_run_settled( (string) $s1 );
$db->delete_option( 'auto_updater.lock' );
$stale_reuse = $prefixed->acquire_multi_run();

// 4. Cross-prefix failed final release after SQL delete (cache invalidation throws) keeps original cleanup owner reachable on retry through the other copy while refusing reuse.
$GLOBALS['ran_wp_release_updater_multi_run_locks_v1'] = new \WeakMap();
function wp_cache_delete( string $key, string $group = '' ): bool {
	unset( $key, $group );
	if ( $GLOBALS['ran_cache_throw'] ?? false ) {
		throw new \RuntimeException( 'Simulated object cache fault.' );
	}
	++$GLOBALS['ran_cache_clears'];
	return true;
}
$c1 = $unprefix->acquire_multi_run();
$unprefix->mark_multi_run_settled( (string) $c1 );
$c2 = $prefixed->acquire_multi_run();
$unprefix->release_multi_run( (string) $c1 );
$GLOBALS['ran_cache_throw'] = true;
$cache_fail_release         = $prefixed->release_multi_run( (string) $c2 );
$GLOBALS['ran_cache_throw'] = false;
$row_deleted_on_fail        = ! array_key_exists( 'auto_updater.lock', $db->rows() );
$clears_before_retry        = $GLOBALS['ran_cache_clears'];
$prefixed->release_multi_run( (string) $c2 );
$retry_clears_owner         = $GLOBALS['ran_cache_clears'] > $clears_before_retry && null === $prefixed->last_failure_reason();
$entry_cleared_after_retry  = ! isset( $GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] );

// 4b. After a failed final release leaves an owners => 0 entry, acquire_multi_run() must NOT treat it as lock_held or reuse it; it acquires a fresh token cleanly.
$d1 = $unprefix->acquire_multi_run();
$unprefix->mark_multi_run_settled( (string) $d1 );
$d2 = $prefixed->acquire_multi_run();
$unprefix->release_multi_run( (string) $d1 );
$GLOBALS['ran_cache_throw'] = true;
$prefixed->release_multi_run( (string) $d2 );
$GLOBALS['ran_cache_throw'] = false;
$fresh_after_failed_rel     = $unprefix->acquire_multi_run();
$owners_zero_fresh_ok       = is_string( $fresh_after_failed_rel ) && $fresh_after_failed_rel !== $d1 && $unprefix->release_multi_run( $fresh_after_failed_rel );

// 5. Each individual field check in valid_multi_run_entry() rejects single-field malformed entries cleanly, and a spoofed owner passing verify() still fails caller's own $this->verify().
$spoof_owner = new class() {
	public function verify( string $token ): bool { unset( $token ); return true; }
	public function release( string $token ): bool { unset( $token ); return true; }
};
$no_verify_owner = new class() {
	public function release( string $token ): bool { unset( $token ); return true; }
};
$no_release_owner = new class() {
	public function verify( string $token ): bool { unset( $token ); return true; }
};
$valid_tok = $now . '.000000000000000000000000001';
$malformed_cases = array(
	'not_array'          => 'not-an-array',
	'non_string_token'   => array( 'token' => 123, 'owners' => 1, 'settled' => true, 'owner' => $spoof_owner ),
	'empty_token'        => array( 'token' => '', 'owners' => 1, 'settled' => true, 'owner' => $spoof_owner ),
	'non_int_owners'     => array( 'token' => $valid_tok, 'owners' => '1', 'settled' => true, 'owner' => $spoof_owner ),
	'negative_owners'    => array( 'token' => $valid_tok, 'owners' => -1, 'settled' => true, 'owner' => $spoof_owner ),
	'non_bool_settled'   => array( 'token' => $valid_tok, 'owners' => 1, 'settled' => 1, 'owner' => $spoof_owner ),
	'non_object_owner'   => array( 'token' => $valid_tok, 'owners' => 1, 'settled' => true, 'owner' => 'not-obj' ),
	'missing_verify'     => array( 'token' => $valid_tok, 'owners' => 1, 'settled' => true, 'owner' => $no_verify_owner ),
	'missing_release'    => array( 'token' => $valid_tok, 'owners' => 1, 'settled' => true, 'owner' => $no_release_owner ),
);
$malformed_all_ok = true;
foreach ( $malformed_cases as $label => $bad_entry ) {
	// Seed a real DB row matching $valid_tok so a mutant dropping a field check would reuse $valid_tok instead of discarding the malformed entry.
	$db->seed_option( 'auto_updater.lock', $valid_tok, 'off' );
	$GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] = $bad_entry;
	$res_acq = $unprefix->acquire_multi_run();
	// Because the DB row is held and the malformed WeakMap entry was discarded, acquire_multi_run() must fail closed (null, never reusing $valid_tok) and clear the malformed entry.
	if ( null !== $res_acq || isset( $GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] ) ) {
		$malformed_all_ok = false;
	}
	$db->delete_option( 'auto_updater.lock' );
}
$malformed_acq = $unprefix->acquire_multi_run();
$GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] = array( 'token' => $valid_tok, 'owners' => 1, 'settled' => 'nope', 'owner' => $spoof_owner );
$malformed_rel = is_string( $malformed_acq ) ? $unprefix->release_multi_run( $malformed_acq ) : false;

$GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] = array(
	'token'   => $valid_tok,
	'owners'  => 1,
	'settled' => true,
	'owner'   => $spoof_owner,
);
$spoof_rejected = null === $unprefix->acquire_multi_run() && ! isset( $GLOBALS['ran_wp_release_updater_multi_run_locks_v1'][ $db ] );

// 6. Tampered global entry (non-WeakMap) degrades safely without TypeError.
$GLOBALS['ran_wp_release_updater_multi_run_locks_v1'] = 'tampered';
$degraded = $unprefix->acquire_multi_run();
$degraded_rel = is_string( $degraded ) ? $unprefix->release_multi_run( $degraded ) : false;

echo json_encode(
	array(
		'same_token'                => is_string( $t1 ) && $t1 === $t2,
		'blocked_mid'               => $blocked_mid,
		'blocked_reason'            => $blocked_reason,
		'rel_prefixed'              => $rel_prefixed,
		'row_after_first'           => $row_after_first,
		'rel_unprefix'              => $rel_unprefix,
		'row_after_last'            => $row_after_last,
		'reverse_same'              => is_string( $p1 ) && $p1 === $p2,
		'fault_release'             => $fault_release,
		'fault_reason'              => $fault_reason,
		'cleanup_ok'                => $cleanup_ok,
		'stale_reuse'               => $stale_reuse,
		'cache_fail_release'        => $cache_fail_release,
		'row_deleted_on_fail'       => $row_deleted_on_fail,
		'retry_clears_owner'        => $retry_clears_owner,
		'entry_cleared_after_retry' => $entry_cleared_after_retry,
		'owners_zero_fresh_ok'      => $owners_zero_fresh_ok,
		'malformed_ok'              => $malformed_all_ok && is_string( $malformed_acq ) && $malformed_rel,
		'spoof_rejected'            => $spoof_rejected,
		'degraded_ok'               => is_string( $degraded ) && $degraded_rel,
		'rows_empty_final'          => array() === $db->rows(),
	),
	JSON_THROW_ON_ERROR
);
PHP;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated cross-prefix multi-run lock proof script.
			file_put_contents( $script, $code );
			$output = array();
			$status = 0;
			try {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated cross-prefix multi-run lock proof.
				exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $output, $status );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
				unlink( $script );
			}
			self::assertSame( 0, $status, implode( "\n", $output ) );
			$res = json_decode( implode( "\n", $output ), true, 32, JSON_THROW_ON_ERROR );
			self::assertTrue( $res['same_token'] );
			self::assertNull( $res['blocked_mid'] );
			self::assertSame( 'lock_held', $res['blocked_reason'] );
			self::assertTrue( $res['rel_prefixed'] );
			self::assertTrue( $res['row_after_first'] );
			self::assertTrue( $res['rel_unprefix'] );
			self::assertFalse( $res['row_after_last'] );
			self::assertTrue( $res['reverse_same'] );
			self::assertFalse( $res['fault_release'] );
			self::assertSame( 'lock_storage', $res['fault_reason'] );
			self::assertTrue( $res['cleanup_ok'] );
			self::assertNull( $res['stale_reuse'] );
			self::assertFalse( $res['cache_fail_release'] );
			self::assertTrue( $res['row_deleted_on_fail'] );
			self::assertTrue( $res['retry_clears_owner'] );
			self::assertTrue( $res['entry_cleared_after_retry'] );
			self::assertTrue( $res['owners_zero_fresh_ok'] );
			self::assertTrue( $res['malformed_ok'] );
			self::assertTrue( $res['spoof_rejected'] );
			self::assertTrue( $res['degraded_ok'] );
			self::assertTrue( $res['rows_empty_final'] );
		}
	}
}
