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
use RAN\WPReleaseUpdater\V1\Dependency\WordPressUpgraderSupport;
use RAN\WPReleaseUpdater\V1\Dependency\ZipArchiveInspector;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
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
	// Keep string literals rather than referencing NativeOfferProjection so front-end registration does not eagerly autoload it.
	private const LEGACY_TOKEN_PREFIX               = 'ran-wp-release-updater:v1:';
	private const METADATA_TOKEN_PREFIX             = 'ran-wp-release-updater:metadata:v1:';
	private const EXACT_TOKEN_PREFIX                = 'ran-wp-release-updater:exact:v1:';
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
	private array $registered_raw_host_hooks = array();
	private ?IdentityDescriptor $descriptor  = null;
	/** @var array{descriptor:IdentityDescriptor,installed:string}|null */
	private ?array $discovery_snapshot = null;
	/** @var list<string> */
	private array $diagnostics = array();
	/** @var NativeStatus */
	private array $status                = self::EMPTY_STATUS;
	private ?string $last_failure_reason = null;
	/** @var array{outcome:string,source:string,wordpress_code:string|null,release_identity:string,version:string,last_observed_step:string|null,recorded_at:int}|null */
	private ?array $last_native_outcome = null;
	private int $refresh_epoch          = 0;
	private int $discovery_epoch        = 0;
	private InstallAttempt $attempt;
	private WordPressUpdaterLock $updater_lock;
	private ?NativeOfferProjection $offer_projection = null;
	private ?\Closure $operation_guard;
	private ?\Closure $native_mutation_begin;
	private ?\Closure $native_mutation_complete;
	private ?\Closure $descriptor_admission;
	/** @var (\Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null */
	private ?\Closure $header_loader;
	private ?string $header_failure_code = null;

	/**
	 * @param array<string,string>|null                                                                $headers
	 * @param TargetBinding                                                                            $target_binding
	 * @param array<string,mixed>                                                                      $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 * @param array{icons?:array<string,string>,banners?:array<string,string>}                         $details_assets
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
		private ?PackageIdentityValidator $validator = null,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		private bool $native_discovery_reuse = false,
		?callable $operation_guard = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null,
		?callable $descriptor_admission = null,
		?callable $header_loader = null,
		private array $details_assets = array()
	) {
		$this->attempt                  = new InstallAttempt();
		$this->updater_lock             = new WordPressUpdaterLock( $wpdb );
		$this->operation_guard          = null === $operation_guard ? null : \Closure::fromCallable( $operation_guard );
		$this->native_mutation_begin    = null === $native_mutation_begin ? null : \Closure::fromCallable( $native_mutation_begin );
		$this->native_mutation_complete = null === $native_mutation_complete ? null : \Closure::fromCallable( $native_mutation_complete );
		$this->descriptor_admission     = null === $descriptor_admission ? null : \Closure::fromCallable( $descriptor_admission );
		$this->header_loader            = null === $header_loader ? null : \Closure::fromCallable( $header_loader );
	}

	/**
	 * @param array<string,mixed>                                                                      $configuration
	 * @param array<string,mixed>                                                                      $target_binding
	 * @param array<string,mixed>                                                                      $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 * @param array{icons?:array<string,string>,banners?:array<string,string>}                         $details_assets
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
			$validated['archive_policy'],
			$validator,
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

	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate URL without WordPress helpers.
		$host = parse_url( $this->update_uri, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return;
		}

		$is_plugin = 'plugin' === $this->target_type;
		add_filter( ( $is_plugin ? 'update_plugins_' : 'update_themes_' ) . strtolower( $host ), array( $this, 'filter_update' ), 10, 4 );
		$this->register_raw_host_hook();
		add_filter( $is_plugin ? 'plugins_update_check_locales' : 'themes_update_check_locales', array( $this, 'prepare_update_check_routing' ), 10, 1 );
		$transient = $this->transient_name();
		add_filter( 'site_transient_' . $transient, array( $this, 'filter_cached_update' ), 10, 1 );
		add_filter( 'pre_set_site_transient_' . $transient, array( $this, 'filter_store_update' ), PHP_INT_MAX, 1 );
		if ( $is_plugin ) {
			add_filter( 'plugins_api', array( $this, 'filter_plugin_information' ), 10, 3 );
		}
		add_filter( 'ran_wp_release_updater_check_releases_v1', array( $this, 'filter_check_releases' ), 10, 3 );
		add_filter( 'ran_wp_release_updater_refresh_target_v1', array( $this, 'filter_refresh_target' ), 10, 3 );
		add_filter( 'ran_wp_release_updater_install_exact_release_v1', array( $this, 'filter_install_exact_release' ), 10, 8 );
		add_filter( $is_plugin ? 'auto_update_plugin' : 'auto_update_theme', array( $this, 'filter_auto_update' ), 10, 2 );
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
		if ( ! is_object( $transient ) || ! is_array( $transient->response ?? null ) || ! array_key_exists( $this->installed_identity, $transient->response ) ) {
			$entry  = is_object( $transient ) ? NativeOfferProjection::metadata_entry( $transient, $this->installed_identity ) : null;
			$cached = null !== $entry && SelectedRuntimeState::direct_filesystem_available() ? $this->valid_metadata_offer( $entry ) : null;
			return is_object( $transient ) && null !== $cached ? $this->offer_projection()->project_metadata_entry( $transient, $this->sample_pre_existing_maintenance( $cached ) ) : $transient;
		}
		if ( $this->policy_blocked() ) {
			unset( $transient->response[ $this->installed_identity ] );
			return $transient;
		}
		if ( null !== $this->descriptor_admission ) {
			$descriptor = $this->ensure_headers_loaded() ? $this->offer_projection()->cached_descriptor( $transient, $this->binding_hash, $this->target_binding ) : null;
			if ( ! $descriptor instanceof IdentityDescriptor || ! $this->live() || ! $this->descriptor_admitted( $descriptor ) || ! NativeTargetValidator::newer_than_installed( $descriptor, NativeTargetValidator::loaded_headers( $this->headers )['Version'] ) ) {
				unset( $transient->response[ $this->installed_identity ] );
				return $transient;
			}
		}
		return $this->sample_pre_existing_maintenance( $transient );
	}

	/** Keep metadata advisories and orphaned exact-install entries out of storage. */
	public function filter_store_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$projection         = $this->offer_projection();
		$is_live            = $this->live();
		$is_blocked         = $this->policy_blocked();
		$can_store_metadata = $projection->needs_storage_permission( $transient ) && $is_live && ! $is_blocked;
		$should_prune       = $projection->prepare_transient_for_storage( $transient, $this->target_type, $this->binding_hash, $this->target_binding, NativeTargetValidator::loaded_headers( $this->headers )['Version'], $can_store_metadata );
		if (
			$is_blocked
			|| ! $is_live
			|| ( $should_prune && NativeOfferProjection::has_metadata_entry( $transient, $this->installed_identity ) && null === $this->valid_metadata_offer( NativeOfferProjection::metadata_entry( $transient, $this->installed_identity ) ) )
		) {
			$projection->forget_metadata( $transient );
			$projection->forget_etag( $transient );
		}
		return $transient;
	}

	public function filter_update( mixed $update = false, mixed $package_data = array(), mixed $package_identity = '', mixed $locales = array() ): mixed {
		unset( $locales );
		if ( ! is_string( $package_identity ) || ! hash_equals( $this->installed_identity, $package_identity ) ) {
			return $update;
		}
		if ( null !== $this->attempt->exact() ) {
			return false;
		}
		if ( ! $this->live() ) {
			return null === $this->operation_guard ? $update : false;
		}
		$epoch                    = $this->refresh_epoch;
		$prior_transient          = $this->read_site_transient();
		list( $result, $outcome ) = $this->checked_update( $update, is_array( $package_data ) ? $package_data : array(), $prior_transient );
		if ( ! $this->live() ) {
			$this->status = self::EMPTY_STATUS;
			$this->complete_check_observation( $outcome->check_id, 'runtime_liveness_lost' );
			return null === $this->operation_guard ? $result : false;
		}
		$this->complete_check_observation( $outcome->check_id, $outcome->reason, $outcome->newest_rejection, $outcome->check_fault, 'stage', $this->refresh_epoch === $epoch ? $prior_transient : null );
		return null !== $this->operation_guard && ! $this->live() ? false : $result;
	}

	/** Requires the host's confirmed inspection and installed header on every exact-install call. */
	public function filter_install_exact_release( mixed $result = null, mixed $target_type = null, mixed $installed_identity = null, mixed $release_identity = null, mixed $tag = null, mixed $expected_version = null, mixed $older_intended = false, mixed $confirmation = null ): mixed {
		if ( null !== $result || $target_type !== $this->target_type || $installed_identity !== $this->installed_identity || ! $this->live() ) {
			return $result;
		}
		$confirmed = ExactInstallInvocation::parse_confirmation( $confirmation );
		if ( null === $confirmed ) {
			return $this->exact_report( 'confirmation_changed' );
		}
		$pre_error = match ( true ) {
			$this->policy_blocked() => 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off',
			$this->attempt->is_busy() || doing_action( 'shutdown' ) => 'runtime_busy',
			! is_string( $release_identity ) || '' === $release_identity || ! is_string( $tag ) || '' === $tag || ! is_string( $expected_version ) || null === ReleaseVersion::normalize( $expected_version ) => 'invalid_release',
			! ReleaseDownloadTransport::file_mod_allowed( 'ran_wp_release_updater_install' ) => 'policy_blocked',
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active() => 'maintenance_active',
			null !== $this->target_directory_refusal_reason() => 'target_is_working_copy',
			! $this->ensure_headers_loaded() => $this->header_failure_code ?? 'runtime_package_identity_invalid',
			default => null,
		};
		if ( null !== $pre_error ) {
			return $this->exact_report( $pre_error );
		}
		$installed = $this->bound_installed_version();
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
		$this->attempt->arm_exact( $exact );
		$unwinding_observer = false;
		try {
			$code = $this->run_exact_install( $exact, $release_identity, $tag, $expected_version, true === $older_intended, $confirmed );
		} catch ( \Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				$unwinding_observer = true;
				throw $error;
			}
			$code = $exact->restore_failed ? 'backup_restore_pending' : 'unexpected_failure';
		} finally {
			if ( $unwinding_observer ) {
				if ( null === $exact->finalization ) {
					$this->clear_pending( true, true, true );
				}
				$this->disarm_exact_install();
			} elseif ( ! $this->attempt->active || ( $exact->restore_executed && ! $exact->restore_failed ) ) {
				if ( $exact->lease_claimed && null === $exact->finalization ) {
					$this->clear_pending( true, $exact->restore_executed && ! $exact->restore_failed );
				}
				$this->disarm_exact_install();
			}
		}
		return $this->exact_report( $code, $exact );
	}

	/** Read-only release check that reports facts without mutating transients or install state. */
	public function filter_check_releases( mixed $result = null, mixed $target_type = null, mixed $installed_identity = null ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		$previous            = $this->status;
		$previous_descriptor = $this->descriptor;
		$previous_snapshot   = $this->discovery_snapshot;
		if ( ! $this->live() ) {
			return $result;
		}
		try {
			return $this->read_only_check( $this->attempt->is_busy() );
		} finally {
			$this->restore_read_only_state( $previous, $previous_descriptor, $previous_snapshot, true );
		}
	}

	/**
	 * Restores read-only check/modal state, dropping discovery state if runtime liveness was lost.
	 *
	 * @param NativeStatus                                                $previous_status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null  $previous_snapshot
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
		$this->discovery_snapshot                 = null;
		$this->status['offered_release_identity'] = null;
		$this->status['offered_version']          = null;
	}

	/** Single-target release refresh that updates or evicts only this target's cached offer. */
	public function filter_refresh_target( mixed $result = null, mixed $target_type = null, mixed $installed_identity = null ): mixed {
		if ( $target_type !== $this->target_type || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) || ! $this->live() ) {
			return $result;
		}
		if ( $this->attempt->is_busy() ) {
			return $this->check_report( 'runtime_busy', false, true );
		}
		$this->reset_refresh_state( false );
		$this->descriptor = null;
		return $this->refresh_single_target( $this->read_site_transient() );
	}

	public function filter_plugin_information( mixed $result = false, mixed $action = '', mixed $arguments = null ): mixed {
		if (
			'plugin_information' !== $action
			|| ! is_object( $arguments )
			|| NativeTargetValidator::information_slug( $this->target_type, $this->installed_identity ) !== ( $arguments->slug ?? null )
			|| null !== $this->attempt->exact()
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
			$found  = $this->discover( $loaded['Version'], null, false, false, null )->descriptor;
			if ( ! $found instanceof IdentityDescriptor || ! NativeTargetValidator::manual_eligible( $found ) ) {
				return $result;
			}
			$display = is_callable( array( $this->adapter, 'release_display_metadata' ) ) ? $this->adapter->release_display_metadata( $found->release_identity() ) : array();
			$info    = PackageDetailsModal::build(
				$found,
				$this->target_type,
				$this->installed_identity,
				$this->token( $found, self::METADATA_TOKEN_PREFIX ) ?? '',
				$loaded,
				$this->offer_projection()->remembered_headers_for( $found ),
				is_array( $display ) ? $display : array(),
				$this->details_assets
			);
			return $this->live() ? $info : false;
		} finally {
			$this->restore_read_only_state( $previous_status, $previous_descriptor );
		}
	}

	public function filter_auto_update( mixed $update = null, mixed $item = null ): mixed {
		if ( ! is_object( $item ) || ! NativeTargetValidator::matches_item_identity( $item, $this->target_type, $this->installed_identity ) ) {
			return $update;
		}
		if ( null !== $this->attempt->exact() ) {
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
		return ReleaseDownloadTransport::file_mod_allowed( 'automatic_updater' )
			&& SelectedRuntimeState::direct_filesystem_available()
			&& $descriptor instanceof IdentityDescriptor
			&& $this->descriptor_admitted( $descriptor )
			&& NativeTargetValidator::newer_than_installed( $descriptor, NativeTargetValidator::loaded_headers( $this->headers )['Version'] )
			&& NativeTargetValidator::automatic_eligible( $descriptor, $this->policy, $this->target_binding )
			&& $this->live()
			? $this->sample_pre_existing_maintenance( true ) : false;
	}

	public function capture_package_options( mixed $options ): mixed {
		if ( null === $this->attempt->exact() ) {
			// Prune any prior pre-move entry before a subsequent item on the same upgrader can move the same slug into $temp_backups.
			$this->prune_disarmed_temp_restores();
		}
		$extra = is_array( $options ) && is_array( $options['hook_extra'] ?? null ) ? $options['hook_extra'] : null;
		if ( null === $this->attempt->exact() && is_array( $extra ) && $this->matches_operation( $extra ) ) {
			$this->attempt->set_backup_context( null );
		}
		if ( ! $this->live() ) {
			return $options;
		}
		$is_multi = is_array( $options ) && true === ( $options['is_multi'] ?? false );
		if ( $is_multi && is_array( $extra ) && is_string( $extra[ $this->target_type ] ?? null ) ) {
			$this->settle_unobserved_bulk_unpack_failure();
		}
		if ( is_array( $extra ) && $this->matches_operation( $extra ) ) {
			$this->begin_operation();
			$this->attempt->queued_multi_run = $is_multi;
		}
		return $options;
	}

	public function filter_pre_download( mixed $reply = false, mixed $package = '', mixed $upgrader = null, mixed $hook_extra = array() ): mixed {
		if ( ! is_array( $hook_extra ) || ! NativeTargetValidator::matches_target_identity( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			return $reply;
		}
		$package = is_string( $package ) ? $package : '';
		$exact   = $this->attempt->exact();
		if ( null !== $exact ) {
			return $this->exact_pre_download( $exact, $reply, $package, $upgrader, $hook_extra );
		}
		if ( str_starts_with( $package, self::EXACT_TOKEN_PREFIX ) ) {
			return $this->failure( 'unverified_pre_download', false, 'exact_token_unexpected' );
		}
		if ( $this->policy_blocked() || ! ReleaseDownloadTransport::file_mod_allowed( 'ran_wp_release_updater_install' ) ) {
			$policy_reason = $this->policy_blocked() ? ( 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' ) : 'file_mods_disabled';
			return $reply instanceof \WP_Error ? $reply : $this->failure( 'policy_blocked', false, $policy_reason );
		}
		if ( $this->attempt->is_native_blocked() || ! $this->live() ) {
			$fail_closed = null !== $this->operation_guard || $this->attempt->is_native_blocked() || ( false === $reply && str_starts_with( $package, 'ran-wp-release-updater:' ) );
			return $fail_closed ? ( $reply instanceof \WP_Error ? $reply : $this->failure( 'runtime_liveness_lost', false ) ) : $reply;
		}
		$this->clear_discovery_snapshot();
		if ( ! $this->matches_operation( $hook_extra ) ) {
			return false !== $reply && ! $reply instanceof \WP_Error ? $this->failure( 'unverified_pre_download_result', false ) : $reply;
		}
		$multi_run = $this->attempt->consume_queued_multi_run();
		if ( false !== $reply && ! $reply instanceof \WP_Error ) {
			return $this->failure( 'unverified_pre_download_result', false );
		}
		$this->clear_pending();
		$this->attempt->preserved_error = null;
		$this->attempt->backup_upgrader = $upgrader instanceof \WP_Upgrader ? $upgrader : null;
		$working_copy_reason            = $this->target_directory_refusal_reason();
		$working_copy                   = null !== $working_copy_reason;
		if ( ! $this->ensure_headers_loaded() ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : ( $this->header_failure_code ?? 'unverified_pre_download' ), false, $working_copy ? $working_copy_reason : null );
		}
		$token      = NativeOfferProjection::parse_token( $package, $this->binding_hash, $this->target_binding );
		$pre_reason = match ( true ) {
			! SelectedRuntimeState::direct_filesystem_available() => 'filesystem_unsupported',
			! $token instanceof IdentityDescriptor => 'download_token_invalid',
			! $this->descriptor_admitted( $token ) => 'descriptor_admission_rejected',
			! NativeTargetValidator::newer_than_installed( $token, NativeTargetValidator::loaded_headers( $this->headers )['Version'] ) => 'download_version_not_admitted',
			! NativeTargetValidator::manual_eligible( $token ) => 'candidate_not_eligible',
			default => null,
		};
		if ( null !== $pre_reason || ! $token instanceof IdentityDescriptor ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( $working_copy ? 'target_is_working_copy' : 'unverified_pre_download', false, $working_copy ? $working_copy_reason : $pre_reason );
		}
		if ( ! $this->acquire_mutation_lock( $multi_run ) ) {
			return $reply instanceof \WP_Error ? $reply : $this->failure( 'binding_fence_lost', false, $this->updater_lock->last_failure_reason() );
		}
		$this->attempt->start( $token );
		if ( $reply instanceof \WP_Error ) {
			$this->attempt->observe_wordpress_error( $reply );
			$this->clear_pending();
			return $reply;
		}
		return $this->admit_download_archive( $token, $multi_run, null, null );
	}

	/** @param array<string,mixed> $hook_extra */
	private function exact_pre_download( ExactInstallInvocation $exact, mixed $reply, string $package, mixed $upgrader, array $hook_extra ): mixed {
		if ( $exact->upgrader !== $upgrader || $exact->download_consumed ) {
			return $this->failure( 'unverified_pre_download', false );
		}
		$this->attempt->preserved_error = null;
		// @phpstan-ignore instanceof.alwaysTrue (Guard against minimal upgrader stubs that do not extend WP_Upgrader.)
		$this->attempt->backup_upgrader          = $exact->upgrader instanceof \WP_Upgrader ? $exact->upgrader : null;
		$this->attempt->pre_existing_maintenance = false;
		$exact->download_consumed                = true;
		$token                                   = $exact->descriptor;
		$owned                                   = $exact->archive;
		if ( null === $token || null === $owned || null === $exact->archive_identity || ! hash_equals( $exact->token, $package ) || ! $this->matches_operation( $hook_extra ) ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		$this->attempt->start( $token );
		if ( $reply instanceof \WP_Error ) {
			$this->attempt->observe_wordpress_error( $reply );
			return $reply;
		}
		if ( false !== $reply || ! SelectedRuntimeState::direct_filesystem_available() ) {
			return $this->exact_download_failure( $exact, 'unverified_pre_download' );
		}
		if ( ! ReleaseDownloadTransport::file_mod_allowed( 'ran_wp_release_updater_install' ) ) {
			return $this->exact_download_failure( $exact, 'policy_blocked', 'file_mods_disabled' );
		}
		return $this->admit_download_archive( $token, $upgrader instanceof \Plugin_Upgrader, $owned, $exact );
	}

	/**
	 * Shared post-token pre-download verification and InstallAttempt::begin() handoff for native and exact upgrades.
	 *
	 * @param OwnedCopy|null $pre_acquired
	 */
	private function admit_download_archive( IdentityDescriptor $token, bool $multi_run, ?array $pre_acquired, ?ExactInstallInvocation $exact ): mixed {
		$this->arm_crash_guard();
		$is_exact            = null !== $exact;
		$working_copy_reason = $this->target_directory_refusal_reason();
		if ( null !== $working_copy_reason ) {
			return $this->fail_download_admission( $exact, 'target_is_working_copy', $working_copy_reason );
		}
		if ( ! self::zip_archive_enabled() ) {
			return $this->fail_download_admission( $exact, 'archive_zip_extension_unavailable' );
		}
		if ( $is_exact && ( ! $this->live() || ! $this->verify_mutation_lock() ) ) {
			return $this->fail_download_admission( $exact, 'binding_fence_lost', $this->updater_lock->last_failure_reason() );
		}
		$reason = null;
		$detail = null;
		$fault  = null;
		$fresh  = $this->refresh_download_binding( $token, $is_exact, $reason, $detail, $fault );
		if ( is_string( $fresh ) ) {
			return $this->fail_download_admission( $exact, $fresh, $reason, $detail, $fault );
		}
		if ( $is_exact && $this->bound_installed_version() !== $exact->installed_version ) {
			return $this->fail_download_admission( $exact, 'confirmation_changed' );
		}
		$owned = $pre_acquired;
		if ( ! $is_exact ) {
			try {
				$failure = $this->acquire_validated_archive( $fresh, $owned, null, $reason, $detail, $fault );
			} catch ( \Throwable $error ) {
				if ( null !== $owned ) {
					InstallAttempt::discard_artifact( $owned['artifact'] );
				}
				$this->clear_pending( true, true, RequestProtocolValidator::is_observer_error( $error ) );
				throw $error;
			}
			if ( null !== $failure || null === $owned ) {
				if ( null !== $owned ) {
					$this->discard_artifact_or_report( $owned['artifact'] );
				}
				return $this->fail_download_admission( null, $failure ?? 'acquisition_identity_invalid', $reason, $detail, $fault );
			}
		}
		/** @var OwnedCopy $owned */
		$identity = $is_exact ? $exact->archive_identity : $owned['identity'];
		$proof    = null;
		if ( ! $this->verify_mutation_lock() || ! $this->live() ) {
			$fail_code   = 'binding_fence_lost';
			$fail_reason = $this->updater_lock->last_failure_reason();
		} else {
			$proof       = null !== $identity && InstallAttempt::same_stat_identity( $owned['path'], $fresh, $identity, $owned['size'] )
				? $owned['proof']->archive_proof( $fresh, $owned['sha256'], $owned['size'] )
				: null;
			$fail_code   = 'acquisition_identity_invalid';
			$fail_reason = null;
		}
		if ( null === $proof || null === $identity ) {
			if ( ! $is_exact ) {
				$this->discard_artifact_or_report( $owned['artifact'] );
			}
			return $this->fail_download_admission( $exact, $fail_code, $fail_reason );
		}
		$this->attempt->begin( $owned['artifact'], $owned['path'], $identity, $proof, multi_run: $multi_run );
		if ( $is_exact ) {
			$exact->archive                  = null;
			$exact->archive_identity         = null;
			$this->attempt->queued_multi_run = false;
		} else {
			$this->schedule_finalization();
		}
		return $owned['path'];
	}

	/** @param CheckFault|null $fault */
	private function fail_download_admission( ?ExactInstallInvocation $exact, string $code, ?string $reason = null, ?string $detail = null, ?array $fault = null ): mixed {
		return null !== $exact
			? $this->exact_download_failure( $exact, $code, $reason, $detail, $fault )
			: $this->fail_pending( $code, false, $reason, $detail, null, $fault );
	}

	/** @param array{artifact_identity:string,artifact_sha256:string,installed_version:string} $confirmation */
	private function run_exact_install( ExactInstallInvocation $exact, string $release_identity, string $tag, string $expected_version, bool $older_intended, array $confirmation ): string {
		$this->begin_operation();
		if ( ! $this->acquire_mutation_lock( false ) ) {
			$this->failure( 'binding_fence_lost', false, $this->updater_lock->last_failure_reason() );
			return 'binding_fence_lost';
		}
		$exact->lease_claimed = true;
		$this->schedule_finalization();
		if ( defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active() ) {
			return 'maintenance_active';
		}
		try {
			$descriptor = $this->adapter->inspect( $release_identity, $tag );
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			return 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable';
		} catch ( \Throwable ) {
			return 'release_unavailable';
		}
		$invalid = $exact->validate_descriptor( $descriptor, $release_identity, $tag, $expected_version, $older_intended, $confirmation );
		if ( null !== $invalid ) {
			return $invalid;
		}
		if ( ! $this->descriptor_admitted( $descriptor ) ) {
			return 'candidate_not_eligible';
		}
		if ( ! $this->live() || ! $this->verify_mutation_lock() ) {
			$this->failure( 'binding_fence_lost', false, $this->updater_lock->last_failure_reason() );
			return 'binding_fence_lost';
		}
		$failure = $this->acquire_validated_archive( $descriptor, $exact->archive, $exact );
		if ( null !== $failure || null === $exact->archive ) {
			return $failure ?? 'acquisition_identity_invalid';
		}
		if ( null === $descriptor->to_array()['artifact_sha256'] && ! hash_equals( $confirmation['artifact_sha256'], $exact->archive['sha256'] ) ) {
			if ( ! $exact->discard_archive() ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			return 'confirmation_changed';
		}
		$exact->archive_identity = $exact->archive['identity'];
		if ( ! $this->live() || ! $this->descriptor_admitted( $descriptor ) || ! $this->verify_mutation_lock() ) {
			$this->failure( 'binding_fence_lost', false, $this->updater_lock->last_failure_reason() );
			return 'binding_fence_lost';
		}
		if ( defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active() ) {
			if ( ! $exact->discard_archive() ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
			return 'maintenance_active';
		}
		$offer = $this->offer_projection()->offer_entry(
			$descriptor,
			$exact->token,
			false,
			$this->target_type,
			$this->binding_hash,
			$this->offer_projection()->candidate_headers_for( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) )
		) + array( 'new_version' => $descriptor->to_array()['version'] );
		try {
			$result = $exact->run_with_overlay( $this->target_type, $this->installed_identity, $this->installed_directory, $offer, fn (): bool => $this->live() );
		} finally {
			if ( $this->attempt->disarm_crash_guard() && function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', array( $this, 'recover_aborted_temp_backup' ), 9 );
			}
		}
		if ( null === $exact->finalization && ( $exact->restore_pending() || $exact->restore_failed ) ) {
			return 'backup_restore_pending';
		}
		if ( ! $exact->download_consumed || ! is_array( $result ) || $result !== $exact->upgrader->result || ! $this->attempt->completion_observed || $result !== $this->attempt->install_result ) {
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

	public function filter_pre_unzip_file( mixed $pre = null, mixed $file = '', mixed $destination = '', mixed $needed_dirs = array(), mixed $required_space = 0.0 ): mixed {
		unset( $destination, $needed_dirs, $required_space );
		if ( ! $this->attempt->active || ! is_string( $file ) || ! is_string( $this->attempt->archive() ) || ! hash_equals( $this->attempt->archive(), $file ) ) {
			return $pre;
		}
		if ( null !== $pre ) {
			return $pre instanceof \WP_Error ? $this->preserve_incoming_error( $pre ) : $this->fail_pending( 'unverified_pre_unzip_result' );
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		if ( ! ReleaseDownloadTransport::file_mod_allowed( 'ran_wp_release_updater_install' ) ) {
			return $this->fail_pending( 'policy_blocked', false, 'file_mods_disabled' );
		}
		$current = $this->descriptor;
		if (
			! SelectedRuntimeState::direct_filesystem_available()
			|| ! $this->verify_mutation_lock()
			|| ! $current instanceof IdentityDescriptor
			|| ! $this->descriptor_admitted( $current )
			|| ! $this->attempt->verify_archive_for_extraction( $file, $current )
		) {
			return $this->fail_pending( 'archive_changed_before_extraction' );
		}
		$open_failure = ZipArchiveInspector::verify_readable( $file );
		if ( null !== $open_failure ) {
			return $this->fail_pending( 'zip_unavailable' === $open_failure ? 'archive_zip_extension_unavailable' : 'archive_unreadable' );
		}
		if ( ! self::zip_archive_enabled() ) {
			return $this->fail_pending( 'archive_zip_extension_unavailable' );
		}
		return ! $this->live() || ! $this->attempt->admit_extraction() ? $this->fail_pending( 'archive_changed_before_extraction' ) : null;
	}

	public function filter_source_selection( mixed $source = '', mixed $remote_source = '', mixed $upgrader = null, mixed $hook_extra = array() ): mixed {
		unset( $remote_source );
		if ( ! is_array( $hook_extra ) || ! $this->matches_operation( $hook_extra ) ) {
			return $source;
		}
		if ( $upgrader instanceof \WP_Upgrader ) {
			$this->attempt->set_backup_context( $upgrader, is_array( $hook_extra['temp_backup'] ?? null ) && array() !== $hook_extra['temp_backup'] ? $hook_extra['temp_backup'] : null );
		}
		if ( $source instanceof \WP_Error ) {
			return $this->preserve_incoming_error( $source );
		}
		if ( ! $this->live() ) {
			return null === $this->operation_guard && ! $this->attempt->active ? $source : $this->fail_pending( 'runtime_liveness_lost' );
		}
		$current = $this->descriptor;
		if ( ! $this->admitted_for_stage( $current ) || ! is_string( $source ) || ! $this->matches_staged_metadata( $source, (string) $current->to_array()['version'] ) ) {
			return $this->fail_pending( 'staged_package_identity_invalid' );
		}
		if ( ! $this->live() || ! $this->descriptor_admitted( $current ) ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$working_copy_reason = $this->target_directory_refusal_reason();
		if ( null !== $working_copy_reason ) {
			return $this->fail_pending( 'target_is_working_copy', false, $working_copy_reason );
		}
		if ( ! $this->attempt->verify_staging() ) {
			return $this->fail_pending( 'staged_package_identity_invalid' );
		}
		$had_native_owner = null !== $this->attempt->native_owner;
		if ( ! $this->begin_native_mutation() ) {
			return $this->fail_pending( 'runtime_liveness_lost', ! $had_native_owner && ( null !== $this->attempt->native_owner || null !== $this->attempt->exact() ) );
		}
		$exact = $this->attempt->exact();
		if ( null !== $exact && $this->bound_installed_version() !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed', true );
		}
		$working_copy_reason = $this->target_directory_refusal_reason();
		if ( null !== $working_copy_reason ) {
			if ( null !== $exact ) {
				$exact->download_failure = 'target_is_working_copy';
			}
			// Record outcome before clear_pending() runs native_mutation_complete, then call failure() after so status['failure_code'] stays target_is_working_copy.
			$this->diagnose( 'target_is_working_copy', null, true );
			$this->clear_pending( true, true );
			return $this->failure( 'target_is_working_copy', true, $working_copy_reason );
		}
		$this->attempt->admit_theme_error_bridge( $upgrader, $hook_extra, $this->target_type );
		$this->arm_crash_guard();
		return $source;
	}

	public function filter_pre_install( mixed $response = true, mixed $hook_extra = array() ): mixed {
		if ( ! is_array( $hook_extra ) || ! $this->matches_operation( $hook_extra ) ) {
			return $response;
		}
		if ( $response instanceof \WP_Error ) {
			return $this->preserve_incoming_error( $response );
		}
		if ( ! $this->live() ) {
			return null === $this->operation_guard && ! $this->attempt->active ? $response : $this->fail_pending( 'runtime_liveness_lost' );
		}
		$working_copy_reason = $this->target_directory_refusal_reason();
		if ( null !== $working_copy_reason ) {
			return $this->fail_pending( 'target_is_working_copy', false, $working_copy_reason );
		}
		if ( ! $this->admitted_for_stage( $this->descriptor ) ) {
			return $this->fail_pending( 'unverified_pre_install' );
		}
		if ( ! $this->live() ) {
			return $this->fail_pending( 'runtime_liveness_lost' );
		}
		$exact = $this->attempt->exact();
		if ( null !== $exact && $this->bound_installed_version() !== $exact->installed_version ) {
			$exact->download_failure = 'confirmation_changed';
			return $this->fail_pending( 'confirmation_changed' );
		}
		return $response;
	}

	public function capture_install_package_result( mixed $result = null, mixed $hook_extra = array() ): mixed {
		if ( ! is_array( $hook_extra ) || ! $this->matches_operation( $hook_extra ) || null !== $this->attempt->exact()?->finalization ) {
			return $result;
		}
		$this->attempt->note_temp_backup( $hook_extra );
		if ( $result instanceof \WP_Error ) {
			$this->maybe_disarm_pre_move_temp_backup( $result, $hook_extra );
			$this->arm_deferred_restore_check( true );
		}
		if ( $this->attempt->matches_preserved_error( $result ) ) {
			$this->clear_pending();
			return $result;
		}
		$this->attempt->observe_wordpress_error( $result );
		if ( $result instanceof \WP_Error && NativeTargetValidator::is_owned_wp_error( $result ) ) {
			$this->clear_pending();
			return $result;
		}
		if ( null === $this->attempt->native_owner && ! $this->live() ) {
			return $this->attempt->active ? $this->fail_and_disarm( 'runtime_liveness_lost', null, $hook_extra ) : $result;
		}
		if ( null !== $this->attempt->native_owner && ( $result instanceof \WP_Error || false === $result ) ) {
			$this->attempt->capture_install_result( $result );
		}
		if ( ! $this->attempt->active || $result instanceof \WP_Error || false === $result ) {
			if ( $result instanceof \WP_Error ) {
				$wordpress_code = RequestProtocolValidator::screen_wordpress_code( (string) $result->get_error_code() );
				try {
					$outgoing = $this->failure( 'unverified_install_result', true, null !== $wordpress_code ? 'core_install_error' : 'unverified_install_result', $wordpress_code, wordpress_code: $wordpress_code );
				} catch ( \Throwable $error ) {
					$this->clear_pending( true, true, RequestProtocolValidator::is_observer_error( $error ) );
					throw $error;
				}
				if ( $outgoing instanceof \WP_Error && $this->attempt->arm_theme_error_bridge( $result, $outgoing ) ) {
					add_action( 'upgrader_process_complete', array( $this, 'restore_theme_error_result' ), PHP_INT_MIN, 2 );
					return $outgoing;
				}
				$this->clear_pending();
				return $outgoing;
			}
			return $this->fail_and_disarm( 'unverified_install_result', 'install_result_missing', $hook_extra );
		}
		if ( ! $this->attempt->capture_install_result( $result ) ) {
			return $this->fail_and_disarm( 'unverified_install_result', null, $hook_extra );
		}
		$settle_token = $this->attempt->lock_token_to_settle();
		if ( null !== $settle_token ) {
			$this->updater_lock->mark_multi_run_settled( $settle_token );
		}
		return $result;
	}

	/** @param array<string,mixed> $hook_extra */
	private function fail_and_disarm( string $code, ?string $reason, array $hook_extra ): mixed {
		$this->attempt->note_temp_backup( $hook_extra );
		$this->arm_deferred_restore_check( true );
		$outgoing = $this->fail_pending( $code, false, $reason );
		$this->maybe_disarm_pre_move_temp_backup( $outgoing, $hook_extra );
		return $outgoing;
	}

	public function restore_theme_error_result( mixed $upgrader = null, mixed $hook_extra = array() ): void {
		if ( is_array( $hook_extra ) && NativeTargetValidator::matches_completion( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			$this->attempt->restore_theme_error_result( $upgrader );
		}
	}

	public function observe_completion( mixed $upgrader = null, mixed $hook_extra = array() ): void {
		$exact = $this->attempt->exact();
		if ( null === $exact ) {
			$this->prune_disarmed_temp_restores( $upgrader instanceof \WP_Upgrader ? $upgrader : null );
		}
		if ( ! is_array( $hook_extra ) ) {
			return;
		}
		if ( null !== $exact ) {
			$field = 'plugin' === $this->target_type ? 'plugins' : 'themes';
			if ( $exact->upgrader !== $upgrader || array( $this->installed_identity ) !== ( $hook_extra[ $field ] ?? array( $hook_extra[ $this->target_type ] ?? null ) ) ) {
				return;
			}
		}
		if ( ( null !== $this->attempt->native_owner || $this->live() ) && NativeTargetValidator::matches_completion( $hook_extra, $this->target_type, $this->installed_identity ) ) {
			$this->clear_discovery_snapshot();
			if ( true === ( $hook_extra['bulk'] ?? false ) && $this->settle_unobserved_bulk_unpack_failure() ) {
				return;
			}
			$this->attempt->observe_completion();
		}
	}

	public function observe_automatic_results( mixed $results = array() ): void {
		if ( ! is_array( $results ) ) {
			return;
		}
		if ( null === $this->attempt->exact() ) {
			$this->prune_disarmed_temp_restores();
		}
		if ( $this->attempt->can_observe_automatic_result() && ( null !== $this->attempt->native_owner || $this->live() ) ) {
			$field   = 'plugin' === $this->target_type ? 'plugin' : 'theme';
			$entries = $results[ $this->target_type ] ?? array();
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( is_object( $entry ) && is_object( $entry->item ?? null ) && ( $entry->item->$field ?? null ) === $this->installed_identity ) {
					$this->attempt->observe_wordpress_error( $entry->result ?? null );
				}
			}
		}
		if ( null === $this->native_mutation_begin && $this->attempt->can_finalize_auto_update() ) {
			$this->finalize_pending_install();
		}
	}

	/** Finalization is deliberately after Core rollback and backup cleanup. */
	public function finalize_pending_install(): void {
		$this->attempt->preserved_error = null;
		$exact                          = $this->attempt->exact();
		$shutdown                       = null !== $exact && doing_action( 'shutdown' );
		$entry                          = $this->attempt->enter_finalization( $shutdown );
		if ( 'entered' !== $entry ) {
			if ( 'interrupted' === $entry && $shutdown ) {
				// The synchronous finalizer was interrupted. There is no second commit or host acknowledgement.
				$this->clear_pending();
				$this->disarm_exact_install();
			}
			return;
		}
		try {
			if ( null === $this->attempt->native_owner && ! $this->live() ) {
				if ( $this->attempt->active ) {
					$this->diagnose( 'runtime_liveness_lost', null, true );
				}
				return;
			}
			if ( ! $this->attempt->active ) {
				return;
			}
			$descriptor = $this->descriptor;
			if ( ( null !== $exact && ! $exact->ready_to_commit ) || ! $descriptor instanceof IdentityDescriptor ) {
				$this->diagnose( 'outcome_uncertain', null );
				return;
			}
			if ( ! $this->descriptor_admitted( $descriptor ) ) {
				$this->diagnose( 'descriptor_admission_rejected', null, true );
				return;
			}
			if ( ! $this->attempt->install_result_captured || ( ! $this->attempt->completion_observed && ! $this->attempt->multi_run ) || ! $this->verify_installed_package( $descriptor ) ) {
				$this->diagnose( 'outcome_uncertain', null );
				return;
			}
			if ( $this->attempt->mark_verified_success() ) {
				$this->headers = $this->offer_projection()->sync_installed_headers( $descriptor, NativeTargetValidator::loaded_headers( $this->headers ) );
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
				if ( $this->attempt->leave_finalization() && function_exists( 'remove_action' ) ) {
					remove_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX );
				}
				if ( $shutdown ) {
					$this->disarm_exact_install();
				}
			}
		}
	}

	/**
	 * Recovers an aborted upgrade at shutdown:9 if a fatal error interrupted download, staging, or file replacement.
	 *
	 * Restores any moved Core temp backup that bypassed shutdown:10 scheduling, deletes the consumed backup on confirmed
	 * restoration, and clears `.maintenance` on confirmed restoration or pre-move abort when maintenance was not already
	 * active before the update, no sibling restore remains pending, and the live target directory exists. On failed
	 * restoration, detaches the backup from deletion and retains `auto_updater.lock`.
	 */
	public function recover_aborted_temp_backup(): void {
		$aborted = $this->attempt->take_aborted_temp_backup();
		if ( null === $aborted ) {
			return;
		}
		$restored = $aborted['staging_verified'] && ( null !== $aborted['backup'] || null !== $this->attempt->exact() ) ? WordPressUpgraderSupport::restore_unscheduled_temp_backups( $aborted['upgrader'], $aborted['backup'], $this->installed_directory ) : null;
		if ( false === $restored ) {
			WordPressUpgraderSupport::detach_temp_backup_entry( $aborted['upgrader'], $aborted['backup'], false );
			$this->attempt->crash_restore_failed = true;
			$exact                               = $this->attempt->exact();
			if ( null !== $exact ) {
				$exact->restore_failed = true;
			}
			return;
		}
		if ( true === $restored ) {
			WordPressUpgraderSupport::detach_temp_backup_entry( $aborted['upgrader'], $aborted['backup'], true );
		}
		$sibling_restore_pending = function_exists( 'has_action' ) && false !== has_action( 'shutdown', array( $aborted['upgrader'], 'restore_temp_backup' ) );
		$clear_maintenance       = ! $aborted['had_maintenance'] && ( true === $restored || true === $this->attempt->exact()?->entered_maintenance || WordPressUpgraderSupport::restored_directory_exists( $this->installed_directory ) );
		if ( $clear_maintenance && ! $sibling_restore_pending && defined( 'ABSPATH' ) && is_file( ABSPATH . '.maintenance' ) ) {
			try {
				$aborted['upgrader']->maintenance_mode( false );
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort .maintenance cleanup during fatal shutdown.
			}
		}
	}

	/**
	 * Verifies Core's shutdown:10 temp-backup restoration at shutdown:11 before shutdown:100 deletes the backup.
	 *
	 * Detaches any surviving backup entry from `$upgrader->temp_backups` and retains `auto_updater.lock` when
	 * restoration failed or left the target directory missing or symlinked.
	 */
	public function verify_deferred_temp_backup_restore(): void {
		$check = $this->attempt->take_deferred_restore_check();
		if ( null === $check ) {
			return;
		}
		$b    = $check['backup'];
		$root = defined( 'WP_CONTENT_DIR' ) ? constant( 'WP_CONTENT_DIR' ) : null;
		$path = $check['expect_restore'] && is_string( $root ) && '' !== trim( $root ) && is_array( $b ) && is_string( $b['dir'] ?? null ) && is_string( $b['slug'] ?? null ) && 1 === preg_match( '/\A(?!\.\.?\z)[^\/\\\\\x00]+\z/', $b['dir'] ) && 1 === preg_match( '/\A(?!\.\.?\z)[^\/\\\\\x00]+\z/', $b['slug'] ) ? rtrim( $root, '/\\' ) . '/upgrade-temp-backup/' . $b['dir'] . '/' . $b['slug'] : null;
		if ( null !== $path ) {
			clearstatcache( true, $path );
		}
		if ( ! WordPressUpgraderSupport::restored_directory_exists( $this->installed_directory ) || ( null !== $path && ( is_dir( $path ) || is_link( $path ) ) ) ) {
			WordPressUpgraderSupport::detach_temp_backup_entry( $check['upgrader'], $b, false );
			$this->attempt->crash_restore_failed = true;
		}
	}

	/** Returns the distinct closed failure reason from the last operation failure, or null when none applies. */
	public function last_failure_reason(): ?string {
		return $this->last_failure_reason;
	}

	/** Prunes only disarmed pre-move entries from WP_Upgrader::$temp_restores, preserving any genuine post-move bulk restores. */
	public function prune_disarmed_temp_restores( ?\WP_Upgrader $upgrader = null ): void {
		if ( $this->attempt->prune_disarmed_temp_restores( $upgrader ) && function_exists( 'remove_action' ) ) {
			remove_action( 'shutdown', array( $this, 'prune_disarmed_temp_restores' ), 9 );
		}
	}

	/** @return list<string> */
	public function diagnostics(): array {
		return array() === $this->diagnostics && null !== $this->header_failure_code
			? array( $this->effective_header_failure() )
			: $this->diagnostics;
	}

	/** @return array{candidate_header_version:string|null,candidate_tag:string|null,candidate_validation_code:string|null,candidate_version:string|null,failure_code:string|null,installed_version:string|null,last_check:int|null,offered_release_identity:string|null,offered_version:string|null,relationship:string|null,last_native_outcome:array<string,mixed>|null} */
	public function status( bool $load_headers = false ): array {
		$outcome = ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live() ? $this->last_native_outcome : null;
		$status  = $this->status;
		if ( $load_headers && $this->live() && $this->ensure_headers_loaded() && null === $status['installed_version'] && is_array( $this->headers ) && '' !== ( $this->headers['Version'] ?? '' ) ) {
			$status['installed_version'] = $this->headers['Version'];
		}
		if ( null === $status['failure_code'] && null !== $this->header_failure_code ) {
			$status['failure_code'] = $this->effective_header_failure();
		}
		return array_merge( $status, array( 'last_native_outcome' => $outcome ) );
	}

	public function refresh(): bool {
		if ( $this->attempt->is_busy_for_refresh() ) {
			return false;
		}
		$this->offer_projection()->reset_for_refresh();
		$this->attempt->preserved_error = null;
		if ( ! $this->live() ) {
			$this->clear_pending();
			return false;
		}
		$this->reset_refresh_state( true );
		$this->status = self::EMPTY_STATUS;
		++$this->refresh_epoch;
		$this->clear_discovery_snapshot();
		$this->attempt->queued_multi_run = false;
		$this->clear_pending();
		// Evict only this target's cached offer, checked entry, metadata, and ETag without clearing peer plugins.
		$this->offer_projection()->evict_for_refresh( $this->target_type );
		return true;
	}

	private function reset_refresh_state( bool $remove_raw_host_hooks ): void {
		$this->offer_projection()->reset_for_refresh();
		$this->attempt->preserved_error          = null;
		$this->attempt->pre_existing_maintenance = null;
		$this->diagnostics                       = array();
		$this->last_failure_reason               = null;
		if ( null !== $this->header_loader ) {
			$this->headers             = null;
			$this->header_failure_code = null;
			if ( $remove_raw_host_hooks && function_exists( 'remove_filter' ) ) {
				foreach ( array_keys( $this->registered_raw_host_hooks ) as $hook ) {
					remove_filter( $hook, array( $this, 'filter_update' ), 10 );
					unset( $this->registered_raw_host_hooks[ $hook ] );
				}
			}
		}
	}

	private function offer_projection(): NativeOfferProjection {
		return $this->offer_projection ??= new NativeOfferProjection( $this->installed_identity, $this->update_uri );
	}

	/**
	 * @param array<string,mixed> $package_data
	 * @return array{0:mixed,1:DiscoveryResult}
	 */
	private function checked_update( mixed $update, array $package_data, mixed $prior_transient ): array {
		$installed   = is_string( $package_data['Version'] ?? null ) ? $package_data['Version'] : '';
		$runtime_uri = is_string( $package_data['UpdateURI'] ?? null ) ? $package_data['UpdateURI'] : '';
		$epoch       = $this->refresh_epoch;
		$outcome     = $this->discover_offer( $installed, $runtime_uri, null, true, true, $prior_transient );
		$snapshot    = $this->refresh_epoch === $epoch ? $prior_transient : null;
		if ( null === $outcome->descriptor && 'not_modified' === $outcome->reason ) {
			$resolved = $this->resolve_not_modified( $installed, $runtime_uri, false, $snapshot, $outcome );
			$outcome  = $resolved['outcome'];
			if ( $resolved['descriptor'] instanceof IdentityDescriptor ) {
				$token = NativeOfferProjection::encode_token( $resolved['descriptor'], $this->binding_hash, NativeOfferProjection::METADATA_TOKEN_PREFIX );
				if ( null !== $token ) {
					return array( $this->build_offer( $resolved['descriptor'], $token ), $outcome );
				}
				$this->offer_projection()->evict_stored_etag( $this->target_type );
				$outcome = $this->discover_offer( $installed, $runtime_uri, $outcome->check_id, true, false, false );
			}
		} elseif ( null === $outcome->descriptor && self::is_transient_discovery_failure( $outcome->check_fault ) ) {
			$preserved = $this->refresh_epoch === $epoch
				? $this->preserve_on_transient_failure( $installed, $outcome, $snapshot )
				: null;
			if ( null !== $preserved ) {
				return array( $preserved, $outcome );
			}
		}
		if ( null === $outcome->descriptor || null === $outcome->token ) {
			if ( ( $outcome->search_exhausted || ! in_array( $outcome->reason, array( 'not_modified', 'no_candidates', 'no_newer_candidate' ), true ) ) && ! self::is_transient_discovery_failure( $outcome->check_fault ) ) {
				$this->offer_projection()->clear_pending_etag( true );
			}
			$fallback = ( 'policy_disabled' === $outcome->reason || 'policy_forced_off' === $outcome->reason || 'candidate_admission_rejected' === $this->status['candidate_validation_code'] ) ? false : $update;
			return array( $fallback, $outcome );
		}
		return array(
			$this->build_offer( $outcome->descriptor, $outcome->token ),
			$outcome->with( descriptor: $outcome->descriptor, reason: 'update_available', token: $outcome->token ),
		);
	}

	/** @return CheckReport */
	private function read_only_check( bool $is_busy ): array {
		if ( $is_busy ) {
			$this->status = self::EMPTY_STATUS;
			return $this->check_report( 'runtime_busy' );
		}
		$outcome = $this->preflight_discovery( 'read_only', null, null, null );
		if ( null === $outcome ) {
			$installed                  = $this->status['installed_version'] ?? '';
			$this->status['last_check'] = time();
			// Always discover afresh: a native snapshot must not answer, so every check is observed.
			$this->discovery_snapshot = null;
			$outcome                  = $this->discover( $installed, null, true, false, null );
			if ( $outcome->descriptor instanceof IdentityDescriptor ) {
				$outcome = $outcome->with(
					descriptor: $outcome->descriptor,
					reason: NativeTargetValidator::manual_eligible( $outcome->descriptor ) ? 'newer_release_observed' : 'candidate_not_eligible',
				);
			}
		}
		return $this->finish_check_report( $outcome, $outcome->reason, null, 'none', false );
	}

	/** @return CheckReport */
	private function refresh_single_target( mixed $prior_transient ): array {
		$this->clear_discovery_snapshot();
		$offered  = false;
		$epoch    = $this->refresh_epoch;
		$outcome  = $this->discover_offer( null, null, null, true, true, $prior_transient );
		$snapshot = $this->refresh_epoch === $epoch ? $prior_transient : null;
		if ( null === $outcome->descriptor && 'not_modified' === $outcome->reason && $this->live() ) {
			$outcome = $this->resolve_not_modified( $this->status['installed_version'] ?? '', null, true, $snapshot, $outcome )['outcome'];
		}
		$reason              = $outcome->reason;
		$transient_persisted = false;
		$write_failed        = false;
		$wrote_transient     = false;
		$is_live             = $this->live();
		$projection          = $this->offer_projection();
		$has_offer           = null !== $outcome->descriptor && null !== $outcome->token;
		if ( $is_live && ( $has_offer || $outcome->evict_cached || in_array( $reason, array( 'no_candidates', 'no_newer_candidate', 'candidate_rejected', 'candidate_not_eligible' ), true ) ) ) {
			$wrote_transient = true;
			if ( $has_offer ) {
				/** @var IdentityDescriptor $found_descriptor */
				$found_descriptor = $outcome->descriptor;
				/** @var string $found_token */
				$found_token                         = $outcome->token;
				$projected_status                    = $this->status;
				$projected_status['offered_version'] = (string) $found_descriptor->to_array()['version'];
				$projection->stage_check_outcome( $this->target_type, NativeFailureCatalog::check_facts( $projected_status, 'update_available', $outcome->newest_rejection ), 'update_available', $snapshot );
				$persisted = $projection->upsert_target_offer( $found_descriptor, $found_token, $this->status['installed_version'] ?? '', $this->target_type, $this->policy, $this->binding_hash, $this->target_binding );
				if ( $persisted ) {
					$offered                                  = true;
					$this->status['offered_version']          = (string) $found_descriptor->to_array()['version'];
					$this->status['offered_release_identity'] = $found_descriptor->release_identity();
					$reason                                   = 'update_available';
				}
			} else {
				$evict_facts = NativeFailureCatalog::check_facts( $this->status, $reason, $outcome->newest_rejection );
				$evict_fault = 'failed' === $evict_facts['status'] ? $outcome->check_fault : null;
				$projection->stage_check_outcome( $this->target_type, $evict_facts, null !== $evict_fault ? $evict_fault['code'] : $evict_facts['reason'], $snapshot );
				$persisted = $projection->evict_target_offer( $this->status['installed_version'] ?? '', $this->target_type );
			}
			if ( $persisted ) {
				$transient_persisted = true;
			} else {
				$projection->clear_pending_last_check();
				$write_failed = true;
				$reason       = 'unexpected_failure';
			}
		}
		if ( ! $is_live || ( $wrote_transient && ! $this->live() ) ) {
			$this->descriptor = null;
			$this->status     = self::EMPTY_STATUS;
			$this->complete_check_observation( $outcome->check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost', false );
		}
		$persist_mode = ( $transient_persisted || $write_failed || 'filesystem_unsupported' === $reason ) ? 'none' : 'persist';
		return $this->finish_check_report( $outcome, $reason, $offered, $persist_mode, true, false );
	}

	private function discover( string $installed, ?string $check_id, bool $observe_check, bool $use_conditional, mixed $prior_transient ): DiscoveryResult {
		$newest_rejection        = null;
		$check_fault             = null;
		$sent_etag               = null;
		$received_etag           = null;
		$sent_offer_fingerprint  = null;
		$reason                  = 'release_list_failed';
		$search_exhausted        = false;
		$saw_not_newer           = false;
		$rejected                = false;
		$skipped_newer_candidate = false;
		$normalized_installed    = ReleaseVersion::normalize_header( $installed );
		if ( ! is_string( $normalized_installed ) ) {
			return new DiscoveryResult( reason: $reason, check_id: $check_id );
		}
		$reused = $this->reusable_discovery( $normalized_installed );
		if ( $reused instanceof IdentityDescriptor ) {
			return new DiscoveryResult( descriptor: $reused, reason: $reason, check_id: $check_id );
		}
		if ( $observe_check && null === $check_id ) {
			$check_id = $this->start_check_observation();
		}
		$this->clear_discovery_snapshot();
		$discovery_epoch = $this->discovery_epoch;
		$binding_hash    = $this->binding_hash;
		$conditional     = array();
		$runtime_version = NativeOfferProjection::runtime_version( $this->selected_runtime_state );
		$projection      = $this->offer_projection();
		if ( $use_conditional ) {
			$stored_conditional = $projection->stored_conditional( $this->target_type, $binding_hash, $normalized_installed, $runtime_version, $prior_transient );
			if ( null !== $stored_conditional ) {
				$sent_etag              = $stored_conditional['etag'];
				$sent_offer_fingerprint = $stored_conditional['offer_fingerprint'];
				$conditional['etag']    = $sent_etag;
			}
		}
		$finish = static function ( string $code, ?IdentityDescriptor $found = null, bool $exhausted = false, ?array $rejection = null, ?array $fault = null ) use ( &$check_id, &$sent_etag, &$received_etag, &$sent_offer_fingerprint ): DiscoveryResult {
			/** @var RejectedCandidate|null $rejection */
			/** @var CheckFault|null $fault */
			return new DiscoveryResult(
				descriptor: $found,
				reason: $code,
				check_id: $check_id,
				search_exhausted: $exhausted,
				newest_rejection: $rejection,
				check_fault: $fault,
				sent_etag: $sent_etag,
				received_etag: $received_etag,
				sent_offer_fingerprint: $sent_offer_fingerprint,
			);
		};
		try {
			$listed     = $this->adapter->list_releases( $conditional );
			$candidates = $listed['candidates'] ?? null;
		} catch ( \Throwable $failure ) {
			$reason                                    = self::preserved_discovery_code( $failure, 'release_list_failed' );
			$this->status['candidate_validation_code'] = $reason;
			return $finish( $reason, fault: NativeFailureCatalog::check_fault_from_throwable( $failure ) );
		}
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 ) {
			$this->status['candidate_validation_code'] = 'candidate_list_invalid';
			return $finish( 'candidate_invalid' );
		}
		if ( $use_conditional ) {
			$raw_etag      = is_array( $listed['conditional'] ?? null ) ? ( $listed['conditional']['etag'] ?? null ) : null;
			$received_etag = ReleaseCustodyService::valid_etag( $raw_etag ) ? $raw_etag : null;
		}
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) || ! is_string( $candidate['release_identity'] ?? null ) || ! is_string( $candidate['tag'] ?? null ) || ! is_string( $candidate['version'] ?? null ) ) {
				$this->status['candidate_validation_code'] = 'candidate_invalid';
				return $finish( 'candidate_invalid' );
			}
			$relationship = ReleaseVersion::relationship( $candidate['version'], $installed );
			if ( ReleaseVersion::RELATIONSHIP_SAME === $relationship || ReleaseVersion::RELATIONSHIP_OLDER === $relationship ) {
				$saw_not_newer = true;
				if ( $rejected ) {
					continue;
				}
			}
			$this->status['candidate_tag']     = $candidate['tag'];
			$this->status['candidate_version'] = $candidate['version'];
			$this->status['relationship']      = $relationship;
			if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
				if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship ) {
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
			$fault    = null;
			$admitted = $this->inspect_and_admit_candidate( $candidate, true, $newest_rejection, $reason, null, $fault );
			if ( 'skip' === $admitted ) {
				$skipped_newer_candidate = true;
				continue;
			}
			if ( ! $admitted instanceof IdentityDescriptor ) {
				return $finish( $reason, rejection: $newest_rejection, fault: $fault );
			}
			$this->status['candidate_validation_code'] = null;
			$this->descriptor                          = $admitted;
			if ( $use_conditional ) {
				if ( ! $skipped_newer_candidate && true !== ( $listed['search_exhausted'] ?? null ) && null !== $received_etag ) {
					$projection->stage_etag( $received_etag, $binding_hash, $normalized_installed, $admitted->fingerprint_value(), $runtime_version );
				} elseif ( $skipped_newer_candidate || null !== $sent_etag ) {
					$projection->clear_pending_etag( true );
				}
			}
			$is_live = $this->live();
			if ( $this->native_discovery_reuse && $is_live && $this->discovery_epoch === $discovery_epoch ) {
				$this->discovery_snapshot = array(
					'descriptor' => $admitted,
					'installed'  => $normalized_installed,
				);
			}
			return $finish( $reason, found: $is_live ? $admitted : null );
		}
		if ( true === ( $listed['not_modified'] ?? null ) && ! $rejected ) {
			$reason      = 'not_modified';
			$check_fault = NativeFailureCatalog::check_fault( 'not_modified' );
			if ( $use_conditional && null !== ( $received_etag ?? $sent_etag ) ) {
				$projection->stage_etag( $received_etag ?? $sent_etag, $binding_hash, $normalized_installed, $sent_offer_fingerprint, $runtime_version );
			}
		} elseif ( false === ( $listed['not_modified'] ?? null ) ) {
			$list_exhausted = $listed['search_exhausted'] ?? null;
			if ( true === $list_exhausted ) {
				$search_exhausted = true;
				if ( ! $rejected ) {
					if ( $saw_not_newer ) {
						$reason                                    = 'no_newer_candidate';
						$this->status['candidate_validation_code'] = 'candidate_not_newer';
					} else {
						$reason                                    = 'search_exhausted';
						$this->status['candidate_validation_code'] = 'search_exhausted';
						$check_fault                               = NativeFailureCatalog::check_fault( 'search_exhausted' );
					}
				}
				if ( $use_conditional ) {
					$projection->clear_pending_etag( null !== $sent_etag );
				}
			} elseif ( ! $rejected && false === $list_exhausted ) {
				$reason = array() === $candidates ? 'no_candidates' : 'no_newer_candidate';
				if ( $use_conditional && null !== $received_etag ) {
					$projection->stage_etag( $received_etag, $binding_hash, $normalized_installed, null, $runtime_version );
				} elseif ( $use_conditional && null !== $sent_etag ) {
					$projection->clear_pending_etag( true );
				}
			} elseif ( $use_conditional && ( $rejected || null !== $sent_etag ) ) {
				$projection->clear_pending_etag( true );
			}
			$search_exhausted = $search_exhausted || ( $rejected && ! $saw_not_newer && 8 === count( $candidates ) );
		}
		return $finish( $reason, exhausted: $search_exhausted, rejection: $newest_rejection, fault: $check_fault );
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	private function complete_check_observation( ?string $check_id, string $reason, ?array $newest_rejection = null, ?array $check_fault = null, string $persist_mode = 'none', mixed $prior_transient = null ): void {
		$facts            = NativeFailureCatalog::check_facts( $this->status, $reason, $newest_rejection );
		$fault            = ( 'failed' === $facts['status'] || 'not_modified' === $facts['reason'] ) ? $check_fault : null;
		$effective_reason = null !== $fault ? $fault['code'] : $facts['reason'];
		if ( 'stage' === $persist_mode ) {
			$this->offer_projection()->stage_check_outcome( $this->target_type, $facts, $effective_reason, $prior_transient );
		} elseif ( 'persist' === $persist_mode ) {
			NativeOfferProjection::record_check_outcome( $this->target_type, $this->installed_identity, $facts, $effective_reason );
		}
		if ( null === $check_id ) {
			return;
		}
		self::observe_check(
			'completed',
			array(
				'check_id'                  => $check_id,
				'status'                    => $facts['status'],
				'reason'                    => $effective_reason,
				'relationship'              => $facts['relationship'],
				'installed_version'         => $facts['installed_version'],
				'candidate_version'         => $facts['candidate_version'],
				'offered_version'           => $facts['offered_version'],
				'candidate_validation_code' => $facts['candidate_validation_code'],
				'rejections'                => 'rejected' === $facts['status'] && null !== $newest_rejection ? $newest_rejection['reasons'] : array(),
				'fault'                     => $fault,
			)
		);
	}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @return CheckReport
	 */
	private function check_report( string $reason, ?bool $offered = null, bool $clear_facts = false, ?array $newest_rejection = null ): array {
		$payload = NativeFailureCatalog::check_facts( $clear_facts ? self::EMPTY_STATUS : $this->status, $reason, $clear_facts ? null : $newest_rejection );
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

	/** @param 'read_only'|'offer' $mode */
	private function preflight_discovery( string $mode, ?string $installed, ?string $runtime_uri, ?string $check_id ): ?DiscoveryResult {
		$is_offer = 'offer' === $mode;
		if ( $is_offer ) {
			$this->begin_operation();
		}
		$this->status                      = self::EMPTY_STATUS;
		$headers_loaded                    = $this->ensure_headers_loaded();
		$loaded_headers                    = NativeTargetValidator::loaded_headers( $this->headers );
		$installed_value                   = $installed ?? ( $headers_loaded ? $loaded_headers['Version'] : '' );
		$valid_installed                   = $headers_loaded && null !== ReleaseVersion::normalize_header( $installed_value );
		$this->status['installed_version'] = $valid_installed ? $installed_value : null;
		if ( ! $valid_installed || ( $is_offer && null !== $runtime_uri && ! NativeTargetValidator::matches_runtime_uri( $runtime_uri, $loaded_headers, $this->update_uri, $this->target_binding ) ) ) {
			$reason     = ( ! $headers_loaded ? $this->header_failure_code : null ) ?? 'runtime_identity_invalid';
			$check_id ??= $this->start_check_observation();
			if ( $is_offer ) {
				$diag_code = ! $headers_loaded && null !== $this->header_failure_code && RequestProtocolValidator::is_native_failure_code( $this->header_failure_code )
					? $this->header_failure_code : 'runtime_package_identity_invalid';
				$this->diagnose( $diag_code, null );
			}
			return new DiscoveryResult( reason: $reason, check_id: $check_id );
		}
		if ( 'forced-off' === $this->policy || ( $is_offer && 'disabled' === $this->policy ) ) {
			return new DiscoveryResult( reason: 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off', check_id: $check_id ?? $this->start_check_observation() );
		}
		if ( ! $is_offer ) {
			$this->begin_operation();
		}
		return SelectedRuntimeState::direct_filesystem_available()
			? null
			: new DiscoveryResult( reason: 'filesystem_unsupported', check_id: $check_id ?? $this->start_check_observation() );
	}

	private function discover_offer( ?string $installed, ?string $runtime_uri, ?string $check_id, bool $recheck_on_exhausted, bool $use_conditional, mixed $prior_transient ): DiscoveryResult {
		$blocked = $this->preflight_discovery( 'offer', $installed, $runtime_uri, $check_id );
		if ( null !== $blocked ) {
			return $blocked;
		}
		$effective_installed        = $this->status['installed_version'] ?? '';
		$this->status['last_check'] = time();
		$outcome                    = $this->discover( $effective_installed, $check_id, true, $use_conditional, $prior_transient );
		if ( ! $outcome->descriptor instanceof IdentityDescriptor && $recheck_on_exhausted && $outcome->search_exhausted ) {
			$outcome = $this->recheck_cached_offer_on_exhausted_search( $effective_installed, $outcome );
		}
		if ( ! $outcome->descriptor instanceof IdentityDescriptor ) {
			return $outcome;
		}
		$token = NativeTargetValidator::manual_eligible( $outcome->descriptor )
			? NativeOfferProjection::encode_token( $outcome->descriptor, $this->binding_hash, NativeOfferProjection::METADATA_TOKEN_PREFIX )
			: false;
		if ( ! is_string( $token ) ) {
			if ( $use_conditional ) {
				$this->offer_projection()->clear_pending_etag( null !== $outcome->sent_etag );
			}
			return $outcome->with( reason: false === $token ? 'candidate_not_eligible' : 'offer_token_unavailable' );
		}
		return $outcome->with( descriptor: $outcome->descriptor, token: $token );
	}

	/**
	 * Resolves a 304 Not Modified response across both automatic and single-target refresh flows,
	 * running one unconditional retry when the cached offer is missing, invalid, or unadmitted.
	 *
	 * @return array{descriptor:?IdentityDescriptor,outcome:DiscoveryResult}
	 */
	private function resolve_not_modified( string $installed, ?string $runtime_uri, bool $is_refresh, mixed $snapshot, DiscoveryResult $outcome ): array {
		$projection        = $this->offer_projection();
		$cached_descriptor = $projection->cached_offer_for_not_modified( $this->target_type, $this->binding_hash, $this->target_binding, $installed, $snapshot );
		$sent_fp           = $outcome->sent_offer_fingerprint;
		$valid_cached      = null !== $cached_descriptor && $this->descriptor_admitted( $cached_descriptor ) && ( null === $sent_fp || hash_equals( $sent_fp, $cached_descriptor->fingerprint_value() ) );
		if ( ( null !== $sent_fp && ! $valid_cached ) || ( null === $sent_fp && null !== $cached_descriptor && ! $this->descriptor_admitted( $cached_descriptor ) ) ) {
			$projection->evict_stored_etag( $this->target_type );
			return array(
				'descriptor' => null,
				'outcome'    => $this->discover_offer( $is_refresh ? null : $installed, $runtime_uri, $outcome->check_id, true, false, false ),
			);
		}
		if ( $is_refresh ) {
			if ( null !== $outcome->received_etag && $outcome->received_etag !== $outcome->sent_etag ) {
				$normalized = ReleaseVersion::normalize_header( $installed );
				if ( is_string( $normalized ) ) {
					$projection->persist_etag_only( $this->target_type, $outcome->received_etag, $this->binding_hash, $normalized, $sent_fp, NativeOfferProjection::runtime_version( $this->selected_runtime_state ) );
				}
			} else {
				$projection->clear_pending_etag();
			}
			return array(
				'descriptor' => null,
				'outcome'    => $outcome,
			);
		}
		return array(
			'descriptor' => $valid_cached ? $cached_descriptor : null,
			'outcome'    => $outcome,
		);
	}

	private function recheck_cached_offer_on_exhausted_search( string $installed, DiscoveryResult $prior ): DiscoveryResult {
		$cached = $this->offer_projection()->cached_offer_descriptor( $this->target_type, $this->binding_hash, $this->target_binding );
		if ( ! $cached instanceof IdentityDescriptor ) {
			return $prior;
		}
		$facts            = $cached->to_array();
		$cached_ver       = (string) $facts['version'];
		$relationship     = ReleaseVersion::relationship( $cached_ver, $installed );
		$newest_rejection = $prior->newest_rejection;
		$reason           = $prior->reason;
		if ( ReleaseVersion::RELATIONSHIP_NEWER !== $relationship ) {
			$this->status['candidate_validation_code'] = ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : 'candidate_not_newer';
			return $prior->with( reason: ReleaseVersion::RELATIONSHIP_INVALID === $relationship ? 'candidate_invalid' : $reason, evict_cached: true );
		}
		$previous                          = array( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] );
		$this->status['candidate_tag']     = (string) $facts['tag'];
		$this->status['candidate_version'] = $cached_ver;
		$this->status['relationship']      = $relationship;
		$candidate                         = array(
			'release_identity' => (string) $facts['release_identity'],
			'tag'              => (string) $facts['tag'],
			'version'          => $cached_ver,
		);
		$fault                             = null;
		$admitted                          = $this->inspect_and_admit_candidate( $candidate, false, $newest_rejection, $reason, $previous, $fault );
		if ( 'evict' === $admitted ) {
			return $prior->with( reason: $reason, evict_cached: true, newest_rejection: $newest_rejection );
		}
		if ( 'skip' === $admitted ) {
			return $prior->with( reason: $reason, newest_rejection: $newest_rejection, clear_fault: true );
		}
		if ( ! $admitted instanceof IdentityDescriptor ) {
			return $prior->with( reason: $reason, newest_rejection: $newest_rejection, check_fault: $fault ?? $prior->check_fault );
		}
		$this->status['candidate_validation_code'] = null;
		$this->descriptor                          = $admitted;
		return $prior->with( descriptor: $this->live() ? $admitted : null, reason: $reason, clear_fault: true, clear_rejection: true );
	}

	/**
	 * Inspects and admits one candidate across both normal listing and exhausted-search cached-offer rechecks.
	 *
	 * @param array{release_identity:string,tag:string,version:string} $candidate
	 * @param RejectedCandidate|null                                   $newest_rejection
	 * @param array{0:?string,1:?string,2:?string,3:?string}|null      $restore_on_unavailable
	 * @param CheckFault|null                                          $fault
	 * @param-out CheckFault|null                                      $fault
	 * @return IdentityDescriptor|'skip'|'evict'|'abort'
	 */
	private function inspect_and_admit_candidate( array $candidate, bool $allow_listed_cache, ?array &$newest_rejection, string &$reason, ?array $restore_on_unavailable = null, ?array &$fault = null ): IdentityDescriptor|string {
		$fault = null;
		try {
			$inspected = $allow_listed_cache && $this->adapter instanceof ReleaseCustodyAdapter
				? $this->adapter->inspect( $candidate['release_identity'], $candidate['tag'], true )
				: $this->adapter->inspect( $candidate['release_identity'], $candidate['tag'] );
			NativeTargetValidator::assert_descriptor_binding( $inspected, $this->target_binding );
		} catch ( \Throwable $failure ) {
			if ( null !== $restore_on_unavailable && $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) && 'release_unavailable' === $failure->release_code ) {
				list( $this->status['candidate_tag'], $this->status['candidate_version'], $this->status['candidate_validation_code'], $this->status['relationship'] ) = $restore_on_unavailable;
				return 'evict';
			}
			if ( ( $failure instanceof ReleaseFailure && NativeFailureCatalog::can_reject_candidate( $failure ) ) || ( null !== $restore_on_unavailable && $failure instanceof InvalidArgumentException ) ) {
				$reason                                    = 'candidate_rejected';
				$this->status['candidate_validation_code'] = 'candidate_inspection_failed';
				NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_inspection_failed', $failure instanceof ReleaseFailure ? $failure : null );
				return 'skip';
			}
			$reason                                    = self::preserved_discovery_code( $failure, 'candidate_inspection_failed' );
			$this->status['candidate_validation_code'] = $reason;
			$fault                                     = NativeFailureCatalog::check_fault_from_throwable( $failure );
			return 'abort';
		}
		if ( ! $this->descriptor_admitted( $inspected ) ) {
			$reason                                    = 'candidate_rejected';
			$this->status['candidate_validation_code'] = 'candidate_admission_rejected';
			NativeFailureCatalog::record_candidate_rejection( $newest_rejection, $candidate['version'], 'candidate_admission_rejected' );
			return 'skip';
		}
		$facts = $inspected->to_array();
		if (
			! hash_equals( $candidate['release_identity'], $facts['release_identity'] )
			|| ! hash_equals( $candidate['tag'], $facts['tag'] )
			|| 0 !== ReleaseVersion::compare( $candidate['version'], $facts['version'] )
		) {
			$reason                                    = 'candidate_descriptor_mismatch';
			$this->status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return 'abort';
		}
		return $inspected;
	}

	/** @return CheckReport */
	private function finish_check_report( DiscoveryResult $outcome, string $reason, ?bool $offered, string $persist_mode, bool $clear_descriptor_on_loss, bool $check_live_before = true ): array {
		if ( $check_live_before && ! $this->live() ) {
			$this->descriptor = $clear_descriptor_on_loss ? null : $this->descriptor;
			$this->status     = self::EMPTY_STATUS;
			$this->complete_check_observation( $outcome->check_id, 'runtime_liveness_lost' );
			return $this->check_report( 'runtime_liveness_lost', null !== $offered ? false : null );
		}
		$report = $this->check_report( $reason, $offered, false, $outcome->newest_rejection );
		$this->complete_check_observation( $outcome->check_id, $reason, $outcome->newest_rejection, $outcome->check_fault, $persist_mode );
		if ( ! $this->live() ) {
			$this->descriptor = $clear_descriptor_on_loss ? null : $this->descriptor;
			$this->status     = self::EMPTY_STATUS;
			return $this->check_report( 'runtime_liveness_lost', null !== $offered ? false : null );
		}
		return $report;
	}

	/**
	 * Carries forward a validated cached offer and prior ETag across a fresh WordPress transient save
	 * when discovery hits a transient transport or rate-limit failure.
	 *
	 * @return array<string,mixed>|null
	 */
	private function preserve_on_transient_failure( string $installed, DiscoveryResult $outcome, mixed $prior_transient ): ?array {
		$projection = $this->offer_projection();
		if ( ! $this->live() ) {
			$projection->clear_pending_etag( true );
			return null;
		}
		$normalized_installed = ReleaseVersion::normalize_header( $installed );
		$runtime_version      = NativeOfferProjection::runtime_version( $this->selected_runtime_state );
		$cached_descriptor    = $projection->cached_offer_for_not_modified( $this->target_type, $this->binding_hash, $this->target_binding, $installed, $prior_transient );
		if ( $cached_descriptor instanceof IdentityDescriptor && $this->descriptor_admitted( $cached_descriptor ) ) {
			$token = NativeOfferProjection::encode_token( $cached_descriptor, $this->binding_hash, NativeOfferProjection::METADATA_TOKEN_PREFIX );
			if ( null !== $token ) {
				if ( null !== $outcome->sent_etag && is_string( $normalized_installed ) && ( null === $outcome->sent_offer_fingerprint || hash_equals( $outcome->sent_offer_fingerprint, $cached_descriptor->fingerprint_value() ) ) ) {
					$projection->stage_etag( $outcome->sent_etag, $this->binding_hash, $normalized_installed, $cached_descriptor->fingerprint_value(), $runtime_version );
				}
				return $this->build_offer( $cached_descriptor, $token );
			}
		}
		if ( null === $cached_descriptor && null !== $outcome->sent_etag && null === $outcome->sent_offer_fingerprint && is_string( $normalized_installed ) ) {
			$projection->stage_etag( $outcome->sent_etag, $this->binding_hash, $normalized_installed, null, $runtime_version );
		} else {
			$projection->clear_pending_etag( true );
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function build_offer( IdentityDescriptor $descriptor, string $token ): array {
		$this->status['offered_version']          = (string) $descriptor->to_array()['version'];
		$this->status['offered_release_identity'] = $descriptor->release_identity();
		return $this->offer_projection()->offer_entry( $descriptor, $token, NativeTargetValidator::automatic_eligible( $descriptor, $this->policy, $this->target_binding ), $this->target_type, $this->binding_hash );
	}

	private function start_check_observation(): ?string {
		$facts = $this->target_binding;
		if (
			! function_exists( 'do_action' )
			|| ! function_exists( 'get_current_blog_id' )
			|| strlen( $facts['provider_code'] ) > 32
			|| strlen( $facts['stable_repository_identity'] ) > 191
			|| strlen( $facts['installed_package_identity'] ) > 255
		) {
			return null;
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

	private function reusable_discovery( string $installed ): ?IdentityDescriptor {
		if ( ! $this->live() || ! $this->native_discovery_reuse || ! is_array( $this->discovery_snapshot ) || $this->discovery_snapshot['installed'] !== $installed ) {
			return null;
		}
		$cached = $this->discovery_snapshot['descriptor'];
		if ( ! $this->descriptor_admitted( $cached ) ) {
			++$this->discovery_epoch;
			$this->discovery_snapshot                  = null;
			$this->status['offered_release_identity']  = null;
			$this->status['offered_version']           = null;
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

	/** @param CheckFault|null $check_fault */
	private static function is_transient_discovery_failure( ?array $check_fault ): bool {
		return is_array( $check_fault ) && in_array( $check_fault['reason'] ?? null, array( 'rate_limited', 'rate_limited_secondary', 'http_timeout', 'http_5xx', 'dns_failed' ), true );
	}

	private static function preserved_discovery_code( \Throwable $failure, string $fallback ): string {
		return $failure instanceof ReleaseFailure && in_array( $failure->release_code, self::PRESERVED_DISCOVERY_FAILURE_CODES, true ) ? $failure->release_code : $fallback;
	}

	private function validator(): PackageIdentityValidator {
		return $this->validator ??= new PackageIdentityValidator();
	}

	private function read_site_transient(): object|false {
		$transient = function_exists( 'get_site_transient' ) ? get_site_transient( $this->transient_name() ) : false;
		return is_object( $transient ) ? $transient : false;
	}

	private function token( IdentityDescriptor $descriptor, string $prefix = self::LEGACY_TOKEN_PREFIX ): ?string {
		return NativeOfferProjection::encode_token( $descriptor, $this->binding_hash, $prefix );
	}

	/** @return array{offer:object|array<string,mixed>,checked:string}|null */
	private function valid_metadata_offer( mixed $cached ): ?array {
		if (
			! is_array( $cached )
			|| ! is_string( $cached['checked'] ?? null )
			|| ! $this->live()
			|| $this->policy_blocked()
			|| ! NativeOfferProjection::has_valid_metadata_shape( $cached, $this->target_type )
			|| ! $this->ensure_headers_loaded()
		) {
			return null;
		}
		$validated = NativeOfferProjection::validated_metadata_entry( $cached, $this->target_type, $this->binding_hash, $this->target_binding, NativeTargetValidator::loaded_headers( $this->headers )['Version'] );
		if ( null === $validated || ! $this->descriptor_admitted( $validated['descriptor'] ) || ! $this->live() ) {
			return null;
		}
		return array(
			'offer'   => $validated['offer'],
			'checked' => $validated['checked'],
		);
	}

	private function policy_blocked(): bool {
		return 'disabled' === $this->policy || 'forced-off' === $this->policy;
	}

	private function begin_operation(): void {
		$this->selected_runtime_state?->begin_operation( $this->target_type );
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

	/** @param CheckFault|null $fault */
	private function exact_download_failure( ExactInstallInvocation $exact, string $code, ?string $reason = null, ?string $detail = null, ?array $fault = null ): mixed {
		$exact->download_failure = $code;
		return $this->failure( $code, true, $reason, $detail, null, $fault );
	}

	/**
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	private function refresh_download_binding( IdentityDescriptor $token, bool $exact_install, ?string &$reason = null, ?string &$detail = null, ?array &$fault = null ): IdentityDescriptor|string {
		$reason = null;
		$detail = null;
		$fault  = null;
		try {
			$fresh = $this->adapter->inspect( $token->release_identity(), (string) $token->to_array()['tag'] );
			NativeTargetValidator::assert_descriptor_binding( $fresh, $this->target_binding );
		} catch ( ReleaseFailure $failure ) {
			$fault  = NativeFailureCatalog::check_fault_from_throwable( $failure );
			$reason = $failure->rejection_reason ?? $fault['reason'];
			$detail = null !== $failure->rejection_reason ? $failure->rejection_detail : $fault['detail'];
			return ! $exact_install && NativeFailureCatalog::can_reject_candidate( $failure ) ? 'release_changed' : 'acquisition_failed';
		} catch ( \Throwable ) {
			$reason = 'operation_failed';
			return 'acquisition_failed';
		}
		if ( $this->attempt->descriptor !== $token || ! $this->verify_mutation_lock() ) {
			$reason = $this->updater_lock->last_failure_reason() ?? 'binding_fence_lost';
			return 'binding_fence_lost';
		}
		$reject = match ( true ) {
			! $this->live() => array( 'runtime_liveness_lost', 'unverified_pre_download' ),
			! $this->descriptor_admitted( $fresh ) => array( 'descriptor_admission_rejected', 'unverified_pre_download' ),
			! NativeTargetValidator::download_version_admitted( $fresh, NativeTargetValidator::loaded_headers( $this->headers )['Version'], $exact_install ) => array( 'download_version_not_admitted', 'unverified_pre_download' ),
			! NativeTargetValidator::descriptor_matches_for_refresh( $token, $fresh ) => array( 'release_changed', 'release_changed' ),
			default => null,
		};
		if ( null !== $reject ) {
			$reason = $reject[0];
			return $reject[1];
		}
		$this->descriptor          = $fresh;
		$this->attempt->descriptor = $fresh;
		return $fresh;
	}

	/**
	 * Acquires and validates a release archive in place, transferring TemporaryArtifact custody without copying.
	 *
	 * @param OwnedCopy|null      $owned
	 * @param CheckFault|null     $fault
	 * @param-out CheckFault|null $fault
	 */
	private function acquire_validated_archive( IdentityDescriptor $descriptor, ?array &$owned, ?ExactInstallInvocation $exact = null, ?string &$failure_reason = null, ?string &$failure_detail = null, ?array &$fault = null ): ?string {
		$artifact            = null;
		$failure_reason      = null;
		$failure_detail      = null;
		$fault               = null;
		$failure             = 'acquisition_identity_invalid';
		$acquisition_failure = 'acquisition_failed';
		$cleanup_reported    = false;
		$inspected           = false;
		try {
			$artifact        = $this->adapter->acquire( $descriptor );
			$observed_sha256 = $artifact->sha256();
			$observed_size   = $artifact->size();
			$artifact->inspect(
				function ( string $path ) use ( $artifact, $descriptor, &$owned, &$failure, &$failure_reason, $observed_sha256, $observed_size ): void {
					$owned = $this->validate_acquired_artifact( $artifact, $path, $descriptor, $failure, $failure_reason, $observed_sha256, $observed_size );
				}
			);
			$inspected = true;
		} catch ( \Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				if ( null !== $artifact ) {
					InstallAttempt::discard_artifact( $artifact );
				}
				throw $error;
			}
			if ( $error instanceof ReleaseFailure ) {
				if ( 'failed' === $error->cleanup_status ) {
					if ( null !== $exact ) {
						$exact->artifact_cleanup_failed = true;
					}
					if ( null !== $artifact ) {
						InstallAttempt::discard_artifact( $artifact );
						$artifact = null;
					}
					$this->report_cleanup_failure( 'cleanup_failed' );
					$cleanup_reported = true;
				}
				$fault          = NativeFailureCatalog::check_fault_from_throwable( $error );
				$failure_reason = $error->rejection_reason ?? $fault['reason'];
				$failure_detail = null !== $error->rejection_reason ? $error->rejection_detail : $fault['detail'];
				if ( 'download_digest_mismatch' === $error->rejection_reason || 'download_size_mismatch' === $error->rejection_reason ) {
					$acquisition_failure = $error->rejection_reason;
				}
			}
		}
		if ( null === $owned && null !== $artifact && ! InstallAttempt::discard_artifact( $artifact ) ) {
			if ( ! $inspected && null !== $exact ) {
				$exact->artifact_cleanup_failed = true;
			}
			if ( ! $cleanup_reported ) {
				$this->report_cleanup_failure( 'cleanup_failed' );
			}
		}
		return $inspected ? ( null === $owned ? $failure : null ) : $acquisition_failure;
	}

	/** @return OwnedCopy|null */
	private function validate_acquired_artifact( TemporaryArtifact $artifact, string $path, IdentityDescriptor $descriptor, string &$failure, ?string &$failure_reason = null, ?string $observed_sha256 = null, ?int $observed_size = null ): ?array {
		$failure_reason = null;
		try {
			$proof = $this->validator()->validate( $descriptor, $this->archive_policy, $path, $observed_sha256, $observed_size, true );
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
		$identity = InstallAttempt::stat_identity( $path, $descriptor, $verified_size );
		if ( null === $identity ) {
			$failure        = 'archive_file_identity_mismatch';
			$failure_reason = 'archive_file_identity_mismatch';
			return null;
		}
		$this->offer_projection()->remember_candidate_headers( $descriptor, $proof, NativeTargetValidator::loaded_headers( $this->headers ) );
		return array(
			'artifact' => $artifact,
			'identity' => $identity,
			'path'     => $path,
			'proof'    => $proof,
			'sha256'   => $verified_hash,
			'size'     => $verified_size,
		);
	}

	private function discard_artifact_or_report( TemporaryArtifact $artifact ): void {
		if ( ! InstallAttempt::discard_artifact( $artifact ) ) {
			try {
				$this->report_cleanup_failure( 'cleanup_failed' );
			} catch ( \Throwable $error ) {
				$this->clear_pending( true, false, true );
				throw $error;
			}
		}
	}

	/** @param array<string,mixed> $hook_extra */
	private function maybe_disarm_pre_move_temp_backup( mixed $result, array $hook_extra ): void {
		if ( $this->attempt->record_disarmed_temp_backup( $result, $hook_extra ) && function_exists( 'add_action' ) ) {
			add_action( 'shutdown', array( $this, 'prune_disarmed_temp_restores' ), 9, 0 );
			$this->attempt->temp_backup_disarm_scheduled = true;
		}
	}

	private function register_raw_host_hook( ?string $raw_update_uri = null ): void {
		$candidate_uri = $raw_update_uri ?? ( is_array( $this->headers ) ? $this->headers['UpdateURI'] : null );
		$hook          = is_string( $candidate_uri ) && '' !== $candidate_uri ? NativeTargetValidator::raw_host_hook_name( $this->update_uri, $candidate_uri, $this->target_type ) : null;
		if ( null !== $hook && ! isset( $this->registered_raw_host_hooks[ $hook ] ) ) {
			add_filter( $hook, array( $this, 'filter_update' ), 10, 4 );
			$this->registered_raw_host_hooks[ $hook ] = true;
		}
	}

	private function transient_name(): string {
		return 'plugin' === $this->target_type ? 'update_plugins' : 'update_themes';
	}

	private function disarm_exact_install(): void {
		if ( $this->attempt->disarm_exact() ) {
			remove_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX );
		}
	}

	/** @return array{status:string,code:string,version:?string,relationship:?string,finalization_pending:bool,finalization:?Finalization} */
	private function exact_report( string $code, ?ExactInstallInvocation $exact = null ): array {
		return ExactInstallInvocation::build_report( $code, $exact, null !== $exact && $exact === $this->attempt->exact() );
	}

	/** Settles a standalone bulk item whose unpack failed before installation started so later bulk targets proceed. */
	private function settle_unobserved_bulk_unpack_failure(): bool {
		if ( ! $this->attempt->can_settle_bulk_unpack_failure() ) {
			return false;
		}
		$this->fail_pending( 'outcome_uncertain' );
		return true;
	}

	private function verify_installed_package( IdentityDescriptor $descriptor ): bool {
		$destination = is_array( $this->attempt->install_result ) ? ( $this->attempt->install_result['destination'] ?? null ) : null;
		return is_string( $destination )
			&& $this->attempt->staging_verified()
			&& $this->attempt->matches_descriptor( $descriptor )
			&& $this->verify_mutation_lock()
			&& $this->installed_destination_matches( $destination )
			&& $this->matches_staged_metadata( $destination, (string) $descriptor->to_array()['version'], true )
			&& $this->installed_destination_matches( $destination );
	}

	/** Returns `'target_is_symlink'` or `'target_is_working_copy'` when the target directory cannot be overwritten, or null when safe. */
	private function target_directory_refusal_reason(): ?string {
		return NativeTargetValidator::is_symlinked_target_directory( $this->installed_directory, $this->target_type, $this->installed_identity )
			? 'target_is_symlink'
			: ( TargetWorkingCopy::is_working_copy( $this->installed_directory ) ? 'target_is_working_copy' : null );
	}

	/** @phpstan-impure The filesystem destination may change between observations. */
	private function installed_destination_matches( string $destination ): bool {
		return NativeTargetValidator::installed_destination_matches( $destination, $this->installed_directory );
	}

	private function effective_header_failure(): string {
		return null !== $this->header_failure_code && RequestProtocolValidator::is_native_failure_code( $this->header_failure_code ) ? $this->header_failure_code : 'runtime_package_identity_invalid';
	}

	/** Enforces WordPress Core's ZipArchive toggle so PclZip fallback cannot bypass pre_unzip_file on WordPress 6.5-6.9. */
	private static function zip_archive_enabled(): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Read WordPress Core's own ZipArchive extraction toggle.
		return ! function_exists( 'apply_filters' ) || (bool) apply_filters( 'unzip_file_use_ziparchive', true );
	}

	/** @phpstan-impure The runtime and host authority can change during callbacks. */
	private function live(): bool {
		$live = ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live();
		if ( $live && null !== $this->operation_guard ) {
			try {
				$live = true === ( $this->operation_guard )();
			} catch ( \Throwable ) {
				$live = false;
			}
		}
		if ( ! $live ) {
			$this->clear_discovery_snapshot();
		}
		return $live;
	}

	/** @phpstan-impure The updater lock row in wp_options may change between reads. */
	private function verify_mutation_lock(): bool {
		return null !== $this->native_mutation_begin || ( null !== $this->attempt->lock_token && $this->updater_lock->verify( $this->attempt->lock_token ) );
	}

	private function begin_native_mutation(): bool {
		if ( null === $this->native_mutation_begin ) {
			return true;
		}
		if ( ! $this->attempt->enter_native_mutation() ) {
			return false;
		}
		$proof = $this->attempt->archive_proof();
		try {
			$owner = ( $this->native_mutation_begin )( $this->target_type, $this->installed_identity );
			if ( ! is_string( $owner ) || 1 !== preg_match( '/\A[^\x00-\x20\x7f]{1,191}\z/D', $owner ) ) {
				return false;
			}
			$this->attempt->bind_native_owner( $owner );
			return $this->live() && $this->attempt->staging_verified() && $proof === $this->attempt->archive_proof() && $this->verify_mutation_lock();
		} catch ( \Throwable ) {
			return false;
		} finally {
			$this->attempt->leave_native_mutation();
		}
	}

	private function ensure_headers_loaded(): bool {
		if ( is_array( $this->headers ) ) {
			return true;
		}
		if ( null !== $this->header_failure_code || null === $this->header_loader ) {
			$this->header_failure_code ??= 'installed_header_invalid';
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
		if ( $this->attempt->schedule_shutdown() ) {
			add_action( 'shutdown', array( $this, 'finalize_pending_install' ), PHP_INT_MAX, 0 );
		}
	}

	private function arm_crash_guard(): void {
		if ( function_exists( 'add_action' ) && $this->attempt->schedule_crash_guard() ) {
			add_action( 'shutdown', array( $this, 'recover_aborted_temp_backup' ), 9, 0 );
		}
	}

	private function arm_deferred_restore_check( bool $expect_restore ): void {
		if ( function_exists( 'add_action' ) && $this->attempt->arm_deferred_restore_check( $expect_restore ) ) {
			add_action( 'shutdown', array( $this, 'verify_deferred_temp_backup_restore' ), 11, 0 );
		}
	}

	/**
	 * @template T
	 * @param T $value
	 * @return T
	 */
	private function sample_pre_existing_maintenance( mixed $value ): mixed {
		if ( null === $this->attempt->pre_existing_maintenance && ! $this->attempt->active && null === $this->attempt->descriptor && null === $this->attempt->exact() ) {
			$this->attempt->pre_existing_maintenance = defined( 'ABSPATH' ) && WordPressUpgraderSupport::is_maintenance_active();
		}
		return $value;
	}

	private function acquire_mutation_lock( bool $multi_run ): bool {
		if ( ! $this->attempt->can_acquire_lock() ) {
			return false;
		}
		if ( null !== $this->native_mutation_begin ) {
			return true;
		}
		$auto  = function_exists( 'doing_action' ) && doing_action( 'wp_maybe_auto_update' );
		$token = $auto ? $this->updater_lock->current_token() : ( $multi_run ? $this->updater_lock->acquire_multi_run() : $this->updater_lock->acquire() );
		if ( null === $token ) {
			return false;
		}
		$this->attempt->bind_lock( $token, ! $auto, ! $auto && $multi_run );
		return true;
	}

	private function release_updater_lock( string $token, bool $multi ): bool {
		return $multi ? $this->updater_lock->release_multi_run( $token ) : $this->updater_lock->release( $token );
	}

	private function clear_pending( bool $release = true, bool $force = false, bool $suppress_observer_actions = false ): void {
		$shutdown = null !== $this->attempt->exact() && doing_action( 'shutdown' );
		$s        = $this->attempt->prepare_clear( $release, $force, $shutdown, $this->installed_directory );
		if ( null === $s ) {
			return;
		}
		if ( $s['remove_crash_guard'] && function_exists( 'remove_action' ) ) {
			remove_action( 'shutdown', array( $this, 'recover_aborted_temp_backup' ), 9 );
		}
		if ( $s['defer_lock'] ) {
			$this->arm_deferred_restore_check( false );
			if ( $s['lock_multi'] && null !== $s['lock_token'] ) {
				$this->updater_lock->mark_multi_run_settled( $s['lock_token'] );
			}
			$this->schedule_finalization();
		}
		$this->clear_discovery_snapshot();
		$this->attempt->disarm_theme_error_bridge();
		$clean            = null === $s['artifact'] || InstallAttempt::discard_artifact( $s['artifact'] );
		$cleanup_failures = $clean ? array() : array( 'cleanup_failed' );
		$exact            = $s['exact'];
		$candidate        = $s['native_outcome'];
		if ( null !== $exact ) {
			if ( ! $clean && ! $shutdown && null !== $s['artifact'] ) {
				$artifact = $s['artifact'];
				add_action(
					'shutdown',
					static function () use ( $artifact ): void {
						InstallAttempt::discard_artifact( $artifact );
					},
					PHP_INT_MAX,
					0
				);
			}
			$clean                   = $clean && ( 'verified_success' === $candidate || ! $exact->artifact_cleanup_failed );
			$exact->archive          = null;
			$exact->archive_identity = null;
		}
		$outcome          = $clean ? $candidate : 'uncertain';
		$host             = 'not_applicable';
		$lease            = 'not_held';
		$release_fallback = null;
		$should_release   = $s['release'] && $s['lock_owned'] && null !== $s['lock_token'];
		if ( null !== $exact && ! $shutdown && $should_release ) {
			// Keep the exact lock token available if a host callback interrupts this request.
			$lock_token       = $s['lock_token'];
			$lock_multi       = $s['lock_multi'];
			$release_fallback = function () use ( $lock_token, $lock_multi ): void {
				try {
					$released = $this->release_updater_lock( $lock_token, $lock_multi );
				} catch ( \Throwable ) {
					$released = false;
					$this->diagnose( 'outcome_uncertain', null );
				}
				if ( ! $released ) {
					$this->report_cleanup_failure( 'lease_release_failed' );
				}
			};
			add_action( 'shutdown', $release_fallback, PHP_INT_MAX, 0 );
		}
		$this->attempt->reset_attempt_state( $s['release'] );
		// Release the updater lock before invoking the consumer callback so a failed lock release downgrades the reported outcome first.
		$lock_error = null;
		if ( $should_release ) {
			try {
				$lease = $this->release_updater_lock( $s['lock_token'], $s['lock_multi'] ) ? 'released' : 'failed';
			} catch ( \Throwable $error ) {
				$lease      = 'failed';
				$lock_error = null === $exact ? $error : null;
			}
			if ( 'failed' === $lease ) {
				$cleanup_failures[] = 'lease_release_failed';
			}
			$outcome = 'released' === $lease ? $outcome : 'uncertain';
		}
		if ( null !== $release_fallback && 'released' === $lease ) {
			remove_action( 'shutdown', $release_fallback, PHP_INT_MAX );
		}
		if ( null !== $s['owner'] && null !== $this->native_mutation_complete ) {
			try {
				( $this->native_mutation_complete )( $s['owner'], $this->target_type, $this->installed_identity, $outcome );
				$host = 'completed';
			} catch ( \Throwable ) {
				$outcome = 'uncertain';
				$host    = 'failed';
			}
		}
		if ( null !== $s['record'] ) {
			$record = $s['record'];
			if ( 'verified_success' === $outcome || 'verified_success' === $candidate ) {
				$record['outcome'] = 'verified_success' === $outcome ? 'verified_success' : 'uncertain';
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
		if ( null !== $s['owner'] || 'verified_success' === $candidate ) {
			$this->diagnose( 'verified_success' === $outcome ? 'update_completed' : 'outcome_uncertain', null );
		}
		if ( ! $suppress_observer_actions ) {
			foreach ( $cleanup_failures as $cleanup_code ) {
				$this->report_cleanup_failure( $cleanup_code );
			}
			if ( null !== $lock_error ) {
				throw $lock_error;
			}
		}
	}

	/** @param array<string,mixed> $hook_extra */
	private function matches_operation( array $hook_extra ): bool {
		return NativeTargetValidator::matches_operation( $hook_extra, $this->target_type, $this->installed_identity );
	}

	private function preserve_incoming_error( \WP_Error $error ): \WP_Error {
		$this->attempt->observe_wordpress_error( $error );
		$this->clear_pending();
		$this->attempt->preserved_error = $error;
		return $error;
	}

	/** @phpstan-assert-if-true IdentityDescriptor $current */
	private function admitted_for_stage( ?IdentityDescriptor $current ): bool {
		return ReleaseDownloadTransport::file_mod_allowed( 'ran_wp_release_updater_install' )
			&& SelectedRuntimeState::direct_filesystem_available()
			&& $this->attempt->active
			&& $this->attempt->extraction_admitted
			&& $this->verify_mutation_lock()
			&& $current instanceof IdentityDescriptor
			&& $this->descriptor_admitted( $current )
			&& $this->attempt->matches_descriptor( $current );
	}

	private function bound_installed_version(): ?string {
		return NativeTargetValidator::bound_package_version( $this->installed_directory, $this->target_type, $this->installed_identity, NativeTargetValidator::loaded_headers( $this->headers ), $this->update_uri, $this->target_binding, true );
	}

	/** @param CheckFault|null $fault */
	private function fail_pending( string $code, bool $force = false, ?string $reason = null, ?string $detail = null, ?string $stage = null, ?array $fault = null ): mixed {
		$exact = $this->attempt->exact();
		if ( null !== $exact && null === $exact->download_failure ) {
			$exact->download_failure = $code;
		}
		$unwinding_observer = false;
		try {
			return $this->failure( $code, true, $reason, $detail, $stage, $fault );
		} catch ( \Throwable $error ) {
			$unwinding_observer = RequestProtocolValidator::is_observer_error( $error );
			throw $error;
		} finally {
			$this->clear_pending( true, $force || $unwinding_observer, $unwinding_observer );
		}
	}

	private function diagnose( string $code, mixed $return_value, bool $record_attempt = false ): mixed {
		// Final uncertainty must not erase a refusal whose cause was already observed.
		if ( $record_attempt ) {
			$this->attempt->record_failure_code( $code );
		}
		if ( count( $this->diagnostics ) === self::MAX_DIAGNOSTICS ) {
			array_shift( $this->diagnostics );
		}
		$this->diagnostics[]          = $code;
		$this->status['failure_code'] = 'update_completed' === $code ? null : $code;
		if ( 'update_completed' === $code ) {
			$this->last_failure_reason = null;
		}
		return $return_value;
	}

	/** @param CheckFault|null $fault */
	private function failure( string $code, bool $record_attempt = true, ?string $reason = null, ?string $detail = null, ?string $stage = null, ?array $fault = null, ?string $wordpress_code = null ): mixed {
		// confirmation_changed is an exact-install refusal outside FAILURE_CODES; map it to its native diagnostic code.
		$this->diagnose( 'confirmation_changed' === $code ? 'runtime_package_identity_invalid' : $code, null, $record_attempt );
		$resolved_reason           = ( null !== $reason && FailureText::identifier( $reason ) === $reason ) ? $reason : $code;
		$this->last_failure_reason = $resolved_reason !== $code ? $resolved_reason : null;
		$screened_detail           = null !== $detail ? FailureText::strict( $detail, ReleaseRejection::MAX_DETAIL ) : null;
		$screened_wp_code          = null !== $wordpress_code ? RequestProtocolValidator::screen_wordpress_code( $wordpress_code ) : null;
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
	private function emit_operation_failure( string $code, string $reason, ?string $detail = null, ?string $stage = null, ?array $fault = null, ?string $wordpress_code = null ): void {
		NativeOfferProjection::record_operation_failure( $this->target_type, $this->installed_identity, $code, $reason );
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
			RequestProtocolValidator::mark_observer_error( $error );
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
			RequestProtocolValidator::mark_observer_error( $error );
			throw $error;
		}
	}
}
