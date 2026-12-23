<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;

/**
 * Builds and sanitizes the WordPress `plugins_api` "View details" modal payload.
 *
 * Implements the three-layer zero-dependency changelog pipeline:
 * 1. Built-in safe Markdown subset for remote release notes (no <img> tags).
 * 2. Optional pre-rendered manifest HTML (`changelog_html`, no <img> tags, takes precedence when non-empty).
 * 3. Package-scoped `ran_wp_release_updater_package_details_v1` filter with post-filter wp_kses(),
 *    strict URL validation (allowing https:// and same-site plugins_url()/content_url() images/icons/banners),
 *    and locked immutable identity/custody fields (`slug`, `version`, `download_link`).
 *
 * @internal
 */
final class PackageDetailsModal {

	public const MAX_CHANGELOG_BYTES = 16384;

	/** @var array<string,array<string,bool>> Strict text/structure allowlist for untrusted remote notes and manifest HTML (no <img>). */
	private const REMOTE_ALLOWED_HTML = array(
		'h2'         => array(),
		'h3'         => array(),
		'h4'         => array(),
		'p'          => array(),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'code'       => array(),
		'pre'        => array(),
		'strong'     => array(),
		'em'         => array(),
		'blockquote' => array(),
		'br'         => array(),
		'hr'         => array(),
		'a'          => array(
			'href'   => true,
			'rel'    => true,
			'target' => true,
		),
	);

	/** @var array<string,array<string,bool>> Post-filter allowlist: remote allowlist plus local/https <img> with src and alt only. */
	private const FILTER_ALLOWED_HTML = self::REMOTE_ALLOWED_HTML + array(
		'img' => array(
			'src' => true,
			'alt' => true,
		),
	);

	/**
	 * Assembles the sanitized `plugins_api` info object for one discovered plugin release.
	 *
	 * @param array<string,string>                                                            $loaded_headers
	 * @param array<string,string>|null                                                       $candidate_headers
	 * @param array{notes?:?string,changelog_html?:?string,published_at?:?string,release_url?:?string} $display
	 * @param array{icons?:array<string,string>,banners?:array<string,string>}                $details_assets
	 */
	public static function build(
		IdentityDescriptor $descriptor,
		string $target_type,
		string $installed_identity,
		string $download_token,
		array $loaded_headers,
		?array $candidate_headers,
		array $display = array(),
		array $details_assets = array()
	): \stdClass {
		$facts       = $descriptor->to_array();
		$slug        = NativeTargetValidator::information_slug( $target_type, $installed_identity );
		$version     = $facts['version'];
		$release_url = self::valid_https_url( $display['release_url'] ?? null );
		$notes_input = is_string( $display['notes'] ?? null ) ? $display['notes'] : '';
		$raw_notes   = self::truncate_utf8( $notes_input, self::MAX_CHANGELOG_BYTES );
		$manifest_h  = is_string( $display['changelog_html'] ?? null ) ? trim( $display['changelog_html'] ) : '';

		if ( '' !== $manifest_h ) {
			$changelog = self::sanitize_html( self::truncate_html_bytes( $manifest_h, self::MAX_CHANGELOG_BYTES, $release_url ), false );
		} elseif ( '' !== trim( $notes_input ) ) {
			$changelog = self::sanitize_html( self::render_markdown_subset( $notes_input, $release_url ), false );
		} else {
			$changelog = null !== $release_url
				? '<p><a href="' . self::esc_attr( $release_url ) . '" rel="noopener noreferrer">View full release notes</a></p>'
				: '';
		}

		$homepage            = self::valid_https_url( $candidate_headers['PluginURI'] ?? $loaded_headers['PluginURI'] ?? '' ) ?? '';
		$info                = new \stdClass();
		$info->name          = $candidate_headers['Name'] ?? $loaded_headers['Name'] ?? '';
		$info->slug          = $slug;
		$info->version       = $version;
		$info->author        = $candidate_headers['Author'] ?? $loaded_headers['Author'] ?? '';
		$info->homepage      = $homepage;
		$info->requires      = $candidate_headers['RequiresWP'] ?? '';
		$info->requires_php  = $candidate_headers['RequiresPHP'] ?? '';
		$info->download_link = $download_token;
		$info->external      = true;
		$published_at        = is_string( $display['published_at'] ?? null ) ? trim( $display['published_at'] ) : '';
		if ( 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?\z/', $published_at ) ) {
			$info->last_updated = $published_at;
		}
		$info->sections = array(
			'description' => self::sanitize_html( (string) ( $candidate_headers['Description'] ?? $loaded_headers['Description'] ?? '' ), false ),
			'changelog'   => $changelog,
		);
		$icons          = self::sanitize_image_map( $details_assets['icons'] ?? array() );
		if ( array() !== $icons ) {
			$info->icons = $icons;
		}
		$banners = self::sanitize_image_map( $details_assets['banners'] ?? array() );
		if ( array() !== $banners ) {
			$info->banners = $banners;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$context  = array(
				'package_type' => $target_type,
				'package_file' => $installed_identity,
				'slug'         => $slug,
				'version'      => $version,
				'release_url'  => $release_url,
				'raw_notes'    => $raw_notes,
			);
			$filtered = apply_filters( 'ran_wp_release_updater_package_details_v1', $info, $context );
			if ( is_object( $filtered ) ) {
				$info = $filtered instanceof \stdClass ? $filtered : (object) get_object_vars( $filtered );
			}
		}

		// Re-enforce post-filter security boundaries and lock immutable identity/custody fields.
		$info->slug          = $slug;
		$info->version       = $version;
		$info->download_link = $download_token;
		$info->external      = true;
		$info->name          = self::sanitize_plain_text( $info->name ?? null, 255 );
		$info->requires      = self::sanitize_plain_text( $info->requires ?? null, 64 );
		$info->requires_php  = self::sanitize_plain_text( $info->requires_php ?? null, 64 );
		if ( isset( $info->tested ) ) {
			$tested = self::sanitize_plain_text( $info->tested, 64 );
			if ( '' === $tested ) {
				unset( $info->tested );
			} else {
				$info->tested = $tested;
			}
		}
		$info->author   = self::sanitize_html( is_string( $info->author ?? null ) ? $info->author : '', false );
		$info->homepage = self::valid_https_url( is_string( $info->homepage ?? null ) ? $info->homepage : null ) ?? '';
		if ( isset( $info->last_updated ) ) {
			$updated = is_string( $info->last_updated ) ? trim( $info->last_updated ) : '';
			if ( 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?\z/', $updated ) ) {
				$info->last_updated = $updated;
			} else {
				unset( $info->last_updated );
			}
		}
		if ( isset( $info->donate_link ) ) {
			$donate = self::valid_https_url( $info->donate_link );
			if ( null === $donate ) {
				unset( $info->donate_link );
			} else {
				$info->donate_link = $donate;
			}
		}
		unset( $info->contributors, $info->ratings );

		$clean_sections = array();
		if ( is_array( $info->sections ?? null ) ) {
			foreach ( $info->sections as $key => $html ) {
				if ( is_string( $key ) && 1 === preg_match( '/\A[a-z0-9_-]{1,64}\z/i', $key ) && is_string( $html ) ) {
					$clean_sections[ $key ] = self::sanitize_html( $html, true );
				}
			}
		}
		$info->sections = $clean_sections;

		foreach ( array( 'icons', 'banners' ) as $prop ) {
			if ( isset( $info->$prop ) ) {
				$clean_map = self::sanitize_image_map( $info->$prop );
				if ( array() === $clean_map ) {
					unset( $info->$prop );
				} else {
					$info->$prop = $clean_map;
				}
			}
		}

		return $info;
	}

