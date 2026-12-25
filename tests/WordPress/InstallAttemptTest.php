<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt;

final class InstallAttemptTest extends TestCase {

	private string $dir;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/ran-install-attempt-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp dir for InstallAttempt unit tests.
		mkdir( $this->dir, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		if ( ! is_dir( $this->dir ) ) {
			return;
		}
		$entries = scandir( $this->dir );
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Fixture teardown.
			@unlink( $this->dir . '/' . $entry );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Fixture teardown.
		@rmdir( $this->dir );
	}

	public function test_stat_identity_zero_copy_extraction_verification_and_tamper_refusal(): void {
		$path  = $this->dir . '/pkg.zip';
		$bytes = 'PK-fixture-bytes-0123456789';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact archive fixture bytes.
		file_put_contents( $path, $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match private 0600 staged artifact mode.
		chmod( $path, 0600 );
		$sha256     = hash( 'sha256', $bytes );
		$descriptor = $this->descriptor( $sha256, strlen( $bytes ) );

		$identity = InstallAttempt::stat_identity( $path, $descriptor );
		self::assertIsArray( $identity );
		$identity_keys = array_keys( $identity );
		sort( $identity_keys, SORT_STRING );
		self::assertSame( array( 'ctime', 'dev', 'ino', 'mode', 'mtime', 'size' ), $identity_keys );
		self::assertTrue( InstallAttempt::same_stat_identity( $path, $descriptor, $identity ) );
		self::assertNull( InstallAttempt::stat_identity( $this->dir . '/missing.zip', $descriptor ) );
		self::assertNull( InstallAttempt::stat_identity( $path, $descriptor, strlen( $bytes ) + 1 ) );

		// Symlink paths fail closed.
		$link = $this->dir . '/link.zip';
		symlink( $path, $link );
		self::assertNull( InstallAttempt::stat_identity( $link, $descriptor ) );

		$raw = lstat( $path );
		self::assertIsArray( $raw );
		$artifact = new TemporaryArtifact(
			$path,
			$sha256,
			array(
				'dev'   => (int) $raw['dev'],
				'ino'   => (int) $raw['ino'],
				'mode'  => (int) $raw['mode'],
				'nlink' => (int) $raw['nlink'],
				'uid'   => (int) $raw['uid'],
				'gid'   => (int) $raw['gid'],
				'size'  => (int) $raw['size'],
				'mtime' => (int) $raw['mtime'],
				'ctime' => (int) $raw['ctime'],
			)
		);
		$proof    = array(
			'descriptor_fingerprint' => $descriptor->fingerprint_value(),
			'sha256'                 => $sha256,
			'size'                   => strlen( $bytes ),
			'update_uri'             => 'https://updates.example.test/acme/pkg',
		);

		$attempt = new InstallAttempt();
		self::assertFalse( $attempt->is_busy() );
		self::assertNull( $attempt->last_observed_step() );

		$attempt->begin( $artifact, $path, $identity, $proof, false );
		self::assertTrue( $attempt->is_busy() );
		self::assertSame( 'archive_admitted', $attempt->last_observed_step() );
		self::assertTrue( $attempt->verify_archive_for_extraction( $path, $descriptor ) );
		self::assertTrue( $attempt->admit_extraction() );
		self::assertSame( 'extraction_admitted', $attempt->last_observed_step() );
		self::assertTrue( $attempt->verify_staging() );
		self::assertSame( 'staging_verified', $attempt->last_observed_step() );
		self::assertTrue( $attempt->capture_install_result( array( 'destination' => '/tmp/pkg' ) ) );
		self::assertSame( 'install_result_captured', $attempt->last_observed_step() );
		$attempt->observe_completion();
		self::assertSame( 'completion_observed', $attempt->last_observed_step() );

		// Same-size byte tampering in place fails SHA-256 extraction verification.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper staged bytes in place.
		file_put_contents( $path, 'PK-tampered-bytes-999999999' );
		self::assertFalse( $attempt->verify_archive_for_extraction( $path, $descriptor ) );

		// Replacing the path with different size/identity makes discard refuse to unlink a foreign entry.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Change file size to break stat identity.
		file_put_contents( $path, 'PK-tampered-bytes-different-length' );
		self::assertFalse( InstallAttempt::discard_artifact( $artifact ) );
		self::assertFileExists( $path );

		// Unchanged discard deletes the staged artifact cleanly, and discarding an absent file returns true.
		$clean_path = $this->dir . '/clean.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write clean artifact bytes.
		file_put_contents( $clean_path, $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match private 0600 staged artifact mode.
		chmod( $clean_path, 0600 );
		$clean_raw = lstat( $clean_path );
		self::assertIsArray( $clean_raw );
		$clean_artifact = new TemporaryArtifact(
			$clean_path,
			$sha256,
			array(
				'dev'   => (int) $clean_raw['dev'],
				'ino'   => (int) $clean_raw['ino'],
				'mode'  => (int) $clean_raw['mode'],
				'nlink' => (int) $clean_raw['nlink'],
				'uid'   => (int) $clean_raw['uid'],
				'gid'   => (int) $clean_raw['gid'],
				'size'  => (int) $clean_raw['size'],
				'mtime' => (int) $clean_raw['mtime'],
				'ctime' => (int) $clean_raw['ctime'],
			)
		);
		self::assertTrue( InstallAttempt::discard_artifact( $clean_artifact ) );
		self::assertFileDoesNotExist( $clean_path );
		self::assertTrue( InstallAttempt::discard_artifact( $clean_artifact ) );
	}

	private function descriptor( string $sha256, int $size ): IdentityDescriptor {
		return IdentityDescriptor::create(
			array(
				'artifact_filename'          => 'pkg.zip',
				'artifact_identity'          => 'asset-1',
				'artifact_sha256'            => $sha256,
				'artifact_size'              => $size,
				'assurance_facts'            => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => false,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => false,
					'publication_immutable'         => false,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'canonical_update_uri'       => 'https://updates.example.test/acme/pkg',
				'channel'                    => 'stable',
				'commit_identity'            => null,
				'installed_package_identity' => 'pkg/pkg.php',
				'prerelease'                 => false,
				'provider_code'              => 'custom',
				'release_identity'           => 'rel-1',
				'repository_identity'        => 'repo-1',
				'repository_locator'         => 'acme/pkg',
				'tag'                        => 'v2.0.0',
				'target_type'                => 'plugin',
				'version'                    => '2.0.0',
			)
		);
	}
}
