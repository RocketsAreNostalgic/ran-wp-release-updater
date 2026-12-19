<?php

/**
 * Pre-selection request broker and registrar entrypoint.
 *
 * Registers this physical copy as a runtime candidate without loading
 * selected-root lifecycle symbols ahead of broker selection.
 */

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

$ran_wp_release_updater_emit_failure            = static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ): void {
	if ( ! function_exists( 'do_action' ) ) {
		return;
	}
	$screened = null;
	if ( null !== $detail && '' !== $detail && 4096 >= strlen( $detail ) ) {
		if ( class_exists( \RAN\WPReleaseUpdater\V1\Dependency\FailureText::class, false ) ) {
			$screened = \RAN\WPReleaseUpdater\V1\Dependency\FailureText::strict( $detail, 120 );
		} else {
			$trimmed = trim( $detail, ' ' );
			$ver     = 'v?(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})(?:-[0-9A-Za-z-]{1,12}(?:\.[0-9A-Za-z-]{1,12}){0,3})?';
			if ( '' !== $trimmed && 120 >= strlen( $trimmed )
				&& ( in_array( $trimmed, array( 'anonymous', 'package_version', 'php_floor', 'wordpress_floor', 'declaration_keys', 'target_type', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'maximum_artifact_bytes', 'operation_guard', 'credential_resolver', 'canonical_update_uri', 'source', 'allow_mutable_automatic_updates' ), true )
					|| 1 === preg_match( '/\A(?:protocol [0-9]{1,4}, expected 14|(?:php|wp) ' . $ver . ', required ' . $ver . '|version ' . $ver . ')\z/D', $trimmed )
					|| ( 48 >= strlen( $trimmed )
						&& 1 === preg_match( '/\A(?:[A-Z][A-Za-z]*)?(?:Error|Exception)\z/D', $trimmed )
						&& 0 === preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey/i', $trimmed ) ) ) ) {
				$screened = $trimmed;
			}
		}
	}
	try {
		do_action(
			'ran_wp_release_updater_runtime_failed_v1',
			array(
				'stage'         => $stage,
				'code'          => $code,
				'reason'        => $reason,
				'detail'        => $screened,
				'target_type'   => $target_type,
				'submission_id' => $submission_id,
			)
		);
	} catch ( Throwable $error ) {
		$validator = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class;
		if ( class_exists( $validator, false ) && in_array( 'mark_observer_error', get_class_methods( $validator ), true ) ) {
			\RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::mark_observer_error( $error );
		}
		throw $error;
	}
};
$ran_wp_release_updater_bootstrap_failure       = null;
$ran_wp_release_updater_fail                    = static fn ( string $reason, ?string $detail = null ): array => array(
	'reason' => $reason,
	'detail' => $detail,
);
$ran_wp_release_updater_symbol_from_root        = static function ( string $symbol, string $root, string $relative ): ?bool {
	if ( ! class_exists( $symbol, false ) && ! interface_exists( $symbol, false ) && ! trait_exists( $symbol, false ) ) {
		return null;
	}
	try {
		$actual   = ( new ReflectionClass( $symbol ) )->getFileName();
		$actual   = is_string( $actual ) ? realpath( $actual ) : false;
		$expected = realpath( $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative ) );
		return is_string( $actual ) && is_string( $expected ) && $expected === $actual;
	} catch ( Throwable ) {
		return false;
	}
};
$ran_wp_release_updater_valid_runtime_version   = static function ( string $value ): bool {
	$pattern = '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
		. '(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?'
		. '(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D';
	if ( ! preg_match( $pattern, $value, $match ) ) {
		return false;
	}
	foreach ( isset( $match[4] ) ? explode( '.', $match[4] ) : array() as $identifier ) {
		if ( preg_match( '/\A[0-9]+\z/D', $identifier ) && ! preg_match( '/\A(?:0|[1-9]\d*)\z/D', $identifier ) ) {
			return false;
		}
	}
	return true;
};
$ran_wp_release_updater_package_origin          = static function ( string $root, ?string $source = null, ?array &$failure = null ) use ( $ran_wp_release_updater_valid_runtime_version, $ran_wp_release_updater_fail ): ?array {
	$record = static function ( string $reason, ?string $detail = null ) use ( &$failure, $ran_wp_release_updater_fail ): ?array {
		$failure = $ran_wp_release_updater_fail( $reason, $detail );
		return null;
	};
	$root   = realpath( $root );
	if ( ! is_string( $root ) ) {
		return $record( 'candidate_unreadable' );
	}
	$broker_source = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestBroker.php';
	$copy_file     = $root . DIRECTORY_SEPARATOR . 'runtime-copy.json';
	if ( is_link( $copy_file ) ) {
		return $record( 'symlink_in_runtime' );
	}
	if ( ! is_file( $copy_file ) ) {
		return $record( 'candidate_unreadable' );
	}
	if ( is_link( $broker_source ) ) {
		return $record( 'symlink_in_runtime' );
	}
	if ( ! is_string( $source ) ) {
		$source = realpath( $broker_source );
	}
	if ( ! is_string( $source ) || realpath( $broker_source ) !== $source ) {
		return $record( 'broker_origin_invalid' );
	}
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only trusted local runtime metadata bytes before WordPress bootstrap; this is not a remote request.
		$raw_copy = file_get_contents( $copy_file );
		if ( false === $raw_copy ) {
			return $record( 'candidate_unreadable' );
		}
		$copy = json_decode( $raw_copy, true, 512, JSON_THROW_ON_ERROR );
	} catch ( Throwable ) {
		return $record( 'manifest_json_invalid' );
	}
	$keys = array( 'package_revision', 'package_version', 'php_floor', 'runtime_file', 'runtime_protocol', 'wordpress_floor' );
	if ( ! is_array( $copy ) || array_is_list( $copy ) || array_keys( $copy ) !== $keys ) {
		return $record( 'manifest_keys_invalid' );
	}
	if ( ! is_string( $copy['package_revision'] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $copy['package_revision'] ) ) {
		return $record( 'package_revision_invalid' );
	}
	if ( 'runtime.php' !== $copy['runtime_file'] ) {
		return $record( 'runtime_file_invalid' );
	}
	if ( ! in_array( $copy['runtime_protocol'], array( 5, 6, 7, 8, 9, 10, 11, 12, 13, 14 ), true ) ) {
		return $record(
			'runtime_protocol_mismatch',
			is_int( $copy['runtime_protocol'] ) ? 'protocol ' . $copy['runtime_protocol'] . ', expected 14' : null
		);
	}
	foreach ( array( 'package_version', 'php_floor', 'wordpress_floor' ) as $version_field ) {
		if ( ! is_string( $copy[ $version_field ] ) || ! $ran_wp_release_updater_valid_runtime_version( $copy[ $version_field ] ) ) {
			return $record( 'manifest_version_invalid', $version_field );
		}
	}
	$source_directory  = $root . DIRECTORY_SEPARATOR . 'src';
	$runtime_directory = $source_directory . DIRECTORY_SEPARATOR . 'Runtime';
	foreach ( array( $source_directory, $runtime_directory ) as $directory ) {
		if ( is_link( $directory ) ) {
			return $record( 'symlink_in_runtime' );
		}
		if ( ! is_dir( $directory ) ) {
			return $record( 'candidate_files_missing' );
		}
		if ( realpath( $directory ) !== $directory ) {
			return $record( 'symlink_in_runtime' );
		}
	}
	$files = array(
		'bootstrap.php',
		'runtime.php',
		'src/Runtime/RequestBroker.php',
		'src/Runtime/RuntimeCopySelector.php',
		'src/Runtime/RequestProtocolValidator.php',
		'src/Runtime/SelectedRuntimeState.php',
	);
	foreach ( $files as $file ) {
		$expected = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $file );
		$actual   = realpath( $expected );
		if ( is_link( $expected ) || ( is_string( $actual ) && $actual !== $expected ) ) {
			return $record( 'symlink_in_runtime' );
		}
		if ( ! is_file( $expected ) || ! is_string( $actual ) ) {
			return $record( 'candidate_files_missing' );
		}
	}
	return array(
		'protocol' => $copy['runtime_protocol'],
		'root'     => $root,
		'source'   => $source,
	);
};
$ran_wp_release_updater_request_broker_unloaded = ! class_exists( RequestBroker::class, false );
$ran_wp_release_updater_current_package_origin  = $ran_wp_release_updater_request_broker_unloaded ? $ran_wp_release_updater_package_origin( __DIR__, null, $ran_wp_release_updater_bootstrap_failure ) : null;
if ( is_array( $ran_wp_release_updater_current_package_origin ) && 14 !== $ran_wp_release_updater_current_package_origin['protocol'] ) {
	$ran_wp_release_updater_bootstrap_failure      = $ran_wp_release_updater_fail( 'runtime_protocol_mismatch', 'protocol ' . $ran_wp_release_updater_current_package_origin['protocol'] . ', expected 14' );
	$ran_wp_release_updater_current_package_origin = null;
}
if ( $ran_wp_release_updater_request_broker_unloaded && is_array( $ran_wp_release_updater_current_package_origin ) ) {
	$ran_wp_release_updater_preload_conflict = false;
	foreach (
		array(
			SelectedRuntimeState::class => 'src/Runtime/SelectedRuntimeState.php',
			\RAN\WPReleaseUpdater\V1\Runtime\RuntimeCopySelector::class => 'src/Runtime/RuntimeCopySelector.php',
			\RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class => 'src/Runtime/RequestProtocolValidator.php',
		) as $ran_wp_release_updater_preload_class => $ran_wp_release_updater_preload_relative
	) {
		if ( false === $ran_wp_release_updater_symbol_from_root( $ran_wp_release_updater_preload_class, $ran_wp_release_updater_current_package_origin['root'], $ran_wp_release_updater_preload_relative ) ) {
			$ran_wp_release_updater_preload_conflict = true;
			break;
		}
	}
	if ( $ran_wp_release_updater_preload_conflict ) {
		$ran_wp_release_updater_bootstrap_failure      = $ran_wp_release_updater_fail( 'symbol_conflict' );
		$ran_wp_release_updater_current_package_origin = null;
	} else {
		require_once $ran_wp_release_updater_current_package_origin['source'];
	}
}
$ran_wp_release_updater_broker_origin            = static function ( object|string $broker ) use ( $ran_wp_release_updater_current_package_origin, $ran_wp_release_updater_package_origin ): ?array {
	if ( is_string( $broker ) && ! class_exists( $broker, false ) ) {
		return null;
	}
	try {
		$source = ( new ReflectionClass( $broker ) )->getFileName();
		$source = is_string( $source ) ? realpath( $source ) : false;
	} catch ( Throwable ) {
		return null;
	}
	if ( ! is_string( $source ) || 'RequestBroker.php' !== basename( $source ) ) {
		return null;
	}
	$origin = is_array( $ran_wp_release_updater_current_package_origin ) && $source === $ran_wp_release_updater_current_package_origin['source']
		? $ran_wp_release_updater_current_package_origin
		: $ran_wp_release_updater_package_origin( dirname( $source, 3 ), $source );
	if ( ! is_array( $origin ) ) {
		return null;
	}
	$origin['broker'] = is_object( $broker ) ? $broker : null;
	return $origin;
};
$ran_wp_release_updater_cached_broker_origin     = static function ( mixed $broker, mixed $provenance ) use ( $ran_wp_release_updater_symbol_from_root ): ?array {
	if ( ! is_object( $broker ) || ! is_array( $provenance ) || ( $provenance['broker'] ?? null ) !== $broker || ! is_string( $provenance['root'] ?? null ) || ! is_string( $provenance['source'] ?? null ) ) {
		return null;
	}
	$source = realpath( $provenance['root'] . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestBroker.php' );
	return is_string( $source ) && $source === $provenance['source'] && true === $ran_wp_release_updater_symbol_from_root( $broker::class, $provenance['root'], 'src/Runtime/RequestBroker.php' )
		? $provenance
		: null;
};
$ran_wp_release_updater_existing_broker          = $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null;
$ran_wp_release_updater_cached_broker_provenance = $ran_wp_release_updater_cached_broker_origin(
	$ran_wp_release_updater_existing_broker,
	$GLOBALS['ran_wp_release_updater_v1_broker_provenance'] ?? null,
);
$ran_wp_release_updater_broker_class_origin      = is_array( $ran_wp_release_updater_cached_broker_provenance )
	? $ran_wp_release_updater_cached_broker_provenance
	: ( null === $ran_wp_release_updater_existing_broker ? $ran_wp_release_updater_broker_origin( RequestBroker::class ) : null );
$ran_wp_release_updater_can_create_broker        = is_array( $ran_wp_release_updater_broker_class_origin ) && 14 === ( $ran_wp_release_updater_broker_class_origin['protocol'] ?? null ) && is_string( $ran_wp_release_updater_broker_class_origin['root'] ?? null ) && realpath( __DIR__ ) === $ran_wp_release_updater_broker_class_origin['root'];
if ( null === $ran_wp_release_updater_existing_broker && $ran_wp_release_updater_can_create_broker ) {
	$ran_wp_release_updater_origin_root    = $ran_wp_release_updater_broker_class_origin['root'];
	$ran_wp_release_updater_state_source   = $ran_wp_release_updater_origin_root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'SelectedRuntimeState.php';
	$ran_wp_release_updater_state_expected = realpath( $ran_wp_release_updater_state_source );
	if ( is_link( $ran_wp_release_updater_state_source ) || ! is_file( $ran_wp_release_updater_state_source ) || ! is_string( $ran_wp_release_updater_state_expected ) || $ran_wp_release_updater_state_expected !== $ran_wp_release_updater_state_source ) {
		$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( is_link( $ran_wp_release_updater_state_source ) || ( is_string( $ran_wp_release_updater_state_expected ) && $ran_wp_release_updater_state_expected !== $ran_wp_release_updater_state_source ) ? 'symlink_in_runtime' : 'candidate_files_missing' );
		$ran_wp_release_updater_can_create_broker = false;
	} else {
		if ( ! class_exists( SelectedRuntimeState::class, false ) ) {
			require_once $ran_wp_release_updater_state_expected;
		}
		$ran_wp_release_updater_can_create_broker = true === $ran_wp_release_updater_symbol_from_root( SelectedRuntimeState::class, $ran_wp_release_updater_origin_root, 'src/Runtime/SelectedRuntimeState.php' );
		if ( ! $ran_wp_release_updater_can_create_broker ) {
			$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'symbol_conflict' );
		}
	}
}
$ran_wp_release_updater_broker          = $ran_wp_release_updater_existing_broker;
$ran_wp_release_updater_created_broker  = false;
$ran_wp_release_updater_can_schedule    = false;
$ran_wp_release_updater_boundary_missed = false;
if ( null === $ran_wp_release_updater_broker && $ran_wp_release_updater_can_create_broker ) {
	if ( function_exists( 'doing_action' ) && function_exists( 'did_action' ) && function_exists( 'add_action' ) ) {
		try {
			$ran_wp_release_updater_running      = doing_action( 'after_setup_theme' );
			$ran_wp_release_updater_completed    = did_action( 'after_setup_theme' );
			$ran_wp_release_updater_can_schedule = ! $ran_wp_release_updater_running && ! $ran_wp_release_updater_completed;
			if ( $ran_wp_release_updater_running ) {
				$ran_wp_release_updater_hook         = $GLOBALS['wp_filter']['after_setup_theme'] ?? null;
				$ran_wp_release_updater_priority     = is_object( $ran_wp_release_updater_hook ) && is_callable( array( $ran_wp_release_updater_hook, 'current_priority' ) )
					? $ran_wp_release_updater_hook->current_priority()
					: null;
				$ran_wp_release_updater_can_schedule = is_int( $ran_wp_release_updater_priority ) && PHP_INT_MAX > $ran_wp_release_updater_priority;
			}
			$ran_wp_release_updater_boundary_missed = ! $ran_wp_release_updater_can_schedule;
		} catch ( Throwable ) {
			$ran_wp_release_updater_boundary_missed = true;
		}
	}
	$ran_wp_release_updater_selected_state = new SelectedRuntimeState();
	$ran_wp_release_updater_broker         = new RequestBroker( $ran_wp_release_updater_boundary_missed, $ran_wp_release_updater_selected_state, true, $ran_wp_release_updater_emit_failure );
	$ran_wp_release_updater_selected_state->bind( $ran_wp_release_updater_broker );
	$ran_wp_release_updater_broker_class_origin['broker'] = $ran_wp_release_updater_broker;
	$GLOBALS['ran_wp_release_updater_v1_broker']          = $ran_wp_release_updater_broker;
	$ran_wp_release_updater_created_broker                = true;
}

