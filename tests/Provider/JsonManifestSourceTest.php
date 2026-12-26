<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * End-to-end security, caching, transport, auth-boundary, and WordPress update tests
 * for the built-in lazy-loaded json_manifest() release source (#305 §3.2 & §6.B).
 */
final class JsonManifestSourceTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/json-manifest-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp root for subprocess proofs.
		mkdir( $this->root, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function tearDown(): void {
		$workspace = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/';
		if ( ! str_starts_with( $this->root, $workspace . 'json-manifest-' ) || ! is_dir( $this->root ) ) {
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

	public function test_json_manifest_happy_path_default_asset_id_native_offer_and_duplicate_memoization(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$zip_bytes = $make_zip('manifest-demo', '2.0.0', 'https://releases.example.com/acme/manifest-demo');
			$zip_sha   = hash('sha256', $zip_bytes);
			$manifest  = json_encode([
				'package_id' => 'pkg-manifest-demo',
				'releases' => [
					[
						'id' => 'rel-200',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'manifest-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/manifest-demo-2.0.0.zip',
					],
				],
			], JSON_THROW_ON_ERROR);

			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifest, $zip_bytes): array {
				if (str_ends_with($url, '/releases.json')) {
					return ['response' => ['code' => 200], 'headers' => ['etag' => '"v200"'], 'body' => $manifest];
				}
				file_put_contents($args['filename'], $zip_bytes);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			};

			$plugin_file = $make_plugin('manifest-demo', '1.0.0', 'https://releases.example.com/acme/manifest-demo');
			$registrar   = require $REPO . '/bootstrap.php';

			// Empty allowed_download_origins must automatically union the manifest origin!
			$h1 = $registrar->json_manifest('https://releases.example.com/acme/manifest-demo/releases.json')
				->plugin($plugin_file, 'acme/manifest-demo', 'pkg-manifest-demo');
			$h2 = $registrar->json_manifest('https://releases.example.com/acme/manifest-demo/releases.json')
				->plugin($plugin_file, 'acme/manifest-demo', 'pkg-manifest-demo');
			$h1->register();
			$h2->register();

			// Also register an automatic-policy plugin WITHOUT mutable opt-in and one WITH opt-in.
			$auto_no_file  = $make_plugin('manifest-auto-no', '1.0.0', 'https://releases.example.com/acme/manifest-auto-no');
			$auto_yes_file = $make_plugin('manifest-auto-yes', '1.0.0', 'https://releases.example.com/acme/manifest-auto-yes');
			$h_auto_no     = $registrar->json_manifest('https://releases.example.com/acme/manifest-demo/releases.json')
				->plugin($auto_no_file, 'acme/manifest-auto-no', 'pkg-manifest-demo', update_policy: 'automatic');
			$h_auto_yes    = $registrar->json_manifest('https://releases.example.com/acme/manifest-demo/releases.json')
				->with_allow_mutable_automatic_updates(true)
				->plugin($auto_yes_file, 'acme/manifest-auto-yes', 'pkg-manifest-demo', update_policy: 'automatic');
			$h_auto_no->register();
			$h_auto_yes->register();

			do_action('after_setup_theme');

			$source    = $registrar->json_manifest('https://releases.example.com/acme/manifest-demo/releases.json')
				->releases('plugin', 'acme/manifest-demo', 'pkg-manifest-demo');
			$listed    = $source->list();
			$inspected = $source->inspect('rel-200', 'v2.0.0');
			$acquired  = $source->acquire('rel-200', 'v2.0.0', $inspected['value']['fingerprint'] ?? null);
			$discarded = $acquired['ok'] ? $acquired['value']['artifact']->discard() : false;

			// Trigger native WordPress update_plugins_releases.example.com filter for manual plugin.
			$offer = apply_filters(
				'update_plugins_releases.example.com',
				false,
				['Version' => '1.0.0', 'UpdateURI' => 'https://releases.example.com/acme/manifest-demo'],
				'manifest-demo/manifest-demo.php',
				[]
			);
			$offer_auto_no = apply_filters(
				'update_plugins_releases.example.com',
				false,
				['Version' => '1.0.0', 'UpdateURI' => 'https://releases.example.com/acme/manifest-auto-no'],
				'manifest-auto-no/manifest-auto-no.php',
				[]
			);
			$offer_auto_yes = apply_filters(
				'update_plugins_releases.example.com',
				false,
				['Version' => '1.0.0', 'UpdateURI' => 'https://releases.example.com/acme/manifest-auto-yes'],
				'manifest-auto-yes/manifest-auto-yes.php',
				[]
			);

			echo json_encode([
				's1' => $h1->status()['code'],
				's2' => $h2->status()['code'],
				'logical_targets' => $registrar->diagnostics()['logical_target_count'],
				'listed' => $listed,
				'inspected' => $inspected,
				'acquired_ok' => $acquired['ok'],
				'discarded' => $discarded,
				'expected_asset_id' => 'manifest:' . hash('sha256', "rel-200\0manifest-demo-2.0.0.zip"),
				'offer_version' => is_array($offer) ? ($offer['version'] ?? null) : null,
				'offer_manual_auto' => is_array($offer) ? ($offer['autoupdate'] ?? null) : null,
				'offer_auto_no' => is_array($offer_auto_no) ? ($offer_auto_no['autoupdate'] ?? null) : null,
				'offer_auto_yes' => is_array($offer_auto_yes) ? ($offer_auto_yes['autoupdate'] ?? null) : null,
				'requests' => $GLOBALS['requests'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( 'target_active', $result['s1'] );
		self::assertSame( 'target_active', $result['s2'] );
		self::assertSame( 3, $result['logical_targets'], 'Duplicate registration of manifest-demo must stay 1 logical target.' );
		self::assertTrue( $result['listed']['ok'] );
		self::assertSame( $result['expected_asset_id'], $result['listed']['value']['candidates'][0]['artifact_identity'] );
		self::assertLessThanOrEqual( 191, strlen( $result['expected_asset_id'] ) );
		self::assertSame( 'https://releases.example.com/acme/manifest-demo', $result['listed']['value']['candidates'][0]['details_url'] );
		self::assertTrue( $result['inspected']['ok'] );
		self::assertSame( 'json_manifest', $result['inspected']['value']['provider_code'] );
		self::assertFalse( $result['inspected']['value']['assurance_facts']['provenance_verified'] );
		self::assertFalse( $result['inspected']['value']['assurance_facts']['publication_immutable'] );
		self::assertTrue( $result['acquired_ok'] );
		self::assertTrue( $result['discarded'] );
		self::assertSame( '2.0.0', $result['offer_version'] );
		self::assertFalse( $result['offer_manual_auto'] );
		self::assertFalse( $result['offer_auto_no'], 'Automatic updates without opt-in must not auto-update mutable JSON manifest releases.' );
		self::assertTrue( $result['offer_auto_yes'], 'Automatic updates WITH with_allow_mutable_automatic_updates(true) must allow auto-update.' );
	}

	public function test_json_manifest_etag_304_in_memory_conditional_cache_and_unrequested_304(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$zip_bytes = $make_zip('cache-demo', '2.0.0', 'https://releases.example.com/acme/cache-demo');
			$zip_sha   = hash('sha256', $zip_bytes);
			$manifest  = json_encode([
				'package_id' => 'pkg-cache-demo',
				'releases' => [
					[
						'id' => 'rel-200',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'cache-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/cache-demo-2.0.0.zip',
					],
				],
			], JSON_THROW_ON_ERROR);

			$GLOBALS['manifest_hits'] = 0;
			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifest, $zip_bytes): array {
				if (str_ends_with($url, '/releases.json')) {
					++$GLOBALS['manifest_hits'];
					$inm = $args['headers']['If-None-Match'] ?? null;
					if ('"v200"' === $inm) {
						return ['response' => ['code' => 304], 'headers' => ['etag' => '"v200"'], 'body' => ''];
					}
					return ['response' => ['code' => 200], 'headers' => ['etag' => '"v200"'], 'body' => $manifest];
				}
				if (str_ends_with($url, '/unrequested-304.json')) {
					return ['response' => ['code' => 304], 'headers' => [], 'body' => ''];
				}
				file_put_contents($args['filename'], $zip_bytes);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			};

			$registrar = require $REPO . '/bootstrap.php';
			do_action('after_setup_theme');

			$source = $registrar->json_manifest('https://releases.example.com/acme/cache-demo/releases.json')
				->releases('plugin', 'acme/cache-demo', 'pkg-cache-demo');
			$not_mod   = $source->list(['etag' => '"v200"']);
			$fresh     = $source->list();
			// Now $cache has ETag "v200" + data; inspect() must send If-None-Match: "v200", receive 304, and reuse cached data!
			$inspected = $source->inspect('rel-200', 'v2.0.0');

			$bad_304   = $registrar->json_manifest('https://releases.example.com/acme/cache-demo/unrequested-304.json')
				->releases('plugin', 'acme/cache-demo', 'pkg-cache-demo')
				->list();

			$manifest_reqs = array_values(array_filter($GLOBALS['requests'], static fn (array $r): bool => str_ends_with($r['url'], '/releases.json')));
			echo json_encode([
				'not_mod_code' => $not_mod['code'],
				'not_mod_flag' => $not_mod['value']['not_modified'] ?? null,
				'fresh_ok' => $fresh['ok'],
				'inspected_ok' => $inspected['ok'],
				'inspect_sent_inm' => $manifest_reqs[2]['headers']['If-None-Match'] ?? null,
				'bad_304_ok' => $bad_304['ok'],
				'bad_304_code' => $bad_304['code'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( 'releases_not_modified', $result['not_mod_code'] );
		self::assertTrue( $result['not_mod_flag'] );
		self::assertTrue( $result['fresh_ok'] );
		self::assertTrue( $result['inspected_ok'], 'inspect() must reuse per-request cached manifest body on 304.' );
		self::assertSame( '"v200"', $result['inspect_sent_inm'], 'inspect() must send If-None-Match from the prior list() 200.' );
		self::assertFalse( $result['bad_304_ok'], 'Unrequested 304 without conditional headers must fail closed.' );
		self::assertSame( 'operation_failed', $result['bad_304_code'] );
	}

	public function test_json_manifest_blocks_cross_origin_download_redirects_outside_allowlist(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$zip_bytes      = $make_zip('redir-demo', '2.0.0', 'https://releases.example.com/acme/redir-demo');
			$zip_sha        = hash('sha256', $zip_bytes);
			$zip_bytes_good = $make_zip('redir-demo', '2.0.1', 'https://releases.example.com/acme/redir-demo');
			$zip_sha_good   = hash('sha256', $zip_bytes_good);
			$manifest       = json_encode([
				'package_id' => 'pkg-redir-demo',
				'releases' => [
					[
						'id' => 'rel-evil',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'redir-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/evil.zip',
					],
					[
						'id' => 'rel-good',
						'tag' => 'v2.0.1',
						'published_at' => '2026-01-16T12:00:00Z',
						'filename' => 'redir-demo-2.0.1.zip',
						'size' => strlen($zip_bytes_good),
						'sha256' => $zip_sha_good,
						'zip_url' => 'https://releases.example.com/zips/good.zip',
					],
				],
			], JSON_THROW_ON_ERROR);

			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifest, $zip_bytes_good): array {
				if (str_ends_with($url, '/releases.json')) {
					return ['response' => ['code' => 200], 'headers' => [], 'body' => $manifest];
				}
				if (str_ends_with($url, '/evil.zip')) {
					return ['response' => ['code' => 302], 'headers' => ['location' => 'https://evil.example.net/hijack.zip'], 'body' => ''];
				}
				if (str_ends_with($url, '/good.zip')) {
					return ['response' => ['code' => 302], 'headers' => ['location' => 'https://cdn.example.com/redir-demo-2.0.1.zip'], 'body' => ''];
				}
				if ('https://cdn.example.com/redir-demo-2.0.1.zip' === $url) {
					file_put_contents($args['filename'], $zip_bytes_good);
					chmod($args['filename'], 0600);
					return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
				}
				return ['response' => ['code' => 404], 'headers' => [], 'body' => ''];
			};

			$registrar = require $REPO . '/bootstrap.php';
			do_action('after_setup_theme');

			$source = $registrar->json_manifest('https://releases.example.com/acme/redir-demo/releases.json', ['https://cdn.example.com'])
				->releases('plugin', 'acme/redir-demo', 'pkg-redir-demo');
			$blocked = $source->inspect('rel-evil', 'v2.0.0');
			$allowed = $source->inspect('rel-good', 'v2.0.1');

			echo json_encode([
				'blocked_ok'   => $blocked['ok'],
				'blocked_code' => $blocked['code'],
				'evil_fetched' => array_values(array_filter($GLOBALS['requests'], static fn (array $r): bool => str_contains($r['url'], 'evil.example.net'))),
				'allowed_ok'   => $allowed['ok'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertFalse( $result['blocked_ok'], 'Cross-origin redirect outside allowed_download_origins must be blocked.' );
		self::assertSame( 'operation_failed', $result['blocked_code'] );
		self::assertSame( array(), $result['evil_fetched'], 'Redirect target outside allowlist must never be fetched.' );
		self::assertTrue( $result['allowed_ok'], 'Redirect to an explicitly allowed origin must succeed.' );
	}

	public function test_json_manifest_http_errors_redirect_block_1mib_cap_and_package_id_mismatch(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$GLOBALS['check_events'] = [];
			add_action('ran_wp_release_updater_check_completed_v1', static function (array $e): void {
				$GLOBALS['check_events'][] = $e;
			});

			$GLOBALS['mode'] = '401';
			$GLOBALS['http_handler'] = static function (string $url, array $args): array {
				return match ($GLOBALS['mode']) {
					'401' => ['response' => ['code' => 401], 'headers' => [], 'body' => ''],
					'403' => ['response' => ['code' => 403], 'headers' => [], 'body' => ''],
					'403_primary_rl' => ['response' => ['code' => 403], 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) (time() + 180)], 'body' => ''],
					'403_secondary_rl' => ['response' => ['code' => 403], 'headers' => ['retry-after' => '90'], 'body' => ''],
					'429' => ['response' => ['code' => 429], 'headers' => ['retry-after' => '120'], 'body' => ''],
					'302' => ['response' => ['code' => 302], 'headers' => ['location' => 'https://evil.example.com/m.json'], 'body' => ''],
					'oversize_body' => ['response' => ['code' => 200], 'headers' => [], 'body' => str_repeat('a', 1048577)],
					'oversize_cl' => ['response' => ['code' => 200], 'headers' => ['content-length' => '1048577'], 'body' => '{"package_id":"pkg-err","releases":[]}'],
					'oversize_404' => ['response' => ['code' => 404], 'headers' => [], 'body' => str_repeat('x', 1048577)],
					'oversize_429' => ['response' => ['code' => 429], 'headers' => ['retry-after' => '120'], 'body' => str_repeat('x', 1048577)],
					'oversize_503' => ['response' => ['code' => 503], 'headers' => [], 'body' => str_repeat('x', 1048577)],
					'oversize_304' => ['response' => ['code' => 304], 'headers' => ['etag' => '"v-oversize"'], 'body' => str_repeat('x', 1048577)],
					'wrong_pkg' => ['response' => ['code' => 200], 'headers' => [], 'body' => json_encode(['package_id' => 'pkg-other', 'releases' => []])],
					default => ['response' => ['code' => 500], 'headers' => [], 'body' => ''],
				};
			};

			$plugin_file = $make_plugin('err-demo', '1.0.0', 'https://releases.example.com/acme/err-demo');
			$registrar   = require $REPO . '/bootstrap.php';
			$handle      = $registrar->json_manifest('https://releases.example.com/acme/err-demo/releases.json')
				->plugin($plugin_file, 'acme/err-demo', 'pkg-err');
			$handle->register();
			do_action('after_setup_theme');

			$source = $registrar->json_manifest('https://releases.example.com/acme/err-demo/releases.json')
				->releases('plugin', 'acme/err-demo', 'pkg-err');

			$out = [];
			foreach (['401', '403', '403_primary_rl', '403_secondary_rl', '429', '302', 'oversize_body', 'oversize_cl', 'oversize_404', 'oversize_429', 'oversize_503', 'wrong_pkg'] as $m) {
				$GLOBALS['mode'] = $m;
				$out['list_' . $m] = $source->list();
			}
			$GLOBALS['mode'] = 'oversize_304';
			$out['list_oversize_304'] = $source->list(['etag' => '"v-oversize"']);
			$GLOBALS['mode'] = 'wrong_pkg';
			$out['inspect_wrong_pkg'] = $source->inspect('rel-1', 'v1.0.0');

			// Trigger read-only check on oversize_body to verify fault.reason === 'response_too_large'!
			$GLOBALS['mode'] = 'oversize_body';
			apply_filters('ran_wp_release_updater_check_releases_v1', null, 'plugin', 'err-demo/err-demo.php');

			$out['redirections'] = array_values(array_unique(array_column($GLOBALS['requests'], 'redirection')));
			$out['oversize_fault'] = $GLOBALS['check_events'][0]['fault'] ?? null;
			echo json_encode($out, JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( 'repository_access_unavailable', $result['list_401']['code'] );
		self::assertSame( 'repository_access_unavailable', $result['list_403']['code'] );
		self::assertSame( 'rate_limited', $result['list_403_primary_rl']['code'] );
		self::assertSame( 'rate_limited', $result['list_403_primary_rl']['fault']['reason'] ?? null );
		self::assertSame( 403, $result['list_403_primary_rl']['fault']['http_status'] ?? null );
		self::assertSame( 0, $result['list_403_primary_rl']['fault']['remaining'] ?? null );
		self::assertGreaterThan( 0, $result['list_403_primary_rl']['retry_after'] ?? 0 );
		self::assertSame( 'rate_limited', $result['list_403_secondary_rl']['code'] );
		self::assertSame( 'rate_limited_secondary', $result['list_403_secondary_rl']['fault']['reason'] ?? null );
		self::assertSame( 403, $result['list_403_secondary_rl']['fault']['http_status'] ?? null );
		self::assertSame( 90, $result['list_403_secondary_rl']['retry_after'] ?? null );
		self::assertSame( 'rate_limited', $result['list_429']['code'] );
		self::assertSame( 120, $result['list_429']['retry_after'] );
		self::assertSame( 'operation_failed', $result['list_302']['code'] );
		self::assertSame( 'operation_failed', $result['list_oversize_body']['code'] );
		self::assertSame( 'operation_failed', $result['list_oversize_cl']['code'] );
		self::assertSame( 'repository_access_unavailable', $result['list_oversize_404']['code'] );
		self::assertSame( 'http_404', $result['list_oversize_404']['fault']['reason'] ?? null );
		self::assertSame( 'rate_limited', $result['list_oversize_429']['code'] );
		self::assertSame( 120, $result['list_oversize_429']['retry_after'] );
		self::assertSame( 'operation_failed', $result['list_oversize_503']['code'] );
		self::assertSame( 'http_5xx', $result['list_oversize_503']['fault']['reason'] ?? null );
		self::assertSame( 'releases_not_modified', $result['list_oversize_304']['code'] );
		self::assertTrue( $result['list_oversize_304']['value']['not_modified'] ?? false );
		self::assertSame( 'repository_identity_changed', $result['list_wrong_pkg']['code'] );
		self::assertSame( 'repository_identity_changed', $result['inspect_wrong_pkg']['code'] );
		self::assertSame( array( 0 ), $result['redirections'], 'Every manifest HTTP request must set redirection => 0.' );
		self::assertSame( 'response_too_large', $result['oversize_fault']['reason'] ?? null );
	}

	public function test_json_manifest_same_origin_only_hop1_bearer_auth_and_8_origin_cap(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$zip_bytes = $make_zip('auth-demo', '2.0.0', 'https://releases.example.com/acme/auth-demo');
			$zip_sha   = hash('sha256', $zip_bytes);
			$manifest  = json_encode([
				'package_id' => 'pkg-auth-demo',
				'releases' => [
					[
						'id' => 'rel-same',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'auth-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/auth-demo-2.0.0.zip',
					],
					[
						'id' => 'rel-cdn',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'auth-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://cdn.example.com/zips/auth-demo-2.0.0.zip',
					],
					[
						'id' => 'rel-s3',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'auth-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/auth-demo-2.0.0.zip?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Date=20990101T000000Z&X-Amz-Expires=3600&X-Amz-Signature=deadbeef',
					],
					[
						'id' => 'rel-azure',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'auth-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/auth-demo-2.0.0.zip?se=2099-01-01T00%3A00%3A00Z&sig=abcdef',
					],
					[
						'id' => 'rel-gcs',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'auth-demo-2.0.0.zip',
						'size' => strlen($zip_bytes),
						'sha256' => $zip_sha,
						'zip_url' => 'https://releases.example.com/zips/auth-demo-2.0.0.zip?X-Goog-Signature=1234',
					],
				],
			], JSON_THROW_ON_ERROR);

			$GLOBALS['download_auth'] = [];
			$GLOBALS['http_handler']  = static function (string $url, array $args) use ($manifest, $zip_bytes): array {
				if (str_ends_with($url, '/releases.json')) {
					return ['response' => ['code' => 200], 'headers' => [], 'body' => $manifest];
				}
				$GLOBALS['download_auth'][] = ['url' => $url, 'auth' => $args['headers']['Authorization'] ?? null];
				file_put_contents($args['filename'], $zip_bytes);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			};

			$registrar = require $REPO . '/bootstrap.php';
			do_action('after_setup_theme');

			$creds  = static fn (): string => 'secret-tok';
			$source = $registrar->json_manifest(
				'https://releases.example.com/acme/auth-demo/releases.json',
				['https://cdn.example.com'],
				$creds
			)->releases('plugin', 'acme/auth-demo', 'pkg-auth-demo');

			$inspections = [];
			foreach (['rel-same', 'rel-cdn', 'rel-s3', 'rel-azure', 'rel-gcs'] as $rid) {
				$inspections[$rid] = $source->inspect($rid, 'v2.0.0')['ok'];
			}

			// 7 extra origins + 1 manifest origin = 8 (allowed); 8 extra + 1 manifest = 9 (rejected).
			$seven = [];
			for ($i = 1; $i <= 7; ++$i) {
				$seven[] = 'https://cdn' . $i . '.example.com';
			}
			$eight   = array_merge($seven, ['https://cdn8.example.com']);
			$ok_8    = $registrar->json_manifest('https://releases.example.com/acme/auth-demo/releases.json', $seven)->releases('plugin', 'acme/auth-demo', 'pkg-auth-demo')->list();
			$fail_9  = $registrar->json_manifest('https://releases.example.com/acme/auth-demo/releases.json', $eight)->releases('plugin', 'acme/auth-demo', 'pkg-auth-demo')->list();

			echo json_encode([
				'inspections' => $inspections,
				'download_auth' => $GLOBALS['download_auth'],
				'ok_8' => $ok_8['ok'],
				'fail_9_ok' => $fail_9['ok'],
				'fail_9_code' => $fail_9['code'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		foreach ( array( 'rel-same', 'rel-cdn', 'rel-s3', 'rel-azure', 'rel-gcs' ) as $rid ) {
			self::assertTrue( $result['inspections'][ $rid ], 'Inspection should succeed for ' . $rid );
		}
		self::assertCount( 5, $result['download_auth'] );
		self::assertSame( 'Bearer secret-tok', $result['download_auth'][0]['auth'], 'Same-origin non-presigned download MUST receive Bearer auth.' );
		self::assertNull( $result['download_auth'][1]['auth'], 'Cross-origin CDN download must NEVER receive Bearer auth.' );
		self::assertNull( $result['download_auth'][2]['auth'], 'Same-origin S3/R2 presigned URL must NEVER receive Bearer auth.' );
		self::assertNull( $result['download_auth'][3]['auth'], 'Same-origin Azure SAS URL must NEVER receive Bearer auth.' );
		self::assertNull( $result['download_auth'][4]['auth'], 'Same-origin GCS presigned URL must NEVER receive Bearer auth.' );
		self::assertTrue( $result['ok_8'] );
		self::assertFalse( $result['fail_9_ok'] );
		self::assertSame( 'invalid_configuration', $result['fail_9_code'] );
	}

	public function test_non_closure_callable_credentials_deduplicate_and_enforce_4089_byte_bearer_bound(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			$plugin = $make_plugin('callable-demo', '1.0.0', 'https://releases.example.com/acme/callable-demo');
			$zip    = $make_zip('callable-demo', '2.0.0', 'https://releases.example.com/acme/callable-demo');
			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($zip): array {
				if (str_ends_with($url, '/releases.json')) {
					return [
						'response' => ['code' => 200],
						'headers'  => [],
						'body'     => json_encode([
							'schema_version' => 1,
							'package_id'     => 'pkg-callable-demo',
							'releases'       => [[
								'id'           => 'rel-200',
								'version'      => '2.0.0',
								'tag'          => 'v2.0.0',
								'zip_url'      => 'https://releases.example.com/acme/callable-demo-2.0.0.zip',
								'filename'     => 'callable-demo-2.0.0.zip',
							]],
						], JSON_THROW_ON_ERROR),
					];
				}
				if (isset($args['filename']) && is_string($args['filename'])) {
					file_put_contents($args['filename'], $zip);
					return ['response' => ['code' => 200], 'headers' => ['content-length' => (string) strlen($zip)], 'body' => ''];
				}
				return ['response' => ['code' => 404], 'headers' => [], 'body' => ''];
			};

			$holder = new class () {
				public string $token = 'tok-valid';
				public function get_token(): string { return $this->token; }
			};
			function ran_test_named_manifest_token(): string { return 'tok-named'; }

			$registrar = require $REPO . '/bootstrap.php';
			$url       = 'https://releases.example.com/acme/callable-demo/releases.json';

			// Duplicate registration with array callable [$holder, 'get_token'] must deduplicate cleanly.
			$h1 = $registrar->json_manifest($url, [], [$holder, 'get_token'])->plugin($plugin, 'acme/callable-demo', 'pkg-callable-demo');
			$h2 = $registrar->json_manifest($url, [], [$holder, 'get_token'])->plugin($plugin, 'acme/callable-demo', 'pkg-callable-demo');
			$h1->register();
			$h2->register();

			// Duplicate registration with string function name must also deduplicate cleanly.
			$plugin2 = $make_plugin('callable-fn', '1.0.0', 'https://releases.example.com/acme/callable-fn');
			$url2    = 'https://releases.example.com/acme/callable-fn/releases.json';
			$f1      = $registrar->json_manifest($url2, [], 'ran_test_named_manifest_token')->plugin($plugin2, 'acme/callable-fn', 'pkg-callable-fn');
			$f2      = $registrar->json_manifest($url2, [], 'ran_test_named_manifest_token')->plugin($plugin2, 'acme/callable-fn', 'pkg-callable-fn');
			$f1->register();
			$f2->register();

			do_action('after_setup_theme');

			// Bearer token length bound: 4089 bytes (7 + 4089 = 4096) passes both hops; 4090 bytes fails closed.
			$holder->token = str_repeat('a', 4089);
			$ok_4089       = $registrar->json_manifest($url, [], [$holder, 'get_token'])->releases('plugin', 'acme/callable-demo', 'pkg-callable-demo')->inspect('rel-200', 'v2.0.0');
			$holder->token = str_repeat('b', 4090);
			$fail_4090     = $registrar->json_manifest($url, [], [$holder, 'get_token'])->releases('plugin', 'acme/callable-demo', 'pkg-callable-demo')->list();

			echo json_encode([
				'h1'          => $h1->status()['code'],
				'h2'          => $h2->status()['code'],
				'f1'          => $f1->status()['code'],
				'f2'          => $f2->status()['code'],
				'ok_4089'     => $ok_4089['ok'],
				'fail_4090'   => $fail_4090['ok'],
				'fail_4090_c' => $fail_4090['code'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( 'target_active', $result['h1'] );
		self::assertSame( 'target_active', $result['h2'] );
		self::assertSame( 'target_active', $result['f1'] );
		self::assertSame( 'target_active', $result['f2'] );
		self::assertTrue( $result['ok_4089'] );
		self::assertFalse( $result['fail_4090'] );
		self::assertSame( 'credential_unavailable', $result['fail_4090_c'] );
	}

	public function test_json_manifest_fails_closed_when_directory(): void {
		$result = $this->run_subprocess(
			<<<'PHP'
			// Copy bootstrap.php + runtime files into a temp copy where json-manifest.php is a directory.
			$bad_copy = $TMP . '/bad-copy';
			mkdir($bad_copy . '/src/Runtime', 0700, true);
			copy($REPO . '/bootstrap.php', $bad_copy . '/bootstrap.php');
			copy($REPO . '/runtime.php', $bad_copy . '/runtime.php');
			copy($REPO . '/runtime-copy.json', $bad_copy . '/runtime-copy.json');
			foreach (['RequestBroker.php', 'RequestProtocolValidator.php', 'SelectedRuntimeState.php'] as $rt) {
				copy($REPO . '/src/Runtime/' . $rt, $bad_copy . '/src/Runtime/' . $rt);
			}
			mkdir($bad_copy . '/json-manifest.php', 0700, true);

			$bad_reg    = require $bad_copy . '/bootstrap.php';
			$bad_handle = $bad_reg->json_manifest('https://releases.example.com/acme/dir-demo/releases.json')
				->releases('plugin', 'acme/dir-demo', 'pkg-dir-demo');
			$bad_list   = $bad_handle->list();

			echo json_encode([
				'bad_ok' => $bad_list['ok'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertFalse( $result['bad_ok'] );
	}

	/** @return array<string,mixed> */
	private function run_subprocess( string $body ): array {
		$repo    = dirname( __DIR__, 2 );
		$script  = $this->root . '/case-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$prelude = <<<'PHP'
		require_once $REPO . '/tests/Support/provider-dns-stub.php';
		$GLOBALS['wp_version'] = '6.8.0';
		$GLOBALS['wpdb']       = new stdClass();
		$GLOBALS['hooks']      = [];
		$GLOBALS['requests']   = [];
		define('WP_PLUGIN_DIR', $TMP . '/wp-content/plugins');
		mkdir(WP_PLUGIN_DIR, 0700, true);

		final class WP_Error {
			public function __construct(private string $code = 'http_request_failed', private string $msg = 'fail') {}
			public function get_error_code(): string { return $this->code; }
			public function get_error_message(): string { return $this->msg; }
		}
		function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
		function add_action(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
		function add_filter(string $tag, callable $cb, int $prio = 10, int $args = 1): bool { $GLOBALS['hooks'][$tag][] = $cb; return true; }
		function do_action(string $tag, mixed ...$args): void { foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) { $cb(...$args); } }
		function apply_filters(string $tag, mixed $value, mixed ...$args): mixed {
			foreach ($GLOBALS['hooks'][$tag] ?? [] as $cb) {
				$value = $cb($value, ...$args);
			}
			return $value;
		}
		function did_action(string $tag): int { return 0; }
		function doing_action(?string $tag = null): bool { return false; }
		function is_multisite(): bool { return false; }
		function get_current_network_id(): int { return 1; }
		function get_current_blog_id(): int { return 1; }
		function wp_normalize_path(string $p): string { return str_replace('\\', '/', $p); }
		function get_filesystem_method(): string { return 'direct'; }
		function wp_http_validate_url(string $u): string { return $u; }
		function wp_tempnam(string $n): string|false { $p = tempnam(sys_get_temp_dir(), 'jm-'); if (is_string($p)) { chmod($p, 0600); } return $p; }
		function wp_remote_retrieve_response_code(array $r): int { return (int) ($r['response']['code'] ?? 0); }
		function wp_remote_retrieve_header(array $r, string $n): mixed { return $r['headers'][strtolower($n)] ?? ''; }
		function wp_remote_retrieve_body(array $r): string { return (string) ($r['body'] ?? ''); }
		function wp_safe_remote_get(string $url, array $args): array|WP_Error {
			$GLOBALS['requests'][] = ['url' => $url, 'headers' => $args['headers'] ?? [], 'redirection' => $args['redirection'] ?? null];
			return ($GLOBALS['http_handler'])($url, $args);
		}
		$make_plugin = static function (string $slug, string $ver, string $uri) use ($TMP): string {
			$dir = $TMP . '/wp-content/plugins/' . $slug;
			mkdir($dir, 0700, true);
			$file = $dir . '/' . $slug . '.php';
			file_put_contents($file, "<?php\n/*\nPlugin Name: Demo {$slug}\nVersion: {$ver}\nRequires PHP: 8.2\nRequires at least: 6.5\nUpdate URI: {$uri}\n*/\n");
			return $file;
		};
		$make_zip = static function (string $slug, string $ver, string $uri) use ($TMP): string {
			$path = $TMP . '/' . $slug . '-' . $ver . '.zip';
			$zip  = new ZipArchive();
			$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
			$zip->addFromString($slug . '/' . $slug . '.php', "<?php\n/*\nPlugin Name: Demo {$slug}\nVersion: {$ver}\nRequires PHP: 8.2\nRequires at least: 6.5\nUpdate URI: {$uri}\n*/\n");
			$zip->close();
			return (string) file_get_contents($path);
		};
		PHP;
		$code    = "<?php\ndeclare(strict_types=1);\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
			. '$REPO = ' . var_export( $repo, true ) . ";\n"
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture path as PHP literal.
			. '$TMP = ' . var_export( $this->root . '/run-' . bin2hex( random_bytes( 4 ) ), true ) . ";\n"
			. "mkdir(\$TMP, 0700, true);\n"
			. $prelude . "\n"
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
