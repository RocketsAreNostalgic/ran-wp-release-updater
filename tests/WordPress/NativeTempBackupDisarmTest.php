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
		$pending2 = ( new \ReflectionProperty( NativePackageUpdater::class, 'pending_install' ) )->getValue( $updater2 );
		( new \ReflectionProperty( $pending2, 'active' ) )->setValue( $pending2, true );
		( new \ReflectionProperty( $pending2, 'staging_verified' ) )->setValue( $pending2, true );

		$updater2->recover_aborted_temp_backup();
		self::assertSame( array( $backup ), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
		unset( $options );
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

	private function make_updater( string $type ): NativePackageUpdater {
		$identity = 'plugin' === $type ? 'target-slug/target-slug.php' : 'target-slug';
		$uri      = 'https://github.com/example/target-slug';
		$headers  = array_combine(
			array( 'Author', 'Description', 'Name', 'PluginURI', 'RequiresPHP', 'RequiresWP', 'UpdateURI', 'Version' ),
			array( 'Fixture', 'Fixture', 'Target Fixture', $uri, '8.2', '6.5', $uri, '1.0.0' )
		);
		$config   = array_combine(
			array( 'headers', 'installed_directory', 'installed_package_identity', 'policy', 'target_type', 'update_uri' ),
			array( $headers, '/tmp/' . $type . 's/target-slug', $identity, 'automatic', $type, $uri )
		);
		$binding  = array_combine(
			array( 'canonical_repository_locator', 'canonical_update_uri', 'installed_package_identity', 'maximum_artifact_bytes', 'network_id', 'php_runtime_version', 'provider_code', 'release_channel', 'stable_repository_identity', 'target_type', 'theme_template', 'update_policy', 'wordpress_runtime_version' ),
			array( 'example/target-slug', $uri, $identity, 52_428_800, 1, '8.2.0', 'github', 'stable', '101', $type, '', 'automatic', '6.5.0' )
		);
		$policy   = array_combine(
			array( 'archive_root', 'header_file', 'theme_template' ),
			array( 'target-slug', 'plugin' === $type ? 'target-slug.php' : 'style.css', '' )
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
		$updater  = NativePackageUpdater::from_configuration( $config, $binding, $adapter, new FakeOptionDatabase(), $policy, new PackageIdentityValidator() );
		self::assertInstanceOf( NativePackageUpdater::class, $updater );
		return $updater;
	}
}
