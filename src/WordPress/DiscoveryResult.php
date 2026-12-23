<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;

/**
 * Immutable outcome of one release-discovery or offer-resolution pass.
 *
 * @internal
 * @phpstan-import-type RejectedCandidate from NativePackageUpdater
 * @phpstan-import-type CheckFault from NativePackageUpdater
 */
final readonly class DiscoveryResult {

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	public function __construct(
		public ?IdentityDescriptor $descriptor = null,
		public string $reason = 'unexpected_failure',
		public ?string $token = null,
		public ?string $check_id = null,
		public bool $search_exhausted = false,
		public bool $evict_cached = false,
		public ?array $newest_rejection = null,
		public ?array $check_fault = null,
		public ?string $sent_etag = null,
		public ?string $received_etag = null,
		public ?string $sent_offer_fingerprint = null,
	) {}

	/**
	 * @param RejectedCandidate|null $newest_rejection
	 * @param CheckFault|null        $check_fault
	 */
	public function with(
		?IdentityDescriptor $descriptor = null,
		?string $reason = null,
		?string $token = null,
		?bool $evict_cached = null,
		?array $newest_rejection = null,
		?array $check_fault = null,
		bool $clear_fault = false,
		bool $clear_rejection = false,
	): self {
		return new self(
			descriptor: $descriptor,
			reason: $reason ?? $this->reason,
			token: $token,
			check_id: $this->check_id,
			search_exhausted: $this->search_exhausted,
			evict_cached: $evict_cached ?? $this->evict_cached,
			newest_rejection: $clear_rejection ? null : ( $newest_rejection ?? $this->newest_rejection ),
			check_fault: $clear_fault ? null : ( $check_fault ?? $this->check_fault ),
			sent_etag: $this->sent_etag,
			received_etag: $this->received_etag,
			sent_offer_fingerprint: $this->sent_offer_fingerprint,
		);
	}
}
