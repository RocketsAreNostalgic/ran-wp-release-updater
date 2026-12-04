<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RuntimeException;

/** Owns private temporary-file allocation, identity checks and cleanup for GitHub artifacts. */
final class GitHubArtifactStore {

	/**
	 * @return array{0:string,1:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}}
	 */
	public function allocate( string $filename ): array {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			throw new RuntimeException( 'WordPress temporary-file custody is unavailable.' );
		}
		$path = wp_tempnam( $filename );
		if ( ! is_string( $path ) || '' === $path ) {
			throw new RuntimeException( 'A private temporary file could not be created.' );
		}
		$created_identity = $this->identity( $path );
		if ( null === $created_identity ) {
			$clean = ! file_exists( $path ) && ! is_link( $path );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new GitHubArtifactCustodyFailure( $clean, 'A private temporary file could not be created.' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten temporary file permissions without rejecting Windows/ACL/setgid hosts.
			@chmod( $path, 0600 );
		} catch ( \Throwable ) {
			// A host error handler may convert the suppressed warning; the identity re-read decides custody.
			clearstatcache( true, $path );
		}
		$identity = $this->identity( $path );
		if ( null === $identity ) {
			$clean = $this->remove( $path, $created_identity );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new GitHubArtifactCustodyFailure( $clean, 'The private temporary file is invalid.' );
		}
		return array( $path, $identity );
	}

	/** @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null */
	public function identity( string $path ): ?array {
		return RegularFileStat::read( $path );
	}

	/** @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $identity */
	public function remove( string $path, array $identity ): bool {
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$current = $this->identity( $path );
			if ( ! is_array( $current ) || $current['dev'] !== $identity['dev'] || $current['ino'] !== $identity['ino'] ) {
				return ! file_exists( $path ) && ! is_link( $path );
			}
			try {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the matching device/inode; refreshed existence checks govern success and bounded retry.
				@unlink( $path );
			} catch ( \Throwable ) {
				// A host error handler may convert the suppressed warning; the refreshed existence check decides.
				clearstatcache( true, $path );
			}
			clearstatcache( true, $path );
			if ( ! file_exists( $path ) && ! is_link( $path ) ) {
				return true;
			}
		}
		return false;
	}
}
