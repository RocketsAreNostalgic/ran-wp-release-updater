<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;

/** Immutable, path-free proof of one prospective release package. */
final readonly class ProspectiveReleaseInspection {

	private const ASSURANCE_FACT_KEYS = array(
		'exact_artifact_identity',
		'exact_commit_identity',
		'exact_reacquisition_supported',
		'exact_release_identity',
		'provenance_verified',
		'publication_immutable',
		'repository_identity_stable',
		'trusted_digest_source',
	);
	private const FACT_KEYS           = array(
		'artifact_filename',
		'artifact_identity',
		'artifact_sha256',
		'artifact_size',
		'assurance_facts',
		'canonical_update_uri',
		'channel',
		'commit_identity',
		'main_file',
		'maximum_artifact_bytes',
		'package_root',
		'php_runtime_version',
		'provider_code',
		'release_identity',
		'repository_identity',
		'repository_locator',
		'tag',
		'target_type',
		'version',
		'wordpress_runtime_version',
	);
	private const KEYS                = array(
		'artifact_filename',
		'artifact_identity',
		'artifact_sha256',
		'artifact_size',
		'assurance_facts',
		'canonical_update_uri',
		'channel',
		'commit_identity',
		'main_file',
		'maximum_artifact_bytes',
		'package_root',
		'php_runtime_version',
		'provider_code',
		'release_identity',
		'repository_identity',
		'repository_locator',
		'tag',
		'target_type',
		'version',
		'wordpress_runtime_version',
		'fingerprint',
	);

	/** @param array<string, mixed> $facts */
	private function __construct( private array $facts, private string $fingerprint ) {
	}

	public static function create( mixed $facts ): self {
		if ( ! self::valid_facts( $facts ) ) {
			throw new InvalidArgumentException( 'The prospective release facts are invalid.' );
		}
		$canonical = self::ordered_facts( $facts );
		return new self( $canonical, self::fingerprint_facts( $canonical ) );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		$facts                = $this->facts;
		$facts['fingerprint'] = $this->fingerprint;
		return self::ordered( $facts, self::KEYS );
	}

	public function fingerprint_value(): string {
		return $this->fingerprint;
	}

	private static function valid_facts( mixed $value ): bool {
		if ( ! self::exact_keys( $value, self::FACT_KEYS ) || ! self::valid_assurance_facts( $value['assurance_facts'] ) ) {
			return false;
		}
		$assurance        = $value['assurance_facts'];
		$valid_commit     = $assurance['exact_commit_identity']
			? IdentityDescriptor::is_bounded_opaque_identity( $value['commit_identity'] )
			: ( null === $value['commit_identity'] || IdentityDescriptor::is_bounded_opaque_identity( $value['commit_identity'] ) );
		$valid_immutables = $assurance['trusted_digest_source']
			|| ( false === $assurance['publication_immutable'] && false === $assurance['provenance_verified'] );
		$type             = $value['target_type'];
		$root             = $value['package_root'];
		$main             = $value['main_file'];
		return ( 'plugin' === $type || 'theme' === $type )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['repository_locator'], 512 )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['repository_identity'] )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['release_identity'] )
			&& IdentityDescriptor::is_exact_tag( $value['tag'] )
			&& $valid_commit
			&& $valid_immutables
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['artifact_identity'] )
			&& is_string( $value['artifact_filename'] )
			&& 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di', $value['artifact_filename'] )
			&& is_int( $value['artifact_size'] )
			&& $value['artifact_size'] >= 1
			&& is_int( $value['maximum_artifact_bytes'] )
			&& $value['maximum_artifact_bytes'] >= $value['artifact_size']
			&& 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value['provider_code'] )
			&& is_string( $value['artifact_sha256'] )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value['artifact_sha256'] )
			&& is_string( $value['canonical_update_uri'] )
			&& CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) === $value['canonical_update_uri']
			&& ( 'stable' === $value['channel'] || 'prerelease' === $value['channel'] )
			&& is_string( $value['version'] )
			&& null !== ReleaseVersion::normalize( $value['version'] )
			&& is_string( $value['php_runtime_version'] )
			&& null !== ReleaseVersion::normalize_php_version( $value['php_runtime_version'] )
			&& is_string( $value['wordpress_runtime_version'] )
			&& null !== ReleaseVersion::normalize_header( $value['wordpress_runtime_version'] )
			&& is_string( $root )
			&& PackageDirectory::is_valid_name( $root )
			&& is_string( $main )
			&& self::valid_main_file( $type, $main );
	}

	private static function valid_main_file( string $type, string $main ): bool {
		if ( 'theme' === $type ) {
			return 'style.css' === $main;
		}
		return str_ends_with( $main, '.php' ) && strlen( $main ) <= 104 && ! str_contains( $main, '/' ) && PluginFileIdentifier::is_valid( $main );
	}

	private static function valid_assurance_facts( mixed $value ): bool {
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
	 * @param array<string, mixed> $facts
	 * @return array<string, mixed>
	 */
	private static function ordered_facts( array $facts ): array {
		$ordered                    = self::ordered( $facts, self::FACT_KEYS );
		$ordered['assurance_facts'] = self::ordered( $facts['assurance_facts'], self::ASSURANCE_FACT_KEYS );
		return $ordered;
	}

	/** @param array<string, mixed> $facts */
	private static function fingerprint_facts( array $facts ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		return 'v2:' . hash( 'sha256', json_encode( $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * @param array<string, mixed> $value
	 * @param list<string> $keys
	 * @return array<string, mixed>
	 */
	private static function ordered( array $value, array $keys ): array {
		$ordered = array();
		foreach ( $keys as $key ) {
			$ordered[ $key ] = $value[ $key ];
		}
		return $ordered;
	}

	/** @param list<string> $keys */
	private static function exact_keys( mixed $value, array $keys ): bool {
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
}
