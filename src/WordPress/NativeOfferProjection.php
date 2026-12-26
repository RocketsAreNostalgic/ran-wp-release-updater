<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Owns update-transient metadata caching, opaque token encoding/parsing, conditional ETag sidecar,
 * last-check diagnostics, and validated candidate headers.
 *
 * @internal
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 */
final class NativeOfferProjection {

	public const CACHE_PROPERTY                   = 'ran_wp_release_updater_metadata_offers';
	public const CONDITIONAL_PROPERTY             = 'ran_wp_release_updater_conditional';
	public const LAST_CHECK_PROPERTY              = 'ran_wp_release_updater_last_check';
	public const LEGACY_TOKEN_PREFIX              = 'ran-wp-release-updater:v1:';
	public const METADATA_TOKEN_PREFIX            = 'ran-wp-release-updater:metadata:v1:';
	public const EXACT_TOKEN_PREFIX               = 'ran-wp-release-updater:exact:v1:';
	private const PRESERVED_TRANSIENTS_GLOBAL_KEY = 'ran_wp_release_updater_preserved_transients_v1';
	private const INTERNAL_WRITE_GLOBAL_KEY       = 'ran_wp_release_updater_internal_transient_write_v1';
	private const CANDIDATE_HEADER_KEYS           = array(
		'Author'      => 'author',
		'Description' => 'description',
		'Name'        => 'metadata_name',
		'PluginURI'   => 'package_uri',
		'RequiresPHP' => 'requires_php',
		'RequiresWP'  => 'requires_wp',
	);

	/** @var array<string,array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}> */
	private array $candidate_headers = array();
	/** @var array{etag:string,binding_hash:string,installed:string,offer_fingerprint:?string,runtime_version:string}|null */
	private ?array $pending_etag = null;
	private bool $evict_etag     = false;
	/** @var array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string,checked_at:int}|null */
	private ?array $pending_last_check = null;
	/** @var array<string,?IdentityDescriptor> Bounded in-process memoization of parsed opaque tokens keyed by binding_hash + token. */
	private static array $parsed_tokens = array();

	public function __construct(
		private string $installed_identity,
		private string $update_uri
	) {}

