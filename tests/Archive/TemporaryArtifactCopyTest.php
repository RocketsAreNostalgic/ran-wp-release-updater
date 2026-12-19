<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Archive;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;

final class TemporaryArtifactCopyTest extends TestCase {

	private string $directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$temp_dir        = realpath( sys_get_temp_dir() );
		$this->directory = ( is_string( $temp_dir ) ? $temp_dir : sys_get_temp_dir() ) . '/ran-artifact-copy-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated copy_to() custody tests.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove_tree( $this->directory );
	}

	public function test_copy_to_writes_verified_bytes_with_private_permissions(): void {
		$artifact    = $this->artifact( 'verified-archive-bytes' );
		$destination = $this->directory . '/copied.zip';

		$artifact->copy_to( $destination );

		self::assertFileExists( $destination );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes to verify copy_to() output.
		self::assertSame( 'verified-archive-bytes', file_get_contents( $destination ) );
		self::assertSame( $artifact->sha256(), hash_file( 'sha256', $destination ) );
		if ( 'Windows' !== PHP_OS_FAMILY ) {
			clearstatcache( true, $destination );
			$perms = fileperms( $destination );
			self::assertIsInt( $perms );
			self::assertSame( 0600, $perms & 0777 );
		}
		self::assertTrue( $artifact->discard() );
		self::assertFileExists( $destination );
	}

	public function test_copy_to_refuses_existing_file_even_under_throwing_error_handler(): void {
		$artifact    = $this->artifact( 'new-bytes' );
		$destination = $this->directory . '/existing.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed an existing destination file to prove overwrite is refused without deleting it.
		file_put_contents( $destination, 'keep-me' );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Simulate a host error handler that converts warnings into exceptions even under @-suppression.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test fixture rethrows warning text as internal failure data.
				throw new \ErrorException( $message, 0, $severity, $file, $line );
			}
		);
		try {
			try {
				$artifact->copy_to( $destination );
				self::fail( 'Expected existing destination to be refused.' );
			} catch ( \RuntimeException $error ) {
				self::assertSame( 'Unable to create artifact copy.', $error->getMessage() );
			}
		} finally {
			restore_error_handler();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify existing file bytes were neither overwritten nor unlinked.
		self::assertSame( 'keep-me', file_get_contents( $destination ) );
		self::assertTrue( $artifact->discard() );
	}

	public function test_copy_to_refuses_dangling_symlink_without_creating_target(): void {
		$artifact = $this->artifact( 'dangling-secret-bytes' );
		$outside  = $this->directory . '/outside';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create separate outside directory to verify dangling symlink target is never created.
		mkdir( $outside, 0700 );
		$target = $outside . '/planted.zip';
		$link   = $this->directory . '/dangling.zip';
		if ( ! symlink( $target, $link ) ) {
			self::markTestSkipped( 'Symlinks are unavailable on this platform.' );
		}

		try {
			$artifact->copy_to( $link );
			self::fail( 'Dangling symlink destination must be refused.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'Unable to create artifact copy.', $error->getMessage() );
		}

		self::assertFileDoesNotExist( $target );
		self::assertTrue( is_link( $link ) );
		self::assertTrue( $artifact->discard() );
	}

	public function test_copy_to_rejects_stream_wrappers_and_invalid_destinations(): void {
		$artifact = $this->artifact( 'original' );
		$filtered = $this->directory . '/filtered.zip';
		$cases    = array(
			'',
			'   ',
			$this->directory . "/bad\0.zip",
			'php://output',
			'php://filter/write=string.rot13/resource=' . $filtered,
			'compress.zlib://' . $filtered,
			'data:text/plain,hello',
		);

		foreach ( $cases as $invalid ) {
			try {
				$artifact->copy_to( $invalid );
				self::fail( 'Invalid destination must be rejected: ' . $invalid );
			} catch ( \InvalidArgumentException $error ) {
				self::assertSame( 'The copy destination path is invalid.', $error->getMessage() );
			}
		}

		self::assertFileDoesNotExist( $filtered );

		$reentrant = $this->directory . '/reentrant.zip';
		$code      = $artifact->inspect(
			static function () use ( $artifact, $reentrant ): int {
				try {
					$artifact->copy_to( $reentrant );
					return 0;
				} catch ( \RuntimeException $error ) {
					return $error->getCode();
				}
			}
		);
		self::assertSame( TemporaryArtifact::ERROR_BUSY, $code );
		self::assertFileDoesNotExist( $reentrant );
		self::assertTrue( $artifact->discard() );
	}

	public function test_copy_to_rolls_back_own_file_but_leaves_foreign_replacement_alone(): void {
		// 1. Owned file is deleted when post-copy liveness fails.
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

		// 2. Foreign replacement swapped in before failure is NOT deleted by rollback.
		$swap_calls  = 0;
		$swapped_dst = $this->directory . '/swapped.zip';
		$moved_dst   = $this->directory . '/moved-owned.zip';
		$swap_art    = $this->artifact(
			'owned-bytes',
			static function () use ( &$swap_calls, $swapped_dst, $moved_dst ): ?string {
				++$swap_calls;
				if ( 1 === $swap_calls ) {
					return null;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move the created copy aside to simulate concurrent foreign replacement before rollback.
				rename( $swapped_dst, $moved_dst );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plant a foreign file at the destination path to verify identity-checked rollback leaves it intact.
				file_put_contents( $swapped_dst, 'foreign-do-not-delete' );
				return 'runtime_revoked';
			}
		);

		try {
			$swap_art->copy_to( $swapped_dst );
			self::fail( 'Expected post-copy liveness failure.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( TemporaryArtifact::ERROR_RUNTIME_UNAVAILABLE, $error->getCode() );
		}

		self::assertFileExists( $swapped_dst );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the foreign replacement survived rollback untouched.
		self::assertSame( 'foreign-do-not-delete', file_get_contents( $swapped_dst ) );
		self::assertTrue( $swap_art->discard() );
	}

	private function artifact( string $contents, ?callable $liveness_guard = null ): TemporaryArtifact {
		$path = $this->directory . '/artifact-' . bin2hex( random_bytes( 4 ) ) . '.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated copy_to() fixtures.
		file_put_contents( $path, $contents );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private permissions matching real artifact custody.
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

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? $entries : array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child = $path . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture entries created by this test.
			is_dir( $child ) && ! is_link( $child ) ? $this->remove_tree( $child ) : unlink( $child );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture directory created by this test.
		rmdir( $path );
	}
}
