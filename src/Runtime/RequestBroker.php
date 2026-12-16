<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/RuntimeCopySelector.php';
require_once __DIR__ . '/RequestProtocolValidator.php';

/**
 * Request-local intake for physical runtime copies.
 *
 * It deliberately retains data, not callbacks: the sole hook registration
 * callable exists only for the one explicit activation attempt.
 */
final class RequestBroker {

	private const MAX_DIAGNOSTICS = 16;

	/** @var list<array{package_revision:string,package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}> */
	private array $candidates = array();
	/** @var array<string, true> */
	private array $candidate_roots = array();
	/** @var list<array{code:string}> */
	private array $diagnostics         = array();
	private bool $activation_attempted = false;
	private string $state              = 'collecting';
	private int $next_submission_id    = 1;
	/** @var array<int,array{declaration:array<string,mixed>,accepted?:bool,key?:string,handle?:object,last_status?:array<string,mixed>,terminal_code?:string,fault_code?:string,fault_reason?:string}> */
	private array $submissions     = array();
	private ?object $handoff       = null;
	private ?string $selected_root = null;
	/** @var array<string, object> */
	private array $target_handles = array();
	/** @var array<string, object> */
	private array $faulted_target_handles = array();
	private ?string $terminal_code        = null;
	private RuntimeCopySelector $runtime_copy_selector;
	/** @var (\Closure(string,string,string,?string,?string,?int):void)|null */
	private ?\Closure $failure_observer = null;

	public function __construct(
		private bool $activation_boundary_missed = false,
		private ?SelectedRuntimeState $selected_runtime_state = null,
		private bool $requires_bootstrap_provenance = false,
		?callable $failure_observer = null
	) {
		$this->runtime_copy_selector = new RuntimeCopySelector();
		$this->failure_observer      = null === $failure_observer ? null : \Closure::fromCallable( $failure_observer );
	}

	public function protocol_version(): int {
		return 12;
	}

	/** Register a physical runtime-copy.json without loading its runtime. */
	public function register_candidate( string $copy_file ): bool {
		if ( ! $this->protocol_live() ) {
			return false;
		}
		if ( in_array( $this->state, array( 'inactive', 'conflict' ), true ) ) {
			return false;
		}
		$candidate_root = realpath( dirname( $copy_file ) );
		if ( 'runtime-copy.json' === basename( $copy_file ) && is_string( $candidate_root ) && isset( $this->candidate_roots[ $candidate_root ] ) ) {
			return true;
		}
		if ( 'collecting' !== $this->state ) {
			$this->diagnose_once( 'late_candidate_rejected' );
			$this->emit_failure( 'candidate_registration', 'late_candidate_rejected', 'late_candidate_rejected' );
			return false;
		}

		try {
			$candidate = $this->runtime_copy_selector->candidate( $copy_file );
		} catch ( Throwable ) {
			$failure = $this->runtime_copy_selector->last_failure();
			$this->diagnose( 'candidate_invalid' );
			$this->emit_failure( 'candidate_registration', 'candidate_invalid', $failure['reason'] ?? 'candidate_invalid', $failure['detail'] ?? null );
			return false;
		}
		if ( isset( $this->candidate_roots[ $candidate['source_root'] ] ) ) {
			return true;
		}

		$this->candidate_roots[ $candidate['source_root'] ] = true;
		$this->candidates[]                                 = $candidate;
		if ( $this->activation_boundary_missed ) {
			$this->activation_attempted = true;
			$this->disable( 'activation_boundary_missed', 'candidate_registration', 'activation_boundary_missed' );
		}
		return true;
	}

