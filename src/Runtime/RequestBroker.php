<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use Throwable;

/** Request-local deferred copy election and target intake broker (protocol 16). */
final class RequestBroker {

	public const PROTOCOL_VERSION = 16;

	private const MAX_DIAGNOSTICS = 16;
	private const COPY_KEYS       = array( 'package_version', 'php_floor', 'runtime_file', 'runtime_protocol', 'wordpress_floor' );
	private const ACCEPTED_CODES  = array( 'target_active', 'target_duplicate', 'declaration_deferred_operation_started' );

	/** @var list<array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}> */
	private array $candidates = array();
	/** @var array<string, true> */
	private array $candidate_roots = array();
	/** @var list<array{code:string}> */
	private array $diagnostics         = array();
	private bool $activation_attempted = false;
	private string $state              = 'collecting';
	private int $next_submission_id    = 1;
	/** @var array<int,array{declaration:array<string,mixed>,accepted?:bool,key?:string,handle?:object,terminal_code?:string,fault_code?:string,fault_reason?:string,last_status?:array<string,mixed>}> */
	private array $submissions          = array();
	private ?object $handoff            = null;
	private ?string $selected_root      = null;
	private ?string $selected_copy_ver  = null;
	private ?string $failing_copy_slug  = null;
	private ?string $failing_copy_ver   = null;
	private ?string $last_rejected_slug = null;
	private ?string $last_rejected_ver  = null;
	/** @var array<string, object> */
	private array $target_handles  = array();
	private ?string $terminal_code = null;
	/** @var (\Closure(string,string,string,?string,?string,?int,?string,?string):void)|null */
	private ?\Closure $failure_observer = null;
	private bool $bound_global          = false;
	/** @var (\Closure(string):?string)|null */
	private ?\Closure $copy_slug_resolver = null;

	public function __construct(
		private bool $activation_boundary_missed = false,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		?callable $failure_observer = null,
		bool $bound_global = false,
		?callable $copy_slug_resolver = null
	) {
		$this->failure_observer   = null === $failure_observer ? null : \Closure::fromCallable( $failure_observer );
		$this->bound_global       = $bound_global || null !== $selected_runtime_state;
		$this->copy_slug_resolver = null === $copy_slug_resolver ? null : \Closure::fromCallable( $copy_slug_resolver );
	}

	/** Prefix-safe global key isolating Strauss/PHP-Scoper copies from unprefixed V1 copies. */
	public static function global_key(): string {
		return implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === self::class
			? 'ran_wp_release_updater_v1_broker_p16'
			: 'ran_wp_release_updater_v1_broker_p16_' . hash( 'sha256', self::class );
	}

	public function protocol_version(): int {
		return self::PROTOCOL_VERSION;
	}

	/** Registers a physical runtime-copy.json candidate without loading lifecycle classes. */
	public function register_candidate( string $copy_file ): bool {
		if ( ! $this->protocol_live() || $this->is_terminal() ) {
			return false;
		}
		$root = realpath( dirname( $copy_file ) );
		if ( 'runtime-copy.json' === basename( $copy_file ) && is_string( $root ) && isset( $this->candidate_roots[ $root ] ) ) {
			return true;
		}
		if ( 'collecting' !== $this->state ) {
			$this->diagnose( 'late_candidate_rejected', true );
			$this->emit_failure( 'candidate_registration', 'late_candidate_rejected', 'late_candidate_rejected', null, null, null, $this->resolve_copy_slug( dirname( $copy_file ) ) );
			return false;
		}
		$error     = null;
		$candidate = $this->read_candidate( $copy_file, $error );
		if ( null === $candidate ) {
			$slug = $this->resolve_copy_slug( dirname( $copy_file ) );
			$ver  = $error['version'] ?? null;
			if ( ( null !== $slug || null !== $ver ) && ( ( null === $this->last_rejected_slug && null === $this->last_rejected_ver ) || ( null !== $ver && ( null === $this->last_rejected_ver || 0 < self::cmp( $ver, $this->last_rejected_ver ) ) ) ) ) {
				$this->last_rejected_slug = $slug;
				$this->last_rejected_ver  = $ver;
			}
			$this->diagnose( 'runtime_candidate_invalid' );
			$this->emit_failure( 'candidate_registration', 'runtime_candidate_invalid', $error['reason'] ?? 'runtime_candidate_invalid', $error['detail'] ?? null, null, null, $slug, $ver );
			return false;
		}
		if ( isset( $this->candidate_roots[ $candidate['source_root'] ] ) ) {
			return true;
		}
		$this->candidate_roots[ $candidate['source_root'] ] = true;
		$this->candidates[]                                 = $candidate;
		if ( $this->activation_boundary_missed ) {
			$this->activation_attempted = true;
			$this->disable( 'activation_boundary_missed', 'candidate_registration', 'activation_boundary_missed', null, $this->resolve_copy_slug( $candidate['source_root'] ), $candidate['package_version'] );
		}
		return true;
	}

