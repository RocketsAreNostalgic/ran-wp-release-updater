<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\WordPress\DiscoveryResult;
use RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt;
use RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

final class UpdaterSupportParityTest extends TestCase {

	private const SYNCED_CLASSES = array(
		'ArchiveSafety',
		'FailureText',
		'TargetWorkingCopy',
		'PackageDirectory',
		'RepositoryRelativePath',
		'InvalidRepositoryPathException',
		'RegularFileStat',
		'TemporaryArchive',
		'TemporaryArchiveException',
		'WordPressHeaders',
		'RuntimeVersion',
		'PluginFileIdentifier',
		'WordPressDirectFilesystem',
		'WordPressUpgraderSupport',
		'WordPressUpdaterLockException',
		'WordPressUpdaterLock',
		'ZipArchiveInspector',
	);

	public function test_synced_dependencies_match_upstream_source_manifest_byte_for_byte(): void {
		$root          = dirname( __DIR__, 2 );
		$manifest_path = $root . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/source-manifest.php';
		self::assertFileExists( $manifest_path );
		$manifest = require $manifest_path;
		self::assertIsArray( $manifest );
		self::assertSame( 'RAN\\UpdaterSupport\\V1', $manifest['namespace'] ?? null );
		self::assertIsArray( $manifest['files'] ?? null );

		$from = 'RAN\\UpdaterSupport\\V1';
		$to   = 'RAN\\WPReleaseUpdater\\V1\\Dependency';
		foreach ( self::SYNCED_CLASSES as $class_name ) {
			$file_name = $class_name . '.php';
			$entry     = $manifest['files'][ $file_name ] ?? null;
			self::assertIsArray( $entry, $file_name );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact canonical upstream bytes against source-manifest.php without a WordPress runtime.
			$canonical = file_get_contents( $root . '/vendor/rocketsarenostalgic/updater-support/src/' . $file_name );
			self::assertIsString( $canonical, $file_name );
			self::assertSame( $entry['bytes'], strlen( $canonical ), $file_name );
			self::assertSame( $entry['sha256'], hash( 'sha256', $canonical ), $file_name );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify exact synced dependency bytes without a WordPress runtime.
			$synced = file_get_contents( $root . '/src/Dependency/' . $file_name );
			self::assertIsString( $synced, $file_name );
			self::assertSame( str_replace( $from, $to, $canonical ), $synced, $file_name );
		}

		$actual = glob( $root . '/src/Dependency/*.php' );
		self::assertIsArray( $actual );
		$expected = array_map( static fn ( string $name ): string => $name . '.php', self::SYNCED_CLASSES );
		sort( $expected );
		$basenames = array_map( 'basename', $actual );
		sort( $basenames );
		self::assertSame( $expected, $basenames );

		$version_file = $root . '/src/Dependency/VERSION';
		self::assertFileExists( $version_file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify synced upstream version marker matches composer.lock without WordPress.
		$lock = json_decode( (string) file_get_contents( $root . '/composer.lock' ), true, 512, JSON_THROW_ON_ERROR );
		$ver  = null;
		foreach ( array_merge( $lock['packages'] ?? array(), $lock['packages-dev'] ?? array() ) as $pkg ) {
			if ( 'rocketsarenostalgic/updater-support' === ( $pkg['name'] ?? null ) ) {
				$ver = ltrim( (string) ( $pkg['version'] ?? '' ), 'v' );
				break;
			}
		}
		self::assertIsString( $ver );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local synced version marker for parity assertion.
		self::assertSame( $ver . "\n", file_get_contents( $version_file ) );
	}

	public function test_runtime_entrypoint_registers_every_synced_dependency_and_omits_retired_splits(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect runtime entrypoint registration table directly without executing bootstrap state.
		$runtime = file_get_contents( $root . '/runtime.php' );
		self::assertIsString( $runtime );

		foreach ( self::SYNCED_CLASSES as $class_name ) {
			self::assertStringContainsString( "'src/Dependency/" . $class_name . ".php'", $runtime, $class_name );
		}

		foreach ( array( 'NativeArchiveHandoff', 'NativeDiscoveryCoordinator', 'OwnedArchiveStore', 'PendingInstallState', 'ReleaseDiscoveryCoordinator', 'UpdateTransientMetadataCache' ) as $retired ) {
			self::assertFileDoesNotExist( $root . '/src/WordPress/' . $retired . '.php' );
			self::assertStringNotContainsString( $retired, $runtime );
		}
		self::assertFileDoesNotExist( $root . '/src/Dependency/HttpTransferPolicy.php' );
		self::assertFileExists( $root . '/src/Provider/HttpTransferPolicy.php' );
		self::assertStringContainsString( "'src/Provider/HttpTransferPolicy.php'", $runtime );
		self::assertFileDoesNotExist( $root . '/src/Archive/FileCustody.php' );
		self::assertStringNotContainsString( 'FileCustody', $runtime );
	}

	public function test_extracted_wordpress_state_objects_hold_zero_callback_parameters(): void {
		foreach ( array( NativeOfferProjection::class, InstallAttempt::class, DiscoveryResult::class ) as $class_name ) {
			$reflection = new ReflectionClass( $class_name );
			foreach ( $reflection->getProperties() as $property ) {
				self::assertFalse( self::type_includes_callback( $property->getType() ), $class_name . '::$' . $property->getName() );
			}
			foreach ( $reflection->getMethods() as $method ) {
				foreach ( $method->getParameters() as $parameter ) {
					self::assertFalse( self::type_includes_callback( $parameter->getType() ), $class_name . '::' . $method->getName() . '::$' . $parameter->getName() );
				}
			}
		}
	}

	public function test_shipped_classes_honor_closure_budget_and_avoid_by_ref_host_state_bags(): void {
		// Mirror #2278/#2277: non-orchestrator classes under src/ (excluding synced Dependency/) may hold at most 2 callback properties
		// and must not accept canonical host state bags (status, descriptor, discovery_snapshot) by reference.
		$root                    = dirname( __DIR__, 2 );
		$src_prefix              = str_replace( '\\', '/', $root . '/src/' );
		$callback_host_allowlist = array(
			'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater',
			'RAN\\WPReleaseUpdater\\V1\\Runtime\\SelectedRuntimeKernel',
			'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyService',
			'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyAdapter',
		);
		$iterator                = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			$normalized = str_replace( '\\', '/', $file->getPathname() );
			$relative   = substr( $normalized, strlen( $src_prefix ) );
			if ( str_starts_with( $relative, 'Dependency/' ) ) {
				continue;
			}
			/** @var class-string $fqcn */
			$fqcn       = 'RAN\\WPReleaseUpdater\\V1\\' . str_replace( '/', '\\', substr( $relative, 0, -4 ) );
			$reflection = new ReflectionClass( $fqcn );
			if ( ! in_array( $fqcn, $callback_host_allowlist, true ) ) {
				$closure_props = 0;
				foreach ( $reflection->getProperties() as $property ) {
					if ( self::type_includes_callback( $property->getType() ) ) {
						++$closure_props;
					}
				}
				self::assertLessThanOrEqual( 2, $closure_props, $fqcn . ' exceeds the maximum of 2 host-state closure properties.' );
			}
			if ( 'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater' === $fqcn ) {
				continue;
			}
			foreach ( $reflection->getMethods() as $method ) {
				foreach ( $method->getParameters() as $parameter ) {
					if ( $parameter->isPassedByReference() ) {
						self::assertNotContains(
							$parameter->getName(),
							array( 'status', 'descriptor', 'discovery_snapshot' ),
							$fqcn . '::' . $method->getName() . '::$' . $parameter->getName() . ' passes a mutable host state bag by reference.'
						);
					}
				}
			}
		}
	}