	/**
	 * Renders a safe, size-capped Markdown subset (headings, bullet lists, inline code, bold, https links).
	 *
	 * Raw HTML and unsupported Markdown syntax are escaped as literal plain text before formatting.
	 */
	public static function render_markdown_subset( string $markdown, ?string $release_url = null ): string {
		$truncated = strlen( $markdown ) > self::MAX_CHANGELOG_BYTES;
		$text      = $truncated ? self::truncate_utf8( $markdown, self::MAX_CHANGELOG_BYTES ) : $markdown;
		$lines     = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		$out       = array();
		$in_list   = false;
		$para      = array();
		foreach ( $lines as $raw_line ) {
			$line = trim( $raw_line );
			if ( '' === $line ) {
				self::flush_markdown_blocks( $out, $para, $in_list, true );
				continue;
			}
			if ( 1 === preg_match( '/\A(#{2,4})\s+(.+)\z/', $line, $m ) ) {
				self::flush_markdown_blocks( $out, $para, $in_list, true );
				$tag   = 'h' . strlen( $m[1] );
				$out[] = '<' . $tag . '>' . self::format_inline( $m[2] ) . '</' . $tag . '>';
				continue;
			}
			if ( 1 === preg_match( '/\A[-*]\s+(.+)\z/', $line, $m ) ) {
				self::flush_markdown_blocks( $out, $para, $in_list, false );
				if ( ! $in_list ) {
					$out[]   = '<ul>';
					$in_list = true;
				}
				$out[] = '<li>' . self::format_inline( $m[1] ) . '</li>';
				continue;
			}
			if ( $in_list ) {
				$out[]   = '</ul>';
				$in_list = false;
			}
			$para[] = $line;
		}
		self::flush_markdown_blocks( $out, $para, $in_list, true );
		if ( $truncated ) {
			$out[] = '<p>&hellip;</p>';
		}
		if ( null !== $release_url && null !== self::valid_https_url( $release_url ) ) {
			$out[] = '<p><a href="' . self::esc_attr( $release_url ) . '" rel="noopener noreferrer">View full release notes</a></p>';
		}
		return implode( "\n", $out );
	}

