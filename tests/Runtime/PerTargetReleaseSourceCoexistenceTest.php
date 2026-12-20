<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;

/**
 * Verifies dual-bundled-copy load-order safety, per-target custom source coexistence
 * alongside sealed standalone GitHub targets, conflict isolation, and post-download
 * confirmation on digestless hosts.
 */
final class PerTargetReleaseSourceCoexistenceTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$this->root = dirname( __DIR__, 2 )
			. '/.workspaces/p0.2/php-tmp/per-target-coexistence-'
			. bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp root for dual-bundled-copy subprocess fixtures.
		mkdir( $this->root, 0700, true );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		$this->remove_tree( $this->root );
	}

	public function test_dual_bundled_copies_coexist_in_both_load_orders_without_symbol_conflict(): void {
		$copy_low  = $this->package_copy( 'copy-low', '1.0.0-beta.98', 15 );
		$copy_high = $this->package_copy( 'copy-high', '1.0.0-beta.99', 15 );
		$gh_plugin = $this->plugin_fixture( 'standalone-gh', 'https://github.com/acme/standalone-gh' );
		$bb_plugin = $this->plugin_fixture( 'booster-bb', 'https://bitbucket.org/acme/booster-bb' );
		$cg_plugin = $this->plugin_fixture( 'booster-gh', 'https://github.com/acme/booster-gh' );

		foreach ( array( array( $copy_low, $copy_high ), array( $copy_high, $copy_low ) ) as $order ) {
			$result = $this->probe(
				<<<'PHP'
$reg_a = require $data['copies'][0] . '/bootstrap.php';
$reg_b = require $data['copies'][1] . '/bootstrap.php';

$gh_standalone = $reg_a->plugin( $data['gh_plugin'], 'acme/standalone-gh', '1001', 'github' );
$gh_standalone->register();

$list_bb = static function ( array $conditional, bool $asset_binding ): array {
	unset( $conditional, $asset_binding );
	++$GLOBALS['ran_coex_bb_list_calls'];
	return array(
		'ok' => true,
		'candidates' => array(
			array(
				'release_identity' => 'v2.0.0',
				'tag' => 'v2.0.0',
				'prerelease' => false,
				'publication_immutable' => false,
				'published_at' => '2026-12-10T14:25:52.550+01:00',
				'details_url' => 'https://bitbucket.org/acme/booster-bb/downloads',
				'expected_asset_names' => array( 'booster-bb-2.0.0.zip' ),
				'artifact_identity' => 'booster-bb-2.0.0.zip@120:2026-12-10T13:25:52Z',
				'artifact_sha256' => null,
			),
		),
		'conditional' => array( 'etag' => null, 'last_modified' => null ),
		'not_modified' => false,
		'rate_limit' => array( 'limited' => false, 'remaining' => null, 'reset_at' => null, 'retry_after' => 0 ),
		'search_exhausted' => false,
	);
};
$resolve_bb = static function ( string $release_id, ?string $expected_tag ): array {
	return array(
		'ok' => true,
		'repository_identity' => '{bb-uuid-1}',
		'release_identity' => $release_id,
		'tag' => $expected_tag ?? 'v2.0.0',
		'prerelease' => false,
		'details_url' => 'https://bitbucket.org/acme/booster-bb/downloads',
		'commit_identity' => null,
		'artifact_filename' => 'booster-bb-2.0.0.zip',
		'artifact_identity' => 'booster-bb-2.0.0.zip@120:2026-12-10T13:25:52Z',
		'artifact_size' => null,
		'artifact_sha256' => null,
		'assurance_facts' => array(
			'provenance_verified' => false,
			'publication_immutable' => false,
		),
		'download' => array(
			'url' => 'https://api.bitbucket.org/2.0/repositories/acme/booster-bb/downloads/booster-bb-2.0.0.zip',
			'allowed_origins' => array( 'https://api.bitbucket.org' ),
		),
	);
};

$bb_reg = $reg_b
	->with_allow_mutable_automatic_updates( true )
	->with_release_source( 'booster-bitbucket', 'https://bitbucket.org', $list_bb, $resolve_bb, 'https://bitbucket.org/acme/booster-bb' );
$bb_target = $bb_reg->plugin( $data['bb_plugin'], 'acme/booster-bb', '{bb-uuid-1}', 'bitbucket', 'stable', 'automatic' );
$bb_target->register();

// Same exact declaration deduplicates cleanly.
$bb_dup = $bb_reg->plugin( $data['bb_plugin'], 'acme/booster-bb', '{bb-uuid-1}', 'bitbucket', 'stable', 'automatic' );
$bb_dup->register();

// Conflicting allow_mutable_automatic_updates or source fails closed for that submission only.
$bb_conflict_opt = $reg_b
	->with_release_source( 'booster-bitbucket', 'https://bitbucket.org', $list_bb, $resolve_bb, 'https://bitbucket.org/acme/booster-bb' )
	->plugin( $data['bb_plugin'], 'acme/booster-bb', '{bb-uuid-1}', 'bitbucket', 'stable', 'automatic' );
$bb_conflict_opt->register();

// Booster-style custom GitHub target coexists alongside standalone sealed GitHub target.
$gh_custom_list = static fn (): array => array(
	'ok' => true,
	'candidates' => array(),
	'conditional' => array( 'etag' => null, 'last_modified' => null ),
	'not_modified' => false,
	'rate_limit' => array( 'limited' => false, 'remaining' => null, 'reset_at' => null, 'retry_after' => 0 ),
	'search_exhausted' => false,
);
$gh_custom_resolve = static fn (): array => array( 'ok' => false, 'code' => 'release_unavailable' );
$gh_custom = $reg_b
	->with_release_source( 'booster-github', 'https://github.com', $gh_custom_list, $gh_custom_resolve )
	->plugin( $data['cg_plugin'], 'acme/booster-gh', '2002', 'github' );
$gh_custom->register();

$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$activation = $broker->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0' ) );

// Prospective release_source() through the winning copy using array/scalar/closure seam.
$prospective = $bb_reg->releases( 'plugin', 'acme/booster-bb', '{bb-uuid-1}', 'bitbucket' );
$listed = $prospective->list();

$selected_class_file = ( new ReflectionClass( \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::class ) )->getFileName();
$selected_root = is_string( $selected_class_file ) ? realpath( dirname( $selected_class_file, 3 ) ) : null;

echo json_encode(
	array(
		'activation' => $activation['code'],
		'selected_root' => $selected_root,
		'gh_standalone' => $gh_standalone->status()['code'],
		'bb_target' => $bb_target->status()['code'],
		'bb_dup' => $bb_dup->status()['code'],
		'bb_conflict' => $bb_conflict_opt->status()['code'],
		'gh_custom' => $gh_custom->status()['code'],
		'hooks' => array_values( array_unique( array_column( $GLOBALS['ran_coex_hooks'], 'hook' ) ) ),
		'listed_ok' => $listed['ok'],
		'listed_code' => $listed['code'],
		'listed_published_at' => $listed['value']['candidates'][0]['published_at'] ?? null,
		'listed_artifact_sha256_present' => array_key_exists( 'artifact_sha256', $listed['value']['candidates'][0] ?? array() ),
		'listed_artifact_sha256' => $listed['value']['candidates'][0]['artifact_sha256'] ?? null,
		'bb_list_calls' => $GLOBALS['ran_coex_bb_list_calls'],
	),
	JSON_THROW_ON_ERROR
);
PHP,
				array(
					'copies'    => $order,
					'gh_plugin' => $gh_plugin,
					'bb_plugin' => $bb_plugin,
					'cg_plugin' => $cg_plugin,
				)
			);

			self::assertSame( 'runtime_active', $result['activation'] );
			self::assertSame( realpath( $copy_high ), $result['selected_root'] );
			self::assertSame( 'target_active', $result['gh_standalone'] );
			self::assertSame( 'target_active', $result['bb_target'] );
			self::assertSame( 'target_active', $result['bb_dup'] );
			self::assertSame( 'target_declaration_conflict', $result['bb_conflict'] );
			self::assertSame( 'target_active', $result['gh_custom'] );
			self::assertContains( 'update_plugins_github.com', $result['hooks'] );
			self::assertContains( 'update_plugins_bitbucket.org', $result['hooks'] );
			self::assertTrue( $result['listed_ok'] );
			self::assertSame( 'releases_listed', $result['listed_code'] );
			self::assertSame( '2026-12-10T13:25:52Z', $result['listed_published_at'] );
			self::assertTrue( $result['listed_artifact_sha256_present'] );
			self::assertNull( $result['listed_artifact_sha256'] );
			self::assertSame( 1, $result['bb_list_calls'] );
		}
	}

	public function test_mixed_protocol_13_and_14_copies_fail_closed_and_record_outcome_in_both_load_orders(): void {
		$copy_p14 = $this->package_copy( 'copy-p14', '1.0.0-beta.99', 15 );
		$copy_p13 = $this->package_copy( 'copy-p13', '1.0.0-beta.98', 13 );

		foreach ( array(
			'p13_then_p14' => array( $copy_p13, $copy_p14, 'protocol 13, expected 15' ),
			'p14_then_p13' => array( $copy_p14, $copy_p13, 'protocol 15, expected 13' ),
		) as $label => $case ) {
			$result = $this->probe(
				<<<'PHP'
function do_action( string $hook, mixed ...$args ): void {
	if ( 'ran_wp_release_updater_runtime_failed_v1' === $hook ) {
		$GLOBALS['ran_coex_failures'][] = $args[0] ?? null;
	}
}
$GLOBALS['ran_coex_failures'] = array();
$reg_a  = require $data['copies'][0] . '/bootstrap.php';
$reg_b  = require $data['copies'][1] . '/bootstrap.php';
$src_a  = $reg_a->releases( 'plugin', 'acme/example', '123456789', 'github' );
$src_b  = $reg_b->releases( 'plugin', 'acme/example', '123456789', 'github' );
echo json_encode(
	array(
		'a'        => $reg_a->diagnostics(),
		'b'        => $reg_b->diagnostics(),
		'list_a'   => $src_a->list(),
		'list_b'   => $src_b->list(),
		'failures' => $GLOBALS['ran_coex_failures'],
	),
	JSON_THROW_ON_ERROR
);
PHP,
				array( 'copies' => array( $case[0], $case[1] ) )
			);

			self::assertSame( 'conflict', $result['a']['state'], $label );
			self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['a']['diagnostics'], $label );
			self::assertSame( 'conflict', $result['b']['state'], $label );
			self::assertSame( array( array( 'code' => 'protocol_conflict_inactive' ) ), $result['b']['diagnostics'], $label );
			self::assertSame( 'runtime_unavailable', $result['list_a']['code'], $label );
			self::assertSame( 'runtime_unavailable', $result['list_b']['code'], $label );
			$bootstrap_failures = array_values(
				array_filter(
					$result['failures'],
					static fn( array $event ): bool => 'bootstrap' === ( $event['stage'] ?? null )
				)
			);
			self::assertCount( 1, $bootstrap_failures, $label );
			self::assertSame( 'protocol_conflict_inactive', $bootstrap_failures[0]['code'], $label );
			self::assertSame( 'runtime_protocol_mismatch', $bootstrap_failures[0]['reason'], $label );
			self::assertSame( $case[2], $bootstrap_failures[0]['detail'], $label );
		}
	}

	public function test_releases_handle_preserves_credential_unavailable_and_same_declaration_canonical_uri_rules(): void {
		$copy         = $this->package_copy( 'copy-wire', '1.0.0-beta.99', 15 );
		$plugin       = $this->plugin_fixture( 'wire-bb', 'https://bitbucket.org/acme/wire-bb' );
		$long_locator = str_repeat( 'nested-group/', 24 ) . 'subpath-gl';
		$subpath_uri  = 'https://git.corp.example/gitlab/' . $long_locator;
		$subpath_plug = $this->plugin_fixture( 'subpath-gl', $subpath_uri );

		$result = $this->probe(
			<<<'PHP'
function wp_http_validate_url( string $url ): string {
	return $url;
}
$zip_bytes = '';
$zip_path  = $data['tmp'] . '/wire-source.zip';
$zip       = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString(
	'wire-sub/wire-sub.php',
	"<?php\n/*\nPlugin Name: Wire Sub\nVersion: 1.0.0\nUpdate URI: https://git.corp.example/gitlab/short\n*/\n"
);
$zip->close();
$zip_bytes = (string) file_get_contents( $zip_path );
unlink( $zip_path );
$GLOBALS['ran_wire_zip'] = $zip_bytes;
function wp_tempnam( string $filename = '' ): string {
	unset( $filename );
	$p = tempnam( sys_get_temp_dir(), 'ran-w-' );
	return is_string( $p ) ? $p : '';
}
function is_wp_error( mixed $thing ): bool {
	return false;
}
function wp_safe_remote_get( string $url, array $args = array() ): array {
	unset( $url );
	if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) ) {
		file_put_contents( $args['filename'], $GLOBALS['ran_wire_zip'] );
	}
	return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
}
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) ( $response['response']['code'] ?? 0 );
}
function wp_remote_retrieve_header( array $response, string $header ): string {
	return (string) ( $response['headers'][ strtolower( $header ) ] ?? '' );
}
$reg  = require $data['copy'] . '/bootstrap.php';
$list = static fn (): array => array(
	'ok'               => true,
	'not_modified'     => false,
	'search_exhausted' => false,
	'conditional'      => array( 'etag' => null, 'last_modified' => null ),
	'rate_limit'       => array( 'limited' => false, 'remaining' => 5, 'reset_at' => null, 'retry_after' => 30 ),
	'candidates'       => array(
		array(
			'release_identity'      => 'bad-nbsp',
			'tag'                   => 'v1.0.1',
			'prerelease'            => false,
			'publication_immutable' => false,
			'published_at'          => '2026-12-10T14:25:52Z',
			'details_url'           => "https://bitbucket.org/acme/wire-bb/downloads/\xC2\xA0bad",
			'expected_asset_names'  => array( 'wire-bb-1.0.1.zip' ),
		),
		array(
			'release_identity'      => 'bad-utf8',
			'tag'                   => 'v1.0.2',
			'prerelease'            => false,
			'publication_immutable' => false,
			'published_at'          => '2026-12-10T14:25:52Z',
			'details_url'           => "https://bitbucket.org/acme/wire-bb/downloads/\xFF",
			'expected_asset_names'  => array( 'wire-bb-1.0.2.zip' ),
		),
	),
);
$resolve = static fn ( string $id, ?string $tag ): array => array(
	'ok'                  => true,
	'repository_identity' => '{wire-uuid}',
	'release_identity'    => $id,
	'tag'                 => $tag ?? 'v1.0.0',
	'prerelease'          => false,
	'details_url'         => 'https://bitbucket.org/acme/wire-bb/downloads',
	'commit_identity'     => null,
	'artifact_filename'   => 'wire-bb-1.0.0.zip',
	'artifact_identity'   => 'wire-bb-1.0.0.zip@10:2026-12-10T14:25:52Z',
	'artifact_size'       => null,
	'artifact_sha256'     => null,
	'assurance_facts'     => array(
		'provenance_verified'   => false,
		'publication_immutable' => false,
	),
	'download'            => array(
		'url'             => 'https://api.bitbucket.org/2.0/repositories/acme/wire-bb/downloads/wire-bb-1.0.0.zip',
		'allowed_origins' => array( 'https://api.bitbucket.org' ),
		'authorize'       => static function (): array {
			throw new \RuntimeException( 'Token expired.' );
		},
	),
);
$resolve_long = static fn ( string $id, ?string $tag ): array => array(
	'ok'                  => true,
	'repository_identity' => '42',
	'release_identity'    => $id,
	'tag'                 => $tag ?? 'v1.0.0',
	'prerelease'          => false,
	'details_url'         => 'https://git.corp.example/gitlab/short/-/releases/v1.0.0',
	'commit_identity'     => null,
	'artifact_filename'   => 'wire-sub-1.0.0.zip',
	'artifact_identity'   => 'wire-sub-1.0.0.zip@10:2026-12-10T14:25:52Z',
	'artifact_size'       => null,
	'artifact_sha256'     => null,
	'assurance_facts'     => array(
		'provenance_verified'   => false,
		'publication_immutable' => false,
	),
	'download'            => array(
		'url'             => 'https://git.corp.example/gitlab/short/wire-sub-1.0.0.zip',
		'allowed_origins' => array( 'https://git.corp.example' ),
	),
);

