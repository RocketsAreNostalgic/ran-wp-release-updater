<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Archive;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;

final class TemporaryArtifactCustodyTest extends TestCase {

	private string $directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/ran-artifact-custody-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for archive custody and identity fixtures with the specified permissions.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort fixture teardown tolerates paths already removed by the scenario. Set real fixture permission bits for archive custody and permission-boundary checks.
		@chmod( $this->directory, 0700 );
		$fixture_entries = glob( $this->directory . '/*' );
		foreach ( $fixture_entries ? $fixture_entries : array() as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@unlink( $path );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		@rmdir( $this->directory );
	}

	public function test_inspect_checks_continuity_before_and_after_reader(): void {
		$artifact = $this->artifact( 'original' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionCode( 1001 );
		$artifact->inspect(
			function ( string $path ): string {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for archive custody and identity fixtures; WordPress helpers would alter the boundary under test.
				file_put_contents( $path, 'changed' );
				return 'must not escape';
			}
		);
	}

	public function test_inspect_preserves_caller_exception_and_clears_busy_state(): void {
		$artifact = $this->artifact( 'original' );
		$expected = new \DomainException( 'reader failure' );

		try {
			$artifact->inspect(
				static function () use ( $expected ): never {
					throw $expected;
				}
			);
			self::fail( 'Expected reader exception.' );
		} catch ( \DomainException $actual ) {
			self::assertSame( $expected, $actual );
		}

		self::assertSame( 'ok', $artifact->inspect( static fn(): string => 'ok' ) );
	}

	public function test_inspect_and_discard_reject_reentry_while_reader_is_busy(): void {
		$artifact = $this->artifact( 'original' );
		$codes    = $artifact->inspect(
			function () use ( $artifact ): array {
				$codes = array();
				foreach ( array(
					static fn() => $artifact->inspect( static fn(): null => null ),
					static fn() => $artifact->discard(),
				) as $operation ) {
					try {
						$operation();
					} catch ( \RuntimeException $exception ) {
						$codes[] = $exception->getCode();
					}
				}
				return $codes;
			}
		);

		self::assertSame( array( 1003, 1003 ), $codes );
		self::assertTrue( $artifact->discard() );
	}

	public function test_liveness_is_checked_before_and_after_successful_reader(): void {
		$live     = true;
		$artifact = $this->artifact(
			'original',
			function () use ( &$live ): ?string {
				/** @var bool $live Mutated by the reader callback after this closure is created. */
				return $live ? null : 'runtime_revoked';
			}
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionCode( 1002 );
		$artifact->inspect(
			function () use ( &$live ): string {
				$live = false;
				return 'must not escape';
			}
		);
	}

	public function test_discard_remains_available_after_runtime_loss(): void {
		$artifact = $this->artifact( 'original', static fn(): string => 'runtime_revoked' );

		$this->expectExceptionCode( 1002 );
		try {
			$artifact->inspect( static fn(): null => null );
		} finally {
			self::assertTrue( $artifact->discard() );
		}
	}

	public function test_discard_attempt_denies_further_use_and_can_retry_unchanged_file(): void {
		$artifact = $this->artifact( 'original' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
		chmod( $this->directory, 0500 );
		try {
			self::assertFalse( $artifact->discard() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
			chmod( $this->directory, 0700 );
		}

		try {
			$artifact->inspect( static fn(): null => null );
			self::fail( 'A discard attempt must deny later use.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 1001, $exception->getCode() );
		}
		self::assertTrue( $artifact->discard() );
		self::assertTrue( $artifact->discard() );
	}

	public function test_discard_will_not_delete_foreign_replacement(): void {
		$artifact = $this->artifact( 'original' );
		$path     = $this->path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move the real fixture entry to exercise replacement identity; an abstract filesystem would change the scenario.
		self::assertTrue( rename( $path, $path . '.owned' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Replace the original pathname with foreign bytes to prove custody refuses changed identity.
		file_put_contents( $path, 'foreign' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
		chmod( $path, 0600 );

		self::assertFalse( $artifact->discard() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for archive custody and identity fixtures without requiring WordPress filesystem initialization.
		self::assertSame( 'foreign', file_get_contents( $path ) );
	}

	public function test_discard_needs_positive_absence_when_the_parent_becomes_inaccessible(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::markTestSkipped( 'POSIX directory search permission is required.' );
		}
		$artifact = $this->artifact( 'original' );
		$path     = $this->path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Remove every permission from the real parent directory to hide the still-present archive.
		chmod( $this->directory, 0000 );
		clearstatcache();
		if ( file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the fixture directory before skipping on hosts that bypass permissions.
			chmod( $this->directory, 0700 );
			self::markTestSkipped( 'This process bypasses directory permissions.' );
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Install a host handler that ignores @-suppression and converts every warning, as some hosts do.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The host handler fixture rethrows the native warning text as internal failure data, not HTML output.
				throw new \ErrorException( $message, 0, $severity, $file, $line );
			}
		);
		try {
			$hidden = $artifact->discard();
		} finally {
			restore_error_handler();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the real parent directory permissions after the inaccessible-parent scenario.
			chmod( $this->directory, 0700 );
		}
		clearstatcache();
		self::assertFalse( $hidden );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes to prove the hidden archive was kept intact.
		self::assertSame( 'original', file_get_contents( $path ) );
		self::assertTrue( $artifact->discard() );
		self::assertFileDoesNotExist( $path );
	}

	public function test_failed_clone_leaves_original_artifact_usable(): void {
		$artifact = $this->artifact( 'original' );
		try {
			clone $artifact; // @phpstan-ignore expr.resultUnused (Deliberate private-clone denial; the expected Error is the observable result.)
			self::fail( 'Cloning must be denied.' );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The expected artifact denial is followed by assertions that the original remains usable.
		} catch ( \Error ) { // @phpstan-ignore catch.neverThrown (The PHP engine throws Error for this inaccessible private clone; runtime test preserves that contract.)
		}

		self::assertSame( 'ok', $artifact->inspect( static fn(): string => 'ok' ) ); // @phpstan-ignore deadCode.unreachable (The expected private-clone Error is caught above; the original artifact must remain usable.)
		self::assertTrue( $artifact->discard() );
	}

	public function test_serialization_is_denied(): void {
		$this->expectException( \LogicException::class );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Inspect controlled fixture values or prove the artifact explicitly rejects serialization; no external payload is serialized.
		serialize( $this->artifact( 'original' ) );
	}

	public function test_crafted_unserialize_fails_without_damaging_original_artifact(): void {
		$artifact = $this->artifact( 'original' );
		$class    = TemporaryArtifact::class;
		$payload  = sprintf( 'O:%d:"%s":0:{}', strlen( $class ), $class );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Deliberately deserialize a locally constructed payload with an exact class allowlist to prove rejection preserves the original artifact.
			unserialize( $payload, array( 'allowed_classes' => array( $class ) ) );
			self::fail( 'Unserialization must be denied.' );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The expected artifact denial is followed by assertions that the original remains usable.
		} catch ( \LogicException ) {
		}

		self::assertSame( 'ok', $artifact->inspect( static fn(): string => 'ok' ) );
		self::assertTrue( $artifact->discard() );
	}

	public function test_guard_error_constants_match_documented_codes(): void {
		self::assertSame( 1001, TemporaryArtifact::ERROR_UNAVAILABLE );
		self::assertSame( 1002, TemporaryArtifact::ERROR_RUNTIME_UNAVAILABLE );
		self::assertSame( 1003, TemporaryArtifact::ERROR_BUSY );
	}

	public function test_copy_to_writes_verified_bytes_and_preserves_artifact_custody(): void {
		$artifact    = $this->artifact( 'verified-archive-bytes' );
		$destination = $this->directory . '/copied.zip';

		$artifact->copy_to( $destination );

		self::assertFileExists( $destination );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes to verify copy_to() output.
		self::assertSame( 'verified-archive-bytes', file_get_contents( $destination ) );
		self::assertSame( $artifact->sha256(), hash_file( 'sha256', $destination ) );
		self::assertTrue( $artifact->discard() );
		self::assertFileExists( $destination );
	}

	public function test_copy_to_refuses_to_overwrite_existing_file_and_leaves_it_untouched(): void {
		$artifact    = $this->artifact( 'new-bytes' );
		$destination = $this->directory . '/existing.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed an existing destination file to prove xb refuses overwrite without deleting it.
		file_put_contents( $destination, 'keep-me' );

		try {
			$artifact->copy_to( $destination );
			self::fail( 'Expected existing destination to be refused.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Unable to create artifact copy.', $error->getMessage() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify existing file bytes were neither overwritten nor unlinked.
		self::assertSame( 'keep-me', file_get_contents( $destination ) );
		self::assertTrue( $artifact->discard() );
	}

	public function test_copy_to_rejects_invalid_destination_and_reentry(): void {
		$artifact = $this->artifact( 'original' );
		foreach ( array( '', '   ', $this->directory . "/bad\0.zip" ) as $invalid ) {
			try {
				$artifact->copy_to( $invalid );
				self::fail( 'Invalid destination must be rejected.' );
			} catch ( \InvalidArgumentException $error ) {
				self::assertSame( 'The copy destination path is invalid.', $error->getMessage() );
			}
		}

		$destination = $this->directory . '/reentrant.zip';
		$code        = $artifact->inspect(
			static function () use ( $artifact, $destination ): int {
				try {
					$artifact->copy_to( $destination );
					return 0;
				} catch ( \RuntimeException $error ) {
					return $error->getCode();
				}
			}
		);
		self::assertSame( TemporaryArtifact::ERROR_BUSY, $code );
		self::assertFileDoesNotExist( $destination );
		self::assertTrue( $artifact->discard() );
	}

	public function test_copy_to_rolls_back_destination_when_liveness_fails_during_copy(): void {
		$calls       = 0;
		$artifact    = $this->artifact(
			'rollback-bytes',
			static function () use ( &$calls ): ?string {
				++$calls;
				return 1 === $calls ? null : 'runtime_revoked';
			}
		);
		$destination = $this->directory . '/revoked.zip';

		try {
			$artifact->copy_to( $destination );
			self::fail( 'Expected post-copy liveness failure.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( TemporaryArtifact::ERROR_RUNTIME_UNAVAILABLE, $error->getCode() );
		}

		self::assertFileDoesNotExist( $destination );
		self::assertTrue( $artifact->discard() );
	}

	private function artifact( string $contents, ?callable $liveness_guard = null ): TemporaryArtifact {
		$path = $this->path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for archive custody and identity fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $path, $contents );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set real fixture permission bits for archive custody and permission-boundary checks.
		chmod( $path, 0600 );
		$stat = lstat( $path );
		self::assertIsArray( $stat );

		$sha256 = hash_file( 'sha256', $path );
		self::assertIsString( $sha256 );
		return new TemporaryArtifact(
			$path,
			$sha256,
			array(
				'dev'   => (int) $stat['dev'],
				'ino'   => (int) $stat['ino'],
				'mode'  => (int) $stat['mode'],
				'nlink' => (int) $stat['nlink'],
				'uid'   => (int) $stat['uid'],
				'gid'   => (int) $stat['gid'],
				'size'  => (int) $stat['size'],
				'mtime' => (int) $stat['mtime'],
				'ctime' => (int) $stat['ctime'],
			),
			liveness_guard: $liveness_guard
		);
	}

	private function path(): string {
		return $this->directory . '/artifact.zip';
	}
}