	/** Encodes a bound IdentityDescriptor into an opaque URL-safe base64 token. */
	public static function encode_token( IdentityDescriptor $descriptor, string $binding_hash, string $prefix = self::METADATA_TOKEN_PREFIX ): ?string {
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
			$json = json_encode(
				array(
					'binding_hash' => $binding_hash,
					'descriptor'   => $descriptor->to_array(),
					'schema'       => 1,
				),
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
			);
		} catch ( \JsonException ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 opaque operation token.
		$token = $prefix . rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );
		return strlen( $token ) <= 8192 ? $token : null;
	}

	/**
	 * Parses and rehydrates an opaque metadata or legacy token against the target binding.
	 *
	 * @param TargetBinding $target_binding
	 */
	public static function parse_token( string $token, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$prefix = str_starts_with( $token, self::METADATA_TOKEN_PREFIX ) ? self::METADATA_TOKEN_PREFIX : self::LEGACY_TOKEN_PREFIX;
		if ( ! str_starts_with( $token, $prefix ) || strlen( $token ) > 8192 ) {
			return null;
		}
		$cache_key = $binding_hash . "\0" . $token;
		if ( array_key_exists( $cache_key, self::$parsed_tokens ) ) {
			$descriptor = self::$parsed_tokens[ $cache_key ];
		} else {
			$descriptor = null;
			$encoded    = substr( $token, strlen( $prefix ) );
			$raw        = '' !== $encoded && 1 !== preg_match( '/[^A-Za-z0-9_-]/', $encoded )
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode bounded opaque operation token.
				? base64_decode( strtr( $encoded, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $encoded ) % 4 ) % 4 ), true )
				: false;
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 opaque operation token.
			if ( is_string( $raw ) && strlen( $raw ) <= 6144 && hash_equals( $encoded, rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) ) ) {
				try {
					$value = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
					$canonical = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
					if (
						is_string( $canonical )
						&& hash_equals( $raw, $canonical )
						&& is_array( $value )
						&& 3 === count( $value )
						&& 1 === ( $value['schema'] ?? null )
						&& is_string( $value['binding_hash'] ?? null )
						&& array_key_exists( 'descriptor', $value )
						&& hash_equals( $binding_hash, $value['binding_hash'] )
					) {
						$descriptor = IdentityDescriptor::rehydrate( $value['descriptor'] );
					}
				} catch ( \Throwable ) {
					$descriptor = null;
				}
			}
			if ( 64 <= count( self::$parsed_tokens ) ) {
				self::$parsed_tokens = array();
			}
			self::$parsed_tokens[ $cache_key ] = $descriptor;
		}
		if ( null === $descriptor ) {
			return null;
		}
		try {
			return NativeTargetValidator::assert_descriptor_binding( $descriptor, $target_binding );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Clones a transient or cached offer object without reflection, returning null when uncloneable. */
	public static function try_clone( object $value ): ?object {
		try {
			return clone $value;
			// @phpstan-ignore catch.neverThrown (Cloning an object with a non-public or throwing __clone() fails at runtime.)
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Accepts stdClass and custom WordPress transient objects that support dynamic or magic properties. */
	public static function supports_metadata_cache( object $transient ): bool {
		return $transient instanceof \stdClass
			|| property_exists( $transient, self::CACHE_PROPERTY )
			|| ( method_exists( $transient, '__get' ) && method_exists( $transient, '__set' ) && method_exists( $transient, '__isset' ) && method_exists( $transient, '__unset' ) )
			|| array() !== ( new \ReflectionObject( $transient ) )->getAttributes( \AllowDynamicProperties::class );
	}

	private static function transient_name( string $target_type ): string {
		return 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
	}

	private static function read_transient( string $target_type, mixed $transient = null ): ?object {
		if ( null === $transient ) {
			$transient = function_exists( 'get_site_transient' ) ? get_site_transient( self::transient_name( $target_type ) ) : false;
		}
		return is_object( $transient ) ? $transient : null;
	}

	/** Loads an update site transient for mutation, optionally initializing a blank stdClass or enforcing metadata-cache support. */
	private static function load_mutable_transient( string $target_type, bool $create_if_missing, bool $require_metadata_cache ): ?object {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return null;
		}
		$transient = get_site_transient( self::transient_name( $target_type ) );
		if ( ! is_object( $transient ) ) {
			if ( ! $create_if_missing ) {
				return null;
			}
			$transient = (object) array(
				'response'  => array(),
				'no_update' => array(),
			);
		}
		return ( ! $require_metadata_cache || self::supports_metadata_cache( $transient ) ) ? $transient : null;
	}

	/** Writes a named property onto an object-typed transient where PHPStan rejects direct dynamic property assignment. */
	private static function set_prop( object $transient, string $name, mixed $value ): void {
		$transient->$name = $value;
	}

	private function set_checked_entry( object $transient, string $installed ): void {
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map                              = $transient->checked;
			$checked_map[ $this->installed_identity ] = $installed;
			self::set_prop( $transient, 'checked', $checked_map );
		}
	}

	/** Removes this target's key from an array property on a transient object, optionally unsetting an empty sidecar map. */
	private function unset_target_entry( object $transient, string $property, bool $unset_empty = false ): bool {
		if ( ! is_array( $transient->$property ?? null ) || ! array_key_exists( $this->installed_identity, $transient->$property ) ) {
			return false;
		}
		$map = $transient->$property;
		unset( $map[ $this->installed_identity ] );
		if ( $unset_empty && array() === $map ) {
			unset( $transient->$property );
		} else {
			self::set_prop( $transient, $property, $map );
		}
		return true;
	}

	/** Returns the cached response entry for the installed identity when present on the transient. */
	public static function cached_entry( mixed $transient, string $installed_identity ): mixed {
		return is_object( $transient ) && is_array( $transient->response ?? null ) ? ( $transient->response[ $installed_identity ] ?? null ) : null;
	}

	/** Extracts the package token field from either a plugin object entry or a theme array entry. */
	public static function entry_package( mixed $entry ): mixed {
		return is_object( $entry ) ? ( $entry->package ?? null ) : ( is_array( $entry ) ? ( $entry['package'] ?? null ) : null );
	}

	/** Returns true when this target's key exists in the metadata-advisory sidecar map (including corrupted null entries). */
	public static function has_metadata_entry( object $transient, string $installed_identity ): bool {
		$property = self::CACHE_PROPERTY;
		return self::supports_metadata_cache( $transient )
			&& is_array( $transient->$property ?? null )
			&& array_key_exists( $installed_identity, $transient->$property );
	}

	/** Returns this target's raw metadata-advisory sidecar entry when present on a supporting transient. */
	public static function metadata_entry( object $transient, string $installed_identity ): mixed {
		$property = self::CACHE_PROPERTY;
		return self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null )
			? ( $transient->{$property}[ $installed_identity ] ?? null )
			: null;
	}

	public function reset_for_refresh(): void {
		$this->candidate_headers  = array();
		$this->pending_etag       = null;
		$this->evict_etag         = false;
		$this->pending_last_check = null;
	}

	public function stage_etag( mixed $etag, string $binding_hash, string $normalized_installed, ?string $offer_fingerprint, string $runtime_version ): void {
		if ( ! ReleaseCustodyService::valid_etag( $etag ) || '' === $runtime_version || ( null !== $offer_fingerprint && '' === $offer_fingerprint ) ) {
			return;
		}
		/** @var string $etag */
		$this->pending_etag = array(
			'etag'              => $etag,
			'binding_hash'      => $binding_hash,
			'installed'         => $normalized_installed,
			'offer_fingerprint' => $offer_fingerprint,
			'runtime_version'   => $runtime_version,
		);
		$this->evict_etag   = false;
	}

	public function clear_pending_etag( bool $evict_stored = false ): void {
		$this->pending_etag = null;
		if ( $evict_stored ) {
			$this->evict_etag = true;
		}
	}

	/**
	 * Reads a validated conditional ETag and expected offer fingerprint bound to this target and runtime version.
	 *
	 * @return array{etag:string,offer_fingerprint:?string}|null
	 */
	public function stored_conditional( string $target_type, string $binding_hash, string $normalized_installed, string $runtime_version, mixed $transient = null ): ?array {
		$transient = '' !== $runtime_version ? self::read_transient( $target_type, $transient ) : null;
		$property  = self::CONDITIONAL_PROPERTY;
		$entry     = null !== $transient && self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null )
			? ( $transient->{$property}[ $this->installed_identity ] ?? null )
			: null;
		if ( ! is_array( $entry ) ) {
			return null;
		}
		if ( ! is_string( $entry['runtime_version'] ?? null ) || '' === $entry['runtime_version'] || ! hash_equals( $runtime_version, $entry['runtime_version'] ) ) {
			$this->evict_stored_etag( $target_type );
			return null;
		}
		$offer_fingerprint = array_key_exists( 'offer_fingerprint', $entry ) ? $entry['offer_fingerprint'] : false;
		if (
			! ReleaseCustodyService::valid_etag( $entry['etag'] ?? null )
			|| ! is_string( $entry['binding_hash'] ?? null )
			|| ! is_string( $entry['installed'] ?? null )
			|| ( null !== $offer_fingerprint && ( ! is_string( $offer_fingerprint ) || '' === $offer_fingerprint ) )
			|| ! hash_equals( $binding_hash, $entry['binding_hash'] )
			|| $normalized_installed !== $entry['installed']
		) {
			return null;
		}
		/** @var string $etag */
		$etag = $entry['etag'];
		return array(
			'etag'              => $etag,
			'offer_fingerprint' => $offer_fingerprint,
		);
	}

	/** Persists a refreshed ETag on an existing site transient without altering cached update offers. */
	public function persist_etag_only( string $target_type, string $etag, string $binding_hash, string $normalized_installed, ?string $offer_fingerprint, string $runtime_version ): void {
		$transient = ReleaseCustodyService::valid_etag( $etag ) && '' !== $runtime_version ? self::load_mutable_transient( $target_type, false, true ) : null;
		if ( null === $transient ) {
			return;
		}
		$this->stage_etag( $etag, $binding_hash, $normalized_installed, $offer_fingerprint, $runtime_version );
		$this->apply_etag_sidecar( $transient );
		self::write_site_transient( self::transient_name( $target_type ), $transient );
	}

	/** Removes a persisted conditional ETag entry from the stored site transient immediately. */
	public function evict_stored_etag( string $target_type ): void {
		$this->clear_pending_etag( true );
		$transient = self::load_mutable_transient( $target_type, false, true );
		if ( null !== $transient && $this->unset_target_entry( $transient, self::CONDITIONAL_PROPERTY, true ) ) {
			$this->evict_etag = false;
			self::write_site_transient( self::transient_name( $target_type ), $transient );
		}
	}

	/** Validates the shape and metadata token prefix of a stored metadata-cache entry without loading target headers. */
	public static function has_valid_metadata_shape( mixed $cached, string $target_type, bool $require_projectable = true ): bool {
		if ( ! is_array( $cached ) || ! is_string( $cached['checked'] ?? null ) ) {
			return false;
		}
		$entry       = $cached['offer'] ?? null;
		$package     = self::entry_package( $entry );
		$valid_entry = ! $require_projectable || ( 'plugin' === $target_type
			? is_object( $entry ) && null !== self::try_clone( $entry )
			: is_array( $entry ) );
		return $valid_entry && is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX );
	}

	/**
	 * Validates a stored metadata-cache entry against installed version and target binding.
	 *
	 * @param TargetBinding $target_binding
	 * @return array{offer:object|array<string,mixed>,checked:string,descriptor:IdentityDescriptor}|null
	 */
	public static function validated_metadata_entry( mixed $cached, string $target_type, string $binding_hash, array $target_binding, string $installed_version, bool $require_projectable = true ): ?array {
		if ( ! self::has_valid_metadata_shape( $cached, $target_type, $require_projectable ) || ! is_array( $cached ) || ( $cached['checked'] ?? null ) !== $installed_version ) {
			return null;
		}
		/** @var object|array<string,mixed> $entry */
		$entry = $cached['offer'];
		/** @var string $package */
		$package    = self::entry_package( $entry );
		$descriptor = self::parse_token( $package, $binding_hash, $target_binding );
		return null !== $descriptor && NativeTargetValidator::newer_than_installed( $descriptor, $installed_version )
			? array(
				'offer'      => $entry,
				'checked'    => $installed_version,
				'descriptor' => $descriptor,
			)
			: null;
	}

	/**
	 * Reads a previously cached, newer, manually-eligible descriptor for 304 Not Modified or transient-failure preservation.
	 *
	 * @param TargetBinding $target_binding
	 */
	public function cached_offer_for_not_modified( string $target_type, string $binding_hash, array $target_binding, string $installed_version, mixed $transient = null ): ?IdentityDescriptor {
		$transient  = self::read_transient( $target_type, $transient );
		$descriptor = null;
		if ( null !== $transient ) {
			if ( ! is_array( $transient->checked ?? null ) || ! array_key_exists( $this->installed_identity, $transient->checked ) || $transient->checked[ $this->installed_identity ] === $installed_version ) {
				$descriptor = $this->cached_descriptor( $transient, $binding_hash, $target_binding );
			}
			if ( null === $descriptor ) {
				$validated  = self::validated_metadata_entry( self::metadata_entry( $transient, $this->installed_identity ), $target_type, $binding_hash, $target_binding, $installed_version, false );
				$descriptor = $validated['descriptor'] ?? null;
			}
		}
		return $descriptor instanceof IdentityDescriptor && NativeTargetValidator::newer_than_installed( $descriptor, $installed_version ) && NativeTargetValidator::manual_eligible( $descriptor )
			? $descriptor : null;
	}

	/** @param array<string,string> $loaded_headers */
	public function remember_candidate_headers( IdentityDescriptor $descriptor, ValidatedPackage $package, array $loaded_headers ): void {
		$snapshot = $package->to_array();
		$headers  = array();
		foreach ( self::CANDIDATE_HEADER_KEYS as $header_key => $snapshot_key ) {
			$value                  = $snapshot[ $snapshot_key ] ?? null;
			$allow_empty            = 'RequiresPHP' === $header_key || 'RequiresWP' === $header_key;
			$headers[ $header_key ] = is_string( $value ) && ( $allow_empty || '' !== $value ) ? $value : $loaded_headers[ $header_key ];
		}
		/** @var array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string} $headers */
		$this->candidate_headers[ $descriptor->fingerprint_value() ] = $headers;
	}

	/**
	 * @param array<string,string> $loaded_headers
	 * @return array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}
	 */
	public function candidate_headers_for( IdentityDescriptor $descriptor, array $loaded_headers ): array {
		/** @var array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string} $headers */
		$headers = $this->candidate_headers[ $descriptor->fingerprint_value() ] ?? array_intersect_key( $loaded_headers, self::CANDIDATE_HEADER_KEYS );
		return $headers;
	}

	/** @return array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}|null */
	public function remembered_headers_for( IdentityDescriptor $descriptor ): ?array {
		return $this->candidate_headers[ $descriptor->fingerprint_value() ] ?? null;
	}

	/**
	 * @param array<string,string> $current_headers
	 * @return array<string,string>
	 */
	public function sync_installed_headers( IdentityDescriptor $descriptor, array $current_headers ): array {
		return array_merge( $current_headers, $this->candidate_headers_for( $descriptor, $current_headers ), array( 'Version' => (string) $descriptor->to_array()['version'] ) );
	}

	/**
	 * @param array<string,string> $headers Archive headers from explicit inspection, if available.
	 * @return array<string,mixed>
	 */
	public function offer_entry( IdentityDescriptor $descriptor, string $token, bool $autoupdate, string $target_type, string $binding_hash, array $headers = array() ): array {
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
	 * Projects a validated metadata-cache entry onto a cloned transient view without mutating the cached object.
	 *
	 * @param array{offer:object|array<string,mixed>,checked:string} $cached
	 */
	public function project_metadata_entry( object $transient, array $cached ): object {
		$offer        = $cached['offer'];
		$view         = self::try_clone( $transient );
		$cloned_offer = is_object( $offer ) ? self::try_clone( $offer ) : $offer;
		if ( null === $view || null === $cloned_offer ) {
			return $transient;
		}
		$response                                 = is_array( $view->response ?? null ) ? $view->response : array();
		$checked_map                              = is_array( $view->checked ?? null ) ? $view->checked : array();
		$response[ $this->installed_identity ]    = $cloned_offer;
		$checked_map[ $this->installed_identity ] = $cached['checked'];
		self::set_prop( $view, 'response', $response );
		self::set_prop( $view, 'checked', $checked_map );
		$this->unset_target_entry( $view, self::CACHE_PROPERTY, true );
		return $view;
	}

	/** Returns true when preparing this transient may persist metadata or conditional ETag state. */
	public function needs_storage_permission( object $transient ): bool {
		if ( null !== $this->pending_etag ) {
			return true;
		}
		$entries = array(
			self::cached_entry( $transient, $this->installed_identity ),
			is_array( $transient->no_update ?? null ) ? ( $transient->no_update[ $this->installed_identity ] ?? null ) : null,
		);
		foreach ( $entries as $entry ) {
			$package = self::entry_package( $entry );
			if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Applies sidecar persistence rules on pre_set_site_transient; returns true when caller should prune stale metadata.
	 *
	 * @param TargetBinding $target_binding
	 */
	public function prepare_transient_for_storage( object $transient, string $target_type, string $binding_hash, array $target_binding, string $installed_version, bool $can_store_metadata ): bool {
		$this->preserve_peer_sidecars( $transient, $target_type );
		$this->apply_last_check_sidecar( $transient );
		$entry = self::cached_entry( $transient, $this->installed_identity );
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update       = $transient->no_update[ $this->installed_identity ] ?? null;
			$no_update_token = self::entry_package( $no_update );
			if ( is_string( $no_update_token ) && str_starts_with( $no_update_token, self::METADATA_TOKEN_PREFIX ) ) {
				// Core's version comparison can place an eligible prerelease advisory in no_update.
				$this->unset_target_entry( $transient, 'no_update' );
				if ( null === $entry ) {
					return $this->store_metadata_advisory( $transient, $no_update, $no_update_token, $binding_hash, $target_binding, $installed_version, $can_store_metadata );
				}
			}
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			$this->apply_non_offer_etag( $transient, $can_store_metadata );
			return true;
		}
		$package = self::entry_package( $entry );
		if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
			$this->unset_target_entry( $transient, 'response' );
			return $this->store_metadata_advisory( $transient, $entry, $package, $binding_hash, $target_binding, $installed_version, $can_store_metadata );
		}
		if ( is_string( $package ) && str_starts_with( $package, self::EXACT_TOKEN_PREFIX ) ) {
			$this->unset_target_entry( $transient, 'response' );
			$this->unset_target_entry( $transient, 'checked' );
		}
		$this->apply_non_offer_etag( $transient, $can_store_metadata );
		if ( null !== $entry ) {
			$this->forget_metadata( $transient );
			return false;
		}
		return true;
	}

	private function apply_non_offer_etag( object $transient, bool $can_store_metadata ): void {
		if ( null !== $this->pending_etag && ( null !== $this->pending_etag['offer_fingerprint'] || ! $can_store_metadata ) ) {
			$this->clear_pending_etag( true );
		}
		$this->apply_etag_sidecar( $transient );
	}

	/** @param TargetBinding $target_binding */
	public function upsert_target_offer( IdentityDescriptor $descriptor, string $token, string $installed, string $target_type, string $policy, string $binding_hash, array $target_binding ): bool {
		$transient = self::load_mutable_transient( $target_type, true, false );
		if ( null === $transient ) {
			return false;
		}
		if ( ! isset( $transient->response ) && ( $transient instanceof \stdClass || property_exists( $transient, 'response' ) ) ) {
			$transient->response = array();
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			return false;
		}
		$offer        = $this->offer_entry( $descriptor, $token, NativeTargetValidator::automatic_eligible( $descriptor, $policy, $target_binding ), $target_type, $binding_hash )
			+ array( 'new_version' => $descriptor->to_array()['version'] );
		$response_map = $transient->response;
		$this->unset_target_entry( $transient, 'no_update' );
		$response_map[ $this->installed_identity ] = 'plugin' === $target_type ? (object) $offer : $offer;
		$transient->response                       = $response_map;
		$had_checked                               = is_array( $transient->checked ?? null );
		$this->set_checked_entry( $transient, $installed );
		$this->apply_etag_sidecar( $transient );
		$this->apply_last_check_sidecar( $transient );
		if ( self::write_site_transient( self::transient_name( $target_type ), $transient ) ) {
			return true;
		}
		// WordPress returns false both on storage failure and on an unchanged option value; re-read to confirm state.
		$stored    = self::read_transient( $target_type );
		$persisted = null !== $stored ? $this->cached_descriptor( $stored, $binding_hash, $target_binding ) : null;
		return null !== $stored && $persisted instanceof IdentityDescriptor
			&& hash_equals( $descriptor->fingerprint_value(), $persisted->fingerprint_value() )
			&& ( ! $had_checked || ( is_array( $stored->checked ?? null ) && ( $stored->checked[ $this->installed_identity ] ?? null ) === $installed ) );
	}

	public function evict_target_offer( string $installed, string $target_type ): bool {
		$expected          = $this->pending_last_check;
		$has_pending_issue = is_array( $expected )
			&& ( null !== $expected['failure_code'] || ( null !== $expected['candidate_validation_code'] && 'candidate_not_newer' !== $expected['candidate_validation_code'] ) );
		$transient         = self::load_mutable_transient( $target_type, null !== $this->pending_etag || $has_pending_issue, false );
		if ( null === $transient ) {
			if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
				return false;
			}
			$this->pending_last_check = null;
			return true;
		}
		$this->unset_target_entry( $transient, 'response' );
		$this->unset_target_entry( $transient, 'no_update' );
		$this->forget_metadata( $transient );
		$this->apply_etag_sidecar( $transient );
		$this->apply_last_check_sidecar( $transient );
		$this->set_checked_entry( $transient, $installed );
		if ( self::write_site_transient( self::transient_name( $target_type ), $transient ) ) {
			return true;
		}
		// Confirm eviction (and any staged rejection summary) actually held when set_site_transient() returns false.
		$stored = self::read_transient( $target_type );
		if ( null === $stored ) {
			return ! $has_pending_issue;
		}
		$stored_last_check = self::read_raw_check_entry( $target_type, $this->installed_identity, $stored );
		$issue_held        = ! $has_pending_issue
			|| ( is_array( $expected )
				&& array() !== $stored_last_check
				&& ( $stored_last_check['failure_code'] ?? null ) === $expected['failure_code']
				&& ( $stored_last_check['candidate_validation_code'] ?? null ) === $expected['candidate_validation_code'] );
		return $issue_held
			&& null === self::cached_entry( $stored, $this->installed_identity )
			&& ! ( is_array( $stored->no_update ?? null ) && array_key_exists( $this->installed_identity, $stored->no_update ) )
			&& ! self::has_metadata_entry( $stored, $this->installed_identity );
	}

	/** Evicts only this target's cached transient offer, checked entry, metadata, and ETag without clearing peer plugins. */
	public function evict_for_refresh( string $target_type ): void {
		$this->clear_pending_etag( true );
		$transient = self::load_mutable_transient( $target_type, false, false );
		if ( null === $transient ) {
			return;
		}
		$changed = false;
		foreach ( array( 'response', 'no_update', 'checked' ) as $prop ) {
			$changed = $this->unset_target_entry( $transient, $prop ) || $changed;
		}
		if ( self::supports_metadata_cache( $transient ) ) {
			$changed = $this->unset_target_entry( $transient, self::CACHE_PROPERTY ) || $changed;
			if ( $this->unset_target_entry( $transient, self::CONDITIONAL_PROPERTY, true ) ) {
				$this->evict_etag = false;
				$changed          = true;
			}
		}
		if ( $changed ) {
			self::write_site_transient( self::transient_name( $target_type ), $transient );
		}
	}

	/** @param TargetBinding $target_binding */
	public function cached_offer_descriptor( string $target_type, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$transient = self::read_transient( $target_type );
		return null !== $transient ? $this->cached_descriptor( $transient, $binding_hash, $target_binding ) : null;
	}

	/** @param TargetBinding $target_binding */
	public function cached_descriptor( mixed $transient, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$package = self::entry_package( self::cached_entry( $transient, $this->installed_identity ) );
		return is_string( $package ) ? self::parse_token( $package, $binding_hash, $target_binding ) : null;
	}

	public function forget_metadata( object $transient ): void {
		if ( self::supports_metadata_cache( $transient ) ) {
			$this->unset_target_entry( $transient, self::CACHE_PROPERTY );
		}
	}

	public function forget_etag( object $transient ): void {
		if ( self::supports_metadata_cache( $transient ) ) {
			$this->unset_target_entry( $transient, self::CONDITIONAL_PROPERTY, true );
		}
	}

	private function apply_etag_sidecar( object $transient ): void {
		if ( ( null === $this->pending_etag && ! $this->evict_etag ) || ! self::supports_metadata_cache( $transient ) ) {
			return;
		}
		$property = self::CONDITIONAL_PROPERTY;
		if ( null !== $this->pending_etag ) {
			$entries                              = is_array( $transient->$property ?? null ) ? $transient->$property : array();
			$entries[ $this->installed_identity ] = $this->pending_etag;
			self::set_prop( $transient, $property, $entries );
			$this->pending_etag = null;
			return;
		}
		$this->forget_etag( $transient );
		$this->evict_etag = false;
	}

	/** @param TargetBinding $target_binding */
	private function store_metadata_advisory( object $transient, mixed $entry, string $package, string $binding_hash, array $target_binding, string $installed_version, bool $can_store ): false {
		$checked = is_array( $transient->checked ?? null ) ? ( $transient->checked[ $this->installed_identity ] ?? null ) : null;
		$this->unset_target_entry( $transient, 'checked' );
		// Cold plugin checks on the WordPress floor can omit checked entirely.
		$checked    = is_string( $checked ) ? $checked : $installed_version;
		$descriptor = self::parse_token( $package, $binding_hash, $target_binding );
		$property   = self::CACHE_PROPERTY;
		if ( self::supports_metadata_cache( $transient ) && ( ! is_object( $entry ) || null !== self::try_clone( $entry ) ) && '' !== $checked && null !== $descriptor && $can_store ) {
			$advisories                              = is_array( $transient->$property ?? null ) ? $transient->$property : array();
			$advisories[ $this->installed_identity ] = array(
				'offer'   => $entry,
				'checked' => $checked,
			);
			self::set_prop( $transient, $property, $advisories );
		} else {
			$this->forget_metadata( $transient );
			$this->clear_pending_etag( true );
			$this->forget_etag( $transient );
		}
		$this->apply_etag_sidecar( $transient );
		return false;
	}

	/** @internal Resolves the elected runtime copy version safely across older and newer protocol-16 copies. */
	public static function runtime_version( ?SelectedRuntimeState $state ): string {
		$elected = null !== $state && in_array( 'runtime_version', get_class_methods( $state ), true ) ? $state->runtime_version() : null;
		return is_string( $elected ) && '' !== $elected ? $elected : self::packaged_runtime_version();
	}

	/**
	 * @internal Stages a bounded last-check summary for attachment on Core's upcoming site-transient write.
	 *
	 * @param array{status:string,reason:string,installed_version:?string,offered_version:?string,candidate_validation_code:?string} $facts
	 */
	public function stage_check_outcome( string $target_type, array $facts, string $effective_reason, mixed $transient = null ): void {
		$this->pending_last_check = self::build_check_outcome_entry( self::read_raw_check_entry( $target_type, $this->installed_identity, $transient ), $facts, $effective_reason );
	}

	/** @internal Discards any staged last-check summary (e.g., after a refused transient write). */
	public function clear_pending_last_check(): void {
		$this->pending_last_check = null;
	}

	private function apply_last_check_sidecar( object $transient ): void {
		if ( null === $this->pending_last_check || ! self::supports_metadata_cache( $transient ) ) {
			return;
		}
		self::merge_last_check_entry( $transient, $this->installed_identity, $this->pending_last_check, false );
		$this->pending_last_check = null;
	}

	/**
	 * @internal Persists a bounded, non-sensitive last-check summary on the update transient sidecar for cross-request Site Health and WP-CLI reads.
	 *
	 * @param array{status:string,reason:string,installed_version:?string,offered_version:?string,candidate_validation_code:?string} $facts
	 */
	public static function record_check_outcome( string $target_type, string $installed_identity, array $facts, string $effective_reason ): void {
		try {
			$old       = self::read_raw_check_entry( $target_type, $installed_identity );
			$has_prior = null !== ( $old['failure_code'] ?? null ) || null !== ( $old['candidate_validation_code'] ?? null );
			$is_issue  = 'failed' === $facts['status'] || 'rejected' === $facts['status'];
			if ( $is_issue || $has_prior ) {
				self::persist_last_check_on_transient( $target_type, $installed_identity, self::build_check_outcome_entry( $old, $facts, $effective_reason ), $is_issue );
			}
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @internal Clears any stale failure/offer summary after a verified install so Site Health reflects the updated version. */
	public static function record_install_success( string $target_type, string $installed_identity, string $installed_version ): void {
		self::persist_last_check_on_transient( $target_type, $installed_identity, self::check_entry( self::safe_version( $installed_version ) ), false );
	}

	/** @internal Records a non-sensitive operation failure code and optional reason on the update transient sidecar for cross-request Site Health and WP-CLI diagnostics. */
	public static function record_operation_failure( string $target_type, string $installed_identity, string $code, ?string $reason = null ): void {
		$safe_code = self::safe_diagnostic_code( $code );
		if ( null === $safe_code ) {
			return;
		}
		$safe_reason = null !== $reason ? self::safe_diagnostic_code( $reason ) : null;
		try {
			$old = self::read_raw_check_entry( $target_type, $installed_identity );
		} catch ( \Throwable ) {
			return;
		}
		self::persist_last_check_on_transient(
			$target_type,
			$installed_identity,
			self::check_entry(
				is_string( $old['installed_version'] ?? null ) ? $old['installed_version'] : null,
				is_string( $old['offered_version'] ?? null ) ? $old['offered_version'] : null,
				$safe_code,
				$safe_reason === $safe_code ? null : $safe_reason,
				is_string( $old['candidate_validation_code'] ?? null ) ? $old['candidate_validation_code'] : null
			)
		);
	}

	/**
	 * @internal Reads the last persisted check/failure summary for one target from the update transient sidecar.
	 * @return array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string}|null
	 */
	public static function read_check_outcome( string $target_type, string $installed_identity ): ?array {
		try {
			$entry = self::read_raw_check_entry( $target_type, $installed_identity );
			if ( array() === $entry ) {
				return null;
			}
			return array(
				'installed_version'         => is_string( $entry['installed_version'] ?? null ) ? self::safe_version( $entry['installed_version'] ) : null,
				'offered_version'           => is_string( $entry['offered_version'] ?? null ) ? self::safe_version( $entry['offered_version'] ) : null,
				'failure_code'              => is_string( $entry['failure_code'] ?? null ) ? self::safe_diagnostic_code( $entry['failure_code'] ) : null,
				'failure_reason'            => is_string( $entry['failure_reason'] ?? null ) ? self::safe_diagnostic_code( $entry['failure_reason'] ) : null,
				'candidate_validation_code' => is_string( $entry['candidate_validation_code'] ?? null ) ? self::safe_diagnostic_code( $entry['candidate_validation_code'] ) : null,
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** @internal Screens a local package or runtime SemVer version without prose keyword filtering. */
	public static function safe_version( ?string $value ): ?string {
		$parts = is_string( $value ) && '' !== $value && 64 >= strlen( $value ) && ! RequestProtocolValidator::has_credential_prefix( $value )
			? explode( '+', str_starts_with( $value, 'v' ) ? substr( $value, 1 ) : $value, 2 ) : null;
		return null !== $parts && null !== ReleaseVersion::normalize_header( $parts[0] ) && ( ! isset( $parts[1] ) || 1 === preg_match( '/\A[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*\z/D', $parts[1] ) ) ? $value : null;
	}

	/** @internal Validates closed snake_case diagnostic codes without stripping documented codes such as credential_unavailable. */
	public static function safe_diagnostic_code( string $value ): ?string {
		return 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $value ) ? $value : null;
	}

	/** @return array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string,checked_at:int} */
	private static function check_entry( ?string $installed_version = null, ?string $offered_version = null, ?string $failure_code = null, ?string $failure_reason = null, ?string $candidate_validation_code = null ): array {
		return array(
			'installed_version'         => $installed_version,
			'offered_version'           => $offered_version,
			'failure_code'              => $failure_code,
			'failure_reason'            => $failure_reason,
			'candidate_validation_code' => $candidate_validation_code,
			'checked_at'                => time(),
		);
	}

	/**
	 * @param array<mixed>                                                                                                          $old
	 * @param array{status:string,reason:string,installed_version:?string,offered_version:?string,candidate_validation_code:?string} $facts
	 * @return array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string,checked_at:int}
	 */
	private static function build_check_outcome_entry( array $old, array $facts, string $effective_reason ): array {
		$installed = is_string( $facts['installed_version'] )
			? self::safe_version( $facts['installed_version'] )
			: ( is_string( $old['installed_version'] ?? null ) ? self::safe_version( $old['installed_version'] ) : null );
		if ( 'not_modified' === $effective_reason ) {
			$offered = is_string( $facts['offered_version'] )
				? self::safe_version( $facts['offered_version'] )
				: ( is_string( $old['offered_version'] ?? null ) ? self::safe_version( $old['offered_version'] ) : null );
			return self::check_entry( $installed, $offered );
		}
		$val_code = is_string( $facts['candidate_validation_code'] )
			? self::safe_diagnostic_code( $facts['candidate_validation_code'] )
			: ( 'rejected' === $facts['status'] ? self::safe_diagnostic_code( $effective_reason ) : null );
		return self::check_entry(
			$installed,
			is_string( $facts['offered_version'] ) ? self::safe_version( $facts['offered_version'] ) : null,
			'failed' === $facts['status'] ? self::safe_diagnostic_code( $effective_reason ) : null,
			null,
			$val_code
		);
	}

	/** @return array<mixed> */
	private static function read_raw_check_entry( string $target_type, string $installed_identity, mixed $transient = null ): array {
		$transient = self::read_transient( $target_type, $transient );
		$property  = self::LAST_CHECK_PROPERTY;
		$entry     = null !== $transient && self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null )
			? ( $transient->{$property}[ $installed_identity ] ?? null )
			: null;
		return is_array( $entry ) ? $entry : array();
	}

	/**
	 * Copies existing peer sidecar entries (last_check and conditional ETag maps) from the stored site transient
	 * onto a fresh external stdClass save, once per transient object across both prefixed and unprefixed copies.
	 */
	private function preserve_peer_sidecars( object $transient, string $target_type ): void {
		$depth = $GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] ?? 0;
		if ( ( is_int( $depth ) && 0 < $depth ) || ! self::supports_metadata_cache( $transient ) ) {
			return;
		}
		$preserved = self::preserved_transients_map();
		if ( isset( $preserved[ $transient ] ) ) {
			return;
		}
		$preserved[ $transient ] = true;
		$previous                = self::read_transient( $target_type );
		if ( null === $previous || $previous === $transient || ! self::supports_metadata_cache( $previous ) ) {
			return;
		}
		foreach ( array( self::LAST_CHECK_PROPERTY, self::CONDITIONAL_PROPERTY ) as $property ) {
			$prior_map = $previous->$property ?? null;
			if ( ! is_array( $prior_map ) || array() === $prior_map ) {
				continue;
			}
			$current_map = is_array( $transient->$property ?? null ) ? $transient->$property : array();
			$missing     = array_diff_key( $prior_map, $current_map );
			if ( array() === $missing ) {
				continue;
			}
			$current_map += $missing;
			if ( self::LAST_CHECK_PROPERTY === $property && 64 < count( $current_map ) ) {
				$current_map = array_slice( $current_map, -64, 64, true );
			}
			self::set_prop( $transient, $property, $current_map );
		}
	}

	/** @return \WeakMap<object,true> */
	private static function preserved_transients_map(): \WeakMap {
		$existing = $GLOBALS[ self::PRESERVED_TRANSIENTS_GLOBAL_KEY ] ?? null;
		if ( $existing instanceof \WeakMap ) {
			/** @var \WeakMap<object,true> $existing */
			return $existing;
		}
		/** @var \WeakMap<object,true> $map */
		$map = new \WeakMap();
		if ( ! array_key_exists( self::PRESERVED_TRANSIENTS_GLOBAL_KEY, $GLOBALS ) || null === $existing ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_preserved_transients_v1.
			$GLOBALS[ self::PRESERVED_TRANSIENTS_GLOBAL_KEY ] = $map;
		}
		return $map;
	}

	private static function write_site_transient( string $name, object $transient ): bool {
		$had_key  = array_key_exists( self::INTERNAL_WRITE_GLOBAL_KEY, $GLOBALS );
		$previous = $GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] ?? null;
		$depth    = is_int( $previous ) && 0 <= $previous ? $previous : 0;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_internal_transient_write_v1.
		$GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] = $depth + 1;
		try {
			return set_site_transient( $name, $transient );
		} finally {
			if ( $had_key ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Key is prefixed ran_wp_release_updater_internal_transient_write_v1.
				$GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] = $previous;
			} else {
				unset( $GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] );
			}
		}
	}

	/** @param array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason?:?string,candidate_validation_code:?string,checked_at:int} $entry */
	private static function persist_last_check_on_transient( string $target_type, string $installed_identity, array $entry, bool $create_if_missing = true ): void {
		try {
			$transient = self::load_mutable_transient( $target_type, $create_if_missing, true );
			if ( null !== $transient && ( ! isset( $transient->response ) || is_array( $transient->response ) ) && self::merge_last_check_entry( $transient, $installed_identity, $entry, true ) ) {
				self::write_site_transient( self::transient_name( $target_type ), $transient );
			}
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @param array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason?:?string,candidate_validation_code:?string,checked_at:int} $entry */
	private static function merge_last_check_entry( object $transient, string $installed_identity, array $entry, bool $throttle ): bool {
		$property = self::LAST_CHECK_PROPERTY;
		$map      = is_array( $transient->$property ?? null ) ? $transient->$property : array();
		$old      = is_array( $map[ $installed_identity ] ?? null ) ? $map[ $installed_identity ] : array();
		if ( $throttle && is_int( $old['checked_at'] ?? null ) && 300 > abs( $entry['checked_at'] - $old['checked_at'] ) ) {
			$unchanged = true;
			foreach ( array( 'installed_version', 'offered_version', 'failure_code', 'failure_reason', 'candidate_validation_code' ) as $key ) {
				if ( ( $old[ $key ] ?? null ) !== ( $entry[ $key ] ?? null ) ) {
					$unchanged = false;
					break;
				}
			}
			if ( $unchanged ) {
				return false;
			}
		}
		$map[ $installed_identity ] = $entry;
		if ( 64 < count( $map ) ) {
			$map = array_slice( $map, -64, 64, true );
		}
		self::set_prop( $transient, $property, $map );
		return true;
	}

	/** @internal Returns this selected runtime copy's packaged version from runtime-copy.json (cached once per process). */
	public static function packaged_runtime_version(): string {
		static $packaged = null;
		if ( null === $packaged ) {
			$path = dirname( __DIR__, 2 ) . '/runtime-copy.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local runtime-copy.json version for ETag sidecar binding and diagnostics.
			$raw      = is_file( $path ) ? file_get_contents( $path ) : false;
			$decoded  = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$ver      = is_array( $decoded ) && is_string( $decoded['package_version'] ?? null ) && class_exists( RequestProtocolValidator::class, false )
				? RequestProtocolValidator::screen_copy_version( $decoded['package_version'] )
				: null;
			$packaged = $ver ?? 'unknown';
		}
		return $packaged;
	}
}
