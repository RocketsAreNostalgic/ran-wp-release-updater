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
	$expected_version      = $read_input( 'RAN_UPDATER_MULTI_EXPECTED_VERSION', false );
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

	$read_events = static function (): array {
		$raw = $GLOBALS['ran_multi_runtime_failures'] ?? null;
		return is_array( $raw ) ? $raw : array();
	};

	$extract_event_codes = static function ( array $events ): array {
		$codes = array();
		foreach ( $events as $event ) {
			if ( is_array( $event ) && is_string( $event['code'] ?? null ) ) {
				$codes[] = $event['code'];
			}
		}
		return $codes;
	};

	$failed_checks = static function ( array $checks ): array {
		$failed = array();
		foreach ( $checks as $name => $passed ) {
			if ( true !== $passed ) {
				$failed[] = $name;
			}
		}
		return $failed;
	};

	$raw_handles = $GLOBALS['ran_multi_handles'] ?? null;
	$handles     = is_array( $raw_handles ) ? $raw_handles : array();
	$callbacks   = $native_callbacks( 'update_plugins_github.com' );
	$origins     = $callback_origins( $callbacks );

	$handle_statuses = array();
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

	$broker = $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null;

	if ( 'conflict' === $mode ) {
		$diagnostics      = null;
		$diagnostic_codes = array();
		if ( is_object( $broker ) && is_callable( array( $broker, 'diagnostics' ) ) ) {
			$raw_diag = $broker->diagnostics();
			if ( is_array( $raw_diag ) ) {
				$diagnostics = $raw_diag;
				if ( is_array( $diagnostics['diagnostics'] ?? null ) ) {
					foreach ( $diagnostics['diagnostics'] as $entry ) {
						if ( is_array( $entry ) && is_string( $entry['code'] ?? null ) ) {
							$diagnostic_codes[] = $entry['code'];
						}
					}
				}
			}
		}
		$broker_conflict_ok = null === $broker
			|| ( is_array( $diagnostics ) && 'conflict' === ( $diagnostics['state'] ?? null ) && in_array( 'protocol_conflict_inactive', $diagnostic_codes, true ) );
		$all_conflict       = array() !== $expected_slugs;
		foreach ( $handle_statuses as $status ) {
			if ( 'protocol_conflict_inactive' !== ( $status['code'] ?? null ) || false !== ( $status['hooks_registered'] ?? null ) ) {
				$all_conflict = false;
			}
		}
		$events      = $read_events();
		$event_codes = $extract_event_codes( $events );
		$checks      = array(
			'zero_callbacks'     => 0 === count( $callbacks ),
			'broker_conflict_ok' => $broker_conflict_ok,
			'all_handles_failed' => $all_conflict,
			'failure_event_seen' => '' === $expected_failure_code || in_array( $expected_failure_code, $event_codes, true ),
		);
		$failed      = $failed_checks( $checks );
		$proof       = array(
			'mode'             => $mode,
			'broker_present'   => null !== $broker,
			'diagnostics'      => $diagnostics,
			'callback_count'   => count( $callbacks ),
			'handle_statuses'  => $handle_statuses,
			'runtime_failures' => $events,
			'checks'           => $checks,
			'failed_checks'    => $failed,
			'pass'             => array() === $failed,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write owned integration evidence file in exact JSON format.
		file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		return;
	}

	if ( ! in_array( $mode, array( 'active', 'mid_request_completed_replacement', 'mid_request_missing_broker' ), true ) ) {
		throw new RuntimeException( 'Multi-consumer mode is invalid.' );
	}
	if ( ! is_object( $broker ) || ! is_callable( array( $broker, 'diagnostics' ) ) ) {
		throw new RuntimeException( 'Installed multi-consumer boot did not expose the request broker.' );
	}
	$diagnostics = $broker->diagnostics();
	if ( ! is_array( $diagnostics ) ) {
		throw new RuntimeException( 'Broker diagnostics did not return an array.' );
	}

	$plugins_root_real  = realpath( WP_PLUGIN_DIR );
	$plugins_prefix     = ( is_string( $plugins_root_real ) ? $plugins_root_real : WP_PLUGIN_DIR ) . '/';
	$expected_root      = WP_PLUGIN_DIR . '/' . $expected_winner . '/vendor/rocketsarenostalgic/wp-release-updater';
	$expected_root_real = realpath( $expected_root );
	$expected_prefix    = ( is_string( $expected_root_real ) ? $expected_root_real : $expected_root ) . '/';
	$origins_ok         = array() !== $origins;
	$redacted_origins   = array();
	foreach ( $origins as $origin ) {
		$origin_real = realpath( $origin );
		$normalized  = is_string( $origin_real ) ? $origin_real : $origin;
		if ( ! str_starts_with( $normalized, $expected_prefix ) ) {
			$origins_ok = false;
		}
		$redacted_origins[] = str_starts_with( $normalized, $plugins_prefix )
			? substr( $normalized, strlen( $plugins_prefix ) )
			: basename( $normalized );
	}

	// Read the winning copy's package_version before any mid-request mutation so version election is verified explicitly.
	$manifest_path = $expected_root . '/runtime-copy.json';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read disposable test fixture manifest directly.
	$manifest_raw = file_get_contents( $manifest_path );
	if ( ! is_string( $manifest_raw ) ) {
		throw new RuntimeException( 'Could not read winning runtime-copy.json.' );
	}
	$manifest = json_decode( $manifest_raw, true, 32, JSON_THROW_ON_ERROR );
	if ( ! is_array( $manifest ) || ! is_string( $manifest['package_version'] ?? null ) ) {
		throw new RuntimeException( 'Invalid winning runtime-copy.json.' );
	}
	$winner_manifest_version = $manifest['package_version'];

	$mid_request_mutated = false;
	if ( 'mid_request_completed_replacement' === $mode ) {
		// Simulate a completed plugin update on disk mid-request: replace runtime.php and bump package_version to 1.0.0-beta.35.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read owned disposable fixture bytes before simulating replacement.
		$runtime_bytes = file_get_contents( $expected_root . '/runtime.php' );
		if ( ! is_string( $runtime_bytes ) ) {
			throw new RuntimeException( 'Could not read winning runtime.php for mid-request replacement.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove already-loaded winning runtime.php inside disposable fixture before rewriting replacement bytes.
		$removed_runtime = unlink( $expected_root . '/runtime.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite exact replacement runtime.php bytes inside disposable fixture.
		$wrote_runtime               = strlen( $runtime_bytes ) === file_put_contents( $expected_root . '/runtime.php', $runtime_bytes, LOCK_EX );
		$manifest['package_version'] = '1.0.0-beta.35';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Update disposable fixture manifest to simulate upgraded version on disk.
		$wrote_manifest      = false !== file_put_contents( $manifest_path, json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n", LOCK_EX );
		$mid_request_mutated = $removed_runtime && $wrote_runtime && $wrote_manifest;
	} elseif ( 'mid_request_missing_broker' === $mode ) {
		// Simulate the mid-upgrade window where RequestBroker.php is temporarily absent on disk during a check.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove winning RequestBroker.php inside disposable fixture to prove fail-closed missing-file window.
		$mid_request_mutated = unlink( $expected_root . '/src/Runtime/RequestBroker.php' );
	}

	$completed_checks = array();
	add_action(
		'ran_wp_release_updater_check_completed_v1',
		static function ( mixed $payload ) use ( &$completed_checks ): void {
			if ( is_array( $payload ) ) {
				$completed_checks[] = array(
					'status' => $payload['status'] ?? null,
					'reason' => $payload['reason'] ?? null,
					'fault'  => $payload['fault'] ?? null,
				);
			}
		}
	);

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
		PHP_INT_MAX,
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
	$events_after         = $read_events();
	$event_codes_after    = $extract_event_codes( $events_after );
	$raw_credential_calls = $GLOBALS['ran_multi_credential_calls'] ?? null;
	$credential_calls     = is_array( $raw_credential_calls ) ? $raw_credential_calls : array();
	$after_statuses       = array();
	foreach ( $expected_slugs as $slug ) {
		$handle                  = $handles[ $slug ];
		$after_statuses[ $slug ] = $handle->status();
	}

	$version_match = '' === $expected_version || $expected_version === $winner_manifest_version;

	if ( 'mid_request_missing_broker' === $mode ) {
		$all_handoff_invalid = array() !== $expected_slugs;
		foreach ( $after_statuses as $status ) {
			if ( ! is_array( $status ) || 'runtime_handoff_invalid' !== ( $status['code'] ?? null ) ) {
				$all_handoff_invalid = false;
			}
		}
		$all_checks_succeeded = count( $expected_slugs ) === count( $completed_checks );
		foreach ( $completed_checks as $completed ) {
			if ( 'succeeded' !== $completed['status'] || 'no_candidates' !== $completed['reason'] || null !== $completed['fault'] ) {
				$all_checks_succeeded = false;
			}
		}
		$checks = array(
			'protocol_15'          => 15 === ( $diagnostics['protocol_version'] ?? null ),
			'boot_active'          => 'active' === ( $diagnostics['state'] ?? null ),
			'candidate_count'      => isset( $diagnostics['candidate_count'] ) && $expected_candidates === $diagnostics['candidate_count'],
			'origins_match'        => $origins_ok,
			'winner_version'       => $version_match,
			'mid_request_mutated'  => $mid_request_mutated,
			'all_checks_succeeded' => $all_checks_succeeded,
			'all_handoff_invalid'  => $all_handoff_invalid,
		);
		$failed = $failed_checks( $checks );
		$proof  = array(
			'mode'                => $mode,
			'expected_winner'     => $expected_winner,
			'winner_version'      => $winner_manifest_version,
			'diagnostics'         => $diagnostics,
			'after_diagnostics'   => $after_diagnostics,
			'callback_count'      => count( $callbacks ),
			'origins'             => $redacted_origins,
			'credential_calls'    => $credential_calls,
			'http_calls'          => $http_calls,
			'completed_checks'    => $completed_checks,
			'handle_statuses'     => $after_statuses,
			'runtime_failures'    => $events_after,
			'mid_request_mutated' => $mid_request_mutated,
			'checks'              => $checks,
			'failed_checks'       => $failed,
			'pass'                => array() === $failed,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write owned integration evidence file in exact JSON format.
		file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		return;
	}

	$all_targets_active   = array() !== $expected_slugs;
	$all_credentials_used = array() !== $expected_slugs;
	foreach ( $expected_slugs as $slug ) {
		$status = $after_statuses[ $slug ];
		if ( ! is_array( $status ) || 'target_active' !== ( $status['code'] ?? null ) || true !== ( $status['hooks_registered'] ?? null ) ) {
			$all_targets_active = false;
		}
		if ( 1 !== ( $credential_calls[ $slug ] ?? 0 ) ) {
			$all_credentials_used = false;
		}
	}

	$all_checks_succeeded = count( $expected_slugs ) === count( $completed_checks );
	foreach ( $completed_checks as $completed ) {
		if ( 'succeeded' !== $completed['status'] || 'no_candidates' !== $completed['reason'] || null !== $completed['fault'] ) {
			$all_checks_succeeded = false;
		}
	}

	$failure_match = '' === $expected_failure_code
		? array() === $event_codes_after
		: in_array( $expected_failure_code, $event_codes_after, true );

	$checks = array(
		'protocol_15'          => 15 === ( $diagnostics['protocol_version'] ?? null ),
		'boot_active'          => 'active' === ( $diagnostics['state'] ?? null ),
		'after_active'         => is_array( $after_diagnostics ) && 'active' === ( $after_diagnostics['state'] ?? null ),
		'candidate_count'      => isset( $diagnostics['candidate_count'] ) && $expected_candidates === $diagnostics['candidate_count'],
		'logical_target_count' => count( $expected_slugs ) === ( $diagnostics['logical_target_count'] ?? null ),
		'callback_count'       => count( $expected_slugs ) === count( $callbacks ),
		'origins_match'        => $origins_ok,
		'winner_version'       => $version_match,
		'all_targets_active'   => $all_targets_active,
		'all_credentials_used' => $all_credentials_used,
		'http_calls_observed'  => count( $expected_slugs ) <= $http_calls,
		'all_checks_succeeded' => $all_checks_succeeded,
		'runtime_failures_ok'  => $failure_match,
		'mid_request_mutated'  => 'mid_request_completed_replacement' !== $mode || $mid_request_mutated,
	);
	$failed = $failed_checks( $checks );

	$proof = array(
		'mode'                => $mode,
		'expected_winner'     => $expected_winner,
		'winner_version'      => $winner_manifest_version,
		'diagnostics'         => $diagnostics,
		'after_diagnostics'   => $after_diagnostics,
		'callback_count'      => count( $callbacks ),
		'origins'             => $redacted_origins,
		'credential_calls'    => $credential_calls,
		'http_calls'          => $http_calls,
		'completed_checks'    => $completed_checks,
		'handle_statuses'     => $after_statuses,
		'runtime_failures'    => $events_after,
		'mid_request_mutated' => $mid_request_mutated,
		'checks'              => $checks,
		'failed_checks'       => $failed,
		'pass'                => array() === $failed,
	);

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write owned integration evidence file in exact JSON format.
	file_put_contents( $output, json_encode( $proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
} )();