	/**
	 * Elects the highest compatible copy and loads its runtime.php once.
	 *
	 * @param array<string, mixed> $environment
	 * @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>}
	 */
	public function activate( array $environment ): array {
		if ( ! $this->protocol_live() ) {
			return $this->result( false, 'protocol_conflict_inactive' );
		}
		if ( 'active' === $this->state ) {
			return $this->result( true, 'runtime_active' );
		}
		if ( $this->is_terminal() ) {
			return $this->result( false, $this->terminal_code ?? 'runtime_selection_inactive' );
		}
		if ( $this->activation_attempted ) {
			return $this->result( false, 'activation_in_progress' );
		}
		$this->activation_attempted = true;
		$this->state                = 'activating';
		try {
			return $this->run_activation( $environment );
		} finally {
			if ( 'activating' === $this->state ) {
				$this->diagnose( 'runtime_handoff_invalid' );
				$this->terminal_code       = 'runtime_handoff_invalid';
				$this->state               = 'inactive';
				$this->failing_copy_slug ??= null !== $this->selected_root ? $this->resolve_copy_slug( $this->selected_root ) : null;
				$this->failing_copy_ver  ??= $this->selected_copy_ver;
			}
		}
	}

	/**
	 * @param array<string,mixed> $declaration
	 * @return array{accepted:bool,submission_id:int,code:string}
	 */
	public function register_target( array $declaration ): array {
		if ( ! $this->protocol_live() ) {
			return $this->target_result( false, 0, 'protocol_conflict_inactive' );
		}
		if ( $this->is_terminal() ) {
			return $this->target_result( false, 0, $this->terminal_code ?? 'runtime_selection_inactive' );
		}
		// Defer declaration validation until the winning copy's RequestProtocolValidator loads at activation.
		if ( ! ( 'collecting' === $this->state && $this->bound_global && ! class_exists( RequestProtocolValidator::class, false ) ) ) {
			$code = RequestProtocolValidator::declaration_code( $declaration );
			if ( null !== $code ) {
				$this->record_rejected_target( $declaration, $code );
				return $this->target_result( false, 0, $code );
			}
		}
		$id                       = $this->next_submission_id++;
		$this->submissions[ $id ] = array( 'declaration' => $declaration );
		return 'active' === $this->state && is_object( $this->handoff )
			? $this->register_live_target( $id )
			: $this->target_result( true, $id, 'target_queued' );
	}

	/**
	 * @param array<string,mixed> $declaration
	 * @return array{accepted:bool,code:string,source_handle:object|null}
	 */
	public function release_source( array $declaration ): array {
		$this->protocol_live();
		$type = self::target_type( $declaration );
		if ( $this->is_terminal() ) {
			$this->emit_failure( 'release_source', 'runtime_unavailable', $this->terminal_code ?? 'runtime_unavailable', null, $type );
			return $this->release_error( 'runtime_unavailable' );
		}
		if ( ! $this->bound_global || class_exists( RequestProtocolValidator::class, false ) ) {
			$field = RequestProtocolValidator::release_declaration_field( $declaration );
			if ( null !== $field ) {
				$this->emit_failure( 'release_source', 'invalid_configuration', 'release_declaration_invalid', $field, $type );
				return $this->release_error( 'invalid_configuration' );
			}
		}
		if ( 'active' !== $this->state || ! is_object( $this->handoff ) ) {
			$this->emit_failure( 'release_source', 'runtime_not_ready', 'runtime_not_ready', null, $type );
			return $this->release_error( 'runtime_not_ready' );
		}
		$res = $this->call( $this->handoff, 'release_source', $declaration );
		return is_array( $res ) && is_bool( $res['accepted'] ?? null ) && is_string( $res['code'] ?? null )
			? array(
				'accepted'      => $res['accepted'],
				'code'          => $res['code'],
				'source_handle' => is_object( $res['source_handle'] ?? null ) ? $res['source_handle'] : null,
			)
			: $this->release_error( 'runtime_unavailable' );
	}

	/** @return array<string,mixed> */
	public function target_status( int $submission_id ): array {
		$this->protocol_live();
		return isset( $this->submissions[ $submission_id ] )
			? $this->project_status( $submission_id )
			: $this->status( 'inactive', false, 'declaration_invalid' );
	}

	/** @return array<string,mixed> */
	public function target_diagnostics( int $submission_id ): array {
		$this->protocol_live();
		if ( ! isset( $this->submissions[ $submission_id ] ) ) {
			return array(
				'state'       => 'inactive',
				'diagnostics' => array( array( 'code' => 'declaration_invalid' ) ),
			);
		}
		$status = $this->project_status( $submission_id );
		$handle = $this->submissions[ $submission_id ]['handle'] ?? null;
		if ( ! is_object( $handle ) || 'inactive' === $status['state'] ) {
			return $this->inactive_diagnostics( $submission_id );
		}
		$call = $this->invoke_target_handle(
			$submission_id,
			$handle,
			'diagnostics',
			'target_diagnostics',
			static fn ( mixed $v ): bool => is_array( $v ) && is_string( $v['state'] ?? null ) && is_array( $v['diagnostics'] ?? null )
		);
		return $call['ok'] && is_array( $call['value'] ) ? $call['value'] : $this->inactive_diagnostics( $submission_id );
	}

	public function refresh_target( int $submission_id ): bool {
		if ( ! $this->protocol_live() || ! isset( $this->submissions[ $submission_id ] ) || 'active' !== $this->project_status( $submission_id )['state'] ) {
			return false;
		}
		$handle = $this->submissions[ $submission_id ]['handle'] ?? null;
		if ( ! is_object( $handle ) ) {
			return false;
		}
		$call = $this->invoke_target_handle( $submission_id, $handle, 'refresh', 'target_refresh', 'is_bool' );
		return $call['ok'] && true === $call['value'];
	}