$ran_wp_release_updater_broker_provenance            = $ran_wp_release_updater_created_broker
	? $ran_wp_release_updater_broker_class_origin
	: ( is_array( $ran_wp_release_updater_cached_broker_provenance )
		? $ran_wp_release_updater_cached_broker_provenance
		: ( is_object( $ran_wp_release_updater_broker ) ? $ran_wp_release_updater_broker_origin( $ran_wp_release_updater_broker ) : null ) );
$ran_wp_release_updater_selector_verifies_entrypoint = static function ( string $root ): bool {
	if ( ! class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RuntimeCopySelector::class, false ) ) {
		return false;
	}
	try {
		$selector_class      = new ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\RuntimeCopySelector::class );
		$selector_source     = $selector_class->getFileName();
		$selector_source     = is_string( $selector_source ) ? realpath( $selector_source ) : false;
		$expected_source     = realpath( $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RuntimeCopySelector.php' );
		$full_cache_constant = $selector_class->getReflectionConstant( 'FULL_REALPATH_CACHE_ENTRYPOINT_VERIFICATION' );
	} catch ( Throwable ) {
		return false;
	}

	return is_string( $selector_source )
		&& is_string( $expected_source )
		&& $selector_source === $expected_source
		&& $selector_class->hasMethod( 'verify_selected_entrypoint' )
		&& $selector_class->getMethod( 'verify_selected_entrypoint' )->isPublic()
		&& false !== $full_cache_constant
		&& $full_cache_constant->isPublic()
		&& true === $full_cache_constant->getValue();
};
$ran_wp_release_updater_broker_compatible            = is_array( $ran_wp_release_updater_broker_provenance )
	&& $ran_wp_release_updater_broker instanceof RequestBroker
	&& is_callable( array( $ran_wp_release_updater_broker, 'protocol_version' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'register_candidate' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'activate' ) )
		&& is_callable( array( $ran_wp_release_updater_broker, 'register_target' ) )
		&& is_callable( array( $ran_wp_release_updater_broker, 'release_source' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'target_status' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'target_diagnostics' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'refresh_target' ) )
	&& is_callable( array( $ran_wp_release_updater_broker, 'diagnostics' ) )
	&& $ran_wp_release_updater_selector_verifies_entrypoint( $ran_wp_release_updater_broker_provenance['root'] );
