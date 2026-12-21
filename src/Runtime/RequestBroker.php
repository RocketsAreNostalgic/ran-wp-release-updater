<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use Throwable;

if ( ! class_exists( SelectedRuntimeState::class, false ) ) {
	require_once __DIR__ . '/SelectedRuntimeState.php';
}
if ( ! class_exists( RequestProtocolValidator::class, false ) ) {
	require_once __DIR__ . '/RequestProtocolValidator.php';
}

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
	/** @var array<int,array{declaration:array<string,mixed>,accepted?:bool,key?:string,handle?:object,terminal_code?:string}> */
	private array $submissions         = array();
	private ?object $handoff           = null;
	private ?string $selected_root     = null;
	private ?string $selected_copy_ver = null;
	private ?string $failing_copy_slug = null;
	private ?string $failing_copy_ver  = null;
	/** @var array<string, object> */
	private array $target_handles  = array();
	private ?string $terminal_code = null;
	/** @var (\Closure(string,string,string,?string,?string,?int,?string,?string):void)|null */
	private ?\Closure $failure_observer = null;

	public function __construct(
		private bool $activation_boundary_missed = false,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		?callable $failure_observer = null
	) {
		$this->failure_observer = null === $failure_observer ? null : \Closure::fromCallable( $failure_observer );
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
			$this->emit_failure( 'candidate_registration', 'late_candidate_rejected', 'late_candidate_rejected', null, null, null, RequestProtocolValidator::copy_slug_from_path( dirname( $copy_file ) ) );
			return false;
		}
		$error     = null;
		$candidate = $this->read_candidate( $copy_file, $error );
		if ( null === $candidate ) {
			$this->diagnose( 'runtime_candidate_invalid' );
			$this->emit_failure( 'candidate_registration', 'runtime_candidate_invalid', $error['reason'] ?? 'runtime_candidate_invalid', $error['detail'] ?? null, null, null, RequestProtocolValidator::copy_slug_from_path( dirname( $copy_file ) ) );
			return false;
		}
		if ( isset( $this->candidate_roots[ $candidate['source_root'] ] ) ) {
			return true;
		}
		$this->candidate_roots[ $candidate['source_root'] ] = true;
		$this->candidates[]                                 = $candidate;
		if ( $this->activation_boundary_missed ) {
			$this->activation_attempted = true;
			$this->disable( 'activation_boundary_missed', 'candidate_registration', 'activation_boundary_missed', null, RequestProtocolValidator::copy_slug_from_path( $candidate['source_root'] ), RequestProtocolValidator::screen_copy_version( $candidate['package_version'] ) );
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
				$this->failing_copy_slug ??= null !== $this->selected_root ? RequestProtocolValidator::copy_slug_from_path( $this->selected_root ) : null;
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
		$code = RequestProtocolValidator::declaration_code( $declaration );
		if ( null !== $code ) {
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
		$field = RequestProtocolValidator::release_declaration_field( $declaration );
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
		$item = $this->submissions[ $submission_id ] ?? null;
		if ( null === $item ) {
			return $this->status( 'inactive', false, 'declaration_invalid' );
		}
		if ( isset( $item['terminal_code'] ) || null !== $this->terminal_code ) {
			$code   = 'protocol_conflict_inactive' === $this->terminal_code ? 'protocol_conflict_inactive' : ( $item['terminal_code'] ?? $this->terminal_code ?? 'runtime_handoff_invalid' );
			$live   = isset( $item['handle'] ) && is_object( $item['handle'] ) ? $this->call( $item['handle'], 'status' ) : null;
			$native = is_array( $live ) && is_array( $live['native'] ?? null ) ? $live['native'] : null;
			if ( is_array( $native ) ) {
				$native['offered_release_identity'] = null;
				$native['offered_version']          = null;
				$native['last_native_outcome']      = null;
			}
			return array(
				'state'                => 'inactive',
				'declaration_accepted' => ! isset( $item['terminal_code'] ) && false !== ( $item['accepted'] ?? true ),
				'hooks_registered'     => is_array( $live ) && true === ( $live['hooks_registered'] ?? null ),
				'code'                 => $code,
				'native'               => $native,
			);
		}
		$live = isset( $item['handle'] ) && is_object( $item['handle'] ) ? $this->call( $item['handle'], 'status' ) : null;
		return is_array( $live ) ? $live : $this->status( 'queued', true, 'target_queued' );
	}

	/** @return array<string,mixed> */
	public function target_diagnostics( int $submission_id ): array {
		$this->protocol_live();
		$item   = $this->submissions[ $submission_id ] ?? null;
		$status = $this->target_status( $submission_id );
		$live   = is_array( $item ) && isset( $item['handle'] ) && is_object( $item['handle'] ) && 'inactive' !== $status['state']
			? $this->call( $item['handle'], 'diagnostics' )
			: null;
		return is_array( $live ) ? $live : array(
			'state'       => (string) $status['state'],
			'diagnostics' => array( array( 'code' => (string) $status['code'] ) ),
		);
	}

	public function refresh_target( int $submission_id ): bool {
		$handle = $this->protocol_live() && 'active' === $this->state ? ( $this->submissions[ $submission_id ]['handle'] ?? null ) : null;
		return is_object( $handle ) && (bool) $this->call( $handle, 'refresh' );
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
		$php = is_string( $environment['php_version'] ?? null ) ? SelectedRuntimeState::normalize_php_version( $environment['php_version'] ) : null;
		$wp  = is_string( $environment['wordpress_version'] ?? null ) ? SelectedRuntimeState::normalize_word_press_version( $environment['wordpress_version'] ) : null;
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
		$this->selected_copy_ver = RequestProtocolValidator::screen_copy_version( $selected['package_version'] );
		$entrypoint              = $selected['runtime_file'];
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
			$reason = $error instanceof \ParseError ? 'runtime_parse_error' : ( $error instanceof \Error ? 'runtime_fatal_error' : 'runtime_load_threw' );
			return $this->disable( 'runtime_load_failed', 'runtime_load', $reason, RequestProtocolValidator::screen_exception_class( $error ) );
		}
		if ( ! is_object( $handoff ) || ! is_callable( array( $handoff, 'boot' ) ) || ! is_callable( array( $handoff, 'register_target' ) ) || ! is_callable( array( $handoff, 'release_source' ) ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_abi_invalid' );
		}
		$this->handoff = $handoff;
		$batch         = array();
		foreach ( $this->submissions as $id => $sub ) {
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
		$runtime = $root . DIRECTORY_SEPARATOR . 'runtime.php';
		$real    = realpath( $runtime );
		if ( is_link( $runtime ) || ( false !== $real && $real !== $runtime ) ) {
			return $fail( 'symlink_in_runtime' );
		}
		if ( ! is_file( $runtime ) || false === $real ) {
			return $fail( 'candidate_files_missing' );
		}
		return array(
			'package_version' => $facts['package_version'],
			'php_floor'       => $facts['php_floor'],
			'runtime_file'    => $real,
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
		$item = is_object( $this->handoff )
			? $this->call(
				$this->handoff,
				'register_target',
				array(
					'submission_id' => $id,
					'declaration'   => $this->submissions[ $id ]['declaration'],
				)
			)
			: null;
		if ( ! is_array( $item ) || ! $this->apply_composition( $id, $item ) ) {
			$this->submissions[ $id ]['accepted'] = false;
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			return array(
				'accepted'      => false,
				'submission_id' => $id,
				'code'          => 'runtime_handoff_invalid',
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
		$this->submissions[ $expected_id ]['accepted'] = true;
		$this->submissions[ $expected_id ]['handle']   = $handle;
		$this->submissions[ $expected_id ]['key']      = $key;
		if ( 'target_duplicate' !== $result['code'] ) {
			$this->target_handles[ $key ] = $handle;
		}
		return true;
	}

	/** @phpstan-impure */
	private function protocol_live(): bool {
		if ( 'conflict' === $this->state ) {
			return false;
		}
		if ( 'inactive' === $this->state ) {
			return true;
		}
		$conflict = null !== $this->selected_runtime_state && ( $GLOBALS[ self::global_key() ] ?? null ) !== $this;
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
		$this->failing_copy_slug = RequestProtocolValidator::screen_copy_slug( $copy_slug ?? ( $attribute_selected ? RequestProtocolValidator::copy_slug_from_path( $this->selected_root ) : null ) );
		$this->failing_copy_ver  = RequestProtocolValidator::screen_copy_version( $copy_version ?? ( $attribute_selected ? $this->selected_copy_ver : null ) );
		$this->emit_failure( $stage, $code, $reason ?? $code, $detail, null, null, $this->failing_copy_slug, $this->failing_copy_ver );
		return $this->result( false, $code );
	}

	private function emit_failure( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null, ?string $copy_slug = null, ?string $copy_version = null ): null {
		if ( null !== $this->failure_observer ) {
			try {
				( $this->failure_observer )( $stage, $code, $reason, RequestProtocolValidator::screen_runtime_detail( $detail ), $target_type, $submission_id, RequestProtocolValidator::screen_copy_slug( $copy_slug ), RequestProtocolValidator::screen_copy_version( $copy_version ) );
			} catch ( Throwable $error ) {
				RequestProtocolValidator::mark_observer_error( $error );
				throw $error;
			}
		}
		return null;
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
		$l = explode( '-', explode( '+', ltrim( $left, 'v' ), 2 )[0], 2 );
		$r = explode( '-', explode( '+', ltrim( $right, 'v' ), 2 )[0], 2 );
		$c = version_compare( $l[0], $r[0] );
		if ( 0 !== $c || ( ! isset( $l[1] ) && ! isset( $r[1] ) ) ) {
			return $c;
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
			return $an && $bn ? (int) $a <=> (int) $rp[ $i ] : ( $an ? -1 : ( $bn ? 1 : strcmp( $a, $rp[ $i ] ) ) );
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
