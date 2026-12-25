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

$ran_wp_release_updater_bootstrap = static function (): object {
	$protocol = 16;

	$v16_validator   = static fn (): bool => class_exists( RequestProtocolValidator::class, false )
		&& defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' )
		&& constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) === $protocol;
	$has_cred_prefix = static fn ( string $value ): bool => 1 === preg_match( '/gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|(?<![a-z0-9])sk-|shp(?:at|ca|pa|ss)_|dop_v1_/i', $value )
		|| 1 === preg_match( '/AKIA|ASIA|AROA|AIDA|ABIA|ACCA|AGPA|ANPA|ANVA|APKA|eyJ|AT(?:BB|CTT3|ATT3)|AIza|ya29\./', $value );
	$safe_slug       = static fn ( ?string $candidate ): ?string => $v16_validator()
		? RequestProtocolValidator::screen_copy_slug( $candidate )
		: ( is_string( $candidate ) && '' !== $candidate && ! str_contains( $candidate, '..' ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $candidate ) && ! $has_cred_prefix( $candidate ) ? $candidate : null );
	$safe_version    = static fn ( ?string $candidate ): ?string => $v16_validator()
		? RequestProtocolValidator::screen_copy_version( $candidate )
		: ( is_string( $candidate ) && 64 >= strlen( $candidate )
			&& 1 === preg_match( '/\Av?(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $candidate )
			&& ! $has_cred_prefix( $candidate )
			&& 1 !== preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey/i', $candidate )
			? $candidate : null );
	$norm            = static fn ( string $path ): string => rtrim( str_replace( '\\', '/', $path ), '/' );
	$slug_from_dir   = static function ( string $dir ) use ( $v16_validator, $safe_slug, $norm ): ?string {
		if ( $v16_validator() ) {
			return RequestProtocolValidator::copy_slug_from_path( $dir );
		}
		$real = str_contains( $dir, "\0" ) ? false : realpath( $dir );
		if ( ! is_string( $real ) ) {
			return null;
		}
		$norm_real  = $norm( $real );
		$candidates = array( $norm_real );
		foreach ( is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ? $GLOBALS['wp_plugin_paths'] : array() as $alias => $target ) {
			if ( ! is_string( $alias ) || ! is_string( $target ) || '' === $alias || '' === $target ) {
				continue;
			}
			$rt = str_contains( $target, "\0" ) ? false : realpath( $target );
			foreach ( array_unique( array_filter( array( $norm( $target ), is_string( $rt ) ? $norm( $rt ) : '' ) ) ) as $nt ) {
				if ( $norm_real === $nt || str_starts_with( $norm_real, $nt . '/' ) ) {
					$candidates[] = $norm( $alias ) . substr( $norm_real, strlen( $nt ) );
					break;
				}
			}
		}
		$roots = array(
			defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : null,
			defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : null,
			defined( 'WP_CONTENT_DIR' ) && is_string( WP_CONTENT_DIR ) && '' !== WP_CONTENT_DIR ? WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'themes' : null,
			...( is_array( $GLOBALS['wp_theme_directories'] ?? null ) ? $GLOBALS['wp_theme_directories'] : array() ),
		);
		foreach ( $candidates as $cand ) {
			foreach ( $roots as $root ) {
				if ( ! is_string( $root ) || '' === $root ) {
					continue;
				}
				$rr = realpath( $root );
				foreach ( array_unique( array_filter( array( $norm( $root ), is_string( $rr ) ? $norm( $rr ) : '' ) ) ) as $nr ) {
					if ( str_starts_with( $cand, $nr . '/' ) ) {
						return $safe_slug( explode( '/', substr( $cand, strlen( $nr ) + 1 ), 2 )[0] );
					}
				}
			}
		}
		return null;
	};
	$read_copy_ver   = static function () use ( $safe_version ): ?string {
		$path = __DIR__ . '/runtime-copy.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local runtime-copy.json version on bootstrap conflict diagnostics only.
		$raw = is_file( $path ) ? file_get_contents( $path ) : false;
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$decoded = json_decode( $raw, true, 16 );
		return is_array( $decoded ) && is_string( $decoded['package_version'] ?? null ) ? $safe_version( $decoded['package_version'] ) : null;
	};
	$emit_failure    = static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ) use ( $v16_validator, $safe_slug, $safe_version ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		$v16             = $v16_validator();
		$screened_detail = $v16
			? RequestProtocolValidator::screen_runtime_detail( $detail )
			: ( is_string( $detail ) && ( in_array( $detail, array( 'package_version', 'php_floor', 'wordpress_floor' ), true ) || 1 === preg_match( '/\A(?:protocol [0-9]{1,6}, expected [0-9]{1,6}|(?:php|wp) v?[0-9]+(?:\.[0-9]+){1,2}(?:-[0-9A-Za-z.-]{1,20})?, required v?[0-9]+(?:\.[0-9]+){1,2}(?:-[0-9A-Za-z.-]{1,20})?)\z/D', $detail ) ) ? $detail : null );
		try {
			do_action(
				'ran_wp_release_updater_runtime_failed_v1',
				array(
					'stage'         => $stage,
					'code'          => $code,
					'reason'        => $reason,
					'detail'        => $screened_detail,
					'target_type'   => $target_type,
					'submission_id' => $submission_id,
					'copy_slug'     => $safe_slug( $copy_slug ),
					'copy_version'  => $safe_version( $copy_version ),
				)
			);
		} catch ( Throwable $error ) {
			if ( $v16 ) {
				RequestProtocolValidator::mark_observer_error( $error );
			}
			throw $error;
		}
	};
	$broker_key      = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === RequestBroker::class
		? 'ran_wp_release_updater_v1_broker_p16'
		: 'ran_wp_release_updater_v1_broker_p16_' . hash( 'sha256', RequestBroker::class );
	$legacy_key      = str_replace( '_v1_broker_p16', '_v1_broker', $broker_key );
	$read_protocol   = static function ( mixed $obj ): ?int {
		if ( ! is_object( $obj ) || ! is_callable( array( $obj, 'protocol_version' ) ) ) {
			return null;
		}
		try {
			$ver = $obj->protocol_version();
			return is_int( $ver ) ? $ver : null;
		} catch ( Throwable ) {
			return null;
		}
	};
	$broker_health   = static function ( string $fallback_code, bool $fallback_crit, ?string $fallback_slug, ?string $fallback_ver ) use ( $broker_key, $protocol, $read_protocol, $safe_slug, $safe_version ): ?array {
		$cur = $GLOBALS[ $broker_key ] ?? null;
		if ( is_object( $cur ) && $protocol === $read_protocol( $cur ) && is_callable( array( $cur, 'diagnostics' ) ) ) {
			try {
				$diag = $cur->diagnostics();
			} catch ( Throwable ) {
				$diag = null;
			}
			$state = is_array( $diag ) && is_string( $diag['state'] ?? null ) ? $diag['state'] : null;
			if ( 'active' === $state ) {
				return null;
			}
			if ( 'inactive' === $state || 'conflict' === $state ) {
				$entries = is_array( $diag['diagnostics'] ?? null ) ? $diag['diagnostics'] : array();
				$last    = array() !== $entries ? $entries[ count( $entries ) - 1 ] : null;
				$code    = is_array( $last ) && is_string( $last['code'] ?? null ) && 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $last['code'] ) ? $last['code'] : $fallback_code;
				return array(
					'code'     => $code,
					'critical' => 'conflict' === $state || 'protocol_conflict_inactive' === $code,
					'slug'     => $safe_slug( is_string( $diag['failing_copy_slug'] ?? null ) ? $diag['failing_copy_slug'] : null ),
					'ver'      => $safe_version( is_string( $diag['failing_copy_version'] ?? null ) ? $diag['failing_copy_version'] : null ),
				);
			}
		}
		return array(
			'code'     => $fallback_code,
			'critical' => $fallback_crit,
			'slug'     => $fallback_slug,
			'ver'      => $fallback_ver,
		);
	};
	$register_health = static function ( string $code, bool $critical, ?string $copy_slug = null, ?string $copy_ver = null ) use ( $broker_health, $safe_slug, $safe_version ): void {
		$safe_code = 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $code ) ? $code : 'runtime_inactive';
		$init_slug = $safe_slug( $copy_slug );
		$init_ver  = $safe_version( $copy_ver );
		$resolve   = static fn (): ?array => $broker_health( $safe_code, $critical, $init_slug, $init_ver );
		$flag      = 'ran_wp_release_updater_conflict_health_registered';
		if ( null === $resolve() || true === ( $GLOBALS[ $flag ] ?? false ) ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_conflict_health_registered.
		$GLOBALS[ $flag ] = true;
		if ( ( ( function_exists( 'is_admin' ) && is_admin() ) || ( defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' ) ) ) && function_exists( 'add_filter' ) ) {
			add_filter(
				'site_status_tests',
				static function ( mixed $tests ) use ( $resolve ): mixed {
					if ( ! is_array( $tests ) || null === $resolve() ) {
						return $tests;
					}
					$tests['direct'] = is_array( $tests['direct'] ?? null ) ? $tests['direct'] : array();
					if ( isset( $tests['direct']['ran_wp_release_updater_status'] ) ) {
						return $tests;
					}
					$tests['direct']['ran_wp_release_updater_status'] = array(
						'label' => 'RAN WP Release Updater status',
						'test'  => static function () use ( $resolve ): array {
							$info = $resolve();
							$copy = null !== $info ? implode( ' ', array_filter( array( $info['slug'], $info['ver'] ), 'is_string' ) ) : '';
							$crit = null !== $info && $info['critical'];
							return array(
								'label'       => null === $info ? 'Release updater targets are healthy' : ( $crit ? 'Release updater runtime conflict detected' : 'Release updater runtime is inactive' ),
								'status'      => null === $info ? 'good' : ( $crit ? 'critical' : 'recommended' ),
								'badge'       => array(
									'label' => 'Updates',
									'color' => null === $info ? 'blue' : ( $crit ? 'red' : 'orange' ),
								),
								'description' => null === $info
									? '<p>The release updater runtime is active.</p>'
									: '<p>The release updater could not activate (' . htmlspecialchars( $info['code'] . ( '' !== $copy ? '; copy: ' . $copy : '' ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . ').</p>',
								'actions'     => '',
								'test'        => 'ran_wp_release_updater_status',
							);
						},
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
				static function () use ( $resolve ): void {
					$info = $resolve();
					if ( null === $info ) {
						return;
					}
					$copy = null !== $info['slug'] ? ', copy: ' . $info['slug'] . ( null !== $info['ver'] ? ' ' . $info['ver'] : '' ) : '';
					\WP_CLI::log( sprintf( 'Runtime: inactive (state: %s, code: %s%s)', $info['critical'] ? 'conflict' : 'inactive', $info['code'], $copy ) );
				}
			);
		}
	};

	$existing        = $GLOBALS[ $broker_key ] ?? null;
	$broker          = null;
	$conflict_slug   = null;
	$conflict_ver    = null;
	$preloaded_v     = class_exists( RequestProtocolValidator::class, false );
	$preloaded_b     = class_exists( RequestBroker::class, false );
	$validator_bad   = $preloaded_v && ! $v16_validator();
	$broker_bad      = $preloaded_b && ( ! defined( RequestBroker::class . '::PROTOCOL_VERSION' ) || constant( RequestBroker::class . '::PROTOCOL_VERSION' ) !== $protocol );
	$foreign_legacy  = null === $existing && isset( $GLOBALS[ $legacy_key ] );
	$loaded_protocol = ( $preloaded_v && defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) )
		? constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' )
		: ( ( $preloaded_b && defined( RequestBroker::class . '::PROTOCOL_VERSION' ) ) ? constant( RequestBroker::class . '::PROTOCOL_VERSION' ) : null );
	if ( ! is_int( $loaded_protocol ) ) {
		$loaded_protocol = $read_protocol( $GLOBALS[ $legacy_key ] ?? null );
	}
	$fail_conflict = static function ( string $reason, ?int $reported = null ) use ( $protocol, $slug_from_dir, $read_copy_ver, $emit_failure, $register_health, &$conflict_slug, &$conflict_ver ): void {
		$conflict_slug = $slug_from_dir( __DIR__ );
		$conflict_ver  = $read_copy_ver();
		$detail        = is_int( $reported ) && $reported !== $protocol ? 'protocol ' . $reported . ', expected ' . $protocol : null;
		$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $reason, $detail, null, null, $conflict_slug, $conflict_ver );
		$register_health( 'protocol_conflict_inactive', true, $conflict_slug, $conflict_ver );
	};
	$load_fail     = null;
	if ( ! $validator_bad && ! $broker_bad && ! $foreign_legacy && null === $existing ) {
		$check_path = __DIR__ . '/src/Runtime/RequestBroker.php';
		if ( ! is_file( $check_path ) ) {
			$load_fail = 'candidate_files_missing';
		} elseif ( ! is_readable( $check_path ) || 0 === filesize( $check_path ) ) {
			$load_fail = 'candidate_unreadable';
		}
	}

	if ( $validator_bad || $broker_bad || $foreign_legacy || null !== $load_fail ) {
		$fail_conflict( $load_fail ?? 'runtime_protocol_mismatch', null === $load_fail ? $loaded_protocol : null );
	} elseif ( null === $existing ) {
		if ( ! class_exists( RequestBroker::class, false ) ) {
			try {
				require_once __DIR__ . '/src/Runtime/RequestBroker.php';
			} catch ( Throwable ) {
				$load_fail = 'candidate_unreadable';
			}
		}
		if ( null === $load_fail && class_exists( RequestBroker::class, false ) && defined( RequestBroker::class . '::PROTOCOL_VERSION' ) && constant( RequestBroker::class . '::PROTOCOL_VERSION' ) === $protocol ) {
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
			$broker = new RequestBroker( $missed, null, $emit_failure, true, $slug_from_dir );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is always ran_wp_release_updater_v1_broker_p16 or prefix-scoped variant.
			$GLOBALS[ $broker_key ] = $broker;
			if ( $can_schedule ) {
				add_action(
					'after_setup_theme',
					static function () use ( $broker, $protocol, $register_health ): void {
						$res = $broker->activate(
							array(
								'php_version'       => PHP_VERSION,
								'runtime_protocol'  => $protocol,
								'wordpress_version' => is_string( $GLOBALS['wp_version'] ?? null ) ? $GLOBALS['wp_version'] : '',
							)
						);
						if ( true !== ( $res['loaded'] ?? false ) ) {
							$diag     = $broker->diagnostics();
							$code     = is_string( $res['code'] ?? null ) ? $res['code'] : 'runtime_selection_inactive';
							$critical = 'conflict' === ( $res['state'] ?? null ) || 'protocol_conflict_inactive' === $code;
							$register_health( $code, $critical, is_string( $diag['failing_copy_slug'] ?? null ) ? $diag['failing_copy_slug'] : null, is_string( $diag['failing_copy_version'] ?? null ) ? $diag['failing_copy_version'] : null );
						}
					},
					PHP_INT_MAX,
					0
				);
			} elseif ( $missed ) {
				$register_health( 'activation_boundary_missed', false, $slug_from_dir( __DIR__ ), $read_copy_ver() );
			}
		} else {
			$fail_conflict( $load_fail ?? 'candidate_unreadable', null === $load_fail ? $loaded_protocol : null );
		}
	} elseif ( $existing instanceof RequestBroker && $protocol === $read_protocol( $existing ) ) {
		$broker = $existing;
	} else {
		// Never unset an already-live broker belonging to another protocol generation or host object.
		$reported = $read_protocol( $existing ) ?? ( is_int( $loaded_protocol ) && $loaded_protocol !== $protocol ? $loaded_protocol : null );
		$fail_conflict( is_int( $reported ) && $reported !== $protocol ? 'runtime_protocol_mismatch' : 'broker_origin_invalid', $reported );
	}
	if ( $broker instanceof RequestBroker ) {
		$broker->register_candidate( __DIR__ . '/runtime-copy.json' );
	}

	return new class( $broker, __DIR__, $conflict_slug, $conflict_ver ) {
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Derive manifest origin for pre-election source_spec; full host/origin validation runs post-election.
			$parts = '' !== $manifest_url && 2048 >= strlen( $manifest_url ) && ! str_contains( $manifest_url, '\\' ) ? parse_url( $manifest_url ) : false;
			if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! is_string( $parts['host'] ?? null ) || '' === $parts['host'] ) {
				return $this->set_source( array( 'mode' => 'invalid' ), $canonical_update_uri );
			}
			return $this->set_source(
				array(
					'mode'                     => 'manifest',
					'identity'                 => 'json_manifest',
					'web_origin'               => 'https://' . strtolower( $parts['host'] ),
					'package_root'             => $this->package_root,
					'manifest_url'             => $manifest_url,
					'allowed_download_origins' => $allowed_download_origins,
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
			return null !== $this->broker && $this->broker->has_registered_target( $target_type, $installed_package_identity );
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
			if ( 'plugin' === $type ) {
				if ( ! $show_check_link ) {
					$extra['show_check_link'] = false;
				}
				if ( array() !== $icons ) {
					$extra['icons'] = $icons;
				}
				if ( array() !== $banners ) {
					$extra['banners'] = $banners;
				}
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
					return 0 < $this->id && null !== $this->broker && $this->broker->refresh_target( $this->id );
				}
			};
		}
	};
};

/** @var \RAN\WPReleaseUpdater\V1\Stub\Registrar $ran_wp_release_updater_registrar */
$ran_wp_release_updater_registrar = call_user_func( $ran_wp_release_updater_bootstrap );
unset( $ran_wp_release_updater_bootstrap );

return $ran_wp_release_updater_registrar;