	private static function type_includes_callback( ?ReflectionType $type ): bool {
		if ( null === $type ) {
			return false;
		}
		$named = match ( true ) {
			$type instanceof ReflectionNamedType => array( $type ),
			$type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => $type->getTypes(),
			default => array(),
		};
		foreach ( $named as $candidate ) {
			if ( $candidate instanceof ReflectionNamedType && in_array( $candidate->getName(), array( 'callable', \Closure::class ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_production_sources_do_not_call_untargeted_clearstatcache(): void {
		$root     = dirname( __DIR__, 2 );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static source guard across shipped PHP files without a WordPress runtime.
			$source = file_get_contents( $file->getPathname() );
			self::assertIsString( $source );
			if ( str_ends_with( str_replace( '\\', '/', $file->getPathname() ), '/src/Dependency/TargetWorkingCopy.php' ) ) {
				// TargetWorkingCopy::has_ancestor_working_copy() issues one clearstatcache( true ) to evict stale symlinked ancestor realpath entries.
				self::assertSame( 1, preg_match_all( '/\bclearstatcache\s*\(\s*true\s*\)/i', $source ), $file->getPathname() );
				continue;
			}
			self::assertDoesNotMatchRegularExpression(
				'/\bclearstatcache\s*\(\s*(?:true|false)?\s*\)/i',
				$source,
				$file->getPathname()
			);
		}
	}
}
