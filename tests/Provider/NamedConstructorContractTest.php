<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

final class NamedConstructorContractTest extends TestCase {

	public function test_bounded_request_named_guard_refuses_transport(): void {
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Named guard refused transport.' );
		ReleaseDownloadTransport::request_bounded(
			url: 'https://api.github.com/repos/example/example',
			headers: array(),
			limit: 1024,
			assert_live: static function (): void {
				throw new \RuntimeException( 'Named guard refused transport.' );
			}
		);
	}

	public function test_release_named_facts_and_exception_cause_are_preserved(): void {
		$cause   = new \RuntimeException( 'Private provider detail.' );
		$failure = new ReleaseFailure( release_code: 'rate_limited', retry_after: 42, cleanup_status: 'complete', previous: $cause );
		self::assertSame( 'rate_limited', $failure->release_code );
		self::assertSame( 42, $failure->retry_after );
		self::assertSame( 'complete', $failure->cleanup_status );
		self::assertSame( $cause, $failure->getPrevious() );
		self::assertSame( 'Release operation failed.', $failure->getMessage() );
	}
}