$t_omitted  = $reg->with_release_source( 'bitbucket-wire', 'https://bitbucket.org', $list, $resolve )
	->plugin( $data['plugin'], 'acme/wire-bb', '{wire-uuid}', 'bitbucket', 'stable', 'manual' );
$t_omitted->register();
$t_explicit = $reg->with_release_source( 'bitbucket-wire', 'https://bitbucket.org', $list, $resolve, 'https://bitbucket.org/acme/wire-bb' )
	->plugin( $data['plugin'], 'acme/wire-bb', '{wire-uuid}', 'bitbucket', 'stable', 'manual' );
$t_explicit->register();
$t_invalid  = $reg->with_release_source( 'bitbucket-wire', 'https://bitbucket.org', $list, $resolve, 'https://localhost/acme/wire-bb' )
	->plugin( $data['plugin'], 'acme/wire-bb', '{wire-uuid}', 'bitbucket', 'stable', 'manual' );
$t_invalid->register();
$t_subpath  = $reg->with_release_source( str_repeat( 'a', 184 ), 'https://git.corp.example', $list, $resolve_long, $data['subpath_uri'] )
	->plugin( $data['subpath_plugin'], $data['long_locator'], '42', 'gitlab', 'stable', 'manual' );
$t_subpath->register();
$t_id_185   = $reg->with_release_source( str_repeat( 'a', 185 ), 'https://git.corp.example', $list, $resolve_long, $data['subpath_uri'] )
	->plugin( $data['subpath_plugin'], $data['long_locator'], '42', 'gitlab', 'stable', 'manual' );
