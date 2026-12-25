<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;

/** @internal Selected-runtime release-source wrapper. */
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
				return $this->invalid( 'invalid_configuration' );
			}
		}
		return $this->operate( 'list', array( $conditional, $asset_binding ) );
	}

	/** @return array<string,mixed> */
	public function inspect( string $release_id, string $expected_tag ): array {
		return RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 )
			? $this->operate( 'inspect', array( $release_id, $expected_tag ) )
			: $this->invalid( 'invalid_release' );
	}

	/** @return array<string,mixed> */
	public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array {
		return RequestProtocolValidator::opaque( $release_id, 191 ) && RequestProtocolValidator::opaque( $expected_tag, 191 ) && ( null === $expected_fingerprint || 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) )
			? $this->operate( 'acquire', array( $release_id, $expected_tag, $expected_fingerprint ) )
			: $this->invalid( 'invalid_release' );
	}

	/**
	 * @param list<mixed> $arguments
	 * @return array<string,mixed>
	 */
	private function operate( string $method, array $arguments ): array {
		$failure = $this->readiness();
		if ( null !== $failure ) {
			return $failure;
		}
		if ( 'list' !== $method && ! SelectedRuntimeState::direct_filesystem_available() ) {
			return $this->failure( new ReleaseFailure( 'filesystem_unsupported' ) );
		}
		$artifact = null;
		$cleanup  = 'not_applicable';
		try {
			$value   = $this->service->{$method}( ...$arguments );
			$cleanup = 'inspect' === $method ? 'complete' : 'not_applicable';
			if ( 'acquire' === $method ) {
				$candidate = is_array( $value ) ? ( $value['artifact'] ?? null ) : null;
				$artifact  = $candidate instanceof TemporaryArtifact ? $candidate : null;
				$cleanup   = 'failed';
				if ( ! is_array( $value ) || array_keys( $value ) !== array( 'inspection', 'artifact' ) || ! is_array( $value['inspection'] ) || null === $artifact ) {
					throw new ReleaseFailure( 'operation_failed', null, $cleanup );
				}
				$cleanup = 'retained';
			}
			if ( ! is_array( $value ) ) {
				throw new ReleaseFailure( 'operation_failed', null, $cleanup );
			}
			if ( null !== $this->readiness() ) {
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
				$cleanup = $this->discard( $artifact );
			}
			if ( $error instanceof ReleaseFailure ) {
				return $this->failure( new ReleaseFailure( $error->release_code, $error->retry_after, null !== $artifact ? $cleanup : $error->cleanup_status, null, null, null, $error->rejections, $error->fault ) );
			}
			return $this->failure( new ReleaseFailure( 'operation_failed', null, $cleanup ) );
		}
	}

	/** @return array<string,mixed>|null */
	private function readiness(): ?array {
		if ( $this->terminal_unavailable ) {
			return $this->failure( new ReleaseFailure( 'runtime_unavailable' ) );
		}
		$code = $this->state->release_readiness_code();
		return null === $code ? null : $this->failure( new ReleaseFailure( $code ) );
	}

	/** @return array<string,mixed> */
	private function failure( ReleaseFailure $failure ): array {
		if ( 'runtime_unavailable' === $failure->release_code ) {
			$this->terminal_unavailable = true;
		}
		$code    = $failure->release_code;
		$cleanup = $failure->cleanup_status;
		$retry   = $failure->retry_after;
		if ( ! ReleaseFailure::valid_code( $code ) || ! in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true ) || ( 'rate_limited' === $code ? null !== $retry && ( $retry < 1 || $retry > 86400 ) : null !== $retry ) ) {
			$code    = 'operation_failed';
			$retry   = null;
			$cleanup = in_array( $cleanup, array( 'not_applicable', 'complete', 'failed' ), true ) ? $cleanup : 'failed';
		}
		return self::envelope( false, $code, $cleanup, null, $retry, $code === $failure->release_code && array() !== $failure->rejections ? $failure->rejections : null, $failure->fault );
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

	/** @return array<string,mixed> */
	private function invalid( string $code ): array {
		return $this->failure( new ReleaseFailure( $this->terminal_unavailable || 'runtime_unavailable' === $this->state->release_readiness_code() ? 'runtime_unavailable' : $code ) );
	}

	private function discard( TemporaryArtifact $artifact ): string {
		try {
			return $artifact->discard() || $artifact->discard() ? 'complete' : 'failed';
		} catch ( \Throwable ) {
			return 'failed';
		}
	}
}
