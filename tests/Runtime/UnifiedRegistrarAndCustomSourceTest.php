<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Verifies unified registrar signatures, duck-typed with_source() objects, omitted-field
 * desugaring, WeakMap duplicate identity, symbol-free lazy json-manifest.php, and
 * zero-runtime-cost IDE/PHPStan stubs (#305).
 */
final class UnifiedRegistrarAndCustomSourceTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/unified-dx-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp root for subprocess proofs.
		mkdir( $this->root, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function tearDown(): void {
		$workspace = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/';
		if ( ! str_starts_with( $this->root, $workspace . 'unified-dx-' ) || ! is_dir( $this->root ) ) {
			return;
		}
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->root, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up owned test fixture directory.
			$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up owned test fixture root.
		rmdir( $this->root );
	}

	public function test_unified_registrar_signatures_and_default_provider_order(): void {
		$repo      = dirname( __DIR__, 2 );
		$registrar = require $repo . '/bootstrap.php';

		$plugin_params   = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'plugin' ) )->getParameters()
		);
		$theme_params    = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'theme' ) )->getParameters()
		);
		$releases_params = array_map(
			static fn ( \ReflectionParameter $p ): array => array( $p->getName(), $p->isOptional(), $p->isOptional() ? $p->getDefaultValue() : null ),
			( new \ReflectionMethod( $registrar, 'releases' ) )->getParameters()
		);

		self::assertSame(
			array(
				array( 'plugin_file', false, null ),
				array( 'repository', true, null ),
				array( 'repository_id', true, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'update_policy', true, 'manual' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
				array( 'show_check_link', true, true ),
				array( 'icons', true, array() ),
				array( 'banners', true, array() ),
			),
			$plugin_params
		);
		self::assertSame(
			array(
				array( 'stylesheet_file', false, null ),
				array( 'repository', true, null ),
				array( 'repository_id', true, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'update_policy', true, 'manual' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
			),
			$theme_params
		);
		self::assertSame(
			array(
				array( 'package_type', false, null ),
				array( 'repository', false, null ),
				array( 'repository_id', false, null ),
				array( 'provider', true, null ),
				array( 'channel', true, 'stable' ),
				array( 'credentials', true, null ),
				array( 'maximum_artifact_bytes', true, 52428800 ),
			),
			$releases_params
		);
	}

	public function test_json_manifest_file_declares_no_named_symbols_and_is_lazy_loaded(): void {
		$repo = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local source tokens directly.
		$source    = (string) file_get_contents( $repo . '/json-manifest.php' );
		$tokens    = token_get_all( $source );
		$forbidden = array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_CONST );
		$count     = count( $tokens );
		for ( $i = 0; $i < $count; ++$i ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}
			self::assertNotContains( $token[0], $forbidden, 'json-manifest.php must not declare classes, interfaces, traits, enums, or constants.' );
			if ( T_FUNCTION === $token[0] ) {
				// Next non-whitespace token must be '(' (anonymous closure), never T_STRING (named function).
				for ( $j = $i + 1; $j < $count; ++$j ) {
					if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					self::assertSame( '(', $tokens[ $j ], 'json-manifest.php must not declare named functions.' );
					break;
				}
			}
		}

		// Verify json-manifest.php and stubs/ide-stubs.php are NOT loaded during ordinary GitHub registration and activation.
		$result = $this->run_subprocess(
			<<<'PHP'
			$GLOBALS['wp_version'] = '6.8.0';
			$GLOBALS['wpdb'] = new stdClass();
			$plugin_dir = $TMP . '/wp-content/plugins/github-only';
			mkdir($plugin_dir, 0700, true);
			$plugin_file = $plugin_dir . '/github-only.php';
			file_put_contents($plugin_file, "<?php\n/*\nPlugin Name: GitHub Only\nVersion: 1.0.0\nUpdate URI: https://github.com/acme/github-only\n*/\n");
			define('WP_PLUGIN_DIR', $TMP . '/wp-content/plugins');
			$GLOBALS['hooks'] = [];
			function add_action(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function do_action(string $tag, mixed ...$args): void { foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) { $cb(...$args); } }
			function did_action(string $tag): int { return 0; }
			function doing_action(?string $tag = null): bool { return false; }
			function is_multisite(): bool { return false; }
			function get_current_network_id(): int { return 1; }
			function wp_normalize_path(string $p): string { return str_replace('\\', '/', $p); }

			$registrar = require $REPO . '/bootstrap.php';
			$handle    = $registrar->plugin($plugin_file, 'acme/github-only', '1001');
			$accepted  = $handle->register();
			do_action('after_setup_theme');

			$included = array_map(static fn (string $f): string => basename($f), get_included_files());
			echo json_encode([
				'accepted'          => $accepted,
				'status'            => $handle->status()['code'],
				'manifest_loaded'   => in_array('json-manifest.php', $included, true),
				'stubs_loaded'      => in_array('ide-stubs.php', $included, true),
				'stub_iface_exists' => interface_exists('RAN\\WPReleaseUpdater\\V1\\Stub\\Registrar', false),
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertTrue( $result['accepted'] );
		self::assertSame( 'target_active', $result['status'] );
		self::assertFalse( $result['manifest_loaded'], 'json-manifest.php must stay lazy-loaded for GitHub-only consumers.' );
		self::assertFalse( $result['stubs_loaded'], 'stubs/ide-stubs.php must never be required at runtime.' );
		self::assertFalse( $result['stub_iface_exists'], 'Stub interfaces must never exist at runtime.' );
	}

	public function test_with_source_plain_php_object_omitted_defaults_arg_forwarding_and_duplicate_memoization(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$GLOBALS['wp_version'] = '6.8.0';
			$GLOBALS['wpdb'] = new stdClass();
			$plugin_dir = $TMP . '/wp-content/plugins/plain-source';
			mkdir($plugin_dir, 0700, true);
			$plugin_file = $plugin_dir . '/plain-source.php';
			file_put_contents($plugin_file, "<?php\n/*\nPlugin Name: Plain Source\nVersion: 1.0.0\nUpdate URI: https://releases.example.com/acme/plain-source\n*/\n");
			define('WP_PLUGIN_DIR', $TMP . '/wp-content/plugins');

			// Build a valid 2.0.0 release ZIP matching Update URI.
			$zip_file = $TMP . '/plain-source-2.0.0.zip';
			$zip = new ZipArchive();
			$zip->open($zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
			$zip->addFromString('plain-source/plain-source.php', "<?php\n/*\nPlugin Name: Plain Source\nVersion: 2.0.0\nRequires PHP: 8.2\nRequires at least: 6.5\nUpdate URI: https://releases.example.com/acme/plain-source\n*/\n");
			$zip->close();
			$GLOBALS['zip_bytes'] = file_get_contents($zip_file);
			$GLOBALS['zip_sha']   = hash('sha256', $GLOBALS['zip_bytes']);

			$GLOBALS['hooks'] = [];
			final class WP_Error {}
			function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
			function add_action(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function do_action(string $tag, mixed ...$args): void { foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) { $cb(...$args); } }
			function did_action(string $tag): int { return 0; }
			function doing_action(?string $tag = null): bool { return false; }
			function is_multisite(): bool { return false; }
			function get_current_network_id(): int { return 1; }
			function wp_normalize_path(string $p): string { return str_replace('\\', '/', $p); }
			function get_filesystem_method(): string { return 'direct'; }
			function wp_http_validate_url(string $u): string { return $u; }
			function wp_tempnam(string $n): string|false { $p = tempnam(sys_get_temp_dir(), 'ps-'); if (is_string($p)) { chmod($p, 0600); } return $p; }
			function wp_remote_retrieve_response_code(array $r): int { return (int) $r['response']['code']; }
			function wp_remote_retrieve_header(array $r, string $n): mixed { return $r['headers'][strtolower($n)] ?? ''; }
			function wp_safe_remote_get(string $url, array $args): array {
				file_put_contents($args['filename'], $GLOBALS['zip_bytes']);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			}

			// Plain PHP class importing ZERO RAN\WPReleaseUpdater\* symbols, omitting publication_immutable/prerelease/details_url!
			final class PlainReleaseHost {
				/** @var list<array<string,mixed>> */
				public array $calls = [];
				public function source_identity(): string { return 'acme_plain'; }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $conditional, bool $asset_binding = false): array {
					$this->calls[] = ['op' => 'list', 'asset_binding' => $asset_binding];
					return [
						'ok' => true,
						'candidates' => [
							[
								'release_identity' => 'rel-200',
								'tag' => 'v2.0.0',
								'published_at' => '2026-01-15T12:00:00Z',
								'expected_asset_names' => ['plain-source-2.0.0.zip'],
								'artifact_identity' => 'asset-200',
								'artifact_sha256' => $GLOBALS['zip_sha'],
							],
						],
					];
				}
				public function resolve_release(string $release_id, ?string $expected_tag = null, ?array $locked = null): array {
					$this->calls[] = ['op' => 'resolve', 'id' => $release_id, 'tag' => $expected_tag, 'has_locked' => null !== $locked];
					return [
						'ok' => true,
						'repository_identity' => 'pkg-plain',
						'release_identity' => $release_id,
						'tag' => 'v2.0.0',
						'artifact_filename' => 'plain-source-2.0.0.zip',
						'artifact_identity' => 'asset-200',
						'artifact_size' => strlen($GLOBALS['zip_bytes']),
						'artifact_sha256' => $GLOBALS['zip_sha'],
						'download' => [
							'url' => 'https://releases.example.com/zips/plain-source-2.0.0.zip',
							'allowed_origins' => ['https://releases.example.com'],
						],
					];
				}
			}

			$registrar = require $REPO . '/bootstrap.php';
			$host      = new PlainReleaseHost();

			// Provider omitted -> defaults to $host->source_identity() ('acme_plain').
			$h1 = $registrar->with_source($host)->plugin($plugin_file, 'acme/plain-source', 'pkg-plain');
			$h2 = $registrar->with_source($host)->plugin($plugin_file, 'acme/plain-source', 'pkg-plain');
			$other = new PlainReleaseHost();
			$h3 = $registrar->with_source($other)->plugin($plugin_file, 'acme/plain-source', 'pkg-plain');

			$r1 = $h1->register();
			$r2 = $h2->register();
			$r3 = $h3->register();
			do_action('after_setup_theme');

			$h4 = $registrar->with_source($host)->plugin($plugin_file, 'acme/plain-source', 'pkg-plain');
			$r4 = $h4->register();

			$releases  = $registrar->with_source($host)->releases('plugin', 'acme/plain-source', 'pkg-plain');
			$listed    = $releases->list();
			$inspected = $releases->inspect('rel-200', 'v2.0.0');
			$acquired  = $releases->acquire('rel-200', 'v2.0.0', $inspected['value']['fingerprint'] ?? null);
			$discarded = $acquired['ok'] ? $acquired['value']['artifact']->discard() : false;

			echo json_encode([
				'r1' => $r1,
				'r2' => $r2,
				'r3' => $r3,
				's1' => $h1->status()['code'],
				's2' => $h2->status()['code'],
				'r4' => $r4,
				's4' => $h4->status()['code'],
				'logical_targets' => $registrar->diagnostics()['logical_target_count'],
				's3' => $h3->status()['code'],
				'listed_ok' => $listed['ok'],
				'listed_candidate' => $listed['value']['candidates'][0] ?? null,
				'inspected_ok' => $inspected['ok'],
				'inspected_provider' => $inspected['value']['provider_code'] ?? null,
				'acquired_ok' => $acquired['ok'],
				'discarded' => $discarded,
				'calls' => $host->calls,
				'stub_loaded' => interface_exists('RAN\\WPReleaseUpdater\\V1\\Stub\\Registrar', false),
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertTrue( $result['r1'] );
		self::assertTrue( $result['r2'] );
		self::assertTrue( $result['r3'], 'Queued registration succeeds pre-election and conflicts on activation.' );
		self::assertSame( 'target_active', $result['s1'] );
		self::assertSame( 'target_active', $result['s2'], 'WeakMap memoization must share the active target on identical duplicate registration.' );
		self::assertTrue( $result['r4'] );
		self::assertSame( 'target_active', $result['s4'] );
		self::assertSame( 1, $result['logical_targets'] );
		self::assertSame( 'target_declaration_conflict', $result['s3'], 'A distinct source object instance on the same target must conflict on activation.' );
		self::assertTrue( $result['listed_ok'] );
		self::assertFalse( $result['listed_candidate']['publication_immutable'] );
		self::assertFalse( $result['listed_candidate']['prerelease'] );
		self::assertSame( 'https://releases.example.com/acme/plain-source', $result['listed_candidate']['details_url'] );
		self::assertTrue( $result['inspected_ok'] );
		self::assertSame( 'acme_plain', $result['inspected_provider'] );
		self::assertTrue( $result['acquired_ok'] );
		self::assertTrue( $result['discarded'] );
		self::assertSame( true, $result['calls'][0]['asset_binding'], 'list_releases must receive forwarded $asset_binding.' );
		self::assertFalse( $result['stub_loaded'] );
	}

	public function test_with_source_fails_closed_on_malformed_objects_and_explicit_null_defaults(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$GLOBALS['wp_version'] = '6.8.0';
			$GLOBALS['wpdb'] = new stdClass();
			$plugin_dir = $TMP . '/wp-content/plugins/bad-source';
			mkdir($plugin_dir, 0700, true);
			$plugin_file = $plugin_dir . '/bad-source.php';
			file_put_contents($plugin_file, "<?php\n/*\nPlugin Name: Bad Source\nVersion: 1.0.0\nUpdate URI: https://releases.example.com/acme/bad-source\n*/\n");
			define('WP_PLUGIN_DIR', $TMP . '/wp-content/plugins');
			$GLOBALS['hooks'] = [];
			function add_action(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
			function do_action(string $tag, mixed ...$args): void { foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) { $cb(...$args); } }
			function did_action(string $tag): int { return 0; }
			function doing_action(?string $tag = null): bool { return false; }
			function is_multisite(): bool { return false; }
			function get_current_network_id(): int { return 1; }
			function wp_normalize_path(string $p): string { return str_replace('\\', '/', $p); }
			function get_filesystem_method(): string { return 'direct'; }

			$registrar = require $REPO . '/bootstrap.php';

			$missing_method = new class() {
				public function source_identity(): string { return 'acme'; }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
			};
			$throwing_identity = new class() {
				public function source_identity(): string { throw new RuntimeException('boom'); }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
				public function resolve_release(string $id, ?string $tag = null): array { return ['ok' => false, 'code' => 'release_unavailable']; }
			};
			$bad_identity = new class() {
				public function source_identity(): string { return 'INVALID SPACE'; }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $c): array { return ['ok' => true, 'candidates' => []]; }
				public function resolve_release(string $id, ?string $tag = null): array { return ['ok' => false, 'code' => 'release_unavailable']; }
			};
			$explicit_null_fields = new class() {
				public function source_identity(): string { return 'null_test'; }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $c): array {
					return [
						'ok' => true,
						'candidates' => [
							[
								'release_identity' => 'rel-1',
								'tag' => 'v2.0.0',
								'publication_immutable' => null,
								'prerelease' => null,
								'published_at' => '2026-01-15T12:00:00Z',
								'details_url' => null,
							],
						],
					];
				}
				public function resolve_release(string $id, ?string $tag = null): array {
					return [
						'ok' => true,
						'repository_identity' => 'pkg-bad',
						'release_identity' => $id,
						'tag' => 'v2.0.0',
						'prerelease' => null,
						'details_url' => null,
						'artifact_filename' => 'bad-source-2.0.0.zip',
						'artifact_identity' => 'asset-1',
						'download' => [
							'url' => 'https://releases.example.com/zips/bad-source-2.0.0.zip',
							'allowed_origins' => ['https://releases.example.com'],
						],
					];
				}
			};

			$h_missing = $registrar->with_source($missing_method)->plugin($plugin_file, 'acme/bad-source', 'pkg-bad');
			$h_throw   = $registrar->with_source($throwing_identity)->plugin($plugin_file, 'acme/bad-source', 'pkg-bad');
			$h_bad_id  = $registrar->with_source($bad_identity)->plugin($plugin_file, 'acme/bad-source', 'pkg-bad');

			$h_missing->register();
			$h_throw->register();
			$h_bad_id->register();
			do_action('after_setup_theme');
			$r_missing = $h_missing->register();
			$r_throw   = $h_throw->register();
			$r_bad_id  = $h_bad_id->register();
			$r_late    = $registrar->with_source($missing_method)->plugin($plugin_file, 'acme/bad-source', 'pkg-bad')->register();

			$rel_missing = $registrar->with_source($missing_method)->releases('plugin', 'acme/bad-source', 'pkg-bad')->list();
			$rel_null    = $registrar->with_source($explicit_null_fields)->releases('plugin', 'acme/bad-source', 'pkg-bad');
			$null_list   = $rel_null->list();
			$null_insp   = $rel_null->inspect('rel-1', 'v2.0.0');

			echo json_encode([
				'r_missing' => $r_missing,
				'c_missing' => $h_missing->status()['code'],
				'r_throw' => $r_throw,
				'c_throw' => $h_throw->status()['code'],
				'r_bad_id' => $r_bad_id,
				'c_bad_id' => $h_bad_id->status()['code'],
				'r_late' => $r_late,
				'rel_missing_code' => $rel_missing['code'],
				'null_list_candidates' => $null_list['value']['candidates'] ?? null,
				'null_list_diagnostics' => $null_list['value']['diagnostics'] ?? null,
				'null_insp_ok' => $null_insp['ok'],
				'null_insp_code' => $null_insp['code'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertFalse( $result['r_missing'] );
		self::assertSame( 'declaration_invalid', $result['c_missing'] );
		self::assertFalse( $result['r_throw'] );
		self::assertSame( 'declaration_invalid', $result['c_throw'] );
		self::assertFalse( $result['r_bad_id'] );
		self::assertSame( 'declaration_invalid', $result['c_bad_id'] );
		self::assertFalse( $result['r_late'] );
		self::assertSame( 'invalid_configuration', $result['rel_missing_code'] );
		self::assertSame( array(), $result['null_list_candidates'], 'Explicit null publication_immutable/prerelease/details_url must NOT be defaulted and must be dropped.' );
		self::assertSame( 1, $result['null_list_diagnostics']['dropped_count'] ?? null );
		self::assertFalse( $result['null_insp_ok'], 'Explicit null prerelease/details_url on resolve must fail closed.' );
		self::assertSame( 'package_incompatible', $result['null_insp_code'] );
	}

	public function test_phpstan_extension_stub_types_consumer_bootstrap_calls_at_level_8(): void {
		$repo         = dirname( __DIR__, 2 );
		$consumer_dir = $this->root . '/phpstan-consumer';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated PHPStan consumer test directory.
		mkdir( $consumer_dir, 0700, true );

		$consumer_php = <<<PHP
<?php

declare(strict_types=1);

\$registrar = require '{$repo}/bootstrap.php';

\$gh = \$registrar->plugin( __FILE__, 'acme/demo', '12345' );
\$gh->register();
\$status = \$gh->status();
\$diag   = \$gh->diagnostics();
\$gh->refresh();

\$theme = \$registrar->theme( __DIR__ . '/style.css', 'acme/theme', '67890' );
\$theme->register();

\$manifest = \$registrar
	->json_manifest( 'https://releases.example.com/acme/demo/releases.json', array( 'https://cdn.example.com' ) )
	->with_allow_mutable_automatic_updates( true )
	->plugin( __FILE__, 'acme/demo', 'pkg-demo' );
\$manifest->register();

\$releases = \$registrar->releases( 'plugin', 'acme/demo', '12345' );
\$listed   = \$releases->list();
\$insp     = \$releases->inspect( 'rel-1', 'v1.0.0' );
\$acq      = \$releases->acquire( 'rel-1', 'v1.0.0' );
\$has      = \$registrar->has_registered_target( 'plugin', 'demo/demo.php' );
\$rdiag    = \$registrar->diagnostics();
unset( \$status, \$diag, \$listed, \$insp, \$acq, \$has, \$rdiag );
PHP;
		$neon         = <<<NEON
includes:
	- {$repo}/stubs/phpstan-extension.neon

parameters:
	level: 8
	paths:
		- {$consumer_dir}/consumer.php
NEON;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated PHPStan consumer fixture.
		file_put_contents( $consumer_dir . '/consumer.php', $consumer_php );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated PHPStan neon fixture.
		file_put_contents( $consumer_dir . '/phpstan.neon', $neon );

		$cmd    = escapeshellarg( PHP_BINARY ) . ' -d memory_limit=512M '
			. escapeshellarg( $repo . '/vendor/bin/phpstan' )
			. ' analyse --no-progress --error-format=json -c '
			. escapeshellarg( $consumer_dir . '/phpstan.neon' );
		$output = array();
		$code   = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run PHPStan consumer verification in isolated subprocess.
		exec( $cmd . ' 2>&1', $output, $code );
		self::assertSame( 0, $code, implode( "\n", $output ) );
	}

	/** @return array<string,mixed> */
	private function run_subprocess( string $body ): array {
		$repo   = dirname( __DIR__, 2 );
		$script = $this->root . '/case-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$code   = "<?php\ndeclare(strict_types=1);\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals.
			. '$REPO = ' . var_export( $repo, true ) . ";\n"
			. "require_once \$REPO . '/tests/Support/provider-dns-stub.php';\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals.
			. '$TMP = ' . var_export( $this->root . '/run-' . bin2hex( random_bytes( 4 ) ), true ) . ";\n"
			. "mkdir(\$TMP, 0700, true);\n"
			. $body . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script.
		file_put_contents( $script, $code );
		$cmd    = escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 ' . escapeshellarg( $script );
		$output = array();
		$status = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Execute isolated PHP subprocess fixture.
		exec( $cmd, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$decoded = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}
}
