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
	private array $submissions         = array();
	private ?object $handoff           = null;
	private ?string $selected_root     = null;
	private ?string $selected_copy_ver = null;
	private ?string $failing_copy_slug = null;
	private ?string $failing_copy_ver  = null;
	/** @var array<string, object> */
	private array $target_handles = array();
	/** @var list<array{target_type:?string,raw_dir:?string,code:string}> */
	private array $pending_rejected_targets = array();
	private ?string $terminal_code          = null;
	/** @var (\Closure(string,string,string,?string,?string,?int,?string,?string):void)|null */
	private ?\Closure $failure_observer = null;
	private bool $bound_global;

	public function __construct(
		private bool $activation_boundary_missed = false,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		?callable $failure_observer = null,
		bool $bind_global = false
	) {
		$this->failure_observer = null === $failure_observer ? null : \Closure::fromCallable( $failure_observer );
		$this->bound_global     = $bind_global || null !== $selected_runtime_state;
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
		if ( ! $this->protocol_live() || 'inactive' === $this->state || 'conflict' === $this->state ) {
			return false;
		}
		$root = realpath( dirname( $copy_file ) );
		if ( 'runtime-copy.json' === basename( $copy_file ) && is_string( $root ) && isset( $this->candidate_roots[ $root ] ) ) {
			return true;
		}
		if ( 'collecting' !== $this->state ) {
			$this->diagnose( 'late_candidate_rejected', true );
			$this->emit_failure( 'candidate_registration', 'late_candidate_rejected', 'late_candidate_rejected', null, null, null, self::copy_slug( dirname( $copy_file ) ) );
			return false;
		}
		$error     = null;
		$candidate = $this->read_candidate( $copy_file, $error );
		if ( null === $candidate ) {
			$this->diagnose( 'runtime_candidate_invalid' );
			$this->emit_failure( 'candidate_registration', 'runtime_candidate_invalid', $error['reason'] ?? 'runtime_candidate_invalid', $error['detail'] ?? null, null, null, self::copy_slug( dirname( $copy_file ) ) );
			return false;
		}
		if ( isset( $this->candidate_roots[ $candidate['source_root'] ] ) ) {
			return true;
		}
		$this->candidate_roots[ $candidate['source_root'] ] = true;
		$this->candidates[]                                 = $candidate;
		if ( $this->activation_boundary_missed ) {
			$this->activation_attempted = true;
			$this->disable( 'activation_boundary_missed', 'candidate_registration', 'activation_boundary_missed', null, self::copy_slug( $candidate['source_root'] ), self::screen_version( $candidate['package_version'] ) );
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
		if ( 'inactive' === $this->state || 'conflict' === $this->state ) {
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
				$this->failing_copy_slug ??= null !== $this->selected_root ? self::copy_slug( $this->selected_root ) : null;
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
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => 'protocol_conflict_inactive',
			);
		}
		if ( 'inactive' === $this->state || 'conflict' === $this->state ) {
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => $this->terminal_code ?? 'runtime_selection_inactive',
			);
		}
		$code = 'collecting' === $this->state && ! class_exists( RequestProtocolValidator::class, false )
			? self::pre_election_declaration_code( $declaration )
			: RequestProtocolValidator::declaration_code( $declaration );
		if ( null !== $code ) {
			$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
			$raw_file    = is_string( $declaration['installed_file'] ?? null ) ? $declaration['installed_file'] : null;
			// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define record_rejected_target().)
			if ( null !== $this->selected_runtime_state && method_exists( $this->selected_runtime_state, 'record_rejected_target' ) ) {
				$this->selected_runtime_state->record_rejected_target(
					$target_type,
					null !== $raw_file ? self::copy_slug( dirname( $raw_file ) ) : null,
					$code
				);
			} elseif ( 32 > count( $this->pending_rejected_targets ) ) {
				$this->pending_rejected_targets[] = array(
					'target_type' => $target_type,
					'raw_dir'     => null !== $raw_file ? dirname( $raw_file ) : null,
					'code'        => $code,
				);
			}
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => $code,
			);
		}
		$id                       = $this->next_submission_id++;
		$this->submissions[ $id ] = array( 'declaration' => $declaration );
		return 'active' === $this->state && is_object( $this->handoff )
			? $this->register_live_target( $id )
			: array(
				'accepted'      => true,
				'submission_id' => $id,
				'code'          => 'target_queued',
			);
	}

	/**
	 * @param array<string,mixed> $declaration
	 * @return array{accepted:bool,code:string,source_handle:object|null}
	 */
	public function release_source( array $declaration ): array {
		$this->protocol_live();
		$type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
		if ( 'inactive' === $this->state || 'conflict' === $this->state ) {
			$this->emit_failure( 'release_source', 'runtime_unavailable', $this->terminal_code ?? 'runtime_unavailable', null, $type );
			return array(
				'accepted'      => false,
				'code'          => 'runtime_unavailable',
				'source_handle' => null,
			);
		}
		$field = 'collecting' === $this->state && ! class_exists( RequestProtocolValidator::class, false )
			? self::pre_election_release_field( $declaration )
			: RequestProtocolValidator::release_declaration_field( $declaration );
		if ( null !== $field ) {
			$this->emit_failure( 'release_source', 'invalid_configuration', 'release_declaration_invalid', $field, $type );
			return array(
				'accepted'      => false,
				'code'          => 'invalid_configuration',
				'source_handle' => null,
			);
		}
		if ( 'active' !== $this->state || ! is_object( $this->handoff ) ) {
			$this->emit_failure( 'release_source', 'runtime_not_ready', 'runtime_not_ready', null, $type );
			return array(
				'accepted'      => false,
				'code'          => 'runtime_not_ready',
				'source_handle' => null,
			);
		}
		$res = $this->call( $this->handoff, 'release_source', $declaration );
		return is_array( $res ) && is_bool( $res['accepted'] ?? null ) && is_string( $res['code'] ?? null )
			? array(
				'accepted'      => $res['accepted'],
				'code'          => $res['code'],
				'source_handle' => is_object( $res['source_handle'] ?? null ) ? $res['source_handle'] : null,
			)
			: array(
				'accepted'      => false,
				'code'          => 'runtime_unavailable',
				'source_handle' => null,
			);
	}

	/** @return array<string,mixed> */
	public function target_status( int $submission_id ): array {
		$this->protocol_live();
		if ( ! isset( $this->submissions[ $submission_id ] ) ) {
			return $this->status( 'inactive', false, 'declaration_invalid' );
		}
		return $this->project_status( $submission_id );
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
		$item   = $this->submissions[ $submission_id ];
		if ( ! isset( $item['handle'] ) || ! is_object( $item['handle'] ) || 'inactive' === $status['state'] ) {
			return $this->inactive_diagnostics( $submission_id );
		}
		try {
			$live = $this->call( $item['handle'], 'diagnostics' );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			if ( $this->protocol_live() ) {
				$this->contain_target_failure( $submission_id, 'target_diagnostics', 'target_diagnostics_threw', $error );
			}
			return $this->inactive_diagnostics( $submission_id );
		}
		if ( $this->broker_inactive() ) {
			return $this->inactive_diagnostics( $submission_id );
		}
		if ( ! is_array( $live ) || ! is_string( $live['state'] ?? null ) || ! is_array( $live['diagnostics'] ?? null ) ) {
			$this->contain_target_failure( $submission_id, 'target_diagnostics', 'target_diagnostics_invalid' );
			return $this->inactive_diagnostics( $submission_id );
		}
		return $live;
	}

	public function refresh_target( int $submission_id ): bool {
		if ( ! $this->protocol_live() || ! isset( $this->submissions[ $submission_id ] ) || 'active' !== $this->project_status( $submission_id )['state'] ) {
			return false;
		}
		$handle = $this->submissions[ $submission_id ]['handle'] ?? null;
		if ( ! is_object( $handle ) ) {
			return false;
		}
		try {
			$refreshed = $this->call( $handle, 'refresh' );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			if ( $this->protocol_live() ) {
				$this->contain_target_failure( $submission_id, 'target_refresh', 'target_refresh_threw', $error );
			}
			return false;
		}
		if ( $this->broker_inactive() ) {
			return false;
		}
		if ( ! is_bool( $refreshed ) ) {
			$this->contain_target_failure( $submission_id, 'target_refresh', 'target_refresh_invalid' );
			return false;
		}
		return $refreshed;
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
		return array(
			'protocol_version'     => self::PROTOCOL_VERSION,
			'state'                => $this->state,
			'activation_attempted' => $this->activation_attempted,
			'candidate_count'      => count( $this->candidates ),
			'submission_count'     => count( $this->submissions ),
			'logical_target_count' => count( $this->target_handles ),
			'diagnostics'          => $this->diagnostics,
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
		$php = is_string( $environment['php_version'] ?? null ) ? self::normalize_php_version( $environment['php_version'] ) : null;
		$wp  = is_string( $environment['wordpress_version'] ?? null ) ? self::normalize_wp_version( $environment['wordpress_version'] ) : null;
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
			return $this->disable( 'runtime_selection_inactive', 'runtime_selection', $sel_error['reason'] ?? 'runtime_selection_inactive', $sel_error['detail'] ?? null );
		}
		$this->selected_root     = $selected['source_root'];
		$this->selected_copy_ver = self::screen_version( $selected['package_version'] );
		// Load RequestProtocolValidator and SelectedRuntimeState exclusively from the elected winning copy.
		foreach (
			array(
				RequestProtocolValidator::class => 'src/Runtime/RequestProtocolValidator.php',
				SelectedRuntimeState::class     => 'src/Runtime/SelectedRuntimeState.php',
			) as $runtime_class => $relative
		) {
			$file     = $selected['source_root'] . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
			$resolved = realpath( $file );
			if ( is_link( $file ) || ( is_string( $resolved ) && ! hash_equals( $file, $resolved ) ) ) {
				return $this->disable( 'runtime_load_failed', 'runtime_load', 'symlink_in_runtime' );
			}
			if ( ! is_file( $file ) || ! is_string( $resolved ) ) {
				return $this->disable( 'runtime_load_failed', 'runtime_load', 'candidate_unreadable' );
			}
			if ( ! class_exists( $runtime_class, false ) ) {
				try {
					require_once $resolved;
				} catch ( Throwable $error ) {
					$reason = $error instanceof \ParseError ? 'runtime_parse_error' : ( $error instanceof \Error ? 'runtime_fatal_error' : 'runtime_load_threw' );
					return $this->disable( 'runtime_load_failed', 'runtime_load', $reason, self::screen_exception( $error ) );
				}
			}
			if ( ! class_exists( $runtime_class, false ) ) {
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
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define record_rejected_target().)
		if ( method_exists( $this->selected_runtime_state, 'record_rejected_target' ) ) {
			foreach ( $this->pending_rejected_targets as $rejected ) {
				$this->selected_runtime_state->record_rejected_target(
					$rejected['target_type'],
					null !== $rejected['raw_dir'] ? RequestProtocolValidator::copy_slug_from_path( $rejected['raw_dir'] ) : null,
					$rejected['code']
				);
			}
		}
		$this->pending_rejected_targets = array();
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define set_runtime_version().)
		if ( null !== $this->selected_copy_ver && method_exists( $this->selected_runtime_state, 'set_runtime_version' ) ) {
			$this->selected_runtime_state->set_runtime_version( $this->selected_copy_ver );
		}
		$entrypoint = $selected['runtime_file'];
		if ( is_link( $entrypoint ) || ! is_file( $entrypoint ) ) {
			return $this->disable( 'runtime_load_failed', 'runtime_load', is_link( $entrypoint ) ? 'symlink_in_runtime' : 'candidate_unreadable' );
		}
		try {
			$ran_wp_release_updater_selected_state = $this->selected_runtime_state;
			$ran_wp_release_updater_emit_failure   = null === $this->failure_observer
				? null
				: fn ( string $s, string $c, string $r, ?string $d = null, ?string $t = null, ?int $i = null, ?string $sl = null, ?string $v = null ): null => $this->emit_failure( $s, $c, $r, $d, $t, $i, $sl ?? RequestProtocolValidator::copy_slug_from_path( $this->selected_root ), $v ?? $this->selected_copy_ver );
			$handoff = require $entrypoint;
		} catch ( Throwable $error ) {
			if ( $error instanceof \RuntimeException && 101 === $error->getCode() ) {
				$reason = 'symlink_in_runtime';
			} elseif ( $error instanceof \RuntimeException && 102 === $error->getCode() ) {
				$reason = 'candidate_unreadable';
			} else {
				$reason = $error instanceof \ParseError ? 'runtime_parse_error' : ( $error instanceof \Error ? 'runtime_fatal_error' : 'runtime_load_threw' );
			}
			return $this->disable( 'runtime_load_failed', 'runtime_load', $reason, RequestProtocolValidator::screen_exception_class( $error ) );
		}
		if ( ! is_object( $handoff ) || ! is_callable( array( $handoff, 'boot' ) ) || ! is_callable( array( $handoff, 'register_target' ) ) || ! is_callable( array( $handoff, 'release_source' ) ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_abi_invalid' );
		}
		$this->handoff = $handoff;
		$batch         = array();
		foreach ( $this->submissions as $id => $sub ) {
			$post_code = RequestProtocolValidator::declaration_code( $sub['declaration'] );
			if ( null !== $post_code ) {
				$this->submissions[ $id ]['accepted']      = false;
				$this->submissions[ $id ]['terminal_code'] = $post_code;
				// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define record_rejected_target().)
				if ( method_exists( $this->selected_runtime_state, 'record_rejected_target' ) ) {
					$raw_file = is_string( $sub['declaration']['installed_file'] ?? null ) ? $sub['declaration']['installed_file'] : null;
					$this->selected_runtime_state->record_rejected_target(
						in_array( $sub['declaration']['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $sub['declaration']['target_type'] : null,
						null !== $raw_file ? RequestProtocolValidator::copy_slug_from_path( dirname( $raw_file ) ) : null,
						$post_code
					);
				}
				continue;
			}
			$batch[] = array(
				'submission_id' => $id,
				'declaration'   => $sub['declaration'],
			);
		}
		try {
			$result = $this->call( $this->handoff, 'boot', $environment, $batch );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			return $this->protocol_live() ? $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_threw', RequestProtocolValidator::screen_exception_class( $error ) ) : $this->result( false, 'protocol_conflict_inactive' );
		}
		if ( ! is_array( $result ) || true !== ( $result['accepted'] ?? null ) || ! is_array( $result['results'] ?? null ) || count( $batch ) !== count( $result['results'] ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_result_invalid' );
		}
		$drained = array();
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
	 * @param array{reason:string,detail:?string}|null $error
	 * @return array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}|null
	 */
	private function read_candidate( string $copy_file, ?array &$error ): ?array {
		$fail = static function ( string $r, ?string $d = null ) use ( &$error ): null {
			$error = array(
				'reason' => $r,
				'detail' => $d,
			);
			return null;
		};
		if ( 'runtime-copy.json' !== basename( $copy_file ) ) {
			return $fail( 'candidate_filename_invalid' );
		}
		if ( is_link( $copy_file ) ) {
			return $fail( 'symlink_in_runtime' );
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
		foreach ( array( 'src', 'src' . DIRECTORY_SEPARATOR . 'Runtime' ) as $rel_dir ) {
			$dir = $root . DIRECTORY_SEPARATOR . $rel_dir;
			if ( is_link( $dir ) ) {
				return $fail( 'symlink_in_runtime' );
			}
			if ( ! is_dir( $dir ) ) {
				return $fail( 'candidate_files_missing' );
			}
			if ( realpath( $dir ) !== $dir ) {
				return $fail( 'symlink_in_runtime' );
			}
		}
		$required_files = array(
			'bootstrap.php',
			'runtime.php',
			'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestBroker.php',
			'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestProtocolValidator.php',
			'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'SelectedRuntimeState.php',
		);
		$manifest_path  = $root . DIRECTORY_SEPARATOR . 'json-manifest.php';
		if ( file_exists( $manifest_path ) || is_link( $manifest_path ) ) {
			$required_files[] = 'json-manifest.php';
		}
		$real_runtime = null;
		foreach ( $required_files as $rel_file ) {
			$candidate_file = $root . DIRECTORY_SEPARATOR . $rel_file;
			$resolved_file  = realpath( $candidate_file );
			if ( is_link( $candidate_file ) || ( false !== $resolved_file && $resolved_file !== $candidate_file ) ) {
				return $fail( 'symlink_in_runtime' );
			}
			if ( ! is_file( $candidate_file ) || false === $resolved_file ) {
				return $fail( 'candidate_files_missing' );
			}
			if ( 'runtime.php' === $rel_file ) {
				$real_runtime = $resolved_file;
			}
		}
		return array(
			'package_version' => $facts['package_version'],
			'php_floor'       => $facts['php_floor'],
			'runtime_file'    => $real_runtime,
			'source_root'     => $root,
			'wordpress_floor' => $facts['wordpress_floor'],
		);
	}

	/**
	 * @param array{reason:string,detail:?string}|null $error
	 * @return array{package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}|null
	 */
	private function select_candidate( string $php, string $wp, ?array &$error ): ?array {
		if ( array() === $this->candidates ) {
			$error = array(
				'reason' => 'no_candidates',
				'detail' => null,
			);
			return null;
		}
		$compatible = array_values( array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['php_floor'], $php ) <= 0 && self::cmp( $c['wordpress_floor'], $wp ) <= 0 ) );
		if ( array() === $compatible ) {
			$php_ok = array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['php_floor'], $php ) <= 0 );
			$wp_ok  = array_filter( $this->candidates, static fn ( array $c ): bool => self::cmp( $c['wordpress_floor'], $wp ) <= 0 );
			$error  = array() === $php_ok
				? array(
					'reason' => 'php_floor_unmet',
					'detail' => 'php ' . $php . ', required ' . self::min_floor( $this->candidates, 'php_floor' ),
				)
				: ( array() === $wp_ok
					? array(
						'reason' => 'wp_floor_unmet',
						'detail' => 'wp ' . $wp . ', required ' . self::min_floor( $this->candidates, 'wordpress_floor' ),
					)
					: array(
						'reason' => 'environment_floors_unmet',
						'detail' => null,
					) );
			return null;
		}
		usort( $compatible, static fn ( array $l, array $r ): int => self::cmp( $r['package_version'], $l['package_version'] ) ?: strcmp( $l['source_root'], $r['source_root'] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- Tie-break identical semver versions by canonical source root.
		return $compatible[0];
	}

	/** @return array{accepted:bool,submission_id:int,code:string} */
	private function register_live_target( int $id ): array {
		if ( ! is_object( $this->handoff ) ) {
			$this->submissions[ $id ]['accepted'] = false;
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			return array(
				'accepted'      => false,
				'submission_id' => $id,
				'code'          => 'runtime_handoff_invalid',
			);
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
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => $this->terminal_code ?? 'protocol_conflict_inactive',
				);
			}
			$this->contain_target_failure( $id, 'target_registration', 'target_registration_threw', $error, false );
			return array(
				'accepted'      => false,
				'submission_id' => $id,
				'code'          => 'runtime_handoff_invalid',
			);
		}
		if ( ! is_array( $item ) || ! $this->apply_composition( $id, $item ) ) {
			$this->submissions[ $id ]['accepted'] = false;
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			return array(
				'accepted'      => false,
				'submission_id' => $id,
				'code'          => 'runtime_handoff_invalid',
			);
		}
		$fault_code = $this->submissions[ $id ]['fault_code'] ?? null;
		if ( null !== $fault_code ) {
			return array(
				'accepted'      => false,
				'submission_id' => $id,
				'code'          => $fault_code,
			);
		}
		$code = (string) $item['code'];
		return array(
			'accepted'      => in_array( $code, self::ACCEPTED_CODES, true ),
			'submission_id' => $id,
			'code'          => $code,
		);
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
		try {
			$live = $this->call( $item['handle'], 'status' );
		} catch ( Throwable $error ) {
			if ( RequestProtocolValidator::is_observer_error( $error ) ) {
				throw $error;
			}
			if ( $this->protocol_live() ) {
				$this->contain_target_failure( $submission_id, 'target_status', 'target_status_threw', $error );
			}
			return $this->project_status( $submission_id );
		}
		if ( $this->broker_inactive() ) {
			return $this->project_status( $submission_id );
		}
		if ( ! is_array( $live ) || ! is_string( $live['state'] ?? null ) || ! is_string( $live['code'] ?? null ) || ! is_bool( $live['declaration_accepted'] ?? null ) || ! is_bool( $live['hooks_registered'] ?? null ) ) {
			$this->contain_target_failure( $submission_id, 'target_status', 'target_status_invalid' );
			return $this->project_status( $submission_id );
		}
		$this->submissions[ $submission_id ]['last_status'] = $live;
		return $live;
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
		$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
		$detail      = null !== $error ? RequestProtocolValidator::screen_exception_class( $error ) : null;
		if ( is_string( $key ) && null !== $this->selected_runtime_state && ! $this->selected_runtime_state->contain_target( $key ) ) {
			$this->disable( 'runtime_handoff_invalid', $stage, $reason, $detail );
			return;
		}
		$this->emit_failure( $stage, 'runtime_handoff_invalid', $reason, $detail, $target_type, $submission_id, RequestProtocolValidator::copy_slug_from_path( $this->selected_root ), $this->selected_copy_ver );
	}

	/** @phpstan-impure */
	private function broker_inactive(): bool {
		return ! $this->protocol_live() || null !== $this->terminal_code || in_array( $this->state, array( 'inactive', 'conflict' ), true );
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
		$this->failing_copy_slug = self::screen_slug( $copy_slug ?? ( $attribute_selected ? self::copy_slug( $this->selected_root ) : null ) );
		$this->failing_copy_ver  = self::screen_version( $copy_version ?? ( $attribute_selected ? $this->selected_copy_ver : null ) );
		$this->emit_failure( $stage, $code, $reason ?? $code, $detail, null, null, $this->failing_copy_slug, $this->failing_copy_ver );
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
					self::screen_slug( $copy_slug ),
					self::screen_version( $copy_version )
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

	private static function copy_slug( ?string $dir ): ?string {
		if ( class_exists( RequestProtocolValidator::class, false ) ) {
			return RequestProtocolValidator::copy_slug_from_path( $dir );
		}
		if ( null === $dir || '' === $dir || str_contains( $dir, "\0" ) ) {
			return null;
		}
		$candidates = array();
		$logical    = rtrim( str_replace( '\\', '/', $dir ), '/' );
		$real       = realpath( $dir );
		if ( is_string( $real ) ) {
			$norm_real    = rtrim( str_replace( '\\', '/', $real ), '/' );
			$candidates[] = $norm_real;
			if ( is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ) {
				foreach ( $GLOBALS['wp_plugin_paths'] as $alias => $target ) {
					if ( ! is_string( $alias ) || ! is_string( $target ) || '' === $alias || '' === $target ) {
						continue;
					}
					$norm_alias = rtrim( str_replace( '\\', '/', $alias ), '/' );
					$targets    = array( rtrim( str_replace( '\\', '/', $target ), '/' ) );
					$real_t     = str_contains( $target, "\0" ) ? false : realpath( $target );
					if ( is_string( $real_t ) ) {
						$targets[] = rtrim( str_replace( '\\', '/', $real_t ), '/' );
					}
					foreach ( array_unique( $targets ) as $norm_target ) {
						if ( $norm_real === $norm_target || str_starts_with( $norm_real, $norm_target . '/' ) ) {
							$candidates[] = $norm_alias . substr( $norm_real, strlen( $norm_target ) );
							break;
						}
					}
				}
			}
		}
		if ( ! in_array( $logical, $candidates, true ) ) {
			$candidates[] = $logical;
		}
		$roots = array();
		foreach ( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $const ) {
			if ( defined( $const ) && is_string( constant( $const ) ) && '' !== constant( $const ) ) {
				$roots[] = constant( $const );
			}
		}
		if ( defined( 'WP_CONTENT_DIR' ) && '' !== WP_CONTENT_DIR ) {
			$roots[] = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'themes';
		}
		if ( isset( $GLOBALS['wp_theme_directories'] ) && is_array( $GLOBALS['wp_theme_directories'] ) ) {
			foreach ( $GLOBALS['wp_theme_directories'] as $theme_dir ) {
				if ( is_string( $theme_dir ) && '' !== $theme_dir ) {
					$roots[] = $theme_dir;
				}
			}
		}
		if ( function_exists( 'get_theme_root' ) ) {
			try {
				$tr = get_theme_root();
				if ( is_string( $tr ) && '' !== $tr ) {
					$roots[] = $tr;
				}
			} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Treat unavailable theme-root helpers as absent roots.
			}
		}
		$sorted = array();
		foreach ( $roots as $root ) {
			$nl = rtrim( str_replace( '\\', '/', $root ), '/' );
			if ( '' !== $nl ) {
				$sorted[ $nl ] = true;
			}
			$rr = str_contains( $root, "\0" ) ? false : realpath( $root );
			$nr = is_string( $rr ) ? rtrim( str_replace( '\\', '/', $rr ), '/' ) : '';
			if ( '' !== $nr ) {
				$sorted[ $nr ] = true;
			}
		}
		$list = array_keys( $sorted );
		usort( $list, static fn ( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		foreach ( $candidates as $norm ) {
			foreach ( $list as $root ) {
				$prefix = $root . '/';
				if ( '\\' === DIRECTORY_SEPARATOR ? 0 === stripos( $norm, $prefix ) : str_starts_with( $norm, $prefix ) ) {
					return self::screen_slug( explode( '/', substr( $norm, strlen( $prefix ) ), 2 )[0] );
				}
			}
		}
		return null;
	}

	private static function screen_slug( ?string $slug ): ?string {
		if ( class_exists( RequestProtocolValidator::class, false ) ) {
			return RequestProtocolValidator::screen_copy_slug( $slug );
		}
		return is_string( $slug ) && '' !== $slug && ! str_contains( $slug, '..' ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $slug ) ? $slug : null;
	}

	private static function screen_version( ?string $version ): ?string {
		if ( class_exists( RequestProtocolValidator::class, false ) ) {
			return RequestProtocolValidator::screen_copy_version( $version );
		}
		return is_string( $version ) && '' !== $version && 64 >= strlen( $version ) && self::valid_semver( $version )
			&& 1 !== preg_match( '/passw|passwd|pwd|secret|token|apikey|auth|signature|nonce|cookie|credential|jwt|privatekey|gh[pousr][_-]|github_pat_/i', $version )
			? $version
			: null;
	}

	private static function screen_exception( Throwable $error ): ?string {
		if ( class_exists( RequestProtocolValidator::class, false ) ) {
			return RequestProtocolValidator::screen_exception_class( $error );
		}
		$class = $error::class;
		if ( str_contains( $class, "\0" ) || str_contains( $class, '@' ) ) {
			return 'anonymous';
		}
		$sep   = strrpos( $class, '\\' );
		$short = false === $sep ? $class : substr( $class, $sep + 1 );
		return 1 === preg_match( '/\A[A-Za-z_][A-Za-z0-9_]{0,119}\z/D', $short ) ? $short : null;
	}

	private static function normalize_php_version( mixed $value ): ?string {
		$pattern = '/\A((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))(?:\.((?:0|[1-9][0-9]*)))?(?:[-~]?(dev|alpha|beta|rc)(?:\.?((?:0|[1-9][0-9]*)))?)?(?:(?!-(?:dev|alpha|beta|rc)(?=[0-9.+_~-]|\z))[-+][A-Za-z0-9]+(?:[.+_~-][A-Za-z0-9]+)*)?\z/i';
		if ( ! is_string( $value ) || 100 < strlen( $value ) || 1 !== preg_match( $pattern, $value, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		$core = $m[1] . '.' . ( $m[2] ?? '0' );
		if ( null !== $m[3] ) {
			$core .= '-' . strtolower( $m[3] ) . '.' . ( $m[4] ?? '0' );
		}
		return 100 >= strlen( $core ) ? $core : null;
	}

	private static function normalize_wp_version( mixed $value ): ?string {
		$pattern = '/\A((?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*))(?:\.((?:0|[1-9][0-9]*)))?(?:-(?:(alpha|beta|rc)(?:\.?((?:0|[1-9][0-9]*)))?(?:-[1-9][0-9]*)?(?:-src)?|(src)))?\z/i';
		if ( ! is_string( $value ) || 100 < strlen( $value ) || 1 !== preg_match( $pattern, $value, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		$core  = $m[1] . '.' . ( $m[2] ?? '0' );
		$stage = $m[3] ?? $m[5];
		if ( null !== $stage ) {
			$stage = strtolower( $stage );
			$core .= '-' . $stage . ( 'src' === $stage ? '' : '.' . ( $m[4] ?? '0' ) );
		}
		return 100 >= strlen( $core ) ? $core : null;
	}

	/**
	 * Validates stable protocol-16 core target fields pre-election without loading
	 * RequestProtocolValidator or rejecting unknown optional keys introduced by newer copies.
	 *
	 * @param array<string,mixed> $value
	 */
	private static function pre_election_declaration_code( array $value ): ?string {
		$required = array( 'target_type', 'installed_file', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'update_policy', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard', 'native_mutation_begin', 'native_mutation_complete', 'descriptor_admission' );
		foreach ( $required as $req ) {
			if ( ! array_key_exists( $req, $value ) ) {
				return 'declaration_invalid';
			}
		}
		if ( array_key_exists( 'allow_mutable_automatic_updates', $value ) && ! is_bool( $value['allow_mutable_automatic_updates'] ) ) {
			return 'declaration_invalid';
		}
		if ( array_key_exists( 'show_check_link', $value ) && ( 'plugin' !== $value['target_type'] || ! is_bool( $value['show_check_link'] ) ) ) {
			return 'declaration_invalid';
		}
		foreach ( array( 'icons', 'banners' ) as $asset_key ) {
			if ( array_key_exists( $asset_key, $value ) && ( 'plugin' !== $value['target_type'] || ! self::valid_asset_map( $value[ $asset_key ] ) ) ) {
				return 'declaration_invalid';
			}
		}
		$has_custom = self::validate_optional_source( $value );
		if ( null === $has_custom || ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true ) ) {
			return 'declaration_invalid';
		}
		$file = $value['installed_file'];
		$norm = is_string( $file ) ? str_replace( '\\', '/', $file ) : '';
		$unc  = str_starts_with( $norm, '//' );
		$up   = $unc ? explode( '/', substr( $norm, 2 ) ) : array();
		if ( ! is_string( $file ) || '' === $file || 4096 < strlen( $file ) || ! ( str_starts_with( $norm, '/' ) || 1 === preg_match( '/\A[A-Za-z]:\//D', $norm ) ) || 1 === preg_match( '/[\x00-\x1f\x7f]/', $file ) || ( ! $unc && str_contains( $norm, '//' ) ) || ( $unc && ( 2 > count( $up ) || in_array( '', $up, true ) ) ) || 1 === preg_match( '#/(?:\.?\.?)(?:/|$)#', $unc ? substr( $norm, 1 ) : $norm ) ) {
			return 'installed_file_invalid';
		}
		$common = self::common_field_error( $value, $has_custom, true );
		if ( null !== $common ) {
			return match ( $common ) {
				'provider_code'          => 'provider_code_invalid',
				'repository_locator'     => 'repository_locator_invalid',
				'repository_identity'    => 'repository_identity_invalid',
				'channel'                => 'release_channel_invalid',
				'maximum_artifact_bytes' => 'maximum_artifact_bytes_invalid',
				'credential_resolver'    => 'credential_resolver_invalid',
				default                  => 'declaration_invalid',
			};
		}
		if ( ! in_array( $value['update_policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true ) ) {
			return 'update_policy_invalid';
		}
		return ( null === $value['native_mutation_begin'] ) !== ( null === $value['native_mutation_complete'] ) || ( null === $value['operation_guard'] && null !== $value['native_mutation_begin'] ) || ( null !== $value['native_mutation_begin'] && ! is_callable( $value['native_mutation_begin'] ) ) || ( null !== $value['native_mutation_complete'] && ! is_callable( $value['native_mutation_complete'] ) ) || ( null !== $value['descriptor_admission'] && ! is_callable( $value['descriptor_admission'] ) )
			? 'declaration_invalid'
			: null;
	}

	/** @param array<string,mixed> $value */
	private static function pre_election_release_field( array $value ): ?string {
		$keys = array( 'provider_code', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard' );
		if ( array_key_exists( 'canonical_update_uri', $value ) ) {
			if ( ! self::valid_uri( $value['canonical_update_uri'], true ) ) {
				return 'canonical_update_uri';
			}
			$keys[] = 'canonical_update_uri';
		}
		$has_custom = self::validate_optional_source( $value );
		if ( null === $has_custom ) {
			return 'source';
		}
		if ( array_key_exists( 'source', $value ) ) {
			$keys[] = 'source';
		}
		if ( array_key_exists( 'source_spec', $value ) ) {
			$keys[] = 'source_spec';
		}
		if ( array_keys( $value ) !== $keys ) {
			return 'declaration_keys';
		}
		if ( ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true ) ) {
			return 'target_type';
		}
		$common = self::common_field_error( $value, $has_custom, false );
		return 'derived_uri' === $common ? 'repository_locator' : $common;
	}

	/** @param array<string,mixed> $value */
	private static function validate_optional_source( array $value ): ?bool {
		if ( array_key_exists( 'canonical_update_uri', $value ) && ! self::valid_uri( $value['canonical_update_uri'], true ) ) {
			return null;
		}
		if ( array_key_exists( 'source', $value ) ) {
			$s = $value['source'];
			if ( array_key_exists( 'source_spec', $value ) || ! is_array( $s ) || array_keys( $s ) !== array( 'identity', 'web_origin', 'list_releases', 'resolve_release' ) || ! self::opaque( $s['identity'], 184 ) || ! self::valid_uri( $s['web_origin'], false ) || ! is_callable( $s['list_releases'] ) || ! is_callable( $s['resolve_release'] ) ) {
				return null;
			}
			return true;
		}
		if ( ! array_key_exists( 'source_spec', $value ) ) {
			return false;
		}
		$s    = $value['source_spec'];
		$mode = is_array( $s ) ? ( $s['mode'] ?? null ) : null;
		$ok   = is_array( $s ) && match ( $mode ) {
			'closures' => self::opaque( $s['identity'] ?? null, 184 ) && self::valid_uri( $s['web_origin'] ?? null, false ) && is_callable( $s['list_releases'] ?? null ) && is_callable( $s['resolve_release'] ?? null ),
			'object'   => is_object( $s['object'] ?? null ) && self::opaque( $s['identity'] ?? null, 184 ) && self::valid_uri( $s['web_origin'] ?? null, false ),
			'manifest' => is_string( $s['manifest_url'] ?? null ) && is_array( $s['allowed_download_origins'] ?? null ) && array_is_list( $s['allowed_download_origins'] ) && self::valid_uri( $s['web_origin'] ?? null, false ) && ( null === ( $s['credentials'] ?? null ) || is_callable( $s['credentials'] ) ),
			default    => false,
		};
		return $ok ? true : null;
	}

	/** @param array<string,mixed> $value */
	private static function common_field_error( array $value, bool $has_custom, bool $allow_deferred ): ?string {
		if ( ! is_string( $value['provider_code'] ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value['provider_code'] ) ) {
			return 'provider_code';
		}
		$locator = $value['repository_locator'];
		if ( null === $locator ) {
			if ( ! $allow_deferred || array_key_exists( 'canonical_update_uri', $value ) ) {
				return 'repository_locator';
			}
		} elseif ( ! self::opaque( $locator, 512 ) ) {
			return 'repository_locator';
		} elseif ( $has_custom && ! array_key_exists( 'canonical_update_uri', $value ) ) {
			$src    = $value['source'] ?? $value['source_spec'] ?? null;
			$origin = is_array( $src ) ? ( $src['web_origin'] ?? null ) : null;
			if ( ! is_string( $origin ) || ! is_string( $locator ) || ! self::valid_uri( $origin . '/' . $locator, true ) ) {
				return 'derived_uri';
			}
		}
		$identity    = $value['repository_identity'];
		$is_manifest = is_array( $value['source_spec'] ?? null ) && 'manifest' === ( $value['source_spec']['mode'] ?? null );
		$is_manifest = $is_manifest || ( is_array( $value['source'] ?? null ) && 'json_manifest' === ( $value['source']['identity'] ?? null ) );
		if ( null === $identity ) {
			if ( ! $allow_deferred || ! $is_manifest ) {
				return 'repository_identity';
			}
		} elseif ( ! self::opaque( $identity, 191 ) ) {
			return 'repository_identity';
		}
		if ( ! in_array( $value['channel'], array( 'stable', 'prerelease' ), true ) ) {
			return 'channel';
		}
		if ( ! is_int( $value['maximum_artifact_bytes'] ) || 0 >= $value['maximum_artifact_bytes'] ) {
			return 'maximum_artifact_bytes';
		}
		if ( null !== $value['operation_guard'] && ! is_callable( $value['operation_guard'] ) ) {
			return 'operation_guard';
		}
		return ( $has_custom && null !== $value['credential_resolver'] ) || ( null !== $value['credential_resolver'] && ! is_callable( $value['credential_resolver'] ) )
			? 'credential_resolver'
			: null;
	}

	private static function opaque( mixed $value, int $limit ): bool {
		return is_string( $value ) && '' !== $value && strlen( $value ) <= $limit && 1 === preg_match( '//u', $value ) && 1 === preg_match( '/\A[^\p{C}\p{Z}\s]+\z/u', $value );
	}

	private static function valid_asset_map( mixed $value ): bool {
		if ( ! is_array( $value ) || 8 < count( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $url ) {
			if ( ! is_string( $key ) || '' === $key || 32 < strlen( $key ) || ! is_string( $url ) || '' === $url || 2048 < strlen( $url ) ) {
				return false;
			}
		}
		return true;
	}

	private static function valid_uri( mixed $value, bool $require_path ): bool {
		$pattern = $require_path ? '#\Ahttps://(?<host>[A-Za-z0-9.-]+)/(?<path>[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*/?)\z#Di' : '#\Ahttps://(?<host>[A-Za-z0-9.-]+)\z#Di';
		if ( ! is_string( $value ) || '' === $value || ( $require_path ? 500 : 261 ) < strlen( $value ) || 1 === preg_match( '/[\x00-\x1F\x7F-\xFF]/D', $value ) || str_contains( $value, '\\' ) || 1 !== preg_match( $pattern, $value, $m ) ) {
			return false;
		}
		$host = strtolower( $m['host'] );
		if ( 253 < strlen( $host ) || str_ends_with( $host, '.' ) || ! str_contains( $host, '.' ) || 1 === preg_match( '/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}\z/Di', $host ) ) {
			return false;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( str_starts_with( $label, 'xn--' ) || 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label ) ) {
				return false;
			}
		}
		return ! $require_path || array() === array_intersect( array( '.', '..' ), explode( '/', rtrim( $m['path'] ?? '', '/' ) ) );
	}

	private function call( object $target, string $method, mixed ...$args ): mixed {
		return $target->{$method}( ...$args );
	}

	private static function valid_semver( string $value ): bool {
		if ( 1 !== preg_match( '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D', $value, $m ) ) {
			return false;
		}
		foreach ( isset( $m[4] ) ? explode( '.', $m[4] ) : array() as $id ) {
			if ( 1 === preg_match( '/\A[0-9]+\z/D', $id ) && 1 !== preg_match( '/\A(?:0|[1-9]\d*)\z/D', $id ) ) {
				return false;
			}
		}
		return true;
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
		if ( ! isset( $l[1] ) && ! isset( $r[1] ) ) {
			return 0;
		}
		if ( ! isset( $l[1] ) || ! isset( $r[1] ) ) {
			return isset( $l[1] ) ? -1 : 1;
		}
		$lp = explode( '.', $l[1] );
		$rp = explode( '.', $r[1] );
		foreach ( $lp as $i => $a ) {
			if ( ! isset( $rp[ $i ] ) ) {
				return 1;
			}
			if ( $a === $rp[ $i ] ) {
				continue;
			}
			$an = 1 === preg_match( '/\A[0-9]+\z/D', $a );
			$bn = 1 === preg_match( '/\A[0-9]+\z/D', $rp[ $i ] );
			return $an && $bn ? $cmp_num( $a, $rp[ $i ] ) : ( $an ? -1 : ( $bn ? 1 : strcmp( $a, $rp[ $i ] ) ) );
		}
		return count( $lp ) <=> count( $rp );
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