if ( $ran_wp_release_updater_broker_compatible ) {
	try {
		$ran_wp_release_updater_reported_protocol = $ran_wp_release_updater_broker->protocol_version();
		$ran_wp_release_updater_broker_compatible = 14 === $ran_wp_release_updater_reported_protocol;
		if ( ! $ran_wp_release_updater_broker_compatible ) {
			$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'runtime_protocol_mismatch', is_int( $ran_wp_release_updater_reported_protocol ) ? 'protocol ' . $ran_wp_release_updater_reported_protocol . ', expected 14' : null );
		}
	} catch ( Throwable ) {
		$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'broker_protocol_check_failed' );
		$ran_wp_release_updater_broker_compatible = false;
	}
}

if ( $ran_wp_release_updater_broker_compatible ) {
	$GLOBALS['ran_wp_release_updater_v1_broker_provenance'] = $ran_wp_release_updater_broker_provenance;
} else {
	if ( null === $ran_wp_release_updater_bootstrap_failure ) {
		$ran_wp_release_updater_bad_protocol = $ran_wp_release_updater_broker_provenance['protocol']
			?? $ran_wp_release_updater_broker_class_origin['protocol']
			?? null;
		if ( is_array( $ran_wp_release_updater_broker_provenance ) && 14 === ( $ran_wp_release_updater_broker_provenance['protocol'] ?? null ) && $ran_wp_release_updater_broker instanceof RequestBroker ) {
			$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'broker_abi_incompatible' );
		} elseif ( ( is_array( $ran_wp_release_updater_broker_provenance ) || is_array( $ran_wp_release_updater_broker_class_origin ) ) && 14 !== $ran_wp_release_updater_bad_protocol ) {
			$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'runtime_protocol_mismatch', is_int( $ran_wp_release_updater_bad_protocol ) ? 'protocol ' . $ran_wp_release_updater_bad_protocol . ', expected 14' : null );
		} else {
			$ran_wp_release_updater_bootstrap_failure = $ran_wp_release_updater_fail( 'broker_origin_invalid' );
		}
	}
	// A verified incompatible family copy must not leave the older broker operational.
	if ( is_array( $ran_wp_release_updater_broker_provenance )
		&& is_array( $ran_wp_release_updater_package_origin( $ran_wp_release_updater_broker_provenance['root'], $ran_wp_release_updater_broker_provenance['source'] ) ) ) {
		unset( $GLOBALS['ran_wp_release_updater_v1_broker'] );
	}
	unset( $GLOBALS['ran_wp_release_updater_v1_broker_provenance'] );
	$ran_wp_release_updater_emit_failure(
		'bootstrap',
		'protocol_conflict_inactive',
		$ran_wp_release_updater_bootstrap_failure['reason'],
		$ran_wp_release_updater_bootstrap_failure['detail']
	);
}

