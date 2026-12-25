<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Archive;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive;

final class TemporaryArchiveCustodyTest extends TestCase {

	private string $directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$real = realpath( sys_get_temp_dir() );
		self::assertIsString( $real );
		$this->directory = $real . '/ran-file-custody-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for file custody fixtures with the specified permissions.
		self::assertTrue( mkdir( $this->directory . '/inside', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for file custody fixtures with the specified permissions.
		self::assertTrue( mkdir( $this->directory . '/outside', 0700 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		foreach ( array( '/inside', '/outside' ) as $child ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort fixture teardown restores permissions before removal.
			@chmod( $this->directory . $child, 0700 );
			$entries = scandir( $this->directory . $child );
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario.
					@unlink( $this->directory . $child . '/' . $entry );
				}
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario.
			@rmdir( $this->directory . $child );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario.
		@rmdir( $this->directory );
	}

	public function test_successful_deletion_needs_no_listing_permission(): void {
		if ( 'Windows' === PHP_OS_FAMILY ) {
			self::markTestSkipped( 'POSIX directory permissions model the separate Windows listing right.' );
		}
		$path     = $this->write( 'inside/artifact.zip' );
		$identity = TemporaryArchive::read_stat( $path );
		self::assertIsArray( $identity );
		$sha256 = (string) hash_file( 'sha256', $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Allow deletion and traversal but deny listing, like a Windows directory without FILE_LIST_DIRECTORY.
		chmod( $this->directory . '/inside', 0300 );
		try {
			clearstatcache();
			if ( false !== @scandir( $this->directory . '/inside' ) ) {  // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Probe whether this process enforces the listing denial.
				self::markTestSkipped( 'This process bypasses directory permissions.' );
			}
			self::assertTrue( TemporaryArchive::delete_owned( $path, $identity, $sha256 ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the fixture directory permissions.
			chmod( $this->directory . '/inside', 0700 );
		}
		clearstatcache();
		self::assertFileDoesNotExist( $path );
	}

	public function test_open_basedir_hidden_replacement_symlink_is_never_absent(): void {
		if ( 'Windows' === PHP_OS_FAMILY || ! function_exists( 'symlink' ) ) {
			self::markTestSkipped( 'POSIX symlinks are required.' );
		}
		$path = $this->write( 'inside/artifact.zip' );
		$stat = lstat( $path );
		self::assertIsArray( $stat );
		$identity = array();
		foreach ( array( 'dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime' ) as $key ) {
			$identity[ $key ] = (int) $stat[ $key ];
		}
		$target = $this->write( 'outside/target.zip' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace the owned file with a symlink that points outside open_basedir.
		self::assertTrue( unlink( $path ) );
		self::assertTrue( symlink( $target, $path ) );
		$root   = dirname( __DIR__, 2 );
		$script = $this->directory . '/inside/probe.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the isolated open_basedir subprocess script.
		file_put_contents(
			$script,
			<<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
$path     = $argv[2];
$identity = json_decode( $argv[3], true, 8, JSON_THROW_ON_ERROR );
set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): bool {
		throw new \ErrorException( $message, 0, $severity, $file, $line );
	}
);
$artifact = ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact::class ) )->newInstanceWithoutConstructor();
( new \ReflectionProperty( $artifact, 'path' ) )->setValue( $artifact, $path );
( new \ReflectionProperty( $artifact, 'identity' ) )->setValue( $artifact, $identity );
echo json_encode(
	array(
		'restricted'     => '' !== (string) ini_get( 'open_basedir' ),
		'absent'         => \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::is_absent( $path ),
		'missing_absent' => \RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive::is_absent( dirname( $path ) . '/missing.zip' ),
		'store_removed'  => \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::remove_temp_file( $path, $identity ),
		'discarded'      => $artifact->discard(),
	),
	JSON_THROW_ON_ERROR
);
PHP
		);
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- A separate native PHP process applies open_basedir without restricting the test runner; native JSON passes exact identity facts.
		exec( escapeshellarg( PHP_BINARY ) . ' -d ' . escapeshellarg( 'open_basedir=' . $root . PATH_SEPARATOR . $this->directory . '/inside' ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $path ) . ' ' . escapeshellarg( (string) json_encode( $identity ) ) . ' 2>&1', $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		self::assertSame(
			array(
				'restricted'     => true,
				'absent'         => false,
				'missing_absent' => true,
				'store_removed'  => false,
				'discarded'      => false,
			),
			json_decode( implode( "\n", $output ), true, 8, JSON_THROW_ON_ERROR )
		);
		self::assertTrue( is_link( $path ) );
		self::assertFileExists( $target );
	}

	private function write( string $relative ): string {
		$path = $this->directory . '/' . $relative;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for file custody fixtures.
		file_put_contents( $path, 'archive' );
		return $path;
	}
}
