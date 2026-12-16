<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver;
use RAN\WPReleaseUpdater\V1\WordPress\OwnedArchiveStore;

/** Proves Class A withheld facts (exception text, URLs, tokens, paths, OS errors) never leave failure paths. */
final class FailureRedactionContractTest extends TestCase {

	/** @var array<string,array<string,int>> Audited production @-suppression register (relative file => [call => count]). */
	private const AUDITED_AT_SUPPRESSIONS = array(
		'src/Archive/PackageIdentityValidator.php'    => array(
			'hash_file' => 1,
		),
		'src/Dependency/RegularFileStat.php'          => array(
			'lstat' => 1,
		),
		'src/Dependency/WordPressHeaders.php'         => array(
			'fopen' => 1,
			'fread' => 1,
		),
		'src/Provider/GitHub/GitHubApiClient.php'     => array(
			'fopen' => 1,
			'fstat' => 1,
		),
		'src/Provider/GitHub/GitHubArtifactStore.php' => array(
			'chmod' => 1,
		),
		'src/WordPress/InstalledPackageResolver.php'  => array(
			'file_get_contents' => 1,
			'lstat'             => 2,
			'realpath'          => 5,
		),
		'src/WordPress/NativePackageUpdater.php'      => array(
			'file_get_contents' => 1,
			'lstat'             => 1,
		),
		'src/WordPress/OwnedArchiveStore.php'         => array(
			'chmod'     => 2,
			'fopen'     => 2,
			'hash_file' => 1,
			'lstat'     => 1,
			'mkdir'     => 1,
			'rmdir'     => 2,
			'unlink'    => 1,
		),
	);

	/** @return array<string,array{string}> */
	public static function hostile_failure_payloads(): array {
		return array(
			'github pat'           => array( 'ghp_1234567890abcdefghijklmnopqrstuvwx' ),
			'authorization header' => array( 'Authorization: Bearer secretTokenValue99' ),
			'signed url'           => array( 'https://user:pass@objects.githubusercontent.com/private/pkg.zip?X-Amz-Signature=abcdef0123456789' ),
			'sha256 digest'        => array( 'sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef' ),
			'absolute wp path'     => array( '/var/www/site/wp-content/plugins/private-plugin/private-plugin.php' ),
			'os errno warning'     => array( 'fopen(/var/www/private/package.zip): Failed to open stream: Permission denied (errno=13)' ),
			'html markup'          => array( '<script>alert("xss")</script>' ),
		);
	}

