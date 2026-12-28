<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Dependency\FailureText;

/** @internal Closed provider/source failure facts; never expose exception messages. */
final class ReleaseFailure extends \RuntimeException {

	private const CODES        = array( 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'filesystem_unsupported', 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'rate_limited', 'plan_feature_unavailable', 'release_unavailable', 'package_incompatible', 'release_changed', 'operation_failed', 'cleanup_failed' );
	public const FAULT_REASONS = array( 'http_timeout', 'dns_failed', 'tls_failed', 'blocked_by_site', 'transport_other', 'redirect_blocked', 'signed_url_expired', 'http_401', 'http_403', 'http_404', 'http_422', 'http_5xx', 'rate_limited', 'rate_limited_secondary', 'plan_feature_unavailable', 'repository_identity_changed', 'response_invalid', 'response_too_large', 'credential_missing', 'credential_resolver_failed', 'credential_format_invalid', 'runtime_unavailable', 'operation_failed', 'search_exhausted', 'not_modified', 'temp_unwritable' );
	/** @var list<array{reason:string,detail:?string}> */
	public readonly array $rejections;
	public readonly ?string $rejection_reason;
	public readonly ?string $rejection_detail;
	/** @var array{reason:string,detail:?string,http_status:?int,retry_after:?int,reset_at:?int,remaining:?int,credential_present:?bool}|null */
	public readonly ?array $fault;

	/**
	 * @param array<array-key,mixed>   $rejections
	 * @param array<string,mixed>|null $fault
	 */
	public function __construct(
		public readonly string $release_code,
		public readonly ?int $retry_after = null,
		public readonly string $cleanup_status = 'not_applicable',
		?\Throwable $previous = null,
		?string $rejection_reason = null,
		?string $rejection_detail = null,
		array $rejections = array(),
		?array $fault = null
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
		$this->fault            = self::normalize_fault( $fault, $release_code, $retry_after );
		parent::__construct( 'Release operation failed.', 0, $previous );
	}

	/** A `package_incompatible` failure that names its closed reason. */
	public static function rejected( string $reason, ?string $detail = null ): self {
		return new self( 'package_incompatible', null, 'not_applicable', null, $reason, $detail );
	}

	/**
	 * A `package_incompatible` failure carrying every independent closed rejection in check order.
	 *
	 * @param array<array-key,mixed> $rejections
	 */
	public static function rejected_all( array $rejections ): self {
		return new self( 'package_incompatible', null, 'not_applicable', null, null, null, $rejections );
	}

	public static function valid_code( string $code ): bool {
		return in_array( $code, self::CODES, true );
	}

	public static function valid_fault_reason( string $reason ): bool {
		return in_array( $reason, self::FAULT_REASONS, true );
	}

	/**
	 * Screens and normalizes optional structured fault facts; unsafe detail text is dropped whole.
	 *
	 * @param array<string,mixed>|null $fault
	 * @return ($fault is null ? null : array{reason:string,detail:?string,http_status:?int,retry_after:?int,reset_at:?int,remaining:?int,credential_present:?bool})
	 */
	public static function normalize_fault( ?array $fault, string $release_code, ?int $retry_after = null ): ?array {
		if ( null === $fault ) {
			return null;
		}
		$raw_reason = $fault['reason'] ?? null;
		$reason     = is_string( $raw_reason ) && self::valid_fault_reason( $raw_reason )
			? $raw_reason
			: ( self::valid_fault_reason( $release_code ) ? $release_code : 'operation_failed' );
		$raw_detail = $fault['detail'] ?? null;
		$detail     = is_string( $raw_detail ) ? FailureText::strict( $raw_detail, ReleaseRejection::MAX_DETAIL ) : null;
		$status     = $fault['http_status'] ?? null;
		$retry      = array_key_exists( 'retry_after', $fault ) ? $fault['retry_after'] : $retry_after;
		$reset_at   = $fault['reset_at'] ?? null;
		$remaining  = $fault['remaining'] ?? null;
		$credential = $fault['credential_present'] ?? null;
		return array(
			'reason'             => $reason,
			'detail'             => $detail,
			'http_status'        => is_int( $status ) && $status >= 100 && $status <= 599 ? $status : null,
			'retry_after'        => is_int( $retry ) && $retry >= 1 && $retry <= 86400 ? $retry : null,
			'reset_at'           => is_int( $reset_at ) && $reset_at >= 0 ? $reset_at : null,
			'remaining'          => is_int( $remaining ) && $remaining >= 0 ? $remaining : null,
			'credential_present' => is_bool( $credential ) ? $credential : null,
		);
	}
}