if ( ! $ran_wp_release_updater_broker_compatible ) {
	$ran_wp_release_updater_broker = new class() {
		/** @var list<array{code:string}> */
		private array $diagnostics = array( array( 'code' => 'protocol_conflict_inactive' ) );

		public function protocol_version(): int {
			return 14;
		}

		public function register_candidate( string $copy_file ): bool {
			unset( $copy_file );
			return false;
		}

		/**
		 * @param array<string,mixed> $environment
		 * @return array<string,mixed>
		 */
		public function activate( array $environment ): array {
			unset( $environment );
			return array(
				'loaded'      => false,
				'state'       => 'conflict',
				'code'        => 'protocol_conflict_inactive',
				'diagnostics' => $this->diagnostics,
			);
		}

		/** @return array<string,mixed> */
		public function diagnostics(): array {
			return array(
				'protocol_version'     => 14,
				'state'                => 'conflict',
				'activation_attempted' => false,
				'candidate_count'      => 0,
				'submission_count'     => 0,
				'logical_target_count' => 0,
				'diagnostics'          => $this->diagnostics,
			);
		}

		/**
		 * @param array<string,mixed> $declaration
		 * @return array{accepted:false,submission_id:0,code:string}
		 */
		public function register_target( array $declaration ): array {
			unset( $declaration );
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => 'protocol_conflict_inactive',
			);
		}

		/**
		 * @param array<string,mixed> $declaration
		 * @return array{accepted:false,code:string,source_handle:null}
		 */
		public function release_source( array $declaration ): array {
			unset( $declaration );
			return array(
				'accepted'      => false,
				'code'          => 'runtime_unavailable',
				'source_handle' => null,
			);
		}

		/** @return array<string,mixed> */
		public function target_status( int $id ): array {
			unset( $id );
			return array(
				'state'                => 'inactive',
				'declaration_accepted' => false,
				'hooks_registered'     => false,
				'code'                 => 'protocol_conflict_inactive',
				'native'               => null,
			);
		}

		/** @return array<string,mixed> */
		public function target_diagnostics( int $id ): array {
			unset( $id );
			return array(
				'state'       => 'inactive',
				'diagnostics' => $this->diagnostics,
			);
		}

		public function refresh_target( int $id ): bool {
			unset( $id );
			return false;
		}
	};
}

if ( $ran_wp_release_updater_broker_compatible ) {
	$ran_wp_release_updater_broker->register_candidate( __DIR__ . '/runtime-copy.json' );

	if ( $ran_wp_release_updater_created_broker && $ran_wp_release_updater_can_schedule ) {
		add_action(
			'after_setup_theme',
			static function () use ( $ran_wp_release_updater_selected_state ): void {
				$ran_wp_release_updater_selected_state->activate();
			},
			PHP_INT_MAX,
			0
		);
	}
}

