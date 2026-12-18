<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Documentation;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ReleaseSourceContractDocumentationTest extends TestCase {

	public function test_release_source_optional_argument_defaults_match_the_public_bootstrap(): void {
		$registrar  = require dirname( __DIR__, 2 ) . '/bootstrap.php';
		$parameters = ( new ReflectionMethod( $registrar, 'releases' ) )->getParameters();

		self::assertSame( 'channel', $parameters[4]->getName() );
		self::assertSame( 'stable', $parameters[4]->getDefaultValue() );
		self::assertSame( 'credentials', $parameters[5]->getName() );
		self::assertNull( $parameters[5]->getDefaultValue() );
		self::assertSame( 'maximum_artifact_bytes', $parameters[6]->getName() );
		self::assertSame( 52_428_800, $parameters[6]->getDefaultValue() );
	}
}