	/**
	 * Select one physical copy and load only its runtime entrypoint. Provider
	 * activation is deliberately deferred until a real adapter owns that seam.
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
		if ( in_array( $this->state, array( 'inactive', 'conflict' ), true ) ) {
			return $this->result( false, $this->terminal_code ?? 'runtime_selection_inactive' );
		}
		if ( $this->activation_attempted ) {
			return $this->result( false, 'activation_in_progress' );
		}
		$this->activation_attempted = true;
		$this->state                = 'activating';
		if ( ! $this->valid_environment( $environment ) ) {
			$failure = $this->runtime_copy_selector->last_failure();
			return $this->disable( 'runtime_environment_invalid', 'runtime_selection', $failure['reason'] ?? 'runtime_environment_invalid', $failure['detail'] ?? null );
		}

		try {
			$selected = $this->runtime_copy_selector->select( $this->candidates, $environment );
		} catch ( Throwable ) {
			$failure = $this->runtime_copy_selector->last_failure();
			return $this->disable( 'runtime_selection_inactive', 'runtime_selection', $failure['reason'] ?? 'runtime_selection_inactive', $failure['detail'] ?? null );
		}

		$entrypoint = null;
		try {
			$entrypoint                            = $this->runtime_copy_selector->verify_selected_entrypoint( $selected['source_root'], $selected['runtime_file'] );
			$ran_wp_release_updater_selected_state = $this->selected_runtime_state;
			$ran_wp_release_updater_emit_failure   = $this->failure_observer;
			$handoff                               = require $entrypoint;
		} catch ( Throwable $error ) {
			if ( null === $entrypoint ) {
				$failure = $this->runtime_copy_selector->last_failure();
				$reason  = $failure['reason'] ?? 'runtime_load_threw';
				$detail  = $failure['detail'] ?? null;
			} elseif ( $error instanceof \ParseError ) {
				$reason = 'runtime_parse_error';
				$detail = 'ParseError';
			} elseif ( $error instanceof RuntimeException && $error->getFile() === $entrypoint && in_array( $error->getCode(), array( 101, 102, 103 ), true ) ) {
				$reason = match ( $error->getCode() ) {
					101 => 'symlink_in_runtime',
					102 => 'candidate_unreadable',
					default => 'symbol_conflict',
				};
				$detail = null;
			} elseif ( $error instanceof \Error ) {
				$reason = 'runtime_fatal_error';
				$detail = RequestProtocolValidator::screen_exception_class( $error );
			} else {
				$reason = 'runtime_load_threw';
				$detail = RequestProtocolValidator::screen_exception_class( $error );
			}
			return $this->disable( 'runtime_load_failed', 'runtime_load', $reason, $detail );
		}
		if ( ! is_object( $handoff ) || ! RequestProtocolValidator::owned_by( $handoff, $selected['source_root'] ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
		}
		if ( ! RequestProtocolValidator::exact_public_methods( $handoff, array( 'boot', 'register_target', 'release_source' ) ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_abi_invalid' );
		}
		$this->handoff       = $handoff;
		$this->selected_root = $selected['source_root'];
		$batch               = array();
		foreach ( $this->submissions as $id => $submission ) {
			$batch[] = array(
				'submission_id' => $id,
				'declaration'   => $submission['declaration'],
			);
		}
		if ( ! is_callable( array( $this->handoff, 'boot' ) ) ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_abi_invalid' );
		}
		try {
			$result = $this->handoff->boot( $environment, $batch );
		} catch ( Throwable $error ) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_threw', RequestProtocolValidator::screen_exception_class( $error ) );
		}
		if (
			! is_array( $result )
			|| ! RequestProtocolValidator::exact_keys( $result, array( 'accepted', 'code', 'results' ) )
			|| true !== $result['accepted']
			|| 'runtime_active' !== $result['code']
			|| ! is_array( $result['results'] )
			|| count( $batch ) !== count( $result['results'] )
		) {
			return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_result_invalid' );
		}
		$drained = array();
		foreach ( $result['results'] as $index => $item ) {
			if ( ! is_array( $item ) || ( $batch[ $index ]['submission_id'] ?? null ) !== ( $item['submission_id'] ?? null ) ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'boot_result_invalid' );
			}
			$id        = $batch[ $index ]['submission_id'];
			$violation = $this->apply_composition( $id, $item );
			if ( null !== $violation ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', $violation );
			}
			$drained[ $id ] = true;
		}
		while ( true ) {
			$id = null;
			foreach ( array_keys( $this->submissions ) as $submission_id ) {
				if ( ! isset( $drained[ $submission_id ] ) ) {
					$id = $submission_id;
					break;
				}
			}
			if ( ! is_int( $id ) ) {
				break;
			}
			if ( ! $this->valid_handoff() || ! is_callable( array( $this->handoff, 'register_target' ) ) ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
			}
			$submission = $this->submissions[ $id ];
			try {
				$item = $this->handoff->register_target(
					array(
						'submission_id' => $id,
						'declaration'   => $submission['declaration'],
					)
				);
			} catch ( Throwable $error ) {
				if ( ! $this->protocol_live() ) {
					return $this->result( false, 'protocol_conflict_inactive' );
				}
				if ( ! $this->valid_handoff() ) {
					return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
				}
				$this->contain_target_failure( $id, 'target_registration', 'target_registration_threw', $error, false );
				$drained[ $id ] = true;
				continue;
			}
			if ( ! is_array( $item ) ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
			}
			$violation = $this->apply_composition( $id, $item );
			if ( null !== $violation ) {
				return $this->disable( 'runtime_handoff_invalid', 'runtime_handoff', $violation );
			}
			$drained[ $id ] = true;
		}
		$this->state = 'active';
		return $this->result( true, 'runtime_active' );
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
		if ( in_array( $this->state, array( 'inactive', 'conflict' ), true ) ) {
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => $this->terminal_code ?? 'runtime_selection_inactive',
			);
		}
		$code = $this->declaration_code( $declaration );
		if ( null !== $code ) {
			return array(
				'accepted'      => false,
				'submission_id' => 0,
				'code'          => $code,
			);
		}
		$id                       = $this->next_submission_id++;
		$this->submissions[ $id ] = array(
			'declaration' => $declaration,
		);
		if ( 'active' === $this->state && is_object( $this->handoff ) ) {
			if ( ! $this->valid_handoff() || ! is_callable( array( $this->handoff, 'register_target' ) ) ) {
				$this->submissions[ $id ]['accepted'] = false;
				$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => 'runtime_handoff_invalid',
				);
			}
			try {
				$result = $this->handoff->register_target(
					array(
						'submission_id' => $id,
						'declaration'   => $declaration,
					)
				);
			} catch ( Throwable $error ) {
				if ( ! $this->protocol_live() ) {
					$this->submissions[ $id ]['accepted'] = false;
					return array(
						'accepted'      => false,
						'submission_id' => $id,
						'code'          => 'protocol_conflict_inactive',
					);
				}
				if ( ! $this->valid_handoff() ) {
					$this->submissions[ $id ]['accepted'] = false;
					$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
					return array(
						'accepted'      => false,
						'submission_id' => $id,
						'code'          => 'runtime_handoff_invalid',
					);
				}
				$this->contain_target_failure( $id, 'target_registration', 'target_registration_threw', $error, false );
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => 'runtime_handoff_invalid',
				);
			}
			if ( ! is_array( $result ) ) {
				$this->submissions[ $id ]['accepted'] = false;
				$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_result_invalid' );
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => 'runtime_handoff_invalid',
				);
			}
			$violation = $this->apply_composition( $id, $result );
			if ( null !== $violation ) {
				$this->submissions[ $id ]['accepted'] = false;
				$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', $violation );
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => 'runtime_handoff_invalid',
				);
			}
			$fault_code = $this->submission_fault_code( $id );
			if ( null !== $fault_code ) {
				return array(
					'accepted'      => false,
					'submission_id' => $id,
					'code'          => $fault_code,
				);
			}
			$result_code = $result['code'];
			return array(
				'accepted'      => in_array( $result_code, array( 'target_active', 'target_duplicate', 'declaration_deferred_operation_started' ), true ),
				'submission_id' => $id,
				'code'          => $result_code,
			);
		}
		return array(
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
		$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
		if ( in_array( $this->state, array( 'inactive', 'conflict' ), true ) ) {
			$this->emit_failure( 'release_source', 'runtime_unavailable', $this->terminal_code ?? 'runtime_unavailable', null, $target_type );
			return $this->release_failure( 'runtime_unavailable' );
		}
		$invalid_field = RequestProtocolValidator::release_declaration_field( $declaration );
		if ( null !== $invalid_field ) {
			$this->emit_failure( 'release_source', 'invalid_configuration', 'release_declaration_invalid', $invalid_field, $target_type );
			return $this->release_failure( 'invalid_configuration' );
		}
		if ( 'active' !== $this->state || ! is_object( $this->handoff ) ) {
			$this->emit_failure( 'release_source', 'runtime_not_ready', 'runtime_not_ready', null, $target_type );
			return $this->release_failure( 'runtime_not_ready' );
		}
		if ( ! $this->valid_handoff() || ! is_callable( array( $this->handoff, 'release_source' ) ) ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'handoff_ownership_invalid' );
			return $this->release_failure( 'runtime_unavailable' );
		}
		try {
			$result = $this->handoff->release_source( $declaration );
		} catch ( Throwable $error ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'release_source_threw', RequestProtocolValidator::screen_exception_class( $error ) );
			return $this->release_failure( 'runtime_unavailable' );
		}
		if ( ! is_array( $result ) || ! RequestProtocolValidator::exact_keys( $result, array( 'accepted', 'code', 'source_handle' ) ) || ! is_bool( $result['accepted'] ) || ! is_string( $result['code'] ) ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'release_source_result_invalid' );
			return $this->release_failure( 'runtime_unavailable' );
		}
		$valid_handle = is_object( $result['source_handle'] ) && is_string( $this->selected_root )
			&& RequestProtocolValidator::owned_by( $result['source_handle'], $this->selected_root )
			&& RequestProtocolValidator::exact_public_methods( $result['source_handle'], array( 'acquire', 'inspect', 'list' ) );
		if ( true === $result['accepted'] && 'release_source_ready' === $result['code'] && $valid_handle && is_object( $result['source_handle'] ) ) {
			return $result;
		}
		if ( false === $result['accepted'] && null === $result['source_handle'] && in_array( $result['code'], array( 'provider_unavailable', 'filesystem_unsupported', 'invalid_configuration', 'runtime_not_ready', 'runtime_unavailable' ), true ) ) {
			return $result;
		}
		$reason = true === $result['accepted'] && 'release_source_ready' === $result['code'] ? 'release_source_ownership_invalid' : 'release_source_result_invalid';
		$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', $reason );
		return $this->release_failure( 'runtime_unavailable' );
	}

	/** @return array<string,mixed> */
	public function target_status( int $submission_id ): array {
		$this->protocol_live();
		if ( ! isset( $this->submissions[ $submission_id ] ) ) {
			return $this->status( 'inactive', false, false, 'declaration_invalid' );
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
		if ( ! $this->valid_target_handle( $item['handle'] ) || ! is_callable( array( $item['handle'], 'diagnostics' ) ) ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_handle_ownership_invalid' );
			return $this->inactive_diagnostics( $submission_id );
		}
		try {
			$diagnostics = $item['handle']->diagnostics();
		} catch ( Throwable $error ) {
			$this->contain_target_failure( $submission_id, 'target_diagnostics', 'target_diagnostics_threw', $error );
			return $this->inactive_diagnostics( $submission_id );
		}
		if ( ! RequestProtocolValidator::valid_diagnostics( $diagnostics, $status['state'] ) ) {
			$this->contain_target_failure( $submission_id, 'target_diagnostics', 'target_diagnostics_invalid' );
			return $this->inactive_diagnostics( $submission_id );
		}
		return $diagnostics;
	}
	public function refresh_target( int $submission_id ): bool {
		if ( ! $this->protocol_live() ) {
			return false;
		}
		if ( ! isset( $this->submissions[ $submission_id ] ) || 'active' !== $this->project_status( $submission_id )['state'] ) {
			return false;
		}
		$item = $this->submissions[ $submission_id ];
		if ( ! is_object( $item['handle'] ?? null ) ) {
			return false;
		}
		if ( ! $this->valid_target_handle( $item['handle'] ) || ! is_callable( array( $item['handle'], 'refresh' ) ) ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_handle_ownership_invalid' );
			return false;
		}
		try {
			$refreshed = $item['handle']->refresh();
		} catch ( Throwable $error ) {
			$this->contain_target_failure( $submission_id, 'target_refresh', 'target_refresh_threw', $error );
			return false;
		}
		if ( ! is_bool( $refreshed ) ) {
			$this->contain_target_failure( $submission_id, 'target_refresh', 'target_refresh_invalid' );
			return false;
		}
		return $refreshed;
	}

	/** @return array<string,mixed> */
	public function diagnostics(): array {
		$this->protocol_live();
		return array(
			'protocol_version'     => 12,
			'state'                => $this->state,
			'activation_attempted' => $this->activation_attempted,
			'candidate_count'      => count( $this->candidates ),
			'submission_count'     => count( $this->submissions ),
			'logical_target_count' => count( $this->target_handles ),
			'diagnostics'          => $this->diagnostics,
		);
	}

	private function protocol_live(): bool {
		if ( in_array( $this->state, array( 'inactive', 'conflict' ), true ) ) {
			return true;
		}
		$conflict = null !== $this->selected_runtime_state
			&& ( ( $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null ) !== $this
				|| ( $this->requires_bootstrap_provenance && ( $GLOBALS['ran_wp_release_updater_v1_broker_provenance']['broker'] ?? null ) !== $this ) );
		if ( $conflict && 'protocol_conflict_inactive' !== $this->terminal_code ) {
			$this->disable( 'protocol_conflict_inactive', 'runtime_handoff', 'broker_replaced' );
		}
		return ! $conflict;
	}

	/** @param array<string,mixed> $environment */
	private function valid_environment( array $environment ): bool {
		return $this->runtime_copy_selector->valid_environment( $environment );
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

	/**
	 * Applies one target composition result, returning a closed protocol-violation reason when the
	 * whole runtime must disable, or null when the result was applied or contained to that target.
	 *
	 * @param array<string,mixed> $result
	 */
	private function apply_composition( int $expected_id, array $result ): ?string {
		$id = $result['submission_id'] ?? 0;
		if ( ! RequestProtocolValidator::exact_keys( $result, array( 'submission_id', 'accepted', 'code', 'target_key', 'target_handle' ) )
			|| ! is_int( $id )
			|| $expected_id !== $id
			|| ! isset( $this->submissions[ $id ] )
			|| ! is_bool( $result['accepted'] )
			|| ! is_string( $result['code'] ) ) {
			return 'target_result_invalid';
		}
		$admitted = in_array( $result['code'], array( 'target_active', 'target_duplicate', 'declaration_deferred_operation_started' ), true );
		if ( $admitted ) {
			if ( true !== $result['accepted']
				|| ! is_string( $result['target_key'] )
				|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $result['target_key'] ) ) {
				return 'target_result_invalid';
			}
			if ( ! is_object( $result['target_handle'] )
				|| ! is_string( $this->selected_root )
				|| ! RequestProtocolValidator::owned_by( $result['target_handle'], $this->selected_root ) ) {
				return 'target_handle_ownership_invalid';
			}
			if ( ! RequestProtocolValidator::exact_public_methods( $result['target_handle'], array( 'diagnostics', 'refresh', 'status' ) ) ) {
				return 'target_handle_abi_invalid';
			}
		} else {
			if ( ! RequestProtocolValidator::is_terminal_code( $result['code'] )
				|| true === $result['accepted']
				|| null !== $result['target_key']
				|| null !== $result['target_handle'] ) {
				return 'target_result_invalid';
			}
			$this->terminal( $id, $result['code'] );
			return null;
		}
		if ( 'target_duplicate' === $result['code'] ) {
			$canonical = $this->target_handles[ $result['target_key'] ] ?? $this->faulted_target_handles[ $result['target_key'] ] ?? null;
			if ( ! is_object( $canonical ) || $canonical !== $result['target_handle'] ) {
				return 'target_result_invalid';
			}
			foreach ( $this->submissions as $existing ) {
				if ( ( $existing['key'] ?? null ) === $result['target_key'] && isset( $existing['fault_code'] ) ) {
					$entry                    = $this->submissions[ $id ];
					$entry['key']             = $result['target_key'];
					$entry['accepted']        = false;
					$entry['fault_code']      = $existing['fault_code'];
					$entry['fault_reason']    = $existing['fault_reason'] ?? 'target_status_threw';
					$this->submissions[ $id ] = $entry;
					return null;
				}
			}
		} elseif ( isset( $this->target_handles[ $result['target_key'] ] ) || isset( $this->faulted_target_handles[ $result['target_key'] ] ) ) {
			return 'target_result_invalid';
		}
		if ( ! is_callable( array( $result['target_handle'], 'status' ) ) || ! is_callable( array( $result['target_handle'], 'diagnostics' ) ) ) {
			return 'target_handle_abi_invalid';
		}
		$step = 'target_status_threw';
		try {
			$status      = $result['target_handle']->status();
			$step        = 'target_diagnostics_threw';
			$diagnostics = $result['target_handle']->diagnostics();
		} catch ( Throwable $error ) {
			$entry                    = $this->submissions[ $id ];
			$entry['key']             = $result['target_key'];
			$this->submissions[ $id ] = $entry;
			if ( 'target_duplicate' !== $result['code'] ) {
				$this->faulted_target_handles[ $result['target_key'] ] = $result['target_handle'];
			}
			$this->contain_target_failure( $id, 'target_registration', $step, $error, false );
			return null;
		}
		if ( ! RequestProtocolValidator::valid_status( $status ) ) {
			return 'target_status_invalid';
		}
		if ( ! RequestProtocolValidator::valid_diagnostics( $diagnostics, $status['state'] ) ) {
			return 'target_diagnostics_invalid';
		}
		$invalid_active    = 'target_active' === $result['code']
			&& ( 'active' !== $status['state'] || 'target_active' !== $status['code'] );
		$invalid_deferred  = 'declaration_deferred_operation_started' === $result['code']
			&& ( 'deferred' !== $status['state'] || 'declaration_deferred_operation_started' !== $status['code'] );
		$invalid_duplicate = 'target_duplicate' === $result['code']
			&& ! (
				( 'active' === $status['state'] && 'target_active' === $status['code'] )
				|| ( 'deferred' === $status['state'] && 'declaration_deferred_operation_started' === $status['code'] )
			);
		if ( $invalid_active || $invalid_deferred || $invalid_duplicate || ! isset( $this->submissions[ $id ] ) ) {
			return 'target_result_invalid';
		}
		$entry                    = $this->submissions[ $id ];
		$entry['accepted']        = true;
		$entry['handle']          = $result['target_handle'];
		$entry['key']             = $result['target_key'];
		$entry['last_status']     = $status;
		$this->submissions[ $id ] = $entry;
		if ( 'target_duplicate' !== $result['code'] ) {
			$this->target_handles[ $result['target_key'] ] = $result['target_handle'];
		}
		return null;
	}

	/** @return array<string,mixed> */
	private function project_status( int $submission_id ): array {
		$item = $this->submissions[ $submission_id ];
		if ( isset( $item['fault_code'] ) || isset( $item['terminal_code'] ) || null !== $this->terminal_code ) {
			$last = $this->last_native_status( $item );
			if ( is_array( $last['native'] ?? null ) ) {
				$last['native']['offered_release_identity'] = null;
				$last['native']['offered_version']          = null;
				$last['native']['last_native_outcome']      = null;
			}
			$accepted = isset( $item['terminal_code'] )
				? false
				: ( isset( $item['fault_code'] )
					? true === ( $item['accepted'] ?? false )
					: false !== ( $item['accepted'] ?? true ) );
			return $this->status(
				'inactive',
				$accepted,
				isset( $last['hooks_registered'] ) && true === $last['hooks_registered'],
				$item['fault_code'] ?? $item['terminal_code'] ?? $this->terminal_code ?? 'runtime_handoff_invalid',
				$last['native'] ?? null
			);
		}
		if ( ! isset( $item['handle'] ) || ! is_object( $item['handle'] ) ) {
			return $this->status( 'queued', true, false, 'target_queued' );
		}
		if ( ! $this->valid_target_handle( $item['handle'] ) || ! is_callable( array( $item['handle'], 'status' ) ) ) {
			$this->disable( 'runtime_handoff_invalid', 'runtime_handoff', 'target_handle_ownership_invalid' );
			return $this->project_status( $submission_id );
		}
		try {
			$status = $item['handle']->status();
		} catch ( Throwable $error ) {
			$this->contain_target_failure( $submission_id, 'target_status', 'target_status_threw', $error );
			return $this->project_status( $submission_id );
		}
		if ( ! RequestProtocolValidator::valid_status( $status ) ) {
			$this->contain_target_failure( $submission_id, 'target_status', 'target_status_invalid' );
			return $this->project_status( $submission_id );
		}
		$this->submissions[ $submission_id ]['last_status'] = $status;
		return $status;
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
			if ( ! is_callable( array( $item['handle'], 'status' ) ) ) {
				throw new RuntimeException( 'Invalid target result.' );
			}
			$status = $item['handle']->status();
			return RequestProtocolValidator::valid_status( $status ) ? $status : array();
		} catch ( Throwable ) {
			return array();
		}
	}

