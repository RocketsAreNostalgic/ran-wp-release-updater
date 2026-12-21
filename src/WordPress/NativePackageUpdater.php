<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Dependency\FailureText;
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
 * @phpstan-type CheckReport array{status:string,reason:string,policy:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version?:string|null,candidate_validation_code:string|null,offered:bool}
 * @phpstan-type NativeStatus array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null}
 * @phpstan-type LiveTargetState array{target_type:string,adapter:ReleaseAdapter,validator:PackageIdentityValidator,target_binding:TargetBinding,binding_hash:string,archive_policy:array<string,mixed>,headers:array<string,string>|null,header_failure_code:string|null,lock_token:string|null,native_beginning:bool,native_owner:string|null,exact_install:?ExactInstallInvocation}
 */
final class NativePackageUpdater {
	private const LEGACY_TOKEN_PREFIX   = UpdateTransientMetadataCache::LEGACY_TOKEN_PREFIX;
	private const METADATA_TOKEN_PREFIX = UpdateTransientMetadataCache::METADATA_TOKEN_PREFIX;
	private const MAX_DIAGNOSTICS       = 16;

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
	/** @var NativeStatus */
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
	private OwnedArchiveStore $archive_store;
	private PendingInstallState $pending_install;
	private WordPressUpdaterLock $updater_lock;
	private NativeOfferProjection $offer_projection;
	private NativeDiscoveryCoordinator $discovery;
	private NativeArchiveHandoff $archive_handoff;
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
	private ?array $attempt_outcome                = null;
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

		$live_state = fn (): array => array(
			'target_type'         => $this->target_type,
			'adapter'             => $this->adapter,
			'validator'           => $this->validator,
			'target_binding'      => $this->target_binding,
			'binding_hash'        => $this->binding_hash,
			'archive_policy'      => $this->archive_policy,
			'headers'             => $this->headers,
			'header_failure_code' => $this->header_failure_code,
			'lock_token'          => $this->lock_token,
			'native_beginning'    => $this->native_beginning,
			'native_owner'        => $this->native_owner,
			'exact_install'       => $this->exact_install,
		);
		$on_lost    = function (): void {
			$this->discovery->clear_discovery_snapshot( $this->status, $this->discovery_snapshot );
		};

		$this->offer_projection = new NativeOfferProjection( $this->installed_identity, $this->update_uri, $this->policy, $this->selected_runtime_state, $this->operation_guard, $this->descriptor_admission, $live_state, $this->ensure_headers_loaded( ... ), $on_lost, $this->token( ... ) );
		$this->discovery        = new NativeDiscoveryCoordinator( $this->installed_identity, $this->update_uri, $this->policy, $this->native_discovery_reuse, $this->selected_runtime_state, $this->operation_guard, $this->descriptor_admission, $this->offer_projection, $live_state, $this->ensure_headers_loaded( ... ), $this->diagnose( ... ), self::observe_check( ... ) );
		$this->archive_handoff  = new NativeArchiveHandoff(
			$this->installed_directory,
			$this->installed_identity,
			$this->update_uri,
			$this->policy,
			$this->archive_store,
			$this->pending_install,
			$this->updater_lock,
			$this->operation_guard,
			$this->native_mutation_begin,
			$this->offer_projection,
			$this->discovery,
			$live_state,
			$this->ensure_headers_loaded( ... ),
			$this->acquire_mutation_lock( ... ),
			$this->start_native_attempt( ... ),
			$this->observe_wordpress_error( ... ),
			$this->schedule_finalization( ... ),
			$this->begin_native_mutation( ... ),
			$this->admit_theme_error_bridge( ... ),
			$this->verify_installed_package( ... ),
			$this->finalize_pending_install( ... ),
			$this->clear_pending( ... ),
			$this->disarm_exact_install( ... ),
			$this->fail_pending( ... ),
			$this->failure( ... ),
			$this->diagnose( ... ),
			self::is_observer_error( ... ),
			$this->report_cleanup_failure( ... ),
			$this->acquire_owned_archive( ... )
		);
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
		$validated = NativeTargetValidator::validate_configuration_inputs( $configuration, $target_binding, $archive_policy, null !== $header_loader );
		if ( null === $validated ) {
			return null;
		}
		return new self(
			$configuration['target_type'],
			$configuration['installed_directory'],
			$configuration['installed_package_identity'],
			$validated['uri'],
			$configuration['policy'],
			$configuration['headers'],
			$validated['binding_facts'],
			$validated['binding_hash'],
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
		return NativeTargetValidator::normalize_target_binding( $value );
	}

