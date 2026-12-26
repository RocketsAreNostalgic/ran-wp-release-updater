<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;

/** @internal Selected-runtime release-source wrapper enforcing readiness, filesystem, redaction, and artifact-cleanup invariants. */
final class ReleaseSource {

	private bool $terminal_unavailable = false;

	public function __construct( private object $service, private SelectedRuntimeState $state ) {}

	/**
	 * @param array<string,mixed> $conditional
	 * @return array<string,mixed>
	 */
	public function list( array $conditional = array(), bool $asset_binding = false ): array {
		foreach ( $conditional as $key => $value ) {
			if ( ( 'etag' !== $key && 'last_modified' !== $key ) || ( null !== $value && ! is_string( $value ) ) ) {
				return $this->fail_code( 'invalid_configuration', true );
			}
		}
		return $this->operate( 'list', array( $conditional, $asset_binding ) );
	}

	/** @return array<string,mixed> */
	public function inspect( string $release_id, string $expected_tag ): array {
		return RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 )
			? $this->operate( 'inspect', array( $release_id, $expected_tag ) )
			: $this->fail_code( 'invalid_release', true );
	}

	/** @return array<string,mixed> */
	public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
		return RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 ) && ( null === $expected_fingerprint || 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) )
			? $this->operate( 'acquire', array( $release_id, $expected_tag, $expected_fingerprint ) )
			: $this->fail_code( 'invalid_release', true );
	}

	/**
	 * @param list<mixed> $arguments
	 * @return array<string,mixed>
	 */
	private function operate( string $method, array $arguments ): array {
		$readiness = $this->readiness_code();
		if ( null !== $readiness ) {
			return $this->fail_code( $readiness );
		}
		if ( 'list' !== $method && ! SelectedRuntimeState::direct_filesystem_available() ) {
			return $this->fail_code( 'filesystem_unsupported' );
		}
		$artifact = null;
		$cleanup  = 'not_applicable';
		try {
			$value   = $this->service->{$method}( ...$arguments );
			$cleanup = 'inspect' === $method ? 'complete' : 'not_applicable';
			if ( 'acquire' === $method ) {
				$artifact = is_array( $value ) && ( $value['artifact'] ?? null ) instanceof TemporaryArtifact ? $value['artifact'] : null;
				$cleanup  = 'failed';
				if ( ! is_array( $value ) || array_keys( $value ) !== array( 'inspection', 'artifact' ) || ! is_array( $value['inspection'] ) || null === $artifact ) {
					throw new ReleaseFailure( 'operation_failed', null, $cleanup );
				}
				$cleanup = 'retained';
			}
			if ( ! is_array( $value ) ) {
				throw new ReleaseFailure( 'operation_failed', null, $cleanup );
			}
			if ( null !== $this->readiness_code() ) {
				throw new ReleaseFailure( 'runtime_unavailable', null, $cleanup );
			}
			$code = match ( $method ) {
				'list'    => ( $value['not_modified'] ?? false ) ? 'releases_not_modified' : 'releases_listed',
				'inspect' => 'release_inspected',
				'acquire' => 'release_acquired',
			};
			return self::envelope( true, $code, $cleanup, $value );
		} catch ( \Throwable $error ) {
			if ( null !== $artifact ) {
				try {
					$cleanup = $artifact->discard() || $artifact->discard() ? 'complete' : 'failed';
				} catch ( \Throwable ) {
					$cleanup = 'failed';
				}
			}
			return $error instanceof ReleaseFailure
				? $this->failure( $error->release_code, null !== $artifact ? $cleanup : $error->cleanup_status, $error->retry_after, $error->rejections, $error->fault )
				: $this->failure( 'operation_failed', $cleanup );
		}
	}

	private function readiness_code(): ?string {
		return $this->terminal_unavailable ? 'runtime_unavailable' : $this->state->release_readiness_code();
	}

	/** @return array<string,mixed> */
	private function fail_code( string $code, bool $prefer_unavailable = false ): array {
		return $this->failure( $prefer_unavailable && 'runtime_unavailable' === $this->readiness_code() ? 'runtime_unavailable' : $code, 'not_applicable' );
	}

	/**
	 * @param list<array{reason:string,detail:?string}> $rejections
	 * @param array<string,mixed>|null                  $fault
	 * @return array<string,mixed>
	 */
	private function failure( string $code, string $cleanup, ?int $retry = null, array $rejections = array(), ?array $fault = null ): array {
		if ( 'runtime_unavailable' === $code ) {
			$this->terminal_unavailable = true;
		}
		$valid_cleanup = in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true );
		$original_code = $code;
		if ( ! ReleaseFailure::valid_code( $code ) || ! $valid_cleanup || ( 'rate_limited' === $code ? null !== $retry && ( $retry < 1 || $retry > 86400 ) : null !== $retry ) ) {
			$code    = 'operation_failed';
			$retry   = null;
			$cleanup = $valid_cleanup ? $cleanup : 'failed';
		}
		return self::envelope( false, $code, $cleanup, null, $retry, $code === $original_code && array() !== $rejections ? $rejections : null, $fault );
	}

	/**
	 * @param array<string,mixed>|null                       $value
	 * @param list<array{reason:string,detail:?string}>|null $rejections
	 * @param array<string,mixed>|null                       $fault
	 * @return array<string,mixed>
	 */
	private static function envelope( bool $ok, string $code, string $cleanup, ?array $value = null, ?int $retry = null, ?array $rejections = null, ?array $fault = null ): array {
		return array(
			'ok'             => $ok,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => $retry,
			'cleanup_status' => $cleanup,
			'rejections'     => $rejections,
			'fault'          => $fault,
		);
	}
}
