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
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress Core shutdown hook dispatch.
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
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress Core shutdown hook dispatch.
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
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress Core shutdown hook dispatch.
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
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress Core shutdown hook dispatch.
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
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress Core shutdown hook dispatch.
		do_action( 'shutdown' );
		self::assertSame( array(), $GLOBALS['ran_wp_release_updater_test_tbd_restored'] );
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
