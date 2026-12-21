<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility;

final class AutomaticEligibilityTest extends TestCase {

	/** @return array<string,array{?bool,?bool,bool,string}> */
	public static function truth_table_provider(): array {
		return array(
			'immutable and attested'      => array( true, true, true, 'eligible' ),
			'immutable, not attested'     => array( true, false, true, 'eligible' ),
			'immutable, attestation null' => array( true, null, false, 'unknown' ),
			'mutable and attested'        => array( false, true, false, 'not_immutable' ),
			'mutable, not attested'       => array( false, false, false, 'not_immutable' ),
			'mutable, attestation null'   => array( false, null, false, 'not_immutable' ),
			'immutability null, attested' => array( null, true, false, 'unknown' ),
			'immutability null, not'      => array( null, false, false, 'unknown' ),
			'both null'                   => array( null, null, false, 'unknown' ),
		);
	}

	#[DataProvider( 'truth_table_provider' )]
	public function test_every_fact_combination_has_one_exact_outcome( ?bool $publication_immutable, ?bool $provenance_verified, bool $eligible, string $reason ): void {
		self::assertSame(
			array(
				'eligible' => $eligible,
				'reason'   => $reason,
			),
			AutomaticEligibility::evaluate( $publication_immutable, $provenance_verified )
		);
	}

	public function test_the_truth_table_covers_all_nine_cells_and_only_immutable_known_cells_are_eligible(): void {
		$cells    = array();
		$eligible = 0;
		foreach ( self::truth_table_provider() as $row ) {
			$cells[] = self::label( $row[0] ) . '/' . self::label( $row[1] );
			if ( $row[2] ) {
				++$eligible;
			}
		}
		self::assertCount( 9, array_unique( $cells ) );
		self::assertSame( 2, $eligible );
	}

	private static function label( ?bool $fact ): string {
		if ( null === $fact ) {
			return 'null';
		}
		return $fact ? 'true' : 'false';
	}
}
