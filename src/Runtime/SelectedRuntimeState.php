<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

/**
 * Request-local ownership of the selected protocol-15 broker.
 */
final class SelectedRuntimeState {

	private const MAX_VERSION_BYTES = 100;
	private const VERSION_NUMBER    = '(?:0|[1-9][0-9]*)';
	private const VERSION_CORE      = '(' . self::VERSION_NUMBER . '\.' . self::VERSION_NUMBER . ')(?:\.(' . self::VERSION_NUMBER . '))?';
	private const VERSION_SERIAL    = '(?:\.?(' . self::VERSION_NUMBER . '))?';
	private const PHP_STAGE         = 'dev|alpha|beta|rc';
	private const PHP_BUILD         = '(?!-(?:' . self::PHP_STAGE . ')(?=[0-9.+_~-]|\z))[-+][A-Za-z0-9]+(?:[.+_~-][A-Za-z0-9]+)*';

	/** @var array<string,true> */
	private array $operations   = array();
	private ?self $parent       = null;
	private ?string $target_key = null;
	/** @var array<string,true> */
	private array $scoped_targets = array();
	/** @var array<string,true> */
	private array $contained_targets = array();

	public function __construct( private ?RequestBroker $broker = null ) {
	}

	public function bind( RequestBroker $broker ): void {
		if ( null === $this->parent ) {
			$this->broker = $broker;
		}
	}

	/** @internal Marks one logical target key contained and returns false when never scoped via for_target(). */
	public function contain_target( string $key ): bool {
		$owner                            = $this->parent ?? $this;
		$owner->contained_targets[ $key ] = true;
		return isset( $owner->scoped_targets[ $key ] );
	}

	/** @internal Returns a target-scoped liveness view backed by this request-local state. */
	public function for_target( string $key ): self {
		$owner                         = $this->parent ?? $this;
		$owner->scoped_targets[ $key ] = true;
		$scoped                        = new self( $this->broker );
		$scoped->parent                = $owner;
		$scoped->target_key            = $key;
		return $scoped;
	}

	public function broker_is_live(): bool {
		return null === $this->liveness_code();
	}

	/** @internal */
	public function liveness_code(): ?string {
		if ( null !== $this->parent ) {
			return $this->parent->liveness_code()
				?? ( null !== $this->target_key && isset( $this->parent->contained_targets[ $this->target_key ] ) ? 'runtime_handoff_invalid' : null );
		}
		$broker_key = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === RequestBroker::class
			? 'ran_wp_release_updater_v1_broker'
			: 'ran_wp_release_updater_v1_broker_' . hash( 'sha256', RequestBroker::class );
		if (
			! $this->broker instanceof RequestBroker
			|| ( $GLOBALS[ $broker_key ] ?? null ) !== $this->broker
		) {
			return 'protocol_conflict_inactive';
		}

		try {
			$diagnostics = $this->broker->diagnostics();
			if ( 15 !== $this->broker->protocol_version() ) {
				return 'protocol_conflict_inactive';
			}
			return in_array( $diagnostics['state'] ?? null, array( 'activating', 'active' ), true )
				? null
				: 'runtime_handoff_invalid';
		} catch ( \Throwable ) {
			return 'runtime_handoff_invalid';
		}
	}