$t_id_185->register();

$rel      = $reg->with_release_source( 'bitbucket-wire', 'https://bitbucket.org', $list, $resolve )
	->releases( 'plugin', 'acme/wire-bb', '{wire-uuid}', 'bitbucket', 'stable' );
$rel_512  = $reg->with_release_source( 'gitlab-512', 'https://git.corp.example', $list, $resolve_long, 'https://git.corp.example/gitlab/short' )
	->releases( 'plugin', str_repeat( 'g/', 252 ) . 'repo1234', '42', 'gitlab', 'stable' );
$GLOBALS['ran_wp_release_updater_v1_broker']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0' ) );

$inspect_res     = $rel->inspect( 'v1.0.0', 'v1.0.0' );
$list_after      = $rel->list();
$inspect_512     = $rel_512->inspect( 'v1.0.0', 'v1.0.0' );
$acquire_512     = $rel_512->acquire( 'v1.0.0', 'v1.0.0', $inspect_512['value']['fingerprint'] ?? null );
if ( is_object( $acquire_512['value']['artifact'] ?? null ) ) {
	$acquire_512['value']['artifact']->discard();
}

echo json_encode(
	array(
		'omitted'             => $t_omitted->status()['code'],
		'explicit_dup'        => $t_explicit->status()['code'],
		'invalid_dup'         => $t_invalid->status()['code'],
		'subpath'             => $t_subpath->status()['code'],
		'id_185_code'         => $t_id_185->status()['code'],
		'has_wire_plugin'     => $reg->has_registered_target( 'plugin', 'wire-bb/wire-bb.php' ),
		'has_subpath_plugin'  => $reg->has_registered_target( 'plugin', 'subpath-gl/subpath-gl.php' ),
		'has_missing_plugin'  => $reg->has_registered_target( 'plugin', 'missing/missing.php' ),
		'has_wrong_type'      => $reg->has_registered_target( 'theme', 'wire-bb/wire-bb.php' ),
		'inspect_code'        => $inspect_res['code'],
		'list_after_ok'       => $list_after['ok'],
		'list_after_retry'    => $list_after['value']['rate_limit']['retry_after'] ?? null,
		'list_after_dropped'  => $list_after['value']['diagnostics']['dropped_count'] ?? null,
		'inspect_512_code'    => $inspect_512['code'],
		'acquire_512_code'    => $acquire_512['code'],
	),
	JSON_THROW_ON_ERROR
);
PHP,
			array(
				'copy'           => $copy,
				'plugin'         => $plugin,
				'subpath_plugin' => $subpath_plug,
				'long_locator'   => $long_locator,
				'subpath_uri'    => $subpath_uri,
				'tmp'            => $this->root,
			)
		);

		self::assertSame( 'target_active', $result['omitted'] );
		self::assertSame( 'target_active', $result['explicit_dup'] );
		self::assertNotSame( 'target_active', $result['invalid_dup'] );
		self::assertSame( 'target_active', $result['subpath'] );
		self::assertSame( 'declaration_invalid', $result['id_185_code'] );
		self::assertTrue( $result['has_wire_plugin'] );
		self::assertTrue( $result['has_subpath_plugin'] );
		self::assertFalse( $result['has_missing_plugin'] );
		self::assertFalse( $result['has_wrong_type'] );
		self::assertSame( 'credential_unavailable', $result['inspect_code'] );
		self::assertTrue( $result['list_after_ok'] );
		self::assertSame( 0, $result['list_after_retry'] );
		self::assertSame( 2, $result['list_after_dropped'] );
		self::assertSame( 'release_inspected', $result['inspect_512_code'] );
		self::assertSame( 'release_acquired', $result['acquire_512_code'] );
	}

	public function test_digestless_confirmed_install_defers_sha256_check_until_post_download_and_cleans_up_on_mismatch(): void {
		$copy   = $this->package_copy( 'copy-confirm', '1.0.0-beta.99', 15 );
		$plugin = $this->plugin_fixture( 'confirm-bb', 'https://bitbucket.org/acme/confirm-bb' );

		$result = $this->probe(
			<<<'PHP'
class WP_Upgrader_Skin {}
class Bulk_Plugin_Upgrader_Skin extends WP_Upgrader_Skin {}
class Plugin_Upgrader {
	public mixed $result = null;
	public function __construct( public object $skin ) {}
	/** @param list<string> $plugins @return array<string,mixed> */
	public function bulk_upgrade( array $plugins ): array {
		return array_fill_keys( $plugins, false );
	}
}
$zip_path = $data['tmp'] . '/confirm-source.zip';
$zip = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'confirm-bb/confirm-bb.php', "<?php\n/*\nPlugin Name: confirm-bb\nVersion: 2.0.0\nUpdate URI: https://bitbucket.org/acme/confirm-bb\n*/\n" );
$zip->close();
$zip_bytes = (string) file_get_contents( $zip_path );
unlink( $zip_path );

function wp_http_validate_url( string $url ): string { return $url; }
function wp_safe_remote_get( string $url, array $args ): array {
	file_put_contents( (string) $args['filename'], $GLOBALS['ran_confirm_zip_bytes'] );
	return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
}
function wp_remote_retrieve_response_code( array $r ): int { return $r['response']['code']; }
function wp_remote_retrieve_header( array $r, string $n ): string { unset( $r, $n ); return ''; }
function is_wp_error( mixed $v ): bool { return false; }
function doing_action( string $hook = '' ): bool { unset( $hook ); return false; }
function get_temp_dir(): string { return $GLOBALS['ran_confirm_tmp']; }
function wp_tempnam( string $name ): string|false { return tempnam( $GLOBALS['ran_confirm_tmp'], 'ran-c-' . preg_replace( '/[^a-z0-9]/i', '', $name ) ); }

$GLOBALS['ran_confirm_zip_bytes'] = $zip_bytes;
$GLOBALS['ran_confirm_tmp']       = $data['tmp'];

$reg = require $data['copy'] . '/bootstrap.php';
$list = static fn (): array => array( 'ok' => true, 'candidates' => array(), 'conditional' => array( 'etag' => null, 'last_modified' => null ), 'not_modified' => false, 'rate_limit' => array( 'limited' => false, 'remaining' => null, 'reset_at' => null, 'retry_after' => 0 ), 'search_exhausted' => false );
$resolve = static fn ( string $id, ?string $tag ): array => array(
	'ok' => true,
	'repository_identity' => '{confirm-uuid}',
	'release_identity' => $id,
	'tag' => $tag ?? 'v2.0.0',
	'prerelease' => false,
	'details_url' => 'https://bitbucket.org/acme/confirm-bb/downloads',
	'commit_identity' => null,
	'artifact_filename' => 'confirm-bb-2.0.0.zip',
	'artifact_identity' => 'confirm-bb-2.0.0.zip@' . strlen( $zip_bytes ) . ':2026-12-10T13:25:52Z',
	'artifact_size' => strlen( $zip_bytes ),
	'artifact_sha256' => null,
	'assurance_facts' => array(
		'provenance_verified' => false,
		'publication_immutable' => false,
	),
	'download' => array(
		'url' => 'https://api.bitbucket.org/2.0/repositories/acme/confirm-bb/downloads/confirm-bb-2.0.0.zip',
		'allowed_origins' => array( 'https://api.bitbucket.org' ),
	),
);

$target = $reg
	->with_release_source( 'booster-bitbucket', 'https://bitbucket.org', $list, $resolve )
	->plugin( $data['plugin'], 'acme/confirm-bb', '{confirm-uuid}', 'bitbucket' );
$target->register();
$GLOBALS['ran_wp_release_updater_v1_broker']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 15, 'wordpress_version' => '6.8.0' ) );

