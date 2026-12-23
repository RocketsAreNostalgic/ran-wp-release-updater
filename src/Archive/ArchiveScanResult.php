<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Archive;

/** Immutable result of one bounded ZIP inventory scan. */
final readonly class ArchiveScanResult {

	/** @param list<array{name:string,path:string,directory:bool,size:int,compressed_size:int,index?:int,crc?:int}> $entries */
	private function __construct(
		private ?string $failure_code,
		private ?string $root,
		private array $entries,
		private ?string $failure_reason = null
	) {}

	public static function blocked( string $failure_code, ?string $failure_reason = null ): self {
		return new self( $failure_code, null, array(), $failure_reason );
	}

	/** @param list<array{name:string,path:string,directory:bool,size:int,compressed_size:int,index?:int,crc?:int}> $entries */
	public static function ready( string $root, array $entries ): self {
		return new self( null, $root, $entries );
	}

	public function is_valid(): bool {
		return null === $this->failure_code;
	}

	public function failure_code(): ?string {
		return $this->failure_code;
	}

	/** Returns the granular ArchiveSafety or normalization reason when available. */
	public function failure_reason(): ?string {
		return $this->failure_reason;
	}

	public function root(): ?string {
		return $this->root;
	}

	/** @return list<array{name:string,path:string,directory:bool,size:int,compressed_size:int,index?:int,crc?:int}> */
	public function entries(): array {
		return $this->entries;
	}
}
