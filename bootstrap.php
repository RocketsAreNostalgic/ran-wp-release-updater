<?php

/**
 * Pre-election request broker and registrar entrypoint.
 *
 * Registers this copy as a runtime candidate and buffers target declarations
 * using only the frozen protocol-16 RequestBroker gatekeeper, loading
 * RequestProtocolValidator, SelectedRuntimeState, json-manifest.php, and
 * runtime.php exclusively from the elected winning copy at after_setup_theme (PHP_INT_MAX).
 */

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

$ran_wp_release_updater_bootstrap = static function (): object {
	$protocol = 16;

	$has_cred_prefix = static function ( string $value ): bool {
		return 1 === preg_match( '/gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|(?<![a-z0-9])sk-|shp(?:at|ca|pa|ss)_|dop_v1_/i', $value )
			|| 1 === preg_match( '/AKIA|ASIA|AROA|AIDA|ABIA|ACCA|AGPA|ANPA|ANVA|APKA|eyJ|AT(?:BB|CTT3|ATT3)|AIza|ya29\./', $value );
	};
	$has_secret_word = static function ( string $value ): bool {
		return 1 === preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey/i', $value );
	};
	$safe_slug       = static function ( ?string $candidate ) use ( $has_cred_prefix ): ?string {
		return is_string( $candidate ) && '' !== $candidate && ! str_contains( $candidate, '..' ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $candidate ) && ! $has_cred_prefix( $candidate ) ? $candidate : null;
	};
	$safe_version    = static function ( ?string $candidate ) use ( $has_cred_prefix, $has_secret_word ): ?string {
		if ( ! is_string( $candidate ) || '' === $candidate || 64 < strlen( $candidate )
			|| 1 !== preg_match( '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $candidate, $m ) ) {
			return null;
		}
		foreach ( isset( $m[4] ) ? explode( '.', $m[4] ) : array() as $id ) {
			if ( 1 === preg_match( '/\A[0-9]+\z/D', $id ) && 1 !== preg_match( '/\A(?:0|[1-9]\d*)\z/D', $id ) ) {
				return null;
			}
		}
		return ! $has_cred_prefix( $candidate ) && ! $has_secret_word( $candidate ) ? $candidate : null;
	};
	$slug_from_dir   = static function ( ?string $dir ) use ( $safe_slug ): ?string {
		if ( null === $dir || '' === $dir || str_contains( $dir, "\0" ) ) {
			return null;
		}
		$candidates = array();
		$logical    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$real       = realpath( $dir );
		if ( is_string( $real ) ) {
			$norm_real    = rtrim( str_replace( '\\', '/', $real ), '/' );
			$candidates[] = $norm_real;
			if ( is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ) {
				foreach ( $GLOBALS['wp_plugin_paths'] as $alias => $target ) {
					if ( ! is_string( $alias ) || ! is_string( $target ) || '' === $alias || '' === $target ) {
						continue;
					}
					$norm_alias = rtrim( str_replace( '\\', '/', $alias ), '/' );
					$targets    = array( rtrim( str_replace( '\\', '/', $target ), '/' ) );
					$real_t     = str_contains( $target, "\0" ) ? false : realpath( $target );
					if ( is_string( $real_t ) ) {
						$targets[] = rtrim( str_replace( '\\', '/', $real_t ), '/' );
					}
					foreach ( array_unique( $targets ) as $norm_target ) {
						if ( $norm_real === $norm_target || str_starts_with( $norm_real, $norm_target . '/' ) ) {
							$candidates[] = $norm_alias . substr( $norm_real, strlen( $norm_target ) );
							break;
						}
					}
				}
			}
		}
		if ( ! in_array( $logical, $candidates, true ) ) {
			$candidates[] = $logical;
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
			foreach ( $GLOBALS['wp_theme_directories'] as $theme_dir ) {
				if ( is_string( $theme_dir ) && '' !== $theme_dir ) {
					$roots[] = $theme_dir;
				}
			}
		}
		if ( function_exists( 'get_theme_root' ) ) {
			try {
				$tr = get_theme_root();
				if ( is_string( $tr ) && '' !== $tr ) {
					$roots[] = $tr;
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Treat unavailable theme-root helpers as absent roots.
			}
		}
		$sorted = array();
		foreach ( $roots as $root ) {
			$nl = rtrim( str_replace( '\\', '/', $root ), '/' );
			if ( '' !== $nl ) {
				$sorted[ $nl ] = true;
			}
			$rr = str_contains( $root, "\0" ) ? false : realpath( $root );
			$nr = is_string( $rr ) ? rtrim( str_replace( '\\', '/', $rr ), '/' ) : '';
			if ( '' !== $nr ) {
				$sorted[ $nr ] = true;
			}
		}
		$list = array_keys( $sorted );
		usort( $list, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $candidates as $norm ) {
			foreach ( $list as $root ) {
				$prefix = $root . '/';
				if ( '\\' === DIRECTORY_SEPARATOR ? 0 === stripos( $norm, $prefix ) : str_starts_with( $norm, $prefix ) ) {
					return $safe_slug( explode( '/', substr( $norm, strlen( $prefix ) ), 2 )[0] );
				}
			}
		}
		return null;
	};
	$read_copy_ver   = static function () use ( $safe_version ): ?string {
		$path = __DIR__ . '/runtime-copy.json';
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local runtime-copy.json version on bootstrap conflict diagnostics only.
		$raw = file_get_contents( $path );
		if ( ! is_string( $raw ) ) {
			return null;
		}
		try {
			$decoded = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
		} catch ( Throwable ) {
			return null;
		}
		return is_array( $decoded ) && is_string( $decoded['package_version'] ?? null ) ? $safe_version( $decoded['package_version'] ) : null;
	};
	$screen_detail   = static function ( ?string $detail ) use ( $protocol, $has_secret_word ): ?string {
		if ( null === $detail || '' === $detail || 4096 < strlen( $detail ) ) {
			return null;
		}
		if ( class_exists( RequestProtocolValidator::class, false )
			&& defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' )
			&& constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) === $protocol ) {
			return RequestProtocolValidator::screen_runtime_detail( $detail );
		}
		$trimmed = trim( $detail, ' ' );
		$allowed = array( 'anonymous', 'package_version', 'php_floor', 'wordpress_floor', 'declaration_keys', 'target_type', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'maximum_artifact_bytes', 'operation_guard', 'credential_resolver', 'canonical_update_uri', 'source', 'allow_mutable_automatic_updates' );
		$ver     = 'v?(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})(?:-[0-9A-Za-z-]{1,12}(?:\.[0-9A-Za-z-]{1,12}){0,3})?';
		return '' !== $trimmed && 120 >= strlen( $trimmed ) && (
			in_array( $trimmed, $allowed, true )
			|| 1 === preg_match( '/\A(?:protocol [0-9]{1,6}, expected [0-9]{1,6}|(?:php|wp) ' . $ver . ', required ' . $ver . '|version ' . $ver . ')\z/D', $trimmed )
			|| ( 48 >= strlen( $trimmed ) && 1 === preg_match( '/\A(?:[A-Z][A-Za-z]*)?(?:Error|Exception)\z/D', $trimmed ) && ! $has_secret_word( $trimmed ) )
		) ? $trimmed : null;
	};
	$emit_failure    = static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ) use ( $protocol, $safe_slug, $safe_version, $screen_detail ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		$v16_validator = class_exists( RequestProtocolValidator::class, false )
			&& defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' )
			&& constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) === $protocol;
		try {
			do_action(
				'ran_wp_release_updater_runtime_failed_v1',
				array(
					'stage'         => $stage,
					'code'          => $code,
					'reason'        => $reason,
					'detail'        => $screen_detail( $detail ),
					'target_type'   => $target_type,
					'submission_id' => $submission_id,
					'copy_slug'     => $v16_validator ? RequestProtocolValidator::screen_copy_slug( $copy_slug ) : $safe_slug( $copy_slug ),
					'copy_version'  => $v16_validator ? RequestProtocolValidator::screen_copy_version( $copy_version ) : $safe_version( $copy_version ),
				)
			);
		} catch ( Throwable $error ) {
			if ( $v16_validator ) {
				RequestProtocolValidator::mark_observer_error( $error );
			}
			throw $error;
		}
	};

	$is_unprefixed = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === RequestBroker::class;
	$broker_prefix = $is_unprefixed
		? 'ran_wp_release_updater_v1_broker'
		: 'ran_wp_release_updater_v1_broker_' . hash( 'sha256', RequestBroker::class );
	$broker_key    = $is_unprefixed
		? 'ran_wp_release_updater_v1_broker_p16'
		: 'ran_wp_release_updater_v1_broker_p16_' . hash( 'sha256', RequestBroker::class );
	$legacy_key    = $broker_prefix;
	$existing      = $GLOBALS[ $broker_key ] ?? null;
	$broker        = null;
	$slug          = $slug_from_dir( __DIR__ );

	$conflict_ver       = null;
	$preloaded_v        = class_exists( RequestProtocolValidator::class, false );
	$preloaded_b        = class_exists( RequestBroker::class, false );
	$validator_bad      = $preloaded_v && ( ! defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) || constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) !== $protocol );
	$broker_bad         = $preloaded_b && ( ! defined( RequestBroker::class . '::PROTOCOL_VERSION' ) || constant( RequestBroker::class . '::PROTOCOL_VERSION' ) !== $protocol );
	$has_foreign_legacy = null === $existing && isset( $GLOBALS[ $legacy_key ] );
	$loaded_protocol    = ( $preloaded_v && defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) )
		? constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' )
		: ( ( $preloaded_b && defined( RequestBroker::class . '::PROTOCOL_VERSION' ) ) ? constant( RequestBroker::class . '::PROTOCOL_VERSION' ) : null );
	if ( ! is_int( $loaded_protocol ) ) {
		$legacy = $GLOBALS[ $legacy_key ] ?? null;
		if ( is_object( $legacy ) && is_callable( array( $legacy, 'protocol_version' ) ) ) {
			try {
				$legacy_protocol = $legacy->protocol_version();
				if ( is_int( $legacy_protocol ) ) {
					$loaded_protocol = $legacy_protocol;
				}
			} catch ( Throwable ) {
				$loaded_protocol = null;
			}
		}
	}
	$copy_file_error = null;
	if ( ! $validator_bad && ! $broker_bad && ! $has_foreign_legacy && null === $existing ) {
		foreach ( array( 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php', 'src/Runtime/RequestBroker.php' ) as $rel_check ) {
			$check_path = __DIR__ . '/' . $rel_check;
			if ( is_link( $check_path ) ) {
				$copy_file_error = 'symlink_in_runtime';
				break;
			}
			if ( ! is_file( $check_path ) ) {
				$copy_file_error = 'candidate_files_missing';
				break;
			}
			if ( ! is_readable( $check_path ) || 0 === filesize( $check_path ) ) {
				$copy_file_error = 'candidate_unreadable';
				break;
			}
		}
	}

	$register_conflict_health = static function ( string $code, bool $critical ): void {
		$flag = 'ran_wp_release_updater_conflict_health_registered';
		if ( true === ( $GLOBALS[ $flag ] ?? false ) ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_conflict_health_registered.
		$GLOBALS[ $flag ] = true;
		$safe_code        = 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $code ) ? $code : 'runtime_inactive';
		$is_admin         = function_exists( 'is_admin' ) && is_admin();
		$is_cron          = defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' );
		if ( ( $is_admin || $is_cron ) && function_exists( 'add_filter' ) ) {
			add_filter(
				'site_status_tests',
				static function ( mixed $tests ) use ( $safe_code, $critical ): mixed {
					if ( ! is_array( $tests ) ) {
						return $tests;
					}
					if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
						$tests['direct'] = array();
					}
					if ( isset( $tests['direct']['ran_wp_release_updater_status'] ) ) {
						return $tests;
					}
					$tests['direct']['ran_wp_release_updater_status'] = array(
						'label' => 'RAN WP Release Updater status',
						'test'  => static fn (): array => array(
							'label'       => $critical ? 'Release updater runtime conflict detected' : 'Release updater runtime is inactive',
							'status'      => $critical ? 'critical' : 'recommended',
							'badge'       => array(
								'label' => 'Updates',
								'color' => $critical ? 'red' : 'orange',
							),
							'description' => '<p>The release updater could not activate (' . htmlspecialchars( $safe_code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . ').</p>',
							'actions'     => '',
							'test'        => 'ran_wp_release_updater_status',
						),
					);
					return $tests;
				},
				10,
				1
			);
		}
		if ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command(
				'ran-release-updater status',
				static function () use ( $safe_code, $critical ): void {
					\WP_CLI::log( sprintf( 'Runtime: inactive (state: %s, code: %s)', $critical ? 'conflict' : 'inactive', $safe_code ) );
				}
			);
		}
	};

	if ( $validator_bad || $broker_bad || $has_foreign_legacy || null !== $copy_file_error ) {
		$conflict_ver    = $read_copy_ver();
		$conflict_reason = null !== $copy_file_error ? $copy_file_error : 'runtime_protocol_mismatch';
		$conflict_detail = null === $copy_file_error && is_int( $loaded_protocol ) && $loaded_protocol !== $protocol
			? 'protocol ' . $loaded_protocol . ', expected ' . $protocol
			: null;
		$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $conflict_reason, $conflict_detail, null, null, $slug, $conflict_ver );
		$register_conflict_health( 'protocol_conflict_inactive', true );
	} elseif ( null === $existing ) {
		$load_fail = null;
		if ( ! class_exists( RequestBroker::class, false ) ) {
			try {
				require_once __DIR__ . '/src/Runtime/RequestBroker.php';
			} catch ( Throwable ) {
				$load_fail = 'candidate_unreadable';
			}
		}
		$broker_ok = null === $load_fail
			&& class_exists( RequestBroker::class, false )
			&& defined( RequestBroker::class . '::PROTOCOL_VERSION' )
			&& constant( RequestBroker::class . '::PROTOCOL_VERSION' ) === $protocol;
		if ( $broker_ok ) {
			$can_schedule = false;
			$missed       = false;
			if ( function_exists( 'doing_action' ) && function_exists( 'did_action' ) && function_exists( 'add_action' ) ) {
				try {
					$running      = doing_action( 'after_setup_theme' );
					$hook         = $GLOBALS['wp_filter']['after_setup_theme'] ?? null;
					$priority     = $running && is_object( $hook ) && is_callable( array( $hook, 'current_priority' ) ) ? $hook->current_priority() : null;
					$can_schedule = $running ? ( is_int( $priority ) && PHP_INT_MAX > $priority ) : ! did_action( 'after_setup_theme' );
					$missed       = ! $can_schedule;
				} catch ( Throwable ) {
					$missed = true;
				}
			}
			$broker = new RequestBroker( $missed, null, $emit_failure, true );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is always ran_wp_release_updater_v1_broker_p16 or prefix-scoped variant.
			$GLOBALS[ $broker_key ] = $broker;
			if ( $can_schedule ) {
				add_action(
					'after_setup_theme',
					static function () use ( $broker, $protocol, $register_conflict_health ): void {
						$res = $broker->activate(
							array(
								'php_version'       => PHP_VERSION,
								'runtime_protocol'  => $protocol,
								'wordpress_version' => is_string( $GLOBALS['wp_version'] ?? null ) ? $GLOBALS['wp_version'] : '',
							)
						);
						if ( true !== ( $res['loaded'] ?? false ) ) {
							$code     = is_string( $res['code'] ?? null ) ? $res['code'] : 'runtime_selection_inactive';
							$critical = 'conflict' === ( $res['state'] ?? null ) || 'protocol_conflict_inactive' === $code;
							$register_conflict_health( $code, $critical );
						}
					},
					PHP_INT_MAX,
					0
				);
			} elseif ( $missed ) {
				$register_conflict_health( 'activation_boundary_missed', false );
			}
		} else {
			$conflict_ver    = $read_copy_ver();
			$conflict_detail = null === $load_fail && is_int( $loaded_protocol ) && $loaded_protocol !== $protocol
				? 'protocol ' . $loaded_protocol . ', expected ' . $protocol
				: null;
			$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $load_fail ?? 'candidate_unreadable', $conflict_detail, null, null, $slug, $conflict_ver );
			$register_conflict_health( 'protocol_conflict_inactive', true );
		}
	} elseif ( $existing instanceof RequestBroker && is_callable( array( $existing, 'protocol_version' ) ) && $protocol === $existing->protocol_version() ) {
		$broker = $existing;
	} else {
		// Never unset an already-live broker belonging to another protocol generation or host object.
		$conflict_ver = $read_copy_ver();
		$reported     = is_object( $existing ) && is_callable( array( $existing, 'protocol_version' ) ) ? $existing->protocol_version() : null;
		if ( ! is_int( $reported ) && is_int( $loaded_protocol ) && $loaded_protocol !== $protocol ) {
			$reported = $loaded_protocol;
		}
		$emit_failure( 'bootstrap', 'protocol_conflict_inactive', is_int( $reported ) ? 'runtime_protocol_mismatch' : 'broker_origin_invalid', is_int( $reported ) ? 'protocol ' . $reported . ', expected ' . $protocol : null, null, null, $slug, $conflict_ver );
		$register_conflict_health( 'protocol_conflict_inactive', true );
	}
	if ( $broker instanceof RequestBroker ) {
		$broker->register_candidate( __DIR__ . '/runtime-copy.json' );
	}

	return new class( $broker, __DIR__, $slug, $conflict_ver ) {
		/** @var array<string,mixed> */
		private array $opts                   = array(
			'operation_guard'          => null,
			'native_mutation_begin'    => null,
			'native_mutation_complete' => null,
			'descriptor_admission'     => null,
		);
		private bool $allow_mutable           = false;
		private ?string $canonical_update_uri = null;
		/** @var array<string,mixed>|null */
		private ?array $source_spec = null;

		public function __construct( private ?RequestBroker $broker, private string $package_root, private ?string $conflict_slug, private ?string $conflict_version ) {}

		public function with_operation_guard( callable $guard ): object {
			return $this->set_opt( 'operation_guard', Closure::fromCallable( $guard ) );
		}
		public function with_native_mutation_callbacks( callable $begin, callable $complete ): object {
			$c                                   = clone $this;
			$c->opts['native_mutation_begin']    = Closure::fromCallable( $begin );
			$c->opts['native_mutation_complete'] = Closure::fromCallable( $complete );
			return $c;
		}
		public function with_descriptor_admission( callable $descriptor_admission ): object {
			return $this->set_opt( 'descriptor_admission', Closure::fromCallable( $descriptor_admission ) );
		}
		public function with_allow_mutable_automatic_updates( bool $allow = true ): object {
			$c                = clone $this;
			$c->allow_mutable = $allow;
			return $c;
		}
		public function with_release_source( string $source_identity, string $web_origin, callable $list_releases, callable $resolve_release, ?string $canonical_update_uri = null ): object {
			return $this->set_source(
				array(
					'mode'            => 'closures',
					'identity'        => $source_identity,
					'web_origin'      => $web_origin,
					'list_releases'   => Closure::fromCallable( $list_releases ),
					'resolve_release' => Closure::fromCallable( $resolve_release ),
				),
				$canonical_update_uri
			);
		}
		public function with_source( object $source, ?string $canonical_update_uri = null ): object {
			$spec = array( 'mode' => 'invalid' );
			if ( is_callable( array( $source, 'source_identity' ) ) && is_callable( array( $source, 'web_origin' ) ) && is_callable( array( $source, 'list_releases' ) ) && is_callable( array( $source, 'resolve_release' ) ) ) {
				try {
					$id     = $source->source_identity();
					$origin = $source->web_origin();
					if ( is_string( $id ) && 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $id ) && is_string( $origin ) && '' !== $origin ) {
						$spec = array(
							'mode'       => 'object',
							'object'     => $source,
							'identity'   => $id,
							'web_origin' => $origin,
						);
					}
				} catch ( Throwable ) {
					$spec = array( 'mode' => 'invalid' );
				}
			}
			return $this->set_source( $spec, $canonical_update_uri );
		}
		/** @param list<string> $allowed_download_origins */
		public function json_manifest(
			#[SensitiveParameter] string $manifest_url,
			array $allowed_download_origins = array(),
			#[SensitiveParameter] ?callable $credentials = null,
			?string $canonical_update_uri = null
		): object {
			$file = $this->package_root . DIRECTORY_SEPARATOR . 'json-manifest.php';
			$real = realpath( $file );
			if ( ! is_string( $real ) || is_link( $file ) || ! is_file( $real ) || '' === $manifest_url || 2048 < strlen( $manifest_url ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $manifest_url ) || str_contains( $manifest_url, '\\' ) ) {
				return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
			}
			$valid_host = static function ( string $raw ): ?string {
				$host = strtolower( $raw );
				if ( strlen( $host ) > 253 || str_ends_with( $host, '.' ) || ! str_contains( $host, '.' )
					|| 1 === preg_match( '/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}\z/Di', $host ) ) {
					return null;
				}
				foreach ( explode( '.', $host ) as $label ) {
					if ( str_starts_with( $label, 'xn--' ) || 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label ) ) {
						return null;
					}
				}
				return $host;
			};
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Derive manifest origin for pre-election URI validation.
			$parts = parse_url( $manifest_url );
			if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
				|| ! is_string( $parts['host'] ?? null ) || ! is_string( $parts['path'] ?? null ) || '' === $parts['path']
				|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['fragment'] ) ) {
				return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
			}
			$manifest_host = $valid_host( $parts['host'] );
			if ( null === $manifest_host || ! array_is_list( $allowed_download_origins ) ) {
				return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
			}
			$origins = array( 'https://' . $manifest_host => true );
			foreach ( $allowed_download_origins as $raw_origin ) {
				if ( ! is_string( $raw_origin ) || '' === $raw_origin || 261 < strlen( $raw_origin )
					|| 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $raw_origin ) || str_contains( $raw_origin, '\\' )
					|| 1 !== preg_match( '#\Ahttps://(?<host>[A-Za-z0-9.-]+)\z#Di', $raw_origin, $match ) ) {
					return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
				}
				$host = $valid_host( $match['host'] );
				if ( null === $host ) {
					return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
				}
				$origins[ 'https://' . $host ] = true;
			}
			if ( 8 < count( $origins ) ) {
				return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
			}
			$canonical_origins = array_keys( $origins );
			sort( $canonical_origins, SORT_STRING );
			return $this->set_source(
				array(
					'mode'                     => 'manifest',
					'identity'                 => 'json_manifest',
					'web_origin'               => 'https://' . $manifest_host,
					'manifest_url'             => $manifest_url,
					'allowed_download_origins' => $canonical_origins,
					'credentials'              => $credentials,
				),
				$canonical_update_uri
			);
		}
		/**
		 * @param array<string,string> $icons
		 * @param array<string,string> $banners
		 */
		public function plugin( string $plugin_file, ?string $repository = null, ?string $repository_id = null, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800, bool $show_check_link = true, array $icons = array(), array $banners = array() ): object {
			return $this->target( 'plugin', $plugin_file, $repository, $repository_id, $provider, $channel, $update_policy, $credentials, $maximum_artifact_bytes, $show_check_link, $icons, $banners );
		}
		public function theme( string $stylesheet_file, ?string $repository = null, ?string $repository_id = null, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			return $this->target( 'theme', $stylesheet_file, $repository, $repository_id, $provider, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
		}
		public function releases( string $package_type, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			$declaration = $this->append_optional(
				array(
					'provider_code'          => $provider ?? $this->default_provider(),
					'target_type'            => $package_type,
					'repository_locator'     => $repository,
					'repository_identity'    => $repository_id,
					'channel'                => $channel,
					'credential_resolver'    => $credentials,
					'maximum_artifact_bytes' => $maximum_artifact_bytes,
					'operation_guard'        => $this->opts['operation_guard'],
				)
			);
			return new class( $this->broker, $declaration ) {
				private ?object $selected = null;
				private bool $terminal    = false;
				/** @param array<string,mixed> $declaration */
				public function __construct( private ?RequestBroker $broker, private array $declaration ) {}
				/**
				 * @param array<array-key,mixed> $conditional
				 * @return array<string,mixed>
				 */
				public function list( array $conditional = array() ): array {
					foreach ( $conditional as $k => $v ) {
						if ( ( 'etag' !== $k && 'last_modified' !== $k ) || ( null !== $v && ! is_string( $v ) ) ) {
							return $this->invalid_before_ready( 'invalid_configuration' );
						}
					}
					return $this->call( 'list', array( $conditional, true ) );
				}
				/** @return array<string,mixed> */
				public function inspect( string $release_id, string $expected_tag ): array {
					return null !== $this->broker && self::opaque_token( $release_id ) && self::opaque_token( $expected_tag )
						? $this->call( 'inspect', array( $release_id, $expected_tag ) )
						: $this->invalid_before_ready( 'invalid_release' );
				}
				/** @return array<string,mixed> */
				public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
					return null !== $this->broker && self::opaque_token( $release_id ) && self::opaque_token( $expected_tag ) && ( null === $expected_fingerprint || 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) )
						? $this->call( 'acquire', array( $release_id, $expected_tag, $expected_fingerprint ) )
						: $this->invalid_before_ready( 'invalid_release' );
				}
				private static function opaque_token( string $value ): bool {
					return '' !== $value && 191 >= strlen( $value ) && 1 === preg_match( '//u', $value ) && 1 === preg_match( '/\A[^\p{C}\p{Z}\s]+\z/u', $value );
				}
				/** @return array<string,mixed> */
				private function invalid_before_ready( string $code ): array {
					if ( $this->terminal || null === $this->broker || in_array( $this->broker->diagnostics()['state'] ?? null, array( 'inactive', 'conflict' ), true ) ) {
						$this->terminal = true;
						return $this->failure( 'runtime_unavailable' );
					}
					return $this->failure( $code );
				}
				/**
				 * @param list<mixed> $arguments
				 * @return array<string,mixed>
				 */
				private function call( string $method, array $arguments ): array {
					if ( $this->terminal || null === $this->broker ) {
						$this->terminal = true;
						return $this->failure( 'runtime_unavailable' );
					}
					if ( ! is_object( $this->selected ) ) {
						$resolved = $this->broker->release_source( $this->declaration );
						if ( ! $resolved['accepted'] || ! is_object( $resolved['source_handle'] ) ) {
							$this->terminal = 'runtime_unavailable' === $resolved['code'];
							return $this->failure( $resolved['code'] );
						}
						$this->selected = $resolved['source_handle'];
					}
					try {
						$result = $this->selected->{$method}( ...$arguments );
					} catch ( TypeError $error ) {
						if ( 'acquire' === $method && null === ( $arguments[2] ?? null ) ) {
							return $this->failure( 'invalid_release' );
						}
						throw $error;
					}
					if ( is_array( $result ) && 'runtime_unavailable' === ( $result['code'] ?? null ) ) {
						$this->terminal = true;
					}
					return is_array( $result ) ? $result : $this->failure( 'runtime_unavailable' );
				}
				/** @return array{ok:false,code:string,value:null,retry_after:null,cleanup_status:string,rejections:null,fault:null} */
				private function failure( string $code ): array {
					return array(
						'ok'             => false,
						'code'           => $code,
						'value'          => null,
						'retry_after'    => null,
						'cleanup_status' => 'not_applicable',
						'rejections'     => null,
						'fault'          => null,
					);
				}
			};
		}
		public function has_registered_target( string $target_type, string $installed_package_identity ): bool {
			return null !== $this->broker && (bool) $this->broker->has_registered_target( $target_type, $installed_package_identity );
		}
		/** @return array<string,mixed> */
		public function diagnostics(): array {
			return null !== $this->broker ? $this->broker->diagnostics() : array(
				'protocol_version'     => 16,
				'state'                => 'conflict',
				'activation_attempted' => false,
				'candidate_count'      => 0,
				'submission_count'     => 0,
				'logical_target_count' => 0,
				'diagnostics'          => array( array( 'code' => 'protocol_conflict_inactive' ) ),
				'failing_copy_slug'    => $this->conflict_slug,
				'failing_copy_version' => $this->conflict_version,
			);
		}
		private function set_opt( string $key, Closure $callback ): object {
			$c               = clone $this;
			$c->opts[ $key ] = $callback;
			return $c;
		}
		/** @param array<string,mixed> $spec */
		private function set_source( array $spec, ?string $uri ): object {
			$c                       = clone $this;
			$c->canonical_update_uri = $uri;
			$c->source_spec          = $spec;
			return $c;
		}
		/**
		 * @param array<string,mixed> $declaration
		 * @return array<string,mixed>
		 */
		private function append_optional( array $declaration ): array {
			if ( null !== $this->canonical_update_uri ) {
				$declaration['canonical_update_uri'] = $this->canonical_update_uri;
			}
			if ( null !== $this->source_spec ) {
				$declaration['source_spec'] = $this->source_spec;
			}
			return $declaration;
		}
		private function default_provider(): string {
			return null === $this->source_spec ? 'github' : ( is_string( $this->source_spec['identity'] ?? null ) && '' !== $this->source_spec['identity'] ? $this->source_spec['identity'] : 'custom' );
		}
		/**
		 * @param array<string,string> $icons
		 * @param array<string,string> $banners
		 */
		private function target( string $type, string $file, ?string $repository, ?string $repository_id, ?string $provider, string $channel, string $policy, #[SensitiveParameter] ?callable $credentials, mixed $maximum_artifact_bytes, bool $show_check_link = true, array $icons = array(), array $banners = array() ): object {
			$extra = array();
			if ( $this->allow_mutable ) {
				$extra['allow_mutable_automatic_updates'] = true;
			}
			if ( 'plugin' === $type && ! $show_check_link ) {
				$extra['show_check_link'] = false;
			}
			if ( 'plugin' === $type && array() !== $icons ) {
				$extra['icons'] = $icons;
			}
			if ( 'plugin' === $type && array() !== $banners ) {
				$extra['banners'] = $banners;
			}
			$declaration = $this->append_optional(
				array(
					'target_type'            => $type,
					'installed_file'         => $file,
					'provider_code'          => $provider ?? $this->default_provider(),
					'repository_locator'     => $repository,
					'repository_identity'    => $repository_id,
					'channel'                => $channel,
					'update_policy'          => $policy,
					'credential_resolver'    => $credentials,
					'maximum_artifact_bytes' => $maximum_artifact_bytes,
				) + $this->opts + $extra
			);
			return new class( $this->broker, $declaration ) {
				private int $id       = 0;
				private bool $sent    = false;
				private bool $ok      = false;
				private ?string $code = null;
				/** @param array<string,mixed> $declaration */
				public function __construct( private ?RequestBroker $broker, private array $declaration ) {}
				public function register(): bool {
					if ( $this->sent ) {
						return $this->ok && 0 < $this->id && null !== $this->broker && 'inactive' !== ( $this->broker->target_status( $this->id )['state'] ?? null );
					}
					$this->sent = true;
					if ( null === $this->broker ) {
						$this->code = 'protocol_conflict_inactive';
						return false;
					}
					$res        = $this->broker->register_target( $this->declaration );
					$this->id   = $res['submission_id'];
					$this->ok   = $res['accepted'];
					$this->code = $res['code'];
					return $this->ok;
				}
				/** @return array<string,mixed> */
				public function status(): array {
					return 0 < $this->id && null !== $this->broker ? $this->broker->target_status( $this->id ) : array(
						'state'                => $this->sent ? 'inactive' : 'new',
						'declaration_accepted' => false,
						'hooks_registered'     => false,
						'code'                 => $this->sent ? $this->code : 'target_unregistered',
						'native'               => null,
					);
				}
				/** @return array<string,mixed> */
				public function diagnostics(): array {
					return 0 < $this->id && null !== $this->broker ? $this->broker->target_diagnostics( $this->id ) : array(
						'state'       => $this->sent ? 'inactive' : 'new',
						'diagnostics' => $this->sent ? array( array( 'code' => $this->code ) ) : array(),
					);
				}
				public function refresh(): bool {
					return 0 < $this->id && null !== $this->broker && (bool) $this->broker->refresh_target( $this->id );
				}
			};
		}
	};
};

/** @var \RAN\WPReleaseUpdater\V1\Stub\Registrar $ran_wp_release_updater_registrar */
$ran_wp_release_updater_registrar = call_user_func( $ran_wp_release_updater_bootstrap );
unset( $ran_wp_release_updater_bootstrap );

return $ran_wp_release_updater_registrar;
