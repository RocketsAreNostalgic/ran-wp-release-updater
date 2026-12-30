<?php
/**
 * Shared WordPress KSES, HTML-balancing, hook, transient, admin, error, and WP-CLI stubs for isolated subprocess proofs.
 *
 * Loaded before tests/bootstrap.php inside isolated PHP subprocesses spawned by tests/WordPress/
 * suites so modal sanitization, admin chrome, and exact-install proofs share one faithful stub
 * surface without leaking global WordPress symbols into the main PHPUnit process.
 */

declare(strict_types=1);

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'WP_CLI' ) ) {
	// phpcs:ignore Generic.Classes.DuplicateClassName.Found -- Mirror WP-CLI global class identity inside isolated subprocess proofs.
	class WP_CLI {
		/** @var array<string,callable> */
		public static array $commands = array();
		/** @var list<string> */
		public static array $logs = array();

		public static function add_command( string $name, callable $callback ): void {
			self::$commands[ $name ] = $callback;
		}
		public static function log( string $message ): void {
			self::$logs[] = $message;
		}
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Mirror WordPress global error class inside isolated subprocess proofs.
	final class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public mixed $data = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- Self-contained subprocess stub combines WP_CLI/WP_Error and global WordPress functions.
function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

/**
 * @param array<string,array<string,bool>> $allowed_html
 * @param list<string>                     $allowed_protocols
 */
function wp_kses( string $content, array $allowed_html, array $allowed_protocols = array() ): string {
	unset( $allowed_protocols );
	$GLOBALS['ran_test_kses_calls'] = ( is_int( $GLOBALS['ran_test_kses_calls'] ?? null ) ? $GLOBALS['ran_test_kses_calls'] : 0 ) + 1;
	$content                        = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $content );
	return (string) preg_replace_callback(
		'#<(/?)([a-z][a-z0-9]*)\b([^>]*)>#i',
		static function ( array $matches ) use ( $allowed_html ): string {
			$tag = strtolower( $matches[2] );
			if ( ! isset( $allowed_html[ $tag ] ) ) {
				return '';
			}
			if ( '/' === $matches[1] ) {
				return in_array( $tag, array( 'br', 'hr', 'img' ), true ) ? '' : '</' . $tag . '>';
			}
			$kept = '';
			foreach ( array_keys( $allowed_html[ $tag ] ) as $attr ) {
				if ( 1 === preg_match( '/\b' . preg_quote( $attr, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $matches[3], $attr_matches ) ) {
					$val = '' !== $attr_matches[1] ? $attr_matches[1] : ( $attr_matches[2] ?? '' );
					if ( in_array( $attr, array( 'href', 'src' ), true ) && 1 === preg_match( '/\A\s*javascript:/i', $val ) ) {
						continue;
					}
					$kept .= ' ' . $attr . '="' . htmlspecialchars( html_entity_decode( $val, ENT_QUOTES, 'UTF-8' ), ENT_QUOTES, 'UTF-8' ) . '"';
				}
			}
			return '<' . $tag . $kept . '>';
		},
		$content
	);
}

function force_balance_tags( string $text ): string {
	$stack = array();
	preg_replace_callback(
		'#<(/?)([a-z][a-z0-9]*)\b[^>]*>#i',
		static function ( array $matches ) use ( &$stack ): string {
			$tag = strtolower( $matches[2] );
			if ( in_array( $tag, array( 'br', 'hr', 'img' ), true ) ) {
				return $matches[0];
			}
			if ( '/' === $matches[1] ) {
				$idx = array_search( $tag, array_reverse( $stack, true ), true );
				if ( false !== $idx ) {
					array_splice( $stack, (int) $idx );
				}
			} else {
				$stack[] = $tag;
			}
			return $matches[0];
		},
		$text
	);
	foreach ( array_reverse( $stack ) as $open ) {
		$text .= '</' . $open . '>';
	}
	return $text;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['ran_test_filters'][ $hook ][ $priority ][] = array(
		'callback' => $callback,
		'args'     => $accepted_args,
	);
	ksort( $GLOBALS['ran_test_filters'][ $hook ], SORT_NUMERIC );
	return true;
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}

function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
	if ( ! isset( $GLOBALS['ran_test_filters'][ $hook ][ $priority ] ) ) {
		return false;
	}
	$removed = false;
	foreach ( $GLOBALS['ran_test_filters'][ $hook ][ $priority ] as $index => $entry ) {
		if ( $entry['callback'] === $callback ) {
			unset( $GLOBALS['ran_test_filters'][ $hook ][ $priority ][ $index ] );
			$removed = true;
		}
	}
	if ( array() === $GLOBALS['ran_test_filters'][ $hook ][ $priority ] ) {
		unset( $GLOBALS['ran_test_filters'][ $hook ][ $priority ] );
	}
	if ( array() === $GLOBALS['ran_test_filters'][ $hook ] ) {
		unset( $GLOBALS['ran_test_filters'][ $hook ] );
	}
	return $removed;
}

function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
	return remove_filter( $hook, $callback, $priority );
}

