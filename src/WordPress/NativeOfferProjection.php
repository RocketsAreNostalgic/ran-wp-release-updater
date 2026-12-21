<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Owns update-transient offer projection/storage, request-scoped offer grants, candidate headers, auto-update checks, and plugins_api payloads.
 *
 * @internal
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 * @phpstan-import-type NativeStatus from NativePackageUpdater
 * @phpstan-import-type LiveTargetState from NativePackageUpdater
 */
final class NativeOfferProjection {
	private const LEGACY_TOKEN_PREFIX   = UpdateTransientMetadataCache::LEGACY_TOKEN_PREFIX;
	private const METADATA_TOKEN_PREFIX = UpdateTransientMetadataCache::METADATA_TOKEN_PREFIX;
	private const EXACT_TOKEN_PREFIX    = 'ran-wp-release-updater:exact:v1:';

	/** @var array<string,mixed>|null Offer for the one release authorised for this request, held until an attempt consumes it. */
	private ?array $authorized_offer = null;
	/** That release's fingerprint, the only one a download may use. */
	private ?string $authorized_fingerprint = null;
	/** @var array<string,true> Every fingerprint authorised since refresh(); entries carrying one are stripped whenever WordPress saves the update check. */
	private array $authorized_fingerprints = array();
	/** @var array{entry:mixed,checked:?string}|null Ordinary cached entry displaced in memory by an authorised offer. */
	private ?array $displaced_ordinary_offer = null;
	/** @var array<string,array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}> Validated candidate headers keyed by descriptor fingerprint. */
	private array $candidate_headers = array();

	/**
	 * @param \Closure():LiveTargetState                       $live_state
	 * @param \Closure():bool                                  $ensure_headers_loaded
	 * @param \Closure():void                                  $on_liveness_lost
	 * @param \Closure(IdentityDescriptor,string=):?string     $encode_token
	 */
	public function __construct(
		private string $installed_identity,
		private string $update_uri,
		private string $policy,
		private ?SelectedRuntimeState $selected_runtime_state,
		private ?\Closure $operation_guard,
		private ?\Closure $descriptor_admission,
		private \Closure $live_state,
		private \Closure $ensure_headers_loaded,
		private \Closure $on_liveness_lost,
		private \Closure $encode_token
	) {}

	/** @param array<string,mixed> $offer */
	public function set_authorized_offer( array $offer, string $fingerprint ): void {
		$this->authorized_offer                        = $offer;
		$this->authorized_fingerprint                  = $fingerprint;
		$this->authorized_fingerprints[ $fingerprint ] = true;
	}

	public function clear_authorized_offer(): void {
		$this->authorized_offer = null;
	}

	/** Consumes the request-scoped authorised offer and returns its fingerprint if one was held. */
	public function consume_authorized_fingerprint(): ?string {
		$held                   = null === $this->authorized_offer ? null : $this->authorized_fingerprint;
		$this->authorized_offer = null;
		return $held;
	}

	public function clear_displaced_ordinary_offer(): void {
		$this->displaced_ordinary_offer = null;
	}

	public function reset_for_refresh(): void {
		$this->authorized_offer         = null;
		$this->authorized_fingerprint   = null;
		$this->authorized_fingerprints  = array();
		$this->displaced_ordinary_offer = null;
		$this->candidate_headers        = array();
	}

