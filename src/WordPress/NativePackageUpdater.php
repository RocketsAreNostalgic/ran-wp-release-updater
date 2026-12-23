<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\FailureText;
use RAN\WPReleaseUpdater\V1\Dependency\TargetWorkingCopy;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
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
 * @phpstan-type CheckReport array{status:string,reason:string,policy:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version?:string|null,candidate_validation_code:string|null,offered:bool}
 * @phpstan-type NativeStatus array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null}
 */
final class NativePackageUpdater {
	private const LEGACY_TOKEN_PREFIX               = NativeOfferProjection::LEGACY_TOKEN_PREFIX;
	private const METADATA_TOKEN_PREFIX             = NativeOfferProjection::METADATA_TOKEN_PREFIX;
	private const EXACT_TOKEN_PREFIX                = NativeOfferProjection::EXACT_TOKEN_PREFIX;
	private const MAX_DIAGNOSTICS                   = 16;
	private const PRESERVED_DISCOVERY_FAILURE_CODES = array(
		'rate_limited',
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'plan_feature_unavailable',
	);
	/** @var NativeStatus */
	private const EMPTY_STATUS = array(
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

	private bool $registered = false;
	/** @var array<string,bool> */
	private array $registered_raw_host_hooks            = array();
	private ?IdentityDescriptor $descriptor             = null;
	private ?string $lock_token                         = null;
	private bool $lock_owned                            = false;
	private bool $lock_multi_run                        = false;
	private bool $lock_deferred_to_shutdown             = false;
	private bool $queued_multi_run                      = false;
	private bool $shutdown_scheduled                    = false;
	private int $discovery_epoch                        = 0;
	/** @var list<string> */ private array $diagnostics = array();
	/** @var NativeStatus */
	private array $status = self::EMPTY_STATUS;
	/** @var array{outcome:string,source:string,wordpress_code:string|null,release_identity:string,version:string,last_observed_step:string|null,recorded_at:int}|null */
	private ?array $last_native_outcome = null;
	/** @var array{descriptor:IdentityDescriptor,installed:string}|null */
	private ?array $discovery_snapshot = null;
	private OwnedArchiveStore $archive_store;
	private PendingInstallState $pending_install;
	private WordPressUpdaterLock $updater_lock;
	private NativeOfferProjection $offer_projection;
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
	private ?\WP_Upgrader $temp_backup_upgrader    = null;
	/** @var array<string,mixed>|null */
	private ?array $pending_temp_backup = null;
	/** @var list<array{upgrader:?\WP_Upgrader,backup:array<string,mixed>}> */
	private array $disarmed_temp_restores      = array();
	private bool $temp_backup_disarm_scheduled = false;
	private bool $crash_guard_scheduled        = false;

	/**
	 * @param array<string,string>|null                                        $headers
	 * @param TargetBinding                                                    $target_binding
	 * @param array<string,mixed>                                              $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 * @param array{icons?:array<string,string>,banners?:array<string,string>} $details_assets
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
		?callable $header_loader = null,
		private array $details_assets = array()
	) {
		$this->archive_store            = new OwnedArchiveStore();
		$this->pending_install          = new PendingInstallState();
		$this->updater_lock             = new WordPressUpdaterLock( $wpdb );
		$this->offer_projection         = new NativeOfferProjection( $this->installed_identity, $this->update_uri );
		$this->operation_guard          = null === $operation_guard ? null : \Closure::fromCallable( $operation_guard );
		$this->native_mutation_begin    = null === $native_mutation_begin ? null : \Closure::fromCallable( $native_mutation_begin );
		$this->native_mutation_complete = null === $native_mutation_complete ? null : \Closure::fromCallable( $native_mutation_complete );
		$this->descriptor_admission     = null === $descriptor_admission ? null : \Closure::fromCallable( $descriptor_admission );
		$this->header_loader            = null === $header_loader ? null : \Closure::fromCallable( $header_loader );
	}

	/**
	 * @param array<string,mixed>                                              $configuration
	 * @param array<string,mixed>                                              $target_binding
	 * @param array<string,mixed>                                              $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 * @param array{icons?:array<string,string>,banners?:array<string,string>} $details_assets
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
		?callable $header_loader = null,
		array $details_assets = array()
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
			$header_loader,
			$details_assets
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
		if ( $this->offer_projection->has_authorized_offer() && $this->live() ) {
			$projected = $this->offer_projection->project_authorized_offer( $transient, $this->target_type, $this->binding_hash, $this->target_binding );
			if ( null !== $projected ) {
				return $projected;
			}
		}
		if ( ! is_object( $transient ) || ! is_array( $transient->response ?? null ) || ! array_key_exists( $this->installed_identity, $transient->response ) ) {
			$property = NativeOfferProjection::CACHE_PROPERTY;
			if (
				! is_object( $transient )
				|| ! NativeOfferProjection::supports_metadata_cache( $transient )
				|| ! is_array( $transient->$property ?? null )
				|| ! SelectedRuntimeState::direct_filesystem_available()
			) {
				return $transient;
			}
			$cached = $this->valid_metadata_offer( $transient->{$property}[ $this->installed_identity ] ?? null );
			return null !== $cached ? $this->offer_projection->project_metadata_entry( $transient, $cached ) : $transient;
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
		$descriptor = $this->offer_projection->cached_descriptor( $transient, $this->binding_hash, $this->target_binding );
		if (
			! $descriptor instanceof IdentityDescriptor
			|| ! $this->live()
			|| ! $this->descriptor_admitted( $descriptor )
			|| ! NativeTargetValidator::newer_than_installed( $descriptor, NativeTargetValidator::loaded_headers( $this->headers )['Version'] )
		) {
			unset( $transient->response[ $this->installed_identity ] );
		}
		return $transient;
	}

	/** Keep metadata advisories out of the native cache and request-authorised releases out of storage. */
	public function filter_store_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$can_store_metadata = $this->offer_projection->needs_storage_permission( $transient )
			&& $this->live()
			&& ! $this->policy_blocked();
		$should_prune       = $this->offer_projection->prepare_transient_for_storage(
			$transient,
			$this->binding_hash,
			$this->target_binding,
			NativeTargetValidator::loaded_headers( $this->headers )['Version'],
			$can_store_metadata
		);
		if ( $should_prune ) {
			$property = NativeOfferProjection::CACHE_PROPERTY;
			if (
				NativeOfferProjection::supports_metadata_cache( $transient )
				&& is_array( $transient->$property ?? null )
				&& array_key_exists( $this->installed_identity, $transient->$property )
				&& null === $this->valid_metadata_offer( $transient->{$property}[ $this->installed_identity ] )
			) {
				$this->offer_projection->forget_metadata( $transient );
				$this->offer_projection->forget_etag( $transient );
			}
		}
		return $transient;
	}

