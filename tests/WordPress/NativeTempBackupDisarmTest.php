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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match private read-only archive fixture mode.
		chmod( $zip_path, 0400 );
		clearstatcache( true, $zip_path );
		try {
			$attempt    = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
			$descriptor = IdentityDescriptor::create(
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
			$identity   = \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::stat_identity( $zip_path, $descriptor, (int) filesize( $zip_path ) );
			self::assertIsArray( $identity );
			$custody_stat = \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::read_stat( $zip_path );
			self::assertIsArray( $custody_stat );
			$artifact    = new TemporaryArtifact( $zip_path, (string) hash_file( 'sha256', $zip_path ), $custody_stat );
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
			$attempt->bind_lock( $valid_token, true, false );
			$attempt->begin( $artifact, $zip_path, $identity, $proof->to_array(), false );
			if ( ! defined( 'FS_METHOD' ) ) {
				define( 'FS_METHOD', 'direct' );
			}

			$foreign = $updater->filter_pre_unzip_file( true, $zip_path, '/tmp/dest', array(), 0.0 );
			self::assertInstanceOf( \WP_Error::class, $foreign );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_unzip_result', $foreign->get_error_code() );

			// Re-arm attempt state (clear_pending removed the archive on foreign refusal) to exercise the CHECKCONS rejection path.
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Recreate fixture directory cleared by foreign-$pre refusal.
				mkdir( $dir, 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite polyglot ZIP fixture for second filter_pre_unzip_file assertion.
			file_put_contents( $zip_path, $local . $central . $eocd );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match read-only mode so CHECKCONS check is reached.
			chmod( $zip_path, 0400 );
			clearstatcache( true, $zip_path );
			$identity2 = \RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt::stat_identity( $zip_path, $descriptor, (int) filesize( $zip_path ) );
			self::assertIsArray( $identity2 );
			$custody_stat2 = \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::read_stat( $zip_path );
			self::assertIsArray( $custody_stat2 );
			$artifact2    = new TemporaryArtifact( $zip_path, (string) hash_file( 'sha256', $zip_path ), $custody_stat2 );
			$valid_token2 = $db->acquire();
			self::assertIsString( $valid_token2 );
			$attempt->bind_lock( $valid_token2, true, false );
			$attempt->begin( $artifact2, $zip_path, $identity2, $proof->to_array(), false );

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

		// Part 1: standalone post-move failure retains auto_updater.lock until finalize_pending_install() at shutdown (and requires real non-symlink restored directory).
		$real_pkg_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-tbd-real-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real installed target directory to prove confirmed deferred restore releases lock.
		mkdir( $real_pkg_dir, 0700, true );
		try {
			$updater = $this->make_updater( 'plugin', null, 'target-slug', $real_pkg_dir );
			$db_lock = ( new \ReflectionProperty( NativePackageUpdater::class, 'updater_lock' ) )->getValue( $updater );
			$fake_db = ( new \ReflectionProperty( $db_lock, 'wpdb' ) )->getValue( $db_lock );
			$token   = '1000.' . str_repeat( '2', 27 );
			$fake_db->seed_option( 'auto_updater.lock', $token );
			$attempt = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
			$attempt->bind_lock( $token, true, false );
			$attempt->set_backup_context( $upgrader );
			( new \ReflectionProperty( $attempt, 'active' ) )->setValue( $attempt, true );
			( new \ReflectionProperty( $attempt, 'staging_verified' ) )->setValue( $attempt, true );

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
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean synthetic target directory.
			rmdir( $real_pkg_dir );
		}

		// Part 2: mid-copy abort where Core moved temp_backups but never scheduled shutdown:10 restore_temp_backup.
		$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
		$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
		$updater2  = $this->make_updater( 'plugin' );
		$upgrader2 = new \Plugin_Upgrader();
		$this->record_moved_backup( $upgrader2, $backup );
		$attempt2 = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater2 );
		$attempt2->set_backup_context( $upgrader2, $backup );
		( new \ReflectionProperty( $attempt2, 'active' ) )->setValue( $attempt2, true );
		( new \ReflectionProperty( $attempt2, 'staging_verified' ) )->setValue( $attempt2, true );

		$updater2->recover_aborted_temp_backup();
		self::assertSame( array( $backup ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		unset( $options );
	}

	public function test_standalone_bulk_post_move_failure_settles_multi_run_lock_for_sibling_item(): void {
		$shared_db = new FakeOptionDatabase();
		$dir_a     = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-tbd-a-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real target directory for bulk deferred-shutdown restore check.
		mkdir( $dir_a, 0700, true );
		try {
			$updater_a = $this->make_updater( 'plugin', $shared_db, 'managed-a', $dir_a );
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
			$attempt_a = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater_a );
			$attempt_a->bind_lock( $token, true, true );
			$attempt_a->set_backup_context( $upgrader );
			( new \ReflectionProperty( $attempt_a, 'active' ) )->setValue( $attempt_a, true );
			( new \ReflectionProperty( $attempt_a, 'staging_verified' ) )->setValue( $attempt_a, true );
			( new \ReflectionProperty( $attempt_a, 'multi_run' ) )->setValue( $attempt_a, true );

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
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean synthetic bulk target directory.
			rmdir( $dir_a );
		}
	}

	public function test_deferred_shutdown_retains_lock_when_restored_directory_is_missing_or_symlinked(): void {
		$tmp_root    = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-tbd-verify-' . bin2hex( random_bytes( 6 ) );
		$real_target = $tmp_root . '/real-dir';
		$link_target = $tmp_root . '/link-dir';
		$missing_dir = $tmp_root . '/missing-dir';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directory for symlink target control.
		mkdir( $real_target, 0700, true );
		symlink( $real_target, $link_target );
		try {
			foreach ( array(
				'missing' => array( $missing_dir, true ),
				'symlink' => array( $link_target, true ),
				'real'    => array( $real_target, false ),
			) as $label => [$target_dir, $expect_retained] ) {
				$GLOBALS['ran_wp_release_updater_test_tbd_hooks']    = array();
				$GLOBALS['ran_wp_release_updater_test_tbd_restored'] = array();
				list( $backup, $extra )                              = $this->scenario_context( 'plugin', false );
				$db      = new FakeOptionDatabase();
				$updater = $this->make_updater( 'plugin', $db, 'target-slug', $target_dir );
				$token   = '1000.' . str_repeat( '4', 27 );
				$db->seed_option( 'auto_updater.lock', $token );
				$upgrader = new \Plugin_Upgrader();
				$attempt  = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
				$attempt->bind_lock( $token, true, false );
				$attempt->set_backup_context( $upgrader );
				( new \ReflectionProperty( $attempt, 'active' ) )->setValue( $attempt, true );
				( new \ReflectionProperty( $attempt, 'staging_verified' ) )->setValue( $attempt, true );
				$this->record_moved_backup( $upgrader, $backup );
				$this->queue_failed_restore( $upgrader, $backup );

				$updater->capture_install_package_result( new \WP_Error( 'copy_failed', 'Copy failed.' ), $extra );
				self::assertArrayHasKey( 'auto_updater.lock', $db->rows(), $label . ' before shutdown' );
				do_action( 'shutdown' );
				if ( $expect_retained ) {
					self::assertArrayHasKey( 'auto_updater.lock', $db->rows(), $label . ' must retain lock when restored dir is invalid' );
				} else {
					self::assertSame( array(), $db->rows(), $label . ' must release lock when restored dir exists' );
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean temporary restore-verification fixtures.
			unlink( $link_target ) && rmdir( $real_target ) && rmdir( $tmp_root );
		}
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
		$attempt1      = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater_beta1 );
		$attempt1->set_backup_context( $upgrader1, $backup_beta );
		( new \ReflectionProperty( $attempt1, 'active' ) )->setValue( $attempt1, true );
		( new \ReflectionProperty( $attempt1, 'staging_verified' ) )->setValue( $attempt1, true );

		// A rejected nested pre-download for this target must preserve pending_temp_backup for crash-guard recovery.
		$nested_error = $updater_beta1->filter_pre_download( false, \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::EXACT_TOKEN_PREFIX . 'nested', $upgrader1, array( 'plugin' => 'beta-plugin/beta-plugin.php' ) );
		self::assertInstanceOf( \WP_Error::class, $nested_error );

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
		$attempt2      = ( new \ReflectionProperty( NativePackageUpdater::class, 'attempt' ) )->getValue( $updater_beta2 );
		$attempt2->set_backup_context( $upgrader2, $backup_beta );
		( new \ReflectionProperty( $attempt2, 'active' ) )->setValue( $attempt2, true );
		( new \ReflectionProperty( $attempt2, 'staging_verified' ) )->setValue( $attempt2, true );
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
	public int $maint_on = 0;
	public int $maint_off = 0;
	public array $temp_backups = array();
	public array $temp_restores = array();
	public function __construct( public WP_Upgrader_Skin $skin ) {
		$GLOBALS['ran_last_upgrader'] = $this;
	}
	public function restore_temp_backup(): bool|WP_Error {
		$GLOBALS['ran_lock_during_restore'] = array_key_exists( 'auto_updater.lock', $GLOBALS['ran_db']->rows() );
		if ( in_array( $GLOBALS['ran_mode'], array( 'restore_missing_dir', 'throw_restore_missing_dir' ), true ) ) {
			@unlink( $GLOBALS['ran_installed_dir'] . '/pkg.php' );
			@rmdir( $GLOBALS['ran_installed_dir'] );
			return true;
		}
		if ( in_array( $GLOBALS['ran_mode'], array( 'restore_false', 'throw_restore_false' ), true ) ) {
			return false;
		}
		return 'restore_fail' === $GLOBALS['ran_mode'] ? new WP_Error( 'fs_temp_backup_restore', 'Restore failed.' ) : true;
	}
	public function delete_temp_backup(): bool { return true; }
	public function maintenance_mode( bool $enable = false ): void {
		if ( $enable ) {
			++$this->maint_on;
		} else {
			++$this->maint_off;
		}
	}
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
		if ( str_starts_with( $GLOBALS['ran_mode'], 'throw_' ) ) {
			$this->temp_backups = array( array( 'slug' => 'pkg', 'dir' => 'plugins' ) );
			throw new RuntimeException( 'Upgrader threw mid-copy.' );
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
foreach ( array( 'restore_ok', 'restore_fail', 'restore_false', 'restore_missing_dir', 'throw_restore_false', 'throw_restore_missing_dir' ) as $mode ) {
	if ( ! is_dir( $root . '/installed/pkg' ) ) {
		mkdir( $root . '/installed/pkg', 0700, true );
	}
	file_put_contents( $root . '/installed/pkg/pkg.php', $hdr1 );
	$GLOBALS['ran_hooks']               = array();
	$GLOBALS['ran_tmp']                 = $root . '/tmp';
	$GLOBALS['ran_staged']              = $root . '/staged/pkg';
	$GLOBALS['ran_installed_dir']       = $root . '/installed/pkg';
	$GLOBALS['ran_mode']                = $mode;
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
			'canonical_update_uri'       => 'https://github.com/example/pkg',
			'header_file'                => 'pkg.php',
			'installed_package_identity' => 'pkg/pkg.php',
			'maximum_artifact_bytes'     => 52428800,
			'metadata_name'              => 'Pkg',
			'php_runtime_version'        => '8.2.0',
			'provider_code'              => 'github',
			'repository_identity'        => '101',
			'repository_locator'         => 'example/pkg',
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
	$last_up   = $GLOBALS['ran_last_upgrader'] ?? null;
	$maint_on  = $last_up instanceof WP_Upgrader ? $last_up->maint_on : null;
	$maint_off = $last_up instanceof WP_Upgrader ? $last_up->maint_off : null;
	$lock_after_return = array_key_exists( 'auto_updater.lock', $db->rows() );
	do_action( 'shutdown' );
	$lock_after_shutdown = array_key_exists( 'auto_updater.lock', $db->rows() );
	$out[ $mode ]        = array(
		'report'              => $report,
		'lock_during_restore' => $GLOBALS['ran_lock_during_restore'],
		'lock_after_return'   => $lock_after_return,
		'lock_after_shutdown' => $lock_after_shutdown,
		'maint_on'            => $maint_on,
		'maint_off'           => $maint_off,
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

		// When synchronous rollback fails (WP_Error, false, missing restored folder, or unscheduled throw rollback), report backup_restore_pending, keep lock across shutdown, and enable .maintenance.
		self::assertSame( 0, $res['restore_ok']['maint_on'] );
		self::assertSame( 1, $res['restore_ok']['maint_off'] );
		foreach ( array( 'restore_fail', 'restore_false', 'restore_missing_dir', 'throw_restore_false', 'throw_restore_missing_dir' ) as $fail_mode ) {
			self::assertTrue( $res[ $fail_mode ]['lock_during_restore'], $fail_mode );
			self::assertTrue( $res[ $fail_mode ]['lock_after_return'], $fail_mode );
			self::assertTrue( $res[ $fail_mode ]['lock_after_shutdown'], $fail_mode );
			self::assertSame( 1, $res[ $fail_mode ]['maint_on'], $fail_mode );
			self::assertSame( 0, $res[ $fail_mode ]['maint_off'], $fail_mode );
			self::assertSame( 'pending', $res[ $fail_mode ]['report']['status'], $fail_mode );
			self::assertSame( 'backup_restore_pending', $res[ $fail_mode ]['report']['code'], $fail_mode );
			self::assertTrue( $res[ $fail_mode ]['report']['finalization_pending'], $fail_mode );
			self::assertNull( $res[ $fail_mode ]['report']['finalization'], $fail_mode );
		}
	}

	public function test_exact_install_crash_guard_and_unzip_file_use_ziparchive_refusal(): void {
		$script = sys_get_temp_dir() . '/ran-exact-crash-zip-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/tests/Support/FakeOptionDatabase.php';
require $argv[1] . '/tests/Support/ControllableReleaseAdapter.php';

$tmp_root = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-exact-crash-root-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp_root . '/plugins/demo', 0700, true );
file_put_contents( $tmp_root . '/plugins/demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 1.0.0\nUpdate URI: https://github.com/example/demo\n*/\n" );
define( 'ABSPATH', $tmp_root . '/' );
$GLOBALS['ran_tmp']        = $tmp_root;
$GLOBALS['ran_hooks']      = array();
$GLOBALS['ran_doing']      = null;
$GLOBALS['ran_use_zip']    = true;
$GLOBALS['ran_mode']       = 'restore_ok';
$GLOBALS['ran_restored']       = array();
$GLOBALS['ran_deleted']        = array();
$GLOBALS['ran_maint_off']      = 0;
$GLOBALS['ran_pre_unzip_calls'] = 0;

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
	if ( 'unzip_file_use_ziparchive' === $hook ) {
		return $GLOBALS['ran_use_zip'];
	}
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
		foreach ( array_keys( $GLOBALS['ran_hooks'][ $hook ] ?? array() ) as $priority ) {
			foreach ( $GLOBALS['ran_hooks'][ $hook ][ $priority ] ?? array() as $entry ) {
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
	public function __construct( private string $code, private string $message = '', private mixed $data = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): mixed { return $this->data; }
}
class WP_Upgrader_Skin { public mixed $result = null; }
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin { public function flush_output(): void {} }
class WP_Upgrader {
	public mixed $result = null;
	/** @var list<array<string,mixed>> */
	private array $temp_backups = array();
	/** @var list<array<string,mixed>> */
	private array $temp_restores = array();
	public function __construct( public WP_Upgrader_Skin $skin ) {}
	public function seed_backup( array $entry ): void { $this->temp_backups[] = $entry; }
	public function restore_temp_backup(): bool|WP_Error {
		$GLOBALS['ran_restored'] = array_merge( $GLOBALS['ran_restored'], $this->temp_restores );
		return 'restore_fail' === $GLOBALS['ran_mode'] ? new WP_Error( 'fs_temp_backup_restore', 'Restore failed.' ) : true;
	}
	public function delete_temp_backup(): bool {
		$GLOBALS['ran_deleted'] = array_merge( $GLOBALS['ran_deleted'], $this->temp_backups );
		return true;
	}
	public function maintenance_mode( bool $enable = false ): void {
		if ( ! $enable && is_file( ABSPATH . '.maintenance' ) ) {
			++$GLOBALS['ran_maint_off'];
			unlink( ABSPATH . '.maintenance' );
		}
	}
}
class Plugin_Upgrader extends WP_Upgrader {
	public function bulk_upgrade( array $plugins ): array {
		$plugin = $plugins[0];
		$backup = array( 'slug' => 'demo', 'src' => ABSPATH . 'plugins', 'dir' => 'plugins' );
		$extra  = array( 'plugin' => $plugin, 'type' => 'plugin', 'action' => 'update', 'temp_backup' => $backup );
		$cached = apply_filters( 'site_transient_update_plugins', (object) array( 'response' => array() ) );
		$token  = $cached->response[ $plugin ]->package ?? '';
		$owned  = apply_filters( 'upgrader_pre_download', false, $token, $this, $extra );
		if ( ! is_string( $owned ) ) {
			return array( $plugin => $owned );
		}
		if ( 'unzip_disabled' === $GLOBALS['ran_mode'] ) {
			$GLOBALS['ran_use_zip'] = false;
			++$GLOBALS['ran_pre_unzip_calls'];
			$unzip                  = apply_filters( 'pre_unzip_file', null, $owned, $GLOBALS['ran_tmp'], array(), 0.0 );
			$GLOBALS['ran_use_zip'] = true;
			return array( $plugin => $unzip );
		}
		++$GLOBALS['ran_pre_unzip_calls'];
		$unzip = apply_filters( 'pre_unzip_file', null, $owned, $GLOBALS['ran_tmp'], array(), 0.0 );
		if ( $unzip instanceof WP_Error ) {
			return array( $plugin => $unzip );
		}
		$staged = $GLOBALS['ran_tmp'] . '/staged-' . bin2hex( random_bytes( 3 ) ) . '/demo';
		mkdir( $staged, 0700, true );
		file_put_contents( $staged . '/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\nUpdate URI: https://github.com/example/demo\n*/\n" );
		$src = apply_filters( 'upgrader_source_selection', $staged, $GLOBALS['ran_tmp'], $this, $extra );
		if ( $src instanceof WP_Error ) {
			return array( $plugin => $src );
		}
		// Simulate WordPress Core moving live plugin to temp backup, creating .maintenance, scheduling shutdown:100 delete, and then aborting before install_package finishes.
		$this->seed_backup( $backup );
		file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
		add_action( 'shutdown', array( $this, 'delete_temp_backup' ), 100, 0 );
		if ( 'disarm_normal' === $GLOBALS['ran_mode'] ) {
			return array( $plugin => new WP_Error( 'copy_failed', 'non-fatal' ) );
		}
		// Simulate abrupt fatal termination jumping straight to shutdown hooks while run_exact_upgrade() never reached finally.
		do_action( 'shutdown' );
		return array( $plugin => false );
	}
}

$zip_path = $tmp_root . '/demo-2.0.0.zip';
$zip      = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'demo/demo.php', "<?php\n/*\nPlugin Name: Demo\nVersion: 2.0.0\nUpdate URI: https://github.com/example/demo\n*/\n" );
$zip->close();
$sha256 = (string) hash_file( 'sha256', $zip_path );
$size   = (int) filesize( $zip_path );

$make_case = static function ( string $mode, bool $disable_pre_download = false, ?string $seed_core_lock = null ) use ( $tmp_root, $zip_path, $sha256, $size ): array {
	$GLOBALS['ran_hooks']           = array();
	$GLOBALS['ran_restored']        = array();
	$GLOBALS['ran_deleted']         = array();
	$GLOBALS['ran_maint_off']       = 0;
	$GLOBALS['ran_pre_unzip_calls'] = 0;
	$GLOBALS['ran_mode']            = $mode;
	$GLOBALS['ran_use_zip']         = ! $disable_pre_download;
	if ( is_file( ABSPATH . '.maintenance' ) ) {
		unlink( ABSPATH . '.maintenance' );
	}
	$db = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase();
	if ( null !== $seed_core_lock ) {
		$db->seed_option( \RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock::CORE_OPTION_NAME, $seed_core_lock, 'off' );
	}
	$uri     = 'https://github.com/example/demo';
	$headers = array(
		'Author'      => 'Fixture',
		'Description' => 'Fixture',
		'Name'        => 'Demo',
		'PluginURI'   => $uri,
		'RequiresPHP' => '8.2',
		'RequiresWP'  => '6.5',
		'UpdateURI'   => $uri,
		'Version'     => '1.0.0',
	);
	$binding = array(
		'canonical_repository_locator' => 'example/demo',
		'canonical_update_uri'         => $uri,
		'installed_package_identity'   => 'demo/demo.php',
		'maximum_artifact_bytes'       => 52_428_800,
		'network_id'                   => 1,
		'php_runtime_version'          => '8.2.0',
		'provider_code'                => 'github',
		'release_channel'              => 'stable',
		'stable_repository_identity'   => '101',
		'target_type'                  => 'plugin',
		'theme_template'               => '',
		'update_policy'                => 'manual',
		'wordpress_runtime_version'    => '6.5.0',
	);
	$desc    = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
		array(
			'artifact_filename'          => 'demo-2.0.0.zip',
			'artifact_identity'          => 'asset-200',
			'artifact_sha256'            => $sha256,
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
			'canonical_update_uri'       => $uri,
			'channel'                    => 'stable',
			'commit_identity'            => str_repeat( 'a', 40 ),
			'installed_package_identity' => 'demo/demo.php',
			'prerelease'                 => false,
			'provider_code'              => 'github',
			'release_identity'           => 'rel-200',
			'repository_identity'        => '101',
			'repository_locator'         => 'example/demo',
			'tag'                        => 'v2.0.0',
			'target_type'                => 'plugin',
			'version'                    => '2.0.0',
		)
	);
	$adapter = new \RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter( $desc, $zip_path, $tmp_root );
	$admit_calls = 0;
	$descriptor_admission = 'exact_fence_throw' === $mode
		? static function () use ( &$admit_calls ): bool {
			return 1 === ++$admit_calls;
		}
		: null;
	$updater = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
		array(
			'headers'                    => $headers,
			'installed_directory'        => ABSPATH . 'plugins/demo',
			'installed_package_identity' => 'demo/demo.php',
			'policy'                     => 'manual',
			'target_type'                => 'plugin',
			'update_uri'                 => $uri,
		),
		$binding,
		$adapter,
		$db,
		array(
			'archive_root'               => 'demo',
			'canonical_update_uri'       => $uri,
			'header_file'                => 'demo.php',
			'installed_package_identity' => 'demo/demo.php',
			'maximum_artifact_bytes'     => 52_428_800,
			'metadata_name'              => 'Demo',
			'php_runtime_version'        => '8.2.0',
			'provider_code'              => 'github',
			'repository_identity'        => '101',
			'repository_locator'         => 'example/demo',
			'target_type'                => 'plugin',
			'theme_template'             => '',
			'wordpress_runtime_version'  => '6.5.0',
		),
		new \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator(),
		descriptor_admission: $descriptor_admission
	);
	$updater->register();
	if ( 'ordinary_zip_off' === $mode ) {
		$offer = $updater->filter_update(
			false,
			array( 'Version' => '1.0.0', 'UpdateURI' => $uri ),
			'demo/demo.php',
			array()
		);
		$err = $updater->filter_pre_download( false, $offer['package'], null, array( 'plugin' => 'demo/demo.php', 'type' => 'plugin', 'action' => 'update' ) );
		return array(
			'code'            => $err instanceof WP_Error ? $err->get_error_code() : null,
			'acquire_calls'   => $adapter->acquire_calls,
			'pre_unzip_calls' => $GLOBALS['ran_pre_unzip_calls'],
		);
	}
	if ( 'sibling_bulk' === $mode ) {
		$sibling = array( 'slug' => 'sibling', 'src' => ABSPATH . 'plugins', 'dir' => 'plugins' );
		$target  = array( 'slug' => 'demo', 'src' => ABSPATH . 'plugins', 'dir' => 'plugins' );
		$up      = new Plugin_Upgrader( new Bulk_Plugin_Upgrader_Skin() );
		$up->seed_backup( $sibling );
		$up->seed_backup( $target );
		file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
		add_action( 'shutdown', array( $up, 'restore_temp_backup' ), 10, 0 );
		$attempt = ( new ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
		$attempt->set_backup_context( $up, $target );
		( new ReflectionProperty( $attempt, 'active' ) )->setValue( $attempt, true );
		( new ReflectionProperty( $attempt, 'staging_verified' ) )->setValue( $attempt, true );
		$updater->recover_aborted_temp_backup();
		$remaining_backups = ( new ReflectionProperty( WP_Upgrader::class, 'temp_backups' ) )->getValue( $up );
		return array(
			'restored'          => $GLOBALS['ran_restored'],
			'deleted'           => $GLOBALS['ran_deleted'],
			'remaining_backups' => $remaining_backups,
			'maint_exists'      => is_file( ABSPATH . '.maintenance' ),
		);
	}
	if ( 'exact_fence_throw' === $mode ) {
		$observed = null;
		add_action(
			'ran_wp_release_updater_operation_failed_v1',
			static function ( array $payload ) use ( &$observed ): void {
				$observed = $payload;
				throw new RuntimeException( 'observer-boom' );
			},
			10,
			1
		);
		$caught = null;
		try {
			$updater->filter_install_exact_release(
				null,
				'plugin',
				'demo/demo.php',
				'rel-200',
				'v2.0.0',
				'2.0.0',
				false,
				array( 'artifact_identity' => 'asset-200', 'artifact_sha256' => $sha256, 'installed_version' => '1.0.0' )
			);
		} catch ( RuntimeException $error ) {
			$caught = $error->getMessage();
		}
		$attempt = ( new ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'attempt' ) )->getValue( $updater );
		$leaked  = array_values(
			array_filter(
				array_merge( $adapter->acquired_paths, glob( $tmp_root . '/ran-ex-*' ) ?: array() ),
				'is_file'
			)
		);
		return array(
			'caught'          => $caught,
			'admit_calls'     => $admit_calls,
			'acquire_calls'   => $adapter->acquire_calls,
			'observed_code'   => $observed['failure_code'] ?? null,
			'lock_present'    => array_key_exists( 'auto_updater.lock', $db->rows() ),
			'leaked_files'    => count( $leaked ),
			'exact_armed'     => null !== $attempt->exact(),
			'finalizer_armed' => has_action( 'shutdown', array( $updater, 'finalize_pending_install' ) ),
		);
	}
	$report = $updater->filter_install_exact_release(
		null,
		'plugin',
		'demo/demo.php',
		'rel-200',
		'v2.0.0',
		'2.0.0',
		false,
		array( 'artifact_identity' => 'asset-200', 'artifact_sha256' => $sha256, 'installed_version' => '1.0.0' )
	);
	$reason_before_refresh = $updater->last_failure_reason();
	$reason_after_refresh  = null;
	$reason_before_filter  = null;
	$reason_after_filter   = null;
	if ( null !== $seed_core_lock ) {
		$updater->refresh();
		$reason_after_refresh = $updater->last_failure_reason();
		$updater->filter_install_exact_release(
			null,
			'plugin',
			'demo/demo.php',
			'rel-200',
			'v2.0.0',
			'2.0.0',
			false,
			array( 'artifact_identity' => 'asset-200', 'artifact_sha256' => $sha256, 'installed_version' => '1.0.0' )
		);
		$reason_before_filter = $updater->last_failure_reason();
		$updater->filter_refresh_target( null, 'plugin', 'demo/demo.php' );
		$reason_after_filter = $updater->last_failure_reason();
	}
	return array(
		'code'                 => $report['code'] ?? null,
		'last_failure_reason'  => $reason_before_refresh,
		'reason_after_refresh' => $reason_after_refresh,
		'reason_before_filter' => $reason_before_filter,
		'reason_after_filter'  => $reason_after_filter,
		'pre_unzip_calls'      => $GLOBALS['ran_pre_unzip_calls'],
		'restored'             => count( $GLOBALS['ran_restored'] ),
		'deleted'              => count( $GLOBALS['ran_deleted'] ),
		'maint_exists'         => is_file( ABSPATH . '.maintenance' ),
		'maint_off'            => $GLOBALS['ran_maint_off'],
		'lock_present'         => array_key_exists( 'auto_updater.lock', $db->rows() ),
		'guard_armed'          => has_action( 'shutdown', array( $updater, 'recover_aborted_temp_backup' ) ),
	);
};

$results = array(
	'crash_ok'            => $make_case( 'restore_ok' ),
	'crash_fail'          => $make_case( 'restore_fail' ),
	'disarm_normal'       => $make_case( 'disarm_normal' ),
	'zip_off_pre_dl'      => $make_case( 'restore_ok', true ),
	'zip_off_pre_unzip'   => $make_case( 'unzip_disabled' ),
	'zip_off_ordinary'    => $make_case( 'ordinary_zip_off', true ),
	'sibling_bulk'        => $make_case( 'sibling_bulk' ),
	'exact_core_lock'     => $make_case( 'restore_ok', false, 'corrupted-core-lock' ),
	'exact_fence_throw'   => $make_case( 'exact_fence_throw' ),
);
echo json_encode( $results, JSON_THROW_ON_ERROR );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $e ) {
	$e->isDir() ? rmdir( $e->getPathname() ) : unlink( $e->getPathname() );
}
rmdir( $tmp_root );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated exact-install crash & ZipArchive proof script.
		file_put_contents( $script, $code );
		$output = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated exact-install crash & ZipArchive proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $output, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$res = json_decode( implode( "\n", $output ), true, 32, JSON_THROW_ON_ERROR );

		// 1. Confirmed shutdown:9 restore deletes consumed backup once, clears .maintenance, and releases lock.
		self::assertSame( 1, $res['crash_ok']['restored'] );
		self::assertSame( 1, $res['crash_ok']['deleted'] );
		self::assertFalse( $res['crash_ok']['maint_exists'] );
		self::assertSame( 1, $res['crash_ok']['maint_off'] );
		self::assertFalse( $res['crash_ok']['lock_present'] );

		// 2. Failed shutdown:9 restore detaches backup without deleting it (so shutdown:100 cannot wipe it), preserves .maintenance, and retains auto_updater.lock.
		self::assertSame( 1, $res['crash_fail']['restored'] );
		self::assertSame( 0, $res['crash_fail']['deleted'] );
		self::assertTrue( $res['crash_fail']['maint_exists'] );
		self::assertTrue( $res['crash_fail']['lock_present'] );

		// 3. Normal non-fatal return disarms shutdown:9 crash guard in run_exact_upgrade() finally.
		self::assertFalse( $res['disarm_normal']['guard_armed'] );

		// 4. unzip_file_use_ziparchive=false fails closed at BOTH pre_download (ordinary & exact, before pre_unzip_file runs) and pre_unzip_file.
		self::assertSame( 'archive_zip_extension_unavailable', $res['zip_off_pre_dl']['code'] );
		self::assertSame( 0, $res['zip_off_pre_dl']['pre_unzip_calls'] );
		self::assertSame( 'archive_zip_extension_unavailable', $res['zip_off_pre_unzip']['code'] );
		self::assertSame( 1, $res['zip_off_pre_unzip']['pre_unzip_calls'] );
		self::assertSame( 'ran_wp_release_updater_archive_zip_extension_unavailable', $res['zip_off_ordinary']['code'] );
		self::assertSame( 0, $res['zip_off_ordinary']['acquire_calls'] );

		// 5. Bulk shutdown recovery deletes only the target's consumed backup, keeps sibling backups intact, and keeps .maintenance while a sibling restore is pending.
		self::assertCount( 1, $res['sibling_bulk']['restored'] );
		self::assertSame( 'demo', $res['sibling_bulk']['restored'][0]['slug'] ?? null );
		self::assertCount( 1, $res['sibling_bulk']['deleted'] );
		self::assertSame( 'demo', $res['sibling_bulk']['deleted'][0]['slug'] ?? null );
		self::assertCount( 1, $res['sibling_bulk']['remaining_backups'] );
		self::assertSame( 'sibling', $res['sibling_bulk']['remaining_backups'][0]['slug'] ?? null );
		self::assertTrue( $res['sibling_bulk']['maint_exists'] );

		// 6. Exact-install pre-Core binding_fence_lost surfaces distinct lock failure reason, and both refresh paths clear it.
		self::assertSame( 'binding_fence_lost', $res['exact_core_lock']['code'] );
		self::assertSame( 'core_lock_invalid', $res['exact_core_lock']['last_failure_reason'] );
		self::assertNull( $res['exact_core_lock']['reason_after_refresh'] );
		self::assertSame( 'core_lock_invalid', $res['exact_core_lock']['reason_before_filter'] );
		self::assertNull( $res['exact_core_lock']['reason_after_filter'] );

		// 7. A throwing operation_failed_v1 listener on a pre-Core exact binding_fence_lost releases the acquired lock, discards staged archives, disarms, and propagates.
		self::assertSame( 'observer-boom', $res['exact_fence_throw']['caught'] );
		self::assertSame( 2, $res['exact_fence_throw']['admit_calls'] );
		self::assertSame( 1, $res['exact_fence_throw']['acquire_calls'] );
		self::assertSame( 'binding_fence_lost', $res['exact_fence_throw']['observed_code'] );
		self::assertFalse( $res['exact_fence_throw']['lock_present'] );
		self::assertSame( 0, $res['exact_fence_throw']['leaked_files'] );
		self::assertFalse( $res['exact_fence_throw']['exact_armed'] );
		self::assertFalse( $res['exact_fence_throw']['finalizer_armed'] );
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

	public function test_pre_move_fatal_maintenance_cleanup_and_shutdown_11_post_restore_verification(): void {
		$script = sys_get_temp_dir() . '/ran-premove-s11-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1] . '/tests/bootstrap.php';
require $argv[1] . '/tests/Support/FakeOptionDatabase.php';

$tmp_root = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-pms11-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp_root . '/wp-content/upgrade-temp-backup/plugins', 0700, true );
mkdir( $tmp_root . '/plugins/demo', 0700, true );
mkdir( $tmp_root . '/plugins/sibling', 0700, true );
define( 'ABSPATH', $tmp_root . '/' );
define( 'WP_CONTENT_DIR', $tmp_root . '/wp-content' );

$GLOBALS['ran_hooks'] = $GLOBALS['ran_deleted'] = array();
function add_action( string $h, mixed $cb, int $p = 10, int $a = 1 ): bool { $GLOBALS['ran_hooks'][ $h ][ $p ][] = array( 'cb' => $cb, 'a' => $a ); return true; }
function remove_action( string $h, mixed $cb, int $p = 10 ): bool { foreach ( $GLOBALS['ran_hooks'][ $h ][ $p ] ?? array() as $i => $e ) { if ( $e['cb'] === $cb ) { unset( $GLOBALS['ran_hooks'][ $h ][ $p ][ $i ] ); } } return true; }
function has_action( string $h, mixed $cb = false ): bool { foreach ( $GLOBALS['ran_hooks'][ $h ] ?? array() as $l ) { foreach ( $l as $e ) { if ( false === $cb || $e['cb'] === $cb ) { return true; } } } return false; }
function do_action( string $h, mixed ...$args ): void { $p = $GLOBALS['ran_hooks'][ $h ] ?? array(); ksort( $p ); foreach ( $p as $l ) { foreach ( $l as $e ) { ( $e['cb'] )( ...array_slice( $args, 0, $e['a'] ) ); } } }
function doing_action( ?string $h = null ): bool { unset( $h ); return false; }
function is_wp_error( mixed $v ): bool { return $v instanceof WP_Error; }
function get_filesystem_method(): string { return 'direct'; }
class WP_Error { public function __construct( private string $code, private string $msg = '', private mixed $data = null ) {} public function get_error_code(): string { return $this->code; } }
class WP_Upgrader {
	protected array $temp_backups = array(); protected array $temp_restores = array(); public bool $restore_ok = false;
	public function seed_backup( array $b ): void { $this->temp_backups[] = $b; }
	public function seed_restore( array $b ): void { $this->temp_restores[] = $b; }
	public function restore_temp_backup(): bool { if ( $this->restore_ok ) { foreach ( $this->temp_restores as $b ) { $p = WP_CONTENT_DIR . '/upgrade-temp-backup/' . $b['dir'] . '/' . $b['slug']; if ( is_dir( $p ) ) { rmdir( $p ); } } } return $this->restore_ok; }
	public function delete_temp_backup(): bool { foreach ( $this->temp_backups as $b ) { $GLOBALS['ran_deleted'][] = $b['slug']; $p = WP_CONTENT_DIR . '/upgrade-temp-backup/' . $b['dir'] . '/' . $b['slug']; if ( is_dir( $p ) ) { rmdir( $p ); } } return true; }
	public function maintenance_mode( bool $e = false ): void { if ( $e ) { file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' ); } elseif ( is_file( ABSPATH . '.maintenance' ) ) { unlink( ABSPATH . '.maintenance' ); } }
}
class Plugin_Upgrader extends WP_Upgrader {}
$desc = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create( array(
	'artifact_filename' => 'demo-2.0.0.zip', 'artifact_identity' => 'asset-2', 'artifact_sha256' => str_repeat( 'a', 64 ), 'artifact_size' => 100,
	'assurance_facts' => array( 'exact_artifact_identity' => true, 'exact_commit_identity' => true, 'exact_reacquisition_supported' => true, 'exact_release_identity' => true, 'provenance_verified' => false, 'publication_immutable' => true, 'repository_identity_stable' => true, 'trusted_digest_source' => true ),
	'canonical_update_uri' => 'https://updates.example.test/acme/demo', 'channel' => 'stable', 'commit_identity' => str_repeat( 'b', 40 ), 'installed_package_identity' => 'demo/demo.php',
	'prerelease' => false, 'provider_code' => 'neutral', 'release_identity' => 'rel-2', 'repository_identity' => '101', 'repository_locator' => 'acme/demo', 'tag' => 'v2.0.0', 'target_type' => 'plugin', 'version' => '2.0.0',
) );
$make = static function ( \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase $db, ?\Closure $on_inspect = null, string $slug = 'demo' ) use ( $tmp_root ): \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater {
	$uri = 'https://updates.example.test/acme/' . $slug; $id = $slug . '/' . $slug . '.php';
	$h   = array( 'Author' => 'A', 'Description' => 'D', 'Name' => $slug, 'PluginURI' => $uri, 'RequiresPHP' => '8.2', 'RequiresWP' => '6.5', 'UpdateURI' => $uri, 'Version' => '1.0.0' );
	$b   = array( 'canonical_repository_locator' => 'acme/' . $slug, 'canonical_update_uri' => $uri, 'installed_package_identity' => $id, 'maximum_artifact_bytes' => 52_428_800, 'network_id' => 1, 'php_runtime_version' => '8.2.0', 'provider_code' => 'neutral', 'release_channel' => 'stable', 'stable_repository_identity' => '101', 'target_type' => 'plugin', 'theme_template' => '', 'update_policy' => 'manual', 'wordpress_runtime_version' => '6.5.0' );
	$a   = new class( $on_inspect ) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
		public function __construct( private ?\Closure $on_inspect ) {}
		public function list_releases( array $c = array() ): array { unset( $c ); return array( 'candidates' => array() ); }
		public function inspect( string $id, ?string $tag = null ): \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor { if ( null !== $this->on_inspect ) { ( $this->on_inspect )(); } throw new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure( 'operation_failed' ); }
		public function acquire( \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $d ): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact { throw new \RuntimeException( 'unused' ); }
	};
	return \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration( array( 'headers' => $h, 'installed_directory' => $tmp_root . '/plugins/' . $slug, 'installed_package_identity' => $id, 'policy' => 'manual', 'target_type' => 'plugin', 'update_uri' => $uri ), $b, $a, $db, array( 'archive_root' => $slug, 'header_file' => $slug . '.php', 'theme_template' => '' ), new \RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator() );
};
$bh_prop = new ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'binding_hash' );
$att_p   = new ReflectionProperty( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, 'attempt' );
$set_p   = static function ( object $o, array $vals ): void { foreach ( $vals as $k => $v ) { ( new ReflectionProperty( $o, $k ) )->setValue( $o, $v ); } };
$extra   = array( 'plugin' => 'demo/demo.php', 'type' => 'plugin', 'action' => 'update', 'temp_backup' => array( 'slug' => 'demo', 'src' => $tmp_root . '/plugins', 'dir' => 'plugins' ) );

// 1. Pre-move fatal clears Core .maintenance (even after an earlier bulk item re-reads update_plugins), preserves operator/sibling .maintenance; refusal disarms shutdown:9.
$run_premove = static function ( bool $pre_existing, bool $sibling_restore, bool $bulk_reread = false ) use ( $make, $desc, $bh_prop, $extra ): array {
	$GLOBALS['ran_hooks'] = array();
	if ( is_file( ABSPATH . '.maintenance' ) ) { unlink( ABSPATH . '.maintenance' ); }
	if ( $pre_existing ) { file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' ); }
	$armed = false; $maint = true; $updater = null;
	$updater = $make( new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase(), static function () use ( &$armed, &$maint, &$updater ): void { $armed = has_action( 'shutdown', array( $updater, 'recover_aborted_temp_backup' ) ); $updater->recover_aborted_temp_backup(); $maint = is_file( ABSPATH . '.maintenance' ); } );
	$token = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::encode_token( $desc, (string) $bh_prop->getValue( $updater ) );
	$trans = (object) array( 'response' => array( 'demo/demo.php' => (object) array( 'package' => $token ) ) );
	$updater->filter_cached_update( $trans );
	$up = new Plugin_Upgrader(); $up->maintenance_mode( true );
	if ( $bulk_reread ) { $updater->filter_cached_update( $trans ); }
	if ( $sibling_restore ) { add_action( 'shutdown', array( $up, 'restore_temp_backup' ), 10, 0 ); }
	$updater->filter_pre_download( false, $token, $up, $extra );
	return array( 'armed' => $armed, 'maint' => $maint );
};
$core_fatal = $run_premove( false, false ); $bulk_fatal = $run_premove( false, false, true ); $operator_fatal = $run_premove( true, false ); $sibling_fatal = $run_premove( false, true );
$GLOBALS['ran_hooks'] = array();
$refuse_u = $make( new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase() );
$refuse_u->filter_pre_download( false, \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::encode_token( $desc, (string) $bh_prop->getValue( $refuse_u ) ), new Plugin_Upgrader(), $extra );
$refuse_disarmed = ! has_action( 'shutdown', array( $refuse_u, 'recover_aborted_temp_backup' ) );

// 2. shutdown:11 in real WordPress Core order (capture at :948 BEFORE Core seeds $temp_restores at :955 and shutdown hooks at :967) with a succeeding sibling target in the same bulk run (owned-lock, borrowed auto-update lock, and runtime-lost fail_and_disarm).
$run_s11 = static function ( bool $restore_ok, bool $lock_owned = true, bool $runtime_lost = false ) use ( $make, $extra, $tmp_root, $att_p, $set_p ): array {
	$GLOBALS['ran_hooks'] = $GLOBALS['ran_deleted'] = array();
	$demo_d = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/demo'; $sib_d = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/sibling';
	foreach ( array( $demo_d, $sib_d ) as $d ) { if ( ! is_dir( $d ) ) { mkdir( $d, 0700, true ); } }
	$db = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase(); $sib_u = $make( $db, null, 'sibling' ); $u = $make( $db );
	if ( $runtime_lost ) { $set_p( $u, array( 'operation_guard' => static fn (): bool => false ) ); }
	$t = '1000.' . str_repeat( '4', 27 ); $db->seed_option( 'auto_updater.lock', $t );
	$up = new Plugin_Upgrader(); $up->restore_ok = $restore_ok;
	$sib_b = array( 'slug' => 'sibling', 'src' => $tmp_root . '/plugins', 'dir' => 'plugins' ); $demo_b = array( 'slug' => 'demo', 'src' => $tmp_root . '/plugins', 'dir' => 'plugins' );
	$up->seed_backup( $sib_b ); $sib_att = $att_p->getValue( $sib_u ); $sib_att->set_backup_context( $up, $sib_b ); $set_p( $sib_att, array( 'active' => true, 'extraction_admitted' => true, 'staging_verified' => true ) );
	$sib_u->capture_install_package_result( array( 'destination' => $tmp_root . '/plugins/sibling' ), array( 'plugin' => 'sibling/sibling.php', 'type' => 'plugin', 'action' => 'update', 'temp_backup' => $sib_b ) );
	$up->seed_backup( $demo_b ); $att = $att_p->getValue( $u ); $att->bind_lock( $t, $lock_owned, false ); $att->set_backup_context( $up, $demo_b ); $set_p( $att, array( 'active' => true, 'staging_verified' => true ) );
	$u->capture_install_package_result( $runtime_lost ? array( 'destination' => $tmp_root . '/plugins/demo' ) : new WP_Error( 'copy_failed', 'Partial copy.' ), $extra );
	$up->seed_restore( $demo_b ); add_action( 'shutdown', array( $up, 'restore_temp_backup' ), 10, 0 ); add_action( 'shutdown', array( $up, 'delete_temp_backup' ), 100, 0 );
	do_action( 'shutdown' );
	return array( 'demo_exists' => is_dir( $demo_d ), 'sib_exists' => is_dir( $sib_d ), 'deleted' => $GLOBALS['ran_deleted'], 'locked' => array_key_exists( 'auto_updater.lock', $db->rows() ) );
};
$s11_fail = $run_s11( false ); $s11_auto = $run_s11( false, false ); $s11_lost = $run_s11( false, true, true ); $s11_ok = $run_s11( true );
echo json_encode( compact( 'core_fatal', 'bulk_fatal', 'operator_fatal', 'sibling_fatal', 'refuse_disarmed', 's11_fail', 's11_auto', 's11_lost', 's11_ok' ), JSON_THROW_ON_ERROR );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $e ) { $e->isDir() ? rmdir( $e->getPathname() ) : unlink( $e->getPathname() ); }
rmdir( $tmp_root );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated pre-move maintenance & shutdown:11 fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated pre-move maintenance & shutdown:11 proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertTrue( $res['core_fatal']['armed'] );
		self::assertFalse( $res['core_fatal']['maint'] );
		self::assertFalse( $res['bulk_fatal']['maint'] );
		self::assertTrue( $res['operator_fatal']['maint'] );
		self::assertTrue( $res['sibling_fatal']['maint'] );
		self::assertTrue( $res['refuse_disarmed'] );
		self::assertTrue( $res['s11_fail']['demo_exists'] );
		self::assertFalse( $res['s11_fail']['sib_exists'] );
		self::assertSame( array( 'sibling' ), $res['s11_fail']['deleted'] );
		self::assertTrue( $res['s11_fail']['locked'] );
		self::assertTrue( $res['s11_auto']['demo_exists'] );
		self::assertFalse( $res['s11_auto']['sib_exists'] );
		self::assertSame( array( 'sibling' ), $res['s11_auto']['deleted'] );
		self::assertTrue( $res['s11_lost']['demo_exists'] );
		self::assertFalse( $res['s11_lost']['sib_exists'] );
		self::assertSame( array( 'sibling' ), $res['s11_lost']['deleted'] );
		self::assertTrue( $res['s11_lost']['locked'] );
		self::assertFalse( $res['s11_ok']['demo_exists'] );
		self::assertFalse( $res['s11_ok']['locked'] );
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

	private function make_updater( string $type, ?FakeOptionDatabase $database = null, string $slug = 'target-slug', ?string $installed_directory = null ): NativePackageUpdater {
		$identity = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$uri      = 'https://github.com/example/' . $slug;
		$headers  = array_combine(
			array( 'Author', 'Description', 'Name', 'PluginURI', 'RequiresPHP', 'RequiresWP', 'UpdateURI', 'Version' ),
			array( 'Fixture', 'Fixture', 'Target Fixture', $uri, '8.2', '6.5', $uri, '1.0.0' )
		);
		$config   = array_combine(
			array( 'headers', 'installed_directory', 'installed_package_identity', 'policy', 'target_type', 'update_uri' ),
			array( $headers, $installed_directory ?? '/tmp/' . $type . 's/' . $slug, $identity, 'automatic', $type, $uri )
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
