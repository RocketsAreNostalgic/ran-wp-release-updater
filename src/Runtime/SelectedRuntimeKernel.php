<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use Closure;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver;
use RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome;
use RuntimeException;
use Throwable;

/**
 * Selected-copy runtime kernel handling target composition, deduplication, source materialization,
 * prospective release sources, and admin/Site Health target summaries.
 *
 * @internal Instantiated exclusively by runtime.php with a sealed built-in provider resolver.
 */
final class SelectedRuntimeKernel {

	/** @var array<string,array{declaration:array<string,mixed>,handle:object,identity:string,native?:NativePackageUpdater}> */
	private array $targets = array();
	/** @var list<array{target_type:?string,slug:?string,code:string}> */
	private array $failed_targets               = array();
	private ?WordPressAdminChrome $admin_chrome = null;

	/**
	 * @param Closure():bool                                                                                                                                      $is_live
	 * @param Closure(mixed):?array{web_origin:string,case_insensitive_locator:bool,effective_uri:Closure,invalid_field:Closure,valid_locator:Closure,describe_source:Closure} $builtin_provider
	 */
	public function __construct(
		private mixed $broker,
		private mixed $selected_runtime_state,
		private ?Closure $emit_failure,
		private string $runtime_root,
		private ?int $network_id,
		private Closure $is_live,
		private Closure $builtin_provider
	) {}

	/**
	 * @param array<string,mixed>       $environment
	 * @param list<array<string,mixed>> $submissions
	 * @return array<string,mixed>
	 */
	public function boot( array $environment, array $submissions ): array {
		unset( $environment );
		if ( ! $this->is_live() ) {
			throw new RuntimeException( 'Inactive runtime handoff.', 201 );
		}
		$this->admin_chrome()?->register();
		return array(
			'accepted' => true,
			'code'     => 'runtime_active',
			'results'  => array_map( fn ( array $submission ): array => $this->register_target( $submission ), $submissions ),
		);
	}

