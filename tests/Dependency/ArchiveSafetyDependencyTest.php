<?php
/**
 * Canonical ArchiveSafety fixture corpus checks for the synced updater-support copy.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Dependency;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Dependency\ArchiveSafety;

final class ArchiveSafetyDependencyTest extends TestCase {

	public function test_generated_scoped_dependency_matches_the_canonical_fixture_corpus(): void {
		$fixture = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/archive-safety.php';
		foreach ( $fixture['paths'] as $name => $case ) {
			[$input, $expected] = $case;
			self::assertSame( $expected, ArchiveSafety::normalize_path( $input ), $name );
		}
		foreach ( $fixture['metadata'] as $name => $case ) {
			[$origin, $attributes, $directory, $expected] = $case;
			self::assertSame( $expected, ArchiveSafety::entry_type_reason( $origin, $attributes, $directory ), $name );
		}
		foreach ( $fixture['collisions'] as $name => $case ) {
			[$entries, $expected] = $case;
			self::assertSame( $expected, ArchiveSafety::collision_failure( $entries ), $name );
		}
		foreach ( $fixture['sizes'] as $name => $case ) {
			[$size, $comp_size, $directory, $ratio, $floor, $expected] = $case;
			self::assertSame( $expected, ArchiveSafety::entry_size_failure( $size, $comp_size, $directory, $ratio, $floor ), $name );
		}
	}
}
