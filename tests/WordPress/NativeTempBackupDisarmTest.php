<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class NativeTempBackupDisarmTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/temp-backup-upgrader-stubs.php';
		$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
		$GLOBALS['ran_wp_release_updater_test_tbd_doing']    = null;
		$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
		$GLOBALS['ran_wp_release_updater_test_tbd_deleted']  = array();
	}

	public function test_single_plugin_and_theme_pre_move_refusals_disarm_restore_and_delete_hooks(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
			$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
			$GLOBALS['ran_wp_release_updater_test_tbd_deleted']  = array();
			$updater                          = $this->make_updater( $type );
			$upgrader                         = 'plugin' === $type ? new \Plugin_Upgrader() : new \Theme_Upgrader();
			list( $backup, $extra, $options ) = $this->scenario_context( $type, false );

			$updater->capture_package_options( $options );
			$updater->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra );
			$source_error = $updater->filter_source_selection( '/tmp/staged/target-slug', '/tmp/staged', $upgrader, $extra );
			self::assertInstanceOf( \WP_Error::class, $source_error );

			$filtered = $updater->capture_install_package_result( $source_error, $extra );
			self::assertInstanceOf( \WP_Error::class, $filtered );

			$this->queue_failed_restore( $upgrader, $backup );
			$updater->observe_completion( $upgrader, $extra );

			self::assertSame( array(), $this->read_temp_restores( $upgrader ), $type );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_hooks']['shutdown'][10] ?? array(), $type );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_hooks']['shutdown'][100] ?? array(), $type );
			do_action( 'shutdown' );
			self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_restored'], $type );
		}
	}

	public function test_bulk_shared_upgrader_preserves_earlier_post_move_restore_while_pruning_pre_move_refusal(): void {
		$updater                            = $this->make_updater( 'plugin' );
		$upgrader                           = new \Plugin_Upgrader();
		$backup_a                           = array(
			'slug' => 'sibling-plugin',
			'src'  => '/tmp/plugins',
			'dir'  => 'plugins',
		);
		list( $backup_b, $extra_b, $opt_b ) = $this->scenario_context( 'plugin', true );

		$this->record_moved_backup( $upgrader, $backup_a );
		$this->queue_failed_restore( $upgrader, $backup_a );

		$updater->capture_package_options( $opt_b );
		$updater->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra_b );
		$pre_install_error = $updater->filter_pre_install( true, $extra_b );
		self::assertInstanceOf( \WP_Error::class, $pre_install_error );

		$updater->capture_install_package_result( $pre_install_error, $extra_b );
		$this->queue_failed_restore( $upgrader, $backup_b );
		$updater->observe_completion(
			$upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( 'sibling-plugin/sibling-plugin.php', 'target-slug/target-slug.php' ),
			)
		);

		self::assertSame( array( $backup_a ), $this->read_temp_restores( $upgrader ) );
		do_action( 'shutdown' );
		self::assertSame( array( $backup_a ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		self::assertSame( array( $backup_a ), $GLOBALS['ran_wp_release_updater_test_tbd_deleted'] );
	}

	/** @return array<string, array{0:string,1:bool}> */
	public static function install_error_cases(): array {
		return array(
			'fs_no_content_dir unmoved disarms'           => array( 'fs_no_content_dir', false ),
			'fs_temp_backup_mkdir unmoved disarms'        => array( 'fs_temp_backup_mkdir', false ),
			'fs_temp_backup_move unmoved disarms'         => array( 'fs_temp_backup_move', false ),
			'late third-party source error unmoved disarms' => array( 'third_party_source_reject', false ),
			'post-move copy_failed moved retains restore' => array( 'copy_failed', true ),
		);
	}

	#[DataProvider( 'install_error_cases' )]
	public function test_temp_backups_membership_distinguishes_unmoved_pre_move_failures_from_genuine_post_move_restores( string $code, bool $moved_by_core ): void {
		$updater                          = $this->make_updater( 'plugin' );
		$upgrader                         = new \Plugin_Upgrader();
		list( $backup, $extra, $options ) = $this->scenario_context( 'plugin', false );

		$updater->capture_package_options( $options );
		$updater->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra );
		if ( $moved_by_core ) {
			$this->record_moved_backup( $upgrader, $backup );
		}

		$rewritten = $updater->capture_install_package_result( new \WP_Error( $code, 'Core install_package failure.' ), $extra );
		self::assertInstanceOf( \WP_Error::class, $rewritten );
		self::assertSame( 'ran_wp_release_updater_unverified_install_result', $rewritten->get_error_code() );

		$this->queue_failed_restore( $upgrader, $backup );
		// Exercise the shutdown priority 9 backstop without calling observe_completion().
		do_action( 'shutdown' );
		self::assertSame( $moved_by_core ? array( $backup ) : array(), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
	}

	public function test_same_upgrader_retry_prunes_prior_pre_move_entry_before_subsequent_item_moves_backup(): void {
		$updater                          = $this->make_updater( 'plugin' );
		$upgrader                         = new \Plugin_Upgrader();
		list( $backup, $extra, $options ) = $this->scenario_context( 'plugin', true );

		// Attempt 1 fails pre-move without firing observe_completion() (shared bulk upgrader).
		$updater->capture_package_options( $options );
		$updater->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra );
		$error = $updater->filter_pre_install( true, $extra );
		self::assertInstanceOf( \WP_Error::class, $error );
		$updater->capture_install_package_result( $error, $extra );
		$this->queue_failed_restore( $upgrader, $backup );

		// Attempt 2 starts on the same upgrader, moves backup, and succeeds (Core hooks delete_temp_backup at shutdown:100).
		$updater->capture_package_options( $options );
		$this->record_moved_backup( $upgrader, $backup );
		add_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100, 0 ); // @phpstan-ignore return.void (Mirror WordPress Core WP_Upgrader::run() shutdown hook registration.)

		self::assertSame( array(), $this->read_temp_restores( $upgrader ) );
		do_action( 'shutdown' );
		self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		self::assertSame( array( $backup ), $GLOBALS['ran_wp_release_updater_test_tbd_deleted'] );
	}

	public function test_automatic_update_pre_move_refusal_prunes_on_automatic_updates_complete(): void {
		$updater                          = $this->make_updater( 'plugin' );
		$upgrader                         = new \Plugin_Upgrader();
		list( $backup, $extra, $options ) = $this->scenario_context( 'plugin', false );

		$GLOBALS['ran_wp_release_updater_test_tbd_doing'] = 'wp_maybe_auto_update';
		$updater->capture_package_options( $options );
		$updater->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra );
		$error = $updater->filter_source_selection( '/tmp/staged/target-slug', '/tmp/staged', $upgrader, $extra );
		self::assertInstanceOf( \WP_Error::class, $error );
		$updater->capture_install_package_result( $error, $extra );
		$this->queue_failed_restore( $upgrader, $backup );

		$updater->observe_automatic_results( array() );
		$GLOBALS['ran_wp_release_updater_test_tbd_doing'] = null;

		self::assertSame( array(), $this->read_temp_restores( $upgrader ) );
		do_action( 'shutdown' );
		self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
	}

	public function test_pre_unzip_file_refuses_foreign_pre_result_and_inconsistent_polyglot_zip(): void {
		$updater = $this->make_updater( 'plugin' );
		// Build a two-view polyglot ZIP and verify filter_pre_unzip_file refuses BOTH foreign non-null $pre and inconsistent ZIPs.
		$local_name   = 'target-slug/CON.php';
		$central_name = 'target-slug/target-slug.php';
		$body         = "<?php\n/*\nPlugin Name: Target Fixture\nVersion: 2.0.0\nUpdate URI: https://github.com/example/target-slug\n*/\n";
		$crc          = crc32( $body );
		$size         = strlen( $body );
		$local        = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, strlen( $local_name ), 0 ) . $local_name . $body;
		$cd_offset    = strlen( $local );
		$central      = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, strlen( $central_name ), 0, 0, 0, 0, 0, 0 ) . $central_name;
		$eocd         = pack( 'VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen( $central ), $cd_offset, 0 );
		$dir          = (string) realpath( sys_get_temp_dir() ) . '/ran-pre-unzip-polyglot-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp fixture directory.
		mkdir( $dir, 0700, true );
		$zip_path = $dir . '/package.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write polyglot ZIP bytes for pre_unzip_file CHECKCONS test.
		file_put_contents( $zip_path, $local . $central . $eocd );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match OwnedArchiveStore read-only mode.
		chmod( $zip_path, 0400 );
		clearstatcache( true, $zip_path );
		try {
			$pending       = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater );
			$archive_store = ( new \ReflectionProperty( NativePackageUpdater::class, 'archive_store' ) )->getValue( $updater );
			$descriptor    = IdentityDescriptor::create(
				array(
					'artifact_filename'          => 'package.zip',
					'artifact_identity'          => 'asset:1',
					'artifact_sha256'            => hash_file( 'sha256', $zip_path ),
					'artifact_size'              => (int) filesize( $zip_path ),
					'assurance_facts'            => array(
						'exact_artifact_identity'       => true,
						'exact_commit_identity'         => true,
						'exact_reacquisition_supported' => true,
						'exact_release_identity'        => true,
						'provenance_verified'           => false,
						'publication_immutable'         => true,
						'repository_identity_stable'    => true,
						'trusted_digest_source'         => true,
					),
					'canonical_update_uri'       => 'https://github.com/example/target-slug',
					'channel'                    => 'stable',
					'commit_identity'            => str_repeat( 'a', 40 ),
					'installed_package_identity' => 'target-slug/target-slug.php',
					'prerelease'                 => false,
					'provider_code'              => 'github',
					'release_identity'           => 'rel:2',
					'repository_identity'        => '101',
					'repository_locator'         => 'example/target-slug',
					'tag'                        => 'v2.0.0',
					'target_type'                => 'plugin',
					'version'                    => '2.0.0',
				)
			);
			$identity      = $archive_store->stat_identity( $zip_path, $descriptor, (int) filesize( $zip_path ) );
			self::assertIsArray( $identity );
			$proof       = \RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage::ready(
				array(
					'archive_root'           => 'target-slug',
					'author'                 => 'Fixture',
					'description'            => 'Fixture',
					'header_file'            => 'target-slug.php',
					'metadata_name'          => 'Target Fixture',
					'package_type'           => 'plugin',
					'package_uri'            => 'https://github.com/example/target-slug',
					'requires_php'           => '8.2',
					'requires_wp'            => '6.5',
					'descriptor_fingerprint' => $descriptor->fingerprint_value(),
					'sha256'                 => (string) hash_file( 'sha256', $zip_path ),
					'size'                   => (int) filesize( $zip_path ),
					'update_uri'             => 'https://github.com/example/target-slug',
				)
			);
			$db          = ( new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' ) )->getValue( $updater );
			$valid_token = $db->acquire();
			self::assertIsString( $valid_token );
			( new \ReflectionProperty( NativePackageUpdater::class, 'descriptor' ) )->setValue( $updater, $descriptor );
			( new \ReflectionProperty( NativePackageUpdater::class, 'lock_token' ) )->setValue( $updater, $valid_token );
			( new \ReflectionProperty( NativePackageUpdater::class, 'lock_owned' ) )->setValue( $updater, true );
			$pending->begin( $zip_path, $dir, $identity, $proof->to_array(), false );
			if ( ! defined( 'FS_METHOD' ) ) {
				define( 'FS_METHOD', 'direct' );
			}

			$foreign = $updater->filter_pre_unzip_file( true, $zip_path, '/tmp/dest', array(), 0.0 );
			self::assertInstanceOf( \WP_Error::class, $foreign );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_unzip_result', $foreign->get_error_code() );

			// Re-arm pending state (clear_pending removed the archive and dir on foreign refusal) to exercise the CHECKCONS rejection path.
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Recreate fixture directory cleared by foreign-$pre refusal.
				mkdir( $dir, 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite polyglot ZIP fixture for second filter_pre_unzip_file assertion.
			file_put_contents( $zip_path, $local . $central . $eocd );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match OwnedArchiveStore read-only mode so CHECKCONS check is reached.
			chmod( $zip_path, 0400 );
			clearstatcache( true, $zip_path );
			$identity2 = $archive_store->stat_identity( $zip_path, $descriptor, (int) filesize( $zip_path ) );
			self::assertIsArray( $identity2 );
			$valid_token2 = $db->acquire();
			self::assertIsString( $valid_token2 );
			( new \ReflectionProperty( NativePackageUpdater::class, 'lock_token' ) )->setValue( $updater, $valid_token2 );
			( new \ReflectionProperty( NativePackageUpdater::class, 'lock_owned' ) )->setValue( $updater, true );
			$pending->begin( $zip_path, $dir, $identity2, $proof->to_array(), false );

			$res = $updater->filter_pre_unzip_file( null, $zip_path, '/tmp/dest', array(), 0.0 );
			self::assertInstanceOf( \WP_Error::class, $res );
			self::assertSame( 'ran_wp_release_updater_archive_unreadable', $res->get_error_code() );
		} finally {
			if ( file_exists( $zip_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore write bit before unlinking fixture ZIP.
				chmod( $zip_path, 0600 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture ZIP.
				unlink( $zip_path );
			}
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup fixture dir.
				rmdir( $dir );
			}
		}
	}

	public function test_standalone_post_move_failure_retains_lock_until_shutdown_and_crash_guard_restores(): void {
		$updater                          = $this->make_updater( 'plugin' );
		$upgrader                         = new \Plugin_Upgrader();
		list( $backup, $extra, $options ) = $this->scenario_context( 'plugin', false );

		// Part 1: standalone post-move failure retains auto_updater.lock until finalize_pending_install() at shutdown.
		$db_lock = ( new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' ) )->getValue( $updater );
		$fake_db = ( new \ReflectionProperty( $db_lock, 'wpdb' ) )->getValue( $db_lock );
		$token   = '1000.' . str_repeat( '2', 27 );
		$fake_db->seed_option( 'auto_updater.lock', $token );
		( new \ReflectionProperty( NativePackageUpdater::class, 'lock_token' ) )->setValue( $updater, $token );
		( new \ReflectionProperty( NativePackageUpdater::class, 'lock_owned' ) )->setValue( $updater, true );
		( new \ReflectionProperty( NativePackageUpdater::class, 'temp_backup_upgrader' ) )->setValue( $updater, $upgrader );
		$pending = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater );
		( new \ReflectionProperty( $pending, 'active' ) )->setValue( $pending, true );
		( new \ReflectionProperty( $pending, 'staging_verified' ) )->setValue( $pending, true );

		$this->record_moved_backup( $upgrader, $backup );
		$this->queue_failed_restore( $upgrader, $backup );

		$err = $updater->capture_install_package_result( new \WP_Error( 'copy_failed', 'Copy failed after move.' ), $extra );
		self::assertInstanceOf( \WP_Error::class, $err );
		// Lock must STILL be held while Core's shutdown:10 restore_temp_backup is pending.
		self::assertArrayHasKey( 'auto_updater.lock', $fake_db->rows() );

		// Shutdown runs restore_temp_backup (10), delete_temp_backup (100), then finalize_pending_install (PHP_INT_MAX) which releases lock.
		do_action( 'shutdown' );
		self::assertSame( array( $backup ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		self::assertSame( array(), $fake_db->rows() );

		// Part 2: mid-copy abort where Core moved temp_backups but never scheduled shutdown:10 restore_temp_backup.
		$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
		$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
		$updater2  = $this->make_updater( 'plugin' );
		$upgrader2 = new \Plugin_Upgrader();
		$this->record_moved_backup( $upgrader2, $backup );
		( new \ReflectionProperty( NativePackageUpdater::class, 'temp_backup_upgrader' ) )->setValue( $updater2, $upgrader2 );
		( new \ReflectionProperty( NativePackageUpdater::class, 'pending_temp_backup' ) )->setValue( $updater2, $backup );
		$pending2 = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater2 );
		( new \ReflectionProperty( $pending2, 'active' ) )->setValue( $pending2, true );
		( new \ReflectionProperty( $pending2, 'staging_verified' ) )->setValue( $pending2, true );

		$updater2->recover_aborted_temp_backup();
		self::assertSame( array( $backup ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		unset( $options );
	}

	public function test_standalone_bulk_post_move_failure_settles_multi_run_lock_for_sibling_item(): void {
		$shared_db = new FakeOptionDatabase();
		$updater_a = $this->make_updater( 'plugin', $shared_db, 'managed-a' );
		$updater_b = $this->make_updater( 'plugin', $shared_db, 'managed-b' );
		$upgrader  = new \Plugin_Upgrader();
		$backup_a  = array(
			'slug' => 'managed-a',
			'src'  => '/tmp/plugins',
			'dir'  => 'plugins',
		);
		$extra_a   = array(
			'plugin'      => 'managed-a/managed-a.php',
			'type'        => 'plugin',
			'action'      => 'update',
			'temp_backup' => $backup_a,
		);

		$lock_a = ( new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' ) )->getValue( $updater_a );
		$token  = $lock_a->acquire_multi_run();
		self::assertIsString( $token );
		( new \ReflectionProperty( NativePackageUpdater::class, 'lock_token' ) )->setValue( $updater_a, $token );
		( new \ReflectionProperty( NativePackageUpdater::class, 'lock_owned' ) )->setValue( $updater_a, true );
		( new \ReflectionProperty( NativePackageUpdater::class, 'lock_multi_run' ) )->setValue( $updater_a, true );
		( new \ReflectionProperty( NativePackageUpdater::class, 'temp_backup_upgrader' ) )->setValue( $updater_a, $upgrader );
		$pending_a = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater_a );
		( new \ReflectionProperty( $pending_a, 'active' ) )->setValue( $pending_a, true );
		( new \ReflectionProperty( $pending_a, 'staging_verified' ) )->setValue( $pending_a, true );
		( new \ReflectionProperty( $pending_a, 'multi_run' ) )->setValue( $pending_a, true );

		$this->record_moved_backup( $upgrader, $backup_a );
		$this->queue_failed_restore( $upgrader, $backup_a );

		$err = $updater_a->capture_install_package_result( new \WP_Error( 'copy_failed', 'Copy failed after move.' ), $extra_a );
		self::assertInstanceOf( \WP_Error::class, $err );
		// Lock stays held until shutdown, AND multi-run state is settled so managed-b can acquire it.
		self::assertArrayHasKey( 'auto_updater.lock', $shared_db->rows() );
		// Calling refresh() or re-entering pre-download on managed-a before shutdown must NOT release its deferred lock.
		self::assertFalse( $updater_a->refresh() );
		$retry = $updater_a->filter_pre_download( false, 'ran-wp-release-updater:invalid', $upgrader, $extra_a );
		self::assertInstanceOf( \WP_Error::class, $retry );
		self::assertArrayHasKey( 'auto_updater.lock', $shared_db->rows() );

		$lock_b  = ( new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' ) )->getValue( $updater_b );
		$token_b = $lock_b->acquire_multi_run();
		self::assertSame( $token, $token_b );
		$lock_b->mark_multi_run_settled( $token_b );
		self::assertTrue( $lock_b->release_multi_run( $token_b ) );
		// managed-a still holds refcount 1 until shutdown restore finishes.
		self::assertArrayHasKey( 'auto_updater.lock', $shared_db->rows() );

		do_action( 'shutdown' );
		self::assertSame( array( $backup_a ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		self::assertSame( array(), $shared_db->rows() );
	}

	public function test_bulk_crash_guard_restores_only_aborted_item_without_rolling_back_or_double_restoring_siblings(): void {
		$backup_alpha = array(
			'slug' => 'alpha-plugin',
			'src'  => '/tmp/plugins',
			'dir'  => 'plugins',
		);
		$backup_beta  = array(
			'slug' => 'beta-plugin',
			'src'  => '/tmp/plugins',
			'dir'  => 'plugins',
		);

		// Case 1: alpha succeeded in the same bulk run; beta aborted mid-copy. Only beta may be restored.
		$upgrader1 = new \Plugin_Upgrader();
		$this->record_moved_backup( $upgrader1, $backup_alpha );
		$this->record_moved_backup( $upgrader1, $backup_beta );
		$updater_beta1 = $this->make_updater( 'plugin', null, 'beta-plugin' );
		( new \ReflectionProperty( NativePackageUpdater::class, 'temp_backup_upgrader' ) )->setValue( $updater_beta1, $upgrader1 );
		( new \ReflectionProperty( NativePackageUpdater::class, 'pending_temp_backup' ) )->setValue( $updater_beta1, $backup_beta );
		$pending1 = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater_beta1 );
		( new \ReflectionProperty( $pending1, 'active' ) )->setValue( $pending1, true );
		( new \ReflectionProperty( $pending1, 'staging_verified' ) )->setValue( $pending1, true );

		$updater_beta1->recover_aborted_temp_backup();
		self::assertSame( array( $backup_beta ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		self::assertSame( array(), $this->read_temp_restores( $upgrader1 ) );

		// Case 2: alpha failed post-move (already in $temp_restores + shutdown:10), then beta aborted mid-copy.
		// Crash guard at shutdown:9 must restore ONLY beta; Core shutdown:10 must restore ONLY alpha (no skip, no double restore).
		$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
		$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
		$upgrader2 = new \Plugin_Upgrader();
		$this->record_moved_backup( $upgrader2, $backup_alpha );
		$this->queue_failed_restore( $upgrader2, $backup_alpha );
		$this->record_moved_backup( $upgrader2, $backup_beta );
		$updater_beta2 = $this->make_updater( 'plugin', null, 'beta-plugin' );
		( new \ReflectionProperty( NativePackageUpdater::class, 'temp_backup_upgrader' ) )->setValue( $updater_beta2, $upgrader2 );
		( new \ReflectionProperty( NativePackageUpdater::class, 'pending_temp_backup' ) )->setValue( $updater_beta2, $backup_beta );
		$pending2 = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater_beta2 );
		( new \ReflectionProperty( $pending2, 'active' ) )->setValue( $pending2, true );
		( new \ReflectionProperty( $pending2, 'staging_verified' ) )->setValue( $pending2, true );
		add_action( 'shutdown', array( $updater_beta2, 'recover_aborted_temp_backup' ), 9, 0 );

		do_action( 'shutdown' );
		self::assertSame( array( $backup_beta, $backup_alpha ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
	}

	public function test_standalone_exact_install_holds_lock_through_rollback_and_reports_restore_failure(): void {
		$script = sys_get_temp_dir() . '/ran-exact-standalone-lock-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/tests/Support/FakeOptionDatabase.php';
require $argv[1] . '/tests/Support/ControllableReleaseAdapter.php';

$GLOBALS['ran_hooks'] = array();
$GLOBALS['ran_doing'] = null;
function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['ran_hooks'][ $hook ][ $priority ][] = array( 'cb' => $callback, 'args' => $args );
	ksort( $GLOBALS['ran_hooks'][ $hook ], SORT_NUMERIC );
	return true;
}
function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $args );
}
function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
	foreach ( $GLOBALS['ran_hooks'][ $hook ][ $priority ] ?? array() as $idx => $entry ) {
		if ( $entry['cb'] === $callback ) {
			unset( $GLOBALS['ran_hooks'][ $hook ][ $priority ][ $idx ] );
			return true;
		}
	}
	return false;
}
function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
	return remove_filter( $hook, $callback, $priority );
}
function has_action( string $hook, mixed $callback = false ): bool {
	foreach ( $GLOBALS['ran_hooks'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			if ( false === $callback || $entry['cb'] === $callback ) {
				return true;
			}
		}
	}
	return false;
}
function doing_action( ?string $hook = null ): bool {
	return null === $hook ? null !== $GLOBALS['ran_doing'] : $GLOBALS['ran_doing'] === $hook;
}
function apply_filters( string $hook, mixed $value, mixed ...$extra ): mixed {
	foreach ( $GLOBALS['ran_hooks'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			$args  = array_slice( array_merge( array( $value ), $extra ), 0, $entry['args'] );
			$value = ( $entry['cb'] )( ...$args );
		}
	}
	return $value;
}
function do_action( string $hook, mixed ...$extra ): void {
	$prev                 = $GLOBALS['ran_doing'];
	$GLOBALS['ran_doing'] = $hook;
	try {
		foreach ( $GLOBALS['ran_hooks'][ $hook ] ?? array() as $entries ) {
			foreach ( $entries as $entry ) {
				$args = array_slice( $extra, 0, $entry['args'] );
				( $entry['cb'] )( ...$args );
			}
		}
	} finally {
		$GLOBALS['ran_doing'] = $prev;
	}
}
function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
function get_filesystem_method(): string { return 'direct'; }
function get_temp_dir(): string { return $GLOBALS['ran_tmp'] . DIRECTORY_SEPARATOR; }
function wp_tempnam( string $f = '' ): string { unset( $f ); return (string) tempnam( $GLOBALS['ran_tmp'], 'ran-ex-' ); }
function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
function delete_site_transient( string $t ): bool { unset( $t ); return true; }

class WP_Error {
	public function __construct( private string $code, private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}
class WP_Upgrader_Skin { public mixed $result = null; }
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin { public function flush_output(): void {} }
class WP_Upgrader {
	public mixed $result = null;
	public function __construct( public WP_Upgrader_Skin $skin ) {}
	public function restore_temp_backup(): bool|WP_Error {
		$GLOBALS['ran_lock_during_restore'] = array_key_exists( 'auto_updater.lock', $GLOBALS['ran_db']->rows() );
		return $GLOBALS['ran_fail_restore'] ? new WP_Error( 'fs_temp_backup_restore', 'Restore failed.' ) : true;
	}
	public function delete_temp_backup(): bool { return true; }
}
class Plugin_Upgrader extends WP_Upgrader {
	public function bulk_upgrade( array $plugins ): array {
		$plugin = $plugins[0];
		$extra  = array( 'plugin' => $plugin, 'type' => 'plugin', 'action' => 'update' );
		$cached = apply_filters( 'site_transient_update_plugins', (object) array( 'response' => array() ) );
		$token  = $cached->response[ $plugin ]->package ?? '';
		$owned  = apply_filters( 'upgrader_pre_download', false, $token, $this, $extra );
		if ( ! is_string( $owned ) ) {
			return array( $plugin => $owned );
		}
		$unzip = apply_filters( 'pre_unzip_file', null, $owned, $GLOBALS['ran_tmp'], array(), 0.0 );
		if ( $unzip instanceof WP_Error ) {
			return array( $plugin => $unzip );
		}
		$pre = apply_filters( 'upgrader_pre_install', true, $extra );
		if ( $pre instanceof WP_Error ) {
			return array( $plugin => $pre );
		}
		$source = apply_filters( 'upgrader_source_selection', $GLOBALS['ran_staged'], $GLOBALS['ran_tmp'], $this, $extra );
		if ( $source instanceof WP_Error ) {
			return array( $plugin => $source );
		}
		// Simulate post-move copy_failed: Core schedules shutdown:10 restore_temp_backup and filters install_package_result.
		add_action( 'shutdown', array( $this, 'restore_temp_backup' ), 10, 0 );
		add_action( 'shutdown', array( $this, 'delete_temp_backup' ), 100, 0 );
		$err = apply_filters( 'upgrader_install_package_result', new WP_Error( 'copy_failed', 'Copy failed.' ), $extra );
		return array( $plugin => $err );
	}
}

$root = sys_get_temp_dir() . '/ran-ex-standalone-' . bin2hex( random_bytes( 6 ) );
register_shutdown_function(
	static function () use ( $root ): void {
		if ( ! is_dir( $root ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@chmod( $item->getPathname(), 0600 );
				@unlink( $item->getPathname() );
			}
		}
		@rmdir( $root );
	}
);
mkdir( $root . '/installed/pkg', 0700, true );
mkdir( $root . '/staged/pkg', 0700, true );
mkdir( $root . '/tmp', 0700, true );
$hdr1 = "<?php\n/*\nPlugin Name: Pkg\nVersion: 1.0.0\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/example/pkg\n*/\n";
$hdr2 = "<?php\n/*\nPlugin Name: Pkg\nVersion: 2.0.0\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/example/pkg\n*/\n";
file_put_contents( $root . '/installed/pkg/pkg.php', $hdr1 );
file_put_contents( $root . '/staged/pkg/pkg.php', $hdr2 );
$zip_path = $root . '/pkg-2.0.0.zip';
$zip      = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'pkg/pkg.php', $hdr2 );
$zip->close();
$sha  = (string) hash_file( 'sha256', $zip_path );
$size = (int) filesize( $zip_path );

$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
	array(
		'artifact_filename'          => 'pkg-2.0.0.zip',
		'artifact_identity'          => 'asset:2',
		'artifact_sha256'            => $sha,
		'artifact_size'              => $size,
		'assurance_facts'            => array(
			'exact_artifact_identity'       => true,
			'exact_commit_identity'         => true,
			'exact_reacquisition_supported' => true,
			'exact_release_identity'        => true,
			'provenance_verified'           => false,
			'publication_immutable'         => true,
			'repository_identity_stable'    => true,
			'trusted_digest_source'         => true,
		),
		'canonical_update_uri'       => 'https://github.com/example/pkg',
		'channel'                    => 'stable',
		'commit_identity'            => str_repeat( 'a', 40 ),
		'installed_package_identity' => 'pkg/pkg.php',
		'prerelease'                 => false,
		'provider_code'              => 'github',
		'release_identity'           => 'rel:2',
		'repository_identity'        => '101',
		'repository_locator'         => 'example/pkg',
		'tag'                        => 'v2.0.0',
		'target_type'                => 'plugin',
		'version'                    => '2.0.0',
	)
);

$out = array();
foreach ( array( 'restore_ok' => false, 'restore_fail' => true ) as $mode => $fail_restore ) {
	$GLOBALS['ran_hooks']               = array();
	$GLOBALS['ran_tmp']                 = $root . '/tmp';
	$GLOBALS['ran_staged']              = $root . '/staged/pkg';
	$GLOBALS['ran_fail_restore']        = $fail_restore;
	$GLOBALS['ran_lock_during_restore'] = null;
	$db                                 = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 );
	$GLOBALS['ran_db']                  = $db;
	$adapter                            = new \RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter( $descriptor, $zip_path, $root . '/tmp' );
	$updater                            = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
		array(
			'installed_directory'        => $root . '/installed/pkg',
			'headers'                    => array(
				'Author'      => 'A',
				'Description' => 'D',
				'Name'        => 'Pkg',
				'PluginURI'   => 'https://github.com/example/pkg',
				'RequiresPHP' => '8.2',
				'RequiresWP'  => '6.5',
				'UpdateURI'   => 'https://github.com/example/pkg',
				'Version'     => '1.0.0',
			),
			'installed_package_identity' => 'pkg/pkg.php',
			'policy'                     => 'manual',
			'target_type'                => 'plugin',
			'update_uri'                 => 'https://github.com/example/pkg',
		),
		array(
			'canonical_repository_locator' => 'example/pkg',
			'canonical_update_uri'         => 'https://github.com/example/pkg',
			'installed_package_identity'   => 'pkg/pkg.php',
			'maximum_artifact_bytes'       => 52428800,
			'network_id'                   => 1,
			'php_runtime_version'          => '8.2.0',
			'provider_code'                => 'github',
			'release_channel'              => 'stable',
			'stable_repository_identity'   => '101',
			'target_type'                  => 'plugin',
			'theme_template'               => '',
			'update_policy'                => 'manual',
			'wordpress_runtime_version'    => '6.5.0',
		),
		$adapter,
		$db,
		array(
			'archive_root'               => 'pkg',
			'configuration_update_uri'   => 'https://github.com/example/pkg',
			'header_file'                => 'pkg.php',
			'installed_package_identity' => 'pkg/pkg.php',
			'maximum_artifact_bytes'     => 52428800,
			'metadata_name'              => 'Pkg',
			'offer_update_uri'           => 'https://github.com/example/pkg',
			'php_runtime_version'        => '8.2.0',
			'provider_code'              => 'github',
			'repository_identity'        => '101',
			'repository_locator'         => 'example/pkg',
			'staged_package_update_uri'  => 'https://github.com/example/pkg',
			'target_type'                => 'plugin',
			'theme_template'             => '',
			'wordpress_runtime_version'  => '6.5.0',
		),
		new \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator()
	);
	$updater->register();
	$report = $updater->filter_install_exact_release(
		null,
		'plugin',
		'pkg/pkg.php',
		'rel:2',
		'v2.0.0',
		'2.0.0',
		false,
		array(
			'artifact_identity' => 'asset:2',
			'artifact_sha256'   => $sha,
			'installed_version' => '1.0.0',
		)
	);
	$lock_after_return = array_key_exists( 'auto_updater.lock', $db->rows() );
	do_action( 'shutdown' );
	$lock_after_shutdown = array_key_exists( 'auto_updater.lock', $db->rows() );
	$out[ $mode ]        = array(
		'report'              => $report,
		'lock_during_restore' => $GLOBALS['ran_lock_during_restore'],
		'lock_after_return'   => $lock_after_return,
		'lock_after_shutdown' => $lock_after_shutdown,
	);
}
echo json_encode( $out, JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated standalone exact-install lock custody script.
		file_put_contents( $script, $code );
		$output = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated standalone exact-install lock proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $output, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$res = json_decode( implode( "\n", $output ), true, 32, JSON_THROW_ON_ERROR );

		// When synchronous rollback succeeds, lock was held during restore and released before return.
		self::assertTrue( $res['restore_ok']['lock_during_restore'] );
		self::assertFalse( $res['restore_ok']['lock_after_return'] );
		self::assertFalse( $res['restore_ok']['lock_after_shutdown'] );
		self::assertSame( 'failed', $res['restore_ok']['report']['status'] );
		self::assertSame( 'unverified_install_result', $res['restore_ok']['report']['code'] );
		self::assertFalse( $res['restore_ok']['report']['finalization_pending'] );
		self::assertSame( 'released', $res['restore_ok']['report']['finalization']['lease'] );

		// When synchronous rollback fails (WP_Error), report backup_restore_pending and keep lock held until shutdown.
		self::assertTrue( $res['restore_fail']['lock_during_restore'] );
		self::assertTrue( $res['restore_fail']['lock_after_return'] );
		self::assertFalse( $res['restore_fail']['lock_after_shutdown'] );
		self::assertSame( 'pending', $res['restore_fail']['report']['status'] );
		self::assertSame( 'backup_restore_pending', $res['restore_fail']['report']['code'] );
		self::assertTrue( $res['restore_fail']['report']['finalization_pending'] );
		self::assertNull( $res['restore_fail']['report']['finalization'] );
	}

	/** @param array{slug:string,src:string,dir:string} $backup */
	private function record_moved_backup( \WP_Upgrader $upgrader, array $backup ): void {
		$property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' );
		$current  = $property->getValue( $upgrader );
		$list     = is_array( $current ) ? $current : array();
		$list[]   = $backup;
		$property->setValue( $upgrader, $list );
	}

	/** @param array{slug:string,src:string,dir:string} $backup */
	private function queue_failed_restore( \WP_Upgrader $upgrader, array $backup ): void {
		$property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_restores' );
		$current  = $property->getValue( $upgrader );
		$list     = is_array( $current ) ? $current : array();
		$list[]   = $backup;
		$property->setValue( $upgrader, $list );
		add_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10, 0 ); // @phpstan-ignore return.void (Mirror WordPress Core WP_Upgrader::run() shutdown hook registration.)
		add_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100, 0 ); // @phpstan-ignore return.void (Mirror WordPress Core WP_Upgrader::run() shutdown hook registration.)
	}

	/** @return list<array<string,mixed>> */
	private function read_temp_restores( \WP_Upgrader $upgrader ): array {
		$value = ( new \ReflectionProperty( \WP_Upgrader::class, 'temp_restores' ) )->getValue( $upgrader );
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/** @return array{0:array{slug:string,src:string,dir:string},1:array<string,mixed>,2:array{is_multi:bool,hook_extra:array<string,mixed>}} */
	private function scenario_context( string $type, bool $is_multi ): array {
		$backup = array(
			'slug' => 'target-slug',
			'src'  => '/tmp/' . $type . 's',
			'dir'  => $type . 's',
		);
		$extra  = array(
			$type         => 'plugin' === $type ? 'target-slug/target-slug.php' : 'target-slug',
			'type'        => $type,
			'action'      => 'update',
			'temp_backup' => $backup,
		);
		return array(
			$backup,
			$extra,
			array(
				'is_multi'   => $is_multi,
				'hook_extra' => $extra,
			),
		);
	}

	private function make_updater( string $type, ?FakeOptionDatabase $database = null, string $slug = 'target-slug' ): NativePackageUpdater {
		$identity = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$uri      = 'https://github.com/example/' . $slug;
		$headers  = array_combine(
			array( 'Author', 'Description', 'Name', 'PluginURI', 'RequiresPHP', 'RequiresWP', 'UpdateURI', 'Version' ),
			array( 'Fixture', 'Fixture', 'Target Fixture', $uri, '8.2', '6.5', $uri, '1.0.0' )
		);
		$config   = array_combine(
			array( 'headers', 'installed_directory', 'installed_package_identity', 'policy', 'target_type', 'update_uri' ),
			array( $headers, '/tmp/' . $type . 's/' . $slug, $identity, 'automatic', $type, $uri )
		);
		$binding  = array_combine(
			array( 'canonical_repository_locator', 'canonical_update_uri', 'installed_package_identity', 'maximum_artifact_bytes', 'network_id', 'php_runtime_version', 'provider_code', 'release_channel', 'stable_repository_identity', 'target_type', 'theme_template', 'update_policy', 'wordpress_runtime_version' ),
			array( 'example/' . $slug, $uri, $identity, 52_428_800, 1, '8.2.0', 'github', 'stable', '101', $type, '', 'automatic', '6.5.0' )
		);
		$policy   = array_combine(
			array( 'archive_root', 'header_file', 'theme_template' ),
			array( $slug, 'plugin' === $type ? $slug . '.php' : 'style.css', '' )
		);
		$adapter  = new class() implements ReleaseAdapter {
			public function list_releases( array $conditional = array() ): array {
				unset( $conditional );
				return array( 'candidates' => array() );
			}
			public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
				unset( $release_identity, $expected_tag );
				throw new \RuntimeException( 'Unexpected inspect call.' );
			}
			public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
				unset( $descriptor );
				throw new \RuntimeException( 'Unexpected acquire call.' );
			}
		};
		$updater  = NativePackageUpdater::from_configuration( $config, $binding, $adapter, $database ?? new FakeOptionDatabase(), $policy, new PackageIdentityValidator() );
		self::assertInstanceOf( NativePackageUpdater::class, $updater );
		return $updater;
	}
}
