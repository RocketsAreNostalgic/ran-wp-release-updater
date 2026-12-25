<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver;

final class InstalledPackageResolverTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.1/installed-resolver-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $this->root . '/plugins', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $this->root . '/themes', 0700, true );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress global state observed by this fixture and its native callbacks.
		$GLOBALS['wp_version'] = '6.8.0';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove( $this->root ); }

	public function test_installed_folder_boundary_is_191_bytes_for_plugins_and_themes(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 100, 101, 191, 192 ) as $length ) {
				$folder   = str_repeat( 'A', $length );
				$relative = 'plugin' === $type ? 'plugins/' . $folder . '/main.php' : 'themes/' . $folder . '/style.css';
				$file     = $this->file( $relative, 'plugin' === $type ? $this->plugin_header() : $this->theme_header() );
				$result   = $this->resolve_target( $this->resolver(), $this->declaration( $type, $file ) );
				if ( $length <= 191 ) {
					self::assertSame( 'plugin' === $type ? $folder . '/main.php' : $folder, $result['installed_package_identity'] );
				} else {
					self::assertSame( 'plugin' === $type ? 'installed_file_invalid' : 'theme_nested_identity_unsupported', $result['code'] );
				}
			}
		}
	}

	public function test_theme_parent_and_file_names_keep_distinct_shared_boundaries(): void {
		$parent = str_repeat( 'A', 191 );
		$parsed = PackageIdentityValidator::parse_header( $this->theme_header( 'Template: ' . $parent ), 'theme' );
		self::assertSame( 'installed_header_verified', $parsed['code'] );
		self::assertSame( $parent, $parsed['headers']['Template'] ?? null );
		self::assertSame( 'installed_header_invalid', PackageIdentityValidator::parse_header( $this->theme_header( 'Template: ' . $parent . 'A' ), 'theme' )['code'] );
		$admitted = $this->file( 'plugins/ordinary/' . str_repeat( 'A', 100 ) . '.php', $this->plugin_header() );
		self::assertSame( 'ordinary/' . str_repeat( 'A', 100 ) . '.php', $this->resolve_target( $this->resolver(), $this->declaration( 'plugin', $admitted ) )['installed_package_identity'] );
		$file = $this->file( 'plugins/ordinary/' . str_repeat( 'A', 101 ) . '.php', $this->plugin_header() );
		self::assertSame( 'installed_file_invalid', $this->resolve_target( $this->resolver(), $this->declaration( 'plugin', $file ) )['code'] );
	}

	public function test_plugin_roots_mappings_and_passive_file_codes(): void {
		$plugin   = $this->file( 'plugins/renamed/main.php', $this->plugin_header() );
		$resolver = $this->resolver();
		self::assertSame( 'renamed/main.php', $this->resolve_target( $resolver, $this->declaration( 'plugin', $plugin ) )['installed_package_identity'] ); // P01/P02.
		self::assertSame( 'plugin_root_level_unsupported', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/root.php', $this->plugin_header() ) ) )['code'] ); // P03.
		self::assertSame( 'installed_file_missing', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->root . '/plugins/missing.php' ) )['code'] );
		self::assertSame( 'installed_file_not_regular', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->root . '/plugins/renamed' ) )['code'] ); // P04.
		self::assertSame( 'installed_file_not_regular', $this->resolve_target( $resolver, $this->declaration( 'plugin', '/dev/null' ) )['code'] ); // P04 device.
		symlink( $plugin, $this->root . '/plugins/link.php' );
		self::assertSame( 'installed_file_symlink', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->root . '/plugins/link.php' ) )['code'] ); // P05.
		self::assertSame( 'installed_file_outside_root', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'outside/x.php', $this->plugin_header() ) ) )['code'] ); // P07.
	}

	public function test_registered_ancestor_symlink_equivalent_maps_and_ambiguous_maps(): void {
		$actual = $this->root . '/actual/slug';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $actual, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $actual . '/main.php', $this->plugin_header() );
		$logical = $this->root . '/plugins/slug';
		symlink( $actual, $logical );
		$mapped = new InstalledPackageResolver( plugin_directory: $this->root . '/plugins', plugin_paths: array( $logical => $actual ), theme_directories: array() );
		self::assertSame( 'slug/main.php', $this->resolve_target( $mapped, $this->declaration( 'plugin', $logical . '/main.php' ) )['installed_package_identity'] );
		self::assertSame( 'slug/main.php', $this->resolve_target( $mapped, $this->declaration( 'plugin', $actual . '/main.php' ) )['installed_package_identity'] ); // P06.
		$ambiguous = new InstalledPackageResolver(
			$this->root . '/plugins',
			array(
				$logical                       => $actual,
				$this->root . '/plugins/other' => $actual,
			),
			array()
		);
		self::assertSame( 'installed_file_root_ambiguous', $this->resolve_target( $ambiguous, $this->declaration( 'plugin', $actual . '/main.php' ) )['code'] ); // P08.
	}

	public function test_explicit_plugin_mapping_beats_generic_plugin_directory_for_logical_and_real_files(): void {
		$actual = $this->root . '/plugins/shared/foo';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $actual, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $actual . '/main.php', $this->plugin_header() );
		$logical = $this->root . '/plugins/foo';
		symlink( $actual, $logical );
		$mapped = new InstalledPackageResolver( $this->root . '/plugins', array( $logical => $actual ), array() );
		self::assertSame( 'foo/main.php', $this->resolve_target( $mapped, $this->declaration( 'plugin', $logical . '/main.php' ) )['installed_package_identity'] );
		self::assertSame( 'foo/main.php', $this->resolve_target( $mapped, $this->declaration( 'plugin', $actual . '/main.php' ) )['installed_package_identity'] );

		$other = $this->root . '/plugins/other';
		symlink( $actual, $other );
		$ambiguous = new InstalledPackageResolver(
			$this->root . '/plugins',
			array(
				$logical => $actual,
				$other   => $actual,
			),
			array()
		);
		self::assertSame( 'installed_file_root_ambiguous', $this->resolve_target( $ambiguous, $this->declaration( 'plugin', $actual . '/main.php' ) )['code'] );
	}

	public function test_symlinked_registered_roots_and_unregistered_internal_links(): void {
		$actual_plugins = $this->root . '/actual-plugins';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $actual_plugins . '/slug', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $actual_plugins . '/slug/main.php', $this->plugin_header() );
		$logical_plugins = $this->root . '/logical-plugins';
		symlink( $actual_plugins, $logical_plugins );
		$plugins = new InstalledPackageResolver( $logical_plugins, array(), array() );
		self::assertSame( 'slug/main.php', $this->resolve_target( $plugins, $this->declaration( 'plugin', $logical_plugins . '/slug/main.php' ) )['installed_package_identity'] );
		self::assertSame( 'slug/main.php', $this->resolve_target( $plugins, $this->declaration( 'plugin', $actual_plugins . '/slug/main.php' ) )['installed_package_identity'] );
		$actual_themes = $this->root . '/actual-themes';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $actual_themes . '/slug', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $actual_themes . '/slug/style.css', $this->theme_header() );
		$logical_themes = $this->root . '/logical-themes';
		symlink( $actual_themes, $logical_themes );
		$themes = new InstalledPackageResolver( '', array(), array( $logical_themes ) );
		self::assertSame( 'slug', $this->resolve_target( $themes, $this->declaration( 'theme', $logical_themes . '/slug/style.css' ) )['installed_package_identity'] );
		self::assertSame( 'slug', $this->resolve_target( $themes, $this->declaration( 'theme', $actual_themes . '/slug/style.css' ) )['installed_package_identity'] );
		$external = $this->root . '/external';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $external . '/plugin', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $external . '/plugin/main.php', $this->plugin_header() );
		symlink( $external . '/plugin', $this->root . '/plugins/inside' );
		self::assertSame( 'installed_file_outside_root', $this->resolve_target( $this->resolver(), $this->declaration( 'plugin', $this->root . '/plugins/inside/main.php' ) )['code'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $external . '/theme', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $external . '/theme/style.css', $this->theme_header() );
		symlink( $external . '/theme', $this->root . '/themes/inside' );
		self::assertSame( 'installed_file_outside_root', $this->resolve_target( $this->resolver(), $this->declaration( 'theme', $this->root . '/themes/inside/style.css' ) )['code'] );
	}

	public function test_parser_uses_bounded_normalized_header_values_only(): void {
		$header = "<?php /* Plugin Name: caf\xc3\xa9 */ trailing\rVersion: 1.0.0\rUpdate URI: https://github.com/acme/example\r";
		$result = PackageIdentityValidator::parse_header( $header . "\x00", 'plugin' );
		self::assertSame( 'installed_header_verified', $result['code'] );
		if ( ! isset( $result['headers'] ) ) {
			self::fail( 'Verified header result omitted parsed headers.' );
		}
		self::assertSame( 'café', $result['headers']['Name'] );
		self::assertSame( 'installed_header_ambiguous', PackageIdentityValidator::parse_header( str_replace( '*/', "Version: 2.0.0\n*/", $this->plugin_header() ), 'plugin' )['code'] );
		self::assertSame( 'installed_header_ambiguous', PackageIdentityValidator::parse_header( $this->plugin_header() . "/**\n * Version: 2.0.0\n * Author: Docs\n */\n", 'plugin' )['code'] );
		self::assertSame( 'installed_header_verified', PackageIdentityValidator::parse_header( $this->plugin_header() . "/**\n * @version 2.0.0\n * @author Docs\n */\n", 'plugin' )['code'] );
		self::assertSame( 'installed_header_missing', PackageIdentityValidator::parse_header( "<?php /* Plugin Name: Example */\n", 'plugin' )['code'] );
		self::assertSame( 'installed_header_invalid', PackageIdentityValidator::parse_header( "<?php /* Plugin Name: bad\x00 */\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n", 'plugin' )['code'] );
		self::assertSame( 'installed_header_missing', PackageIdentityValidator::parse_header( str_repeat( 'x', 8192 ) . "\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example", 'plugin' )['code'] );
	}

	public function test_path_traversal_and_later_header_colon_are_rejected_or_parsed_exactly(): void {
		$resolver = $this->resolver();
		foreach ( array( 'acme/.', 'acme/..', 'acme\\', 'acme\\.\\main.php', 'acme\\..\\main.php' ) as $suffix ) {
			self::assertSame( 'installed_file_invalid', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->root . '/plugins/' . $suffix ) )['code'], $suffix );
		}
		$header = "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nSomething else: value\nUpdate URI: https://github.com/acme/example\n*/\n";
		self::assertSame( 'installed_header_verified', PackageIdentityValidator::parse_header( $header, 'plugin' )['code'] );
		$split_colon = "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI\n: https://github.com/acme/example\n*/\n";
		self::assertSame( 'installed_header_missing', PackageIdentityValidator::parse_header( $split_colon, 'plugin' )['code'] );
	}

	public function test_path_lexicon_accepts_posix_drive_qualified_and_unc_paths(): void {
		$method   = new \ReflectionMethod( InstalledPackageResolver::class, 'valid_path' );
		$resolver = $this->resolver();
		foreach ( array( '/srv/wordpress/wp-content/plugins/example/main.php', 'C:/WordPress/wp-content/plugins/example/main.php', 'D:\\WordPress\\wp-content\\themes\\example\\style.css', '//server/share/plugins/example/main.php', '\\\\server\\share\\plugins\\example\\main.php' ) as $path ) {
			self::assertTrue( $method->invoke( $resolver, $path ), $path );
		}
		foreach ( array( 'C:WordPress/wp-content/plugins/example/main.php', '/srv/wordpress/../outside/main.php', 'C:/WordPress/../outside/main.php', '/srv/wordpress//plugins/example/main.php', '/srv/wordpress/main.php/', 'C:/WordPress/main.php/', '//server', '//server/', '///server/share/plugins/example/main.php', '//server//share/plugins/example/main.php', '//server/share//plugins/example/main.php', '//server/share/plugins/example/main.php/', '//server/./plugins/example/main.php', '//server/share/../example/main.php', "//server/share/plugins/\x00main.php", "C:/WordPress/wp-content/plugins/example/\x00main.php", "C:/WordPress/wp-content/plugins/example/\x1fmain.php" ) as $path ) {
			self::assertFalse( $method->invoke( $resolver, $path ), $path );
		}
	}

	public function test_theme_identity_child_parent_nested_and_symlink_boundaries(): void {
		$child    = $this->file( 'themes/child/style.css', $this->theme_header( 'Template: parent' ) );
		$parent   = $this->file( 'themes/parent/style.css', $this->theme_header() );
		$resolver = $this->resolver();
		self::assertSame( 'child', $this->resolve_target( $resolver, $this->declaration( 'theme', $child ) )['installed_package_identity'] ); // T01/T03.
		self::assertSame( 'parent', $this->resolve_target( $resolver, $this->declaration( 'theme', $parent ) )['installed_package_identity'] ); // T04.
		self::assertSame( 'theme_nested_identity_unsupported', $this->resolve_target( $resolver, $this->declaration( 'theme', $this->file( 'themes/group/theme/style.css', $this->theme_header() ) ) )['code'] ); // T05.
		self::assertSame( 'theme_header_file_invalid', $this->resolve_target( $resolver, $this->declaration( 'theme', $this->file( 'themes/bad/theme.css', $this->theme_header() ) ) )['code'] ); // T06.
		$custom = $this->root . '/custom-themes';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
		mkdir( $custom . '/custom', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $custom . '/custom/style.css', $this->theme_header() );
		self::assertSame( 'custom', $this->resolve_target( new InstalledPackageResolver( '', array(), array( $custom ) ), $this->declaration( 'theme', $custom . '/custom/style.css' ) )['installed_package_identity'] ); // T02.
	}

	public function test_header_normalization_duplicates_requirements_and_read_mutation(): void {
		$lf       = $this->file( 'plugins/lf/main.php', $this->plugin_header( "\n" ) );
		$crlf     = $this->file( 'plugins/crlf/main.php', str_replace( "\n", "\r\n", $this->plugin_header( "\n" ) ) );
		$cr       = $this->file( 'plugins/cr/main.php', str_replace( "\n", "\r", $this->plugin_header( "\n" ) ) );
		$resolver = $this->resolver();
		self::assertSame( $this->resolve_target( $resolver, $this->declaration( 'plugin', $lf ) )['headers'], $this->resolve_target( $resolver, $this->declaration( 'plugin', $crlf ) )['headers'] ); // H01.
		self::assertSame( $this->resolve_target( $resolver, $this->declaration( 'plugin', $lf ) )['headers'], $this->resolve_target( $resolver, $this->declaration( 'plugin', $cr ) )['headers'] ); // H01 lone CR.
		self::assertSame( 'installed_header_ambiguous', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/duplicate/main.php', $this->plugin_header( "\nPlugin Name: Again\n" ) ) ) )['code'] ); // H02.
		self::assertSame( 'installed_header_missing', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/missing/main.php', "<?php\n/* Version: 1.0.0 */" ) ) )['code'] ); // H03.
		self::assertSame( 'installed_header_invalid', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/invalid-version/main.php', "<?php\n/*\nPlugin Name: Example\nVersion: broken\nUpdate URI: https://github.com/acme/example\n*/\n" ) ) )['code'] );
		self::assertSame( 'installed_header_verified', PackageIdentityValidator::parse_header( $this->plugin_header() . "\x00", 'plugin' )['code'] );
		self::assertSame( 'installed_header_invalid', PackageIdentityValidator::parse_header( $this->theme_header( 'Template: ../parent' ), 'theme' )['code'] );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/requirements/main.php', $this->plugin_header( "\nRequires PHP: 99.0\n" ) ) ) )['code'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the controlled WordPress global state observed by this fixture and its native callbacks.
		$GLOBALS['wp_version'] = '6.9-beta1-60740';
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $this->file( 'plugins/requires-newer-wordpress/main.php', $this->plugin_header( "\nRequires at least: 6.10\n" ) ) ) )['code'] );
	}

	public function test_installed_headers_permit_absent_requirements_and_reject_full_prefix_duplicates(): void {
		$resolver = $this->resolver();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$relative = 'plugin' === $type ? 'plugins/optional/main.php' : 'themes/optional/style.css';
			$header   = 'plugin' === $type ? $this->plugin_header() : $this->theme_header();
			$file     = $this->file( $relative, $header );
			self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( $type, $file ) )['code'] );

			$phpdoc_tags = $this->file( str_replace( 'optional', 'phpdoc', $relative ), $header . "/**\n * @version 9.9.9\n * @author Docs\n */\n" );
			self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( $type, $phpdoc_tags ) )['code'] );

			$later_dup = $this->file( str_replace( 'optional', 'later-dup', $relative ), $header . "/**\n * Version: 9.9.9\n */\n" );
			self::assertSame( 'installed_header_ambiguous', $this->resolve_target( $resolver, $this->declaration( $type, $later_dup ) )['code'] );

			$duplicate = 'plugin' === $type ? $this->plugin_header( "\nVersion: 1.0.0\n" ) : $this->theme_header( 'Version: 1.0.0' );
			$file      = $this->file( str_replace( 'optional', 'duplicate', $relative ), $duplicate );
			self::assertSame( 'installed_header_ambiguous', $this->resolve_target( $resolver, $this->declaration( $type, $file ) )['code'] );
		}
	}

	public function test_resolve_location_defers_header_reads_until_read_headers_is_called(): void {
		$resolver = $this->resolver();
		$file     = $this->file( 'plugins/lazy/main.php', "<?php\n/* Missing required headers */\n" );
		$location = $resolver->resolve_location( $this->declaration( 'plugin', $file ) );
		self::assertSame( 'installed_location_verified', $location['code'] );
		self::assertSame( 'lazy/main.php', $location['installed_package_identity'] );
		self::assertSame( 'installed_header_missing', $resolver->read_headers( $file, 'plugin' )['code'] );
	}

	public function test_read_headers_uses_wordpress_get_file_data_and_strict_post_validation_when_loaded(): void {
		$plugin     = $this->file( 'plugins/wp-stub/main.php', $this->plugin_header( "Requires PHP: 8.2\nRequires at least: 6.5" ) );
		$invalid    = $this->file( 'plugins/wp-bad/main.php', $this->plugin_header() );
		$script     = $this->root . '/wp-header-probe.php';
		$facts_file = $this->root . '/wp-header-facts.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode exact fixture facts for an isolated process; WordPress JSON filters must not alter fixture bytes.
		$encoded = json_encode(
			array(
				'bootstrap' => dirname( __DIR__ ) . '/bootstrap.php',
				'invalid'   => $invalid,
				'plugin'    => $plugin,
				'plugins'   => $this->root . '/plugins',
				'themes'    => $this->root . '/themes',
			),
			JSON_THROW_ON_ERROR
		);
		$fixture = <<<'PHP'
<?php
$GLOBALS['ran_wp_stub_calls'] = array( 'get_file_data' => 0, 'wp_normalize_path' => 0, 'untrailingslashit' => 0 );
function wp_normalize_path( string $path ): string {
	++$GLOBALS['ran_wp_stub_calls']['wp_normalize_path'];
	$path = str_replace( '\\', '/', $path );
	return (string) preg_replace( '|(?<=.)/+|', '/', $path );
}
function untrailingslashit( string $value ): string {
	++$GLOBALS['ran_wp_stub_calls']['untrailingslashit'];
	return rtrim( $value, '/\\' );
}
function get_file_data( string $file, array $default_headers, string $context = '' ): array {
	++$GLOBALS['ran_wp_stub_calls']['get_file_data'];
	unset( $default_headers, $context );
	if ( str_contains( $file, 'wp-bad' ) ) {
		return array(
			'Name'        => 'Bad',
			'Version'     => 'not-a-version',
			'UpdateURI'   => 'https://github.com/acme/example',
			'Author'      => '',
			'Description' => '',
			'PluginURI'   => '',
			'RequiresWP'  => '',
			'RequiresPHP' => '',
			'Template'    => '',
		);
	}
	return array(
		'Name'        => 'Example',
		'Version'     => '1.0.0',
		'UpdateURI'   => 'https://github.com/acme/example',
		'Author'      => 'Acme',
		'Description' => 'Desc',
		'PluginURI'   => '',
		'RequiresWP'  => '6.5',
		'RequiresPHP' => '8.2',
		'Template'    => '',
	);
}
$ran_facts             = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
$GLOBALS['wp_version'] = '6.8.0';
require $ran_facts['bootstrap'];
$ran_resolver = new \RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver( $ran_facts['plugins'], array(), array( $ran_facts['themes'] ), '8.2.0' );
$ran_location = $ran_resolver->resolve_location( array( 'target_type' => 'plugin', 'installed_file' => $ran_facts['plugin'] ) );
$ran_headers  = 'installed_location_verified' === $ran_location['code'] ? $ran_resolver->read_headers( $ran_location['file'], 'plugin', $ran_location['canonical_file'], $ran_location['containment_root'] ) : $ran_location;
$ran_ok       = 'installed_header_verified' === $ran_headers['code'] ? array_merge( $ran_location, $ran_headers, array( 'code' => 'installed_identity_verified' ) ) : $ran_headers;
$ran_bad      = $ran_resolver->read_headers( $ran_facts['invalid'], 'plugin' );
echo json_encode(
	array(
		'bad'   => $ran_bad['code'],
		'calls' => $GLOBALS['ran_wp_stub_calls'],
		'ok'    => $ran_ok['code'],
		'name'  => $ran_ok['headers']['Name'] ?? null,
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script for WordPress helper delegation verification.
		file_put_contents( $script, $fixture );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact fixture input bytes for the native subprocess.
		file_put_contents( $facts_file, $encoded );
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $facts_file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
		self::assertSame( 'installed_identity_verified', $result['ok'] );
		self::assertSame( 'Example', $result['name'] );
		self::assertSame( 'installed_header_invalid', $result['bad'] );
		self::assertSame( 2, $result['calls']['get_file_data'] );
		self::assertGreaterThan( 0, $result['calls']['wp_normalize_path'] );
		self::assertGreaterThan( 0, $result['calls']['untrailingslashit'] );
	}

	public function test_php_requirement_normalizes_distro_suffixes_and_fails_closed_when_unparseable(): void {
		$requires_82 = $this->file( 'plugins/req-82/main.php', $this->plugin_header( 'Requires PHP: 8.2' ) );
		$requires_83 = $this->file( 'plugins/req-83/main.php', $this->plugin_header( 'Requires PHP: 8.3' ) );
		foreach ( array( '8.2.28-0+deb12u1', '8.2.28-1+ubuntu22.04.1+deb.sury.org+1', '8.2.28-1~deb12u1' ) as $php_version ) {
			$resolver = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ), $php_version );
			self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( 'plugin', $requires_82 ) )['code'], $php_version );
			self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $requires_83 ) )['code'], $php_version );
		}

		$unparseable = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ), 'unparseable-php' );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $unparseable, $this->declaration( 'plugin', $requires_82 ) )['code'] );

		$requires_84  = $this->file( 'plugins/req-84/main.php', $this->plugin_header( 'Requires PHP: 8.4.0' ) );
		$requires_857 = $this->file( 'plugins/req-857/main.php', $this->plugin_header( 'Requires PHP: 8.5.7' ) );
		$requires_856 = $this->file( 'plugins/req-856/main.php', $this->plugin_header( 'Requires PHP: 8.5.6' ) );
		$rc_resolver  = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ), '8.4.0RC1' );
		$dev_resolver = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ), '8.5.7-dev' );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $rc_resolver, $this->declaration( 'plugin', $requires_84 ) )['code'] );
		self::assertSame( 'installed_identity_verified', $this->resolve_target( $rc_resolver, $this->declaration( 'plugin', $requires_83 ) )['code'] );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $dev_resolver, $this->declaration( 'plugin', $requires_857 ) )['code'] );
		self::assertSame( 'installed_identity_verified', $this->resolve_target( $dev_resolver, $this->declaration( 'plugin', $requires_856 ) )['code'] );
	}

	public function test_utf8_bom_and_plugin_template_or_phpdoc_tags_are_handled_safely(): void {
		$resolver   = $this->resolver();
		$bom_plugin = $this->file( 'plugins/bom/main.php', "\xEF\xBB\xBF" . $this->plugin_header( 'Template: ../ignored-for-plugin' ) . "/**\n * @version 9.9.9\n * @author Doc Author\n */\n" );
		$bom_theme  = $this->file( 'themes/bom/style.css', "\xEF\xBB\xBF" . $this->theme_header() . "/*\n * @version 9.9.9\n * @author Doc Author\n */\n" );

		$plugin_result = $this->resolve_target( $resolver, $this->declaration( 'plugin', $bom_plugin ) );
		self::assertSame( 'installed_identity_verified', $plugin_result['code'] );
		self::assertSame( '', $plugin_result['headers']['Template'] );

		$theme_result = $this->resolve_target( $resolver, $this->declaration( 'theme', $bom_theme ) );
		self::assertSame( 'installed_identity_verified', $theme_result['code'] );

		$dup_plugin = $this->file( 'plugins/bom-dup/main.php', "\xEF\xBB\xBF" . $this->plugin_header() . "/**\n * Version: 9.9.9\n */\n" );
		self::assertSame( 'installed_header_ambiguous', $this->resolve_target( $resolver, $this->declaration( 'plugin', $dup_plugin ) )['code'] );
	}

	public function test_read_headers_rejects_ancestor_symlink_swap_after_resolve_location(): void {
		$plugin  = $this->file( 'plugins/swap-target/main.php', $this->plugin_header() );
		$outside = $this->file( 'outside/swap-target/main.php', $this->plugin_header( 'Description: Outside' ) );
		unset( $outside );

		$resolver = $this->resolver();
		$location = $resolver->resolve_location( $this->declaration( 'plugin', $plugin ) );
		self::assertSame( 'installed_location_verified', $location['code'] );
		self::assertIsString( $location['canonical_file'] ?? null );
		self::assertIsString( $location['containment_root'] ?? null );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move the registered directory away before replacing it with a symlink outside the root.
		self::assertTrue( rename( $this->root . '/plugins/swap-target', $this->root . '/moved-swap-target' ) );
		if ( ! symlink( $this->root . '/outside/swap-target', $this->root . '/plugins/swap-target' ) ) {
			self::markTestSkipped( 'Symlinks are unavailable on this platform.' );
		}

		$result = $resolver->read_headers( $location['file'], 'plugin', $location['canonical_file'], $location['containment_root'] );
		self::assertSame( 'installed_file_outside_root', $result['code'] );

		// Also verify canonical path drift fails closed with installed_file_changed.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink before restoring original directory.
		unlink( $this->root . '/plugins/swap-target' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore original directory for canonical-path mismatch check.
		self::assertTrue( rename( $this->root . '/moved-swap-target', $this->root . '/plugins/swap-target' ) );
		$changed = $resolver->read_headers( $location['file'], 'plugin', $this->root . '/plugins/other/main.php', $location['containment_root'] );
		self::assertSame( 'installed_file_changed', $changed['code'] );
	}

	public function test_read_headers_detects_duplicate_headers_when_wordpress_get_file_data_is_loaded(): void {
		$dup_version = $this->file( 'plugins/dup-version/main.php', $this->plugin_header( 'Version: 2.0.0' ) );
		$dup_uri     = $this->file( 'plugins/dup-uri/main.php', $this->plugin_header( 'Update URI: https://github.com/acme/other' ) );
		$script      = $this->root . '/wp-dup-header-probe.php';
		$facts_file  = $this->root . '/wp-dup-header-facts.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode exact fixture facts for an isolated process; WordPress JSON filters must not alter fixture bytes.
		$encoded = json_encode(
			array(
				'bootstrap'   => dirname( __DIR__ ) . '/bootstrap.php',
				'dup_uri'     => $dup_uri,
				'dup_version' => $dup_version,
				'plugins'     => $this->root . '/plugins',
				'themes'      => $this->root . '/themes',
			),
			JSON_THROW_ON_ERROR
		);
		$fixture = <<<'PHP'
<?php
function get_file_data( string $file, array $default_headers, string $context = '' ): array {
	unset( $context );
	$data = (string) file_get_contents( $file, false, null, 0, 8192 );
	$data = str_replace( "\r", "\n", $data );
	$out  = array();
	foreach ( $default_headers as $key => $label ) {
		if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $data, $match ) && '' !== trim( $match[1] ) ) {
			$out[ $key ] = trim( $match[1] );
		} else {
			$out[ $key ] = '';
		}
	}
	return $out;
}
$ran_facts             = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
$GLOBALS['wp_version'] = '6.8.0';
require $ran_facts['bootstrap'];
$ran_resolver = new \RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver( $ran_facts['plugins'], array(), array( $ran_facts['themes'] ), '8.2.0' );
echo json_encode(
	array(
		'dup_uri'     => $ran_resolver->read_headers( $ran_facts['dup_uri'], 'plugin' ),
		'dup_version' => $ran_resolver->read_headers( $ran_facts['dup_version'], 'plugin' ),
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script for get_file_data duplicate-header verification.
		file_put_contents( $script, $fixture );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact fixture input bytes for the native subprocess.
		file_put_contents( $facts_file, $encoded );
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $facts_file ), $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true, 64, JSON_THROW_ON_ERROR );
		self::assertSame( 'installed_header_ambiguous', $result['dup_version']['code'] );
		self::assertSame( 'https://github.com/acme/example', $result['dup_version']['raw_update_uri'] ?? null );
		self::assertSame( 'installed_header_ambiguous', $result['dup_uri']['code'] );
		self::assertArrayNotHasKey( 'raw_update_uri', $result['dup_uri'] );
	}

	public function test_installed_headers_accept_wordpress_prereleases_matching_core_compatibility(): void {
		$resolver = $this->resolver();
		$req_67   = $this->file( 'plugins/req-67/main.php', $this->plugin_header( 'Requires at least: 6.7' ) );
		$req_671  = $this->file( 'plugins/req-671/main.php', $this->plugin_header( 'Requires at least: 6.7.1' ) );
		$req_68   = $this->file( 'plugins/req-68/main.php', $this->plugin_header( 'Requires at least: 6.8' ) );
		foreach ( array( '6.7-RC1', '6.7-beta1-59000', '6.7-alpha-59000', '6.7-src' ) as $wp_version ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed controlled WordPress prerelease version for compatibility test.
			$GLOBALS['wp_version'] = $wp_version;
			self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( 'plugin', $req_67 ) )['code'], $wp_version );
			self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $req_671 ) )['code'], $wp_version );
			self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $req_68 ) )['code'], $wp_version );
		}
	}

	public function test_one_part_four_part_zero_and_malformed_installed_requirements(): void {
		$resolver = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ), '8.2.28' );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed controlled WordPress version for requirement compatibility checks.
		$GLOBALS['wp_version'] = '6.5.1';

		$one_part  = $this->file( 'plugins/one-part/main.php', $this->plugin_header( "Requires PHP: 8\nRequires at least: 6" ) );
		$four_part = $this->file( 'plugins/four-part/main.php', $this->plugin_header( "Requires PHP: 8.2.0.0\nRequires at least: 6.5.1.0" ) );
		self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( 'plugin', $one_part ) )['code'] );
		self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( 'plugin', $four_part ) )['code'] );

		$unmet_php = $this->file( 'plugins/unmet-php/main.php', $this->plugin_header( 'Requires PHP: 9' ) );
		$unmet_wp  = $this->file( 'plugins/unmet-wp/main.php', $this->plugin_header( 'Requires at least: 6.5.2.0' ) );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $unmet_php ) )['code'] );
		self::assertSame( 'installed_requirement_incompatible', $this->resolve_target( $resolver, $this->declaration( 'plugin', $unmet_wp ) )['code'] );

		$malformed_php = $this->file( 'plugins/malformed-php/main.php', $this->plugin_header( 'Requires PHP: >=8.2' ) );
		$malformed_wp  = $this->file( 'plugins/malformed-wp/main.php', $this->plugin_header( 'Requires at least: 6.5.1.1' ) );
		self::assertSame( 'installed_header_invalid', $this->resolve_target( $resolver, $this->declaration( 'plugin', $malformed_php ) )['code'] );
		self::assertSame( 'installed_header_invalid', $this->resolve_target( $resolver, $this->declaration( 'plugin', $malformed_wp ) )['code'] );
	}

	public function test_nested_theme_roots_select_deepest_root_and_verify_active_get_theme_root(): void {
		$nested_theme = $this->file( 'themes/vip/demo/style.css', $this->theme_header() );
		$parent_theme = $this->file( 'themes/demo/style.css', $this->theme_header() );
		$vip_theme    = $this->file( 'themes/vip/style.css', $this->theme_header() );
		$non_root     = $this->file( 'themes/group/demo/style.css', $this->theme_header() );
		symlink( $this->root . '/themes', $this->root . '/themes-alias' );

		// Both orders (including aliased parent first) select themes/vip for vip/demo/style.css, while vip/style.css resolves vip under parent.
		foreach ( array(
			array( $this->root . '/themes', $this->root . '/themes/vip' ),
			array( $this->root . '/themes/vip', $this->root . '/themes' ),
			array( $this->root . '/themes-alias', $this->root . '/themes/vip' ),
		) as $roots ) {
			$resolver = new InstalledPackageResolver( $this->root . '/plugins', array(), $roots );
			$nested   = $this->resolve_target( $resolver, $this->declaration( 'theme', $nested_theme ) );
			self::assertSame( array( 'installed_identity_verified', 'demo' ), array( $nested['code'], $nested['installed_package_identity'] ) );
			self::assertSame( 'installed_identity_verified', $this->resolve_target( $resolver, $this->declaration( 'theme', $parent_theme ) )['code'] );
			self::assertSame( 'vip', $this->resolve_target( $resolver, $this->declaration( 'theme', $vip_theme ) )['installed_package_identity'] );
			self::assertSame( 'theme_nested_identity_unsupported', $this->resolve_target( $resolver, $this->declaration( 'theme', $non_root ) )['code'] );
		}

		// Two distinct symlink aliases to the exact same real theme directory remain ambiguous.
		symlink( $this->root . '/themes/vip', $this->root . '/alias-a' );
		symlink( $this->root . '/themes/vip', $this->root . '/alias-b' );
		$ambiguous = new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/alias-a', $this->root . '/alias-b' ) );
		self::assertSame( 'installed_file_root_ambiguous', $this->resolve_target( $ambiguous, $this->declaration( 'theme', $nested_theme ) )['code'] );

		// Subprocess with get_theme_root($slug) verifies per-slug shadow check, symlink-alias dedup, and empty-global fallback.
		$script     = $this->root . '/theme-root-probe.php';
		$facts_file = $this->root . '/theme-root-facts.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode exact fixture facts for an isolated process.
		$encoded = json_encode(
			array(
				'bootstrap'    => dirname( __DIR__ ) . '/bootstrap.php',
				'runtime'      => dirname( __DIR__, 2 ) . '/runtime.php',
				'plugins'      => $this->root . '/plugins',
				'parent_root'  => $this->root . '/themes',
				'vip_root'     => $this->root . '/themes/vip',
				'vip_alias'    => $this->root . '/alias-a',
				'parent_theme' => $parent_theme,
				'nested_theme' => $nested_theme,
			),
			JSON_THROW_ON_ERROR
		);
		$fixture = <<<'PHP'
<?php
$facts = json_decode( (string) file_get_contents( $argv[1] ), true, 64, JSON_THROW_ON_ERROR );
$GLOBALS['ran_slug_root']    = $facts['vip_root'];
$GLOBALS['ran_default_root'] = $facts['parent_root'];
function get_theme_root( string $stylesheet = '' ): string { return 'demo' === $stylesheet ? $GLOBALS['ran_slug_root'] : $GLOBALS['ran_default_root']; }
require $facts['bootstrap'];
$resolver = new \RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver( $facts['plugins'], array(), array( $facts['parent_root'], $facts['vip_root'] ) );
$active   = $resolver->resolve_location( array( 'target_type' => 'theme', 'installed_file' => $facts['nested_theme'] ) );
$shadowed = $resolver->resolve_location( array( 'target_type' => 'theme', 'installed_file' => $facts['parent_theme'] ) );
// Verify runtime.php dedup (alias already in $wp_theme_directories + canonical get_theme_root()) and empty-$wp_theme_directories fallback.
$GLOBALS['ran_default_root']     = $facts['vip_root'];
$GLOBALS['wp_theme_directories'] = array( $facts['vip_alias'] );
$GLOBALS['wp_version']           = '6.8.0';
$GLOBALS['wpdb']                 = new class { public string $options = 'wp_options'; public string $sitemeta = 'wp_sitemeta'; public string $base_prefix = 'wp_'; };
$GLOBALS['ran_hooks']            = array();
function add_filter( string $h, callable $c, int $p = 10, int $a = 1 ): bool { unset( $a ); $GLOBALS['ran_hooks'][ $h ][ $p ][] = $c; return true; }
function add_action( string $h, callable $c, int $p = 10, int $a = 1 ): bool { return add_filter( $h, $c, $p, $a ); }
function is_admin(): bool { return false; }
function doing_action( ?string $h = null ): bool { unset( $h ); return false; }
function did_action( string $h ): int { unset( $h ); return 0; }
function get_current_network_id(): int { return 1; }
define( 'WP_PLUGIN_DIR', $facts['plugins'] );
define( 'FS_METHOD', 'direct' );
$reg   = require dirname( $facts['runtime'] ) . '/bootstrap.php';
$h1    = $reg->theme( $facts['nested_theme'], 'acme/demo', '1' );
$h1->register();
foreach ( $GLOBALS['ran_hooks']['after_setup_theme'][ PHP_INT_MAX ] ?? array() as $cb ) { $cb(); }
$s1 = $h1->status();
$GLOBALS['wp_theme_directories'] = array();
$h2 = $reg->theme( $facts['nested_theme'], 'acme/demo', '1' );
$h2->register();
$s2 = $h2->status();
echo json_encode( array( 'active' => array( $active['code'], $active['installed_package_identity'] ?? null ), 'shadowed' => $shadowed['code'], 'dedup' => array( $s1['code'] ?? null, $s1['state'] ?? null ), 'fallback' => array( $s2['code'] ?? null, $s2['state'] ?? null ) ), JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated theme-root verification script and fixture JSON.
		file_put_contents( $script, $fixture );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write fixture JSON for isolated process.
		file_put_contents( $facts_file, $encoded );
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run theme-root subprocess with get_theme_root() stub.
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $facts_file ) . ' 2>&1', $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$res = json_decode( implode( "\n", $output ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame( array( 'installed_location_verified', 'demo' ), $res['active'] );
		self::assertSame( 'installed_file_outside_root', $res['shadowed'] );
		self::assertSame( array( 'target_active', 'active' ), $res['dedup'] );
		self::assertSame( array( 'target_active', 'active' ), $res['fallback'] );
	}

	/**
	 * @param array<string,mixed> $declaration
	 * @return array<string,mixed>
	 */
	private function resolve_target( InstalledPackageResolver $resolver, array $declaration ): array {
		$location = $resolver->resolve_location( $declaration );
		if ( 'installed_location_verified' !== $location['code'] ) {
			return $location;
		}
		$headers = $resolver->read_headers( $location['file'], $declaration['target_type'], $location['canonical_file'], $location['containment_root'] );
		if ( 'installed_header_verified' !== $headers['code'] ) {
			return $headers;
		}
		return array_merge( $location, $headers, array( 'code' => 'installed_identity_verified' ) );
	}

	private function resolver(): InstalledPackageResolver {
		return new InstalledPackageResolver( $this->root . '/plugins', array(), array( $this->root . '/themes' ) ); }
	/** @return array<string,mixed> */ private function declaration( string $type, string $file ): array {
		return array(
			'target_type'    => $type,
			'installed_file' => $file,
		); }
	private function plugin_header( string $extra = '' ): string {
		$extra = trim( $extra, "\r\n" );
		return "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n" . ( '' === $extra ? '' : $extra . "\n" ) . "*/\n"; }
	private function theme_header( string $extra = '' ): string {
		return "/*\nTheme Name: Example\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/example\n" . $extra . "\n*/\n"; }
	private function file( string $relative, string $contents ): string {
		$path = $this->root . '/' . $relative;
		if ( ! is_dir( dirname( $path ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for installed-package lifecycle fixtures with the specified permissions.
			mkdir( dirname( $path ), 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for installed-package lifecycle fixtures; WordPress helpers would alter the boundary under test.
		} file_put_contents( $path, $contents );
		return $path; }
	private function remove( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			if ( file_exists( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
				unlink( $path );
			} return;
		}
		$fixture_entries = scandir( $path );
		foreach ( $fixture_entries ? $fixture_entries : array() as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$this->remove( $path . '/' . $name );
			}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		} rmdir( $path ); }
}