$callback = null;
foreach ( $GLOBALS['ran_coex_hooks'] as $entry ) {
	if ( 'ran_wp_release_updater_install_exact_release_v1' === $entry['hook'] ) {
		$callback = $entry['callback'];
		break;
	}
}
$report = $callback(
	null,
	'plugin',
	'confirm-bb/confirm-bb.php',
	'v2.0.0',
	'v2.0.0',
	'2.0.0',
	false,
	array(
		'artifact_identity' => 'confirm-bb-2.0.0.zip@' . strlen( $zip_bytes ) . ':2026-12-10T13:25:52Z',
		'artifact_sha256'   => str_repeat( 'f', 64 ),
		'installed_version' => '1.0.0',
	)
);
$leftover = array_merge(
	glob( $data['tmp'] . '/ran-c-*' ) ?: array(),
	glob( $data['tmp'] . '/ran-wp-release-updater-*' ) ?: array()
);
echo json_encode(
	array(
		'status' => $report['status'],
		'code' => $report['code'],
		'leftover_count' => count( $leftover ),
	),
	JSON_THROW_ON_ERROR
);
PHP,
			array(
				'copy'   => $copy,
				'plugin' => $plugin,
				'tmp'    => $this->root,
			)
		);

		self::assertSame( 'refused', $result['status'] );
		self::assertSame( 'confirmation_changed', $result['code'] );
		self::assertSame( 0, $result['leftover_count'] );
	}

	private function package_copy( string $name, string $version, int $protocol ): string {
		$source = dirname( __DIR__, 2 );
		$target = $this->root . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated physical copy fixture.
		mkdir( $target, 0700, true );
		foreach ( array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local repository PHP source to clone physical copy fixture.
			$bytes = (string) file_get_contents( $source . '/' . $file );
			if ( 13 === $protocol ) {
				$bytes = str_replace( array( 'array( 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15 )', 'return 15;', '15 !==', '15 ===', 'expected 15', "'protocol_version'     => 15" ), array( 'array( 5, 6, 7, 8, 9, 10, 11, 12, 13 )', 'return 13;', '13 !==', '13 ===', 'expected 13', "'protocol_version'     => 13" ), $bytes );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated physical copy fixture file.
			file_put_contents( $target . '/' . $file, $bytes );
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $entry ) {
			if ( ! $entry->isFile() || 'php' !== $entry->getExtension() ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( $entry->getPathname(), strlen( $source ) + 1 ) );
			$dest     = $target . '/' . $relative;
			$dir      = dirname( $dest );
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create nested src directories in physical copy fixture.
				mkdir( $dir, 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local repository PHP source for physical copy fixture.
			$bytes = (string) file_get_contents( $entry->getPathname() );
			if ( 13 === $protocol ) {
				$bytes = str_replace( array( 'return 15;', '15 !==', '15 ===', 'expected 15', "'runtime_protocol'  => 15", "'protocol_version'     => 15" ), array( 'return 13;', '13 !==', '13 ===', 'expected 13', "'runtime_protocol'  => 13", "'protocol_version'     => 13" ), $bytes );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write physical copy fixture source file.
			file_put_contents( $dest, $bytes );
		}
		$manifest = array(
			'package_revision' => $this->identity( $target ),
			'package_version'  => $version,
			'php_floor'        => '8.2.0',
			'runtime_file'     => 'runtime.php',
			'runtime_protocol' => $protocol,
			'wordpress_floor'  => '6.5.0',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write manifest for isolated physical copy fixture.
		file_put_contents( $target . '/runtime-copy.json', json_encode( $manifest, JSON_THROW_ON_ERROR ) );
		return $target;
	}

	private function plugin_fixture( string $slug, string $update_uri ): string {
		$dir = $this->root . '/plugins/' . $slug;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated plugin fixture directory.
		mkdir( $dir, 0700, true );
		$file = $dir . '/' . $slug . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated plugin header fixture.
		file_put_contents( $file, "<?php\n/*\nPlugin Name: {$slug}\nVersion: 1.0.0\nUpdate URI: {$update_uri}\n*/\n" );
		return $file;
	}

	private function identity( string $root ): string {
		$files = array( 'bootstrap.php', 'json-manifest.php', 'runtime.php' );
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files, SORT_STRING );
		$payload = '';
		foreach ( $files as $file ) {
			$payload .= $file . "\0" . hash_file( 'sha256', $root . '/' . $file ) . "\n";
		}
		return hash( 'sha256', $payload );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function probe( string $body, array $data ): array {
		$file   = $this->root . '/probe-' . bin2hex( random_bytes( 4 ) ) . '.php';
		$prefix = <<<'PHP'
<?php
define( 'WP_PLUGIN_DIR', __PLUGINS__ );
require_once __FAKE_DATABASE__;
function add_filter( string $hook, mixed $callback, int $priority = 10, int $arguments = 1 ): void {
	unset( $priority, $arguments );
	$GLOBALS['ran_coex_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
}
function add_action( string $hook, mixed $callback, int $priority = 10, int $arguments = 1 ): void {
	unset( $priority, $arguments );
	$GLOBALS['ran_coex_hooks'][] = array( 'hook' => $hook, 'callback' => $callback );
}
function remove_action( string $hook, mixed $callback, int $priority = 10 ): void {
	unset( $hook, $callback, $priority );
}
$GLOBALS['ran_coex_hooks'] = array();
$GLOBALS['ran_coex_bb_list_calls'] = 0;
$GLOBALS['wpdb'] = new \RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase( 100 );
$GLOBALS['wp_version'] = '6.8.0';
define( 'FS_METHOD', 'direct' );
function get_filesystem_method(): string { return 'direct'; }
$data = __DATA__;
PHP;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__PLUGINS__', var_export( $this->root . '/plugins', true ), $prefix );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__FAKE_DATABASE__', var_export( dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php', true ), $prefix );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
		$prefix = str_replace( '__DATA__', var_export( $data, true ), $prefix );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess probe script.
		file_put_contents( $file, $prefix . "\n" . $body );

		$temporary = dirname( __DIR__, 2 ) . '/.workspaces/p0.2/php-tmp';
		$command   = 'TMPDIR=' . escapeshellarg( $temporary )
			. ' TMP=' . escapeshellarg( $temporary )
			. ' TEMP=' . escapeshellarg( $temporary )
			. ' ' . escapeshellarg( PHP_BINARY )
			. ' -d sys_temp_dir=' . escapeshellarg( $temporary )
			. ' ' . escapeshellarg( $file );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the isolated dual-copy fixture in a separate PHP process with escaped arguments.
		exec( $command, $output, $status );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated subprocess test directory.
				rmdir( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated subprocess test file.
				unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated subprocess test root.
		rmdir( $path );
	}
}
