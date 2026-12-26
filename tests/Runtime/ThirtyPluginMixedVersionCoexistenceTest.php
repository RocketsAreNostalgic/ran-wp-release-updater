<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Mandatory 30-plugin mixed-version, older-copy-wins, Strauss/PHP-Scoper prefixed-copy,
 * and mixed-target coexistence proof against the frozen protocol-15 baseline (#305 §6.A).
 */
final class ThirtyPluginMixedVersionCoexistenceTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/thirty-plugin-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp root for 30-plugin subprocess proofs.
		mkdir( $this->root, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle method name.
	protected function tearDown(): void {
		$workspace = dirname( __DIR__, 2 ) . '/.workspaces/p0.5/php-tmp/';
		if ( ! str_starts_with( $this->root, $workspace . 'thirty-plugin-' ) || ! is_dir( $this->root ) ) {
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

	public function test_thirty_plugins_mixed_versions_oldest_first_and_newest_first_elect_same_winner(): void {
		$older = $this->copy_current_runtime( $this->root . '/copy-older', '1.0.0-beta.34', '8.2.0' );
		$newer = $this->copy_current_runtime( $this->root . '/copy-newer', '1.2.0', '8.2.0' );

		foreach ( array( 'oldest_first', 'newest_first' ) as $order ) {
			$result = $this->run_subprocess(
				array(
					'OLDER' => $older,
					'NEWER' => $newer,
					'ORDER' => $order,
				),
				<<<'PHP'
				$handles = [];
				$load = static function (int $i, string $copy_root) use (&$handles, $make_plugin): void {
					$slug = sprintf('plugin-%02d', $i);
					$file = $make_plugin($slug, '1.0.0', 'https://github.com/acme/' . $slug);
					$reg  = require $copy_root . '/bootstrap.php';
					$h    = $reg->plugin($file, 'acme/' . $slug, (string) (10000 + $i));
					$h->register();
					$handles[$slug] = $h;
				};
				if ('oldest_first' === $ORDER) {
					for ($i = 1; $i <= 15; ++$i) { $load($i, $OLDER); }
					for ($i = 16; $i <= 30; ++$i) { $load($i, $NEWER); }
				} else {
					for ($i = 16; $i <= 30; ++$i) { $load($i, $NEWER); }
					for ($i = 1; $i <= 15; ++$i) { $load($i, $OLDER); }
				}
				do_action('after_setup_theme');

				$codes  = array_map(static fn (object $h): string => $h->status()['code'], $handles);
				$active = count(array_filter($codes, static fn (string $c): bool => 'target_active' === $c));
				$broker = $GLOBALS['ran_wp_release_updater_v1_broker_p16'];
				$diag   = $broker->diagnostics();
				echo json_encode([
					'active' => $active,
					'total' => count($handles),
					'logical_targets' => $diag['logical_target_count'],
					'selected_version' => $diag['selected_package_version'] ?? null,
					'selected_root' => realpath((new ReflectionClass(\RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class))->getFileName()),
					'expected_root' => realpath($NEWER . '/src/WordPress/NativePackageUpdater.php'),
					'failures' => $GLOBALS['runtime_failures'],
				], JSON_THROW_ON_ERROR);
				PHP
			);

			self::assertSame( 30, $result['total'], $order );
			self::assertSame( 30, $result['active'], $order );
			self::assertSame( 30, $result['logical_targets'], $order );
			self::assertSame( $result['expected_root'], $result['selected_root'], 'Newest compatible copy (1.2.0) must win regardless of load order: ' . $order );
			self::assertSame( array(), $result['failures'], 'Zero runtime_failed_v1 events expected for ' . $order );
		}
	}

	public function test_older_copy_wins_election_via_php_floor_and_serves_newer_with_source_and_json_manifest(): void {
		$older = $this->copy_current_runtime( $this->root . '/floor-older', '1.0.0-beta.34', '8.2.0' );
		$newer = $this->copy_current_runtime( $this->root . '/floor-newer', '1.2.0', '99.0.0' );

		$result = $this->run_subprocess(
			array(
				'OLDER' => $older,
				'NEWER' => $newer,
			),
			<<<'PHP'
			$zip_a = $make_zip('newer-obj', '2.0.0', 'https://releases.example.com/acme/newer-obj');
			$zip_b = $make_zip('newer-jm', '2.1.0', 'https://cdn-origin.example.com/acme/newer-jm');
			$manifest_json = json_encode([
				'package_id' => 'pkg-newer-jm',
				'releases' => [
					[
						'id' => 'jm-210',
						'tag' => 'v2.1.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'newer-jm-2.1.0.zip',
						'size' => strlen($zip_b),
						'sha256' => hash('sha256', $zip_b),
						'zip_url' => 'https://cdn-origin.example.com/zips/newer-jm-2.1.0.zip',
					],
				],
			], JSON_THROW_ON_ERROR);

			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifest_json, $zip_a, $zip_b): array {
				if (str_ends_with($url, '/releases.json')) {
					return ['response' => ['code' => 200], 'headers' => [], 'body' => $manifest_json];
				}
				$bytes = str_contains($url, 'newer-obj') ? $zip_a : $zip_b;
				file_put_contents($args['filename'], $bytes);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			};

			// Older copy registers a standard GitHub target.
			$f_old = $make_plugin('older-gh', '1.0.0', 'https://github.com/acme/older-gh');
			$r_old = require $OLDER . '/bootstrap.php';
			$h_old = $r_old->plugin($f_old, 'acme/older-gh', '9001');
			$h_old->register();

			// Newer copy (php_floor 99.0.0, loses election!) registers with_source() omitting defaults AND json_manifest().
			$f_obj = $make_plugin('newer-obj', '1.0.0', 'https://releases.example.com/acme/newer-obj');
			$f_jm  = $make_plugin('newer-jm', '1.0.0', 'https://cdn-origin.example.com/acme/newer-jm');
			$r_new = require $NEWER . '/bootstrap.php';

			$custom_obj = new class($zip_a) {
				public function __construct(private string $bytes) {}
				public function source_identity(): string { return 'acme_obj'; }
				public function web_origin(): string { return 'https://releases.example.com'; }
				public function list_releases(array $c): array {
					return [
						'ok' => true,
						'candidates' => [
							[
								'release_identity' => 'obj-200',
								'tag' => 'v2.0.0',
								'published_at' => '2026-01-15T12:00:00Z',
								'expected_asset_names' => ['newer-obj-2.0.0.zip'],
								'artifact_identity' => 'asset-obj-200',
								'artifact_sha256' => hash('sha256', $this->bytes),
							],
						],
					];
				}
				public function resolve_release(string $id, ?string $tag = null): array {
					return [
						'ok' => true,
						'repository_identity' => 'pkg-newer-obj',
						'release_identity' => $id,
						'tag' => 'v2.0.0',
						'artifact_filename' => 'newer-obj-2.0.0.zip',
						'artifact_identity' => 'asset-obj-200',
						'artifact_size' => strlen($this->bytes),
						'artifact_sha256' => hash('sha256', $this->bytes),
						'download' => [
							'url' => 'https://releases.example.com/zips/newer-obj-2.0.0.zip',
							'allowed_origins' => ['https://releases.example.com'],
						],
					];
				}
			};

			$h_obj = $r_new->with_source($custom_obj)->plugin($f_obj, 'acme/newer-obj', 'pkg-newer-obj');
			$h_jm  = $r_new->json_manifest('https://cdn-origin.example.com/acme/newer-jm/releases.json')
				->plugin($f_jm, 'acme/newer-jm', 'pkg-newer-jm');
			$h_obj->register();
			$h_jm->register();

			do_action('after_setup_theme');

			$obj_insp = $r_new->with_source($custom_obj)->releases('plugin', 'acme/newer-obj', 'pkg-newer-obj')->inspect('obj-200', 'v2.0.0');
			$jm_insp  = $r_new->json_manifest('https://cdn-origin.example.com/acme/newer-jm/releases.json')
				->releases('plugin', 'acme/newer-jm', 'pkg-newer-jm')
				->inspect('jm-210', 'v2.1.0');
			$jm_offer = apply_filters(
				'update_plugins_cdn-origin.example.com',
				false,
				['Version' => '1.0.0', 'UpdateURI' => 'https://cdn-origin.example.com/acme/newer-jm'],
				'newer-jm/newer-jm.php',
				[]
			);

			echo json_encode([
				'selected_root' => realpath((new ReflectionClass(\RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class))->getFileName()),
				'expected_older_root' => realpath($OLDER . '/src/WordPress/NativePackageUpdater.php'),
				's_old' => $h_old->status()['code'],
				's_obj' => $h_obj->status()['code'],
				's_jm' => $h_jm->status()['code'],
				'obj_insp_ok' => $obj_insp['ok'],
				'jm_insp_ok' => $jm_insp['ok'],
				'jm_offer_version' => is_array($jm_offer) ? ($jm_offer['version'] ?? null) : null,
				'failures' => $GLOBALS['runtime_failures'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( $result['expected_older_root'], $result['selected_root'], 'Older baseline copy must win when newer copy requires PHP 99.0.0.' );
		self::assertSame( 'target_active', $result['s_old'] );
		self::assertSame( 'target_active', $result['s_obj'] );
		self::assertSame( 'target_active', $result['s_jm'] );
		self::assertTrue( $result['obj_insp_ok'], 'Newer plugin with_source() omitting defaults must work through older elected runtime.' );
		self::assertTrue( $result['jm_insp_ok'], 'Newer plugin json_manifest() must work through older elected runtime.' );
		self::assertSame( '2.1.0', $result['jm_offer_version'] );
		self::assertSame( array(), $result['failures'] );
	}

	public function test_strauss_or_php_scoper_prefixed_copy_coexists_with_unprefixed_copy_without_disabling_broker(): void {
		$unprefixed = $this->copy_current_runtime( $this->root . '/copy-unprefixed', '1.0.0-beta.34', '8.2.0' );
		$prefixed   = $this->create_prefixed_runtime( $this->root . '/copy-prefixed', 'Acme\\Vendor' );

		$result = $this->run_subprocess(
			array(
				'UNPREFIXED' => $unprefixed,
				'PREFIXED'   => $prefixed,
			),
			<<<'PHP'
			$f_plain = $make_plugin('plain-plugin', '1.0.0', 'https://github.com/acme/plain-plugin');
			$f_pref  = $make_plugin('prefixed-plugin', '1.0.0', 'https://releases.example.com/acme/prefixed-plugin');

			$zip_pref = $make_zip('prefixed-plugin', '2.0.0', 'https://releases.example.com/acme/prefixed-plugin');
			$manifest = json_encode([
				'package_id' => 'pkg-prefixed',
				'releases' => [
					[
						'id' => 'pref-200',
						'tag' => 'v2.0.0',
						'published_at' => '2026-01-15T12:00:00Z',
						'filename' => 'prefixed-plugin-2.0.0.zip',
						'size' => strlen($zip_pref),
						'sha256' => hash('sha256', $zip_pref),
						'zip_url' => 'https://releases.example.com/zips/prefixed-plugin-2.0.0.zip',
					],
				],
			], JSON_THROW_ON_ERROR);
			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifest, $zip_pref): array {
				if (str_ends_with($url, '/releases.json')) {
					return ['response' => ['code' => 200], 'headers' => [], 'body' => $manifest];
				}
				file_put_contents($args['filename'], $zip_pref);
				chmod($args['filename'], 0600);
				return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
			};

			// Load unprefixed FIRST, then prefixed SECOND in the exact same PHP request!
			$r_plain = require $UNPREFIXED . '/bootstrap.php';
			$h_plain = $r_plain->plugin($f_plain, 'acme/plain-plugin', '5001');
			$h_plain->register();

			$r_pref = require $PREFIXED . '/bootstrap.php';
			$h_pref = $r_pref->json_manifest('https://releases.example.com/acme/prefixed-plugin/releases.json')
				->plugin($f_pref, 'acme/prefixed-plugin', 'pkg-prefixed');
			$h_pref->register();

			do_action('after_setup_theme');

			$pref_broker_key = 'ran_wp_release_updater_v1_broker_p16_' . hash('sha256', 'Acme\\Vendor\\RAN\\WPReleaseUpdater\\V1\\Runtime\\RequestBroker');
			$pref_insp       = $r_pref->json_manifest('https://releases.example.com/acme/prefixed-plugin/releases.json')
				->releases('plugin', 'acme/prefixed-plugin', 'pkg-prefixed')
				->inspect('pref-200', 'v2.0.0');

			echo json_encode([
				'plain_broker_set' => isset($GLOBALS['ran_wp_release_updater_v1_broker_p16']),
				'pref_broker_set' => isset($GLOBALS[$pref_broker_key]),
				'distinct_brokers' => ($GLOBALS['ran_wp_release_updater_v1_broker_p16'] ?? null) !== ($GLOBALS[$pref_broker_key] ?? null),
				'plain_status' => $h_plain->status()['code'],
				'pref_status' => $h_pref->status()['code'],
				'plain_diag_state' => $r_plain->diagnostics()['state'],
				'pref_diag_state' => $r_pref->diagnostics()['state'],
				'pref_insp_ok' => $pref_insp['ok'],
				'failures' => $GLOBALS['runtime_failures'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertTrue( $result['plain_broker_set'], 'Unprefixed broker global must remain intact.' );
		self::assertTrue( $result['pref_broker_set'], 'Prefixed copy must bind its own hashed broker key.' );
		self::assertTrue( $result['distinct_brokers'], 'Prefixed and unprefixed brokers must be distinct isolated instances.' );
		self::assertSame( 'target_active', $result['plain_status'] );
		self::assertSame( 'target_active', $result['pref_status'] );
		self::assertSame( 'active', $result['plain_diag_state'] );
		self::assertSame( 'active', $result['pref_diag_state'] );
		self::assertTrue( $result['pref_insp_ok'], 'Prefixed copy must run json_manifest() inspection end-to-end.' );
		self::assertSame( array(), $result['failures'], 'Prefixed/unprefixed coexistence must produce zero runtime failures.' );
	}

	public function test_thirty_concurrent_mixed_targets_active_simultaneously_with_zero_cross_contamination(): void {
		$older = $this->copy_current_runtime( $this->root . '/mix-older', '1.0.0-beta.34', '8.2.0' );
		$newer = $this->copy_current_runtime( $this->root . '/mix-newer', '1.2.0', '8.2.0' );

		$result = $this->run_subprocess(
			array(
				'OLDER' => $older,
				'NEWER' => $newer,
			),
			<<<'PHP'
			$zips      = [];
			$manifests = [];
			for ($i = 1; $i <= 30; ++$i) {
				$slug = sprintf('mix-%02d', $i);
				$ver  = '2.' . $i . '.0';
				$host = match (true) {
					$i <= 10 => 'github.com',
					$i <= 18 => 'manifest.example.com',
					$i <= 24 => 'objects.example.com',
					$i <= 28 => 'closures.example.com',
					default  => 'manager.example.com',
				};
				$uri = 'https://' . $host . '/acme/' . $slug;
				$zips[$slug] = $make_zip($slug, $ver, $uri);
				$manifests[$slug] = json_encode([
					'package_id' => 'pkg-' . $slug,
					'releases' => [
						[
							'id' => 'rel-' . $slug,
							'tag' => 'v' . $ver,
							'published_at' => '2026-01-15T12:00:00Z',
							'filename' => $slug . '-' . $ver . '.zip',
							'size' => strlen($zips[$slug]),
							'sha256' => hash('sha256', $zips[$slug]),
							'zip_url' => 'https://' . $host . '/zips/' . $slug . '-' . $ver . '.zip',
						],
					],
				], JSON_THROW_ON_ERROR);
			}

			$GLOBALS['seen_tokens'] = [];
			$GLOBALS['http_handler'] = static function (string $url, array $args) use ($manifests, $zips): array {
				if (preg_match('#/acme/(mix-\d\d)/releases\.json\z#', $url, $m)) {
					$GLOBALS['seen_tokens'][$m[1]] = $args['headers']['Authorization'] ?? null;
					return ['response' => ['code' => 200], 'headers' => [], 'body' => $manifests[$m[1]]];
				}
				if (preg_match('#/zips/(mix-\d\d)-#', $url, $m)) {
					file_put_contents($args['filename'], $zips[$m[1]]);
					chmod($args['filename'], 0600);
					return ['response' => ['code' => 200], 'headers' => [], 'body' => ''];
				}
				return ['response' => ['code' => 404], 'headers' => [], 'body' => ''];
			};

			$handles = [];
			$sources = [];
			for ($i = 1; $i <= 30; ++$i) {
				$slug = sprintf('mix-%02d', $i);
				$ver  = '2.' . $i . '.0';
				$copy = 0 === ($i % 2) ? $NEWER : $OLDER;
				$reg  = require $copy . '/bootstrap.php';

				if ($i <= 10) {
					// 10 GitHub targets.
					$file = $make_plugin($slug, '1.0.0', 'https://github.com/acme/' . $slug);
					$h    = $reg->plugin($file, 'acme/' . $slug, (string) (20000 + $i));
				} elseif ($i <= 18) {
					// 8 json_manifest() targets with unique per-target credentials.
					$file  = $make_plugin($slug, '1.0.0', 'https://manifest.example.com/acme/' . $slug);
					$token = 'tok-' . $slug;
					$h     = $reg->json_manifest('https://manifest.example.com/acme/' . $slug . '/releases.json', [], static fn (): string => $token)
						->plugin($file, 'acme/' . $slug, 'pkg-' . $slug);
				} elseif ($i <= 24) {
					// 6 with_source() custom plain PHP objects.
					$file = $make_plugin($slug, '1.0.0', 'https://objects.example.com/acme/' . $slug);
					$obj  = new class($slug, $ver, $zips[$slug]) {
						public function __construct(private string $s, private string $v, private string $b) {}
						public function source_identity(): string { return 'obj_' . str_replace('-', '_', $this->s); }
						public function web_origin(): string { return 'https://objects.example.com'; }
						public function list_releases(array $c): array {
							return ['ok' => true, 'candidates' => [[
								'release_identity' => 'rel-' . $this->s,
								'tag' => 'v' . $this->v,
								'published_at' => '2026-01-15T12:00:00Z',
								'expected_asset_names' => [$this->s . '-' . $this->v . '.zip'],
								'artifact_identity' => 'asset-' . $this->s,
								'artifact_sha256' => hash('sha256', $this->b),
							]]];
						}
						public function resolve_release(string $id, ?string $tag = null): array {
							return [
								'ok' => true,
								'repository_identity' => 'pkg-' . $this->s,
								'release_identity' => $id,
								'tag' => 'v' . $this->v,
								'artifact_filename' => $this->s . '-' . $this->v . '.zip',
								'artifact_identity' => 'asset-' . $this->s,
								'artifact_size' => strlen($this->b),
								'artifact_sha256' => hash('sha256', $this->b),
								'download' => ['url' => 'https://objects.example.com/zips/' . $this->s . '-' . $this->v . '.zip', 'allowed_origins' => ['https://objects.example.com']],
							];
						}
					};
					$h = $reg->with_source($obj)->plugin($file, 'acme/' . $slug, 'pkg-' . $slug);
				} elseif ($i <= 28) {
					// 4 with_release_source() inline closure targets.
					$file  = $make_plugin($slug, '1.0.0', 'https://closures.example.com/acme/' . $slug);
					$bytes = $zips[$slug];
					$h     = $reg->with_release_source(
						'cls_' . str_replace('-', '_', $slug),
						'https://closures.example.com',
						static fn (array $c): array => ['ok' => true, 'candidates' => [[
							'release_identity' => 'rel-' . $slug,
							'tag' => 'v' . $ver,
							'published_at' => '2026-01-15T12:00:00Z',
							'expected_asset_names' => [$slug . '-' . $ver . '.zip'],
							'artifact_identity' => 'asset-' . $slug,
							'artifact_sha256' => hash('sha256', $bytes),
						]]],
						static fn (string $id, ?string $tag = null): array => [
							'ok' => true,
							'repository_identity' => 'pkg-' . $slug,
							'release_identity' => $id,
							'tag' => 'v' . $ver,
							'artifact_filename' => $slug . '-' . $ver . '.zip',
							'artifact_identity' => 'asset-' . $slug,
							'artifact_size' => strlen($bytes),
							'artifact_sha256' => hash('sha256', $bytes),
							'download' => ['url' => 'https://closures.example.com/zips/' . $slug . '-' . $ver . '.zip', 'allowed_origins' => ['https://closures.example.com']],
						]
					)->plugin($file, 'acme/' . $slug, 'pkg-' . $slug);
				} else {
					// 2 manager-controlled targets (disabled native + releases() + check_releases_v1 control filter).
					$file = $make_plugin($slug, '1.0.0', 'https://manager.example.com/acme/' . $slug);
					$jm   = $reg->json_manifest('https://manager.example.com/acme/' . $slug . '/releases.json');
					$h    = $jm->plugin($file, 'acme/' . $slug, 'pkg-' . $slug, update_policy: 'disabled');
					$sources[$slug] = $jm->releases('plugin', 'acme/' . $slug, 'pkg-' . $slug);
				}
				$h->register();
				$handles[$slug] = $h;
			}

			do_action('after_setup_theme');

			// Verify isolated update offers across manifest, object, and closure targets, and control-filter + releases() on manager targets.
			$offers = [];
			foreach ([11 => 'manifest.example.com', 18 => 'manifest.example.com', 19 => 'objects.example.com', 24 => 'objects.example.com', 25 => 'closures.example.com', 28 => 'closures.example.com'] as $idx => $host) {
				$slug  = sprintf('mix-%02d', $idx);
				$offer = apply_filters('update_plugins_' . $host, false, ['Version' => '1.0.0', 'UpdateURI' => 'https://' . $host . '/acme/' . $slug], $slug . '/' . $slug . '.php', []);
				$offers[$slug] = is_array($offer) ? ($offer['version'] ?? null) : null;
			}
			$manager_checks = [];
			$manager_insp   = [];
			foreach (['mix-29', 'mix-30'] as $slug) {
				$rep = apply_filters('ran_wp_release_updater_check_releases_v1', null, 'plugin', $slug . '/' . $slug . '.php');
				$manager_checks[$slug] = is_array($rep) ? ($rep['candidate_version'] ?? null) : null;
				$insp = $sources[$slug]->inspect('rel-' . $slug, 'v2.' . (int) substr($slug, 4) . '.0');
				$manager_insp[$slug] = $insp['ok'] ? ($insp['value']['version'] ?? null) : null;
			}

			$active_count = count(array_filter($handles, static fn (object $h): bool => 'target_active' === $h->status()['code']));
			echo json_encode([
				'active_count' => $active_count,
				'logical_targets' => $GLOBALS['ran_wp_release_updater_v1_broker_p16']->diagnostics()['logical_target_count'],
				'offers' => $offers,
				'seen_tokens' => $GLOBALS['seen_tokens'],
				'manager_checks' => $manager_checks,
				'manager_insp' => $manager_insp,
				'failures' => $GLOBALS['runtime_failures'],
			], JSON_THROW_ON_ERROR);
			PHP
		);

		self::assertSame( 30, $result['active_count'] );
		self::assertSame( 30, $result['logical_targets'] );
		self::assertSame(
			array(
				'mix-11' => '2.11.0',
				'mix-18' => '2.18.0',
				'mix-19' => '2.19.0',
				'mix-24' => '2.24.0',
				'mix-25' => '2.25.0',
				'mix-28' => '2.28.0',
			),
			$result['offers'],
			'Every target must receive its own isolated version offer without cross-contamination.'
		);
		self::assertSame( 'Bearer tok-mix-11', $result['seen_tokens']['mix-11'] ?? null );
		self::assertSame( 'Bearer tok-mix-18', $result['seen_tokens']['mix-18'] ?? null );
		self::assertSame(
			array(
				'mix-29' => '2.29.0',
				'mix-30' => '2.30.0',
			),
			$result['manager_checks']
		);
		self::assertSame(
			array(
				'mix-29' => '2.29.0',
				'mix-30' => '2.30.0',
			),
			$result['manager_insp']
		);
		self::assertSame( array(), $result['failures'] );
	}

	private function extract_baseline_fixture( string $dest ): string {
		$fixture = dirname( __DIR__ ) . '/Fixtures/protocol15-baseline-runtime/runtime.json.gz.base64';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read frozen fixture archive bytes.
		$encoded = trim( (string) file_get_contents( $fixture ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode controlled gzipped fixture archive.
		$gzip = base64_decode( $encoded, true );
		self::assertIsString( $gzip );
		$json = gzdecode( $gzip );
		self::assertIsString( $json );
		$map = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $map );
		foreach ( $map as $rel => $b64 ) {
			$target = $dest . '/' . $rel;
			if ( ! is_dir( dirname( $target ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create fixture subdirectory.
				mkdir( dirname( $target ), 0700, true );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Extract exact frozen fixture bytes.
			file_put_contents( $target, (string) base64_decode( (string) $b64, true ) );
		}
		return $dest;
	}

	private function copy_current_runtime( string $dest, string $package_version, string $php_floor ): string {
		$repo  = dirname( __DIR__, 2 );
		$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php', 'runtime-copy.json' );
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $repo . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof SplFileInfo && $file->isFile() && str_ends_with( $file->getFilename(), '.php' ) ) {
				$files[] = str_replace( DIRECTORY_SEPARATOR, '/', substr( $file->getPathname(), strlen( $repo ) + 1 ) );
			}
		}
		foreach ( $files as $rel ) {
			$target = $dest . '/' . $rel;
			if ( ! is_dir( dirname( $target ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create runtime copy subdirectory.
				mkdir( dirname( $target ), 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Copy exact shipped runtime bytes.
			file_put_contents( $target, (string) file_get_contents( $repo . '/' . $rel ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read copied runtime-copy.json.
		$manifest                    = json_decode( (string) file_get_contents( $dest . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		$manifest['package_version'] = $package_version;
		$manifest['php_floor']       = $php_floor;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write test manifest copy.
		file_put_contents( $dest . '/runtime-copy.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		return $dest;
	}

	private function create_prefixed_runtime( string $dest, string $prefix ): string {
		$this->copy_current_runtime( $dest, '1.0.0-beta.34', '8.2.0' );
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dest, FilesystemIterator::SKIP_DOTS ) );
		$files = array();
		foreach ( $it as $file ) {
			if ( $file instanceof SplFileInfo && $file->isFile() && str_ends_with( $file->getFilename(), '.php' ) ) {
				$files[] = $file->getPathname();
			}
		}
		foreach ( $files as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read copied PHP file for Strauss/PHP-Scoper prefixing simulation.
			$src = (string) file_get_contents( $path );
			// Simulate Strauss/PHP-Scoper namespace prefixing on namespace declarations, use imports, and FQCN references (without double-prefixing).
			$src = (string) preg_replace(
				'/(?<![A-Za-z0-9_\\\\])(\\\\?)RAN\\\\WPReleaseUpdater\\\\V1\\b/',
				'$1' . $prefix . '\\RAN\\WPReleaseUpdater\\V1',
				$src
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write simulated prefixed PHP copy.
			file_put_contents( $path, $src );
		}
		return $dest;
	}

	public function test_protocol_15_and_16_coexistence_preserves_first_loaded_broker_in_both_load_orders(): void {
		$p15 = $this->extract_baseline_fixture( $this->root . '/cross-p15' );
		$p16 = $this->copy_current_runtime( $this->root . '/cross-p16', '1.2.0', '8.2.0' );

		foreach ( array( 'p15_first', 'p16_first' ) as $order ) {
			$result = $this->run_subprocess(
				array(
					'P15'   => $p15,
					'P16'   => $p16,
					'ORDER' => $order,
				),
				<<<'PHP'
				$f15 = $make_plugin('plugin-p15', '1.0.0', 'https://github.com/acme/plugin-p15');
				$f16 = $make_plugin('plugin-p16', '1.0.0', 'https://github.com/acme/plugin-p16');
				if ('p15_first' === $ORDER) {
					$r15 = require $P15 . '/bootstrap.php';
					$h15 = $r15->plugin($f15, 'acme/plugin-p15', '9001');
					$h15->register();
					$r16 = require $P16 . '/bootstrap.php';
					$h16 = $r16->plugin($f16, 'acme/plugin-p16', '9002');
					$h16->register();
				} else {
					$r16 = require $P16 . '/bootstrap.php';
					$h16 = $r16->plugin($f16, 'acme/plugin-p16', '9002');
					$h16->register();
					$r15 = require $P15 . '/bootstrap.php';
					$h15 = $r15->plugin($f15, 'acme/plugin-p15', '9001');
					$h15->register();
				}
				do_action('after_setup_theme');

				echo json_encode([
					'p15_status'    => $h15->status()['code'],
					'p16_status'    => $h16->status()['code'],
					'p15_state'     => $r15->diagnostics()['state'],
					'p16_state'     => $r16->diagnostics()['state'],
					'p15_broker'    => isset($GLOBALS['ran_wp_release_updater_v1_broker']),
					'p16_broker'    => isset($GLOBALS['ran_wp_release_updater_v1_broker_p16']),
					'failure_codes' => array_values(array_map(static fn (array $e): string => (string) ($e['code'] ?? ''), $GLOBALS['runtime_failures'])),
					'failures'      => $GLOBALS['runtime_failures'],
				], JSON_THROW_ON_ERROR);
				PHP
			);

			if ( 'p15_first' === $order ) {
				self::assertTrue( $result['p15_broker'], $order );
				self::assertSame( 'active', $result['p15_state'], $order );
				self::assertSame( 'target_active', $result['p15_status'], $order );
				self::assertSame( 'conflict', $result['p16_state'], $order );
				self::assertSame( 'protocol_conflict_inactive', $result['p16_status'], $order );
				self::assertSame( 'runtime_protocol_mismatch', $result['failures'][0]['reason'] ?? null, $order );
				self::assertSame( 'protocol 15, expected 16', $result['failures'][0]['detail'] ?? null, $order );
				self::assertSame( '1.2.0', $result['failures'][0]['copy_version'] ?? null, $order );
			} else {
				self::assertTrue( $result['p16_broker'], $order );
				self::assertSame( 'active', $result['p16_state'], $order );
				self::assertSame( 'target_active', $result['p16_status'], $order );
				self::assertSame( 'conflict', $result['p15_state'], $order );
				self::assertSame( 'protocol_conflict_inactive', $result['p15_status'], $order );
				self::assertSame( 'broker_origin_invalid', $result['failures'][0]['reason'] ?? null, $order );
			}
			self::assertContains( 'protocol_conflict_inactive', $result['failure_codes'], $order );
		}
	}

	/**
	 * @param array<string,string> $vars
	 * @return array<string,mixed>
	 */
	private function run_subprocess( array $vars, string $body ): array {
		$script = $this->root . '/case-' . bin2hex( random_bytes( 4 ) ) . '.php';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals.
		$assign = 'require_once ' . var_export( dirname( __DIR__ ) . '/Support/provider-dns-stub.php', true ) . ";\n";
		foreach ( $vars as $name => $value ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture paths as PHP literals.
			$assign .= '$' . $name . ' = ' . var_export( $value, true ) . ";\n";
		}
		$prelude = <<<'PHP'
		$GLOBALS['wp_version']       = '6.8.0';
		$GLOBALS['wpdb']             = new stdClass();
		$GLOBALS['hooks']            = [];
		$GLOBALS['runtime_failures'] = [];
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
		function wp_tempnam(string $n): string|false { $p = tempnam(sys_get_temp_dir(), 'tp-'); if (is_string($p)) { chmod($p, 0600); } return $p; }
		function wp_remote_retrieve_response_code(array $r): int { return (int) ($r['response']['code'] ?? 0); }
		function wp_remote_retrieve_header(array $r, string $n): mixed { return $r['headers'][strtolower($n)] ?? ''; }
		function wp_remote_retrieve_body(array $r): string { return (string) ($r['body'] ?? ''); }
		function wp_safe_remote_get(string $url, array $args): array|WP_Error {
			return isset($GLOBALS['http_handler']) ? ($GLOBALS['http_handler'])($url, $args) : new WP_Error();
		}
		add_action('ran_wp_release_updater_runtime_failed_v1', static function (mixed $event): void {
			$GLOBALS['runtime_failures'][] = $event;
		});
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
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled temp root path as PHP literal.
			. '$TMP = ' . var_export( $this->root . '/run-' . bin2hex( random_bytes( 4 ) ), true ) . ";\n"
			. "mkdir(\$TMP, 0700, true);\n"
			. $assign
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
