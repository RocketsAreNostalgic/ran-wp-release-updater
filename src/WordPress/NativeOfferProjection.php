<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Archive\ValidatedPackage;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Dependency\FailureText;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Owns update-transient metadata caching, opaque token encoding/parsing, conditional ETag sidecar,
 * request-scoped authorized offer state, and validated candidate headers.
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
	/** @var array{etag:string,binding_hash:string,installed:string,offer_fingerprint:?string,runtime_version:string}|null Conditional ETag staged for persistence on the next transient write. */
	private ?array $pending_etag = null;
	private bool $evict_etag     = false;
	/** @var array{installed_version:?string,offered_version:?string,failure_code:?string,candidate_validation_code:?string,checked_at:int}|null Last-check summary staged for persistence on the next Core transient write. */
	private ?array $pending_last_check = null;
	/** @var array<string,?IdentityDescriptor> Bounded in-process memoization of parsed opaque tokens keyed by binding_hash + token. */
	private static array $parsed_tokens = array();

	public function __construct(
		private string $installed_identity,
		private string $update_uri
	) {}

	/** Encodes a bound IdentityDescriptor into an opaque URL-safe base64 token. */
	public static function encode_token(
		IdentityDescriptor $descriptor,
		string $binding_hash,
		string $prefix = self::METADATA_TOKEN_PREFIX
	): ?string {
		$value = array(
			'binding_hash' => $binding_hash,
			'descriptor'   => $descriptor->to_array(),
			'schema'       => 1,
		);
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
			$json = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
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
		$prefix = str_starts_with( $token, self::METADATA_TOKEN_PREFIX )
			? self::METADATA_TOKEN_PREFIX
			: self::LEGACY_TOKEN_PREFIX;
		if ( ! str_starts_with( $token, $prefix ) || strlen( $token ) > 8192 ) {
			return null;
		}
		$cache_key = $binding_hash . "\0" . $token;
		if ( array_key_exists( $cache_key, self::$parsed_tokens ) ) {
			$cached = self::$parsed_tokens[ $cache_key ];
			if ( null === $cached ) {
				return null;
			}
			try {
				NativeTargetValidator::assert_descriptor_binding( $cached, $target_binding );
				return $cached;
			} catch ( \Throwable ) {
				return null;
			}
		}
		$encoded = substr( $token, strlen( $prefix ) );
		if ( '' === $encoded || 1 === preg_match( '/[^A-Za-z0-9_-]/', $encoded ) ) {
			return self::memoize_parsed_token( $cache_key, null );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode bounded opaque operation token.
		$raw = base64_decode( strtr( $encoded, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $encoded ) % 4 ) % 4 ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 opaque operation token.
		if ( ! is_string( $raw ) || strlen( $raw ) > 6144 || ! hash_equals( $encoded, rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) ) ) {
			return self::memoize_parsed_token( $cache_key, null );
		}
		try {
			$value = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
			$canonical = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $canonical ) || ! hash_equals( $raw, $canonical ) ) {
				return self::memoize_parsed_token( $cache_key, null );
			}
			if ( ! is_array( $value ) || 3 !== count( $value ) || ! array_key_exists( 'binding_hash', $value ) || ! array_key_exists( 'descriptor', $value ) || ! array_key_exists( 'schema', $value ) || 1 !== $value['schema'] ) {
				return self::memoize_parsed_token( $cache_key, null );
			}
			if ( ! is_string( $value['binding_hash'] ) || ! hash_equals( $binding_hash, $value['binding_hash'] ) ) {
				return self::memoize_parsed_token( $cache_key, null );
			}
			$descriptor = IdentityDescriptor::rehydrate( $value['descriptor'] );
		} catch ( \Throwable ) {
			return self::memoize_parsed_token( $cache_key, null );
		}
		self::memoize_parsed_token( $cache_key, $descriptor );
		try {
			NativeTargetValidator::assert_descriptor_binding( $descriptor, $target_binding );
			return $descriptor;
		} catch ( \Throwable ) {
			return null;
		}
	}

	private static function memoize_parsed_token( string $cache_key, ?IdentityDescriptor $descriptor ): ?IdentityDescriptor {
		if ( 64 <= count( self::$parsed_tokens ) ) {
			self::$parsed_tokens = array();
		}
		self::$parsed_tokens[ $cache_key ] = $descriptor;
		return $descriptor;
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
		if ( $transient instanceof \stdClass || property_exists( $transient, self::CACHE_PROPERTY ) ) {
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

	/** Writes a named property onto a WordPress transient object. */
	public static function set_transient_property( object $transient, string $name, mixed $value ): void {
		$transient->$name = $value;
	}

	/** Removes a named property from a WordPress transient object. */
	public static function unset_transient_property( object $transient, string $name ): void {
		unset( $transient->$name );
	}

	/** Returns the cached response entry for the installed identity when present on the transient. */
	public static function cached_entry( mixed $transient, string $installed_identity ): mixed {
		return is_object( $transient ) && is_array( $transient->response ?? null ) ? ( $transient->response[ $installed_identity ] ?? null ) : null;
	}

	/** Extracts the package token field from either a plugin object entry or a theme array entry. */
	public static function entry_package( mixed $entry ): mixed {
		return is_object( $entry ) ? ( $entry->package ?? null ) : ( is_array( $entry ) ? ( $entry['package'] ?? null ) : null );
	}

	public function has_authorized_offer(): bool {
		return null !== $this->authorized_offer;
	}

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
		$this->pending_etag             = null;
		$this->evict_etag               = false;
		$this->pending_last_check       = null;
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
		if ( '' === $runtime_version ) {
			return null;
		}
		if ( null === $transient ) {
			if ( ! function_exists( 'get_site_transient' ) ) {
				return null;
			}
			$transient = get_site_transient( 'plugin' === $target_type ? 'update_plugins' : 'update_themes' );
		}
		$property = self::CONDITIONAL_PROPERTY;
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) ) {
			return null;
		}
		$entry             = $transient->{$property}[ $this->installed_identity ] ?? null;
		$offer_fingerprint = is_array( $entry ) && array_key_exists( 'offer_fingerprint', $entry ) ? $entry['offer_fingerprint'] : false;
		if ( ! is_array( $entry ) ) {
			return null;
		}
		if (
			! is_string( $entry['runtime_version'] ?? null )
			|| '' === $entry['runtime_version']
			|| ! hash_equals( $runtime_version, $entry['runtime_version'] )
		) {
			$this->evict_stored_etag( $target_type );
			return null;
		}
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
		if ( ! ReleaseCustodyService::valid_etag( $etag ) || '' === $runtime_version || ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = get_site_transient( $name );
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) ) {
			return;
		}
		$this->stage_etag( $etag, $binding_hash, $normalized_installed, $offer_fingerprint, $runtime_version );
		$this->apply_etag_sidecar( $transient );
		self::write_site_transient( $name, $transient );
	}

	/** Removes a persisted conditional ETag entry from the stored site transient immediately. */
	public function evict_stored_etag( string $target_type ): void {
		$this->clear_pending_etag( true );
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = get_site_transient( $name );
		$property  = self::CONDITIONAL_PROPERTY;
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) || ! array_key_exists( $this->installed_identity, $transient->$property ) ) {
			return;
		}
		$this->forget_etag( $transient );
		$this->evict_etag = false;
		self::write_site_transient( $name, $transient );
	}

	/**
	 * Reads a previously cached, newer, manually-eligible descriptor for 304 Not Modified or transient-failure preservation.
	 *
	 * @param TargetBinding $target_binding
	 */
	public function cached_offer_for_not_modified(
		string $target_type,
		string $binding_hash,
		array $target_binding,
		string $installed_version,
		mixed $transient = null
	): ?IdentityDescriptor {
		if ( null === $transient ) {
			if ( ! function_exists( 'get_site_transient' ) ) {
				return null;
			}
			$transient = get_site_transient( 'plugin' === $target_type ? 'update_plugins' : 'update_themes' );
		}
		$descriptor = null;
		if ( is_object( $transient ) ) {
			$checked_matches = ! is_array( $transient->checked ?? null )
				|| ! array_key_exists( $this->installed_identity, $transient->checked )
				|| $transient->checked[ $this->installed_identity ] === $installed_version;
			if ( $checked_matches ) {
				$descriptor = $this->cached_descriptor( $transient, $binding_hash, $target_binding );
			}
			$property = self::CACHE_PROPERTY;
			if ( null === $descriptor && self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null ) ) {
				$cached = $transient->{$property}[ $this->installed_identity ] ?? null;
				if ( is_array( $cached ) && ( $cached['checked'] ?? null ) === $installed_version ) {
					$package = self::entry_package( $cached['offer'] ?? null );
					if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
						$descriptor = self::parse_token( $package, $binding_hash, $target_binding );
					}
				}
			}
		}
		if (
			! $descriptor instanceof IdentityDescriptor
			|| ! NativeTargetValidator::newer_than_installed( $descriptor, $installed_version )
			|| ! NativeTargetValidator::manual_eligible( $descriptor )
		) {
			return null;
		}
		return $descriptor;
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

	/** @return array{Author:string,Description:string,Name:string,PluginURI:string,RequiresPHP:string,RequiresWP:string}|null */
	public function remembered_headers_for( IdentityDescriptor $descriptor ): ?array {
		return $this->candidate_headers[ $descriptor->fingerprint_value() ] ?? null;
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
	 * Projects the request-scoped authorised offer onto a cloned transient view when possible.
	 *
	 * @param TargetBinding $target_binding
	 */
	public function project_authorized_offer( mixed $transient, string $target_type, string $binding_hash, array $target_binding ): ?object {
		if ( null === $this->authorized_offer ) {
			return null;
		}
		if ( ! is_object( $transient ) ) {
			$this->displaced_ordinary_offer = null;
			$view                           = (object) array( 'response' => array() );
		} else {
			$view = self::try_clone( $transient ) ?? $transient;
			if ( ! isset( $view->response ) && ( $view instanceof \stdClass || property_exists( $view, 'response' ) ) ) {
				self::set_transient_property( $view, 'response', array() );
			}
		}
		if ( ! is_array( $view->response ?? null ) ) {
			return null;
		}
		$existing         = $view->response[ $this->installed_identity ] ?? null;
		$existing_package = self::entry_package( $existing );
		if ( null === $existing ) {
			$this->displaced_ordinary_offer = null;
		} elseif (
			! $this->is_authorized_package( $existing_package, $binding_hash, $target_binding )
			&& ! ( is_string( $existing_package ) && str_starts_with( $existing_package, self::EXACT_TOKEN_PREFIX ) )
		) {
			$this->displaced_ordinary_offer = array(
				'entry'   => is_object( $existing ) ? ( self::try_clone( $existing ) ?? $existing ) : $existing,
				'checked' => is_array( $view->checked ?? null ) && is_string( $view->checked[ $this->installed_identity ] ?? null ) ? $view->checked[ $this->installed_identity ] : null,
			);
		}
		$response_map                              = $view->response;
		$response_map[ $this->installed_identity ] = 'plugin' === $target_type ? (object) $this->authorized_offer : $this->authorized_offer;
		self::set_transient_property( $view, 'response', $response_map );
		return $view;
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
		$property                                 = self::CACHE_PROPERTY;
		$response                                 = is_array( $view->response ?? null ) ? $view->response : array();
		$checked_map                              = is_array( $view->checked ?? null ) ? $view->checked : array();
		$response[ $this->installed_identity ]    = $cloned_offer;
		$checked_map[ $this->installed_identity ] = $cached['checked'];
		self::set_transient_property( $view, 'response', $response );
		self::set_transient_property( $view, 'checked', $checked_map );
		$advisories = is_array( $view->$property ?? null ) ? $view->$property : array();
		unset( $advisories[ $this->installed_identity ] );
		if ( array() === $advisories ) {
			self::unset_transient_property( $view, $property );
		} else {
			self::set_transient_property( $view, $property, $advisories );
		}
		return $view;
	}

	/** Returns true when preparing this transient may persist metadata or conditional ETag state. */
	public function needs_storage_permission( object $transient ): bool {
		if ( null !== $this->pending_etag || null !== $this->displaced_ordinary_offer ) {
			return true;
		}
		foreach ( array(
			self::cached_entry( $transient, $this->installed_identity ),
			is_array( $transient->no_update ?? null ) ? ( $transient->no_update[ $this->installed_identity ] ?? null ) : null,
		) as $entry ) {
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
	public function prepare_transient_for_storage(
		object $transient,
		string $target_type,
		string $binding_hash,
		array $target_binding,
		string $installed_version,
		bool $can_store_metadata
	): bool {
		$this->preserve_peer_sidecars( $transient, $target_type );
		$this->apply_last_check_sidecar( $transient );
		$entry = self::cached_entry( $transient, $this->installed_identity );
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update       = $transient->no_update[ $this->installed_identity ] ?? null;
			$no_update_token = self::entry_package( $no_update );
			if ( is_string( $no_update_token ) && str_starts_with( $no_update_token, self::METADATA_TOKEN_PREFIX ) ) {
				// Core's version comparison can place an eligible prerelease advisory in no_update.
				$no_update_map = $transient->no_update;
				unset( $no_update_map[ $this->installed_identity ] );
				self::set_transient_property( $transient, 'no_update', $no_update_map );
				if ( null === $entry ) {
					$this->displaced_ordinary_offer = null;
					return $this->finish_metadata_storage( $transient, $no_update, $no_update_token, $binding_hash, $target_binding, $installed_version, $can_store_metadata );
				}
			}
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			$this->displaced_ordinary_offer = null;
			$this->apply_non_offer_etag( $transient, $can_store_metadata );
			return true;
		}
		$package = self::entry_package( $entry );
		if ( is_string( $package ) && str_starts_with( $package, self::METADATA_TOKEN_PREFIX ) ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'response', $response_map );
			$this->displaced_ordinary_offer = null;
			return $this->finish_metadata_storage( $transient, $entry, $package, $binding_hash, $target_binding, $installed_version, $can_store_metadata );
		}
		$is_exact      = is_string( $package ) && str_starts_with( $package, self::EXACT_TOKEN_PREFIX );
		$is_authorized = ! $is_exact && $this->is_authorized_package( $package, $binding_hash, $target_binding );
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
					$restored_entry   = is_object( $restored_entry ) ? ( self::try_clone( $restored_entry ) ?? $restored_entry ) : $restored_entry;
					$restored_checked = $this->displaced_ordinary_offer['checked'];
					$restored_package = self::entry_package( $restored_entry );
					if ( null !== $restored_checked ) {
						$checked_map                              = is_array( $transient->checked ?? null ) ? $transient->checked : array();
						$checked_map[ $this->installed_identity ] = $restored_checked;
						self::set_transient_property( $transient, 'checked', $checked_map );
					}
					if ( is_string( $restored_package ) && str_starts_with( $restored_package, self::METADATA_TOKEN_PREFIX ) ) {
						return $this->finish_metadata_storage( $transient, $restored_entry, $restored_package, $binding_hash, $target_binding, $installed_version, $can_store_metadata );
					}
					$response_map[ $this->installed_identity ] = $restored_entry;
					self::set_transient_property( $transient, 'response', $response_map );
				}
				$this->apply_non_offer_etag( $transient, $can_store_metadata );
				return true;
			}
		}
		$this->displaced_ordinary_offer = null;
		$this->apply_non_offer_etag( $transient, $can_store_metadata );
		if ( null !== $entry ) {
			$this->forget_metadata( $transient );
			return false;
		}
		return true;
	}

	/** @param TargetBinding $target_binding */
	private function finish_metadata_storage(
		object $transient,
		mixed $entry,
		string $token,
		string $binding_hash,
		array $target_binding,
		string $installed_version,
		bool $can_store_metadata
	): false {
		if ( ! $this->store_metadata_advisory( $transient, $entry, $token, $binding_hash, $target_binding, $installed_version, $can_store_metadata ) ) {
			$this->clear_pending_etag( true );
			$this->forget_etag( $transient );
		}
		$this->apply_etag_sidecar( $transient );
		return false;
	}

	private function apply_non_offer_etag( object $transient, bool $can_store_metadata ): void {
		if ( null !== $this->pending_etag && ( null !== $this->pending_etag['offer_fingerprint'] || ! $can_store_metadata ) ) {
			$this->clear_pending_etag( true );
		}
		$this->apply_etag_sidecar( $transient );
	}

	/** @param TargetBinding $target_binding */
	public function upsert_target_offer(
		IdentityDescriptor $descriptor,
		string $token,
		string $installed,
		string $target_type,
		string $policy,
		string $binding_hash,
		array $target_binding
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
			self::set_transient_property( $transient, 'response', array() );
		}
		if ( ! is_array( $transient->response ?? null ) ) {
			return false;
		}
		$response_map = $transient->response;
		$offer        = $this->offer_entry(
			$descriptor,
			$token,
			NativeTargetValidator::automatic_eligible( $descriptor, $policy, $target_binding ),
			$target_type,
			$binding_hash
		) + array( 'new_version' => $descriptor->to_array()['version'] );
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update_map = $transient->no_update;
			unset( $no_update_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'no_update', $no_update_map );
		}
		$response_map[ $this->installed_identity ] = 'plugin' === $target_type ? (object) $offer : $offer;
		self::set_transient_property( $transient, 'response', $response_map );
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map                              = $transient->checked;
			$checked_map[ $this->installed_identity ] = $installed;
			self::set_transient_property( $transient, 'checked', $checked_map );
		}
		$this->apply_etag_sidecar( $transient );
		$this->apply_last_check_sidecar( $transient );
		if ( true === self::write_site_transient( $name, $transient ) ) {
			return true;
		}
		// WordPress returns false both on storage failure and on an unchanged option value; re-read to confirm state.
		$stored = get_site_transient( $name );
		if ( ! is_object( $stored ) ) {
			return false;
		}
		$persisted = $this->cached_descriptor( $stored, $binding_hash, $target_binding );
		if ( ! $persisted instanceof IdentityDescriptor || ! hash_equals( $descriptor->fingerprint_value(), $persisted->fingerprint_value() ) ) {
			return false;
		}
		if ( is_array( $transient->checked ?? null ) ) {
			return is_array( $stored->checked ?? null ) && ( $stored->checked[ $this->installed_identity ] ?? null ) === $installed;
		}
		return true;
	}

	public function evict_target_offer( string $installed, string $target_type ): bool {
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return false;
		}
		$name                = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient           = get_site_transient( $name );
		$expected_last_check = $this->pending_last_check;
		$has_pending_issue   = is_array( $expected_last_check )
			&& (
				null !== $expected_last_check['failure_code']
				|| ( null !== $expected_last_check['candidate_validation_code'] && 'candidate_not_newer' !== $expected_last_check['candidate_validation_code'] )
			);
		if ( ! is_object( $transient ) ) {
			if ( null === $this->pending_etag && ! $has_pending_issue ) {
				$this->pending_last_check = null;
				return true;
			}
			$transient = (object) array(
				'response'  => array(),
				'no_update' => array(),
			);
		}
		if ( is_array( $transient->response ?? null ) ) {
			$response_map = $transient->response;
			unset( $response_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'response', $response_map );
		}
		if ( is_array( $transient->no_update ?? null ) ) {
			$no_update_map = $transient->no_update;
			unset( $no_update_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'no_update', $no_update_map );
		}
		$this->forget_metadata( $transient );
		$this->apply_etag_sidecar( $transient );
		$this->apply_last_check_sidecar( $transient );
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map                              = $transient->checked;
			$checked_map[ $this->installed_identity ] = $installed;
			self::set_transient_property( $transient, 'checked', $checked_map );
		}
		if ( true === self::write_site_transient( $name, $transient ) ) {
			return true;
		}
		// Confirm eviction (and any staged rejection summary) actually held when set_site_transient() returns false.
		$stored = get_site_transient( $name );
		if ( ! is_object( $stored ) ) {
			return ! $has_pending_issue;
		}
		$cache_property      = self::CACHE_PROPERTY;
		$last_check_property = self::LAST_CHECK_PROPERTY;
		$stored_last_check   = is_array( $stored->{$last_check_property} ?? null ) ? ( $stored->{$last_check_property}[ $this->installed_identity ] ?? null ) : null;
		$issue_held          = ! $has_pending_issue
			|| (
				is_array( $expected_last_check )
				&& is_array( $stored_last_check )
				&& ( $stored_last_check['failure_code'] ?? null ) === $expected_last_check['failure_code']
				&& ( $stored_last_check['candidate_validation_code'] ?? null ) === $expected_last_check['candidate_validation_code']
			);
		return $issue_held
			&& null === self::cached_entry( $stored, $this->installed_identity )
			&& ! ( is_array( $stored->no_update ?? null ) && array_key_exists( $this->installed_identity, $stored->no_update ) )
			&& ! ( is_array( $stored->{$cache_property} ?? null ) && array_key_exists( $this->installed_identity, $stored->{$cache_property} ) );
	}

	/** Evicts only this target's cached transient offer, checked entry, metadata, and ETag without clearing peer plugins. */
	public function evict_for_refresh( string $target_type ): void {
		$this->evict_stored_etag( $target_type );
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = get_site_transient( $name );
		if ( ! is_object( $transient ) ) {
			return;
		}
		$changed = false;
		foreach ( array( 'response', 'no_update', 'checked' ) as $prop ) {
			if ( is_array( $transient->{$prop} ?? null ) && array_key_exists( $this->installed_identity, $transient->{$prop} ) ) {
				$map = $transient->{$prop};
				unset( $map[ $this->installed_identity ] );
				self::set_transient_property( $transient, $prop, $map );
				$changed = true;
			}
		}
		$cache_property = self::CACHE_PROPERTY;
		if ( is_array( $transient->{$cache_property} ?? null ) && array_key_exists( $this->installed_identity, $transient->{$cache_property} ) ) {
			$this->forget_metadata( $transient );
			$changed = true;
		}
		if ( $changed ) {
			self::write_site_transient( $name, $transient );
		}
	}

	/** @param TargetBinding $target_binding */
	public function cached_offer_descriptor( string $target_type, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = function_exists( 'get_site_transient' ) ? get_site_transient( $name ) : false;
		return is_object( $transient ) ? $this->cached_descriptor( $transient, $binding_hash, $target_binding ) : null;
	}

	/** @param TargetBinding $target_binding */
	public function cached_descriptor( mixed $transient, string $binding_hash, array $target_binding ): ?IdentityDescriptor {
		$package = self::entry_package( self::cached_entry( $transient, $this->installed_identity ) );
		return is_string( $package ) ? self::parse_token( $package, $binding_hash, $target_binding ) : null;
	}

	public function forget_metadata( object $transient ): void {
		$property = self::CACHE_PROPERTY;
		if ( self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null ) ) {
			$advisories = $transient->$property;
			unset( $advisories[ $this->installed_identity ] );
			self::set_transient_property( $transient, $property, $advisories );
		}
	}

	public function forget_etag( object $transient ): void {
		$property = self::CONDITIONAL_PROPERTY;
		if ( ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) || ! array_key_exists( $this->installed_identity, $transient->$property ) ) {
			return;
		}
		$entries = $transient->$property;
		unset( $entries[ $this->installed_identity ] );
		if ( array() === $entries ) {
			self::unset_transient_property( $transient, $property );
		} else {
			self::set_transient_property( $transient, $property, $entries );
		}
	}

	private function apply_etag_sidecar( object $transient ): void {
		if ( ( null === $this->pending_etag && ! $this->evict_etag ) || ! self::supports_metadata_cache( $transient ) ) {
			return;
		}
		$property = self::CONDITIONAL_PROPERTY;
		$entries  = is_array( $transient->$property ?? null ) ? $transient->$property : array();
		if ( null !== $this->pending_etag ) {
			$entries[ $this->installed_identity ] = $this->pending_etag;
			self::set_transient_property( $transient, $property, $entries );
			$this->pending_etag = null;
			return;
		}
		$this->forget_etag( $transient );
		$this->evict_etag = false;
	}

	/** @param TargetBinding $target_binding */
	private function is_authorized_package( mixed $package, string $binding_hash, array $target_binding ): bool {
		if ( ! is_string( $package ) || ! str_starts_with( $package, self::LEGACY_TOKEN_PREFIX ) || array() === $this->authorized_fingerprints ) {
			return false;
		}
		$descriptor = self::parse_token( $package, $binding_hash, $target_binding );
		return null !== $descriptor && isset( $this->authorized_fingerprints[ $descriptor->fingerprint_value() ] );
	}

	/** @param TargetBinding $target_binding */
	private function store_metadata_advisory(
		object $transient,
		mixed $entry,
		string $package,
		string $binding_hash,
		array $target_binding,
		string $installed_version,
		bool $can_store
	): bool {
		$checked = is_array( $transient->checked ?? null ) ? ( $transient->checked[ $this->installed_identity ] ?? null ) : null;
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map = $transient->checked;
			unset( $checked_map[ $this->installed_identity ] );
			self::set_transient_property( $transient, 'checked', $checked_map );
		}
		// Cold plugin checks on the WordPress floor can omit checked entirely.
		$checked    = is_string( $checked ) ? $checked : $installed_version;
		$descriptor = self::parse_token( $package, $binding_hash, $target_binding );
		$property   = self::CACHE_PROPERTY;
		if (
			self::supports_metadata_cache( $transient )
			&& ( ! is_object( $entry ) || null !== self::try_clone( $entry ) )
			&& '' !== $checked
			&& null !== $descriptor
			&& $can_store
		) {
			$advisories                              = $transient->$property ?? null;
			$advisories                              = is_array( $advisories ) ? $advisories : array();
			$advisories[ $this->installed_identity ] = array(
				'offer'   => $entry,
				'checked' => $checked,
			);
			self::set_transient_property( $transient, $property, $advisories );
			return true;
		}
		$this->forget_metadata( $transient );
		return false;
	}

	/** @internal Resolves the elected runtime copy version safely across older and newer protocol-16 copies. */
	public static function runtime_version( ?SelectedRuntimeState $state ): string {
		$elected = null !== $state && in_array( 'runtime_version', get_class_methods( $state ), true )
			? $state->runtime_version()
			: null;
		return is_string( $elected ) && '' !== $elected ? $elected : self::packaged_runtime_version();
	}

	/**
	 * @internal Stages a bounded last-check summary for attachment on Core's upcoming site-transient write.
	 *
	 * @param array{status:string,reason:string,installed_version:?string,offered_version:?string,candidate_validation_code:?string} $facts
	 */
	public function stage_check_outcome( string $target_type, array $facts, string $effective_reason, mixed $transient = null ): void {
		$old                      = self::read_raw_check_entry( $target_type, $this->installed_identity, $transient );
		$this->pending_last_check = self::build_check_outcome_entry( $old, $facts, $effective_reason );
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
			if ( ! $is_issue && ! $has_prior ) {
				return;
			}
			self::persist_last_check_on_transient( $target_type, $installed_identity, self::build_check_outcome_entry( $old, $facts, $effective_reason ), $is_issue );
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @internal Clears any stale failure/offer summary after a verified install so Site Health reflects the updated version. */
	public static function record_install_success( string $target_type, string $installed_identity, string $installed_version ): void {
		try {
			self::persist_last_check_on_transient(
				$target_type,
				$installed_identity,
				array(
					'installed_version'         => FailureText::strict( $installed_version, 64 ),
					'offered_version'           => null,
					'failure_code'              => null,
					'failure_reason'            => null,
					'candidate_validation_code' => null,
					'checked_at'                => time(),
				),
				false
			);
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @internal Records a non-sensitive operation failure code and optional reason on the update transient sidecar for cross-request Site Health and WP-CLI diagnostics. */
	public static function record_operation_failure( string $target_type, string $installed_identity, string $code, ?string $reason = null ): void {
		$safe_code = self::safe_diagnostic_code( $code );
		if ( null === $safe_code ) {
			return;
		}
		$safe_reason = null !== $reason ? self::safe_diagnostic_code( $reason ) : null;
		if ( $safe_reason === $safe_code ) {
			$safe_reason = null;
		}
		try {
			$old = self::read_raw_check_entry( $target_type, $installed_identity );
			self::persist_last_check_on_transient(
				$target_type,
				$installed_identity,
				array(
					'installed_version'         => is_string( $old['installed_version'] ?? null ) ? $old['installed_version'] : null,
					'offered_version'           => is_string( $old['offered_version'] ?? null ) ? $old['offered_version'] : null,
					'failure_code'              => $safe_code,
					'failure_reason'            => $safe_reason,
					'candidate_validation_code' => is_string( $old['candidate_validation_code'] ?? null ) ? $old['candidate_validation_code'] : null,
					'checked_at'                => time(),
				)
			);
		} catch ( \Throwable ) {
			return;
		}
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
				'installed_version'         => is_string( $entry['installed_version'] ?? null ) ? FailureText::strict( $entry['installed_version'], 64 ) : null,
				'offered_version'           => is_string( $entry['offered_version'] ?? null ) ? FailureText::strict( $entry['offered_version'], 64 ) : null,
				'failure_code'              => is_string( $entry['failure_code'] ?? null ) ? self::safe_diagnostic_code( $entry['failure_code'] ) : null,
				'failure_reason'            => is_string( $entry['failure_reason'] ?? null ) ? self::safe_diagnostic_code( $entry['failure_reason'] ) : null,
				'candidate_validation_code' => is_string( $entry['candidate_validation_code'] ?? null ) ? self::safe_diagnostic_code( $entry['candidate_validation_code'] ) : null,
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	private static function safe_diagnostic_code( string $value ): ?string {
		return 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $value ) ? $value : null;
	}

	/**
	 * @param array<mixed>                                                                                                          $old
	 * @param array{status:string,reason:string,installed_version:?string,offered_version:?string,candidate_validation_code:?string} $facts
	 * @return array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string,checked_at:int}
	 */
	private static function build_check_outcome_entry( array $old, array $facts, string $effective_reason ): array {
		$installed = is_string( $facts['installed_version'] ) ? FailureText::strict( $facts['installed_version'], 64 ) : ( is_string( $old['installed_version'] ?? null ) ? $old['installed_version'] : null );
		if ( 'not_modified' === $effective_reason ) {
			return array(
				'installed_version'         => $installed,
				'offered_version'           => is_string( $facts['offered_version'] ) ? FailureText::strict( $facts['offered_version'], 64 ) : ( is_string( $old['offered_version'] ?? null ) ? $old['offered_version'] : null ),
				'failure_code'              => null,
				'failure_reason'            => null,
				'candidate_validation_code' => null,
				'checked_at'                => time(),
			);
		}
		$val_code = is_string( $facts['candidate_validation_code'] )
			? self::safe_diagnostic_code( $facts['candidate_validation_code'] )
			: ( 'rejected' === $facts['status'] ? self::safe_diagnostic_code( $effective_reason ) : null );
		return array(
			'installed_version'         => $installed,
			'offered_version'           => is_string( $facts['offered_version'] ) ? FailureText::strict( $facts['offered_version'], 64 ) : null,
			'failure_code'              => 'failed' === $facts['status'] ? self::safe_diagnostic_code( $effective_reason ) : null,
			'failure_reason'            => null,
			'candidate_validation_code' => $val_code,
			'checked_at'                => time(),
		);
	}

	/** @return array<mixed> */
	private static function read_raw_check_entry( string $target_type, string $installed_identity, mixed $transient = null ): array {
		if ( null === $transient ) {
			if ( ! function_exists( 'get_site_transient' ) ) {
				return array();
			}
			$transient = get_site_transient( 'plugin' === $target_type ? 'update_plugins' : 'update_themes' );
		}
		$property = self::LAST_CHECK_PROPERTY;
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) ) {
			return array();
		}
		$entry = $transient->{$property}[ $installed_identity ] ?? null;
		return is_array( $entry ) ? $entry : array();
	}

	/**
	 * Copies existing peer sidecar entries (last_check and conditional ETag maps) from the
	 * stored site transient onto a fresh external stdClass save, once per transient object
	 * across both prefixed and unprefixed copies.
	 */
	private function preserve_peer_sidecars( object $transient, string $target_type ): void {
		if ( self::is_internal_transient_write() || ! self::supports_metadata_cache( $transient ) || ! function_exists( 'get_site_transient' ) ) {
			return;
		}
		$preserved = self::preserved_transients_map();
		if ( isset( $preserved[ $transient ] ) ) {
			return;
		}
		$preserved[ $transient ] = true;
		$previous                = get_site_transient( 'plugin' === $target_type ? 'update_plugins' : 'update_themes' );
		if ( ! is_object( $previous ) || $previous === $transient || ! self::supports_metadata_cache( $previous ) ) {
			return;
		}
		foreach ( array( self::LAST_CHECK_PROPERTY, self::CONDITIONAL_PROPERTY ) as $property ) {
			$prior_map = $previous->$property ?? null;
			if ( ! is_array( $prior_map ) || array() === $prior_map ) {
				continue;
			}
			$current_map = is_array( $transient->$property ?? null ) ? $transient->$property : array();
			$merged      = false;
			foreach ( $prior_map as $identity => $entry ) {
				if ( ! array_key_exists( $identity, $current_map ) ) {
					$current_map[ $identity ] = $entry;
					$merged                   = true;
				}
			}
			if ( $merged ) {
				if ( self::LAST_CHECK_PROPERTY === $property && 64 < count( $current_map ) ) {
					$current_map = array_slice( $current_map, -64, 64, true );
				}
				self::set_transient_property( $transient, $property, $current_map );
			}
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

	private static function is_internal_transient_write(): bool {
		$depth = $GLOBALS[ self::INTERNAL_WRITE_GLOBAL_KEY ] ?? 0;
		return is_int( $depth ) && 0 < $depth;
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
		if ( ! function_exists( 'get_site_transient' ) || ! function_exists( 'set_site_transient' ) ) {
			return;
		}
		$name      = 'plugin' === $target_type ? 'update_plugins' : 'update_themes';
		$transient = get_site_transient( $name );
		if ( ! is_object( $transient ) ) {
			if ( ! $create_if_missing ) {
				return;
			}
			$transient = (object) array(
				'response'  => array(),
				'no_update' => array(),
			);
		} elseif ( isset( $transient->response ) && ! is_array( $transient->response ) ) {
			return;
		}
		if ( self::supports_metadata_cache( $transient ) && self::merge_last_check_entry( $transient, $installed_identity, $entry, true ) ) {
			self::write_site_transient( $name, $transient );
		}
	}

	/** @param array{installed_version:?string,offered_version:?string,failure_code:?string,failure_reason?:?string,candidate_validation_code:?string,checked_at:int} $entry */
	private static function merge_last_check_entry( object $transient, string $installed_identity, array $entry, bool $throttle ): bool {
		$property = self::LAST_CHECK_PROPERTY;
		$map      = is_array( $transient->$property ?? null ) ? $transient->$property : array();
		$old      = is_array( $map[ $installed_identity ] ?? null ) ? $map[ $installed_identity ] : array();
		if (
			$throttle
			&& ( $old['installed_version'] ?? null ) === $entry['installed_version']
			&& ( $old['offered_version'] ?? null ) === $entry['offered_version']
			&& ( $old['failure_code'] ?? null ) === $entry['failure_code']
			&& ( $old['failure_reason'] ?? null ) === ( $entry['failure_reason'] ?? null )
			&& ( $old['candidate_validation_code'] ?? null ) === $entry['candidate_validation_code']
			&& is_int( $old['checked_at'] ?? null )
			&& 300 > abs( $entry['checked_at'] - $old['checked_at'] )
		) {
			return false;
		}
		$map[ $installed_identity ] = $entry;
		if ( 64 < count( $map ) ) {
			$map = array_slice( $map, -64, 64, true );
		}
		self::set_transient_property( $transient, $property, $map );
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