	/** @return array{state:string,diagnostics:list<array{code:string}>} */
	private function inactive_diagnostics( int $submission_id ): array {
		$status  = $this->project_status( $submission_id );
		$item    = $this->submissions[ $submission_id ] ?? array();
		$entries = array( array( 'code' => $status['code'] ) );
		if ( isset( $item['fault_reason'] ) && $item['fault_reason'] !== $status['code'] ) {
			$entries[] = array( 'code' => $item['fault_reason'] );
		}
		return array(
			'state'       => $status['state'],
			'diagnostics' => $entries,
		);
	}

	/** @return array{loaded:bool,state:string,code:string,diagnostics:list<array{code:string}>} */
	private function disable( string $code, string $stage = 'runtime_handoff', ?string $reason = null, ?string $detail = null ): array {
		$this->diagnose( $code );
		$this->terminal_code = $code;
		$this->state         = 'protocol_conflict_inactive' === $code ? 'conflict' : 'inactive';
		$this->emit_failure( $stage, $code, $reason ?? $code, $detail );
		return $this->result( false, $code );
	}

	private function contain_target_failure( int $submission_id, string $stage, string $reason, ?Throwable $error = null, ?bool $accepted = null ): void {
		if ( ! isset( $this->submissions[ $submission_id ] ) ) {
			return;
		}
		$key = $this->submissions[ $submission_id ]['key'] ?? null;
		foreach ( $this->submissions as $id => $entry ) {
			if ( $id === $submission_id || ( is_string( $key ) && ( $entry['key'] ?? null ) === $key ) ) {
				$entry['fault_code']   = 'runtime_handoff_invalid';
				$entry['fault_reason'] = $reason;
				if ( null !== $accepted ) {
					$entry['accepted'] = $accepted;
				}
				$this->submissions[ $id ] = $entry;
			}
		}
		$declaration = $this->submissions[ $submission_id ]['declaration'];
		$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
		$detail      = null !== $error ? RequestProtocolValidator::screen_exception_class( $error ) : null;
		$this->emit_failure( $stage, 'runtime_handoff_invalid', $reason, $detail, $target_type, $submission_id );
	}