	/**
	 * @param array<string,mixed> $submission
	 * @return array<string,mixed>
	 */
	public function register_target( array $submission ): array {
		if ( ! $this->is_live() ) {
			throw new RuntimeException( 'Inactive runtime handoff.', 201 );
		}
		$id = $submission['submission_id'] ?? 0;
		$d  = $submission['declaration'] ?? null;
		if ( ! is_int( $id ) || 0 >= $id || ! is_array( $d ) ) {
			throw new RuntimeException( 'Invalid target submission.', 202 );
		}
		$target_type = self::target_type( $d );
		$network_id  = $this->network_id;
		if ( null === $network_id ) {
			$this->emit( 'target_composition', 'runtime_environment_invalid', 'network_id_invalid', null, $target_type, $id );
			return $this->failure( $id, 'runtime_environment_invalid', $d );
		}
		try {
			$installed = new InstalledPackageResolver(
				defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
				is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ? $GLOBALS['wp_plugin_paths'] : array(),
				self::theme_directories(),
			);
			$resolved  = $installed->resolve_location( $d );
			if ( 'installed_location_verified' !== ( $resolved['code'] ?? null ) ) {
				return $this->failure( $id, is_string( $resolved['code'] ?? null ) ? $resolved['code'] : 'installed_file_invalid', $d );
			}
			$type              = $d['target_type'];
			$header_loader     = static fn (): array => $installed->read_headers( $resolved['file'], $type, $resolved['canonical_file'], $resolved['containment_root'] );
			$identity          = $resolved['installed_package_identity'];
			$preloaded_headers = null;
			$normalized_error  = $this->normalize_target_defaults( $d, $resolved, $header_loader, $preloaded_headers );
			if ( null !== $normalized_error ) {
				return $this->failure( $id, $normalized_error, $d );
			}
			$key = hash(
				'sha256',
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol target-key bytes without WordPress filter behavior.
				json_encode(
					array(
						'network_id'                 => $network_id,
						'target_type'                => $type,
						'installed_package_identity' => $identity,
					),
					JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				)
			);
			if ( isset( $this->targets[ $key ] ) ) {
				$target = $this->targets[ $key ];
				return $this->same_declaration( $target['declaration'], $d )
					? self::accepted( $id, 'target_duplicate', $key, $target['handle'] )
					: $this->failure( $id, 'target_declaration_conflict', $d );
			}
			$raw_d = $d;
			$d     = $this->materialize_source( $d );
			if ( null === $d ) {
				return $this->failure( $id, 'declaration_invalid', $raw_d );
			}
			if ( ! ( isset( $d['source'] ) && is_array( $d['source'] ) ) && null === ( $this->builtin_provider )( $d['provider_code'] ?? '' ) ) {
				return $this->failure( $id, 'unsupported_provider', $raw_d );
			}
			if ( is_object( $this->selected_runtime_state ) && is_callable( array( $this->selected_runtime_state, 'operation_started' ) ) && true === $this->selected_runtime_state->operation_started( $type ) ) {
				$handle                = $this->target_handle( null, null );
				$this->targets[ $key ] = array(
					'declaration' => $raw_d,
					'handle'      => $handle,
					'identity'    => $identity,
				);
				return self::accepted( $id, 'declaration_deferred_operation_started', $key, $handle );
			}
			$target_state = is_object( $this->selected_runtime_state ) && is_callable( array( $this->selected_runtime_state, 'for_target' ) )
				? $this->selected_runtime_state->for_target( $key )
				: $this->selected_runtime_state;
			$liveness     = $target_state instanceof SelectedRuntimeState ? static fn (): ?string => $target_state->liveness_code() : null;
			$descriptor   = $this->describe_source( $d, $liveness, true );
			$composition  = isset( $descriptor['error'] )
				? array(
					'native' => null,
					'code'   => $descriptor['error'],
				)
				: ReleaseCustodyAdapter::compose_target( $d, $resolved, $header_loader, $identity, $network_id, $target_state, $descriptor, $preloaded_headers );
		} catch ( Throwable $error ) {
			$this->emit( 'target_composition', 'target_composition_failed', 'target_composition_threw', RequestProtocolValidator::screen_exception_class( $error ), $target_type, $id );
			return $this->failure( $id, 'target_composition_failed', $d );
		}
		$native = $composition['native'];
		if ( ! $native instanceof NativePackageUpdater ) {
			$code = $composition['code'];
			if ( 'target_composition_failed' === $code ) {
				$this->emit( 'target_composition', $code, self::composition_failure_reason( $d ), null, $target_type, $id );
			}
			return $this->failure( $id, $code, $raw_d );
		}
		$handle                = $this->target_handle( $native, $target_state );
		$this->targets[ $key ] = array(
			'declaration' => $raw_d,
			'handle'      => $handle,
			'identity'    => $identity,
			'native'      => $native,
		);
		$this->admin_chrome()?->register();
		if ( 'plugin' === $type ) {
			$this->admin_chrome()?->register_plugin_target( $identity, ! isset( $raw_d['show_check_link'] ) || true === $raw_d['show_check_link'] );
		}
		return self::accepted( $id, 'target_active', $key, $handle );
	}

