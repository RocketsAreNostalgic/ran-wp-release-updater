<?php

// wp eval-file wraps this fixture before execution, so strict_types cannot lead.

use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

require_once dirname( __DIR__, 2 ) . '/Support/provider-dns-stub.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

( static function (): void {
	$mode        = (string) getenv( 'RAN_UPDATER_TBD_MODE' );
	$output      = (string) getenv( 'RAN_UPDATER_TBD_OUTPUT' );
	$plugin_zip  = (string) getenv( 'RAN_UPDATER_TBD_PLUGIN_ZIP' );
	$sibling_zip = (string) getenv( 'RAN_UPDATER_TBD_SIBLING_ZIP' );
	$theme_zip   = (string) getenv( 'RAN_UPDATER_TBD_THEME_ZIP' );
	if ( '' === $mode || '' === $output || ! is_file( $plugin_zip ) || ! is_file( $sibling_zip ) || ! is_file( $theme_zip ) ) {
		throw new RuntimeException( 'Temp-backup disarm fixture inputs are invalid.' );
	}

	$is_theme = 'single-theme' === $mode;
	$type     = $is_theme ? 'theme' : 'plugin';
	$slug     = $is_theme ? 'tbd-theme' : 'tbd-plugin';
	$identity = $is_theme ? 'tbd-theme' : 'tbd-plugin/tbd-plugin.php';
	$archive  = $is_theme ? $theme_zip : $plugin_zip;
	$live     = $is_theme ? get_theme_root() . '/tbd-theme/style.css' : WP_PLUGIN_DIR . '/tbd-plugin/tbd-plugin.php';
	$backup   = WP_CONTENT_DIR . '/upgrade-temp-backup/' . ( $is_theme ? 'themes' : 'plugins' ) . '/' . $slug;
	$sibling  = WP_PLUGIN_DIR . '/tbd-sibling/tbd-sibling.php';

	$read_bytes = static function ( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect exact local package bytes in the disposable WordPress site.
		$bytes = file_get_contents( $path );
		if ( ! is_string( $bytes ) ) {
			throw new RuntimeException( 'Could not read fixture file.' );
		}
		return $bytes;
	};

	$live_before    = $read_bytes( $live );
	$sibling_before = $read_bytes( $sibling );
	$stale_bytes    = $live_before . "\n// STALE_BACKUP_SENTINEL\n";
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed stale upgrade-temp-backup sentinel before upgrade runs.
	if ( ! wp_mkdir_p( $backup ) || false === file_put_contents( $backup . '/' . basename( $live ), $stale_bytes ) ) {
		throw new RuntimeException( 'Could not seed stale upgrade-temp-backup fixture.' );
	}

	$api     = 'https://api.github.com/repos/tbd-fixture/' . $slug;
	$asset   = array_combine( array( 'id', 'name', 'size', 'state', 'digest' ), array( 601, basename( $archive ), filesize( $archive ), 'uploaded', 'sha256:' . hash_file( 'sha256', $archive ) ) );
	$release = array_combine(
		array( 'id', 'tag_name', 'draft', 'prerelease', 'immutable', 'published_at', 'html_url', 'assets' ),
		array( 501, 'v2.0.0', false, false, true, '2026-10-25T00:00:00Z', 'https://github.com/tbd-fixture/' . $slug . '/releases/tag/v2.0.0', array( $asset ) )
	);
	add_filter(
		'pre_http_request',
		static function ( mixed $pre, array $args, string $url ) use ( $api, $archive, $release ): array|WP_Error {
			unset( $pre );
			$filename = null;
			if ( $api === $url ) {
				$body = wp_json_encode( array( 'id' => 701 ) );
			} elseif ( $api . '/releases?per_page=20&page=1' === $url ) {
				$body = wp_json_encode( array( $release ) );
			} elseif ( $api . '/releases/501' === $url ) {
				$body = wp_json_encode( $release );
			} elseif ( $api . '/commits/v2.0.0' === $url ) {
				$body = str_repeat( 'a', 40 );
			} elseif ( $api . '/releases/assets/601' === $url && true === ( $args['stream'] ?? false ) && is_string( $args['filename'] ?? null ) && copy( $archive, $args['filename'] ) ) {
				$filename = $args['filename'];
				$body     = '';
			} else {
				return new WP_Error( 'tbd_http_denied', 'Unexpected HTTP request.' );
			}
			return array(
				'body'     => $body,
				'headers'  => array(),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'filename' => $filename,
			);
		},
		PHP_INT_MAX,
		3
	);

	$header      = PackageIdentityValidator::parse_header( $live_before, $type );
	$declaration = array_combine(
		array( 'installed_file', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'update_policy', 'maximum_artifact_bytes', 'credential_resolver', 'descriptor_admission' ),
		array( $live, $type, 'tbd-fixture/' . $slug, '701', 'stable', 'automatic-plugin' === $mode ? 'automatic' : 'manual', 52_428_800, null, null )
	);
	$composition = GitHubReleaseSource::compose_from_declaration(
		$declaration,
		array(
			'archive_root' => $slug,
			'header_file'  => basename( $live ),
		),
		static fn (): array => $header,
		$identity,
		1,
		null
	);
	$updater     = $composition['native'] ?? null;
	if ( ! $updater instanceof NativePackageUpdater ) {
		throw new RuntimeException( 'Could not compose NativePackageUpdater for temp-backup disarm fixture.' );
	}
	$updater->register();

	if ( $is_theme ) {
		$theme_headers = array(
			'UpdateURI' => 'https://github.com/tbd-fixture/' . $slug,
			'Version'   => '1.0.0',
		);
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Exercise native WordPress hostname-specific theme update hook.
		$offer = apply_filters( 'update_themes_github.com', false, $theme_headers, $identity, array() );
	} else {
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Exercise native WordPress hostname-specific plugin update hook.
		$offer = apply_filters( 'update_plugins_github.com', false, get_plugin_data( $live, false, false ), $identity, array() );
	}
	if ( ! is_array( $offer ) || ! is_string( $offer['package'] ?? null ) ) {
		throw new RuntimeException( 'Fixture did not produce a signed native update offer.' );
	}

	$state = (object) array(
		'upgrader'                => null,
		'block_backup_move'       => 'fs-temp-backup-move' === $mode,
		'restore_hook_after_run'  => null,
		'observed_raw_error_code' => null,
	);

	add_filter(
		'upgrader_pre_download',
		static function ( mixed $reply, string $package, WP_Upgrader $upgrader, array $extra ) use ( $type, $identity, $backup, $state ): mixed {
			unset( $package );
			if ( ( $extra[ $type ] ?? null ) !== $identity ) {
				return $reply;
			}
			$state->upgrader = $upgrader;
			if ( $state->block_backup_move && is_string( $reply ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deterministically induce Core fs_temp_backup_move on the disposable backup target.
				$GLOBALS['wp_filesystem'] = new class( $backup, $state ) extends WP_Filesystem_Direct {
					public function __construct( private string $backup_path, private stdClass $state ) {
						parent::__construct( null );
					}
					public function delete( $file, $recursive = false, $type = false ) {
						if ( $this->state->block_backup_move && rtrim( (string) $file, '/\\' ) === $this->backup_path ) {
							return false;
						}
						return parent::delete( $file, $recursive, $type );
					}
					public function move( $source, $destination, $overwrite = false ) {
						if ( $this->state->block_backup_move && rtrim( (string) $destination, '/\\' ) === $this->backup_path ) {
							return false;
						}
						return parent::move( $source, $destination, $overwrite );
					}
				};
			}
			return $reply;
		},
		PHP_INT_MAX,
		4
	);

	add_filter(
		'upgrader_install_package_result',
		static function ( mixed $result, array $extra ) use ( $type, $identity, $state ): mixed {
			if ( ( $extra[ $type ] ?? null ) === $identity && $result instanceof WP_Error ) {
				$state->observed_raw_error_code = (string) $result->get_error_code();
				// Re-enable filesystem moves after move_to_temp_backup_dir() fails so an undisarmed shutdown restore would visibly corrupt live code.
				$state->block_backup_move = false;
			}
			return $result;
		},
		PHP_INT_MIN + 1,
		2
	);

	if ( 'single-plugin' === $mode ) {
		// Tamper the staged header before NativePackageUpdater::filter_source_selection() runs so Booster's own native refusal triggers.
		add_filter(
			'upgrader_source_selection',
			static function ( mixed $source, string $remote_source, mixed $upgrader, array $extra ) use ( $identity ): mixed {
				unset( $remote_source, $upgrader );
				if ( is_string( $source ) && ( $extra['plugin'] ?? null ) === $identity ) {
					$staged = rtrim( $source, '/\\' ) . '/tbd-plugin.php';
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper staged disposable header to trigger staged_package_identity_invalid.
					file_put_contents( $staged, "<?php\n/*\nPlugin Name: Tampered\nVersion: 9.9.9\n*/\n" );
				}
				return $source;
			},
			0,
			4
		);
	} elseif ( in_array( $mode, array( 'single-theme', 'bulk-shared-upgrader', 'automatic-plugin' ), true ) ) {
		add_filter(
			'upgrader_pre_install',
			static function ( mixed $response, array $extra ) use ( $type, $identity ): mixed {
				if ( ( $extra[ $type ] ?? null ) === $identity ) {
					return new WP_Error( 'tbd_pre_install_refusal', 'Refused before Core moves temp backup.' );
				}
				return $response;
			},
			0,
			2
		);
	}

	if ( in_array( $mode, array( 'bulk-shared-upgrader', 'post-move-managed-restore' ), true ) ) {
		$post_fail_target = 'post-move-managed-restore' === $mode ? $identity : 'tbd-sibling/tbd-sibling.php';
		add_filter(
			'upgrader_post_install',
			static function ( mixed $response, array $extra ) use ( $post_fail_target ): mixed {
				if ( ( $extra['plugin'] ?? null ) === $post_fail_target ) {
					return new WP_Error( 'tbd_post_move_failure', 'Injected post-move failure after Core moved backup.' );
				}
				return $response;
			},
			PHP_INT_MAX,
			2
		);
	}

	$skin = $is_theme
		? new class() extends Theme_Upgrader_Skin {
			public function feedback( $feedback, ...$args ): void {
				unset( $feedback, $args );
			}
		}
		: new class() extends Bulk_Plugin_Upgrader_Skin {
			public function flush_output(): void {}
			public function feedback( $feedback, ...$args ): void {
				unset( $feedback, $args );
			}
		};

	if ( $is_theme ) {
		set_site_transient( 'update_themes', (object) array( 'response' => array( $identity => $offer ) ) );
		$upgrader = new Theme_Upgrader( $skin );
		ob_start();
		try {
			$upgrader->upgrade( $identity );
		} finally {
			ob_end_clean();
		}
		$state->upgrader = $upgrader;
	} elseif ( 'bulk-shared-upgrader' === $mode ) {
		set_site_transient(
			'update_plugins',
			(object) array(
				'response' => array(
					'tbd-sibling/tbd-sibling.php' => (object) array(
						'plugin'      => 'tbd-sibling/tbd-sibling.php',
						'slug'        => 'tbd-sibling',
						'new_version' => '2.0.0',
						'package'     => $sibling_zip,
					),
					$identity                     => (object) array_merge( $offer, array( 'plugin' => $identity ) ),
				),
			)
		);
		$upgrader = new Plugin_Upgrader( $skin );
		ob_start();
		try {
			$upgrader->bulk_upgrade( array( 'tbd-sibling/tbd-sibling.php', $identity ) );
		} finally {
			ob_end_clean();
		}
		$state->upgrader = $upgrader;
	} elseif ( 'automatic-plugin' === $mode ) {
		/** @var object{slug:string,plugin:string,new_version:string,package:string,autoupdate?:bool}&\stdClass $item */
		$item = (object) array_merge( $offer, array( 'plugin' => $identity ) );
		set_site_transient( 'update_plugins', (object) array( 'response' => array( $identity => $item ) ) );
		WP_Upgrader::create_lock( 'auto_updater' );
		add_action(
			'wp_maybe_auto_update',
			static function () use ( $item ): void {
				$auto = new WP_Automatic_Updater();
				ob_start();
				try {
					$result     = $auto->update( 'plugin', $item );
					$auto_entry = (object) array(
						'item'   => $item,
						'result' => $result,
					);
					do_action( 'automatic_updates_complete', array( 'plugin' => array( $auto_entry ) ) );
				} finally {
					ob_end_clean();
				}
			},
			10,
			0
		);
		do_action( 'wp_maybe_auto_update' );
		WP_Upgrader::release_lock( 'auto_updater' );
	} elseif ( 'post-move-managed-restore' === $mode ) {
		set_site_transient( 'update_plugins', (object) array( 'response' => array( $identity => (object) array_merge( $offer, array( 'plugin' => $identity ) ) ) ) );
		$upgrader = new Plugin_Upgrader( $skin );
		ob_start();
		try {
			$upgrader->bulk_upgrade( array( $identity ) );
		} finally {
			ob_end_clean();
		}
		$state->upgrader = $upgrader;
	} else {
		set_site_transient( 'update_plugins', (object) array( 'response' => array( $identity => (object) array_merge( $offer, array( 'plugin' => $identity ) ) ) ) );
		$upgrader = new Plugin_Upgrader( $skin );
		ob_start();
		try {
			$upgrader->upgrade( $identity );
		} finally {
			ob_end_clean();
		}
		$state->upgrader = $upgrader;
	}

	$state->restore_hook_after_run = $state->upgrader instanceof WP_Upgrader
		? has_action( 'shutdown', array( $state->upgrader, 'restore_temp_backup' ) )
		: null;

	// Verify final on-disk state after Core's shutdown priority 10 (restore) and 100 (delete) have executed.
	add_action(
		'shutdown',
		static function () use ( $mode, $output, $live, $live_before, $sibling, $sibling_before, $state, $read_bytes, $updater ): void {
			$live_after    = $read_bytes( $live );
			$sibling_after = $read_bytes( $sibling );
			$outcome       = $updater->status()['last_native_outcome'] ?? null;
			$checks        = array(
				'live_intact'             => $live_after === $live_before,
				'stale_not_restored'      => ! str_contains( $live_after, 'STALE_BACKUP_SENTINEL' ),
				'sibling_bulk_restored'   => 'bulk-shared-upgrader' !== $mode || $sibling_after === $sibling_before,
				'restore_hook_as_expect'  => in_array( $mode, array( 'bulk-shared-upgrader', 'post-move-managed-restore' ), true )
					? 10 === $state->restore_hook_after_run
					: false === $state->restore_hook_after_run,
				'native_refusal_observed' => 'single-plugin' !== $mode || 'ran_wp_release_updater_staged_package_identity_invalid' === $state->observed_raw_error_code,
				'raw_move_error_observed' => 'fs-temp-backup-move' !== $mode || 'fs_temp_backup_move' === $state->observed_raw_error_code,
				'post_move_outcome'       => 'post-move-managed-restore' !== $mode || ( is_array( $outcome ) && 'verified_success' !== ( $outcome['outcome'] ?? null ) ),
			);
			$proof         = array(
				'mode'                    => $mode,
				'pass'                    => ! in_array( false, $checks, true ),
				'checks'                  => $checks,
				'restore_hook_after_run'  => $state->restore_hook_after_run,
				'observed_raw_error_code' => $state->observed_raw_error_code,
				'last_native_outcome'     => $outcome,
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit bounded machine-readable proof JSON after shutdown.
			file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		},
		PHP_INT_MAX,
		0
	);
} )();
