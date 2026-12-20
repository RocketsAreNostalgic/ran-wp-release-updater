<?php

/**
 * Pre-selection request broker and registrar entrypoint.
 *
 * Registers this physical copy as a runtime candidate without loading
 * selected-root lifecycle symbols ahead of broker selection.
 */

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\RuntimeCopySelector;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

$ran_wp_release_updater_bootstrap = static function (): object {
	$rethrow_observer    = static function ( Throwable $error ): void {
		if ( class_exists( RequestProtocolValidator::class, false )
			&& in_array( 'is_observer_error', get_class_methods( RequestProtocolValidator::class ), true )
			&& RequestProtocolValidator::is_observer_error( $error ) ) {
			throw $error;
		}
	};
	$valid_version       = static function ( string $value ): bool {
		if ( ! preg_match( '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $value, $m ) ) {
			return false;
		}
		foreach ( isset( $m[4] ) ? explode( '.', $m[4] ) : array() as $id ) {
			if ( preg_match( '/\A[0-9]+\z/D', $id ) && ! preg_match( '/\A(?:0|[1-9]\d*)\z/D', $id ) ) {
				return false;
			}
		}
		return true;
	};
	$has_cred_prefix     = static fn ( string $value ): bool => 1 === preg_match( '/gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|(?<![a-z0-9])sk-|shp(?:at|ca|pa|ss)_|dop_v1_/i', $value )
		|| 1 === preg_match( '/AKIA|ASIA|AROA|AIDA|ABIA|ACCA|AGPA|ANPA|ANVA|APKA|eyJ|AT(?:BB|CTT3|ATT3)|AIza|ya29\./', $value );
	$screen_copy_slug    = static fn ( ?string $slug ): ?string => null !== $slug && '' !== $slug && ! str_contains( $slug, '..' )
		&& 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $slug )
		&& ! $has_cred_prefix( $slug )
		? $slug
		: null;
	$screen_copy_version = static function ( ?string $version ) use ( $valid_version, $has_cred_prefix ): ?string {
		if ( null === $version || '' === $version || 64 < strlen( $version ) || ! $valid_version( $version ) ) {
			return null;
		}
		if ( class_exists( RequestProtocolValidator::class, false )
			&& in_array( 'screen_copy_version', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			return RequestProtocolValidator::screen_copy_version( $version );
		}
		if ( $has_cred_prefix( $version )
			|| 1 === preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey/i', $version ) ) {
			return null;
		}
		return $version;
	};
	$copy_slug_of        = static function ( string $path ) use ( $screen_copy_slug ): ?string {
		if ( '' === $path || str_contains( $path, "\0" ) ) {
			return null;
		}
		if ( class_exists( RequestProtocolValidator::class, false )
			&& in_array( 'copy_slug_from_path', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			return RequestProtocolValidator::copy_slug_from_path( $path );
		}
		$real = realpath( $path );
		if ( ! is_string( $real ) ) {
			return null;
		}
		$norm = rtrim( str_replace( '\\', '/', $real ), '/' );
		if ( '' === $norm ) {
			return null;
		}
		$roots = array();
		foreach ( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $const ) {
			if ( defined( $const ) && is_string( constant( $const ) ) && '' !== constant( $const ) ) {
				$roots[] = constant( $const );
			}
		}
		if ( defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ) {
			$roots[] = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'themes';
		}
		if ( isset( $GLOBALS['wp_theme_directories'] ) && is_array( $GLOBALS['wp_theme_directories'] ) ) {
			foreach ( $GLOBALS['wp_theme_directories'] as $dir ) {
				if ( is_string( $dir ) && '' !== $dir ) {
					$roots[] = $dir;
				}
			}
		}
		if ( function_exists( 'get_theme_root' ) ) {
			try {
				$theme_root = get_theme_root();
				if ( is_string( $theme_root ) && '' !== $theme_root ) {
					$roots[] = $theme_root;
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Treat unavailable theme-root helpers as absent roots.
			}
		}
		$norm_roots = array();
		foreach ( $roots as $r ) {
			if ( str_contains( $r, "\0" ) ) {
				continue;
			}
			$rr = realpath( $r );
			if ( is_string( $rr ) ) {
				$nr = rtrim( str_replace( '\\', '/', $rr ), '/' );
				if ( '' !== $nr ) {
					$norm_roots[ $nr ] = true;
				}
			}
		}
		$ordered = array_keys( $norm_roots );
		usort( $ordered, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$ci = '\\' === DIRECTORY_SEPARATOR;
		foreach ( $ordered as $r ) {
			$prefix = $r . '/';
			if ( $ci ? 0 === stripos( $norm, $prefix ) : str_starts_with( $norm, $prefix ) ) {
				return $screen_copy_slug( explode( '/', substr( $norm, strlen( $prefix ) ), 2 )[0] );
			}
		}
		return null;
	};
	$emit_failure        = static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ) use ( $screen_copy_slug, $screen_copy_version ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		$screened = null;
		if ( null !== $detail && '' !== $detail ) {
			if ( in_array( $detail, array( 'package_version', 'php_floor', 'wordpress_floor' ), true )
				|| 1 === preg_match( '/\Aprotocol [0-9]{1,4}, expected 15\z/D', $detail ) ) {
				$screened = $detail;
			} elseif ( class_exists( RequestProtocolValidator::class, false )
				&& in_array( 'screen_runtime_detail', get_class_methods( RequestProtocolValidator::class ), true ) ) {
				$screened = RequestProtocolValidator::screen_runtime_detail( $detail );
			}
		}
		$safe_slug    = $screen_copy_slug( $copy_slug );
		$safe_version = $screen_copy_version( $copy_version );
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
					'copy_slug'     => $safe_slug,
					'copy_version'  => $safe_version,
				)
			);
		} catch ( Throwable $error ) {
			if ( class_exists( RequestProtocolValidator::class, false )
				&& in_array( 'mark_observer_error', get_class_methods( RequestProtocolValidator::class ), true ) ) {
				RequestProtocolValidator::mark_observer_error( $error );
			}
			throw $error;
		}
	};

	$broker_key        = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === RequestBroker::class
		? 'ran_wp_release_updater_v1_broker'
		: 'ran_wp_release_updater_v1_broker_' . hash( 'sha256', RequestBroker::class );
	$provenance_key    = $broker_key . '_provenance';
	$bootstrap_failure = null;
	$fail              = static fn ( string $reason, ?string $detail = null ): array => array(
		'reason' => $reason,
		'detail' => $detail,
	);
	$symbol_from_root  = static function ( string $symbol, string $root, string $relative ): ?bool {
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
	$package_origin    = static function ( string $root, ?string $source = null, ?array &$failure = null ) use ( $valid_version, $fail ): ?array {
		$record = static function ( string $reason, ?string $detail = null ) use ( &$failure, $fail ): ?array {
			$failure = $fail( $reason, $detail );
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
		$source = is_string( $source ) ? $source : realpath( $broker_source );
		if ( ! is_string( $source ) || realpath( $broker_source ) !== $source ) {
			return $record( 'broker_origin_invalid' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local runtime metadata read before WordPress bootstrap.
			$raw_copy = file_get_contents( $copy_file );
			if ( false === $raw_copy ) {
				return $record( 'candidate_unreadable' );
			}
			$copy = json_decode( $raw_copy, true, 512, JSON_THROW_ON_ERROR );
		} catch ( Throwable ) {
			return $record( 'manifest_json_invalid' );
		}
		if ( ! is_array( $copy ) || array_is_list( $copy )
			|| array_keys( $copy ) !== array( 'package_revision', 'package_version', 'php_floor', 'runtime_file', 'runtime_protocol', 'wordpress_floor' ) ) {
			return $record( 'manifest_keys_invalid' );
		}
		if ( ! is_string( $copy['package_revision'] ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $copy['package_revision'] ) ) {
			return $record( 'package_revision_invalid' );
		}
		if ( 'runtime.php' !== $copy['runtime_file'] ) {
			return $record( 'runtime_file_invalid' );
		}
		if ( ! in_array( $copy['runtime_protocol'], array( 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15 ), true ) ) {
			return $record( 'runtime_protocol_mismatch', is_int( $copy['runtime_protocol'] ) ? 'protocol ' . $copy['runtime_protocol'] . ', expected 15' : null );
		}
		foreach ( array( 'package_version', 'php_floor', 'wordpress_floor' ) as $field ) {
			if ( ! is_string( $copy[ $field ] ) || ! $valid_version( $copy[ $field ] ) ) {
				return $record( 'manifest_version_invalid', $field );
			}
		}
		$src_dir = $root . DIRECTORY_SEPARATOR . 'src';
		foreach ( array( $src_dir, $src_dir . DIRECTORY_SEPARATOR . 'Runtime' ) as $dir ) {
			if ( is_link( $dir ) ) {
				return $record( 'symlink_in_runtime' );
			}
			if ( ! is_dir( $dir ) ) {
				return $record( 'candidate_files_missing' );
			}
			if ( realpath( $dir ) !== $dir ) {
				return $record( 'symlink_in_runtime' );
			}
		}
		$files = array( 'bootstrap.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RuntimeCopySelector.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' );
		$jm    = $root . DIRECTORY_SEPARATOR . 'json-manifest.php';
		if ( file_exists( $jm ) || is_link( $jm ) ) {
			$files[] = 'json-manifest.php';
		}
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
			'version'  => $copy['package_version'],
		);
	};

	$broker_unloaded           = ! class_exists( RequestBroker::class, false );
	$bootstrap_culprit_root    = null;
	$bootstrap_culprit_version = null;
	$current_origin            = $broker_unloaded ? $package_origin( __DIR__, null, $bootstrap_failure ) : null;
	if ( $broker_unloaded && null === $current_origin ) {
		$bootstrap_culprit_root = __DIR__;
	}
	if ( is_array( $current_origin ) && 15 !== $current_origin['protocol'] ) {
		$bootstrap_failure         = $fail( 'runtime_protocol_mismatch', 'protocol ' . $current_origin['protocol'] . ', expected 15' );
		$bootstrap_culprit_root    = $current_origin['root'];
		$bootstrap_culprit_version = $current_origin['version'];
		$current_origin            = null;
	}
	if ( $broker_unloaded && is_array( $current_origin ) ) {
		$conflict_class = null;
		foreach (
			array(
				SelectedRuntimeState::class     => 'src/Runtime/SelectedRuntimeState.php',
				RuntimeCopySelector::class      => 'src/Runtime/RuntimeCopySelector.php',
				RequestProtocolValidator::class => 'src/Runtime/RequestProtocolValidator.php',
			) as $cls => $rel
		) {
			if ( false === $symbol_from_root( $cls, $current_origin['root'], $rel ) ) {
				$conflict_class = $cls;
				break;
			}
		}
		if ( null !== $conflict_class ) {
			$bootstrap_failure = $fail( 'symbol_conflict' );
			try {
				$foreign_file           = ( new ReflectionClass( $conflict_class ) )->getFileName();
				$bootstrap_culprit_root = is_string( $foreign_file ) ? dirname( $foreign_file ) : null;
			} catch ( Throwable ) {
				$bootstrap_culprit_root = null;
			}
			$current_origin = null;
		} else {
			require_once $current_origin['source'];
		}
	}

	$broker_origin        = static function ( object|string $broker ) use ( $current_origin, $package_origin ): ?array {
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
		$origin = is_array( $current_origin ) && $source === $current_origin['source']
			? $current_origin
			: $package_origin( dirname( $source, 3 ), $source );
		if ( ! is_array( $origin ) ) {
			return null;
		}
		$origin['broker'] = is_object( $broker ) ? $broker : null;
		return $origin;
	};
	$cached_broker_origin = static function ( mixed $broker, mixed $provenance ) use ( $symbol_from_root ): ?array {
		if ( ! is_object( $broker ) || ! is_array( $provenance ) || ( $provenance['broker'] ?? null ) !== $broker
			|| ! is_string( $provenance['root'] ?? null ) || ! is_string( $provenance['source'] ?? null ) ) {
			return null;
		}
		$source = realpath( $provenance['root'] . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestBroker.php' );
		return is_string( $source ) && $source === $provenance['source'] && true === $symbol_from_root( $broker::class, $provenance['root'], 'src/Runtime/RequestBroker.php' )
			? $provenance
			: null;
	};

	$existing_broker   = $GLOBALS[ $broker_key ] ?? null;
	$cached_provenance = $cached_broker_origin( $existing_broker, $GLOBALS[ $provenance_key ] ?? null );
	$class_origin      = is_array( $cached_provenance )
		? $cached_provenance
		: ( null === $existing_broker ? $broker_origin( RequestBroker::class ) : null );
	$can_create_broker = is_array( $class_origin ) && 15 === ( $class_origin['protocol'] ?? null )
		&& is_string( $class_origin['root'] ?? null ) && realpath( __DIR__ ) === $class_origin['root'];
	if ( null === $existing_broker && $can_create_broker ) {
		$origin_root    = $class_origin['root'];
		$state_source   = $origin_root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'SelectedRuntimeState.php';
		$state_expected = realpath( $state_source );
		if ( is_link( $state_source ) || ! is_file( $state_source ) || ! is_string( $state_expected ) || $state_expected !== $state_source ) {
			$bootstrap_failure         = $fail( is_link( $state_source ) || ( is_string( $state_expected ) && $state_expected !== $state_source ) ? 'symlink_in_runtime' : 'candidate_files_missing' );
			$bootstrap_culprit_root    = $origin_root;
			$bootstrap_culprit_version = is_string( $class_origin['version'] ?? null ) ? $class_origin['version'] : null;
			$can_create_broker         = false;
		} else {
			if ( ! class_exists( SelectedRuntimeState::class, false ) ) {
				require_once $state_expected;
			}
			$can_create_broker = true === $symbol_from_root( SelectedRuntimeState::class, $origin_root, 'src/Runtime/SelectedRuntimeState.php' );
			if ( ! $can_create_broker ) {
				$bootstrap_failure = $fail( 'symbol_conflict' );
			}
		}
	}

	$broker          = $existing_broker;
	$created_broker  = false;
	$can_schedule    = false;
	$boundary_missed = false;
	$selected_state  = null;
	if ( null === $broker && $can_create_broker ) {
		if ( function_exists( 'doing_action' ) && function_exists( 'did_action' ) && function_exists( 'add_action' ) ) {
			try {
				$running      = doing_action( 'after_setup_theme' );
				$can_schedule = ! $running && ! did_action( 'after_setup_theme' );
				if ( $running ) {
					$hook         = $GLOBALS['wp_filter']['after_setup_theme'] ?? null;
					$priority     = is_object( $hook ) && is_callable( array( $hook, 'current_priority' ) ) ? $hook->current_priority() : null;
					$can_schedule = is_int( $priority ) && PHP_INT_MAX > $priority;
				}
				$boundary_missed = ! $can_schedule;
			} catch ( Throwable ) {
				$boundary_missed = true;
			}
		}
		$selected_state = new SelectedRuntimeState();
		$broker         = new RequestBroker( $boundary_missed, $selected_state, true, $emit_failure );
		$selected_state->bind( $broker );
		$class_origin['broker'] = $broker;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is always ran_wp_release_updater_v1_broker or prefix-scoped ran_wp_release_updater_v1_broker_<sha256>.
		$GLOBALS[ $broker_key ] = $broker;
		$created_broker         = true;
	}

	$broker_provenance = $created_broker
		? $class_origin
		: ( is_array( $cached_provenance ) ? $cached_provenance : ( is_object( $broker ) ? $broker_origin( $broker ) : null ) );
	$selector_ok       = static function ( string $root ): bool {
		if ( ! class_exists( RuntimeCopySelector::class, false ) ) {
			return false;
		}
		try {
			$cls      = new ReflectionClass( RuntimeCopySelector::class );
			$source   = $cls->getFileName();
			$source   = is_string( $source ) ? realpath( $source ) : false;
			$expected = realpath( $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RuntimeCopySelector.php' );
			$const    = $cls->getReflectionConstant( 'FULL_REALPATH_CACHE_ENTRYPOINT_VERIFICATION' );
		} catch ( Throwable ) {
			return false;
		}
		return is_string( $source ) && is_string( $expected ) && $source === $expected
			&& $cls->hasMethod( 'verify_selected_entrypoint' ) && $cls->getMethod( 'verify_selected_entrypoint' )->isPublic()
			&& false !== $const && $const->isPublic() && true === $const->getValue();
	};
	$broker_compatible = is_array( $broker_provenance ) && $broker instanceof RequestBroker && $selector_ok( $broker_provenance['root'] );
	if ( $broker_compatible ) {
		foreach ( array( 'protocol_version', 'register_candidate', 'activate', 'register_target', 'release_source', 'target_status', 'target_diagnostics', 'refresh_target', 'diagnostics' ) as $method ) {
			if ( ! is_callable( array( $broker, $method ) ) ) {
				$broker_compatible = false;
				break;
			}
		}
	}
	if ( $broker_compatible ) {
		try {
			$reported          = $broker->protocol_version();
			$broker_compatible = 15 === $reported;
			if ( ! $broker_compatible ) {
				$bootstrap_failure = $fail( 'runtime_protocol_mismatch', is_int( $reported ) ? 'protocol ' . $reported . ', expected 15' : null );
			}
		} catch ( Throwable ) {
			$bootstrap_failure = $fail( 'broker_protocol_check_failed' );
			$broker_compatible = false;
		}
	}

	if ( $broker_compatible ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is always ran_wp_release_updater_v1_broker_provenance or prefix-scoped variant.
		$GLOBALS[ $provenance_key ] = $broker_provenance;
		$broker->register_candidate( __DIR__ . '/runtime-copy.json' );
		if ( $created_broker && $can_schedule && null !== $selected_state ) {
			add_action(
				'after_setup_theme',
				static function () use ( $selected_state ): void {
					$selected_state->activate();
				},
				PHP_INT_MAX,
				0
			);
		}
	} else {
		if ( null === $bootstrap_failure ) {
			$bad_protocol = $broker_provenance['protocol'] ?? $class_origin['protocol'] ?? null;
			if ( is_array( $broker_provenance ) && 15 === ( $broker_provenance['protocol'] ?? null ) && $broker instanceof RequestBroker ) {
				$bootstrap_failure = $fail( 'broker_abi_incompatible' );
			} elseif ( ( is_array( $broker_provenance ) || is_array( $class_origin ) ) && 15 !== $bad_protocol ) {
				$bootstrap_failure = $fail( 'runtime_protocol_mismatch', is_int( $bad_protocol ) ? 'protocol ' . $bad_protocol . ', expected 15' : null );
			} else {
				$bootstrap_failure = $fail( 'broker_origin_invalid' );
			}
		}
		// Never unset a broker belonging to a different class family (RequestBroker is final).
		if ( $broker instanceof RequestBroker
			&& is_array( $broker_provenance )
			&& is_array( $package_origin( $broker_provenance['root'], $broker_provenance['source'] ) ) ) {
			unset( $GLOBALS[ $broker_key ] );
		}
		unset( $GLOBALS[ $provenance_key ] );
		if ( null === $bootstrap_culprit_root ) {
			$foreign_origin = is_array( $broker_provenance ) ? $broker_provenance : ( is_array( $class_origin ) ? $class_origin : null );
			if ( is_array( $foreign_origin ) && is_string( $foreign_origin['root'] ?? null ) ) {
				$bootstrap_culprit_root    = $foreign_origin['root'];
				$bootstrap_culprit_version = is_string( $foreign_origin['version'] ?? null ) ? $foreign_origin['version'] : null;
			} elseif ( is_object( $broker ) ) {
				try {
					$broker_file            = ( new ReflectionClass( $broker ) )->getFileName();
					$bootstrap_culprit_root = is_string( $broker_file ) ? dirname( $broker_file ) : null;
				} catch ( Throwable ) {
					$bootstrap_culprit_root = null;
				}
			}
		}
		$conflict_slug    = is_string( $bootstrap_culprit_root ) ? $copy_slug_of( $bootstrap_culprit_root ) : null;
		$conflict_version = $screen_copy_version( $bootstrap_culprit_version );
		$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $bootstrap_failure['reason'], $bootstrap_failure['detail'], null, null, $conflict_slug, $conflict_version );
		$broker = new class( $conflict_slug, $conflict_version ) {
			/** @var list<array{code:string}> */
			private array $d = array( array( 'code' => 'protocol_conflict_inactive' ) );

			public function __construct(
				private ?string $failing_copy_slug,
				private ?string $failing_copy_version
			) {}

			public function protocol_version(): int {
				return 15;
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
					'diagnostics' => $this->d,
				);
			}
			/** @return array<string,mixed> */
			public function diagnostics(): array {
				return array(
					'protocol_version'     => 15,
					'state'                => 'conflict',
					'activation_attempted' => false,
					'candidate_count'      => 0,
					'submission_count'     => 0,
					'logical_target_count' => 0,
					'diagnostics'          => $this->d,
					'failing_copy_slug'    => $this->failing_copy_slug,
					'failing_copy_version' => $this->failing_copy_version,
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
					'diagnostics' => $this->d,
				);
			}
			public function refresh_target( int $id ): bool {
				unset( $id );
				return false;
			}
		};
	}

	$opaque         = static fn ( string $v, int $limit ): bool => '' !== $v && strlen( $v ) <= $limit && 1 === preg_match( '//u', $v ) && 1 === preg_match( '/\A[^\p{C}\p{Z}\s]+\z/u', $v );
	$bounded        = static fn ( mixed $v, int $limit = 191 ): bool => is_string( $v ) && $opaque( $v, $limit );
	$keys           = static fn ( mixed $v, array $k ): bool => is_array( $v ) && array_keys( $v ) === $k;
	$matches        = static fn ( mixed $v, string $p ): bool => is_string( $v ) && 1 === preg_match( $p, $v );
	$owned_artifact = static function ( ?object $selected, mixed $artifact ): bool {
		if ( ! is_object( $selected ) || ! is_object( $artifact ) || TemporaryArtifact::class !== $artifact::class ) {
			return false;
		}
		$src  = ( new ReflectionClass( $selected ) )->getFileName();
		$file = ( new ReflectionClass( $artifact ) )->getFileName();
		return is_string( $src ) && is_string( $file ) && realpath( $file ) === realpath( dirname( $src, 2 ) . '/Archive/TemporaryArtifact.php' );
	};
	$valid_listing  = static function ( mixed $value ) use ( $keys, $matches, $bounded ): bool {
		if ( ! $keys( $value, array( 'candidates', 'conditional', 'diagnostics', 'not_modified', 'rate_limit', 'search_exhausted' ) )
			|| ! is_array( $value['candidates'] ) || ! array_is_list( $value['candidates'] ) || count( $value['candidates'] ) > 8
			|| ! is_bool( $value['not_modified'] ) || ! is_bool( $value['search_exhausted'] )
			|| ! ReleaseRejection::valid_diagnostics( $value['diagnostics'] )
			|| ( $value['not_modified'] && ( null !== $value['diagnostics'] || array() !== $value['candidates'] ) )
			|| ! $keys( $value['conditional'], array( 'etag', 'last_modified' ) )
			|| ! $keys( $value['rate_limit'], array( 'limited', 'remaining', 'reset_at', 'retry_after' ) ) ) {
			return false;
		}
		foreach ( array(
			'etag'          => 512,
			'last_modified' => 128,
		) as $k => $limit ) {
			$item = $value['conditional'][ $k ];
			if ( null !== $item && ( ! is_string( $item ) || strlen( $item ) > $limit || 1 !== preg_match( '/\A[\x20-\x7E]*\z/D', $item ) ) ) {
				return false;
			}
		}
		$rate = $value['rate_limit'];
		if ( false !== $rate['limited'] || 0 !== $rate['retry_after'] ) {
			return false;
		}
		foreach ( array( 'remaining', 'reset_at' ) as $k ) {
			if ( null !== $rate[ $k ] && ( ! is_int( $rate[ $k ] ) || 0 > $rate[ $k ] ) ) {
				return false;
			}
		}
		foreach ( $value['candidates'] as $c ) {
			if ( is_array( $c ) && array_key_exists( 'artifact_identity', $c ) ) {
				$sha = $c['artifact_sha256'] ?? null;
				if ( ! $bounded( $c['artifact_identity'] ) || ( null !== $sha && ! $matches( $sha, '/\A[a-f0-9]{64}\z/D' ) ) ) {
					return false;
				}
				unset( $c['artifact_identity'], $c['artifact_sha256'] );
			}
			if ( ! $keys( $c, array( 'details_url', 'expected_asset_names', 'prerelease', 'publication_immutable', 'published_at', 'release_identity', 'tag', 'version' ) )
				|| ! $bounded( $c['details_url'], 2048 ) || str_contains( $c['details_url'], '\\' ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate details_url independently of WordPress helpers.
			$u = parse_url( $c['details_url'] );
			if ( ! is_array( $u ) || 'https' !== strtolower( $u['scheme'] ?? '' ) || ! isset( $u['host'], $u['path'] ) || '' === $u['host']
				|| array_intersect( array( 'user', 'pass', 'port', 'query', 'fragment' ), array_keys( $u ) )
				|| ! is_array( $c['expected_asset_names'] ) || ! array_is_list( $c['expected_asset_names'] ) || 2 < count( $c['expected_asset_names'] )
				|| ! is_bool( $c['prerelease'] ) || ! is_bool( $c['publication_immutable'] )
				|| ! $matches( $c['published_at'], '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z\z/D' )
				|| ! $bounded( $c['release_identity'] ) || ! $bounded( $c['tag'] )
				|| ! is_string( $c['version'] ) || null === ReleaseVersion::normalize( $c['version'] ) ) {
				return false;
			}
			foreach ( $c['expected_asset_names'] as $name ) {
				if ( ! $matches( $name, '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di' ) ) {
					return false;
				}
			}
		}
		return true;
	};
	$valid_inspect  = static function ( mixed $v ) use ( $keys, $matches, $bounded ): bool {
		$req       = array( 'artifact_filename', 'artifact_identity', 'artifact_sha256', 'artifact_size', 'assurance_facts', 'canonical_update_uri', 'channel', 'commit_identity', 'main_file', 'maximum_artifact_bytes', 'package_root', 'php_runtime_version', 'provider_code', 'release_identity', 'repository_identity', 'repository_locator', 'tag', 'target_type', 'version', 'wordpress_runtime_version', 'fingerprint' );
		$assurance = array( 'exact_artifact_identity', 'exact_commit_identity', 'exact_reacquisition_supported', 'exact_release_identity', 'provenance_verified', 'publication_immutable', 'repository_identity_stable', 'trusted_digest_source' );
		if ( ! $keys( $v, $req ) || ! $keys( $v['assurance_facts'], $assurance )
			|| ! is_int( $v['artifact_size'] ) || 1 > $v['artifact_size']
			|| ! is_int( $v['maximum_artifact_bytes'] ) || $v['artifact_size'] > $v['maximum_artifact_bytes']
			|| ! in_array( $v['target_type'], array( 'plugin', 'theme' ), true )
			|| ! in_array( $v['channel'], array( 'stable', 'prerelease' ), true ) ) {
			return false;
		}
		foreach ( $assurance as $k ) {
			if ( ! is_bool( $v['assurance_facts'][ $k ] ) ) {
				return false;
			}
		}
		foreach ( array( 'artifact_identity', 'release_identity', 'repository_identity', 'tag' ) as $k ) {
			if ( ! $bounded( $v[ $k ] ) ) {
				return false;
			}
		}
		if ( $v['assurance_facts']['exact_commit_identity'] ? ! $bounded( $v['commit_identity'] ) : ( null !== $v['commit_identity'] && ! $bounded( $v['commit_identity'] ) ) ) {
			return false;
		}
		if ( ! $v['assurance_facts']['trusted_digest_source']
			&& ( $v['assurance_facts']['publication_immutable'] || $v['assurance_facts']['provenance_verified'] ) ) {
			return false;
		}
		if ( ! is_string( $v['php_runtime_version'] ) || null === ReleaseVersion::normalize_php_version( $v['php_runtime_version'] )
			|| ! is_string( $v['wordpress_runtime_version'] ) || null === ReleaseVersion::normalize_header( $v['wordpress_runtime_version'] )
			|| ! is_string( $v['version'] ) || null === ReleaseVersion::normalize( $v['version'] )
			|| ! $bounded( $v['repository_locator'], 512 )
			|| ! $matches( $v['provider_code'], '/\A[a-z][a-z0-9_-]{0,31}\z/D' )
			|| ! $matches( $v['artifact_filename'], '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di' )
			|| ! $matches( $v['artifact_sha256'], '/\A[a-f0-9]{64}\z/D' )
			|| ! is_string( $v['package_root'] ) || ! PackageDirectory::is_valid_name( $v['package_root'] )
			|| ( 'theme' === $v['target_type']
				? 'style.css' !== $v['main_file']
				: ( ! is_string( $v['main_file'] ) || ! str_ends_with( $v['main_file'], '.php' ) || 104 < strlen( $v['main_file'] ) || str_contains( $v['main_file'], '/' ) || ! PluginFileIdentifier::is_valid( $v['main_file'] ) ) )
			|| ! is_string( $v['canonical_update_uri'] ) || CanonicalUpdateUri::canonicalize( $v['canonical_update_uri'] ) !== $v['canonical_update_uri']
			|| ! $matches( $v['fingerprint'], '/\Av2:[a-f0-9]{64}\z/D' ) ) {
			return false;
		}
		$facts = $v;
		unset( $facts['fingerprint'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical fingerprint verification without WordPress helpers.
		return hash_equals( 'v2:' . hash( 'sha256', json_encode( $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), $v['fingerprint'] );
	};
	$valid_envelope = static function ( ?object $selected, string $op, mixed $result ) use ( $keys, $matches, $valid_listing, $valid_inspect, $owned_artifact ): bool {
		if ( ! is_array( $result ) || ! array_key_exists( 'rejections', $result ) ) {
			return false;
		}
		$rejections = $result['rejections'];
		unset( $result['rejections'] );
		if ( null !== $rejections ) {
			if ( false !== ( $result['ok'] ?? null ) || 'package_incompatible' !== ( $result['code'] ?? null )
				|| ! is_array( $rejections ) || array() === $rejections || ! array_is_list( $rejections ) || 16 < count( $rejections ) ) {
				return false;
			}
			foreach ( $rejections as $r ) {
				if ( ! $keys( $r, array( 'reason', 'detail' ) )
					|| ! $matches( $r['reason'], '/\A[a-z][a-z0-9_]{0,63}\z/D' )
					|| ( null !== $r['detail'] && ! $matches( $r['detail'], '/\A[\x20-\x7E]{1,120}\z/D' ) ) ) {
					return false;
				}
			}
		}
		if ( ! $keys( $result, array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ) ) || ! is_bool( $result['ok'] ) || ! is_string( $result['code'] ) ) {
			return false;
		}
		$cleanup = $result['cleanup_status'];
		if ( $result['ok'] ) {
			if ( null !== $result['retry_after'] ) {
				return false;
			}
			return match ( $op ) {
				'list' => 'not_applicable' === $cleanup && $valid_listing( $result['value'] )
					&& ( $result['value']['not_modified'] ? 'releases_not_modified' : 'releases_listed' ) === $result['code'],
				'inspect' => 'release_inspected' === $result['code'] && 'complete' === $cleanup && $valid_inspect( $result['value'] ),
				'acquire' => 'release_acquired' === $result['code'] && 'retained' === $cleanup
					&& $keys( $result['value'], array( 'inspection', 'artifact' ) )
					&& $valid_inspect( $result['value']['inspection'] ) && $owned_artifact( $selected, $result['value']['artifact'] ),
				default => false,
			};
		}
		$codes = array( 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'filesystem_unsupported', 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'rate_limited', 'plan_feature_unavailable', 'release_unavailable', 'package_incompatible', 'release_changed', 'operation_failed', 'cleanup_failed' );
		if ( null !== $result['value'] || ! in_array( $result['code'], $codes, true )
			|| ! in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true )
			|| ( 'list' === $op && ( 'not_applicable' !== $cleanup || in_array( $result['code'], array( 'invalid_release', 'package_incompatible', 'release_changed', 'cleanup_failed' ), true ) ) )
			|| ( 'release_changed' === $result['code'] && ( 'acquire' !== $op || 'not_applicable' === $cleanup ) )
			|| ( 'cleanup_failed' === $result['code'] && 'failed' !== $cleanup )
			|| ( in_array( $result['code'], array( 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'unsupported_provider', 'filesystem_unsupported', 'credential_unavailable' ), true ) && 'not_applicable' !== $cleanup ) ) {
			return false;
		}
		return 'rate_limited' === $result['code']
			? null === $result['retry_after'] || ( is_int( $result['retry_after'] ) && 1 <= $result['retry_after'] && 86400 >= $result['retry_after'] )
			: null === $result['retry_after'];
	};
	$call_broker    = static function ( object $target_broker, string $method, mixed ...$args ): mixed {
		if ( ! is_callable( array( $target_broker, $method ) ) ) {
			throw new RuntimeException( 'Invalid broker handle.' );
		}
		return $target_broker->{$method}( ...$args );
	};

	return new class( $broker, __DIR__, $call_broker, $rethrow_observer, $opaque, $valid_envelope, $owned_artifact ) {
		private ?Closure $operation_guard             = null;
		private ?Closure $native_mutation_begin       = null;
		private ?Closure $native_mutation_complete    = null;
		private ?Closure $descriptor_admission        = null;
		private bool $allow_mutable_automatic_updates = false;
		private ?string $canonical_update_uri         = null;
		/** @var 'closures'|'object'|'manifest'|'invalid'|null */
		private ?string $source_mode = null;
		/** @var array<string,mixed>|null */
		private ?array $source_spec = null;

		public function __construct(
			private object $broker,
			private string $package_root,
			private Closure $call_broker,
			private Closure $rethrow_observer,
			private Closure $opaque,
			private Closure $valid_envelope,
			private Closure $owned_artifact
		) {
		}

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

		/** Configures a per-target host-protocol closure source for native targets and prospective releases. */
		public function with_release_source(
			string $source_identity,
			string $web_origin,
			callable $list_releases,
			callable $resolve_release,
			?string $canonical_update_uri = null
		): object {
			$registrar                       = clone $this;
			$registrar->canonical_update_uri = $canonical_update_uri;
			$registrar->source_mode          = 'closures';
			$registrar->source_spec          = array(
				'identity'        => $source_identity,
				'web_origin'      => $web_origin,
				'list_releases'   => $list_releases instanceof Closure ? $list_releases : Closure::fromCallable( $list_releases ),
				'resolve_release' => $resolve_release instanceof Closure ? $resolve_release : Closure::fromCallable( $resolve_release ),
			);
			return $registrar;
		}

		/** Configures a reusable duck-typed custom release source object without pre-election interface coupling. */
		public function with_source( object $source, ?string $canonical_update_uri = null ): object {
			$registrar                       = clone $this;
			$registrar->canonical_update_uri = $canonical_update_uri;
			$registrar->source_mode          = 'invalid';
			$registrar->source_spec          = null;
			foreach ( array( 'source_identity', 'web_origin', 'list_releases', 'resolve_release' ) as $method ) {
				if ( ! is_callable( array( $source, $method ) ) ) {
					return $registrar;
				}
			}
			try {
				$identity   = $source->source_identity();
				$web_origin = $source->web_origin();
			} catch ( Throwable ) {
				return $registrar;
			}
			if ( ! is_string( $identity ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $identity )
				|| ! is_string( $web_origin ) || '' === $web_origin ) {
				return $registrar;
			}
			$registrar->source_mode = 'object';
			$registrar->source_spec = array(
				'object'     => $source,
				'identity'   => $identity,
				'web_origin' => $web_origin,
			);
			return $registrar;
		}

		/**
		 * Configures the built-in lazy-loaded static JSON manifest release source.
		 *
		 * @param list<string> $allowed_download_origins
		 */
		public function json_manifest(
			#[SensitiveParameter] string $manifest_url,
			array $allowed_download_origins = array(),
			#[SensitiveParameter] ?callable $credentials = null,
			?string $canonical_update_uri = null
		): object {
			$registrar                       = clone $this;
			$registrar->canonical_update_uri = $canonical_update_uri;
			$registrar->source_mode          = 'invalid';
			$registrar->source_spec          = null;
			$file                            = $this->package_root . DIRECTORY_SEPARATOR . 'json-manifest.php';
			$real_root                       = realpath( $this->package_root );
			$real_file                       = realpath( $file );
			if ( ! is_string( $real_root ) || ! is_string( $real_file ) || is_link( $file )
				|| ! is_file( $real_file ) || ! is_readable( $real_file )
				|| $real_file !== $real_root . DIRECTORY_SEPARATOR . 'json-manifest.php' ) {
				return $registrar;
			}
			/** @var array<string,Closure> $manifest_factories */
			static $manifest_factories = array();
			if ( ! isset( $manifest_factories[ $real_file ] ) ) {
				$loaded = require $real_file;
				if ( ! $loaded instanceof Closure ) {
					return $registrar;
				}
				$manifest_factories[ $real_file ] = $loaded;
			}
			$factory                = $manifest_factories[ $real_file ];
			$registrar->source_mode = 'manifest';
			$registrar->source_spec = array(
				'factory'                  => $factory,
				'manifest_url'             => $manifest_url,
				'allowed_download_origins' => $allowed_download_origins,
				'credentials'              => null === $credentials ? null : self::memoize_callable( $credentials ),
			);
			return $registrar;
		}

		private static function memoize_callable( #[SensitiveParameter] callable $cb ): Closure {
			if ( $cb instanceof Closure ) {
				return $cb;
			}
			/** @var ?WeakMap<object,array<string,Closure>> $objs */
			static $objs = null;
			/** @var array<string,Closure> $strs */
			static $strs = array();
			if ( is_object( $cb ) ) {
				$objs ??= new WeakMap();
				$map    = $objs[ $cb ] ?? array();
				if ( ! isset( $map['__invoke'] ) ) {
					$map['__invoke'] = Closure::fromCallable( $cb );
					$objs[ $cb ]     = $map;
				}
				return $map['__invoke'];
			}
			if ( is_string( $cb ) ) {
				return $strs[ 'f:' . strtolower( ltrim( $cb, '\\' ) ) ] ??= Closure::fromCallable( $cb );
			}
			if ( ! is_array( $cb ) ) {
				return Closure::fromCallable( $cb );
			}
			$target = $cb[0];
			$method = method_exists( $target, $cb[1] ) ? strtolower( $cb[1] ) : $cb[1];
			if ( is_object( $target ) ) {
				$objs ??= new WeakMap();
				$map    = $objs[ $target ] ?? array();
				if ( ! isset( $map[ $method ] ) ) {
					$map[ $method ]  = Closure::fromCallable( $cb );
					$objs[ $target ] = $map;
				}
				return $map[ $method ];
			}
			return $strs[ 's:' . strtolower( ltrim( $target, '\\' ) ) . '::' . $method ] ??= Closure::fromCallable( $cb );
		}

		/** Declares a plugin update target. */
		public function plugin( string $plugin_file, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			return $this->target( 'plugin', $plugin_file, $repository, $repository_id, $provider, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
		}

		/** Declares a theme update target. */
		public function theme( string $stylesheet_file, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			return $this->target( 'theme', $stylesheet_file, $repository, $repository_id, $provider, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
		}

		public function releases( string $package_type, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			list( $resolved_provider, $source ) = $this->resolve_source( $provider, $repository, $repository_id );
			$declaration                        = array(
				'provider_code'          => $resolved_provider,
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
			if ( null !== $source ) {
				$declaration['source'] = $source;
			}
			return new class( $this->broker, $declaration, $this->call_broker, $this->rethrow_observer, $this->opaque, $this->valid_envelope, $this->owned_artifact ) {
				private ?object $selected = null;
				private bool $terminal    = false;

				/** @param array<string,mixed> $declaration */
				public function __construct(
					private object $broker,
					private array $declaration,
					private Closure $call_broker,
					private Closure $rethrow_observer,
					private Closure $opaque,
					private Closure $valid_envelope,
					private Closure $owned_artifact
				) {
				}

				/**
				 * @param array<array-key,mixed> $conditional
				 * @return array<string,mixed>
				 */
				public function list( array $conditional = array() ): array {
					if ( $this->terminal_now() ) {
						return $this->failure( 'runtime_unavailable' );
					}
					foreach ( $conditional as $k => $v ) {
						if ( ! in_array( $k, array( 'etag', 'last_modified' ), true ) || ( null !== $v && ! is_string( $v ) ) ) {
							return $this->failure( 'invalid_configuration' );
						}
					}
					return $this->call( 'list', array( $conditional, true ) );
				}

				/** @return array<string,mixed> */
				public function inspect( string $release_id, string $expected_tag ): array {
					if ( $this->terminal_now() ) {
						return $this->failure( 'runtime_unavailable' );
					}
					if ( ! ( $this->opaque )( $release_id, 191 ) || ! ( $this->opaque )( $expected_tag, 191 ) ) {
						return $this->failure( 'invalid_release' );
					}
					return $this->call( 'inspect', array( $release_id, $expected_tag ) );
				}

				/** @return array<string,mixed> */
				public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
					if ( $this->terminal_now() ) {
						return $this->failure( 'runtime_unavailable' );
					}
					if ( ! ( $this->opaque )( $release_id, 191 ) || ! ( $this->opaque )( $expected_tag, 191 )
						|| ( null !== $expected_fingerprint && 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) ) {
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
							$resolved = ( $this->call_broker )( $this->broker, 'release_source', $this->declaration );
						} catch ( Throwable $error ) {
							( $this->rethrow_observer )( $error );
							$this->terminal_now();
							return $this->failure( 'runtime_unavailable' );
						}
						if ( ! is_array( $resolved ) || array_keys( $resolved ) !== array( 'accepted', 'code', 'source_handle' )
							|| ! is_bool( $resolved['accepted'] ) || ! is_string( $resolved['code'] )
							|| ( $resolved['accepted']
								? ( 'release_source_ready' !== $resolved['code'] || ! is_object( $resolved['source_handle'] ) )
								: ( null !== $resolved['source_handle'] || ! in_array( $resolved['code'], array( 'invalid_configuration', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'filesystem_unsupported' ), true ) ) ) ) {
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
					if ( 'acquire' === $method && null === $arguments[2] ) {
						try {
							$param = ( new ReflectionMethod( $this->selected, 'acquire' ) )->getParameters()[2] ?? null;
							$ok    = null !== $param && $param->allowsNull();
						} catch ( Throwable ) {
							$ok = false;
						}
						if ( ! $ok ) {
							return $this->failure( 'invalid_release' );
						}
					}
					try {
						$result = $this->selected->{$method}( ...$arguments );
					} catch ( Throwable ) {
						$this->terminal_now();
						return $this->failure( 'runtime_unavailable' );
					}
					try {
						$valid = ! $this->terminal_now() && ( $this->valid_envelope )( $this->selected, $method, $result );
					} catch ( Throwable ) {
						$this->terminal_now();
						$valid = false;
					}
					if ( ! $valid ) {
						$cleanup = 'not_applicable';
						if ( 'list' !== $method ) {
							$artifact = is_array( $result ) && is_array( $result['value'] ?? null ) ? ( $result['value']['artifact'] ?? null ) : null;
							try {
								if ( 'acquire' === $method && ( $this->owned_artifact )( $this->selected, $artifact ) && $artifact instanceof TemporaryArtifact ) {
									$cleanup = $artifact->discard() || $artifact->discard() ? 'complete' : 'failed';
								} else {
									$raw_cleanup = is_array( $result ) ? ( $result['cleanup_status'] ?? null ) : null;
									$cleanup     = in_array( $raw_cleanup, array( 'not_applicable', 'complete', 'failed' ), true ) ? $raw_cleanup : 'failed';
								}
							} catch ( Throwable ) {
								$cleanup = 'failed';
							}
						}
						return $this->failure( 'runtime_unavailable', $cleanup );
					}
					if ( 'runtime_unavailable' === $result['code'] ) {
						$this->terminal = true;
					}
					return $result;
				}

				private function terminal_now(): bool {
					if ( $this->terminal ) {
						return true;
					}
					try {
						$diag           = ( $this->call_broker )( $this->broker, 'diagnostics' );
						$this->terminal = ! is_array( $diag ) || in_array( $diag['state'] ?? null, array( 'inactive', 'conflict' ), true );
					} catch ( Throwable $error ) {
						( $this->rethrow_observer )( $error );
						$this->terminal = true;
					}
					return $this->terminal;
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
			return is_callable( array( $this->broker, 'has_registered_target' ) )
				&& true === $this->broker->has_registered_target( $target_type, $installed_package_identity );
		}

		/** @return array<string,mixed> */
		public function diagnostics(): array {
			return ( $this->call_broker )( $this->broker, 'diagnostics' );
		}

		/** @return array{0:string,1:array<string,mixed>|null} */
		private function resolve_source( ?string $provider, string $repository, string $repository_id ): array {
			if ( null === $this->source_mode ) {
				return array( $provider ?? 'github', null );
			}
			if ( 'invalid' === $this->source_mode || ! is_array( $this->source_spec ) ) {
				return array( $provider ?? 'custom', array() );
			}
			if ( 'manifest' === $this->source_mode ) {
				$factory      = $this->source_spec['factory'];
				$manifest_url = $this->source_spec['manifest_url'];
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Derive manifest origin for default details_url independently of WordPress helpers.
				$parts       = parse_url( $manifest_url );
				$origin      = is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && is_string( $parts['host'] ?? null )
					? 'https://' . strtolower( $parts['host'] )
					: null;
				$details_url = null !== $origin ? $this->effective_details_url( $origin, $repository ) : null;
				$source      = $factory( $manifest_url, $this->source_spec['allowed_download_origins'], $this->source_spec['credentials'], $repository_id, $details_url );
				return array( $provider ?? 'json_manifest', is_array( $source ) ? $source : array() );
			}
			$identity    = is_string( $this->source_spec['identity'] ?? null ) ? $this->source_spec['identity'] : '';
			$web_origin  = is_string( $this->source_spec['web_origin'] ?? null ) ? $this->source_spec['web_origin'] : '';
			$details_url = $this->effective_details_url( $web_origin, $repository );
			$key         = $identity . "\0" . $web_origin . "\0" . ( $details_url ?? '' );
			if ( 'object' === $this->source_mode ) {
				/** @var WeakMap<object,array<string,array<string,mixed>>>|null $object_cache */
				static $object_cache = null;
				if ( null === $object_cache ) {
					/** @var WeakMap<object,array<string,array<string,mixed>>> $weak */
					$weak         = new WeakMap();
					$object_cache = $weak;
				}
				$obj     = $this->source_spec['object'];
				$entries = $object_cache[ $obj ] ?? array();
				if ( ! isset( $entries[ $key ] ) ) {
					$entries[ $key ]      = array(
						'identity'        => $identity,
						'web_origin'      => $web_origin,
						'list_releases'   => $this->wrap_list( static fn ( mixed ...$args ): mixed => $obj->list_releases( ...$args ), $details_url ),
						'resolve_release' => $this->wrap_resolve( static fn ( mixed ...$args ): mixed => $obj->resolve_release( ...$args ), $details_url ),
					);
					$object_cache[ $obj ] = $entries;
				}
				return array( $provider ?? $identity, $entries[ $key ] );
			}
			/** @var WeakMap<Closure,WeakMap<Closure,array<string,array<string,mixed>>>>|null $closure_cache */
			static $closure_cache = null;
			if ( null === $closure_cache ) {
				/** @var WeakMap<Closure,WeakMap<Closure,array<string,array<string,mixed>>>> $weak */
				$weak          = new WeakMap();
				$closure_cache = $weak;
			}
			$list_fn    = $this->source_spec['list_releases'];
			$resolve_fn = $this->source_spec['resolve_release'];
			if ( ! isset( $closure_cache[ $list_fn ] ) ) {
				/** @var WeakMap<Closure,array<string,array<string,mixed>>> $inner */
				$inner                     = new WeakMap();
				$closure_cache[ $list_fn ] = $inner;
			}
			$inner   = $closure_cache[ $list_fn ];
			$entries = $inner[ $resolve_fn ] ?? array();
			if ( ! isset( $entries[ $key ] ) ) {
				$entries[ $key ]      = array(
					'identity'        => $identity,
					'web_origin'      => $web_origin,
					'list_releases'   => $this->wrap_list( $list_fn, $details_url ),
					'resolve_release' => $this->wrap_resolve( $resolve_fn, $details_url ),
				);
				$inner[ $resolve_fn ] = $entries;
			}
			return array( $provider ?? $identity, $entries[ $key ] );
		}

		private function wrap_list( Closure $callback, ?string $details_url ): Closure {
			return static function ( mixed ...$args ) use ( $callback, $details_url ): mixed {
				$result = $callback( ...$args );
				if ( is_array( $result ) && true === ( $result['ok'] ?? null ) && is_array( $result['candidates'] ?? null ) ) {
					foreach ( $result['candidates'] as $i => $c ) {
						if ( ! is_array( $c ) ) {
							continue;
						}
						if ( ! array_key_exists( 'publication_immutable', $c ) ) {
							$c['publication_immutable'] = false;
						}
						if ( ! array_key_exists( 'prerelease', $c ) ) {
							$c['prerelease'] = false;
						}
						if ( null !== $details_url && ! array_key_exists( 'details_url', $c ) ) {
							$c['details_url'] = $details_url;
						}
						$result['candidates'][ $i ] = $c;
					}
				}
				return $result;
			};
		}

		private function wrap_resolve( Closure $callback, ?string $details_url ): Closure {
			return static function ( mixed ...$args ) use ( $callback, $details_url ): mixed {
				$result = $callback( ...$args );
				if ( is_array( $result ) && true === ( $result['ok'] ?? null ) ) {
					if ( ! array_key_exists( 'prerelease', $result ) ) {
						$result['prerelease'] = false;
					}
					if ( null !== $details_url && ! array_key_exists( 'details_url', $result ) ) {
						$result['details_url'] = $details_url;
					}
				}
				return $result;
			};
		}

		private function effective_details_url( string $web_origin, string $repository ): ?string {
			$raw = null !== $this->canonical_update_uri ? $this->canonical_update_uri : $web_origin . '/' . $repository;
			if ( '' === $raw || 500 < strlen( $raw ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $raw ) || str_contains( $raw, '\\' )
				|| 1 !== preg_match( '#\Ahttps://(?<host>[A-Za-z0-9.-]+)/(?<path>[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*/?)\z#Di', $raw, $m ) ) {
				return null;
			}
			foreach ( explode( '/', rtrim( $m['path'], '/' ) ) as $seg ) {
				if ( '.' === $seg || '..' === $seg ) {
					return null;
				}
			}
			return 'https://' . strtolower( $m['host'] ) . '/' . rtrim( $m['path'], '/' );
		}

		private function target( string $type, string $file, string $repository, string $repository_id, ?string $provider, string $channel, string $policy, #[SensitiveParameter] ?callable $credentials, mixed $maximum_artifact_bytes ): object {
			list( $resolved_provider, $source ) = $this->resolve_source( $provider, $repository, $repository_id );
			$declaration                        = array(
				'target_type'              => $type,
				'installed_file'           => $file,
				'provider_code'            => $resolved_provider,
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
			if ( null !== $source ) {
				$declaration['source'] = $source;
			}
			return new class( $this->broker, $declaration, $this->call_broker ) {
				private int $submission_id = 0;
				private bool $submitted    = false;
				private bool $accepted     = false;
				private ?string $code      = null;

				/** @param array<string,mixed> $declaration */
				public function __construct( private object $broker, private array $declaration, private Closure $call_broker ) {
				}

				public function register(): bool {
					if ( $this->submitted ) {
						if ( ! $this->accepted || 0 === $this->submission_id ) {
							return false;
						}
						return 'inactive' !== ( ( $this->call_broker )( $this->broker, 'target_status', $this->submission_id )['state'] ?? null );
					}
					$this->submitted     = true;
					$result              = ( $this->call_broker )( $this->broker, 'register_target', $this->declaration );
					$this->submission_id = $result['submission_id'];
					$this->accepted      = $result['accepted'];
					$this->code          = $result['code'];
					return $this->accepted;
				}

				/** @return array<string,mixed> */
				public function status(): array {
					if ( 0 < $this->submission_id ) {
						return ( $this->call_broker )( $this->broker, 'target_status', $this->submission_id );
					}
					return array(
						'state'                => $this->submitted ? 'inactive' : 'new',
						'declaration_accepted' => false,
						'hooks_registered'     => false,
						'code'                 => $this->submitted ? $this->code : 'target_unregistered',
						'native'               => null,
					);
				}

				/** @return array<string,mixed> */
				public function diagnostics(): array {
					if ( 0 < $this->submission_id ) {
						return ( $this->call_broker )( $this->broker, 'target_diagnostics', $this->submission_id );
					}
					return array(
						'state'       => $this->submitted ? 'inactive' : 'new',
						'diagnostics' => $this->submitted ? array( array( 'code' => $this->code ) ) : array(),
					);
				}

				public function refresh(): bool {
					return 0 < $this->submission_id && ( $this->call_broker )( $this->broker, 'refresh_target', $this->submission_id );
				}
			};
		}
	};
};

/** @var \RAN\WPReleaseUpdater\V1\Stub\Registrar $ran_wp_release_updater_registrar */
$ran_wp_release_updater_registrar = call_user_func( $ran_wp_release_updater_bootstrap );
unset( $ran_wp_release_updater_bootstrap );

return $ran_wp_release_updater_registrar;