return new class( $ran_wp_release_updater_broker ) {
	private ?Closure $operation_guard             = null;
	private ?Closure $native_mutation_begin       = null;
	private ?Closure $native_mutation_complete    = null;
	private ?Closure $descriptor_admission        = null;
	private bool $allow_mutable_automatic_updates = false;
	private ?string $canonical_update_uri         = null;
	/** @var array{identity:string,web_origin:string,list_releases:Closure,resolve_release:Closure}|null */
	private ?array $release_source = null;

	public function with_operation_guard( callable $guard ): object {
		$registrar                  = clone $this;
		$registrar->operation_guard = Closure::fromCallable( $guard );
		return $registrar;
	}

	public function with_native_mutation_callbacks( callable $begin, callable $complete ): object {
		$registrar                           = clone $this;
		$registrar->native_mutation_begin    = Closure::fromCallable( $begin );
		$registrar->native_mutation_complete = Closure::fromCallable( $complete );
		return $registrar;
	}

	public function with_descriptor_admission( callable $descriptor_admission ): object {
		$registrar                       = clone $this;
		$registrar->descriptor_admission = Closure::fromCallable( $descriptor_admission );
		return $registrar;
	}

	public function with_allow_mutable_automatic_updates( bool $allow = true ): object {
		$registrar                                  = clone $this;
		$registrar->allow_mutable_automatic_updates = $allow;
		return $registrar;
	}

	/**
	 * Configures a per-target host-protocol closure source for both native targets and prospective releases.
	 */
	public function with_release_source(
		string $source_identity,
		string $web_origin,
		callable $list_releases,
		callable $resolve_release,
		?string $canonical_update_uri = null
	): object {
		$registrar                       = clone $this;
		$registrar->canonical_update_uri = $canonical_update_uri;
		$registrar->release_source       = array(
			'identity'        => $source_identity,
			'web_origin'      => $web_origin,
			'list_releases'   => Closure::fromCallable( $list_releases ),
			'resolve_release' => Closure::fromCallable( $resolve_release ),
		);
		return $registrar;
	}
	public function __construct( private object $broker ) {
	}

	/** Declares a plugin update target. */
	public function plugin( string $provider, string $plugin_file, string $repository, string $repository_id, string $channel = 'stable', string $update_policy = 'manual', ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
		return $this->target( 'plugin', $plugin_file, $provider, $repository, $repository_id, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
	}

	/** Declares a theme update target. */
	public function theme( string $provider, string $stylesheet_file, string $repository, string $repository_id, string $channel = 'stable', string $update_policy = 'manual', ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
		return $this->target( 'theme', $stylesheet_file, $provider, $repository, $repository_id, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
	}

	public function releases( string $provider, string $package_type, string $repository, string $repository_id, string $channel = 'stable', ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
		$declaration = array(
			'provider_code'          => $provider,
			'target_type'            => $package_type,
			'repository_locator'     => $repository,
			'repository_identity'    => $repository_id,
			'channel'                => $channel,
			'credential_resolver'    => $credentials,
			'maximum_artifact_bytes' => $maximum_artifact_bytes,
			'operation_guard'        => $this->operation_guard,
		);
		if ( null !== $this->canonical_update_uri ) {
			$declaration['canonical_update_uri'] = $this->canonical_update_uri;
		}
		if ( null !== $this->release_source ) {
			$declaration['source'] = $this->release_source;
		}
		return new class( $this->broker, $declaration ) {
			private ?object $selected = null;
			private bool $terminal    = false;

			/** @param array<string,mixed> $declaration */
			public function __construct( private object $broker, private array $declaration ) {
			}

			/**
			 * @param array<array-key,mixed> $conditional
			 * @return array<string,mixed>
			 */
			public function list( array $conditional = array() ): array {
				if ( $this->terminal_now() ) {
					return $this->failure( 'runtime_unavailable' );
				}
				if ( ! $this->valid_conditional( $conditional ) ) {
					return $this->failure( 'invalid_configuration' );
				}
				return $this->call( 'list', array( $conditional, true ) );
			}

			/** @return array<string,mixed> */
			public function inspect( string $release_id, string $expected_tag ): array {
				if ( $this->terminal_now() ) {
					return $this->failure( 'runtime_unavailable' );
				}
				if ( ! $this->opaque( $release_id, 191 ) || ! $this->opaque( $expected_tag, 191 ) ) {
					return $this->failure( 'invalid_release' );
				}
				return $this->call( 'inspect', array( $release_id, $expected_tag ) );
			}

			/**
			 * Null acquires in one pass and returns the freshly computed fingerprint.
			 *
			 * @return array<string,mixed>
			 */
			public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
				if ( $this->terminal_now() ) {
					return $this->failure( 'runtime_unavailable' );
				}
				if ( ! $this->opaque( $release_id, 191 ) || ! $this->opaque( $expected_tag, 191 ) || ( null !== $expected_fingerprint && 1 !== preg_match( '/\\Av2:[a-f0-9]{64}\\z/D', $expected_fingerprint ) ) ) {
					return $this->failure( 'invalid_release' );
				}
				return $this->call( 'acquire', array( $release_id, $expected_tag, $expected_fingerprint ) );
			}

			/**
			 * @param list<mixed> $arguments
			 * @return array<string,mixed>
			 */
			private function call( string $method, array $arguments ): array {
				if ( ! is_object( $this->selected ) ) {
					try {
						if ( ! is_callable( array( $this->broker, 'release_source' ) ) ) {
							throw new RuntimeException( 'Invalid broker handle.' );
						}
						$resolved = $this->broker->release_source( $this->declaration );
					} catch ( Throwable $error ) {
						$validator = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class;
						if ( class_exists( $validator, false )
							&& in_array( 'is_observer_error', get_class_methods( $validator ), true )
							&& \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_observer_error( $error ) ) {
							throw $error;
						}
						$this->terminal_now();
						return $this->failure( 'runtime_unavailable' );
					}
					if ( ! $this->valid_resolution( $resolved ) ) {
						$this->terminal_now();
						return $this->failure( 'runtime_unavailable' );
					}
					if ( ! $resolved['accepted'] ) {
						if ( 'runtime_unavailable' === $resolved['code'] ) {
							$this->terminal = true;
						}
						return $this->failure( $resolved['code'] );
					}
					$this->selected = $resolved['source_handle'];
				}
				if ( 'acquire' === $method && null === $arguments[2] && ! $this->one_shot_supported() ) {
					return $this->failure( 'invalid_release' );
				}
				try {
					$result = $this->selected->{$method}( ...$arguments );
				} catch ( Throwable ) {
					$this->terminal_now();
					return $this->failure( 'runtime_unavailable' );
				}
				try {
					$valid = ! $this->terminal_now() && $this->valid_envelope( $method, $result );
				} catch ( Throwable ) {
					$this->terminal_now();
					$valid = false;
				}
				if ( ! $valid ) {
					return $this->failure( 'runtime_unavailable', $this->discard_malformed_artifact( $method, $result ) );
				}
				if ( 'runtime_unavailable' === $result['code'] ) {
					$this->terminal = true;
				}
				return $result;
			}

			/** An older selected runtime that predates one-shot acquisition refuses it without becoming terminal. */
			private function one_shot_supported(): bool {
				if ( ! is_object( $this->selected ) ) {
					return false;
				}
				try {
					$parameter = ( new ReflectionMethod( $this->selected, 'acquire' ) )->getParameters()[2] ?? null;
					return null !== $parameter && $parameter->allowsNull();
				} catch ( Throwable ) {
					return false;
				}
			}

			private function valid_resolution( mixed $value ): bool {
				if ( ! is_array( $value ) || array_keys( $value ) !== array( 'accepted', 'code', 'source_handle' ) || ! is_bool( $value['accepted'] ) || ! is_string( $value['code'] ) ) {
					return false;
				}
				if ( $value['accepted'] ) {
					return 'release_source_ready' === $value['code'] && is_object( $value['source_handle'] );
				}
				return null === $value['source_handle'] && in_array( $value['code'], array( 'invalid_configuration', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'filesystem_unsupported' ), true );
			}

			private function terminal_now(): bool {
				if ( $this->terminal ) {
					return true;
				}
				try {
					if ( ! is_callable( array( $this->broker, 'diagnostics' ) ) ) {
						throw new RuntimeException( 'Invalid broker handle.' );
					}
					$diagnostics    = $this->broker->diagnostics();
					$this->terminal = ! is_array( $diagnostics ) || in_array( $diagnostics['state'] ?? null, array( 'inactive', 'conflict' ), true );
				} catch ( Throwable $error ) {
					$validator = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class;
					if ( class_exists( $validator, false )
						&& in_array( 'is_observer_error', get_class_methods( $validator ), true )
						&& \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::is_observer_error( $error ) ) {
						throw $error;
					}
					$this->terminal = true;
				}
				return $this->terminal;
			}

			/** Validates the canonical 6-key release-source result envelope including `rejections`. */
			private function valid_envelope( string $operation, mixed $result ): bool {
				if ( ! is_array( $result ) || ! array_key_exists( 'rejections', $result ) ) {
					return false;
				}
				$rejections = $result['rejections'];
				unset( $result['rejections'] );
				if ( null !== $rejections ) {
					if ( false !== ( $result['ok'] ?? null ) || 'package_incompatible' !== ( $result['code'] ?? null )
						|| ! is_array( $rejections ) || array() === $rejections || ! array_is_list( $rejections )
						|| 16 < count( $rejections ) ) {
						return false;
					}
					foreach ( $rejections as $rejection ) {
						if ( ! $this->keys( $rejection, array( 'reason', 'detail' ) )
							|| ! $this->matches( $rejection['reason'], '/\A[a-z][a-z0-9_]{0,63}\z/D' )
							|| ( null !== $rejection['detail'] && ! $this->matches( $rejection['detail'], '/\A[\x20-\x7E]{1,120}\z/D' ) ) ) {
							return false;
						}
					}
				}
				return $this->valid_result( $operation, $result );
			}

			private function valid_result( string $operation, mixed $result ): bool {
				if ( ! $this->keys( $result, array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ) )
					|| ! is_bool( $result['ok'] ) || ! is_string( $result['code'] ) ) {
					return false;
				}
				$cleanup = $result['cleanup_status'];
				if ( $result['ok'] ) {
					if ( null !== $result['retry_after'] ) {
						return false;
					}
					return match ( $operation ) {
						'list' => 'not_applicable' === $cleanup && $this->valid_listing( $result['value'] )
							&& ( $result['value']['not_modified'] ? 'releases_not_modified' : 'releases_listed' ) === $result['code'],
						'inspect' => 'release_inspected' === $result['code'] && 'complete' === $cleanup && $this->valid_inspection( $result['value'] ),
						'acquire' => 'release_acquired' === $result['code'] && 'retained' === $cleanup
							&& $this->keys( $result['value'], array( 'inspection', 'artifact' ) )
							&& $this->valid_inspection( $result['value']['inspection'] ) && $this->owned_artifact( $result['value']['artifact'] ),
						default => false,
					};
				}
				$codes = array(
					'invalid_configuration',
					'invalid_release',
					'runtime_not_ready',
					'runtime_unavailable',
					'unsupported_provider',
					'filesystem_unsupported',
					'credential_unavailable',
					'repository_access_unavailable',
					'repository_identity_changed',
					'rate_limited',
					'plan_feature_unavailable',
					'release_unavailable',
					'package_incompatible',
					'release_changed',
					'operation_failed',
					'cleanup_failed',
				);
				if ( null !== $result['value'] || ! in_array( $result['code'], $codes, true )
					|| ! in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true )
					|| ( 'list' === $operation && ( 'not_applicable' !== $cleanup || in_array( $result['code'], array( 'invalid_release', 'package_incompatible', 'release_changed', 'cleanup_failed' ), true ) ) )
					|| ( 'release_changed' === $result['code'] && ( 'acquire' !== $operation || 'not_applicable' === $cleanup ) )
					|| ( 'cleanup_failed' === $result['code'] && 'failed' !== $cleanup )
					|| ( in_array( $result['code'], array( 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'unsupported_provider', 'filesystem_unsupported', 'credential_unavailable' ), true ) && 'not_applicable' !== $cleanup ) ) {
					return false;
				}
				return 'rate_limited' === $result['code']
					? null === $result['retry_after'] || ( is_int( $result['retry_after'] ) && 1 <= $result['retry_after'] && 86400 >= $result['retry_after'] )
					: null === $result['retry_after'];
			}

			private function valid_listing( mixed $value ): bool {
				if ( ! $this->keys( $value, array( 'candidates', 'conditional', 'diagnostics', 'not_modified', 'rate_limit', 'search_exhausted' ) )
					|| ! is_array( $value['candidates'] ) || ! array_is_list( $value['candidates'] ) || count( $value['candidates'] ) > 8
					|| ! is_bool( $value['not_modified'] ) || ! is_bool( $value['search_exhausted'] )
					|| ! \RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection::valid_diagnostics( $value['diagnostics'] )
					|| ( $value['not_modified'] && null !== $value['diagnostics'] )
					|| ( $value['not_modified'] && array() !== $value['candidates'] )
					|| ! $this->keys( $value['conditional'], array( 'etag', 'last_modified' ) )
					|| ! $this->keys( $value['rate_limit'], array( 'limited', 'remaining', 'reset_at', 'retry_after' ) ) ) {
					return false;
				}
				foreach ( array(
					'etag'          => 512,
					'last_modified' => 128,
				) as $key => $limit ) {
					$item = $value['conditional'][ $key ];
					if ( null !== $item && ( ! is_string( $item ) || strlen( $item ) > $limit || 1 !== preg_match( '/\A[\x20-\x7E]*\z/D', $item ) ) ) {
						return false;
					}
				}
				$rate = $value['rate_limit'];
				if ( false !== $rate['limited'] || 0 !== $rate['retry_after'] ) {
					return false;
				}
				foreach ( array( 'remaining', 'reset_at' ) as $key ) {
					if ( null !== $rate[ $key ] && ( ! is_int( $rate[ $key ] ) || 0 > $rate[ $key ] ) ) {
						return false;
					}
				}
				foreach ( $value['candidates'] as $candidate ) {
					if ( is_array( $candidate ) && array_key_exists( 'artifact_identity', $candidate ) ) {
						$sha256 = $candidate['artifact_sha256'] ?? null;
						if (
							! $this->bounded_identity( $candidate['artifact_identity'] )
							|| ( null !== $sha256 && ! $this->matches( $sha256, '/\A[a-f0-9]{64}\z/D' ) )
						) {
							return false;
						}
						unset( $candidate['artifact_identity'], $candidate['artifact_sha256'] );
					}
					if ( ! $this->keys( $candidate, array( 'details_url', 'expected_asset_names', 'prerelease', 'publication_immutable', 'published_at', 'release_identity', 'tag', 'version' ) )
						|| ! $this->public_url( $candidate['details_url'] ) || ! is_array( $candidate['expected_asset_names'] )
						|| ! array_is_list( $candidate['expected_asset_names'] ) || 2 < count( $candidate['expected_asset_names'] )
						|| ! is_bool( $candidate['prerelease'] ) || ! is_bool( $candidate['publication_immutable'] )
						|| ! $this->matches( $candidate['published_at'], '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z\z/D' )
						|| ! $this->bounded_identity( $candidate['release_identity'] ) || ! $this->bounded_identity( $candidate['tag'] )
						|| ! is_string( $candidate['version'] ) || null === \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::normalize( $candidate['version'] ) ) {
						return false;
					}
					foreach ( $candidate['expected_asset_names'] as $name ) {
						if ( ! $this->matches( $name, '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di' ) ) {
							return false;
						}
					}
				}
				return true;
			}

			private function valid_inspection( mixed $value ): bool {
				$keys      = array(
					'artifact_filename',
					'artifact_identity',
					'artifact_sha256',
					'artifact_size',
					'assurance_facts',
					'canonical_update_uri',
					'channel',
					'commit_identity',
					'main_file',
					'maximum_artifact_bytes',
					'package_root',
					'php_runtime_version',
					'provider_code',
					'release_identity',
					'repository_identity',
					'repository_locator',
					'tag',
					'target_type',
					'version',
					'wordpress_runtime_version',
					'fingerprint',
				);
				$assurance = array(
					'exact_artifact_identity',
					'exact_commit_identity',
					'exact_reacquisition_supported',
					'exact_release_identity',
					'provenance_verified',
					'publication_immutable',
					'repository_identity_stable',
					'trusted_digest_source',
				);
				if ( ! $this->keys( $value, $keys ) || ! $this->keys( $value['assurance_facts'], $assurance )
					|| ! is_int( $value['artifact_size'] ) || 1 > $value['artifact_size']
					|| ! is_int( $value['maximum_artifact_bytes'] ) || $value['artifact_size'] > $value['maximum_artifact_bytes']
					|| ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true )
					|| ! in_array( $value['channel'], array( 'stable', 'prerelease' ), true ) ) {
					return false;
				}
				foreach ( $assurance as $key ) {
					if ( ! is_bool( $value['assurance_facts'][ $key ] ) ) {
						return false;
					}
				}
				foreach ( array( 'artifact_identity', 'release_identity', 'repository_identity', 'tag' ) as $key ) {
					if ( ! $this->bounded_identity( $value[ $key ] ) ) {
						return false;
					}
				}
				if ( $value['assurance_facts']['exact_commit_identity'] ) {
					if ( ! $this->bounded_identity( $value['commit_identity'] ) ) {
						return false;
					}
				} elseif ( null !== $value['commit_identity'] && ! $this->bounded_identity( $value['commit_identity'] ) ) {
					return false;
				}
				if ( ! $value['assurance_facts']['trusted_digest_source']
					&& ( true === $value['assurance_facts']['publication_immutable'] || true === $value['assurance_facts']['provenance_verified'] ) ) {
					return false;
				}
				if (
					! is_string( $value['php_runtime_version'] )
					|| null === \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::normalize_php_version( $value['php_runtime_version'] )
					|| ! is_string( $value['wordpress_runtime_version'] )
					|| null === \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::normalize_header( $value['wordpress_runtime_version'] )
				) {
					return false;
				}
				if ( ! is_string( $value['version'] ) || null === \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::normalize( $value['version'] )
					|| ! $this->bounded_identity( $value['repository_locator'], 512 )
					|| ! $this->matches( $value['provider_code'], '/\A[a-z][a-z0-9_-]{0,31}\z/D' )
					|| ! $this->matches( $value['artifact_filename'], '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di' )
					|| ! $this->matches( $value['artifact_sha256'], '/\A[a-f0-9]{64}\z/D' )
					|| ! is_string( $value['package_root'] ) || ! \RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory::is_valid_name( $value['package_root'] )
					|| ( 'theme' === $value['target_type']
						? 'style.css' !== $value['main_file']
						: ( ! is_string( $value['main_file'] ) || ! str_ends_with( $value['main_file'], '.php' ) || 104 < strlen( $value['main_file'] ) || str_contains( $value['main_file'], '/' ) || ! \RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier::is_valid( $value['main_file'] ) ) )
					|| ! is_string( $value['canonical_update_uri'] )
					|| \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) !== $value['canonical_update_uri']
					|| ! $this->matches( $value['fingerprint'], '/\Av2:[a-f0-9]{64}\z/D' ) ) {
					return false;
				}
				$facts = $value;
				unset( $facts['fingerprint'] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
				return hash_equals( 'v2:' . hash( 'sha256', json_encode( $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), $value['fingerprint'] );
			}

			/** @param list<string> $keys */
			private function keys( mixed $value, array $keys ): bool {
				return is_array( $value ) && array_keys( $value ) === $keys;
			}

			private function matches( mixed $value, string $pattern ): bool {
				return is_string( $value ) && 1 === preg_match( $pattern, $value );
			}

			private function bounded_identity( mixed $value, int $limit = 191 ): bool {
				return is_string( $value ) && $this->opaque( $value, $limit );
			}

			private function public_url( mixed $value ): bool {
				if ( ! $this->bounded_identity( $value, 2048 ) || str_contains( $value, '\\' ) ) {
					return false;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
				$parts = parse_url( $value );
				return is_array( $parts ) && 'https' === strtolower( $parts['scheme'] ?? '' )
					&& isset( $parts['host'], $parts['path'] ) && '' !== $parts['host']
					&& ! array_intersect( array( 'user', 'pass', 'port', 'query', 'fragment' ), array_keys( $parts ) );
			}

			/** @phpstan-assert-if-true \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact $artifact */
			private function owned_artifact( mixed $artifact ): bool {
				if ( ! is_object( $this->selected ) || ! is_object( $artifact ) || 'RAN\\WPReleaseUpdater\\V1\\Archive\\TemporaryArtifact' !== $artifact::class ) {
					return false;
				}
				$source = ( new ReflectionClass( $this->selected ) )->getFileName();
				$file   = ( new ReflectionClass( $artifact ) )->getFileName();
				return is_string( $source ) && is_string( $file )
					&& realpath( $file ) === realpath( dirname( $source, 2 ) . '/Archive/TemporaryArtifact.php' );
			}

			private function discard_malformed_artifact( string $operation, mixed $result ): string {
				if ( 'list' === $operation ) {
					return 'not_applicable';
				}
				$artifact = is_array( $result ) && is_array( $result['value'] ?? null ) ? ( $result['value']['artifact'] ?? null ) : null;
				try {
					if ( 'acquire' === $operation && $this->owned_artifact( $artifact ) ) {
						return $artifact->discard() || $artifact->discard() ? 'complete' : 'failed';
					}
				} catch ( Throwable ) {
					return 'failed';
				}
				$cleanup = is_array( $result ) ? ( $result['cleanup_status'] ?? null ) : null;
				return in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true ) ? $cleanup : 'failed';
			}

			/** @param array<array-key,mixed> $value */
			private function valid_conditional( array $value ): bool {
				foreach ( $value as $key => $item ) {
					if ( ! in_array( $key, array( 'etag', 'last_modified' ), true ) || ( null !== $item && ! is_string( $item ) ) ) {
						return false;
					}
				}
				return true;
			}

			private function opaque( string $value, int $limit ): bool {
				return '' !== $value && strlen( $value ) <= $limit && 1 === preg_match( '//u', $value ) && 1 === preg_match( '/\\A[^\\p{C}\\p{Z}\\s]+\\z/u', $value );
			}

			/** @return array{ok:false,code:string,value:null,retry_after:null,cleanup_status:string,rejections:null} */
			private function failure( string $code, string $cleanup = 'not_applicable' ): array {
				return array(
					'ok'             => false,
					'code'           => $code,
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => $cleanup,
					'rejections'     => null,
				);
			}
		};
	}

	public function has_registered_target( string $target_type, string $installed_package_identity ): bool {
		if ( is_callable( array( $this->broker, 'has_registered_target' ) ) ) {
			return true === $this->broker->has_registered_target( $target_type, $installed_package_identity );
		}
		return false;
	}

	/** @return array<string,mixed> */
	public function diagnostics(): array {
		if ( ! is_callable( array( $this->broker, 'diagnostics' ) ) ) {
			throw new RuntimeException( 'Invalid broker handle.' );
		}
		return $this->broker->diagnostics();
	}

	private function target( string $type, string $file, string $provider, string $repository, string $repository_id, string $channel, string $policy, ?callable $credentials, mixed $maximum_artifact_bytes ): object {
		$declaration = array(
			'target_type'              => $type,
			'installed_file'           => $file,
			'provider_code'            => $provider,
			'repository_locator'       => $repository,
			'repository_identity'      => $repository_id,
			'channel'                  => $channel,
			'update_policy'            => $policy,
			'credential_resolver'      => $credentials,
			'maximum_artifact_bytes'   => $maximum_artifact_bytes,
			'operation_guard'          => $this->operation_guard,
			'native_mutation_begin'    => $this->native_mutation_begin,
			'native_mutation_complete' => $this->native_mutation_complete,
			'descriptor_admission'     => $this->descriptor_admission,
		);
		if ( $this->allow_mutable_automatic_updates ) {
			$declaration['allow_mutable_automatic_updates'] = true;
		}
		if ( null !== $this->canonical_update_uri ) {
			$declaration['canonical_update_uri'] = $this->canonical_update_uri;
		}
		if ( null !== $this->release_source ) {
			$declaration['source'] = $this->release_source;
		}
		return new class( $this->broker, $declaration ) {
			private int $submission_id = 0;
			private bool $submitted    = false;
			private bool $accepted     = false;
			private ?string $code      = null;

			/** @param array<string,mixed> $declaration */
			public function __construct( private object $broker, private array $declaration ) {
			}

			public function register(): bool {
				if ( $this->submitted ) {
					if ( ! $this->accepted || 0 === $this->submission_id ) {
						return false;
					}
					if ( ! is_callable( array( $this->broker, 'target_status' ) ) ) {
						throw new RuntimeException( 'Invalid broker handle.' );
					}
					return 'inactive' !== ( $this->broker->target_status( $this->submission_id )['state'] ?? null );
				}
				$this->submitted = true;
				if ( ! is_callable( array( $this->broker, 'register_target' ) ) ) {
					throw new RuntimeException( 'Invalid broker handle.' );
				}
				$result              = $this->broker->register_target( $this->declaration );
				$this->submission_id = $result['submission_id'];
				$this->accepted      = $result['accepted'];
				$this->code          = $result['code'];
				return $this->accepted;
			}

			/** @return array<string,mixed> */
			public function status(): array {
				if ( 0 < $this->submission_id ) {
					if ( ! is_callable( array( $this->broker, 'target_status' ) ) ) {
						throw new RuntimeException( 'Invalid broker handle.' );
					}
					return $this->broker->target_status( $this->submission_id );
				}
				if ( $this->submitted ) {
					return array(
						'state'                => 'inactive',
						'declaration_accepted' => false,
						'hooks_registered'     => false,
						'code'                 => $this->code,
						'native'               => null,
					);
				}
				return array(
					'state'                => 'new',
					'declaration_accepted' => false,
					'hooks_registered'     => false,
					'code'                 => 'target_unregistered',
					'native'               => null,
				);
			}

			/** @return array<string,mixed> */
			public function diagnostics(): array {
				if ( 0 < $this->submission_id ) {
					if ( ! is_callable( array( $this->broker, 'target_diagnostics' ) ) ) {
						throw new RuntimeException( 'Invalid broker handle.' );
					}
					return $this->broker->target_diagnostics( $this->submission_id );
				}
				if ( $this->submitted ) {
					return array(
						'state'       => 'inactive',
						'diagnostics' => array( array( 'code' => $this->code ) ),
					);
				}
				return array(
					'state'       => 'new',
					'diagnostics' => array(),
				);
			}

			public function refresh(): bool {
				if ( 0 >= $this->submission_id ) {
					return false;
				}
				if ( ! is_callable( array( $this->broker, 'refresh_target' ) ) ) {
					throw new RuntimeException( 'Invalid broker handle.' );
				}
				return $this->broker->refresh_target( $this->submission_id );
			}
		};
	}
};
