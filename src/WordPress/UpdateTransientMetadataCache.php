<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;

/**
 * Stateless WordPress update-transient metadata-cache projection, pruning, and opaque package-token codec.
 *
 * @internal
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 */
final class UpdateTransientMetadataCache {

	public const CACHE_PROPERTY        = 'ran_wp_release_updater_metadata_offers';
	public const LEGACY_TOKEN_PREFIX   = 'ran-wp-release-updater:v1:';
	public const METADATA_TOKEN_PREFIX = 'ran-wp-release-updater:metadata:v1:';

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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
			$json = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		} catch ( \JsonException ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe base64 represents the bounded opaque operation token or its fixture; it does not encode executable code.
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
			if ( ! is_array( $value ) || 3 !== count( $value ) || ! array_key_exists( 'binding_hash', $value ) || ! array_key_exists( 'descriptor', $value ) || ! array_key_exists( 'schema', $value ) || 1 !== $value['schema'] ) {
				return null;
			}
			if ( ! is_string( $value['binding_hash'] ) || ! hash_equals( $binding_hash, $value['binding_hash'] ) ) {
				return null;
			}
			$descriptor = IdentityDescriptor::rehydrate( $value['descriptor'] );
			NativePackageUpdater::assert_descriptor_binding( $descriptor, $target_binding );
			return $descriptor;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Checks whether a transient or cached offer object can be cloned safely without throwing Error. */
	public static function is_cloneable_object( object $value ): bool {
		return $value instanceof \stdClass || ( new \ReflectionObject( $value ) )->isCloneable();
	}

	/** Writes a WordPress update-transient property on stdClass or custom magic/dynamic transient objects. */
	public static function set_transient_property( object $transient, string $property, mixed $value ): void {
		$transient->$property = $value;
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

	/** Returns the cached response entry for the installed identity when present on the transient. */
	public static function cached_entry( mixed $transient, string $installed_identity ): mixed {
		return is_object( $transient ) && is_array( $transient->response ?? null ) ? ( $transient->response[ $installed_identity ] ?? null ) : null;
	}

	/** Extracts the package token field from either a plugin object entry or a theme array entry. */
	public static function entry_package( mixed $entry ): mixed {
		return is_object( $entry ) ? ( $entry->package ?? null ) : ( is_array( $entry ) ? ( $entry['package'] ?? null ) : null );
	}

	/** Removes this target's stored metadata advisory from the transient when present. */
	public static function forget( object $transient, string $installed_identity ): void {
		$property = self::CACHE_PROPERTY;
		if ( self::supports_metadata_cache( $transient ) && is_array( $transient->$property ?? null ) ) {
			$advisories = $transient->$property;
			unset( $advisories[ $installed_identity ] );
			self::set_transient_property( $transient, self::CACHE_PROPERTY, $advisories );
		}
	}

	/**
	 * Drops an unprojected metadata advisory when it is no longer valid for this target.
	 *
	 * @param callable(mixed):(?array{offer:object|array<string,mixed>,checked:string}) $validate_offer
	 */
	public static function prune_stale( object $transient, string $installed_identity, callable $validate_offer ): void {
		if (
			self::supports_metadata_cache( $transient )
			&& is_array( $transient->{self::CACHE_PROPERTY} ?? null )
			&& array_key_exists( $installed_identity, $transient->{self::CACHE_PROPERTY} )
			&& null === $validate_offer( $transient->{self::CACHE_PROPERTY}[ $installed_identity ] )
		) {
			self::forget( $transient, $installed_identity );
		}
	}

	/**
	 * Stores a validated metadata offer in the sidecar cache property while clearing checked for cold-check parity.
	 *
	 * @param callable():string                     $installed_version
	 * @param callable():bool                       $can_store
	 * @param callable(string):?IdentityDescriptor  $parse_token
	 */
	public static function store(
		object $transient,
		string $installed_identity,
		mixed $entry,
		string $package,
		callable $installed_version,
		callable $can_store,
		callable $parse_token
	): object {
		$checked = is_array( $transient->checked ?? null ) ? ( $transient->checked[ $installed_identity ] ?? null ) : null;
		if ( is_array( $transient->checked ?? null ) ) {
			$checked_map = $transient->checked;
			unset( $checked_map[ $installed_identity ] );
			self::set_transient_property( $transient, 'checked', $checked_map );
		}
		// Cold plugin checks on the WordPress floor can omit checked entirely.
		$checked    = is_string( $checked ) ? $checked : $installed_version();
		$descriptor = $parse_token( $package );
		$property   = self::CACHE_PROPERTY;
		if (
			self::supports_metadata_cache( $transient )
			&& ( ! is_object( $entry ) || self::is_cloneable_object( $entry ) )
			&& '' !== $checked
			&& null !== $descriptor
			&& $can_store()
		) {
			$advisories                        = $transient->$property ?? null;
			$advisories                        = is_array( $advisories ) ? $advisories : array();
			$advisories[ $installed_identity ] = array(
				'offer'   => $entry,
				'checked' => $checked,
			);
			self::set_transient_property( $transient, self::CACHE_PROPERTY, $advisories );
		} else {
			self::forget( $transient, $installed_identity );
		}
		return $transient;
	}

	/**
	 * Projects a valid cached metadata offer onto a cloned view of the update transient without mutating the raw cache.
	 *
	 * @param callable(mixed):(?array{offer:object|array<string,mixed>,checked:string}) $validate_offer
	 */
	public static function project(
		mixed $transient,
		string $installed_identity,
		bool $direct_filesystem,
		callable $validate_offer
	): mixed {
		$property = self::CACHE_PROPERTY;
		if ( ! is_object( $transient ) || ! self::supports_metadata_cache( $transient ) || ! is_array( $transient->$property ?? null ) || ! $direct_filesystem ) {
			return $transient;
		}
		if ( ! self::is_cloneable_object( $transient ) ) {
			return $transient;
		}
		$cached = $validate_offer( $transient->{$property}[ $installed_identity ] ?? null );
		if ( null === $cached ) {
			return $transient;
		}
		$offer = $cached['offer'];
		if ( is_object( $offer ) && ! self::is_cloneable_object( $offer ) ) {
			return $transient;
		}
		// Leave the raw cache untouched. A later save can repack this view or drop a removed offer.
		$view                               = clone $transient;
		$response                           = is_array( $view->response ?? null ) ? $view->response : array();
		$checked_map                        = is_array( $view->checked ?? null ) ? $view->checked : array();
		$response[ $installed_identity ]    = is_object( $offer ) ? clone $offer : $offer;
		$checked_map[ $installed_identity ] = $cached['checked'];
		self::set_transient_property( $view, 'response', $response );
		self::set_transient_property( $view, 'checked', $checked_map );
		$advisories = is_array( $view->$property ?? null ) ? $view->$property : array();
		unset( $advisories[ $installed_identity ] );
		if ( array() === $advisories ) {
			unset( $view->$property );
		} else {
			self::set_transient_property( $view, self::CACHE_PROPERTY, $advisories );
		}
		return $view;
	}
}