	/**
	 * @param list<string> $out
	 * @param list<string> $para
	 */
	private static function flush_markdown_blocks( array &$out, array &$para, bool &$in_list, bool $close_list ): void {
		if ( array() !== $para ) {
			$out[] = '<p>' . self::format_inline( implode( ' ', $para ) ) . '</p>';
			$para  = array();
		}
		if ( $close_list && $in_list ) {
			$out[]   = '</ul>';
			$in_list = false;
		}
	}

	/** Sanitizes HTML using wp_kses() plus strict anchor/image URL enforcement; fails closed to escaped plain text outside WordPress. */
	public static function sanitize_html( string $html, bool $allow_images ): string {
		if ( ! function_exists( 'wp_kses' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fail closed to escaped plain text when WordPress wp_kses() is unavailable.
			return self::esc_attr( trim( strip_tags( $html ) ) );
		}
		$allowed = $allow_images ? self::FILTER_ALLOWED_HTML : self::REMOTE_ALLOWED_HTML;
		$html    = $allow_images
			? wp_kses( $html, $allowed )
			: wp_kses( $html, $allowed, array( 'https' ) );
		// Enforce https:// individually on every opening <a> tag (including unclosed or nested anchors) and strip non-href attributes.
		$anchor_stack = array();
		$kept_depth   = 0;
		$html         = (string) preg_replace_callback(
			'#<(/?)a\b([^>]*)>#i',
			static function ( array $m ) use ( &$anchor_stack, &$kept_depth ): string {
				if ( '/' === $m[1] ) {
					$was_kept = array_pop( $anchor_stack );
					if ( true === $was_kept ) {
						--$kept_depth;
						return '</a>';
					}
					return '';
				}
				if ( 0 < $kept_depth ) {
					$anchor_stack[] = false;
					return '';
				}
				$safe = self::valid_https_url( self::extract_attr( $m[2], 'href' ) );
				if ( null === $safe ) {
					$anchor_stack[] = false;
					return '';
				}
				$anchor_stack[] = true;
				++$kept_depth;
				return '<a href="' . self::esc_attr( $safe ) . '" rel="noopener noreferrer">';
			},
			$html
		);
		if ( 0 < $kept_depth ) {
			$html .= str_repeat( '</a>', $kept_depth );
		}
		if ( ! $allow_images ) {
			return (string) preg_replace( '#<img\b[^>]*>#i', '', $html );
		}
		return (string) preg_replace_callback(
			'#<img\b([^>]*)>#i',
			static function ( array $m ): string {
				$src  = self::extract_attr( $m[1], 'src' );
				$safe = self::valid_image_url( $src );
				if ( null === $safe ) {
					return '';
				}
				$alt = self::extract_attr( $m[1], 'alt' );
				$tag = '<img src="' . self::esc_attr( $safe ) . '"';
				if ( null !== $alt ) {
					$tag .= ' alt="' . self::esc_attr( $alt ) . '"';
				}
				return $tag . ' />';
			},
			$html
		);
	}

	/** Validates an image URL: allows https:// or same host+port as plugins_url()/content_url() (including http:// for local dev sites), and blocks CSS url() breakout characters. */
	public static function valid_image_url( mixed $url ): ?string {
		$parsed = self::parse_web_url( $url, true );
		if ( null === $parsed ) {
			return null;
		}
		if ( 'https' === $parsed['scheme'] ) {
			return $parsed['url'];
		}
		foreach ( self::site_asset_authorities() as $authority ) {
			if ( $authority['host'] === $parsed['host'] && $authority['port'] === $parsed['port'] ) {
				return $parsed['url'];
			}
		}
		return null;
	}

	/** Validates a strict https:// URL (used for homepage, donate_link, release links, and anchors). */
	public static function valid_https_url( mixed $url ): ?string {
		$parsed = self::parse_web_url( $url, false );
		return null !== $parsed && 'https' === $parsed['scheme'] ? $parsed['url'] : null;
	}

	/** @return array{url:string,scheme:'http'|'https',host:string,port:int}|null */
	private static function parse_web_url( mixed $url, bool $css_safe = false ): ?array {
		if ( ! is_string( $url ) ) {
			return null;
		}
		$trimmed = trim( $url );
		$pattern = $css_safe ? '/[\x00-\x1F\x7F()\'";{}<>\s]/' : '/[\x00-\x1F\x7F"<>\s]/';
		if (
			'' === $trimmed
			|| 2048 < strlen( $trimmed )
			|| 1 === preg_match( $pattern, $trimmed )
			|| str_contains( $trimmed, '\\' )
		) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Validate URL scheme, host, and port without relying on WordPress helpers.
		$parts  = parse_url( $trimmed );
		$scheme = is_array( $parts ) && is_string( $parts['scheme'] ?? null ) ? strtolower( $parts['scheme'] ) : '';
		$host   = is_array( $parts ) && is_string( $parts['host'] ?? null ) ? strtolower( $parts['host'] ) : '';
		if ( ( 'https' !== $scheme && 'http' !== $scheme ) || '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		return array(
			'url'    => $trimmed,
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
		);
	}

	/** @return array<string,string> */
	private static function sanitize_image_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $key => $url ) {
			if ( ! is_string( $key ) || '' === $key || 32 < strlen( $key ) || 8 <= count( $clean ) ) {
				continue;
			}
			$safe = self::valid_image_url( $url );
			if ( null !== $safe ) {
				$clean[ $key ] = $safe;
			}
		}
		return $clean;
	}

	/** @return list<array{host:string,port:int}> */
	private static function site_asset_authorities(): array {
		$urls = array();
		if ( function_exists( 'plugins_url' ) ) {
			$u = plugins_url();
			if ( is_string( $u ) && '' !== $u ) {
				$urls[] = $u;
			}
		}
		if ( function_exists( 'content_url' ) ) {
			$u = content_url();
			if ( is_string( $u ) && '' !== $u ) {
				$urls[] = $u;
			}
		}
		$authorities = array();
		foreach ( $urls as $url ) {
			$parsed = self::parse_web_url( $url );
			if ( null !== $parsed ) {
				$authorities[] = array(
					'host' => $parsed['host'],
					'port' => $parsed['port'],
				);
			}
		}
		return $authorities;
	}

	private static function format_inline( string $text ): string {
		$escaped = htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$codes   = array();
		$escaped = (string) preg_replace_callback(
			'/`([^`]+)`/',
			static function ( array $m ) use ( &$codes ): string {
				$token           = "\x00CODE" . count( $codes ) . "\x00";
				$codes[ $token ] = '<code>' . $m[1] . '</code>';
				return $token;
			},
			$escaped
		);
		$escaped = (string) preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped );
		$escaped = (string) preg_replace_callback(
			'/(?<!!)\[([^\]]+)\]\((https:\/\/[^\s)]+)\)/',
			static function ( array $m ): string {
				$url = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
				$ok  = self::valid_https_url( $url );
				return null !== $ok
					? '<a href="' . self::esc_attr( $ok ) . '" rel="noopener noreferrer">' . $m[1] . '</a>'
					: $m[0];
			},
			$escaped
		);
		return array() === $codes ? $escaped : strtr( $escaped, $codes );
	}

	private static function extract_attr( string $attrs, string $name ): ?string {
		if ( 1 === preg_match( '/\b' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $attrs, $m ) ) {
			$raw = '' !== $m[1] ? $m[1] : ( isset( $m[2] ) && '' !== $m[2] ? $m[2] : ( $m[3] ?? '' ) );
			return html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
		}
		return null;
	}

	private static function truncate_html_bytes( string $html, int $limit, ?string $release_url ): string {
		if ( strlen( $html ) <= $limit ) {
			return $html;
		}
		$cut       = self::truncate_utf8( $html, $limit );
		$last_open = strrpos( $cut, '<' );
		$last_end  = strrpos( $cut, '>' );
		if ( false !== $last_open && ( false === $last_end || $last_open > $last_end ) ) {
			$cut = substr( $cut, 0, $last_open );
		}
		if ( function_exists( 'force_balance_tags' ) ) {
			$cut = force_balance_tags( $cut );
		}
		$out = $cut . '<p>&hellip;</p>';
		if ( null !== $release_url ) {
			$out .= '<p><a href="' . self::esc_attr( $release_url ) . '" rel="noopener noreferrer">View full release notes</a></p>';
		}
		return $out;
	}

	private static function truncate_utf8( string $text, int $limit ): string {
		if ( strlen( $text ) <= $limit ) {
			return $text;
		}
		$cut = substr( $text, 0, $limit );
		// Trim any trailing incomplete UTF-8 multibyte sequence without requiring ext-mbstring.
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}
		return $cut;
	}

	private static function sanitize_plain_text( mixed $value, int $max_bytes ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Strip markup before escaping plain-text fields that WordPress Core echoes unescaped.
		$plain = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', strip_tags( $value ) ) );
		return '' === $plain ? '' : htmlspecialchars( self::truncate_utf8( $plain, $max_bytes ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
	}

	private static function esc_attr( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
