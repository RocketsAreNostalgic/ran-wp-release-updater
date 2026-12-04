<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Contract;

/** Shared automatic-update rule: only an immutable, attested publication qualifies. */
final class AutomaticEligibility {

	/**
	 * Unknown facts never qualify; a known negative fact names its reason.
	 *
	 * @return array{eligible:bool,reason:'eligible'|'not_immutable'|'not_attested'|'unknown'}
	 */
	public static function evaluate( ?bool $publication_immutable, ?bool $provenance_verified ): array {
		if ( false === $publication_immutable ) {
			return array(
				'eligible' => false,
				'reason'   => 'not_immutable',
			);
		}
		if ( true === $publication_immutable && true === $provenance_verified ) {
			return array(
				'eligible' => true,
				'reason'   => 'eligible',
			);
		}
		if ( true === $publication_immutable && false === $provenance_verified ) {
			return array(
				'eligible' => false,
				'reason'   => 'not_attested',
			);
		}
		return array(
			'eligible' => false,
			'reason'   => 'unknown',
		);
	}
}