	/**
	 * @param array<string,mixed> $declaration
	 * @return array{accepted:bool,code:string,source_handle:object|null}
	 */
	public function release_source( array $declaration ): array {
		$target_type = self::target_type( $declaration );
		$state       = $this->selected_runtime_state;
		if ( ! $this->is_live() || ! $state instanceof SelectedRuntimeState ) {
			$this->emit( 'release_source', 'runtime_unavailable', 'runtime_not_live', null, $target_type );
			return self::release_failure( 'runtime_unavailable' );
		}
		$readiness = $state->release_readiness_code();
		if ( null !== $readiness ) {
			$this->emit( 'release_source', $readiness, $readiness, null, $target_type );
			return self::release_failure( $readiness );
		}
		$has_custom_source = false;
		$early             = null;
		$source            = null;
		try {
			$declaration       = $this->materialize_source( $declaration );
			$has_custom_source = null !== $declaration && isset( $declaration['source'] ) && is_array( $declaration['source'] );
			if ( null === $declaration ) {
				$early = array( 'invalid_configuration', 'release_declaration_invalid', 'source' );
			} else {
				$liveness   = static fn (): ?string => $state->release_readiness_code();
				$descriptor = $this->describe_source( $declaration, $liveness, false );
				if ( 'unsupported_provider' === ( $descriptor['error'] ?? null ) ) {
					$early = array( 'unsupported_provider', 'unsupported_provider', null );
				} elseif ( isset( $descriptor['error'] ) ) {
					throw new \InvalidArgumentException( 'The release declaration is invalid.' );
				} else {
					$source = new ReleaseSource( ReleaseCustodyService::from_descriptor( $declaration, $descriptor, $liveness ), $state );
				}
			}
		} catch ( \InvalidArgumentException ) {
			$spec  = $has_custom_source ? null : ( $this->builtin_provider )( $declaration['provider_code'] ?? '' );
			$field = $has_custom_source
				? ReleaseCustodyService::resolve_declaration_uris( $declaration )['invalid_field']
				: ( null !== $spec ? ( $spec['invalid_field'] )( $declaration ) : null );
			$this->emit( 'release_source', 'invalid_configuration', 'release_declaration_invalid', is_string( $field ) ? $field : null, $target_type );
			return self::release_failure( 'invalid_configuration' );
		} catch ( Throwable $error ) {
			$version_reason = $this->is_live() ? self::runtime_version_error() : null;
			$this->emit( 'release_source', 'runtime_unavailable', $version_reason ?? 'release_source_composition_threw', null === $version_reason ? RequestProtocolValidator::screen_exception_class( $error ) : null, $target_type );
			return self::release_failure( 'runtime_unavailable' );
		}
		if ( null !== $early ) {
			$this->emit( 'release_source', $early[0], $early[1], $early[2], $target_type );
			return self::release_failure( $early[0] );
		}
		return array(
			'accepted'      => true,
			'code'          => 'release_source_ready',
			'source_handle' => $source,
		);
	}

	/** @phpstan-impure */
	private function is_live(): bool {
		return ( $this->is_live )();
	}

	/**
	 * Resolves a unified internal source descriptor for either a custom or sealed built-in provider.
	 *
	 * @param array<string,mixed> $declaration
	 * @return array{error:string}|array{uri:string,web_origin:string,provider_code:string,source_identity:string,list_releases:Closure,resolve_release:Closure,native_discovery_reuse:bool}
	 */
	private function describe_source( array $declaration, ?Closure $liveness_guard, bool $for_target ): array {
		if ( isset( $declaration['source'] ) && is_array( $declaration['source'] ) ) {
			return ReleaseCustodyService::describe_custom_source( $declaration );
		}
		$spec = ( $this->builtin_provider )( $declaration['provider_code'] ?? '' );
		return null === $spec
			? array( 'error' => 'unsupported_provider' )
			: ( $spec['describe_source'] )( $declaration, $liveness_guard, $for_target );
	}