	/**
	 * @internal Asserts a release descriptor matches the bound target facts.
	 * @param TargetBinding $binding
	 */
	public static function assert_descriptor_binding( IdentityDescriptor $descriptor, array $binding ): IdentityDescriptor {
		return NativeTargetValidator::assert_descriptor_binding( $descriptor, $binding );
	}

	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate URL without WordPress helpers.
		$host = parse_url( $this->update_uri, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return;
		}

		$prefix = 'plugin' === $this->target_type ? 'update_plugins_' : 'update_themes_';
		add_filter( $prefix . strtolower( $host ), array( $this, 'filter_update' ), 10, 4 );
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

	public function filter_cached_update( mixed $transient ): mixed {
		return $this->offer_projection->filter_cached_update( $transient, $this->status );
	}

	/** Keep metadata advisories out of the native cache and request-authorised releases out of storage. */
	public function filter_store_update( mixed $transient ): mixed {
		return $this->offer_projection->filter_store_update( $transient, $this->status );
	}

	/**
	 * @param array<string,mixed>|false $update
	 * @param array<string,mixed>       $package_data
	 * @param list<string>              $locales
	 */
	public function filter_update( mixed $update, array $package_data, string $package_identity, array $locales ): mixed {
		unset( $locales );
		return $this->discovery->filter_update( $update, $package_data, $package_identity, $this->status, $this->descriptor, $this->discovery_snapshot );
	}

	/** Authorizes one exact verified release for this request (older only when $older_intended is true). */
	public function filter_offer_release( mixed $result, mixed $target_type, mixed $installed_identity, mixed $release_identity, mixed $tag, mixed $older_intended = false ): mixed {
		return $this->offer_projection->filter_offer_release(
			$result,
			$target_type,
			$installed_identity,
			$release_identity,
			$tag,
			$older_intended,
			$this->native_beginning || null !== $this->native_owner || $this->pending_install->active(),
			self::LEGACY_TOKEN_PREFIX,
			$this->status,
			$this->report_cleanup_failure( ... )
		);
	}

	/** Requires the host's confirmed inspection and installed header on every exact-install call. */
	public function filter_install_exact_release( mixed $result, mixed $target_type, mixed $installed_identity, mixed $release_identity, mixed $tag, mixed $expected_version, mixed $older_intended = false, mixed $confirmation = null ): mixed {
		$outcome = $this->archive_handoff->handle_exact_install( $result, $target_type, $installed_identity, $release_identity, $tag, $expected_version, $older_intended, $confirmation, $this->status, $this->discovery_snapshot, $this->exact_install );
		return $outcome['matched'] ? $this->exact_report( $outcome['code'], $outcome['exact'] ) : $result;
	}

	/** Read-only release check that reports facts without mutating transients or install state. */
	public function filter_check_releases( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		$busy = null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active();
		return $this->discovery->filter_check_releases( $result, $target_type, $installed_identity, $busy, $this->status, $this->descriptor, $this->discovery_snapshot );
	}

