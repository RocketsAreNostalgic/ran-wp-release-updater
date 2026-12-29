<?php
/**
 * PackageDirectory boundary tests for the synced updater-support copy.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Dependency;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Dependency\PackageDirectory;

final class PackageDirectoryDependencyTest extends TestCase {

	public function test_published_folder_rule_preserves_case_and_its_length_boundary(): void {
		foreach ( array( 100, 101, 191 ) as $length ) {
			self::assertTrue( PackageDirectory::is_valid_name( str_repeat( 'A', $length ) ) );
		}
		self::assertFalse( PackageDirectory::is_valid_name( str_repeat( 'A', 192 ) ) );
		self::assertFalse( PackageDirectory::is_valid_name( '../Other' ) );
		self::assertSame( 'MiXeD', PackageDirectory::installed_slug( 'plugin', 'MiXeD/main.php' ) );
		self::assertSame( 'MiXeD', PackageDirectory::installation_slug( 'other', 'src/MiXeD' ) );
		self::assertSame( 'mixed', PackageDirectory::deployment_slug( 'other', 'src/MiXeD' ) );
	}
}
