<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;

/** @internal Closed provider/source failure facts; never expose exception messages. */
final class ReleaseFailure extends \RuntimeException {

	private const CODES = array( 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'runtime_unavailable', 'provider_unavailable', 'filesystem_unsupported', 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'rate_limited', 'release_unavailable', 'package_incompatible', 'release_changed', 'operation_failed', 'cleanup_failed' );
	/** @var list<array{reason:string,detail:?string}> */
	public readonly array $rejections;
	public readonly ?string $rejection_reason;
	public readonly ?string $rejection_detail;

	/**
	 * @param list<array{reason:string,detail?:?string}> $rejections
	 */
	public function __construct(
		public readonly string $release_code,
		public readonly ?int $retry_after = null,
		public readonly string $cleanup_status = 'not_applicable',
		?\Throwable $previous = null,
		?string $rejection_reason = null,
		?string $rejection_detail = null,
		array $rejections = array()
	) {
		if ( 'package_incompatible' === $release_code ) {
			if ( array() === $rejections && null !== $rejection_reason ) {
				$rejections = array(
					array(
						'reason' => $rejection_reason,
						'detail' => $rejection_detail,
					),
				);
			}
			$this->rejections = ReleaseRejection::normalize_list( $rejections );
		} else {
			$this->rejections = array();
		}
		$this->rejection_reason = $this->rejections[0]['reason'] ?? null;
		$this->rejection_detail = $this->rejections[0]['detail'] ?? null;
		parent::__construct( 'Release operation failed.', 0, $previous );
	}

	/** A `package_incompatible` failure that names its closed reason. */
	public static function rejected( string $reason, ?string $detail = null ): self {
		return new self( 'package_incompatible', null, 'not_applicable', null, $reason, $detail );
	}

	/**
	 * A `package_incompatible` failure carrying every independent closed rejection in check order.
	 *
	 * @param list<array{reason:string,detail?:?string}> $rejections
	 */
	public static function rejected_all( array $rejections ): self {
		return new self( 'package_incompatible', null, 'not_applicable', null, null, null, $rejections );
	}

	public static function valid_code( string $code ): bool {
		return in_array( $code, self::CODES, true );
	}
}
