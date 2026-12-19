<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Dependency\FailureText;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage;
use RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\TargetWorkingCopy;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * The single native WordPress lifecycle owner for a sealed neutral release.
 *
 * @phpstan-import-type OwnedCopy from ExactInstallInvocation
 * @phpstan-import-type Finalization from ExactInstallInvocation
 * @phpstan-type TargetBinding array{allow_mutable_automatic_updates?:bool,canonical_repository_locator:string,canonical_update_uri:string,installed_package_identity:string,maximum_artifact_bytes:int,network_id:int,php_runtime_version:string,provider_code:string,release_channel:string,source_identity?:string,stable_repository_identity:string,target_type:string,theme_template:string,update_policy:string,wordpress_runtime_version:string}
 * @phpstan-type RejectedCandidate array{version:string,validation_code:string,reasons:list<string>}
 * @phpstan-type CheckFault array{code:string,reason:string,detail:?string,http_status:?int,retry_after:?int,reset_at:?int,remaining:?int,credential_present:?bool}
 */
final class NativePackageUpdater {
	private const LEGACY_TOKEN_PREFIX               = 'ran-wp-release-updater:v1:';
	private const METADATA_TOKEN_PREFIX             = 'ran-wp-release-updater:metadata:v1:';
	private const METADATA_CACHE                    = 'ran_wp_release_updater_metadata_offers';
	private const MAX_DIAGNOSTICS                   = 16;
	private const CONFIGURATION_KEYS                = array( 'headers', 'installed_directory', 'installed_package_identity', 'policy', 'target_type', 'update_uri' );
	private const HEADER_KEYS                       = array( 'Author', 'Description', 'Name', 'PluginURI', 'RequiresPHP', 'RequiresWP', 'UpdateURI', 'Version' );
	private const TARGET_BINDING_KEYS               = array(
		'canonical_repository_locator',
		'canonical_update_uri',
		'installed_package_identity',
		'maximum_artifact_bytes',
		'network_id',
		'php_runtime_version',
		'provider_code',
		'release_channel',
		'stable_repository_identity',
		'target_type',
		'theme_template',
		'update_policy',
		'wordpress_runtime_version',
	);
	private const DESCRIPTOR_PAIRS                  = array(
		'installed_package_identity' => 'installed_package_identity',
		'target_type'                => 'target_type',
		'provider_code'              => 'provider_code',
		'channel'                    => 'release_channel',
		'canonical_update_uri'       => 'canonical_update_uri',
		'repository_locator'         => 'canonical_repository_locator',
		'repository_identity'        => 'stable_repository_identity',
	);
	private const PRESERVED_DISCOVERY_FAILURE_CODES = array(
		'rate_limited',
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'plan_feature_unavailable',
	);

	private bool $registered = false;
	/** @var array<string,bool> */
	private array $registered_raw_host_hooks            = array();
	private ?IdentityDescriptor $descriptor             = null;
	private ?string $lock_token                         = null;
	private bool $lock_owned                            = false;
	private bool $lock_multi_run                        = false;
	private bool $queued_multi_run                      = false;
	private bool $shutdown_scheduled                    = false;
	/** @var list<string> */ private array $diagnostics = array();
	/** @var array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null} */
	private array $status = array(
		'candidate_header_version'  => null,
		'candidate_tag'             => null,
		'candidate_validation_code' => null,
		'candidate_version'         => null,
		'failure_code'              => null,
		'installed_version'         => null,
		'last_check'                => null,
		'offered_release_identity'  => null,
		'offered_version'           => null,
		'relationship'              => null,
	);
	/** @var array{outcome:string,source:string,wordpress_code:string|null,release_identity:string,version:string,last_observed_step:string|null,recorded_at:int}|null */
	private ?array $last_native_outcome = null;
	/** @var array{descriptor:IdentityDescriptor,installed:string}|null */
	private ?array $discovery_snapshot = null;
	private int $discovery_epoch       = 0;
	private OwnedArchiveStore $archive_store;
	private PendingInstallState $pending_install;
	private WordPressUpdaterLock $updater_lock;
	private ?\Closure $operation_guard;
	private ?\Closure $native_mutation_begin;
	private ?\Closure $native_mutation_complete;
	private ?\Closure $descriptor_admission;
	/** @var (\Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null */
	private ?\Closure $header_loader;
	private ?string $header_failure_code            = null;
	private ?string $native_owner                   = null;
	private bool $native_beginning                  = false;
	private bool $finalizing                        = false;
	private string $native_outcome                  = 'uncertain';
	private ?\Theme_Upgrader $theme_error_upgrader  = null;
	private ?\WP_Error $theme_error_original        = null;
	private ?\WP_Error $theme_error_outgoing        = null;
	private ?\WP_Error $preserved_incoming_error    = null;
	private ?IdentityDescriptor $attempt_descriptor = null;
	/** @var \WeakReference<\Throwable>|null */
	private static ?\WeakReference $fallback_observer_error = null;
	/** @var array{outcome:string,source:string,wordpress_code:string|null}|null */
	private ?array $attempt_outcome = null;
	/** @var array<string,mixed>|null Offer for the one release authorised for this request, held until an attempt consumes it. */
	private ?array $authorized_offer = null;
	/** That release's fingerprint, the only one a download may use. */
	private ?string $authorized_fingerprint = null;
	/** @var array<string,true> Every fingerprint authorised since refresh(); entries carrying one are stripped whenever WordPress saves the update check. */
	private array $authorized_fingerprints = array();
	/** @var array{entry:mixed,checked:?string}|null Ordinary cached entry displaced in memory by an authorised offer. */
	private ?array $displaced_ordinary_offer = null;
	/** @var array<string,array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}> Validated candidate headers keyed by descriptor fingerprint. */
	private array $candidate_headers               = array();
	private const EXACT_TOKEN_PREFIX               = 'ran-wp-release-updater:exact:v1:';
	private ?ExactInstallInvocation $exact_install = null;


	/**
	 * @param array<string,string>|null $headers
	 * @param TargetBinding             $target_binding
	 * @param array<string,mixed>       $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 */
	private function __construct(
		private string $target_type,
		private string $installed_directory,
		private string $installed_identity,
		private string $update_uri,
		private string $policy,
		private ?array $headers,
		private array $target_binding,
		private string $binding_hash,
		private ReleaseAdapter $adapter,
		object $wpdb,
		private array $archive_policy,
		private PackageIdentityValidator $validator,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		private bool $native_discovery_reuse = false,
		?callable $operation_guard = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null,
		?callable $descriptor_admission = null,
		?callable $header_loader = null
	) {
		$this->archive_store            = new OwnedArchiveStore();
		$this->pending_install          = new PendingInstallState();
		$this->updater_lock             = new WordPressUpdaterLock( $wpdb );
		$this->operation_guard          = null === $operation_guard ? null : \Closure::fromCallable( $operation_guard );
		$this->native_mutation_begin    = null === $native_mutation_begin ? null : \Closure::fromCallable( $native_mutation_begin );
		$this->native_mutation_complete = null === $native_mutation_complete ? null : \Closure::fromCallable( $native_mutation_complete );
		$this->descriptor_admission     = null === $descriptor_admission ? null : \Closure::fromCallable( $descriptor_admission );
		$this->header_loader            = null === $header_loader ? null : \Closure::fromCallable( $header_loader );
	}

	/**
	 * @param array<string,mixed> $configuration
	 * @param array<string,mixed> $target_binding
	 * @param array<string,mixed> $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 */
	public static function from_configuration(
		array $configuration,
		array $target_binding,
		ReleaseAdapter $adapter,
		object $wpdb,
		array $archive_policy,
		?PackageIdentityValidator $validator = null,
		?SelectedRuntimeState $selected_runtime_state = null,
		bool $native_discovery_reuse = false,
		?callable $operation_guard = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null,
		?callable $descriptor_admission = null,
		?callable $header_loader = null
	): ?self {
		if ( ( null === $native_mutation_begin ) !== ( null === $native_mutation_complete ) || ( null === $operation_guard && null !== $native_mutation_begin ) ) {
			return null;
		}
		$binding_facts = self::normalize_target_binding( $target_binding );
		if ( null === $binding_facts ) {
			return null;
		}
		if (
			! self::valid_configuration( $configuration, $binding_facts, null !== $header_loader )
			|| $configuration['policy'] !== $binding_facts['update_policy']
			|| ! array_key_exists( 'theme_template', $archive_policy )
			|| ! is_string( $archive_policy['theme_template'] )
			|| ! hash_equals( $binding_facts['theme_template'], $archive_policy['theme_template'] )
		) {
			return null;
		}
		$uri = CanonicalUpdateUri::canonicalize( $configuration['update_uri'] );
		if ( ! is_string( $uri ) ) {
			return null;
		}
		$binding_hash = self::compute_binding_hash( $binding_facts );
		if ( null === $binding_hash ) {
			return null;
		}
		return new self(
			$configuration['target_type'],
			$configuration['installed_directory'],
			$configuration['installed_package_identity'],
			$uri,
			$configuration['policy'],
			$configuration['headers'],
			$binding_facts,
			$binding_hash,
			$adapter,
			$wpdb,
			$archive_policy,
			$validator ?? new PackageIdentityValidator(),
			$selected_runtime_state,
			$native_discovery_reuse,
			$operation_guard,
			$native_mutation_begin,
			$native_mutation_complete,
			$descriptor_admission,
			$header_loader
		);
	}

