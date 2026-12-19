<?php

// wp eval-file wraps this fixture before execution, so strict_types cannot lead.

require_once ABSPATH . 'wp-admin/includes/plugin.php';

( static function (): void {
	$read_input = static function ( string $name, bool $required = true ): string {
		$value = getenv( $name );
		if ( ! is_string( $value ) || '' === $value ) {
			if ( $required ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integration fixture contract error; escaping alters failure diagnostics.
				throw new RuntimeException( $name . ' is required.' );
			}
			return '';
		}
		return $value;
	};

	$mode                  = $read_input( 'RAN_UPDATER_MULTI_MODE' );
	$output                = $read_input( 'RAN_UPDATER_MULTI_OUTPUT' );
	$expected_winner       = $read_input( 'RAN_UPDATER_MULTI_WINNER', false );
	$expected_slugs_raw    = $read_input( 'RAN_UPDATER_MULTI_SLUGS' );
	$expected_candidates   = (int) $read_input( 'RAN_UPDATER_MULTI_CANDIDATES' );
	$expected_failure_code = $read_input( 'RAN_UPDATER_MULTI_FAILURE_CODE', false );
	$expected_slugs        = array_values( array_filter( explode( ',', $expected_slugs_raw ), static fn( string $slug ): bool => '' !== $slug ) );

	$native_callbacks = static function ( string $hook ): array {
		$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $registered instanceof WP_Hook ) {
			return array();
		}
		$found = array();
		foreach ( $registered->callbacks as $priority ) {
			foreach ( $priority as $entry ) {
				$callback = $entry['function'] ?? null;
				if ( is_array( $callback ) && is_object( $callback[0] ) && 'filter_update' === ( $callback[1] ?? null ) ) {
					$found[] = $callback[0];
				}
			}
		}
		return $found;
	};

	$callback_origins = static fn( array $callbacks ): array => array_map(
		static fn( object $callback ): string => (string) ( new ReflectionClass( $callback ) )->getFileName(),
		$callbacks
	);

	$broker = $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null;
	if ( ! is_object( $broker ) || ! is_callable( array( $broker, 'diagnostics' ) ) ) {
		throw new RuntimeException( 'Installed multi-consumer boot did not expose the request broker.' );
	}
	$diagnostics = $broker->diagnostics();
	if ( ! is_array( $diagnostics ) ) {
		throw new RuntimeException( 'Broker diagnostics did not return an array.' );
	}

	$raw_handles = $GLOBALS['ran_multi_handles'] ?? null;
	$handles     = is_array( $raw_handles ) ? $raw_handles : array();
	$raw_events  = $GLOBALS['ran_multi_runtime_failures'] ?? null;
	$events      = is_array( $raw_events ) ? $raw_events : array();
	$event_codes = array();
	foreach ( $events as $event ) {
		if ( is_array( $event ) && is_string( $event['code'] ?? null ) ) {
			$event_codes[] = $event['code'];
		}
	}

	$callbacks = $native_callbacks( 'update_plugins_github.com' );
	$origins   = $callback_origins( $callbacks );

	$handle_statuses = array();
	delete_site_transient( 'update_plugins' );
	foreach ( $expected_slugs as $slug ) {
		$handle = $handles[ $slug ] ?? null;
		if ( ! is_object( $handle ) || ! is_callable( array( $handle, 'status' ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integration fixture contract error; escaping alters failure diagnostics.
			throw new RuntimeException( 'Missing installed plugin handle for ' . $slug . '.' );
		}
		$status = $handle->status();
		if ( ! is_array( $status ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal integration fixture contract error; escaping alters failure diagnostics.
			throw new RuntimeException( 'Invalid status array for ' . $slug . '.' );
		}
		$handle_statuses[ $slug ] = $status;
	}

	if ( 'conflict' === $mode ) {
		$all_conflict = array() !== $expected_slugs;
		foreach ( $handle_statuses as $status ) {
			if ( 'protocol_conflict_inactive' !== ( $status['code'] ?? null ) || false !== ( $status['hooks_registered'] ?? null ) ) {
				$all_conflict = false;
			}
		}
		$diagnostic_codes = array();
		if ( is_array( $diagnostics['diagnostics'] ?? null ) ) {
			foreach ( $diagnostics['diagnostics'] as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['code'] ?? null ) ) {
					$diagnostic_codes[] = $entry['code'];
				}
			}
		}
		$proof = array(
			'mode'             => $mode,
			'diagnostics'      => $diagnostics,
			'callback_count'   => count( $callbacks ),
			'handle_statuses'  => $handle_statuses,
			'runtime_failures' => $events,
			'pass'             => 0 === count( $callbacks )
				&& 'conflict' === ( $diagnostics['state'] ?? null )
				&& in_array( 'protocol_conflict_inactive', $diagnostic_codes, true )
				&& $all_conflict
				&& ( '' === $expected_failure_code || in_array( $expected_failure_code, $event_codes, true ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write owned integration evidence file in exact JSON format.
		file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		return;
	}

	if ( ! in_array( $mode, array( 'active', 'mid_request_update' ), true ) ) {
		throw new RuntimeException( 'Multi-consumer mode is invalid.' );
	}

	$expected_root      = WP_PLUGIN_DIR . '/' . $expected_winner . '/vendor/rocketsarenostalgic/wp-release-updater';
	$expected_root_real = realpath( $expected_root );
	$expected_prefix    = ( is_string( $expected_root_real ) ? $expected_root_real : $expected_root ) . '/';
	$origins_ok         = array() !== $origins;
	foreach ( $origins as $origin ) {
		$origin_real = realpath( $origin );
		$normalized  = is_string( $origin_real ) ? $origin_real : $origin;
		if ( ! str_starts_with( $normalized, $expected_prefix ) ) {
			$origins_ok = false;
		}
	}

	$mid_request_mutated = false;
	if ( 'mid_request_update' === $mode ) {
		$manifest_path = $expected_root . '/runtime-copy.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read disposable test fixture manifest directly.
		$manifest_raw = file_get_contents( $manifest_path );
		if ( ! is_string( $manifest_raw ) ) {
			throw new RuntimeException( 'Could not read winning runtime-copy.json for mid-request update simulation.' );
		}
		$manifest = json_decode( $manifest_raw, true, 32, JSON_THROW_ON_ERROR );
		if ( ! is_array( $manifest ) ) {
			throw new RuntimeException( 'Invalid winning runtime-copy.json for mid-request update simulation.' );
		}
		$manifest['package_version'] = '1.0.0-beta.35';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Mutate owned disposable fixture manifest to simulate mid-request plugin replacement.
		file_put_contents( $manifest_path, json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove already-loaded winning runtime files inside the disposable fixture to prove mid-request resilience.
		$removed_runtime = unlink( $expected_root . '/runtime.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove already-loaded broker source inside the disposable fixture to prove mid-request resilience.
		$removed_broker      = unlink( $expected_root . '/src/Runtime/RequestBroker.php' );
		$mid_request_mutated = $removed_runtime && $removed_broker;
	}

	$http_calls = 0;
	add_filter(
		'pre_http_request',
		static function ( mixed $response, array $args, string $url ) use ( &$http_calls ): mixed {
			unset( $args );
			if ( ! str_starts_with( $url, 'https://api.github.com/repos/fixture/' ) ) {
				return $response;
			}
			++$http_calls;
			if ( str_ends_with( $url, '/releases?per_page=20&page=1' ) ) {
				$body = '[]';
			} elseif ( str_contains( $url, '/ran-multi-alpha' ) ) {
				$body = '{"id":200000001}';
			} elseif ( str_contains( $url, '/ran-multi-booster-host' ) ) {
				$body = '{"id":200000002}';
			} elseif ( str_contains( $url, '/ran-multi-zeta' ) ) {
				$body = '{"id":200000003}';
			} else {
				return $response;
			}
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		},
		10,
		3
	);

	delete_site_transient( 'update_plugins' );
	foreach ( $expected_slugs as $slug ) {
		$plugin_file = WP_PLUGIN_DIR . '/' . $slug . '/' . $slug . '.php';
		$plugin_data = get_plugin_data( $plugin_file, false, false );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise native WordPress hostname-specific update hook; exact identifier required.
		apply_filters( 'update_plugins_github.com', false, $plugin_data, $slug . '/' . $slug . '.php', array() );
	}

	$after_diagnostics    = $broker->diagnostics();
	$raw_credential_calls = $GLOBALS['ran_multi_credential_calls'] ?? null;
	$credential_calls     = is_array( $raw_credential_calls ) ? $raw_credential_calls : array();
	$all_targets_active   = array() !== $expected_slugs;
	$all_credentials_used = array() !== $expected_slugs;
	$after_statuses       = array();
	delete_site_transient( 'update_plugins' );
	foreach ( $expected_slugs as $slug ) {
		$handle                  = $handles[ $slug ];
		$status                  = $handle->status();
		$after_statuses[ $slug ] = $status;
		if ( 'target_active' !== ( $status['code'] ?? null ) || true !== ( $status['hooks_registered'] ?? null ) ) {
			$all_targets_active = false;
		}
		if ( 1 !== ( $credential_calls[ $slug ] ?? 0 ) ) {
			$all_credentials_used = false;
		}
	}

	$failure_match = '' === $expected_failure_code
		? array() === $event_codes
		: in_array( $expected_failure_code, $event_codes, true );

	$proof = array(
		'mode'                => $mode,
		'expected_winner'     => $expected_winner,
		'diagnostics'         => $diagnostics,
		'after_diagnostics'   => $after_diagnostics,
		'callback_count'      => count( $callbacks ),
		'origins'             => $origins,
		'credential_calls'    => $credential_calls,
		'http_calls'          => $http_calls,
		'handle_statuses'     => $after_statuses,
		'runtime_failures'    => $events,
		'mid_request_mutated' => $mid_request_mutated,
		'pass'                => 14 === ( $diagnostics['protocol_version'] ?? null )
			&& 'active' === ( $diagnostics['state'] ?? null )
			&& is_array( $after_diagnostics )
			&& 'active' === ( $after_diagnostics['state'] ?? null )
			&& isset( $diagnostics['candidate_count'] ) && $expected_candidates === $diagnostics['candidate_count']
			&& count( $expected_slugs ) === ( $diagnostics['logical_target_count'] ?? null )
			&& count( $expected_slugs ) === count( $callbacks )
			&& $origins_ok
			&& $all_targets_active
			&& $all_credentials_used
			&& count( $expected_slugs ) <= $http_calls
			&& $failure_match
			&& ( 'mid_request_update' !== $mode || $mid_request_mutated ),
	);

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write owned integration evidence file in exact JSON format.
	file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
} )();
