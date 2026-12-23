<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;

/**
 * A closed, non-extracting result of package archive inspection.
 *
 * The snapshot is diagnostic projection data, not an authority to install;
 * only PackageIdentityValidator issues a ready result in normal package flow.
 */
final readonly class ValidatedPackage {

	/** @param array<string, scalar> $snapshot */
	private function __construct(
		private string $code,
		private array $snapshot,
		private ?string $reason = null
	) {}

	/**
	 * @internal
	 * @param array{archive_root:string,author?:string,description?:string,header_file:string,metadata_name:string,package_type:string,package_uri?:string,requires_php?:string,requires_wp?:string,descriptor_fingerprint:string,sha256:string,size:int,update_uri:string} $snapshot
	 */
	public static function ready( array $snapshot ): self {
		return new self( 'archive_identity_verified', $snapshot );
	}

	public static function blocked( string $code, ?string $reason = null ): self {
		return new self( $code, array(), $reason );
	}

	public function is_valid(): bool {
		return 'archive_identity_verified' === $this->code;
	}

	public function code(): string {
		return $this->code;
	}

	/** Returns the closed finer archive or ZipArchive failure reason when available. */
	public function reason(): ?string {
		return $this->reason;
	}

	/** @return array<string, scalar> */
	public function to_array(): array {
		return $this->snapshot;
	}

	/**
	 * Extracts the bound archive proof matching $descriptor, or null on any mismatch.
	 *
	 * @internal
	 * @return array{descriptor_fingerprint:string,sha256:string,size:int,update_uri:string}|null
	 */
	public function archive_proof( IdentityDescriptor $descriptor, ?string $observed_sha256 = null, ?int $observed_size = null ): ?array {
		if ( ! $this->is_valid() ) {
			return null;
		}
		$facts         = $descriptor->to_array();
		$fp            = $this->snapshot['descriptor_fingerprint'] ?? null;
		$hash          = $this->snapshot['sha256'] ?? null;
		$size          = $this->snapshot['size'] ?? null;
		$uri           = $this->snapshot['update_uri'] ?? null;
		$expected_hash = $facts['artifact_sha256'] ?? $observed_sha256;
		$expected_size = $facts['artifact_size'] ?? $observed_size;
		if (
			! is_string( $fp ) || ! hash_equals( $fp, $descriptor->fingerprint_value() )
			|| ! is_string( $hash ) || ! is_string( $expected_hash ) || ! hash_equals( $hash, $expected_hash )
			|| ( null !== $observed_sha256 && ! hash_equals( $hash, $observed_sha256 ) )
			|| ! is_int( $size ) || ! is_int( $expected_size ) || $size !== $expected_size
			|| ( null !== $observed_size && $size !== $observed_size )
			|| ! is_string( $uri ) || ! hash_equals( $uri, $facts['canonical_update_uri'] )
		) {
			return null;
		}
		return array(
			'descriptor_fingerprint' => $fp,
			'sha256'                 => $hash,
			'size'                   => $size,
			'update_uri'             => $uri,
		);
	}
}