	/** @param array<string,string> $loaded_headers */
	public function remember_candidate_headers( IdentityDescriptor $descriptor, ValidatedPackage $package, array $loaded_headers ): void {
		$snapshot = $package->to_array();
		$this->candidate_headers[ $descriptor->fingerprint_value() ] = array(
			'Author'      => is_string( $snapshot['author'] ?? null ) && '' !== $snapshot['author'] ? $snapshot['author'] : $loaded_headers['Author'],
			'Description' => is_string( $snapshot['description'] ?? null ) && '' !== $snapshot['description'] ? $snapshot['description'] : $loaded_headers['Description'],
			'Name'        => is_string( $snapshot['metadata_name'] ?? null ) && '' !== $snapshot['metadata_name'] ? $snapshot['metadata_name'] : $loaded_headers['Name'],
			'PluginURI'   => is_string( $snapshot['package_uri'] ?? null ) && '' !== $snapshot['package_uri'] ? $snapshot['package_uri'] : $loaded_headers['PluginURI'],
			'RequiresPHP' => is_string( $snapshot['requires_php'] ?? null ) ? $snapshot['requires_php'] : $loaded_headers['RequiresPHP'],
			'RequiresWP'  => is_string( $snapshot['requires_wp'] ?? null ) ? $snapshot['requires_wp'] : $loaded_headers['RequiresWP'],
		);
	}

	/**
	 * @param array<string,string> $loaded_headers
	 * @return array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}
	 */
	public function candidate_headers_for( IdentityDescriptor $descriptor, array $loaded_headers ): array {
		$fingerprint = $descriptor->fingerprint_value();
		if ( isset( $this->candidate_headers[ $fingerprint ] ) ) {
			return $this->candidate_headers[ $fingerprint ];
		}
		return array(
			'Author'      => $loaded_headers['Author'],
			'Description' => $loaded_headers['Description'],
			'Name'        => $loaded_headers['Name'],
			'PluginURI'   => $loaded_headers['PluginURI'],
			'RequiresPHP' => $loaded_headers['RequiresPHP'],
			'RequiresWP'  => $loaded_headers['RequiresWP'],
		);
	}

	/**
	 * @param array<string,string> $current_headers
	 * @return array<string,string>
	 */
	public function sync_installed_headers( IdentityDescriptor $descriptor, array $current_headers ): array {
		$headers                        = $this->candidate_headers_for( $descriptor, $current_headers );
		$current_headers['Version']     = (string) $descriptor->to_array()['version'];
		$current_headers['Author']      = $headers['Author'];
		$current_headers['Description'] = $headers['Description'];
		$current_headers['Name']        = $headers['Name'];
		$current_headers['PluginURI']   = $headers['PluginURI'];
		$current_headers['RequiresPHP'] = $headers['RequiresPHP'];
		$current_headers['RequiresWP']  = $headers['RequiresWP'];
		return $current_headers;
	}

	/**
	 * @param array<string,string> $headers Archive headers from explicit inspection, if available.
	 * @return array<string,mixed>
	 */
	public function offer_entry(
		IdentityDescriptor $descriptor,
		string $token,
		bool $autoupdate,
		string $target_type,
		string $binding_hash,
		array $headers = array()
	): array {
		return array(
			'id'                                           => $this->update_uri,
			'slug'                                         => NativeTargetValidator::information_slug( $target_type, $this->installed_identity ),
			'url'                                          => $this->update_uri,
			'package'                                      => $token,
			'requires'                                     => $headers['RequiresWP'] ?? '',
			'requires_php'                                 => $headers['RequiresPHP'] ?? '',
			'version'                                      => $descriptor->to_array()['version'],
			'autoupdate'                                   => $autoupdate,
			'ran_wp_release_updater_binding_hash'          => $binding_hash,
			'plugin' === $target_type ? 'plugin' : 'theme' => $this->installed_identity,
		);
	}

	/**
	 * Authorises one exact verified release for this request (older only when $older_intended is true).
	 *
	 * @param NativeStatus          $status
	 * @param callable(string):void $report_cleanup_failure
	 */
	public function filter_offer_release(
		mixed $result,
		mixed $target_type,
		mixed $installed_identity,
		mixed $release_identity,
		mixed $tag,
		mixed $older_intended,
		bool $is_busy,
		string $legacy_token_prefix,
		array &$status,
		callable $report_cleanup_failure
	): mixed {
		$state = $this->state();
		if ( $target_type !== $state['target_type'] || ! is_string( $installed_identity ) || ! hash_equals( $this->installed_identity, $installed_identity ) ) {
			return $result;
		}
		if ( null !== $state['exact_install'] ) {
			return self::offer_report( 'runtime_busy' );
		}
		$this->clear_authorized_offer();
		if ( ! $this->is_live() ) {
			return $result;
		}
		$previous = $status;
		try {
			return $this->authorize_release(
				is_string( $release_identity ) ? $release_identity : '',
				is_string( $tag ) ? $tag : '',
				true === $older_intended,
				$is_busy,
				$legacy_token_prefix,
				$status,
				$report_cleanup_failure
			);
		} finally {
			// Authorising is not a check: native status stays as the last native check left it.
			$status = $previous;
		}
	}

