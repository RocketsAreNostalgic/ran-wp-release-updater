<?php

/**
 * Pre-selection request broker and registrar entrypoint.
 *
 * Registers this copy as a runtime candidate without loading lifecycle classes
 * ahead of deferred highest-version election at after_setup_theme (PHP_INT_MAX).
 */

declare(strict_types=1);

use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

$ran_wp_release_updater_bootstrap = static function (): object {
	$protocol = 16;

	$load_fail        = null;
	$load_file        = static function ( string $relative ) use ( &$load_fail ): bool {
		$path = __DIR__ . '/' . $relative;
		if ( is_link( $path ) ) {
			$load_fail = 'symlink_in_runtime';
			return false;
		}
		if ( ! is_file( $path ) ) {
			$load_fail = 'candidate_files_missing';
			return false;
		}
		try {
			require_once $path;
		} catch ( Throwable ) {
			$load_fail = 'candidate_unreadable';
			return false;
		}
		return true;
	};
	$validator_loaded = class_exists( RequestProtocolValidator::class, false ) || $load_file( 'src/Runtime/RequestProtocolValidator.php' );
	$v16              = $validator_loaded && defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) && constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) === $protocol;
	$emit_failure     = static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ) use ( $v16 ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		try {
			do_action(
				'ran_wp_release_updater_runtime_failed_v1',
				array(
					'stage'         => $stage,
					'code'          => $code,
					'reason'        => $reason,
					'detail'        => $v16 ? RequestProtocolValidator::screen_runtime_detail( $detail ) : null,
					'target_type'   => $target_type,
					'submission_id' => $submission_id,
					'copy_slug'     => $v16 ? RequestProtocolValidator::screen_copy_slug( $copy_slug ) : null,
					'copy_version'  => $v16 ? RequestProtocolValidator::screen_copy_version( $copy_version ) : null,
				)
			);
		} catch ( Throwable $error ) {
			if ( $v16 ) {
				RequestProtocolValidator::mark_observer_error( $error );
			}
			throw $error;
		}
	};
	$broker_key       = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === RequestBroker::class
		? 'ran_wp_release_updater_v1_broker_p16'
		: 'ran_wp_release_updater_v1_broker_p16_' . hash( 'sha256', RequestBroker::class );
	$existing         = $GLOBALS[ $broker_key ] ?? null;
	$broker           = null;
	$slug             = $v16 ? RequestProtocolValidator::copy_slug_from_path( __DIR__ ) : null;
	if ( null === $existing ) {
		$broker_loaded = $v16
			&& ( class_exists( SelectedRuntimeState::class, false ) || $load_file( 'src/Runtime/SelectedRuntimeState.php' ) )
			&& ( class_exists( RequestBroker::class, false ) || $load_file( 'src/Runtime/RequestBroker.php' ) );
		if ( $broker_loaded && defined( RequestBroker::class . '::PROTOCOL_VERSION' ) && constant( RequestBroker::class . '::PROTOCOL_VERSION' ) === $protocol ) {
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
			$selected_state = new SelectedRuntimeState();
			$broker         = new RequestBroker( $missed, $selected_state, $emit_failure );
			$selected_state->bind( $broker );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is always ran_wp_release_updater_v1_broker_p16 or prefix-scoped variant.
			$GLOBALS[ $broker_key ] = $broker;
			if ( $can_schedule ) {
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
			$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $load_fail ?? 'runtime_protocol_mismatch', null, null, null, $slug );
		}
	} elseif ( $v16 && $existing instanceof RequestBroker && is_callable( array( $existing, 'protocol_version' ) ) && $protocol === $existing->protocol_version() ) {
		$broker = $existing;
	} else {
		// Never unset an already-live broker belonging to another protocol generation or host object.
		$reported = is_object( $existing ) && is_callable( array( $existing, 'protocol_version' ) ) ? $existing->protocol_version() : null;
		$emit_failure( 'bootstrap', 'protocol_conflict_inactive', $load_fail ?? ( is_int( $reported ) ? 'runtime_protocol_mismatch' : 'broker_origin_invalid' ), is_int( $reported ) ? 'protocol ' . $reported . ', expected ' . $protocol : null, null, null, $slug );
	}
	if ( $broker instanceof RequestBroker ) {
		$broker->register_candidate( __DIR__ . '/runtime-copy.json' );
	}

	return new class( $broker, __DIR__, $slug ) {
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

		public function __construct( private ?RequestBroker $broker, private string $package_root, private ?string $conflict_slug ) {}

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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Derive manifest origin for pre-election URI validation.
			$parts = parse_url( $manifest_url );
			return $this->set_source(
				array(
					'mode'                     => 'manifest',
					'identity'                 => 'json_manifest',
					'web_origin'               => is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && is_string( $parts['host'] ?? null ) ? 'https://' . strtolower( $parts['host'] ) : '',
					'package_root'             => $this->package_root,
					'manifest_url'             => $manifest_url,
					'allowed_download_origins' => $allowed_download_origins,
					'credentials'              => $credentials,
				),
				$canonical_update_uri
			);
		}
		public function plugin( string $plugin_file, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
			return $this->target( 'plugin', $plugin_file, $repository, $repository_id, $provider, $channel, $update_policy, $credentials, $maximum_artifact_bytes );
		}
		public function theme( string $stylesheet_file, string $repository, string $repository_id, ?string $provider = null, string $channel = 'stable', string $update_policy = 'manual', #[SensitiveParameter] ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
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
					return null !== $this->broker && RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 )
						? $this->call( 'inspect', array( $release_id, $expected_tag ) )
						: $this->invalid_before_ready( 'invalid_release' );
				}
				/** @return array<string,mixed> */
				public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
					return null !== $this->broker && RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 ) && ( null === $expected_fingerprint || 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) )
						? $this->call( 'acquire', array( $release_id, $expected_tag, $expected_fingerprint ) )
						: $this->invalid_before_ready( 'invalid_release' );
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
				/** @return array{ok:false,code:string,value:null,retry_after:null,cleanup_status:string,rejections:null} */
				private function failure( string $code ): array {
					return array(
						'ok'             => false,
						'code'           => $code,
						'value'          => null,
						'retry_after'    => null,
						'cleanup_status' => 'not_applicable',
						'rejections'     => null,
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
				'failing_copy_version' => null,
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
		private function target( string $type, string $file, string $repository, string $repository_id, ?string $provider, string $channel, string $policy, #[SensitiveParameter] ?callable $credentials, mixed $maximum_artifact_bytes ): object {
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
				) + $this->opts + ( $this->allow_mutable ? array( 'allow_mutable_automatic_updates' => true ) : array() )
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