function has_filter( string $hook, mixed $callback = false ): bool|int {
	if ( ! isset( $GLOBALS['ran_test_filters'][ $hook ] ) ) {
		return false;
	}
	if ( false === $callback ) {
		return array() !== $GLOBALS['ran_test_filters'][ $hook ];
	}
	foreach ( $GLOBALS['ran_test_filters'][ $hook ] as $priority => $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry['callback'] === $callback ) {
				return (int) $priority;
			}
		}
	}
	return false;
}

function has_action( string $hook, mixed $callback = false ): bool|int {
	return has_filter( $hook, $callback );
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	$GLOBALS['ran_test_filter_calls'][ $hook ] = ( is_int( $GLOBALS['ran_test_filter_calls'][ $hook ] ?? null ) ? $GLOBALS['ran_test_filter_calls'][ $hook ] : 0 ) + 1;
	foreach ( $GLOBALS['ran_test_filters'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( array_merge( array( $value ), $args ), 0, $entry['args'] );
			$value     = ( $entry['callback'] )( ...$call_args );
		}
	}
	return $value;
}

function do_action( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['ran_test_filters'][ $hook ] ?? array() as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( $args, 0, $entry['args'] );
			( $entry['callback'] )( ...$call_args );
		}
	}
}

function doing_action( ?string $hook = null ): bool {
	return null !== $hook && ( $GLOBALS['ran_test_doing_action'] ?? null ) === $hook;
}

function get_site_transient( string $name ): mixed {
	return $GLOBALS['ran_test_transients'][ $name ] ?? false;
}

function set_site_transient( string $name, mixed $value, int $expiration = 0 ): bool {
	unset( $expiration );
	$GLOBALS['ran_test_transients'][ $name ] = $value;
	return true;
}

function delete_site_transient( string $name ): bool {
	unset( $GLOBALS['ran_test_transients'][ $name ] );
	return true;
}

function is_admin(): bool {
	return (bool) ( $GLOBALS['ran_test_is_admin'] ?? true );
}

function is_multisite(): bool {
	return (bool) ( $GLOBALS['ran_test_is_multisite'] ?? false );
}

function get_current_network_id(): int {
	return 1;
}

function get_filesystem_method(): string {
	return is_string( $GLOBALS['ran_test_filesystem_method'] ?? null ) ? $GLOBALS['ran_test_filesystem_method'] : 'direct';
}

function wp_normalize_path( string $path ): string {
	return str_replace( '\\', '/', $path );
}

function current_user_can( string $capability ): bool {
	return 'update_plugins' === $capability && true === ( $GLOBALS['ran_test_can_update'] ?? true );
}

function admin_url( string $path = '' ): string {
	return 'https://site.example/wp-admin/' . $path;
}

function self_admin_url( string $path = '' ): string {
	return 'https://site.example/wp-admin/' . $path;
}

function plugins_url( string $path = '' ): string {
	return 'http://example.com/wp-content/plugins' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
}

function content_url( string $path = '' ): string {
	return 'http://example.com/wp-content' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
}

function wp_create_nonce( string $action ): string {
	return 'n_' . md5( $action );
}

function wp_verify_nonce( string $nonce, string $action ): int|false {
	return 'n_' . md5( $action ) === $nonce ? 1 : false;
}

function check_admin_referer( string $action ): bool {
	$GLOBALS['ran_test_checked_referer'] = $action;
	return true;
}

function wp_safe_redirect( string $location ): bool {
	$GLOBALS['ran_test_redirected_to'] = $location;
	return true;
}

function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
