<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Dependency\WordPressDirectFilesystem;

/** Request-local ownership of the selected protocol-16 broker. */
final class SelectedRuntimeState {

	private ?self $parent            = null;
	private ?string $target_key      = null;
	private ?string $runtime_version = null;
	private ?string $revoked_code    = null;
	/** @var array<string,true> */
	private array $scoped_targets = array();
	/** @var array<string,true> */
	private array $contained_targets = array();
	/** @var array<string,true> */
	private array $operations = array();
	/** @var list<array{target_type:?string,slug:?string,code:string}> */
	private array $rejected_targets = array();

	public function __construct( private ?RequestBroker $broker = null ) {}

	/** @internal Records a pre-activation declaration rejection for Site Health / WP-CLI diagnostics. */
	public function record_rejected_target( ?string $target_type, ?string $slug, string $code ): void {
		$owner = $this->parent ?? $this;
		if ( 32 <= count( $owner->rejected_targets ) ) {
			return;
		}
		$owner->rejected_targets[] = array(
			'target_type' => $target_type,
			'slug'        => $slug,
			'code'        => $code,
		);
	}

	/**
	 * @internal Returns recorded pre-activation rejected targets.
	 * @return list<array{target_type:?string,slug:?string,code:string}>
	 */
	public function rejected_targets(): array {
		$owner = $this->parent ?? $this;
		return $owner->rejected_targets;
	}

	public function bind( RequestBroker $broker ): void {
		if ( null === $this->parent ) {
			$this->broker = $broker;
		}
	}

	/** @internal Records the elected runtime copy version once selection completes. */
	public function set_runtime_version( string $version ): void {
		if ( null === $this->parent && '' !== $version ) {
			$this->runtime_version = $version;
		}
	}

	/** @internal Returns the elected runtime copy version when known. */
	public function runtime_version(): ?string {
		$owner = $this->parent ?? $this;
		return $owner->runtime_version;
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
		$scoped                        = new self( $owner->broker );
		$scoped->parent                = $owner;
		$scoped->target_key            = $key;
		return $scoped;
	}

	/** @internal Revokes request-local runtime liveness after a mid-request runtime load fault. */
	public function revoke( string $code = 'runtime_load_failed' ): void {
		$owner                 = $this->parent ?? $this;
		$owner->revoked_code ??= '' !== $code ? $code : 'runtime_load_failed';
	}

	/** @internal Returns the mid-request revocation code without re-entering RequestBroker. */
	public function revoked_code(): ?string {
		return ( $this->parent ?? $this )->revoked_code;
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
		if ( null !== $this->revoked_code ) {
			return $this->revoked_code;
		}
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
			$owner = $this->parent ?? $this;
			return 'active' === ( $owner->broker?->diagnostics()['state'] ?? null ) ? null : 'runtime_not_ready';
		} catch ( \Throwable ) {
			return 'runtime_unavailable';
		}
	}

	/** @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>} */
	public function activate(): array {
		if ( null !== $this->parent ) {
			return $this->parent->activate();
		}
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
		$owner = $this->parent ?? $this;
		return ( 'plugin' === $type || 'theme' === $type ) && isset( $owner->operations[ $type ] );
	}

	public function begin_operation( string $type ): void {
		if ( 'plugin' === $type || 'theme' === $type ) {
			$owner                      = $this->parent ?? $this;
			$owner->operations[ $type ] = true;
		}
	}

	/**
	 * @internal Returns normalized [PHP, WordPress] runtime versions, or null when either is unavailable.
	 * @return array{0:string,1:string}|null
	 */
	public static function runtime_versions(): ?array {
		$php = self::normalize_php_version( PHP_VERSION );
		$wp  = self::normalize_word_press_version( $GLOBALS['wp_version'] ?? null );
		return null !== $php && null !== $wp ? array( $php, $wp ) : null;
	}

	/** @internal */
	public static function current_php_version( string $version = PHP_VERSION ): string {
		return self::normalize_php_version( $version ) ?? $version;
	}

	/** @internal Clears the per-request direct-filesystem probe cache (for isolated test fixtures). */
	public static function reset_direct_filesystem_cache(): void {
		self::load_dependency( WordPressDirectFilesystem::class, 'WordPressDirectFilesystem.php' );
		WordPressDirectFilesystem::reset_cache();
	}

	/** @internal Shared WordPress direct-filesystem check failing closed when WordPress filesystem APIs are absent. */
	public static function direct_filesystem_available(): bool {
		self::load_dependency( WordPressDirectFilesystem::class, 'WordPressDirectFilesystem.php' );
		if ( ! function_exists( 'get_filesystem_method' ) && defined( 'ABSPATH' ) ) {
			$file_api = rtrim( (string) constant( 'ABSPATH' ), '/\\' ) . '/wp-admin/includes/file.php';
			if ( is_file( $file_api ) && is_readable( $file_api ) ) {
				require_once $file_api;
			}
		}
		if ( function_exists( 'get_filesystem_method' ) ) {
			return WordPressDirectFilesystem::is_available( true, true );
		}
		return ( defined( 'FS_METHOD' ) && 'direct' === constant( 'FS_METHOD' ) )
			|| ( ! defined( 'FS_METHOD' ) && WordPressDirectFilesystem::is_direct_instance( $GLOBALS['wp_filesystem'] ?? null ) );
	}

	/** @internal */
	public static function normalize_php_version( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		self::load_dependency( RuntimeVersion::class, 'RuntimeVersion.php' );
		return RuntimeVersion::php( $value );
	}

	/** @internal */
	public static function normalize_word_press_version( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		self::load_dependency( RuntimeVersion::class, 'RuntimeVersion.php' );
		return RuntimeVersion::wordpress( $value );
	}

	/** @param class-string $class_name */
	private static function load_dependency( string $class_name, string $file ): void {
		if ( ! class_exists( $class_name, true ) ) {
			require_once dirname( __DIR__ ) . '/Dependency/' . $file;
		}
	}
}