	/**
	 * Builds the WordPress plugins_api modal payload for a discovered plugin release.
	 *
	 * @param NativeStatus                                               $status
	 * @param array{descriptor:IdentityDescriptor,installed:string}|null $discovery_snapshot
	 */
	public function filter_plugin_information(
		mixed $result,
		string $action,
		mixed $arguments,
		NativeDiscoveryCoordinator $discovery,
		array &$status,
		?IdentityDescriptor &$descriptor,
		?array &$discovery_snapshot
	): mixed {
		$state = $this->state();
		if (
			'plugin_information' !== $action
			|| ! is_object( $arguments )
			|| NativeTargetValidator::information_slug( $state['target_type'], $this->installed_identity ) !== ( $arguments->slug ?? null )
			|| null !== $state['exact_install']
			|| $this->policy_blocked()
			|| ! $this->is_live()
		) {
			return $result;
		}
		$previous_status     = $status;
		$previous_descriptor = $descriptor;
		try {
			$discovery->begin_operation( $state['target_type'] );
			if ( ! SelectedRuntimeState::direct_filesystem_available() || ! ( $this->ensure_headers_loaded )() ) {
				return $result;
			}
			$state  = $this->state();
			$loaded = NativeTargetValidator::loaded_headers( $state['headers'] );
			$found  = $discovery->discover( $loaded['Version'], $status, $descriptor, $discovery_snapshot );
			if ( ! $found instanceof IdentityDescriptor || ! NativeTargetValidator::manual_eligible( $found ) ) {
				return $result;
			}
			$facts               = $found->to_array();
			$candidate_headers   = $this->candidate_headers[ $found->fingerprint_value() ] ?? null;
			$info                = new \stdClass();
			$info->name          = $candidate_headers['Name'] ?? $loaded['Name'];
			$info->slug          = NativeTargetValidator::information_slug( $state['target_type'], $this->installed_identity );
			$info->version       = $facts['version'];
			$info->author        = $candidate_headers['Author'] ?? $loaded['Author'];
			$info->homepage      = $candidate_headers['PluginURI'] ?? $loaded['PluginURI'];
			$info->requires      = $candidate_headers['RequiresWP'] ?? '';
			$info->requires_php  = $candidate_headers['RequiresPHP'] ?? '';
			$info->download_link = ( $this->encode_token )( $found ) ?? '';
			$info->external      = true;
			$info->sections      = array(
				'description' => $candidate_headers['Description'] ?? $loaded['Description'],
				'changelog'   => '',
			);
			return $this->is_live() ? $info : false;
		} finally {
			// Modal rendering is read-only: native check status stays as the last native check left it.
			$status = $previous_status;
			if ( $this->is_live() ) {
				$descriptor = $previous_descriptor;
			} else {
				$descriptor                         = null;
				$status['offered_release_identity'] = null;
				$status['offered_version']          = null;
			}
		}
	}

