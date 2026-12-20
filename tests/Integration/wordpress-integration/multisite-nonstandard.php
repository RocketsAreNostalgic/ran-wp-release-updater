<?php

// wp eval-file wraps this fixture before execution, so strict_types cannot lead.

use RAN\WPReleaseUpdater\V1\WordPress\WordPressUpdaterLock;

( static function (): void {
	$output = getenv( 'RAN_UPDATER_NETWORK_NONSTANDARD_OUTPUT' );
	if ( ! is_string( $output ) || '' === $output ) {
		throw new RuntimeException( 'Non-standard multisite output path is missing.' );
	}
	if ( ! is_multisite() ) {
		throw new RuntimeException( 'Non-standard multisite proof requires a multisite installation.' );
	}

	global $wpdb;
	$main_site_id  = (int) getenv( 'RAN_UPDATER_NONSTANDARD_MAIN_SITE_ID' );
	$child_site_id = (int) getenv( 'RAN_UPDATER_NONSTANDARD_CHILD_SITE_ID' );
	if ( $main_site_id <= 1 || $child_site_id <= 1 || $main_site_id === $child_site_id ) {
		throw new RuntimeException( 'Expected distinct non-1 main and child site IDs.' );
	}

	// Reassign network 1's main site to $main_site_id in wp_sitemeta so get_main_site_id(1) resolves to a non-1 site.
	$wpdb->update(
		$wpdb->sitemeta,
		array( 'meta_value' => (string) $main_site_id ),
		array(
			'site_id'  => 1,
			'meta_key' => 'main_site',
		)
	);
	clean_network_cache( 1 );
	if ( isset( $GLOBALS['current_site'] ) && $GLOBALS['current_site'] instanceof WP_Network ) {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Refresh disposable current_site cache after reassigning network 1 main_site.
		$GLOBALS['current_site'] = get_network( 1 );
	}

	$expected_table = $wpdb->get_blog_prefix( $main_site_id ) . 'options';
	$base_table     = $wpdb->base_prefix . 'options';
	$child_table    = $wpdb->get_blog_prefix( $child_site_id ) . 'options';

	$count_lock = static function ( string $table ) use ( $wpdb ): int {
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE option_name = %s',
				$table,
				WordPressUpdaterLock::OPTION_NAME
			)
		);
	};

	$read_lock_autoload = static function ( string $table ) use ( $wpdb ): ?string {
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT autoload FROM %i WHERE option_name = %s',
				$table,
				WordPressUpdaterLock::OPTION_NAME
			)
		);
		return is_string( $value ) ? $value : null;
	};

	$seed_stale_cache = static function ( int $target_blog, int $restore_blog ): void {
		wp_cache_switch_to_blog( $target_blog );
		wp_cache_set( WordPressUpdaterLock::OPTION_NAME, 'stale-cache-sentinel', 'options' );
		wp_cache_switch_to_blog( $restore_blog );
	};

	$read_blog_cache = static function ( int $target_blog, int $restore_blog ): mixed {
		wp_cache_switch_to_blog( $target_blog );
		$value = wp_cache_get( WordPressUpdaterLock::OPTION_NAME, 'options' );
		wp_cache_switch_to_blog( $restore_blog );
		return $value;
	};

	// Proof 1: Non-standard main site (BLOG_ID_CURRENT_SITE !== 1) executed from a child site.
	switch_to_blog( $child_site_id );
	$resolved_main_single = get_main_site_id( get_main_network_id() );
	$seed_stale_cache( $main_site_id, $child_site_id );
	$lock  = new WordPressUpdaterLock( $wpdb );
	$token = $lock->acquire();

	$nonstandard_checks = array(
		'main_site_is_non_one' => $resolved_main_single === $main_site_id,
		'acquired'             => is_string( $token ),
		'row_in_main_table'    => 1 === $count_lock( $expected_table ),
		'autoload_off'         => 'off' === $read_lock_autoload( $expected_table ),
		'zero_in_base_table'   => 0 === $count_lock( $base_table ),
		'zero_in_child_table'  => 0 === $count_lock( $child_table ),
		'main_cache_cleared'   => false === $read_blog_cache( $main_site_id, $child_site_id ),
		'verified'             => is_string( $token ) && $lock->verify( $token ),
		'released'             => is_string( $token ) && $lock->release( $token ),
		'cleaned_after'        => 0 === $count_lock( $expected_table ),
	);

	// Proof 2: Multi-network — secondary network 2 has main site $child_site_id, while main network 1 has main site $main_site_id.
	$wpdb->insert(
		$wpdb->site,
		array(
			'id'     => 2,
			'domain' => 'network2.test',
			'path'   => '/',
		)
	);
	$wpdb->insert(
		$wpdb->sitemeta,
		array(
			'site_id'    => 2,
			'meta_key'   => 'main_site',
			'meta_value' => (string) $child_site_id,
		)
	);
	clean_network_cache( 2 );
	$previous_network = $GLOBALS['current_site'] ?? null;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Switch disposable request context to secondary network 2 to prove cross-network lock alignment.
	$GLOBALS['current_site'] = get_network( 2 );
	try {
		$current_network_id        = get_current_network_id();
		$current_network_main_site = get_main_site_id();
		$canonical_main_network_id = get_main_network_id();
		$canonical_network_main    = get_main_site_id( $canonical_main_network_id );
		$seed_stale_cache( $main_site_id, $child_site_id );
		$multi_token = $lock->acquire();

		$multi_network_checks = array(
			'on_secondary_network'      => 2 === $current_network_id,
			'secondary_main_is_child'   => $current_network_main_site === $child_site_id,
			'main_network_is_one'       => 1 === $canonical_main_network_id,
			'canonical_main_is_non_one' => $canonical_network_main === $main_site_id,
			'acquired'                  => is_string( $multi_token ),
			'row_in_canonical_table'    => 1 === $count_lock( $expected_table ),
			'zero_in_secondary_table'   => 0 === $count_lock( $child_table ),
			'zero_in_base_table'        => 0 === $count_lock( $base_table ),
			'canonical_cache_cleared'   => false === $read_blog_cache( $main_site_id, $child_site_id ),
			'released'                  => is_string( $multi_token ) && $lock->release( $multi_token ),
			'cleaned_after'             => 0 === $count_lock( $expected_table ),
		);
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore original network global before finishing disposable proof.
		$GLOBALS['current_site'] = $previous_network;
		restore_current_blog();
	}

	$proof = array(
		'pass'               => ! in_array( false, $nonstandard_checks, true ) && ! in_array( false, $multi_network_checks, true ),
		'expected_table'     => $expected_table,
		'nonstandard_checks' => $nonstandard_checks,
		'multi_network'      => $multi_network_checks,
	);
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit bounded machine-readable proof JSON.
	file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
} )();