	public function has_registered_target( string $target_type, string $installed_package_identity ): bool {
		if ( ! $this->protocol_live() || 'active' !== $this->state || ! in_array( $target_type, array( 'plugin', 'theme' ), true ) || '' === $installed_package_identity ) {
			return false;
		}
		try {
			$net = function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1;
			if ( ! is_int( $net ) || 0 >= $net ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves exact target-key derivation.
			$json = json_encode(
				array(
					'network_id'                 => $net,
					'target_type'                => $target_type,
					'installed_package_identity' => $installed_package_identity,
				),
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			return isset( $this->target_handles[ hash( 'sha256', $json ) ] );
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @return array<string,mixed> */
	public function diagnostics(): array {
		$this->protocol_live();
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define revoked_code().)
		$revoked     = null !== $this->selected_runtime_state && method_exists( $this->selected_runtime_state, 'revoked_code' ) ? $this->selected_runtime_state->revoked_code() : null;
		$diagnostics = $this->diagnostics;
		if ( null !== $revoked && ! in_array( $revoked, array_column( $diagnostics, 'code' ), true ) ) {
			$diagnostics[] = array( 'code' => $revoked );
		}
		return array(
			'protocol_version'     => self::PROTOCOL_VERSION,
			'state'                => null !== $revoked && 'active' === $this->state ? 'inactive' : $this->state,
			'activation_attempted' => $this->activation_attempted,
			'candidate_count'      => count( $this->candidates ),
			'submission_count'     => count( $this->submissions ),
			'logical_target_count' => count( $this->target_handles ),
			'diagnostics'          => $diagnostics,
			'failing_copy_slug'    => $this->failing_copy_slug,
			'failing_copy_version' => $this->failing_copy_ver,
		);
	}

	/**
	 * @phpstan-impure
	 * @param array<string,mixed> $environment
	 * @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>}
	 */
	private function run_activation( array $environment ): array {
		$php = self::normalize_runtime_version( $environment['php_version'] ?? null, true );
		$wp  = self::normalize_runtime_version( $environment['wordpress_version'] ?? null, false );
		if ( array_keys( $environment ) !== array( 'php_version', 'runtime_protocol', 'wordpress_version' ) ) {
			return $this->disable( 'runtime_environment_invalid', 'runtime_selection', 'environment_keys_invalid' );
		}
		if ( self::PROTOCOL_VERSION !== $environment['runtime_protocol'] ) {
			return $this->disable( 'runtime_environment_invalid', 'runtime_selection', 'runtime_protocol_mismatch', is_int( $environment['runtime_protocol'] ) ? 'protocol ' . $environment['runtime_protocol'] . ', expected ' . self::PROTOCOL_VERSION : null );
		}
		if ( null === $php || null === $wp ) {
			return $this->disable( 'runtime_environment_invalid', 'runtime_selection', null === $php ? 'php_version_invalid' : 'wp_version_invalid' );
		}
		$selected = $this->select_candidate( $php, $wp, $sel_error );
		if ( null === $selected ) {
			$no_cand = 'no_candidates' === ( $sel_error['reason'] ?? null );
			return $this->disable( 'runtime_selection_inactive', 'runtime_selection', $sel_error['reason'] ?? 'runtime_selection_inactive', $sel_error['detail'] ?? null, $no_cand ? $this->last_rejected_slug : null, $no_cand ? $this->last_rejected_ver : null );
		}
		$this->selected_root = $selected['source_root'];
		$norm_selected_root  = rtrim( str_replace( '\\', '/', $selected['source_root'] ), '/' );
		// Load RequestProtocolValidator and SelectedRuntimeState exclusively from the elected winning copy.
		foreach (
			array(
				RequestProtocolValidator::class => 'src/Runtime/RequestProtocolValidator.php',
				SelectedRuntimeState::class     => 'src/Runtime/SelectedRuntimeState.php',
			) as $runtime_class => $relative
		) {
			$file      = $selected['source_root'] . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
			$real_file = is_file( $file ) ? realpath( $file ) : false;
			if ( ! is_string( $real_file ) || ! str_starts_with( str_replace( '\\', '/', $real_file ), $norm_selected_root . '/' ) ) {
				return $this->disable( 'runtime_load_failed', 'runtime_load', 'candidate_unreadable' );
			}
			if ( ! class_exists( $runtime_class, false ) ) {
				try {
					require_once $real_file;
				} catch ( Throwable $error ) {
					return $this->disable( 'runtime_load_failed', 'runtime_load', self::load_error_reason( $error ) );
				}
			}
			if ( ! class_exists( $runtime_class, false ) ) {
				return $this->disable( 'runtime_load_failed', 'runtime_load', 'candidate_unreadable' );
			}
			$loaded_origin = ( new \ReflectionClass( $runtime_class ) )->getFileName();
			if ( ! is_string( $loaded_origin ) || realpath( $loaded_origin ) !== $real_file ) {
				return $this->disable( 'runtime_load_failed', 'runtime_load', 'candidate_unreadable' );
			}
		}
		if ( ! defined( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) || constant( RequestProtocolValidator::class . '::PROTOCOL_VERSION' ) !== self::PROTOCOL_VERSION ) {
			return $this->disable( 'protocol_conflict_inactive', 'runtime_load', 'runtime_protocol_mismatch' );
		}
		$this->selected_copy_ver = RequestProtocolValidator::screen_copy_version( $selected['package_version'] );
		if ( null === $this->selected_runtime_state ) {
			$this->selected_runtime_state = new SelectedRuntimeState( $this );
		}
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define set_runtime_version().)
		if ( null !== $this->selected_copy_ver && method_exists( $this->selected_runtime_state, 'set_runtime_version' ) ) {
			$this->selected_runtime_state->set_runtime_version( $this->selected_copy_ver );
		}
		$entrypoint = $selected['runtime_file'];
		if ( ! is_file( $entrypoint ) ) {
			return $this->disable( 'runtime_load_failed', 'runtime_load', 'candidate_unreadable' );
		}
		try {
			$ran_wp_release_updater_selected_state = $this->selected_runtime_state;
			$ran_wp_release_updater_selected_root  = $this->selected_root;
			$ran_wp_release_updater_emit_failure   = null === $this->failure_observer
				? null
				: fn ( string $s, string $c, string $r, ?string $d = null, ?string $t = null, ?int $i = null, ?string $sl = null, ?string $v = null ): null => $this->emit_failure( $s, $c, $r, $d, $t, $i, $sl ?? RequestProtocolValidator::copy_slug_from_path( $this->selected_root ), $v ?? $this->selected_copy_ver );
			$handoff = require $entrypoint;
		} catch ( Throwable $error ) {
			return $this->disable( 'runtime_load_failed', 'runtime_load', self::load_error_reason( $error, true ), RequestProtocolValidator::screen_exception_class( $error ) );
		}
		if ( ! is_object( $handoff ) || ! is_callable( array( $handoff, 'boot' ) ) || ! is_callable( array( $handoff, 'register_target' ) ) || ! is_callable( array( $handoff, 'release_source' ) ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_abi_invalid' );
		}
		$this->handoff = $handoff;
		$batch         = array();
		$drained       = array();
		foreach ( $this->submissions as $id => $sub ) {
			$post_code = RequestProtocolValidator::declaration_code( $sub['declaration'] );
			if ( null !== $post_code ) {
				$this->submissions[ $id ]['accepted']      = false;
				$this->submissions[ $id ]['terminal_code'] = $post_code;
				$drained[ $id ]                            = true;
				$this->record_rejected_target( $sub['declaration'], $post_code );
				continue;
			}
			$batch[] = array(
				'submission_id' => $id,
				'declaration'   => $sub['declaration'],
			);
		}
		try {
			$result = $this->call( $handoff, 'boot', $environment, $batch );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			return $this->protocol_live() ? $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_threw', RequestProtocolValidator::screen_exception_class( $error ) ) : $this->result( false, 'protocol_conflict_inactive' );
		}
		if ( ! is_array( $result ) || true !== ( $result['accepted'] ?? null ) || ! is_array( $result['results'] ?? null ) || count( $batch ) !== count( $result['results'] ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_result_invalid' );
		}
		foreach ( $result['results'] as $index => $item ) {
			$id = $batch[ $index ]['submission_id'];
			if ( ! is_array( $item ) || ! $this->apply_composition( $id, $item ) ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			}
			$drained[ $id ] = true;
		}
		while ( null === $this->terminal_code && $this->protocol_live() ) {
			$pending = array_values( array_diff( array_keys( $this->submissions ), array_keys( $drained ) ) );
			if ( array() === $pending ) {
				break;
			}
			foreach ( $pending as $id ) {
				$drained[ $id ] = true;
				$this->register_live_target( $id );
				if ( null !== $this->terminal_code || ! $this->protocol_live() ) {
					break 2;
				}
			}
		}
		if ( null !== $this->terminal_code || ! $this->protocol_live() ) {
			return $this->result( false, $this->terminal_code ?? 'protocol_conflict_inactive' );
		}
		$this->state = 'active';
		return $this->result( true, 'runtime_active' );
	}

	/**
	 * @param array{reason:string,detail:?string,version:?string}|null $error
	 * @return array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}|null
	 */
	private function read_candidate( string $copy_file, ?array &$error ): ?array {
		$version = null;
		$fail    = static function ( string $r, ?string $d = null ) use ( &$error, &$version ): null {
			$error = array(
				'reason'  => $r,
				'detail'  => $d,
				'version' => $version,
			);
			return null;
		};
		if ( 'runtime-copy.json' !== basename( $copy_file ) ) {
			return $fail( 'candidate_filename_invalid' );
		}
		$file = is_file( $copy_file ) ? realpath( $copy_file ) : false;
		$root = false === $file ? false : realpath( dirname( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read trusted local runtime-copy.json metadata before WordPress bootstrap.
		$raw = false === $file || false === $root ? false : file_get_contents( $file );
		if ( false === $raw || false === $root ) {
			return $fail( 'candidate_unreadable' );
		}
		try {
			$facts = json_decode( $raw, true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return $fail( 'manifest_json_invalid' );
		}
		if ( ! is_array( $facts ) || array_keys( $facts ) !== self::COPY_KEYS ) {
			return $fail( 'manifest_keys_invalid' );
		}
		if ( 'runtime.php' !== $facts['runtime_file'] ) {
			return $fail( 'runtime_file_invalid' );
		}
		if ( self::PROTOCOL_VERSION !== $facts['runtime_protocol'] ) {
			return $fail( 'runtime_protocol_mismatch', is_int( $facts['runtime_protocol'] ) ? 'protocol ' . $facts['runtime_protocol'] . ', expected ' . self::PROTOCOL_VERSION : null );
		}
		foreach ( array( 'package_version', 'php_floor', 'wordpress_floor' ) as $field ) {
			if ( ! is_string( $facts[ $field ] ) || ! self::valid_semver( $facts[ $field ] ) ) {
				return $fail( 'manifest_version_invalid', $field );
			}
		}
		$version   = $facts['package_version'];
		$norm_root = rtrim( str_replace( '\\', '/', $root ), '/' );
		$manifest  = $root . DIRECTORY_SEPARATOR . 'json-manifest.php';
		$required  = array_merge(
			array( 'bootstrap.php', 'runtime.php', 'src/Runtime/RequestBroker.php', 'src/Runtime/RequestProtocolValidator.php', 'src/Runtime/SelectedRuntimeState.php' ),
			file_exists( $manifest ) || is_link( $manifest ) ? array( 'json-manifest.php' ) : array()
		);
		$runtime   = $root . DIRECTORY_SEPARATOR . 'runtime.php';
		if ( is_file( $runtime ) && is_readable( $runtime ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local candidate runtime.php classmap before election.
			$runtime_src = file_get_contents( $runtime );
			if ( false === $runtime_src ) {
				return $fail( 'candidate_unreadable' );
			}
			if ( 0 < preg_match_all( "/=>\\s*'(src\\/[A-Za-z0-9_\\/]+\\.php)'/", $runtime_src, $matches ) ) {
				$required = array_merge( $required, $matches[1] );
			}
		}
		foreach ( $required as $rel_file ) {
			$path = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel_file );
			if ( ! is_file( $path ) ) {
				return $fail( is_link( $path ) ? 'candidate_unreadable' : 'candidate_files_missing' );
			}
			$real_path = realpath( $path );
			if ( ! is_string( $real_path ) || ( str_starts_with( $rel_file, 'src/' ) && ! str_starts_with( str_replace( '\\', '/', $real_path ), $norm_root . '/' ) ) || ! is_readable( $real_path ) || 0 >= (int) filesize( $real_path ) ) {
				return $fail( 'candidate_unreadable' );
			}
		}
		return array(
			'package_version' => $facts['package_version'],
			'php_floor'       => $facts['php_floor'],
			'runtime_file'    => $root . DIRECTORY_SEPARATOR . 'runtime.php',
			'source_root'     => $root,
			'wordpress_floor' => $facts['wordpress_floor'],
		);
	}

	/**
	 * @param array{reason:string,detail:?string}|null $error
	 * @return array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}|null
	 */
	private function select_candidate( string $php, string $wp, ?array &$error ): ?array {
		$fail = static function ( string $reason, ?string $detail = null ) use ( &$error ): null {
			$error = array(
				'reason' => $reason,
				'detail' => $detail,
			);
			return null;
		};
		if ( array() === $this->candidates ) {
			return $fail( 'no_candidates' );
		}
		$compatible = array_values( array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['php_floor'], $php ) <= 0 && self::cmp( $c['wordpress_floor'], $wp ) <= 0 ) );
		if ( array() === $compatible ) {
			if ( array() === array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['php_floor'], $php ) <= 0 ) ) {
				return $fail( 'php_floor_unmet', 'php ' . $php . ', required ' . self::min_floor( $this->candidates, 'php_floor' ) );
			}
			if ( array() === array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['wordpress_floor'], $wp ) <= 0 ) ) {
				return $fail( 'wp_floor_unmet', 'wp ' . $wp . ', required ' . self::min_floor( $this->candidates, 'wordpress_floor' ) );
			}
			return $fail( 'environment_floors_unmet' );
		}
		usort( $compatible, static fn ( array $l, array $r ): int => self::cmp( $r['package_version'], $l['package_version'] ) ?: strcmp( $l['source_root'], $r['source_root'] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Tie-break identical semver versions by canonical source root.
		return $compatible[0];
	}

	/** @return array{accepted:bool,submission_id:int,code:string} */
	private function register_live_target( int $id ): array {
		if ( ! is_object( $this->handoff ) ) {
			$this->submissions[ $id ]['accepted'] = false;
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			return $this->target_result( false, $id, 'runtime_handoff_invalid' );
		}
		try {
			$item = $this->call(
				$this->handoff,
				'register_target',
				array(
					'submission_id' => $id,
					'declaration'   => $this->submissions[ $id ]['declaration'],
				)
			);
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			if ( $this->broker_inactive() ) {
				$this->submissions[ $id ]['accepted'] = false;
				return $this->target_result( false, $id, $this->terminal_code ?? 'protocol_conflict_inactive' );
			}
			$this->contain_target_failure( $id, 'target_registration', 'target_registration_threw', $error, false );
			return $this->target_result( false, $id, 'runtime_handoff_invalid' );
		}
		if ( ! is_array( $item ) || ! $this->apply_composition( $id, $item ) ) {
			$this->submissions[ $id ]['accepted'] = false;
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			return $this->target_result( false, $id, 'runtime_handoff_invalid' );
		}
		$fault_code = $this->submissions[ $id ]['fault_code'] ?? null;
		if ( null !== $fault_code ) {
			return $this->target_result( false, $id, $fault_code );
		}
		$code = (string) $item['code'];
		return $this->target_result( in_array( $code, self::ACCEPTED_CODES, true ), $id, $code );
	}

	/** @param array<string,mixed> $result */
	private function apply_composition( int $expected_id, array $result ): bool {
		if ( ( $result['submission_id'] ?? null ) !== $expected_id || ! isset( $this->submissions[ $expected_id ] ) || ! is_bool( $result['accepted'] ?? null ) || ! is_string( $result['code'] ?? null ) ) {
			return false;
		}
		if ( ! in_array( $result['code'], self::ACCEPTED_CODES, true ) ) {
			$this->submissions[ $expected_id ]['terminal_code'] = $result['code'];
			$this->submissions[ $expected_id ]['accepted']      = false;
			return true;
		}
		$key    = $result['target_key'] ?? null;
		$handle = $result['target_handle'] ?? null;
		if ( true !== $result['accepted'] || ! is_string( $key ) || ! is_object( $handle ) ) {
			return false;
		}
		$fault_code   = null;
		$fault_reason = null;
		if ( 'target_duplicate' === $result['code'] ) {
			foreach ( $this->submissions as $existing ) {
				if ( ( $existing['key'] ?? null ) === $key && isset( $existing['fault_code'] ) ) {
					$fault_code   = $existing['fault_code'];
					$fault_reason = $existing['fault_reason'] ?? $existing['fault_code'];
					break;
				}
			}
		} else {
			$this->target_handles[ $key ] = $handle;
		}
		$this->submissions[ $expected_id ]['accepted'] = true;
		$this->submissions[ $expected_id ]['handle']   = $handle;
		$this->submissions[ $expected_id ]['key']      = $key;
		if ( null !== $fault_code && null !== $fault_reason ) {
			$this->submissions[ $expected_id ]['fault_code']   = $fault_code;
			$this->submissions[ $expected_id ]['fault_reason'] = $fault_reason;
		}
		return true;
	}

	/** @return array<string,mixed> */
	private function project_status( int $submission_id ): array {
		$item = $this->submissions[ $submission_id ];
		if ( isset( $item['fault_code'] ) || isset( $item['terminal_code'] ) || null !== $this->terminal_code ) {
			$last   = $this->last_native_status( $item );
			$native = is_array( $last['native'] ?? null ) ? $last['native'] : null;
			if ( is_array( $native ) ) {
				$native['offered_release_identity'] = null;
				$native['offered_version']          = null;
				$native['last_native_outcome']      = null;
			}
			$accepted = isset( $item['terminal_code'] )
				? false
				: ( isset( $item['fault_code'] )
					? true === ( $item['accepted'] ?? false )
					: false !== ( $item['accepted'] ?? true ) );
			$code     = 'protocol_conflict_inactive' === $this->terminal_code
				? 'protocol_conflict_inactive'
				: ( $item['fault_code'] ?? $item['terminal_code'] ?? $this->terminal_code ?? 'runtime_handoff_invalid' );
			return array(
				'state'                => 'inactive',
				'declaration_accepted' => $accepted,
				'hooks_registered'     => true === ( $last['hooks_registered'] ?? null ),
				'code'                 => $code,
				'native'               => $native,
			);
		}
		if ( ! isset( $item['handle'] ) || ! is_object( $item['handle'] ) ) {
			return $this->status( 'queued', true, 'target_queued' );
		}
		$call = $this->invoke_target_handle(
			$submission_id,
			$item['handle'],
			'status',
			'target_status',
			static fn ( mixed $v ): bool => is_array( $v ) && is_string( $v['state'] ?? null ) && is_string( $v['code'] ?? null ) && is_bool( $v['declaration_accepted'] ?? null ) && is_bool( $v['hooks_registered'] ?? null )
		);
		if ( ! $call['ok'] || ! is_array( $call['value'] ) ) {
			return $this->project_status( $submission_id );
		}
		$this->submissions[ $submission_id ]['last_status'] = $call['value'];
		return $call['value'];
	}

	/**
	 * Invokes one target-handle method with observer-error propagation and per-target fault containment.
	 *
	 * @param callable(mixed):bool $valid
	 * @return array{ok:bool,value:mixed}
	 */
	private function invoke_target_handle( int $submission_id, object $handle, string $method, string $stage, callable $valid ): array {
		$failed = array(
			'ok'    => false,
			'value' => null,
		);
		try {
			$value = $this->call( $handle, $method );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			if ( $this->protocol_live() ) {
				$this->contain_target_failure( $submission_id, $stage, $stage . '_threw', $error );
			}
			return $failed;
		}
		if ( $this->broker_inactive() ) {
			return $failed;
		}
		if ( ! $valid( $value ) ) {
			$this->contain_target_failure( $submission_id, $stage, $stage . '_invalid' );
			return $failed;
		}
		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>
	 */
	private function last_native_status( array $item ): array {
		if ( isset( $item['last_status'] ) && is_array( $item['last_status'] ) ) {
			return $item['last_status'];
		}
		if ( isset( $item['fault_code'] ) || ! isset( $item['handle'] ) || ! is_object( $item['handle'] ) ) {
			return array();
		}
		try {
			$live = $this->call( $item['handle'], 'status' );
			return is_array( $live ) ? $live : array();
		} catch ( Throwable ) {
			return array();
		}
	}

	/** @return array{state:string,diagnostics:list<array{code:string}>} */
	private function inactive_diagnostics( int $submission_id ): array {
		$status  = $this->project_status( $submission_id );
		$item    = $this->submissions[ $submission_id ] ?? array();
		$entries = array( array( 'code' => (string) $status['code'] ) );
		if ( 'protocol_conflict_inactive' !== $this->terminal_code && isset( $item['fault_reason'] ) && $item['fault_reason'] !== $status['code'] ) {
			$entries[] = array( 'code' => $item['fault_reason'] );
		}
		return array(
			'state'       => (string) $status['state'],
			'diagnostics' => $entries,
		);
	}

	private function contain_target_failure( int $submission_id, string $stage, string $reason, ?Throwable $error = null, ?bool $accepted = null ): void {
		if ( $this->broker_inactive() || ! isset( $this->submissions[ $submission_id ] ) ) {
			return;
		}
		$key = $this->submissions[ $submission_id ]['key'] ?? null;
		foreach ( $this->submissions as $id => $entry ) {
			if ( $id === $submission_id || ( is_string( $key ) && ( $entry['key'] ?? null ) === $key ) ) {
				$entry['fault_code']   = 'runtime_handoff_invalid';
				$entry['fault_reason'] = $reason;
				if ( null !== $accepted && $id === $submission_id ) {
					$entry['accepted'] = $accepted;
				}
				$this->submissions[ $id ] = $entry;
			}
		}
		$declaration = $this->submissions[ $submission_id ]['declaration'];
		$target_type = self::target_type( $declaration );
		$detail      = null !== $error ? RequestProtocolValidator::screen_exception_class( $error ) : null;
		if ( is_string( $key ) && null !== $this->selected_runtime_state && ! $this->selected_runtime_state->contain_target( $key ) ) {
			$this->disable( 'runtime_handoff_invalid', $stage, $reason, $detail );
			return;
		}
		$this->emit_failure( $stage, 'runtime_handoff_invalid', $reason, $detail, $target_type, $submission_id, RequestProtocolValidator::copy_slug_from_path( $this->selected_root ), $this->selected_copy_ver );
	}

	private function is_terminal(): bool {
		return 'inactive' === $this->state || 'conflict' === $this->state;
	}

	/** @phpstan-impure */
	private function broker_inactive(): bool {
		return ! $this->protocol_live() || null !== $this->terminal_code || $this->is_terminal();
	}

	/** @phpstan-impure */
	private function protocol_live(): bool {
		if ( 'conflict' === $this->state ) {
			return false;
		}
		if ( 'inactive' === $this->state ) {
			return true;
		}
		$conflict = $this->bound_global && ( $GLOBALS[ self::global_key() ] ?? null ) !== $this;
		if ( $conflict && 'protocol_conflict_inactive' !== $this->terminal_code ) {
			$this->disable( 'protocol_conflict_inactive', 'runtime_handoff', 'broker_replaced', null, null, null, false );
		}
		return ! $conflict;
	}

	/** @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>} */
	private function disable( string $code, string $stage = 'runtime_handoff', ?string $reason = null, ?string $detail = null, ?string $copy_slug = null, ?string $copy_version = null, bool $attribute_selected = true ): array {
		$this->diagnose( $code );
		$this->terminal_code     = $code;
		$this->state             = 'protocol_conflict_inactive' === $code ? 'conflict' : 'inactive';
		$v_loaded                = class_exists( RequestProtocolValidator::class, false );
		$raw_slug                = $copy_slug ?? ( $attribute_selected ? $this->resolve_copy_slug( $this->selected_root ) : null );
		$raw_ver                 = $copy_version ?? ( $attribute_selected ? $this->selected_copy_ver : null );
		$this->failing_copy_slug = $v_loaded ? RequestProtocolValidator::screen_copy_slug( $raw_slug ) : $raw_slug;
		$this->failing_copy_ver  = $v_loaded
			? RequestProtocolValidator::screen_copy_version( $raw_ver )
			: ( is_string( $raw_ver ) && 64 >= strlen( $raw_ver ) && self::valid_semver( $raw_ver ) && 1 !== preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey|gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|AKIA|ASIA|eyJ/i', $raw_ver ) ? $raw_ver : null );
		$this->emit_failure( $stage, $code, $reason ?? $code, $detail, null, null, $this->failing_copy_slug, $this->failing_copy_ver ?? $raw_ver );
		return $this->result( false, $code );
	}

	private function emit_failure( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ): null {
		if ( null !== $this->failure_observer ) {
			$v_loaded = class_exists( RequestProtocolValidator::class, false );
			try {
				( $this->failure_observer )(
					$stage,
					$code,
					$reason,
					$v_loaded ? RequestProtocolValidator::screen_runtime_detail( $detail ) : $detail,
					$target_type,
					$submission_id,
					$v_loaded ? RequestProtocolValidator::screen_copy_slug( $copy_slug ) : $copy_slug,
					$v_loaded ? RequestProtocolValidator::screen_copy_version( $copy_version ) : $copy_version
				);
			} catch ( Throwable $error ) {
				if ( $v_loaded ) {
					RequestProtocolValidator::mark_observer_error( $error );
				}
				throw $error;
			}
		}
		return null;
	}

	private function resolve_copy_slug( ?string $dir ): ?string {
		if ( class_exists( RequestProtocolValidator::class, false ) ) {
			return RequestProtocolValidator::copy_slug_from_path( $dir );
		}
		return null !== $this->copy_slug_resolver && null !== $dir ? ( $this->copy_slug_resolver )( $dir ) : null;
	}

	private static function normalize_runtime_version( mixed $value, bool $is_php ): ?string {
		$pattern = $is_php
			? '/\A((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))(?:\.((?:0|[1-9][0-9]*)))?(?:[-~]?(dev|alpha|beta|rc)(?:\.?((?:0|[1-9][0-9]*)))?)?(?:(?!-(?:dev|alpha|beta|rc)(?=[0-9.+_~-]|\z))[-+][A-Za-z0-9]+(?:[.+_~-][A-Za-z0-9]+)*)?\z/i'
			: '/\A((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))(?:\.((?:0|[1-9][0-9]*)))?(?:-(?:(alpha|beta|rc)(?:\.?((?:0|[1-9][0-9]*)))?(?:-[1-9][0-9]*)?(?:-src)?|(src)))?\z/i';
		if ( ! is_string( $value ) || 100 < strlen( $value ) || 1 !== preg_match( $pattern, $value, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		$stage = $is_php ? $m[3] : ( $m[3] ?? $m[5] ?? null );
		$core  = $m[1] . '.' . ( $m[2] ?? '0' ) . ( null !== $stage ? '-' . strtolower( $stage ) . ( 'src' === strtolower( $stage ) ? '' : '.' . ( $m[4] ?? '0' ) ) : '' );
		return 100 >= strlen( $core ) ? $core : null;
	}

	private function call( object $target, string $method, mixed ...$args ): mixed {
		return $target->{$method}( ...$args );
	}

	private static function valid_semver( string $value ): bool {
		return 1 === preg_match( '/\Av?(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $value );
	}

	private static function cmp( string $left, string $right ): int {
		$cmp_num = static fn ( string $a, string $b ): int => strlen( $a ) <=> strlen( $b ) ?: strcmp( $a, $b ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Exact unsigned decimal comparison without PHP_INT_MAX overflow.
		$l       = explode( '-', explode( '+', ltrim( $left, 'v' ), 2 )[0], 2 );
		$r       = explode( '-', explode( '+', ltrim( $right, 'v' ), 2 )[0], 2 );
		$lc      = explode( '.', $l[0] );
		$rc      = explode( '.', $r[0] );
		for ( $i = 0; $i < 3; $i++ ) {
			$c = $cmp_num( $lc[ $i ] ?? '0', $rc[ $i ] ?? '0' );
			if ( 0 !== $c ) {
				return $c;
			}
		}
		if ( ! isset( $l[1] ) || ! isset( $r[1] ) ) {
			return isset( $r[1] ) <=> isset( $l[1] );
		}
		$lp = explode( '.', $l[1] );
		$rp = explode( '.', $r[1] );
		for ( $i = 0, $n = min( count( $lp ), count( $rp ) ); $i < $n; $i++ ) {
			if ( $lp[ $i ] !== $rp[ $i ] ) {
				$an = 1 === preg_match( '/\A[0-9]+\z/D', $lp[ $i ] );
				$bn = 1 === preg_match( '/\A[0-9]+\z/D', $rp[ $i ] );
				return $an && $bn ? $cmp_num( $lp[ $i ], $rp[ $i ] ) : ( $an ? -1 : ( $bn ? 1 : strcmp( $lp[ $i ], $rp[ $i ] ) ) );
			}
		}
		return count( $lp ) <=> count( $rp );
	}

	/** @param array<string,mixed> $declaration */
	private function record_rejected_target( array $declaration, string $code ): void {
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define record_rejected_target().)
		if ( null === $this->selected_runtime_state || ! method_exists( $this->selected_runtime_state, 'record_rejected_target' ) ) {
			return;
		}
		$raw_file = is_string( $declaration['installed_file'] ?? null ) ? $declaration['installed_file'] : null;
		$this->selected_runtime_state->record_rejected_target(
			self::target_type( $declaration ),
			null !== $raw_file ? RequestProtocolValidator::copy_slug_from_path( dirname( $raw_file ) ) : null,
			$code
		);
	}

	private static function load_error_reason( Throwable $error, bool $check_code_102 = false ): string {
		return match ( true ) {
			$check_code_102 && $error instanceof \RuntimeException && 102 === $error->getCode() => 'candidate_unreadable',
			$error instanceof \ParseError => 'runtime_parse_error',
			$error instanceof \Error => 'runtime_fatal_error',
			default => 'runtime_load_threw',
		};
	}

	/** @param array<string,mixed> $declaration */
	private static function target_type( array $declaration ): ?string {
		return in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
	}

	/** @return array{accepted:bool,submission_id:int,code:string} */
	private function target_result( bool $accepted, int $submission_id, string $code ): array {
		return array(
			'accepted'      => $accepted,
			'submission_id' => $submission_id,
			'code'          => $code,
		);
	}

	/** @return array{accepted:false,code:string,source_handle:null} */
	private function release_error( string $code ): array {
		return array(
			'accepted'      => false,
			'code'          => $code,
			'source_handle' => null,
		);
	}

	/**
	 * @param non-empty-list<array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}> $candidates
	 * @param 'php_floor'|'wordpress_floor' $key
	 */
	private static function min_floor( array $candidates, string $key ): string {
		$lowest = $candidates[0][ $key ];
		foreach ( $candidates as $c ) {
			if ( 0 > self::cmp( $c[ $key ], $lowest ) ) {
				$lowest = $c[ $key ];
			}
		}
		return $lowest;
	}

	/** @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>} */
	private function result( bool $loaded, string $code ): array {
		return array(
			'loaded'      => $loaded,
			'state'       => $this->state,
			'code'        => $code,
			'diagnostics' => $this->diagnostics,
		);
	}

	/** @return array<string,mixed> */
	private function status( string $state, bool $accepted, string $code ): array {
		return array(
			'state'                => $state,
			'declaration_accepted' => $accepted,
			'hooks_registered'     => false,
			'code'                 => $code,
			'native'               => null,
		);
	}

	private function diagnose( string $code, bool $once = false ): void {
		if ( $once && in_array( $code, array_column( $this->diagnostics, 'code' ), true ) ) {
			return;
		}
		if ( self::MAX_DIAGNOSTICS === count( $this->diagnostics ) ) {
			array_shift( $this->diagnostics );
		}
		$this->diagnostics[] = array( 'code' => $code );
	}
}