	/** Single-target release refresh that updates or evicts only this target's cached offer. */
	public function filter_refresh_target( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) || ! $this->live() ) {
			return $result;
		}
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->discovery->check_report( $this->status, 'runtime_busy', false, true );
		}
		$this->offer_projection->reset_for_refresh();
		$this->preserved_incoming_error = null;
		$this->diagnostics              = array();
		$this->descriptor               = null;
		if ( null !== $this->header_loader ) {
			$this->headers             = null;
			$this->header_failure_code = null;
		}
		return $this->discovery->refresh_single_target( $this->status, $this->descriptor, $this->discovery_snapshot );
	}

	public function filter_plugin_information( mixed $result, string $action, mixed $arguments ): mixed {
		return $this->offer_projection->filter_plugin_information( $result, $action, $arguments, $this->discovery, $this->status, $this->descriptor, $this->discovery_snapshot );
	}

	public function filter_auto_update( ?bool $update, mixed $item ): ?bool {
		return $this->offer_projection->filter_auto_update( $update, $item, $this->discovery, $this->status );
	}

	public function capture_package_options( mixed $options ): mixed {
		if ( null === $this->exact_install && $this->archive_handoff->has_disarmed_temp_restores() ) {
			// Prune any prior pre-move entry before a subsequent item on the same upgrader can move the same slug into $temp_backups.
			$this->prune_disarmed_temp_restores();
		}
		$extra = is_array( $options ) && is_array( $options['hook_extra'] ?? null ) ? $options['hook_extra'] : null;
		if ( null === $this->exact_install && is_array( $extra ) && NativeTargetValidator::matches_operation( $extra, $this->target_type, $this->installed_identity ) ) {
			$this->archive_handoff->reset_upgrader();
		}
		if ( ! $this->live() ) {
			return $options;
		}
		$is_multi = is_array( $options ) && true === ( $options['is_multi'] ?? false );
		if ( $is_multi && is_array( $extra ) && is_string( $extra[ $this->target_type ] ?? null ) ) {
			$this->settle_unobserved_bulk_unpack_failure();
		}
		if ( is_array( $extra ) && NativeTargetValidator::matches_operation( $extra, $this->target_type, $this->installed_identity ) ) {
			$this->discovery->begin_operation( $this->target_type );
			$this->queued_multi_run = $is_multi;
		}
		return $options;
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_pre_download( mixed $reply, string $package, mixed $upgrader, array $hook_extra ): mixed {
		if ( ! NativeTargetValidator::matches_target_identity( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			return $reply;
		}
		$this->preserved_incoming_error = null;
		return $this->archive_handoff->pre_download( $reply, $package, $upgrader, $hook_extra, $this->status, $this->descriptor, $this->attempt_descriptor, $this->discovery_snapshot, $this->queued_multi_run );
	}

	/** @param list<string> $needed_dirs */
	public function filter_pre_unzip_file( mixed $pre, string $file, string $destination, array $needed_dirs, float $required_space ): mixed {
		unset( $destination, $needed_dirs, $required_space );
		return $this->archive_handoff->pre_unzip_file( $pre, $file, $this->status, $this->descriptor, $this->discovery_snapshot );
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_source_selection( mixed $source, string $remote_source, mixed $upgrader, array $hook_extra ): mixed {
		unset( $remote_source );
		return $this->archive_handoff->source_selection( $source, $upgrader, $hook_extra, $this->status, $this->descriptor, $this->discovery_snapshot, $this->preserved_incoming_error );
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_pre_install( mixed $response, array $hook_extra ): mixed {
		return $this->archive_handoff->pre_install( $response, $hook_extra, $this->status, $this->descriptor, $this->discovery_snapshot, $this->preserved_incoming_error );
	}

	/** @param array<string,mixed> $hook_extra */
	public function capture_install_package_result( mixed $result, array $hook_extra ): mixed {
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) || null !== $this->exact_install?->finalization ) {
			return $result;
		}
		$shutdown_prune = array( $this, 'prune_disarmed_temp_restores' );
		if ( $result instanceof \WP_Error ) {
			$this->archive_handoff->maybe_disarm_pre_move_temp_backup( $this->exact_install, $result, $hook_extra, $shutdown_prune );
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
			$outgoing = $this->fail_pending( 'runtime_liveness_lost' );
			$this->archive_handoff->maybe_disarm_pre_move_temp_backup( $this->exact_install, $outgoing, $hook_extra, $shutdown_prune );
			return $outgoing;
		}
		if ( null !== $this->native_owner && ( $result instanceof \WP_Error || false === $result ) ) {
			$this->pending_install->capture_install_result( $result );
		}
		if ( ! $this->pending_install->active() || $result instanceof \WP_Error || false === $result ) {
			if ( $result instanceof \WP_Error ) {
				$wordpress_code = RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() );
				try {
					$outgoing = $this->failure( 'unverified_install_result', true, null !== $wordpress_code ? 'core_install_error' : 'unverified_install_result', $wordpress_code, wordpress_code: $wordpress_code );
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
			$outgoing = $this->fail_pending( 'unverified_install_result', false, 'install_result_missing' );
			$this->archive_handoff->maybe_disarm_pre_move_temp_backup( $this->exact_install, $outgoing, $hook_extra, $shutdown_prune );
			return $outgoing;
		}
		if ( ! $this->pending_install->capture_install_result( $result ) ) {
			$outgoing = $this->fail_pending( 'unverified_install_result' );
			$this->archive_handoff->maybe_disarm_pre_move_temp_backup( $this->exact_install, $outgoing, $hook_extra, $shutdown_prune );
			return $outgoing;
		}
		if ( $this->pending_install->multi_run() && $this->lock_owned && $this->lock_multi_run && null !== $this->lock_token ) {
			$this->updater_lock->mark_multi_run_settled( $this->lock_token );
		}
		return $result;
	}

	/** @param array<string,mixed> $hook_extra */
	public function restore_theme_error_result( mixed $upgrader, array $hook_extra ): void {
		if ( ! $upgrader instanceof \Theme_Upgrader || $upgrader !== $this->theme_error_upgrader || ! NativeTargetValidator::matches_completion( $hook_extra, $this->target_type, $this->installed_identity ) ) {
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
		if ( null === $this->exact_install && $this->archive_handoff->has_disarmed_temp_restores() ) {
			$this->prune_disarmed_temp_restores( $upgrader instanceof \WP_Upgrader ? $upgrader : null );
		}
		if ( null !== $this->exact_install ) {
			$field = 'plugin' === $this->target_type ? 'plugins' : 'themes';
			if ( $this->exact_install->upgrader !== $upgrader || array( $this->installed_identity ) !== ( $hook_extra[ $field ] ?? array( $hook_extra[ $this->target_type ] ?? null ) ) ) {
				return;
			}
		}
		if ( ( null !== $this->native_owner || $this->live() ) && NativeTargetValidator::matches_completion( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			$this->discovery->clear_discovery_snapshot( $this->status, $this->discovery_snapshot );
			if ( true === ( $hook_extra['bulk'] ?? false ) && $this->settle_unobserved_bulk_unpack_failure() ) {
				return;
			}
			$this->pending_install->observe_completion();
		}
	}

	/** @param array<string,mixed> $results */
	public function observe_automatic_results( array $results ): void {
		if ( null === $this->exact_install && $this->archive_handoff->has_disarmed_temp_restores() ) {
			$this->prune_disarmed_temp_restores();
		}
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
			if ( ! $this->discovery->descriptor_admitted( $descriptor, $this->status ) ) {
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
				$this->native_outcome = 'verified_success';
				$this->offer_projection->clear_displaced_ordinary_offer();
				$this->headers = $this->offer_projection->sync_installed_headers( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) );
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

	/** Prunes only disarmed pre-move entries from WP_Upgrader::$temp_restores, preserving any genuine post-move bulk restores. */
	public function prune_disarmed_temp_restores( ?\WP_Upgrader $upgrader = null ): void {
		$this->archive_handoff->prune_disarmed_temp_restores( array( $this, 'prune_disarmed_temp_restores' ), $upgrader );
	}

	/** @return list<string> */
	public function diagnostics(): array {
		if ( array() === $this->diagnostics && null !== $this->header_failure_code ) {
			return array( $this->native_failure_code( $this->header_failure_code, 'runtime_package_identity_invalid' ) );
		}
		return $this->diagnostics;
	}

	/** @return array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null,last_native_outcome:array<string,mixed>|null} */
	public function status(): array {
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
		$this->offer_projection->reset_for_refresh();
		$this->preserved_incoming_error = null;
		if ( ! $this->live() ) {
			$this->clear_pending();
			return false;
		}
		$this->diagnostics = array();
		$this->status      = NativeDiscoveryCoordinator::empty_status();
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
		$this->discovery->clear_discovery_snapshot( $this->status, $this->discovery_snapshot );
		$this->queued_multi_run = false;
		$this->clear_pending();
		// WordPress caches the whole update check in this site transient and answers from it
		// for up to twelve hours, so without this the next check would never reach the provider.
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( $this->transient_name() );
		}
		return true;
	}

	private function register_raw_host_hook( ?string $raw_update_uri = null ): void {
		$candidate_uri = $raw_update_uri ?? ( is_array( $this->headers ) ? $this->headers['UpdateURI'] : null );
		if ( ! is_string( $candidate_uri ) || '' === $candidate_uri ) {
			return;
		}
		$hook = NativeTargetValidator::raw_host_hook_name( $this->update_uri, $candidate_uri, $this->target_type );
		if ( null !== $hook && ! isset( $this->registered_raw_host_hooks[ $hook ] ) ) {
			add_filter( $hook, array( $this, 'filter_update' ), 10, 4 );
			$this->registered_raw_host_hooks[ $hook ] = true;
		}
	}

	private function transient_name(): string {
		return 'plugin' === $this->target_type ? 'update_plugins' : 'update_themes';
	}

	private function disarm_exact_install(): void {
		if ( $this->exact_install?->lease_claimed && $this->shutdown_scheduled ) {
			remove_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX );
			$this->shutdown_scheduled = false;
		}
		$this->exact_install = null;
	}

	/** @return array{status:string,code:string,version:?string,relationship:?string,finalization_pending:bool,finalization:?Finalization} */
	private function exact_report( string $code, ?ExactInstallInvocation $exact = null ): array {
		return NativeArchiveHandoff::exact_report( $code, $exact, $this->exact_install );
	}

	/**
	 * @param OwnedCopy|null      $owned
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	private function acquire_owned_archive( IdentityDescriptor $descriptor, ?array &$owned, ?ExactInstallInvocation $exact = null, ?string &$failure_reason = null, ?string &$failure_detail = null, ?array &$fault = null ): ?string {
		return $this->archive_handoff->acquire_owned_archive( $descriptor, $owned, $exact, $failure_reason, $failure_detail, $fault );
	}

	private function start_native_attempt( IdentityDescriptor $descriptor ): void {
		$this->attempt_descriptor = $descriptor;
		$this->attempt_outcome    = array(
			'outcome'        => 'uncertain',
			'source'         => 'release_updater',
			'wordpress_code' => null,
		);
	}

	/** Settles a standalone bulk item whose unpack failed before installation started so later bulk targets proceed. */
	private function settle_unobserved_bulk_unpack_failure(): bool {
		if ( ! $this->lock_multi_run || ! $this->pending_install->active() || $this->pending_install->staging_verified() || $this->pending_install->install_result_captured() ) {
			return false;
		}
		$this->fail_pending( 'outcome_uncertain' );
		return true;
	}

	private function observe_wordpress_error( mixed $result ): void {
		if ( null === $this->attempt_outcome || ! $result instanceof \WP_Error || self::is_owned_wp_error( $result ) ) {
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

	private function verify_installed_package( IdentityDescriptor $descriptor ): bool {
		$result      = $this->pending_install->install_result();
		$destination = is_array( $result ) ? ( $result['destination'] ?? null ) : null;
		if (
			! is_string( $destination )
			|| ! $this->pending_install->staging_verified()
			|| ! $this->pending_install->matches_descriptor( $descriptor )
			|| ! $this->archive_handoff->verify_mutation_lock( $this->lock_token )
			|| ! $this->installed_destination_matches( $destination )
		) {
			return false;
		}
		return $this->matches_staged_metadata( $destination, (string) $descriptor->to_array()['version'], true )
			&& $this->installed_destination_matches( $destination );
	}

	/** @phpstan-impure The filesystem destination may change between observations. */
	private function installed_destination_matches( string $destination ): bool {
		return NativeTargetValidator::installed_destination_matches( $destination, $this->installed_directory, $this->target_type, $this->installed_identity );
	}

	/** @phpstan-impure The runtime and host authority can change during callbacks. */
	private function live(): bool {
		return $this->discovery->is_live( $this->status, $this->discovery_snapshot );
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
			return $this->live() && $this->pending_install->staging_verified() && $proof === $this->pending_install->archive_proof() && $this->archive_handoff->verify_mutation_lock( $this->lock_token );
		} catch ( \Throwable ) {
			return false;
		} finally {
			$this->native_beginning = false;
		}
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
		$loaded = NativeTargetValidator::load_headers( $this->header_loader, $this->target_type, $this->update_uri, $this->target_binding );
		if ( ! $loaded['ok'] ) {
			$this->header_failure_code = $loaded['code'];
			if ( $this->registered && is_string( $loaded['raw_update_uri'] ) ) {
				$this->register_raw_host_hook( $loaded['raw_update_uri'] );
			}
			return false;
		}
		$this->headers                          = $loaded['headers'];
		$this->target_binding                   = $loaded['target_binding'];
		$this->binding_hash                     = $loaded['binding_hash'];
		$this->archive_policy['metadata_name']  = $loaded['headers']['Name'];
		$this->archive_policy['theme_template'] = $loaded['template'];
		if ( $this->registered ) {
			$this->register_raw_host_hook();
		}
		return true;
	}

	private function matches_staged_metadata( string $source, string $expected_version, bool $allow_registered_plugin_path = false ): bool {
		return NativeTargetValidator::matches_staged_metadata( $source, $expected_version, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, $allow_registered_plugin_path );
	}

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

	private function token( IdentityDescriptor $descriptor, string $prefix = self::METADATA_TOKEN_PREFIX ): ?string {
		return UpdateTransientMetadataCache::encode_token( $descriptor, $this->binding_hash, $prefix );
	}

	/**
	 * Guard Theme_Upgrader result-array error bridge (cf. Core #27365).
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
		$this->discovery->clear_discovery_snapshot( $this->status, $this->discovery_snapshot );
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
					$released = $lock_multi ? $this->updater_lock->release_multi_run( $lock_token ) : $this->updater_lock->release( $lock_token );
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
				$released = $lock_multi ? $this->updater_lock->release_multi_run( $lock_token ) : $this->updater_lock->release( $lock_token );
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
		}
		$this->diagnostics[]          = $code;
		$this->status['failure_code'] = 'update_completed' === $code ? null : $code;
		return $return_value;
	}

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
		$diagnostic = NativeFailureCatalog::diagnostic_fallback( $code );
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
		return class_exists( '\\WP_Error' ) ? new \WP_Error( 'ran_wp_release_updater_' . $code, NativeFailureCatalog::failure_message( $code ), $data ) : false;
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
					'stage'              => $stage ?? NativeFailureCatalog::default_failure_stage( $code ),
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
}
