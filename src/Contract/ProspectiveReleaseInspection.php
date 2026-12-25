<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Dependency\PluginFileIdentifier;

/** Immutable, path-free proof of one prospective release package. */
final readonly class ProspectiveReleaseInspection {

	private const FACT_KEYS = array(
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

	/** @param array<string, mixed> $facts */
	private function __construct( private array $facts, private string $fingerprint ) {}

	public static function create( mixed $facts ): self {
		if ( ! self::valid_facts( $facts ) ) {
			throw new InvalidArgumentException( 'The prospective release facts are invalid.' );
		}
		$canonical = self::ordered_facts( $facts );
		return new self( $canonical, 'v2:' . hash( 'sha256', IdentityDescriptor::canonical_json( $canonical ) ) );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return $this->facts + array( 'fingerprint' => $this->fingerprint );
	}

	public function fingerprint_value(): string {
		return $this->fingerprint;
	}

	private static function valid_facts( mixed $value ): bool {
		if ( ! IdentityDescriptor::exact_keys( $value, self::FACT_KEYS ) || ! IdentityDescriptor::valid_assurance_facts( $value['assurance_facts'] ) ) {
			return false;
		}
		$assurance = $value['assurance_facts'];
		$type      = $value['target_type'];
		$root      = $value['package_root'];
		$main      = $value['main_file'];
		return ( 'plugin' === $type || 'theme' === $type )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['repository_locator'], 512 )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['repository_identity'] )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['release_identity'] )
			&& IdentityDescriptor::is_exact_tag( $value['tag'] )
			&& ( $assurance['exact_commit_identity'] ? IdentityDescriptor::is_bounded_opaque_identity( $value['commit_identity'] ) : ( null === $value['commit_identity'] || IdentityDescriptor::is_bounded_opaque_identity( $value['commit_identity'] ) ) )
			&& ( $assurance['trusted_digest_source'] || ( ! $assurance['publication_immutable'] && ! $assurance['provenance_verified'] ) )
			&& IdentityDescriptor::is_bounded_opaque_identity( $value['artifact_identity'] )
			&& is_string( $value['artifact_filename'] ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di', $value['artifact_filename'] )
			&& is_int( $value['artifact_size'] ) && 1 <= $value['artifact_size']
			&& is_int( $value['maximum_artifact_bytes'] ) && $value['maximum_artifact_bytes'] >= $value['artifact_size']
			&& IdentityDescriptor::is_provider_code( $value['provider_code'] )
			&& IdentityDescriptor::is_sha256( $value['artifact_sha256'] )
			&& is_string( $value['canonical_update_uri'] ) && CanonicalUpdateUri::canonicalize( $value['canonical_update_uri'] ) === $value['canonical_update_uri']
			&& ( 'stable' === $value['channel'] || 'prerelease' === $value['channel'] )
			&& is_string( $value['version'] ) && null !== ReleaseVersion::normalize( $value['version'] )
			&& is_string( $value['php_runtime_version'] ) && null !== ReleaseVersion::normalize_php_version( $value['php_runtime_version'] )
			&& is_string( $value['wordpress_runtime_version'] ) && null !== ReleaseVersion::normalize_header( $value['wordpress_runtime_version'] )
			&& is_string( $root ) && PackageDirectory::is_valid_name( $root )
			&& is_string( $main ) && self::valid_main_file( $type, $main );
	}

	/** Validates the untrusted ZIP-derived main file name against target-type bounds. */
	private static function valid_main_file( string $type, string $main ): bool {
		if ( 'theme' === $type ) {
			return 'style.css' === $main;
		}
		return str_ends_with( $main, '.php' ) && strlen( $main ) <= 104 && ! str_contains( $main, '/' ) && PluginFileIdentifier::is_valid( $main );
	}

	/**
	 * @param array<string, mixed> $facts
	 * @return array<string, mixed>
	 */
	private static function ordered_facts( array $facts ): array {
		$ordered                    = IdentityDescriptor::ordered( $facts, self::FACT_KEYS );
		$ordered['assurance_facts'] = IdentityDescriptor::ordered( $facts['assurance_facts'], IdentityDescriptor::ASSURANCE_FACT_KEYS );
		return $ordered;
	}
}
