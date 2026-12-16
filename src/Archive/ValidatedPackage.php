<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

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
}
