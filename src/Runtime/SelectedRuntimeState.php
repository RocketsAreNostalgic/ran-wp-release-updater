<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

/** Request-local ownership of the selected protocol-16 broker. */
final class SelectedRuntimeState {

	private const MAX_VERSION_BYTES = 100;
	private const VERSION_CORE      = '((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))(?:\.((?:0|[1-9][0-9]*)))?';
	private const VERSION_SERIAL    = '(?:\.?((?:0|[1-9][0-9]*)))?';
	private const PHP_BUILD         = '(?!-(?:dev|alpha|beta|rc)(?=[0-9.+_~-]|\z))[-+][A-Za-z0-9]+(?:[.+_~-][A-Za-z0-9]+)*';

	/** @var array<string,true> */
	private array $operations = array();

	public function __construct( private ?RequestBroker $broker = null ) {}

	public function bind( RequestBroker $broker ): void {
		$this->broker = $broker;
	}

	public function broker_is_live(): bool {
		return null === $this->liveness_code();
	}

	/** @internal */
	public function liveness_code(): ?string {
		if ( ! $this->broker instanceof RequestBroker || ( $GLOBALS[ RequestBroker::global_key() ] ?? null ) !== $this->broker ) {
			return 'protocol_conflict_inactive';
		}
		try {
			$state = $this->broker->diagnostics()['state'] ?? null;
			return RequestBroker::PROTOCOL_VERSION !== $this->broker->protocol_version()
				? 'protocol_conflict_inactive'
				: ( 'activating' === $state || 'active' === $state ? null : 'runtime_handoff_invalid' );
		} catch ( \Throwable ) {
			return 'runtime_handoff_invalid';
		}
	}

	/** @internal */
	public function release_readiness_code(): ?string {
		if ( null !== $this->liveness_code() ) {
			return 'runtime_unavailable';
		}
		try {
			return 'active' === ( $this->broker?->diagnostics()['state'] ?? null ) ? null : 'runtime_not_ready';
		} catch ( \Throwable ) {
			return 'runtime_unavailable';
		}
	}

	/** @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>} */
	public function activate(): array {
		$fail = array(
			'loaded'      => false,
			'state'       => 'inactive',
			'code'        => 'protocol_conflict_inactive',
			'diagnostics' => array( array( 'code' => 'protocol_conflict_inactive' ) ),
		);
		if ( ! $this->broker instanceof RequestBroker ) {
			return $fail;
		}
		try {
			return $this->broker->activate(
				array(
					'php_version'       => self::current_php_version(),
					'runtime_protocol'  => RequestBroker::PROTOCOL_VERSION,
					'wordpress_version' => self::normalize_word_press_version( $GLOBALS['wp_version'] ?? null ),
				)
			);
		} catch ( \Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			return $fail;
		}
	}

	public function operation_started( string $type ): bool {
		return ( 'plugin' === $type || 'theme' === $type ) && isset( $this->operations[ $type ] );
	}

	public function begin_operation( string $type ): void {
		if ( 'plugin' === $type || 'theme' === $type ) {
			$this->operations[ $type ] = true;
		}
	}

	/** @internal */
	public static function current_php_version( string $version = PHP_VERSION ): string {
		return self::normalize_php_version( $version ) ?? $version;
	}

	/** @internal Shared WordPress direct-filesystem check, loading file.php during WP-Cron when available. */
	public static function direct_filesystem_available(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) && defined( 'ABSPATH' ) && '' !== ABSPATH ) {
			$file = rtrim( ABSPATH, '/\\' ) . '/wp-admin/includes/file.php';
			if ( is_file( $file ) && is_readable( $file ) ) {
				require_once $file;
			}
		}
		if ( function_exists( 'get_filesystem_method' ) ) {
			return 'direct' === get_filesystem_method();
		}
		// @phpstan-ignore phpstanWP.wpConstant.fetch (The sealed runtime must inspect direct-filesystem policy without invoking filesystem negotiation.)
		return ( defined( 'FS_METHOD' ) && 'direct' === FS_METHOD )
			|| ( ! defined( 'FS_METHOD' ) && ( ( $GLOBALS['wp_filesystem'] ?? null ) instanceof \WP_Filesystem_Direct ) );
	}

	/** @internal */
	public static function normalize_php_version( mixed $value ): ?string {
		return is_string( $value ) && strlen( $value ) <= self::MAX_VERSION_BYTES && 1 === preg_match( '/\A' . self::VERSION_CORE . '(?:[-~]?(dev|alpha|beta|rc)' . self::VERSION_SERIAL . ')?(?:' . self::PHP_BUILD . ')?\z/i', $value, $m, PREG_UNMATCHED_AS_NULL )
			? self::format_runtime_version( $m[1], $m[2], $m[3], $m[4] )
			: null;
	}

	/** @internal */
	public static function normalize_word_press_version( mixed $value ): ?string {
		return is_string( $value ) && strlen( $value ) <= self::MAX_VERSION_BYTES && 1 === preg_match( '/\A' . self::VERSION_CORE . '(?:-(?:(alpha|beta|rc)' . self::VERSION_SERIAL . '(?:-[1-9][0-9]*)?(?:-src)?|(src)))?\z/i', $value, $m, PREG_UNMATCHED_AS_NULL )
			? self::format_runtime_version( $m[1], $m[2], $m[3] ?? $m[5], $m[4] )
			: null;
	}

	private static function format_runtime_version( string $major_minor, ?string $patch, ?string $stage, ?string $serial ): ?string {
		$core = $major_minor . '.' . ( $patch ?? '0' );
		if ( null !== $stage ) {
			$stage = strtolower( $stage );
			$core .= '-' . $stage . ( 'src' === $stage ? '' : '.' . ( $serial ?? '0' ) );
		}
		return strlen( $core ) <= self::MAX_VERSION_BYTES ? $core : null;
	}
}