	/** @internal */
	public function release_readiness_code(): ?string {
		$liveness = $this->liveness_code();
		if ( null !== $liveness ) {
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
		if ( ! $this->broker instanceof RequestBroker ) {
			return array(
				'loaded'      => false,
				'state'       => 'inactive',
				'code'        => 'protocol_conflict_inactive',
				'diagnostics' => array( array( 'code' => 'protocol_conflict_inactive' ) ),
			);
		}
		try {
			if ( 15 !== $this->broker->protocol_version() ) {
				throw new \RuntimeException( 'Inactive broker.' );
			}
			return $this->broker->activate(
				array(
					'php_version'       => self::current_php_version(),
					'runtime_protocol'  => 15,
					'wordpress_version' => self::normalize_word_press_version( $GLOBALS['wp_version'] ?? null ),
				)
			);
		} catch ( \Throwable $error ) {
			if ( class_exists( RequestProtocolValidator::class, false )
				&& in_array( 'is_observer_error', get_class_methods( RequestProtocolValidator::class ), true )
				&& RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			return array(
				'loaded'      => false,
				'state'       => 'inactive',
				'code'        => 'protocol_conflict_inactive',
				'diagnostics' => array( array( 'code' => 'protocol_conflict_inactive' ) ),
			);
		}
	}

	public function operation_started( string $type ): bool {
		return $this->valid_type( $type ) && isset( ( $this->parent ?? $this )->operations[ $type ] );
	}

	public function begin_operation( string $type ): void {
		if ( $this->valid_type( $type ) ) {
			$owner                      = $this->parent ?? $this;
			$owner->operations[ $type ] = true;
		}
	}

	/** @internal Returns the normalized runtime PHP version, preserving prereleases while stripping distro suffixes. */
	public static function current_php_version( string $version = PHP_VERSION ): string {
		return self::normalize_php_version( $version ) ?? $version;
	}

	/** @internal Shared WordPress direct-filesystem check, loading file.php during WP-Cron when available. */
	public static function direct_filesystem_available(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			if ( defined( 'ABSPATH' ) && '' !== ABSPATH ) {
				$file = rtrim( ABSPATH, '/\\' ) . '/wp-admin/includes/file.php';
				if ( is_file( $file ) && is_readable( $file ) ) {
					require_once $file;
				}
			}
		}
		if ( function_exists( 'get_filesystem_method' ) ) {
			return 'direct' === get_filesystem_method();
		}
		// @phpstan-ignore phpstanWP.wpConstant.fetch (The sealed runtime must inspect direct-filesystem policy without invoking filesystem negotiation.)
		return ( defined( 'FS_METHOD' ) && 'direct' === FS_METHOD )
			|| ( ! defined( 'FS_METHOD' ) && ( ( $GLOBALS['wp_filesystem'] ?? null ) instanceof \WP_Filesystem_Direct ) );
	}

	/**
	 * Normalizes runtime PHP version strings using the same generic rule as Dependency\RuntimeVersion
	 * so pre-selection code never loads selected-root lifecycle symbols ahead of broker selection.
	 *
	 * @internal
	 */
	public static function normalize_php_version( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_VERSION_BYTES ) {
			return null;
		}
		// The PHP_BUILD lookahead reserves upstream stage spellings, including malformed serials.
		$pattern = '/\A' . self::VERSION_CORE . '(?:[-~]?(' . self::PHP_STAGE . ')' . self::VERSION_SERIAL . ')?(?:' . self::PHP_BUILD . ')?\z/i';
		if ( 1 !== preg_match( $pattern, $value, $matches, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}

		return self::format_runtime_version( $matches[1], $matches[2], $matches[3], $matches[4] );
	}

	/**
	 * Normalizes WordPress core runtime version strings using the same generic rule as Dependency\RuntimeVersion.
	 *
	 * @internal
	 */
	public static function normalize_word_press_version( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_VERSION_BYTES ) {
			return null;
		}
		$pattern = '/\A' . self::VERSION_CORE . '(?:-(?:(alpha|beta|rc)' . self::VERSION_SERIAL . '(?:-[1-9][0-9]*)?(?:-src)?|(src)))?\z/i';
		if ( 1 !== preg_match( $pattern, $value, $matches, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}

		return self::format_runtime_version( $matches[1], $matches[2], $matches[3] ?? $matches[5], $matches[4] );
	}

	private static function format_runtime_version( string $major_minor, ?string $patch, ?string $stage, ?string $serial ): ?string {
		$core = $major_minor . '.' . ( $patch ?? '0' );
		if ( null !== $stage ) {
			$stage = strtolower( $stage );
			$core .= '-' . $stage . ( 'src' === $stage ? '' : '.' . ( $serial ?? '0' ) );
		}
		return strlen( $core ) <= self::MAX_VERSION_BYTES ? $core : null;
	}

	private function valid_type( string $type ): bool {
		return 'plugin' === $type || 'theme' === $type;
	}
}