	private function admin_chrome(): ?WordPressAdminChrome {
		if ( null !== $this->admin_chrome ) {
			return $this->admin_chrome;
		}
		$enabled = ( function_exists( 'is_admin' ) && is_admin() )
			|| ( defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' ) )
			|| ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) );
		if ( ! $enabled || ! $this->broker instanceof RequestBroker ) {
			return null;
		}
		$state              = $this->selected_runtime_state instanceof SelectedRuntimeState ? $this->selected_runtime_state : null;
		$this->admin_chrome = new WordPressAdminChrome( $this->broker, $state, fn (): array => $this->target_summaries() );
		return $this->admin_chrome;
	}

	/** @return list<string> */
	private static function theme_directories(): array {
		$dirs = is_array( $GLOBALS['wp_theme_directories'] ?? null ) ? array_values( $GLOBALS['wp_theme_directories'] ) : array();
		if ( ! function_exists( 'get_theme_root' ) ) {
			return $dirs;
		}
		$default = get_theme_root();
		if ( ! is_string( $default ) || '' === $default || in_array( $default, $dirs, true ) ) {
			return $dirs;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Avoid appending a duplicate spelling of an already registered symlinked theme root.
		$default_real = @realpath( $default );
		$known_real   = array_filter(
			array_map(
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Compare canonical roots without warning on unreadable entries.
				static fn ( mixed $dir ): string|false => is_string( $dir ) && '' !== $dir ? @realpath( $dir ) : false,
				$dirs
			),
			'is_string'
		);
		if ( false === $default_real || ! in_array( $default_real, $known_real, true ) ) {
			$dirs[] = $default;
		}
		return $dirs;
	}

	private static function runtime_version_error(): ?string {
		return null === RuntimeVersion::current_wordpress()
			? 'wp_version_invalid'
			: ( null === RuntimeVersion::php( PHP_VERSION ) ? 'php_version_invalid' : null );
	}

	/** @param array<string,mixed> $declaration */
	private static function composition_failure_reason( array $declaration ): string {
		if ( ! is_object( $GLOBALS['wpdb'] ?? null ) ) {
			return 'wpdb_unavailable';
		}
		if ( ! function_exists( 'add_filter' ) ) {
			return 'wordpress_hooks_unavailable';
		}
		$version_error = self::runtime_version_error();
		if ( null !== $version_error ) {
			return $version_error;
		}
		return ( null === ( $declaration['native_mutation_begin'] ?? null ) ) !== ( null === ( $declaration['native_mutation_complete'] ?? null ) )
			|| ( null === ( $declaration['operation_guard'] ?? null ) && null !== ( $declaration['native_mutation_begin'] ?? null ) )
			? 'mutation_callbacks_invalid'
			: 'target_composition_failed';
	}

	private function emit( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ): void {
		if ( null !== $this->emit_failure ) {
			( $this->emit_failure )( $stage, $code, $reason, $detail, $target_type, $submission_id );
		}
	}

	/** @return array{accepted:false,code:string,source_handle:null} */
	private static function release_failure( string $code ): array {
		return array(
			'accepted'      => false,
			'code'          => $code,
			'source_handle' => null,
		);
	}

	/**
	 * @param array<string,mixed> $first
	 * @param array<string,mixed> $next
	 */
	private function same_declaration( array $first, array $next ): bool {
		foreach ( array( 'target_type', 'provider_code', 'repository_identity', 'channel', 'update_policy', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard', 'native_mutation_begin', 'native_mutation_complete', 'descriptor_admission' ) as $fact ) {
			if ( $first[ $fact ] !== $next[ $fact ] ) {
				return false;
			}
		}
		$spec = ! isset( $first['source'] ) && ! isset( $first['source_spec'] ) && ! isset( $next['source'] ) && ! isset( $next['source_spec'] )
			? ( $this->builtin_provider )( $first['provider_code'] ?? '' )
			: null;
		$ci   = null !== $spec && $spec['case_insensitive_locator'];
		$norm = static fn ( mixed $v ): mixed => $ci && is_string( $v ) ? strtolower( $v ) : $v;
		if ( $norm( $first['repository_locator'] ?? null ) !== $norm( $next['repository_locator'] ?? null )
			|| ( true === ( $first['allow_mutable_automatic_updates'] ?? false ) ) !== ( true === ( $next['allow_mutable_automatic_updates'] ?? false ) )
			|| ( false !== ( $first['show_check_link'] ?? true ) ) !== ( false !== ( $next['show_check_link'] ?? true ) )
			|| ( $first['icons'] ?? array() ) !== ( $next['icons'] ?? array() )
			|| ( $first['banners'] ?? array() ) !== ( $next['banners'] ?? array() ) ) {
			return false;
		}
		$first_uri = $this->effective_declaration_uri( $first );
		$next_uri  = $this->effective_declaration_uri( $next );
		if ( null === $first_uri || null === $next_uri || ! hash_equals( (string) $norm( $first_uri ), (string) $norm( $next_uri ) ) ) {
			return false;
		}
		return ( $first['source'] ?? null ) === ( $next['source'] ?? null )
			&& self::canonical_source_spec( $first['source_spec'] ?? null ) === self::canonical_source_spec( $next['source_spec'] ?? null );
	}

	/**
	 * Canonicalizes manifest `source_spec` for duplicate detection across copies and origin ordering/case variants.
	 *
	 * @return mixed
	 */
	private static function canonical_source_spec( mixed $spec ): mixed {
		if ( ! is_array( $spec ) || 'manifest' !== ( $spec['mode'] ?? null ) ) {
			return $spec;
		}
		unset( $spec['package_root'] );
		$web_origin = is_string( $spec['web_origin'] ?? null ) ? strtolower( $spec['web_origin'] ) : '';
		$origins    = '' !== $web_origin ? array( $web_origin => true ) : array();
		foreach ( is_array( $spec['allowed_download_origins'] ?? null ) ? $spec['allowed_download_origins'] : array() as $origin ) {
			if ( ! is_string( $origin ) || '' === $origin ) {
				return $spec;
			}
			$origins[ strtolower( $origin ) ] = true;
		}
		$list = array_keys( $origins );
		sort( $list, SORT_STRING );
		$spec['web_origin']               = $web_origin;
		$spec['allowed_download_origins'] = $list;
		return $spec;
	}

	/**
	 * Resolves omitted `repository` (from installed `Update URI`) and `json_manifest()`-only
	 * `repository_id` (from installed package folder slug) prior to duplicate comparison.
	 *
	 * @param array<string,mixed>                                                                $declaration
	 * @param array<string,mixed>                                                                $resolved
	 * @param Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string}  $header_loader
	 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null       $preloaded_headers
	 */
	private function normalize_target_defaults( array &$declaration, array $resolved, Closure $header_loader, ?array &$preloaded_headers = null ): ?string {
		$is_manifest = is_array( $declaration['source_spec'] ?? null ) && 'manifest' === ( $declaration['source_spec']['mode'] ?? null );
		if ( null === ( $declaration['repository_identity'] ?? null ) ) {
			$slug = 'plugin' === ( $declaration['target_type'] ?? null )
				? dirname( (string) ( $resolved['installed_package_identity'] ?? '' ) )
				: (string) ( $resolved['installed_package_identity'] ?? '' );
			if ( ! $is_manifest || ! RequestProtocolValidator::opaque( $slug, 191 ) ) {
				return 'repository_identity_invalid';
			}
			$declaration['repository_identity'] = $slug;
		}
		if ( null !== ( $declaration['repository_locator'] ?? null ) ) {
			return null;
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			return 'repository_locator_invalid';
		}
		$has_custom = isset( $declaration['source'] ) || isset( $declaration['source_spec'] );
		$spec       = $has_custom ? null : ( $this->builtin_provider )( $declaration['provider_code'] ?? '' );
		$raw_origin = $has_custom ? ( ( $declaration['source'] ?? $declaration['source_spec'] )['web_origin'] ?? null ) : ( $spec['web_origin'] ?? null );
		if ( ! is_string( $raw_origin ) ) {
			return $has_custom ? 'declaration_invalid' : 'unsupported_provider';
		}
		$web_origin = CanonicalUpdateUri::canonicalize_origin( $raw_origin );
		if ( null === $web_origin ) {
			return 'declaration_invalid';
		}
		$header_result = $header_loader();
		if ( 'installed_header_verified' !== ( $header_result['code'] ?? null ) || ! is_array( $header_result['headers'] ?? null ) ) {
			return is_string( $header_result['code'] ?? null ) ? $header_result['code'] : 'installed_header_invalid';
		}
		$preloaded_headers = $header_result;
		$header_uri        = is_string( $header_result['headers']['UpdateURI'] ?? null ) ? CanonicalUpdateUri::canonicalize( $header_result['headers']['UpdateURI'] ) : null;
		if ( null === $header_uri ) {
			return 'installed_header_invalid';
		}
		$prefix   = $web_origin . '/';
		$inferred = str_starts_with( $header_uri, $prefix ) ? substr( $header_uri, strlen( $prefix ) ) : '';
		if ( '' === $inferred || str_ends_with( strtolower( $inferred ), '.git' ) || ! RequestProtocolValidator::opaque( $inferred, 512 )
			|| ( null !== $spec && ! ( $spec['valid_locator'] )( $inferred ) ) ) {
			return 'installed_update_uri_mismatch';
		}
		$declaration['repository_locator'] = $inferred;
		return null;
	}

	/**
	 * Materializes a deferred `source_spec` from bootstrap.php into the internal `source` contract.
	 *
	 * @param array<string,mixed> $declaration
	 * @return array<string,mixed>|null
	 */
	private function materialize_source( array $declaration ): ?array {
		if ( ! array_key_exists( 'source_spec', $declaration ) ) {
			return $declaration;
		}
		$spec = $declaration['source_spec'];
		if ( ! is_array( $spec ) || ! is_string( $spec['mode'] ?? null ) ) {
			return null;
		}
		unset( $declaration['source_spec'] );
		$web_origin  = is_string( $spec['web_origin'] ?? null ) ? $spec['web_origin'] : '';
		$raw_uri     = is_string( $declaration['canonical_update_uri'] ?? null ) ? $declaration['canonical_update_uri'] : ( $web_origin . '/' . ( is_string( $declaration['repository_locator'] ?? null ) ? $declaration['repository_locator'] : '' ) );
		$details_url = CanonicalUpdateUri::canonicalize( $raw_uri );
		if ( 'manifest' === $spec['mode'] ) {
			$real_root = realpath( $this->runtime_root );
			$real_file = realpath( $this->runtime_root . DIRECTORY_SEPARATOR . 'json-manifest.php' );
			if ( ! is_string( $real_root ) || ! is_string( $real_file ) || ! is_file( $real_file ) || ! str_starts_with( str_replace( '\\', '/', $real_file ), rtrim( str_replace( '\\', '/', $real_root ), '/' ) . '/' ) ) {
				return null;
			}
			/** @var array<string,Closure> $factories */
			static $factories = array();
			if ( ! isset( $factories[ $real_file ] ) ) {
				$loaded = require $real_file;
				if ( ! $loaded instanceof Closure ) {
					return null;
				}
				$factories[ $real_file ] = $loaded;
			}
			$creds  = is_callable( $spec['credentials'] ?? null ) ? Closure::fromCallable( $spec['credentials'] ) : null;
			$source = $factories[ $real_file ]( (string) ( $spec['manifest_url'] ?? '' ), is_array( $spec['allowed_download_origins'] ?? null ) ? $spec['allowed_download_origins'] : array(), $creds, (string) ( $declaration['repository_identity'] ?? '' ), $details_url );
			if ( ! is_array( $source ) ) {
				return null;
			}
			$declaration['source'] = $source;
			return $declaration;
		}
		$is_obj                = 'object' === $spec['mode'];
		$list_cb               = $is_obj ? static fn ( mixed ...$a ): mixed => $spec['object']->list_releases( ...$a ) : $spec['list_releases'];
		$resolve_cb            = $is_obj ? static fn ( mixed ...$a ): mixed => $spec['object']->resolve_release( ...$a ) : $spec['resolve_release'];
		$apply_defaults        = static function ( array $item, bool $with_immutable ) use ( $details_url ): array {
			$item += array( 'prerelease' => false );
			if ( $with_immutable ) {
				$item += array( 'publication_immutable' => false );
			}
			return null !== $details_url ? $item + array( 'details_url' => $details_url ) : $item;
		};
		$declaration['source'] = array(
			'identity'        => (string) ( $spec['identity'] ?? '' ),
			'web_origin'      => $web_origin,
			'list_releases'   => static function ( mixed ...$args ) use ( $list_cb, $apply_defaults ): mixed {
				$result = $list_cb( ...$args );
				if ( is_array( $result ) && true === ( $result['ok'] ?? null ) && is_array( $result['candidates'] ?? null ) ) {
					foreach ( $result['candidates'] as $i => $c ) {
						if ( is_array( $c ) ) {
							$result['candidates'][ $i ] = $apply_defaults( $c, true );
						}
					}
				}
				return $result;
			},
			'resolve_release' => static function ( mixed ...$args ) use ( $resolve_cb, $apply_defaults ): mixed {
				$result = $resolve_cb( ...$args );
				return is_array( $result ) && true === ( $result['ok'] ?? null ) ? $apply_defaults( $result, false ) : $result;
			},
		);
		return $declaration;
	}

	/** @param array<string,mixed> $declaration */
	private function effective_declaration_uri( array $declaration ): ?string {
		if ( array_key_exists( 'source', $declaration ) || array_key_exists( 'source_spec', $declaration ) ) {
			$src  = $declaration['source'] ?? $declaration['source_spec'] ?? array();
			$uris = ReleaseCustodyService::resolve_declaration_uris( $declaration + array( 'source' => $src ) );
			return null === $uris['invalid_field'] ? $uris['uri'] : null;
		}
		$spec = ( $this->builtin_provider )( $declaration['provider_code'] ?? '' );
		return null !== $spec ? ( $spec['effective_uri'] )( $declaration ) : null;
	}

	private function target_handle( ?object $native, mixed $target_state ): object {
		return new class( $native, $this->is_live, $target_state ) {
			public function __construct( private ?object $native, private Closure $broker_live, private mixed $selected_runtime_state ) {}
			private function live(): bool {
				return ( $this->broker_live )()
					&& ( ! is_object( $this->selected_runtime_state )
						|| ! is_callable( array( $this->selected_runtime_state, 'broker_is_live' ) )
						|| true === $this->selected_runtime_state->broker_is_live() );
			}
			/** @return array<string,mixed> */
			public function status(): array {
				$live = null !== $this->native && $this->live();
				return array(
					'state'                => null === $this->native ? 'deferred' : ( $live ? 'active' : 'inactive' ),
					'declaration_accepted' => true,
					'hooks_registered'     => null !== $this->native,
					'code'                 => null === $this->native ? 'declaration_deferred_operation_started' : ( $live ? 'target_active' : $this->liveness_code() ),
					'native'               => null !== $this->native && is_callable( array( $this->native, 'status' ) ) ? $this->native->status() : null,
				);
			}
			/** @return array{state:string,diagnostics:list<array{code:string}>} */
			public function diagnostics(): array {
				if ( null !== $this->native && $this->live() ) {
					$raw = is_callable( array( $this->native, 'diagnostics' ) ) ? $this->native->diagnostics() : array();
					return array(
						'state'       => 'active',
						'diagnostics' => array_values( array_map( static fn ( string $code ): array => array( 'code' => $code ), is_array( $raw ) ? $raw : array() ) ),
					);
				}
				return array(
					'state'       => null === $this->native ? 'deferred' : 'inactive',
					'diagnostics' => array( array( 'code' => null === $this->native ? 'declaration_deferred_operation_started' : $this->liveness_code() ) ),
				);
			}
			public function refresh(): bool {
				return null !== $this->native && $this->live() && is_callable( array( $this->native, 'refresh' ) ) && true === $this->native->refresh();
			}
			private function liveness_code(): string {
				$code = is_object( $this->selected_runtime_state ) && is_callable( array( $this->selected_runtime_state, 'liveness_code' ) )
					? $this->selected_runtime_state->liveness_code()
					: null;
				return is_string( $code ) ? $code : 'runtime_handoff_invalid';
			}
		};
	}

	/** @return array<string,mixed> */
	private static function accepted( int $id, string $code, string $key, object $handle ): array {
		return array(
			'submission_id' => $id,
			'accepted'      => true,
			'code'          => $code,
			'target_key'    => $key,
			'target_handle' => $handle,
		);
	}

	/**
	 * @return list<array{target_type:?string,slug:?string,state:string,code:string,installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string}>
	 */
	private function target_summaries(): array {
		$summaries = array_map(
			static fn ( array $f ): array => WordPressAdminChrome::inactive_target_summary( $f['target_type'], $f['slug'], $f['code'] ),
			$this->failed_targets
		);
		foreach ( $this->targets as $entry ) {
			$declaration  = $entry['declaration'];
			$handle       = $entry['handle'];
			$status       = is_callable( array( $handle, 'status' ) ) ? $handle->status() : array();
			$status       = is_array( $status ) ? $status : array();
			$state        = is_string( $status['state'] ?? null ) ? $status['state'] : 'inactive';
			$native       = 'active' === $state && isset( $entry['native'] ) ? $entry['native']->status( true ) : ( is_array( $status['native'] ?? null ) ? $status['native'] : array() );
			$target_type  = self::target_type( $declaration );
			$persisted    = null !== $target_type ? NativeOfferProjection::read_check_outcome( $target_type, $entry['identity'] ) : null;
			$pick         = static fn ( string $field ): ?string => is_string( $native[ $field ] ?? null ) ? $native[ $field ] : ( $persisted[ $field ] ?? null );
			$failure_code = $pick( 'failure_code' );
			$summaries[]  = array(
				'target_type'               => $target_type,
				'slug'                      => self::copy_slug( $declaration ),
				'state'                     => $state,
				'code'                      => is_string( $status['code'] ?? null ) ? $status['code'] : 'declaration_invalid',
				'installed_version'         => $pick( 'installed_version' ),
				'offered_version'           => $pick( 'offered_version' ),
				'failure_code'              => $failure_code,
				'failure_reason'            => null !== $failure_code && ( $persisted['failure_code'] ?? null ) === $failure_code ? ( $persisted['failure_reason'] ?? null ) : null,
				'candidate_validation_code' => $pick( 'candidate_validation_code' ),
			);
		}
		return $summaries;
	}

	/**
	 * @param array<string,mixed>|null $declaration
	 * @return array<string,mixed>
	 */
	private function failure( int $id, string $code, ?array $declaration = null ): array {
		$this->admin_chrome()?->register();
		if ( null !== $declaration && 32 > count( $this->failed_targets ) ) {
			$this->failed_targets[] = array(
				'target_type' => self::target_type( $declaration ),
				'slug'        => self::copy_slug( $declaration ),
				'code'        => $code,
			);
		}
		return array(
			'submission_id' => $id,
			'accepted'      => false,
			'code'          => $code,
			'target_key'    => null,
			'target_handle' => null,
		);
	}

	/** @param array<string,mixed> $declaration */
	private static function target_type( array $declaration ): ?string {
		return in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
	}

	/** @param array<string,mixed> $declaration */
	private static function copy_slug( array $declaration ): ?string {
		$raw_file = is_string( $declaration['installed_file'] ?? null ) ? $declaration['installed_file'] : null;
		return null !== $raw_file ? RequestProtocolValidator::copy_slug_from_path( dirname( $raw_file ) ) : null;
	}
}