	private function submission_fault_code( int $submission_id ): ?string {
		return $this->submissions[ $submission_id ]['fault_code'] ?? null;
	}

	/** @phpstan-impure */
	private function valid_handoff(): bool {
		return is_object( $this->handoff )
			&& is_string( $this->selected_root )
			&& RequestProtocolValidator::owned_by( $this->handoff, $this->selected_root )
			&& RequestProtocolValidator::exact_public_methods( $this->handoff, array( 'boot', 'register_target', 'release_source' ) );
	}

	private function valid_target_handle( object $handle ): bool {
		return is_string( $this->selected_root )
			&& RequestProtocolValidator::owned_by( $handle, $this->selected_root )
			&& RequestProtocolValidator::exact_public_methods( $handle, array( 'diagnostics', 'refresh', 'status' ) );
	}

	private function emit_failure( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ): void {
		if ( null === $this->failure_observer ) {
			return;
		}
		$screened = null !== $detail ? RequestProtocolValidator::screen_runtime_detail( $detail ) : null;
		try {
			( $this->failure_observer )( $stage, $code, $reason, $screened, $target_type, $submission_id );
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observer errors must never disrupt broker state or per-target failure containment.
		} catch ( Throwable ) {
		}
	}

	private function terminal( int $id, string $code ): void {
		if ( ! isset( $this->submissions[ $id ] ) ) {
			return;
		}
		$this->submissions[ $id ]['terminal_code'] = $code;
		$this->submissions[ $id ]['accepted']      = false;
	}

	/** @return array<string,mixed> */
	private function status( string $state, bool $accepted, bool $hooks, string $code, mixed $native = null ): array {
		return array(
			'state'                => $state,
			'declaration_accepted' => $accepted,
			'hooks_registered'     => $hooks,
			'code'                 => $code,
			'native'               => $native,
		);
	}

	/** @param array<string,mixed> $value */
	private function declaration_code( array $value ): ?string {
		return RequestProtocolValidator::declaration_code( $value );
	}

	/** @return array{accepted:false,code:string,source_handle:null} */
	private function release_failure( string $code ): array {
		return array(
			'accepted'      => false,
			'code'          => $code,
			'source_handle' => null,
		);
	}

	private function diagnose( string $code ): void {
		if ( self::MAX_DIAGNOSTICS === count( $this->diagnostics ) ) {
			array_shift( $this->diagnostics );
		}
		$this->diagnostics[] = array( 'code' => $code );
	}

	private function diagnose_once( string $code ): void {
		foreach ( $this->diagnostics as $diagnostic ) {
			if ( $code === $diagnostic['code'] ) {
				return;
			}
		}
		$this->diagnose( $code );
	}
}
