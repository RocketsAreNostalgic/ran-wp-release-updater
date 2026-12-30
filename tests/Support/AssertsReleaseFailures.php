<?php

/**
 * One-way assertion helper for structured ReleaseFailure expectations in provider tests.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Support;

use PHPUnit\Framework\Assert;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

/**
 * Asserts that a callable throws a ReleaseFailure matching expected fields and returns it.
 */
trait AssertsReleaseFailures {

	/**
	 * Assert that an operation throws a ReleaseFailure matching the expected code and optional metadata.
	 *
	 * @param callable():mixed $operation
	 */
	protected static function assert_release_failure(
		callable $operation,
		string $expected_code,
		?string $expected_cleanup = null,
		?string $expected_fault_reason = null,
		string $message = ''
	): ReleaseFailure {
		try {
			$operation();
		} catch ( ReleaseFailure $failure ) {
			Assert::assertSame( $expected_code, $failure->release_code, $message );
			if ( null !== $expected_cleanup ) {
				Assert::assertSame( $expected_cleanup, $failure->cleanup_status, $message );
			}
			if ( null !== $expected_fault_reason ) {
				Assert::assertSame( $expected_fault_reason, $failure->fault['reason'] ?? null, $message );
			}
			return $failure;
		}
		Assert::fail( ( '' !== $message ? $message . ': ' : '' ) . 'Expected ReleaseFailure (' . $expected_code . ').' );
	}
}
