<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;

final readonly class IdentityDescriptor {

	/** @internal Shared ordered assurance-fact key catalog. */
	public const ASSURANCE_FACT_KEYS = array(
		'exact_artifact_identity',
		'exact_commit_identity',
		'exact_reacquisition_supported',
		'exact_release_identity',
		'provenance_verified',
		'publication_immutable',
		'repository_identity_stable',
		'trusted_digest_source',
	);
	private const FACT_KEYS          = array(
		'artifact_filename',
		'artifact_identity',
		'artifact_sha256',
		'artifact_size',
		'assurance_facts',
		'canonical_update_uri',
		'channel',
		'commit_identity',
		'installed_package_identity',
		'prerelease',
		'provider_code',
		'release_identity',
		'repository_identity',
		'repository_locator',
		'tag',
		'target_type',
		'version',
	);
	private const DESCRIPTOR_KEYS    = array(
		'artifact_filename',
		'artifact_identity',
		'artifact_sha256',
		'artifact_size',
		'assurance_facts',
		'canonical_update_uri',
		'channel',
		'commit_identity',
		'fingerprint',
		'installed_package_identity',
		'prerelease',
		'provider_code',
		'release_identity',
		'repository_identity',
		'repository_locator',
		'tag',
		'target_type',
		'version',
	);

	/** @param array<string, mixed> $facts */
	private function __construct( private array $facts, private string $descriptor_fingerprint ) {
	}

	public static function create( mixed $facts ): self {
		if ( ! self::valid_facts( $facts ) ) {
			throw new InvalidArgumentException( 'The identity descriptor facts are invalid.' );
		}
		$canonical = self::canonical_facts( $facts );
		return new self( $canonical, self::fingerprint_facts( $canonical ) );
	}

	public static function rehydrate( mixed $value ): self {
		if ( ! self::exact_keys( $value, self::DESCRIPTOR_KEYS ) || ! self::valid_fact_values( $value ) || ! is_string( $value['fingerprint'] ) ) {
			throw new InvalidArgumentException( 'The identity descriptor is invalid.' );
		}
		$canonical   = self::canonical_facts( $value );
		$fingerprint = self::fingerprint_facts( $canonical );
		if ( ! hash_equals( $fingerprint, $value['fingerprint'] ) ) {
			throw new InvalidArgumentException( 'The identity descriptor fingerprint is invalid.' );
		}
		return new self( $canonical, $fingerprint );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return array_merge( self::canonical_facts( $this->facts ), array( 'fingerprint' => $this->descriptor_fingerprint ) );
	}

	public function fingerprint_value(): string {
		return $this->descriptor_fingerprint;
	}
	public function release_identity(): string {
		return $this->facts['release_identity'];
	}

	public static function is_bounded_opaque_identity( mixed $value, int $maximum_bytes = 191 ): bool {
		return is_string( $value ) && $maximum_bytes >= 1 && '' !== $value && strlen( $value ) <= $maximum_bytes
			&& 1 === preg_match( '//u', $value ) && 1 !== preg_match( '/[\p{Cc}\p{Cf}\p{Z}\p{White_Space}]/u', $value );
	}

	public static function is_provider_code( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value );
	}
	public static function is_exact_tag( mixed $value ): bool {
		return self::is_bounded_opaque_identity( $value );
	}

	/** @internal Validates a plugin or theme header filename against target-type bounds. */
	public static function is_valid_main_file( string $type, string $main ): bool {
		if ( 'theme' === $type ) {
			return 'style.css' === $main;
		}
		return 'plugin' === $type && str_ends_with( $main, '.php' ) && strlen( $main ) <= 104 && ! str_contains( $main, '/' ) && PluginFileIdentifier::is_valid( $main );
	}

	private static function valid_facts( mixed $value ): bool {
		return self::exact_keys( $value, self::FACT_KEYS ) && self::valid_fact_values( $value );
	}

	/** @param array<string, mixed> $value */
	private static function valid_fact_values( array $value ): bool {
		if ( ! self::valid_assurance_facts( $value['assurance_facts'] ) ) {
			return false;
		}
		$assurance        = $value['assurance_facts'];
		$valid_commit     = $assurance['exact_commit_identity']
			? self::is_bounded_opaque_identity( $value['commit_identity'] )
			: ( null === $value['commit_identity'] || self::is_bounded_opaque_identity( $value['commit_identity'] ) );
		$valid_sha256     = $assurance['trusted_digest_source']
			? self::is_sha256( $value['artifact_sha256'] )
			: null === $value['artifact_sha256'];
		$valid_size       = null === $value['artifact_size'] || ( is_int( $value['artifact_size'] ) && $value['artifact_size'] >= 1 );
		$valid_immutables = $assurance['trusted_digest_source']
			|| ( false === $assurance['publication_immutable'] && false === $assurance['provenance_verified'] );

		return ( 'plugin' === $value['target_type'] || 'theme' === $value['target_type'] )
			&& self::is_bounded_opaque_identity( $value['installed_package_identity'], 255 ) && self::is_provider_code( $value['provider_code'] )
			&& self::is_bounded_opaque_identity( $value['repository_identity'] ) && self::is_bounded_opaque_identity( $value['repository_locator'], 512 )
			&& self::is_bounded_opaque_identity( $value['release_identity'] ) && self::is_exact_tag( $value['tag'] ) && $valid_commit
			&& self::is_bounded_opaque_identity( $value['artifact_identity'] ) && is_string( $value['canonical_update_uri'] )
			&& CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) === $value['canonical_update_uri'] && is_bool( $value['prerelease'] )
			&& $valid_immutables && ( 'stable' === $value['channel'] || 'prerelease' === $value['channel'] )
			&& ( 'stable' !== $value['channel'] || ! $value['prerelease'] ) && is_string( $value['version'] ) && null !== ReleaseVersion::normalize( $value['version'] )
			&& is_string( $value['artifact_filename'] ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di', $value['artifact_filename'] )
			&& $valid_size && $valid_sha256;
	}

	/** @internal Validates the closed boolean assurance-fact map. */
	public static function valid_assurance_facts( mixed $value ): bool {
		if ( ! self::exact_keys( $value, self::ASSURANCE_FACT_KEYS ) ) {
			return false;
		}
		foreach ( self::ASSURANCE_FACT_KEYS as $key ) {
			if ( ! is_bool( $value[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	private static function canonical_facts( array $facts ): array {
		$canonical                    = self::ordered( $facts, self::FACT_KEYS );
		$canonical['assurance_facts'] = self::ordered( $facts['assurance_facts'], self::ASSURANCE_FACT_KEYS );
		return $canonical;
	}

	/**
	 * @internal Shared deterministic key-ordering helper.
	 * @param array<string, mixed> $value
	 * @param list<string>         $keys
	 * @return array<string, mixed>
	 */
	public static function ordered( array $value, array $keys ): array {
		$ordered = array();
		foreach ( $keys as $key ) {
			$ordered[ $key ] = $value[ $key ];
		}
		return $ordered;
	}

	/** @param array<string, mixed> $facts */
	private static function fingerprint_facts( array $facts ): string {
		return 'v1:' . hash( 'sha256', self::canonical_json( $facts ) );
	}
	/**
	 * @internal Encodes canonical JSON without WordPress filters.
	 * @param array<string,mixed> $value
	 */
	public static function canonical_json( array $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical JSON without WordPress filters.
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @internal Shared strict exact-key array validator.
	 * @param list<string> $keys
	 */
	public static function exact_keys( mixed $value, array $keys ): bool {
		if ( ! is_array( $value ) || count( $value ) !== count( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/** @internal Validates a canonical lowercase 64-hex SHA-256 digest. */
	public static function is_sha256( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value );
	}
}