	/** @param NativeStatus $status */
	public function filter_auto_update( ?bool $update, mixed $item, NativeDiscoveryCoordinator $discovery, array &$status ): ?bool {
		$state = $this->state();
		if ( ! is_object( $item ) || ! NativeTargetValidator::matches_item_identity( $item, $state['target_type'], $this->installed_identity ) ) {
			return $update;
		}
		if ( null !== $state['exact_install'] ) {
			return false;
		}
		if ( ! $this->is_live() ) {
			return null === $this->operation_guard ? $update : false;
		}
		$discovery->begin_operation( $state['target_type'] );
		if ( ! ( $this->ensure_headers_loaded )() ) {
			return false;
		}
		$state      = $this->state();
		$descriptor = UpdateTransientMetadataCache::parse_token( is_string( $item->package ?? null ) ? $item->package : '', $state['binding_hash'], $state['target_binding'] );
		return SelectedRuntimeState::direct_filesystem_available()
			&& $descriptor instanceof IdentityDescriptor
			&& $this->descriptor_admitted( $descriptor, $status )
			&& NativeTargetValidator::newer_than_installed( $descriptor, NativeTargetValidator::loaded_headers( $state['headers'] )['Version'] )
			&& NativeTargetValidator::automatic_eligible( $descriptor, $this->policy, $state['target_binding'] )
			&& $this->is_live();
	}

	/** @param NativeStatus $status */
	public function filter_cached_update( mixed $transient, array &$status ): mixed {
		$state = $this->state();
		if ( null !== $this->authorized_offer && $this->is_live() ) {
			// Supply the authorised release so WordPress's native upgrader finds it in this request.
			if ( ! is_object( $transient ) ) {
				$this->displaced_ordinary_offer = null;
				$view                           = (object) array( 'response' => array() );
			} else {
				$view = UpdateTransientMetadataCache::is_cloneable_object( $transient ) ? clone $transient : $transient;
				if ( ! isset( $view->response ) && ( $view instanceof \stdClass || property_exists( $view, 'response' ) ) ) {
					$view->response = array();
				}
			}
			if ( is_array( $view->response ?? null ) ) {
				$existing         = $view->response[ $this->installed_identity ] ?? null;
				$existing_package = UpdateTransientMetadataCache::entry_package( $existing );
				if ( null === $existing ) {
					$this->displaced_ordinary_offer = null;
				} elseif (
					! $this->is_authorized_package( $existing_package, $state['binding_hash'], $state['target_binding'] )
					&& ! ( is_string( $existing_package ) && str_starts_with( $existing_package, self::EXACT_TOKEN_PREFIX ) )
				) {
					$this->displaced_ordinary_offer = array(
						'entry'   => is_object( $existing ) && UpdateTransientMetadataCache::is_cloneable_object( $existing ) ? clone $existing : $existing,
						'checked' => is_array( $view->checked ?? null ) && is_string( $view->checked[ $this->installed_identity ] ?? null ) ? $view->checked[ $this->installed_identity ] : null,
					);
				}
				$response_map                              = $view->response;
				$response_map[ $this->installed_identity ] = 'plugin' === $state['target_type'] ? (object) $this->authorized_offer : $this->authorized_offer;
				UpdateTransientMetadataCache::set_transient_property( $view, 'response', $response_map );
				return $view;
			}
		}
		if ( ! is_object( $transient ) || ! is_array( $transient->response ?? null ) || ! array_key_exists( $this->installed_identity, $transient->response ) ) {
			return UpdateTransientMetadataCache::project(
				$transient,
				$this->installed_identity,
				SelectedRuntimeState::direct_filesystem_available(),
				fn ( mixed $cached ): ?array => $this->valid_metadata_offer( $cached, $status )
			);
		}
		if ( $this->policy_blocked() ) {
			unset( $transient->response[ $this->installed_identity ] );
			return $transient;
		}
		if ( null === $this->descriptor_admission ) {
			return $transient;
		}
		if ( ! ( $this->ensure_headers_loaded )() ) {
			unset( $transient->response[ $this->installed_identity ] );
			return $transient;
		}
		$state      = $this->state();
		$descriptor = $this->cached_descriptor( $transient, $state['binding_hash'], $state['target_binding'] );
		$installed  = NativeTargetValidator::loaded_headers( $state['headers'] )['Version'];
		if (
			! $descriptor instanceof IdentityDescriptor
			|| ! $this->is_live()
			|| ! $this->descriptor_admitted( $descriptor, $status )
			|| ! NativeTargetValidator::newer_than_installed( $descriptor, $installed )
		) {
			unset( $transient->response[ $this->installed_identity ] );
		}
		return $transient;
	}

