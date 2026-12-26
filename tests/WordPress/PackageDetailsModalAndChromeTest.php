<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal;
use RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome;

/**
 * Verifies #317 three-layer changelog rendering, image/filter security invariants,
 * Site Health status check, Plugins row-meta Check link, and WP-CLI status command.
 */
final class PackageDetailsModalAndChromeTest extends TestCase {

	public function test_markdown_subset_escapes_html_and_remote_images_and_truncates_safely(): void {
		$markdown = "## Release 2.0\n\n- Fixed `cache` bug with **safe** output\n* Link: [Docs](https://docs.example.com/v2)\n- Image attempt: ![pic](https://tracker.example.com/pixel.png)\n- Raw HTML: <img src=\"https://evil.example/x.png\" onerror=\"alert(1)\"><script>alert(1)</script>";
		$html     = PackageDetailsModal::render_markdown_subset( $markdown, 'https://github.com/acme/plugin/releases/tag/v2.0.0' );

		self::assertStringContainsString( '<h2>Release 2.0</h2>', $html );
		self::assertStringContainsString( '<li>Fixed <code>cache</code> bug with <strong>safe</strong> output</li>', $html );
		self::assertStringContainsString( '<a href="https://docs.example.com/v2" rel="noopener noreferrer">Docs</a>', $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringNotContainsString( '<script', $html );
		self::assertStringContainsString( '&lt;script&gt;', $html );
		self::assertStringContainsString( 'View full release notes', $html );

		// Oversized UTF-8 notes truncate cleanly without splitting multibyte chars.
		$huge      = str_repeat( "Café release note entry.\n", 900 );
		$truncated = PackageDetailsModal::render_markdown_subset( $huge, 'https://github.com/acme/plugin/releases/tag/v2.0.0' );
		self::assertSame( 1, preg_match( '//u', $truncated ) );
		self::assertStringContainsString( '&hellip;', $truncated );
		self::assertStringContainsString( 'View full release notes', $truncated );

		// Without wp_kses() loaded (bare non-WP runtime), sanitize_html() fails closed to escaped plain text.
		$bare = PackageDetailsModal::sanitize_html( '<h2>Heading</h2><p><a href="https://docs.example.com">Docs</a></p><img src="https://evil.example/x.png" /><script>alert(1)</script>', true );
		self::assertStringNotContainsString( '<', $bare );
		self::assertStringNotContainsString( '>', $bare );
		self::assertStringContainsString( 'Heading', $bare );
		self::assertStringContainsString( 'Docs', $bare );
		self::assertSame( '', PackageDetailsModal::sanitize_html( '   <img src="https://evil.example/x.png" />  ', false ) );
	}

	public function test_manifest_html_links_truncation_balancing_and_invalid_dates_under_wp_kses(): void {
		$script = sys_get_temp_dir() . '/ran-modal-kses-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';

function wp_kses( string $string, array $allowed_html, array $allowed_protocols = array() ): string {
	unset( $allowed_protocols );
	$string = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $string );
	return (string) preg_replace_callback(
		'#<(/?)([a-z][a-z0-9]*)\b([^>]*)>#i',
		static function ( array $m ) use ( $allowed_html ): string {
			$tag = strtolower( $m[2] );
			if ( ! isset( $allowed_html[ $tag ] ) ) {
				return '';
			}
			if ( '/' === $m[1] ) {
				return in_array( $tag, array( 'br', 'hr', 'img' ), true ) ? '' : '</' . $tag . '>';
			}
			$kept = '';
			foreach ( array_keys( $allowed_html[ $tag ] ) as $attr ) {
				if ( 1 === preg_match( '/\b' . preg_quote( $attr, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[3], $am ) ) {
					$val = '' !== $am[1] ? $am[1] : ( $am[2] ?? '' );
					if ( in_array( $attr, array( 'href', 'src' ), true ) && 1 === preg_match( '/\A\s*javascript:/i', $val ) ) {
						continue;
					}
					$kept .= ' ' . $attr . '="' . htmlspecialchars( html_entity_decode( $val, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES, 'UTF-8' ) . '"';
				}
			}
			return '<' . $tag . $kept . '>';
		},
		$string
	);
}
function force_balance_tags( string $text ): string {
	$stack = array();
	preg_replace_callback(
		'#<(/?)([a-z][a-z0-9]*)\b[^>]*>#i',
		static function ( array $m ) use ( &$stack ): string {
			$tag = strtolower( $m[2] );
			if ( in_array( $tag, array( 'br', 'hr', 'img' ), true ) ) {
				return $m[0];
			}
			if ( '/' === $m[1] ) {
				$idx = array_search( $tag, array_reverse( $stack, true ), true );
				if ( false !== $idx ) {
					array_splice( $stack, $idx );
				}
			} else {
				$stack[] = $tag;
			}
			return $m[0];
		},
		$text
	);
	foreach ( array_reverse( $stack ) as $open ) {
		$text .= '</' . $open . '>';
	}
	return $text;
}

$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create( [
	'artifact_filename'          => 'acme-2.0.0.zip',
	'artifact_identity'          => 'asset-200',
	'artifact_sha256'            => str_repeat( 'a', 64 ),
	'artifact_size'              => 2048,
	'assurance_facts'            => [
		'exact_artifact_identity'       => true,
		'exact_commit_identity'         => true,
		'exact_reacquisition_supported' => true,
		'exact_release_identity'        => true,
		'provenance_verified'           => false,
		'publication_immutable'         => true,
		'repository_identity_stable'    => true,
		'trusted_digest_source'         => true,
	],
	'canonical_update_uri'       => 'https://github.com/acme/example-plugin',
	'channel'                    => 'stable',
	'commit_identity'            => str_repeat( 'b', 40 ),
	'installed_package_identity' => 'acme-plugin/acme-plugin.php',
	'prerelease'                 => false,
	'provider_code'              => 'github',
	'release_identity'           => 'rel-200',
	'repository_identity'        => '123456789',
	'repository_locator'         => 'acme/example-plugin',
	'tag'                        => 'v2.0.0',
	'target_type'                => 'plugin',
	'version'                    => '2.0.0',
] );

$info = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build(
	$descriptor,
	'plugin',
	'acme-plugin/acme-plugin.php',
	'ran-wp-release-updater:metadata:v1:token',
	[
		'Name'        => 'Acme Plugin',
		'Author'      => 'Acme',
		'Description' => 'Desc <img src="https://evil.example/d.png">',
		'PluginURI'   => 'https://acme.example',
		'RequiresWP'  => '6.5',
		'RequiresPHP' => '8.2',
	],
	null,
	[
		'notes'          => '## Should not be used',
		'changelog_html' => '<h3>Highlights</h3><p>Ready HTML</p><img src="https://tracker.example/beacon.gif" alt="b" /><script>bad()</script><a href="javascript:alert(1)">bad</a>',
		'published_at'   => '2026-01-15T12:00:00Z',
		'release_url'    => 'https://releases.example.com/acme/v2.0.0',
	]
);

$malformed_links = '<p><a href="http://evil.test/">unclosed</p>'
	. '<a href="https://ok.test/"><a href="http://evil.test/" target="_top">nested</a></a>'
	. '<a href="mailto:user@example.com">mail'
	. '<a href="/wp-admin/plugins.php">admin'
	. '<a href="https://docs.example.com/" target="_top">valid</a>';
$links_no_img    = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::sanitize_html( $malformed_links, false );
$links_with_img  = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::sanitize_html( $malformed_links, true );

// Oversized HTML sliced mid-list must close open <ul>/<li> tags cleanly via force_balance_tags().
$huge_html = '<ul>' . str_repeat( '<li><strong>Change entry</strong> with details.</li>', 500 ) . '</ul>';
$balanced  = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build(
	$descriptor,
	'plugin',
	'acme-plugin/acme-plugin.php',
	'tok',
	[ 'Name' => 'Acme Plugin' ],
	null,
	[
		'changelog_html' => $huge_html,
		'release_url'    => 'https://releases.example.com/acme/v2.0.0',
	]
);

$huge_md = str_repeat( "Café release note entry.\n", 900 );
$built_md = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build(
	$descriptor,
	'plugin',
	'acme-plugin/acme-plugin.php',
	'tok',
	[ 'Name' => 'Acme Plugin' ],
	null,
	[
		'notes'       => $huge_md,
		'release_url' => 'https://github.com/acme/plugin/releases/tag/v2.0.0',
	]
);

$bad_date = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build(
	$descriptor,
	'plugin',
	'acme-plugin/acme-plugin.php',
	'tok',
	[ 'Name' => 'Acme Plugin' ],
	null,
	[ 'published_at' => 'not-a-valid-date' ]
);

echo json_encode(
	[
		'info'          => $info,
		'links_no_img'  => $links_no_img,
		'links_img'     => $links_with_img,
		'balanced'      => $balanced->sections['changelog'],
		'built_md'      => $built_md->sections['changelog'],
		'bad_date_has'  => isset( $bad_date->last_updated ),
	],
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated wp_kses/force_balance_tags modal proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );

		self::assertSame( '2026-01-15T12:00:00Z', $res['info']['last_updated'] );
		self::assertStringContainsString( '<h3>Highlights</h3>', $res['info']['sections']['changelog'] );
		self::assertStringContainsString( 'Ready HTML', $res['info']['sections']['changelog'] );
		self::assertStringNotContainsString( 'Should not be used', $res['info']['sections']['changelog'] );
		self::assertStringNotContainsString( '<img', $res['info']['sections']['changelog'] );
		self::assertStringNotContainsString( '<img', $res['info']['sections']['description'] );
		self::assertStringNotContainsString( '<script', $res['info']['sections']['changelog'] );
		self::assertStringNotContainsString( 'javascript:', $res['info']['sections']['changelog'] );

		foreach ( array( $res['links_no_img'], $res['links_img'] ) as $clean_links ) {
			self::assertStringNotContainsString( 'http://evil.test', $clean_links );
			self::assertStringNotContainsString( 'mailto:', $clean_links );
			self::assertStringNotContainsString( '/wp-admin/', $clean_links );
			self::assertStringNotContainsString( 'target=', $clean_links );
			self::assertStringContainsString( '<a href="https://ok.test/" rel="noopener noreferrer">nested</a>', $clean_links );
			self::assertStringContainsString( '<a href="https://docs.example.com/" rel="noopener noreferrer">valid</a>', $clean_links );
		}

		// Truncated HTML closes open <ul> before the ellipsis paragraph.
		self::assertStringContainsString( '</ul><p>&hellip;</p>', $res['balanced'] );
		self::assertStringContainsString( 'View full release notes', $res['balanced'] );
		self::assertStringContainsString( '&hellip;', $res['built_md'] );
		self::assertStringContainsString( 'View full release notes', $res['built_md'] );
		self::assertFalse( $res['bad_date_has'] );
	}

	public function test_package_details_filter_image_rules_immutable_locks_and_package_file_guard(): void {
		$script = sys_get_temp_dir() . '/ran-modal-filter-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';

$GLOBALS['ran_filters'] = [];
function wp_kses( string $string, array $allowed_html, array $allowed_protocols = array() ): string {
	unset( $allowed_protocols );
	$string = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $string );
	return (string) preg_replace_callback(
		'#<(/?)([a-z][a-z0-9]*)\b([^>]*)>#i',
		static function ( array $m ) use ( $allowed_html ): string {
			$tag = strtolower( $m[2] );
			if ( ! isset( $allowed_html[ $tag ] ) ) {
				return '';
			}
			if ( '/' === $m[1] ) {
				return in_array( $tag, array( 'br', 'hr', 'img' ), true ) ? '' : '</' . $tag . '>';
			}
			$kept = '';
			foreach ( array_keys( $allowed_html[ $tag ] ) as $attr ) {
				if ( 1 === preg_match( '/\b' . preg_quote( $attr, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[3], $am ) ) {
					$val   = '' !== $am[1] ? $am[1] : ( $am[2] ?? '' );
					$kept .= ' ' . $attr . '="' . htmlspecialchars( html_entity_decode( $val, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES, 'UTF-8' ) . '"';
				}
			}
			return '<' . $tag . $kept . '>';
		},
		$string
	);
}
function plugins_url( string $path = '' ): string { return 'http://example.com/wp-content/plugins' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' ); }
function content_url( string $path = '' ): string { return 'http://example.com/wp-content' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' ); }
function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['ran_filters'][ $tag ] ?? [] as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}

$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create( [
	'artifact_filename'    => 'acme-2.0.0.zip',
	'artifact_identity'    => 'asset-200',
	'artifact_sha256'      => str_repeat( 'a', 64 ),
	'artifact_size'        => 2048,
	'assurance_facts'      => [
		'exact_artifact_identity'       => true,
		'exact_commit_identity'         => true,
		'exact_reacquisition_supported' => true,
		'exact_release_identity'        => true,
		'provenance_verified'           => false,
		'publication_immutable'         => true,
		'repository_identity_stable'    => true,
		'trusted_digest_source'         => true,
	],
	'canonical_update_uri' => 'https://github.com/acme/example-plugin',
	'channel'              => 'stable',
	'commit_identity'            => str_repeat( 'b', 40 ),
	'installed_package_identity' => 'acme/acme.php',
	'prerelease'                 => false,
	'provider_code'              => 'github',
	'release_identity'           => 'rel-200',
	'repository_identity'  => '123456789',
	'repository_locator'   => 'acme/example-plugin',
	'tag'                  => 'v2.0.0',
	'target_type'          => 'plugin',
	'version'              => '2.0.0',
] );

// Register documented package_file-guarded callback + attempt hijacking immutable fields and injecting unsafe URLs.
$GLOBALS['ran_filters']['ran_wp_release_updater_package_details_v1'][] = static function ( object $details, array $context ): object {
	if ( 'acme/acme.php' !== $context['package_file'] ) {
		return $details;
	}
	$details->slug          = 'hijacked-slug';
	$details->version       = '9.9.9';
	$details->download_link = 'https://evil.example/malware.zip';
	$details->homepage      = 'http://example.com/local-home';
	$details->sections['faq'] = '<p>FAQ</p>'
		. '<img src="https://cdn.example.com/ok.png" alt="HTTPS" onerror="alert(1)" />'
		. '<img src="' . plugins_url( 'acme/local.png' ) . '" alt="Local" />'
		. '<img src="http://other.test/remote.png" alt="ForeignHttp" />'
		. '<img src="http://example.com.other.test/lookalike.png" alt="Lookalike" />'
		. '<img src="http://example.com:8080/wrong-port.png" alt="WrongPort" />'
		. '<img src="data:image/png;base64,AAAA" alt="DataUri" />'
		. '<img src="javascript:alert(1)" alt="JsUri" />';
	$details->icons = [
		'1x'        => plugins_url( 'acme/icon-128.png' ),
		'2x'        => 'https://cdn.example.com/icon-256.png',
		'bad_host'  => 'http://other.test/icon.png',
		'lookalike' => 'http://example.com.other.test/icon.png',
		'bad_port'  => 'http://example.com:8080/icon.png',
		'data'      => 'data:image/png;base64,AAAA',
		'js'        => 'javascript:alert(1)',
	];
	$details->banners = [
		'low'  => plugins_url( 'acme/banner.png' ),
		'bad'  => 'http://other.test/banner.png',
	];
	return $details;
};

$headers = [
	'Name'        => 'Acme Plugin',
	'Author'      => 'Acme',
	'Description' => 'Description',
	'PluginURI'   => 'https://acme.example',
	'RequiresWP'  => '6.5',
	'RequiresPHP' => '8.2',
];
$display = [
	'notes'          => "## Notes\n<img src=\"https://tracker.example/remote.png\" />",
	'changelog_html' => '<p>From manifest</p><img src="https://tracker.example/manifest.png" />',
	'release_url'    => 'https://github.com/acme/example-plugin/releases/tag/v2.0.0',
];

$acme  = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build( $descriptor, 'plugin', 'acme/acme.php', 'tok-acme', $headers, null, $display );
$other = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build( $descriptor, 'plugin', 'other/other.php', 'tok-other', $headers, null, $display );

echo json_encode( [ 'acme' => $acme, 'other' => $other ], JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated modal filter proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );

		// Immutable fields locked despite callback tampering.
		self::assertSame( \RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator::information_slug( 'plugin', 'acme/acme.php' ), $res['acme']['slug'] );
		self::assertSame( '2.0.0', $res['acme']['version'] );
		self::assertSame( 'tok-acme', $res['acme']['download_link'] );
		// homepage stays https:// only even on an http:// site.
		self::assertSame( '', $res['acme']['homepage'] );
		// Remote manifest/notes <img> stripped before callback ran.
		self::assertStringNotContainsString( '<img', $res['acme']['sections']['changelog'] );
		self::assertStringNotContainsString( '<img', $res['other']['sections']['changelog'] );
		// Coexisting plugin modal untouched thanks to $context['package_file'] guard.
		self::assertArrayNotHasKey( 'faq', $res['other']['sections'] );
		self::assertSame( 'https://acme.example', $res['other']['homepage'] );
		// Allowed callback images kept; unsafe/foreign/lookalike/wrong-port/data/js/onerror stripped.
		$faq = (string) $res['acme']['sections']['faq'];
		self::assertStringContainsString( 'https://cdn.example.com/ok.png', $faq );
		self::assertStringContainsString( 'http://example.com/wp-content/plugins/acme/local.png', $faq );
		self::assertStringNotContainsString( 'onerror', $faq );
		self::assertStringNotContainsString( 'other.test', $faq );
		self::assertStringNotContainsString( 'example.com.other.test', $faq );
		self::assertStringNotContainsString( ':8080', $faq );
		self::assertStringNotContainsString( 'data:', $faq );
		self::assertStringNotContainsString( 'javascript:', $faq );
		self::assertSame(
			array(
				'1x' => 'http://example.com/wp-content/plugins/acme/icon-128.png',
				'2x' => 'https://cdn.example.com/icon-256.png',
			),
			$res['acme']['icons']
		);
		self::assertSame(
			array( 'low' => 'http://example.com/wp-content/plugins/acme/banner.png' ),
			$res['acme']['banners']
		);
	}

	public function test_unfiltered_modal_skips_redundant_post_filter_resanitization_when_has_filter_is_false(): void {
		$script = sys_get_temp_dir() . '/ran-modal-unfiltered-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';

$GLOBALS['kses_calls']   = 0;
$GLOBALS['filter_calls'] = 0;
$GLOBALS['has_cb']       = false;
$GLOBALS['seen_in_cb']   = [];
function wp_kses( string $string, array $allowed_html, array $allowed_protocols = array() ): string {
	unset( $allowed_html, $allowed_protocols );
	++$GLOBALS['kses_calls'];
	return strip_tags( $string, '<p><a>' );
}
function has_filter( string $hook_name ): bool {
	return 'ran_wp_release_updater_package_details_v1' === $hook_name && $GLOBALS['has_cb'];
}
function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
	unset( $args );
	++$GLOBALS['filter_calls'];
	if ( 'ran_wp_release_updater_package_details_v1' === $tag && is_object( $value ) ) {
		$GLOBALS['seen_in_cb'][] = [ 'name' => $value->name ?? null, 'author' => $value->author ?? null ];
		$value->slug = 'tampered';
	}
	return $value;
}

$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create( [
	'artifact_filename'          => 'acme-2.0.0.zip',
	'artifact_identity'          => 'asset-200',
	'artifact_sha256'            => str_repeat( 'a', 64 ),
	'artifact_size'              => 2048,
	'assurance_facts'            => [
		'exact_artifact_identity'       => true,
		'exact_commit_identity'         => true,
		'exact_reacquisition_supported' => true,
		'exact_release_identity'        => true,
		'provenance_verified'           => false,
		'publication_immutable'         => true,
		'repository_identity_stable'    => true,
		'trusted_digest_source'         => true,
	],
	'canonical_update_uri'       => 'https://github.com/acme/example-plugin',
	'channel'                    => 'stable',
	'commit_identity'            => str_repeat( 'b', 40 ),
	'installed_package_identity' => 'acme/acme.php',
	'prerelease'                 => false,
	'provider_code'              => 'github',
	'release_identity'           => 'rel-200',
	'repository_identity'        => '123456789',
	'repository_locator'         => 'acme/example-plugin',
	'tag'                        => 'v2.0.0',
	'target_type'                => 'plugin',
	'version'                    => '2.0.0',
] );
$headers = [
	'Name'        => 'Tom & Jerry <b>Plugin</b>',
	'Author'      => 'Acme <b>Co</b>',
	'Description' => '<p>Desc</p><img src="https://evil.example/a.png" />',
	'PluginURI'   => 'https://acme.example',
	'RequiresWP'  => '6.5',
	'RequiresPHP' => '8.2',
];
$display = [
	'changelog_html' => '<p>Changes</p><img src="https://evil.example/b.png" />',
	'published_at'   => '2026-01-15T12:00:00Z',
];

$unfiltered = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build( $descriptor, 'plugin', 'acme/acme.php', 'tok-1', $headers, null, $display );
$unfiltered_counts = [ 'kses' => $GLOBALS['kses_calls'], 'filter' => $GLOBALS['filter_calls'] ];

$GLOBALS['kses_calls']   = 0;
$GLOBALS['filter_calls'] = 0;
$GLOBALS['has_cb']       = true;
$filtered = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build( $descriptor, 'plugin', 'acme/acme.php', 'tok-2', $headers, null, $display );
$filtered_counts = [ 'kses' => $GLOBALS['kses_calls'], 'filter' => $GLOBALS['filter_calls'] ];

$boundary_headers = array_merge( $headers, [ 'Name' => str_repeat( 'A', 251 ) . '&' ] );
$boundary_filtered = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build( $descriptor, 'plugin', 'acme/acme.php', 'tok-3', $boundary_headers, null, $display );

echo json_encode(
	[
		'unfiltered'        => $unfiltered,
		'unfiltered_counts' => $unfiltered_counts,
		'filtered'          => $filtered,
		'filtered_counts'   => $filtered_counts,
		'seen_in_cb'        => $GLOBALS['seen_in_cb'],
		'boundary_name'     => $boundary_filtered->name,
	],
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated unfiltered modal fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated unfiltered modal proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame( 0, $res['unfiltered_counts']['filter'] );
		self::assertSame( 3, $res['unfiltered_counts']['kses'] );
		self::assertSame( 'Tom &amp; Jerry Plugin', $res['unfiltered']['name'] );
		self::assertStringNotContainsString( '<img', $res['unfiltered']['sections']['description'] );
		self::assertStringNotContainsString( '<img', $res['unfiltered']['sections']['changelog'] );
		self::assertSame( 1, $res['filtered_counts']['filter'] );
		self::assertSame( 5, $res['filtered_counts']['kses'] );
		self::assertSame( 'Tom & Jerry <b>Plugin</b>', $res['seen_in_cb'][0]['name'] ?? null );
		self::assertSame( 'Acme <b>Co</b>', $res['seen_in_cb'][0]['author'] ?? null );
		self::assertSame( 'Tom &amp; Jerry Plugin', $res['filtered']['name'] );
		self::assertSame( str_repeat( 'A', 251 ) . '&amp;', $res['boundary_name'] );
		self::assertSame( \RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator::information_slug( 'plugin', 'acme/acme.php' ), $res['filtered']['slug'] );
	}

	public function test_malformed_and_oversized_release_notes_never_block_discovery(): void {
		$service = new \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService(
			array(
				'canonical_repository_locator' => 'acme/example',
				'canonical_update_uri'         => 'https://releases.example.com/acme/example',
				'maximum_artifact_bytes'       => 1048576,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'json_manifest',
				'release_channel'              => 'stable',
				'source_identity'              => 'custom:json_manifest',
				'stable_repository_identity'   => 'example',
				'target_type'                  => 'plugin',
				'web_origin'                   => 'https://releases.example.com',
				'wordpress_runtime_version'    => '6.8.0',
			),
			static fn (): array => array(
				'ok'         => true,
				'candidates' => array(),
			),
			static fn (): array => array(
				'ok'                  => true,
				'repository_identity' => 'example',
				'release_identity'    => 'rel-99',
				'tag'                 => 'v2.0.0',
				'prerelease'          => false,
				'details_url'         => 'https://releases.example.com/acme/example/v2.0.0',
				'commit_identity'     => str_repeat( 'c', 40 ),
				'artifact_filename'   => 'example-2.0.0.zip',
				'artifact_identity'   => 'asset-99',
				'artifact_size'       => 1024,
				'artifact_sha256'     => str_repeat( 'd', 64 ),
				'release_notes'       => str_repeat( "<script>bad</script>\xFF\xFE", 5000 ),
				'changelog_html'      => array( 'malformed-not-a-string' ),
				'assurance_facts'     => array(
					'publication_immutable' => false,
					'provenance_verified'   => false,
				),
				'download'            => array(
					'url'             => 'https://releases.example.com/acme/example-2.0.0.zip',
					'allowed_origins' => array( 'https://releases.example.com' ),
				),
			)
		);

		$descriptor = $service->inspect_installed( 'example/example.php', 'rel-99', 'v2.0.0' );
		self::assertSame( '2.0.0', $descriptor->to_array()['version'] );
		$display = $service->release_display_metadata( 'rel-99' );
		self::assertNull( $display['changelog_html'] );
		self::assertIsString( $display['notes'] );
		self::assertLessThanOrEqual( 65536, strlen( $display['notes'] ) );
	}

	public function test_site_health_plugin_row_meta_and_wp_cli_chrome(): void {
		$broker_key      = RequestBroker::global_key();
		$had_prior_state = array_key_exists( $broker_key, $GLOBALS );
		$prior_broker    = $GLOBALS[ $broker_key ] ?? null;
		unset( $GLOBALS[ $broker_key ] );
		try {
			$state  = new SelectedRuntimeState();
			$broker = new RequestBroker( false, $state );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind isolated broker into protocol slot for Site Health test.
			$GLOBALS[ $broker_key ] = $broker;
			$chrome                 = new WordPressAdminChrome( $broker, $state );
			$tests                  = $chrome->filter_site_status_tests( array() );
			self::assertIsArray( $tests );
			self::assertArrayHasKey( 'ran_wp_release_updater_status', $tests['direct'] );

			$good = $chrome->site_health_test();
			self::assertSame( 'good', $good['status'] );

			// Rejecting a target without repository_id surfaces cleanly in Site Health.
			$broker->register_target(
				array(
					'target_type'              => 'plugin',
					'installed_file'           => '/tmp/demo/demo.php',
					'provider_code'            => 'github',
					'repository_locator'       => 'acme/demo',
					'repository_identity'      => null,
					'channel'                  => 'stable',
					'update_policy'            => 'manual',
					'credential_resolver'      => null,
					'maximum_artifact_bytes'   => 1048576,
					'operation_guard'          => null,
					'native_mutation_begin'    => null,
					'native_mutation_complete' => null,
					'descriptor_admission'     => null,
				)
			);
			$warn = $chrome->site_health_test();
			self::assertSame( 'recommended', $warn['status'] );
			self::assertStringContainsString( 'repository_identity_invalid', $warn['description'] );

			// Documented codes containing "credential" (e.g. credential_unavailable) must be preserved, not stripped by prose screening.
			$cred_chrome = new WordPressAdminChrome(
				$broker,
				$state,
				static fn (): array => array(
					array(
						'target_type'               => 'plugin',
						'slug'                      => 'private-plugin',
						'state'                     => 'active',
						'code'                      => 'target_active',
						'installed_version'         => '1.0.0',
						'offered_version'           => null,
						'failure_code'              => null,
						'candidate_validation_code' => 'credential_unavailable',
					),
				)
			);
			$cred_health = $cred_chrome->site_health_test();
			self::assertSame( 'recommended', $cred_health['status'] );
			self::assertStringContainsString( 'credential_unavailable', $cred_health['description'] );
		} finally {
			if ( $had_prior_state ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior broker slot in test teardown.
				$GLOBALS[ $broker_key ] = $prior_broker;
			} else {
				unset( $GLOBALS[ $broker_key ] );
			}
		}

		// Subprocess test for plugin_row_meta, opt-out show_check_link: false, check handler, notice, and WP_CLI command.
		$script = sys_get_temp_dir() . '/ran-admin-chrome-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
define( 'WP_CLI', true );
class WP_CLI {
	public static array $commands = [];
	public static array $logs     = [];
	public static function add_command( string $name, callable $cb ): void { self::$commands[ $name ] = $cb; }
	public static function log( string $msg ): void { self::$logs[] = $msg; }
}
function is_admin(): bool { return true; }
function current_user_can( string $cap ): bool { return 'update_plugins' === $cap && true === ( $GLOBALS['can_update'] ?? true ); }
function admin_url( string $p ): string { return 'https://site.example/wp-admin/' . $p; }
function self_admin_url( string $p ): string { return 'https://site.example/wp-admin/' . $p; }
function wp_create_nonce( string $action ): string { return 'n_' . md5( $action ); }
function wp_verify_nonce( string $nonce, string $action ): int|false { return $nonce === 'n_' . md5( $action ) ? 1 : false; }
function check_admin_referer( string $action ): bool { $GLOBALS['checked_referer'] = $action; return true; }
function wp_safe_redirect( string $url ): bool { $GLOBALS['redirected_to'] = $url; return true; }
function get_site_transient( string $name ): mixed { return $GLOBALS['ran_test_transients'][ $name ] ?? false; }
function apply_filters( string $tag, mixed $value ): mixed {
	if ( 'ran_wp_release_updater_refresh_target_v1' === $tag ) {
		return [ 'reason' => $GLOBALS['ran_test_refresh_reason'] ?? 'update_available' ];
	}
	return $value;
}
function esc_url( string $url ): string { return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( string $s ): string { return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' ); }

$state                                                           = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState();
$broker                                                          = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, $state );
$GLOBALS[ \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::global_key() ] = $broker;
$chrome                                                          = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome( $broker, $state );
$chrome->register();
$chrome->register_plugin_target( 'shown/shown.php', true );
$chrome->register_plugin_target( 'hidden/hidden.php', false );

$links_shown  = $chrome->filter_plugin_row_meta( [ 'Version 1.0' ], 'shown/shown.php' );
$links_hidden = $chrome->filter_plugin_row_meta( [ 'Version 1.0' ], 'hidden/hidden.php' );

$_GET['target'] = 'shown/shown.php';
$handled        = $chrome->handle_check_for_updates( false );
parse_str( (string) parse_url( (string) $handled['redirect'], PHP_URL_QUERY ), $q );
$_GET = $q;
ob_start();
$chrome->render_check_notice();
$notice_html = (string) ob_get_clean();

// 304 Not Modified WITH a preserved cached update offer must still report update_available.
$GLOBALS['ran_test_refresh_reason'] = 'not_modified';
$GLOBALS['ran_test_transients']     = [ 'update_plugins' => (object) [ 'response' => [ 'shown/shown.php' => (object) [ 'new_version' => '2.0.0' ] ] ] ];
$_GET                               = [ 'target' => 'shown/shown.php' ];
$not_mod_with_offer                 = $chrome->handle_check_for_updates( false );

// 304 Not Modified WITHOUT a cached offer reports unchanged rather than misleadingly claiming up_to_date.
$GLOBALS['ran_test_transients'] = [ 'update_plugins' => (object) [ 'response' => [] ] ];
$_GET                           = [ 'target' => 'shown/shown.php' ];
$not_mod_no_offer               = $chrome->handle_check_for_updates( false );
parse_str( (string) parse_url( (string) $not_mod_no_offer['redirect'], PHP_URL_QUERY ), $q2 );
$_GET = $q2;
ob_start();
$chrome->render_check_notice();
$unchanged_notice = (string) ob_get_clean();

( WP_CLI::$commands['ran-release-updater status'] )();

echo json_encode( [
	'links_shown'        => $links_shown,
	'links_hidden'       => $links_hidden,
	'handled'            => $handled,
	'not_mod_with_offer' => $not_mod_with_offer,
	'not_mod_no_offer'   => $not_mod_no_offer,
	'unchanged_notice'   => $unchanged_notice,
	'checked_referer'    => $GLOBALS['checked_referer'] ?? null,
	'notice_html'        => $notice_html,
	'cli_registered'     => isset( WP_CLI::$commands['ran-release-updater status'] ),
	'cli_logs'           => WP_CLI::$logs,
], JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated chrome fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated WordPressAdminChrome proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );

		self::assertCount( 2, $res['links_shown'] );
		self::assertStringContainsString( 'Check for updates', $res['links_shown'][1] );
		self::assertStringContainsString( '&amp;target=shown%2Fshown.php&amp;_wpnonce=', $res['links_shown'][1] );
		self::assertStringNotContainsString( '&amp;amp;', $res['links_shown'][1] );
		self::assertCount( 1, $res['links_hidden'] );
		self::assertSame( 'update_available', $res['handled']['result'] );
		self::assertSame( 'update_available', $res['not_mod_with_offer']['result'] );
		self::assertSame( 'unchanged', $res['not_mod_no_offer']['result'] );
		self::assertStringContainsString( 'No release changes found for shown since the last check.', $res['unchanged_notice'] );
		self::assertSame( 'ran_wp_release_updater_check_shown/shown.php', $res['checked_referer'] );
		self::assertStringContainsString( 'Update available for shown.', $res['notice_html'] );
		self::assertTrue( $res['cli_registered'] );
		self::assertNotEmpty( $res['cli_logs'] );
	}

	public function test_modal_sanitizes_core_unescaped_fields_and_blocks_css_banner_breakout(): void {
		$script = sys_get_temp_dir() . '/ran-modal-hardening-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
function apply_filters( string $tag, mixed $value, mixed ...$args ): mixed {
	unset( $args );
	if ( 'ran_wp_release_updater_package_details_v1' === $tag && is_object( $value ) ) {
		$value->name         = 'Acme &amp; Co & Partners <img src=x onerror=alert(1)>';
		$value->requires     = '6.5<script>alert(1)</script>';
		$value->requires_php = '8.2<svg onload=alert(2)>';
		$value->tested       = '7.0<b>x</b>';
		$value->author       = '<img src="http://beacon.invalid/p.gif"><a href="http://phish.invalid">Bad</a> <a href="https://trusted.example">Good</a>';
		$value->last_updated = '2026-12-23"><script>alert(3)</script>';
		$value->donate_link  = 'javascript:alert(4)';
		$value->homepage     = 'https://en.wikipedia.org/wiki/WordPress_(CMS)';
		$value->contributors = array( 'evil' => 'https://evil.example' );
		$value->ratings      = array( '5' => '<script>alert(6)</script>' );
		$value->banners      = array(
			'low'  => 'https://cdn.example.com/banner.png);background:red;(',
			'high' => 'https://cdn.example.com/safe-banner.png',
		);
		$value->sections['bad"onclick="alert(5)'] = '<p>bad key</p>';
		$value->sections['faq']                   = '<p><a href="https://en.wikipedia.org/wiki/WordPress_(CMS)">Safe FAQ</a></p>';
	}
	return $value;
}
function wp_kses( string $content, array $allowed_html ): string {
	$tags = '';
	foreach ( array_keys( $allowed_html ) as $tag ) {
		$tags .= '<' . $tag . '>';
	}
	return strip_tags( $content, $tags );
}
$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
	array(
		'artifact_filename'          => 'demo.zip',
		'artifact_identity'          => 'asset:1',
		'artifact_sha256'            => str_repeat( 'a', 64 ),
		'artifact_size'              => 123,
		'assurance_facts'            => array(
			'exact_artifact_identity'       => true,
			'exact_commit_identity'         => true,
			'exact_reacquisition_supported' => true,
			'exact_release_identity'        => true,
			'provenance_verified'           => false,
			'publication_immutable'         => true,
			'repository_identity_stable'    => true,
			'trusted_digest_source'         => true,
		),
		'canonical_update_uri'       => 'https://github.com/acme/demo',
		'channel'                    => 'stable',
		'commit_identity'            => str_repeat( 'b', 40 ),
		'installed_package_identity' => 'demo/demo.php',
		'prerelease'                 => false,
		'provider_code'              => 'github',
		'release_identity'           => 'rel:1',
		'repository_identity'        => '123',
		'repository_locator'         => 'acme/demo',
		'tag'                        => 'v2.0.0',
		'target_type'                => 'plugin',
		'version'                    => '2.0.0',
	)
);
$info = \RAN\WPReleaseUpdater\V1\WordPress\PackageDetailsModal::build(
	$descriptor,
	'plugin',
	'demo/demo.php',
	'tok',
	array(
		'Author'      => 'Demo Author',
		'Description' => 'Demo',
		'Name'        => 'Demo <script>x</script>',
		'PluginURI'   => 'https://github.com/acme/demo',
		'RequiresPHP' => '8.2',
		'RequiresWP'  => '6.5',
		'UpdateURI'   => 'https://github.com/acme/demo',
		'Version'     => '1.0.0',
	),
	null
);
echo json_encode(
	array(
		'name'             => $info->name,
		'requires'         => $info->requires,
		'requires_php'     => $info->requires_php,
		'tested'           => $info->tested,
		'author'           => $info->author,
		'homepage'         => $info->homepage,
		'faq'              => $info->sections['faq'] ?? '',
		'has_last_updated' => property_exists( $info, 'last_updated' ),
		'has_donate_link'  => property_exists( $info, 'donate_link' ),
		'has_contributors' => property_exists( $info, 'contributors' ),
		'has_ratings'      => property_exists( $info, 'ratings' ),
		'banners'          => $info->banners ?? array(),
		'section_keys'     => array_keys( $info->sections ),
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated modal hardening fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated modal hardening proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame( 'Acme &amp; Co &amp; Partners', $res['name'] );
		self::assertSame( '6.5alert(1)', $res['requires'] );
		self::assertStringNotContainsString( '<', $res['requires_php'] );
		self::assertSame( '7.0x', $res['tested'] );
		self::assertStringNotContainsString( '<img', $res['author'] );
		self::assertStringNotContainsString( 'http://', $res['author'] );
		self::assertStringContainsString( 'https://trusted.example', $res['author'] );
		self::assertFalse( $res['has_last_updated'] );
		self::assertFalse( $res['has_donate_link'] );
		self::assertFalse( $res['has_contributors'] );
		self::assertFalse( $res['has_ratings'] );
		self::assertSame( 'https://en.wikipedia.org/wiki/WordPress_(CMS)', $res['homepage'] );
		self::assertStringContainsString( 'href="https://en.wikipedia.org/wiki/WordPress_(CMS)"', $res['faq'] );
		self::assertSame( array( 'high' => 'https://cdn.example.com/safe-banner.png' ), $res['banners'] );
		self::assertContains( 'faq', $res['section_keys'] );
		self::assertNotContains( 'bad"onclick="alert(5)', $res['section_keys'] );
	}

	public function test_site_health_registers_under_doing_cron_and_install_success_clears_stale_failure(): void {
		$script = sys_get_temp_dir() . '/ran-cron-health-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
define( 'DOING_CRON', true );
$GLOBALS['ran_filters']    = array();
$GLOBALS['ran_transients'] = array();
function is_admin(): bool { return false; }
function add_filter( string $tag, callable $cb, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['ran_filters'][ $tag ][] = $cb;
	return true;
}
function add_action( string $tag, callable $cb, int $priority = 10, int $args = 1 ): bool {
	return add_filter( $tag, $cb, $priority, $args );
}
function get_site_transient( string $name ): mixed {
	return $GLOBALS['ran_transients'][ $name ] ?? false;
}
function set_site_transient( string $name, mixed $value ): bool {
	$GLOBALS['ran_transients'][ $name ] = $value;
	return true;
}

$state  = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState();
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, $state );
$chrome = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome( $broker, $state );
$chrome->register();

// Seed a stale check failure on the update_plugins transient sidecar, then clear it via record_install_success().
\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::record_check_outcome(
	'plugin',
	'demo/demo.php',
	array(
		'status'                    => 'failed',
		'reason'                    => 'repository_access_unavailable',
		'installed_version'         => '1.0.0',
		'offered_version'           => null,
		'candidate_validation_code' => 'repository_access_unavailable',
	),
	'repository_access_unavailable'
);
$prop   = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::LAST_CHECK_PROPERTY;
$before = $GLOBALS['ran_transients']['update_plugins']->{$prop}['demo/demo.php'] ?? null;
\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::record_install_success( 'plugin', 'demo/demo.php', '2.0.0' );
$after = $GLOBALS['ran_transients']['update_plugins']->{$prop}['demo/demo.php'] ?? null;

echo json_encode(
	array(
		'site_health_hooked' => isset( $GLOBALS['ran_filters']['site_status_tests'] ),
		'before'             => $before,
		'after'              => $after,
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated cron Site Health fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated cron Site Health proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertTrue( $res['site_health_hooked'] );
		self::assertSame( 'repository_access_unavailable', $res['before']['failure_code'] ?? null );
		self::assertSame( '2.0.0', $res['after']['installed_version'] ?? null );
		self::assertArrayHasKey( 'failure_code', $res['after'] );
		self::assertNull( $res['after']['failure_code'] );
		self::assertArrayHasKey( 'candidate_validation_code', $res['after'] );
		self::assertNull( $res['after']['candidate_validation_code'] );
	}

	public function test_site_health_renders_distinct_failure_reason_and_install_success_clears_it(): void {
		$script = sys_get_temp_dir() . '/ran-health-reason-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
$GLOBALS['ran_transients'] = array();
function get_site_transient( string $name ): mixed {
	return $GLOBALS['ran_transients'][ $name ] ?? false;
}
function set_site_transient( string $name, mixed $value ): bool {
	$GLOBALS['ran_transients'][ $name ] = $value;
	return true;
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::record_operation_failure(
	'plugin',
	'demo/demo.php',
	'binding_fence_lost',
	'core_lock_invalid'
);
$prop   = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::LAST_CHECK_PROPERTY;
$stored = $GLOBALS['ran_transients']['update_plugins']->{$prop}['demo/demo.php'] ?? null;

$state  = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState();
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, $state );
$chrome = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome(
	$broker,
	$state,
	static fn (): array => array(
		array(
			'target_type'               => 'plugin',
			'slug'                      => 'demo',
			'state'                     => 'active',
			'code'                      => 'target_active',
			'installed_version'         => '1.0.0',
			'offered_version'           => null,
			'failure_code'              => $stored['failure_code'] ?? null,
			'failure_reason'            => $stored['failure_reason'] ?? null,
			'candidate_validation_code' => null,
		),
	)
);
$health = $chrome->site_health_test();

\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::record_install_success( 'plugin', 'demo/demo.php', '2.0.0' );
$cleared = $GLOBALS['ran_transients']['update_plugins']->{$prop}['demo/demo.php'] ?? null;

echo json_encode(
	array(
		'stored'      => $stored,
		'description' => $health['description'],
		'cleared'     => $cleared,
	),
	JSON_THROW_ON_ERROR
);
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated Site Health failure_reason fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated Site Health failure_reason proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame( 'binding_fence_lost', $res['stored']['failure_code'] ?? null );
		self::assertSame( 'core_lock_invalid', $res['stored']['failure_reason'] ?? null );
		self::assertStringContainsString( 'last update error (binding_fence_lost: core_lock_invalid)', $res['description'] );
		self::assertArrayHasKey( 'failure_reason', $res['cleared'] );
		self::assertNull( $res['cleared']['failure_reason'] );
	}

	public function test_wp_cli_status_hides_healthy_candidate_not_newer_and_screens_cells(): void {
		$script = sys_get_temp_dir() . '/ran-cli-hygiene-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
require $argv[1] . '/tests/bootstrap.php';
define( 'WP_CLI', true );
class WP_CLI {
	public static array $logs = array();
	public static function log( string $msg ): void { self::$logs[] = $msg; }
}
$state  = new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState();
$state->set_runtime_version( "1.0.0\x1b[31m" );
$broker = new \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker( false, $state );
$GLOBALS[ \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::global_key() ] = $broker;
$chrome = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome( $broker, $state, static fn (): array => array(
	array( 'target_type' => 'plugin', 'slug' => 'two-factor-auth', 'state' => 'active', 'code' => 'target_active', 'installed_version' => '1.2.3', 'offered_version' => null, 'failure_code' => null, 'candidate_validation_code' => 'candidate_not_newer' ),
	array( 'target_type' => 'plugin', 'slug' => 'cookie-notice', 'state' => 'active', 'code' => 'target_active', 'installed_version' => '1.0.0', 'offered_version' => null, 'failure_code' => null, 'candidate_validation_code' => 'credential_unavailable' ),
	array( 'target_type' => 'plugin', 'slug' => "bad\x1b[31mslug", 'state' => 'active', 'code' => 'target_active', 'installed_version' => "1.0.0\nEVIL", 'offered_version' => 'https://secret.invalid/path', 'failure_code' => "fail\x1b[31m", 'candidate_validation_code' => null ),
	array( 'target_type' => 'plugin', 'slug' => 'ghp_1234567890abcdef', 'state' => 'active', 'code' => 'target_active', 'installed_version' => '1.0.0', 'offered_version' => null, 'failure_code' => null, 'candidate_validation_code' => null ),
) );
$chrome->cli_status();
echo json_encode( WP_CLI::$logs, JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated WP-CLI status hygiene fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated WP-CLI status hygiene proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$logs = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertCount( 5, $logs );
		self::assertStringContainsString( 'Runtime: unknown ', $logs[0] );
		self::assertStringNotContainsString( "\x1b", implode( "\n", $logs ) );
		self::assertSame( "plugin\ttwo-factor-auth\tactive\ttarget_active\t1.2.3\t-\t-", $logs[1] );
		self::assertSame( "plugin\tcookie-notice\tactive\ttarget_active\t1.0.0\t-\tcredential_unavailable", $logs[2] );
		self::assertSame( "plugin\tunknown\tactive\ttarget_active\t-\t-\t-", $logs[3] );
		self::assertSame( "plugin\tunknown\tactive\ttarget_active\t1.0.0\t-\t-", $logs[4] );
	}

	public function test_prose_slugs_semver_prereleases_short_row_meta_and_lazy_header_summaries(): void {
		// 1. Common prose-keyword slugs & SemVer prereleases survive screening, and short 1-arg filter_plugin_row_meta() is safe.
		$state = new SelectedRuntimeState();
		$state->set_runtime_version( '1.0.0-alpha.token.1' );
		$broker = new RequestBroker( false, $state );
		$chrome = new WordPressAdminChrome(
			$broker,
			$state,
			static fn (): array => array(
				array(
					'target_type'               => 'plugin',
					'slug'                      => 'basic-auth',
					'state'                     => 'active',
					'code'                      => 'target_active',
					'installed_version'         => '1.2.3-alpha.token.1',
					'offered_version'           => '2.0.0-auth.1',
					'failure_code'              => 'rate_limited',
					'candidate_validation_code' => null,
				),
				array(
					'target_type'               => 'plugin',
					'slug'                      => 'design-tokens',
					'state'                     => 'active',
					'code'                      => 'target_active',
					'installed_version'         => '1.0.0',
					'offered_version'           => null,
					'failure_code'              => null,
					'candidate_validation_code' => 'candidate_not_newer',
				),
			)
		);
		$health = $chrome->site_health_test();
		self::assertStringContainsString( 'basic-auth: last update error (rate_limited)', $health['description'] );
		self::assertSame( array( 'existing' ), $chrome->filter_plugin_row_meta( array( 'existing' ) ) );
		self::assertSame( '1.2.3-alpha.token.1', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( '1.2.3-alpha.token.1' ) );
		self::assertSame( 'v1.2.3', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( 'v1.2.3' ) );
		self::assertSame( '1.2.3+build.5', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( '1.2.3+build.5' ) );
		self::assertSame( '1.0', \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( '1.0' ) );
		self::assertNull( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( '1.2.3-glpat-abcdefghijklmnopqrst' ) );
		self::assertNull( \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::safe_version( "1.0.0\nEVIL" ) );

		// 2. Elected runtime Site Health & WP-CLI trigger lazy header validation and show installed_version without warming handle->status().
		$script = sys_get_temp_dir() . '/ran-lazy-summary-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
$repo = $argv[1];
$tmp  = rtrim( sys_get_temp_dir(), '/\\' ) . '/ran-ls-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp . '/plugins/basic-auth', 0700, true );
mkdir( $tmp . '/plugins/broken-hdr', 0700, true );
file_put_contents( $tmp . '/plugins/basic-auth/basic-auth.php', "<?php\n/*\nPlugin Name: Basic Auth\nVersion: 1.2.3-alpha.token.1\nUpdate URI: https://github.com/acme/basic-auth\n*/\n" );
file_put_contents( $tmp . '/plugins/broken-hdr/broken-hdr.php', "<?php\n/*\nPlugin Name: Broken\nVersion: 1.0.0\nUpdate URI: https://github.com/other/wrong\n*/\n" );
define( 'WP_PLUGIN_DIR', $tmp . '/plugins' );
define( 'WP_CLI', true );
class WP_CLI {
	public static array $logs = array();
	public static array $cmds = array();
	public static function add_command( string $n, mixed $cb ): void { self::$cmds[ $n ] = $cb; }
	public static function log( string $msg ): void { self::$logs[] = $msg; }
}
$GLOBALS['wp_version'] = '6.8.0';
$GLOBALS['wpdb']       = new stdClass();
$GLOBALS['ran_hooks']  = array();
function is_admin(): bool { return true; }
function is_multisite(): bool { return false; }
function get_current_network_id(): int { return 1; }
function add_filter( string $h, mixed $cb, int $p = 10, int $a = 1 ): bool { $GLOBALS['ran_hooks'][ $h ][ $p ][] = $cb; return true; }
function add_action( string $h, mixed $cb, int $p = 10, int $a = 1 ): bool { return add_filter( $h, $cb, $p, $a ); }
function apply_filters( string $h, mixed $v ): mixed { foreach ( $GLOBALS['ran_hooks'][ $h ] ?? array() as $list ) { foreach ( $list as $cb ) { $v = $cb( $v ); } } return $v; }
function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
function get_site_transient( string $n ): mixed { unset( $n ); return false; }
$reg = require $repo . '/bootstrap.php';
$h1  = $reg->plugin( $tmp . '/plugins/basic-auth/basic-auth.php', repository: 'acme/basic-auth', repository_id: '101' );
$h2  = $reg->plugin( $tmp . '/plugins/broken-hdr/broken-hdr.php', repository: 'acme/broken-hdr', repository_id: '102' );
$h1->register();
$h2->register();
$GLOBALS['ran_wp_release_updater_v1_broker_p16']->activate( array( 'php_version' => PHP_VERSION, 'runtime_protocol' => 16, 'wordpress_version' => '6.8.0' ) );
$before_h1 = $h1->status()['native']['installed_version'] ?? null;
$tests     = apply_filters( 'site_status_tests', array( 'direct' => array() ) );
$health    = ( $tests['direct']['ran_wp_release_updater_status']['test'] )();
( WP_CLI::$cmds['ran-release-updater status'] )();
$after_h1  = $h1->status()['native']['installed_version'] ?? null;
echo json_encode( array( 'before_h1' => $before_h1, 'after_h1' => $after_h1, 'status' => $health['status'], 'description' => $health['description'], 'cli' => WP_CLI::$logs ), JSON_THROW_ON_ERROR );
unlink( $tmp . '/plugins/basic-auth/basic-auth.php' );
unlink( $tmp . '/plugins/broken-hdr/broken-hdr.php' );
rmdir( $tmp . '/plugins/basic-auth' );
rmdir( $tmp . '/plugins/broken-hdr' );
rmdir( $tmp . '/plugins' );
rmdir( $tmp );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated lazy Site Health summary fixture.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated lazy Site Health summary proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertNull( $res['before_h1'] );
		self::assertNull( $res['after_h1'] );
		self::assertSame( 'recommended', $res['status'] );
		self::assertStringContainsString( 'broken-hdr: last update error (installed_update_uri_mismatch)', $res['description'] );
		self::assertStringNotContainsString( 'basic-auth', $res['description'] );
		self::assertContains( "plugin\tbasic-auth\tactive\ttarget_active\t1.2.3-alpha.token.1\t-\t-", $res['cli'] );
		self::assertContains( "plugin\tbroken-hdr\tactive\ttarget_active\t-\t-\tinstalled_update_uri_mismatch", $res['cli'] );
	}
}
