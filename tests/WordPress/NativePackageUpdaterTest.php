<?php
declare(strict_types=1);
// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Keep global WordPress stubs and namespaced test code in the same isolated fixture. WordPress stubs must be declared in the global namespace used by production calls.
namespace {
	if ( ! class_exists( 'WP_Error' ) ) {
		// phpcs:ignore Generic.Classes.DuplicateClassName.Found -- This stub must occupy the WordPress global class identity used by production calls. The same foreign stub name is reused behind conditional or isolated-process load boundaries.
		final class WP_Error {
			public function __construct( public string $code, public string $message = '', public mixed $data = '' ) {}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_message(): string {
				return $this->message;
			}
			public function get_error_data(): mixed {
				return $this->data;
			}
		}
	}
	if ( ! class_exists( 'Theme_Upgrader_Skin' ) ) {
		// phpcs:ignore Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- This stub occupies the exact Core skin identity required by the bounded compatibility bridge.
		class Theme_Upgrader_Skin {
			public mixed $result = null;
		}
	}
	if ( ! class_exists( 'Theme_Upgrader' ) ) {
		// phpcs:ignore Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- This stub occupies the exact Core upgrader identity required by the bounded compatibility bridge.
		class Theme_Upgrader {
			public mixed $result = null;
			public Theme_Upgrader_Skin $skin;
			public function __construct() {
				$this->skin = new Theme_Upgrader_Skin();
			}
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The self-contained fixture combines foreign functions/classes with the test harness that exercises them. WordPress calls this global stub by its exact foreign function name.
		function add_filter( string $hook, mixed $callback, int $priority, int $arguments ): void {
			$GLOBALS['ran_wp_release_updater_test_hooks'][] = array( 'filter', $hook, $callback, $priority, $arguments );
		}
	}
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( string $hook, mixed $callback, int $priority, int $arguments ): void {
			$GLOBALS['ran_wp_release_updater_test_hooks'][] = array( 'action', $hook, $callback, $priority, $arguments );
		}
	}
	if ( ! function_exists( 'remove_action' ) ) {
		function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
			$GLOBALS['ran_wp_release_updater_test_removed_hooks'][] = array( 'action', $hook, $callback, $priority );
			return true;
		}
	}
	if ( ! function_exists( 'remove_filter' ) ) {
		function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
			$GLOBALS['ran_wp_release_updater_test_removed_hooks'][] = array( 'filter', $hook, $callback, $priority );
			return true;
		}
	}
	if ( ! function_exists( 'get_current_blog_id' ) ) {
		function get_current_blog_id(): int {
			return is_int( $GLOBALS['ran_wp_release_updater_test_blog_id'] ?? null ) ? $GLOBALS['ran_wp_release_updater_test_blog_id'] : 1;
		}
	}
	require_once dirname( __DIR__ ) . '/Support/WordPressTransientStubs.php';
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( string $hook, mixed ...$arguments ): void {
			if ( 'ran_wp_release_updater_operation_failed_v1' === $hook ) {
				$GLOBALS['ran_wp_release_updater_test_operation_failures'][] = array( $hook, ...$arguments );
				if ( true === ( $GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] ?? false ) ) {
					throw new \RuntimeException( 'Operation failure observer failed.' );
				}
				return;
			}
			$GLOBALS['ran_wp_release_updater_test_observations'][] = array( $hook, ...$arguments );
			if ( true === ( $GLOBALS['ran_wp_release_updater_test_observer_throws'] ?? false ) ) {
				throw new \RuntimeException( 'Observer failed.' );
			}
		}
	}
	if ( ! function_exists( 'doing_action' ) ) {
		function doing_action( string $hook ): bool {
			return ( $GLOBALS['ran_wp_release_updater_test_doing_action'] ?? null ) === $hook;
		}
	}
}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound, Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden -- This fixture colocates foreign global stubs and namespaced test or injected provider seams. Keep global WordPress stubs and namespaced test code in the same isolated fixture.
namespace RAN\WPReleaseUpdater\V1\Tests\WordPress {
	require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';
	require_once dirname( __DIR__ ) . '/Support/ControllableReleaseAdapter.php';
	use PHPUnit\Framework\TestCase;
	use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
	use RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility;
	use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
	use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
	use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
	use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
	use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
	use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
	use RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock;
	use RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter;
	use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep the conditional WordPress stub and its test class in the same self-contained fixture.
	final class NativePackageUpdaterTest extends TestCase {
		/** @var list<string> */
		private array $paths = array();
		/** @var list<string> */
		private array $links = array();
		private string $temporary_directory;

		#[\PHPUnit\Framework\Attributes\DataProvider( 'reported_destination_cases' )]
		public function test_ordinary_native_install_verifies_the_resolved_reported_destination( string $route, string $outcome ): void {
			list( $updater ) = $this->subject();
			$prepared        = $this->prepare_install( $updater, null, $route );
			$updater->finalize_pending_install();
			$verified = 'verified_success' === $outcome;
			self::assertSame( $verified, ( new \ReflectionMethod( $updater, 'installed_destination_matches' ) )->invoke( $updater, $prepared['destination'] ) );
			self::assertSame( $verified, in_array( 'update_completed', $updater->diagnostics(), true ) );
			self::assertSame( ! $verified, in_array( 'outcome_uncertain', $updater->diagnostics(), true ) );
			self::assertSame( $verified ? null : 'outcome_uncertain', $updater->status()['failure_code'] );
			self::assertSame( $outcome, $this->retained_outcome( $updater )['outcome'] );
			self::assertFileExists( $this->installed_directory() . '/package.php' );
		}
		/** @return array<string,array{string,string}> */
		public static function reported_destination_cases(): array {
			return array(
				'registered destination'        => array( 'registered', 'verified_success' ),
				'symlinked plugin root'         => array( 'symlinked_root', 'verified_success' ),
				'alternate same-slug directory' => array( 'alternate_directory', 'uncertain' ),
				'symlinked package leaf'        => array( 'symlinked_leaf', 'uncertain' ),
			);
		}

		public function test_acquisition_failure_is_retained_in_status_releases_lock_and_is_replaced_by_verified_success(): void {
			list( $updater, $adapter, $database )   = $this->subject();
			$offer                                  = $this->offer( $updater );
			$adapter->acquire_outcomes['release:2'] = new \RuntimeException( 'Private transport detail.' );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertSame( array(), $database->rows() );
			$updater->finalize_pending_install();
			$failed = $this->retained_outcome( $updater );
			self::assertSame( 'acquisition_failed', $failed['outcome'] );
			self::assertSame( 'release_updater', $failed['source'] );
			self::assertNull( $failed['wordpress_code'] );
			self::assertSame( 'release:2', $failed['release_identity'] );
			self::assertSame( '2.0.0', $failed['version'] );
			self::assertNull( $failed['last_observed_step'] );
			self::assertIsInt( $failed['recorded_at'] );
			$updater->refresh();
			self::assertSame( 'acquisition_failed', $this->retained_outcome( $updater )['outcome'] );
			unset( $adapter->acquire_outcomes['release:2'] );
			$this->complete( $updater );
			$after = $this->retained_outcome( $updater );
			self::assertSame( 'verified_success', $after['outcome'] );
			self::assertSame( 'completion_observed', $after['last_observed_step'] );
			self::assertIsInt( $after['recorded_at'] );
			self::assertSame( array(), $database->rows() );
		}

		public function test_native_wordpress_reference_is_unchanged_screened_and_never_includes_message(): void {
			foreach ( array(
				'copy_failed_copy_dir' => 'copy_failed_copy_dir',
				'future.error-code'    => 'future.error-code',
				'secret_orchid'        => null,
				'ghp_example'          => null,
				'token_expired'        => null,
			) as $code => $expected ) {
				list( $updater, , $database ) = $this->subject();
				$this->prepare_install( $updater );
				$updater->capture_install_package_result( new \WP_Error( $code, 'Private message and path must not persist.' ), $this->extra() );
				$updater->finalize_pending_install();
				$record = $this->retained_outcome( $updater );
				self::assertSame( 'unverified_install_result', $record['outcome'] );
				// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
				self::assertSame( 'wordpress', $record['source'] );
				self::assertSame( $expected, $record['wordpress_code'] );
				self::assertSame( array( 'outcome', 'source', 'wordpress_code', 'release_identity', 'version', 'last_observed_step', 'recorded_at' ), array_keys( $record ) );
				self::assertSame( array(), $database->rows() );
			}
		}

		public function test_unobserved_unpack_termination_keeps_uncertainty_and_last_observed_step(): void {
			foreach ( array( false, true ) as $extraction_observed ) {
				list( $updater, , $database ) = $this->subject();
				$offer                        = $this->offer( $updater );
				$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $archive );
				if ( $extraction_observed ) {
					$updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 );
				}
				$updater->finalize_pending_install();
				$record = $this->retained_outcome( $updater );
				self::assertSame( 'uncertain', $record['outcome'] );
				self::assertSame( 'release_updater', $record['source'] );
				self::assertNull( $record['wordpress_code'] );
				self::assertSame( $extraction_observed ? 'extraction_admitted' : 'archive_admitted', $record['last_observed_step'] );
				self::assertSame( array(), $database->rows() );
			}
		}

		public function test_background_fatal_result_is_attributed_only_after_observed_install(): void {
			list( $updater, , $database ) = $this->subject( 'automatic' );
			$this->prepare_install( $updater );
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'ordinary/ordinary.php' ),
							'result' => new \WP_Error( 'unrelated', 'Private.' ),
						),
					),
				)
			);
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'package/package.php' ),
							'result' => new \WP_Error( 'plugin_update_fatal_error_rollback_failed', 'Private.' ),
						),
					),
				)
			);
			$updater->finalize_pending_install();
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
			self::assertSame( 'wordpress', $this->retained_outcome( $updater )['source'] );
			self::assertSame( 'plugin_update_fatal_error_rollback_failed', $this->retained_outcome( $updater )['wordpress_code'] );
			self::assertNotSame( 'verified_success', $this->retained_outcome( $updater )['outcome'] );
			self::assertSame( array(), $database->rows() );
		}

		public function test_core_automatic_error_prevents_host_success_when_candidate_bytes_remain(): void {
			$reported        = array();
			list( $updater ) = $this->subject(
				'automatic',
				operation_guard: static fn(): bool => true,
				native_mutation_begin: static fn(): string => 'owner',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$reported ): void {
					unset( $owner, $type, $identity );
					$reported[] = $outcome;
				}
			);
			$this->prepare_install( $updater );
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'package/package.php' ),
							'result' => new \WP_Error( 'plugin_update_fatal_error_rollback_failed', 'Private.' ),
						),
					),
				)
			);
			$updater->finalize_pending_install();
			$updater->finalize_pending_install();
			self::assertSame( array( 'uncertain' ), $reported );
			self::assertFileExists( $this->installed_directory() . '/package.php' );
			self::assertSame( 'plugin_update_fatal_error_rollback_failed', $this->retained_outcome( $updater )['wordpress_code'] );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
		}

		public function test_pre_install_and_source_errors_preserve_incoming_wordpress_error_and_keep_foreign_reference(): void {
			foreach ( array( 'pre_install', 'source' ) as $stage ) {
				list( $updater, , $database ) = $this->subject();
				$offer                        = $this->offer( $updater );
				$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $archive );
				$updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 );
				$error  = new \WP_Error( 'foreign_guard_refused', 'Private detail.' );
				$result = 'pre_install' === $stage ? $updater->filter_pre_install( $error, $this->extra() ) : $updater->filter_source_selection( $error, '/tmp', null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $result );
				self::assertSame( $error, $result );
				// WordPress Core passes the same WP_Error through upgrader_install_package_result next.
				$final = $updater->capture_install_package_result( $result, $this->extra() );
				self::assertSame( $error, $final );
				self::assertNotContains( 'unverified_install_result', $updater->diagnostics() );
				$updater->finalize_pending_install();
				self::assertSame( 'foreign_guard_refused', $this->retained_outcome( $updater )['wordpress_code'] );
				self::assertSame( 'extraction_admitted', $this->retained_outcome( $updater )['last_observed_step'] );
				self::assertSame( array(), $database->rows() );
			}
		}

		public function test_opaque_reference_uses_the_same_64_byte_screen_without_normalising(): void {
			$maximum = str_repeat( 'g_', 31 ) . 'gg';
			foreach ( array(
				$maximum                               => $maximum,
				$maximum . 'g'                         => null,
				'future.error-code'                    => 'future.error-code',
				' mixed_code'                          => null,
				'ran_wp_release_updater_foreign_error' => 'ran_wp_release_updater_foreign_error',
			) as $code => $expected ) {
				list( $updater, , $database ) = $this->subject();
				$this->prepare_install( $updater );
				$updater->capture_install_package_result( new \WP_Error( $code, 'Private detail.' ), $this->extra() );
				self::assertSame( $expected, $this->retained_outcome( $updater )['wordpress_code'] );
				// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
				self::assertSame( 'wordpress', $this->retained_outcome( $updater )['source'] );
				self::assertSame( array(), $database->rows() );
			}
		}

		public function test_working_copy_refusal_retains_the_offered_release_without_acquiring_it(): void {
			list( $updater, $adapter, $database ) = $this->subject();
			$offer                                = $this->offer( $updater );
			$this->working_copy_marker();
			$calls = $adapter->acquire_calls;
			$updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertSame( 'target_is_working_copy', $this->retained_outcome( $updater )['outcome'] );
			self::assertSame( 'release:2', $this->retained_outcome( $updater )['release_identity'] );
			self::assertNull( $this->retained_outcome( $updater )['last_observed_step'] );
			self::assertSame( $calls, $adapter->acquire_calls );
			self::assertSame( array(), $database->rows() );
		}

		public function test_automatic_observation_is_passive_after_authority_loss_without_a_native_owner(): void {
			$live                         = true;
			list( $updater, , $database ) = $this->subject(
				operation_guard: static function () use ( &$live ): bool {
					return $live;
				}
			);
			$this->prepare_install( $updater );
			$live = false;
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'package/package.php' ),
							'result' => new \WP_Error( 'late_foreign_error', 'Private.' ),
						),
					),
				)
			);
			$updater->finalize_pending_install();
			self::assertSame( 'release_updater', $this->retained_outcome( $updater )['source'] );
			self::assertSame( 'runtime_liveness_lost', $this->retained_outcome( $updater )['outcome'] );
			self::assertSame( array(), $database->rows() );
		}

		public function test_standalone_automatic_update_reuses_core_lock_and_fails_closed_when_absent_or_corrupt(): void {
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'wp_maybe_auto_update';
			// Absent Core lock fails closed without writing a lock row.
			list( $missing, $missing_adapter, $missing_db ) = $this->subject( 'automatic' );
			$offer = $this->offer( $missing );
			$reply = $missing->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $reply );
			self::assertSame( 'ran_wp_release_updater_binding_fence_lost', $reply->get_error_code() );
			self::assertSame( array(), $missing_db->rows() );
			self::assertSame( 0, $missing_adapter->acquire_calls );

			// Corrupt Core lock fails closed without modifying the row.
			list( $corrupt, , $corrupt_db ) = $this->subject( 'automatic' );
			$corrupt_offer                  = $this->offer( $corrupt );
			$corrupt_db->seed_option( WordPressUpdaterLock::OPTION_NAME, 'corrupt-value', 'off' );
			$corrupt_reply = $corrupt->filter_pre_download( false, $corrupt_offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $corrupt_reply );
			self::assertSame( 'corrupt-value', $corrupt_db->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );

			// Active Core integer lock is reused and NEVER deleted on finalization.
			list( $auto, , $auto_db ) = $this->subject( 'automatic' );
			$core_token               = (string) time();
			$auto_db->seed_option( WordPressUpdaterLock::OPTION_NAME, $core_token, 'off' );
			$this->complete( $auto );
			self::assertSame( $core_token, $auto_db->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
		}

		public function test_borrowed_lock_automatic_install_finalizes_during_automatic_updates_complete_before_core_releases_lock(): void {
			$GLOBALS['ran_wp_release_updater_test_doing_action']  = 'wp_maybe_auto_update';
			$GLOBALS['ran_wp_release_updater_test_removed_hooks'] = array();
			list( $updater, , $database )                         = $this->subject( 'automatic' );
			$core_token = (string) time();
			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, $core_token, 'off' );

			$this->prepare_install( $updater );

			// Core fires automatic_updates_complete while auto_updater.lock is still held.
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'package/package.php' ),
							'result' => true,
						),
					),
				)
			);

			// Finalization succeeded synchronously before Core deleted auto_updater.lock, leaving Core's lock intact.
			self::assertSame( $core_token, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
			self::assertSame( 'verified_success', $this->retained_outcome( $updater )['outcome'] );
			self::assertContains( 'update_completed', $updater->diagnostics() );
			self::assertNull( $updater->status()['failure_code'] );
			$headers = ( new \ReflectionProperty( NativePackageUpdater::class, 'headers' ) )->getValue( $updater );
			self::assertSame( '2.0.0', $headers['Version'] );
			self::assertSame(
				array(
					array( 'action', 'shutdown', array( $updater, 'finalize_pending_install' ), PHP_INT_MAX ),
				),
				$GLOBALS['ran_wp_release_updater_test_removed_hooks']
			);

			// Core releases auto_updater.lock before returning, and PHP shutdown runs later as a no-op.
			$database->delete_option( WordPressUpdaterLock::OPTION_NAME );
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'shutdown';
			$updater->finalize_pending_install();

			self::assertSame( array(), $database->rows() );
			self::assertSame( 'verified_success', $this->retained_outcome( $updater )['outcome'] );
			self::assertNull( $updater->status()['failure_code'] );
		}

		public function test_borrowed_lock_automatic_install_records_wordpress_error_when_automatic_updates_complete_reports_failure(): void {
			$GLOBALS['ran_wp_release_updater_test_doing_action']  = 'wp_maybe_auto_update';
			$GLOBALS['ran_wp_release_updater_test_removed_hooks'] = array();
			list( $updater, , $database )                         = $this->subject( 'automatic' );
			$core_token = (string) time();
			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, $core_token, 'off' );

			$this->prepare_install( $updater );

			// Core (or rollback) attaches a WP_Error result before firing automatic_updates_complete while lock is held.
			$updater->observe_automatic_results(
				array(
					'plugin' => array(
						(object) array(
							'item'   => (object) array( 'plugin' => 'package/package.php' ),
							'result' => new \WP_Error( 'plugin_update_fatal_error_rollback_failed', 'Private.' ),
						),
					),
				)
			);

			// Core's lock remains intact; outcome is recorded as unverified_install_result with source 'WordPress'.
			self::assertSame( $core_token, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
			$record = $this->retained_outcome( $updater );
			self::assertSame( 'unverified_install_result', $record['outcome'] );
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
			self::assertSame( 'wordpress', $record['source'] );
			self::assertSame( 'plugin_update_fatal_error_rollback_failed', $record['wordpress_code'] );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			$headers = ( new \ReflectionProperty( NativePackageUpdater::class, 'headers' ) )->getValue( $updater );
			self::assertSame( '1.0.0', $headers['Version'] );
			self::assertSame(
				array(
					array( 'action', 'shutdown', array( $updater, 'finalize_pending_install' ), PHP_INT_MAX ),
				),
				$GLOBALS['ran_wp_release_updater_test_removed_hooks']
			);

			// Core releases auto_updater.lock before returning, and PHP shutdown runs later as a no-op.
			$database->delete_option( WordPressUpdaterLock::OPTION_NAME );
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'shutdown';
			$updater->finalize_pending_install();

			self::assertSame( array(), $database->rows() );
			self::assertSame( 'unverified_install_result', $this->retained_outcome( $updater )['outcome'] );
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
			self::assertSame( 'wordpress', $this->retained_outcome( $updater )['source'] );
		}

		public function test_failed_download_paths_always_release_updater_lock_without_orphan_rows(): void {
			// Inspect failure during refresh_download_binding releases auto_updater.lock immediately.
			list( $inspect_fail, $inspect_adapter, $inspect_db ) = $this->subject();
			$offer = $this->offer( $inspect_fail );
			$inspect_adapter->inspect_outcomes['release:2'] = new \RuntimeException( 'Inspect boom.' );
			self::assertInstanceOf( \WP_Error::class, $inspect_fail->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertSame( array(), $inspect_db->rows() );

			// Remote release drift during refresh_download_binding releases auto_updater.lock immediately.
			list( $drift, $drift_adapter, $drift_db, $descriptor ) = $this->subject();
			$drift_offer = $this->offer( $drift );
			$changed     = $descriptor->to_array();
			unset( $changed['fingerprint'] );
			$changed['commit_identity']        = 'commit:drifted';
			$drift_adapter->inspect_descriptor = IdentityDescriptor::create( $changed );
			self::assertInstanceOf( \WP_Error::class, $drift->filter_pre_download( false, $drift_offer['package'], null, $this->extra() ) );
			self::assertSame( array(), $drift_db->rows() );

			// Acquire failure releases auto_updater.lock immediately.
			list( $acquire_fail, $acquire_adapter, $acquire_db ) = $this->subject();
			$acquire_offer                                       = $this->offer( $acquire_fail );
			$acquire_adapter->acquire_outcomes['release:2']      = new \RuntimeException( 'Download failed.' );
			self::assertInstanceOf( \WP_Error::class, $acquire_fail->filter_pre_download( false, $acquire_offer['package'], null, $this->extra() ) );
			self::assertSame( array(), $acquire_db->rows() );
		}

		public function test_reentrant_download_refusal_does_not_become_the_pending_installs_cause(): void {
			$updater         = null;
			list( $updater ) = $this->subject(
				operation_guard: static fn(): bool => true,
				native_mutation_begin: function () use ( &$updater ): string {
					self::assertInstanceOf( NativePackageUpdater::class, $updater );
					$updater->filter_pre_download( false, '', null, $this->extra() );
					return 'owner';
				},
				native_mutation_complete: static function (): void {}
			);
			$offer           = $this->offer( $updater );
			$archive         = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			$updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 );
			$updater->filter_pre_install( true, $this->extra() );
			$updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() );
			$updater->finalize_pending_install();
			self::assertSame( 'uncertain', $this->retained_outcome( $updater )['outcome'] );
		}

		public function test_working_copy_is_refused_before_acquisition_on_manual_and_automatic_updates(): void {
			foreach ( array( 'manual', 'automatic' ) as $mode ) {
				list( $updater, $adapter, $database ) = $this->subject( $mode );
				$offer                                = $this->offer( $updater );
				$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'automatic' === $mode ? 'wp_maybe_auto_update' : null;
				if ( 'automatic' === $mode ) {
					$database->seed_option( WordPressUpdaterLock::OPTION_NAME, (string) time(), 'off' );
				}
				$this->working_copy_marker();
				$calls  = $adapter->acquire_calls;
				$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $result );
				self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code );
				self::assertSame( 'target_is_working_copy', $updater->status()['failure_code'] );
				self::assertContains( 'target_is_working_copy', $updater->diagnostics() );
				self::assertSame( $calls, $adapter->acquire_calls );
			}
		}

		public function test_marker_created_after_download_is_refused_before_install_and_source_handoff(): void {
			foreach ( array( 'pre_install', 'source_selection' ) as $boundary ) {
				list( $updater ) = $this->subject();
				$offer           = $this->offer( $updater );
				$archive         = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $archive );
				self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
				if ( 'source_selection' === $boundary ) {
					self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
				}
				$marker = $this->working_copy_marker();
				$stage  = $this->staged();
				$result = 'pre_install' === $boundary
					? $updater->filter_pre_install( true, $this->extra() )
					: $updater->filter_source_selection( $stage, '/tmp', null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $result );
				self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code );
				self::assertSame( $result, $updater->capture_install_package_result( $result, $this->extra() ) );
				self::assertFileDoesNotExist( $archive );
				self::assertFileExists( $marker );
				$updater->finalize_pending_install();
				self::assertSame( 'target_is_working_copy', $updater->status()['failure_code'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove this test-owned marker between independent lifecycle attempts.
				unlink( $marker );
			}
		}

		public function test_marker_created_by_final_admission_is_checked_before_native_mutation(): void {
			$control         = new class() {
				public bool $create_marker = false;
				public bool $began         = false;
			};
			list( $updater ) = $this->subject(
				operation_guard: static fn(): bool => true,
				native_mutation_begin: static function () use ( $control ): string {
					$control->began = true;
					return 'owner';
				},
				native_mutation_complete: static function (): void {},
				descriptor_admission: function () use ( $control ): bool {
					if ( $control->create_marker ) {
						$this->working_copy_marker();
					}
					return true;
				}
			);
			$offer           = $this->offer( $updater );
			$archive         = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$control->create_marker = true;
			$result                 = $updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code );
			self::assertFalse( $control->began );
			self::assertFileDoesNotExist( $archive );
		}

		private function working_copy_marker(): string {
			$directory     = $this->installed_directory();
			$marker        = $directory . '/.git';
			$this->paths[] = $marker;
			if ( ! is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the actual installed-target fixture directory.
				mkdir( $directory, 0700 );
				$this->paths[] = $directory;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a real Git working-copy marker rather than mocking detection.
			file_put_contents( $marker, 'gitdir: separate-metadata' );
			return $marker;
		}

		public function test_marker_created_by_native_begin_is_refused(): void {
			$observed                     = new class() {
				public ?string $outcome = null;
				public ?string $owner   = null;
				public int $completions = 0;
			};
			list( $updater, , $database ) = $this->subject(
				operation_guard: static fn(): bool => true,
				native_mutation_begin: function (): string {
					$this->working_copy_marker();
					return 'owner';
				},
				native_mutation_complete: static function ( string $owner, string $target_type, string $identity, string $outcome ) use ( $observed ): void {
					unset( $target_type, $identity );
					$observed->owner   = $owner;
					$observed->outcome = $outcome;
					++$observed->completions;
				}
			);
			$offer                        = $this->offer( $updater );
			$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$stage  = $this->staged();
			$result = $updater->filter_source_selection( $stage, '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code );
			self::assertSame( $result, $updater->capture_install_package_result( $result, $this->extra() ) );
			$updater->finalize_pending_install();
			self::assertSame( 'target_is_working_copy', $updater->status()['failure_code'] );
			self::assertSame( 'uncertain', $observed->outcome );
			self::assertSame( 1, $observed->completions );
			self::assertSame( 'owner', $observed->owner );
			self::assertFileDoesNotExist( $archive );
			self::assertTrue( is_file( $this->installed_directory() . '/.git' ) );
			self::assertSame( 'target_is_working_copy', $this->retained_outcome( $updater )['outcome'] );
			self::assertSame( array(), $database->rows() );
		}
		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function setUp(): void {
			$this->temporary_directory = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp/native-package-updater-' . bin2hex( random_bytes( 6 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
			mkdir( $this->temporary_directory, 0700, true );
			$GLOBALS['ran_wp_release_updater_test_observations']             = array();
			$GLOBALS['ran_wp_release_updater_test_observer_throws']          = false;
			$GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] = false;
			$GLOBALS['ran_wp_release_updater_test_hooks']                    = array();
			$GLOBALS['ran_wp_release_updater_test_removed_hooks']            = array();
			$GLOBALS['ran_wp_release_updater_test_filter_callbacks']         = array();
			$GLOBALS['ran_wp_release_updater_test_doing_action']             = null;
			$GLOBALS['ran_wp_release_updater_test_deleted_transients']       = array();
			$GLOBALS['ran_wp_release_updater_test_site_transients']          = array();
			$GLOBALS['ran_wp_release_updater_test_set_transients']           = array();
			$GLOBALS['ran_wp_release_updater_test_transient_filters']        = array();
		}
		// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
		protected function tearDown(): void {
			foreach ( $this->links as $link ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown removes only the link entry, never its target, before directory cleanup.
				@unlink( $link );
			}
			foreach ( $this->paths as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
					@unlink( $path );
				}
				if ( is_dir( $path ) ) {
					$fixture_entries = glob( $path . '/*' );
					foreach ( $fixture_entries ? $fixture_entries : array() as $child_path ) {
						// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
						@unlink( $child_path );
					}
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
					@rmdir( $path );
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@rmdir( $this->temporary_directory );
		}
		public function test_observation_captures_actual_check(): void {
			list( $updater, $adapter ) = $this->subject();
			$this->offer( $updater );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_started_v1', $events[0][0] );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $events[0][1]['check_id'] );
			self::assertSame( $events[0][1]['check_id'], $events[1][1]['check_id'] );
			self::assertSame( 'succeeded', $events[1][1]['status'] );
			self::assertSame( 'update_available', $events[1][1]['reason'] );
			self::assertSame( 1, $adapter->list_calls );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$updater->refresh();
			$updater->filter_update( false, array(), 'unrelated/unrelated.php', array() );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_observations'] );
		}

		public function test_throwing_start_listener_aborts_before_provider_work(): void {
			list( $updater, $adapter )                              = $this->subject();
			$GLOBALS['ran_wp_release_updater_test_observer_throws'] = true;
			try {
				$this->offer( $updater );
				self::fail( 'Listener exception must escape the native check.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'Observer failed.', $failure->getMessage() );
			}
			self::assertSame( 0, $adapter->list_calls );
			self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_observations'] );
		}

		public function test_provider_failure_after_start_dispatches_failed_completion_without_db_lock(): void {
			list( $updater, $adapter, $database )   = $this->subject( native_discovery_reuse: true );
			$adapter->inspect_outcomes['release:2'] = new \RuntimeException( 'Unexpected provider failure.' );
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( array(), $database->rows() );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_started_v1', $events[0][0] );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame( 'failed', $events[1][1]['status'] );
		}

		public function test_reused_discovery_emits_no_fresh_check(): void {
			list( $updater, $adapter ) = $this->subject( native_discovery_reuse: true );
			$this->offer( $updater );
			self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'] );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$this->offer( $updater );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_observations'] );
			self::assertSame( 1, $adapter->list_calls );
			$updater->refresh();
			$this->offer( $updater );
			self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'] );
			self::assertSame( 2, $adapter->list_calls );
		}

		public function test_descriptor_admission_rejects_fresh_and_reused_offers_without_acquisition(): void {
			$admit                     = true;
			list( $updater, $adapter ) = $this->subject(
				native_discovery_reuse: true,
				descriptor_admission: static function ( IdentityDescriptor $descriptor ) use ( &$admit ): bool {
					unset( $descriptor );
					return $admit;
				}
			);
			$offer                     = $this->offer( $updater );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			$admit = false;
			self::assertFalse(
				$updater->filter_update(
					array( 'package' => $offer['package'] ),
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'candidate_admission_rejected', $updater->status()['candidate_validation_code'] );
		}

		public function test_descriptor_admission_removes_unprovable_or_rejected_cached_offer(): void {
			$admit           = true;
			list( $updater ) = $this->subject(
				descriptor_admission: static function ( IdentityDescriptor $descriptor ) use ( &$admit ): bool {
					unset( $descriptor );
					return $admit;
				}
			);
			$offer           = $this->offer( $updater );
			$transient       = (object) array( 'response' => array( 'package/package.php' => (object) array( 'package' => $offer['package'] ) ) );
			$unprovable      = (object) array( 'response' => array( 'package/package.php' => (object) array( 'package' => 'https://example.test/archive.zip' ) ) );
			self::assertSame( $unprovable, $updater->filter_cached_update( $unprovable ) );
			self::assertArrayNotHasKey( 'package/package.php', $unprovable->response );
			$admit = false;
			self::assertSame( $transient, $updater->filter_cached_update( $transient ) );
			self::assertArrayNotHasKey( 'package/package.php', $transient->response );
		}

		/** @return array<string,array{string}> */
		public static function blocked_policies(): array {
			return array(
				'disabled'   => array( 'disabled' ),
				'forced-off' => array( 'forced-off' ),
			);
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_policies' )]
		public function test_blocked_policy_plugin_information_does_no_discovery_lease_or_token_work( string $mode ): void {
			list( $updater, $adapter, $database ) = $this->subject( $mode );
			$sentinel                             = (object) array( 'slug' => 'other' );
			$result                               = $updater->filter_plugin_information( $sentinel, 'plugin_information', (object) array( 'slug' => 'ran-wp-release-updater-' . substr( hash( 'sha256', "plugin\0package/package.php" ), 0, 24 ) ) );
			self::assertSame( $sentinel, $result );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( array(), $database->rows() );
			self::assertSame( array(), $database->prepared_sql() );
			self::assertSame( array(), $database->read_option_names() );
		}

		public function test_manual_policy_plugin_information_still_offers_a_download_token(): void {
			list( $updater ) = $this->subject();
			$result          = $updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => 'ran-wp-release-updater-' . substr( hash( 'sha256', "plugin\0package/package.php" ), 0, 24 ) ) );
			self::assertInstanceOf( \stdClass::class, $result );
			self::assertNotSame( '', $result->download_link ?? '' );
			self::assertSame( '', $result->requires ?? null );
			self::assertSame( '', $result->requires_php ?? null );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_policies' )]
		public function test_blocked_policy_pre_download_refuses_without_discovery_lease_or_acquisition( string $mode ): void {
			list( $updater, $adapter, $database, $descriptor ) = $this->subject( $mode );
			// A token this target's own binding accepts, so only the policy gate stands between it and acquisition.
			$package = ( new \ReflectionMethod( $updater, 'token' ) )->invoke( $updater, $descriptor );
			self::assertIsString( $package );
			$result = $updater->filter_pre_download( false, $package, null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_policy_blocked', $result->code );
			self::assertContains( 'policy_blocked', $updater->diagnostics() );
			$earlier = new \WP_Error( 'earlier', 'Earlier failure.' );
			self::assertSame( $earlier, $updater->filter_pre_download( $earlier, $package, null, $this->extra() ) );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( array(), $database->rows() );
			self::assertSame( array(), $database->prepared_sql() );
			self::assertSame( array(), $database->read_option_names() );
		}

		public function test_blocked_policy_pre_download_ignores_other_packages(): void {
			list( $updater ) = $this->subject( 'disabled' );
			self::assertFalse( $updater->filter_pre_download( false, 'https://example.test/a.zip', null, array( 'plugin' => 'other/other.php' ) ) );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_policies' )]
		public function test_blocked_policy_pre_download_refuses_a_non_token_package_for_the_same_target( string $mode ): void {
			list( $updater, $adapter ) = $this->subject( $mode );
			$result                    = $updater->filter_pre_download( false, 'https://example.test/a.zip', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_policies' )]
		public function test_blocked_policy_drops_a_cached_offer_made_under_an_earlier_policy( string $mode ): void {
			list( $manual ) = $this->subject();
			$earlier        = $this->offer( $manual )['package'];
			foreach ( array( null, static fn(): bool => true ) as $admission ) {
				list( $updater, $adapter, $database, $descriptor ) = $this->subject( $mode, descriptor_admission: $admission );
				// A token the entry's own binding would still accept, as an earlier policy could have cached it.
				$package = ( new \ReflectionMethod( $updater, 'token' ) )->invoke( $updater, $descriptor );
				self::assertIsString( $package );
				self::assertNotSame( $earlier, $package );
				$transient = (object) array(
					'response' => array(
						'package/package.php' => (object) array( 'package' => $package ),
						'other/other.php'     => (object) array( 'package' => 'https://example.test/other.zip' ),
					),
				);
				self::assertSame( $transient, $updater->filter_cached_update( $transient ) );
				self::assertSame( array( 'other/other.php' ), array_keys( $transient->response ) );
				self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
				self::assertSame( array(), $database->rows() );
				self::assertSame( array(), $database->read_option_names() );
			}
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'blocked_policies' )]
		public function test_blocked_policy_registers_the_cached_filter_without_a_descriptor_admission( string $mode ): void {
			list( $updater ) = $this->subject( $mode );
			$updater->register();
			$hooks = array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 );
			self::assertContains( 'site_transient_update_plugins', $hooks );
		}

		public function test_cached_filter_preserves_legacy_offers_without_descriptor_admission(): void {
			list( $updater ) = $this->subject();
			$updater->register();
			self::assertContains( 'site_transient_update_plugins', array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 ) );
			$transient = (object) array( 'response' => array( 'package/package.php' => (object) array( 'package' => $this->offer( $updater )['package'] ) ) );
			self::assertSame( $transient, $updater->filter_cached_update( $transient ) );
			self::assertArrayHasKey( 'package/package.php', $transient->response );
		}

		public function test_descriptor_admission_requires_literal_true_and_fails_closed_on_throw(): void {
			foreach ( array( false, 'true', new \RuntimeException( 'Rejected.' ) ) as $outcome ) {
				list( $updater, $adapter ) = $this->subject(
					descriptor_admission: static function ( IdentityDescriptor $descriptor ) use ( $outcome ): mixed {
						unset( $descriptor );
						if ( $outcome instanceof \RuntimeException ) {
							throw $outcome;
						}
						return $outcome;
					}
				);
				self::assertFalse(
					$updater->filter_update(
						array( 'package' => 'stale' ),
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			}
		}

		public function test_descriptor_admission_flip_after_acquisition_blocks_native_mutation(): void {
			$admit           = true;
			$begins          = 0;
			list( $updater ) = $this->subject(
				descriptor_admission: static function ( IdentityDescriptor $descriptor ) use ( &$admit ): bool {
					unset( $descriptor );
					return $admit;
				},
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static function () use ( &$begins ): string {
					++$begins;
					return 'owner';
				},
				native_mutation_complete: static function (): void {}
			);
			$offer           = $this->offer( $updater );
			$archive         = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$admit = false;
			self::assertInstanceOf( \WP_Error::class, $updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() ) );
			self::assertSame( 0, $begins );
		}

		public function test_only_complete_listing_establishes_no_candidates(): void {
			foreach ( array( false, true ) as $exhausted ) {
				list( $updater, $adapter )                           = $this->subject();
				$adapter->list_response                              = array(
					'candidates'       => array(),
					'search_exhausted' => $exhausted,
					'not_modified'     => false,
				);
				$GLOBALS['ran_wp_release_updater_test_observations'] = array();
				self::assertFalse(
					$updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				$events = $GLOBALS['ran_wp_release_updater_test_observations'];
				self::assertSame( $exhausted ? 'search_exhausted' : 'no_candidates', $events[1][1]['reason'] );
				self::assertSame( $exhausted ? 'search_exhausted' : null, $updater->status()['candidate_validation_code'] );
			}
		}

		public function test_complete_valid_older_listing_establishes_no_newer_candidate(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$candidate                                = $this->candidate( $descriptor );
			$candidate['version']                     = '0.9.0';
			$adapter->list_response                   = array(
				'candidates'       => array( $candidate ),
				'search_exhausted' => false,
				'not_modified'     => false,
			);
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( 'no_newer_candidate', $events[1][1]['reason'] );
			self::assertSame( 'succeeded', $events[1][1]['status'] );
			self::assertSame( 0, $adapter->inspect_calls );
		}

		public function test_observation_drops_invalid_version_and_has_exact_safe_keys(): void {
			list( $updater, $adapter ) = $this->subject();
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => 'https://secret:credential@example.test',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( array( 'check_id', 'network_id', 'blog_id', 'target_type', 'installed_identity', 'provider_code', 'repository_identity', 'channel', 'binding_hash' ), array_keys( $events[0][1] ) );
			self::assertSame( array( 'check_id', 'status', 'reason', 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code', 'rejections', 'fault' ), array_keys( $events[1][1] ) );
			self::assertSame( array(), array_slice( $events[1], 2 ) );
			self::assertSame( array(), $events[1][1]['rejections'] );
			self::assertNull( $events[1][1]['fault'] );
			self::assertNull( $events[1][1]['installed_version'] );
			self::assertSame( 'runtime_identity_invalid', $events[1][1]['reason'] );
			self::assertSame( 0, $adapter->list_calls );
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'later_non_candidates' )]
		public function test_rejected_newer_candidate_is_not_reported_as_no_newer_candidate( string $version ): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$candidate                                = $this->candidate( $descriptor );
			$older                                    = $candidate;
			$older['version']                         = $version;
			$adapter->list_response                   = array(
				'candidates'       => array( $candidate, $older ),
				'search_exhausted' => false,
				'not_modified'     => false,
			);
			$adapter->inspect_outcomes[ $candidate['release_identity'] ] = new ReleaseFailure( 'release_unavailable' );
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( 'candidate_rejected', $events[1][1]['reason'] );
			self::assertSame( 'rejected', $events[1][1]['status'] );
			self::assertSame( '2.0.0', $events[1][1]['candidate_version'] );
			self::assertSame( 'newer', $events[1][1]['relationship'] );
			self::assertSame( 'candidate_inspection_failed', $events[1][1]['candidate_validation_code'] );
		}

		/** @return array<string,array{string}> */
		public static function later_non_candidates(): array {
			return array(
				'older' => array( '0.9.0' ),
				'same'  => array( '1.0.0' ),
			);
		}

		public function test_state_construction_and_register_are_passive(): void {
			list( $updater, $adapter, $database ) = $this->subject();
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( array(), $database->prepared_sql() );
			self::assertSame( array(), $database->read_option_names() );
			$updater->register();
			$updater->register();
			self::assertCount( 17, $GLOBALS['ran_wp_release_updater_test_hooks'] );
			self::assertContains( array( 'filter', 'ran_wp_release_updater_refresh_target_v1', array( $updater, 'filter_refresh_target' ), 10, 3 ), $GLOBALS['ran_wp_release_updater_test_hooks'] );
			self::assertContains( array( 'filter', 'ran_wp_release_updater_install_exact_release_v1', array( $updater, 'filter_install_exact_release' ), 10, 8 ), $GLOBALS['ran_wp_release_updater_test_hooks'] );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_offer_rechecks_runtime_uri_uses_unique_info_slug_and_default_denies_automatic(): void {
			list( $manual_updater ) = $this->subject();
			$manual_offer           = $this->offer( $manual_updater );
			self::assertFalse( $manual_offer['autoupdate'] );
			self::assertFalse(
				$manual_updater->filter_auto_update(
					true,
					(object) array(
						'plugin'  => 'package/package.php',
						'package' => $manual_offer['package'],
					)
				)
			);
			list( $automatic_updater ) = $this->subject( 'automatic' );
			$automatic_offer           = $this->offer( $automatic_updater );
			self::assertTrue( $automatic_offer['autoupdate'] );
			self::assertTrue(
				$automatic_updater->filter_auto_update(
					false,
					(object) array(
						'plugin'  => 'package/package.php',
						'package' => $automatic_offer['package'],
					)
				)
			);
		}
		public function test_automatic_offer_agrees_with_the_shared_eligibility_rule(): void {
			foreach ( array( 'manual', 'automatic' ) as $mode ) {
				foreach ( array( true, false ) as $publication_immutable ) {
					foreach ( array( true, false ) as $provenance_verified ) {
						$archive_path = $this->archive();
						$facts        = $this->descriptor( $archive_path )->to_array();
						unset( $facts['fingerprint'] );
						$facts['assurance_facts'] = array_replace(
							$facts['assurance_facts'],
							array(
								'publication_immutable' => $publication_immutable,
								'provenance_verified'   => $provenance_verified,
							)
						);

						$adapter = new ControllableReleaseAdapter( IdentityDescriptor::create( $facts ), $archive_path, $this->temporary_directory );
						$updater = NativePackageUpdater::from_configuration( $this->config( $mode, '1.0.0' ), $this->binding( $mode, 'stable' ), $adapter, new FakeOptionDatabase( 100 ), $this->policy() );
						self::assertInstanceOf( NativePackageUpdater::class, $updater );
						$expected = 'automatic' === $mode && AutomaticEligibility::evaluate( $publication_immutable, $provenance_verified )['eligible'];
						self::assertSame( $expected, $this->offer( $updater )['autoupdate'], $mode . ' immutable=' . ( $publication_immutable ? 'true' : 'false' ) . ' attested=' . ( $provenance_verified ? 'true' : 'false' ) );
					}
				}
			}
		}
		public function test_eligible_native_discovery_reuses_its_bound_metadata_snapshot(): void {
			list( $updater, $adapter ) = $this->subject( 'manual', null, 'stable', false, null, true );
			$this->offer( $updater );
			$this->offer( $updater );
			$information = $updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => 'ran-wp-release-updater-' . substr( hash( 'sha256', 'plugin' . "\0" . 'package/package.php' ), 0, 24 ) ) );
			self::assertIsObject( $information );
			if ( ! isset( $information->version ) ) {
				self::fail( 'Plugin information omitted its version.' );
			}
			self::assertSame( '2.0.0', $information->version );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertNull( $updater->status()['candidate_validation_code'] );

			self::assertIsArray(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.1.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertTrue( $updater->refresh() );
			$this->offer( $updater );
			self::assertSame( array( 3, 3, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_reentrant_matching_install_attempt_prevents_discovery_from_publishing_a_snapshot(): void {
			list( $updater, $adapter ) = $this->subject( native_discovery_reuse: true );
			$adapter->on_inspect       = static function () use ( $updater ): void {
				$updater->filter_pre_download( new \WP_Error( 'interrupted', 'Interrupted.' ), '', null, array( 'plugin' => 'package/package.php' ) );
			};
			$this->offer( $updater );
			$this->offer( $updater );
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_reentrant_refresh_prevents_discovery_from_publishing_a_snapshot(): void {
			list( $updater, $adapter ) = $this->subject( native_discovery_reuse: true );
			$adapter->on_inspect       = static function () use ( $updater ): void {
				$updater->refresh();
			};
			$this->offer( $updater );
			$this->offer( $updater );
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_discovery_is_read_only_and_never_writes_database_locks(): void {
			list( $updater, $adapter, $database ) = $this->subject( 'manual', null, 'stable', false, null, true );
			$database->seed_option( WordPressUpdaterLock::OPTION_NAME, (string) time(), 'off' );
			$before = $database->rows();
			self::assertIsArray( $this->offer( $updater ) );
			self::assertSame( $before, $database->rows() );
			self::assertSame( array(), $database->prepared_sql() );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_failed_discovery_and_runtime_displacement_never_reuse_a_snapshot(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject( 'manual', null, 'stable', false, null, true );
			$facts                                    = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['tag']                = 'v2.0.1';
			$adapter->inspect_descriptor = IdentityDescriptor::create( $facts );
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$adapter->inspect_descriptor = $descriptor;
			$this->offer( $updater );
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_runtime_displacement_and_restore_never_reuse_a_snapshot(): void {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			$state->bind( $broker );
			$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			( new \ReflectionProperty( $broker, 'state' ) )->setValue( $broker, 'active' );
			try {
				list( $updater, $adapter ) = $this->subject( 'manual', null, 'stable', false, $state, true );
				$this->offer( $updater );
				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
				self::assertFalse(
					$updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
				$this->offer( $updater );
				self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'] );
			}
		}
		public function test_matching_completion_invalidates_discovery_snapshot(): void {
			list( $updater, $adapter ) = $this->subject( 'manual', null, 'stable', false, null, true );
			$this->offer( $updater );
			$updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'package/package.php' ),
				)
			);
			self::assertNull( $updater->status()['offered_release_identity'] );
			$this->offer( $updater );
			self::assertSame( array( 2, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_status_projects_only_the_observed_offer_and_failure_and_refresh_clears_it(): void {
			list( $updater, $adapter, $database ) = $this->subject();
			self::assertSame(
				array(
					'candidate_header_version'  => null,
					'candidate_tag'             => null,
					'candidate_validation_code' => null,
					'candidate_version'         => null,
					'failure_code'              => null,
					'installed_version'         => null,
					'last_check'                => null,
					'offered_release_identity'  => null,
					'offered_version'           => null,
					'relationship'              => null,
					'last_native_outcome'       => null,
				),
				$updater->status()
			);
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertCount( 0, $database->prepared_sql() );
			$this->offer( $updater );
			$status = $updater->status();
			self::assertSame( 'v2.0.0', $status['candidate_tag'] );
			self::assertSame( '2.0.0', $status['candidate_version'] );
			self::assertNull( $status['candidate_validation_code'] );
			self::assertNull( $status['candidate_header_version'] );
			self::assertSame( '1.0.0', $status['installed_version'] );
			self::assertIsInt( $status['last_check'] );
			self::assertSame( 'release:2', $status['offered_release_identity'] );
			self::assertSame( '2.0.0', $status['offered_version'] );
			self::assertSame( 'newer', $status['relationship'] );
			self::assertNull( $status['failure_code'] );
			$updater->filter_update(
				false,
				array(
					'Version'   => 'bad',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			self::assertSame( 'runtime_package_identity_invalid', $updater->status()['failure_code'] );
			self::assertNull( $updater->status()['offered_release_identity'] );
			self::assertNull( $updater->status()['last_check'] );
			$updater->refresh();
			self::assertSame(
				array(
					'candidate_header_version'  => null,
					'candidate_tag'             => null,
					'candidate_validation_code' => null,
					'candidate_version'         => null,
					'failure_code'              => null,
					'installed_version'         => null,
					'last_check'                => null,
					'offered_release_identity'  => null,
					'offered_version'           => null,
					'relationship'              => null,
					'last_native_outcome'       => null,
				),
				$updater->status()
			);
		}
		public function test_skipped_checks_do_not_stamp_last_check(): void {
			foreach ( array( 'disabled', 'forced-off' ) as $blocked_policy ) {
				list( $blocked_updater, $blocked_adapter ) = $this->subject( $blocked_policy );
				self::assertFalse(
					$blocked_updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				self::assertNull( $blocked_updater->status()['last_check'], $blocked_policy );
				self::assertSame( 0, $blocked_adapter->list_calls, $blocked_policy );
			}

			list( $fs_updater, $fs_adapter )                          = $this->subject( 'manual' );
			$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'ssh2';
			\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
			try {
				self::assertFalse(
					$fs_updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				self::assertNull( $fs_updater->status()['last_check'] );
				self::assertSame( 0, $fs_adapter->list_calls );
			} finally {
				$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'direct';
				\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
			}

			list( $uri_updater, $uri_adapter ) = $this->subject( 'manual' );
			self::assertFalse(
				$uri_updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => 'https://other.example.test/owner/package',
					),
					'package/package.php',
					array()
				)
			);
			self::assertNull( $uri_updater->status()['last_check'] );
			self::assertSame( 0, $uri_adapter->list_calls );
		}
		public function test_refresh_drops_the_update_check_cache_so_wordpress_asks_the_provider_again(): void {
			$GLOBALS['ran_wp_release_updater_test_deleted_transients']                = array();
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'checked'  => array(
					'package/package.php' => '1.0.0',
					'peer/peer.php'       => '2.0.0',
				),
				'response' => array(
					'package/package.php' => (object) array( 'new_version' => '2.0.0' ),
					'peer/peer.php'       => (object) array( 'new_version' => '2.1.0' ),
				),
				\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CONDITIONAL_PROPERTY => array(
					'package/package.php' => array( 'etag' => '"target-etag"' ),
					'peer/peer.php'       => array( 'etag' => '"peer-etag"' ),
				),
			);
			list( $updater ) = $this->subject();

			self::assertTrue( $updater->refresh() );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
			$stored = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
			self::assertArrayNotHasKey( 'package/package.php', $stored->checked );
			self::assertArrayNotHasKey( 'package/package.php', $stored->response );
			self::assertSame( '2.0.0', $stored->checked['peer/peer.php'] );
			self::assertSame( '2.1.0', $stored->response['peer/peer.php']->new_version );
			$etags = $stored->{\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CONDITIONAL_PROPERTY};
			self::assertArrayNotHasKey( 'package/package.php', $etags );
			self::assertSame( '"peer-etag"', $etags['peer/peer.php']['etag'] );
		}
		public function test_a_theme_target_drops_the_theme_update_check_cache(): void {
			$GLOBALS['ran_wp_release_updater_test_deleted_transients']               = array();
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'] = (object) array(
				'checked'  => array(
					'package/package.php' => '1.0.0',
					'peer-theme'          => '1.5.0',
				),
				'response' => array(
					'package/package.php' => array( 'new_version' => '2.0.0' ),
					'peer-theme'          => array( 'new_version' => '1.6.0' ),
				),
			);
			list( $updater ) = $this->subject();
			( new \ReflectionProperty( NativePackageUpdater::class, 'target_type' ) )->setValue( $updater, 'theme' );

			self::assertTrue( $updater->refresh() );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
			$stored = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'];
			self::assertArrayNotHasKey( 'package/package.php', $stored->checked );
			self::assertArrayNotHasKey( 'package/package.php', $stored->response );
			self::assertSame( '1.5.0', $stored->checked['peer-theme'] );
			self::assertSame( '1.6.0', $stored->response['peer-theme']['new_version'] );
		}
		public function test_a_refused_refresh_leaves_the_update_check_cache_alone(): void {
			$GLOBALS['ran_wp_release_updater_test_deleted_transients'] = array();
			list( $updater ) = $this->subject( 'manual', null, 'stable', false, null, false, null, static fn (): bool => false );

			self::assertFalse( $updater->refresh() );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
		}
		public function test_listing_rate_limit_facts_stop_before_any_candidate_inspection(): void {
			list( $updater, $adapter ) = $this->subject();
			$adapter->list_failure     = new ReleaseFailure(
				'rate_limited',
				60,
				fault: array(
					'reason'      => 'rate_limited',
					'remaining'   => 0,
					'reset_at'    => null,
					'retry_after' => 60,
				)
			);

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'rate_limited', $updater->status()['candidate_validation_code'] );
			$report = $this->manual_check( $updater );
			self::assertSame( 'rate_limited', $report['reason'] );
			self::assertSame( 'rate_limited', $report['candidate_validation_code'] );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			$event  = end( $events );
			self::assertSame( 'rate_limited', $event[1]['reason'] );
			self::assertSame( 'rate_limited', $event[1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $event, 2 ) );
			self::assertSame( 'rate_limited', $event[1]['fault']['code'] ?? null );
		}
		public function test_theme_listing_rate_limit_facts_stop_before_any_candidate_inspection(): void {
			$archive = $this->archive();
			$facts   = $this->descriptor( $archive )->to_array();
			unset( $facts['fingerprint'] );
			$facts['installed_package_identity']         = 'package';
			$facts['target_type']                        = 'theme';
			$descriptor                                  = IdentityDescriptor::create( $facts );
			$binding                                     = array(
				'canonical_repository_locator' => 'owner/package',
				'canonical_update_uri'         => $this->uri(),
				'installed_package_identity'   => 'package',
				'maximum_artifact_bytes'       => 52428800,
				'network_id'                   => 1,
				'php_runtime_version'          => '8.2',
				'provider_code'                => 'neutral',
				'release_channel'              => 'stable',
				'stable_repository_identity'   => 'repo:1',
				'target_type'                  => 'theme',
				'theme_template'               => '',
				'update_policy'                => 'manual',
				'wordpress_runtime_version'    => '6.8',
			);
			$adapter                                     = new ControllableReleaseAdapter( $descriptor, $archive, $this->temporary_directory );
			$adapter->list_failure                       = new ReleaseFailure(
				'rate_limited',
				60,
				fault: array(
					'reason'      => 'rate_limited',
					'remaining'   => 0,
					'reset_at'    => null,
					'retry_after' => 60,
				)
			);
			$configuration                               = $this->config( 'manual' );
			$configuration['target_type']                = 'theme';
			$configuration['installed_package_identity'] = 'package';
			$policy                                      = $this->policy();
			$policy['header_file']                       = 'style.css';
			$policy['installed_package_identity']        = 'package';
			$policy['target_type']                       = 'theme';
			$updater                                     = NativePackageUpdater::from_configuration( $configuration, $binding, $adapter, new FakeOptionDatabase( 100 ), $policy );

			self::assertInstanceOf( NativePackageUpdater::class, $updater );
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package',
					array()
				)
			);
			self::assertSame( array( 1, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'rate_limited', $updater->status()['candidate_validation_code'] );
		}
		public function test_malformed_candidate_stops_discovery_before_a_later_candidate(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$adapter->list_response                   = array(
				'candidates' => array(
					array(
						'release_identity' => 'release:invalid',
						'tag'              => 'v2.0.0',
					),
					$this->candidate( $descriptor ),
				),
			);

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'candidate_invalid', $updater->status()['candidate_validation_code'] );
		}
		public function test_descriptor_mismatch_stops_discovery_before_a_later_candidate(): void {
			list( $updater, $adapter, , $first ) = $this->subject();
			$second                              = $this->with_release_identity( $first, 'release:3', 'v2.0.1' );
			$adapter->list_response              = array( 'candidates' => array( $this->candidate( $first ), $this->candidate( $second ) ) );
			$adapter->inspect_outcomes[ $first->release_identity() ]  = $second;
			$adapter->inspect_outcomes[ $second->release_identity() ] = $second;

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'candidate_descriptor_mismatch', $updater->status()['candidate_validation_code'] );
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'operation_stopping_inspection_failures' )]
		public function test_operation_stopping_inspection_failures_do_not_reach_later_candidates( \Throwable $failure ): void {
			list( $updater, $adapter, , $first ) = $this->subject();
			$second                              = $this->with_release_identity( $first, 'release:3', 'v2.0.1' );
			$adapter->list_response              = array( 'candidates' => array( $this->candidate( $first ), $this->candidate( $second ) ) );
			$adapter->inspect_outcomes[ $first->release_identity() ]  = $failure;
			$adapter->inspect_outcomes[ $second->release_identity() ] = $second;

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			$expected_preserved = $failure instanceof ReleaseFailure && in_array( $failure->release_code, array( 'rate_limited', 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'plan_feature_unavailable' ), true )
				? $failure->release_code
				: 'candidate_inspection_failed';
			$expected_event     = $failure instanceof ReleaseFailure ? $failure->release_code : 'operation_failed';
			self::assertSame( $expected_preserved, $updater->status()['candidate_validation_code'] );
			$report = $this->manual_check( $updater );
			self::assertSame( $expected_preserved, $report['reason'] );
			self::assertSame( $expected_preserved, $report['candidate_validation_code'] );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			$event  = end( $events );
			self::assertSame( $expected_event, $event[1]['reason'] );
			self::assertSame( $expected_preserved, $event[1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $event, 2 ) );
		}
		/** @return array<string,array{\Throwable}> */
		public static function operation_stopping_inspection_failures(): array {
			return array(
				'rate limited'                  => array( new ReleaseFailure( 'rate_limited', 60 ) ),
				'repository access unavailable' => array( new ReleaseFailure( 'repository_access_unavailable' ) ),
				'operation failed'              => array( new ReleaseFailure( 'operation_failed' ) ),
				'cleanup failed'                => array( new ReleaseFailure( 'package_incompatible', null, 'failed' ) ),
				'unknown exception'             => array( new \RuntimeException( 'unexpected' ) ),
			);
		}
		public function test_repository_identity_changed_surfaces_exact_reason_across_native_check_paths(): void {
			// 1. Inspection mismatch stops before later candidates and surfaces reason repository_identity_changed.
			list( $updater, $adapter, , $first ) = $this->subject();
			$second                              = $this->with_release_identity( $first, 'release:3', 'v2.0.1' );
			$adapter->list_response              = array( 'candidates' => array( $this->candidate( $first ), $this->candidate( $second ) ) );
			$adapter->inspect_outcomes[ $first->release_identity() ]  = new ReleaseFailure( 'repository_identity_changed' );
			$adapter->inspect_outcomes[ $second->release_identity() ] = $second;
			$GLOBALS['ran_wp_release_updater_test_observations']      = array();

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'repository_identity_changed', $updater->status()['candidate_validation_code'] );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( (string) $updater->status()['candidate_validation_code'] ) );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame( 'failed', $events[1][1]['status'] );
			self::assertSame( 'repository_identity_changed', $events[1][1]['reason'] );
			self::assertSame( 'repository_identity_changed', $events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );

			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$manual_report                                       = $this->manual_check( $updater );
			self::assertSame( 'failed', $manual_report['status'] );
			self::assertSame( 'repository_identity_changed', $manual_report['reason'] );
			self::assertSame( 'repository_identity_changed', $manual_report['candidate_validation_code'] );
			self::assertFalse( $manual_report['offered'] );
			$manual_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $manual_events );
			self::assertSame( 'failed', $manual_events[1][1]['status'] );
			self::assertSame( 'repository_identity_changed', $manual_events[1][1]['reason'] );
			self::assertSame( 'repository_identity_changed', $manual_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $manual_events[1], 2 ) );

			// 2. Listing mismatch surfaces reason repository_identity_changed with repository_identity_changed validation code.
			$this->tearDown();
			$this->setUp();
			list( $list_updater, $list_adapter )                 = $this->subject();
			$list_adapter->list_failure                          = new ReleaseFailure( 'repository_identity_changed' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();

			self::assertFalse(
				$list_updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 1, 0, 0 ), array( $list_adapter->list_calls, $list_adapter->inspect_calls, $list_adapter->acquire_calls ) );
			self::assertSame( 'repository_identity_changed', $list_updater->status()['candidate_validation_code'] );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( (string) $list_updater->status()['candidate_validation_code'] ) );
			$list_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $list_events );
			self::assertSame( 'failed', $list_events[1][1]['status'] );
			self::assertSame( 'repository_identity_changed', $list_events[1][1]['reason'] );
			self::assertSame( 'repository_identity_changed', $list_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $list_events[1], 2 ) );

			$list_report = $this->manual_check( $list_updater );
			self::assertSame( 'failed', $list_report['status'] );
			self::assertSame( 'repository_identity_changed', $list_report['reason'] );
			self::assertSame( 'repository_identity_changed', $list_report['candidate_validation_code'] );

			// 3. Exhausted-search cached-offer re-inspection mismatch surfaces repository_identity_changed and preserves cached transient.
			$this->tearDown();
			$this->setUp();
			list( $refresh_updater, $refresh_adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $refresh_updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000499,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$refresh_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			$GLOBALS['ran_wp_release_updater_test_set_transients'] = array();
			$GLOBALS['ran_wp_release_updater_test_observations']   = array();
			$refresh_adapter->list_response                        = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:1',
						'tag'              => 'v1.0.0',
						'version'          => '1.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$refresh_adapter->inspect_outcomes['release:2']        = new ReleaseFailure( 'repository_identity_changed' );
			$refresh_report                                        = $refresh_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $refresh_report );
			self::assertSame( 'failed', $refresh_report['status'] );
			self::assertSame( 'repository_identity_changed', $refresh_report['reason'] );
			self::assertSame( 'repository_identity_changed', $refresh_report['candidate_validation_code'] );
			self::assertFalse( $refresh_report['offered'] );
			self::assertSame( 'repository_identity_changed', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' )['failure_code'] ?? null );
			self::assertArrayHasKey( 'package/package.php', get_site_transient( 'update_plugins' )->response );
			$refresh_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $refresh_events );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $refresh_events[1][0] );
			self::assertSame( 'failed', $refresh_events[1][1]['status'] );
			self::assertSame( 'repository_identity_changed', $refresh_events[1][1]['reason'] );
			self::assertSame( 'repository_identity_changed', $refresh_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $refresh_events[1], 2 ) );
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'candidate_local_inspection_failures' )]
		public function test_candidate_local_inspection_failures_allow_a_later_valid_candidate( ReleaseFailure $failure ): void {
			list( $updater, $adapter, , $first ) = $this->subject();
			$second                              = $this->with_release_identity( $first, 'release:3', 'v2.0.1' );
			$adapter->list_response              = array( 'candidates' => array( $this->candidate( $first ), $this->candidate( $second ) ) );
			$adapter->inspect_outcomes[ $first->release_identity() ]  = $failure;
			$adapter->inspect_outcomes[ $second->release_identity() ] = $second;

			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			self::assertIsArray( $offer );
			self::assertSame( array( 1, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( 'release:3', $updater->status()['offered_release_identity'] );
			$completion = $GLOBALS['ran_wp_release_updater_test_observations'][1][1];
			self::assertSame( 'succeeded', $completion['status'] );
			self::assertSame( 'update_available', $completion['reason'] );
			self::assertSame( $second->to_array()['version'], $completion['candidate_version'] );
			self::assertSame( 'newer', $completion['relationship'] );
			self::assertNull( $completion['candidate_validation_code'] );
		}
		/** @return array<string,array{ReleaseFailure}> */
		public static function candidate_local_inspection_failures(): array {
			return array(
				'concrete release unavailable' => array( new ReleaseFailure( 'release_unavailable', null, 'complete' ) ),
				'package incompatible'         => array( new ReleaseFailure( 'package_incompatible', null, 'complete' ) ),
			);
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'acquisition_failures' )]
		public function test_acquisition_failures_do_not_affect_advisories_and_fail_download( \Throwable $failure, ?string $expected_reason ): void {
			list( $updater, $adapter, , $descriptor )                     = $this->subject();
			$adapter->acquire_outcomes[ $descriptor->release_identity() ] = $failure;

			$offer = $this->offer( $updater );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( $descriptor->release_identity(), $updater->status()['offered_release_identity'] );
			$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'acquisition_failed', $updater->status()['failure_code'] );
			self::assertSame( $expected_reason, $updater->last_failure_reason() );
			self::assertSame( array( 1, 2, 1 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		/** @return array<string,array{\Throwable,?string}> */
		public static function acquisition_failures(): array {
			return array(
				'rate limited'                 => array( new ReleaseFailure( 'rate_limited', 60 ), 'rate_limited' ),
				'operation failed'             => array( new ReleaseFailure( 'operation_failed' ), 'operation_failed' ),
				'unknown exception'            => array( new \RuntimeException( 'unexpected' ), null ),
				'concrete release unavailable' => array( new ReleaseFailure( 'release_unavailable' ), 'operation_failed' ),
				'package incompatible'         => array( new ReleaseFailure( 'package_incompatible' ), 'operation_failed' ),
			);
		}
		public function test_failed_download_validation_discards_an_unchanged_artifact(): void {
			$validator  = new PackageIdentityValidator();
			$after_open = new \ReflectionProperty( $validator, 'after_open' );
			$after_open->setValue(
				$validator,
				static function ( string $path ): void {
					unset( $path );
					throw new \RuntimeException( 'unexpected validation failure' );
				}
			);
			list( $updater, $adapter ) = $this->subject( validator: $validator );
			$offer                     = $this->offer( $updater );
			$result                    = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'acquisition_identity_invalid', $updater->status()['failure_code'] );
			self::assertSame( array( 1, 2, 1 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertFileDoesNotExist( $adapter->acquired_paths[0] );
		}
		public function test_failed_download_validation_preserves_a_changed_artifact(): void {
			$validator  = new PackageIdentityValidator();
			$after_open = new \ReflectionProperty( $validator, 'after_open' );
			$after_open->setValue(
				$validator,
				static function ( string $path ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
					file_put_contents( $path, 'replacement bytes' );
					throw new \RuntimeException( 'unexpected validation failure' );
				}
			);
			list( $updater, $adapter ) = $this->subject( validator: $validator );
			$offer                     = $this->offer( $updater );
			$result                    = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'acquisition_failed', $updater->status()['failure_code'] );
			self::assertSame( array( 1, 2, 1 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertFileExists( $adapter->acquired_paths[0] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for installed-package lifecycle fixtures without requiring WordPress filesystem initialization.
			self::assertSame( 'replacement bytes', file_get_contents( $adapter->acquired_paths[0] ) );
		}
		public function test_offer_status_binds_the_exact_verified_release_identity_rather_than_the_version(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$this->offer( $updater );
			self::assertSame( 'release:2', $updater->status()['offered_release_identity'] );
			$facts = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['release_identity']   = 'release:3';
			$replacement                 = IdentityDescriptor::create( $facts );
			$adapter->inspect_descriptor = $replacement;
			( new \ReflectionProperty( $adapter, 'descriptor' ) )->setValue( $adapter, $replacement );
			$this->offer( $updater );
			self::assertSame( '2.0.0', $updater->status()['offered_version'] );
			self::assertSame( 'release:3', $updater->status()['offered_release_identity'] );
		}
		public function test_prerelease_channel_offer_is_manual_and_automatic_is_denied(): void {
			list( $updater ) = $this->subject( 'manual', null, 'prerelease', true );
			$offer           = $this->offer( $updater );
			self::assertFalse( $offer['autoupdate'] );
			self::assertFalse(
				$updater->filter_auto_update(
					true,
					(object) array(
						'plugin'  => 'package/package.php',
						'package' => $offer['package'],
					)
				)
			);
		}
		public function test_canonical_stale_and_older_tokens_are_rejected_at_automatic_and_download_admission(): void {
			list( $updater, $adapter, , $descriptor, $binding ) = $this->subject( 'automatic' );
			foreach ( array( '1.0.0', '0.9.0' ) as $version ) {
				$facts = $descriptor->to_array();
				unset( $facts['fingerprint'] );
				$facts['version'] = $version;
				$facts['tag']     = 'v' . $version;
				$token            = $this->token( IdentityDescriptor::create( $facts ), $binding );
				self::assertFalse(
					$updater->filter_auto_update(
						true,
						(object) array(
							'plugin'  => 'package/package.php',
							'package' => $token,
						)
					)
				);
				self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $token, null, $this->extra() ) );
			}
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_noncanonical_and_tampered_tokens_are_rejected_without_install_calls(): void {
			list( $updater, $adapter ) = $this->subject();
			$offer                     = $this->offer( $updater );
			$token                     = $offer['package'];
			$encoded_token             = substr( $token, strrpos( $token, ':' ) + 1 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Encode/decode the existing opaque operation-token format for contract and malformed-token tests.
			$decoded_token = base64_decode( strtr( $encoded_token, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $encoded_token ) % 4 ) % 4 ), true );
			self::assertIsString( $decoded_token );
			$binding_facts                 = json_decode( $decoded_token, true, 32, JSON_THROW_ON_ERROR );
			$binding_facts['binding_hash'] = str_repeat( 'b', 64 );
			$tampered_binding_token        = 'ran-wp-release-updater:v1:' . rtrim(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode/decode the existing opaque operation-token format for contract and malformed-token tests. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
				strtr( base64_encode( json_encode( $binding_facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ),
				'='
			);
			$fingerprint_facts                          = json_decode( $decoded_token, true, 32, JSON_THROW_ON_ERROR );
			$fingerprint_facts['descriptor']['version'] = '2.0.1';
			$tampered_fingerprint_token                 = 'ran-wp-release-updater:v1:' . rtrim(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode/decode the existing opaque operation-token format for contract and malformed-token tests. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
				strtr( base64_encode( json_encode( $fingerprint_facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ),
				'='
			);
			$invalid_tokens = array(
				$token . '=',
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode/decode the existing opaque operation-token format for contract and malformed-token tests.
				'ran-wp-release-updater:v1:' . rtrim( strtr( base64_encode( '{"schema":1,"binding_hash":"x","descriptor":{}}' ), '+/', '-_' ), '=' ),
				$tampered_binding_token,
				$tampered_fingerprint_token,
			);
			foreach ( $invalid_tokens as $invalid_token ) {
				self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $invalid_token, null, $this->extra() ) );
			}
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}
		public function test_offer_and_install_use_exact_discovery_and_reacquisition_counts_and_copy_ownership(): void {
			list( $updater, $adapter ) = $this->subject();
			$offer                     = $this->offer( $updater );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			$owned_archive = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertSame( array( 1, 2, 1 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			// Zero-copy custody transfers the provider's 0600 temp file directly without duplicating it on disk.
			self::assertSame( $adapter->acquired_paths[0], $owned_archive );
			self::assertFileExists( $owned_archive );
			$updater->refresh();
			self::assertFileDoesNotExist( $owned_archive );
		}
		public function test_fresh_inspection_drift_rejects_before_reacquisition(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$offer                                    = $this->offer( $updater );
			$descriptor_facts                         = $descriptor->to_array();
			unset( $descriptor_facts['fingerprint'] );
			$descriptor_facts['commit_identity'] = 'changed';
			$adapter->inspect_descriptor         = IdentityDescriptor::create( $descriptor_facts );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertSame( array( 1, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertContains( 'release_changed', $updater->diagnostics() );
		}
		public function test_fresh_inspection_must_remain_newer_than_the_installed_header(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$offer                                    = $this->offer( $updater );
			$facts                                    = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['version']            = '1.0.0';
			$facts['tag']                = 'v1.0.0';
			$adapter->inspect_descriptor = IdentityDescriptor::create( $facts );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertSame( array( 1, 2, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertContains( 'unverified_pre_download', $updater->diagnostics() );
		}
		public function test_offer_only_does_not_lock_and_manual_download_holds_updater_lock(): void {
			list( $first_updater, , $database ) = $this->subject();
			$offer                              = $this->offer( $first_updater );
			self::assertSame( array(), $database->rows() );
			$first_updater->finalize_pending_install();
			list( $second_updater ) = $this->subject( 'manual', $database );
			self::assertIsArray( $this->offer( $second_updater ) );
			self::assertSame( array(), $database->rows() );

			$owned = $first_updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned );
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $database->rows() );
			self::assertSame( 'off', $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['autoload'] );
			self::assertNull( ( new WordPressUpdaterLock( $database ) )->acquire() );
			$first_updater->refresh();
			self::assertSame( array(), $database->rows() );
		}
		public function test_competing_owner_after_unzip_rejects_stale_receipt(): void {
			list( $updater, , $database ) = $this->subject();
			$offer                        = $this->offer( $updater );
			$owned_archive                = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			$successor = time() . '.999999999999999999999999999';
			$database->force_option_value( WordPressUpdaterLock::OPTION_NAME, $successor );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() ) );
			self::assertSame( $successor, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
		}
		public function test_completion_and_rollback_release_claims(): void {
			list( $completed_updater, , $database ) = $this->subject();
			$this->complete( $completed_updater );
			self::assertSame( array(), $database->rows() );
			$lock = new WordPressUpdaterLock( $database );
			$tok  = $lock->acquire();
			self::assertIsString( $tok );
			self::assertTrue( $lock->release( $tok ) );

			list( $rollback_updater, , $database ) = $this->subject();
			$offer                                 = $this->offer( $rollback_updater );
			self::assertIsString( $rollback_updater->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertInstanceOf( \WP_Error::class, $rollback_updater->capture_install_package_result( new \WP_Error( 'rollback', 'rollback' ), $this->extra() ) );
			self::assertSame( array(), $database->rows() );
		}
		public function test_passive_seams_do_not_acquire_and_diagnostics_never_expose_caller_input(): void {
			list( $updater, $adapter ) = $this->subject();
			self::assertSame( 'keep', $updater->filter_plugin_information( 'keep', 'plugin_information', (object) array( 'slug' => 'other' ) ) );
			self::assertFalse(
				$updater->filter_auto_update(
					false,
					(object) array(
						'plugin'  => 'other',
						'package' => 'secret',
					)
				)
			);
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, 'secret', null, $this->extra() ) );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertNotContains( 'secret', $updater->diagnostics() );
		}
		public function test_protocol_liveness_makes_every_public_callback_passive_before_adapter_or_database_work(): void {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			$state->bind( $broker );
			$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			$property                                        = new \ReflectionProperty( $broker, 'state' );
			$property->setValue( $broker, 'active' );
			list( $updater, $adapter, $database ) = $this->subject( 'manual', null, 'stable', false, $state );
			$updater->register();
			self::assertCount( 17, $GLOBALS['ran_wp_release_updater_test_hooks'] );

			foreach ( array( 'stale_global', 'wrong_protocol' ) as $failure ) {
				if ( 'stale_global' === $failure ) {
					$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
				} elseif ( 'wrong_protocol' === $failure ) {
					$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new class() { public function protocol_version(): int {
							return 1;
					} };
				}
				self::assertFalse(
					$updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					),
					$failure
				);
				self::assertSame( 'keep', $updater->filter_plugin_information( 'keep', 'plugin_information', (object) array( 'slug' => 'ran-wp-release-updater-' . substr( hash( 'sha256', "plugin\0package/package.php" ), 0, 24 ) ) ), $failure );
				self::assertTrue(
					$updater->filter_auto_update(
						true,
						(object) array(
							'plugin'  => 'package/package.php',
							'package' => 'ignored',
						)
					),
					$failure
				);
				self::assertSame( array( 'hook_extra' => $this->extra() ), $updater->capture_package_options( array( 'hook_extra' => $this->extra() ) ), $failure );
				self::assertSame( 'download', $updater->filter_pre_download( 'download', 'sentinel', null, $this->extra() ), $failure );
				self::assertSame( 'unzip', $updater->filter_pre_unzip_file( 'unzip', 'sentinel', 'destination', array(), 0.0 ), $failure );
				self::assertSame( 'source', $updater->filter_source_selection( 'source', 'remote', null, $this->extra() ), $failure );
				self::assertSame( 'install', $updater->filter_pre_install( 'install', $this->extra() ), $failure );
				self::assertSame( 'result', $updater->capture_install_package_result( 'result', $this->extra() ), $failure );
				self::assertNull(
					$updater->filter_install_exact_release(
						null,
						'plugin',
						'package/package.php',
						'release:2',
						'v2.0.0',
						'2.0.0',
						false,
						array(
							'artifact_identity' => 'asset:2',
							'artifact_sha256'   => str_repeat( 'a', 64 ),
							'installed_version' => '1.0.0',
						)
					),
					$failure
				);
				$updater->observe_completion(
					null,
					array(
						'action'  => 'update',
						'type'    => 'plugin',
						'plugins' => array( 'package/package.php' ),
					)
				);
				$updater->finalize_pending_install();
				self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ), $failure );
				self::assertSame( array(), $database->rows(), $failure );
				self::assertSame( array(), $database->prepared_sql(), $failure );
				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			}
		}
		public function test_liveness_loss_after_archive_admission_aborts_and_releases_the_persistent_lease(): void {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			$state->bind( $broker );
			$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			$property                                        = new \ReflectionProperty( $broker, 'state' );
			$property->setValue( $broker, 'active' );
			try {
				list( $updater, , $database ) = $this->subject( 'manual', null, 'stable', false, $state );
				$offer                        = $this->offer( $updater );
				$owned_archive                = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $owned_archive );

				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
				self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
				self::assertFileDoesNotExist( $owned_archive );
				self::assertSame( array(), $database->rows() );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'] );
			}
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'pending_liveness_loss_callbacks' )]
		public function test_liveness_loss_aborts_every_matching_pending_lifecycle_callback( string $callback ): void {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			$state->bind( $broker );
			$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			$property                                        = new \ReflectionProperty( $broker, 'state' );
			$property->setValue( $broker, 'active' );
			try {
				list( $updater, , $database ) = $this->subject( 'manual', null, 'stable', false, $state );
				$offer                        = $this->offer( $updater );
				$owned_archive                = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $owned_archive );
				self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );

				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
				$result = match ( $callback ) {
					'source-selection' => $updater->filter_source_selection( 'source', '/tmp', null, $this->extra() ),
					'pre-install' => $updater->filter_pre_install( true, $this->extra() ),
					'install-result' => $updater->capture_install_package_result( array(), $this->extra() ),
					default => throw new \UnhandledMatchError(),
				};
				self::assertInstanceOf( \WP_Error::class, $result );
				self::assertFileDoesNotExist( $owned_archive );
				self::assertSame( array(), $database->rows() );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'] );
			}
		}
		/** @return array<string,array{string}> */
		public static function pending_liveness_loss_callbacks(): array {
			return array(
				'source selection' => array( 'source-selection' ),
				'pre install'      => array( 'pre-install' ),
				'install result'   => array( 'install-result' ),
			);
		}
		public function test_liveness_loss_finalization_and_refresh_clear_pending_archives_and_leases(): void {
			foreach ( array( 'finalize', 'refresh' ) as $path ) {
				$state  = new SelectedRuntimeState();
				$broker = new RequestBroker( false, $state );
				$state->bind( $broker );
				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
				$property                                        = new \ReflectionProperty( $broker, 'state' );
				$property->setValue( $broker, 'active' );
				try {
					list( $updater, , $database ) = $this->subject( 'manual', null, 'stable', false, $state );
					$offer                        = $this->offer( $updater );
					$owned_archive                = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
					self::assertIsString( $owned_archive );
					$status = $updater->status();

					$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();
					if ( 'finalize' === $path ) {
						$updater->finalize_pending_install();
						self::assertContains( 'runtime_liveness_lost', $updater->diagnostics() );
					} else {
						self::assertFalse( $updater->refresh() );
						self::assertSame( $status, $updater->status() );
					}
					self::assertFileDoesNotExist( $owned_archive );
					self::assertSame( array(), $database->rows() );
				} finally {
					unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'] );
				}
			}
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'missing_descriptor_callbacks' )]
		public function test_missing_descriptor_rejects_pending_lifecycle_and_cleans_up( string $callback, string $code ): void {
			list( $updater, , $database ) = $this->subject();
			$offer                        = $this->offer( $updater );
			$owned_archive                = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			if ( 'pre-unzip' !== $callback ) {
				self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			}
			if ( 'finalize' === $callback ) {
				self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
				$staged_package = $this->staged();
				self::assertSame( $staged_package, $updater->filter_source_selection( $staged_package, '/tmp', null, $this->extra() ) );
				$updater->capture_install_package_result( array( 'destination' => $this->install_staged( $staged_package ) ), $this->extra() );
				$updater->observe_completion(
					null,
					array(
						'action'  => 'update',
						'type'    => 'plugin',
						'plugins' => array( 'package/package.php' ),
					)
				);
			}
			( new \ReflectionProperty( $updater, 'descriptor' ) )->setValue( $updater, null );
			if ( 'finalize' === $callback ) {
				$updater->finalize_pending_install();
			} else {
				$result = match ( $callback ) {
					'pre-unzip' => $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ),
					'source-selection' => $updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() ),
					'pre-install' => $updater->filter_pre_install( true, $this->extra() ),
					default => throw new \UnhandledMatchError(),
				};
				self::assertInstanceOf( \WP_Error::class, $result );
			}
			self::assertContains( $code, $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertFileDoesNotExist( $owned_archive );
			self::assertSame( array(), $database->rows() );
		}
		/** @return array<string,array{string,string}> */
		public static function missing_descriptor_callbacks(): array {
			return array(
				'pre unzip'        => array( 'pre-unzip', 'archive_changed_before_extraction' ),
				'source selection' => array( 'source-selection', 'staged_package_identity_invalid' ),
				'pre install'      => array( 'pre-install', 'unverified_pre_install' ),
				'finalize'         => array( 'finalize', 'outcome_uncertain' ),
			);
		}
		public function test_refresh_during_fresh_inspection_rejects_before_reacquisition(): void {
			list( $updater, $adapter, $database ) = $this->subject();
			$offer                                = $this->offer( $updater );
			$reentrant_adapter                    = new class( $adapter, $updater ) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
				public function __construct( private ControllableReleaseAdapter $inner, private NativePackageUpdater $updater ) {}
				/** @return array<string,mixed> */
				public function list_releases( array $conditional = array() ): array {
					return $this->inner->list_releases( $conditional );
				}
				public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
					$descriptor = $this->inner->inspect( release_identity: $release_identity, expected_tag: $expected_tag );
					$this->updater->refresh();
					return $descriptor;
				}
				public function acquire( IdentityDescriptor $descriptor ): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact {
					return $this->inner->acquire( $descriptor );
				}
			};
			( new \ReflectionProperty( $updater, 'adapter' ) )->setValue( $updater, $reentrant_adapter );
			$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertContains( 'binding_fence_lost', $updater->diagnostics() );
			self::assertSame( 0, $adapter->acquire_calls );
			self::assertSame( array(), $database->rows() );
		}
		public function test_refresh_clears_diagnostics_and_destroys_pending_owned_archive(): void {
			list( $updater ) = $this->subject();
			$offer           = $this->offer( $updater );
			$owned_archive   = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			$updater->refresh();
			self::assertFileDoesNotExist( $owned_archive );
			self::assertSame( array(), $updater->diagnostics() );
		}
		public function test_installed_mutation_cannot_complete_against_the_archive_manifest(): void {
			list( $updater ) = $this->subject();
			$offer           = $this->offer( $updater );
			$owned_archive   = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate Core consuming the acquired archive; it may already be absent after extraction. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@unlink( $owned_archive );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$staged_package = $this->staged();
			self::assertSame( $staged_package, $updater->filter_source_selection( $staged_package, '/tmp', null, $this->extra() ) );
			$destination = $this->install_staged( $staged_package );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $destination . '/package.php', 'changed' );
			$updater->capture_install_package_result( array( 'destination' => $destination ), $this->extra() );
			$updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'package/package.php' ),
				)
			);
			$updater->finalize_pending_install();
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
		}
		public function test_theme_identity_uses_theme_hooks_and_rejects_plugin_style_identity(): void {
			list( $updater, $adapter, $database, , $binding ) = $this->subject();
			$configuration                                    = $this->config( 'manual' );
			$configuration['target_type']                     = 'theme';
			self::assertNull( NativePackageUpdater::from_configuration( $configuration, $binding, $adapter, $database, $this->policy() ) );
		}
		public function test_archive_policy_must_carry_the_exact_binding_template(): void {
			list( , $adapter, $database, , $binding ) = $this->subject();
			$policy                                   = $this->policy();
			$policy['theme_template']                 = 'parent-theme';
			self::assertNull( NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, $database, $policy ) );
			unset( $policy['theme_template'] );
			self::assertNull( NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, $database, $policy ) );
		}
		public function test_cached_theme_offer_reuses_unchanged_child_theme_and_rejects_standalone_theme_that_became_child(): void {
			foreach ( array( 'child_theme', 'became_child' ) as $scenario ) {
				$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
				$archive_template                                       = 'child_theme' === $scenario ? "Template: parent-theme\n" : '';
				$archive = $this->archive();
				$zip     = new \ZipArchive();
				self::assertTrue( $zip->open( $archive, \ZipArchive::OVERWRITE ) );
				self::assertTrue( $zip->addFromString( 'package/style.css', "/*\nTheme Name: Package\nVersion: 2.0.0\n{$archive_template}Update URI: {$this->uri()}\n*/" ) );
				$zip->close();
				$facts = $this->descriptor( $archive )->to_array();
				unset( $facts['fingerprint'] );
				$facts['target_type']                = 'theme';
				$facts['installed_package_identity'] = 'package';
				$descriptor                          = IdentityDescriptor::create( $facts );
				$make_updater                        = function ( string $theme_template ) use ( $descriptor, $archive ): array {
					$binding                                     = $this->binding( 'manual' );
					$binding['target_type']                      = 'theme';
					$binding['installed_package_identity']       = 'package';
					$binding['theme_template']                   = $theme_template;
					$configuration                               = $this->config( 'manual' );
					$configuration['target_type']                = 'theme';
					$configuration['installed_package_identity'] = 'package';
					$policy                                      = $this->policy();
					$policy['target_type']                       = 'theme';
					$policy['installed_package_identity']        = 'package';
					$policy['header_file']                       = 'style.css';
					$policy['theme_template']                    = $theme_template;
					$adapter                                     = new ControllableReleaseAdapter( $descriptor, $archive, $this->temporary_directory );
					$updater                                     = NativePackageUpdater::from_configuration(
						$configuration,
						$binding,
						$adapter,
						new FakeOptionDatabase( 100 ),
						$policy,
						new PackageIdentityValidator(),
						null,
						true,
						null,
						null,
						null,
						static fn (): bool => true
					);
					self::assertInstanceOf( NativePackageUpdater::class, $updater );
					return array( $updater, $adapter );
				};

				// Request 1 populates the site transient cache via filter_update + filter_store_update.
				$initial_template           = 'child_theme' === $scenario ? 'parent-theme' : '';
				list( $first_up, $first_a ) = $make_updater( $initial_template );
				$first                      = $first_up->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
						'Template'  => $initial_template,
					),
					'package',
					array()
				);
				self::assertIsArray( $first, $scenario );
				self::assertSame( 1, $first_a->list_calls, $scenario );
				$stored = $first_up->filter_store_update(
					(object) array(
						'response' => array(
							'package' => $first,
						),
					)
				);
				self::assertIsObject( $stored );
				$GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'] = $stored;

				// Request 2 reads the cached transient with Template: parent-theme on disk.
				list( $second_up, $second_a ) = $make_updater( 'parent-theme' );
				$filtered                     = $second_up->filter_cached_update( $stored );
				self::assertInstanceOf( \stdClass::class, $filtered );
				self::assertIsArray( $filtered->response );
				$second = $second_up->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
						'Template'  => 'parent-theme',
					),
					'package',
					array()
				);
				if ( 'child_theme' === $scenario ) {
					self::assertArrayHasKey( 'package', $filtered->response, 'Unchanged child theme should retain its cached offer.' );
					self::assertIsArray( $filtered->response['package'] );
					self::assertSame( $first['ran_wp_release_updater_binding_hash'], $filtered->response['package']['ran_wp_release_updater_binding_hash'] );
					self::assertIsArray( $second, $scenario );
					self::assertSame( $first['ran_wp_release_updater_binding_hash'], $second['ran_wp_release_updater_binding_hash'] );
				} else {
					self::assertArrayNotHasKey( 'package', $filtered->response, 'Standalone theme that gained a Template header must drop its cached offer.' );
					self::assertIsArray( $second, $scenario );
					self::assertNotSame( $first['ran_wp_release_updater_binding_hash'], $second['ran_wp_release_updater_binding_hash'] );
					self::assertSame( 1, $second_a->list_calls, 'Changed theme template must invalidate cached discovery and re-check.' );
					self::assertInstanceOf(
						\WP_Error::class,
						$second_up->filter_pre_download( false, $second['package'], null, array( 'theme' => 'package' ) ),
						'Standalone archive must be rejected once the installed theme declares a parent Template.'
					);
				}
			}
		}
		public function test_non_false_pre_download_result_cannot_bypass_release_validation(): void {
			list( $updater, $adapter, $database ) = $this->subject();
			$path                                 = tempnam( $this->temporary_directory, 'ran-unverified-download-' );
			self::assertIsString( $path );
			$this->paths[] = $path;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
			chmod( $path, 0600 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $path, 'untrusted archive' );
			$calls = 0;
			$GLOBALS['ran_wp_release_updater_test_filter_callbacks']['ran_wp_release_updater_v1_core_artifact_handoff'] = static function () use ( &$calls ): mixed {
				++$calls;
				return null;
			};
			$result = $updater->filter_pre_download( $path, $path, null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 0, $calls );
			self::assertFileExists( $path );
			self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( array(), $database->rows() );
			self::assertContains( 'unverified_pre_download_result', $updater->diagnostics() );
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'theme_staging_cases' )]
		public function test_theme_source_proof_and_staging_marker_complete_the_actual_native_lifecycle( bool $stage_verified, string $mode, bool $automatic_action, bool $replace_skin, bool $failed_result, string $restore_case, string $reported_route ): void {
			$archive = $this->archive();
			$zip     = new \ZipArchive();
			self::assertTrue( $zip->open( $archive, \ZipArchive::OVERWRITE ) );
			$contents = "/*\nTheme Name: Package\nVersion: 2.0.0\nUpdate URI: {$this->uri()}\n*/";
			self::assertTrue( $zip->addFromString( 'package/style.css', $contents ) );
			$zip->close();
			$facts = $this->descriptor( $archive )->to_array();
			unset( $facts['fingerprint'] );
			$facts['target_type']                        = 'theme';
			$facts['installed_package_identity']         = 'package';
			$descriptor                                  = IdentityDescriptor::create( $facts );
			$binding                                     = $this->binding( $mode );
			$binding['target_type']                      = 'theme';
			$binding['installed_package_identity']       = 'package';
			$configuration                               = $this->config( $mode );
			$configuration['target_type']                = 'theme';
			$configuration['installed_package_identity'] = 'package';
			$policy                                      = $this->policy();
			$policy['target_type']                       = 'theme';
			$policy['installed_package_identity']        = 'package';
			$policy['header_file']                       = 'style.css';
			$opened                                      = 0;
			$validator                                   = new PackageIdentityValidator(
				static function ( string $path ) use ( &$opened ): void {
					unset( $path );
					++$opened;
				}
			);
			$adapter                                     = new ControllableReleaseAdapter( $descriptor, $archive, $this->temporary_directory );
			$updater                                     = NativePackageUpdater::from_configuration(
				$configuration,
				$binding,
				$adapter,
				new FakeOptionDatabase( 100 ),
				$policy,
				$validator,
				null,
				false,
				static fn (): bool => true,
				static fn (): string => 'owner',
				static function (): void {}
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );
			$updater->register();
			self::assertCount( 16, $GLOBALS['ran_wp_release_updater_test_hooks'] );
			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package',
				array()
			);
			self::assertIsArray( $offer );
			$extra = array(
				'theme'  => 'package',
				'action' => 'update',
				'type'   => 'theme',
			);
			$owned = $updater->filter_pre_download( false, $offer['package'], null, $extra );
			self::assertIsString( $owned );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned, '/tmp', array(), 0.0 ) );
			$stage = $this->staged( 'style.css', $contents );
			self::assertTrue( $updater->filter_pre_install( true, $extra ) );
			if ( $stage_verified ) {
				$stock = new \Theme_Upgrader();
				$GLOBALS['ran_wp_release_updater_test_doing_action'] = $automatic_action ? 'wp_maybe_auto_update' : null;
				self::assertSame( $stage, $updater->filter_source_selection( $stage, '/tmp', $stock, $extra ) );
				self::assertCount( 17, $GLOBALS['ran_wp_release_updater_test_hooks'] );
				if ( $failed_result ) {
					$original      = new \WP_Error( 'post_copy_failed', 'Post-copy failure.' );
					$stock->result = $original;
					if ( $replace_skin ) {
						$stock->skin = new class() extends \Theme_Upgrader_Skin {};
					}
					$outgoing = $updater->capture_install_package_result( $original, $extra );
					self::assertInstanceOf( \WP_Error::class, $outgoing );
					self::assertNotSame( $original, $outgoing );
					$bridged = ! $automatic_action && ! $replace_skin;
					self::assertSame( $bridged ? null : $original, $stock->result );
					self::assertSame( $bridged ? 18 : 17, count( $GLOBALS['ran_wp_release_updater_test_hooks'] ) );
					if ( $bridged ) {
						self::assertSame(
							array( 'action', 'upgrader_process_complete', array( $updater, 'restore_theme_error_result' ), PHP_INT_MIN, 2 ),
							$GLOBALS['ran_wp_release_updater_test_hooks'][17]
						);
					}
					$stock->skin->result = $outgoing;
					if ( 'wrong_upgrader' === $restore_case ) {
						$updater->restore_theme_error_result(
							new \Theme_Upgrader(),
							array(
								'type'   => 'theme',
								'action' => 'update',
								'themes' => array( 'package' ),
							)
						);
						self::assertSame( null, $stock->result );
					}
					if ( 'changed_result' === $restore_case ) {
						$stock->result = 'foreign-result';
					}
					if ( 'changed_skin_error' === $restore_case ) {
						$stock->skin->result = new \WP_Error( 'foreign', 'Foreign error.' );
					}
					$updater->restore_theme_error_result(
						$stock,
						array(
							'type'   => 'theme',
							'action' => 'update',
							'themes' => array( 'package' ),
						)
					);
					self::assertSame( 'changed_result' === $restore_case ? 'foreign-result' : ( $bridged && 'changed_skin_error' !== $restore_case ? $original : ( $bridged ? null : $original ) ), $stock->result );
					if ( 'second_completion' === $restore_case ) {
						$stock->result = 'foreign-result';
						$updater->restore_theme_error_result(
							$stock,
							array(
								'type'   => 'theme',
								'action' => 'update',
								'themes' => array( 'package' ),
							)
						);
						self::assertSame( 'foreign-result', $stock->result );
					}
				} else {
					$updater->capture_install_package_result( array( 'destination' => $this->reported_destination( $this->install_staged( $stage, 'style.css' ), $reported_route, 'style.css' ) ), $extra );
				}
				$GLOBALS['ran_wp_release_updater_test_doing_action'] = null;
			} else {
				$updater->capture_install_package_result( array( 'destination' => $this->reported_destination( $this->install_staged( $stage, 'style.css' ), $reported_route, 'style.css' ) ), $extra );
			}
			$updater->observe_completion(
				null,
				array(
					'type'   => 'theme',
					'action' => 'update',
					'themes' => array( 'package' ),
				)
			);
			$updater->finalize_pending_install();
			$verified = $stage_verified && ! $failed_result && in_array( $reported_route, array( 'registered', 'symlinked_root' ), true );
			self::assertContains( $verified ? 'update_completed' : 'outcome_uncertain', $updater->diagnostics() );
			self::assertSame( $verified, in_array( 'update_completed', $updater->diagnostics(), true ) );
			self::assertSame( 1, $opened );
			self::assertFileDoesNotExist( $owned );
		}
		/** @return array<string,array{bool,string,bool,bool,bool,string,string}> */
		public static function theme_staging_cases(): array {
			return array(
				'genuine theme success'              => array( true, 'manual', false, false, false, 'none', 'registered' ),
				'manual target manual request'       => array( true, 'manual', false, false, true, 'none', 'registered' ),
				'automatic target manual request'    => array( true, 'automatic', false, false, true, 'none', 'registered' ),
				'automatic target automatic request' => array( true, 'automatic', true, false, true, 'none', 'registered' ),
				'skin changed after admission'       => array( true, 'manual', false, true, true, 'none', 'registered' ),
				'wrong upgrader completion'          => array( true, 'manual', false, false, true, 'wrong_upgrader', 'registered' ),
				'changed result refuses restoration' => array( true, 'manual', false, false, true, 'changed_result', 'registered' ),
				'changed skin error refuses restore' => array( true, 'manual', false, false, true, 'changed_skin_error', 'registered' ),
				'second completion is disarmed'      => array( true, 'manual', false, false, true, 'second_completion', 'registered' ),
				'omitted stage'                      => array( false, 'manual', false, false, false, 'none', 'registered' ),
				'symlinked theme root'               => array( true, 'manual', false, false, false, 'none', 'symlinked_root' ),
				'alternate same-slug theme'          => array( true, 'manual', false, false, false, 'none', 'alternate_directory' ),
				'symlinked theme leaf'               => array( true, 'manual', false, false, false, 'none', 'symlinked_leaf' ),
			);
		}
		public function test_theme_error_bridge_admission_excludes_automatic_and_nonstock_upgraders_or_skins(): void {
			list( $updater ) = $this->subject();
			( new \ReflectionProperty( $updater, 'target_type' ) )->setValue( $updater, 'theme' );
			$attempt = ( new \ReflectionProperty( $updater, 'attempt' ) )->getValue( $updater );
			$attempt->bind_native_owner( 'owner' );
			$extra = array( 'action' => 'update' );

			$theme_prop = new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'theme_upgrader' );
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'wp_maybe_auto_update';
			$attempt->admit_theme_error_bridge( new \Theme_Upgrader(), $extra, 'theme' );
			self::assertNull( $theme_prop->getValue( $attempt ) );
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = null;

			$attempt->admit_theme_error_bridge( new class() extends \Theme_Upgrader {}, $extra, 'theme' );
			self::assertNull( $theme_prop->getValue( $attempt ) );
			$nonstock_skin       = new \Theme_Upgrader();
			$nonstock_skin->skin = new class() extends \Theme_Upgrader_Skin {};
			$attempt->admit_theme_error_bridge( $nonstock_skin, $extra, 'theme' );
			self::assertNull( $theme_prop->getValue( $attempt ) );
		}
		public function test_rediscovered_same_release_cannot_replace_an_admitted_receipt_authority(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$this->prepare_install( $updater );
			$facts = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['commit_identity']    = 'commit:changed';
			$adapter->inspect_descriptor = IdentityDescriptor::create( $facts );
			$this->offer( $updater );
			$attempt = ( new \ReflectionProperty( $updater, 'attempt' ) )->getValue( $updater );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, $attempt );
			self::assertTrue( $attempt->staging_verified() );
			$updater->finalize_pending_install();
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
		}
		public function test_lock_takeover_before_finalization_preserves_successor_and_reports_uncertain(): void {
			list( $updater, , $database ) = $this->subject();
			$this->prepare_install( $updater );
			$successor = time() . '.999999999999999999999999999';
			$database->force_option_value( WordPressUpdaterLock::OPTION_NAME, $successor );
			$updater->finalize_pending_install();
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertSame( $successor, $database->rows()[ WordPressUpdaterLock::OPTION_NAME ]['option_value'] );
		}
		public function test_failed_lock_release_at_finalization_reports_uncertain(): void {
			list( $updater, , $database ) = $this->subject();
			$this->prepare_install( $updater );
			$database->fail_next_write( WordPressUpdaterLock::OPTION_NAME );
			$updater->finalize_pending_install();
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertSame( 'uncertain', $this->retained_outcome( $updater )['outcome'] );
		}
		public function test_fresh_install_reuses_one_source_scan_after_the_persistent_fence(): void {
			$opened          = array();
			$validator       = new PackageIdentityValidator(
				static function ( string $path ) use ( &$opened ): void {
					$opened[] = $path;
				}
			);
			list( $updater ) = $this->subject( 'manual', null, 'stable', false, null, false, $validator );
			$this->complete( $updater );
			self::assertCount( 1, $opened, 'Fresh acquisition scans once and reuses its proof for the owned copy.' );
		}
		public function test_owned_bytes_changed_during_the_persistent_fence_cannot_mint_receipt(): void {
			$changed                      = null;
			$validator                    = new PackageIdentityValidator(
				static function ( string $path ) use ( &$changed ): void {
					$changed = $path;
				}
			);
			list( $updater, , $database ) = $this->subject( 'manual', null, 'stable', false, null, false, $validator );
			$offer                        = $this->offer( $updater );
			$database->mutate_on_read(
				WordPressUpdaterLock::OPTION_NAME,
				1,
				static function () use ( &$changed ): void {
					self::assertIsString( $changed );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The owner changes real fixture permissions before replacing bytes to exercise the post-fence custody guard.
					self::assertTrue( chmod( $changed, 0600 ) );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Replace exact owned fixture bytes after its earlier identity observation; no WordPress abstraction preserves this race.
					self::assertSame( 7, file_put_contents( $changed, 'changed' ) );
				}
			);
			$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertContains( 'acquisition_identity_invalid', $updater->diagnostics() );
			self::assertIsString( $changed );
			// Zero-copy TemporaryArtifact::discard() intentionally leaves a tampered/foreign entry untouched and reports cleanup_failed.
			$this->paths[] = $changed;
			self::assertSame( array(), $database->rows() );
		}
		public function test_new_pending_install_without_staging_cannot_reuse_the_old_marker(): void {
			list( $updater ) = $this->subject();
			$this->prepare_install( $updater );
			$offer = $this->offer( $updater );
			$owned = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned, '/tmp', array(), 0.0 ) );
			$updater->capture_install_package_result( array( 'destination' => $this->installed_directory() ), $this->extra() );
			$updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'package/package.php' ),
				)
			);
			$updater->finalize_pending_install();
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertFileDoesNotExist( $owned );
		}
		public function test_failed_repeated_staging_clears_the_verified_marker(): void {
			list( $updater ) = $this->subject();
			$prepared        = $this->prepare_install( $updater );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Alter the exact staged fixture after its first verification to exercise repeated-callback refusal.
			file_put_contents( $prepared['stage'] . '/package.php', 'changed' );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_source_selection( $prepared['stage'], '/tmp', null, $this->extra() ) );
			$updater->finalize_pending_install();
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
		}
		#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_native_owners' )]
		public function test_begin_refusal_never_authorizes_mutation_or_completion( string $scenario ): void {
			$completed       = 0;
			list( $updater ) = $this->subject(
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static function () use ( $scenario ): mixed {
					return match ( $scenario ) {
						'throw' => throw new \RuntimeException( 'Begin failed.' ), 'empty' => '', default => false }; },
				native_mutation_complete: static function () use ( &$completed ): void {
					++$completed; }
			);
			$offer           = $this->offer( $updater );
			$archive         = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_source_selection( $this->staged(), '/tmp', null, $this->extra() ) );
			$updater->finalize_pending_install();
			self::assertSame( 0, $completed );
			self::assertFileDoesNotExist( $archive );
		}
		/** @return list<array{string}> */
		public static function invalid_native_owners(): array {
			return array( array( 'throw' ), array( 'empty' ), array( 'nonstring' ) ); }

		public function test_captured_native_completion_survives_provider_loss_and_refresh(): void {
			$available       = true;
			$events          = array();
			list( $updater ) = $this->subject(
				operation_guard: static function () use ( &$available ): bool {
					return $available; },
				native_mutation_begin: static function ( string $type, string $identity ) use ( &$events ): string {
					$events[] = array( 'begin', $type, $identity );
					return 'owner'; },
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$events ): void {
					$events[] = array( $owner, $type, $identity, $outcome ); }
			);
			$prepared        = $this->prepare_install( $updater );
			self::assertCount( 1, $events );
			$available = false;
			self::assertFalse( $updater->refresh() );
			$updater->capture_install_package_result( array( 'destination' => $this->installed_directory() ), $this->extra() );
			$updater->finalize_pending_install();
			$updater->finalize_pending_install();
			self::assertSame( array( array( 'begin', 'plugin', 'package/package.php' ), array( 'owner', 'plugin', 'package/package.php', 'verified_success' ) ), $events );
			self::assertFileDoesNotExist( $prepared['archive'] );
		}

		public function test_native_completion_failure_never_reports_success(): void {
			$calls                        = 0;
			list( $updater, , $database ) = $this->subject(
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner',
				native_mutation_complete: static function () use ( &$calls ): void {
					++$calls;
					throw new \RuntimeException( 'Marker retained.' ); }
			);
			$prepared                     = $this->prepare_install( $updater );
			$updater->finalize_pending_install();
			$updater->finalize_pending_install();
			self::assertSame( 1, $calls );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertSame( 'outcome_uncertain', $updater->status()['failure_code'] );
			self::assertFileDoesNotExist( $prepared['archive'] );
			self::assertSame( 'uncertain', $this->retained_outcome( $updater )['outcome'] );
			self::assertSame( array(), $database->rows() );
		}

		public function test_failed_native_result_defers_uncertain_callback_until_finalization(): void {
			$outcomes        = array();
			list( $updater ) = $this->subject(
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$outcomes ): void {
					$outcomes[] = array( $owner, $type, $identity, $outcome ); }
			);
			$prepared        = $this->prepare_install( $updater );
			$updater->capture_install_package_result( false, $this->extra() );
			self::assertSame( array(), $outcomes );
			$updater->finalize_pending_install();
			self::assertSame( array( array( 'owner', 'plugin', 'package/package.php', 'uncertain' ) ), $outcomes );
			self::assertFileDoesNotExist( $prepared['archive'] );
		}

		public function test_verified_install_with_failed_private_cleanup_reports_uncertain(): void {
			$outcomes        = array();
			list( $updater ) = $this->subject(
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$outcomes ): void {
					$outcomes[] = array( $owner, $type, $identity, $outcome ); }
			);
			$prepared        = $this->prepare_install( $updater, unlink_archive: false );
			$directory       = dirname( $prepared['archive'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove write bit on temp parent dir so TemporaryArtifact::discard() fails deterministically.
			chmod( $directory, 0500 );
			try {
				$updater->finalize_pending_install();
				self::assertSame( array( array( 'owner', 'plugin', 'package/package.php', 'uncertain' ) ), $outcomes );
				self::assertNotContains( 'update_completed', $updater->diagnostics() );
			} finally {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode before teardown.
				@chmod( $directory, 0700 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture archive.
				@unlink( $prepared['archive'] );
			}
		}

		public function test_unavailable_guard_rejects_preexisting_offer_before_provider_io(): void {
			list( $updater, $adapter ) = $this->subject(
				operation_guard: static fn (): bool => false,
				native_mutation_begin: static fn (): string => 'owner',
				native_mutation_complete: static function (): void {}
			);
			self::assertFalse( $updater->filter_update( array( 'package' => 'cached' ), array(), 'package/package.php', array() ) );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, 'cached', null, $this->extra() ) );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_source_selection( '/prepared', '/tmp', null, $this->extra() ) );
			self::assertSame( 0, $adapter->list_calls + $adapter->inspect_calls + $adapter->acquire_calls );
		}

		public function test_guard_alone_fails_closed_before_provider_io(): void {
			foreach ( array( false, new \RuntimeException( 'guard failed' ) ) as $outcome ) {
				list( $updater, $adapter ) = $this->subject(
					operation_guard: static function () use ( $outcome ): bool {
						if ( $outcome instanceof \RuntimeException ) {
							throw $outcome;
						}
						return $outcome;
					}
				);
				self::assertFalse(
					$updater->filter_update(
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => $this->uri(),
						),
						'package/package.php',
						array()
					)
				);
				self::assertSame( array( 0, 0, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			}
		}

		public function test_mutation_callbacks_require_a_guard_and_a_complete_pair(): void {
			list( , $adapter, $database, , $binding ) = $this->subject();
			$guard                                    = static fn (): bool => true;
			$begin                                    = static fn (): string => 'owner';
			$complete                                 = static function (): void {};
			foreach ( array( array( null, $begin, $complete ), array( $guard, $begin, null ), array( $guard, null, $complete ) ) as $callbacks ) {
				self::assertNull( NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, $database, $this->policy(), operation_guard: $callbacks[0], native_mutation_begin: $callbacks[1], native_mutation_complete: $callbacks[2] ) );
			}
		}

		private const CHECK_FILTER = 'ran_wp_release_updater_check_releases_v1';
		/** @return array<string,mixed> */
		private function manual_check( NativePackageUpdater $updater, string $type = 'plugin', string $identity = 'package/package.php' ): array {
			$report = $updater->filter_check_releases( null, $type, $identity );
			self::assertIsArray( $report );
			return $report;
		}
		public function test_read_only_check_for_disabled_still_discovers_beside_the_blocked_native_paths(): void {
			list( $updater, $adapter, $database, $descriptor ) = $this->subject( 'disabled', native_discovery_reuse: true );
			$report = $this->manual_check( $updater );
			self::assertSame( 'newer_release_observed', $report['reason'] );
			self::assertFalse( $report['offered'] );
			$discovery = $adapter->list_calls;
			$counts    = array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls );
			self::assertGreaterThan( 0, $discovery );
			$rows = $database->rows();
			// The three gated paths neither reuse nor add to what the check did.
			$package   = ( new \ReflectionMethod( $updater, 'token' ) )->invoke( $updater, $descriptor );
			$transient = (object) array( 'response' => array( 'package/package.php' => (object) array( 'package' => $package ) ) );
			self::assertSame( 'keep', $updater->filter_plugin_information( 'keep', 'plugin_information', (object) array( 'slug' => 'ran-wp-release-updater-' . substr( hash( 'sha256', "plugin\0package/package.php" ), 0, 24 ) ) ) );
			self::assertInstanceOf( \WP_Error::class, $updater->filter_pre_download( false, $package, null, $this->extra() ) );
			self::assertSame( $transient, $updater->filter_cached_update( $transient ) );
			self::assertSame( array(), $transient->response );
			self::assertSame( $counts, array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			self::assertSame( $rows, $database->rows() );
			// The blocked paths do not disable the check: it still discovers afresh.
			self::assertSame( 'newer_release_observed', $this->manual_check( $updater )['reason'] );
			self::assertGreaterThan( $discovery, $adapter->list_calls );
		}
		public function test_manual_check_registers_its_filter_with_every_target(): void {
			list( $updater ) = $this->subject( 'disabled' );
			$updater->register();
			$hooks = array_filter( $GLOBALS['ran_wp_release_updater_test_hooks'], static fn( array $hook ): bool => self::CHECK_FILTER === $hook[1] );
			self::assertCount( 1, $hooks );
		}
		public function test_manual_check_when_disabled_reports_the_release_without_any_offer_state(): void {
			$GLOBALS['ran_wp_release_updater_test_deleted_transients'] = array();
			list( $updater, $adapter )                                 = $this->subject( 'disabled', native_discovery_reuse: true );
			$report = $this->manual_check( $updater );
			self::assertSame(
				array(
					'status'                    => 'succeeded',
					'reason'                    => 'newer_release_observed',
					'policy'                    => 'disabled',
					'relationship'              => 'newer',
					'installed_version'         => '1.0.0',
					'candidate_version'         => '2.0.0',
					'candidate_validation_code' => null,
					'offered'                   => false,
				),
				$report
			);
			self::assertSame( 1, $adapter->list_calls );
			// No offer token or offer fields can be read from anything the check returned or kept.
			foreach ( $report as $value ) {
				self::assertFalse( is_string( $value ) && str_contains( $value, 'ran-wp-release-updater:' ) );
			}
			self::assertNull( $updater->status()['offered_version'] );
			self::assertNull( $updater->status()['offered_release_identity'] );
			$state = new \ReflectionObject( $updater );
			self::assertNull( $state->getProperty( 'descriptor' )->getValue( $updater ) );
			self::assertNull( $state->getProperty( 'discovery_snapshot' )->getValue( $updater ) );
			// The transient is neither written nor cleared by the check, and the cached-entry filter has nothing to remove.
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
			$transient           = new \stdClass();
			$transient->response = array();
			self::assertSame( array(), $updater->filter_cached_update( $transient )->response );
			// Native checks stay policy-gated: no new discovery and no offer, exactly as before.
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( 1, $adapter->list_calls );
			self::assertSame( 'policy_disabled', end( $GLOBALS['ran_wp_release_updater_test_observations'] )[1]['reason'] );
			self::assertSame( 'skipped', end( $GLOBALS['ran_wp_release_updater_test_observations'] )[1]['status'] );
		}
		public function test_manual_check_does_not_leave_a_reusable_discovery_snapshot(): void {
			list( $updater, $adapter ) = $this->subject( 'manual', native_discovery_reuse: true );
			$this->manual_check( $updater );
			$state = new \ReflectionObject( $updater );
			self::assertNull( $state->getProperty( 'descriptor' )->getValue( $updater ) );
			self::assertNull( $state->getProperty( 'discovery_snapshot' )->getValue( $updater ) );
			// A leaked snapshot would let this native check offer without asking the provider again.
			$this->offer( $updater );
			self::assertSame( 2, $adapter->list_calls );
		}
		public function test_manual_check_leaves_native_status_untouched(): void {
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->offer( $updater );
			$before = $updater->status();
			$this->manual_check( $updater );
			self::assertSame( $before, $updater->status() );
			self::assertSame( 2, $adapter->list_calls );
		}
		public function test_manual_check_discovers_afresh_and_preserves_earlier_native_discovery_state(): void {
			list( $updater, $adapter ) = $this->subject( 'manual', native_discovery_reuse: true );
			$offer                     = $this->offer( $updater );
			self::assertSame( 1, $adapter->list_calls );
			$state      = new \ReflectionObject( $updater );
			$descriptor = $state->getProperty( 'descriptor' )->getValue( $updater );
			$snapshot   = $state->getProperty( 'discovery_snapshot' )->getValue( $updater );
			$status     = $updater->status();
			// The check discovers a different descriptor object, so restoring the earlier one is observable.
			$second                 = $this->with_release_identity( $descriptor, 'release:3', 'v2.0.1' );
			$adapter->list_response = array( 'candidates' => array( $this->candidate( $second ) ) );
			$adapter->inspect_outcomes[ $second->release_identity() ] = $second;
			self::assertNotSame( $descriptor, $second );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			// The native snapshot must not answer the check: it asks the provider and is observed.
			$report = $this->manual_check( $updater );
			self::assertSame( 'newer_release_observed', $report['reason'] );
			self::assertSame( 2, $adapter->list_calls );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( array( 'ran_wp_release_updater_check_started_v1', 'ran_wp_release_updater_check_completed_v1' ), array( $events[0][0], $events[1][0] ) );
			// The earlier native state is intact: same descriptor and snapshot, same status, same reusable offer.
			self::assertSame( $descriptor, $state->getProperty( 'descriptor' )->getValue( $updater ) );
			self::assertSame( $snapshot, $state->getProperty( 'discovery_snapshot' )->getValue( $updater ) );
			self::assertSame( $status, $updater->status() );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$again = $this->offer( $updater );
			self::assertSame( $offer['package'], $again['package'] );
			self::assertSame( 2, $adapter->list_calls );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_observations'] );
		}
		public function test_a_throwing_observer_cannot_leave_native_state_polluted_by_the_check(): void {
			list( $updater ) = $this->subject( 'manual', native_discovery_reuse: true );
			$this->offer( $updater );
			$status = $updater->status();
			$GLOBALS['ran_wp_release_updater_test_observer_throws'] = true;
			try {
				$this->manual_check( $updater );
				self::fail( 'Listener exception must escape the check.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'Observer failed.', $failure->getMessage() );
			}
			self::assertSame( $status, $updater->status() );
		}
		public function test_manual_check_reports_liveness_lost_without_facts(): void {
			$calls                     = new \stdClass();
			$calls->adapter            = null;
			list( $updater, $adapter ) = $this->subject(
				'disabled',
				operation_guard: static function () use ( $calls ): bool {
					return ! $calls->adapter instanceof ControllableReleaseAdapter || 0 === $calls->adapter->list_calls;
				}
			);
			$calls->adapter            = $adapter;
			$report                    = $this->manual_check( $updater );
			self::assertSame( 'runtime_liveness_lost', $report['reason'] );
			self::assertSame( 'failed', $report['status'] );
			self::assertNull( $report['candidate_version'] );
			self::assertFalse( $report['offered'] );
			self::assertNull( ( new \ReflectionObject( $updater ) )->getProperty( 'descriptor' )->getValue( $updater ) );
		}
		public function test_manual_check_reports_nothing_stale_when_busy(): void {
			list( $updater ) = $this->subject( 'manual' );
			$this->prepare_install( $updater );
			$busy = $this->manual_check( $updater );
			self::assertSame( 'runtime_busy', $busy['reason'] );
			self::assertNull( $busy['candidate_version'] );
			self::assertNull( $busy['relationship'] );
			self::assertNull( $busy['candidate_validation_code'] );
		}
		public function test_manual_check_reports_a_second_consecutive_check(): void {
			list( $updater, $adapter ) = $this->subject( 'disabled' );
			self::assertSame( 'newer_release_observed', $this->manual_check( $updater )['reason'] );
			self::assertSame( 'newer_release_observed', $this->manual_check( $updater )['reason'] );
			self::assertSame( 2, $adapter->list_calls );
		}
		public function test_manual_check_emits_one_started_and_completed_observation_for_disabled(): void {
			list( $updater ) = $this->subject( 'disabled' );
			$this->manual_check( $updater );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( array( 'ran_wp_release_updater_check_started_v1', 'ran_wp_release_updater_check_completed_v1' ), array( $events[0][0], $events[1][0] ) );
			self::assertSame( $events[0][1]['check_id'], $events[1][1]['check_id'] );
			self::assertSame( 'succeeded', $events[1][1]['status'] );
			self::assertSame( 'newer_release_observed', $events[1][1]['reason'] );
			self::assertSame( '2.0.0', $events[1][1]['candidate_version'] );
			self::assertNull( $events[1][1]['offered_version'] );
		}
		public function test_forced_off_is_blocked_before_any_provider_work_and_is_reported_distinctly(): void {
			list( $forced, $forced_adapter ) = $this->subject( 'forced-off' );
			$report                          = $this->manual_check( $forced );
			self::assertSame( 'skipped', $report['status'] );
			self::assertSame( 'policy_forced_off', $report['reason'] );
			self::assertSame( 'forced-off', $report['policy'] );
			self::assertFalse( $report['offered'] );
			self::assertNull( $report['candidate_version'] );
			self::assertSame( 0, $forced_adapter->list_calls );
			self::assertSame( 0, $forced_adapter->inspect_calls );
			self::assertSame( 0, $forced_adapter->acquire_calls );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertSame( 'policy_forced_off', $events[1][1]['reason'] );
			self::assertSame( 'skipped', $events[1][1]['status'] );
			// A disabled package never reports the site-configuration reason.
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			list( $disabled )                                    = $this->subject( 'disabled' );
			self::assertNotSame( 'policy_forced_off', $this->manual_check( $disabled )['reason'] );
			// Native checks keep their existing, already distinct skip reasons.
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse(
				$forced->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( 'policy_forced_off', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['reason'] );
			self::assertSame( 0, $forced_adapter->list_calls );
		}
		public function test_manual_check_reports_rejected_and_failed_outcomes_like_other_policies(): void {
			list( $updater, $adapter ) = $this->subject( 'disabled' );
			$adapter->list_response    = array(
				'candidates' => array(
					array(
						'release_identity' => '',
						'tag'              => 5,
						'version'          => '2.0.0',
					),
				),
			);
			$bad                       = $this->manual_check( $updater );
			self::assertSame( 'failed', $bad['status'] );
			self::assertSame( 'candidate_invalid', $bad['reason'] );
			list( $rejecting ) = $this->subject(
				'disabled',
				descriptor_admission: static function ( IdentityDescriptor $descriptor ): bool {
					unset( $descriptor );
					return false;
				}
			);
			$rejected          = $this->manual_check( $rejecting );
			self::assertSame( 'rejected', $rejected['status'] );
			self::assertSame( 'candidate_rejected', $rejected['reason'] );
			self::assertFalse( $rejected['offered'] );
		}

		public function test_read_only_discovery_defers_archive_validation_to_explicit_inspection(): void {
			$uri   = $this->uri();
			$cases = array(
				'version mismatch' => array(
					array( 'package/package.php' => "<?php\n/*\nPlugin Name: Package\nVersion: 9.9.9\nUpdate URI: {$uri}\n*/" ),
					'archive_version_mismatch',
				),
				'unsafe path'      => array(
					array(
						'package/package.php'   => "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: {$uri}\n*/",
						'package/../escape.php' => '<?php',
					),
					'archive_path_unsafe',
				),
				'root mismatch'    => array(
					array( 'other-root/package.php' => "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: {$uri}\n*/" ),
					'archive_root_mismatch',
				),
				'size limit bomb'  => array(
					array(
						'package/package.php' => "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: {$uri}\n*/",
						'package/bomb.bin'    => str_repeat( "\0", 200000 ),
					),
					'archive_size_limit',
				),
			);

			foreach ( $cases as $label => [$entries, $expected_code] ) {
				$archive_path = tempnam( $this->temporary_directory, 'ran-native-bad-' );
				self::assertIsString( $archive_path );
				$this->paths[] = $archive_path;
				$zip           = new \ZipArchive();
				self::assertTrue( $zip->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
				foreach ( $entries as $entry_name => $contents ) {
					self::assertTrue( $zip->addFromString( $entry_name, $contents ) );
				}
				self::assertTrue( $zip->close() );

				$descriptor = $this->descriptor( $archive_path, 'stable', false );
				$binding    = $this->binding( 'manual', 'stable' );
				$adapter    = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
				$updater    = NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, new FakeOptionDatabase( 100 ), $this->policy() );
				self::assertInstanceOf( NativePackageUpdater::class, $updater );
				$GLOBALS['ran_wp_release_updater_test_observations'] = array();

				$report = $this->manual_check( $updater );
				$events = $GLOBALS['ran_wp_release_updater_test_observations'];

				self::assertSame( 'succeeded', $report['status'], $label );
				self::assertSame( 'newer_release_observed', $report['reason'], $label );
				self::assertNull( $report['candidate_validation_code'], $label );
				self::assertSame( 0, $adapter->acquire_calls, $label );
				self::assertCount( 2, $events, $label );
				self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0], $label );
				self::assertNull( $events[1][1]['candidate_validation_code'] );
				$offer  = $this->offer( $updater );
				$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $result, $label );
				self::assertSame( $expected_code, $updater->status()['failure_code'], $label );
				self::assertSame( 1, $adapter->acquire_calls, $label );
			}

			self::assertFalse( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( 'unlisted_code' ) );
			foreach ( array(
				'archive_entry_limit',
				'archive_entry_unreadable',
				'archive_file_identity_mismatch',
				'archive_header_duplicate',
				'archive_header_missing',
				'archive_header_unreadable',
				'archive_identity_verified',
				'archive_metadata_identity_mismatch',
				'archive_path_duplicate',
				'archive_path_unsafe',
				'archive_php_requirement_incompatible',
				'archive_root_mismatch',
				'archive_size_limit',
				'archive_target_policy_invalid',
				'archive_unreadable',
				'archive_update_uri_mismatch',
				'archive_version_mismatch',
				'archive_wordpress_requirement_incompatible',
				'archive_zip_extension_unavailable',
			) as $archive_code ) {
				self::assertTrue(
					\RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( $archive_code ),
					$archive_code
				);
			}
		}
		public function test_manual_check_is_ignored_for_other_targets_and_when_not_live(): void {
			list( $updater, $adapter ) = $this->subject( 'disabled' );
			self::assertNull( $updater->filter_check_releases( null, 'theme', 'package/package.php' ) );
			self::assertNull( $updater->filter_check_releases( null, 'plugin', 'other/other.php' ) );
			self::assertSame( 'kept', $updater->filter_check_releases( 'kept', 'plugin', 'other/other.php' ) );
			self::assertNull( $updater->filter_check_releases( null, 'plugin', 7 ) );
			self::assertSame( 0, $adapter->list_calls );
			list( $guarded, $guarded_adapter ) = $this->subject( 'disabled', operation_guard: static fn(): bool => false );
			self::assertNull( $guarded->filter_check_releases( null, 'plugin', 'package/package.php' ) );
			self::assertSame( 0, $guarded_adapter->list_calls );
		}
		public function test_manual_check_does_not_change_manual_or_automatic_offers(): void {
			foreach ( array( 'manual', 'automatic' ) as $mode ) {
				list( $updater, $adapter ) = $this->subject( $mode );
				$offer                     = $this->offer( $updater );
				$before                    = $updater->status();
				$report                    = $this->manual_check( $updater );
				self::assertSame( 'newer_release_observed', $report['reason'] );
				self::assertSame( $mode, $report['policy'] );
				self::assertFalse( $report['offered'] );
				// The offered facts of the earlier native check remain, and the offer still verifies.
				self::assertSame( $before['offered_version'], $updater->status()['offered_version'] );
				self::assertSame( $before['offered_release_identity'], $updater->status()['offered_release_identity'] );
				self::assertSame( 'automatic' === $mode, $offer['autoupdate'] );
				self::assertSame( 2, $adapter->list_calls );
				$again = $this->offer( $updater );
				self::assertSame( $offer['package'], $again['package'] );
				self::assertSame( $offer['autoupdate'], $again['autoupdate'] );
			}
		}
		public function test_manual_check_refuses_while_a_native_install_is_pending(): void {
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->prepare_install( $updater );
			$calls  = $adapter->list_calls;
			$report = $this->manual_check( $updater );
			self::assertSame( 'runtime_busy', $report['reason'] );
			self::assertSame( 'failed', $report['status'] );
			self::assertSame( $calls, $adapter->list_calls );
		}

		private function wire_transient_hooks( NativePackageUpdater $updater, string $transient = 'update_plugins' ): void {
			$GLOBALS['ran_wp_release_updater_test_transient_filters'][ 'site_transient_' . $transient ][]         = array( $updater, 'filter_cached_update' );
			$GLOBALS['ran_wp_release_updater_test_transient_filters'][ 'pre_set_site_transient_' . $transient ][] = array( $updater, 'filter_store_update' );
		}

		/** @return array{NativePackageUpdater,ControllableReleaseAdapter,IdentityDescriptor} */
		private function theme_refresh_subject( string $mode = 'manual', string $installed_version = '1.0.0' ): array {
			$archive_path = $this->temporary_directory . '/theme-refresh-' . bin2hex( random_bytes( 4 ) ) . '.zip';
			$zip          = new \ZipArchive();
			self::assertTrue( $zip->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( 'package/style.css', "/*\nTheme Name: Theme\nVersion: 2.0.0\nUpdate URI: " . $this->uri() . "\nRequires at least: 6.5\nRequires PHP: 8.2\n*/\n" ) );
			self::assertTrue( $zip->close() );
			$this->paths[] = $archive_path;
			$binding       = array_merge(
				$this->binding( $mode ),
				array(
					'installed_package_identity' => 'package',
					'target_type'                => 'theme',
				)
			);
			$descriptor    = IdentityDescriptor::create(
				array(
					'artifact_filename'          => 'package.zip',
					'artifact_identity'          => 'asset:2',
					'artifact_sha256'            => hash_file( 'sha256', $archive_path ),
					'artifact_size'              => filesize( $archive_path ),
					'assurance_facts'            => array(
						'exact_artifact_identity'       => true,
						'exact_commit_identity'         => true,
						'exact_reacquisition_supported' => true,
						'exact_release_identity'        => true,
						'provenance_verified'           => true,
						'publication_immutable'         => true,
						'repository_identity_stable'    => true,
						'trusted_digest_source'         => true,
					),
					'canonical_update_uri'       => $this->uri(),
					'channel'                    => 'stable',
					'commit_identity'            => 'commit:2',
					'installed_package_identity' => 'package',
					'prerelease'                 => false,
					'provider_code'              => 'neutral',
					'release_identity'           => 'release:2',
					'repository_identity'        => 'repo:1',
					'repository_locator'         => 'owner/package',
					'tag'                        => 'v2.0.0',
					'target_type'                => 'theme',
					'version'                    => '2.0.0',
				)
			);
			$adapter       = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$config        = array_merge(
				$this->config( $mode, $installed_version ),
				array(
					'installed_package_identity' => 'package',
					'target_type'                => 'theme',
				)
			);
			$policy        = array_merge(
				$this->policy(),
				array(
					'header_file'                => 'style.css',
					'installed_package_identity' => 'package',
					'metadata_name'              => 'Theme',
					'target_type'                => 'theme',
				)
			);
			$updater       = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase( 100 ), $policy );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );
			return array( $updater, $adapter, $descriptor );
		}

		public function test_refresh_target_ignores_other_targets_non_live_and_busy_without_touching_transient(): void {
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$seed                      = (object) array(
				'last_checked' => 1700000000,
				'response'     => array( 'other/other.php' => (object) array( 'package' => 'other' ) ),
			);
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = clone $seed;

			self::assertNull( $updater->filter_refresh_target( null, 'theme', 'package/package.php' ) );
			self::assertNull( $updater->filter_refresh_target( null, 'plugin', 'other/other.php' ) );
			self::assertSame( 'kept', $updater->filter_refresh_target( 'kept', 'plugin', 'other/other.php' ) );
			self::assertNull( $updater->filter_refresh_target( null, 'plugin', 7 ) );
			self::assertSame( 0, $adapter->list_calls );

			list( $guarded, $guarded_adapter ) = $this->subject( 'manual', operation_guard: static fn(): bool => false );
			self::assertNull( $guarded->filter_refresh_target( null, 'plugin', 'package/package.php' ) );
			self::assertSame( 0, $guarded_adapter->list_calls );

			// Every busy predicate (exact, native_beginning, native_owner, active) must refuse cleanly.
			$before_status = $updater->status();
			$attempt       = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
			$busy_states   = array(
				'exact'            => ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::class ) )->newInstanceWithoutConstructor(),
				'native_beginning' => true,
				'native_owner'     => 'owner',
			);
			foreach ( $busy_states as $property_name => $busy_value ) {
				$prop = new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, $property_name );
				$prop->setValue( $attempt, $busy_value );
				try {
					$busy = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				} finally {
					$prop->setValue( $attempt, 'native_beginning' === $property_name ? false : null );
				}
				self::assertIsArray( $busy, $property_name );
				self::assertSame( 'failed', $busy['status'], $property_name );
				self::assertSame( 'runtime_busy', $busy['reason'], $property_name );
				self::assertFalse( $busy['offered'], $property_name );
				self::assertSame( 0, $adapter->list_calls, $property_name );
				self::assertSame( $before_status, $updater->status(), $property_name );
				self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_set_transients'], $property_name );
			}

			$this->prepare_install( $updater );
			$before_status = $updater->status();
			self::assertSame( '1.0.0', $before_status['installed_version'] );
			self::assertSame( '2.0.0', $before_status['candidate_version'] );
			$busy = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $busy );
			self::assertSame( 'failed', $busy['status'] );
			self::assertSame( 'runtime_busy', $busy['reason'] );
			self::assertNull( $busy['relationship'] );
			self::assertNull( $busy['installed_version'] );
			self::assertNull( $busy['candidate_version'] );
			self::assertNull( $busy['offered_version'] );
			self::assertNull( $busy['candidate_validation_code'] );
			self::assertFalse( $busy['offered'] );
			self::assertSame( $before_status, $updater->status() );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_set_transients'] );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
		}

		public function test_refresh_target_upserts_only_selected_plugin_resets_snapshot_and_preserves_siblings(): void {
			list( $updater, $adapter ) = $this->subject( 'manual', native_discovery_reuse: true );
			$this->wire_transient_hooks( $updater );
			// Seed an in-request discovery snapshot; refresh_target must bypass it without clearing the transient.
			$this->offer( $updater );
			self::assertSame( 1, $adapter->list_calls );

			$sibling_offer = (object) array(
				'plugin'      => 'sibling/sibling.php',
				'new_version' => '3.0.0',
				'package'     => 'ran-wp-release-updater:metadata:v1:sibling-token',
			);
			$unrelated     = (object) array(
				'plugin'      => 'other/other.php',
				'new_version' => '4.0.0',
				'package'     => 'https://downloads.wordpress.org/plugin/other.4.0.0.zip',
			);
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked'                           => 1700000123,
				'checked'                                => array(
					'package/package.php' => '0.9.0',
					'other/other.php'     => '3.9.0',
				),
				'response'                               => array( 'other/other.php' => $unrelated ),
				'no_update'                              => array( 'package/package.php' => (object) array( 'plugin' => 'package/package.php' ) ),
				'translations'                           => array( array( 'slug' => 'other' ) ),
				'ran_wp_release_updater_metadata_offers' => array(
					'sibling/sibling.php' => array(
						'offer'   => $sibling_offer,
						'checked' => '2.0.0',
					),
				),
			);
			$GLOBALS['ran_wp_release_updater_test_observations']                      = array();

			$report = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertSame(
				array(
					'status'                    => 'succeeded',
					'reason'                    => 'update_available',
					'policy'                    => 'manual',
					'relationship'              => 'newer',
					'installed_version'         => '1.0.0',
					'candidate_version'         => '2.0.0',
					'offered_version'           => '2.0.0',
					'candidate_validation_code' => null,
					'offered'                   => true,
				),
				$report
			);
			self::assertSame( 2, $adapter->list_calls );
			self::assertSame( 0, $adapter->acquire_calls );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'] );
			self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_wp_release_updater_test_set_transients'] );
			self::assertSame( '2.0.0', $updater->status()['offered_version'] );
			self::assertIsInt( $updater->status()['last_check'] );
			self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'] );
			self::assertSame( 'update_available', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['reason'] );

			$raw = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
			self::assertSame( 1700000123, $raw->last_checked );
			self::assertSame( array( array( 'slug' => 'other' ) ), $raw->translations );
			self::assertArrayHasKey( 'other/other.php', $raw->response );
			self::assertArrayNotHasKey( 'package/package.php', $raw->response );
			self::assertArrayNotHasKey( 'package/package.php', $raw->no_update );
			self::assertArrayHasKey( 'package/package.php', $raw->ran_wp_release_updater_metadata_offers );
			self::assertSame( '1.0.0', $raw->ran_wp_release_updater_metadata_offers['package/package.php']['checked'] );
			self::assertArrayHasKey( 'sibling/sibling.php', $raw->ran_wp_release_updater_metadata_offers );

			$visible = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $visible );
			self::assertArrayHasKey( 'package/package.php', $visible->response );
			self::assertInstanceOf( \stdClass::class, $visible->response['package/package.php'] );
			self::assertSame( '2.0.0', $visible->response['package/package.php']->new_version );
			self::assertStringStartsWith( 'ran-wp-release-updater:metadata:v1:', $visible->response['package/package.php']->package );
			self::assertSame( '1.0.0', $visible->checked['package/package.php'] );
			self::assertArrayHasKey( 'other/other.php', $visible->response );
		}

		public function test_refresh_target_handles_theme_cold_cache_upsert_and_eviction(): void {
			list( $updater, $adapter ) = $this->theme_refresh_subject();
			$this->wire_transient_hooks( $updater, 'update_themes' );

			// Cold cache: no update_themes transient yet; must not fabricate last_checked.
			$report = $updater->filter_refresh_target( null, 'theme', 'package' );
			self::assertIsArray( $report );
			self::assertSame( 'update_available', $report['reason'] );
			self::assertTrue( $report['offered'] );
			self::assertSame( 0, $adapter->acquire_calls );
			$raw = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'];
			self::assertFalse( property_exists( $raw, 'last_checked' ) );
			self::assertArrayHasKey( 'package', $raw->ran_wp_release_updater_metadata_offers );

			$visible = get_site_transient( 'update_themes' );
			self::assertInstanceOf( \stdClass::class, $visible );
			self::assertIsArray( $visible->response['package'] );
			self::assertSame( '2.0.0', $visible->response['package']['new_version'] );

			// Warm cache with sibling theme + last_checked: withdrawing the release evicts only this theme and restores checked.
			$raw->last_checked            = 1700000500;
			$raw->checked                 = array( 'other-theme' => '1.2.0' );
			$raw->response['other-theme'] = array(
				'theme'       => 'other-theme',
				'new_version' => '1.3.0',
				'package'     => 'https://downloads.wordpress.org/theme/other-theme.1.3.0.zip',
			);
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'] = $raw;
			$adapter->list_response = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => false,
			);

			$evicted = $updater->filter_refresh_target( null, 'theme', 'package' );
			self::assertIsArray( $evicted );
			self::assertSame( 'succeeded', $evicted['status'] );
			self::assertSame( 'no_candidates', $evicted['reason'] );
			self::assertFalse( $evicted['offered'] );

			$after = get_site_transient( 'update_themes' );
			self::assertInstanceOf( \stdClass::class, $after );
			self::assertSame( 1700000500, $after->last_checked );
			self::assertArrayNotHasKey( 'package', $after->response );
			self::assertSame( '1.0.0', $after->checked['package'] );
			self::assertArrayHasKey( 'other-theme', $after->response );
		}

		public function test_refresh_target_evicts_withdrawn_and_rejected_offers_while_preserving_siblings(): void {
			foreach ( array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ) as $case ) {
				$this->tearDown();
				$this->setUp();
				list( $updater, $adapter, , $descriptor ) = $this->subject( 'manual' );
				$this->wire_transient_hooks( $updater );

				// Seed a cached offer for package/package.php plus sibling response and metadata-cache entries.
				$sibling_meta = array(
					'offer'   => (object) array( 'package' => 'ran-wp-release-updater:metadata:v1:sibling-token' ),
					'checked' => '2.0.0',
				);
				$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
					'last_checked' => 1700000200,
					'checked'      => array(
						'package/package.php' => '1.0.0',
						'other/other.php'     => '1.0.0',
					),
					'response'     => array( 'other/other.php' => (object) array( 'package' => 'sibling-zip' ) ),
					'no_update'    => array(),
					'ran_wp_release_updater_metadata_offers' => array( 'sibling/sibling.php' => $sibling_meta ),
				);
				$initial = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $initial );
				self::assertTrue( $initial['offered'] );

				if ( 'no_candidates' === $case ) {
					// Simulate a non-projected stale checked version and no_update entries so eviction must clean both.
					$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->checked['package/package.php'] = '0.9.0';
					unset( $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->ran_wp_release_updater_metadata_offers['package/package.php'] );
					$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->response['package/package.php']  = (object) array( 'package' => 'stale-non-projected' );
					$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->no_update['package/package.php'] = (object) array( 'plugin' => 'package/package.php' );
					$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->no_update['other/other.php']     = (object) array( 'plugin' => 'other/other.php' );
					$adapter->list_response = array(
						'candidates'       => array(),
						'not_modified'     => false,
						'search_exhausted' => false,
					);
				} elseif ( 'no_newer_candidate' === $case ) {
					$adapter->list_response = array(
						'candidates'       => array(
							array(
								'release_identity' => 'release:1',
								'tag'              => 'v1.0.0',
								'version'          => '1.0.0',
							),
						),
						'not_modified'     => false,
						'search_exhausted' => false,
					);
				} elseif ( 'candidate_rejected' === $case ) {
					$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'package_incompatible' );
				} else {
					$facts = $descriptor->to_array();
					unset( $facts['fingerprint'] );
					$facts['assurance_facts']['exact_reacquisition_supported'] = false;
					$adapter->inspect_descriptor                               = IdentityDescriptor::create( $facts );
				}

				$report = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $report );
				self::assertSame( $case, $report['reason'], $case );
				self::assertFalse( $report['offered'], $case );
				$after = get_site_transient( 'update_plugins' );
				self::assertInstanceOf( \stdClass::class, $after );
				self::assertArrayNotHasKey( 'package/package.php', $after->response, $case );
				self::assertSame( '1.0.0', $after->checked['package/package.php'], $case );
				self::assertArrayHasKey( 'other/other.php', $after->response, $case );
				self::assertSame( 1700000200, $after->last_checked, $case );
				$raw = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
				self::assertSame( array( 'sibling/sibling.php' => $sibling_meta ), $raw->ran_wp_release_updater_metadata_offers, $case );
				self::assertSame( '1.0.0', $raw->checked['package/package.php'], $case );
				if ( 'no_candidates' === $case ) {
					self::assertArrayNotHasKey( 'package/package.php', $raw->no_update );
					self::assertArrayHasKey( 'other/other.php', $raw->no_update );
				}
			}

			// Eviction itself (without filter_store_update pruning) removes this target's metadata-cache key while keeping siblings.
			$this->tearDown();
			$this->setUp();
			list( $direct_updater, $direct_adapter ) = $this->subject( 'manual' );
			$direct_sibling                          = array(
				'offer'   => (object) array( 'package' => 'sibling-direct' ),
				'checked' => '2.0.0',
			);
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'checked'                                => array( 'package/package.php' => '1.0.0' ),
				'response'                               => array(),
				'ran_wp_release_updater_metadata_offers' => array(
					'package/package.php' => array(
						'offer'   => (object) array( 'package' => 'stale-direct' ),
						'checked' => '1.0.0',
					),
					'sibling/sibling.php' => $direct_sibling,
				),
			);
			$direct_adapter->list_response = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => false,
			);
			$direct_evicted                = $direct_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $direct_evicted );
			self::assertSame( 'no_candidates', $direct_evicted['reason'] );
			self::assertSame(
				array( 'sibling/sibling.php' => $direct_sibling ),
				$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->ran_wp_release_updater_metadata_offers
			);
		}

		public function test_refresh_target_reports_unexpected_failure_without_evicting_when_upsert_fails_after_rejected_candidate(): void {
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000111,
				'response'     => 'corrupted',
			);
			$adapter->list_response                 = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:3',
						'tag'              => 'v3.0.0',
						'version'          => '3.0.0',
					),
					array(
						'release_identity' => 'release:2',
						'tag'              => 'v2.0.0',
						'version'          => '2.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => false,
			);
			$adapter->inspect_outcomes['release:3'] = new ReleaseFailure( 'package_incompatible' );

			$report = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $report );
			self::assertSame( 'failed', $report['status'] );
			self::assertSame( 'unexpected_failure', $report['reason'] );
			self::assertFalse( $report['offered'] );
			self::assertNull( $report['offered_version'] );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_set_transients'] );
		}

		public function test_refresh_target_handles_transient_write_failure_unchanged_noop_and_eviction_failure(): void {
			try {
				// 1. Upsert write failure: set_site_transient() returns false and nothing is persisted.
				list( $updater, $adapter ) = $this->subject( 'manual' );
				$this->wire_transient_hooks( $updater );
				$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'fail';
				$failed = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $failed );
				self::assertSame( 'failed', $failed['status'] );
				self::assertSame( 'unexpected_failure', $failed['reason'] );
				self::assertFalse( $failed['offered'] );
				self::assertNull( $failed['offered_version'] );

				// 2. Upsert unchanged no-op: set_site_transient() returns false, but re-read confirms persisted offer.
				$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'unchanged';
				$unchanged = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $unchanged );
				self::assertSame( 'update_available', $unchanged['reason'] );
				self::assertTrue( $unchanged['offered'] );
				self::assertSame( '2.0.0', $unchanged['offered_version'] );

				// 3. Eviction write failure: set_site_transient() returns false while stale offer stays in storage.
				$adapter->list_response                                    = array(
					'candidates'       => array(),
					'not_modified'     => false,
					'search_exhausted' => false,
				);
				$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'fail';
				$evict_failed = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $evict_failed );
				self::assertSame( 'failed', $evict_failed['status'] );
				self::assertSame( 'unexpected_failure', $evict_failed['reason'] );
				self::assertFalse( $evict_failed['offered'] );

				// 4. Eviction write failure with an unprojected stale advisory still in ran_wp_release_updater_metadata_offers.
				$stored = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] ?? null;
				self::assertInstanceOf( \stdClass::class, $stored );
				$stored->response                               = array();
				$stored->ran_wp_release_updater_metadata_offers = array(
					'package/package.php' => array(
						'offer'   => (object) array( 'package' => 'stale-metadata-token' ),
						'checked' => '0.9.0',
					),
				);
				$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = $stored;
				$evict_meta_failed = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $evict_meta_failed );
				self::assertSame( 'failed', $evict_meta_failed['status'] );
				self::assertSame( 'unexpected_failure', $evict_meta_failed['reason'] );
				self::assertFalse( $evict_meta_failed['offered'] );
			} finally {
				$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'write';
			}
		}

		public function test_refresh_target_preserves_cached_offer_on_transient_failures_and_skips(): void {
			foreach ( array( 'not_modified', 'candidate_inspection_failed', 'rate_limited', 'policy_disabled', 'policy_forced_off', 'filesystem_unsupported', 'runtime_liveness_lost' ) as $case ) {
				$this->tearDown();
				$this->setUp();
				$live                      = true;
				$mode                      = 'policy_disabled' === $case ? 'disabled' : ( 'policy_forced_off' === $case ? 'forced-off' : 'manual' );
				list( $updater, $adapter ) = $this->subject(
					$mode,
					operation_guard: static function () use ( &$live ): bool {
						return $live;
					}
				);
				$this->wire_transient_hooks( $updater );

				// Seed an existing cached offer directly in the transient.
				$existing = (object) array(
					'plugin'      => 'package/package.php',
					'new_version' => '2.0.0',
					'package'     => 'existing-offer-token',
				);
				$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
					'last_checked' => 1700000300,
					'checked'      => array( 'package/package.php' => '1.0.0' ),
					'response'     => array( 'package/package.php' => $existing ),
				);
				$GLOBALS['ran_wp_release_updater_test_set_transients']                    = array();
				$GLOBALS['ran_wp_release_updater_test_observations']                      = array();

				if ( 'not_modified' === $case ) {
					$adapter->list_response = array(
						'candidates'       => array(),
						'not_modified'     => true,
						'search_exhausted' => false,
					);
				} elseif ( 'candidate_inspection_failed' === $case ) {
					$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'operation_failed' );
				} elseif ( 'rate_limited' === $case ) {
					$adapter->list_failure = new ReleaseFailure( 'rate_limited', 60 );
				} elseif ( 'filesystem_unsupported' === $case ) {
					$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'ssh2';
					\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
				} elseif ( 'runtime_liveness_lost' === $case ) {
					$adapter->on_inspect = static function () use ( &$live ): void {
						$live = false;
					};
				}

				try {
					$report = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				} finally {
					unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method'] );
					\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
				}
				self::assertIsArray( $report );
				self::assertFalse( $report['offered'], $case );
				self::assertSame( $case, $report['reason'], $case );
				if ( in_array( $case, array( 'candidate_inspection_failed', 'rate_limited' ), true ) ) {
					$expected_failure = 'candidate_inspection_failed' === $case ? 'operation_failed' : $case;
					self::assertSame( $expected_failure, \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' )['failure_code'] ?? null, $case );
				} else {
					self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_set_transients'], $case );
				}
				self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_deleted_transients'], $case );
				self::assertSame( $existing, $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->response['package/package.php'], $case );
				if ( 'rate_limited' === $case ) {
					self::assertSame( 'rate_limited', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['reason'] );
					self::assertSame( 'rate_limited', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_validation_code'] );
				}
			}
		}

		public function test_refresh_target_rechecks_cached_offer_when_search_is_exhausted(): void {
			$exhausted_list = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:1',
						'tag'              => 'v1.0.0',
						'version'          => '1.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => true,
			);

			// 1. Withdrawn (404 release_unavailable) on incomplete search with observed installed version -> evicts withdrawn offer and reports no_newer_candidate.
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000400,
				'checked'      => array(
					'package/package.php' => '1.0.0',
					'other/other.php'     => '1.0.0',
				),
				'response'     => array( 'other/other.php' => (object) array( 'package' => 'sibling' ) ),
			);
			$updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			$adapter->list_response                 = $exhausted_list;
			$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'release_unavailable' );
			$withdrawn                              = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $withdrawn );
			self::assertSame( 'succeeded', $withdrawn['status'] );
			self::assertSame( 'no_newer_candidate', $withdrawn['reason'] );
			self::assertSame( 'candidate_not_newer', $withdrawn['candidate_validation_code'] );
			self::assertFalse( $withdrawn['offered'] );
			self::assertSame( 'same', $updater->status()['relationship'] );
			$after_withdrawn = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_withdrawn );
			self::assertArrayNotHasKey( 'package/package.php', $after_withdrawn->response );
			self::assertSame( '1.0.0', $after_withdrawn->checked['package/package.php'] );
			self::assertArrayHasKey( 'other/other.php', $after_withdrawn->response );

			// 2. Invalidated (package_incompatible) -> definitive eviction as candidate_rejected.
			$this->tearDown();
			$this->setUp();
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000401,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			$adapter->list_response                 = $exhausted_list;
			$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'package_incompatible' );
			$invalidated                            = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $invalidated );
			self::assertSame( 'rejected', $invalidated['status'] );
			self::assertSame( 'candidate_rejected', $invalidated['reason'] );
			self::assertFalse( $invalidated['offered'] );
			self::assertArrayNotHasKey( 'package/package.php', get_site_transient( 'update_plugins' )->response );

			// 3. Transient failure during re-inspection -> preserves cached offer.
			$this->tearDown();
			$this->setUp();
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000402,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			$GLOBALS['ran_wp_release_updater_test_set_transients'] = array();
			$adapter->list_response                                = $exhausted_list;
			$adapter->inspect_outcomes['release:2']                = new ReleaseFailure( 'rate_limited', 60 );
			$transient_fail                                        = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $transient_fail );
			self::assertSame( 'failed', $transient_fail['status'] );
			self::assertSame( 'rate_limited', $transient_fail['reason'] );
			self::assertSame( 'rate_limited', $transient_fail['candidate_validation_code'] );
			self::assertFalse( $transient_fail['offered'] );
			self::assertSame( 'rate_limited', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' )['failure_code'] ?? null );
			self::assertArrayHasKey( 'package/package.php', get_site_transient( 'update_plugins' )->response );

			// 4. Cached offer still valid & newer -> refreshed as update_available.
			unset( $adapter->inspect_outcomes['release:2'] );
			$still_valid = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $still_valid );
			self::assertSame( 'succeeded', $still_valid['status'] );
			self::assertSame( 'update_available', $still_valid['reason'] );
			self::assertTrue( $still_valid['offered'] );
			self::assertArrayHasKey( 'package/package.php', get_site_transient( 'update_plugins' )->response );

			// 5. No cached offer when search is exhausted: zero usable releases reports search_exhausted; observed non-newer reports no_newer_candidate (no inspect() calls).
			$this->tearDown();
			$this->setUp();
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$adapter->list_response = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$no_cache               = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $no_cache );
			self::assertSame( 'failed', $no_cache['status'] );
			self::assertSame( 'search_exhausted', $no_cache['reason'] );
			self::assertSame( 'search_exhausted', $no_cache['candidate_validation_code'] );
			self::assertSame( 0, $adapter->inspect_calls );

			$adapter->list_response = $exhausted_list;
			$up_to_date_no_cache    = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $up_to_date_no_cache );
			self::assertSame( 'succeeded', $up_to_date_no_cache['status'] );
			self::assertSame( 'no_newer_candidate', $up_to_date_no_cache['reason'] );
			self::assertSame( 'candidate_not_newer', $up_to_date_no_cache['candidate_validation_code'] );
			self::assertSame( 'same', $up_to_date_no_cache['relationship'] );
			self::assertSame( 0, $adapter->inspect_calls );

			// 6. Exhausted listing with a rejected newer candidate (3.0.0) still re-checks cached valid 2.0.0 instead of evicting it.
			$this->tearDown();
			$this->setUp();
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000403,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$seeded = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded );
			self::assertTrue( $seeded['offered'] );
			$before_inspects                        = $adapter->inspect_calls;
			$adapter->list_response                 = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:3',
						'tag'              => 'v3.0.0',
						'version'          => '3.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$adapter->inspect_outcomes['release:3'] = new ReleaseFailure( 'package_incompatible' );
			$kept_after_rejected                    = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $kept_after_rejected );
			self::assertSame( 'succeeded', $kept_after_rejected['status'] );
			self::assertSame( 'update_available', $kept_after_rejected['reason'] );
			self::assertTrue( $kept_after_rejected['offered'] );
			self::assertSame( $before_inspects + 2, $adapter->inspect_calls );
			$after_rejected = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_rejected );
			self::assertArrayHasKey( 'package/package.php', $after_rejected->response );

			// 7. Re-inspection returns a mismatched tag/version -> admit_candidate() fails with candidate_descriptor_mismatch and preserves cache.
			$GLOBALS['ran_wp_release_updater_test_set_transients'] = array();
			$mismatched_facts                                      = $adapter->inspect_descriptor->to_array();
			unset( $mismatched_facts['fingerprint'] );
			$mismatched_facts['tag']                = 'v2.0.1';
			$mismatched_facts['version']            = '2.0.1';
			$adapter->list_response                 = $exhausted_list;
			$adapter->inspect_outcomes['release:2'] = IdentityDescriptor::create( $mismatched_facts );
			$mismatched                             = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $mismatched );
			self::assertSame( 'failed', $mismatched['status'] );
			self::assertSame( 'candidate_descriptor_mismatch', $mismatched['reason'] );
			self::assertFalse( $mismatched['offered'] );
			$mismatch_outcome = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' );
			self::assertSame( 'candidate_descriptor_mismatch', $mismatch_outcome['failure_code'] ?? null );
			self::assertSame( 'candidate_descriptor_mismatch', $mismatch_outcome['candidate_validation_code'] ?? null );
			$after_mismatch = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_mismatch );
			self::assertArrayHasKey( 'package/package.php', $after_mismatch->response );

			// 8. Re-inspection throws a generic Throwable -> transient failure preserves cached offer.
			$GLOBALS['ran_wp_release_updater_test_set_transients'] = array();
			$adapter->inspect_outcomes['release:2']                = new \RuntimeException( 'Transient socket reset.' );
			$generic_failure                                       = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $generic_failure );
			self::assertSame( 'failed', $generic_failure['status'] );
			self::assertSame( 'candidate_inspection_failed', $generic_failure['reason'] );
			self::assertFalse( $generic_failure['offered'] );
			self::assertSame( 'operation_failed', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' )['failure_code'] ?? null );
			$after_generic = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_generic );
			self::assertArrayHasKey( 'package/package.php', $after_generic->response );

			// 9. Re-inspection violates target binding -> InvalidArgumentException evicts as candidate_rejected.
			$wrong_repo_facts = $adapter->inspect_descriptor->to_array();
			unset( $wrong_repo_facts['fingerprint'] );
			$wrong_repo_facts['repository_identity'] = 'repo:999';
			$adapter->inspect_outcomes['release:2']  = IdentityDescriptor::create( $wrong_repo_facts );
			$binding_failed                          = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $binding_failed );
			self::assertSame( 'rejected', $binding_failed['status'] );
			self::assertSame( 'candidate_rejected', $binding_failed['reason'] );
			self::assertFalse( $binding_failed['offered'] );
			$after_binding = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_binding );
			self::assertArrayNotHasKey( 'package/package.php', $after_binding->response );

			// 10. Re-inspection rejected by descriptor_admission -> evicts with candidate_admission_rejected.
			$this->tearDown();
			$this->setUp();
			$admitted                  = true;
			list( $updater, $adapter ) = $this->subject(
				'manual',
				descriptor_admission: static function () use ( &$admitted ): bool {
					return $admitted;
				}
			);
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000404,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$seeded_admission = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded_admission );
			self::assertTrue( $seeded_admission['offered'] );
			$adapter->list_response = $exhausted_list;
			$adapter->on_inspect    = static function () use ( &$admitted ): void {
				$admitted = false;
			};
			$admission_denied       = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $admission_denied );
			self::assertSame( 'rejected', $admission_denied['status'] );
			self::assertSame( 'candidate_rejected', $admission_denied['reason'] );
			self::assertSame( 'candidate_admission_rejected', $admission_denied['candidate_validation_code'] );
			self::assertFalse( $admission_denied['offered'] );
			$after_admission = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_admission );
			self::assertArrayNotHasKey( 'package/package.php', $after_admission->response );

			// 11. Theme re-check on exhausted listing with rejected newer candidate preserves valid 2.0.0, then evicts on withdrawal.
			$this->tearDown();
			$this->setUp();
			list( $theme_updater, $theme_adapter ) = $this->theme_refresh_subject();
			$this->wire_transient_hooks( $theme_updater, 'update_themes' );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_themes'] = (object) array(
				'last_checked' => 1700000405,
				'checked'      => array( 'other-theme' => '1.0.0' ),
				'response'     => array( 'other-theme' => array( 'package' => 'sibling-theme' ) ),
			);
			$seeded_theme = $theme_updater->filter_refresh_target( null, 'theme', 'package' );
			self::assertIsArray( $seeded_theme );
			self::assertTrue( $seeded_theme['offered'] );
			$theme_adapter->list_response                 = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:3',
						'tag'              => 'v3.0.0',
						'version'          => '3.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$theme_adapter->inspect_outcomes['release:3'] = new ReleaseFailure( 'package_incompatible' );
			$theme_kept                                   = $theme_updater->filter_refresh_target( null, 'theme', 'package' );
			self::assertIsArray( $theme_kept );
			self::assertSame( 'succeeded', $theme_kept['status'] );
			self::assertSame( 'update_available', $theme_kept['reason'] );
			self::assertTrue( $theme_kept['offered'] );
			$theme_after_keep = get_site_transient( 'update_themes' );
			self::assertInstanceOf( \stdClass::class, $theme_after_keep );
			self::assertArrayHasKey( 'package', $theme_after_keep->response );
			self::assertArrayHasKey( 'other-theme', $theme_after_keep->response );

			$theme_adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'release_unavailable' );
			$theme_evicted                                = $theme_updater->filter_refresh_target( null, 'theme', 'package' );
			self::assertIsArray( $theme_evicted );
			self::assertSame( 'rejected', $theme_evicted['status'] );
			self::assertSame( 'candidate_rejected', $theme_evicted['reason'] );
			self::assertFalse( $theme_evicted['offered'] );
			$theme_after_evict = get_site_transient( 'update_themes' );
			self::assertInstanceOf( \stdClass::class, $theme_after_evict );
			self::assertArrayNotHasKey( 'package', $theme_after_evict->response );
			self::assertArrayHasKey( 'other-theme', $theme_after_evict->response );

			// 12. Cached offer no longer newer than installed on exhausted search with older listed candidate -> evicted without calling inspect(), reporting no_newer_candidate.
			$this->tearDown();
			$this->setUp();
			list( $same_updater, $same_adapter, , $same_descriptor, $same_binding ) = $this->subject( 'manual', installed_version: '2.0.0' );
			$this->wire_transient_hooks( $same_updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000406,
				'checked'      => array( 'package/package.php' => '2.0.0' ),
				'response'     => array(
					'package/package.php' => (object) array(
						'plugin'      => 'package/package.php',
						'new_version' => '2.0.0',
						'package'     => $this->token( $same_descriptor, $same_binding ),
					),
				),
			);
			$same_adapter->list_response = $exhausted_list;
			$stale_equal                 = $same_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $stale_equal );
			self::assertSame( 'succeeded', $stale_equal['status'] );
			self::assertSame( 'no_newer_candidate', $stale_equal['reason'] );
			self::assertSame( 'candidate_not_newer', $stale_equal['candidate_validation_code'] );
			self::assertFalse( $stale_equal['offered'] );
			self::assertSame( 0, $same_adapter->inspect_calls );
			$after_stale_equal = get_site_transient( 'update_plugins' );
			self::assertInstanceOf( \stdClass::class, $after_stale_equal );
			self::assertArrayNotHasKey( 'package/package.php', $after_stale_equal->response );
		}

		public function test_filter_store_update_prunes_stale_unprojected_metadata_offers_and_keeps_valid_non_direct(): void {
			$admitted        = true;
			$live            = true;
			list( $updater ) = $this->subject(
				'manual',
				operation_guard: static function () use ( &$live ): bool {
					return $live;
				},
				descriptor_admission: static function () use ( &$admitted ): bool {
					return $admitted;
				}
			);
			$stored          = $this->stored_advisory( $updater );
			$sibling         = array(
				'offer'   => (object) array( 'package' => 'sibling' ),
				'checked' => '1.0.0',
			);
			$stored->ran_wp_release_updater_metadata_offers['other/other.php'] = $sibling;

			// Temporary non-direct filesystem preserves the valid unprojected advisory on save.
			$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'ssh2';
			try {
				$kept = $updater->filter_store_update( clone $stored );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method'] );
			}
			self::assertArrayHasKey( 'package/package.php', $kept->ran_wp_release_updater_metadata_offers );
			self::assertSame( $sibling, $kept->ran_wp_release_updater_metadata_offers['other/other.php'] );

			// Unadmitted target drops its stale unprojected advisory while preserving sibling.
			$admitted = false;
			$pruned   = $updater->filter_store_update( clone $stored );
			self::assertSame( array( 'other/other.php' => $sibling ), $pruned->ran_wp_release_updater_metadata_offers );

			// Displaced runtime drops its stale unprojected advisory while preserving sibling.
			$admitted = true;
			$live     = false;
			$pruned_l = $updater->filter_store_update( clone $stored );
			self::assertSame( array( 'other/other.php' => $sibling ), $pruned_l->ran_wp_release_updater_metadata_offers );

			// Disabled policy drops its stale unprojected advisory while preserving sibling.
			list( $disabled ) = $this->subject( 'disabled' );
			$pruned_d         = $disabled->filter_store_update( clone $stored );
			self::assertSame( array( 'other/other.php' => $sibling ), $pruned_d->ran_wp_release_updater_metadata_offers );

			// Version mismatch drops its stale unprojected advisory while preserving sibling.
			$live    = true;
			$changed = clone $stored;
			$changed->ran_wp_release_updater_metadata_offers['package/package.php']['checked'] = '0.9.0';
			$pruned_v = $updater->filter_store_update( $changed );
			self::assertSame( array( 'other/other.php' => $sibling ), $pruned_v->ran_wp_release_updater_metadata_offers );

			// Non-array response still prunes a stale unprojected advisory while preserving sibling.
			$admitted            = false;
			$non_array           = clone $stored;
			$non_array->response = 'not-an-array';
			$pruned_na           = $updater->filter_store_update( $non_array );
			self::assertSame( array( 'other/other.php' => $sibling ), $pruned_na->ran_wp_release_updater_metadata_offers );
		}
		private function stored_advisory( NativePackageUpdater $updater ): \stdClass {
			$stored = $updater->filter_store_update(
				(object) array(
					'checked'  => array( 'package/package.php' => '1.0.0' ),
					'response' => array( 'package/package.php' => (object) $this->offer( $updater ) ),
				)
			);
			self::assertInstanceOf( \stdClass::class, $stored );
			self::assertArrayHasKey( 'package/package.php', $stored->ran_wp_release_updater_metadata_offers );
			return $stored;
		}

		public function test_filter_pre_download_preserves_incoming_wp_error_when_mutation_lock_fails(): void {
			$GLOBALS['ran_wp_release_updater_test_doing_action'] = 'wp_maybe_auto_update';
			try {
				list( $updater, $adapter, $database ) = $this->subject( 'automatic' );
				$offer                                = $this->offer( $updater );
				$incoming                             = new \WP_Error( 'upstream_abort', 'Blocked by another plugin.' );
				$reply                                = $updater->filter_pre_download( $incoming, $offer['package'], null, $this->extra() );
				self::assertSame( $incoming, $reply );
				self::assertSame( array(), $database->rows() );
				self::assertSame( 0, $adapter->acquire_calls );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_test_doing_action'] );
			}
		}

		#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
		#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
		public function test_warm_advisory_requires_direct_filesystem(): void {
			list( $updater, $adapter ) = $this->subject();
			$stored                    = $this->stored_advisory( $updater );
			self::assertNotSame( $stored, $updater->filter_cached_update( $stored ) );
			$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'ssh2';
			\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
			try {
				self::assertSame( $stored, $updater->filter_cached_update( $stored ) );
			} finally {
				unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method'] );
				\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
			}
			self::assertArrayNotHasKey( 'package/package.php', $stored->response );
			self::assertArrayNotHasKey( 'package/package.php', $stored->checked );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}

		public function test_warm_advisory_rechecks_liveness_after_descriptor_admission(): void {
			$host                      = (object) array(
				'live'   => true,
				'revoke' => false,
			);
			list( $updater, $adapter ) = $this->subject(
				operation_guard: static fn (): bool => $host->live,
				descriptor_admission: static function () use ( $host ): bool {
					$host->live = ! $host->revoke;
					return true;
				}
			);
			$stored                    = $this->stored_advisory( $updater );
			self::assertNotSame( $stored, $updater->filter_cached_update( $stored ) );
			$host->revoke = true;
			self::assertSame( $stored, $updater->filter_cached_update( $stored ) );
			self::assertFalse( $host->live );
			self::assertArrayNotHasKey( 'package/package.php', $stored->response );
			self::assertArrayNotHasKey( 'package/package.php', $stored->checked );
			self::assertSame( array( 1, 1, 0 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
		}

		public function test_exact_install_answers_only_once_for_the_matching_live_target(): void {
			$confirmation                         = array(
				'artifact_identity' => 'asset:2',
				'artifact_sha256'   => str_repeat( 'a', 64 ),
				'installed_version' => '1.0.0',
			);
			list( $updater, $adapter, $database ) = $this->subject( operation_guard: static fn (): bool => false );
			self::assertNull( $updater->filter_install_exact_release( null, 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, $confirmation ) );
			list( $updater ) = $this->subject( mode: 'disabled', database: $database );
			self::assertSame( 'keep', $updater->filter_install_exact_release( 'keep', 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, $confirmation ) );
			self::assertNull( $updater->filter_install_exact_release( null, 'theme', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, $confirmation ) );
			self::assertNull( $updater->filter_install_exact_release( null, 'plugin', 'other/other.php', 'release:2', 'v2.0.0', '2.0.0', false, $confirmation ) );
			// Omitting or malforming confirmation fails closed immediately with confirmation_changed.
			foreach ( array(
				null,
				array(),
				array(
					'artifact_identity' => '',
					'artifact_sha256'   => str_repeat( 'a', 64 ),
					'installed_version' => '1.0.0',
				),
			) as $invalid_confirmation ) {
				self::assertSame(
					array(
						'status'               => 'refused',
						'code'                 => 'confirmation_changed',
						'version'              => null,
						'relationship'         => null,
						'finalization_pending' => false,
						'finalization'         => null,
					),
					$updater->filter_install_exact_release( null, 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, $invalid_confirmation )
				);
			}
			self::assertSame(
				array(
					'status'               => 'refused',
					'code'                 => 'policy_disabled',
					'version'              => null,
					'relationship'         => null,
					'finalization_pending' => false,
					'finalization'         => null,
				),
				$updater->filter_install_exact_release( null, 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, $confirmation )
			);
			self::assertSame( 0, $adapter->inspect_calls );
			self::assertSame( array(), $database->rows() );
		}

		public function test_exact_install_requires_a_valid_listed_version_before_claiming_or_inspecting(): void {
			$confirmation                         = array(
				'artifact_identity' => 'asset:2',
				'artifact_sha256'   => str_repeat( 'a', 64 ),
				'installed_version' => '1.0.0',
			);
			list( $updater, $adapter, $database ) = $this->subject();
			$report                               = $updater->filter_install_exact_release( null, 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0+unknown', false, $confirmation );
			self::assertIsArray( $report );
			self::assertSame( 'invalid_release', $report['code'] );
			self::assertSame( 0, $adapter->inspect_calls );
			self::assertSame( array(), $database->rows() );
		}

		public function test_orphaned_exact_install_offer_cannot_be_saved_or_replayed(): void {
			list( $updater, $adapter ) = $this->subject();
			$package                   = 'ran-wp-release-updater:exact:v1:' . str_repeat( 'b', 64 );
			$stored                    = $this->stored_advisory( $updater );
			$stored->checked           = array( 'package/package.php' => '1.0.0' );
			$stored->response          = array(
				'package/package.php' => (object) array( 'package' => $package ),
				'other/other.php'     => (object) array( 'package' => 'another-offer' ),
			);
			$written                   = $updater->filter_store_update( $stored );
			self::assertInstanceOf( \stdClass::class, $written );
			self::assertSame( array( 'other/other.php' ), array_keys( $written->response ) );
			self::assertSame( array(), $written->checked );
			self::assertSame( array(), $written->ran_wp_release_updater_metadata_offers );
			$reply = $updater->filter_pre_download( false, $package, null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $reply );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_download', $reply->get_error_code() );
			self::assertSame( 0, $adapter->acquire_calls );
		}

		public function test_routine_offer_and_information_leave_candidate_archive_requirements_unknown(): void {
			$archive_path = tempnam( $this->temporary_directory, 'ran-candidate-headers-' );
			self::assertIsString( $archive_path );
			$this->paths[] = $archive_path;
			$zip           = new \ZipArchive();
			self::assertTrue( $zip->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			$zip->addFromString(
				'package/package.php',
				"<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nAuthor: Candidate Author\nDescription: Candidate Description\nPlugin URI: https://candidate.example.test/package\nRequires PHP: 8.1\nRequires at least: 6.7\nUpdate URI: {$this->uri()}\n*/"
			);
			$zip->close();

			$descriptor = $this->descriptor( $archive_path );
			$binding    = $this->binding( 'manual' );
			$adapter    = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$updater    = NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, new FakeOptionDatabase( 100 ), $this->policy() );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$slug = 'ran-wp-release-updater-' . substr( hash( 'sha256', "plugin\0package/package.php" ), 0, 24 );
			$info = $updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => $slug ) );
			self::assertIsObject( $info );
			self::assertSame( 'A', $info->author ?? null );
			self::assertSame( $this->uri(), $info->homepage ?? null );
			self::assertSame( '', $info->requires ?? null );
			self::assertSame( '', $info->requires_php ?? null );
			self::assertSame( 'D', $info->sections['description'] ?? null );
			// Modal rendering must remain read-only with respect to native check status.
			self::assertNull( $updater->status()['candidate_validation_code'] );
			self::assertNull( $updater->status()['candidate_version'] );
			self::assertNull( $updater->status()['offered_version'] );

			$offer = $this->offer( $updater );
			self::assertSame( '', $offer['requires'] );
			self::assertSame( '', $offer['requires_php'] );
			self::assertSame( 0, $adapter->acquire_calls );
			self::assertIsString( $updater->filter_pre_download( false, $offer['package'], null, $this->extra() ) );
			self::assertSame( 1, $adapter->acquire_calls );

			// Once the candidate archive has been verified, plugin information surfaces its validated requirements without another download.
			$verified_info = $updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => $slug ) );
			self::assertIsObject( $verified_info );
			self::assertSame( 'Candidate Author', $verified_info->author ?? null );
			self::assertSame( 'https://candidate.example.test/package', $verified_info->homepage ?? null );
			self::assertSame( '6.7', $verified_info->requires ?? null );
			self::assertSame( '8.1', $verified_info->requires_php ?? null );
			self::assertSame( 'Candidate Description', $verified_info->sections['description'] ?? null );
			self::assertSame( 1, $adapter->acquire_calls );
		}

		public function test_verified_install_advances_installed_version_baseline_for_same_request_operations(): void {
			list( $updater, $adapter, , $descriptor ) = $this->subject();
			$adapter->list_response                   = array(
				'candidates'       => array( $this->candidate( $descriptor ) ),
				'not_modified'     => false,
				'search_exhausted' => false,
			);
			$this->complete( $updater );

			$check = $updater->filter_check_releases( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $check );
			self::assertSame( '2.0.0', $check['installed_version'] );
			self::assertSame( 'same', $check['relationship'] );
			self::assertSame( 'no_newer_candidate', $check['reason'] );
		}

		public function test_mixed_case_update_uri_host_registers_both_canonical_and_raw_host_hooks(): void {
			$mixed_uri                      = 'https://Updates.Example.Test/owner/package';
			$config                         = $this->config( 'manual' );
			$config['headers']['UpdateURI'] = $mixed_uri;
			$config['update_uri']           = $mixed_uri;
			$archive_path                   = $this->archive();
			$descriptor                     = $this->descriptor( $archive_path );
			$binding                        = $this->binding( 'manual' );
			$adapter                        = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$updater                        = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase( 100 ), $this->policy() );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$GLOBALS['ran_wp_release_updater_test_hooks'] = array();
			$updater->register();
			$hooks = array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 );
			self::assertContains( 'update_plugins_updates.example.test', $hooks );
			self::assertContains( 'update_plugins_Updates.Example.Test', $hooks );
		}

		public function test_lazy_header_loader_registers_mixed_case_host_and_maps_package_uri(): void {
			$mixed_uri         = 'https://Updates.Example.Test/owner/package';
			$config            = $this->config( 'manual' );
			$config['headers'] = null;
			$archive_path      = $this->archive();
			$descriptor        = $this->descriptor( $archive_path );
			$binding           = $this->binding( 'manual' );
			$adapter           = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$loader_calls      = 0;
			$updater           = NativePackageUpdater::from_configuration(
				$config,
				$binding,
				$adapter,
				new FakeOptionDatabase( 100 ),
				$this->policy(),
				header_loader: static function () use ( $mixed_uri, &$loader_calls ): array {
					++$loader_calls;
					return array(
						'code'    => 'installed_header_verified',
						'headers' => array(
							'Author'      => 'Installed Author',
							'Description' => 'Installed Description',
							'Name'        => 'Package',
							'PackageURI'  => 'https://homepage.example.test/package',
							'RequiresPHP' => '8.2',
							'RequiresWP'  => '6.5',
							'Template'    => '',
							'UpdateURI'   => $mixed_uri,
							'Version'     => '1.0.0',
						),
					);
				}
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$GLOBALS['ran_wp_release_updater_test_hooks'] = array();
			$updater->register();
			self::assertSame( 0, $loader_calls );
			$hooks = array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 );
			self::assertContains( 'update_plugins_updates.example.test', $hooks );
			self::assertContains( 'plugins_update_check_locales', $hooks );
			self::assertNotContains( 'update_plugins_Updates.Example.Test', $hooks );

			self::assertSame( array( 'en_US' ), $updater->prepare_update_check_routing( array( 'en_US' ) ) );
			self::assertSame( 1, $loader_calls );
			$hooks_after = array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 );
			self::assertContains( 'update_plugins_Updates.Example.Test', $hooks_after );

			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $mixed_uri,
				),
				'package/package.php',
				array()
			);
			self::assertIsArray( $offer );
			$slug = $offer['slug'];
			self::assertIsString( $slug );
			$info = $updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => $slug ) );
			self::assertInstanceOf( \stdClass::class, $info );
			self::assertSame( 'https://homepage.example.test/package', $info->homepage );
		}

		public function test_lazy_header_loader_refresh_rotates_mixed_case_raw_host_hook_and_deduplicates(): void {
			$current_uri       = 'https://Updates.Example.Test/owner/package';
			$config            = $this->config( 'manual' );
			$config['headers'] = null;
			$archive_path      = $this->archive();
			$descriptor        = $this->descriptor( $archive_path );
			$binding           = $this->binding( 'manual' );
			$adapter           = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$loader_calls      = 0;
			$updater           = NativePackageUpdater::from_configuration(
				$config,
				$binding,
				$adapter,
				new FakeOptionDatabase( 100 ),
				$this->policy(),
				header_loader: static function () use ( &$current_uri, &$loader_calls ): array {
					++$loader_calls;
					return array(
						'code'    => 'installed_header_verified',
						'headers' => array(
							'Author'      => 'Installed Author',
							'Description' => 'Installed Description',
							'Name'        => 'Package',
							'PackageURI'  => 'https://homepage.example.test/package',
							'RequiresPHP' => '8.2',
							'RequiresWP'  => '6.5',
							'Template'    => '',
							'UpdateURI'   => $current_uri,
							'Version'     => '1.0.0',
						),
					);
				}
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$GLOBALS['ran_wp_release_updater_test_hooks']         = array();
			$GLOBALS['ran_wp_release_updater_test_removed_hooks'] = array();
			$updater->register();
			$updater->prepare_update_check_routing( array( 'en_US' ) );
			$updater->prepare_update_check_routing( array( 'en_US' ) );
			self::assertSame( 1, $loader_calls );
			$initial_raw_hooks = array_values(
				array_filter(
					array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 ),
					static fn ( string $hook ): bool => 'update_plugins_Updates.Example.Test' === $hook
				)
			);
			self::assertCount( 1, $initial_raw_hooks );

			self::assertTrue( $updater->refresh() );
			self::assertContains(
				array( 'filter', 'update_plugins_Updates.Example.Test', array( $updater, 'filter_update' ), 10 ),
				$GLOBALS['ran_wp_release_updater_test_removed_hooks']
			);

			$current_uri = 'https://UPDATES.Example.Test/owner/package';
			$updater->prepare_update_check_routing( array( 'en_US' ) );
			self::assertSame( 2, $loader_calls );
			$rotated_raw_hooks = array_values(
				array_filter(
					array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 ),
					static fn ( string $hook ): bool => 'update_plugins_UPDATES.Example.Test' === $hook
				)
			);
			self::assertCount( 1, $rotated_raw_hooks );
		}

		public function test_lazy_header_loader_failure_preserves_mixed_case_raw_host_routing(): void {
			$mixed_uri         = 'https://Updates.Example.Test/owner/package';
			$config            = $this->config( 'manual' );
			$config['headers'] = null;
			$archive_path      = $this->archive();
			$descriptor        = $this->descriptor( $archive_path );
			$binding           = $this->binding( 'manual' );
			$adapter           = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$loader_calls      = 0;
			$updater           = NativePackageUpdater::from_configuration(
				$config,
				$binding,
				$adapter,
				new FakeOptionDatabase( 100 ),
				$this->policy(),
				header_loader: static function () use ( $mixed_uri, &$loader_calls ): array {
					++$loader_calls;
					return array(
						'code'           => 'installed_requirement_incompatible',
						'raw_update_uri' => $mixed_uri,
					);
				}
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$GLOBALS['ran_wp_release_updater_test_hooks'] = array();
			$updater->register();
			self::assertSame( array( 'en_US' ), $updater->prepare_update_check_routing( array( 'en_US' ) ) );
			self::assertSame( 1, $loader_calls );
			$hooks = array_column( $GLOBALS['ran_wp_release_updater_test_hooks'], 1 );
			self::assertContains( 'update_plugins_Updates.Example.Test', $hooks );

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $mixed_uri,
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( 1, $loader_calls );
			self::assertSame( array( 'installed_requirement_incompatible' ), $updater->diagnostics() );
			self::assertSame( 0, $adapter->list_calls + $adapter->inspect_calls + $adapter->acquire_calls );
		}

		public function test_same_size_and_mtime_owned_zip_tampering_before_extraction_is_rejected(): void {
			list( $updater, , $database, $descriptor ) = $this->subject();
			$offer                                     = $this->offer( $updater );
			$owned                                     = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned );

			clearstatcache( true, $owned );
			$before_stat = lstat( $owned );
			self::assertIsArray( $before_stat );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Mutate one owned fixture byte in place while preserving exact inode and byte length.
			$handle = fopen( $owned, 'r+b' );
			self::assertIsResource( $handle );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the first byte so the in-place mutation is guaranteed to change content without changing size.
			$first = fread( $handle, 1 );
			self::assertIsString( $first );
			self::assertSame( 0, fseek( $handle, 0 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write one altered byte in place without changing file size or inode.
			self::assertSame( 1, fwrite( $handle, 'X' === $first ? 'Y' : 'X' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the fixture stream after in-place mutation.
			fclose( $handle );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Restore the original mtime/atime so stat-only checks could be fooled if ctime matches.
			self::assertTrue( touch( $owned, $before_stat['mtime'], $before_stat['atime'] ) );

			clearstatcache( true, $owned );
			$after_stat = lstat( $owned );
			self::assertIsArray( $after_stat );
			self::assertSame( $before_stat['ino'], $after_stat['ino'] );
			self::assertSame( $before_stat['size'], $after_stat['size'] );
			self::assertSame( $before_stat['mtime'], $after_stat['mtime'] );

			// Align attempt archive_identity with the post-tamper stat (including ctime) to prove digest verification rejects same-stat byte tampering.
			$attempt = ( new \ReflectionProperty( $updater, 'attempt' ) )->getValue( $updater );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, $attempt );
			$matching_stat = \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::stat_identity( $owned, $descriptor );
			self::assertIsArray( $matching_stat );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::same_stat_identity( $owned, $descriptor, $matching_stat ) );
			( new \ReflectionProperty( $attempt, 'archive_identity' ) )->setValue( $attempt, $matching_stat );
			self::assertFalse( $attempt->verify_archive_for_extraction( $owned, $descriptor ) );

			$result = $updater->filter_pre_unzip_file( null, $owned, '/tmp', array(), 0.0 );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_archive_changed_before_extraction', $result->get_error_code() );
			self::assertContains( 'archive_changed_before_extraction', $updater->diagnostics() );
			// Zero-copy TemporaryArtifact::discard() intentionally leaves tampered entries untouched and reports cleanup_failed.
			$this->paths[] = $owned;
			self::assertSame( array(), $database->rows() );
		}

		public function test_begin_native_mutation_failure_after_owner_assignment_completes_owner_and_clears_state(): void {
			$database        = new FakeOptionDatabase( 100 );
			$live            = true;
			$completions     = array();
			list( $updater ) = $this->subject(
				database: $database,
				operation_guard: static function () use ( &$live ): bool {
					return $live;
				},
				native_mutation_begin: static function () use ( &$live ): string {
					$live = false;
					return 'owner-lost-fence';
				},
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$completions ): void {
					$completions[] = array( $owner, $type, $identity, $outcome );
				}
			);

			$offer         = $this->offer( $updater );
			$owned_archive = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$staged = $this->staged();

			$result = $updater->filter_source_selection( $staged, '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_runtime_liveness_lost', $result->get_error_code() );
			self::assertSame( array( array( 'owner-lost-fence', 'plugin', 'package/package.php', 'uncertain' ) ), $completions );
			self::assertNull( ( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'native_owner' ) )->getValue( ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater ) ) );
			self::assertFileDoesNotExist( $owned_archive );
		}

		public function test_repeated_source_selection_while_native_owner_is_held_preserves_custody_until_finalization(): void {
			$database        = new FakeOptionDatabase( 100 );
			$completions     = array();
			list( $updater ) = $this->subject(
				database: $database,
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner-in-flight',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$completions ): void {
					$completions[] = array( $owner, $type, $identity, $outcome );
				}
			);

			$prepared = $this->prepare_install( $updater );
			$second   = $updater->filter_source_selection( $prepared['stage'], '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $second );
			self::assertSame( 'ran_wp_release_updater_runtime_liveness_lost', $second->get_error_code() );
			self::assertSame( array(), $completions );
			self::assertSame( 'owner-in-flight', ( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'native_owner' ) )->getValue( ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater ) ) );
			self::assertCount( 0, $database->rows() );

			$updater->finalize_pending_install();
			self::assertSame( array( array( 'owner-in-flight', 'plugin', 'package/package.php', 'verified_success' ) ), $completions );
			self::assertNull( ( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'native_owner' ) )->getValue( ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater ) ) );
			self::assertCount( 0, $database->rows() );
		}

		public function test_standalone_liveness_loss_fails_closed_for_updater_package_token(): void {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			$state->bind( $broker );
			( new \ReflectionProperty( $broker, 'state' ) )->setValue( $broker, 'active' );
			$previous_broker                                 = $GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null;
			$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $broker;
			try {
				list( $updater ) = $this->subject( selected_runtime_state: $state );
				$offer           = $this->offer( $updater );
				$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = new \stdClass();

				$reply = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $reply );
				self::assertSame( 'ran_wp_release_updater_runtime_liveness_lost', $reply->get_error_code() );
			} finally {
				if ( null === $previous_broker ) {
					unset( $GLOBALS['ran_wp_release_updater_v1_broker_p16'] );
				} else {
					$GLOBALS['ran_wp_release_updater_v1_broker_p16'] = $previous_broker;
				}
			}
		}

		public function test_invalid_candidate_version_sets_candidate_invalid_validation_code(): void {
			list( $updater, $adapter ) = $this->subject();
			$adapter->list_response    = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:bad',
						'tag'              => 'vbad',
						'version'          => 'not-a-version',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => false,
			);
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( 'candidate_invalid', $updater->status()['candidate_validation_code'] );
		}

		public function test_registered_wp_plugin_paths_symlink_refuses_ordinary_native_install(): void {
			$real_dir = $this->temporary_directory . '/shared-plugin-repo';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real target directory for symlinked plugin test.
			self::assertTrue( mkdir( $real_dir, 0700, true ) );
			$this->paths[] = $real_dir;

			$symlink_dir = $this->temporary_directory . '/package';
			self::assertTrue( symlink( $real_dir, $symlink_dir ) );
			$this->links[] = $symlink_dir;

			$previous_paths = $GLOBALS['wp_plugin_paths'] ?? null;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress $wp_plugin_paths map for symlinked plugin resolution.
			$GLOBALS['wp_plugin_paths'] = array( $symlink_dir => $real_dir );
			try {
				// Register the resolved real directory (non-symlink) so only the $wp_plugin_paths alias loop detects the symlink.
				$archive_path                  = $this->archive();
				$descriptor                    = $this->descriptor( $archive_path );
				$binding                       = $this->binding( 'manual' );
				$config                        = $this->config( 'manual' );
				$config['installed_directory'] = $real_dir;
				$adapter                       = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
				$updater                       = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase( 100 ), $this->policy() );
				self::assertInstanceOf( NativePackageUpdater::class, $updater );
				$offer  = $this->offer( $updater );
				$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );

				self::assertInstanceOf( \WP_Error::class, $result );
				self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code );
				self::assertSame( 'target_is_symlink', $updater->last_failure_reason() );
				self::assertSame( 'target_is_working_copy', $updater->status()['failure_code'] );
				self::assertContains( 'target_is_working_copy', $updater->diagnostics() );
			} finally {
				if ( null === $previous_paths ) {
					unset( $GLOBALS['wp_plugin_paths'] );
				} else {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore controlled WordPress $wp_plugin_paths global state.
					$GLOBALS['wp_plugin_paths'] = $previous_paths;
				}
			}
		}

		public function test_post_update_cache_file_does_not_fail_installed_package_verification(): void {
			list( $updater ) = $this->subject();
			$prepared        = $this->prepare_install( $updater );
			$cache_dir       = $prepared['destination'] . '/cache';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate a post-update hook creating a cache directory before shutdown.
			self::assertTrue( mkdir( $cache_dir, 0700, true ) );
			$cache_file = $cache_dir . '/routes.php';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a post-update hook writing a cache file before shutdown.
			file_put_contents( $cache_file, "<?php return array('cached' => true);\n" );
			$this->paths[] = $cache_file;
			$this->paths[] = $cache_dir;

			$updater->finalize_pending_install();

			self::assertContains( 'update_completed', $updater->diagnostics() );
			self::assertNull( $updater->status()['failure_code'] );
			self::assertSame( 'verified_success', $this->retained_outcome( $updater )['outcome'] );
		}

		public function test_installed_version_mismatch_fails_lightweight_installed_package_verification(): void {
			list( $updater ) = $this->subject();
			$prepared        = $this->prepare_install( $updater );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate rolled-back or stale installed header version before shutdown.
			file_put_contents(
				$prepared['destination'] . '/package.php',
				"<?php\n/*\nPlugin Name: Package\nVersion: 1.0.0\nUpdate URI: {$this->uri()}\n*/"
			);

			$updater->finalize_pending_install();

			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );
			self::assertSame( 'uncertain', $this->retained_outcome( $updater )['outcome'] );
		}

		public function test_staged_package_verification_checks_header_identity_without_tree_hashing(): void {
			list( $updater ) = $this->subject();
			$offer           = $this->offer( $updater );
			$owned_archive   = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );

			$bad_stage = $this->staged(
				'package.php',
				"<?php\n/*\nPlugin Name: Package\nVersion: 1.9.9\nUpdate URI: {$this->uri()}\n*/"
			);
			$rejected  = $updater->filter_source_selection( $bad_stage, '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $rejected );
			self::assertSame( 'ran_wp_release_updater_staged_package_identity_invalid', $rejected->get_error_code() );

			$offer_two         = $this->offer( $updater );
			$owned_archive_two = $updater->filter_pre_download( false, $offer_two['package'], null, $this->extra() );
			self::assertIsString( $owned_archive_two );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive_two, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$stage = $this->staged();
			$extra = $stage . '/runtime-generated.txt';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Prove source selection checks package header/identity without walking the full directory tree.
			file_put_contents( $extra, 'generated-during-staging' );
			$this->paths[] = $extra;
			self::assertSame( $stage, $updater->filter_source_selection( $stage, '/tmp', null, $this->extra() ) );
			$updater->finalize_pending_install();
		}

		public function test_exact_install_invocation_uses_native_word_press_upgraders_without_subclasses(): void {
			$script = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1];
class WP_Upgrader_Skin {}
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin {
	public function flush_output(): void {}
}
class Theme_Upgrader_Skin extends WP_Upgrader_Skin {
	public function feedback( $feedback, ...$args ): void { unset( $feedback, $args ); }
}
class WP_Upgrader {
	public mixed $result     = null;
	public int $restore_calls = 0;
	public int $delete_calls  = 0;
	public int $maint_off     = 0;
	public function __construct( public WP_Upgrader_Skin $skin ) {}
	public function restore_temp_backup(): bool {
		++$this->restore_calls;
		return 'post-move-restore-false' !== $GLOBALS['ran_scenario'];
	}
	public function delete_temp_backup(): bool { ++$this->delete_calls; return true; }
	public function maintenance_mode( bool $enable = false ): void {
		if ( ! $enable ) {
			++$this->maint_off;
		}
	}
}
class Plugin_Upgrader extends WP_Upgrader {}
class Theme_Upgrader extends WP_Upgrader {}

$plugin = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( 'plugin', 'token-p', '1.0.0' );
$theme  = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( 'theme', 'token-t', '1.0.0' );
echo json_encode(
	array(
		'plugin_class' => get_class( $plugin->upgrader ),
		'theme_class'  => get_class( $theme->upgrader ),
		'plugin_skin'  => $plugin->uses_original_skin(),
		'theme_skin'   => $theme->uses_original_skin(),
	),
	JSON_THROW_ON_ERROR
);
PHP;
			$file   = tempnam( $this->temporary_directory, 'ran-exact-upgrader-' );
			self::assertIsString( $file );
			$this->paths[] = $file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script for native WP_Upgrader class verification.
			file_put_contents( $file, $script );
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run minimal WordPress upgrader stubs in an isolated PHP process.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/bootstrap.php' ), $output, $status );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			self::assertSame(
				array(
					'plugin_class' => 'Plugin_Upgrader',
					'theme_class'  => 'Theme_Upgrader',
					'plugin_skin'  => true,
					'theme_skin'   => true,
				),
				json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR )
			);
		}

		public function test_exact_install_invocation_disarms_backup_hooks_only_before_backup_move(): void {
			$script = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1];
$GLOBALS['ran_hooks'] = array();
function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['ran_hooks'][ $hook ][ $priority ][] = array( 'callback' => $callback, 'args' => $accepted_args );
	return true;
}
function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}
function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
	if ( ! isset( $GLOBALS['ran_hooks'][ $hook ][ $priority ] ) ) {
		return false;
	}
	$removed = false;
	foreach ( $GLOBALS['ran_hooks'][ $hook ][ $priority ] as $index => $entry ) {
		if ( $entry['callback'] === $callback ) {
			unset( $GLOBALS['ran_hooks'][ $hook ][ $priority ][ $index ] );
			$removed = true;
		}
	}
	if ( array() === $GLOBALS['ran_hooks'][ $hook ][ $priority ] ) {
		unset( $GLOBALS['ran_hooks'][ $hook ][ $priority ] );
	}
	return $removed;
}
function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
	return remove_filter( $hook, $callback, $priority );
}
function has_action( string $hook, mixed $callback = false ): bool|int {
	if ( ! isset( $GLOBALS['ran_hooks'][ $hook ] ) ) {
		return false;
	}
	if ( false === $callback ) {
		return array() !== $GLOBALS['ran_hooks'][ $hook ];
	}
	foreach ( $GLOBALS['ran_hooks'][ $hook ] as $priority => $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry['callback'] === $callback ) {
				return $priority;
			}
		}
	}
	return false;
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$priorities = $GLOBALS['ran_hooks'][ $hook ] ?? array();
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( array_merge( array( $value ), $args ), 0, $entry['args'] );
			$value     = ( $entry['callback'] )( ...$call_args );
		}
	}
	return $value;
}
class WP_Error {
	public function __construct( private string $code, private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}
class WP_Upgrader_Skin {}
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin {
	public function flush_output(): void {}
}
class Theme_Upgrader_Skin extends WP_Upgrader_Skin {
	public function feedback( $feedback, ...$args ): void { unset( $feedback, $args ); }
}
class WP_Upgrader {
	public mixed $result     = null;
	public int $restore_calls = 0;
	public int $delete_calls  = 0;
	public int $maint_off     = 0;
	public function __construct( public WP_Upgrader_Skin $skin ) {}
	public function restore_temp_backup(): bool {
		++$this->restore_calls;
		return 'post-move-restore-false' !== $GLOBALS['ran_scenario'];
	}
	public function delete_temp_backup(): bool { ++$this->delete_calls; return true; }
	public function maintenance_mode( bool $enable = false ): void {
		if ( ! $enable ) {
			++$this->maint_off;
		}
	}
	/** @param array<string,string> $hook_extra */
	protected function simulate_run( string $scenario, array $hook_extra ): mixed {
		if ( 'source-rejected' === $scenario ) {
			apply_filters( 'upgrader_source_selection', new WP_Error( 'staged_package_identity_invalid' ), '/remote', $this );
			$install_result = new WP_Error( 'staged_package_identity_invalid' );
		} elseif ( 'pre-install-refused' === $scenario ) {
			$install_result = new WP_Error( 'pre_install_refused' );
		} elseif ( 'mkdir-failed' === $scenario ) {
			apply_filters( 'upgrader_source_selection', '/staged/package', '/remote', $this );
			$install_result = new WP_Error( 'fs_temp_backup_mkdir' );
		} elseif ( 'no-content-dir' === $scenario ) {
			apply_filters( 'upgrader_source_selection', '/staged/package', '/remote', $this );
			$install_result = new WP_Error( 'fs_no_content_dir' );
		} elseif ( 'move-failed' === $scenario ) {
			apply_filters( 'upgrader_source_selection', '/staged/package', '/remote', $this );
			$install_result = new WP_Error( 'fs_temp_backup_move' );
		} else {
			apply_filters( 'upgrader_source_selection', '/staged/package', '/remote', $this );
			$install_result = new WP_Error( 'post_copy_failure' );
			// Core populates $this->result once installation reaches upgrader_post_install.
			$this->result = $install_result;
		}
		// Mirror WP_Upgrader::run(): filter install_package() errors through upgrader_install_package_result
		// (where NativePackageUpdater at PHP_INT_MAX rewrites WP_Error to ran_wp_release_updater_unverified_install_result)
		// and leave $this->result null on pre-post-install failures while still hooking shutdown backup callbacks.
		$filtered = apply_filters( 'upgrader_install_package_result', $install_result, $hook_extra );
		add_action( 'shutdown', array( $this, 'restore_temp_backup' ), 10, 0 );
		add_action( 'shutdown', array( $this, 'delete_temp_backup' ), 100, 0 );
		return $filtered;
	}
}
class Plugin_Upgrader extends WP_Upgrader {
	/** @param list<string> $plugins @return array<string,mixed> */
	public function bulk_upgrade( array $plugins ): array {
		// Mirror real Core Plugin_Upgrader::bulk_upgrade(), which omits 'type' and 'action' from hook_extra.
		$hook_extra = array(
			'plugin' => $plugins[0],
		);
		return array( $plugins[0] => $this->simulate_run( $GLOBALS['ran_scenario'], $hook_extra ) );
	}
}
class Theme_Upgrader extends WP_Upgrader {
	public function upgrade( string $theme ): mixed {
		$hook_extra = array(
			'theme'  => $theme,
			'type'   => 'theme',
			'action' => 'update',
		);
		$this->simulate_run( $GLOBALS['ran_scenario'], $hook_extra );
		// Mirror Theme_Upgrader::upgrade(): returns $this->result (null on move-stage failures).
		return $this->result;
	}
}

$tmp_root = sys_get_temp_dir() . '/ran-exact-dir-' . bin2hex( random_bytes( 6 ) );
$real_dir = $tmp_root . '/real-pkg';
$link_dir = $tmp_root . '/link-pkg';
mkdir( $real_dir, 0700, true );
symlink( $real_dir, $link_dir );
$summary = array();
foreach ( array( 'plugin', 'theme' ) as $type ) {
	$identity = 'plugin' === $type ? 'package/package.php' : 'package';
	foreach ( array( 'pre-install-refused', 'source-rejected', 'mkdir-failed', 'no-content-dir', 'move-failed', 'post-move-failure', 'post-move-restore-false', 'post-move-dir-missing', 'post-move-dir-symlink' ) as $scenario ) {
		$GLOBALS['ran_hooks']    = array();
		$GLOBALS['ran_scenario'] = $scenario;
		// Mirror NativePackageUpdater::capture_install_package_result() rewriting every WP_Error at PHP_INT_MAX.
		add_filter(
			'upgrader_install_package_result',
			static fn ( mixed $result ): mixed => $result instanceof WP_Error ? new WP_Error( 'ran_wp_release_updater_unverified_install_result' ) : $result,
			PHP_INT_MAX,
			2
		);
		$target_dir = match ( $scenario ) {
			'post-move-dir-missing' => $tmp_root . '/missing-pkg',
			'post-move-dir-symlink' => $link_dir,
			default                 => $real_dir,
		};
		$invocation = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( $type, 'token', '1.0.0' );
		$invocation->run( $identity, $target_dir );
		$summary[ $type . ':' . $scenario ] = array(
			'restore_pending'  => $invocation->restore_pending(),
			'delete_pending'   => false !== has_action( 'shutdown', array( $invocation->upgrader, 'delete_temp_backup' ) ),
			'restore_executed' => $invocation->restore_executed,
			'restore_failed'   => $invocation->restore_failed,
			'restore_calls'    => $invocation->upgrader->restore_calls,
			'delete_calls'     => $invocation->upgrader->delete_calls,
			'maint_off'        => $invocation->upgrader->maint_off,
			'source_hook'      => has_action( 'upgrader_source_selection' ),
			'result_min_hook'  => isset( $GLOBALS['ran_hooks']['upgrader_install_package_result'][ PHP_INT_MIN ] ),
		);
	}
}
unlink( $link_dir );
rmdir( $real_dir );
rmdir( $tmp_root );
echo json_encode( $summary, JSON_THROW_ON_ERROR );
PHP;
			$file   = tempnam( $this->temporary_directory, 'ran-exact-backup-disarm-' );
			self::assertIsString( $file );
			$this->paths[] = $file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script for ExactInstallInvocation shutdown-hook tests.
			file_put_contents( $file, $script );
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run minimal WordPress upgrader stubs in an isolated PHP process.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/bootstrap.php' ), $output, $status );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			$actual = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
			self::assertIsArray( $actual );
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				foreach ( array( 'pre-install-refused', 'source-rejected', 'mkdir-failed', 'no-content-dir', 'move-failed' ) as $skipped ) {
					self::assertSame(
						array(
							'restore_pending'  => false,
							'delete_pending'   => false,
							'restore_executed' => false,
							'restore_failed'   => false,
							'restore_calls'    => 0,
							'delete_calls'     => 0,
							'maint_off'        => 0,
							'source_hook'      => false,
							'result_min_hook'  => false,
						),
						$actual[ $type . ':' . $skipped ] ?? null,
						$type . ':' . $skipped
					);
				}
				self::assertSame(
					array(
						'restore_pending'  => false,
						'delete_pending'   => false,
						'restore_executed' => true,
						'restore_failed'   => false,
						'restore_calls'    => 1,
						'delete_calls'     => 1,
						'maint_off'        => 1,
						'source_hook'      => false,
						'result_min_hook'  => false,
					),
					$actual[ $type . ':post-move-failure' ] ?? null,
					$type . ':post-move-failure'
				);
				foreach ( array( 'post-move-restore-false', 'post-move-dir-missing', 'post-move-dir-symlink' ) as $failed_restore ) {
					self::assertSame(
						array(
							'restore_pending'  => false,
							'delete_pending'   => false,
							'restore_executed' => true,
							'restore_failed'   => true,
							'restore_calls'    => 1,
							'delete_calls'     => 0,
							'maint_off'        => 0,
							'source_hook'      => false,
							'result_min_hook'  => false,
						),
						$actual[ $type . ':' . $failed_restore ] ?? null,
						$type . ':' . $failed_restore
					);
				}
			}
		}

		public function test_exact_install_source_selection_refusals_clean_up_immediately_and_report_exact_code(): void {
			$archive_path = $this->archive();
			$descriptor   = $this->descriptor( $archive_path );
			$script       = <<<'PHP'
<?php
declare(strict_types=1);
$args = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
require $args['bootstrap'];
require dirname( $args['bootstrap'] ) . '/Support/FakeOptionDatabase.php';
require dirname( $args['bootstrap'] ) . '/Support/ControllableReleaseAdapter.php';
$GLOBALS['ran_exact_hooks'] = array();
function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['ran_exact_hooks'][ $hook ][ $priority ][] = array( 'callback' => $callback, 'args' => $accepted_args );
	ksort( $GLOBALS['ran_exact_hooks'][ $hook ], SORT_NUMERIC );
	return true;
}
function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}
function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
	foreach ( $GLOBALS['ran_exact_hooks'][ $hook ][ $priority ] ?? array() as $index => $entry ) {
		if ( $entry['callback'] === $callback ) {
			unset( $GLOBALS['ran_exact_hooks'][ $hook ][ $priority ][ $index ] );
			return true;
		}
	}
	return false;
}
function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
	return remove_filter( $hook, $callback, $priority );
}
function has_action( string $hook, mixed $callback = false ): bool {
	foreach ( $GLOBALS['ran_exact_hooks'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			if ( false === $callback || $entry['callback'] === $callback ) {
				return true;
			}
		}
	}
	return false;
}
function doing_action( ?string $hook = null ): bool {
	unset( $hook );
	return false;
}
function apply_filters( string $hook, mixed $value, mixed ...$extra ): mixed {
	foreach ( $GLOBALS['ran_exact_hooks'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( array_merge( array( $value ), $extra ), 0, $entry['args'] );
			$value     = ( $entry['callback'] )( ...$call_args );
		}
	}
	return $value;
}
function do_action( string $hook, mixed ...$extra ): void {
	foreach ( $GLOBALS['ran_exact_hooks'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( $extra, 0, $entry['args'] );
			( $entry['callback'] )( ...$call_args );
		}
	}
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function get_filesystem_method(): string { return 'direct'; }
function get_temp_dir(): string { return $GLOBALS['ran_exact_temp'] . DIRECTORY_SEPARATOR; }
function wp_tempnam( string $filename = '' ): string { unset( $filename ); return (string) tempnam( $GLOBALS['ran_exact_temp'], 'ran-exact-' ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function delete_site_transient( string $transient ): bool { unset( $transient ); return true; }
class WP_Error {
	public function __construct( private string $code, private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}
class WP_Upgrader_Skin {}
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin {
	public function flush_output(): void {}
}
class Plugin_Upgrader {
	public mixed $result = null;
	public function __construct( public WP_Upgrader_Skin $skin ) {}
	/** @param list<string> $plugins @return array<string,mixed> */
	public function bulk_upgrade( array $plugins ): array {
		$plugin = $plugins[0];
		$extra  = array( 'plugin' => $plugin, 'type' => 'plugin', 'action' => 'update' );
		$cached = apply_filters( 'site_transient_update_plugins', (object) array( 'response' => array() ) );
		$token  = $cached->response[ $plugin ]->package ?? '';
		$owned  = apply_filters( 'upgrader_pre_download', false, $token, $this, $extra );
		if ( ! is_string( $owned ) ) {
			return array( $plugin => $owned );
		}
		$GLOBALS['ran_exact_owned_archive'] = $owned;
		$unzip                              = apply_filters( 'pre_unzip_file', null, $owned, $GLOBALS['ran_exact_temp'], array(), 0.0 );
		if ( $unzip instanceof WP_Error ) {
			return array( $plugin => $unzip );
		}
		$pre = apply_filters( 'upgrader_pre_install', true, $extra );
		if ( $pre instanceof WP_Error ) {
			return array( $plugin => $pre );
		}
		if ( 'working_copy_before_verify' === $GLOBALS['ran_exact_scenario'] ) {
			mkdir( $GLOBALS['ran_exact_installed_dir'] . '/.git', 0700, true );
		} elseif ( 'liveness_before_verify' === $GLOBALS['ran_exact_scenario'] ) {
			$GLOBALS['ran_exact_live'] = false;
		}
		$source = apply_filters( 'upgrader_source_selection', $GLOBALS['ran_exact_staged'], $GLOBALS['ran_exact_temp'], $this, $extra );
		if ( $source instanceof WP_Error ) {
			$filtered = apply_filters( 'upgrader_install_package_result', $source, $extra );
			return array( $plugin => $filtered );
		}
		if ( 'observer_throws_after_staging' === $GLOBALS['ran_exact_scenario'] ) {
			$filtered = apply_filters( 'upgrader_install_package_result', new WP_Error( 'copy_failed', 'Copy failed.' ), $extra );
			return array( $plugin => $filtered );
		}
		return array( $plugin => true );
	}
}

$results = array();
foreach ( array( 'working_copy_before_verify', 'liveness_before_verify', 'begin_mutation_refused', 'working_copy_after_begin', 'observer_throws_after_staging' ) as $scenario ) {
	$GLOBALS['ran_exact_hooks']         = array();
	$GLOBALS['ran_exact_scenario']      = $scenario;
	$GLOBALS['ran_exact_live']          = true;
	$GLOBALS['ran_exact_owned_archive'] = null;
	$base                               = $args['temp_dir'] . '/exact-' . $scenario;
	$installed_dir                      = $base . '/installed/package';
	$staged_dir                         = $base . '/staged/package';
	$work_temp                          = $base . '/tmp';
	mkdir( $installed_dir, 0700, true );
	mkdir( $staged_dir, 0700, true );
	mkdir( $work_temp, 0700, true );
	file_put_contents( $installed_dir . '/package.php', "<?php\n/*\nPlugin Name: Package\nVersion: 1.0.0\nUpdate URI: https://updates.example.test/owner/package\n*/" );
	file_put_contents( $staged_dir . '/package.php', "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: https://updates.example.test/owner/package\n*/" );
	$GLOBALS['ran_exact_installed_dir'] = $installed_dir;
	$GLOBALS['ran_exact_staged']        = $staged_dir;
	$GLOBALS['ran_exact_temp']          = $work_temp;

	$descriptor  = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::rehydrate( $args['descriptor'] );
	$database    = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 );
	$adapter     = new \RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter( $descriptor, $args['archive'], $work_temp );
	$completions = array();
	$begin       = match ( $scenario ) {
		'begin_mutation_refused' => static fn (): ?string => null,
		'working_copy_after_begin' => static function () use ( $installed_dir ): string {
			mkdir( $installed_dir . '/.git', 0700, true );
			return 'exact-owner';
		},
		default => static fn (): string => 'exact-owner',
	};
	$updater     = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
		array(
			'installed_directory'        => $installed_dir,
			'headers'                    => array(
				'Author'      => 'A',
				'Description' => 'D',
				'Name'        => 'Package',
				'PluginURI'   => 'https://updates.example.test/owner/package',
				'RequiresPHP' => '8.2',
				'RequiresWP'  => '6.8',
				'UpdateURI'   => 'https://updates.example.test/owner/package',
				'Version'     => '1.0.0',
			),
			'installed_package_identity' => 'package/package.php',
			'policy'                     => 'manual',
			'target_type'                => 'plugin',
			'update_uri'                 => 'https://updates.example.test/owner/package',
		),
		array(
			'canonical_repository_locator' => 'owner/package',
			'canonical_update_uri'         => 'https://updates.example.test/owner/package',
			'installed_package_identity'   => 'package/package.php',
			'maximum_artifact_bytes'       => 52428800,
			'network_id'                   => 1,
			'php_runtime_version'          => '8.2',
			'provider_code'                => 'neutral',
			'release_channel'              => 'stable',
			'stable_repository_identity'   => 'repo:1',
			'target_type'                  => 'plugin',
			'theme_template'               => '',
			'update_policy'                => 'manual',
			'wordpress_runtime_version'    => '6.8',
		),
		$adapter,
		$database,
		array(
			'archive_root'               => 'package',
			'canonical_update_uri'       => 'https://updates.example.test/owner/package',
			'header_file'                => 'package.php',
			'installed_package_identity' => 'package/package.php',
			'maximum_artifact_bytes'     => 52428800,
			'metadata_name'              => 'Package',
			'php_runtime_version'        => '8.2',
			'provider_code'              => 'neutral',
			'repository_identity'        => 'repo:1',
			'repository_locator'         => 'owner/package',
			'target_type'                => 'plugin',
			'theme_template'             => '',
			'wordpress_runtime_version'  => '6.8',
		),
		operation_guard: static function (): bool {
			return (bool) $GLOBALS['ran_exact_live'];
		},
		native_mutation_begin: $begin,
		native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$completions ): void {
			$completions[] = array( $owner, $type, $identity, $outcome );
		}
	);
	$updater->register();
	$expected_observer_error = null;
	if ( 'observer_throws_after_staging' === $scenario ) {
		$expected_observer_error = new RuntimeException( 'Exact install observer failure.' );
		add_action(
			'ran_wp_release_updater_operation_failed_v1',
			static function () use ( $expected_observer_error ): void {
				throw $expected_observer_error;
			}
		);
	}
	$observer_propagated = false;
	$report              = null;
	try {
		$report = $updater->filter_install_exact_release(
			null,
			'plugin',
			'package/package.php',
			'release:2',
			'v2.0.0',
			'2.0.0',
			false,
			array(
				'artifact_identity' => $args['descriptor']['artifact_identity'],
				'artifact_sha256'   => $args['descriptor']['artifact_sha256'],
				'installed_version' => '1.0.0',
			)
		);
	} catch ( Throwable $caught ) {
		$observer_propagated = ( $expected_observer_error === $caught );
	}
	$follow_up            = 'observer_throws_after_staging' === $scenario
		? $updater->filter_install_exact_release( null, 'plugin', 'package/package.php', 'release:2', 'v2.0.0', '2.0.0', false, null )
		: null;
	$owned                = $GLOBALS['ran_exact_owned_archive'];
	$results[ $scenario ] = array(
		'report'              => $report,
		'observer_propagated' => $observer_propagated,
		'follow_up_code'      => is_array( $follow_up ) ? ( $follow_up['code'] ?? null ) : null,
		'archive_exists'      => is_string( $owned ) && ( file_exists( $owned ) || is_link( $owned ) ),
		'lock_rows'           => count( $database->rows() ),
		'completions'         => $completions,
	);
}
echo json_encode( $results, JSON_THROW_ON_ERROR );
PHP;
			$script_file  = tempnam( $this->temporary_directory, 'ran-exact-source-refusal-' );
			$payload_file = tempnam( $this->temporary_directory, 'ran-exact-source-data-' );
			self::assertIsString( $script_file );
			self::assertIsString( $payload_file );
			$this->paths[] = $script_file;
			$this->paths[] = $payload_file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture script for exact-install source-selection refusal tests.
			file_put_contents( $script_file, $script );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture data without WordPress filesystem abstraction.
			file_put_contents(
				$payload_file,
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve exact fixture facts without WordPress JSON filtering.
				json_encode(
					array(
						'bootstrap'  => dirname( __DIR__ ) . '/bootstrap.php',
						'temp_dir'   => $this->temporary_directory,
						'archive'    => $archive_path,
						'descriptor' => $descriptor->to_array(),
					),
					JSON_THROW_ON_ERROR
				)
			);
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run exact-install source-selection refusal scenarios in an isolated PHP process with minimal WP_Upgrader stubs.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script_file ) . ' ' . escapeshellarg( $payload_file ), $output, $status );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			$actual = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
			self::assertIsArray( $actual );

			foreach ( array(
				'working_copy_before_verify' => array( 'target_is_working_copy', array() ),
				'liveness_before_verify'     => array( 'runtime_liveness_lost', array() ),
				'begin_mutation_refused'     => array( 'runtime_liveness_lost', array() ),
				'working_copy_after_begin'   => array( 'target_is_working_copy', array( array( 'exact-owner', 'plugin', 'package/package.php', 'uncertain' ) ) ),
			) as $scenario => $expected ) {
				list( $expected_code, $expected_completions ) = $expected;
				$entry                                        = $actual[ $scenario ] ?? null;
				self::assertIsArray( $entry, $scenario );
				self::assertSame( 'failed', $entry['report']['status'] ?? null, $scenario );
				self::assertSame( $expected_code, $entry['report']['code'] ?? null, $scenario );
				self::assertFalse( $entry['report']['finalization_pending'] ?? true, $scenario );
				self::assertFalse( $entry['archive_exists'], $scenario );
				self::assertSame( 0, $entry['lock_rows'], $scenario );
				self::assertSame( $expected_completions, $entry['completions'], $scenario );
			}

			$observer_entry = $actual['observer_throws_after_staging'] ?? null;
			self::assertIsArray( $observer_entry );
			self::assertTrue( $observer_entry['observer_propagated'] );
			self::assertFalse( $observer_entry['archive_exists'] );
			self::assertSame( 0, $observer_entry['lock_rows'] );
			self::assertSame( array( array( 'exact-owner', 'plugin', 'package/package.php', 'uncertain' ) ), $observer_entry['completions'] );
			self::assertSame( 'confirmation_changed', $observer_entry['follow_up_code'] );
		}

		public function test_header_failure_code_is_surfaced_across_status_diagnostics_and_operations(): void {
			$archive_path      = $this->archive();
			$descriptor        = $this->descriptor( $archive_path );
			$binding           = $this->binding( 'manual' );
			$adapter           = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$database          = new FakeOptionDatabase( 100 );
			$config            = $this->config( 'manual' );
			$config['headers'] = null;
			$updater           = NativePackageUpdater::from_configuration(
				$config,
				$binding,
				$adapter,
				$database,
				$this->policy(),
				header_loader: static fn (): array => array( 'code' => 'installed_header_missing' )
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$check = $updater->filter_check_releases( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $check );
			self::assertSame( 'failed', $check['status'] );
			self::assertSame( 'installed_header_missing', $check['reason'] );

			$refresh = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $refresh );
			self::assertSame( 'failed', $refresh['status'] );
			self::assertSame( 'installed_header_missing', $refresh['reason'] );

			$exact = $updater->filter_install_exact_release(
				null,
				'plugin',
				'package/package.php',
				'release:2',
				'v2.0.0',
				'2.0.0',
				false,
				array(
					'artifact_identity' => 'asset:2',
					'artifact_sha256'   => str_repeat( 'a', 64 ),
					'installed_version' => '1.0.0',
				)
			);
			self::assertIsArray( $exact );
			self::assertSame( 'refused', $exact['status'] );
			self::assertSame( 'installed_header_missing', $exact['code'] );

			$download = $updater->filter_pre_download( false, $this->token( $descriptor, $binding ), null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $download );
			self::assertSame( 'ran_wp_release_updater_installed_header_missing', $download->get_error_code() );

			self::assertSame( 'installed_header_missing', $updater->status()['failure_code'] );
			self::assertContains( 'installed_header_missing', $updater->diagnostics() );
			self::assertSame( 0, $adapter->list_calls + $adapter->inspect_calls + $adapter->acquire_calls );
		}

		public function test_clear_pending_releases_lock_before_invoking_native_mutation_complete(): void {
			// Standalone updater owns the DB lock: failing lock release downgrades outcome to uncertain.
			$database        = new FakeOptionDatabase( 100 );
			list( $updater ) = $this->subject( database: $database );
			$this->prepare_install( $updater );
			$lock_names = array_keys( $database->rows() );
			self::assertCount( 1, $lock_names );
			$database->fail_next_write( $lock_names[0] );

			$updater->finalize_pending_install();
			self::assertSame( 'uncertain', $this->retained_outcome( $updater )['outcome'] );
			self::assertContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertNotContains( 'update_completed', $updater->diagnostics() );

			// When an owned lock and native_mutation_complete are both active, lock release runs BEFORE the callback.
			$database_both     = new FakeOptionDatabase( 100 );
			$completions       = array();
			$lock_rows_at_call = array();
			list( $updater2 )  = $this->subject(
				database: $database_both,
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner-lock-order',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( $database_both, &$completions, &$lock_rows_at_call ): void {
					$completions[]       = array( $owner, $type, $identity, $outcome );
					$lock_rows_at_call[] = count( $database_both->rows() );
				}
			);
			$this->prepare_install( $updater2 );
			$lock_prop = new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' );
			$lock_obj  = $lock_prop->getValue( $updater2 );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock::class, $lock_obj );
			$lock_token = $lock_obj->acquire();
			self::assertIsString( $lock_token );
			$attempt2 = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater2 );
			$attempt2->bind_lock( $lock_token, true, false );
			$both_lock_names = array_keys( $database_both->rows() );
			self::assertCount( 1, $both_lock_names );
			$database_both->fail_next_write( $both_lock_names[0] );

			$updater2->finalize_pending_install();
			self::assertSame( array( array( 'owner-lock-order', 'plugin', 'package/package.php', 'uncertain' ) ), $completions );
			self::assertSame( array( 1 ), $lock_rows_at_call );
			self::assertSame( 'uncertain', $this->retained_outcome( $updater2 )['outcome'] );

			// Happy path: lock row is already deleted before native_mutation_complete executes.
			$database_ok      = new FakeOptionDatabase( 100 );
			$ok_completions   = array();
			$ok_rows_at_call  = array();
			list( $updater3 ) = $this->subject(
				database: $database_ok,
				operation_guard: static fn (): bool => true,
				native_mutation_begin: static fn (): string => 'owner-lock-ok',
				native_mutation_complete: static function ( string $owner, string $type, string $identity, string $outcome ) use ( $database_ok, &$ok_completions, &$ok_rows_at_call ): void {
					$ok_completions[]  = array( $owner, $type, $identity, $outcome );
					$ok_rows_at_call[] = count( $database_ok->rows() );
				}
			);
			$this->prepare_install( $updater3 );
			$lock_obj_ok = $lock_prop->getValue( $updater3 );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock::class, $lock_obj_ok );
			$ok_token = $lock_obj_ok->acquire();
			self::assertIsString( $ok_token );
			$attempt3 = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater3 );
			$attempt3->bind_lock( $ok_token, true, false );
			self::assertCount( 1, $database_ok->rows() );

			$updater3->finalize_pending_install();
			self::assertSame( array( array( 'owner-lock-ok', 'plugin', 'package/package.php', 'verified_success' ) ), $ok_completions );
			self::assertSame( array( 0 ), $ok_rows_at_call );
		}

		public function test_read_only_check_and_refresh_single_target_check_liveness_before_completing_observation(): void {
			foreach ( array( 'check', 'refresh' ) as $mode ) {
				$live                      = true;
				list( $updater, $adapter ) = $this->subject(
					operation_guard: static function () use ( &$live ): bool {
						return $live;
					}
				);
				$adapter->on_inspect       = static function () use ( &$live ): void {
					$live = false;
				};
				$GLOBALS['ran_wp_release_updater_test_observations'] = array();
				$report = 'check' === $mode
					? $updater->filter_check_releases( null, 'plugin', 'package/package.php' )
					: $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
				self::assertIsArray( $report, $mode );
				self::assertSame( 'failed', $report['status'], $mode );
				self::assertSame( 'runtime_liveness_lost', $report['reason'], $mode );
				$completed = array_values(
					array_filter(
						$GLOBALS['ran_wp_release_updater_test_observations'],
						static fn ( array $entry ): bool => 'ran_wp_release_updater_check_completed_v1' === $entry[0]
					)
				);
				self::assertCount( 1, $completed, $mode );
				self::assertSame( 'failed', $completed[0][1]['status'], $mode );
				self::assertSame( 'runtime_liveness_lost', $completed[0][1]['reason'], $mode );
			}
		}

		public function test_non_stdclass_transient_objects_support_metadata_offer_caching_and_projection(): void {
			list( $updater ) = $this->subject();
			$offer           = $this->offer( $updater );

			$magic_transient = new class() {
				/** @var array<string,mixed> */
				private array $properties = array();
				public function __get( string $name ): mixed {
					return $this->properties[ $name ] ?? null;
				}
				public function __set( string $name, mixed $value ): void {
					$this->properties[ $name ] = $value;
				}
				public function __isset( string $name ): bool {
					return isset( $this->properties[ $name ] );
				}
				public function __unset( string $name ): void {
					unset( $this->properties[ $name ] );
				}
			};
			$magic_transient->__set( 'checked', array( 'package/package.php' => '1.0.0' ) );
			$magic_transient->__set( 'response', array( 'package/package.php' => (object) $offer ) );

			$stored = $updater->filter_store_update( $magic_transient );
			self::assertInstanceOf( $magic_transient::class, $stored );
			$stored_offers = $stored->__get( 'ran_wp_release_updater_metadata_offers' );
			self::assertIsArray( $stored_offers );
			self::assertArrayHasKey( 'package/package.php', $stored_offers );
			$stored->__set( 'response', array() );

			$projected = $updater->filter_cached_update( $stored );
			self::assertInstanceOf( $magic_transient::class, $projected );
			$projected_response = $projected->__get( 'response' );
			self::assertIsArray( $projected_response );
			self::assertArrayHasKey( 'package/package.php', $projected_response );
			self::assertInstanceOf( \stdClass::class, $projected_response['package/package.php'] );
			self::assertSame( '2.0.0', $projected_response['package/package.php']->version );

			$dynamic_transient           = new #[\AllowDynamicProperties] class() {
				/** @var array<string,string> */
				public array $checked = array();
				/** @var array<string,object> */
				public array $response = array();
			};
			$dynamic_transient->checked  = array( 'package/package.php' => '1.0.0' );
			$dynamic_transient->response = array( 'package/package.php' => (object) $offer );

			$stored_dynamic = $updater->filter_store_update( $dynamic_transient );
			self::assertInstanceOf( $dynamic_transient::class, $stored_dynamic );
			self::assertTrue( isset( $stored_dynamic->ran_wp_release_updater_metadata_offers['package/package.php'] ) );
			$stored_dynamic->response = array();

			$projected_dynamic = $updater->filter_cached_update( $stored_dynamic );
			self::assertInstanceOf( $dynamic_transient::class, $projected_dynamic );
			self::assertArrayHasKey( 'package/package.php', $projected_dynamic->response );
		}

		public function test_non_cloneable_custom_offer_object_fails_closed_without_throwing(): void {
			list( $updater )   = $this->subject();
			$offer             = $this->offer( $updater );
			$uncloneable_offer = new class( (string) $offer['package'] ) {
				public function __construct( public string $package ) {
				}
				private function __clone() {
				}
			};

			// 1. Storing a transient containing an uncloneable or throwing-__clone offer omits it from metadata cache without throwing.
			$throwing_offer = new class( (string) $offer['package'] ) {
				public function __construct( public string $package ) {
				}
				public function __clone() {
					throw new \RuntimeException( 'clone failed' );
				}
			};
			self::assertNull( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::try_clone( $throwing_offer ) );
			$to_store = (object) array(
				'checked'  => array( 'package/package.php' => '1.0.0' ),
				'response' => array( 'package/package.php' => $uncloneable_offer ),
			);
			$stored   = $updater->filter_store_update( $to_store );
			self::assertInstanceOf( \stdClass::class, $stored );
			self::assertArrayNotHasKey( 'package/package.php', $stored->response );
			self::assertFalse( isset( $stored->ran_wp_release_updater_metadata_offers['package/package.php'] ) );

			// 2. Reading a cached transient already holding an uncloneable offer does not throw Error on clone.
			$pre_cached = (object) array(
				'checked'                                => array(),
				'response'                               => array(),
				'ran_wp_release_updater_metadata_offers' => array(
					'package/package.php' => array(
						'offer'   => $uncloneable_offer,
						'checked' => '1.0.0',
					),
				),
			);
			$projected  = $updater->filter_cached_update( $pre_cached );
			self::assertSame( $pre_cached, $projected );
			self::assertSame( array(), $projected->response );

			// 3. Re-saving that transient prunes the uncloneable cached entry cleanly.
			$pruned = $updater->filter_store_update( $pre_cached );
			self::assertInstanceOf( \stdClass::class, $pruned );
			self::assertSame( array(), $pruned->ran_wp_release_updater_metadata_offers );
		}

		public function test_check_completed_emits_deduplicated_rejection_reasons_from_newest_rejected_candidate(): void {
			list( $updater, $adapter, , $older )                     = $this->subject();
			$newest_candidate                                        = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);
			$adapter->list_response                                  = array( 'candidates' => array( $newest_candidate, $this->candidate( $older ) ) );
			$adapter->inspect_outcomes['release:3']                  = ReleaseFailure::rejected_all(
				array(
					array(
						'reason' => 'header_duplicate',
						'detail' => 'Version header duplicated',
					),
					array(
						'reason' => 'header_version_mismatch',
						'detail' => 'found 1.0.0, expected 3.0.0',
					),
					array(
						'reason' => 'header_duplicate',
						'detail' => 'Update URI header duplicated',
					),
					array(
						'reason' => 'header_update_uri_mismatch',
						'detail' => 'https://updates.example.test/other/package',
					),
					array(
						'reason' => 'header_requires_php_unmet',
						'detail' => 'requires 9.0',
					),
					array(
						'reason' => 'not_a_closed_reason',
						'detail' => 'dropped',
					),
				)
			);
			$adapter->inspect_outcomes[ $older->release_identity() ] = ReleaseFailure::rejected( 'digest_missing' );
			$GLOBALS['ran_wp_release_updater_test_observations']     = array();

			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);

			$expected_payload_keys = array(
				'check_id',
				'status',
				'reason',
				'relationship',
				'installed_version',
				'candidate_version',
				'offered_version',
				'candidate_validation_code',
				'rejections',
				'fault',
			);
			$expected_reasons      = array(
				'header_duplicate',
				'header_version_mismatch',
				'header_update_uri_mismatch',
				'header_requires_php_unmet',
			);
			$events                = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame( $expected_payload_keys, array_keys( $events[1][1] ) );
			self::assertSame( 'rejected', $events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $events[1][1]['reason'] );
			self::assertSame( '3.0.0', $events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $events[1][1]['candidate_validation_code'] );
			self::assertSame( $expected_reasons, $events[1][1]['rejections'] );
			self::assertNull( $events[1][1]['fault'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );

			// Read-only checks emit the same unified payload and keep native status intact.
			$native_status                                       = $updater->status();
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$report = $this->manual_check( $updater );
			self::assertSame( 'rejected', $report['status'] );
			self::assertSame( 'candidate_rejected', $report['reason'] );
			self::assertSame( '3.0.0', $report['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $report['candidate_validation_code'] );
			$manual_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $manual_events );
			self::assertSame( $expected_payload_keys, array_keys( $manual_events[1][1] ) );
			self::assertSame( '3.0.0', $manual_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $manual_events[1][1]['candidate_validation_code'] );
			self::assertSame( $expected_reasons, $manual_events[1][1]['rejections'] );
			self::assertNull( $manual_events[1][1]['fault'] );
			self::assertSame( array(), array_slice( $manual_events[1], 2 ) );
			self::assertSame( $native_status, $updater->status() );

			// At most ReleaseRejection::MAX_REJECTIONS (16) distinct codes are emitted in first-seen order.
			$eighteen = array_slice( array_keys( ReleaseRejection::REASONS ), 0, 18 );
			self::assertCount( 18, $eighteen );
			$adapter->list_response                              = array( 'candidates' => array( $newest_candidate ) );
			$adapter->inspect_outcomes['release:3']              = ReleaseFailure::rejected_all(
				array_map(
					static fn ( string $code ): array => array(
						'reason' => $code,
						'detail' => 'ignored detail for ' . $code,
					),
					$eighteen
				)
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$capped_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $capped_events );
			self::assertSame(
				array_slice( $eighteen, 0, ReleaseRejection::MAX_REJECTIONS ),
				$capped_events[1][1]['rejections']
			);
			self::assertSame( array(), array_slice( $capped_events[1], 2 ) );
		}

		public function test_check_completed_clears_rejection_reasons_when_older_candidate_admitted_or_later_check_succeeds(): void {
			list( $updater, $adapter, , $older )                     = $this->subject();
			$newest_candidate                                        = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);
			$adapter->list_response                                  = array( 'candidates' => array( $newest_candidate, $this->candidate( $older ) ) );
			$adapter->inspect_outcomes['release:3']                  = ReleaseFailure::rejected_all(
				array(
					array(
						'reason' => 'asset_too_large',
						'detail' => '90000000 bytes',
					),
					array(
						'reason' => 'digest_missing',
						'detail' => null,
					),
				)
			);
			$adapter->inspect_outcomes[ $older->release_identity() ] = $older;
			$GLOBALS['ran_wp_release_updater_test_observations']     = array();

			$offer = $this->offer( $updater );
			self::assertSame( '2.0.0', $offer['version'] );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'succeeded', $events[1][1]['status'] );
			self::assertSame( 'update_available', $events[1][1]['reason'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );

			// Admitting an older candidate that is later ineligible never leaks the earlier candidate's rejection codes.
			list( $ineligible_updater, $ineligible_adapter, , $base_older ) = $this->subject();
			$ineligible_facts = $base_older->to_array();
			unset( $ineligible_facts['fingerprint'] );
			$ineligible_facts['assurance_facts']['exact_reacquisition_supported'] = false;
			$ineligible_older                                  = IdentityDescriptor::create( $ineligible_facts );
			$ineligible_adapter->list_response                 = array( 'candidates' => array( $newest_candidate, $this->candidate( $ineligible_older ) ) );
			$ineligible_adapter->inspect_outcomes['release:3'] = ReleaseFailure::rejected( 'asset_too_large', 'too big' );
			$ineligible_adapter->inspect_outcomes[ $ineligible_older->release_identity() ] = $ineligible_older;
			$GLOBALS['ran_wp_release_updater_test_observations']                           = array();

			self::assertFalse(
				$ineligible_updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			$ineligible_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $ineligible_events );
			self::assertSame( 'rejected', $ineligible_events[1][1]['status'] );
			self::assertSame( 'candidate_not_eligible', $ineligible_events[1][1]['reason'] );
			self::assertSame( array(), array_slice( $ineligible_events[1], 2 ) );

			// A rejected check followed by a succeeding check does not retain stale rejection reasons.
			$adapter->list_response                              = array( 'candidates' => array( $newest_candidate ) );
			$adapter->inspect_outcomes['release:3']              = ReleaseFailure::rejected( 'no_package_zip' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse(
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				)
			);
			self::assertSame( array( 'no_package_zip' ), $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['rejections'] );
			self::assertSame( array(), array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 ) );

			$adapter->list_response                              = array( 'candidates' => array( $this->candidate( $older ) ) );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$this->offer( $updater );
			$succeeding_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $succeeding_events );
			self::assertSame( 'succeeded', $succeeding_events[1][1]['status'] );
			self::assertSame( array(), array_slice( $succeeding_events[1], 2 ) );
		}

		public function test_check_completed_omits_rejection_reasons_on_non_rejected_outcomes_and_keeps_listener_compatibility(): void {
			$newest_candidate = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);
			$recorded         = array();

			// 1. Succeeded (no candidates).
			list( $ok_updater, $ok_adapter )                     = $this->subject();
			$ok_adapter->list_response                           = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => false,
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$ok_updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			$recorded['succeeded'] = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'succeeded', $recorded['succeeded'][1]['status'] );
			self::assertSame( array(), array_slice( $recorded['succeeded'], 2 ) );

			// 2. Failed after an earlier rejected candidate in the same check (no stale leakage).
			list( $failed_updater, $failed_adapter, , $older )              = $this->subject();
			$failed_adapter->list_response                                  = array( 'candidates' => array( $newest_candidate, $this->candidate( $older ) ) );
			$failed_adapter->inspect_outcomes['release:3']                  = ReleaseFailure::rejected( 'asset_too_large', 'oversized' );
			$failed_adapter->inspect_outcomes[ $older->release_identity() ] = new \RuntimeException( 'provider outage' );
			$GLOBALS['ran_wp_release_updater_test_observations']            = array();
			$failed_updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			$recorded['failed'] = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'failed', $recorded['failed'][1]['status'] );
			self::assertSame( array(), array_slice( $recorded['failed'], 2 ) );

			// 3. Rate-limited after an earlier rejected candidate carries rate_limited + fault without leaking rejections.
			$failed_adapter->inspect_outcomes[ $older->release_identity() ] = new ReleaseFailure( 'rate_limited', 60 );
			$GLOBALS['ran_wp_release_updater_test_observations']            = array();
			$failed_updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			$recorded['rate_limited'] = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'failed', $recorded['rate_limited'][1]['status'] );
			self::assertSame( 'rate_limited', $recorded['rate_limited'][1]['reason'] );
			self::assertSame( array(), $recorded['rate_limited'][1]['rejections'] );
			self::assertSame( 'rate_limited', $recorded['rate_limited'][1]['fault']['code'] ?? null );
			self::assertSame( array(), array_slice( $recorded['rate_limited'], 2 ) );

			// 4. Skipped (policy disabled).
			list( $skipped_updater )                             = $this->subject( 'disabled' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$skipped_updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			$recorded['skipped'] = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'skipped', $recorded['skipped'][1]['status'] );
			self::assertSame( array(), $recorded['skipped'][1]['rejections'] );
			self::assertNull( $recorded['skipped'][1]['fault'] );
			self::assertSame( array(), array_slice( $recorded['skipped'], 2 ) );

			// 5. Rejected with multi-rejection reasons passes a single unified payload array.
			$failed_adapter->list_response                       = array( 'candidates' => array( $newest_candidate ) );
			$failed_adapter->inspect_outcomes['release:3']       = ReleaseFailure::rejected_all(
				array(
					array(
						'reason' => 'asset_too_large',
						'detail' => 'oversized',
					),
					array(
						'reason' => 'digest_missing',
						'detail' => null,
					),
				)
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$failed_updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			$recorded['rejected'] = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( 'rejected', $recorded['rejected'][1]['status'] );
			self::assertSame( array( 'asset_too_large', 'digest_missing' ), $recorded['rejected'][1]['rejections'] );
			self::assertNull( $recorded['rejected'][1]['fault'] );
			self::assertSame( array(), array_slice( $recorded['rejected'], 2 ) );

			// Every outcome passes exactly one structured payload argument to strict-typed listeners.
			$seen = array();
			/** @param array<string,mixed> $payload */
			$one_arg = static function ( array $payload ) use ( &$seen ): void {
				$seen[] = array( $payload['status'], $payload['reason'], $payload['rejections'] );
			};
			foreach ( $recorded as $event ) {
				self::assertCount( 2, $event );
				$one_arg( $event[1] );
			}
			self::assertSame(
				array(
					array( 'succeeded', 'no_candidates', array() ),
					array( 'failed', 'operation_failed', array() ),
					array( 'failed', 'rate_limited', array() ),
					array( 'skipped', 'policy_disabled', array() ),
					array( 'rejected', 'candidate_rejected', array( 'asset_too_large', 'digest_missing' ) ),
				),
				$seen
			);
		}

		public function test_cached_offer_reinspection_captures_rejection_reasons_on_exhausted_search(): void {
			list( $updater, $adapter, , $cached ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000499,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$seeded = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded );
			self::assertTrue( $seeded['offered'] );

			// 1. Exhausted search re-inspects cached offer and captures its multi-rejection reasons.
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$adapter->list_response                              = array(
				'candidates'       => array(
					array(
						'release_identity' => 'release:1',
						'tag'              => 'v1.0.0',
						'version'          => '1.0.0',
					),
				),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$adapter->inspect_outcomes['release:2']              = ReleaseFailure::rejected_all(
				array(
					array(
						'reason' => 'asset_too_large',
						'detail' => '99999999 bytes',
					),
					array(
						'reason' => 'digest_missing',
						'detail' => null,
					),
				)
			);
			$report = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $report );
			self::assertSame( 'rejected', $report['status'] );
			self::assertSame( 'candidate_rejected', $report['reason'] );
			self::assertSame( '2.0.0', $report['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $report['candidate_validation_code'] );
			self::assertFalse( $report['offered'] );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $events );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[1][0] );
			self::assertSame( 'rejected', $events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $events[1][1]['reason'] );
			self::assertSame( '2.0.0', $events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $events[1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large', 'digest_missing' ), $events[1][1]['rejections'] );
			self::assertSame( array(), array_slice( $events[1], 2 ) );

			// 2. Listed 3.0.0 oversized + cached 2.0.0 missing digest: newer listed 3.0.0 wins coherently.
			$adapter->list_response                 = array( 'candidates' => array( $this->candidate( $cached ) ) );
			$adapter->inspect_outcomes['release:2'] = $cached;
			$reseeded                               = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $reseeded );
			self::assertTrue( $reseeded['offered'] );

			$newest_candidate                                    = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);
			$adapter->list_response                              = array(
				'candidates'       => array( $newest_candidate ),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$adapter->inspect_outcomes['release:3']              = ReleaseFailure::rejected( 'asset_too_large', 'oversized' );
			$adapter->inspect_outcomes['release:2']              = ReleaseFailure::rejected( 'digest_missing' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$both_rejected                                       = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $both_rejected );
			self::assertSame( 'rejected', $both_rejected['status'] );
			self::assertSame( 'candidate_rejected', $both_rejected['reason'] );
			self::assertSame( '3.0.0', $both_rejected['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $both_rejected['candidate_validation_code'] );
			self::assertSame( '3.0.0', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['rejections'] );
			self::assertSame( array(), array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 ) );

			// 3. Re-seed cached 2.0.0 and verify admitting it on exhausted search clears newest-listed rejection reasons.
			$adapter->list_response                 = array( 'candidates' => array( $this->candidate( $cached ) ) );
			$adapter->inspect_outcomes['release:2'] = $cached;
			$updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			$adapter->list_response                              = array(
				'candidates'       => array( $newest_candidate ),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$adapter->inspect_outcomes['release:3']              = ReleaseFailure::rejected( 'no_package_zip' );
			$adapter->inspect_outcomes['release:2']              = $cached;
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$cached_admitted                                     = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $cached_admitted );
			self::assertSame( 'succeeded', $cached_admitted['status'] );
			self::assertTrue( $cached_admitted['offered'] );
			self::assertSame(
				array(),
				array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 )
			);

			// 4. Listed 2.0.0 missing digest + cached 3.0.0 oversized: newer cached 3.0.0 wins coherently.
			$cached_three                           = $this->with_release_identity( $cached, 'release:3', 'v3.0.0', '3.0.0' );
			$adapter->list_response                 = array( 'candidates' => array( $newest_candidate ) );
			$adapter->inspect_outcomes['release:3'] = $cached_three;
			$seeded_three                           = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded_three );
			self::assertTrue( $seeded_three['offered'] );
			self::assertSame( '3.0.0', $seeded_three['offered_version'] );

			$adapter->list_response                              = array(
				'candidates'       => array( $this->candidate( $cached ) ),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$adapter->inspect_outcomes['release:2']              = ReleaseFailure::rejected( 'digest_missing' );
			$adapter->inspect_outcomes['release:3']              = ReleaseFailure::rejected( 'asset_too_large', 'oversized' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$cached_newer_rejected                               = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $cached_newer_rejected );
			self::assertSame( 'rejected', $cached_newer_rejected['status'] );
			self::assertSame( 'candidate_rejected', $cached_newer_rejected['reason'] );
			self::assertSame( '3.0.0', $cached_newer_rejected['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $cached_newer_rejected['candidate_validation_code'] );
			self::assertSame( '3.0.0', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['rejections'] );
			self::assertSame( array(), array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 ) );

			// 5. Listed 2.0.0 missing digest + cached 3.0.0 admission refused: newer cached 3.0.0 wins with no reasons.
			$this->tearDown();
			$this->setUp();
			$admission_state = (object) array(
				'admit'         => true,
				'inspect_count' => 0,
			);
			list( $admission_updater, $admission_adapter, , $admission_base ) = $this->subject(
				'manual',
				descriptor_admission: static function () use ( $admission_state ): bool {
					return (bool) $admission_state->admit;
				}
			);
			$this->wire_transient_hooks( $admission_updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000500,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$admission_three                                  = $this->with_release_identity( $admission_base, 'release:3', 'v3.0.0', '3.0.0' );
			$admission_adapter->list_response                 = array( 'candidates' => array( $newest_candidate ) );
			$admission_adapter->inspect_outcomes['release:3'] = $admission_three;
			$seeded_admission                                 = $admission_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded_admission );
			self::assertTrue( $seeded_admission['offered'] );

			$admission_adapter->list_response                    = array(
				'candidates'       => array( $this->candidate( $admission_base ) ),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$admission_adapter->inspect_outcomes['release:2']    = ReleaseFailure::rejected( 'digest_missing' );
			$admission_adapter->inspect_outcomes['release:3']    = $admission_three;
			$admission_adapter->on_inspect                       = static function () use ( $admission_state ): void {
				++$admission_state->inspect_count;
				if ( 2 === $admission_state->inspect_count ) {
					$admission_state->admit = false;
				}
			};
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$cached_admission_refused                            = $admission_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $cached_admission_refused );
			self::assertSame( 'rejected', $cached_admission_refused['status'] );
			self::assertSame( 'candidate_rejected', $cached_admission_refused['reason'] );
			self::assertSame( '3.0.0', $cached_admission_refused['candidate_version'] );
			self::assertSame( 'candidate_admission_rejected', $cached_admission_refused['candidate_validation_code'] );
			self::assertSame( '3.0.0', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_version'] );
			self::assertSame( 'candidate_admission_rejected', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 ) );
		}

		public function test_check_completed_keeps_newest_rejected_candidate_coherent_across_reasonless_and_mixed_rejections(): void {
			$newest_candidate = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);
			$package_data     = array(
				'Version'   => '1.0.0',
				'UpdateURI' => $this->uri(),
			);

			// 1. 3.0.0 oversized (asset_too_large), 2.0.0 admission refused -> coherent 3.0.0 inspection failure + reasons.
			list( $mixed_updater, $mixed_adapter, , $older )               = $this->subject(
				descriptor_admission: static fn (): bool => false
			);
			$mixed_adapter->list_response                                  = array( 'candidates' => array( $newest_candidate, $this->candidate( $older ) ) );
			$mixed_adapter->inspect_outcomes['release:3']                  = ReleaseFailure::rejected( 'asset_too_large', 'oversized' );
			$mixed_adapter->inspect_outcomes[ $older->release_identity() ] = $older;
			$GLOBALS['ran_wp_release_updater_test_observations']           = array();
			self::assertFalse( $mixed_updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$mixed_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $mixed_events );
			self::assertSame( 'rejected', $mixed_events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $mixed_events[1][1]['reason'] );
			self::assertSame( '3.0.0', $mixed_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $mixed_events[1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $mixed_events[1][1]['rejections'] );
			self::assertSame( array(), array_slice( $mixed_events[1], 2 ) );

			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$mixed_report                                        = $this->manual_check( $mixed_updater );
			self::assertSame( '3.0.0', $mixed_report['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $mixed_report['candidate_validation_code'] );
			self::assertSame( '3.0.0', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $GLOBALS['ran_wp_release_updater_test_observations'][1][1]['rejections'] );
			self::assertSame( array(), array_slice( $GLOBALS['ran_wp_release_updater_test_observations'][1], 2 ) );

			// 2. 3.0.0 oversized (asset_too_large), 2.0.0 missing digest -> coherent 3.0.0 inspection failure + reasons.
			$mixed_adapter->inspect_outcomes[ $older->release_identity() ] = ReleaseFailure::rejected( 'digest_missing' );
			$GLOBALS['ran_wp_release_updater_test_observations']           = array();
			self::assertFalse( $mixed_updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$two_reason_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $two_reason_events );
			self::assertSame( '3.0.0', $two_reason_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $two_reason_events[1][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $two_reason_events[1][1]['rejections'] );
			self::assertSame( array(), array_slice( $two_reason_events[1], 2 ) );

			// 3. 3.0.0 throws release_unavailable, 2.0.0 throws digest_missing -> 3.0.0 with NO 3rd arg.
			$mixed_adapter->inspect_outcomes['release:3']        = new ReleaseFailure( 'release_unavailable' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse( $mixed_updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$unavailable_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $unavailable_events );
			self::assertSame( 'rejected', $unavailable_events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $unavailable_events[1][1]['reason'] );
			self::assertSame( '3.0.0', $unavailable_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $unavailable_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $unavailable_events[1], 2 ) );

			// 4. 3.0.0 throws reasonless package_incompatible, 2.0.0 throws digest_missing -> 3.0.0 with NO 3rd arg.
			$mixed_adapter->inspect_outcomes['release:3']        = new ReleaseFailure( 'package_incompatible' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse( $mixed_updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$reasonless_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $reasonless_events );
			self::assertSame( 'rejected', $reasonless_events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $reasonless_events[1][1]['reason'] );
			self::assertSame( '3.0.0', $reasonless_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_inspection_failed', $reasonless_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $reasonless_events[1], 2 ) );

			// 5. 3.0.0 admission refused, 2.0.0 throws digest_missing -> 3.0.0 admission failure with NO 3rd arg.
			$three_descriptor                                    = $this->with_release_identity( $older, 'release:3', 'v3.0.0', '3.0.0' );
			$mixed_adapter->inspect_outcomes['release:3']        = $three_descriptor;
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse( $mixed_updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$admission_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 2, $admission_events );
			self::assertSame( 'rejected', $admission_events[1][1]['status'] );
			self::assertSame( 'candidate_rejected', $admission_events[1][1]['reason'] );
			self::assertSame( '3.0.0', $admission_events[1][1]['candidate_version'] );
			self::assertSame( 'candidate_admission_rejected', $admission_events[1][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $admission_events[1], 2 ) );
		}

		public function test_nested_reentrant_native_check_in_descriptor_admission_isolates_rejection_attribution_and_status(): void {
			$package_data = array(
				'Version'   => '1.0.0',
				'UpdateURI' => $this->uri(),
			);
			$state        = (object) array(
				'nested_run'  => false,
				'admit_outer' => false,
				'inner_mode'  => 'rejected',
				'updater'     => null,
				'adapter'     => null,
				'four'        => null,
			);

			list( $updater, $adapter, , $two ) = $this->subject(
				descriptor_admission: static function ( IdentityDescriptor $descriptor ) use ( $state, $package_data ): bool {
					if ( ! $state->nested_run && '2.0.0' === $descriptor->to_array()['version'] && $state->updater instanceof NativePackageUpdater && $state->adapter instanceof ControllableReleaseAdapter && $state->four instanceof IdentityDescriptor ) {
						$state->nested_run                = true;
						$saved_list                       = $state->adapter->list_response;
						$saved_outcomes                   = $state->adapter->inspect_outcomes;
						$state->adapter->list_response    = array(
							'candidates' => array(
								array(
									'release_identity' => 'release:4',
									'tag'              => 'v4.0.0',
									'version'          => '4.0.0',
								),
							),
						);
						$state->adapter->inspect_outcomes = array(
							'release:4' => 'succeeded' === $state->inner_mode
								? $state->four
								: ReleaseFailure::rejected( 'digest_missing' ),
						);
						$state->updater->filter_update( false, $package_data, 'package/package.php', array() );
						$state->adapter->list_response    = $saved_list;
						$state->adapter->inspect_outcomes = $saved_outcomes;
						return (bool) $state->admit_outer;
					}
					return true;
				}
			);
			$state->updater                    = $updater;
			$state->adapter                    = $adapter;
			$state->four                       = $this->with_release_identity( $two, 'release:4', 'v4.0.0', '4.0.0' );
			$three_candidate                   = array(
				'release_identity' => 'release:3',
				'tag'              => 'v3.0.0',
				'version'          => '3.0.0',
			);

			// 1. Outer rejects 3.0.0 (asset_too_large) then refuses 2.0.0 while nested check rejects 4.0.0 (digest_missing).
			$adapter->list_response                              = array( 'candidates' => array( $three_candidate, $this->candidate( $two ) ) );
			$adapter->inspect_outcomes                           = array(
				'release:3' => ReleaseFailure::rejected( 'asset_too_large', 'oversized' ),
				'release:2' => $two,
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse( $updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 4, $events );
			$outer_id = $events[0][1]['check_id'];
			$inner_id = $events[1][1]['check_id'];
			self::assertNotSame( $outer_id, $inner_id );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[2][0] );
			self::assertSame( $inner_id, $events[2][1]['check_id'] );
			self::assertSame( 'rejected', $events[2][1]['status'] );
			self::assertSame( '4.0.0', $events[2][1]['candidate_version'] );
			self::assertNull( $events[2][1]['offered_version'] );
			self::assertSame( 'candidate_inspection_failed', $events[2][1]['candidate_validation_code'] );
			self::assertSame( array( 'digest_missing' ), $events[2][1]['rejections'] );
			self::assertSame( array(), array_slice( $events[2], 2 ) );
			self::assertSame( 'ran_wp_release_updater_check_completed_v1', $events[3][0] );
			self::assertSame( $outer_id, $events[3][1]['check_id'] );
			self::assertSame( 'rejected', $events[3][1]['status'] );
			self::assertSame( '3.0.0', $events[3][1]['candidate_version'] );
			self::assertNull( $events[3][1]['offered_version'] );
			self::assertSame( 'candidate_inspection_failed', $events[3][1]['candidate_validation_code'] );
			self::assertSame( array( 'asset_too_large' ), $events[3][1]['rejections'] );
			self::assertSame( array(), array_slice( $events[3], 2 ) );

			// 2. Outer refuses 2.0.0 (reasonless admission refusal) while nested check succeeds with 4.0.0 offer.
			$state->nested_run                                   = false;
			$state->admit_outer                                  = false;
			$state->inner_mode                                   = 'succeeded';
			$adapter->list_response                              = array( 'candidates' => array( $this->candidate( $two ) ) );
			$adapter->inspect_outcomes                           = array( 'release:2' => $two );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			self::assertFalse( $updater->filter_update( false, $package_data, 'package/package.php', array() ) );
			$succeeded_inner_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 4, $succeeded_inner_events );
			self::assertSame( $succeeded_inner_events[1][1]['check_id'], $succeeded_inner_events[2][1]['check_id'] );
			self::assertSame( 'succeeded', $succeeded_inner_events[2][1]['status'] );
			self::assertSame( '4.0.0', $succeeded_inner_events[2][1]['offered_version'] );
			self::assertSame( array(), array_slice( $succeeded_inner_events[2], 2 ) );
			self::assertSame( $succeeded_inner_events[0][1]['check_id'], $succeeded_inner_events[3][1]['check_id'] );
			self::assertSame( 'rejected', $succeeded_inner_events[3][1]['status'] );
			self::assertSame( '2.0.0', $succeeded_inner_events[3][1]['candidate_version'] );
			self::assertNull( $succeeded_inner_events[3][1]['offered_version'] );
			self::assertSame( 'candidate_admission_rejected', $succeeded_inner_events[3][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $succeeded_inner_events[3], 2 ) );

			// 3. Outer admits 2.0.0 after 3.0.0 failed while nested check rejects 4.0.0 -> outer succeeds cleanly with 2.0.0.
			$state->nested_run                                   = false;
			$state->admit_outer                                  = true;
			$state->inner_mode                                   = 'rejected';
			$adapter->list_response                              = array( 'candidates' => array( $three_candidate, $this->candidate( $two ) ) );
			$adapter->inspect_outcomes                           = array(
				'release:3' => ReleaseFailure::rejected( 'asset_too_large', 'oversized' ),
				'release:2' => $two,
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$admitted_offer                                      = $updater->filter_update( false, $package_data, 'package/package.php', array() );
			self::assertIsArray( $admitted_offer );
			self::assertSame( '2.0.0', $admitted_offer['version'] );
			$admitted_events = $GLOBALS['ran_wp_release_updater_test_observations'];
			self::assertCount( 4, $admitted_events );
			self::assertSame( $admitted_events[1][1]['check_id'], $admitted_events[2][1]['check_id'] );
			self::assertSame( 'rejected', $admitted_events[2][1]['status'] );
			self::assertSame( '4.0.0', $admitted_events[2][1]['candidate_version'] );
			self::assertSame( array( 'digest_missing' ), $admitted_events[2][1]['rejections'] );
			self::assertSame( array(), array_slice( $admitted_events[2], 2 ) );
			self::assertSame( $admitted_events[0][1]['check_id'], $admitted_events[3][1]['check_id'] );
			self::assertSame( 'succeeded', $admitted_events[3][1]['status'] );
			self::assertSame( 'update_available', $admitted_events[3][1]['reason'] );
			self::assertSame( '2.0.0', $admitted_events[3][1]['candidate_version'] );
			self::assertSame( '2.0.0', $admitted_events[3][1]['offered_version'] );
			self::assertNull( $admitted_events[3][1]['candidate_validation_code'] );
			self::assertSame( array(), array_slice( $admitted_events[3], 2 ) );
		}

		public function test_empty_valid_zip_reaches_native_install_caller_with_archive_root_mismatch_and_archive_empty_reason(): void {
			$empty_zip = $this->temporary_directory . '/empty-' . bin2hex( random_bytes( 4 ) ) . '.zip';
			// Standard 22-byte ZIP End of Central Directory record (valid empty ZIP).
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an exact empty valid ZIP fixture to verify native install archive_empty reporting.
			file_put_contents( $empty_zip, "PK\x05\x06" . str_repeat( "\x00", 18 ) );
			$descriptor = $this->descriptor( $empty_zip, 'stable', false );
			$binding    = $this->binding( 'manual', 'stable' );
			$adapter    = new ControllableReleaseAdapter( $descriptor, $empty_zip, $this->temporary_directory );
			$database   = new FakeOptionDatabase( 100 );
			$updater    = NativePackageUpdater::from_configuration( $this->config( 'manual' ), $binding, $adapter, $database, $this->policy() );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$offer = $this->offer( $updater );
			$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
			$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_archive_root_mismatch', $result->get_error_code() );
			self::assertNotSame( 'The update operation was not admitted.', $result->get_error_message() );
			self::assertSame(
				array(
					'reason' => 'archive_empty',
					'detail' => null,
				),
				$result->get_error_data()
			);
			self::assertSame( 'archive_root_mismatch', $updater->status()['failure_code'] );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_native_failure_code( (string) $updater->status()['failure_code'] ) );
			$ops = $GLOBALS['ran_wp_release_updater_test_operation_failures'];
			self::assertCount( 1, $ops );
			self::assertSame( 'verify', $ops[0][1]['stage'] );
			self::assertSame( 'archive_root_mismatch', $ops[0][1]['failure_code'] );
			self::assertSame( 'archive_empty', $ops[0][1]['reason'] );
			self::assertNull( $ops[0][1]['detail'] );
			self::assertSame( array(), $database->rows() );
		}

		public function test_admission_and_archive_failures_emit_distinct_messages_wp_error_data_and_operation_events(): void {
			$failure_method  = new \ReflectionMethod( NativePackageUpdater::class, 'failure' );
			list( $subject ) = $this->subject();
			$codes           = array(
				'policy_blocked',
				'runtime_liveness_lost',
				'unverified_pre_download',
				'unverified_pre_download_result',
				'binding_fence_lost',
				'target_is_working_copy',
				'release_changed',
				'acquisition_failed',
				'acquisition_identity_invalid',
				'download_digest_mismatch',
				'download_size_mismatch',
				'archive_changed_before_extraction',
				'staged_package_identity_invalid',
				'unverified_pre_install',
				'unverified_install_result',
			);
			$messages        = array();
			foreach ( $codes as $code ) {
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$error = $failure_method->invoke( $subject, $code, false );
				self::assertInstanceOf( \WP_Error::class, $error, $code );
				self::assertSame( 'ran_wp_release_updater_' . $code, $error->get_error_code(), $code );
				$message = $error->get_error_message();
				self::assertNotSame( 'The update operation was not admitted.', $message, $code );
				self::assertArrayNotHasKey( $message, $messages, $code . ' must have a distinct message' );
				$messages[ $message ] = $code;
				self::assertSame(
					array(
						'reason' => $code,
						'detail' => null,
					),
					$error->get_error_data(),
					$code
				);
			}

			// F25: split unverified_pre_download preconditions.
			list( $updater, , , $descriptor, $binding ) = $this->subject();
			$valid_token                                = $this->token( $descriptor, $binding );
			$pre_cases                                  = array(
				'exact_token_unexpected'              => array( 'ran-wp-release-updater:exact:v1:abc', 'direct', true, '1.0.0', 'exact_token_unexpected' ),
				'filesystem_unsupported'              => array( $valid_token, 'ssh2', true, '1.0.0', 'filesystem_unsupported' ),
				'download_token_invalid'              => array( 'not-a-valid-token', 'direct', true, '1.0.0', 'download_token_invalid' ),
				'descriptor_admission_rejected'       => array( $valid_token, 'direct', false, '1.0.0', 'descriptor_admission_rejected' ),
				'download_version_not_admitted_same'  => array( $valid_token, 'direct', true, '2.0.0', 'download_version_not_admitted' ),
				'download_version_not_admitted_older' => array( $valid_token, 'direct', true, '3.0.0', 'download_version_not_admitted' ),
			);
			foreach ( $pre_cases as $label => list( $package, $fs_method, $admit, $installed_ver, $expected_reason ) ) {
				list( $case_updater )                                     = $this->subject(
					descriptor_admission: static fn (): bool => $admit,
					installed_version: $installed_ver
				);
				$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = $fs_method;
				\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				try {
					$err = $case_updater->filter_pre_download( false, $package, null, $this->extra() );
				} finally {
					unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method'] );
					\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState::reset_direct_filesystem_cache();
				}
				self::assertInstanceOf( \WP_Error::class, $err, $label );
				self::assertSame( 'ran_wp_release_updater_unverified_pre_download', $err->get_error_code(), $label );
				self::assertSame( $expected_reason, $err->get_error_data()['reason'] ?? null, $label );
				self::assertSame( $expected_reason, $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1]['reason'] ?? null, $label );
				self::assertSame( 'admission', $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1]['stage'] ?? null, $label );
			}

			// F26/F27: refresh_download_binding and acquire_owned_archive preserve ReleaseFailure fault & archive reasons.
			list( $rl_updater, $rl_adapter )           = $this->subject();
			$offer                                     = $this->offer( $rl_updater );
			$rl_adapter->inspect_outcomes['release:2'] = new ReleaseFailure(
				'rate_limited',
				120,
				'not_applicable',
				null,
				null,
				null,
				array(),
				array(
					'reason'      => 'rate_limited',
					'http_status' => 429,
					'retry_after' => 120,
					'reset_at'    => 1700000120,
					'remaining'   => 0,
				)
			);
			$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
			$rl_err = $rl_updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $rl_err );
			self::assertSame( 'ran_wp_release_updater_acquisition_failed', $rl_err->get_error_code() );
			self::assertSame( 'rate_limited', $rl_err->get_error_data()['reason'] ?? null );
			$rl_op = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
			self::assertSame( 'acquire', $rl_op['stage'] );
			self::assertSame( 'rate_limited', $rl_op['reason'] );
			self::assertSame( 120, $rl_op['fault']['retry_after'] ?? null );
			self::assertSame( 1700000120, $rl_op['fault']['reset_at'] ?? null );
			self::assertSame( 0, $rl_op['fault']['remaining'] ?? null );

			// F40: corrupt non-ZIP archive surfaces zip_not_archive on native verification.
			$bad_zip = $this->temporary_directory . '/not-zip-' . bin2hex( random_bytes( 4 ) ) . '.zip';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a corrupt archive fixture to test ZipArchive::open() reason export.
			file_put_contents( $bad_zip, 'plain text not a zip' );
			$bad_descriptor = $this->descriptor( $bad_zip, 'stable', false );
			$bad_adapter    = new ControllableReleaseAdapter( $bad_descriptor, $bad_zip, $this->temporary_directory );
			$bad_updater    = NativePackageUpdater::from_configuration( $this->config( 'manual' ), $this->binding( 'manual', 'stable' ), $bad_adapter, new FakeOptionDatabase( 100 ), $this->policy() );
			self::assertInstanceOf( NativePackageUpdater::class, $bad_updater );
			$bad_offer = $this->offer( $bad_updater );
			$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
			$bad_err = $bad_updater->filter_pre_download( false, $bad_offer['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $bad_err );
			self::assertSame( 'ran_wp_release_updater_archive_unreadable', $bad_err->get_error_code() );
			self::assertSame( 'zip_not_archive', $bad_err->get_error_data()['reason'] ?? null );
			self::assertSame( 'zip_not_archive', $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1]['reason'] ?? null );
		}

		public function test_plugin_core_install_errors_preserve_screened_wordpress_code_and_never_leak_paths(): void {
			foreach ( array(
				'disk_full'            => 'disk_full',
				'copy_failed'          => 'copy_failed',
				'incompatible_archive' => 'incompatible_archive',
				'ghp_1234567890abcdef' => null,
				'/var/www/wp-content'  => null,
				'<script>bad</script>' => null,
			) as $core_code => $expected ) {
				list( $updater, , $database ) = $this->subject();
				$this->prepare_install( $updater );
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$outgoing = $updater->capture_install_package_result(
					new \WP_Error( $core_code, 'Could not copy /var/www/html/wp-content/plugins/secret/main.php with ghp_secretToken1234567890' ),
					$this->extra()
				);
				self::assertInstanceOf( \WP_Error::class, $outgoing, $core_code );
				self::assertSame( 'ran_wp_release_updater_unverified_install_result', $outgoing->get_error_code(), $core_code );
				self::assertStringNotContainsString( '/var/www/', $outgoing->get_error_message(), $core_code );
				self::assertStringNotContainsString( 'ghp_', $outgoing->get_error_message(), $core_code );
				$data = $outgoing->get_error_data();
				self::assertIsArray( $data, $core_code );
				self::assertSame( null !== $expected ? 'core_install_error' : 'unverified_install_result', $data['reason'], $core_code );
				self::assertSame( $expected, $data['detail'], $core_code );
				self::assertSame( $expected, $data['wordpress_code'] ?? null, $core_code );

				$op = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
				self::assertSame( 'install', $op['stage'], $core_code );
				self::assertSame( 'unverified_install_result', $op['failure_code'], $core_code );
				self::assertSame( null !== $expected ? 'core_install_error' : 'unverified_install_result', $op['reason'], $core_code );
				self::assertSame( $expected, $op['wordpress_code'], $core_code );
				self::assertSame( $expected, $op['detail'], $core_code );

				$record = $this->retained_outcome( $updater );
				self::assertSame( 'unverified_install_result', $record['outcome'], $core_code );
				// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
				self::assertSame( 'wordpress', $record['source'], $core_code );
				self::assertSame( $expected, $record['wordpress_code'], $core_code );
				self::assertSame( array(), $database->rows(), $core_code );
			}
		}

		public function test_owned_install_phase_errors_survive_capture_install_package_result_without_duplicate_events(): void {
			// Real hook sequence: upgrader_pre_download -> upgrader_pre_unzip_file -> upgrader_pre_install -> upgrader_source_selection -> upgrader_install_package_result.
			list( $updater, , $database ) = $this->subject();
			$offer                        = $this->offer( $updater );
			$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $archive, '/tmp', array(), 0.0 ) );
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );

			$bad_stage = $this->staged( 'package.php', "<?php\n/*\nPlugin Name: Wrong Package\nVersion: 9.9.9\nUpdate URI: https://github.com/other/repo\n*/" );
			$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
			$source_error = $updater->filter_source_selection( $bad_stage, '/tmp', null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $source_error );
			self::assertSame( 'ran_wp_release_updater_staged_package_identity_invalid', $source_error->get_error_code() );
			$original_message = $source_error->get_error_message();
			$original_data    = $source_error->get_error_data();
			self::assertSame(
				array(
					'reason' => 'staged_package_identity_invalid',
					'detail' => null,
				),
				$original_data
			);
			self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );

			// WordPress Core passes the source-selection WP_Error through upgrader_install_package_result.
			$captured = $updater->capture_install_package_result( $source_error, $this->extra() );
			self::assertSame( $source_error, $captured );
			self::assertSame( 'ran_wp_release_updater_staged_package_identity_invalid', $captured->get_error_code() );
			self::assertSame( $original_message, $captured->get_error_message() );
			self::assertSame( $original_data, $captured->get_error_data() );
			self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );
			self::assertNotContains( 'unverified_install_result', $updater->diagnostics() );
			$record = $this->retained_outcome( $updater );
			self::assertSame( 'staged_package_identity_invalid', $record['outcome'] );
			self::assertSame( 'release_updater', $record['source'] );
			self::assertNull( $record['wordpress_code'] );
			self::assertSame( array(), $database->rows() );

			// Confirm other owned install-phase errors (unverified_pre_install, confirmation_changed) also pass through untouched.
			foreach ( array( 'unverified_pre_install', 'confirmation_changed' ) as $owned_code ) {
				list( $case_updater ) = $this->subject();
				$owned_error          = new \WP_Error(
					'ran_wp_release_updater_' . $owned_code,
					'Owned error message.',
					array(
						'reason' => $owned_code,
						'detail' => null,
					)
				);
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				self::assertSame( $owned_error, $case_updater->capture_install_package_result( $owned_error, $this->extra() ), $owned_code );
				self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_operation_failures'], $owned_code );
				self::assertNotContains( 'unverified_install_result', $case_updater->diagnostics(), $owned_code );
			}
		}

		public function test_check_completed_v1_preserves_list_causes_exhausted_search_and_not_modified_across_reports(): void {
			$package_data = array(
				'Version'   => '1.0.0',
				'UpdateURI' => $this->uri(),
			);

			// 1. Exhausted search surfaces search_exhausted across status, reports, and check_completed_v1.
			list( $exhausted_updater, $exhausted_adapter )       = $this->subject();
			$exhausted_adapter->list_response                    = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$exhausted_updater->filter_update( false, $package_data, 'package/package.php', array() );
			self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'] );
			$exhausted = $GLOBALS['ran_wp_release_updater_test_observations'][1];
			self::assertSame( array(), array_slice( $exhausted, 2 ) );
			self::assertSame( 'failed', $exhausted[1]['status'] );
			self::assertSame( 'search_exhausted', $exhausted[1]['reason'] );
			self::assertSame( 'search_exhausted', $exhausted[1]['candidate_validation_code'] );
			self::assertSame( 'search_exhausted', $exhausted[1]['fault']['reason'] ?? null );
			self::assertSame( 'search_exhausted', $exhausted_updater->status()['candidate_validation_code'] );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( (string) $exhausted_updater->status()['candidate_validation_code'] ) );
			$exhausted_report = $this->manual_check( $exhausted_updater );
			self::assertSame( 'search_exhausted', $exhausted_report['reason'] );
			self::assertSame( 'search_exhausted', $exhausted_report['candidate_validation_code'] );

			// 2. 304 not_modified reports skipped / not_modified across check_completed_v1 and check reports.
			$exhausted_adapter->list_response                    = array(
				'candidates'       => array(),
				'not_modified'     => true,
				'search_exhausted' => false,
			);
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$exhausted_updater->filter_update( false, $package_data, 'package/package.php', array() );
			$not_modified = $GLOBALS['ran_wp_release_updater_test_observations'][1][1];
			self::assertSame( 'skipped', $not_modified['status'] );
			self::assertSame( 'not_modified', $not_modified['reason'] );
			self::assertSame( 'not_modified', $not_modified['fault']['reason'] ?? null );
			$not_modified_report = $this->manual_check( $exhausted_updater );
			self::assertSame( 'skipped', $not_modified_report['status'] );
			self::assertSame( 'not_modified', $not_modified_report['reason'] );

			// 3. F33: list_releases failures preserve underlying cause on check_completed_v1 and preserved causes on status/reports.
			/** @var array<string,array{array<string,mixed>|null,\Throwable|null,string,string,string,array<string,int|bool|null>}> $cases */
			$cases = array(
				'rate limited with timing' => array(
					null,
					new ReleaseFailure(
						'rate_limited',
						3600,
						fault: array(
							'reason'             => 'rate_limited',
							'http_status'        => 429,
							'retry_after'        => 3600,
							'reset_at'           => 1700003600,
							'remaining'          => 0,
							'credential_present' => false,
						)
					),
					'rate_limited',
					'rate_limited',
					'rate_limited',
					array(
						'http_status'        => 429,
						'retry_after'        => 3600,
						'reset_at'           => 1700003600,
						'remaining'          => 0,
						'credential_present' => false,
					),
				),
				'secondary rate limit 403' => array(
					null,
					new ReleaseFailure(
						'rate_limited',
						60,
						fault: array(
							'reason'             => 'rate_limited_secondary',
							'http_status'        => 403,
							'retry_after'        => 60,
							'reset_at'           => null,
							'remaining'          => 50,
							'credential_present' => false,
						)
					),
					'rate_limited',
					'rate_limited_secondary',
					'rate_limited',
					array(
						'http_status'        => 403,
						'retry_after'        => 60,
						'reset_at'           => null,
						'remaining'          => 50,
						'credential_present' => false,
					),
				),
				'untimed rate limit'       => array(
					null,
					new ReleaseFailure(
						'rate_limited',
						null,
						fault: array(
							'reason'             => 'rate_limited',
							'http_status'        => 429,
							'retry_after'        => null,
							'reset_at'           => null,
							'remaining'          => null,
							'credential_present' => false,
						)
					),
					'rate_limited',
					'rate_limited',
					'rate_limited',
					array(
						'http_status'        => 429,
						'retry_after'        => null,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => false,
					),
				),
				'401 bad token'            => array(
					null,
					new ReleaseFailure(
						'repository_access_unavailable',
						null,
						'not_applicable',
						null,
						null,
						null,
						array(),
						array(
							'reason'             => 'http_401',
							'http_status'        => 401,
							'credential_present' => true,
						)
					),
					'repository_access_unavailable',
					'http_401',
					'repository_access_unavailable',
					array(
						'http_status'        => 401,
						'credential_present' => true,
					),
				),
				'404 missing repo'         => array(
					null,
					new ReleaseFailure(
						'repository_access_unavailable',
						null,
						'not_applicable',
						null,
						null,
						null,
						array(),
						array(
							'reason'             => 'http_404',
							'http_status'        => 404,
							'credential_present' => false,
						)
					),
					'repository_access_unavailable',
					'http_404',
					'repository_access_unavailable',
					array(
						'http_status'        => 404,
						'credential_present' => false,
					),
				),
				'credential unavailable'   => array(
					null,
					new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_resolver_failed' ) ),
					'credential_unavailable',
					'credential_resolver_failed',
					'credential_unavailable',
					array(),
				),
				'runtime unavailable'      => array(
					null,
					new ReleaseFailure( 'runtime_unavailable' ),
					'runtime_unavailable',
					'runtime_unavailable',
					'release_list_failed',
					array(),
				),
				'transport timeout'        => array(
					null,
					new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) ),
					'operation_failed',
					'http_timeout',
					'release_list_failed',
					array(),
				),
			);
			foreach ( $cases as $label => list( $list_response, $list_failure, $expected_reason, $expected_fault_reason, $expected_validation_code, $extra_fault_checks ) ) {
				list( $updater, $adapter )                           = $this->subject();
				$adapter->list_response                              = $list_response;
				$adapter->list_failure                               = $list_failure;
				$GLOBALS['ran_wp_release_updater_test_observations'] = array();
				$updater->filter_update( false, $package_data, 'package/package.php', array() );

				self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_observations'], $label );
				$completed = $GLOBALS['ran_wp_release_updater_test_observations'][1];
				self::assertSame(
					array( 'check_id', 'status', 'reason', 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code', 'rejections', 'fault' ),
					array_keys( $completed[1] ),
					$label
				);
				self::assertSame( array(), array_slice( $completed, 2 ), $label );
				self::assertSame( 'failed', $completed[1]['status'], $label );
				self::assertSame( $expected_reason, $completed[1]['reason'], $label );
				self::assertSame( $expected_validation_code, $completed[1]['candidate_validation_code'], $label );
				self::assertSame( $expected_validation_code, $updater->status()['candidate_validation_code'], $label );
				self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_candidate_validation_code( (string) $updater->status()['candidate_validation_code'] ), $label );
				self::assertSame( array(), $completed[1]['rejections'], $label );
				self::assertIsArray( $completed[1]['fault'], $label );
				self::assertSame( $expected_fault_reason, $completed[1]['fault']['reason'], $label );
				foreach ( $extra_fault_checks as $key => $expected_value ) {
					self::assertSame( $expected_value, $completed[1]['fault'][ $key ], $label . '::' . $key );
				}
				$report = $this->manual_check( $updater );
				self::assertSame( $expected_validation_code, $report['reason'], $label );
				self::assertSame( $expected_validation_code, $report['candidate_validation_code'], $label );
			}
		}

		public function test_hostile_details_are_dropped_whole_across_native_wp_error_operation_and_check_v2_surfaces(): void {
			$hostile                   = array(
				'ghp_1234567890abcdefghijklmnopqrstuvwx',
				'Bearer secretTokenValue99',
				'https://user:pass@api.github.com/repos/private/repo?sig=abcdef',
				hash( 'sha256', 'secret-payload' ),
				'/var/www/html/wp-content/plugins/private/main.php',
				'fopen(/var/www/private/package.zip): Failed to open stream: Permission denied (errno=13)',
				'<script>alert("xss")</script>',
			);
			$failure_method            = new \ReflectionMethod( NativePackageUpdater::class, 'failure' );
			list( $updater, $adapter ) = $this->subject();
			foreach ( $hostile as $candidate ) {
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$error = $failure_method->invoke( $updater, 'acquisition_failed', false, $candidate, $candidate, 'acquire' );
				self::assertInstanceOf( \WP_Error::class, $error, $candidate );
				$error_data = $error->get_error_data();
				self::assertIsArray( $error_data, $candidate );
				self::assertSame( 'acquisition_failed', $error_data['reason'] ?? null, $candidate );
				self::assertArrayHasKey( 'detail', $error_data, $candidate );
				self::assertNull( $error_data['detail'], $candidate );
				$op = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
				self::assertSame( 'acquisition_failed', $op['reason'], $candidate );
				self::assertNull( $op['detail'], $candidate );

				$adapter->list_failure                               = new ReleaseFailure(
					'operation_failed',
					fault: array(
						'reason' => 'http_timeout',
						'detail' => $candidate,
					)
				);
				$GLOBALS['ran_wp_release_updater_test_observations'] = array();
				$updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					'package/package.php',
					array()
				);
				$completed = $GLOBALS['ran_wp_release_updater_test_observations'][1][1];
				self::assertIsArray( $completed['fault'], $candidate );
				self::assertSame( 'http_timeout', $completed['fault']['reason'] ?? null, $candidate );
				self::assertArrayHasKey( 'detail', $completed['fault'], $candidate );
				self::assertNull( $completed['fault']['detail'], $candidate );
				self::assert_value_excludes_string(
					array(
						'error_message' => $error->get_error_message(),
						'error_data'    => $error_data,
						'operation'     => $op,
						'check_v1'      => $GLOBALS['ran_wp_release_updater_test_observations'],
						'status'        => $updater->status(),
						'diagnostics'   => $updater->diagnostics(),
					),
					$candidate
				);
			}
		}

		public function test_acquisition_discard_failure_keeps_primary_outcome_and_reports_cleanup_failed(): void {
			$locked_dir = $this->temporary_directory . '/ran-discard-locked-' . bin2hex( random_bytes( 5 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real private directory to force deterministic artifact discard failure.
			self::assertTrue( mkdir( $locked_dir, 0700 ) );
			$this->paths[]  = $locked_dir;
			$locked_adapter = null;
			try {
				// Case 1: Good acquisition whose provider artifact discard() fails keeps the valid owned archive and reports cleanup_failed separately.
				list( $updater, $inner_adapter, $database, $descriptor ) = $this->subject();
				$offer          = $this->offer( $updater );
				$locked_adapter = new class( $inner_adapter, $locked_dir ) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
					/** @var list<string> */
					public array $locked_files = array();
					public function __construct( private ControllableReleaseAdapter $inner, private string $locked_dir ) {}
					/** @param array<string,mixed> $conditional */
					public function list_releases( array $conditional = array() ): array {
						return $this->inner->list_releases( $conditional );
					}
					public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
						return $this->inner->inspect( $release_identity, $expected_tag );
					}
					public function acquire( IdentityDescriptor $descriptor ): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact {
						$artifact = $this->inner->acquire( $descriptor );
						$target   = $this->locked_dir . '/locked-' . bin2hex( random_bytes( 4 ) ) . '.zip';
						$artifact->inspect(
							static function ( string $source ) use ( $target ): void {
								copy( $source, $target );
							}
						);
						$artifact->discard();
						$this->locked_files[] = $target;
						$sha256               = hash_file( 'sha256', $target );
						$identity             = \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::read_stat( $target );
						assert( is_string( $sha256 ) && is_array( $identity ) );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove write bit on parent dir so reading/copying succeeds while unlink() fails.
						chmod( $this->locked_dir, 0500 );
						return new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact( $target, $sha256, $identity );
					}
				};
				( new \ReflectionProperty( $updater, 'adapter' ) )->setValue( $updater, $locked_adapter );

				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$owned_archive = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertIsString( $owned_archive, 'Good acquisition transfers TemporaryArtifact custody without copying.' );
				self::assertFileExists( $owned_archive );
				self::assertNull( $updater->status()['failure_code'] );
				self::assertSame( array(), $updater->diagnostics() );
				// With zero-copy custody, discard() runs at finalization (where locked_dir triggers cleanup_failed while still releasing the lock).
				$updater->finalize_pending_install();
				self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );
				$cleanup_event = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
				self::assertSame( 'cleanup', $cleanup_event['stage'] );
				self::assertSame( 'cleanup_failed', $cleanup_event['failure_code'] );
				self::assertSame( 'cleanup_failed', $cleanup_event['reason'] );
				self::assertNull( $cleanup_event['detail'] );
				self::assert_value_excludes_string( $cleanup_event, $locked_dir );
				self::assertSame( array(), $database->rows() );

				// Case 1c (M1): Exact installs preserve verified outcome when artifact cleanup succeeds on clear_pending().
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable bit before exact-install artifact allocation.
				chmod( $locked_dir, 0700 );
				$exact = ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::class ) )->newInstanceWithoutConstructor();
				( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::class, 'installed_version' ) )->setValue( $exact, '1.0.0' );
				$exact->descriptor      = $descriptor;
				$exact->ready_to_commit = true;
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$acquire_failure = ( new \ReflectionMethod( NativePackageUpdater::class, 'acquire_validated_archive' ) )->invokeArgs( $updater, array( $descriptor, &$exact->archive, $exact ) );
				self::assertNull( $acquire_failure );
				self::assertIsArray( $exact->archive );
				$owned_exact_path = $exact->archive['path'];
				self::assertFalse( $exact->artifact_cleanup_failed );
				// Restore writable bit so clear_pending()'s discard_artifact succeeds while testing prior artifact_cleanup_failed flag.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable bit for exact artifact cleanup check.
				chmod( $locked_dir, 0700 );
				$exact->artifact_cleanup_failed = true;
				$attempt_exact                  = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
				$attempt_exact->arm_exact( $exact );
				( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'native_outcome' ) )->setValue( $attempt_exact, 'verified_success' );
				( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'finalizing' ) )->setValue( $attempt_exact, true );
				( new \ReflectionMethod( NativePackageUpdater::class, 'clear_pending' ) )->invoke( $updater );
				$attempt_exact->disarm_exact();
				( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::class, 'finalizing' ) )->setValue( $attempt_exact, false );
				$exact_report = ( new \ReflectionMethod( NativePackageUpdater::class, 'exact_report' ) )->invoke( $updater, 'update_completed', $exact );
				self::assertSame( 'installed', $exact_report['status'] );
				self::assertSame( 'update_completed', $exact_report['code'] );
				self::assertSame( 'completed', $exact_report['finalization']['commit'] ?? null );
				self::assertSame( 'clean', $exact_report['finalization']['archive_cleanup'] ?? null );
				self::assertFileDoesNotExist( $owned_exact_path );

				// Case 2: Failed acquisition (ReleaseFailure with cleanup_status=failed) preserves the primary failure and emits cleanup_failed separately.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable bit for cleanup.
				chmod( $locked_dir, 0700 );
				list( $fail_updater, $fail_adapter, , $fail_descriptor ) = $this->subject();
				$fail_offer = $this->offer( $fail_updater );
				$fail_adapter->acquire_outcomes[ $fail_descriptor->release_identity() ] = new ReleaseFailure(
					'rate_limited',
					120,
					'failed',
					new \RuntimeException( 'Secret ghp_1234567890abcdefghijklmnopqrstuvwx ' . $locked_dir ),
					fault: array(
						'reason'      => 'rate_limited',
						'http_status' => 429,
						'retry_after' => 120,
					)
				);
				$GLOBALS['ran_wp_release_updater_test_operation_failures']              = array();
				$err = $fail_updater->filter_pre_download( false, $fail_offer['package'], null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $err );
				self::assertSame( 'ran_wp_release_updater_acquisition_failed', $err->get_error_code() );
				self::assertSame( 'rate_limited', $err->get_error_data()['reason'] ?? null );
				self::assertCount( 2, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );
				self::assertSame( 'cleanup', $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1]['stage'] );
				self::assertSame( 'cleanup_failed', $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1]['reason'] );
				self::assertSame( 'acquire', $GLOBALS['ran_wp_release_updater_test_operation_failures'][1][1]['stage'] );
				self::assertSame( 'rate_limited', $GLOBALS['ran_wp_release_updater_test_operation_failures'][1][1]['reason'] );
				$observed_failure_surfaces = array(
					'events'     => $GLOBALS['ran_wp_release_updater_test_operation_failures'],
					'error_msg'  => $err->get_error_message(),
					'error_data' => $err->get_error_data(),
				);
				self::assert_value_excludes_string( $observed_failure_surfaces, 'ghp_1234567890abcdefghijklmnopqrstuvwx' );
				self::assert_value_excludes_string( $observed_failure_surfaces, $locked_dir );
			} finally {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable directory mode before teardown.
				@chmod( $locked_dir, 0700 );
				foreach ( null !== $locked_adapter ? $locked_adapter->locked_files : array() as $path ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown.
					@unlink( $path );
				}
			}
		}

		public function test_archive_cleanup_and_lease_release_failures_emit_screened_cleanup_observations(): void {
			// Case 1: Archive unlink failure (read-only parent dir) completes cleanup, releases the lock, emits cleanup_failed, and propagates throwing listeners.
			list( $dir_updater, , $dir_db ) = $this->subject();
			$prepared                       = $this->prepare_install( $dir_updater, unlink_archive: false );
			$archive_path                   = $prepared['archive'];
			$archive_dir                    = dirname( $archive_path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove write bit on temp parent dir so TemporaryArtifact::discard() fails deterministically.
			chmod( $archive_dir, 0500 );
			try {
				$GLOBALS['ran_wp_release_updater_test_operation_failures']       = array();
				$GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] = true;
				$propagated = null;
				try {
					$dir_updater->finalize_pending_install();
				} catch ( \RuntimeException $caught ) {
					$propagated = $caught;
				}
				self::assertInstanceOf( \RuntimeException::class, $propagated );
				self::assertSame( 'Operation failure observer failed.', $propagated->getMessage() );
				self::assertSame( 'uncertain', $this->retained_outcome( $dir_updater )['outcome'] );
				self::assertSame( array( 'outcome_uncertain' ), $dir_updater->diagnostics() );
				self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );
				$dir_event = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
				self::assertSame( 'cleanup', $dir_event['stage'] );
				self::assertSame( 'cleanup_failed', $dir_event['failure_code'] );
				self::assertSame( 'cleanup_failed', $dir_event['reason'] );
				self::assertNull( $dir_event['detail'] );
				self::assert_value_excludes_string( $dir_event, $archive_dir );
				self::assertSame( array(), $dir_db->rows() );
			} finally {
				$GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] = false;
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode before teardown.
				@chmod( $archive_dir, 0700 );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture archive.
				@unlink( $archive_path );
			}

			// Liveness-lost pre-download refusal preserves an incoming WP_Error unchanged when fail-closed.
			foreach ( array( 'guard_false', 'native_beginning', 'native_owner' ) as $mode ) {
				list( $liveness_updater ) = $this->subject(
					operation_guard: static fn (): bool => 'guard_false' !== $mode
				);
				$liveness_attempt         = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $liveness_updater );
				if ( 'native_beginning' === $mode ) {
					$liveness_attempt->enter_native_mutation();
				} elseif ( 'native_owner' === $mode ) {
					$liveness_attempt->bind_native_owner( 'owner-1' );
				}
				$incoming = new \WP_Error( 'earlier_filter_error', 'Earlier filter refused.' );
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				$returned = $liveness_updater->filter_pre_download( $incoming, 'ran-wp-release-updater:v1:token', null, $this->extra() );
				self::assertSame( $incoming, $returned, $mode );
				self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_operation_failures'], $mode );
				self::assertSame( array(), $liveness_updater->diagnostics(), $mode );

				$refused = $liveness_updater->filter_pre_download( false, 'ran-wp-release-updater:v1:token', null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $refused, $mode );
				self::assertSame( 'ran_wp_release_updater_runtime_liveness_lost', $refused->get_error_code(), $mode );
			}

			// Case 2: Standalone auto_updater.lock release failure surfaces lease_release_failed without leaking DB/OS error text.
			list( $lease_updater, , $lease_db ) = $this->subject();
			$this->prepare_install( $lease_updater );
			$lease_db->mutate_on_next_write(
				WordPressUpdaterLock::OPTION_NAME,
				static function ( FakeOptionDatabase $db ): void {
					$db->last_error = 'MySQL error 1205 on /var/lib/mysql/wp_options with ghp_1234567890abcdefghijklmnopqrstuvwx';
				}
			);
			$lease_db->fail_next_write( WordPressUpdaterLock::OPTION_NAME );
			$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
			$lease_updater->finalize_pending_install();
			self::assertSame( 'uncertain', $this->retained_outcome( $lease_updater )['outcome'] );
			self::assertSame( array( 'outcome_uncertain' ), $lease_updater->diagnostics() );
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $lease_db->rows() );
			self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_operation_failures'] );
			$lease_event = $GLOBALS['ran_wp_release_updater_test_operation_failures'][0][1];
			self::assertSame( 'cleanup', $lease_event['stage'] );
			self::assertSame( 'lease_release_failed', $lease_event['failure_code'] );
			self::assertSame( 'lease_release_failed', $lease_event['reason'] );
			self::assertNull( $lease_event['detail'] );
			self::assert_value_excludes_string( $lease_event, 'MySQL' );
			self::assert_value_excludes_string( $lease_event, 'ghp_1234567890abcdefghijklmnopqrstuvwx' );
			self::assert_value_excludes_string( $lease_event, '/var/lib/mysql' );
		}

		/** @return array<string,array{bool,string}> */
		public static function mid_bulk_unzip_failure_stages(): array {
			return array(
				'before pre_unzip_file (mkdir_failed_ziparchive)' => array( false, 'archive_admitted' ),
				'after pre_unzip_file (copy_failed_ziparchive)'   => array( true, 'extraction_admitted' ),
			);
		}

		#[\PHPUnit\Framework\Attributes\DataProvider( 'mid_bulk_unzip_failure_stages' )]
		public function test_mid_bulk_unobserved_unzip_failure_settles_shared_lock_for_subsequent_targets( bool $extraction_observed, string $expected_step ): void {
			$database = new FakeOptionDatabase( 100 );
			list( $first_updater, $first_extra, $first_offer )    = $this->bulk_plugin_subject( $database, 'alpha' );
			list( $second_updater, $second_extra, $second_offer ) = $this->bulk_plugin_subject( $database, 'beta' );
			list( $third_updater, $third_extra, $third_offer )    = $this->bulk_plugin_subject( $database, 'gamma' );

			$dispatch_options = static function ( array $extra ) use ( $first_updater, $second_updater, $third_updater ): void {
				$options = array(
					'is_multi'   => true,
					'hook_extra' => $extra,
				);
				$first_updater->capture_package_options( $options );
				$second_updater->capture_package_options( $options );
				$third_updater->capture_package_options( $options );
			};

			// Item 1 completes normally and settles the shared bulk lock.
			$dispatch_options( $first_extra );
			$first_archive = $first_updater->filter_pre_download( false, $first_offer['package'], null, $first_extra );
			self::assertIsString( $first_archive );
			self::assertNull( $first_updater->filter_pre_unzip_file( null, $first_archive, '/tmp', array(), 0.0 ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate Core consuming the extracted archive.
			@unlink( $first_archive );
			$first_stage = $this->staged_for_slug( 'alpha' );
			self::assertSame( $first_stage, $first_updater->filter_source_selection( $first_stage, '/tmp', null, $first_extra ) );
			self::assertTrue( $first_updater->filter_pre_install( true, $first_extra ) );
			$first_dest = $this->install_staged_for_slug( $first_stage, 'alpha' );
			$first_updater->capture_install_package_result( array( 'destination' => $first_dest ), $first_extra );

			// Item 2 acquires the shared bulk lock, then hits an unobserved unzip_file() failure (no source_selection or install_package_result).
			$dispatch_options( $second_extra );
			$second_archive = $second_updater->filter_pre_download( false, $second_offer['package'], null, $second_extra );
			self::assertIsString( $second_archive );
			$second_dir = dirname( $second_archive );
			if ( $extraction_observed ) {
				self::assertNull( $second_updater->filter_pre_unzip_file( null, $second_archive, '/tmp', array(), 0.0 ) );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Core unpack_package() deletes the downloaded archive before returning WP_Error.
			@unlink( $second_archive );

			// Item 3 begins in the same bulk run: Item 2 must settle/fail closed and release its bulk slot so Item 3 proceeds without binding_fence_lost.
			$dispatch_options( $third_extra );
			self::assertFileDoesNotExist( $second_archive );
			$second_outcome = $this->retained_outcome( $second_updater );
			self::assertSame( 'uncertain', $second_outcome['outcome'] );
			self::assertSame( 'release_updater', $second_outcome['source'] );
			self::assertNull( $second_outcome['wordpress_code'] );
			self::assertSame( $expected_step, $second_outcome['last_observed_step'] );
			self::assertContains( 'outcome_uncertain', $second_updater->diagnostics() );

			$third_archive = $third_updater->filter_pre_download( false, $third_offer['package'], null, $third_extra );
			self::assertIsString( $third_archive, 'Subsequent bulk target must not hit binding_fence_lost after mid-bulk unzip_file failure.' );
			self::assertNull( $third_updater->filter_pre_unzip_file( null, $third_archive, '/tmp', array(), 0.0 ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate Core consuming the extracted archive.
			@unlink( $third_archive );
			$third_stage = $this->staged_for_slug( 'gamma' );
			self::assertSame( $third_stage, $third_updater->filter_source_selection( $third_stage, '/tmp', null, $third_extra ) );
			self::assertTrue( $third_updater->filter_pre_install( true, $third_extra ) );
			$third_dest = $this->install_staged_for_slug( $third_stage, 'gamma' );
			$third_updater->capture_install_package_result( array( 'destination' => $third_dest ), $third_extra );

			// Shutdown finalizes Item 1 and Item 3 as verified_success and clears the shared DB lock cleanly.
			$first_updater->finalize_pending_install();
			$second_updater->finalize_pending_install();
			$third_updater->finalize_pending_install();
			self::assertSame( 'verified_success', $this->retained_outcome( $first_updater )['outcome'] );
			self::assertSame( 'uncertain', $this->retained_outcome( $second_updater )['outcome'] );
			self::assertSame( 'verified_success', $this->retained_outcome( $third_updater )['outcome'] );
			self::assertSame( array(), $database->rows() );

			// Also prove the last-item-in-bulk unobserved unzip_file() failure settles cleanly on bulk upgrader_process_complete.
			$last_db                                        = new FakeOptionDatabase( 100 );
			list( $last_updater, $last_extra, $last_offer ) = $this->bulk_plugin_subject( $last_db, 'delta' );
			$last_updater->capture_package_options(
				array(
					'is_multi'   => true,
					'hook_extra' => $last_extra,
				)
			);
			$last_archive = $last_updater->filter_pre_download( false, $last_offer['package'], null, $last_extra );
			self::assertIsString( $last_archive );
			if ( $extraction_observed ) {
				self::assertNull( $last_updater->filter_pre_unzip_file( null, $last_archive, '/tmp', array(), 0.0 ) );
			}
			$last_updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( 'delta/delta.php' ),
				)
			);
			self::assertSame( 'uncertain', $this->retained_outcome( $last_updater )['outcome'] );
			self::assertSame( $expected_step, $this->retained_outcome( $last_updater )['last_observed_step'] );
			self::assertSame( array(), $last_db->rows() );
		}

		public function test_bulk_settlement_does_not_release_shared_lock_after_staging_verified(): void {
			$database = new FakeOptionDatabase( 100 );
			list( $first_updater, $first_extra, $first_offer )    = $this->bulk_plugin_subject( $database, 'alpha' );
			list( $second_updater, $second_extra, $second_offer ) = $this->bulk_plugin_subject( $database, 'beta' );

			$first_updater->capture_package_options(
				array(
					'is_multi'   => true,
					'hook_extra' => $first_extra,
				)
			);
			$first_archive = $first_updater->filter_pre_download( false, $first_offer['package'], null, $first_extra );
			self::assertIsString( $first_archive );
			self::assertNull( $first_updater->filter_pre_unzip_file( null, $first_archive, '/tmp', array(), 0.0 ) );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate Core consuming the extracted archive.
			@unlink( $first_archive );
			$first_stage = $this->staged_for_slug( 'alpha' );
			self::assertSame( $first_stage, $first_updater->filter_source_selection( $first_stage, '/tmp', null, $first_extra ) );

			// Subsequent bulk hooks must NOT prematurely settle or release the shared lock while staging_verified() is active.
			$next_options = array(
				'is_multi'   => true,
				'hook_extra' => $second_extra,
			);
			$first_updater->capture_package_options( $next_options );
			$second_updater->capture_package_options( $next_options );
			$first_updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( 'alpha/alpha.php' ),
				)
			);
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $database->rows() );
			self::assertNull( $first_updater->status()['last_native_outcome'] );
			$blocked = $second_updater->filter_pre_download( false, $second_offer['package'], null, $second_extra );
			self::assertInstanceOf( \WP_Error::class, $blocked );
			self::assertSame( 'ran_wp_release_updater_binding_fence_lost', $blocked->get_error_code() );

			$first_updater->finalize_pending_install();
			self::assertSame( array(), $database->rows() );
		}

		public function test_throwing_operation_failed_observer_cleans_up_core_install_error_immediately(): void {
			list( $updater, , $database ) = $this->subject();
			$offer                        = $this->offer( $updater );
			$extra                        = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'package/package.php',
			);
			$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $extra );
			self::assertIsString( $archive );
			self::assertFileExists( $archive );
			self::assertArrayHasKey( WordPressUpdaterLock::OPTION_NAME, $database->rows() );

			$GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] = true;
			try {
				$updater->capture_install_package_result( new \WP_Error( 'mkdir_failed', 'Could not create directory.' ), $extra );
				self::fail( 'Expected throwing operation_failed_v1 observer to propagate.' );
			} catch ( \RuntimeException $caught ) {
				self::assertSame( 'Operation failure observer failed.', $caught->getMessage() );
			} finally {
				$GLOBALS['ran_wp_release_updater_test_operation_failure_throws'] = false;
			}
			self::assertFileDoesNotExist( $archive );
			self::assertSame( array(), $database->rows() );
		}

		public function test_confirmation_changed_refusal_records_runtime_package_identity_invalid_diagnostic_and_outcome(): void {
			list( $updater, , $database ) = $this->subject();
			$offer                        = $this->offer( $updater );
			$extra                        = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'package/package.php',
			);
			$archive                      = $updater->filter_pre_download( false, $offer['package'], null, $extra );
			self::assertIsString( $archive );
			$fail_pending = new \ReflectionMethod( NativePackageUpdater::class, 'fail_pending' );
			$result       = $fail_pending->invoke( $updater, 'confirmation_changed', true );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_wp_release_updater_confirmation_changed', $result->get_error_code() );
			self::assertSame( 'runtime_package_identity_invalid', $updater->status()['last_native_outcome']['outcome'] ?? null );
			self::assertContains( 'runtime_package_identity_invalid', $updater->diagnostics() );
			self::assertNotContains( 'outcome_uncertain', $updater->diagnostics() );
			self::assertSame( array(), $database->rows() );
		}

		public function test_rejected_refresh_with_absent_transient_and_no_etag_persists_last_check_summary(): void {
			$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
			$projection = new \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection( 'package/package.php', 'https://updates.example.test/owner/package' );
			$projection->stage_check_outcome(
				'plugin',
				array(
					'status'                    => 'rejected',
					'reason'                    => 'candidate_rejected',
					'installed_version'         => '1.0.0',
					'offered_version'           => null,
					'candidate_validation_code' => 'candidate_inspection_failed',
				),
				'candidate_rejected'
			);
			self::assertTrue( $projection->evict_target_offer( '1.0.0', 'plugin' ) );
			$persisted = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( 'plugin', 'package/package.php' );
			self::assertIsArray( $persisted );
			self::assertSame( 'candidate_inspection_failed', $persisted['candidate_validation_code'] );
			self::assertNull( $persisted['failure_code'] );

			// Failed write with a stale prior entry must report false rather than mistaking the old summary for the new rejection.
			$projection->stage_check_outcome(
				'plugin',
				array(
					'status'                    => 'rejected',
					'reason'                    => 'candidate_rejected',
					'installed_version'         => '1.0.0',
					'offered_version'           => null,
					'candidate_validation_code' => 'candidate_admission_rejected',
				),
				'candidate_rejected'
			);
			$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'fail';
			try {
				self::assertFalse( $projection->evict_target_offer( '1.0.0', 'plugin' ) );
			} finally {
				$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'write';
			}

			// Routine up-to-date check (candidate_not_newer) with no transient must not fabricate an empty update transient.
			$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
			$projection->stage_check_outcome(
				'plugin',
				array(
					'status'                    => 'succeeded',
					'reason'                    => 'no_newer_candidate',
					'installed_version'         => '1.0.0',
					'offered_version'           => null,
					'candidate_validation_code' => 'candidate_not_newer',
				),
				'no_newer_candidate'
			);
			self::assertTrue( $projection->evict_target_offer( '1.0.0', 'plugin' ) );
			self::assertArrayNotHasKey( 'update_plugins', $GLOBALS['ran_wp_release_updater_test_site_transients'] );
		}

		private static function assert_value_excludes_string( mixed $value, string $needle ): void {
			if ( is_string( $value ) ) {
				self::assertStringNotContainsString( $needle, $value );
				return;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					if ( is_string( $key ) ) {
						self::assertStringNotContainsString( $needle, $key );
					}
					self::assert_value_excludes_string( $item, $needle );
				}
				return;
			}
			if ( is_object( $value ) ) {
				foreach ( get_object_vars( $value ) as $key => $item ) {
					self::assertStringNotContainsString( $needle, $key );
					self::assert_value_excludes_string( $item, $needle );
				}
			}
		}

		/** @return array{NativePackageUpdater,array<string,string>,array<string,mixed>} */
		private function bulk_plugin_subject( FakeOptionDatabase $database, string $slug ): array {
			$identity     = $slug . '/' . $slug . '.php';
			$uri          = 'https://updates.example.test/owner/' . $slug;
			$archive_path = tempnam( $this->temporary_directory, 'ran-bulk-' . $slug . '-' );
			self::assertIsString( $archive_path );
			$this->paths[] = $archive_path;
			$archive       = new \ZipArchive();
			self::assertTrue( $archive->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			$archive->addFromString( $identity, "<?php\n/*\nPlugin Name: Package {$slug}\nVersion: 2.0.0\nUpdate URI: {$uri}\n*/" );
			$archive->close();

			$facts = $this->descriptor( $archive_path )->to_array();
			unset( $facts['fingerprint'] );
			$descriptor                           = IdentityDescriptor::create(
				array_merge(
					$facts,
					array(
						'artifact_identity'          => 'asset:' . $slug,
						'canonical_update_uri'       => $uri,
						'commit_identity'            => 'commit:' . $slug,
						'installed_package_identity' => $identity,
						'release_identity'           => 'release:' . $slug,
						'repository_identity'        => 'repo:' . $slug,
						'repository_locator'         => 'owner/' . $slug,
					)
				)
			);
			$config                               = $this->config( 'manual' );
			$config['installed_directory']        = $this->temporary_directory . '/' . $slug;
			$config['installed_package_identity'] = $identity;
			$config['update_uri']                 = $uri;
			$config['headers']['Name']            = 'Package ' . $slug;
			$config['headers']['PluginURI']       = $uri;
			$config['headers']['UpdateURI']       = $uri;
			$binding                              = array_merge(
				$this->binding( 'manual' ),
				array(
					'canonical_repository_locator' => 'owner/' . $slug,
					'canonical_update_uri'         => $uri,
					'installed_package_identity'   => $identity,
					'stable_repository_identity'   => 'repo:' . $slug,
				)
			);
			$policy                               = array_merge(
				$this->policy(),
				array(
					'archive_root'               => $slug,
					'canonical_update_uri'       => $uri,
					'header_file'                => $slug . '.php',
					'installed_package_identity' => $identity,
					'metadata_name'              => 'Package ' . $slug,
					'repository_identity'        => 'repo:' . $slug,
					'repository_locator'         => 'owner/' . $slug,
				)
			);
			$adapter                              = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$updater                              = NativePackageUpdater::from_configuration( $config, $binding, $adapter, $database, $policy );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );
			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $uri,
				),
				$identity,
				array()
			);
			self::assertIsArray( $offer );
			return array( $updater, array( 'plugin' => $identity ), $offer );
		}

		private function staged_for_slug( string $slug ): string {
			$uri         = 'https://updates.example.test/owner/' . $slug;
			$parent_path = $this->temporary_directory . '/ran-bulk-stage-' . $slug . '-' . bin2hex( random_bytes( 4 ) );
			$staged_path = $parent_path . '/' . $slug;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real staging directory for bulk fixture.
			mkdir( $staged_path, 0700, true );
			$this->paths[] = $staged_path;
			$this->paths[] = $parent_path;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write staged plugin header bytes.
			file_put_contents( $staged_path . '/' . $slug . '.php', "<?php\n/*\nPlugin Name: Package {$slug}\nVersion: 2.0.0\nUpdate URI: {$uri}\n*/" );
			return $staged_path;
		}

		private function install_staged_for_slug( string $stage, string $slug ): string {
			$destination = $this->temporary_directory . '/' . $slug;
			if ( ! is_dir( $destination ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create installed target directory for bulk fixture.
				self::assertTrue( mkdir( $destination, 0700 ) );
				$this->paths[] = $destination;
			}
			self::assertTrue( copy( $stage . '/' . $slug . '.php', $destination . '/' . $slug . '.php' ) );
			return $destination;
		}

		/** @return array<string,mixed> */
		private function retained_outcome( NativePackageUpdater $updater ): array {
			$record = $updater->status()['last_native_outcome'];
			self::assertIsArray( $record );
			self::assertSame( array( 'outcome', 'source', 'wordpress_code', 'release_identity', 'version', 'last_observed_step', 'recorded_at' ), array_keys( $record ) );
			return $record;
		}
		/** @return array{NativePackageUpdater,ControllableReleaseAdapter,FakeOptionDatabase,IdentityDescriptor,array<string,mixed>} */
		private function subject( string $mode = 'manual', ?FakeOptionDatabase $database = null, string $channel = 'stable', bool $prerelease = false, ?SelectedRuntimeState $selected_runtime_state = null, bool $native_discovery_reuse = false, ?PackageIdentityValidator $validator = null, ?callable $operation_guard = null, ?callable $native_mutation_begin = null, ?callable $native_mutation_complete = null, ?callable $descriptor_admission = null, string $installed_version = '1.0.0' ): array {
			$archive_path = $this->archive();
			$descriptor   = $this->descriptor( $archive_path, $channel, $prerelease );
			$binding      = $this->binding( $mode, $channel );
			$adapter      = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$database   ??= new FakeOptionDatabase( 100 );
			$updater      = NativePackageUpdater::from_configuration( $this->config( $mode, $installed_version ), $binding, $adapter, $database, $this->policy(), $validator, $selected_runtime_state, $native_discovery_reuse, $operation_guard, $native_mutation_begin, $native_mutation_complete, $descriptor_admission );
			self::assertInstanceOf( NativePackageUpdater::class, $updater );
			return array( $updater, $adapter, $database, $descriptor, $binding );
		}
		/** @return array<string,mixed> */
		private function offer( NativePackageUpdater $updater ): array {
			$offer = $updater->filter_update(
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			self::assertIsArray( $offer );
			return $offer;
		}
		/** @return array{archive:string,stage:string,destination:string} */
		private function prepare_install( NativePackageUpdater $updater, ?string $package = null, string $reported_route = 'registered', bool $unlink_archive = true ): array {
			$package     ??= $this->offer( $updater )['package'];
			$owned_archive = $updater->filter_pre_download( false, $package, null, $this->extra() );
			self::assertIsString( $owned_archive );
			self::assertNull( $updater->filter_pre_unzip_file( null, $owned_archive, '/tmp', array(), 0.0 ) );
			if ( $unlink_archive ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate Core consuming the acquired archive; it may already be absent after extraction. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
				@unlink( $owned_archive );
			}
			self::assertTrue( $updater->filter_pre_install( true, $this->extra() ) );
			$staged_package = $this->staged();
			self::assertSame( $staged_package, $updater->filter_source_selection( $staged_package, '/tmp', null, $this->extra() ) );
			$destination = $this->reported_destination( $this->install_staged( $staged_package ), $reported_route );
			$updater->capture_install_package_result( array( 'destination' => $destination ), $this->extra() );
			$updater->observe_completion(
				null,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'plugins' => array( 'package/package.php' ),
				)
			);
			return array(
				'archive'     => $owned_archive,
				'stage'       => $staged_package,
				'destination' => $destination,
			);
		}
		private function complete( NativePackageUpdater $updater, ?string $package = null ): void {
			$this->prepare_install( $updater, $package );
			$updater->finalize_pending_install();
			self::assertContains( 'update_completed', $updater->diagnostics() );
			self::assertNull( $updater->status()['failure_code'] );
		}
		/** @return array<string,string> */
		private function extra(): array {
			return array( 'plugin' => 'package/package.php' );
		}
		private function archive(): string {
			$archive_path = tempnam( $this->temporary_directory, 'ran-native-' );
			self::assertIsString( $archive_path );
			$this->paths[] = $archive_path;
			$archive       = new \ZipArchive();
			self::assertTrue( $archive->open( $archive_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			$archive->addFromString( 'package/package.php', "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: {$this->uri()}\n*/" );
			$archive->close();
			return $archive_path;
		}
		private function staged( string $header = 'package.php', ?string $contents = null ): string {
			$parent_path = $this->temporary_directory . '/ran-native-stage-' . bin2hex( random_bytes( 5 ) );
			$staged_path = $parent_path . '/package';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
			mkdir( $staged_path, 0700, true );
			$this->paths[] = $staged_path;
			$this->paths[] = $parent_path;
			$contents    ??= "<?php\n/*\nPlugin Name: Package\nVersion: 2.0.0\nUpdate URI: {$this->uri()}\n*/";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $staged_path . '/' . $header, $contents );
			return $staged_path;
		}
		private function installed_directory(): string {
			return $this->temporary_directory . '/package';
		}
		/** Model the destination Core reports: the registered path, a symlinked root, an alternate same-slug directory, or a linked leaf. */
		private function reported_destination( string $installed, string $route, string $header = 'package.php' ): string {
			if ( 'registered' === $route ) {
				return $installed;
			}
			$root = $this->temporary_directory . '/reported-' . bin2hex( random_bytes( 5 ) );
			if ( 'symlinked_root' === $route ) {
				self::assertTrue( symlink( dirname( $installed ), $root ) );
				$this->links[] = $root;
				return $root . '/' . basename( $installed );
			}
			$destination = $root . '/' . basename( $installed );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
			self::assertTrue( mkdir( $root, 0700 ) );
			if ( 'symlinked_leaf' === $route ) {
				self::assertTrue( symlink( $installed, $destination ) );
				$this->links[] = $destination;
			} else {
				self::assertSame( 'alternate_directory', $route );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
				self::assertTrue( mkdir( $destination, 0700 ) );
				self::assertTrue( copy( $installed . '/' . $header, $destination . '/' . $header ) );
				$this->paths[] = $destination;
			}
			$this->paths[] = $root;
			return $destination;
		}
		private function install_staged( string $stage, string $header = 'package.php' ): string {
			$destination = $this->installed_directory();
			if ( is_dir( $destination ) ) {
				$backup = $this->temporary_directory . '/backup-' . bin2hex( random_bytes( 5 ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Model Core moving the old installed directory out of the way, including any hidden marker.
				self::assertTrue( rename( $destination, $backup ) );
				$this->paths[] = $backup . '/.git';
				$this->paths[] = $backup;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the actual registered destination for installed-manifest verification.
			self::assertTrue( mkdir( $destination, 0700 ) );
			$this->paths[] = $destination;
			self::assertTrue( copy( $stage . '/' . $header, $destination . '/' . $header ) );
			return $destination;
		}
		/** @return array<string,mixed> */
		private function config( string $mode, string $installed_version = '1.0.0' ): array {
			return array(
				'installed_directory'        => $this->installed_directory(),
				'headers'                    => array(
					'Author'      => 'A',
					'Description' => 'D',
					'Name'        => 'Package',
					'PluginURI'   => $this->uri(),
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.8',
					'UpdateURI'   => $this->uri(),
					'Version'     => $installed_version,
				),
				'installed_package_identity' => 'package/package.php',
				'policy'                     => $mode,
				'target_type'                => 'plugin',
				'update_uri'                 => $this->uri(),
			);
		}
		/** @return array<string,int|string> */
		private function policy(): array {
			return array(
				'archive_root'               => 'package',
				'canonical_update_uri'       => $this->uri(),
				'header_file'                => 'package.php',
				'installed_package_identity' => 'package/package.php',
				'maximum_artifact_bytes'     => 52428800,
				'metadata_name'              => 'Package',
				'php_runtime_version'        => '8.2',
				'provider_code'              => 'neutral',
				'repository_identity'        => 'repo:1',
				'repository_locator'         => 'owner/package',
				'target_type'                => 'plugin',
				'theme_template'             => '',
				'wordpress_runtime_version'  => '6.8',
			);
		}
		/** @return array<string,mixed> */
		private function binding( string $mode, string $channel = 'stable' ): array {
			return array(
				'canonical_repository_locator' => 'owner/package',
				'canonical_update_uri'         => $this->uri(),
				'installed_package_identity'   => 'package/package.php',
				'maximum_artifact_bytes'       => 52428800,
				'network_id'                   => 1,
				'php_runtime_version'          => '8.2',
				'provider_code'                => 'neutral',
				'release_channel'              => $channel,
				'stable_repository_identity'   => 'repo:1',
				'target_type'                  => 'plugin',
				'theme_template'               => '',
				'update_policy'                => $mode,
				'wordpress_runtime_version'    => '6.8',
			);
		}
		private function descriptor( string $archive_path, string $channel = 'stable', bool $prerelease = false ): IdentityDescriptor {
			return IdentityDescriptor::create(
				array(
					'artifact_filename'          => 'package.zip',
					'artifact_identity'          => 'asset:2',
					'artifact_sha256'            => hash_file( 'sha256', $archive_path ),
					'artifact_size'              => filesize( $archive_path ),
					'assurance_facts'            => array(
						'exact_artifact_identity'       => true,
						'exact_commit_identity'         => true,
						'exact_reacquisition_supported' => true,
						'exact_release_identity'        => true,
						'provenance_verified'           => true,
						'publication_immutable'         => true,
						'repository_identity_stable'    => true,
						'trusted_digest_source'         => true,
					),
					'canonical_update_uri'       => $this->uri(),
					'channel'                    => $channel,
					'commit_identity'            => 'commit:2',
					'installed_package_identity' => 'package/package.php',
					'prerelease'                 => $prerelease,
					'provider_code'              => 'neutral',
					'release_identity'           => 'release:2',
					'repository_identity'        => 'repo:1',
					'repository_locator'         => 'owner/package',
					'tag'                        => 'v2.0.0',
					'target_type'                => 'plugin',
					'version'                    => '2.0.0',
				)
			);
		}
		/** @return array{release_identity:string,tag:string,version:string} */
		private function candidate( IdentityDescriptor $descriptor ): array {
			$facts = $descriptor->to_array();
			return array(
				'release_identity' => $facts['release_identity'],
				'tag'              => $facts['tag'],
				'version'          => $facts['version'],
			);
		}
		private function with_release_identity( IdentityDescriptor $descriptor, string $release_identity, string $tag, ?string $version = null ): IdentityDescriptor {
			$facts = $descriptor->to_array();
			unset( $facts['fingerprint'] );
			$facts['release_identity'] = $release_identity;
			$facts['tag']              = $tag;
			if ( null !== $version ) {
				$facts['version'] = $version;
			}
			return IdentityDescriptor::create( $facts );
		}
		/** @param array<string,mixed> $binding */
		private function token( IdentityDescriptor $descriptor, array $binding ): string {
			$normalized = NativePackageUpdater::normalize_target_binding( $binding );
			self::assertIsArray( $normalized );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			$binding_hash = hash( 'sha256', json_encode( $normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			$value        = array(
				'binding_hash' => $binding_hash,
				'descriptor'   => $descriptor->to_array(),
				'schema'       => 1,
			);
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode/decode the existing opaque operation-token format for contract and malformed-token tests. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			return 'ran-wp-release-updater:v1:' . rtrim( strtr( base64_encode( json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ), '=' );
		}
		public function test_refresh_download_binding_accepts_deferred_commit_identity_upgrade_and_rejects_other_drift(): void {
			list( $updater, $adapter, , $full ) = $this->subject();
			$deferred_facts                     = $full->to_array();
			unset( $deferred_facts['fingerprint'] );
			$deferred_facts['commit_identity']                          = null;
			$deferred_facts['assurance_facts']['exact_commit_identity'] = false;
			$deferred                    = IdentityDescriptor::create( $deferred_facts );
			$adapter->inspect_descriptor = $deferred;

			$offer = $this->offer( $updater );
			self::assertSame( '2.0.0', $offer['version'] );

			// Install-time fresh inspection upgrades commit_identity null -> 40-hex while keeping every other fact identical.
			$adapter->inspect_descriptor = $full;
			$archive                     = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
			self::assertIsString( $archive );
			self::assertSame( array( 1, 2, 1 ), array( $adapter->list_calls, $adapter->inspect_calls, $adapter->acquire_calls ) );
			$updater->refresh();
			self::assertFileDoesNotExist( $archive );

			// Any additional field change alongside the commit upgrade still fails closed as release_changed.
			$adapter->inspect_descriptor = $deferred;
			$offer_two                   = $this->offer( $updater );
			$drifted_facts               = $full->to_array();
			unset( $drifted_facts['fingerprint'] );
			$drifted_facts['artifact_identity'] = 'asset:999';
			$adapter->inspect_descriptor        = IdentityDescriptor::create( $drifted_facts );
			$rejected                           = $updater->filter_pre_download( false, $offer_two['package'], null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $rejected );
			self::assertContains( 'release_changed', $updater->diagnostics() );
		}

		public function test_direct_symlinked_target_directory_and_core_lock_reasons_propagate(): void {
			// 1. Direct symlinked plugin and theme target directories fail closed with target_is_working_copy / target_is_symlink.
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$real_target = $this->temporary_directory . '/symlink-real-' . $type;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real backing directory for direct symlink refusal test.
				self::assertTrue( mkdir( $real_target, 0700, true ) );
				$this->paths[] = $real_target;
				$link_target   = $this->temporary_directory . '/symlink-link-' . $type;
				self::assertTrue( symlink( $real_target, $link_target ) );
				$this->links[] = $link_target;

				$identity     = 'theme' === $type ? 'package' : 'package/package.php';
				$archive_path = $this->archive();
				$facts        = $this->descriptor( $archive_path )->to_array();
				unset( $facts['fingerprint'] );
				$facts['target_type']                  = $type;
				$facts['installed_package_identity']   = $identity;
				$descriptor                            = IdentityDescriptor::create( $facts );
				$binding                               = $this->binding( 'manual' );
				$binding['target_type']                = $type;
				$binding['installed_package_identity'] = $identity;
				$config                                = $this->config( 'manual' );
				$config['target_type']                 = $type;
				$config['installed_package_identity']  = $identity;
				$config['installed_directory']         = $link_target;
				$policy                                = $this->policy();
				$policy['target_type']                 = $type;
				$policy['installed_package_identity']  = $identity;
				$policy['header_file']                 = 'theme' === $type ? 'style.css' : 'package.php';
				$adapter                               = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
				$updater                               = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase( 100 ), $policy );
				self::assertInstanceOf( NativePackageUpdater::class, $updater, $type );

				$offer = $updater->filter_update(
					false,
					array(
						'Version'   => '1.0.0',
						'UpdateURI' => $this->uri(),
					),
					$identity,
					array()
				);
				self::assertIsArray( $offer, $type );
				$extra  = 'theme' === $type
					? array(
						'theme'  => 'package',
						'type'   => 'theme',
						'action' => 'update',
					)
					: $this->extra();
				$result = $updater->filter_pre_download( false, $offer['package'], null, $extra );
				self::assertInstanceOf( \WP_Error::class, $result, $type );
				self::assertSame( 'ran_wp_release_updater_target_is_working_copy', $result->code, $type );
				self::assertSame( 'target_is_symlink', $updater->last_failure_reason(), $type );
				self::assertSame( 'target_is_symlink', $result->data['reason'] ?? null, $type );
			}

			// 2. Active and malformed core_updater.lock propagate distinct core_lock_held / core_lock_invalid reasons to WP_Error, updater, and operation_failed_v1.
			foreach ( array(
				'core_lock_held'    => (string) time(),
				'core_lock_invalid' => 'corrupted-core-lock',
			) as $expected_reason => $lock_value ) {
				$GLOBALS['ran_wp_release_updater_test_operation_failures'] = array();
				list( $updater, , $database )                              = $this->subject();
				$offer = $this->offer( $updater );
				$database->seed_option( WordPressUpdaterLock::CORE_OPTION_NAME, $lock_value, 'off' );
				$result = $updater->filter_pre_download( false, $offer['package'], null, $this->extra() );
				self::assertInstanceOf( \WP_Error::class, $result, $expected_reason );
				self::assertSame( 'ran_wp_release_updater_binding_fence_lost', $result->code, $expected_reason );
				self::assertSame( $expected_reason, $updater->last_failure_reason(), $expected_reason );
				self::assertSame( $expected_reason, $result->data['reason'] ?? null, $expected_reason );
				$events = $GLOBALS['ran_wp_release_updater_test_operation_failures'];
				self::assertNotEmpty( $events, $expected_reason );
				$last_payload = $events[ count( $events ) - 1 ][1] ?? array();
				self::assertSame( 'binding_fence_lost', $last_payload['failure_code'] ?? null, $expected_reason );
				self::assertSame( $expected_reason, $last_payload['reason'] ?? null, $expected_reason );
			}
		}

		public function test_site_wide_wordpress_hook_callbacks_tolerate_malformed_types_and_missing_arguments(): void {
			list( $updater ) = $this->subject();
			$s               = new \stdClass();
			foreach ( array(
				$updater->filter_update( $s, null, null, null ),
				$updater->filter_update( $s, 123, 123, 123 ),
				$updater->filter_plugin_information( $s ),
				$updater->filter_plugin_information( $s, null, false ),
				$updater->filter_pre_download( $s, null, null, null ),
				$updater->filter_pre_download( $s, 123, 123, 123 ),
				$updater->filter_pre_download( $s, false, new \stdClass() ),
				$updater->filter_pre_download( $s, array(), null, array( 'plugin' => 'other/other.php' ) ),
				$updater->filter_pre_unzip_file( $s, null, null, null, null ),
				$updater->filter_pre_unzip_file( $s, 123, 123, 123, 123 ),
				$updater->filter_pre_unzip_file( $s ),
				$updater->filter_source_selection( $s, null, null, null ),
				$updater->filter_source_selection( $s ),
				$updater->filter_pre_install( $s, null ),
				$updater->filter_pre_install( $s ),
				$updater->capture_install_package_result( $s, null ),
				$updater->capture_install_package_result( $s ),
			) as $res ) {
				self::assertSame( $s, $res );
			}
			self::assertSame( array( 'keep-str', 'keep-str' ), array( $updater->filter_auto_update( 'keep-str', null ), $updater->filter_auto_update( 'keep-str' ) ) );
			$updater->restore_theme_error_result( null, null );
			$updater->observe_completion( null, null );
			$updater->observe_completion();
			$updater->observe_automatic_results( null );
			$updater->observe_automatic_results();

			$own_bad_pkg = $updater->filter_pre_download( false, null, null, $this->extra() );
			self::assertInstanceOf( \WP_Error::class, $own_bad_pkg );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_download', $own_bad_pkg->code );
			$updater->filter_update(
				false,
				array(
					'Version'   => "1.0.0\x1b[31m",
					'UpdateURI' => $this->uri(),
				),
				'package/package.php',
				array()
			);
			self::assertNull( $updater->status()['installed_version'] );
		}

		public function test_over_eight_valid_historical_releases_distinguishes_complete_from_truncated_scans(): void {
			$make_cand                 = static fn ( string $id, string $ver ): array => array(
				'release_identity' => $id,
				'tag'              => 'v' . $ver,
				'version'          => $ver,
			);
			$make_list                 = static fn ( array $candidates, bool $exhausted, ?string $etag = null ): array => array(
				'candidates'       => $candidates,
				'conditional'      => null !== $etag ? array( 'etag' => $etag ) : array(),
				'not_modified'     => false,
				'search_exhausted' => $exhausted,
			);
			list( $updater, $adapter ) = $this->subject( 'manual', installed_version: '1.10.0' );
			$eight                     = array_map( static fn ( int $i ): array => $make_cand( 'rel-' . $i, 10 === $i ? '1.10.0' : '1.0.' . $i ), range( 10, 3 ) );
			$etag_prop                 = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CONDITIONAL_PROPERTY;
			$plugin_hdr                = array(
				'Version'   => '1.10.0',
				'UpdateURI' => $this->uri(),
			);

			// Complete 8-candidate window with no newer releases reports no_newer_candidate and persists its ETag through filter_store_update().
			$adapter->list_response = $make_list( $eight, false, '"complete-8"' );
			$complete               = $this->manual_check( $updater );
			self::assertSame( array( 'succeeded', 'no_newer_candidate' ), array( $complete['status'], $complete['reason'] ) );
			$updater->filter_update( false, $plugin_hdr, 'package/package.php', array() );
			$stored_complete = $updater->filter_store_update( (object) array( 'response' => array() ) );
			self::assertIsObject( $stored_complete );
			self::assertSame( '"complete-8"', $stored_complete->{$etag_prop}['package/package.php']['etag'] ?? null );

			// Truncated scan that observed non-newer candidates reports succeeded / no_newer_candidate (fault: null), never persists an ETag, and evicts any prior ETag.
			$adapter->list_response                              = $make_list( $eight, true, '"truncated-8"' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$truncated = $this->manual_check( $updater );
			self::assertSame( array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', $complete['relationship'] ), array( $truncated['status'], $truncated['reason'], $truncated['candidate_validation_code'], $truncated['relationship'] ) );
			$truncated_event = $GLOBALS['ran_wp_release_updater_test_observations'][1][1] ?? array();
			self::assertSame( array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer' ), array( $truncated_event['status'] ?? null, $truncated_event['reason'] ?? null, $truncated_event['candidate_validation_code'] ?? null ) );
			self::assertArrayHasKey( 'fault', $truncated_event );
			self::assertNull( $truncated_event['fault'] );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = $stored_complete;
			$updater->filter_update( false, $plugin_hdr, 'package/package.php', array() );
			$stored_truncated = $updater->filter_store_update( clone $stored_complete );
			self::assertArrayNotHasKey( 'package/package.php', is_object( $stored_truncated ) ? ( $stored_truncated->{$etag_prop} ?? array() ) : array() );

			// Installed version newer than all listed releases on a truncated scan also reports succeeded / no_newer_candidate with fault: null.
			list( $ahead_updater, $ahead_adapter )               = $this->subject( 'manual', installed_version: '2.0.0' );
			$ahead_adapter->list_response                        = $make_list( $eight, true, '"truncated-ahead"' );
			$GLOBALS['ran_wp_release_updater_test_observations'] = array();
			$ahead_report                                        = $this->manual_check( $ahead_updater );
			self::assertSame( array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', 'older' ), array( $ahead_report['status'], $ahead_report['reason'], $ahead_report['candidate_validation_code'], $ahead_report['relationship'] ) );
			$ahead_event = $GLOBALS['ran_wp_release_updater_test_observations'][1][1] ?? array();
			self::assertSame( array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer' ), array( $ahead_event['status'] ?? null, $ahead_event['reason'] ?? null, $ahead_event['candidate_validation_code'] ?? null ) );
			self::assertArrayHasKey( 'fault', $ahead_event );
			self::assertNull( $ahead_event['fault'] );
			$ahead_refresh = $ahead_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $ahead_refresh );
			self::assertSame( array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', 'older' ), array( $ahead_refresh['status'], $ahead_refresh['reason'], $ahead_refresh['candidate_validation_code'], $ahead_refresh['relationship'] ) );

			// Truncated scan with zero usable releases still reports failed / search_exhausted and never persists an ETag.
			$adapter->list_response = $make_list( array(), true, '"truncated-empty"' );
			$empty_truncated        = $this->manual_check( $updater );
			self::assertSame( array( 'failed', 'search_exhausted', 'search_exhausted' ), array( $empty_truncated['status'], $empty_truncated['reason'], $empty_truncated['candidate_validation_code'] ) );
			$updater->filter_update( false, $plugin_hdr, 'package/package.php', array() );
			$stored_empty = $updater->filter_store_update( (object) array( 'response' => array() ) );
			self::assertArrayNotHasKey( 'package/package.php', is_object( $stored_empty ) ? ( $stored_empty->{$etag_prop} ?? array() ) : array() );

			// Real truncation with 8 non-newer candidates re-checks and retains a valid cached 2.0.0 offer.
			list( $cached_updater, $cached_adapter ) = $this->subject( 'manual', installed_version: '1.0.0' );
			$seeded                                  = $this->offer( $cached_updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array( 'response' => array( 'package/package.php' => (object) $seeded ) );
			$cached_adapter->list_response = $make_list( array_map( static fn ( int $i ): array => $make_cand( 'old-' . $i, '0.9.' . $i ), range( 8, 1 ) ), true );
			$cached_adapter->inspect_calls = 0;
			$rechecked                     = $cached_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $rechecked );
			self::assertSame( array( 'update_available', 1 ), array( $rechecked['reason'], $cached_adapter->inspect_calls ) );
			self::assertArrayHasKey( 'package/package.php', $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->response );

			// Complete 9+ release listing whose top 8 newer candidates all fail inspection still re-checks and preserves a valid cached 2.0.0 offer beyond the 8-candidate window.
			$bad_eight = array_map( static fn ( int $i ): array => $make_cand( 'bad-' . $i, '2.' . $i . '.0' ), range( 9, 2 ) );
			foreach ( range( 9, 2 ) as $i ) {
				$cached_adapter->inspect_outcomes[ 'bad-' . $i ] = new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure( 'release_unavailable' );
			}
			$cached_adapter->list_response = $make_list( $bad_eight, false );
			$cached_adapter->inspect_calls = 0;
			$window_rechecked              = $cached_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $window_rechecked );
			self::assertSame( array( 'update_available', 9 ), array( $window_rechecked['reason'], $cached_adapter->inspect_calls ) );
			self::assertArrayHasKey( 'package/package.php', $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->response );

			// When a complete 8-candidate window already reaches an installed/older version, no newer cached offer can hide beyond it so no recheck occurs.
			$cached_adapter->list_response = $make_list( array_merge( array_slice( $bad_eight, 0, 7 ), array( $make_cand( 'same-1', '1.0.0' ) ) ), false );
			$cached_adapter->inspect_calls = 0;
			$no_recheck                    = $cached_updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $no_recheck );
			self::assertSame( array( 'candidate_rejected', 7 ), array( $no_recheck['reason'], $cached_adapter->inspect_calls ) );
		}

		public function test_file_mod_disallowed_blocks_native_and_exact_mutations_fail_closed(): void {
			$archive_path = $this->archive();
			$facts        = $this->descriptor( $archive_path )->to_array();
			unset( $facts['fingerprint'] );
			$payload = array(
				'root'    => dirname( __DIR__, 2 ),
				'archive' => $archive_path,
				'facts'   => $facts,
				'config'  => $this->config( 'automatic' ),
				'binding' => $this->binding( 'automatic' ),
				'policy'  => $this->policy(),
			);
			$json    = tempnam( $this->temporary_directory, 'ran-fm-json-' );
			self::assertIsString( $json );
			$this->paths[] = $json;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write controlled fixture payload for isolated subprocess.
			file_put_contents( $json, json_encode( $payload, JSON_THROW_ON_ERROR ) );
			foreach ( array(
				'constant' => 'define("DISALLOW_FILE_MODS", true); $GLOBALS["ran_fm_mode"] = "const";',
				'helper'   => '$GLOBALS["ran_allow_fm"] = false; $GLOBALS["ran_fm_mode"] = "helper"; function wp_is_file_mod_allowed(string $ctx): bool { unset($ctx); return $GLOBALS["ran_allow_fm"]; }',
			) as $mode => $prelude ) {
				$script = <<<'PHP'
<?php
declare(strict_types=1);
__PRELUDE__
$in = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
require $in['root'] . '/tests/bootstrap.php'; require $in['root'] . '/tests/Support/FakeOptionDatabase.php'; require $in['root'] . '/tests/Support/ControllableReleaseAdapter.php';
function doing_action( ?string $h = null ): bool { unset( $h ); return false; }
function add_action( string $h, mixed $c, int $p = 10, int $a = 1 ): bool { unset( $h, $c, $p, $a ); return true; }
function remove_action( string $h, mixed $c, int $p = 10 ): bool { unset( $h, $c, $p ); return true; }
function get_filesystem_method(): string { return 'direct'; }
function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
class WP_Error { public function __construct( public string $code, public string $message = '', public mixed $data = array() ) {} public function get_error_code(): string { return $this->code; } }
class WP_Upgrader_Skin {} class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin {} class WP_Upgrader { public function __construct( public mixed $skin = null ) {} } class Plugin_Upgrader extends WP_Upgrader {}
$desc = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create( $in['facts'] ); $adapter = new \RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter( $desc, $in['archive'], dirname( $in['archive'] ) );
$updater = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration( $in['config'], $in['binding'], $adapter, new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 ), $in['policy'] );
$offer = $updater->filter_update( false, array( 'Version' => '1.0.0', 'UpdateURI' => $in['config']['update_uri'] ), 'package/package.php', array() );
$extra = array( 'plugin' => 'package/package.php', 'type' => 'plugin', 'action' => 'update' );
$auto = $updater->filter_auto_update( true, (object) array( 'plugin' => 'package/package.php', 'package' => $offer['package'] ) );
$dl = $updater->filter_pre_download( false, $offer['package'], null, $extra );
$exact = $updater->filter_install_exact_release( null, 'plugin', 'package/package.php', $in['facts']['release_identity'], $in['facts']['tag'], $in['facts']['version'], false, array( 'artifact_identity' => $in['facts']['artifact_identity'], 'artifact_sha256' => $in['facts']['artifact_sha256'], 'installed_version' => '1.0.0' ) );
$out = array( 'auto' => $auto, 'dl' => $dl instanceof WP_Error ? array( $dl->code, $dl->data['reason'] ?? null ) : null, 'exact' => array( $exact['code'] ?? null, $exact['status'] ?? null ), 'acquires' => $adapter->acquire_calls );
if ( 'helper' === $GLOBALS['ran_fm_mode'] ) {
	$GLOBALS['ran_allow_fm'] = true; $owned = $updater->filter_pre_download( false, $offer['package'], null, $extra );
	$GLOBALS['ran_allow_fm'] = false; $unzip_err = $updater->filter_pre_unzip_file( null, $owned, dirname( $in['archive'] ), array(), 0.0 );
	$GLOBALS['ran_allow_fm'] = true; $owned2 = $updater->filter_pre_download( false, $offer['package'], null, $extra ); $updater->filter_pre_unzip_file( null, $owned2, dirname( $in['archive'] ), array(), 0.0 );
	$GLOBALS['ran_allow_fm'] = false; $pre_err = $updater->filter_pre_install( true, $extra );
	$exact_token = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::EXACT_TOKEN_PREFIX . str_repeat( 'a', 64 );
	$inv = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( 'plugin', $exact_token, '1.0.0' );
	$inv->descriptor = $desc; $inv->archive = array( 'path' => $in['archive'] ); $inv->archive_identity = array( 'size' => 1 );
	( new ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'attempt' ) )->getValue( $updater )->arm_exact( $inv );
	$ex_dl = $updater->filter_pre_download( false, $exact_token, $inv->upgrader, $extra );
	$out['mid'] = array( $unzip_err instanceof WP_Error ? array( $unzip_err->code, $unzip_err->data['reason'] ?? null ) : null, $pre_err instanceof WP_Error ? $pre_err->code : null, $ex_dl instanceof WP_Error ? array( $ex_dl->code, $ex_dl->data['reason'] ?? null ) : null );
}
echo json_encode( $out, JSON_THROW_ON_ERROR );
PHP;
				$file   = tempnam( $this->temporary_directory, 'ran-fm-' );
				self::assertIsString( $file );
				$this->paths[] = $file;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated file-mod policy proof script.
				file_put_contents( $file, str_replace( '__PRELUDE__', $prelude, $script ) );
				$output = array();
				$status = 0;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated file-mod policy subprocess proof.
				exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $json ) . ' 2>&1', $output, $status );
				self::assertSame( 0, $status, $mode . ': ' . implode( "\n", $output ) );
				$res = json_decode( implode( "\n", $output ), true, 32, JSON_THROW_ON_ERROR );
				self::assertSame( array( false, array( 'ran_wp_release_updater_policy_blocked', 'file_mods_disabled' ), array( 'policy_blocked', 'refused' ), 0 ), array( $res['auto'], $res['dl'], $res['exact'], $res['acquires'] ), $mode );
				if ( 'helper' === $mode ) {
					self::assertSame( array( array( 'ran_wp_release_updater_policy_blocked', 'file_mods_disabled' ), 'ran_wp_release_updater_unverified_pre_install', array( 'ran_wp_release_updater_policy_blocked', 'file_mods_disabled' ) ), $res['mid'] );
				}
			}
		}

		public function test_exact_install_maintenance_preflight_non_clobber_multisite_and_malformed_auto_results(): void {
			// 1. Malformed non-array automatic_updates_complete payload must return early without finalizing an active automatic update.
			list( $updater, $adapter, $database ) = $this->subject();
			$attempt                              = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
			$token                                = '1000.' . str_repeat( '3', 27 );
			$database->seed_option( 'auto_updater.lock', $token );
			$attempt->bind_lock( $token, false, false );
			$attempt->schedule_shutdown();
			( new \ReflectionProperty( $attempt, 'active' ) )->setValue( $attempt, true );
			self::assertTrue( $attempt->can_finalize_auto_update() );
			$updater->observe_automatic_results( null );
			$updater->observe_automatic_results( 'malformed' );
			$updater->observe_automatic_results( 42 );
			self::assertTrue( $attempt->active, 'Non-array automatic_updates_complete payload must not prematurely finalize an active install.' );
			self::assertTrue( $attempt->can_finalize_auto_update() );

			// 2. Subprocess proving: (a) filter_install_exact_release() refuses active/malformed .maintenance with maintenance_active while allowing expired >=600s;
			// (b) ExactInstallInvocation::run() does not clobber pre-existing operator .maintenance when $backup_move_skipped is true;
			// (c) Multisite theme exact upgrade enters maintenance_mode(true) during source selection and clears it on completion and move-failed;
			// (d) nested removable output buffers are unwound while non-removable buffers stop cleanly.
			$this->install_staged( $this->staged( 'package.php', "<?php\n/*\nPlugin Name: Package\nVersion: 1.0.0\nUpdate URI: {$this->uri()}\n*/" ) );
			$archive_path = $this->archive();
			$descriptor   = $this->descriptor( $archive_path );
			$config       = $this->config( 'manual' );
			$binding      = $this->binding( 'manual' );
			$policy       = $this->policy();
			$json         = tempnam( $this->temporary_directory, 'ran-maint-data-' );
			self::assertIsString( $json );
			$this->paths[] = $json;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode exact fixture payload for isolated subprocess.
			$encoded = json_encode(
				array(
					'root'    => dirname( __DIR__, 2 ),
					'tmp'     => $this->temporary_directory,
					'archive' => $archive_path,
					'facts'   => $descriptor->to_array(),
					'config'  => $config,
					'binding' => $binding,
					'policy'  => $policy,
				),
				JSON_THROW_ON_ERROR
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated fixture payload.
			file_put_contents( $json, $encoded );
			$script      = <<<'PHP'
<?php
declare(strict_types=1);
$in = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
$abspath = $in['tmp'] . '/maint-abspath-' . bin2hex( random_bytes( 4 ) );
mkdir( $abspath . '/pkg', 0700, true );
define( 'ABSPATH', $abspath . '/' );
foreach ( array( '/tests/bootstrap.php', '/tests/Support/FakeOptionDatabase.php', '/tests/Support/ControllableReleaseAdapter.php' ) as $f ) {
	require $in['root'] . $f;
}
$GLOBALS['ran_hooks'] = $GLOBALS['ran_maint_log'] = array();
$GLOBALS['ran_multisite'] = false;
$GLOBALS['ran_mode'] = 'refused';
function is_multisite(): bool { return $GLOBALS['ran_multisite']; }
function doing_action( ?string $h = null ): bool { unset( $h ); return false; }
function add_filter( string $h, mixed $c, int $p = 10, int $a = 1 ): bool { $GLOBALS['ran_hooks'][ $h ][ $p ][] = array( 'cb' => $c, 'args' => $a ); ksort( $GLOBALS['ran_hooks'][ $h ], SORT_NUMERIC ); return true; }
function add_action( string $h, mixed $c, int $p = 10, int $a = 1 ): bool { return add_filter( $h, $c, $p, $a ); }
function remove_filter( string $h, mixed $c, int $p = 10 ): bool { foreach ( $GLOBALS['ran_hooks'][ $h ][ $p ] ?? array() as $i => $e ) { if ( $e['cb'] === $c ) { unset( $GLOBALS['ran_hooks'][ $h ][ $p ][ $i ] ); return true; } } return false; }
function remove_action( string $h, mixed $c, int $p = 10 ): bool { return remove_filter( $h, $c, $p ); }
function has_action( string $h, mixed $c = false ): bool { foreach ( $GLOBALS['ran_hooks'][ $h ] ?? array() as $entries ) { foreach ( $entries as $e ) { if ( false === $c || $e['cb'] === $c ) { return true; } } } return false; }
function apply_filters( string $h, mixed $v, mixed ...$extra ): mixed { foreach ( $GLOBALS['ran_hooks'][ $h ] ?? array() as $entries ) { foreach ( $entries as $e ) { $v = ( $e['cb'] )( ...array_slice( array_merge( array( $v ), $extra ), 0, $e['args'] ) ); } } return $v; }
function get_filesystem_method(): string { return 'direct'; }
function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
class WP_Error { public function __construct( public string $code, public string $message = '', public mixed $data = array() ) {} public function get_error_code(): string { return $this->code; } }
class WP_Upgrader_Skin {}
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin { public function flush_output(): void {} }
class Theme_Upgrader_Skin extends WP_Upgrader_Skin { public function feedback( mixed $f, mixed ...$a ): void { unset( $f, $a ); } }
class WP_Upgrader {
	public mixed $result = null;
	public function __construct( public mixed $skin = null ) {}
	public function maintenance_mode( bool $enable = false ): void {
		$GLOBALS['ran_maint_log'][] = $enable;
		$enable ? file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' ) : ( is_file( ABSPATH . '.maintenance' ) ? unlink( ABSPATH . '.maintenance' ) : null );
	}
}
class Plugin_Upgrader extends WP_Upgrader {
	public bool $saw_maint_after_source = false;
	public function bulk_upgrade( array $plugins ): array {
		if ( 'ms_plugin_ok' === $GLOBALS['ran_mode'] ) {
			apply_filters( 'upgrader_source_selection', '/staged/plugin', '/remote', $this );
			$this->saw_maint_after_source = is_file( ABSPATH . '.maintenance' );
			return array( $plugins[0] => array( 'destination' => ABSPATH . 'pkg' ) );
		}
		if ( 'nested_ob' === $GLOBALS['ran_mode'] ) { ob_start(); ob_start(); return array( $plugins[0] => array( 'destination' => ABSPATH . 'pkg' ) ); }
		if ( 'non_rem_ob' === $GLOBALS['ran_mode'] ) { ob_start( null, 0, 0 ); ob_start(); return array( $plugins[0] => array( 'destination' => ABSPATH . 'pkg' ) ); }
		$this->maintenance_mode( false ); // Match Core Plugin_Upgrader::bulk_upgrade() closing cleanup.
		return array( $plugins[0] => new WP_Error( 'pre_download_refused' ) );
	}
}
class Theme_Upgrader extends WP_Upgrader {
	public bool $saw_maint_after_source = false;
	public function upgrade( string $theme ): mixed {
		if ( 'theme_refused' === $GLOBALS['ran_mode'] ) { return new WP_Error( 'pre_download_refused' ); }
		apply_filters( 'upgrader_source_selection', '/staged/theme', '/remote', $this );
		$this->saw_maint_after_source = is_file( ABSPATH . '.maintenance' );
		if ( 'ms_theme_move_fail' === $GLOBALS['ran_mode'] ) {
			apply_filters( 'upgrader_install_package_result', new WP_Error( 'fs_temp_backup_move' ), array( 'theme' => $theme, 'type' => 'theme', 'action' => 'update' ) );
			return new WP_Error( 'fs_temp_backup_move' );
		}
		$this->result = array( 'destination' => ABSPATH . 'pkg' );
		return true;
	}
}

$desc    = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::rehydrate( $in['facts'] );
$adapter = new \RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter( $desc, $in['archive'], dirname( $in['archive'] ) );
$db      = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 );
$updater = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration( $in['config'], $in['binding'], $adapter, $db, $in['policy'] );
$conf    = array( 'artifact_identity' => $in['facts']['artifact_identity'], 'artifact_sha256' => $in['facts']['artifact_sha256'], 'installed_version' => '1.0.0' );
$call    = static fn ( array $override = array() ): mixed => $updater->filter_install_exact_release( null, 'plugin', 'package/package.php', $in['facts']['release_identity'], $in['facts']['tag'], $in['facts']['version'], false, array_merge( $conf, $override ) );
$write_m = static fn ( string $body ): int|false => file_put_contents( ABSPATH . '.maintenance', $body );
$clear_m = static fn (): bool => ! is_file( ABSPATH . '.maintenance' ) || unlink( ABSPATH . '.maintenance' );

// (a) Pre-lock active/malformed refusal (0 DB writes), expired >=600s allowed, under-lock race, and post-acquisition pre-Core race (preserving operator .maintenance).
$write_m( '<?php $upgrading = ' . time() . ';' );
$active_refusal = $call();
$pre_lock_sql   = count( $db->prepared_sql() );
$write_m( 'corrupt' );
$malformed_refusal = $call();
$write_m( '<?php $upgrading = ' . ( time() - 700 ) . ';' );
$expired_check = $call( array( 'installed_version' => '9.9.9' ) );
$clear_m();
$db->mutate_on_next_write( 'auto_updater.lock', static fn () => $write_m( '<?php $upgrading = ' . time() . ';' ) );
$under_lock_refusal = $call();
$under_lock_cleared = ! array_key_exists( 'auto_updater.lock', $db->rows() );
$clear_m();
$db->mutate_on_read( 'auto_updater.lock', 1, static fn () => $write_m( '<?php $upgrading = ' . time() . ';' ) );
$pre_core_refusal   = $call();
$pre_core_preserved = is_file( ABSPATH . '.maintenance' ) && ! array_key_exists( 'auto_updater.lock', $db->rows() );
$clear_m();

// (b) Pre-existing operator .maintenance is NOT overwritten or deleted by Theme_Upgrader exact run (both refused and succeeded).
$run_inv = static function ( string $type, bool $ms, string $mode ): array {
	$GLOBALS['ran_multisite'] = $ms;
	$GLOBALS['ran_mode']      = $mode;
	$GLOBALS['ran_maint_log'] = array();
	$inv                      = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( $type, 'tok', '1.0.0' );
	$inv->run( 'plugin' === $type ? 'package/package.php' : 'demo-theme', ABSPATH . 'pkg' );
	return array( 'saw_maint' => $inv->upgrader->saw_maint_after_source, 'file_after' => is_file( ABSPATH . '.maintenance' ), 'log' => $GLOBALS['ran_maint_log'] );
};
$write_m( '<?php $upgrading = ' . time() . ';' );
$op_refused = $run_inv( 'theme', true, 'theme_refused' );
$op_success = $run_inv( 'theme', true, 'ms_theme_ok' );
$clear_m();

// (c) Multisite theme swap enables/clears maintenance (success, move-fail, and fatal shutdown); single-site theme & Multisite plugin do not enter it.
$ms_ok     = $run_inv( 'theme', true, 'ms_theme_ok' );
$ms_fail   = $run_inv( 'theme', true, 'ms_theme_move_fail' );
$ss_theme  = $run_inv( 'theme', false, 'ms_theme_ok' );
$ms_plugin = $run_inv( 'plugin', true, 'ms_plugin_ok' );
$attempt   = ( new \ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
$crash_inv = \RAN\WPReleaseUpdater\V1\WordPress\ExactInstallInvocation::create( 'theme', 'tok', '1.0.0' );
$crash_inv->entered_maintenance = true;
$write_m( '<?php $upgrading = ' . time() . ';' );
$attempt->arm_exact( $crash_inv );
$attempt->set_backup_context( $crash_inv->upgrader, array( 'slug' => 'demo-theme', 'dir' => 'themes' ) );
( new \ReflectionProperty( $attempt, 'active' ) )->setValue( $attempt, true );
( new \ReflectionProperty( $attempt, 'staging_verified' ) )->setValue( $attempt, true );
$attempt->schedule_crash_guard();
$updater->recover_aborted_temp_backup();
$shutdown_cleared = ! is_file( ABSPATH . '.maintenance' );

// (d) Nested removable output buffers unwind back to caller level; non-removable buffer stops cleanly without closing caller buffer.
$level_before = ob_get_level();
$run_inv( 'plugin', false, 'nested_ob' );
$ob_restored = ob_get_level() === $level_before;
$run_inv( 'plugin', false, 'non_rem_ob' );
$ob_non_rem_kept = ob_get_level() === $level_before + 2;
rmdir( $abspath . '/pkg' );
rmdir( $abspath );

echo json_encode(
	array(
		'active_refusal'     => array( $active_refusal['status'] ?? null, $active_refusal['code'] ?? null, $pre_lock_sql ),
		'malformed_refusal'  => array( $malformed_refusal['status'] ?? null, $malformed_refusal['code'] ?? null ),
		'expired_code'       => $expired_check['code'] ?? null,
		'under_lock_refusal' => array( $under_lock_refusal['status'] ?? null, $under_lock_refusal['code'] ?? null, $under_lock_cleared ),
		'pre_core_refusal'   => array( $pre_core_refusal['status'] ?? null, $pre_core_refusal['code'] ?? null, $pre_core_preserved ),
		'op_refused'         => array( $op_refused['file_after'], $op_refused['log'] ),
		'op_success'         => array( $op_success['file_after'], $op_success['log'] ),
		'ms_ok'              => $ms_ok,
		'ms_fail'            => $ms_fail,
		'ss_theme'           => array( $ss_theme['saw_maint'], $ss_theme['log'] ),
		'ms_plugin'          => $ms_plugin['saw_maint'],
		'shutdown_cleared'   => $shutdown_cleared,
		'ob'                 => array( $ob_restored, $ob_non_rem_kept ),
	),
	JSON_THROW_ON_ERROR
);
PHP;
			$script_file = tempnam( $this->temporary_directory, 'ran-maint-probe-' );
			self::assertIsString( $script_file );
			$this->paths[] = $script_file;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated exact-install maintenance proof script.
			file_put_contents( $script_file, $script );
			$output = array();
			$status = 0;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated exact-install maintenance proof subprocess.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script_file ) . ' ' . escapeshellarg( $json ) . ' 2>&1', $output, $status );
			$raw = implode( "\n", $output );
			self::assertSame( 0, $status, $raw );
			self::assertJson( $raw, $raw );
			$res = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
			self::assertSame( array( 'refused', 'maintenance_active', 0 ), $res['active_refusal'] );
			self::assertSame( array( 'refused', 'maintenance_active' ), $res['malformed_refusal'] );
			self::assertSame( 'confirmation_changed', $res['expired_code'] );
			self::assertSame( array( 'refused', 'maintenance_active', true ), $res['under_lock_refusal'] );
			self::assertSame( array( 'refused', 'maintenance_active', true ), $res['pre_core_refusal'] );
			self::assertSame( array( true, array() ), $res['op_refused'] );
			self::assertSame( array( true, array() ), $res['op_success'] );
			self::assertSame(
				array(
					'saw_maint'  => true,
					'file_after' => false,
					'log'        => array( true, false ),
				),
				$res['ms_ok']
			);
			self::assertSame(
				array(
					'saw_maint'  => true,
					'file_after' => false,
					'log'        => array( true, false ),
				),
				$res['ms_fail']
			);
			self::assertSame( array( false, array( false ) ), $res['ss_theme'] );
			self::assertFalse( $res['ms_plugin'] );
			self::assertTrue( $res['shutdown_cleared'] );
			self::assertSame( array( true, true ), $res['ob'] );
		}

		public function test_filter_cached_update_skips_filesystem_probe_without_metadata_entry_and_skips_headers_on_malformed_entry(): void {
			$header_calls      = 0;
			$config            = $this->config( 'manual' );
			$config['headers'] = null;
			$archive_path      = $this->archive();
			$descriptor        = $this->descriptor( $archive_path );
			$adapter           = new ControllableReleaseAdapter( $descriptor, $archive_path, $this->temporary_directory );
			$updater           = NativePackageUpdater::from_configuration(
				$config,
				$this->binding( 'manual' ),
				$adapter,
				new FakeOptionDatabase( 100 ),
				$this->policy(),
				header_loader: static function () use ( &$header_calls ): array {
					++$header_calls;
					return array( 'code' => 'installed_header_missing' );
				}
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			\RAN\WPReleaseUpdater\V1\Dependency\WordPressDirectFilesystem::reset_cache();
			$GLOBALS['ran_wp_release_updater_test_filesystem_method_calls'] = 0;
			try {
				$empty = (object) array( 'response' => array() );
				self::assertSame( $empty, $updater->filter_cached_update( $empty ) );
				self::assertSame( 0, $GLOBALS['ran_wp_release_updater_test_filesystem_method_calls'] );
				self::assertSame( 0, $header_calls );

				$cache_property = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CACHE_PROPERTY;
				$empty_sidecar  = (object) array(
					'response'      => array(),
					$cache_property => array(),
				);
				self::assertSame( $empty_sidecar, $updater->filter_cached_update( $empty_sidecar ) );
				self::assertSame( 0, $GLOBALS['ran_wp_release_updater_test_filesystem_method_calls'] );
				self::assertSame( 0, $header_calls );

				$malformed = (object) array(
					'response'      => array(),
					$cache_property => array(
						'package/package.php' => array(
							'checked' => '1.0.0',
							'offer'   => 'not-an-object',
						),
					),
				);
				self::assertSame( $malformed, $updater->filter_cached_update( $malformed ) );
				self::assertSame( 1, $GLOBALS['ran_wp_release_updater_test_filesystem_method_calls'] );
				self::assertSame( 0, $header_calls );
				self::assertSame( array(), $updater->diagnostics() );
			} finally {
				\RAN\WPReleaseUpdater\V1\Dependency\WordPressDirectFilesystem::reset_cache();
				unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method_calls'] );
			}
		}

		public function test_hook_guard_ordering_short_calls_and_routine_exhausted_search_recheck(): void {
			// 1. Early-refused filter_pre_download() leaves preserved_error and backup_upgrader untouched; 1-arg filter calls are safe.
			list( $disabled )         = $this->subject( 'disabled' );
			$attempt                  = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $disabled );
			$sentinel_error           = new \WP_Error( 'prior_err', 'Prior' );
			$attempt->preserved_error = $sentinel_error;
			$disabled->filter_pre_download( false, 'ran-wp-release-updater:v1:tok', null, $this->extra() );
			self::assertSame( $sentinel_error, $attempt->preserved_error );
			self::assertNull( $disabled->filter_install_exact_release( null ) );
			self::assertNull( $disabled->filter_check_releases( null ) );
			self::assertNull( $disabled->filter_refresh_target( null ) );

			list( $manual )                  = $this->subject( 'manual' );
			$manual_attempt                  = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $manual );
			$manual_attempt->preserved_error = $sentinel_error;
			$manual->filter_pre_download(
				false,
				'ran-wp-release-updater:v1:tok',
				null,
				array(
					'plugin' => 'package/package.php',
					'action' => 'install',
				)
			);
			self::assertSame( $sentinel_error, $manual_attempt->preserved_error );

			// 2. Routine filter_update() re-checks a cached offer when search_exhausted is true (keep valid, evict 404, preserve transient).
			list( $updater, $adapter ) = $this->subject( 'manual' );
			$this->wire_transient_hooks( $updater );
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'last_checked' => 1700000700,
				'checked'      => array( 'package/package.php' => '1.0.0' ),
				'response'     => array(),
			);
			$seeded = $updater->filter_refresh_target( null, 'plugin', 'package/package.php' );
			self::assertIsArray( $seeded );
			self::assertTrue( $seeded['offered'] );

			$pkg_data               = array(
				'Version'   => '1.0.0',
				'UpdateURI' => $this->uri(),
			);
			$adapter->list_response = array(
				'candidates'       => array(),
				'not_modified'     => false,
				'search_exhausted' => true,
			);
			$kept                   = $updater->filter_update( false, $pkg_data, 'package/package.php', array() );
			self::assertIsArray( $kept );
			self::assertSame( '2.0.0', $kept['version'] ?? null );

			$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'rate_limited', 60 );
			$preserved                              = $updater->filter_update( false, $pkg_data, 'package/package.php', array() );
			self::assertIsArray( $preserved );
			self::assertSame( '2.0.0', $preserved['version'] ?? null );

			$adapter->inspect_outcomes['release:2'] = new ReleaseFailure( 'release_unavailable' );
			self::assertFalse( $updater->filter_update( false, $pkg_data, 'package/package.php', array() ) );
		}

		private function uri(): string {
			return 'https://updates.example.test/owner/package';
		}
	}
}
