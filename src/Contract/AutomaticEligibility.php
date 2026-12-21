<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

/**
 * Shared automatic-update rule: requires an immutable publication with known assurance facts.
 *
 * `provenance_verified` remains an honest, separate attestation fact rather than being inferred
 * from immutability, so providers without cryptographic attestation verification still report false.
 */
final class AutomaticEligibility {

	/**
	 * Unknown facts never qualify; a known negative immutability fact names its reason.
	 *
	 * @return array{eligible:bool,reason:'eligible'|'not_immutable'|'unknown'}
	 */
	public static function evaluate( ?bool $publication_immutable, ?bool $provenance_verified ): array {
		if ( false === $publication_immutable ) {
			return array(
				'eligible' => false,
				'reason'   => 'not_immutable',
			);
		}
		if ( true === $publication_immutable && is_bool( $provenance_verified ) ) {
			return array(
				'eligible' => true,
				'reason'   => 'eligible',
			);
		}
		return array(
			'eligible' => false,
			'reason'   => 'unknown',
		);
	}
}