	/**
	 * @param array<string,mixed>|false $update
	 * @param array<string,mixed>       $package_data
	 * @param list<string>              $locales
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
			$this->status = self::EMPTY_STATUS;
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return null === $this->operation_guard ? $result : false;
		}
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		return null !== $this->operation_guard && ! $this->live() ? false : $result;
	}

	/** Authorizes one exact verified release for this request (older only when $older_intended is true). */
	public function filter_offer_release( mixed $result, mixed $target_type, mixed $installed_identity, mixed $release_identity, mixed $tag, mixed $older_intended = false ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		if ( null !== $this->exact_install ) {
			return self::offer_report( 'runtime_busy' );
		}
		$this->offer_projection->clear_authorized_offer();
		if ( ! $this->live() ) {
			return $result;
		}
		$previous = $this->status;
		try {
			return $this->authorize_release(
				is_string( $release_identity ) ? $release_identity : '',
				is_string( $tag ) ? $tag : '',
				true === $older_intended
			);
		} finally {
			// Authorising is not a check: native status stays as the last native check left it.
			$this->status = $previous;
		}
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
		$pre_error = match ( true ) {
			$this->policy_blocked() => 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off',
			null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() || doing_action( 'shutdown' ) => 'runtime_busy',
			! is_string( $release_identity ) || '' === $release_identity || ! is_string( $tag ) || '' === $tag || ! is_string( $expected_version ) || null === ReleaseVersion::normalize( $expected_version ) => 'invalid_release',
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			TargetWorkingCopy::is_working_copy( $this->installed_directory ) => 'target_is_working_copy',
			! $this->ensure_headers_loaded() => $this->header_failure_code ?? 'runtime_package_identity_invalid',
			default => null,
		};
		if ( null !== $pre_error ) {
			return $this->exact_report( $pre_error );
		}
		$installed = NativeTargetValidator::bound_package_version( $this->installed_directory, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, true );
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
			} elseif ( ! $this->pending_install->active() || ( $exact->restore_executed && ! $exact->restore_failed ) ) {
				if ( $exact->lease_claimed && null === $exact->finalization ) {
					$this->clear_pending( true, $exact->restore_executed && ! $exact->restore_failed );
				}
				$this->disarm_exact_install();
			}
		}
		return $this->exact_report( $code, $exact );
	}

	/** Read-only release check that reports facts without mutating transients or install state. */
	public function filter_check_releases( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		$previous            = $this->status;
		$previous_descriptor = $this->descriptor;
		$snapshot            = $this->discovery_snapshot;
		if ( ! $this->live() ) {
			return $result;
		}
		try {
			return $this->read_only_check();
		} finally {
			$this->restore_read_only_state( $previous, $previous_descriptor, $snapshot, true );
		}
	}

	/**
	 * Restores read-only check/modal state, dropping discovery state if runtime liveness was lost.
	 *
	 * @param NativeStatus                                               $previous_status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $previous_snapshot
	 */
	private function restore_read_only_state( array $previous_status, ?IdentityDescriptor $previous_descriptor, ?array $previous_snapshot = null, bool $restore_snapshot = false ): void {
		$this->status = $previous_status;
		if ( $this->live() ) {
			$this->descriptor = $previous_descriptor;
			if ( $restore_snapshot ) {
				$this->discovery_snapshot = $previous_snapshot;
			}
			return;
		}
		$this->descriptor                         = null;
		$this->status['offered_release_identity'] = null;
		$this->status['offered_version']          = null;
	}

	/** Single-target release refresh that updates or evicts only this target's cached offer. */
	public function filter_refresh_target( mixed $result, mixed $target_type, mixed $installed_identity ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) || ! $this->live() ) {
			return $result;
		}
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->check_report( 'runtime_busy', false, true );
		}
		$this->offer_projection->reset_for_refresh();
		$this->preserved_incoming_error = null;
		$this->diagnostics              = array();
		$this->descriptor               = null;
		if ( null !== $this->header_loader ) {
			$this->headers             = null;
			$this->header_failure_code = null;
		}
		return $this->refresh_single_target();
	}

	public function filter_plugin_information( mixed $result, string $action, mixed $arguments ): mixed {
		if (
			'plugin_information' !== $action
			|| ! is_object( $arguments )
			|| NativeTargetValidator::information_slug( $this->target_type, $this->installed_identity ) !== ( $arguments->slug ?? null )
			|| null !== $this->exact_install
			|| $this->policy_blocked()
			|| ! $this->live()
		) {
			return $result;
		}
		$previous_status     = $this->status;
		$previous_descriptor = $this->descriptor;
		try {
			$this->begin_operation();
			if ( ! SelectedRuntimeState::direct_filesystem_available() || ! $this->ensure_headers_loaded() ) {
				return $result;
			}
			$loaded = NativeTargetValidator::loaded_headers( $this->headers );
			$found  = $this->discover( $loaded['Version'] );
			if ( ! $found instanceof IdentityDescriptor || ! NativeTargetValidator::manual_eligible( $found ) ) {
				return $result;
			}
			$display = is_callable( array( $this->adapter, 'release_display_metadata' ) )
				? $this->adapter->release_display_metadata( $found->release_identity() )
				: array();
			$info    = PackageDetailsModal::build(
				$found,
				$this->target_type,
				$this->installed_identity,
				NativeOfferProjection::encode_token( $found, $this->binding_hash, self::METADATA_TOKEN_PREFIX ) ?? '',
				NativeTargetValidator::loaded_headers( $this->headers ),
				$this->offer_projection->remembered_headers_for( $found ),
				is_array( $display ) ? $display : array(),
				$this->details_assets
			);
			return $this->live() ? $info : false;
		} finally {
			$this->restore_read_only_state( $previous_status, $previous_descriptor );
		}
	}

	public function filter_auto_update( ?bool $update, mixed $item ): ?bool {
		if ( ! is_object( $item ) || ! NativeTargetValidator::matches_item_identity( $item, $this->target_type, $this->installed_identity ) ) {
			return $update;
		}
		if ( null !== $this->exact_install ) {
			return false;
		}
		if ( ! $this->live() ) {
			return null !== $this->operation_guard ? false : $update;
		}
		$this->begin_operation();
		if ( ! $this->ensure_headers_loaded() ) {
			return false;
		}
		$descriptor = NativeOfferProjection::parse_token( is_string( $item->package ?? null ) ? $item->package : '', $this->binding_hash, $this->target_binding );
		return SelectedRuntimeState::direct_filesystem_available()
			&& $descriptor instanceof IdentityDescriptor
			&& $this->descriptor_admitted( $descriptor )
			&& NativeTargetValidator::newer_than_installed( $descriptor, NativeTargetValidator::loaded_headers( $this->headers )['Version'] )
			&& NativeTargetValidator::automatic_eligible( $descriptor, $this->policy, $this->target_binding )
			&& $this->live();
	}

	public function capture_package_options( mixed $options ): mixed {
		if ( null === $this->exact_install && array() !== $this->disarmed_temp_restores ) {
			// Prune any prior pre-move entry before a subsequent item on the same upgrader can move the same slug into $temp_backups.
			$this->prune_disarmed_temp_restores();
		}
		$extra = is_array( $options ) && is_array( $options['hook_extra'] ?? null ) ? $options['hook_extra'] : null;
		if ( null === $this->exact_install && is_array( $extra ) && NativeTargetValidator::matches_operation( $extra, $this->target_type, $this->installed_identity ) ) {
			$this->temp_backup_upgrader = null;
			$this->pending_temp_backup  = null;
		}
		if ( ! $this->live() ) {
			return $options;
		}
		$is_multi = is_array( $options ) && true === ( $options['is_multi'] ?? false );
		if ( $is_multi && is_array( $extra ) && is_string( $extra[ $this->target_type ] ?? null ) ) {
			$this->settle_unobserved_bulk_unpack_failure();
		}
		if ( is_array( $extra ) && NativeTargetValidator::matches_operation( $extra, $this->target_type, $this->installed_identity ) ) {
			$this->begin_operation();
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
		if ( null !== $this->exact_install ) {
			return $this->exact_pre_download( $this->exact_install, $reply, $package, $upgrader, $hook_extra );
		}
		$this->temp_backup_upgrader = $upgrader instanceof \WP_Upgrader ? $upgrader : null;
		if ( str_starts_with( $package, self::EXACT_TOKEN_PREFIX ) ) {
			return $this->failure( 'unverified_pre_download', false, 'exact_token_unexpected' );
		}
		// Every download attempt for this target consumes the authorisation; a later attempt needs a new one.
		$held = $this->offer_projection->consume_authorized_fingerprint();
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
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			return false !== $reply && ! $reply instanceof \WP_Error ? $this->failure( 'unverified_pre_download_result', false ) : $reply;
		}
		$multi_run              = $this->queued_multi_run;
		$this->queued_multi_run = false;
		if ( false !== $reply && ! $reply instanceof \WP_Error ) {
			return $this->failure( 'unverified_pre_download_result', false );
		}
		$this->clear_pending();
		$working_copy = TargetWorkingCopy::is_working_copy( $this->installed_directory );
		if ( ! $this->ensure_headers_loaded() ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : ( $this->header_failure_code ?? 'unverified_pre_download' ), false );
		}
		$token      = NativeOfferProjection::parse_token( $package, $this->binding_hash, $this->target_binding );
		$authorized = $token instanceof IdentityDescriptor && null !== $held && hash_equals( $held, $token->fingerprint_value() );
		$pre_reason = match ( true ) {
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			! $token instanceof IdentityDescriptor => 'download_token_invalid',
			! $this->descriptor_admitted( $token ) => 'descriptor_admission_rejected',
			! NativeTargetValidator::download_version_admitted( $token, NativeTargetValidator::loaded_headers( $this->headers )['Version'], $authorized ) => 'download_version_not_admitted',
			! NativeTargetValidator::manual_eligible( $token ) => 'candidate_not_eligible',
			default => null,
		};
		if ( null !== $pre_reason || ! $token instanceof IdentityDescriptor ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : 'unverified_pre_download', false, $working_copy ? 'target_is_working_copy' : $pre_reason );
		}
		if ( ! $this->acquire_mutation_lock( $multi_run ) ) {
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
			return $this->fail_pending( $fresh, false, $refresh_reason, $refresh_detail, null, $refresh_fault );
		}
		/** @var OwnedCopy|null $owned */
		$owned          = null;
		$acquire_reason = null;
		$acquire_detail = null;
		$acquire_fault  = null;
		try {
			$failure = $this->acquire_owned_archive( $fresh, $owned, null, $acquire_reason, $acquire_detail, $acquire_fault );
		} catch ( \Throwable $error ) {
			if ( null !== $owned ) {
				$this->archive_store->remove( $owned['path'], $owned['directory'] );
			}
			$this->clear_pending( true, true, self::is_observer_error( $error ) );
			throw $error;
		}
		if ( null !== $failure || null === $owned ) {
			if ( null !== $owned ) {
				$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			}
			return $this->fail_pending( $failure ?? 'acquisition_identity_invalid', false, $acquire_reason, $acquire_detail, null, $acquire_fault );
		}
		/** @var OwnedCopy $owned */
		$identity = $owned['identity'];
		if ( ! $this->verify_mutation_lock() || ! $this->live() ) {
			$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			return $this->fail_pending( 'binding_fence_lost' );
		}
		try {
			if ( ! $this->archive_store->same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] ) ) {
				throw new InvalidArgumentException( 'The owned archive identity changed.' );
			}
			$proof = $this->validator->consume_receipt_proof( $owned['proof'], $fresh, $owned['sha256'], $owned['size'] );
		} catch ( \Throwable ) {
			$this->remove_owned_copy_or_report( $owned['path'], $owned['directory'] );
			return $this->fail_pending( 'acquisition_identity_invalid' );
		}
		$this->pending_install->begin( $owned['path'], $owned['directory'], $identity, $proof, multi_run: $multi_run );
		$this->schedule_finalization();
		return $owned['path'];
	}

	/** @param list<string> $needed_dirs */
	public function filter_pre_unzip_file( mixed $pre, string $file, string $destination, array $needed_dirs, float $required_space ): mixed {
		unset( $destination, $needed_dirs, $required_space );
		if ( ! $this->pending_install->active() || ! is_string( $this->pending_install->archive() ) || ! hash_equals( $this->pending_install->archive(), $file ) ) {
			return $pre;
		}
		if ( null !== $pre ) {
			if ( $pre instanceof \WP_Error ) {
				$this->observe_wordpress_error( $pre );
				$this->clear_pending();
				$this->preserved_incoming_error = $pre;
				return $pre;
			}
			return $this->fail_pending( 'unverified_pre_unzip_result' );
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$current = $this->descriptor;
		$proof   = $this->pending_install->archive_proof();
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->verify_mutation_lock()
			|| ! $current instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $current )
			|| ! is_array( $this->pending_install->archive_identity() )
			|| ! is_array( $proof )
			|| ! $this->archive_store->verify_digest_and_stat( $file, $current, $this->pending_install->archive_identity(), $proof['sha256'], $proof['size'] )
			|| ! $this->pending_install->matches_descriptor( $current )
		) {
			return $this->fail_pending( 'archive_changed_before_extraction' );
		}
		if ( ! class_exists( '\\ZipArchive' ) ) {
			return $this->fail_pending( 'archive_zip_extension_unavailable' );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY ) ) {
			return $this->fail_pending( 'archive_unreadable' );
		}
		$zip->close();
		if ( ! $this->live() || ! $this->pending_install->admit_extraction() ) {
			return $this->fail_pending( 'archive_changed_before_extraction' );
		}
		return null;
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_source_selection( mixed $source, string $remote_source, mixed $upgrader, array $hook_extra ): mixed {
		unset( $remote_source );
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			return $source;
		}
		if ( null === $this->exact_install && $upgrader instanceof \WP_Upgrader ) {
			$this->temp_backup_upgrader = $upgrader;
			$this->pending_temp_backup  = is_array( $hook_extra['temp_backup'] ?? null ) && array() !== $hook_extra['temp_backup']
				? $hook_extra['temp_backup']
				: null;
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
		$current = $this->descriptor;
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock()
			|| ! $current instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $current )
			|| ! $this->pending_install->matches_descriptor( $current )
			|| ! is_string( $source )
			|| ! $this->matches_staged_metadata( $source, (string) $current->to_array()['version'] )
		) {
			return $this->fail_pending( 'staged_package_identity_invalid' );
		}
		if ( ! $this->live() || ! $this->descriptor_admitted( $current ) ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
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
		if ( null !== $exact && NativeTargetValidator::bound_package_version( $this->installed_directory, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed', true );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			if ( null !== $exact ) {
				$exact->download_failure = 'target_is_working_copy';
			}
			$this->diagnose( 'target_is_working_copy', null, true );
			$this->clear_pending( true, true );
			return $this->failure( 'target_is_working_copy' );
		}
		$this->admit_theme_error_bridge( $upgrader, $hook_extra );
		if ( null === $this->exact_install && $upgrader instanceof \WP_Upgrader && null !== $this->pending_temp_backup && ! $this->crash_guard_scheduled && function_exists( 'add_action' ) ) {
			$this->crash_guard_scheduled = true;
			add_action( 'shutdown', array( $this, 'recover_aborted_temp_backup' ), 9, 0 );
		}
		return $source;
	}

	/** @param array<string,mixed> $hook_extra */
	public function filter_pre_install( mixed $response, array $hook_extra ): mixed {
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) ) {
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
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
			return $this->fail_pending( 'target_is_working_copy' );
		}
		$current = $this->descriptor;
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->extraction_admitted()
			|| ! $this->verify_mutation_lock()
			|| ! $current instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $current )
			|| ! $this->pending_install->matches_descriptor( $current )
		) {
			return $this->fail_pending( 'unverified_pre_install' );
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$exact = $this->exact_install;
		if ( null !== $exact && NativeTargetValidator::bound_package_version( $this->installed_directory, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, true ) !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed' );
		}
		return $response;
	}

	/** @param array<string,mixed> $hook_extra */
	public function capture_install_package_result( mixed $result, array $hook_extra ): mixed {
		if ( ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) || null !== $this->exact_install?->finalization ) {
			return $result;
		}
		if ( $result instanceof \WP_Error ) {
			$this->maybe_disarm_pre_move_temp_backup( $result, $hook_extra );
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
		if ( $result instanceof \WP_Error && NativeTargetValidator::is_owned_wp_error( $result ) ) {
			$this->clear_pending();
			return $result;
		}
		if ( null === $this->native_owner && ! $this->live() ) {
			if ( ! $this->pending_install->active() ) {
				return $result;
			}
			$outgoing = $this->fail_pending( 'runtime_liveness_lost' );
			$this->maybe_disarm_pre_move_temp_backup( $outgoing, $hook_extra );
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
					$upgrader->result = null;
					return $outgoing;
				}
				$this->clear_pending();
				return $outgoing;
			}
			$outgoing = $this->fail_pending( 'unverified_install_result', false, 'install_result_missing' );
			$this->maybe_disarm_pre_move_temp_backup( $outgoing, $hook_extra );
			return $outgoing;
		}
		if ( ! $this->pending_install->capture_install_result( $result ) ) {
			$outgoing = $this->fail_pending( 'unverified_install_result' );
			$this->maybe_disarm_pre_move_temp_backup( $outgoing, $hook_extra );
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
			&& null === $upgrader->result
			&& $upgrader->skin->result === $this->theme_error_outgoing
		) {
			$upgrader->result = $this->theme_error_original;
		}
		$this->disarm_theme_error_bridge();
	}

	/** @param array<string,mixed> $hook_extra */
	public function observe_completion( mixed $upgrader, array $hook_extra ): void {
		if ( null === $this->exact_install && array() !== $this->disarmed_temp_restores ) {
			$this->prune_disarmed_temp_restores( $upgrader instanceof \WP_Upgrader ? $upgrader : null );
		}
		if ( null !== $this->exact_install ) {
			$field = 'plugin' === $this->target_type ? 'plugins' : 'themes';
			if ( $this->exact_install->upgrader !== $upgrader || array( $this->installed_identity ) !== ( $hook_extra[ $field ] ?? array( $hook_extra[ $this->target_type ] ?? null ) ) ) {
				return;
			}
		}
		if ( ( null !== $this->native_owner || $this->live() ) && NativeTargetValidator::matches_completion( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			$this->clear_discovery_snapshot();
			if ( true === ( $hook_extra['bulk'] ?? false ) && $this->settle_unobserved_bulk_unpack_failure() ) {
				return;
			}
			$this->pending_install->observe_completion();
		}
	}

	/** @param array<string,mixed> $results */
	public function observe_automatic_results( array $results ): void {
		if ( null === $this->exact_install && array() !== $this->disarmed_temp_restores ) {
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
				$this->native_outcome = 'verified_success';
				$this->offer_projection->clear_displaced_ordinary_offer();
				$this->headers = $this->offer_projection->sync_installed_headers( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) );
				NativeOfferProjection::record_install_success( $this->target_type, $this->installed_identity, (string) $descriptor->to_array()['version'] );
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

	/** Restores this target's moved Core temp backup at shutdown:9 if a mid-copy abort bypassed Core's shutdown:10 restore scheduling. */
	public function recover_aborted_temp_backup(): void {
		$this->crash_guard_scheduled = false;
		if (
			null !== $this->exact_install
			|| ! $this->pending_install->active()
			|| ! $this->pending_install->staging_verified()
			|| $this->pending_install->install_result_captured()
			|| ! $this->temp_backup_upgrader instanceof \WP_Upgrader
			|| null === $this->pending_temp_backup
		) {
			return;
		}
		ExactInstallInvocation::restore_unscheduled_temp_backups( $this->temp_backup_upgrader, $this->pending_temp_backup );
	}

	/** Prunes only disarmed pre-move entries from WP_Upgrader::$temp_restores, preserving any genuine post-move bulk restores. */
	public function prune_disarmed_temp_restores( ?\WP_Upgrader $upgrader = null ): void {
		if ( array() === $this->disarmed_temp_restores ) {
			return;
		}
		$on_shutdown = function_exists( 'doing_action' ) && doing_action( 'shutdown' );
		$remaining   = array();
		$grouped     = array();
		$unscoped    = array();
		foreach ( $this->disarmed_temp_restores as $entry ) {
			$owner = $entry['upgrader'];
			if ( null !== $upgrader && null !== $owner && $owner !== $upgrader ) {
				$remaining[] = $entry;
				continue;
			}
			if ( $owner instanceof \WP_Upgrader ) {
				$id = spl_object_id( $owner );
				if ( ! isset( $grouped[ $id ] ) ) {
					$grouped[ $id ] = array(
						'upgrader' => $owner,
						'backups'  => array(),
					);
				}
				$grouped[ $id ]['backups'][] = $entry['backup'];
			} else {
				$unscoped[] = $entry['backup'];
			}
		}
		foreach ( $grouped as $group ) {
			self::prune_upgrader_temp_restores( $group['upgrader'], $group['backups'] );
		}
		if ( array() !== $unscoped ) {
			$candidates = null !== $upgrader ? array( $upgrader ) : self::shutdown_restore_upgraders();
			foreach ( $candidates as $candidate ) {
				self::prune_upgrader_temp_restores( $candidate, $unscoped );
			}
		}
		$this->disarmed_temp_restores = $on_shutdown ? array() : $remaining;
		if ( array() === $this->disarmed_temp_restores && $this->temp_backup_disarm_scheduled ) {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', array( $this, 'prune_disarmed_temp_restores' ), 9 );
			}
			$this->temp_backup_disarm_scheduled = false;
		}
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
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->lock_deferred_to_shutdown ) {
			return false;
		}
		$this->offer_projection->reset_for_refresh();
		$this->preserved_incoming_error = null;
		if ( ! $this->live() ) {
			$this->clear_pending();
			return false;
		}
		$this->diagnostics = array();
		$this->status      = self::EMPTY_STATUS;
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
		// Evict only this target's cached offer, checked entry, metadata, and ETag without clearing peer plugins.
		$this->offer_projection->evict_for_refresh( $this->target_type );
		return true;
	}

	private function token( IdentityDescriptor $descriptor, string $prefix = self::LEGACY_TOKEN_PREFIX ): ?string {
		return NativeOfferProjection::encode_token( $descriptor, $this->binding_hash, $prefix );
	}

	/** @return array{offer:object|array<string,mixed>,checked:string}|null */
	private function valid_metadata_offer( mixed $cached ): ?array {
		if ( ! is_array( $cached ) || ! is_string( $cached['checked'] ?? null ) || ! $this->live() || $this->policy_blocked() ) {
			return null;
		}
		$entry   = $cached['offer'] ?? null;
		$package = NativeOfferProjection::entry_package( $entry );
		if (
			( 'plugin' === $this->target_type ? ! is_object( $entry ) || ! NativeOfferProjection::is_cloneable_object( $entry ) : ! is_array( $entry ) )
			|| ! is_string( $package )
			|| ! str_starts_with( $package, self::METADATA_TOKEN_PREFIX )
			|| ! $this->ensure_headers_loaded()
		) {
			return null;
		}
		$installed  = NativeTargetValidator::loaded_headers( $this->headers )['Version'];
		$descriptor = NativeOfferProjection::parse_token( $package, $this->binding_hash, $this->target_binding );
		if (
			null === $descriptor
			|| $installed !== $cached['checked']
			|| ! NativeTargetValidator::newer_than_installed( $descriptor, $installed )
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

	private function policy_blocked(): bool {
		return in_array( $this->policy, array( 'disabled', 'forced-off' ), true );
	}

	private function begin_operation(): void {
		if ( $this->selected_runtime_state instanceof SelectedRuntimeState ) {
			$this->selected_runtime_state->begin_operation( $this->target_type );
		}
	}

	private function clear_discovery_snapshot(): void {
		++$this->discovery_epoch;
		$this->discovery_snapshot                 = null;
		$this->status['offered_release_identity'] = null;
		$this->status['offered_version']          = null;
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

	/**
	 * Resolves cached offer validity on a 304 Not Modified response for both automatic and on-demand checks.
	 *
	 * @return array{action:'retry'|'offer'|'unchanged',descriptor:?IdentityDescriptor}
	 */
	private function resolve_not_modified_offer( string $installed, ?string $sent_offer_fingerprint ): array {
		$cached_descriptor = $this->offer_projection->cached_offer_for_not_modified( $this->target_type, $this->binding_hash, $this->target_binding, $installed );
		$valid_cached      = null !== $cached_descriptor
			&& $this->descriptor_admitted( $cached_descriptor )
			&& ( null === $sent_offer_fingerprint || hash_equals( $sent_offer_fingerprint, $cached_descriptor->fingerprint_value() ) );
		if (
			( null !== $sent_offer_fingerprint && ! $valid_cached )
			|| ( null === $sent_offer_fingerprint && null !== $cached_descriptor && ! $this->descriptor_admitted( $cached_descriptor ) )
		) {
			return array(
				'action'     => 'retry',
				'descriptor' => null,
			);
		}
		return null !== $cached_descriptor && $valid_cached
			? array(
				'action'     => 'offer',
				'descriptor' => $cached_descriptor,
			)
			: array(
				'action'     => 'unchanged',
				'descriptor' => null,
			);
	}

	/**
	 * @param array<string,mixed>    $package_data
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 * @param-out CheckFault|null    $check_fault
	 */
	private function checked_update(
		mixed $update,
		array $package_data,
		string &$reason,
		?string &$check_id,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): mixed {
		$installed              = is_string( $package_data['Version'] ?? null ) ? $package_data['Version'] : '';
		$runtime_uri            = is_string( $package_data['UpdateURI'] ?? null ) ? $package_data['UpdateURI'] : '';
		$evict_cached           = false;
		$sent_etag              = null;
		$received_etag          = null;
		$sent_offer_fingerprint = null;
		$found                  = $this->discover_offer( $installed, $runtime_uri, $reason, $check_id, false, $evict_cached, $newest_rejection, $check_fault, true, $sent_etag, $received_etag, $sent_offer_fingerprint );
		if ( null === $found && 'not_modified' === $reason ) {
			$not_modified = $this->resolve_not_modified_offer( $installed, $sent_offer_fingerprint );
			if ( 'retry' === $not_modified['action'] ) {
				// The offer this ETag vouched for is missing, invalid, or no longer admitted; clear the ETag and run one unconditional discovery.
				$this->offer_projection->evict_stored_etag( $this->target_type );
				$found = $this->discover_offer( $installed, $runtime_uri, $reason, $check_id, false, $evict_cached, $newest_rejection, $check_fault, false );
			} elseif ( 'offer' === $not_modified['action'] && null !== $not_modified['descriptor'] ) {
				$cached_descriptor = $not_modified['descriptor'];
				$token             = $this->token( $cached_descriptor, self::METADATA_TOKEN_PREFIX );
				if ( null !== $token ) {
					$this->status['offered_version']          = (string) $cached_descriptor->to_array()['version'];
					$this->status['offered_release_identity'] = $cached_descriptor->release_identity();
					return $this->offer_projection->offer_entry(
						$cached_descriptor,
						$token,
						NativeTargetValidator::automatic_eligible( $cached_descriptor, $this->policy, $this->target_binding ),
						$this->target_type,
						$this->binding_hash
					);
				}
				$this->offer_projection->evict_stored_etag( $this->target_type );
				$found = $this->discover_offer( $installed, $runtime_uri, $reason, $check_id, false, $evict_cached, $newest_rejection, $check_fault, false );
			}
		}
		if ( null === $found ) {
			return match ( true ) {
				'policy_disabled' === $reason, 'policy_forced_off' === $reason,
				'candidate_admission_rejected' === $this->status['candidate_validation_code'] => false,
				default => $update,
			};
		}
		$this->status['offered_version']          = (string) $found['descriptor']->to_array()['version'];
		$this->status['offered_release_identity'] = $found['descriptor']->release_identity();
		$reason                                   = 'update_available';
		return $this->offer_projection->offer_entry(
			$found['descriptor'],
			$found['token'],
			NativeTargetValidator::automatic_eligible( $found['descriptor'], $this->policy, $this->target_binding ),
			$this->target_type,
			$this->binding_hash
		);
	}

	/** @return CheckReport */
	private function read_only_check(): array {
		$reason           = 'unexpected_failure';
		$check_id         = null;
		$newest_rejection = null;
		$check_fault      = null;
		$this->status     = self::EMPTY_STATUS;
		if ( null !== $this->exact_install || $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return $this->check_report( 'runtime_busy' );
		}
		$headers_loaded                    = $this->ensure_headers_loaded();
		$installed                         = $headers_loaded ? NativeTargetValidator::loaded_headers( $this->headers )['Version'] : '';
		$this->status['installed_version'] = '' !== $installed ? $installed : null;
		if ( ! $headers_loaded || null === ReleaseVersion::normalize_header( $installed ) ) {
			$reason   = ! $headers_loaded && null !== $this->header_failure_code ? $this->header_failure_code : 'runtime_identity_invalid';
			$check_id = $this->start_check_observation();
		} elseif ( 'forced-off' === $this->policy ) {
			$reason   = 'policy_forced_off';
			$check_id = $this->start_check_observation();
		} else {
			$this->begin_operation();
			if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
				$reason   = 'filesystem_unsupported';
				$check_id = $this->start_check_observation();
			} else {
				$this->status['last_check'] = time();
				// Always discover afresh: a native snapshot must not answer, so every check is observed.
				$this->discovery_snapshot = null;
				$search_exhausted         = false;
				$found_descriptor         = $this->discover(
					$installed,
					$reason,
					function () use ( &$check_id ): void {
						$check_id = $this->start_check_observation();
					},
					$search_exhausted,
					$newest_rejection,
					$check_fault
				);
				if ( $found_descriptor instanceof IdentityDescriptor ) {
					$reason = NativeTargetValidator::manual_eligible( $found_descriptor ) ? 'newer_release_observed' : 'candidate_not_eligible';
				}
			}
		}
		if ( ! $this->live() ) {
			$this->status = self::EMPTY_STATUS;
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost' );
		}
		$report = $this->check_report( $reason, null, false, $newest_rejection );
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->live() ) {
			$this->status = self::EMPTY_STATUS;
			return $this->check_report( 'runtime_liveness_lost' );
		}
		return $report;
	}

	/** @return CheckReport */
	private function refresh_single_target(): array {
		$this->clear_discovery_snapshot();
		$reason                 = 'unexpected_failure';
		$check_id               = null;
		$offered                = false;
		$evict_cached           = false;
		$newest_rejection       = null;
		$check_fault            = null;
		$sent_etag              = null;
		$received_etag          = null;
		$sent_offer_fingerprint = null;
		$found                  = $this->discover_offer( null, null, $reason, $check_id, true, $evict_cached, $newest_rejection, $check_fault, true, $sent_etag, $received_etag, $sent_offer_fingerprint );
		if ( null === $found && 'not_modified' === $reason && $this->live() ) {
			$installed    = $this->status['installed_version'] ?? '';
			$not_modified = $this->resolve_not_modified_offer( $installed, $sent_offer_fingerprint );
			if ( 'retry' === $not_modified['action'] ) {
				$this->offer_projection->evict_stored_etag( $this->target_type );
				$found = $this->discover_offer( null, null, $reason, $check_id, true, $evict_cached, $newest_rejection, $check_fault, false, $sent_etag, $received_etag, $sent_offer_fingerprint );
			} elseif ( null !== $received_etag && $received_etag !== $sent_etag ) {
				$normalized_installed = ReleaseVersion::normalize_header( $installed );
				if ( is_string( $normalized_installed ) ) {
					$this->offer_projection->persist_etag_only( $this->target_type, $received_etag, $this->binding_hash, $normalized_installed, $sent_offer_fingerprint, NativeOfferProjection::runtime_version( $this->selected_runtime_state ) );
				}
			} else {
				$this->offer_projection->clear_pending_etag();
			}
		}
		if ( null !== $found && $this->live() ) {
			if (
				$this->offer_projection->upsert_target_offer(
					$found['descriptor'],
					$found['token'],
					$this->status['installed_version'] ?? '',
					$this->target_type,
					$this->policy,
					$this->binding_hash,
					$this->target_binding
				)
			) {
				$offered                                  = true;
				$this->status['offered_version']          = (string) $found['descriptor']->to_array()['version'];
				$this->status['offered_release_identity'] = $found['descriptor']->release_identity();
				$reason                                   = 'update_available';
			} else {
				$reason = 'unexpected_failure';
			}
		} elseif ( $this->live() && ( $evict_cached || in_array( $reason, array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ), true ) ) ) {
			if ( ! $this->offer_projection->evict_target_offer( $this->status['installed_version'] ?? '', $this->target_type ) ) {
				$reason = 'unexpected_failure';
			}
		}
		if ( ! $this->live() ) {
			$this->descriptor = null;
			$this->status     = self::EMPTY_STATUS;
			$this->complete_check_observation( $check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost', false );
		}
		$report = $this->check_report( $reason, $offered, false, $newest_rejection );
		$this->complete_check_observation( $check_id, $reason, $newest_rejection, $check_fault );
		if ( ! $this->live() ) {
			$this->descriptor = null;
			$this->status     = self::EMPTY_STATUS;
			return $this->check_report( 'runtime_liveness_lost', false );
		}
		return $report;
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @return CheckReport
	 */
	private function check_report( string $reason, ?bool $offered = null, bool $clear_facts = false, ?array $newest_rejection = null ): array {
		$facts   = $clear_facts ? self::EMPTY_STATUS : $this->status;
		$payload = NativeFailureCatalog::check_facts( $facts, $reason, $clear_facts ? null : $newest_rejection );
		$report  = array(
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
		$facts = NativeFailureCatalog::check_facts( $this->status, $reason, $newest_rejection );
		$fault = ( 'failed' === $facts['status'] || 'not_modified' === $facts['reason'] ) ? $check_fault : null;
		NativeOfferProjection::record_check_outcome( $this->target_type, $this->installed_identity, $facts, null !== $fault ? $fault['code'] : $facts['reason'] );
		if ( null === $check_id ) {
			return;
		}
		$rejections = 'rejected' === $facts['status'] && null !== $newest_rejection ? $newest_rejection['reasons'] : array();
		self::observe_check(
			'completed',
			array(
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
			)
		);
	}

	/**
	 * @param (\Closure(): void)|null        $on_discovery
	 * @param RejectedCandidate|null         $newest_rejection
	 * @param-out RejectedCandidate|null     $newest_rejection
	 * @param CheckFault|null                $check_fault
	 * @param-out CheckFault|null            $check_fault
	 */
	private function discover(
		string $installed,
		string &$reason = '',
		?\Closure $on_discovery = null,
		bool &$search_exhausted = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null,
		bool $use_conditional = false,
		?string &$sent_etag = null,
		?string &$received_etag = null,
		?string &$sent_offer_fingerprint = null
	): ?IdentityDescriptor {
		$newest_rejection        = null;
		$check_fault             = null;
		$sent_etag               = null;
		$received_etag           = null;
		$sent_offer_fingerprint  = null;
		$reason                  = 'release_list_failed';
		$search_exhausted        = false;
		$rejected                = false;
		$skipped_newer_candidate = false;
		$normalized_installed    = ReleaseVersion::normalize_header( $installed );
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
		$conditional     = array();
		$runtime_version = NativeOfferProjection::runtime_version( $this->selected_runtime_state );
		if ( $use_conditional ) {
			$stored_conditional = $this->offer_projection->stored_conditional( $this->target_type, $this->binding_hash, $normalized_installed, $runtime_version );
			if ( null !== $stored_conditional ) {
				$sent_etag              = $stored_conditional['etag'];
				$sent_offer_fingerprint = $stored_conditional['offer_fingerprint'];
				$conditional['etag']    = $sent_etag;
			}
		}
		try {
			$listed     = $this->adapter->list_releases( $conditional );
			$candidates = $listed['candidates'] ?? null;
		} catch ( \Throwable $failure ) {
			$check_fault                               = NativeFailureCatalog::check_fault_from_throwable( $failure );
			$preserved                                 = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
			$reason                                    = $preserved ?? 'release_list_failed';
			$this->status['candidate_validation_code'] = $preserved ?? 'release_list_failed';
			return null;
		}
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 ) {
			$reason                                    = 'candidate_invalid';
			$this->status['candidate_validation_code'] = 'candidate_list_invalid';
			return null;
		}
		if ( $use_conditional ) {
			$raw_etag      = is_array( $listed['conditional'] ?? null ) ? ( $listed['conditional']['etag'] ?? null ) : null;
			$received_etag = ReleaseCustodyService::valid_etag( $raw_etag ) ? $raw_etag : null;
		}
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || ! is_string( $candidate['release_identity'] ?? null ) || ! is_string( $candidate['tag'] ?? null ) || ! is_string( $candidate['version'] ?? null ) ) {
				$reason                                    = 'candidate_invalid';
				$this->status['candidate_validation_code'] = 'candidate_invalid';
				return null;
			}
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
					$skipped_newer_candidate                   = true;
					$reason                                    = 'candidate_invalid';
					$this->status['candidate_validation_code'] = 'candidate_invalid';
				} else {
					$this->status['candidate_validation_code'] = 'candidate_not_newer';
				}
				continue;
			}
			$rejected = true;
			$reason   = 'candidate_rejected';
			try {
				$inspected = $this->adapter->inspect( $candidate['release_identity'], $candidate['tag'] );
				NativeTargetValidator::assert_descriptor_binding( $inspected, $this->target_binding );
			} catch ( ReleaseFailure $failure ) {
				if ( NativeFailureCatalog::can_reject_candidate( $failure ) ) {
					$skipped_newer_candidate                   = true;
					$reason                                    = 'candidate_rejected';
					$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
					NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_inspection_failed', $failure );
					continue;
				}
				$preserved                                 = in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$reason                                    = $preserved ?? 'candidate_inspection_failed';
				$this->status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$check_fault                               = NativeFailureCatalog::check_fault_from_throwable( $failure );
				return null;
			} catch ( \Throwable $failure ) {
				$check_fault                               = NativeFailureCatalog::check_fault_from_throwable( $failure );
				$reason                                    = 'candidate_inspection_failed';
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				return null;
			}
			$admitted = $this->admit_candidate( $inspected, $candidate, $reason );
			if ( true !== $admitted ) {
				if ( false === $admitted ) {
					$skipped_newer_candidate = true;
					NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_admission_rejected' );
					continue;
				}
				return null;
			}
			$newest_rejection                          = null;
			$check_fault                               = null;
			$this->status['candidate_validation_code'] = null;
			$this->descriptor                          = $inspected;
			if ( $use_conditional ) {
				if ( ! $skipped_newer_candidate && true !== ( $listed['search_exhausted'] ?? null ) && null !== $received_etag ) {
					$this->offer_projection->stage_etag( $received_etag, $this->binding_hash, $normalized_installed, $inspected->fingerprint_value(), $runtime_version );
				} elseif ( $skipped_newer_candidate || null !== $sent_etag ) {
					$this->offer_projection->clear_pending_etag( true );
				}
			}
			if ( $this->native_discovery_reuse && $this->live() && $this->discovery_epoch === $discovery_epoch ) {
				$this->discovery_snapshot = array(
					'descriptor' => $inspected,
					'installed'  => $normalized_installed,
				);
			}
			return $this->live() ? $inspected : null;
		}
		if ( true === ( $listed['not_modified'] ?? null ) ) {
			if ( ! $rejected ) {
				$reason      = 'not_modified';
				$check_fault = NativeFailureCatalog::check_fault( 'not_modified' );
				if ( $use_conditional ) {
					$effective_etag = $received_etag ?? $sent_etag;
					if ( null !== $effective_etag ) {
						$this->offer_projection->stage_etag( $effective_etag, $this->binding_hash, $normalized_installed, $sent_offer_fingerprint, $runtime_version );
					}
				}
			}
		} elseif ( false === ( $listed['not_modified'] ?? null ) ) {
			if ( true === ( $listed['search_exhausted'] ?? null ) ) {
				$search_exhausted = true;
				if ( ! $rejected ) {
					$reason                                    = 'search_exhausted';
					$this->status['candidate_validation_code'] = 'search_exhausted';
					$check_fault                               = NativeFailureCatalog::check_fault( 'search_exhausted' );
				}
				if ( $use_conditional && null !== $sent_etag ) {
					$this->offer_projection->clear_pending_etag( true );
				}
			} elseif ( ! $rejected && false === ( $listed['search_exhausted'] ?? null ) ) {
				$reason = array() === $candidates ? 'no_candidates' : 'no_newer_candidate';
				if ( $use_conditional ) {
					if ( null !== $received_etag ) {
						$this->offer_projection->stage_etag( $received_etag, $this->binding_hash, $normalized_installed, null, $runtime_version );
					} elseif ( null !== $sent_etag ) {
						$this->offer_projection->clear_pending_etag( true );
					}
				}
			} elseif ( $use_conditional && ( $rejected || null !== $sent_etag ) ) {
				$this->offer_projection->clear_pending_etag( true );
			}
		}
		return null;
	}

	/**
	 * @param RejectedCandidate|null     $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null            $check_fault
	 * @param-out CheckFault|null        $check_fault
	 * @return array{descriptor:IdentityDescriptor,token:string}|null
	 */
	private function discover_offer(
		?string $installed,
		?string $runtime_uri,
		string &$reason,
		?string &$check_id,
		bool $recheck_on_exhausted,
		bool &$evict_cached = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null,
		bool $use_conditional = false,
		?string &$sent_etag = null,
		?string &$received_etag = null,
		?string &$sent_offer_fingerprint = null
	): ?array {
		$this->begin_operation();
		$this->status     = self::EMPTY_STATUS;
		$newest_rejection = null;
		$check_fault      = null;
		$headers_loaded   = $this->ensure_headers_loaded();
		$loaded_headers   = NativeTargetValidator::loaded_headers( $this->headers );
		if ( null === $installed ) {
			$installed = $headers_loaded ? $loaded_headers['Version'] : '';
		}
		$this->status['installed_version'] = '' !== $installed ? $installed : null;
		if (
			! $headers_loaded
			|| null === ReleaseVersion::normalize_header( $installed )
			|| ( null !== $runtime_uri && ! NativeTargetValidator::matches_runtime_uri( $runtime_uri, $loaded_headers, $this->update_uri, $this->target_binding ) )
		) {
			$header_code = ! $headers_loaded ? $this->header_failure_code : null;
			$reason      = $header_code ?? 'runtime_identity_invalid';
			if ( null === $check_id ) {
				$check_id = $this->start_check_observation();
			}
			$this->diagnose(
				null !== $header_code && RequestProtocolValidator::is_native_failure_code( $header_code )
					? $header_code
					: 'runtime_package_identity_invalid',
				null
			);
			return null;
		}
		if ( $this->policy_blocked() ) {
			$reason = 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off';
			if ( null === $check_id ) {
				$check_id = $this->start_check_observation();
			}
			return null;
		}
		if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
			$reason = 'filesystem_unsupported';
			if ( null === $check_id ) {
				$check_id = $this->start_check_observation();
			}
			return null;
		}
		$this->status['last_check'] = time();
		$search_exhausted           = false;
		$found_descriptor           = $this->discover(
			$installed,
			$reason,
			function () use ( &$check_id ): void {
				if ( null === $check_id ) {
					$check_id = $this->start_check_observation();
				}
			},
			$search_exhausted,
			$newest_rejection,
			$check_fault,
			$use_conditional,
			$sent_etag,
			$received_etag,
			$sent_offer_fingerprint
		);
		if ( ! $found_descriptor instanceof IdentityDescriptor && $recheck_on_exhausted && $search_exhausted ) {
			$found_descriptor = $this->recheck_cached_offer_on_exhausted_search( $installed, $reason, $evict_cached, $newest_rejection, $check_fault );
		}
		if ( ! $found_descriptor instanceof IdentityDescriptor ) {
			return null;
		}
		if ( ! NativeTargetValidator::manual_eligible( $found_descriptor ) ) {
			if ( $use_conditional ) {
				$this->offer_projection->clear_pending_etag( null !== $sent_etag );
			}
			$reason = 'candidate_not_eligible';
			return null;
		}
		$token = $this->token( $found_descriptor, self::METADATA_TOKEN_PREFIX );
		if ( null === $token ) {
			if ( $use_conditional ) {
				$this->offer_projection->clear_pending_etag( null !== $sent_etag );
			}
			$reason = 'offer_token_unavailable';
			return null;
		}
		return array(
			'descriptor' => $found_descriptor,
			'token'      => $token,
		);
	}

	/**
	 * @param RejectedCandidate|null     $newest_rejection
	 * @param-out RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null            $check_fault
	 * @param-out CheckFault|null        $check_fault
	 */
	private function recheck_cached_offer_on_exhausted_search(
		string $installed,
		string &$reason,
		bool &$evict_cached = false,
		?array &$newest_rejection = null,
		?array &$check_fault = null
	): ?IdentityDescriptor {
		$cached = $this->offer_projection->cached_offer_descriptor( $this->target_type, $this->binding_hash, $this->target_binding );
		if ( ! $cached instanceof IdentityDescriptor ) {
			return null;
		}
		$facts        = $cached->to_array();
		$cached_tag   = (string) $facts['tag'];
		$cached_ver   = (string) $facts['version'];
		$relationship = ReleaseVersion::relationship( $cached_ver, $installed );
		if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
			$evict_cached                              = true;
			$this->status['candidate_validation_code'] = ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : 'candidate_not_newer';
			if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship ) {
				$reason = 'candidate_invalid';
			}
			return null;
		}
		$previous                          = array( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] );
		$this->status['candidate_tag']     = $cached_tag;
		$this->status['candidate_version'] = $cached_ver;
		$this->status['relationship']      = $relationship;
		try {
			$fresh = $this->adapter->inspect( $cached->release_identity(), $cached_tag );
			NativeTargetValidator::assert_descriptor_binding( $fresh, $this->target_binding );
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) && 'release_unavailable' === $failure->release_code ) {
				list( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] ) = $previous;
				$evict_cached = true;
				return null;
			}
			if ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) ) {
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_inspection_failed', $failure );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} elseif ( $failure instanceof InvalidArgumentException ) {
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_inspection_failed' );
				$check_fault = null;
				$reason      = 'candidate_rejected';
			} else {
				$preserved                                 = $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : null;
				$this->status['candidate_validation_code'] = $preserved ?? 'candidate_inspection_failed';
				$reason                                    = $preserved ?? 'candidate_inspection_failed';
				$check_fault                               = NativeFailureCatalog::check_fault_from_throwable( $failure );
			}
			return null;
		}
		$candidate = array(
			'release_identity' => (string) $facts['release_identity'],
			'tag'              => $cached_tag,
			'version'          => $cached_ver,
		);
		$admitted  = $this->admit_candidate( $fresh, $candidate, $reason );
		if ( true !== $admitted ) {
			if ( false === $admitted ) {
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $cached_ver, 'candidate_admission_rejected' );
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
			return null;
		}
		return true;
	}

	private function reusable_discovery( string $installed ): ?IdentityDescriptor {
		if ( ! $this->live() || ! $this->native_discovery_reuse || ! is_array( $this->discovery_snapshot ) || $this->discovery_snapshot['installed'] !== $installed ) {
			return null;
		}
		$cached = $this->discovery_snapshot['descriptor'];
		if ( ! $this->descriptor_admitted( $cached ) ) {
			$this->clear_discovery_snapshot();
			$this->descriptor                          = null;
			$this->status['candidate_validation_code'] = 'candidate_admission_rejected';
			return null;
		}
		$facts                                     = $cached->to_array();
		$cached_ver                                = (string) $facts['version'];
		$this->status['candidate_tag']             = (string) $facts['tag'];
		$this->status['candidate_version']         = $cached_ver;
		$this->status['candidate_validation_code'] = null;
		$this->status['relationship']              = ReleaseVersion::relationship( $cached_ver, $installed );
		$this->descriptor                          = $cached;
		return $cached;
	}

	/** @return array{status:string,code:string,version:string|null,relationship:string|null} */
	private function authorize_release( string $release_identity, string $tag, bool $older_intended ): array {
		if ( $this->policy_blocked() ) {
			return self::offer_report( 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' );
		}
		if ( $this->native_beginning || null !== $this->native_owner || $this->pending_install->active() ) {
			return self::offer_report( 'runtime_busy' );
		}
		$this->begin_operation();
		if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
			return self::offer_report( 'filesystem_unsupported' );
		}
		if ( ! $this->ensure_headers_loaded() ) {
			return self::offer_report( $this->header_failure_code ?? 'runtime_package_identity_invalid' );
		}
		try {
			$descriptor = $this->adapter->inspect( $release_identity, $tag );
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			return self::offer_report( 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable' );
		} catch ( \Throwable ) {
			return self::offer_report( 'release_unavailable' );
		}
		$facts        = $descriptor->to_array();
		$version      = (string) $facts['version'];
		$relationship = ReleaseVersion::relationship( $version, NativeTargetValidator::loaded_headers( $this->headers )['Version'] );
		$older        = ReleaseVersion::RELATIONSHIP_OLDER === $relationship;
		if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship || ( $older && ! $older_intended ) ) {
			return self::offer_report( $older ? 'release_older' : 'invalid_release', $version, $relationship );
		}
		if ( ! NativeTargetValidator::manual_eligible( $descriptor ) ) {
			return self::offer_report( 'candidate_not_eligible', $version, $relationship );
		}
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			$this->status['candidate_validation_code'] = 'candidate_admission_rejected';
			return self::offer_report( 'candidate_admission_rejected', $version, $relationship );
		}
		if ( ! hash_equals( $release_identity, $facts['release_identity'] ) || ! hash_equals( $tag, $facts['tag'] ) || 0 !== ReleaseVersion::compare( $version, $facts['version'] ) ) {
			$this->status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return self::offer_report( 'candidate_descriptor_mismatch', $version, $relationship );
		}
		$failure = $this->verify_selected_archive( $descriptor );
		if ( null !== $failure ) {
			return self::offer_report( $failure, $version, $relationship );
		}
		$token = NativeOfferProjection::encode_token( $descriptor, $this->binding_hash, self::LEGACY_TOKEN_PREFIX );
		if ( null === $token || ! $this->live() ) {
			return self::offer_report( null === $token ? 'offer_token_unavailable' : 'runtime_liveness_lost', $version, $relationship );
		}
		// WordPress adds new_version when it saves a check; a supplied offer is never saved, so it carries its own.
		$offer = $this->offer_projection->offer_entry(
			$descriptor,
			$token,
			false,
			$this->target_type,
			$this->binding_hash,
			$this->offer_projection->candidate_headers_for( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) )
		) + array( 'new_version' => $version );
		$this->offer_projection->set_authorized_offer( $offer, $descriptor->fingerprint_value() );
		return self::offer_report( 'release_authorized', $version, $relationship );
	}

	/** Verify a specifically requested release and discard its inspection bytes. */
	private function verify_selected_archive( IdentityDescriptor $descriptor ): ?string {
		$artifact = null;
		try {
			$artifact = $this->adapter->acquire( $descriptor );
			$proof    = $artifact->inspect(
				fn ( string $path ) => $this->validator->validate( $descriptor, $this->archive_policy, $path, $artifact->sha256(), $artifact->size() )
			);
		} catch ( ReleaseFailure $failure ) {
			if ( null !== $artifact && ! self::discard_artifact( $artifact ) ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			if ( null !== $failure->rejection_reason ) {
				return $failure->rejection_reason;
			}
			return ReleaseFailure::valid_code( $failure->release_code ) ? $failure->release_code : 'candidate_validation_failed';
		} catch ( \Throwable ) {
			if ( null !== $artifact && ! self::discard_artifact( $artifact ) ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			return 'candidate_validation_failed';
		}
		if ( ! self::discard_artifact( $artifact ) ) {
			$this->report_cleanup_failure( 'cleanup_failed' );
		}
		if ( ! $proof->is_valid() ) {
			return $proof->code();
		}
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			return 'candidate_admission_rejected';
		}
		$this->offer_projection->remember_candidate_headers( $descriptor, $proof, NativeTargetValidator::loaded_headers( $this->headers ) );
		return null;
	}

	/** @return array{status:string,code:string,version:string|null,relationship:string|null} */
	private static function offer_report( string $code, ?string $version = null, ?string $relationship = null ): array {
		return array(
			'status'       => 'release_authorized' === $code ? 'authorized' : 'refused',
			'code'         => $code,
			'version'      => $version,
			'relationship' => $relationship,
		);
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
		if ( null === $token || null === $owned || null === $identity || ! hash_equals( $exact->token, $package ) || ! NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		$this->start_native_attempt( $token );
		if ( $reply instanceof \WP_Error ) {
			$this->observe_wordpress_error( $reply );
			return $reply;
		}
		if ( false !== $reply || ! SelectedRuntimeState::direct_filesystem_available() ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		if ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ) {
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
		if ( NativeTargetValidator::bound_package_version( $this->installed_directory, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, true ) !== $exact->installed_version ) {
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

	/** @param array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmation */
	private function install_exact_release(
		ExactInstallInvocation $exact,
		string $release_identity,
		string $tag,
		string $expected_version,
		bool $older_intended,
		array $confirmation
	): string {
		$this->begin_operation();
		if ( ! $this->acquire_mutation_lock( false ) ) {
			return 'binding_fence_lost';
		}
		$exact->lease_claimed = true;
		$this->schedule_finalization();
		try {
			$descriptor = $this->adapter->inspect( $release_identity, $tag );
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $this->target_binding );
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
		if ( ! NativeTargetValidator::manual_eligible( $descriptor ) || ! $this->descriptor_admitted( $descriptor ) ) {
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

		$offer  = $this->offer_projection->offer_entry(
			$descriptor,
			$exact->token,
			false,
			$this->target_type,
			$this->binding_hash,
			$this->offer_projection->candidate_headers_for( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) )
		);
		$result = $this->run_exact_upgrade( $exact, $offer + array( 'new_version' => $facts['version'] ) );
		if ( null === $exact->finalization && ( $exact->restore_pending() || $exact->restore_failed ) ) {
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
		$hook    = 'site_transient_' . $this->transient_name();
		$overlay = function ( mixed $current ) use ( $exact, $offer ): mixed {
			if ( $exact->download_consumed || doing_action( 'shutdown' ) || ! $this->live() ) {
				return $current;
			}
			$copy             = is_object( $current ) ? get_object_vars( $current ) : array();
			$copy['response'] = is_array( $copy['response'] ?? null ) ? $copy['response'] : array();
			$copy['response'][ $this->installed_identity ] = 'plugin' === $this->target_type ? (object) $offer : $offer;
			return (object) $copy;
		};
		$this->offer_projection->clear_authorized_offer();
		add_filter( $hook, $overlay, PHP_INT_MAX, 1 );
		try {
			return $exact->run( $this->installed_identity );
		} finally {
			remove_filter( $hook, $overlay, PHP_INT_MAX );
		}
	}

	/** @param CheckFault|null $fault */
	private function exact_download_failure( ExactInstallInvocation $exact, string $code, ?string $reason = null, ?string $detail = null, ?array $fault = null ): mixed {
		$exact->download_failure = $code;
		return $this->failure( $code, true, $reason, $detail, null, $fault );
	}

	/**
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	private function refresh_download_binding(
		IdentityDescriptor $token,
		bool $authorized,
		?string &$reason = null,
		?string &$detail = null,
		?array &$fault = null
	): IdentityDescriptor|string {
		$reason = null;
		$detail = null;
		$fault  = null;
		try {
			$fresh = $this->adapter->inspect( $token->release_identity(), (string) $token->to_array()['tag'] );
			NativeTargetValidator::assert_descriptor_binding( $fresh, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			$fault = NativeFailureCatalog::check_fault_from_throwable( $failure );
			if ( null !== $failure->rejection_reason ) {
				$reason = $failure->rejection_reason;
				$detail = $failure->rejection_detail;
			} else {
				$reason = $fault['reason'];
				$detail = $fault['detail'];
			}
			if ( ! $authorized && NativeFailureCatalog::can_reject_candidate( $failure ) ) {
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
		if ( ! NativeTargetValidator::download_version_admitted( $fresh, NativeTargetValidator::loaded_headers( $this->headers )['Version'], $authorized ) ) {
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
	 * @param OwnedCopy|null      $owned
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	private function acquire_owned_archive(
		IdentityDescriptor $descriptor,
		?array &$owned,
		?ExactInstallInvocation $exact = null,
		?string &$failure_reason = null,
		?string &$failure_detail = null,
		?array &$fault = null
	): ?string {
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
					self::discard_artifact( $artifact );
				}
				throw $error;
			}
			if ( $error instanceof ReleaseFailure && 'failed' === $error->cleanup_status ) {
				if ( null !== $exact ) {
					$exact->artifact_cleanup_failed = true;
				}
				if ( null !== $artifact ) {
					self::discard_artifact( $artifact );
					$artifact = null;
				}
				$this->report_cleanup_failure( 'cleanup_failed' );
				$cleanup_reported = true;
			}
			if ( $error instanceof ReleaseFailure ) {
				$fault = NativeFailureCatalog::check_fault_from_throwable( $error );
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
		if ( null !== $artifact && ! self::discard_artifact( $artifact ) ) {
			if ( ! $inspected && null !== $exact ) {
				$exact->artifact_cleanup_failed = true;
			}
			if ( ! $cleanup_reported ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
		}
		return $inspected ? ( null === $owned ? $failure : null ) : $acquisition_failure;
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
		$this->offer_projection->remember_candidate_headers( $descriptor, $proof, NativeTargetValidator::loaded_headers( $this->headers ) );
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

	private function remove_owned_copy_or_report( string $path, string $directory ): void {
		if ( ! $this->archive_store->remove( $path, $directory ) ) {
			try {
				$this->report_cleanup_failure( 'cleanup_failed' );
			} catch ( \Throwable $error ) {
				$this->clear_pending( true, false, true );
				throw $error;
			}
		}
	}

	/**
	 * Records a failed native upgrade with a temp_backup spec so any unmoved entry in
	 * WP_Upgrader::$temp_restores is pruned before shutdown (genuine moves in $temp_backups are preserved).
	 *
	 * @param array<string,mixed> $hook_extra
	 */
	private function maybe_disarm_pre_move_temp_backup( mixed $result, array $hook_extra ): void {
		if ( null !== $this->exact_install || ! $result instanceof \WP_Error ) {
			return;
		}
		$backup = $hook_extra['temp_backup'] ?? null;
		if ( ! is_array( $backup ) || array() === $backup ) {
			return;
		}
		$this->disarmed_temp_restores[] = array(
			'upgrader' => $this->temp_backup_upgrader,
			'backup'   => $backup,
		);
		if ( ! $this->temp_backup_disarm_scheduled && function_exists( 'add_action' ) ) {
			add_action( 'shutdown', array( $this, 'prune_disarmed_temp_restores' ), 9, 0 );
			$this->temp_backup_disarm_scheduled = true;
		}
	}

	/**
	 * Removes disarmed backup specs from a single WP_Upgrader instance unless Core actually moved them into $temp_backups.
	 *
	 * @param list<array<string,mixed>> $disarmed_backups
	 */
	private static function prune_upgrader_temp_restores( \WP_Upgrader $upgrader, array $disarmed_backups ): void {
		try {
			$restores_property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_restores' );
			$backups_property  = new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' );
		} catch ( \ReflectionException ) {
			return;
		}
		$temp_restores = $restores_property->getValue( $upgrader );
		$temp_backups  = $backups_property->getValue( $upgrader );
		if ( ! is_array( $temp_restores ) || ! is_array( $temp_backups ) ) {
			return;
		}
		$kept    = array();
		$changed = false;
		foreach ( $temp_restores as $restore ) {
			$should_prune = is_array( $restore )
				&& in_array( $restore, $disarmed_backups, true )
				&& ! in_array( $restore, $temp_backups, true );
			if ( $should_prune ) {
				$changed = true;
				continue;
			}
			$kept[] = $restore;
		}
		if ( ! $changed ) {
			return;
		}
		$restores_property->setValue( $upgrader, $kept );
		if ( array() === $kept && function_exists( 'remove_action' ) ) {
			remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
			if ( array() === $temp_backups ) {
				remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
			}
		}
	}

	/** @return list<\WP_Upgrader> */
	private static function shutdown_restore_upgraders(): array {
		$hook = $GLOBALS['wp_filter']['shutdown'] ?? null;
		if ( ! is_object( $hook ) || ! property_exists( $hook, 'callbacks' ) || ! is_array( $hook->callbacks ) ) {
			return array();
		}
		$priority_callbacks = $hook->callbacks[10] ?? null;
		if ( ! is_array( $priority_callbacks ) ) {
			return array();
		}
		$upgraders = array();
		$seen      = array();
		foreach ( $priority_callbacks as $entry ) {
			$callback = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
			if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof \WP_Upgrader && 'restore_temp_backup' === ( $callback[1] ?? null ) ) {
				$id = spl_object_id( $callback[0] );
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$upgraders[] = $callback[0];
				}
			}
		}
		return $upgraders;
	}

	private static function discard_artifact( TemporaryArtifact $artifact ): bool {
		try {
			return $artifact->discard() || $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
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
		if ( null === $this->attempt_outcome || ! $result instanceof \WP_Error || NativeTargetValidator::is_owned_wp_error( $result ) ) {
			return;
		}
		$this->attempt_outcome = array(
			'outcome'        => 'unverified_install_result',
			'source'         => 'wordpress',
			'wordpress_code' => RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() ),
		);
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
		return $this->matches_staged_metadata( $destination, (string) $descriptor->to_array()['version'], true )
			&& $this->installed_destination_matches( $destination );
	}

	/** @phpstan-impure The filesystem destination may change between observations. */
	private function installed_destination_matches( string $destination ): bool {
		return NativeTargetValidator::installed_destination_matches( $destination, $this->installed_directory, $this->target_type, $this->installed_identity );
	}

	/** @phpstan-impure The runtime and host authority can change during callbacks. */
	private function live(): bool {
		$broker_live = ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live();
		$allowed     = false;
		if ( $broker_live ) {
			try {
				$allowed = null === $this->operation_guard || true === ( $this->operation_guard )();
			} catch ( \Throwable ) {
				$allowed = false;
			}
		}
		$live = $broker_live && $allowed;
		if ( ! $live ) {
			$this->clear_discovery_snapshot();
		}
		return $live;
	}

	/** @phpstan-impure The updater lock row in wp_options may change between reads. */
	private function verify_mutation_lock(): bool {
		if ( null !== $this->native_mutation_begin ) {
			return true;
		}
		return null !== $this->lock_token && $this->updater_lock->verify( $this->lock_token );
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

	/** Reports whether Core's captured WP_Upgrader still has a pending temp-backup restore or cleanup at shutdown. */
	private function has_pending_core_temp_backup(): bool {
		$upgrader = $this->temp_backup_upgrader;
		if ( ! $upgrader instanceof \WP_Upgrader ) {
			return false;
		}
		if (
			function_exists( 'has_action' )
			&& (
				false !== has_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ) )
				|| false !== has_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ) )
			)
		) {
			return true;
		}
		try {
			$moved = ( new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' ) )->getValue( $upgrader );
			return is_array( $moved ) && array() !== $moved;
		} catch ( \ReflectionException ) {
			return false;
		}
	}

	private function acquire_mutation_lock( bool $multi_run ): bool {
		if ( $this->lock_deferred_to_shutdown ) {
			return false;
		}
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
		if ( $this->crash_guard_scheduled ) {
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', array( $this, 'recover_aborted_temp_backup' ), 9 );
			}
			$this->crash_guard_scheduled = false;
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
		$defer_lock = null === $exact && ! $force && ! $this->finalizing && $release && $lock_owned && null !== $lock_token && ( $this->lock_deferred_to_shutdown || ( $this->pending_install->staging_verified() && $this->has_pending_core_temp_backup() ) );
		if ( $defer_lock ) {
			$release                         = false;
			$this->lock_deferred_to_shutdown = true;
			if ( $lock_multi ) {
				$this->updater_lock->mark_multi_run_settled( $lock_token );
			}
			$this->schedule_finalization();
		}
		$this->clear_discovery_snapshot();
		$this->disarm_theme_error_bridge();
		$removed          = $this->archive_store->remove( $archive, $directory );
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
		$this->pending_temp_backup = null;
		$this->attempt_descriptor  = null;
		$this->attempt_outcome     = null;
		$this->native_owner        = null;
		$this->native_outcome      = 'uncertain';
		if ( $release ) {
			$this->lock_token                = null;
			$this->lock_owned                = false;
			$this->lock_multi_run            = false;
			$this->lock_deferred_to_shutdown = false;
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
		NativeOfferProjection::record_operation_failure( $this->target_type, $this->installed_identity, $code );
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
		if ( class_exists( RequestProtocolValidator::class ) && in_array( 'mark_observer_error', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			RequestProtocolValidator::mark_observer_error( $error );
			return;
		}
		self::$fallback_observer_error = \WeakReference::create( $error );
	}

	private static function is_observer_error( \Throwable $error ): bool {
		if ( class_exists( RequestProtocolValidator::class, false ) && in_array( 'is_observer_error', get_class_methods( RequestProtocolValidator::class ), true ) ) {
			return RequestProtocolValidator::is_observer_error( $error );
		}
		return null !== self::$fallback_observer_error && self::$fallback_observer_error->get() === $error;
	}
}