	#[DataProvider( 'hostile_failure_payloads' )]
	public function test_release_failure_and_release_source_never_leak_hostile_exception_text( string $hostile ): void {
		$previous = new \RuntimeException( 'Upstream failed: ' . $hostile );
		$failure  = new ReleaseFailure(
			'package_incompatible',
			null,
			'complete',
			$previous,
			'tag_not_version',
			$hostile,
			array(),
			array(
				'reason' => 'http_5xx',
				'detail' => $hostile,
			)
		);

		self::assertSame( 'Release operation failed.', $failure->getMessage() );
		self::assertSame( 'tag_not_version', $failure->rejection_reason );
		self::assertNull( $failure->rejection_detail );
		self::assertIsArray( $failure->fault );
		self::assertNull( $failure->fault['detail'] );

		$state = new SelectedRuntimeState();
		foreach ( array( $failure, $previous ) as $throwable ) {
			$service = new class( $throwable ) {
				public function __construct( private \Throwable $error ) {}

				/** @param array<string,mixed> $conditional */
				public function list( array $conditional = array(), bool $asset_binding = false ): never {
					unset( $conditional, $asset_binding );
					throw $this->error;
				}

				public function inspect( string $release_id, string $expected_tag ): never {
					unset( $release_id, $expected_tag );
					throw $this->error;
				}

				public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): never {
					unset( $release_id, $expected_tag, $expected_fingerprint );
					throw $this->error;
				}
			};
			foreach ( array( false, true ) as $report_rejection ) {
				$source = new ReleaseSource( $service, $state, $report_rejection );
				foreach ( array(
					$source->list(),
					$source->inspect( 'release:1', 'v1.0.0' ),
					$source->acquire( 'release:1', 'v1.0.0' ),
				) as $envelope ) {
					self::assertFalse( $envelope['ok'] );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize exact envelope bytes for leak verification.
					$serialized = json_encode( $envelope, JSON_THROW_ON_ERROR );
					self::assertStringNotContainsString( $hostile, $serialized );
				}
			}
		}
	}

	#[DataProvider( 'hostile_failure_payloads' )]
	public function test_native_failure_surfaces_never_leak_hostile_exception_or_os_text( string $hostile ): void {
		$missing_path = sys_get_temp_dir() . '/ran-redaction-missing-' . bin2hex( random_bytes( 4 ) ) . '/' . $hostile . '/package.zip';
		$descriptor   = IdentityDescriptor::create(
			array(
				'artifact_filename'          => 'package.zip',
				'artifact_identity'          => 'asset:1',
				'artifact_sha256'            => str_repeat( 'a', 64 ),
				'artifact_size'              => 128,
				'assurance_facts'            => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => true,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'canonical_update_uri'       => 'https://updates.example.test/owner/package',
				'channel'                    => 'stable',
				'commit_identity'            => 'commit:1',
				'installed_package_identity' => 'package/package.php',
				'prerelease'                 => false,
				'provider_code'              => 'neutral',
				'release_identity'           => 'release:1',
				'repository_identity'        => 'repo:1',
				'repository_locator'         => 'owner/package',
				'tag'                        => 'v1.0.0',
				'target_type'                => 'plugin',
				'version'                    => '1.0.0',
			)
		);

		$validator = new PackageIdentityValidator();
		$validated = $validator->validate(
			$descriptor,
			array(
				'archive_root'               => 'package',
				'configuration_update_uri'   => 'https://updates.example.test/owner/package',
				'header_file'                => 'package.php',
				'installed_package_identity' => 'package/package.php',
				'maximum_artifact_bytes'     => 52428800,
				'metadata_name'              => 'Package',
				'offer_update_uri'           => 'https://updates.example.test/owner/package',
				'php_runtime_version'        => '8.2',
				'provider_code'              => 'neutral',
				'repository_identity'        => 'repo:1',
				'repository_locator'         => 'owner/package',
				'staged_package_update_uri'  => 'https://updates.example.test/owner/package',
				'target_type'                => 'plugin',
				'theme_template'             => '',
				'wordpress_runtime_version'  => '6.8',
			),
			$missing_path
		);
		self::assertFalse( $validated->is_valid() );

		$store          = new OwnedArchiveStore();
		$copy_code      = null;
		$copy_reason    = null;
		$cleanup_failed = false;
		self::assertNull( $store->copy( $missing_path, $descriptor, null, $copy_code, $copy_reason, $cleanup_failed ) );

		$resolver = new InstalledPackageResolver( sys_get_temp_dir(), array(), array() );
		$location = $resolver->resolve_location(
			array(
				'installed_file' => $missing_path,
				'target_type'    => 'plugin',
			)
		);
		$headers  = $resolver->read_headers( $missing_path, 'plugin' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Serialize exact failure facts for leak verification.
		$serialized = json_encode(
			array(
				'validator_code'   => $validated->code(),
				'validator_reason' => $validated->reason(),
				'copy_code'        => $copy_code,
				'copy_reason'      => $copy_reason,
				'location'         => $location,
				'headers'          => $headers,
			),
			JSON_THROW_ON_ERROR
		);
		self::assertStringNotContainsString( $hostile, $serialized );
	}

	public function test_production_at_suppressions_match_audited_redaction_register(): void {
		$root     = dirname( __DIR__, 2 );
		$observed = array();
		$files    = array(
			$root . '/bootstrap.php',
			$root . '/runtime.php',
		);
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local production PHP tokens for @-suppression auditing.
			$source = file_get_contents( $file );
			self::assertIsString( $source );
			$tokens   = token_get_all( $source );
			$count    = count( $tokens );
			$relative = str_replace( '\\', '/', substr( $file, strlen( $root ) + 1 ) );
			for ( $index = 0; $index < $count; ++$index ) {
				if ( '@' !== $tokens[ $index ] ) {
					continue;
				}
				$call = 'unknown';
				for ( $next = $index + 1; $next < $count; ++$next ) {
					if ( is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_NS_SEPARATOR ), true ) ) {
						continue;
					}
					if ( is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
						$call = $tokens[ $next ][1];
					}
					break;
				}
				$observed[ $relative ][ $call ] = ( $observed[ $relative ][ $call ] ?? 0 ) + 1;
			}
		}

		ksort( $observed );
		foreach ( $observed as &$calls ) {
			ksort( $calls );
		}
		unset( $calls );

		self::assertSame(
			self::AUDITED_AT_SUPPRESSIONS,
			$observed,
			'Every production @ error suppression must be fail-closed and registered in AUDITED_AT_SUPPRESSIONS and docs/release-sources.md.'
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the redaction register remains documented.
		$docs = file_get_contents( $root . '/docs/release-sources.md' );
		self::assertIsString( $docs );
		self::assertStringContainsString( '### Deliberate redaction register', $docs );
		self::assertStringContainsString( 'InstalledPackageResolver', $docs );
		self::assertStringContainsString( 'FailureRedactionContractTest', $docs );
	}
}
