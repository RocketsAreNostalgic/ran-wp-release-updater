<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Documentation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ReadmeExamplesTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/readme-examples-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for executable documentation fixtures with the specified permissions.
		mkdir( $this->root . '/plugins/example-plugin/vendor/rocketsarenostalgic', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for executable documentation fixtures with the specified permissions.
		mkdir( $this->root . '/themes/example-theme/vendor/rocketsarenostalgic', 0700, true );
		symlink( dirname( __DIR__, 2 ), $this->root . '/plugins/example-plugin/vendor/rocketsarenostalgic/wp-release-updater' );
		symlink( dirname( __DIR__, 2 ), $this->root . '/themes/example-theme/vendor/rocketsarenostalgic/wp-release-updater' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for executable documentation fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $this->root . '/plugins/example-plugin/example-plugin.php', "<?php\n/*\nPlugin Name: Example Plugin\nVersion: 1.2.3\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/acme/example-plugin\n*/\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for executable documentation fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $this->root . '/themes/example-theme/style.css', "/*\nTheme Name: Example Theme\nVersion: 1.2.3\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/acme/example-theme\n*/\n" );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$workspace = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/';
		if ( ! str_starts_with( $this->root, $workspace . 'readme-examples-' ) || ! is_dir( $this->root ) ) {
			return;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->root, RecursiveDirectoryIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		rmdir( $this->root );
	}

	public function test_public_documentation_php_examples_execute(): void {
		$examples = $this->php_examples();
		self::assertCount( 3, $examples, 'Update this proof when materially changing the README public examples.' );
		self::assertStringContainsString( 'Plugin Name: Example Plugin', $examples[0] );
		self::assertStringContainsString( '$registrar->plugin(', $examples[1] );
		self::assertStringContainsString( 'json_manifest(', $examples[2] );

		$this->assert_script( 'header.php', $examples[0], 'echo json_encode(["header" => true]);', array( 'header' => true ) );
		$this->assert_plugin( $examples[1], false, false, true );
		$this->assert_custom_plugin( $examples[2], 'https://releases.example.com/acme/example-plugin', false, false, 'manifest', true );

		$integration = $this->php_fences( dirname( __DIR__, 2 ) . '/docs/integration.md' );
		self::assertCount( 5, $integration, 'Integration guide examples changed without updating their executable proof.' );
		self::assertStringContainsString( '$registrar->plugin(', $integration[0] );
		self::assertStringContainsString( '$registrar->theme(', $integration[1] );
		self::assertStringContainsString( 'EXAMPLE_PLUGIN_GITHUB_TOKEN', $integration[2] );
		self::assertStringContainsString( 'ran_wp_release_updater_package_details_v1', $integration[3] );
		self::assertStringContainsString( '$release_updater->status()', $integration[4] );
		$this->assert_plugin( $integration[0], false, false, true );
		$this->assert_theme( $integration[1], true );
		$this->assert_plugin( $integration[2], true );
		$this->assert_details_filter_example( $integration[3] );
		$this->assert_status_methods( $integration[0], $integration[4], true );

		$other_hosts = $this->php_fences( dirname( __DIR__, 2 ) . '/docs/other-hosts.md' );
		self::assertCount( 3, $other_hosts, 'Other-hosts guide examples changed without updating their executable proof.' );
		self::assertStringContainsString( 'json_manifest(', $other_hosts[0] );
		$this->assert_custom_plugin( $other_hosts[0], 'https://releases.example.com/acme/example-plugin', true, false, 'manifest', true );
		self::assertStringContainsString( 'with_allow_mutable_automatic_updates( true )', $other_hosts[1] );
		self::assertStringContainsString( "update_policy: 'automatic'", $other_hosts[1] );
		$this->assert_custom_plugin( "\$registrar = require __DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';\n" . $other_hosts[1], 'https://releases.example.com/acme/example-plugin', true, true, 'manifest', false, 'pkg-example-plugin' );
		self::assertStringContainsString( 'with_source(', $other_hosts[2] );
		$this->assert_custom_plugin( $other_hosts[2], 'https://releases.example.com/acme/example-plugin', true, false, 'object', false, 'pkg-example-plugin' );

		$controlling = $this->php_fences( dirname( __DIR__, 2 ) . '/docs/controlling-updates.md' );
		self::assertCount( 7, $controlling, 'Controlling-updates guide examples changed without updating their executable proof.' );
		self::assertStringContainsString( 'ran_wp_release_updater_check_releases_v1', $controlling[0] );
		self::assertStringContainsString( 'ran_wp_release_updater_refresh_target_v1', $controlling[1] );
		self::assertStringContainsString( 'ran_wp_release_updater_offer_release_v1', $controlling[2] );
		self::assertStringContainsString( 'ran_wp_release_updater_install_exact_release_v1', $controlling[3] );
		self::assertStringContainsString( 'with_operation_guard(', $controlling[4] );
		self::assertStringContainsString( 'with_native_mutation_callbacks(', $controlling[5] );
		self::assertStringContainsString( 'with_descriptor_admission', $controlling[6] );
		self::assertStringContainsString( 'IdentityDescriptor', $controlling[6] );

		$this->assert_script(
			'check-releases.php',
			'function apply_filters(string $hook, mixed ...$args): array { return ["hook"=>$hook,"arguments"=>$args]; }' . "\n" . $controlling[0],
			'echo json_encode($report);',
			array(
				'hook'      => 'ran_wp_release_updater_check_releases_v1',
				'arguments' => array( null, 'plugin', 'package/package.php' ),
			)
		);
		$this->assert_script(
			'refresh-target.php',
			'function apply_filters(string $hook, mixed ...$args): array { return ["hook"=>$hook,"arguments"=>$args]; }' . "\n" . $controlling[1],
			'echo json_encode($report);',
			array(
				'hook'      => 'ran_wp_release_updater_refresh_target_v1',
				'arguments' => array( null, 'plugin', 'package/package.php' ),
			)
		);
		$this->assert_script(
			'offer-release.php',
			'function apply_filters(string $hook, mixed ...$args): array { return ["hook"=>$hook,"arguments"=>$args]; }'
				. '$release_identity="301";$tag="v2.0.0";$older_intended=false;' . "\n" . $controlling[2],
			'echo json_encode($report);',
			array(
				'hook'      => 'ran_wp_release_updater_offer_release_v1',
				'arguments' => array( null, 'plugin', 'package/package.php', '301', 'v2.0.0', false ),
			)
		);
		$this->assert_script(
			'exact-install.php',
			'function apply_filters(string $hook, mixed ...$args): array { return ["hook"=>$hook,"arguments"=>$args]; }'
				. '$release_identity="301";$tag="v2.0.0";$listed_version="2.0.0";$older_intended=false;'
				. '$artifact_identity="55";$artifact_sha256=str_repeat("a",64);$installed_version="1.2.3";' . "\n"
				. $controlling[3],
			'echo json_encode($report);',
			array(
				'hook'      => 'ran_wp_release_updater_install_exact_release_v1',
				'arguments' => array(
					null,
					'plugin',
					'package/package.php',
					'301',
					'v2.0.0',
					'2.0.0',
					false,
					array(
						'artifact_identity' => '55',
						'artifact_sha256'   => str_repeat( 'a', 64 ),
						'installed_version' => '1.2.3',
					),
				),
			)
		);
		$this->assert_script(
			'guard-and-lock.php',
			'function my_manager_is_active(): bool { return true; }'
				. '$registrar = require __DIR__ . "/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php";'
				. '$operation_allowed = static fn (): bool => true;'
				. '$begin = static fn (string $t, string $i): string => "owner-1";'
				. '$complete = static function (string $o, string $t, string $i, string $out): void {};' . "\n"
				. $controlling[4] . "\n" . $controlling[5],
			'$target = ["provider" => "github", "plugin_file" => __DIR__ . "/example-plugin.php", "repository" => "acme/example-plugin", "repository_id" => "123456789"];'
				. 'echo json_encode(["guarded" => $guarded->plugin(...$target)->register(), "locked" => $locked->plugin(...$target)->register()]);',
			array(
				'guarded' => true,
				'locked'  => true,
			)
		);
		$this->assert_plugin( $controlling[6], false, true );
	}

	private function json_fence( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
		$guide = file_get_contents( $file );
		self::assertIsString( $guide );
		if ( 1 !== preg_match( '/^```json\n(.*?)^```$/ms', $guide, $match ) ) {
			self::fail( 'The guide needs one JSON example.' );
		}
		return $match[1];
	}

	private function assert_custom_plugin( string $example, string $update_uri, bool $run_full_flow, bool $automatic = false, string $kind = 'manifest', bool $inferred_repo = false, string $manifest_package_id = 'example-plugin' ): void {
		$header = '/* Plugin Name: Example Plugin' . "\n" . 'Version: 1.2.3' . "\n" . 'Update URI: ' . $update_uri . "\n" . '*/';
		$stubs  = 'final class WP_Error {}'
			. 'function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }'
			. 'function wp_http_validate_url(string $u): string { return $u; }'
			. 'function get_filesystem_method(): string { return "direct"; }'
			. 'function wp_tempnam(string $n): string|false { $p = tempnam(sys_get_temp_dir(), "oh-"); if (is_string($p)) { chmod($p, 0600); } return $p; }'
			. 'function wp_remote_retrieve_response_code(array $r): int|string { return $r["response"]["code"]; }'
			. 'function wp_remote_retrieve_header(array $r, string $n): mixed { return $r["headers"][strtolower($n)] ?? null; }'
			. 'function wp_remote_retrieve_body(array $r): string { return $r["body"] ?? ""; }'
			. 'function wp_safe_remote_get(string $url, array $args): array|WP_Error {'
			. '  $GLOBALS["oh_requests"][] = ["url" => $url, "headers" => $args["headers"] ?? [], "redirection" => $args["redirection"] ?? null];'
			. '  if (str_contains($url, "releases.json")) {'
			. '    return ["response" => ["code" => 200], "headers" => ["etag" => "\"v2\""], "body" => $GLOBALS["oh_manifest"]];'
			. '  }'
			. '  if (isset($args["filename"])) {'
			. '    file_put_contents($args["filename"], $GLOBALS["oh_zip_bytes"]);'
			. '    chmod($args["filename"], 0600);'
			. '    return ["response" => ["code" => 200], "headers" => [], "body" => ""];'
			. '  }'
			. '  return new WP_Error();'
			. '}';
		$tail   = '$before = readmeSnapshot($registrar); runAfterSetupTheme();';
		if ( $run_full_flow ) {
			$release_source_expr = 'object' === $kind
				? '$registrar->with_source($source)->releases(package_type: "plugin", repository: "acme/example-plugin", repository_id: "' . $manifest_package_id . '")'
				: '$registrar->json_manifest(manifest_url: "https://releases.example.com/acme/example-plugin/releases.json", allowed_download_origins: ["https://cdn.example.com"])->releases(package_type: "plugin", repository: "acme/example-plugin", repository_id: "' . $manifest_package_id . '")';
			$tail               .= '$zip_path = sys_get_temp_dir() . "/custom-release.zip";'
				. '$zip = new ZipArchive(); $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);'
				. '$zip->addFromString("example-plugin/example-plugin.php", "<?php\n/*\nPlugin Name: Example Plugin\nVersion: 2.0.0\nUpdate URI: https://releases.example.com/acme/example-plugin\nRequires at least: 6.5\nRequires PHP: 8.2\n*/");'
				. '$zip->close(); $GLOBALS["oh_zip_bytes"] = file_get_contents($zip_path); unlink($zip_path);'
				. '$sha = hash("sha256", $GLOBALS["oh_zip_bytes"]);'
				. '$manifest = json_decode(' . "<<<'JSON'\n" . $this->json_fence( dirname( __DIR__, 2 ) . '/docs/other-hosts.md' ) . "JSON\n" . ', true, 512, JSON_THROW_ON_ERROR);'
				. '$manifest["package_id"] = "' . $manifest_package_id . '";'
				. '$manifest["releases"][0]["size"] = strlen($GLOBALS["oh_zip_bytes"]); $manifest["releases"][0]["sha256"] = $sha;'
				. '$GLOBALS["oh_manifest"] = json_encode($manifest, JSON_THROW_ON_ERROR);'
				. 'putenv("EXAMPLE_RELEASE_TOKEN=test-bearer-token");'
				. '$update_offer = null;'
				. 'foreach ($GLOBALS["readme_hooks"] as $h) {'
				. '  if ("update_plugins_releases.example.com" === $h["hook"]) {'
				. '    $update_offer = ($h["callback"])(false, ["Version" => "1.2.3", "UpdateURI" => "https://releases.example.com/acme/example-plugin"], "example-plugin/example-plugin.php", []);'
				. '  }'
				. '}'
				. '$rel_source = ' . $release_source_expr . ';'
				. '$listed = $rel_source->list();'
				. '$inspected = $rel_source->inspect("rel-200", "v2.0.0");'
				. '$acquired = $rel_source->acquire("rel-200", "v2.0.0", $inspected["value"]["fingerprint"] ?? null);'
				. '$discarded = $acquired["ok"] ? $acquired["value"]["artifact"]->discard() : false;'
				. '$manifest_auth = array_values(array_unique(array_map(static fn(array $r): ?string => $r["headers"]["Authorization"] ?? null, array_filter($GLOBALS["oh_requests"] ?? [], static fn(array $r): bool => str_contains($r["url"], "releases.json")))));'
				. '$cdn_auth = array_values(array_unique(array_map(static fn(array $r): ?string => $r["headers"]["Authorization"] ?? null, array_filter($GLOBALS["oh_requests"] ?? [], static fn(array $r): bool => str_contains($r["url"], "cdn.example.com")))));'
				. '$broker = $GLOBALS["ran_wp_release_updater_v1_broker_p16"];'
				. 'echo json_encode(["before" => $before, "registered" => isset($release_updater) ? $release_updater->register() : true, "status" => isset($release_updater) ? $release_updater->status() : $broker->target_status(1), "diagnostics" => isset($release_updater) ? $release_updater->diagnostics() : $broker->target_diagnostics(1),'
				. '  "offer_version" => $update_offer["version"] ?? null, "offer_automatic" => $update_offer["autoupdate"] ?? null, "listed_ok" => $listed["ok"], "inspected_ok" => $inspected["ok"], "acquired_ok" => $acquired["ok"], "discarded" => $discarded,'
				. '  "manifest_auth" => $manifest_auth, "cdn_auth" => $cdn_auth,'
				. '  "redirections" => array_values(array_unique(array_column($GLOBALS["oh_requests"] ?? [], "redirection")))]);';
		} else {
			$tail .= '$broker = $GLOBALS["ran_wp_release_updater_v1_broker_p16"]; echo json_encode(["before" => $before, "registered" => isset($release_updater) ? $release_updater->register() : true, "status" => isset($release_updater) ? $release_updater->status() : $broker->target_status(1), "diagnostics" => isset($release_updater) ? $release_updater->diagnostics() : $broker->target_diagnostics(1)]);';
		}
		$result = $this->execute_example( 'example-plugin.php', $header . "\n" . $stubs . "\n" . $example . "\n" . $tail, $this->root . '/plugins/example-plugin' );
		self::assertTrue( $result['registered'] );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['diagnostics']['state'] );
		$this->assert_activation_ordering( $result, 'plugin', 'example-plugin.php', $inferred_repo ? null : 'acme/example-plugin' );
		if ( $run_full_flow ) {
			self::assertSame( '2.0.0', $result['offer_version'] );
			self::assertSame( $automatic, $result['offer_automatic'] );
			self::assertTrue( $result['listed_ok'] );
			self::assertTrue( $result['inspected_ok'] );
			self::assertTrue( $result['acquired_ok'] );
			self::assertTrue( $result['discarded'] );
			if ( 'manifest' === $kind ) {
				self::assertContains( 'Bearer test-bearer-token', $result['manifest_auth'], 'Private json_manifest() example must send Bearer auth to manifest origin.' );
				self::assertSame( array( null ), $result['cdn_auth'], 'Cross-origin CDN downloads must never receive Bearer auth.' );
			}
			self::assertSame( array( 0 ), $result['redirections'] );
		}
	}

	public function test_public_guides_stay_forward_looking_and_link_the_durable_documentation_set(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
		$readme = file_get_contents( $root . '/README.md' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
		$contributing = file_get_contents( $root . '/CONTRIBUTING.md' );
		$guides       = array(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'architecture'         => file_get_contents( $root . '/docs/architecture.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'controlling-updates'  => file_get_contents( $root . '/docs/controlling-updates.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'failure-codes'        => file_get_contents( $root . '/docs/failure-codes.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'integration'          => file_get_contents( $root . '/docs/integration.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'other-hosts'          => file_get_contents( $root . '/docs/other-hosts.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'release-sources'      => file_get_contents( $root . '/docs/release-sources.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'testing'              => file_get_contents( $root . '/docs/testing.md' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
			'testing-on-wordpress' => file_get_contents( $root . '/docs/testing-on-wordpress.md' ),
		);
		self::assertIsString( $readme );
		self::assertIsString( $contributing );
		foreach ( $guides as $guide ) {
			self::assertIsString( $guide );
		}
		self::assertDoesNotMatchRegularExpression( '/\\bProtocol\\s+\\d+\\b|ran\\/wp-github-release-updater|\\blegacy\\b/i', $readme );
		self::assertDoesNotMatchRegularExpression( '/ran\\/wp-github-release-updater|\\blegacy\\b|adjacent worktree/i', $contributing );
		foreach ( $guides as $guide ) {
			self::assertIsString( $guide );
			self::assertDoesNotMatchRegularExpression( '/\\bProtocol\\s+\\d+\\b|ran\\/wp-github-release-updater|adjacent worktree/i', $guide );
		}
		foreach ( array( 'integration', 'other-hosts', 'release-sources', 'controlling-updates', 'failure-codes', 'architecture', 'testing', 'testing-on-wordpress' ) as $name ) {
			self::assertStringContainsString( 'docs/' . $name . '.md', $readme );
			self::assertFileExists( $root . '/docs/' . $name . '.md' );
		}
		foreach ( array( 'provider-architecture.md', 'release-management.md', 'runtime-compatibility.md', 'wordpress-integration.md', 'updater-family-architecture.md' ) as $obsolete ) {
			self::assertFileDoesNotExist( $root . '/docs/' . $obsolete );
		}
		$registrar = require $root . '/bootstrap.php';
		foreach ( array( 'plugin', 'theme' ) as $method ) {
			$parameter = ( new \ReflectionMethod( $registrar, $method ) )->getParameters()[7];
			self::assertSame( 'maximum_artifact_bytes', $parameter->getName(), $method );
			self::assertTrue( $parameter->isDefaultValueAvailable(), $method );
			self::assertSame( 52_428_800, $parameter->getDefaultValue(), $method );
		}
		self::assertStringContainsString( 'maximum_artifact_bytes', $readme );
		self::assertStringContainsString( '52,428,800 bytes', $readme );
	}

	public function test_release_source_examples_execute_through_the_public_bootstrap(): void {
		$script = dirname( __DIR__, 2 ) . '/tests/Integration/release-source-consumer-proof.php';
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'happy', 'liveness', 'discard' ) as $scenario ) {
				$command = $this->child_php_command( $script, array( $type, $scenario ) );
				$output  = array();
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
				exec( $command, $output, $status );
				self::assertSame( 0, $status, implode( "\n", $output ) );
				$result = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
				self::assertSame( $type, $result['type'] );
				self::assertSame( $scenario, $result['scenario'] );
				self::assertSame( 'runtime_not_ready', $result['before'] );
				self::assertSame( 3, $result['credential_operations'] );
				self::assertSame(
					array(
						'requests' => 1,
						'zips'     => 0,
					),
					$result['http']['list']
				);
				self::assertSame(
					array(
						'requests' => 4,
						'zips'     => 1,
					),
					$result['http']['inspect']
				);
				self::assertSame(
					array(
						'requests' => 4,
						'zips'     => 1,
					),
					$result['http']['acquire']
				);
			}
		}
	}

	public function test_release_source_listing_guide_executes_against_the_public_source(): void {
		$example = $this->php_fences( dirname( __DIR__, 2 ) . '/docs/release-sources.md' )[0] ?? '';
		self::assertStringContainsString( '$registrar->releases(', $example );
		self::assertStringContainsString( 'instanceof \\WP_Filesystem_Direct', $example );
		// The proof runs without an installed vendor directory, so load this repository's own bootstrap.
		$replacement_count = 0;
		$example           = str_replace(
			"__DIR__ . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php'",
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a controlled fixture path as a PHP literal for the isolated child script; this is not debug output.
			var_export( dirname( __DIR__, 2 ) . '/bootstrap.php', true ),
			$example,
			$replacement_count
		);
		self::assertSame( 1, $replacement_count, 'The listing example must load the updater bootstrap exactly once.' );
		$this->assert_release_source_fence( 'plugin', 'fence-list', $example );
	}

	public function test_release_source_acquisition_guide_executes_against_the_public_source(): void {
		$fences  = $this->php_fences( dirname( __DIR__, 2 ) . '/docs/release-sources.md' );
		$matches = array_values(
			array_filter(
				$fences,
				static fn( string $fence ): bool => str_contains( $fence, '$source->acquire(' )
			)
		);
		self::assertCount( 1, $matches, 'The release-source guide must have one executable acquisition example.' );
		self::assertStringContainsString( 'new \\RuntimeException', $matches[0] );
		self::assertStringContainsString( 'finally {', $matches[0] );
		$this->assert_release_source_fence( 'plugin', 'fence-acquire', $matches[0] );
	}

	public function test_release_fence_cannot_pass_when_its_callback_does_no_operation(): void {
		$script = dirname( __DIR__, 2 ) . '/tests/Integration/release-source-consumer-proof.php';
		$fence  = '$source = $registrar->releases(provider: "github", package_type: "plugin", repository: "acme/consumer", repository_id: "99"); add_action("init", static function (): void {});';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Carry exact repository documentation-fence bytes through the escaped CLI argument; this is a controlled test payload.
		$command = $this->child_php_command( $script, array( 'plugin', 'fence-list', base64_encode( $fence ) ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertNotSame( 0, $status, 'A release fence without an operation must fail its proof.' );
	}

	/** @return list<string> */
	private function php_examples(): array {
		return $this->php_fences( dirname( __DIR__, 2 ) . '/README.md' );
	}

	/** @return list<string> */
	private function php_fences( string $path ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for executable documentation fixtures without requiring WordPress filesystem initialization.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );
		preg_match_all( '/```php\\n(.*?)\\n```/s', $contents, $matches );
		return $matches[1];
	}

	private function assert_release_source_fence( string $type, string $scenario, string $fence ): void {
		$script = dirname( __DIR__, 2 ) . '/tests/Integration/release-source-consumer-proof.php';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Carry exact repository documentation-fence bytes through the escaped CLI argument; this is a controlled test payload.
		$command = $this->child_php_command( $script, array( $type, $scenario, base64_encode( $fence ) ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( $scenario, $result['scenario'] );
	}

	/** @param list<string> $arguments */
	private function child_php_command( string $script, array $arguments ): string {
		$command             = escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->root );
		$extension_directory = ini_get( 'extension_dir' );
		$zip_library         = is_string( $extension_directory ) ? $extension_directory . DIRECTORY_SEPARATOR . ( DIRECTORY_SEPARATOR === '\\' ? 'php_zip.dll' : 'zip.so' ) : '';
		if ( extension_loaded( 'zip' ) && is_file( $zip_library ) ) {
			$command .= ' -d extension=' . escapeshellarg( $zip_library );
		}
		$command .= ' ' . escapeshellarg( $script );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}
		return $command;
	}

	private function assert_plugin( string $example, bool $is_private, bool $expects_descriptor_admission = false, bool $inferred_repo = false ): void {
		if ( $is_private ) {
			$needle            = "static fn (): ?string => getenv('EXAMPLE_PLUGIN_GITHUB_TOKEN') ?: null";
			$replacement_count = 0;
			$instrumented      = str_replace(
				$needle,
				'static function (): ?string { ++$GLOBALS[\'readme_credential_calls\']; return \'secret\'; }',
				$example,
				$replacement_count
			);
			self::assertSame( 1, $replacement_count, 'Credential example instrumentation must match exactly once.' );
			$example = '$registrar = require __DIR__ . \'/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php\';' . "\n\n" . $instrumented;
		}
		$body   = $this->plugin_header() . "\n" . $example . "\n"
			. '$broker=$GLOBALS["ran_wp_release_updater_v1_broker_p16"];$before=readmeSnapshot($registrar);$refresh=isset($release_updater)?$release_updater->refresh():$broker->refresh_target(1);'
			. 'runAfterSetupTheme();$submissions=(new ReflectionProperty($broker,"submissions"))->getValue($broker);echo json_encode(["before"=>$before,"registered"=>isset($release_updater)?$release_updater->register():true,"status"=>isset($release_updater)?$release_updater->status():$broker->target_status(1),"diagnostics"=>isset($release_updater)?$release_updater->diagnostics():$broker->target_diagnostics(1),"refresh"=>$refresh,"credential_calls"=>$GLOBALS["readme_credential_calls"],"descriptor_admission"=>is_callable($submissions[1]["declaration"]["descriptor_admission"]??null)]);';
		$result = $this->execute_example( 'example-plugin.php', $body, $this->root . '/plugins/example-plugin' );
		self::assertTrue( $result['registered'] );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['diagnostics']['state'] );
		self::assertIsBool( $result['refresh'] );
		self::assertSame( 0, $result['credential_calls'] );
		self::assertSame( $expects_descriptor_admission, $result['descriptor_admission'] );
		$this->assert_activation_ordering( $result, 'plugin', 'example-plugin.php', $inferred_repo ? null : 'acme/example-plugin' );
	}

	private function assert_theme( string $example, bool $inferred_repo = false ): void {
		$body   = $example . "\n"
			. '$before=readmeSnapshot($registrar);runAfterSetupTheme();echo json_encode(["before"=>$before,"registered"=>$release_updater->register(),"status"=>$release_updater->status(),"diagnostics"=>$release_updater->diagnostics()]);';
		$result = $this->execute_example( 'active-theme.php', $body, $this->root . '/themes/example-theme' );
		self::assertTrue( $result['registered'] );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['diagnostics']['state'] );
		$this->assert_activation_ordering( $result, 'theme', 'example-theme/style.css', $inferred_repo ? null : 'acme/example-theme' );
	}

	private function assert_status_methods( string $registration, string $example, bool $inferred_repo = false ): void {
		$body   = $this->plugin_header() . "\n" . $registration . "\n"
			. '$before=readmeSnapshot($registrar);runAfterSetupTheme();' . "\n" . $example . "\n" . 'echo json_encode(["before"=>$before,"status"=>$release_updater->status(),"diagnostics"=>$release_updater->diagnostics(),"refresh"=>$release_updater->refresh()]);';
		$result = $this->execute_example( 'example-plugin.php', $body, $this->root . '/plugins/example-plugin' );
		self::assertSame( 'target_active', $result['status']['code'] );
		self::assertSame( 'active', $result['diagnostics']['state'] );
		self::assertIsBool( $result['refresh'] );
		$this->assert_activation_ordering( $result, 'plugin', 'example-plugin.php', $inferred_repo ? null : 'acme/example-plugin' );
	}

	private function assert_details_filter_example( string $example ): void {
		$tail   = 'function plugins_url(string $p = ""): string { return "https://site.example/wp-content/plugins/" . ltrim($p, "/"); }'
			. 'function apply_filters(string $tag, mixed $val, mixed ...$args): mixed { foreach ($GLOBALS["readme_hooks"] as $h) { if ($h["hook"] === $tag) { $val = ($h["callback"])($val, ...$args); } } return $val; }'
			. '$d = (object) ["sections" => []];'
			. '$own = apply_filters("ran_wp_release_updater_package_details_v1", clone $d, ["package_file" => "acme/acme.php"]);'
			. '$other = apply_filters("ran_wp_release_updater_package_details_v1", clone $d, ["package_file" => "other/other.php"]);'
			. 'echo json_encode(["own_faq" => isset($own->sections["faq"]), "own_icon" => $own->icons["1x"] ?? null, "other_faq" => isset($other->sections["faq"])]);';
		$result = $this->execute_example( 'details-filter.php', $example . "\n" . $tail, $this->root . '/plugins/example-plugin' );
		self::assertTrue( $result['own_faq'] );
		self::assertSame( 'https://site.example/wp-content/plugins/acme/icon-128.png', $result['own_icon'] );
		self::assertFalse( $result['other_faq'] );
	}


	/** @param array<string,mixed> $expected */
	private function assert_script( string $name, string $example, string $tail, array $expected ): void {
		self::assertSame( $expected, $this->execute_example( $name, $example . "\n" . $tail, $this->root . '/plugins/example-plugin' ) );
	}

	private function plugin_header(): string {
		return '/* Plugin Name: Example Plugin' . "\n" . 'Version: 1.2.3' . "\n" . 'Update URI: https://github.com/acme/example-plugin' . "\n" . '*/';
	}

	/** @param array<string,mixed> $result */
	private function assert_activation_ordering( array $result, string $type, string $file, ?string $repository ): void {
		self::assertSame( 'collecting', $result['before']['broker']['state'] );
		self::assertSame( 1, $result['before']['broker']['submission_count'] );
		self::assertSame(
			array(
				array(
					'hook'     => 'after_setup_theme',
					'priority' => PHP_INT_MAX,
				),
			),
			$result['before']['schedule']
		);
		self::assertSame( $type, $result['before']['declaration']['target_type'] );
		self::assertStringEndsWith( '/' . $file, $result['before']['declaration']['installed_file'] );
		self::assertSame( $repository, $result['before']['declaration']['repository_locator'] );
	}

	/** @return array<string,mixed> */
	private function execute_example( string $name, string $body, string $directory ): array {
		$file   = $directory . '/' . $name;
		$body   = str_replace( '<?php', '', $body );
		$prefix = '<?php '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. 'define("WP_PLUGIN_DIR", ' . var_export( $this->root . '/plugins', true ) . ');'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$GLOBALS["readme_hooks"]=[];$GLOBALS["readme_credential_calls"]=0;$GLOBALS["wpdb"]=new stdClass();$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wp_theme_directories"]=[' . var_export( $this->root . '/themes', true ) . '];'
			. 'function add_filter(string $hook,mixed $callback,int $priority=10,int $arguments=1):void{$GLOBALS["readme_hooks"][]=["hook"=>$hook,"callback"=>$callback,"priority"=>$priority];}'
			. 'function add_action(string $hook,mixed $callback,int $priority=10,int $arguments=1):void{$GLOBALS["readme_hooks"][]=["hook"=>$hook,"callback"=>$callback,"priority"=>$priority];}'
			. 'function doing_action(string $hook):bool{return false;}function did_action(string $hook):int{return 0;}'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. 'function get_theme_root(string $stylesheet=""):string{return ' . var_export( $this->root . '/themes', true ) . ';}'
			. 'function readmeSnapshot(object $registrar):array{$broker=$registrar->diagnostics();$submissions=(new ReflectionProperty($GLOBALS["ran_wp_release_updater_v1_broker_p16"],"submissions"))->getValue($GLOBALS["ran_wp_release_updater_v1_broker_p16"]);return ["broker"=>$broker,"schedule"=>array_map(static fn(array $hook):array=>["hook"=>$hook["hook"],"priority"=>$hook["priority"]],$GLOBALS["readme_hooks"]),"declaration"=>$submissions[1]["declaration"]??null];}'
			. 'function runAfterSetupTheme():void{foreach($GLOBALS["readme_hooks"] as $registered){if("after_setup_theme"===$registered["hook"]){$registered["callback"]();}}}';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for executable documentation fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $prefix . "\n" . $body );
		$command             = escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $this->root );
		$extension_directory = ini_get( 'extension_dir' );
		$zip_library         = is_string( $extension_directory ) ? $extension_directory . DIRECTORY_SEPARATOR . ( DIRECTORY_SEPARATOR === '\\' ? 'php_zip.dll' : 'zip.so' ) : '';
		if ( extension_loaded( 'zip' ) && is_file( $zip_library ) ) {
			$command .= ' -d extension=' . escapeshellarg( $zip_library );
		}
		$command .= ' ' . escapeshellarg( $file );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}
}
