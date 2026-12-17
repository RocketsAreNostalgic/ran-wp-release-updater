<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use RAN\WPReleaseUpdater\V1\Archive\FileCustody;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

/** Owns private temporary-file allocation, identity checks and cleanup for GitHub artifacts. */
final class GitHubArtifactStore {

	/**
	 * @return array{0:string,1:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}}
	 */
	public function allocate( string $filename ): array {
		try {
			return ReleaseCustodyService::allocate_temp_file( $filename );
		} catch ( ReleaseFailure $failure ) {
			$clean = 'complete' === $failure->cleanup_status;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new GitHubArtifactCustodyFailure( $clean, 'A private temporary file could not be created.' );
		}
	}

	/** @return array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}|null */
	public function identity( string $path ): ?array {
		return FileCustody::identity( $path );
	}

	/**
	 * Never throws; an unknown outcome reports the file as remaining.
	 *
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $identity
	 */
	public function remove( string $path, array $identity ): bool {
		return ReleaseCustodyService::remove_temp_file( $path, $identity );
	}
}