	/**
	 * @internal Validates and orders target binding facts.
	 * @return TargetBinding|null
	 */
	public static function normalize_target_binding( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$allowed_optional = array( 'allow_mutable_automatic_updates', 'source_identity' );
		$extra            = array_diff( array_keys( $value ), self::TARGET_BINDING_KEYS );
		if (
			array() !== array_diff( self::TARGET_BINDING_KEYS, array_keys( $value ) )
			|| array() !== array_diff( $extra, $allowed_optional )
		) {
			return null;
		}
		$allow_mutable   = array_key_exists( 'allow_mutable_automatic_updates', $value ) ? $value['allow_mutable_automatic_updates'] : false;
		$source_identity = array_key_exists( 'source_identity', $value )
			? $value['source_identity']
			: ( is_string( $value['provider_code'] ) ? 'builtin:' . $value['provider_code'] : '' );
		if (
			! is_bool( $allow_mutable )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $source_identity )
			|| ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['installed_package_identity'], 255 )
			|| ! is_int( $value['maximum_artifact_bytes'] )
			|| $value['maximum_artifact_bytes'] < 1
			|| ! is_int( $value['network_id'] )
			|| $value['network_id'] < 1
			|| ! IdentityDescriptor::is_provider_code( $value['provider_code'] )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['canonical_repository_locator'], 512 )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['stable_repository_identity'] )
			|| ! is_string( $value['canonical_update_uri'] )
			|| CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) !== $value['canonical_update_uri']
			|| ! in_array( $value['release_channel'], array( 'stable', 'prerelease' ), true )
			|| ! self::valid_theme_template( $value['target_type'], $value['theme_template'] )
			|| ! in_array( $value['update_policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['php_runtime_version'], 64 )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $value['wordpress_runtime_version'], 64 )
		) {
			return null;
		}
		$normalized = array(
			'canonical_repository_locator' => $value['canonical_repository_locator'],
			'canonical_update_uri'         => $value['canonical_update_uri'],
			'installed_package_identity'   => $value['installed_package_identity'],
			'maximum_artifact_bytes'       => $value['maximum_artifact_bytes'],
			'network_id'                   => $value['network_id'],
			'php_runtime_version'          => $value['php_runtime_version'],
			'provider_code'                => $value['provider_code'],
			'release_channel'              => $value['release_channel'],
			'stable_repository_identity'   => $value['stable_repository_identity'],
			'target_type'                  => $value['target_type'],
			'theme_template'               => $value['theme_template'],
			'update_policy'                => $value['update_policy'],
			'wordpress_runtime_version'    => $value['wordpress_runtime_version'],
		);
		if ( true === $allow_mutable || 'builtin:' . $value['provider_code'] !== $source_identity ) {
			$normalized['allow_mutable_automatic_updates'] = $allow_mutable;
			$normalized['source_identity']                 = $source_identity;
			ksort( $normalized, SORT_STRING );
		}
		return $normalized;
	}

	/**
	 * @internal Asserts a release descriptor matches the bound target facts.
	 * @param TargetBinding $binding
	 */
	public static function assert_descriptor_binding( IdentityDescriptor $descriptor, array $binding ): IdentityDescriptor {
		$facts = $descriptor->to_array();
		foreach ( self::DESCRIPTOR_PAIRS as $descriptor_key => $binding_key ) {
			if ( ! hash_equals( (string) $facts[ $descriptor_key ], (string) $binding[ $binding_key ] ) ) {
				throw new InvalidArgumentException( 'The descriptor binding is invalid.' );
			}
		}
		if ( null !== $facts['artifact_size'] && $facts['artifact_size'] > $binding['maximum_artifact_bytes'] ) {
			throw new InvalidArgumentException( 'The descriptor exceeds the target artifact limit.' );
		}
		return $descriptor;
	}

	/** @param TargetBinding $facts */
	private static function compute_binding_hash( array $facts ): ?string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			return hash( 'sha256', json_encode( $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		} catch ( \JsonException ) {
			return null;
		}
	}

	private static function valid_theme_template( string $target_type, mixed $value ): bool {
		return is_string( $value )
			&& (
				( 'plugin' === $target_type && '' === $value )
				|| (
					'theme' === $target_type
					&& ( '' === $value || PackageDirectory::is_valid_name( $value ) )
				)
			);
	}

	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$host = parse_url( $this->update_uri, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return;
		}

		$prefix        = 'plugin' === $this->target_type ? 'update_plugins_' : 'update_themes_';
		$canonical_key = strtolower( $host );
		add_filter( $prefix . $canonical_key, array( $this, 'filter_update' ), 10, 4 );
		$this->register_raw_host_hook();
		add_filter( 'plugin' === $this->target_type ? 'plugins_update_check_locales' : 'themes_update_check_locales', array( $this, 'prepare_update_check_routing' ), 10, 1 );
		$transient = $this->transient_name();
		add_filter( 'site_transient_' . $transient, array( $this, 'filter_cached_update' ), 10, 1 );
		add_filter( 'pre_set_site_transient_' . $transient, array( $this, 'filter_store_update' ), PHP_INT_MAX, 1 );
		if ( 'plugin' === $this->target_type ) {
			add_filter( 'plugins_api', array( $this, 'filter_plugin_information' ), 10, 3 );
		}
		add_filter( 'ran_wp_release_updater_check_releases_v1', array( $this, 'filter_check_releases' ), 10, 3 );
		add_filter( 'ran_wp_release_updater_refresh_target_v1', array( $this, 'filter_refresh_target' ), 10, 3 );
		add_filter( 'ran_wp_release_updater_offer_release_v1', array( $this, 'filter_offer_release' ), 10, 6 );
		add_filter( 'ran_wp_release_updater_install_exact_release_v1', array( $this, 'filter_install_exact_release' ), 10, 8 );
		add_filter( 'plugin' === $this->target_type ? 'auto_update_plugin' : 'auto_update_theme', array( $this, 'filter_auto_update' ), 10, 2 );
		add_filter( 'upgrader_package_options', array( $this, 'capture_package_options' ), PHP_INT_MAX, 1 );
		add_filter( 'upgrader_pre_download', array( $this, 'filter_pre_download' ), PHP_INT_MAX, 4 );
		add_filter( 'upgrader_pre_install', array( $this, 'filter_pre_install' ), 1, 2 );
		add_filter( 'pre_unzip_file', array( $this, 'filter_pre_unzip_file' ), PHP_INT_MAX, 5 );
		add_filter( 'upgrader_source_selection', array( $this, 'filter_source_selection' ), PHP_INT_MAX, 4 );
		add_filter( 'upgrader_install_package_result', array( $this, 'capture_install_package_result' ), PHP_INT_MAX, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'observe_completion' ), 10, 2 );
		add_action( 'automatic_updates_complete', array( $this, 'observe_automatic_results' ), 10, 1 );
		$this->registered = true;
	}

	/** Ensures lazy headers and any mixed-case raw-host update filter are ready before Core dispatches host-specific update hooks. */
	public function prepare_update_check_routing( mixed $locales ): mixed {
		if ( $this->live() ) {
			$this->ensure_headers_loaded();
		}
		return $locales;
	}

	private function register_raw_host_hook( ?string $raw_update_uri = null ): void {
		$candidate_uri = $raw_update_uri ?? ( is_array( $this->headers ) ? $this->headers['UpdateURI'] : null );
		if ( ! is_string( $candidate_uri ) || '' === $candidate_uri ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$canonical_host = parse_url( $this->update_uri, PHP_URL_HOST );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$raw_host = parse_url( $candidate_uri, PHP_URL_HOST );
		if ( ! is_string( $canonical_host ) || '' === $canonical_host || ! is_string( $raw_host ) || '' === $raw_host ) {
			return;
		}
		$canonical_key = strtolower( $canonical_host );
		if ( $raw_host !== $canonical_key && 0 === strcasecmp( $raw_host, $canonical_key ) ) {
			$prefix = 'plugin' === $this->target_type ? 'update_plugins_' : 'update_themes_';
			$hook   = $prefix . $raw_host;
			if ( ! isset( $this->registered_raw_host_hooks[ $hook ] ) ) {
				add_filter( $hook, array( $this, 'filter_update' ), 10, 4 );
				$this->registered_raw_host_hooks[ $hook ] = true;
			}
		}
	}

	public function filter_cached_update( mixed $transient ): mixed {
		if ( null !== $this->authorized_offer && $this->live() ) {
			// Supply the authorised release so WordPress's native upgrader finds it in this request.
			if ( ! is_object( $transient ) ) {
				$this->displaced_ordinary_offer = null;
				$view                           = (object) array( 'response' => array() );
			} else {
				$view = self::is_cloneable_object( $transient ) ? clone $transient : $transient;
				if ( ! isset( $view->response ) && ( $view instanceof \stdClass || property_exists( $view, 'response' ) ) ) {
					$view->response = array();
				}
			}
			if ( is_array( $view->response ?? null ) ) {
				$existing         = $view->response[ $this->installed_identity ] ?? null;
				$existing_package = $this->entry_package( $existing );
				if ( null === $existing ) {
					$this->displaced_ordinary_offer = null;
				} elseif (
					! $this->is_authorized_package( $existing_package )
					&& ! ( is_string( $existing_package ) && str_starts_with( $existing_package, self::EXACT_TOKEN_PREFIX ) )
				) {
					$this->displaced_ordinary_offer = array(
						'entry'   => is_object( $existing ) && self::is_cloneable_object( $existing ) ? clone $existing : $existing,
						'checked' => is_array( $view->checked ?? null ) && is_string( $view->checked[ $this->installed_identity ] ?? null ) ? $view->checked[ $this->installed_identity ] : null,
					);
				}
				$response_map                              = $view->response;
				$response_map[ $this->installed_identity ] = 'plugin' === $this->target_type ? (object) $this->authorized_offer : $this->authorized_offer;
				self::set_transient_property( $view, 'response', $response_map );
				return $view;
			}
		}
		if ( ! is_object( $transient ) || ! is_array( $transient->response ?? null ) || ! array_key_exists( $this->installed_identity, $transient->response ) ) {
			return $this->project_metadata_offer( $transient );
		}
		if ( $this->policy_blocked() ) {
			unset( $transient->response[ $this->installed_identity ] );
			return $transient;
		}
		if ( null === $this->descriptor_admission ) {
			return $transient;
		}
		if ( ! $this->ensure_headers_loaded() ) {
			unset( $transient->response[ $this->installed_identity ] );
			return $transient;
		}
		$descriptor = $this->cached_descriptor( $transient );
		if ( ! $descriptor instanceof IdentityDescriptor || ! $this->live() || ! $this->descriptor_admitted( $descriptor ) || ! $this->newer_than_installed( $descriptor ) ) {
			unset( $transient->response[ $this->installed_identity ] );
		}
		return $transient;
	}

	/** Keep metadata advisories out of the native cache and request-authorised releases out of storage. */
	public function filter_store_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$entry = $this->cached_entry( $transient );
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update       = $transient->no_update[ $this->installed_identity ] ?? null;
			$no_update_token = $this->entry_package( $no_update );
			if ( is_string( $no_update_token ) && str_starts_with( $no_update_token, self::METADATA_TOKEN_PREFIX ) ) {
				// Core's version comparison can place an eligible prerelease advisory in no_update.
				$no_update_map = $transient->no_update;
				unset( $no_update_map[ $this->installed_identity ] );
				self::set_transient_property( $transient, 'no_update', $no_update_map );
				if ( null === $entry ) {
					$this->displaced_ordinary_offer = null;
					return $this->store_metadata_offer( $transient, $no_update, $no_update_token );
				}
			}
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			$this->displaced_ordinary_offer = null;
			$this->prune_stale_metadata_offer( $transient );
			return $transient;
		}
		$package = $this->entry_package( $entry );
		if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'response', $response_map );
			$this->displaced_ordinary_offer = null;
			return $this->store_metadata_offer( $transient, $entry, $package );
		}
		$is_exact      = is_string( $package ) && str_starts_with( $package, self::EXACT_TOKEN_PREFIX );
		$is_authorized = ! $is_exact && $this->is_authorized_package( $package );
		if ( $is_exact || $is_authorized ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'response', $response_map );
			if ( is_array( $transient->checked ?? null ) ) {
				$checked_map = $transient->checked;
				unset( $checked_map[ $this->installed_identity ] );
				self::set_transient_property( $transient, 'checked', $checked_map );
			}
			if ( $is_authorized ) {
				if ( null !== $this->displaced_ordinary_offer ) {
					$restored_entry   = $this->displaced_ordinary_offer['entry'];
					$restored_entry   = is_object( $restored_entry ) && self::is_cloneable_object( $restored_entry ) ? clone $restored_entry : $restored_entry;
					$restored_checked = $this->displaced_ordinary_offer['checked'];
					$restored_package = $this->entry_package( $restored_entry );
					if ( null !== $restored_checked ) {
						$checked_map                              = is_array( $transient->checked ?? null ) ? $transient->checked : array();
						$checked_map[ $this->installed_identity ] = $restored_checked;
						self::set_transient_property( $transient, 'checked', $checked_map );
					}
					if ( is_string( $restored_package ) && str_starts_with( $restored_package, self::METADATA_TOKEN_PREFIX ) ) {
						return $this->store_metadata_offer( $transient, $restored_entry, $restored_package );
					}
					$response_map[ $this->installed_identity ] = $restored_entry;
					self::set_transient_property( $transient, 'response', $response_map );
				}
				$this->prune_stale_metadata_offer( $transient );
				return $transient;
			}
		}
		$this->displaced_ordinary_offer = null;
		if ( null !== $entry ) {
			$this->forget_metadata_offer( $transient );
		} else {
			$this->prune_stale_metadata_offer( $transient );
		}
		return $transient;
	}

	private function is_authorized_package( mixed $package ): bool {
		if ( ! is_string( $package ) || ! str_starts_with( $package, self::LEGACY_TOKEN_PREFIX ) || array() === $this->authorized_fingerprints ) {
			return false;
		}
		$descriptor = $this->parse_token( $package );
		return null !== $descriptor && isset( $this->authorized_fingerprints[ $descriptor->fingerprint_value() ] );
	}

	/** Drop an unprojected metadata advisory when it is no longer valid for this target. */
	private function prune_stale_metadata_offer( object $transient ): void {
		if (
			self::supports_metadata_cache( $transient )
			&& is_array( $transient->{self::METADATA_CACHE} ?? null )
			&& array_key_exists( $this->installed_identity, $transient->{self::METADATA_CACHE} )
			&& null === $this->valid_metadata_offer( $transient->{self::METADATA_CACHE}[ $this->installed_identity ] )
		) {
			$this->forget_metadata_offer( $transient );
		}
	}

	/** @return array{offer:object|array<string,mixed>,checked:string}|null */
	private function valid_metadata_offer( mixed $cached ): ?array {
		if ( ! is_array( $cached ) || ! is_string( $cached['checked'] ?? null ) || ! $this->live() || $this->policy_blocked() ) {
			return null;
		}
		$entry   = $cached['offer'] ?? null;
		$package = $this->entry_package( $entry );
		if (
			( 'plugin' === $this->target_type ? ! is_object( $entry ) || ! self::is_cloneable_object( $entry ) : ! is_array( $entry ) )
			|| ! is_string( $package )
			|| ! str_starts_with( $package, self::METADATA_TOKEN_PREFIX )
			|| ! $this->ensure_headers_loaded()
		) {
			return null;
		}
		$descriptor = $this->parse_token( $package );
		if (
			null === $descriptor
			|| $this->installed_version() !== $cached['checked']
			|| ! $this->newer_than_installed( $descriptor )
			|| ! $this->descriptor_admitted( $descriptor )
			|| ! $this->live()
		) {
			return null;
		}
		return array(
			'offer'   => $entry,
			'checked' => $cached['checked'],
		);
	}

	private function forget_metadata_offer( object $transient ): void {
		$property = self::METADATA_CACHE;
		if ( self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null ) ) {
			$advisories = $transient->$property;
			unset( $advisories[ $this->installed_identity ] );
			self::set_transient_property( $transient, self::METADATA_CACHE, $advisories );
		}
	}

	private function cached_descriptor( mixed $transient ): ?IdentityDescriptor {
		$package = $this->cached_package( $transient );
		return is_string( $package ) ? $this->parse_token( $package ) : null;
	}

	private function cached_package( mixed $transient ): mixed {
		return $this->entry_package( $this->cached_entry( $transient ) );
	}

	private function cached_entry( mixed $transient ): mixed {
		return is_object( $transient ) && is_array( $transient->response ?? null ) ? ( $transient->response[ $this->installed_identity ] ?? null ) : null;
	}

	private function entry_package( mixed $entry ): mixed {
		return is_object( $entry ) ? ( $entry->package ?? null ) : ( is_array( $entry ) ? ( $entry['package'] ?? null ) : null );
	}

	private function store_metadata_offer( object $transient, mixed $entry, string $package ): object {
		$checked = is_array( $transient->checked ?? null ) ? ( $transient->checked[ $this->installed_identity ] ?? null ) : null;
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map = $transient->checked;
			unset( $checked_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'checked', $checked_map );
		}
		// Cold plugin checks on the WordPress floor can omit checked entirely.
		$checked    = is_string( $checked ) ? $checked : $this->installed_version();
		$descriptor = $this->parse_token( $package );
		$property   = self::METADATA_CACHE;
		if (
			self::supports_metadata_cache( $transient )
			&& ( ! is_object( $entry ) || self::is_cloneable_object( $entry ) )
			&& '' !== $checked
			&& null !== $descriptor
			&& $this->live()
			&& ! $this->policy_blocked()
		) {
			$advisories                              = $transient->$property ?? null;
			$advisories                              = is_array( $advisories ) ? $advisories : array();
			$advisories[ $this->installed_identity ] = array(
				'offer'   => $entry,
				'checked' => $checked,
			);
			self::set_transient_property( $transient, self::METADATA_CACHE, $advisories );
		} else {
			$this->forget_metadata_offer( $transient );
		}
		return $transient;
	}

	private function project_metadata_offer( mixed $transient ): mixed {
		$property = self::METADATA_CACHE;
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) || ! $this->direct_filesystem() ) {
			return $transient;
		}
		if ( ! self::is_cloneable_object( $transient ) ) {
			return $transient;
		}
		$cached = $this->valid_metadata_offer( $transient->{$property}[ $this->installed_identity ] ?? null );
		if ( null === $cached ) {
			return $transient;
		}
		$offer = $cached['offer'];
		if ( is_object( $offer ) && ! self::is_cloneable_object( $offer ) ) {
			return $transient;
		}
		// Leave the raw cache untouched. A later save can repack this view or drop a removed offer.
		$view                                     = clone $transient;
		$response                                 = is_array( $view->response ?? null ) ? $view->response : array();
		$checked_map                              = is_array( $view->checked ?? null ) ? $view->checked : array();
		$response[ $this->installed_identity ]    = is_object( $offer ) ? clone $offer : $offer;
		$checked_map[ $this->installed_identity ] = $cached['checked'];
		self::set_transient_property( $view, 'response', $response );
		self::set_transient_property( $view, 'checked', $checked_map );
		$advisories = is_array( $view->$property ?? null ) ? $view->$property : array();
		unset( $advisories[ $this->installed_identity ] );
		if ( array() === $advisories ) {
			unset( $view->$property );
		} else {
			self::set_transient_property( $view, self::METADATA_CACHE, $advisories );
		}
		return $view;
	}

	/** Checks whether a transient or cached offer object can be cloned safely without throwing Error. */
	private static function is_cloneable_object( object $value ): bool {
		return $value instanceof \stdClass || ( new \ReflectionObject( $value ) )->isCloneable();
	}

	/** Writes a WordPress update-transient property on stdClass or custom magic/dynamic transient objects. */
	private static function set_transient_property( object $transient, string $property, mixed $value ): void {
		$transient->$property = $value;
	}

	/** Accepts stdClass and custom WordPress transient objects that support dynamic or magic properties. */
	private static function supports_metadata_cache( object $transient ): bool {
		if ( $transient instanceof \stdClass || property_exists( $transient, self::METADATA_CACHE ) ) {
			return true;
		}
		if (
			method_exists( $transient, '__get' )
			&& method_exists( $transient, '__set' )
			&& method_exists( $transient, '__isset' )
			&& method_exists( $transient, '__unset' )
		) {
			return true;
		}
		return array() !== ( new \ReflectionObject( $transient ) )->getAttributes( \AllowDynamicProperties::class );
	}

	/**
	 * @param array<string,mixed>|false $update
	 * @param array<string,mixed> $package_data
	 * @param list<string> $locales
	 */
	public function filter_update( mixed $update, array $package_data, string $package_identity, array $locales ): mixed {
		unset( $locales );
		if ( ! hash_equals( $this->installed_identity, $package_identity ) ) {
			return $update;
		}
		if ( null !== $this->exact_install ) {
			return false;
		}
		if ( ! $this->live() ) {
			return null === $this->operation_guard ? $update : false;
		}
		$check_id         = null;
		$reason           = 'unexpected_failure';
		$newest_rejection = null;
		$check_fault      = null;
		$result           = $this->checked_update( $update, $package_data, $reason, $check_id, $newest_rejection, $check_fault );
		if ( ! $this->live() ) {
			$this->status = self::empty_status();
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return null === $this->operation_guard ? $result : false;
		}
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		return null !== $this->operation_guard && ! $this->live() ? false : $result;
	}

	/**
	 * @param array<string,mixed>    $package_data
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 * @param-out CheckFault|null    $check_fault
	 */
	private function checked_update( mixed $update, array $package_data, string &$reason, ?string &$check_id, ?array &$newest_rejection = null, ?array &$check_fault = null ): mixed {
		$installed    = is_string( $package_data['Version'] ?? null ) ? $package_data['Version'] : '';
		$runtime_uri  = is_string( $package_data['UpdateURI'] ?? null ) ? $package_data['UpdateURI'] : '';
		$evict_cached = false;
		$found        = $this->discover_offer( $installed, $runtime_uri, $reason, $check_id, false, $evict_cached, $newest_rejection, $check_fault );
		if ( null === $found ) {
			return match ( true ) {
				'policy_disabled' === $reason, 'policy_forced_off' === $reason,
				'candidate_admission_rejected' === $this->status['candidate_validation_code'] => false,
				default => $update,
			};
		}
		$this->status['offered_version']          = $found['descriptor']->to_array()['version'];
		$this->status['offered_release_identity'] = $found['descriptor']->release_identity();
		$reason                                   = 'update_available';
		return $this->offer_entry( $found['descriptor'], $found['token'], $this->automatic_eligible( $found['descriptor'] ) );
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 * @param-out CheckFault|null    $check_fault
	 * @return array{descriptor:IdentityDescriptor,token:string}|null
	 */
	private function discover_offer( ?string $installed, ?string $runtime_uri, string &$reason, ?string &$check_id, bool $recheck_on_exhausted, bool &$evict_cached = false, ?array &$newest_rejection = null, ?array &$check_fault = null ): ?array {
		$this->begin_operation();
		$this->status     = self::empty_status();
		$newest_rejection = null;
		$check_fault      = null;
		$headers_loaded   = $this->ensure_headers_loaded();
		if ( null === $installed ) {
			$installed = $headers_loaded ? $this->installed_version() : '';
		}
		$this->status['installed_version'] = '' !== $installed ? $installed : null;
		if (
			! $headers_loaded
			|| null === ReleaseVersion::normalize_header( $installed )
			|| ( null !== $runtime_uri && ! $this->matches_runtime_uri( $runtime_uri ) )
		) {
			$header_code = ! $headers_loaded ? $this->header_failure_code : null;
			$reason      = $header_code ?? 'runtime_identity_invalid';
			$check_id    = $this->start_check_observation();
			$this->diagnose(
				null !== $header_code
					? $this->native_failure_code( $header_code, 'runtime_package_identity_invalid' )
					: 'runtime_package_identity_invalid',
				null
			);
			return null;
		}
		if ( $this->policy_blocked() ) {
			$reason   = 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off';
			$check_id = $this->start_check_observation();
			return null;
		}
		if ( ! $this->direct_filesystem() ) {
			$reason   = 'filesystem_unsupported';
			$check_id = $this->start_check_observation();
			return null;
		}
		$this->status['last_check'] = time();
		$search_exhausted           = false;
		$descriptor                 = $this->discover(
			$installed,
			$reason,
			function () use ( &$check_id ): void {
				$check_id = $this->start_check_observation();
			},
			$search_exhausted,
			$newest_rejection,
			$check_fault
		);
		if ( ! $descriptor instanceof IdentityDescriptor && $recheck_on_exhausted && $search_exhausted ) {
			$descriptor = $this->recheck_cached_offer_on_exhausted_search( $installed, $reason, $evict_cached, $newest_rejection, $check_fault );
		}
		if ( ! $descriptor instanceof IdentityDescriptor ) {
			return null;
		}
		if ( ! $this->manual_eligible( $descriptor ) ) {
			$reason = 'candidate_not_eligible';
			return null;
		}
		$token = $this->token( $descriptor );
		if ( null === $token ) {
			$reason = 'offer_token_unavailable';
			return null;
		}
		return array(
			'descriptor' => $descriptor,
			'token'      => $token,
		);
	}

	/**
	 * @param array<string,string> $headers Archive headers from explicit inspection, if available.
	 * @return array<string,mixed>
	 */
	private function offer_entry( IdentityDescriptor $descriptor, string $token, bool $autoupdate, array $headers = array() ): array {
		return array(
			'id'                                  => $this->update_uri,
			'slug'                                => $this->information_slug(),
			'url'                                 => $this->update_uri,
			'package'                             => $token,
			'requires'                            => $headers['RequiresWP'] ?? '',
			'requires_php'                        => $headers['RequiresPHP'] ?? '',
			'version'                             => $descriptor->to_array()['version'],
			'autoupdate'                          => $autoupdate,
			'ran_wp_release_updater_binding_hash' => $this->binding_hash,
			'plugin' === $this->target_type ? 'plugin' : 'theme' => $this->installed_identity,
		);
	}

	/**
	 * Host-requested authorisation of one exact release for this request: the same version as installed or newer,
	 * or older only when $older_intended is exactly true, which the host passes after the operator confirmed it.
	 *
	 * The release is freshly inspected, bound and verified against the archive. Until a download
	 * attempt consumes it, reads of the update check supply its offer; saves of the update check never keep it.
	 * Another target's request, or a runtime that is not live, is returned unchanged.
	 *
	 * @return mixed Unchanged $result, or the offer report array for this target.
	 */
	public function filter_offer_release( mixed $result, mixed $target_type, mixed $installed_identity, mixed $release_identity, mixed $tag, mixed $older_intended = false ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		if ( null !== $this->exact_install ) {
			return $this->offer_report( 'runtime_busy' );
		}
		$this->authorized_offer = null;
		if ( ! $this->live() ) {
			return $result;
		}
		$previous = $this->status;
		try {
			return $this->authorize_release( is_string( $release_identity ) ? $release_identity : '', is_string( $tag ) ? $tag : '', true === $older_intended );
		} finally {
			// Authorising is not a check: native status stays as the last native check left it.
			$this->status = $previous;
		}
	}

	/** @return array{status:string,code:string,version:string|null,relationship:string|null} */
	private function authorize_release( string $release_identity, string $tag, bool $older_intended ): array {
		if ( $this->policy_blocked() ) {
			return $this->offer_report( 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' );
		}
		if ( $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->offer_report( 'runtime_busy' );
		}
		$this->begin_operation();
		if ( ! $this->direct_filesystem() ) {
			return $this->offer_report( 'filesystem_unsupported' );
		}
		if ( ! $this->ensure_headers_loaded() ) {
			return $this->offer_report( $this->header_failure_code ?? 'runtime_package_identity_invalid' );
		}
		try {
			$descriptor = $this->adapter->inspect( $release_identity, $tag );
			self::assert_descriptor_binding( $descriptor, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			return $this->offer_report( 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable' );
		} catch ( \Throwable ) {
			return $this->offer_report( 'release_unavailable' );
		}
		$version      = $descriptor->to_array()['version'];
		$relationship = ReleaseVersion::relationship( $version, $this->installed_version() );
		$older        = ReleaseVersion::RELATIONSHIP_OLDER === $relationship;
		if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship || ( $older && ! $older_intended ) ) {
			return $this->offer_report( $older ? 'release_older' : 'invalid_release', $version, $relationship );
		}
		if ( ! $this->manual_eligible( $descriptor ) ) {
			return $this->offer_report( 'candidate_not_eligible', $version, $relationship );
		}
		$candidate = array(
			'release_identity' => $release_identity,
			'tag'              => $tag,
			'version'          => $version,
		);
		$reason    = '';
		if ( true !== $this->admit_candidate( $descriptor, $candidate, $reason ) ) {
			return $this->offer_report( $this->status['candidate_validation_code'] ?? $reason, $version, $relationship );
		}
		$failure = $this->verify_selected_archive( $descriptor );
		if ( null !== $failure ) {
			return $this->offer_report( $failure, $version, $relationship );
		}
		$token = $this->token( $descriptor, self::LEGACY_TOKEN_PREFIX );
		if ( null === $token || ! $this->live() ) {
			return $this->offer_report( null === $token ? 'offer_token_unavailable' : 'runtime_liveness_lost', $version, $relationship );
		}
		// WordPress adds new_version when it saves a check; a supplied offer is never saved, so it carries its own.
		$this->authorized_offer       = $this->offer_entry( $descriptor, $token, false, $this->candidate_headers_for( $descriptor ) ) + array( 'new_version' => $version );
		$this->authorized_fingerprint = $descriptor->fingerprint_value();
		$this->authorized_fingerprints[ $this->authorized_fingerprint ] = true;
		return $this->offer_report( 'release_authorized', $version, $relationship );
	}

	/** @return array{status:string,code:string,version:string|null,relationship:string|null} */
	private function offer_report( string $code, ?string $version = null, ?string $relationship = null ): array {
		return array(
			'status'       => 'release_authorized' === $code ? 'authorized' : 'refused',
			'code'         => $code,
			'version'      => $version,
			'relationship' => $relationship,
		);
	}

	/** Requires the host's confirmed inspection and installed header on every exact-install call. */
	public function filter_install_exact_release( mixed $result, mixed $target_type, mixed $installed_identity, mixed $release_identity, mixed $tag, mixed $expected_version, mixed $older_intended = false, mixed $confirmation = null ): mixed {
		if ( null !== $result || $target_type !== $this->target_type || $installed_identity !== $this->installed_identity || ! $this->live() ) {
			return $result;
		}
		if (
			! is_array( $confirmation )
			|| ! is_string( $confirmation['artifact_identity'] ?? null )
			|| '' === $confirmation['artifact_identity']
			|| ! is_string( $confirmation['artifact_sha256'] ?? null )
			|| '' === $confirmation['artifact_sha256']
			|| ! is_string( $confirmation['installed_version'] ?? null )
			|| '' === $confirmation['installed_version']
		) {
			return $this->exact_report( 'confirmation_changed' );
		}
		/** @var array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmed */
		$confirmed = array(
			'artifact_identity' => $confirmation['artifact_identity'],
			'artifact_sha256'   => $confirmation['artifact_sha256'],
			'installed_version' => $confirmation['installed_version'],
		);
		if ( $this->policy_blocked() ) {
			return $this->exact_report( 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' );
		}
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() || doing_action( 'shutdown' ) ) {
			return $this->exact_report( 'runtime_busy' );
		}
		if ( ! is_string( $release_identity ) || '' === $release_identity || ! is_string( $tag ) || '' === $tag || ! is_string( $expected_version ) || null === ReleaseVersion::normalize( $expected_version ) ) {
			return $this->exact_report( 'invalid_release' );
		}
		if ( ! $this->direct_filesystem() ) {
			return $this->exact_report( 'filesystem_unsupported' );
		}
		if ( $this->working_copy_blocked() ) {
			return $this->exact_report( 'target_is_working_copy' );
		}
		if ( ! $this->ensure_headers_loaded() ) {
			return $this->exact_report( $this->header_failure_code ?? 'runtime_package_identity_invalid' );
		}
		$installed = $this->bound_package_version( $this->installed_directory, true );
		if ( $installed !== $confirmed['installed_version'] ) {
			return $this->exact_report( 'confirmation_changed' );
		}
		if ( null === ReleaseVersion::normalize_header( $installed ) ) {
			return $this->exact_report( 'runtime_package_identity_invalid' );
		}
		$is_plugin = 'plugin' === $this->target_type;
		if ( $is_plugin ? ! class_exists( '\\Plugin_Upgrader' ) || ! class_exists( '\\Bulk_Plugin_Upgrader_Skin' ) : ! class_exists( '\\Theme_Upgrader' ) || ! class_exists( '\\Theme_Upgrader_Skin' ) ) {
			return $this->exact_report( 'wordpress_unavailable' );
		}

		try {
			$exact = ExactInstallInvocation::create( $this->target_type, self::EXACT_TOKEN_PREFIX . bin2hex( random_bytes( 32 ) ), $installed );
		} catch ( \Throwable ) {
			return $this->exact_report( 'wordpress_unavailable' );
		}
		$this->exact_install = $exact;
		$unwinding_observer  = false;
		try {
			$code = $this->install_exact_release( $exact, $release_identity, $tag, $expected_version, true === $older_intended, $confirmed );
		} catch ( \Throwable $error ) {
			if ( self::is_observer_error( $error ) ) {
				$unwinding_observer = true;
				throw $error;
			}
			$code = 'unexpected_failure';
		} finally {
			if ( $unwinding_observer ) {
				if ( null === $exact->finalization ) {
					$this->clear_pending( true, true, true );
				}
				$this->disarm_exact_install();
			} elseif ( ! $this->pending_install->active() ) {
				if ( $exact->lease_claimed && null === $exact->finalization ) {
					$this->clear_pending( true, false, false );
				}
				$this->disarm_exact_install();
			}
		}
		return $this->exact_report( $code, $exact );
	}

	/** @param array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmation */
	private function install_exact_release( ExactInstallInvocation $exact, string $release_identity, string $tag, string $expected_version, bool $older_intended, array $confirmation ): string {
		$this->begin_operation();
		if ( ! $this->acquire_mutation_lock( false ) ) {
			return 'binding_fence_lost';
		}
		$exact->lease_claimed = true;
		$this->schedule_finalization();
		try {
			$descriptor = $this->adapter->inspect( $release_identity, $tag );
			self::assert_descriptor_binding( $descriptor, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			return 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable';
		} catch ( \Throwable ) {
			return 'release_unavailable';
		}
		$facts             = $descriptor->to_array();
		$exact->descriptor = $descriptor;
		if ( $release_identity !== $facts['release_identity'] || $tag !== $facts['tag'] || 0 !== ReleaseVersion::compare( $expected_version, $facts['version'] ) ) {
			return 'candidate_descriptor_mismatch';
		}
		if (
			! hash_equals( $confirmation['artifact_identity'], $facts['artifact_identity'] )
			|| ( null !== $facts['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $facts['artifact_sha256'] ) )
		) {
			return 'confirmation_changed';
		}
		$relationship = ReleaseVersion::relationship( $facts['version'], $exact->installed_version );
		if ( ! $older_intended && ReleaseVersion::RELATIONSHIP_OLDER === $relationship ) {
			return 'release_older';
		}
		if ( ! $this->manual_eligible( $descriptor ) || ! $this->descriptor_admitted( $descriptor ) ) {
			return 'candidate_not_eligible';
		}
		if ( ! $this->live() || ! $this->verify_mutation_lock() ) {
			return 'binding_fence_lost';
		}
		$failure = $this->acquire_owned_archive( $descriptor, $exact->archive, $exact );
		if ( null !== $failure || null === $exact->archive ) {
			return $failure ?? 'acquisition_identity_invalid';
		}
		if ( null === $facts['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $exact->archive['sha256'] ) ) {
			$cleanup_failed          = ! $this->archive_store->remove( $exact->archive['path'], $exact->archive['directory'] );
			$exact->archive          = null;
			$exact->archive_location = null;
			if ( $cleanup_failed ) {
				$exact->artifact_cleanup_failed = true;
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			return 'confirmation_changed';
		}
		$exact->archive_identity = $exact->archive['identity'];
		if ( ! $this->live() || ! $this->descriptor_admitted( $descriptor ) || ! $this->verify_mutation_lock() ) {
			return 'binding_fence_lost';
		}

		$offer  = $this->offer_entry( $descriptor, $exact->token, false, $this->candidate_headers_for( $descriptor ) );
		$result = $this->run_exact_upgrade( $exact, $offer + array( 'new_version' => $facts['version'] ) );
		if ( null === $exact->finalization && $exact->restore_pending() ) {
			return 'backup_restore_pending';
		}
		if (
			! $exact->download_consumed
			|| ! $this->pending_install->completion_observed()
			|| ! is_array( $result )
			|| $result !== $exact->upgrader->result
			|| $result !== $this->pending_install->install_result()
		) {
			return $exact->download_failure ?? 'unverified_install_result';
		}
		try {
			$installed_verified = $this->verify_installed_package( $descriptor );
		} catch ( \Throwable ) {
			$installed_verified = false;
		}
		if ( ! $installed_verified ) {
			return 'unverified_install_result';
		}
		$exact->ready_to_commit = true;
		$this->finalize_pending_install();
		return 'update_completed';
	}

	/** @param array<string,mixed> $offer */
	private function run_exact_upgrade( ExactInstallInvocation $exact, array $offer ): mixed {
		$transient              = $this->transient_name();
		$hook                   = 'site_transient_' . $transient;
		$overlay                = function ( mixed $current ) use ( $exact, $offer ): mixed {
			if ( $exact->download_consumed || doing_action( 'shutdown' ) || ! $this->live() ) {
				return $current;
			}
			$copy             = is_object( $current ) ? get_object_vars( $current ) : array();
			$copy['response'] = is_array( $copy['response'] ?? null ) ? $copy['response'] : array();
			$copy['response'][ $this->installed_identity ] = 'plugin' === $this->target_type ? (object) $offer : $offer;
			return (object) $copy;
		};
		$this->authorized_offer = null;
		add_filter( $hook, $overlay, PHP_INT_MAX, 1 );
		try {
			return $exact->run( $this->installed_identity );
		} finally {
			remove_filter( $hook, $overlay, PHP_INT_MAX );
		}
	}

	/** @return array{status:string,code:string,version:?string,relationship:?string,finalization_pending:bool,finalization:?Finalization} */
	private function exact_report( string $code, ?ExactInstallInvocation $exact = null ): array {
		$version      = $exact?->descriptor?->to_array()['version'] ?? null;
		$finalization = $exact?->finalization;
		$pending      = null !== $exact && $exact === $this->exact_install;
		$code         = match ( true ) {
			'failed' === ( $finalization['archive_cleanup'] ?? null ) => 'cleanup_failed',
			'failed' === ( $finalization['host_completion'] ?? null ) => 'host_completion_failed',
			'failed' === ( $finalization['lease'] ?? null )            => 'lease_release_failed',
			'update_completed' === $code && 'completed' !== ( $finalization['commit'] ?? null ) => 'install_commit_failed',
			default => $code,
		};
		return array(
			'status'               => 'update_completed' === $code ? 'installed' : ( $pending ? 'pending' : ( $exact?->wordpress_started ? 'failed' : 'refused' ) ),
			'code'                 => $code,
			'version'              => $version,
			'relationship'         => null === $version || null === $exact ? null : ReleaseVersion::relationship( $version, $exact->installed_version ),
			'finalization_pending' => $pending,
			'finalization'         => $finalization,
		);
	}

	private function disarm_exact_install(): void {
		if ( $this->exact_install?->lease_claimed && $this->shutdown_scheduled ) {
			remove_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX );
			$this->shutdown_scheduled = false;
		}
		$this->exact_install = null;
	}

	/**
	 * Host-requested release check that reports facts and never offers a release.
	 *
	 * Unlike filter_update(), `disabled` still discovers here. Nothing is written to
	 * the WordPress update transient, no offer token is built and no install state is
	 * touched. `forced-off` is blocked before any filesystem, lease or network work.
	 * Another target's request, or a runtime that is not live, is returned unchanged.
	 *
	 * @return mixed Unchanged $result, or the check report array for this target.
	 */
	public function filter_check_releases( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		$previous   = $this->status;
		$descriptor = $this->descriptor;
		$snapshot   = $this->discovery_snapshot;
		if ( ! $this->live() ) {
			return $result;
		}
		try {
			return $this->read_only_check();
		} finally {
			// The check leaves native status, descriptor and reusable discovery as the last native check left them.
			$this->status = $previous;
			if ( $this->live() ) {
				$this->descriptor         = $descriptor;
				$this->discovery_snapshot = $snapshot;
			} else {
				// A displaced runtime keeps no discovery state, exactly as a native call that finds it displaced.
				$this->descriptor                         = null;
				$this->status['offered_release_identity'] = null;
				$this->status['offered_version']          = null;
			}
		}
	}

	/** @return array{status:string,reason:string,policy:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version?:string|null,candidate_validation_code:string|null,offered:bool} */
	private function read_only_check(): array {
		$reason           = 'unexpected_failure';
		$check_id         = null;
		$newest_rejection = null;
		$check_fault      = null;
		$this->status     = self::empty_status();
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->check_report( 'runtime_busy' );
		}
		$headers_loaded                    = $this->ensure_headers_loaded();
		$installed                         = $headers_loaded ? $this->installed_version() : '';
		$this->status['installed_version'] = '' !== $installed ? $installed : null;
		if ( ! $headers_loaded || null === ReleaseVersion::normalize_header( $installed ) ) {
			$reason   = ! $headers_loaded && null !== $this->header_failure_code ? $this->header_failure_code : 'runtime_identity_invalid';
			$check_id = $this->start_check_observation();
		} elseif ( 'forced-off' === $this->policy ) {
			$reason   = 'policy_forced_off';
			$check_id = $this->start_check_observation();
		} else {
			$this->begin_operation();
			if ( ! $this->direct_filesystem() ) {
				$reason   = 'filesystem_unsupported';
				$check_id = $this->start_check_observation();
			} else {
				$this->status['last_check'] = time();
				// Always discover afresh: a native snapshot must not answer, so every check is observed.
				$this->discovery_snapshot = null;
				$search_exhausted         = false;
				$descriptor               = $this->discover(
					$installed,
					$reason,
					function () use ( &$check_id ): void {
						$check_id = $this->start_check_observation();
					},
					$search_exhausted,
					$newest_rejection,
					$check_fault
				);
				if ( $descriptor instanceof IdentityDescriptor ) {
					$reason = $this->manual_eligible( $descriptor ) ? 'newer_release_observed' : 'candidate_not_eligible';
				}
			}
		}
		if ( ! $this->live() ) {
			$this->status = self::empty_status();
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost' );
		}
		$report = $this->check_report( $reason, null, false, $newest_rejection );
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->live() ) {
			$this->status = self::empty_status();
			return $this->check_report( 'runtime_liveness_lost' );
		}
		return $report;
	}

	/**
	 * Host-requested single-target release check that updates only this target's cached offer.
	 *
	 * Unlike refresh() plus a full WordPress check, this never clears the whole site transient
	 * or queries other targets. Eligible updates upsert only this target's key, definitive
	 * up-to-date or rejected checks evict only this target while restoring checked[$id], and
	 * failed or skipped checks leave the site transient untouched.
	 *
	 * @return mixed Unchanged $result, or the refresh report array for this target.
	 */
	public function filter_refresh_target( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) || ! $this->live() ) {
			return $result;
		}
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->check_report( 'runtime_busy', false, true );
		}
		return $this->refresh_single_target();
	}

	/** @return array{status:string,reason:string,policy:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version?:string|null,candidate_validation_code:string|null,offered:bool} */
	private function refresh_single_target(): array {
		$this->authorized_offer         = null;
		$this->authorized_fingerprint   = null;
		$this->authorized_fingerprints  = array();
		$this->displaced_ordinary_offer = null;
		$this->candidate_headers        = array();
		$this->preserved_incoming_error = null;
		$this->diagnostics              = array();
		$this->descriptor               = null;
		if ( null !== $this->header_loader ) {
			$this->headers             = null;
			$this->header_failure_code = null;
		}
		$this->clear_discovery_snapshot();
		$reason           = 'unexpected_failure';
		$check_id         = null;
		$offered          = false;
		$evict_cached     = false;
		$newest_rejection = null;
		$check_fault      = null;
		$found            = $this->discover_offer( null, null, $reason, $check_id, true, $evict_cached, $newest_rejection, $check_fault );
		if ( null !== $found && $this->live() ) {
			if ( $this->upsert_target_offer( $found['descriptor'], $found['token'], $this->status['installed_version'] ?? '' ) ) {
				$offered                                  = true;
				$this->status['offered_version']          = $found['descriptor']->to_array()['version'];
				$this->status['offered_release_identity'] = $found['descriptor']->release_identity();
				$reason                                   = 'update_available';
			} else {
				$reason = 'unexpected_failure';
			}
		} elseif ( $this->live() && ( $evict_cached || in_array( $reason, array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ), true ) ) ) {
			$this->evict_target_offer( $this->status['installed_version'] ?? '' );
		}
		if ( ! $this->live() ) {
			$this->descriptor = null;
			$this->status     = self::empty_status();
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost', false );
		}
		$report = $this->check_report( $reason, $offered, false, $newest_rejection );
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->live() ) {
			$this->descriptor = null;
			$this->status     = self::empty_status();
			return $this->check_report( 'runtime_liveness_lost', false );
		}
		return $report;
	}

	private function transient_name(): string {
		return 'plugin' === $this->target_type ? 'update_plugins' : 'update_themes';
	}

	private function upsert_target_offer( IdentityDescriptor $descriptor, string $token, string $installed ): bool {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return false;
		}
		$name      = $this->transient_name();
		$transient = get_site_transient( $name );
		if ( ! is_object( $transient ) ) {
			$transient = (object) array(
				'response'  => array(),
				'no_update' => array(),
			);
		} elseif ( ! isset( $transient->response ) && ( $transient instanceof \stdClass || property_exists( $transient, 'response' ) ) ) {
			$transient->response = array();
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			return false;
		}
		$offer = $this->offer_entry( $descriptor, $token, $this->automatic_eligible( $descriptor ) ) + array( 'new_version' => $descriptor->to_array()['version'] );
		if ( is_array( $transient->no_update ?? null ) ) {
			unset( $transient->no_update[ $this->installed_identity ] );
		}
		$transient->response[ $this->installed_identity ] = 'plugin' === $this->target_type ? (object) $offer : $offer;
		if ( is_array( $transient->checked ?? null ) ) {
			$transient->checked[ $this->installed_identity ] = $installed;
		}
		set_site_transient( $name, $transient );
		return true;
	}

	private function evict_target_offer( string $installed ): void {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = $this->transient_name();
		$transient = get_site_transient( $name );
		if ( ! is_object( $transient ) ) {
			return;
		}
		if ( is_array( $transient->response ?? null ) ) {
			unset( $transient->response[ $this->installed_identity ] );
		}
		if ( is_array( $transient->no_update ?? null ) ) {
			unset( $transient->no_update[ $this->installed_identity ] );
		}
		$this->forget_metadata_offer( $transient );
		if ( is_array( $transient->checked ?? null ) ) {
			$transient->checked[ $this->installed_identity ] = $installed;
		}
		set_site_transient( $name, $transient );
	}

	private function cached_offer_descriptor(): ?IdentityDescriptor {
		$transient = function_exists( 'get_site_transient' ) ? get_site_transient( $this->transient_name() ) : false;
		return is_object( $transient ) ? $this->cached_descriptor( $transient ) : null;
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 * @param-out CheckFault|null    $check_fault
	 */
	private function recheck_cached_offer_on_exhausted_search( string $installed, string &$reason, bool &$evict_cached = false, ?array &$newest_rejection = null, ?array &$check_fault = null ): ?IdentityDescriptor {
		$cached = $this->cached_offer_descriptor();
		if ( ! $cached instanceof IdentityDescriptor ) {
			return null;
		}
		$facts        = $cached->to_array();
		$relationship = ReleaseVersion::relationship( $facts['version'], $installed );
		if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
			$evict_cached                              = true;
			$this->status['candidate_validation_code'] = ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : 'candidate_not_newer';
			if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship ) {
				$reason = 'candidate_invalid';
			}
			return null;
		}
		$previous                          = array( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] );
		$this->status['candidate_tag']     = $facts['tag'];
		$this->status['candidate_version'] = $facts['version'];
		$this->status['relationship']      = $relationship;
		try {
			$fresh = $this->adapter->inspect( $cached->release_identity(), $facts['tag'] );
			self::assert_descriptor_binding( $fresh, $this->target_binding );
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof ReleaseFailure && self::can_reject_candidate( $failure ) && 'release_unavailable' === $failure->release_code ) {
				list( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] ) = $previous;
				$evict_cached = true;
				return null;
			}
			if ( $failure instanceof ReleaseFailure && self::can_reject_candidate( $failure ) ) {
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				self::record_candidate_rejection( $newest_rejection, $facts['version'], 'candidate_inspection_failed', $failure );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} elseif ( $failure instanceof InvalidArgumentException ) {
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				self::record_candidate_rejection( $newest_rejection, $facts['version'], 'candidate_inspection_failed' );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} else {
				$preserved                                 = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$this->status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$reason                                    = $preserved ?? 'candidate_inspection_failed';
				$check_fault                               = self::check_fault_from_throwable( $failure );
			}
			return null;
		}
		$candidate = array(
			'release_identity' => $facts['release_identity'],
			'tag'              => $facts['tag'],
			'version'          => $facts['version'],
		);
		$admitted  = $this->admit_candidate( $fresh, $candidate, $reason );
		if ( true !== $admitted ) {
			if ( false === $admitted ) {
				self::record_candidate_rejection( $newest_rejection, $facts['version'], 'candidate_admission_rejected' );
				$check_fault = null;
			}
			return null;
		}
		$newest_rejection                          = null;
		$check_fault                               = null;
		$this->status['candidate_validation_code'] = null;
		$this->descriptor                          = $fresh;
		return $this->live() ? $fresh : null;
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @return array{status:string,reason:string,policy:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version?:string|null,candidate_validation_code:string|null,offered:bool}
	 */
	private function check_report( string $reason, ?bool $offered = null, bool $clear_facts = false, ?array $newest_rejection = null ): array {
		$saved = $this->status;
		if ( $clear_facts ) {
			$this->status = self::empty_status();
		}
		$payload      = $this->check_facts( $reason, $clear_facts ? null : $newest_rejection );
		$this->status = $saved;
		$report       = array(
			'status'            => $payload['status'],
			'reason'            => $payload['reason'],
			'policy'            => $this->policy,
			'relationship'      => $payload['relationship'],
			'installed_version' => $payload['installed_version'],
			'candidate_version' => $payload['candidate_version'],
		);
		if ( null !== $offered ) {
			$report['offered_version'] = $payload['offered_version'];
		}
		$report['candidate_validation_code'] = $payload['candidate_validation_code'];
		$report['offered']                   = $offered ?? false;
		return $report;
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @return array{status:string,reason:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version:string|null,candidate_validation_code:string|null}
	 */
	private function check_facts( string $reason, ?array $newest_rejection = null ): array {
		$payload = array(
			'status' => 'failed',
			'reason' => $reason,
		);
		if ( in_array( $reason, array( 'update_available', 'newer_release_observed', 'no_candidates', 'no_newer_candidate' ), true ) ) {
			$payload['status'] = 'succeeded';
		} elseif ( in_array( $reason, array( 'candidate_rejected', 'candidate_not_eligible' ), true ) ) {
			$payload['status'] = 'rejected';
		} elseif ( in_array( $reason, array( 'policy_disabled', 'policy_forced_off', 'discovery_not_admitted', 'not_modified' ), true ) ) {
			$payload['status'] = 'skipped';
		}
		foreach ( array( 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code' ) as $key ) {
			$value           = $this->status[ $key ];
			$payload[ $key ] = is_string( $value ) && strlen( $value ) <= 64 ? $value : null;
		}
		if ( 'rejected' === $payload['status'] && null !== $newest_rejection ) {
			$payload['candidate_version']         = strlen( $newest_rejection['version'] ) <= 64 ? $newest_rejection['version'] : null;
			$payload['candidate_validation_code'] = strlen( $newest_rejection['validation_code'] ) <= 64 ? $newest_rejection['validation_code'] : null;
		}
		foreach ( array( 'installed_version', 'candidate_version', 'offered_version' ) as $key ) {
			if ( is_string( $payload[ $key ] ) && null === ReleaseVersion::normalize_header( $payload[ $key ] ) ) {
				$payload[ $key ] = null;
			}
		}
		if ( is_string( $payload['candidate_validation_code'] ) && ! RequestProtocolValidator::is_candidate_validation_code( $payload['candidate_validation_code'] ) ) {
			$payload['candidate_validation_code'] = null;
		}
		return $payload;
	}

	private function start_check_observation(): ?string {
		$facts = $this->target_binding;
		if ( ! function_exists( 'do_action' ) || ! function_exists( 'get_current_blog_id' ) ) {
			return null;
		}
		foreach ( array(
			'provider_code'              => 32,
			'stable_repository_identity' => 191,
			'installed_package_identity' => 255,
		) as $key => $limit ) {
			if ( strlen( $facts[ $key ] ) > $limit ) {
				return null;
			}
		}
		try {
			$blog_id = get_current_blog_id();
			if ( $blog_id < 1 ) {
				return null;
			}
			$check_id = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable ) {
			return null;
		}
		$previous_status = $this->status;
		try {
			self::observe_check(
				'started',
				array(
					'check_id'            => $check_id,
					'network_id'          => $facts['network_id'],
					'blog_id'             => $blog_id,
					'target_type'         => $this->target_type,
					'installed_identity'  => $this->installed_identity,
					'provider_code'       => $facts['provider_code'],
					'repository_identity' => $facts['stable_repository_identity'],
					'channel'             => $facts['release_channel'],
					'binding_hash'        => $this->binding_hash,
				)
			);
		} finally {
			$this->status = $previous_status;
		}
		return $check_id;
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	private function complete_check_observation( ?string $check_id, string $reason, ?array $newest_rejection = null, ?array $check_fault = null ): void {
		if ( null === $check_id ) {
			return;
		}
		$facts      = $this->check_facts( $reason, $newest_rejection );
		$rejections = 'rejected' === $facts['status'] && null !== $newest_rejection ? $newest_rejection['reasons'] : array();
		$fault      = ( 'failed' === $facts['status'] || 'not_modified' === $facts['reason'] ) ? $check_fault : null;
		$payload    = array(
			'check_id'                  => $check_id,
			'status'                    => $facts['status'],
			'reason'                    => null !== $fault ? $fault['code'] : $facts['reason'],
			'relationship'              => $facts['relationship'],
			'installed_version'         => $facts['installed_version'],
			'candidate_version'         => $facts['candidate_version'],
			'offered_version'           => $facts['offered_version'],
			'candidate_validation_code' => $facts['candidate_validation_code'],
			'rejections'                => $rejections,
			'fault'                     => $fault,
		);
		self::observe_check( 'completed', $payload );
	}

	/**
	 * @param 'started'|'completed' $stage
	 * @param array<string,mixed>   $payload
	 */
	private static function observe_check( string $stage, array $payload ): void {
		try {
			do_action( 'ran_wp_release_updater_check_' . $stage . '_v1', $payload );
		} catch ( \Throwable $error ) {
			self::mark_observer_error( $error );
			throw $error;
		}
	}

	public function filter_plugin_information( mixed $result, string $action, mixed $arguments ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $arguments ) || $this->information_slug() !== ( $arguments->slug ?? null ) || null !== $this->exact_install || $this->policy_blocked() || ! $this->live() ) {
			return $result;
		}
		$previous_status     = $this->status;
		$previous_descriptor = $this->descriptor;
		try {
			$this->begin_operation();
			if ( ! $this->direct_filesystem() || ! $this->ensure_headers_loaded() ) {
				return $result;
			}
			$descriptor = $this->discover( $this->installed_version() );
			if ( ! $descriptor instanceof IdentityDescriptor || ! $this->manual_eligible( $descriptor ) ) {
				return $result;
			}
			$facts               = $descriptor->to_array();
			$headers             = $this->loaded_headers();
			$info                = new \stdClass();
			$info->name          = $headers['Name'];
			$info->slug          = $this->information_slug();
			$info->version       = $facts['version'];
			$info->author        = $headers['Author'];
			$info->homepage      = $headers['PluginURI'];
			$info->requires      = '';
			$info->requires_php  = '';
			$info->download_link = $this->token( $descriptor ) ?? '';
			$info->external      = true;
			$info->sections      = array(
				'description' => $headers['Description'],
				'changelog'   => '',
			);
			return $this->live() ? $info : false;
		} finally {
			// Modal rendering is read-only: native check status stays as the last native check left it.
			$this->status = $previous_status;
			if ( $this->live() ) {
				$this->descriptor = $previous_descriptor;
			} else {
				$this->descriptor                         = null;
				$this->status['offered_release_identity'] = null;
				$this->status['offered_version']          = null;
			}
		}
	}

	public function filter_auto_update( ?bool $update, mixed $item ): ?bool {
		if ( ! is_object( $item ) || ! $this->matches_item_identity( $item ) ) {
			return $update;
		}
		if ( null !== $this->exact_install ) {
			return false;
		}
		if ( ! $this->live() ) {
			return null === $this->operation_guard ? $update : false;
		}
		$this->begin_operation();
		if ( ! $this->ensure_headers_loaded() ) {
			return false;
		}
		$descriptor = $this->parse_token( is_string( $item->package ?? null ) ? $item->package : '' );
		return $this->direct_filesystem() && $descriptor instanceof IdentityDescriptor && $this->descriptor_admitted( $descriptor ) && $this->newer_than_installed( $descriptor ) && $this->automatic_eligible( $descriptor ) && $this->live();
	}

	public function capture_package_options( mixed $options ): mixed {
		if ( ! $this->live() ) {
			return $options;
		}
		$extra    = is_array( $options ) && is_array( $options['hook_extra'] ?? null )
			? $options['hook_extra']
			: null;
		$is_multi = is_array( $options ) && true === ( $options['is_multi'] ?? false );
		if ( $is_multi && is_array( $extra ) && is_string( $extra[ $this->target_type ] ?? null ) ) {
			$this->settle_unobserved_bulk_unpack_failure();
		}
		if ( is_array( $extra ) && $this->matches_operation( $extra ) ) {
			$this->begin_operation();
			$this->queued_multi_run = $is_multi;
		}
		return $options;
	}
	/** @param array<string,mixed> $hook_extra */
	public function filter_pre_download( mixed $reply, string $package, mixed $upgrader, array $hook_extra ): mixed {
		if ( ! $this->matches_target_identity( $hook_extra ) ) {
			return $reply;
		}
		$this->preserved_incoming_error = null;
		if ( null !== $this->exact_install ) {
			return $this->exact_pre_download( $this->exact_install, $reply, $package, $upgrader, $hook_extra );
		}
		if ( str_starts_with( $package, self::EXACT_TOKEN_PREFIX ) ) {
			return $this->failure( 'unverified_pre_download', false, 'exact_token_unexpected' );
		}
		// Every download attempt for this target consumes the authorisation; a later attempt needs a new one.
		$held                   = null === $this->authorized_offer ? null : $this->authorized_fingerprint;
		$this->authorized_offer = null;
		if ( $this->policy_blocked() ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( 'policy_blocked', false, 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' );
		}
		if ( $this->native_beginning || null !== $this->native_owner || ! $this->live() ) {
			$fail_closed = null !== $this->operation_guard
				|| $this->native_beginning
				|| null !== $this->native_owner
				|| ( false === $reply && str_starts_with( $package, 'ran-wp-release-updater:' ) );
			return $fail_closed ? ( $reply instanceof \WP_Error ? $reply : $this->failure( 'runtime_liveness_lost', false ) ) : $reply;
		}
		$this->clear_discovery_snapshot();
		if ( ! $this->matches_operation( $hook_extra ) ) {
			return false !== $reply && ! $reply instanceof \WP_Error ? $this->failure( 'unverified_pre_download_result', false ) : $reply;
		}
		$queued_multi_run       = $this->queued_multi_run;
		$this->queued_multi_run = false;
		if ( false !== $reply && ! $reply instanceof \WP_Error ) {
			return $this->failure( 'unverified_pre_download_result', false );
		}
		$this->clear_pending();
		$working_copy = $this->working_copy_blocked();
		if ( ! $this->ensure_headers_loaded() ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : ( $this->header_failure_code ?? 'unverified_pre_download' ), false );
		}
		$token      = $this->parse_token( $package );
		$authorized = $token instanceof IdentityDescriptor && null !== $held && hash_equals( $held, $token->fingerprint_value() );
		$pre_reason = match ( true ) {
			! $this->direct_filesystem() => 'filesystem_unsupported',
			! $token instanceof IdentityDescriptor => 'download_token_invalid',
			! $this->descriptor_admitted( $token ) => 'descriptor_admission_rejected',
			! $this->download_version_admitted( $token, $authorized ) => 'download_version_not_admitted',
			! $this->manual_eligible( $token ) => 'candidate_not_eligible',
			default => null,
		};
		if ( null !== $pre_reason || ! $token instanceof IdentityDescriptor ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : 'unverified_pre_download', false, $working_copy ? 'target_is_working_copy' : $pre_reason );
		}
		if ( ! $this->acquire_mutation_lock( $queued_multi_run ) ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( 'binding_fence_lost', false );
		}
		$this->start_native_attempt( $token );
		if ( $reply instanceof \WP_Error ) {
			$this->observe_wordpress_error( $reply );
			$this->clear_pending();
			return $reply;
		}
		if ( $working_copy ) {
			return $this->fail_pending( 'target_is_working_copy' );
		}
		$refresh_reason = null;
		$refresh_detail = null;
		$refresh_fault  = null;
		$fresh          = $this->refresh_download_binding( $token, $authorized, $refresh_reason, $refresh_detail, $refresh_fault );
		if ( is_string( $fresh ) ) {
			return $this->fail_pending( $fresh, false, $refresh_reason, $refresh_detail, fault: $refresh_fault );
		}
		$owned          = null;
		$acquire_reason = null;
		$acquire_detail = null;
		$acquire_fault  = null;
		try {
			$failure = $this->acquire_owned_archive( $fresh, $owned, null, $acquire_reason, $acquire_detail, $acquire_fault );
		} catch ( \Throwable $error ) {
			if ( is_array( $owned ) ) {
				$this->archive_store->remove( $owned['path'], $owned['directory'] );
			}
			$this->clear_pending( true, true, self::is_observer_error( $error ) );
			throw $error;
		}
		if ( null !== $failure || null === $owned ) {
			if ( is_array( $owned ) && ! $this->archive_store->remove( $owned['path'], $owned['directory'] ) ) {
				try {
					$this->report_cleanup_failure( 'cleanup_failed' );
				} catch ( \Throwable $error ) {
					$this->clear_pending( true, false, true );
					throw $error;
				}
			}
			return $this->fail_pending( $failure ?? 'acquisition_identity_invalid', false, $acquire_reason, $acquire_detail, fault: $acquire_fault );
		}
		$identity = $owned['identity'];
		if ( ! $this->verify_mutation_lock() || ! $this->live() ) {
			if ( ! $this->archive_store->remove( $owned['path'], $owned['directory'] ) ) {
				try {
					$this->report_cleanup_failure( 'cleanup_failed' );
				} catch ( \Throwable $error ) {
					$this->clear_pending( true, false, true );
					throw $error;
				}
			}
			return $this->fail_pending( 'binding_fence_lost' );
		}
		try {
			if ( ! $this->archive_store->same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] ) ) {
				throw new InvalidArgumentException( 'The owned archive identity changed.' );
			}
			$proof = $this->validator->consume_receipt_proof( $owned['proof'], $fresh, $owned['sha256'], $owned['size'] );
		} catch ( \Throwable ) {
			if ( ! $this->archive_store->remove( $owned['path'], $owned['directory'] ) ) {
				try {
					$this->report_cleanup_failure( 'cleanup_failed' );
				} catch ( \Throwable $error ) {
					$this->clear_pending( true, false, true );
					throw $error;
				}
			}
			return $this->fail_pending( 'acquisition_identity_invalid' );
		}
		$this->pending_install->begin( $owned['path'], $owned['directory'], $identity, $proof, multi_run: $queued_multi_run );
		$this->schedule_finalization();
		return $owned['path'];
	}

	/** @param array<string,mixed> $hook_extra */
	private function exact_pre_download( ExactInstallInvocation $exact, mixed $reply, string $package, mixed $upgrader, array $hook_extra ): mixed {
		if ( $exact->upgrader !== $upgrader || $exact->download_consumed ) {
			return $this->failure( 'unverified_pre_download', false );
		}
		$exact->download_consumed = true;
		$token                    = $exact->descriptor;
		$owned                    = $exact->archive;
		$identity                 = $exact->archive_identity;
		if ( null === $token || null === $owned || null === $identity || ! hash_equals( $exact->token, $package ) || ! $this->matches_operation( $hook_extra ) ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		$this->start_native_attempt( $token );
		if ( $reply instanceof \WP_Error ) {
			$this->observe_wordpress_error( $reply );
			return $reply;
		}
		if ( false !== $reply || ! $this->direct_filesystem() ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		if ( $this->working_copy_blocked() ) {
			return $this->exact_download_failure( $exact, 'target_is_working_copy' );
		}
		if ( ! $this->live() || ! $this->verify_mutation_lock() ) {
			return $this->exact_download_failure( $exact, 'binding_fence_lost' );
		}
		$refresh_reason = null;
		$refresh_detail = null;
		$refresh_fault  = null;
		$fresh          = $this->refresh_download_binding( $token, true, $refresh_reason, $refresh_detail, $refresh_fault );
		if ( is_string( $fresh ) ) {
			return $this->exact_download_failure( $exact, $fresh, $refresh_reason, $refresh_detail, $refresh_fault );
		}
		if ( $this->bound_package_version( $this->installed_directory, true ) !== $exact->installed_version ) {
			return $this->exact_download_failure( $exact, 'confirmation_changed' );
		}
		if ( ! $this->verify_mutation_lock() || ! $this->live() ) {
			return $this->exact_download_failure( $exact, 'binding_fence_lost' );
		}
		if ( ! $this->archive_store->same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] ) ) {
			return $this->exact_download_failure( $exact, 'acquisition_identity_invalid' );
		}
		try {
			$proof = $this->validator->consume_receipt_proof( $owned['proof'], $fresh, $owned['sha256'], $owned['size'] );
		} catch ( \Throwable ) {
			return $this->exact_download_failure( $exact, 'acquisition_identity_invalid' );
		}
		$this->pending_install->begin( $owned['path'], $owned['directory'], $identity, $proof, multi_run: $upgrader instanceof \Plugin_Upgrader );
		$exact->archive          = null;
		$exact->archive_location = null;
		$exact->archive_identity = null;
		$this->queued_multi_run  = false;
		return $owned['path'];
	}

	/** @param CheckFault|null $fault */
	private function exact_download_failure( ExactInstallInvocation $exact, string $code, ?string $reason = null, ?string $detail = null, ?array $fault = null ): mixed {
		$exact->download_failure = $code;
		return $this->failure( $code, true, $reason, $detail, fault: $fault );
	}

	private function start_native_attempt( IdentityDescriptor $descriptor ): void {
		$this->attempt_descriptor = $descriptor;
		$this->attempt_outcome    = array(
			'outcome'        => 'uncertain',
			'source'         => 'release_updater',
			'wordpress_code' => null,
		);
	}

	/**
	 * @param CheckFault|null $fault
	 * @param-out CheckFault|null $fault
	 */
	private function refresh_download_binding( IdentityDescriptor $token, bool $authorized, ?string &$reason = null, ?string &$detail = null, ?array &$fault = null ): IdentityDescriptor|string {
		$reason = null;
		$detail = null;
		$fault  = null;
		try {
			$fresh = $this->adapter->inspect( $token->release_identity(), $token->to_array()['tag'] );
			self::assert_descriptor_binding( $fresh, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			$fault = self::check_fault_from_throwable( $failure );
			if ( null !== $failure->rejection_reason ) {
				$reason = $failure->rejection_reason;
				$detail = $failure->rejection_detail;
			} else {
				$reason = $fault['reason'];
				$detail = $fault['detail'];
			}
			if ( ! $authorized && self::can_reject_candidate( $failure ) ) {
				return 'release_changed';
			}
			return 'acquisition_failed';
		} catch ( \Throwable ) {
			$reason = 'operation_failed';
			return 'acquisition_failed';
		}
		if ( $this->attempt_descriptor !== $token || ! $this->verify_mutation_lock() ) {
			$reason = 'binding_fence_lost';
			return 'binding_fence_lost';
		}
		if ( ! $this->live() ) {
			$reason = 'runtime_liveness_lost';
			return 'unverified_pre_download';
		}
		if ( ! $this->descriptor_admitted( $fresh ) ) {
			$reason = 'descriptor_admission_rejected';
			return 'unverified_pre_download';
		}
		if ( ! $this->download_version_admitted( $fresh, $authorized ) ) {
			$reason = 'download_version_not_admitted';
			return 'unverified_pre_download';
		}
		if ( ! hash_equals( $token->fingerprint_value(), $fresh->fingerprint_value() ) ) {
			$reason = 'release_changed';
			return 'release_changed';
		}
		$this->descriptor = $fresh;
		return $fresh;
	}

	/**
	 * @param OwnedCopy|null $owned
	 * @param CheckFault|null $fault
	 * @param-out CheckFault|null $fault
	 */
	private function acquire_owned_archive( IdentityDescriptor $descriptor, ?array &$owned, ?ExactInstallInvocation $exact = null, ?string &$failure_reason = null, ?string &$failure_detail = null, ?array &$fault = null ): ?string {
		$artifact            = null;
		$failure_reason      = null;
		$failure_detail      = null;
		$fault               = null;
		$on_allocate         = null === $exact ? null : static function ( string $path, string $directory ) use ( $exact ): void {
			$exact->archive_location = array(
				'path'      => $path,
				'directory' => $directory,
			);
		};
		$failure             = 'acquisition_identity_invalid';
		$acquisition_failure = 'acquisition_failed';
		$cleanup_reported    = false;
		$inspected           = false;
		try {
			$artifact        = $this->adapter->acquire( $descriptor );
			$observed_sha256 = $artifact->sha256();
			$observed_size   = $artifact->size();
			$artifact->inspect(
				function ( string $path ) use ( $descriptor, &$owned, $on_allocate, &$failure, &$failure_reason, $observed_sha256, $observed_size ): void {
					$owned = $this->validated_copy( $path, $descriptor, $on_allocate, $failure, $failure_reason, $observed_sha256, $observed_size );
				}
			);
			$inspected = true;
		} catch ( \Throwable $error ) {
			if ( self::is_observer_error( $error ) ) {
				if ( null !== $artifact ) {
					$this->discard_artifact( $artifact );
				}
				throw $error;
			}
			if ( $error instanceof ReleaseFailure && 'failed' === $error->cleanup_status ) {
				if ( null !== $exact ) {
					$exact->artifact_cleanup_failed = true;
				}
				if ( null !== $artifact ) {
					$this->discard_artifact( $artifact );
					$artifact = null;
				}
				$this->report_cleanup_failure( 'cleanup_failed' );
				$cleanup_reported = true;
			}
			if ( $error instanceof ReleaseFailure ) {
				$fault = self::check_fault_from_throwable( $error );
				if ( in_array( $error->rejection_reason, array( 'download_digest_mismatch', 'download_size_mismatch' ), true ) ) {
					$acquisition_failure = $error->rejection_reason;
					$failure_reason      = $error->rejection_reason;
					$failure_detail      = $error->rejection_detail;
				} elseif ( null !== $error->rejection_reason ) {
					$failure_reason = $error->rejection_reason;
					$failure_detail = $error->rejection_detail;
				} else {
					$failure_reason = $fault['reason'];
					$failure_detail = $fault['detail'];
				}
			}
		}
		if ( null !== $artifact && ! $this->discard_artifact( $artifact ) ) {
			if ( ! $inspected && null !== $exact ) {
				$exact->artifact_cleanup_failed = true;
			}
			if ( ! $cleanup_reported ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
		}
		return $inspected ? ( null === $owned ? $failure : null ) : $acquisition_failure;
	}

	private function discard_artifact( TemporaryArtifact $artifact ): bool {
		try {
			return $artifact->discard() || $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @param list<string> $needed_dirs */
	public function filter_pre_unzip_file( mixed $pre, string $file, string $destination, array $needed_dirs, float $required_space ): mixed {
		unset( $destination, $needed_dirs, $required_space );
		if ( ! $this->pending_install->active() || ! is_string( $this->pending_install->archive() ) || ! hash_equals( $this->pending_install->archive(), $file ) ) {
			return $pre;
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$descriptor = $this->descriptor;
		$proof      = $this->pending_install->archive_proof();
		if (
			! $this->direct_filesystem()
			|| ! $this->verify_mutation_lock()
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $descriptor )
			|| ! is_array( $this->pending_install->archive_identity() )
			|| ! is_array( $proof )
			|| ! $this->archive_store->verify_digest_and_stat( $file, $descriptor, $this->pending_install->archive_identity(), $proof['sha256'], $proof['size'] )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
		) {
			return $this->fail_pending( 'archive_changed_before_extraction' );
		}
		if ( ! $this->live() || ! $this->pending_install->admit_extraction() ) {
			return $this->fail_pending( 'archive_changed_before_extraction' );
		}
		return $pre;
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_source_selection( mixed $source, string $remote_source, mixed $upgrader, array $hook_extra ): mixed {
		unset( $remote_source );
		if ( ! $this->matches_operation( $hook_extra ) ) {
			return $source;
		}
		$this->observe_wordpress_error( $source );
		if ( $source instanceof \WP_Error ) {
			$this->clear_pending();
			$this->preserved_incoming_error = $source;
			return $source;
		}
		if ( ! $this->live() ) {
			if ( null === $this->operation_guard && ! $this->pending_install->active() ) {
				return $source;
			}
			return $this->fail_pending( 'runtime_liveness_lost' );
		}

		$descriptor = $this->descriptor;
		if (
			! $this->direct_filesystem()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock()
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $descriptor )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
			|| ! is_string( $source )
			|| ! $this->matches_staged_metadata( $source, $descriptor->to_array()['version'] )
		) {
			return $this->fail_pending( 'staged_package_identity_invalid' );
		}
		if ( ! $this->live() || ! $this->descriptor_admitted( $descriptor ) ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		if ( $this->working_copy_blocked() ) {
			return $this->fail_pending( 'target_is_working_copy' );
		}
		if ( ! $this->pending_install->verify_staging() ) {
			return $this->fail_pending( 'staged_package_identity_invalid' );
		}
		$had_native_owner = null !== $this->native_owner;
		if ( ! $this->begin_native_mutation() ) {
			return $this->fail_pending( 'runtime_liveness_lost', ! $had_native_owner && ( null !== $this->native_owner || null !== $this->exact_install ) );
		}
		$exact = $this->exact_install;
		if ( null !== $exact && $this->bound_package_version( $this->installed_directory, true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed', true );
		}
		if ( $this->working_copy_blocked() ) {
			if ( null !== $exact ) {
				$exact->download_failure = 'target_is_working_copy';
			}
			$this->diagnose( 'target_is_working_copy', null, true );
			$this->clear_pending( true, true );
			return $this->failure( 'target_is_working_copy' );
		}
		$this->admit_theme_error_bridge( $upgrader, $hook_extra );
		return $source;
	}
	/** @param array<string,mixed> $hook_extra */
	public function filter_pre_install( mixed $response, array $hook_extra ): mixed {
		if ( ! $this->matches_operation( $hook_extra ) ) {
			return $response;
		}
		$this->observe_wordpress_error( $response );
		if ( $response instanceof \WP_Error ) {
			$this->clear_pending();
			$this->preserved_incoming_error = $response;
			return $response;
		}
		if ( ! $this->live() ) {
			if ( null === $this->operation_guard && ! $this->pending_install->active() ) {
				return $response;
			}
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		if ( $this->working_copy_blocked() ) {
			return $this->fail_pending( 'target_is_working_copy' );
		}
		$descriptor = $this->descriptor;
		if (
			! $this->direct_filesystem()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock()
			|| ! $descriptor instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $descriptor )
			|| ! $this->pending_install->matches_descriptor( $descriptor )
		) {
			return $this->fail_pending( 'unverified_pre_install' );
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$exact = $this->exact_install;
		if ( null !== $exact && $this->bound_package_version( $this->installed_directory, true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed' );
		}
		return $response;
	}
	/** @param array<string,mixed> $hook_extra */
	public function capture_install_package_result( mixed $result, array $hook_extra ): mixed {
		if ( ! $this->matches_operation( $hook_extra ) || null !== $this->exact_install?->finalization ) {
			return $result;
		}
		if ( null !== $this->preserved_incoming_error ) {
			$preserved                      = $this->preserved_incoming_error;
			$this->preserved_incoming_error = null;
			if ( $result === $preserved ) {
				$this->clear_pending();
				return $result;
			}
		}
		$this->observe_wordpress_error( $result );
		if ( $result instanceof \WP_Error && self::is_owned_wp_error( $result ) ) {
			$this->clear_pending();
			return $result;
		}
		if ( null === $this->native_owner && ! $this->live() ) {
			if ( ! $this->pending_install->active() ) {
				return $result;
			}
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		if ( null !== $this->native_owner && ( $result instanceof \WP_Error || false === $result ) ) {
			$this->pending_install->capture_install_result( $result );
		}
		if ( ! $this->pending_install->active() || $result instanceof \WP_Error || false === $result ) {
			if ( $result instanceof \WP_Error ) {
				$wordpress_code = RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() );
				try {
					$outgoing = $this->failure(
						'unverified_install_result',
						true,
						null !== $wordpress_code ? 'core_install_error' : 'unverified_install_result',
						$wordpress_code,
						wordpress_code: $wordpress_code
					);
				} catch ( \Throwable $error ) {
					$this->clear_pending( true, true, self::is_observer_error( $error ) );
					throw $error;
				}
				$upgrader = $this->theme_error_upgrader;
				if ( $outgoing instanceof \WP_Error && $upgrader instanceof \Theme_Upgrader && $this->can_bridge_theme_error( $result ) ) {
					$this->theme_error_original = $result;
					$this->theme_error_outgoing = $outgoing;
					add_action( 'upgrader_process_complete', array( $this, 'restore_theme_error_result' ), PHP_INT_MIN, 2 );
					$upgrader->result = array();
					return $outgoing;
				}
				$this->clear_pending();
				return $outgoing;
			}
			return $this->fail_pending( 'unverified_install_result', false, 'install_result_missing' );
		}
		if ( ! $this->pending_install->capture_install_result( $result ) ) {
			return $this->fail_pending( 'unverified_install_result' );
		}
		if ( $this->pending_install->multi_run() && $this->lock_owned && $this->lock_multi_run && null !== $this->lock_token ) {
			$this->updater_lock->mark_multi_run_settled( $this->lock_token );
		}
		return $result;
	}

	/** @param array<string,mixed> $hook_extra */
	public function restore_theme_error_result( mixed $upgrader, array $hook_extra ): void {
		if ( ! $upgrader instanceof \Theme_Upgrader || $upgrader !== $this->theme_error_upgrader || ! $this->matches_completion( $hook_extra ) ) {
			return;
		}
		if (
			$this->theme_error_original instanceof \WP_Error
			&& $this->theme_error_outgoing instanceof \WP_Error
			&& $this->matches_theme_skin( $upgrader )
			&& array() === $upgrader->result
			&& $upgrader->skin->result === $this->theme_error_outgoing
		) {
			$upgrader->result = $this->theme_error_original;
		}
		$this->disarm_theme_error_bridge();
	}
	/** @param array<string,mixed> $hook_extra */
	public function observe_completion( mixed $upgrader, array $hook_extra ): void {
		if ( null !== $this->exact_install ) {
			$field = 'plugin' === $this->target_type ? 'plugins' : 'themes';
			if ( $this->exact_install->upgrader !== $upgrader || array( $this->installed_identity ) !== ( $hook_extra[ $field ] ?? array( $hook_extra[ $this->target_type ] ?? null ) ) ) {
				return;
			}
		}
		if ( ( null !== $this->native_owner || $this->live() ) && $this->matches_completion( $hook_extra ) ) {
			$this->clear_discovery_snapshot();
			if ( true === ( $hook_extra['bulk'] ?? false ) && $this->settle_unobserved_bulk_unpack_failure() ) {
				return;
			}
			$this->pending_install->observe_completion();
		}
	}

	/** Settles a standalone bulk item whose unpack failed before installation started so later bulk targets proceed. */
	private function settle_unobserved_bulk_unpack_failure(): bool {
		if (
			! $this->lock_multi_run
			|| ! $this->pending_install->active()
			|| $this->pending_install->staging_verified()
			|| $this->pending_install->install_result_captured()
		) {
			return false;
		}
		$this->fail_pending( 'outcome_uncertain' );
		return true;
	}
	/** @param array<string,mixed> $results */
	public function observe_automatic_results( array $results ): void {
		if ( null !== $this->attempt_outcome && is_array( $this->pending_install->install_result() ) && ( null !== $this->native_owner || $this->live() ) ) {
			$field   = 'plugin' === $this->target_type ? 'plugin' : 'theme';
			$entries = $results[ $this->target_type ] ?? array();
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( is_object( $entry ) && is_object( $entry->item ?? null ) && ( $entry->item->$field ?? null ) === $this->installed_identity ) {
					$this->observe_wordpress_error( $entry->result ?? null );
				}
			}
		}
		if (
			null === $this->exact_install
			&& null === $this->native_mutation_begin
			&& ! $this->lock_owned
			&& null !== $this->lock_token
			&& $this->shutdown_scheduled
			&& $this->pending_install->active()
		) {
			$this->finalize_pending_install();
		}
	}
	private function observe_wordpress_error( mixed $result ): void {
		if ( null === $this->attempt_outcome || ! $result instanceof \WP_Error ) {
			return;
		}
		if ( self::is_owned_wp_error( $result ) ) {
			return;
		}
		$this->attempt_outcome = array(
			'outcome'        => 'unverified_install_result',
			'source'         => 'wordpress',
			'wordpress_code' => RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() ),
		);
	}

	private static function is_owned_wp_error( \WP_Error $error ): bool {
		$code   = (string) $error->get_error_code();
		$prefix = 'ran_wp_release_updater_';
		if ( ! str_starts_with( $code, $prefix ) ) {
			return false;
		}
		$suffix = substr( $code, strlen( $prefix ) );
		return 'confirmation_changed' === $suffix || RequestProtocolValidator::is_native_failure_code( $suffix );
	}
	/** Finalization is deliberately after Core rollback and backup cleanup. */
	public function finalize_pending_install(): void {
		$this->preserved_incoming_error = null;
		$exact                          = $this->exact_install;
		$shutdown                       = null !== $exact && doing_action( 'shutdown' );
		if ( ! $this->shutdown_scheduled || ( null !== $exact && ! $exact->ready_to_commit && ! $shutdown ) ) {
			return;
		}
		if ( $this->finalizing ) {
			if ( $shutdown ) {
				// The synchronous finalizer was interrupted. There is no second commit or host acknowledgement.
				$this->native_outcome = 'uncertain';
				$this->clear_pending();
				$this->disarm_exact_install();
			}
			return;
		}
		$this->finalizing = true;
		try {
			if ( null === $this->native_owner && ! $this->live() ) {
				if ( $this->pending_install->active() ) {
					$this->diagnose( 'runtime_liveness_lost', null, true );
				}
				return;
			}
			if ( ! $this->pending_install->active() ) {
				return;
			}
			// An interrupted exact install can still clean up, but only a proved Core return admits a commit.
			if ( null !== $exact && ! $exact->ready_to_commit ) {
				$this->diagnose( 'outcome_uncertain', null );
				return;
			}
			$descriptor = $this->descriptor;
			if ( ! $descriptor instanceof IdentityDescriptor ) {
				$this->diagnose( 'outcome_uncertain', null );
				return;
			}
			if ( ! $this->descriptor_admitted( $descriptor ) ) {
				$this->diagnose( 'descriptor_admission_rejected', null, true );
				return;
			}
			if (
				! $this->pending_install->install_result_captured()
				|| ( ! $this->pending_install->completion_observed() && ! $this->pending_install->multi_run() )
				|| ! $this->verify_installed_package( $descriptor )
			) {
				$this->diagnose( 'outcome_uncertain', null );
				return;
			}
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
			if ( 'wordpress' !== ( $this->attempt_outcome['source'] ?? null ) ) {
				$this->native_outcome           = 'verified_success';
				$this->displaced_ordinary_offer = null;
				$this->sync_installed_headers( $descriptor );
			}
		} catch ( \Throwable $error ) {
			if ( null === $exact ) {
				throw $error;
			}
			$this->diagnose( 'outcome_uncertain', null );
		} finally {
			try {
				$this->clear_pending();
			} finally {
				$this->finalizing = false;
				if ( null === $exact && $this->shutdown_scheduled ) {
					if ( function_exists( 'remove_action' ) ) {
						remove_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX );
					}
					$this->shutdown_scheduled = false;
				}
				if ( $shutdown ) {
					$this->disarm_exact_install();
				}
			}
		}
	}

	private function verify_installed_package( IdentityDescriptor $descriptor ): bool {
		$result      = $this->pending_install->install_result();
		$destination = is_array( $result ) ? ( $result['destination'] ?? null ) : null;
		if (
			! is_string( $destination )
			|| ! $this->pending_install->staging_verified()
			|| ! $this->pending_install->matches_descriptor( $descriptor )
			|| ! $this->verify_mutation_lock()
			|| ! $this->installed_destination_matches( $destination )
		) {
			return false;
		}
		return $this->matches_staged_metadata( $destination, $descriptor->to_array()['version'], true )
			&& $this->installed_destination_matches( $destination );
	}

	/** @phpstan-impure The filesystem destination may change between observations. */
	private function installed_destination_matches( string $destination ): bool {
		$destination = rtrim( $destination, '/\\' );
		$registered  = rtrim( $this->installed_directory, '/\\' );
		clearstatcache( true );
		$resolved = realpath( $destination );
		if ( false === $resolved || realpath( $registered ) !== $resolved ) {
			return false;
		}
		// Hosts register the PHP-resolved package path while Core reports it beneath the unresolved plugin or theme
		// root, so compare resolved directories and only admit a linked leaf registered in $wp_plugin_paths.
		return is_dir( $destination ) && ( ! is_link( $destination ) || null !== $this->registered_plugin_symlink_target( $destination ) );
	}

	/** @return list<string> */ public function diagnostics(): array {
		if ( array() === $this->diagnostics && null !== $this->header_failure_code ) {
			return array( $this->native_failure_code( $this->header_failure_code, 'runtime_package_identity_invalid' ) );
		}
		return $this->diagnostics;
	}
	/** @return array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null,last_native_outcome:array<string,mixed>|null} */ public function status(): array {
		$outcome = ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live()
			? $this->last_native_outcome : null;
		$status  = $this->status;
		if ( null === $status['failure_code'] && null !== $this->header_failure_code ) {
			$status['failure_code'] = $this->native_failure_code( $this->header_failure_code, 'runtime_package_identity_invalid' );
		}
		return array_merge( $status, array( 'last_native_outcome' => $outcome ) );
	}
	public function refresh(): bool {
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner ) {
			return false;
		}
		$this->authorized_offer         = null;
		$this->authorized_fingerprint   = null;
		$this->authorized_fingerprints  = array();
		$this->displaced_ordinary_offer = null;
		$this->candidate_headers        = array();
		$this->preserved_incoming_error = null;
		if ( ! $this->live() ) {
			$this->clear_pending();
			return false;
		}
		$this->diagnostics = array();
		$this->status      = self::empty_status();
		if ( null !== $this->header_loader ) {
			$this->headers             = null;
			$this->header_failure_code = null;
			if ( function_exists( 'remove_filter' ) ) {
				foreach ( array_keys( $this->registered_raw_host_hooks ) as $hook ) {
					remove_filter( $hook, array( $this, 'filter_update' ), 10 );
					unset( $this->registered_raw_host_hooks[ $hook ] );
				}
			}
		}
		$this->clear_discovery_snapshot();
		$this->queued_multi_run = false;
		$this->clear_pending();
		// WordPress caches the whole update check in this site transient and answers from it
		// for up to twelve hours, so without this the next check would never reach the provider.
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( 'plugin' === $this->target_type ? 'update_plugins' : 'update_themes' );
		}
		return true;
	}

	/** @phpstan-impure Host callbacks can change target markers between checks. */
	private function working_copy_blocked(): bool {
		return TargetWorkingCopy::is_working_copy( $this->installed_directory );
	}

	/** `disabled` and `forced-off` admit no discovery, lease, provider work or download token on any path. */
	private function policy_blocked(): bool {
		return in_array( $this->policy, array( 'disabled', 'forced-off' ), true );
	}

	/** @phpstan-impure The runtime and host authority can change during callbacks. */
	private function live(): bool {
		$live = ( ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live() ) && $this->operation_allowed();
		if ( ! $live ) {
			$this->clear_discovery_snapshot();
		}
		return $live;
	}

	/** @phpstan-impure Host authority must be read afresh. */
	private function operation_allowed(): bool {
		try {
			return null === $this->operation_guard || true === ( $this->operation_guard )();
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function begin_native_mutation(): bool {
		if ( null === $this->native_mutation_begin ) {
			return true;
		}
		if ( $this->native_beginning || null !== $this->native_owner ) {
			return false;
		}
		$this->native_beginning = true;
		$proof                  = $this->pending_install->archive_proof();
		try {
			$owner = ( $this->native_mutation_begin )( $this->target_type, $this->installed_identity );
			if ( ! is_string( $owner ) || 1 !== preg_match( '/\A[^\x00-\x20\x7f]{1,191}\z/D', $owner ) ) {
				return false;
			}
			$this->native_owner = $owner;
			return $this->live() && $this->pending_install->staging_verified() && $proof === $this->pending_install->archive_proof() && $this->verify_mutation_lock();
		} catch ( \Throwable ) {
			return false;
		} finally {
			$this->native_beginning = false;
		}
	}

	private function begin_operation(): void {
		if ( $this->selected_runtime_state instanceof SelectedRuntimeState ) {
			$this->selected_runtime_state->begin_operation( $this->target_type );
		}
	}

	/**
	 * @param array<string,mixed> $configuration
	 * @param TargetBinding       $facts
	 */
	private static function valid_configuration( array $configuration, array $facts, bool $lazy_headers = false ): bool {
		$headers  = $configuration['headers'] ?? null;
		$deferred = $lazy_headers && null === $headers;
		if (
			! self::exact_keys( $configuration, self::CONFIGURATION_KEYS )
			|| ! is_string( $configuration['installed_directory'] )
			|| ( ! $deferred && ( ! is_array( $headers ) || ! self::exact_keys( $headers, self::HEADER_KEYS ) ) )
			|| ! is_string( $configuration['update_uri'] )
			|| ! in_array( $configuration['policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true )
			|| ! self::valid_native_identity( $configuration['target_type'], $configuration['installed_package_identity'] )
		) {
			return false;
		}
		$directory = str_replace( '\\', '/', $configuration['installed_directory'] );
		if ( ! str_starts_with( $directory, '/' ) && 1 !== preg_match( '/\A[A-Za-z]:\//D', $directory ) ) {
			return false;
		}
		if ( $configuration['target_type'] !== $facts['target_type'] || ! hash_equals( $configuration['installed_package_identity'], $facts['installed_package_identity'] ) ) {
			return false;
		}
		if ( $deferred ) {
			return CanonicalUpdateUri::canonicalize_boundaries(
				array(
					'archive_preflight' => $facts['canonical_update_uri'],
					'configuration'     => $configuration['update_uri'],
					'offer'             => $facts['canonical_update_uri'],
					'staged_package'    => $facts['canonical_update_uri'],
				)
			) === $facts['canonical_update_uri'];
		}
		if ( ! is_array( $headers ) ) {
			return false;
		}
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) || strlen( $header ) > 8192 ) {
				return false;
			}
		}
		if ( null === ReleaseVersion::normalize_header( $headers['Version'] ) ) {
			return false;
		}
		return CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $facts['canonical_update_uri'],
				'configuration'     => $configuration['update_uri'],
				'offer'             => $headers['UpdateURI'],
				'staged_package'    => $facts['canonical_update_uri'],
			)
		) === $facts['canonical_update_uri'];
	}

	private function ensure_headers_loaded(): bool {
		if ( is_array( $this->headers ) ) {
			return true;
		}
		if ( null !== $this->header_failure_code ) {
			return false;
		}
		if ( null === $this->header_loader ) {
			$this->header_failure_code = 'installed_header_invalid';
			return false;
		}
		try {
			$result = ( $this->header_loader )();
		} catch ( \Throwable ) {
			$this->header_failure_code = 'installed_header_invalid';
			return false;
		}
		$code    = is_string( $result['code'] ?? null ) ? $result['code'] : 'installed_header_invalid';
		$headers = $result['headers'] ?? null;
		$raw_uri = is_string( $result['raw_update_uri'] ?? null ) && '' !== $result['raw_update_uri']
			? $result['raw_update_uri']
			: ( is_array( $headers ) && is_string( $headers['UpdateURI'] ?? null ) && '' !== $headers['UpdateURI'] ? $headers['UpdateURI'] : null );
		if ( 'installed_header_verified' !== $code || ! is_array( $headers ) ) {
			return $this->fail_header_load( $code, $raw_uri );
		}
		$template = $headers['Template'] ?? '';
		if ( ! self::valid_theme_template( $this->target_type, $template ) ) {
			return $this->fail_header_load( 'installed_header_invalid', $raw_uri );
		}
		$normalized_headers = array(
			'Author'      => is_string( $headers['Author'] ?? null ) ? $headers['Author'] : '',
			'Description' => is_string( $headers['Description'] ?? null ) ? $headers['Description'] : '',
			'Name'        => is_string( $headers['Name'] ?? null ) ? $headers['Name'] : '',
			'PluginURI'   => is_string( $headers['PluginURI'] ?? null ) && '' !== $headers['PluginURI']
				? $headers['PluginURI']
				: ( is_string( $headers['PackageURI'] ?? null ) ? $headers['PackageURI'] : '' ),
			'RequiresPHP' => is_string( $headers['RequiresPHP'] ?? null ) ? $headers['RequiresPHP'] : '',
			'RequiresWP'  => is_string( $headers['RequiresWP'] ?? null ) ? $headers['RequiresWP'] : '',
			'UpdateURI'   => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
			'Version'     => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : '',
		);
		foreach ( $normalized_headers as $value ) {
			if ( strlen( $value ) > 8192 ) {
				return $this->fail_header_load( 'installed_header_invalid', $raw_uri );
			}
		}
		if ( null === ReleaseVersion::normalize_header( $normalized_headers['Version'] ) ) {
			return $this->fail_header_load( 'installed_header_invalid', $raw_uri );
		}
		if (
			CanonicalUpdateUri::canonicalize_boundaries(
				array(
					'archive_preflight' => $this->target_binding['canonical_update_uri'],
					'configuration'     => $this->update_uri,
					'offer'             => $normalized_headers['UpdateURI'],
					'staged_package'    => $this->target_binding['canonical_update_uri'],
				)
			) !== $this->update_uri
		) {
			return $this->fail_header_load( 'installed_update_uri_mismatch', $raw_uri );
		}
		$binding                   = $this->target_binding;
		$binding['theme_template'] = $template;
		$binding_hash              = self::compute_binding_hash( $binding );
		if ( null === $binding_hash ) {
			return $this->fail_header_load( 'installed_header_invalid', $raw_uri );
		}
		$this->headers                          = $normalized_headers;
		$this->target_binding                   = $binding;
		$this->binding_hash                     = $binding_hash;
		$this->archive_policy['metadata_name']  = $normalized_headers['Name'];
		$this->archive_policy['theme_template'] = $template;
		if ( $this->registered ) {
			$this->register_raw_host_hook();
		}
		return true;
	}

	private function fail_header_load( string $code, ?string $raw_update_uri ): bool {
		$this->header_failure_code = $code;
		if ( $this->registered && is_string( $raw_update_uri ) ) {
			$this->register_raw_host_hook( $raw_update_uri );
		}
		return false;
	}

	/** @return array<string,string> */
	private function loaded_headers(): array {
		return is_array( $this->headers )
			? $this->headers
			: array(
				'Author'      => '',
				'Description' => '',
				'Name'        => '',
				'PluginURI'   => '',
				'RequiresPHP' => '',
				'RequiresWP'  => '',
				'UpdateURI'   => '',
				'Version'     => '',
			);
	}

	private function matches_runtime_uri( string $runtime_uri ): bool {
		$headers = $this->loaded_headers();
		return CanonicalUpdateUri::canonicalize_boundaries(
			array(
				'archive_preflight' => $this->target_binding['canonical_update_uri'],
				'configuration'     => $this->update_uri,
				'offer'             => $runtime_uri,
				'staged_package'    => $headers['UpdateURI'],
			)
		) === $this->update_uri;
	}
	private function manual_eligible( IdentityDescriptor $descriptor ): bool {
		$facts = $descriptor->to_array()['assurance_facts'];
		foreach ( array( 'exact_artifact_identity', 'exact_reacquisition_supported', 'exact_release_identity', 'repository_identity_stable' ) as $fact ) {
			if ( true !== $facts[ $fact ] ) {
				return false;
			}
		}
		return true;
	}
	/** @phpstan-impure Admission is a live host decision. */
	private function descriptor_admitted( IdentityDescriptor $descriptor ): bool {
		if ( null === $this->descriptor_admission ) {
			return true;
		}
		$previous_status = $this->status;
		try {
			return true === ( $this->descriptor_admission )( $descriptor );
		} catch ( \Throwable ) {
			return false;
		} finally {
			$this->status = $previous_status;
		}
	}
	private function automatic_eligible( IdentityDescriptor $descriptor ): bool {
		if ( 'automatic' !== $this->policy || ! $this->manual_eligible( $descriptor ) ) {
			return false;
		}
		if ( true === ( $this->target_binding['allow_mutable_automatic_updates'] ?? false ) ) {
			return true;
		}
		$facts = $descriptor->to_array()['assurance_facts'];
		return true === $facts['exact_commit_identity']
			&& true === $facts['trusted_digest_source']
			&& AutomaticEligibility::evaluate( $facts['publication_immutable'], $facts['provenance_verified'] )['eligible'];
	}
	private function installed_version(): string {
		return $this->loaded_headers()['Version'];
	}
	private function remember_candidate_headers( IdentityDescriptor $descriptor, ValidatedPackage $package ): void {
		$headers      = $this->loaded_headers();
		$snapshot     = $package->to_array();
		$author       = is_string( $snapshot['author'] ?? null ) && '' !== $snapshot['author'] ? $snapshot['author'] : $headers['Author'];
		$description  = is_string( $snapshot['description'] ?? null ) && '' !== $snapshot['description'] ? $snapshot['description'] : $headers['Description'];
		$name         = is_string( $snapshot['metadata_name'] ?? null ) && '' !== $snapshot['metadata_name'] ? $snapshot['metadata_name'] : $headers['Name'];
		$plugin_uri   = is_string( $snapshot['package_uri'] ?? null ) && '' !== $snapshot['package_uri'] ? $snapshot['package_uri'] : $headers['PluginURI'];
		$requires_php = is_string( $snapshot['requires_php'] ?? null ) ? $snapshot['requires_php'] : $headers['RequiresPHP'];
		$requires_wp  = is_string( $snapshot['requires_wp'] ?? null ) ? $snapshot['requires_wp'] : $headers['RequiresWP'];
		$this->candidate_headers[ $descriptor->fingerprint_value() ] = array(
			'Author'      => $author,
			'Description' => $description,
			'Name'        => $name,
			'PluginURI'   => $plugin_uri,
			'RequiresPHP' => $requires_php,
			'RequiresWP'  => $requires_wp,
		);
	}
	/** @return array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string} */
	private function candidate_headers_for( IdentityDescriptor $descriptor ): array {
		$fingerprint = $descriptor->fingerprint_value();
		if ( isset( $this->candidate_headers[ $fingerprint ] ) ) {
			return $this->candidate_headers[ $fingerprint ];
		}
		$headers = $this->loaded_headers();
		return array(
			'Author'      => $headers['Author'],
			'Description' => $headers['Description'],
			'Name'        => $headers['Name'],
			'PluginURI'   => $headers['PluginURI'],
			'RequiresPHP' => $headers['RequiresPHP'],
			'RequiresWP'  => $headers['RequiresWP'],
		);
	}
	private function sync_installed_headers( IdentityDescriptor $descriptor ): void {
		$headers                = $this->candidate_headers_for( $descriptor );
		$current                = $this->loaded_headers();
		$current['Version']     = $descriptor->to_array()['version'];
		$current['Author']      = $headers['Author'];
		$current['Description'] = $headers['Description'];
		$current['Name']        = $headers['Name'];
		$current['PluginURI']   = $headers['PluginURI'];
		$current['RequiresPHP'] = $headers['RequiresPHP'];
		$current['RequiresWP']  = $headers['RequiresWP'];
		$this->headers          = $current;
	}
	private function newer_than_installed( IdentityDescriptor $descriptor ): bool {
		return ReleaseVersion::RELATIONSHIP_NEWER === ReleaseVersion::relationship( $descriptor->to_array()['version'], $this->installed_version() ); }
	/** Newer, or any valid version when the attempt's token is the release authorised for this request. */
	private function download_version_admitted( IdentityDescriptor $descriptor, bool $authorized ): bool {
		return $this->newer_than_installed( $descriptor ) || ( $authorized && ReleaseVersion::RELATIONSHIP_INVALID !== ReleaseVersion::relationship( $descriptor->to_array()['version'], $this->installed_version() ) ); }
	private function information_slug(): string {
		return 'ran-wp-release-updater-' . substr( hash( 'sha256', $this->target_type . "\0" . $this->installed_identity ), 0, 24 ); }
	private function matches_item_identity( object $item ): bool {
		$identity = 'plugin' === $this->target_type ? ( $item->plugin ?? null ) : ( $item->theme ?? null );
		return is_string( $identity ) && hash_equals( $this->installed_identity, $identity ); }
	/** @param array<string,mixed> $extra */ private function matches_operation( array $extra ): bool {
		$identity = 'plugin' === $this->target_type ? ( $extra['plugin'] ?? null ) : ( $extra['theme'] ?? null );
		if ( ! is_string( $identity ) || ! hash_equals( $this->installed_identity, $identity ) ) {
			return false;
		} return ( ! array_key_exists( 'action', $extra ) || 'update' === $extra['action'] ) && ( ! array_key_exists( 'type', $extra ) || $this->target_type === $extra['type'] ); }
	/** @param array<string,mixed> $extra */ private function matches_target_identity( array $extra ): bool {
		$identity = 'plugin' === $this->target_type ? ( $extra['plugin'] ?? null ) : ( $extra['theme'] ?? null );
		return is_string( $identity ) && hash_equals( $this->installed_identity, $identity ); }
	/** @param array<string,mixed> $extra */ private function matches_completion( array $extra ): bool {
		if ( 'update' !== ( $extra['action'] ?? null ) || ( $extra['type'] ?? null ) !== $this->target_type ) {
			return false;
		} $key   = 'plugin' === $this->target_type ? 'plugins' : 'themes';
		$single  = 'plugin' === $this->target_type ? 'plugin' : 'theme';
		$targets = $extra[ $key ] ?? array( $extra[ $single ] ?? null );
		return is_array( $targets ) && in_array( $this->installed_identity, $targets, true ); }
	private function matches_staged_metadata( string $source, string $expected_version, bool $allow_registered_plugin_path = false ): bool {
		$version = $this->bound_package_version( $source, $allow_registered_plugin_path );
		return null !== $version && 0 === ReleaseVersion::compare( $version, $expected_version );
	}

	private function registered_plugin_symlink_target( string $path ): ?string {
		if ( 'plugin' !== $this->target_type || ! is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ) {
			return null;
		}
		$trimmed  = rtrim( $path, '/\\' );
		$resolved = realpath( $trimmed );
		if ( false === $resolved || ! is_dir( $resolved ) ) {
			return null;
		}
		$normalized_path = str_replace( '\\', '/', $trimmed );
		$parent_resolved = realpath( dirname( $trimmed ) );
		$is_link         = is_link( $trimmed );
		foreach ( $GLOBALS['wp_plugin_paths'] as $logical => $actual ) {
			if ( ! is_string( $logical ) || ! is_string( $actual ) || '' === $logical || '' === $actual ) {
				continue;
			}
			$logical_trimmed = rtrim( $logical, '/\\' );
			$logical_norm    = str_replace( '\\', '/', $logical_trimmed );
			if ( ! hash_equals( $this->package_root(), basename( $logical_norm ) ) ) {
				continue;
			}
			$actual_resolved = realpath( $actual );
			if ( false === $actual_resolved || $actual_resolved !== $resolved ) {
				continue;
			}
			if ( ! $is_link ) {
				return $actual_resolved;
			}
			$logical_parent = realpath( dirname( $logical_trimmed ) );
			if (
				$normalized_path === $logical_norm
				|| ( false !== $parent_resolved && $parent_resolved === $logical_parent && hash_equals( basename( $logical_norm ), basename( $normalized_path ) ) )
			) {
				return $actual_resolved;
			}
		}
		return null;
	}

	private function bound_package_version( string $source, bool $allow_registered_plugin_path = false ): ?string {
		$source            = rtrim( $source, '/\\' );
		$registered_target = $allow_registered_plugin_path ? $this->registered_plugin_symlink_target( $source ) : null;
		$inspect_directory = $registered_target ?? $source;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Observe native filesystem identity without following a replacement abstraction; missing or changed facts fail existing validation.
		$directory = @lstat( $inspect_directory );
		if (
			! is_array( $directory )
			|| 0040000 !== ( $directory['mode'] & 0170000 )
			|| ( null === $registered_target && ! hash_equals( $this->package_root(), basename( $inspect_directory ) ) )
		) {
			return null;
		}

		$header = 'plugin' === $this->target_type ? basename( $this->installed_identity ) : 'style.css';
		$path   = $inspect_directory . DIRECTORY_SEPARATOR . $header;
		if ( null === RegularFileStat::read( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the bounded staged header locally; unreadable content returns the existing metadata rejection.
		$contents = @file_get_contents( $path, false, null, 0, 8192 );
		if ( ! is_string( $contents ) ) {
			return null;
		}

		$parsed = PackageIdentityValidator::parse_header( $contents, $this->target_type );
		if ( 'installed_header_verified' !== $parsed['code'] || ! isset( $parsed['headers'] ) ) {
			return null;
		}

		$headers  = $parsed['headers'];
		$expected = $this->loaded_headers();
		return hash_equals( $expected['Name'], $headers['Name'] )
			&& hash_equals( $this->target_binding['theme_template'], $headers['Template'] )
			&& $this->matches_runtime_uri( $headers['UpdateURI'] )
			? $headers['Version'] : null;
	}
	private function package_root(): string {
		return 'plugin' === $this->target_type ? dirname( $this->installed_identity ) : $this->installed_identity; }
	private function schedule_finalization(): void {
		if ( $this->shutdown_scheduled ) {
			return;
		}

		add_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX, 0 );
		$this->shutdown_scheduled = true;
	}
	private function acquire_mutation_lock( bool $multi_run ): bool {
		if ( null !== $this->native_mutation_begin ) {
			return true;
		}
		if ( function_exists( 'doing_action' ) && doing_action( 'wp_maybe_auto_update' ) ) {
			$token = $this->updater_lock->current_token();
			if ( null === $token ) {
				return false;
			}
			$this->lock_token     = $token;
			$this->lock_owned     = false;
			$this->lock_multi_run = false;
			return true;
		}
		$token = $multi_run ? $this->updater_lock->acquire_multi_run() : $this->updater_lock->acquire();
		if ( null === $token ) {
			return false;
		}
		$this->lock_token     = $token;
		$this->lock_owned     = true;
		$this->lock_multi_run = $multi_run;
		return true;
	}
	/** @phpstan-impure The updater lock row in wp_options may change between reads. */
	private function verify_mutation_lock(): bool {
		if ( null !== $this->native_mutation_begin ) {
			return true;
		}
		return null !== $this->lock_token && $this->updater_lock->verify( $this->lock_token );
	}
	/**
	 * @param (\Closure(): void)|null $on_discovery
	 * @param RejectedCandidate|null  $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null         $check_fault
	 * @param-out CheckFault|null     $check_fault
	 */
	private function discover( string $installed, string &$reason = '', ?\Closure $on_discovery = null, bool &$search_exhausted = false, ?array &$newest_rejection = null, ?array &$check_fault = null ): ?IdentityDescriptor {
		$newest_rejection     = null;
		$check_fault          = null;
		$reason               = 'release_list_failed';
		$search_exhausted     = false;
		$rejected             = false;
		$normalized_installed = ReleaseVersion::normalize_header( $installed );
		if ( ! is_string( $normalized_installed ) ) {
			return null;
		}
		$reused = $this->reusable_discovery( $normalized_installed );
		if ( $reused instanceof IdentityDescriptor ) {
			return $reused;
		}
		if ( null !== $on_discovery ) {
			$on_discovery();
		}
		$this->clear_discovery_snapshot();
		$discovery_epoch = $this->discovery_epoch;
		try {
			$listed     = $this->adapter->list_releases();
			$candidates = $listed['candidates'] ?? null;
		} catch ( \Throwable $failure ) {
			$check_fault                               = self::check_fault_from_throwable( $failure );
			$preserved                                 = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
			$reason                                    = $preserved ?? 'release_list_failed';
			$this->status['candidate_validation_code'] = $preserved ?? 'release_list_failed';
			return null;
		}
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 ) {
			$reason                                    = 'candidate_invalid';
			$this->status['candidate_validation_code'] = 'candidate_list_invalid';
			return null; }
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || ! is_string( $candidate['release_identity'] ?? null ) || ! is_string( $candidate['tag'] ?? null ) || ! is_string( $candidate['version'] ?? null ) ) {
				$reason                                    = 'candidate_invalid';
				$this->status['candidate_validation_code'] = 'candidate_invalid';
				return null; }
			$relationship = ReleaseVersion::relationship( $candidate['version'], $installed );
			if ( $rejected && in_array( $relationship, array( ReleaseVersion::RELATIONSHIP_SAME, ReleaseVersion::RELATIONSHIP_OLDER ), true ) ) {
				// A later non-candidate cannot replace the facts for the retained rejection.
				continue;
			}
			$this->status['candidate_tag']     = $candidate['tag'];
			$this->status['candidate_version'] = $candidate['version'];
			$this->status['relationship']      = $relationship;
			if ( ReleaseVersion::RELATIONSHIP_NEWER !== $this->status['relationship'] ) {
				if ( ReleaseVersion::RELATIONSHIP_INVALID === $this->status['relationship'] ) {
					$rejected                                  = true;
					$reason                                    = 'candidate_invalid';
					$this->status['candidate_validation_code'] = 'candidate_invalid';
				} else {
					$this->status['candidate_validation_code'] = 'candidate_not_newer';
				}
				continue; }
			$rejected = true;
			$reason   = 'candidate_rejected';
			try {
				$descriptor = $this->adapter->inspect( $candidate['release_identity'], $candidate['tag'] );
				self::assert_descriptor_binding( $descriptor, $this->target_binding );
			} catch ( ReleaseFailure $failure ) {
				if ( self::can_reject_candidate( $failure ) ) {
					$reason                                    = 'candidate_rejected';
					$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
					self::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_inspection_failed', $failure );
					continue;
				}
				$preserved                                 = in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$reason                                    = $preserved ?? 'candidate_inspection_failed';
				$this->status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$check_fault                               = self::check_fault_from_throwable( $failure );
				return null;
			} catch ( \Throwable $failure ) {
				$check_fault                               = self::check_fault_from_throwable( $failure );
				$reason                                    = 'candidate_inspection_failed';
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				return null;
			}
			$admitted = $this->admit_candidate( $descriptor, $candidate, $reason );
			if ( true !== $admitted ) {
				if ( false === $admitted ) {
					self::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_admission_rejected' );
					continue;
				}
				return null;
			}
			$newest_rejection                          = null;
			$check_fault                               = null;
			$this->status['candidate_validation_code'] = null;
			$this->descriptor                          = $descriptor;
			if ( $this->native_discovery_reuse && $this->live() && $this->discovery_epoch === $discovery_epoch ) {
				$this->discovery_snapshot = array(
					'descriptor' => $descriptor,
					'installed'  => $normalized_installed,
				);
			}
			return $this->live() ? $descriptor : null;
		}
		if ( true === ( $listed['not_modified'] ?? null ) ) {
			if ( ! $rejected ) {
				$reason      = 'not_modified';
				$check_fault = self::check_fault( 'not_modified' );
			}
		} elseif ( false === ( $listed['not_modified'] ?? null ) ) {
			if ( true === ( $listed['search_exhausted'] ?? null ) ) {
				$search_exhausted = true;
				if ( ! $rejected ) {
					$reason                                    = 'search_exhausted';
					$this->status['candidate_validation_code'] = 'search_exhausted';
					$check_fault                               = self::check_fault( 'search_exhausted' );
				}
			} elseif ( ! $rejected && false === ( $listed['search_exhausted'] ?? null ) ) {
				$reason = array() === $candidates ? 'no_candidates' : 'no_newer_candidate';
			}
		}
		return null;
	}
	/**
	 * @param array{release_identity:string,tag:string,version:string} $candidate
	 * @return bool|null True when admitted, false when another candidate may be tried, null when discovery must stop.
	 */
	private function admit_candidate( IdentityDescriptor $descriptor, array $candidate, string &$reason ): ?bool {
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			$reason                                    = 'candidate_rejected';
			$this->status['candidate_validation_code'] = 'candidate_admission_rejected';
			return false;
		}
		$facts = $descriptor->to_array();
		if ( ! hash_equals( $candidate['release_identity'], $facts['release_identity'] ) || ! hash_equals( $candidate['tag'], $facts['tag'] ) || 0 !== ReleaseVersion::compare( $candidate['version'], $facts['version'] ) ) {
			$reason                                    = 'candidate_descriptor_mismatch';
			$this->status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return null; }
		return true;
	}

	/** Verify a specifically requested release and discard its inspection bytes. */
	private function verify_selected_archive( IdentityDescriptor $descriptor ): ?string {
		$artifact = null;
		try {
			$artifact = $this->adapter->acquire( $descriptor );
			$proof    = $artifact->inspect( fn( string $path ) => $this->validator->validate( $descriptor, $this->archive_policy, $path, $artifact->sha256(), $artifact->size() ) );
		} catch ( ReleaseFailure $failure ) {
			if ( null !== $artifact && ! $this->discard_artifact( $artifact ) ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			if ( null !== $failure->rejection_reason ) {
				return $failure->rejection_reason;
			}
			return ReleaseFailure::valid_code( $failure->release_code ) ? $failure->release_code : 'candidate_validation_failed';
		} catch ( \Throwable ) {
			if ( null !== $artifact && ! $this->discard_artifact( $artifact ) ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			return 'candidate_validation_failed';
		}
		if ( ! $this->discard_artifact( $artifact ) ) {
			$this->report_cleanup_failure( 'cleanup_failed' );
		}
		if ( ! $proof->is_valid() ) {
			return $proof->code();
		}
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			return 'candidate_admission_rejected';
		}
		$this->remember_candidate_headers( $descriptor, $proof );
		return null;
	}

	private static function can_reject_candidate( ReleaseFailure $failure ): bool {
		return in_array( $failure->release_code, array( 'release_unavailable', 'package_incompatible' ), true )
			&& in_array( $failure->cleanup_status, array( 'not_applicable', 'complete' ), true );
	}

	/**
	 * Tracks the newest rejected candidate by version with its coherent validation code and closed reasons.
	 *
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate  $newest_rejection
	 */
	private static function record_candidate_rejection( ?array &$newest_rejection, string $version, string $validation_code, ?ReleaseFailure $failure = null ): void {
		if ( null !== $newest_rejection && 1 !== ReleaseVersion::compare( $version, $newest_rejection['version'] ) ) {
			return;
		}
		$reasons = array();
		if ( null !== $failure && array() !== $failure->rejections ) {
			foreach ( ReleaseRejection::normalize_list( $failure->rejections ) as $rejection ) {
				$code = $rejection['reason'];
				if ( ! in_array( $code, $reasons, true ) ) {
					$reasons[] = $code;
					if ( ReleaseRejection::MAX_REJECTIONS === count( $reasons ) ) {
						break;
					}
				}
			}
		}
		$newest_rejection = array(
			'version'         => $version,
			'validation_code' => $validation_code,
			'reasons'         => $reasons,
		);
	}
	private function reusable_discovery( string $installed ): ?IdentityDescriptor {
		if ( ! $this->live() || ! $this->native_discovery_reuse || ! is_array( $this->discovery_snapshot ) || $this->discovery_snapshot['installed'] !== $installed ) {
			return null;
		}
		$descriptor = $this->discovery_snapshot['descriptor'];
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			$this->clear_discovery_snapshot();
			$this->descriptor                          = null;
			$this->status['candidate_validation_code'] = 'candidate_admission_rejected';
			return null;
		}
		$facts                                     = $descriptor->to_array();
		$this->status['candidate_tag']             = $facts['tag'];
		$this->status['candidate_version']         = $facts['version'];
		$this->status['candidate_validation_code'] = null;
		$this->status['relationship']              = ReleaseVersion::relationship( $facts['version'], $installed );
		$this->descriptor                          = $descriptor;
		return $descriptor;
	}
	private function clear_discovery_snapshot(): void {
		++$this->discovery_epoch;
		$this->discovery_snapshot                 = null;
		$this->status['offered_release_identity'] = null;
		$this->status['offered_version']          = null; }
	private function token( IdentityDescriptor $descriptor, string $prefix = self::METADATA_TOKEN_PREFIX ): ?string {
		$value = array(
			'binding_hash' => $this->binding_hash,
			'descriptor'   => $descriptor->to_array(),
			'schema'       => 1,
		);
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			$json = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		} catch ( \JsonException ) {
			return null; }
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 represents the bounded opaque operation token or its fixture; it does not encode executable code.
		$token = $prefix . rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
		return strlen( $token ) <= 8192 ? $token : null;
	}
	private function parse_token( string $token ): ?IdentityDescriptor {
		$prefix = str_starts_with( $token, self::METADATA_TOKEN_PREFIX )
			? self::METADATA_TOKEN_PREFIX
			: self::LEGACY_TOKEN_PREFIX;
		if ( ! str_starts_with( $token, $prefix ) || strlen( $token ) > 8192 ) {
			return null;
		}
		$encoded = substr( $token, strlen( $prefix ) );
		if ( '' === $encoded || 1 === preg_match( '/[^A-Za-z0-9_-]/', $encoded ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode the bounded opaque operation token for structural validation; never execute decoded bytes.
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $encoded ) % 4 ) % 4 ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 represents the bounded opaque operation token or its fixture; it does not encode executable code.
		if ( ! is_string( $raw ) || strlen( $raw ) > 6144 || ! hash_equals( $encoded, rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) ) ) {
			return null;
		}
		try {
			$value = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			$canonical = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $canonical ) || ! hash_equals( $raw, $canonical ) ) {
				return null;
			}
			if ( ! self::exact_keys( $value, array( 'binding_hash', 'descriptor', 'schema' ) ) || 1 !== $value['schema'] ) {
				return null;
			}
			if ( ! is_string( $value['binding_hash'] ) || ! hash_equals( $this->binding_hash, $value['binding_hash'] ) ) {
				return null;
			}
			$descriptor = IdentityDescriptor::rehydrate( $value['descriptor'] );
			self::assert_descriptor_binding( $descriptor, $this->target_binding );
			return $descriptor;
		} catch ( \Throwable ) {
			return null; }
	}
	/**
	 * @param (\Closure(string,string): void)|null $on_allocate
	 * @return OwnedCopy|null
	 */
	private function validated_copy(
		string $path,
		IdentityDescriptor $descriptor,
		?\Closure $on_allocate,
		string &$failure,
		?string &$failure_reason = null,
		?string $observed_sha256 = null,
		?int $observed_size = null
	): ?array {
		$failure_reason = null;
		try {
			$proof = $this->validator->validate( $descriptor, $this->archive_policy, $path, $observed_sha256, $observed_size );
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! $proof->is_valid() ) {
			$failure        = $proof->code();
			$failure_reason = $proof->reason() ?? $proof->code();
			return null;
		}
		$snapshot      = $proof->to_array();
		$verified_hash = is_string( $snapshot['sha256'] ?? null ) ? $snapshot['sha256'] : $observed_sha256;
		$verified_size = is_int( $snapshot['size'] ?? null ) ? $snapshot['size'] : $observed_size;
		if ( ! is_string( $verified_hash ) || ! is_int( $verified_size ) ) {
			return null;
		}
		$this->remember_candidate_headers( $descriptor, $proof );
		$copy_failure        = null;
		$copy_reason         = null;
		$copy_cleanup_failed = false;
		$copy                = $this->archive_store->copy( $path, $descriptor, $on_allocate, $copy_failure, $copy_reason, $copy_cleanup_failed, $verified_hash, $verified_size );
		if ( $copy_cleanup_failed ) {
			$this->report_cleanup_failure( 'cleanup_failed' );
		}
		if ( null === $copy ) {
			if ( is_string( $copy_failure ) ) {
				$failure = $copy_failure;
			}
			if ( is_string( $copy_reason ) ) {
				$failure_reason = $copy_reason;
			}
			return null;
		}
		return array_merge(
			$copy,
			array(
				'proof'  => $proof,
				'sha256' => $verified_hash,
				'size'   => $verified_size,
			)
		);
	}
	/**
	 * Related to https://core.trac.wordpress.org/ticket/27365, which concerns
	 * updater error returns rather than this Theme_Upgrader result-array read.
	 * Before editing this area again, check the supported Core versions for an
	 * upstream fix and remove this guard once that fix is qualified.
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	private function admit_theme_error_bridge( mixed $upgrader, array $hook_extra ): void {
		if (
			! $upgrader instanceof \Theme_Upgrader
			|| ! $this->matches_theme_skin( $upgrader )
			|| ( null === $this->native_owner && $this->exact_install?->upgrader !== $upgrader )
			|| 'theme' !== $this->target_type
			|| $this->pending_install->multi_run()
			|| 'update' !== ( $hook_extra['action'] ?? null )
			|| ! function_exists( 'doing_action' )
			|| doing_action( 'wp_maybe_auto_update' )
			|| null !== $this->theme_error_upgrader
		) {
			return;
		}
		$this->theme_error_upgrader = $upgrader;
	}
	private function can_bridge_theme_error( \WP_Error $result ): bool {
		$upgrader = $this->theme_error_upgrader;
		return $upgrader instanceof \Theme_Upgrader
			&& ( null !== $this->native_owner || $this->exact_install?->upgrader === $upgrader )
			&& $this->pending_install->active()
			&& ! $this->pending_install->multi_run()
			&& $this->matches_theme_skin( $upgrader )
			&& function_exists( 'doing_action' )
			&& ! doing_action( 'wp_maybe_auto_update' )
			&& null === $this->theme_error_original
			&& null === $this->theme_error_outgoing
			&& $upgrader->result === $result;
	}
	private function matches_theme_skin( \Theme_Upgrader $upgrader ): bool {
		return $upgrader->skin instanceof \Theme_Upgrader_Skin
			&& ( ( \Theme_Upgrader::class === get_class( $upgrader ) && \Theme_Upgrader_Skin::class === get_class( $upgrader->skin ) )
			|| ( $this->exact_install?->upgrader === $upgrader && $this->exact_install->uses_original_skin() ) );
	}
	private function disarm_theme_error_bridge(): void {
		$this->theme_error_upgrader = null;
		$this->theme_error_original = null;
		$this->theme_error_outgoing = null;
	}
	private function clear_pending( bool $release = true, bool $force = false, bool $suppress_observer_actions = false ): void {
		$exact    = $this->exact_install;
		$shutdown = null !== $exact && doing_action( 'shutdown' );
		if ( null !== $exact?->finalization
			|| ( $this->native_beginning && ( ! $shutdown || ! $this->finalizing ) )
			|| ( ! $force && ! $this->finalizing && ( null !== $this->native_owner || ( null !== $exact && $this->pending_install->staging_verified() ) ) )
		) {
			return;
		}
		$owner      = $this->native_owner;
		$archive    = $this->pending_install->archive() ?? $exact?->archive_location['path'] ?? null;
		$directory  = $this->pending_install->archive_directory() ?? $exact?->archive_location['directory'] ?? null;
		$descriptor = $this->attempt_descriptor;
		$record     = null === $descriptor || null === $this->attempt_outcome ? null : array_merge(
			$this->attempt_outcome,
			array(
				'release_identity'   => $descriptor->release_identity(),
				'version'            => $descriptor->to_array()['version'],
				'last_observed_step' => $this->pending_install->last_observed_step(),
				'recorded_at'        => time(),
			)
		);
		$release    = $release || null !== $record;
		$lock_token = $this->lock_token;
		$lock_owned = $this->lock_owned;
		$lock_multi = $this->lock_multi_run;
		$this->clear_discovery_snapshot();
		$this->disarm_theme_error_bridge();
		$removed = $this->archive_store->remove( $archive, $directory );
		clearstatcache();
		$clean            = $removed
			&& ( null === $archive || ( ! file_exists( $archive ) && ! is_link( $archive ) ) )
			&& ( null === $directory || ( ! file_exists( $directory ) && ! is_link( $directory ) ) );
		$cleanup_failures = array();
		if ( ! $clean ) {
			$cleanup_failures[] = 'cleanup_failed';
		}
		if ( null !== $exact ) {
			if ( ! $clean && ! $shutdown ) {
				$store = $this->archive_store;
				add_action(
					'shutdown',
					static function () use ( $store, $archive, $directory ): void {
						$store->remove( $archive, $directory );
					},
					PHP_INT_MAX,
					0
				);
			}
			$clean                   = $clean && ( 'verified_success' === $this->native_outcome || ! $exact->artifact_cleanup_failed );
			$exact->archive          = null;
			$exact->archive_location = null;
			$exact->archive_identity = null;
		}
		$candidate        = $this->native_outcome;
		$outcome          = $clean ? $candidate : 'uncertain';
		$host             = 'not_applicable';
		$lease            = 'not_held';
		$release_fallback = null;
		if ( null !== $exact && ! $shutdown && $release && $lock_owned && null !== $lock_token ) {
			// Keep the exact lock token available if a host callback interrupts this request.
			$release_fallback = function () use ( $lock_token, $lock_multi ): void {
				$released = false;
				try {
					$released = $lock_multi
						? $this->updater_lock->release_multi_run( $lock_token )
						: $this->updater_lock->release( $lock_token );
				} catch ( \Throwable ) {
					$this->diagnose( 'outcome_uncertain', null );
				}
				if ( ! $released ) {
					$this->report_cleanup_failure( 'lease_release_failed' );
				}
			};
			add_action( 'shutdown', $release_fallback, PHP_INT_MAX, 0 );
		}
		$this->pending_install->clear();
		$this->attempt_descriptor = null;
		$this->attempt_outcome    = null;
		$this->native_owner       = null;
		$this->native_outcome     = 'uncertain';
		if ( $release ) {
			$this->lock_token     = null;
			$this->lock_owned     = false;
			$this->lock_multi_run = false;
		}
		// Release the updater lock before invoking the consumer callback so a failed lock release downgrades the reported outcome first.
		$lock_error = null;
		if ( $release && $lock_owned && null !== $lock_token ) {
			try {
				$released = $lock_multi
					? $this->updater_lock->release_multi_run( $lock_token )
					: $this->updater_lock->release( $lock_token );
				$lease    = $released ? 'released' : 'failed';
			} catch ( \Throwable $error ) {
				$lease = 'failed';
				if ( null === $exact ) {
					$lock_error = $error;
				}
			}
			if ( 'failed' === $lease ) {
				$cleanup_failures[] = 'lease_release_failed';
			}
			$outcome = 'released' === $lease ? $outcome : 'uncertain';
		}
		if ( null !== $release_fallback && 'released' === $lease ) {
			remove_action( 'shutdown', $release_fallback, PHP_INT_MAX );
		}
		if ( null !== $owner && null !== $this->native_mutation_complete ) {
			try {
				( $this->native_mutation_complete )( $owner, $this->target_type, $this->installed_identity, $outcome );
				$host = 'completed';
			} catch ( \Throwable ) {
				$outcome = 'uncertain';
				$host    = 'failed';
			}
		}
		if ( null !== $record ) {
			if ( 'verified_success' === $outcome ) {
				$record['outcome'] = 'verified_success';
			} elseif ( 'verified_success' === $candidate ) {
				$record['outcome'] = 'uncertain';
			}
			$this->last_native_outcome = $record;
		}
		if ( null !== $exact ) {
			$exact->finalization = array(
				'commit'          => 'verified_success' === $candidate ? 'completed' : ( $exact->ready_to_commit ? 'failed' : 'not_attempted' ),
				'host_completion' => $host,
				'lease'           => $lease,
				'archive_cleanup' => $clean ? 'clean' : 'failed',
			);
		}
		if ( null !== $owner || 'verified_success' === $candidate ) {
			$this->diagnose( 'verified_success' === $outcome ? 'update_completed' : 'outcome_uncertain', null );
		}
		if ( ! $suppress_observer_actions ) {
			foreach ( $cleanup_failures as $cleanup_code ) {
				$this->report_cleanup_failure( $cleanup_code );
			}
		}
		if ( null !== $lock_error && ! $suppress_observer_actions ) {
			throw $lock_error;
		}
	}
	/** @param CheckFault|null $fault */
	private function fail_pending( string $code, bool $force = false, ?string $reason = null, ?string $detail = null, ?string $stage = null, ?array $fault = null ): mixed {
		if ( null !== $this->exact_install && null === $this->exact_install->download_failure ) {
			$this->exact_install->download_failure = $code;
		}
		$unwinding_observer = false;
		try {
			return $this->failure( $code, true, $reason, $detail, $stage, $fault );
		} catch ( \Throwable $error ) {
			$unwinding_observer = self::is_observer_error( $error );
			throw $error;
		} finally {
			$this->clear_pending( true, $force || $unwinding_observer, $unwinding_observer );
		}
	}
	private function diagnose( string $code, mixed $return_value, bool $record_attempt = false ): mixed {
		// Final uncertainty must not erase a refusal whose cause was already observed.
		if ( $record_attempt && null !== $this->attempt_outcome && 'release_updater' === $this->attempt_outcome['source'] && RequestProtocolValidator::is_native_failure_code( $code )
			&& ( 'outcome_uncertain' !== $code || 'uncertain' === $this->attempt_outcome['outcome'] ) ) {
			$this->attempt_outcome['outcome'] = 'outcome_uncertain' === $code ? 'uncertain' : $code;
		}
		if ( count( $this->diagnostics ) === self::MAX_DIAGNOSTICS ) {
			array_shift( $this->diagnostics );
		} $this->diagnostics[]        = $code;
		$this->status['failure_code'] = 'update_completed' === $code ? null : $code;
		return $return_value; }
	/** @return array{candidate_header_version:null,candidate_tag:null,candidate_validation_code:null,candidate_version:null,failure_code:null,installed_version:null,last_check:null,offered_release_identity:null,offered_version:null,relationship:null} */ private static function empty_status(): array {
		return array(
			'candidate_header_version'  => null,
			'candidate_tag'             => null,
			'candidate_validation_code' => null,
			'candidate_version'         => null,
			'failure_code'              => null,
			'installed_version'         => null,
			'last_check'                => null,
			'offered_release_identity'  => null,
			'offered_version'           => null,
			'relationship'              => null,
		); }
	private function native_failure_code( string $code, string $fallback ): string {
		return RequestProtocolValidator::is_native_failure_code( $code ) ? $code : $fallback;
	}
	/** @param CheckFault|null $fault */
	private function failure(
		string $code,
		bool $record_attempt = true,
		?string $reason = null,
		?string $detail = null,
		?string $stage = null,
		?array $fault = null,
		?string $wordpress_code = null
	): mixed {
		// An older broker can elect this runtime while still validating protocol 11 with its original code list.
		$diagnostic = match ( $code ) {
			'archive_encrypted',
			'archive_entry_limit',
			'archive_entry_unreadable',
			'archive_file_identity_mismatch',
			'archive_header_duplicate',
			'archive_header_missing',
			'archive_header_unreadable',
			'archive_metadata_identity_mismatch',
			'archive_path_duplicate',
			'archive_path_unsafe',
			'archive_php_requirement_incompatible',
			'archive_root_mismatch',
			'archive_size_limit',
			'archive_target_policy_invalid',
			'archive_unreadable',
			'archive_update_uri_mismatch',
			'archive_version_mismatch',
			'archive_wordpress_requirement_incompatible',
			'archive_zip_extension_unavailable' => 'acquisition_identity_invalid',
			'download_digest_mismatch', 'download_size_mismatch' => 'acquisition_failed',
			'confirmation_changed',
			'installed_file_changed',
			'installed_file_missing',
			'installed_file_not_regular',
			'installed_file_outside_root',
			'installed_file_symlink',
			'installed_file_unreadable',
			'installed_header_ambiguous',
			'installed_header_invalid',
			'installed_header_missing',
			'installed_requirement_incompatible',
			'installed_update_uri_mismatch' => 'runtime_package_identity_invalid',
			default => $code,
		};
		$this->diagnose( $this->native_failure_code( $code, $diagnostic ), null, $record_attempt );
		$resolved_reason  = ( null !== $reason && FailureText::identifier( $reason ) === $reason ) ? $reason : $code;
		$screened_detail  = null !== $detail ? FailureText::strict( $detail, ReleaseRejection::MAX_DETAIL ) : null;
		$screened_wp_code = null !== $wordpress_code ? RequestProtocolValidator::screen_wordpress_code( $wordpress_code ) : null;
		$this->emit_operation_failure( $code, $resolved_reason, $screened_detail, $stage, $fault, $screened_wp_code );
		$data = array(
			'reason' => $resolved_reason,
			'detail' => $screened_detail,
		);
		if ( null !== $screened_wp_code ) {
			$data['wordpress_code'] = $screened_wp_code;
		}
		return class_exists( '\\WP_Error' ) ? new \WP_Error( 'ran_wp_release_updater_' . $code, self::failure_message( $code ), $data ) : false;
	}

	/** Reports an archive or lease cleanup failure separately without altering the primary outcome or protocol-12 status shape. */
	private function report_cleanup_failure( string $code ): void {
		$this->emit_operation_failure( $code, $code, null, 'cleanup' );
	}

	/** @param CheckFault|null $fault */
	private function emit_operation_failure(
		string $code,
		string $reason,
		?string $detail = null,
		?string $stage = null,
		?array $fault = null,
		?string $wordpress_code = null
	): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		try {
			do_action(
				'ran_wp_release_updater_operation_failed_v1',
				array(
					'target_type'        => $this->target_type,
					'installed_identity' => $this->installed_identity,
					'stage'              => $stage ?? self::default_failure_stage( $code ),
					'failure_code'       => $code,
					'reason'             => $reason,
					'detail'             => $detail,
					'wordpress_code'     => $wordpress_code,
					'fault'              => $fault,
				)
			);
		} catch ( \Throwable $error ) {
			self::mark_observer_error( $error );
			throw $error;
		}
	}

	private static function mark_observer_error( \Throwable $error ): void {
		if ( class_exists( RequestProtocolValidator::class )
			&& in_array( 'mark_observer_error', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			RequestProtocolValidator::mark_observer_error( $error );
			return;
		}
		self::$fallback_observer_error = \WeakReference::create( $error );
	}

	private static function is_observer_error( \Throwable $error ): bool {
		if ( class_exists( RequestProtocolValidator::class, false )
			&& in_array( 'is_observer_error', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			return RequestProtocolValidator::is_observer_error( $error );
		}
		return null !== self::$fallback_observer_error && self::$fallback_observer_error->get() === $error;
	}

	/** @return CheckFault */
	private static function check_fault( string $code, ?int $retry_after = null ): array {
		return array( 'code' => $code ) + ReleaseFailure::normalize_fault( array(), $code, $retry_after );
	}

	/** @return CheckFault */
	private static function check_fault_from_throwable( \Throwable $failure ): array {
		if ( ! $failure instanceof ReleaseFailure ) {
			return self::check_fault( 'operation_failed' );
		}
		$code = ReleaseFailure::valid_code( $failure->release_code ) ? $failure->release_code : 'operation_failed';
		return array( 'code' => $code ) + ( $failure->fault ?? ReleaseFailure::normalize_fault( array(), $code, $failure->retry_after ) );
	}

	private static function default_failure_stage( string $code ): string {
		return match ( $code ) {
			'policy_blocked',
			'runtime_liveness_lost',
			'unverified_pre_download',
			'unverified_pre_download_result',
			'binding_fence_lost',
			'target_is_working_copy',
			'confirmation_changed',
			'runtime_package_identity_invalid',
			'installed_file_changed',
			'installed_file_missing',
			'installed_file_not_regular',
			'installed_file_outside_root',
			'installed_file_symlink',
			'installed_file_unreadable',
			'installed_header_ambiguous',
			'installed_header_invalid',
			'installed_header_missing',
			'installed_requirement_incompatible',
			'installed_update_uri_mismatch' => 'admission',
			'acquisition_failed',
			'release_changed',
			'download_digest_mismatch',
			'download_size_mismatch' => 'acquire',
			'acquisition_identity_invalid',
			'archive_changed_before_extraction',
			'archive_encrypted',
			'archive_entry_limit',
			'archive_entry_unreadable',
			'archive_file_identity_mismatch',
			'archive_header_duplicate',
			'archive_header_missing',
			'archive_header_unreadable',
			'archive_metadata_identity_mismatch',
			'archive_path_duplicate',
			'archive_path_unsafe',
			'archive_php_requirement_incompatible',
			'archive_root_mismatch',
			'archive_size_limit',
			'archive_target_policy_invalid',
			'archive_unreadable',
			'archive_update_uri_mismatch',
			'archive_version_mismatch',
			'archive_wordpress_requirement_incompatible',
			'archive_zip_extension_unavailable' => 'verify',
			default => 'install',
		};
	}

	/** Returns a fixed per-code English fallback message; never embeds raw exception or archive text. */
	private static function failure_message( string $code ): string {
		return match ( $code ) {
			'policy_blocked' => 'Updates are disabled for this package.',
			'runtime_liveness_lost' => 'The release updater runtime is no longer active for this request.',
			'unverified_pre_download' => 'The update package could not be admitted before download.',
			'unverified_pre_download_result' => 'Another update handler returned an unverified pre-download result.',
			'binding_fence_lost' => 'The update lock could not be established or retained.',
			'target_is_working_copy' => 'Version-control working copies cannot be overwritten by release updates.',
			'release_changed' => 'The remote release changed after it was offered.',
			'acquisition_failed' => 'The release package could not be acquired or prepared in temporary storage.',
			'acquisition_identity_invalid' => 'The acquired release archive failed package identity verification.',
			'download_digest_mismatch' => 'The release archive did not match its expected SHA-256 digest.',
			'download_size_mismatch' => 'The release archive did not match its expected byte size.',
			'archive_changed_before_extraction' => 'The verified release archive changed before extraction.',
			'staged_package_identity_invalid' => 'The extracted package did not match the expected package identity or headers.',
			'unverified_pre_install' => 'The update package did not satisfy pre-install verification checks.',
			'unverified_install_result' => 'WordPress did not return a verified installation result.',
			'runtime_package_identity_invalid' => 'The installed package identity or headers could not be verified.',
			'confirmation_changed' => 'The installed package or confirmed release changed before installation.',
			'archive_encrypted' => 'Encrypted release archives are not supported.',
			'archive_entry_limit' => 'The release archive exceeds the maximum allowed entry count.',
			'archive_entry_unreadable' => 'An entry inside the release archive could not be read.',
			'archive_file_identity_mismatch' => 'The local archive file identity changed during verification.',
			'archive_header_duplicate' => 'The release archive contains duplicate package header files.',
			'archive_header_missing' => 'The release archive does not contain the expected package header file.',
			'archive_header_unreadable' => 'The package header file inside the release archive could not be read.',
			'archive_metadata_identity_mismatch' => 'The release archive package metadata does not match the installed package.',
			'archive_path_duplicate' => 'The release archive contains duplicate entry paths.',
			'archive_path_unsafe' => 'The release archive contains an unsafe entry path or entry type.',
			'archive_php_requirement_incompatible' => 'The release requires a newer PHP version than this site runs.',
			'archive_root_mismatch' => 'The release archive root directory does not match the installed package.',
			'archive_size_limit' => 'The release archive exceeds the expanded size or compression ratio limit.',
			'archive_target_policy_invalid' => 'The release archive does not satisfy the target package policy.',
			'archive_unreadable' => 'The release archive could not be opened as a valid ZIP file.',
			'archive_update_uri_mismatch' => 'The release archive Update URI does not match the configured repository.',
			'archive_version_mismatch' => 'The release archive header version does not match the selected release.',
			'archive_wordpress_requirement_incompatible' => 'The release requires a newer WordPress version than this site runs.',
			'archive_zip_extension_unavailable' => 'The PHP ZipArchive extension is required to verify release archives.',
			'installed_file_changed' => 'The installed package header file changed during verification.',
			'installed_file_missing' => 'The installed package header file could not be found.',
			'installed_file_not_regular' => 'The installed package header path is not a regular file.',
			'installed_file_outside_root' => 'The installed package header path is outside the allowed directory.',
			'installed_file_symlink' => 'The installed package header file must not be a symbolic link.',
			'installed_file_unreadable' => 'The installed package header file could not be read.',
			'installed_header_ambiguous' => 'The installed package contains duplicate header declarations.',
			'installed_header_invalid' => 'The installed package contains invalid header values.',
			'installed_header_missing' => 'The installed package is missing required header fields.',
			'installed_requirement_incompatible' => 'The installed package requirements are incompatible with this runtime.',
			'installed_update_uri_mismatch' => 'The installed package Update URI does not match the configured repository.',
			default => 'The update operation was not admitted.',
		};
	}
	private function direct_filesystem(): bool {
		return SelectedRuntimeState::direct_filesystem_available(); }
	private static function valid_native_identity( mixed $type, mixed $identity ): bool {
		if ( ! is_string( $identity ) ) {
			return false;
		} if ( 'theme' === $type ) {
			return PackageDirectory::is_valid_name( $identity );
		}
		$parts = explode( '/', $identity );
		return 'plugin' === $type && 2 === count( $parts ) && PackageDirectory::is_valid_name( $parts[0] )
			&& str_ends_with( $parts[1], '.php' ) && strlen( $parts[1] ) <= 104 && PluginFileIdentifier::is_valid( $parts[1] );
	}
	/** @param list<string> $keys */ private static function exact_keys( mixed $value, array $keys ): bool {
		if ( ! is_array( $value ) || count( $value ) !== count( $keys ) ) {
			return false;
		} foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		} return true; }
}