	/**
	 * Keep metadata advisories out of the native cache and request-authorised releases out of storage.
	 *
	 * @param NativeStatus $status
	 */
	public function filter_store_update( mixed $transient, array &$status ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$validate_offer    = fn ( mixed $cached ): ?array => $this->valid_metadata_offer( $cached, $status );
		$can_store         = fn (): bool => $this->is_live() && ! $this->policy_blocked();
		$installed_version = fn (): string => NativeTargetValidator::loaded_headers( $this->state()['headers'] )['Version'];
		$parse_token       = function ( string $token ): ?IdentityDescriptor {
			$state = $this->state();
			return UpdateTransientMetadataCache::parse_token( $token, $state['binding_hash'], $state['target_binding'] );
		};
		$entry             = UpdateTransientMetadataCache::cached_entry( $transient, $this->installed_identity );
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update       = $transient->no_update[ $this->installed_identity ] ?? null;
			$no_update_token = UpdateTransientMetadataCache::entry_package( $no_update );
			if ( is_string( $no_update_token ) && str_starts_with( $no_update_token, self::METADATA_TOKEN_PREFIX ) ) {
				// Core's version comparison can place an eligible prerelease advisory in no_update.
				$no_update_map = $transient->no_update;
				unset( $no_update_map[ $this->installed_identity ] );
				UpdateTransientMetadataCache::set_transient_property( $transient, 'no_update', $no_update_map );
				if ( null === $entry ) {
					$this->displaced_ordinary_offer = null;
					return UpdateTransientMetadataCache::store( $transient, $this->installed_identity, $no_update, $no_update_token, $installed_version, $can_store, $parse_token );
				}
			}
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			$this->displaced_ordinary_offer = null;
			UpdateTransientMetadataCache::prune_stale( $transient, $this->installed_identity, $validate_offer );
			return $transient;
		}
		$package = UpdateTransientMetadataCache::entry_package( $entry );
		if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			UpdateTransientMetadataCache::set_transient_property( $transient, 'response', $response_map );
			$this->displaced_ordinary_offer = null;
			return UpdateTransientMetadataCache::store( $transient, $this->installed_identity, $entry, $package, $installed_version, $can_store, $parse_token );
		}
		$state         = $this->state();
		$is_exact      = is_string( $package ) && str_starts_with( $package, self::EXACT_TOKEN_PREFIX );
		$is_authorized = ! $is_exact && $this->is_authorized_package( $package, $state['binding_hash'], $state['target_binding'] );
		if ( $is_exact || $is_authorized ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			UpdateTransientMetadataCache::set_transient_property( $transient, 'response', $response_map );
			if ( is_array( $transient->checked ?? null ) ) {
				$checked_map = $transient->checked;
				unset( $checked_map[ $this->installed_identity ] );
				UpdateTransientMetadataCache::set_transient_property( $transient, 'checked', $checked_map );
			}
			if ( $is_authorized ) {
				if ( null !== $this->displaced_ordinary_offer ) {
					$restored_entry   = $this->displaced_ordinary_offer['entry'];
					$restored_entry   = is_object( $restored_entry ) && UpdateTransientMetadataCache::is_cloneable_object( $restored_entry ) ? clone $restored_entry : $restored_entry;
					$restored_checked = $this->displaced_ordinary_offer['checked'];
					$restored_package = UpdateTransientMetadataCache::entry_package( $restored_entry );
					if ( null !== $restored_checked ) {
						$checked_map                              = is_array( $transient->checked ?? null ) ? $transient->checked : array();
						$checked_map[ $this->installed_identity ] = $restored_checked;
						UpdateTransientMetadataCache::set_transient_property( $transient, 'checked', $checked_map );
					}
					if ( is_string( $restored_package ) && str_starts_with( $restored_package, self::METADATA_TOKEN_PREFIX ) ) {
						return UpdateTransientMetadataCache::store( $transient, $this->installed_identity, $restored_entry, $restored_package, $installed_version, $can_store, $parse_token );
					}
					$response_map[ $this->installed_identity ] = $restored_entry;
					UpdateTransientMetadataCache::set_transient_property( $transient, 'response', $response_map );
				}
				UpdateTransientMetadataCache::prune_stale( $transient, $this->installed_identity, $validate_offer );
				return $transient;
			}
		}
		$this->displaced_ordinary_offer = null;
		if ( null !== $entry ) {
			UpdateTransientMetadataCache::forget( $transient, $this->installed_identity );
		} else {
			UpdateTransientMetadataCache::prune_stale( $transient, $this->installed_identity, $validate_offer );
		}
		return $transient;
	}

	public function upsert_target_offer(
		IdentityDescriptor $descriptor,
		string $token,
		string $installed,
		string $target_type,
		string $binding_hash,
		bool $autoupdate
	): bool {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return false;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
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
		$offer = $this->offer_entry( $descriptor, $token, $autoupdate, $target_type, $binding_hash ) + array( 'new_version' => $descriptor->to_array()['version'] );
		if ( is_array( $transient->no_update ?? null ) ) {
			unset( $transient->no_update[ $this->installed_identity ] );
		}
		$transient->response[ $this->installed_identity ] = 'plugin' === $target_type ? (object) $offer : $offer;
		if ( is_array( $transient->checked ?? null ) ) {
			$transient->checked[ $this->installed_identity ] = $installed;
		}
		set_site_transient( $name, $transient );
		return true;
	}

	public function evict_target_offer( string $installed, string $target_type ): void {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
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
		UpdateTransientMetadataCache::forget( $transient, $this->installed_identity );
		if ( is_array( $transient->checked ?? null ) ) {
			$transient->checked[ $this->installed_identity ] = $installed;
		}
		set_site_transient( $name, $transient );
	}

	/** @param TargetBinding $target_binding */
	public function cached_offer_descriptor( string $target_type, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = function_exists( 'get_site_transient' ) ? get_site_transient( $name ) : false;
		return is_object( $transient ) ? $this->cached_descriptor( $transient, $binding_hash, $target_binding ) : null;
	}

	/**
	 * @param NativeStatus          $status
	 * @param callable(string):void $report_cleanup_failure
	 * @return array{status:string,code:string,version:string|null,relationship:string|null}
	 */
	private function authorize_release(
		string $release_identity,
		string $tag,
		bool $older_intended,
		bool $is_busy,
		string $legacy_token_prefix,
		array &$status,
		callable $report_cleanup_failure
	): array {
		if ( $this->policy_blocked() ) {
			return self::offer_report( 'disabled' === $this->policy ? 'policy_disabled' : 'policy_forced_off' );
		}
		if ( $is_busy ) {
			return self::offer_report( 'runtime_busy' );
		}
		$state = $this->state();
		if ( $this->selected_runtime_state instanceof SelectedRuntimeState ) {
			$this->selected_runtime_state->begin_operation( $state['target_type'] );
		}
		if ( ! SelectedRuntimeState::direct_filesystem_available() ) {
			return self::offer_report( 'filesystem_unsupported' );
		}
		if ( ! ( $this->ensure_headers_loaded )() ) {
			return self::offer_report( $this->state()['header_failure_code'] ?? 'runtime_package_identity_invalid' );
		}
		$state = $this->state();
		try {
			$descriptor = $state['adapter']->inspect( $release_identity, $tag );
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $state['target_binding'] );
		} catch ( ReleaseFailure $failure ) {
			return self::offer_report( 'plan_feature_unavailable' === $failure->release_code ? 'plan_feature_unavailable' : 'release_unavailable' );
		} catch ( \Throwable ) {
			return self::offer_report( 'release_unavailable' );
		}
		$loaded_headers = NativeTargetValidator::loaded_headers( $state['headers'] );
		$facts          = $descriptor->to_array();
		$version        = (string) $facts['version'];
		$relationship   = ReleaseVersion::relationship( $version, $loaded_headers['Version'] );
		$older          = ReleaseVersion::RELATIONSHIP_OLDER === $relationship;
		if ( ReleaseVersion::RELATIONSHIP_INVALID === $relationship || ( $older && ! $older_intended ) ) {
			return self::offer_report( $older ? 'release_older' : 'invalid_release', $version, $relationship );
		}
		if ( ! NativeTargetValidator::manual_eligible( $descriptor ) ) {
			return self::offer_report( 'candidate_not_eligible', $version, $relationship );
		}
		if ( ! $this->descriptor_admitted( $descriptor, $status ) ) {
			$status['candidate_validation_code'] = 'candidate_admission_rejected';
			return self::offer_report( 'candidate_admission_rejected', $version, $relationship );
		}
		if ( ! hash_equals( $release_identity, $facts['release_identity'] ) || ! hash_equals( $tag, $facts['tag'] ) || 0 !== ReleaseVersion::compare( $version, $facts['version'] ) ) {
			$status['candidate_validation_code'] = 'candidate_descriptor_mismatch';
			return self::offer_report( 'candidate_descriptor_mismatch', $version, $relationship );
		}
		$failure = $this->verify_selected_archive( $descriptor, $status, $report_cleanup_failure );
		if ( null !== $failure ) {
			return self::offer_report( $failure, $version, $relationship );
		}
		$token = ( $this->encode_token )( $descriptor, $legacy_token_prefix );
		if ( null === $token || ! $this->is_live() ) {
			return self::offer_report( null === $token ? 'offer_token_unavailable' : 'runtime_liveness_lost', $version, $relationship );
		}
		// WordPress adds new_version when it saves a check; a supplied offer is never saved, so it carries its own.
		$offer = $this->offer_entry(
			$descriptor,
			$token,
			false,
			$state['target_type'],
			$state['binding_hash'],
			$this->candidate_headers_for( $descriptor, $loaded_headers )
		) + array( 'new_version' => $version );
		$this->set_authorized_offer( $offer, $descriptor->fingerprint_value() );
		return self::offer_report( 'release_authorized', $version, $relationship );
	}

	/**
	 * Verify a specifically requested release and discard its inspection bytes.
	 *
	 * @param NativeStatus          $status
	 * @param callable(string):void $report_cleanup_failure
	 */
	private function verify_selected_archive( IdentityDescriptor $descriptor, array &$status, callable $report_cleanup_failure ): ?string {
		$state    = $this->state();
		$artifact = null;
		try {
			$artifact = $state['adapter']->acquire( $descriptor );
			$proof    = $artifact->inspect( fn ( string $path ) => $state['validator']->validate( $descriptor, $state['archive_policy'], $path, $artifact->sha256(), $artifact->size() ) );
		} catch ( ReleaseFailure $failure ) {
			if ( null !== $artifact && ! NativeArchiveHandoff::discard_artifact( $artifact ) ) {
				$report_cleanup_failure( 'cleanup_failed' );
			}
			if ( null !== $failure->rejection_reason ) {
				return $failure->rejection_reason;
			}
			return ReleaseFailure::valid_code( $failure->release_code ) ? $failure->release_code : 'candidate_validation_failed';
		} catch ( \Throwable ) {
			if ( null !== $artifact && ! NativeArchiveHandoff::discard_artifact( $artifact ) ) {
				$report_cleanup_failure( 'cleanup_failed' );
			}
			return 'candidate_validation_failed';
		}
		if ( ! NativeArchiveHandoff::discard_artifact( $artifact ) ) {
			$report_cleanup_failure( 'cleanup_failed' );
		}
		if ( ! $proof->is_valid() ) {
			return $proof->code();
		}
		if ( ! $this->descriptor_admitted( $descriptor, $status ) ) {
			return 'candidate_admission_rejected';
		}
		$this->remember_candidate_headers( $descriptor, $proof, NativeTargetValidator::loaded_headers( $state['headers'] ) );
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

	/**
	 * @phpstan-impure Reads current mutable state from the owning updater.
	 * @return LiveTargetState
	 */
	private function state(): array {
		return ( $this->live_state )();
	}

	/** @param TargetBinding $target_binding */
	private function is_authorized_package( mixed $package, string $binding_hash, array $target_binding ): bool {
		if ( ! is_string( $package ) || ! str_starts_with( $package, self::LEGACY_TOKEN_PREFIX ) || array() === $this->authorized_fingerprints ) {
			return false;
		}
		$descriptor = UpdateTransientMetadataCache::parse_token( $package, $binding_hash, $target_binding );
		return null !== $descriptor && isset( $this->authorized_fingerprints[ $descriptor->fingerprint_value() ] );
	}

	/**
	 * @param NativeStatus $status
	 * @return array{offer:object|array<string,mixed>,checked:string}|null
	 */
	private function valid_metadata_offer( mixed $cached, array &$status ): ?array {
		if ( ! is_array( $cached ) || ! is_string( $cached['checked'] ?? null ) || ! $this->is_live() || $this->policy_blocked() ) {
			return null;
		}
		$state   = $this->state();
		$entry   = $cached['offer'] ?? null;
		$package = UpdateTransientMetadataCache::entry_package( $entry );
		if (
			( 'plugin' === $state['target_type'] ? ! is_object( $entry ) || ! UpdateTransientMetadataCache::is_cloneable_object( $entry ) : ! is_array( $entry ) )
			|| ! is_string( $package )
			|| ! str_starts_with( $package, self::METADATA_TOKEN_PREFIX )
			|| ! ( $this->ensure_headers_loaded )()
		) {
			return null;
		}
		$state      = $this->state();
		$descriptor = UpdateTransientMetadataCache::parse_token( $package, $state['binding_hash'], $state['target_binding'] );
		$installed  = NativeTargetValidator::loaded_headers( $state['headers'] )['Version'];
		if (
			null === $descriptor
			|| $installed !== $cached['checked']
			|| ! NativeTargetValidator::newer_than_installed( $descriptor, $installed )
			|| ! $this->descriptor_admitted( $descriptor, $status )
			|| ! $this->is_live()
		) {
			return null;
		}
		return array(
			'offer'   => $entry,
			'checked' => $cached['checked'],
		);
	}

	/** @param TargetBinding $target_binding */
	private function cached_descriptor( mixed $transient, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$package = UpdateTransientMetadataCache::entry_package( UpdateTransientMetadataCache::cached_entry( $transient, $this->installed_identity ) );
		return is_string( $package ) ? UpdateTransientMetadataCache::parse_token( $package, $binding_hash, $target_binding ) : null;
	}

	private function policy_blocked(): bool {
		return in_array( $this->policy, array( 'disabled', 'forced-off' ), true );
	}

	/** @phpstan-impure Runtime and host authority may change between checks. */
	private function is_live(): bool {
		try {
			$allowed = null === $this->operation_guard || true === ( $this->operation_guard )();
		} catch ( \Throwable ) {
			$allowed = false;
		}
		$live = ( ! $this->selected_runtime_state instanceof SelectedRuntimeState || $this->selected_runtime_state->broker_is_live() ) && $allowed;
		if ( ! $live ) {
			( $this->on_liveness_lost )();
		}
		return $live;
	}

	/**
	 * @phpstan-impure Admission is a live host decision.
	 * @param NativeStatus $status
	 */
	private function descriptor_admitted( IdentityDescriptor $descriptor, array &$status ): bool {
		if ( null === $this->descriptor_admission ) {
			return true;
		}
		$previous_status = $status;
		try {
			return true === ( $this->descriptor_admission )( $descriptor );
		} catch ( \Throwable ) {
			return false;
		} finally {
			$status = $previous_status;
		}
	}
}
