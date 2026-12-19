<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RuntimeException;

require_once __DIR__ . '/SelectedRuntimeState.php';

/**
 * Internal parser, integrity verifier and deterministic selector for physical runtime copies.
 *
 * @internal RequestBroker remains the sole owner of intake and activation state.
 */
final class RuntimeCopySelector {

	public const FULL_REALPATH_CACHE_ENTRYPOINT_VERIFICATION = true;

	private const COPY_KEYS = array(
		'package_revision',
		'package_version',
		'php_floor',
		'runtime_file',
		'runtime_protocol',
		'wordpress_floor',
	);
	private const SHA256    = '/\A[a-f0-9]{64}\z/D';

	/** @var array{reason:string,detail:?string}|null */
	private ?array $last_failure = null;

	/** @return array{reason:string,detail:?string}|null */
	public function last_failure(): ?array {
		return $this->last_failure;
	}

	/** @return array{package_revision:string,package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string} */
	public function candidate( string $copy_file ): array {
		$this->last_failure = null;
		if ( 'runtime-copy.json' !== basename( $copy_file ) ) {
			$this->fail( 'candidate_filename_invalid', null, 'Invalid runtime copy.' );
		}
		if ( is_link( $copy_file ) ) {
			$this->fail( 'symlink_in_runtime', null, 'Invalid runtime copy.' );
		}
		$file = is_file( $copy_file ) ? realpath( $copy_file ) : false;
		$root = false === $file ? false : realpath( dirname( $file ) );
		if ( false === $file || false === $root ) {
			$this->fail( 'candidate_unreadable', null, 'Invalid runtime copy.' );
		}
		if ( $file !== $root . DIRECTORY_SEPARATOR . 'runtime-copy.json' ) {
			$this->fail( 'symlink_in_runtime', null, 'Invalid runtime copy.' );
		}
		try {
			$facts = json_decode( $this->read( $file ), true, 512, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			$this->fail( 'manifest_json_invalid', null, 'Invalid runtime copy.', $exception );
		}
		if (
			! is_array( $facts )
			|| array_is_list( $facts )
			|| ! $this->exact_keys( $facts, self::COPY_KEYS )
		) {
			$this->fail( 'manifest_keys_invalid', null, 'Invalid runtime copy.' );
		}
		if ( ! is_string( $facts['package_revision'] ) || 1 !== preg_match( self::SHA256, $facts['package_revision'] ) ) {
			$this->fail( 'package_revision_invalid', null, 'Invalid runtime copy.' );
		}
		if ( 'runtime.php' !== $facts['runtime_file'] ) {
			$this->fail( 'runtime_file_invalid', null, 'Invalid runtime copy.' );
		}
		if ( 15 !== $facts['runtime_protocol'] ) {
			$detail = is_int( $facts['runtime_protocol'] ) ? 'protocol ' . $facts['runtime_protocol'] . ', expected 15' : null;
			$this->fail( 'runtime_protocol_mismatch', $detail, 'Invalid runtime copy.' );
		}
		foreach ( array( 'package_version', 'php_floor', 'wordpress_floor' ) as $version_field ) {
			if ( ! is_string( $facts[ $version_field ] ) ) {
				$this->fail( 'manifest_version_invalid', $version_field, 'Invalid runtime copy.' );
			}
			try {
				$this->version( $facts[ $version_field ] );
			} catch ( RuntimeException $exception ) {
				$this->fail( 'manifest_version_invalid', $version_field, 'Invalid runtime version.', $exception );
			}
		}
		$source            = $root . DIRECTORY_SEPARATOR . 'src';
		$runtime_directory = $source . DIRECTORY_SEPARATOR . 'Runtime';
		foreach ( array( $source, $runtime_directory ) as $directory ) {
			if ( is_link( $directory ) ) {
				$this->fail( 'symlink_in_runtime', null, 'Invalid runtime source.' );
			}
			if ( ! is_dir( $directory ) ) {
				$this->fail( 'candidate_files_missing', null, 'Invalid runtime source.' );
			}
			if ( realpath( $directory ) !== $directory ) {
				$this->fail( 'symlink_in_runtime', null, 'Invalid runtime source.' );
			}
		}
		$this->regular_file( $root, 'bootstrap.php' );
		$manifest_path = $root . DIRECTORY_SEPARATOR . 'json-manifest.php';
		if ( file_exists( $manifest_path ) || is_link( $manifest_path ) ) {
			$this->regular_file( $root, 'json-manifest.php' );
		}
		$runtime = $this->regular_file( $root, 'runtime.php' );
		foreach (
			array(
				'src/Runtime/RequestBroker.php',
				'src/Runtime/RuntimeCopySelector.php',
				'src/Runtime/RequestProtocolValidator.php',
				'src/Runtime/SelectedRuntimeState.php',
			) as $bootstrap_file
		) {
			$this->regular_file( $root, $bootstrap_file );
		}
		return array(
			'package_revision' => $facts['package_revision'],
			'package_version'  => $facts['package_version'],
			'php_floor'        => $facts['php_floor'],
			'runtime_file'     => $runtime,
			'source_root'      => $root,
			'wordpress_floor'  => $facts['wordpress_floor'],
		);
	}

	/** @param array<string,mixed> $environment */
	public function valid_environment( array $environment ): bool {
		$this->last_failure = $this->environment_failure( $environment );
		return null === $this->last_failure;
	}

	/**
	 * @param array<string,mixed> $environment
	 * @return array{reason:string,detail:?string}|null
	 */
	private function environment_failure( array $environment ): ?array {
		if ( ! $this->exact_keys( $environment, array( 'php_version', 'runtime_protocol', 'wordpress_version' ) ) ) {
			return $this->failure( 'environment_keys_invalid' );
		}
		if ( 15 !== $environment['runtime_protocol'] ) {
			return $this->failure( 'runtime_protocol_mismatch', is_int( $environment['runtime_protocol'] ) ? 'protocol ' . $environment['runtime_protocol'] . ', expected 15' : null );
		}
		try {
			if ( ! is_string( $environment['php_version'] ) ) {
				return $this->failure( 'php_version_invalid' );
			}
			$this->php_version( $environment['php_version'] );
		} catch ( \Throwable ) {
			return $this->failure( 'php_version_invalid' );
		}
		try {
			if ( ! is_string( $environment['wordpress_version'] ) ) {
				return $this->failure( 'wp_version_invalid' );
			}
			$this->wordpress_version( $environment['wordpress_version'] );
			return null;
		} catch ( \Throwable ) {
			return $this->failure( 'wp_version_invalid' );
		}
	}

	/**
	 * @param list<array{package_revision:string,package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}> $candidates
	 * @param array<string,mixed> $environment
	 * @return array{package_revision:string,package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}
	 */
	public function select( array $candidates, array $environment ): array {
		$this->last_failure = null;
		if ( array() === $candidates ) {
			$this->fail( 'no_candidates', null, 'Invalid runtime environment.' );
		}
		$failure = $this->environment_failure( $environment );
		if ( null !== $failure ) {
			$this->fail( $failure['reason'], $failure['detail'], 'Invalid runtime environment.' );
		}
		$php_version       = $this->php_version( $environment['php_version'] );
		$wordpress_version = $this->wordpress_version( $environment['wordpress_version'] );
		$compatible        = array_values(
			array_filter(
				$candidates,
				fn ( array $candidate ): bool => $this->compare( $candidate['php_floor'], $php_version ) <= 0
					&& $this->compare( $candidate['wordpress_floor'], $wordpress_version ) <= 0
			)
		);
		if ( array() === $compatible ) {
			$php_ok = array_filter( $candidates, fn ( array $c ): bool => $this->compare( $c['php_floor'], $php_version ) <= 0 );
			$wp_ok  = array_filter( $candidates, fn ( array $c ): bool => $this->compare( $c['wordpress_floor'], $wordpress_version ) <= 0 );
			if ( array() === $php_ok ) {
				$this->fail( 'php_floor_unmet', 'php ' . $php_version . ', required ' . $this->minimum_floor( $candidates, 'php_floor' ), 'No compatible runtime.' );
			}
			if ( array() === $wp_ok ) {
				$this->fail( 'wp_floor_unmet', 'wp ' . $wordpress_version . ', required ' . $this->minimum_floor( $candidates, 'wordpress_floor' ), 'No compatible runtime.' );
			}
			$this->fail( 'environment_floors_unmet', null, 'No compatible runtime.' );
		}
		usort(
			$compatible,
			function ( array $left, array $right ): int {
				$comparison = $this->compare( $right['package_version'], $left['package_version'] );
				return 0 !== $comparison ? $comparison : strcmp( $left['source_root'], $right['source_root'] );
			}
		);
		$highest = array_filter(
			$compatible,
			fn ( array $candidate ): bool => 0 === $this->compare( $candidate['package_version'], $compatible[0]['package_version'] )
		);
		if ( 1 !== count( array_unique( array_column( $highest, 'package_revision' ) ) ) ) {
			$this->fail( 'revision_conflict', 'version ' . $compatible[0]['package_version'], 'Equal runtime versions disagree.' );
		}
		return $compatible[0];
	}

	/** Revalidates the winning runtime entrypoint immediately before require without hashing source files. */
	public function verify_selected_entrypoint( string $source_root, string $runtime_file ): string {
		$this->last_failure = null;
		clearstatcache( true );
		$actual_root = realpath( $source_root );
		if ( is_link( $source_root ) || ( false !== $actual_root && '' !== $source_root && ! hash_equals( $source_root, $actual_root ) ) ) {
			$this->fail( 'symlink_in_runtime', null, 'Invalid runtime source.' );
		}
		if ( '' === $source_root || ! is_dir( $source_root ) || false === $actual_root ) {
			$this->fail( 'candidate_unreadable', null, 'Invalid runtime source.' );
		}
		$expected    = $source_root . DIRECTORY_SEPARATOR . 'runtime.php';
		$actual_file = realpath( $runtime_file );
		if ( ! hash_equals( $expected, $runtime_file ) ) {
			$this->fail( 'runtime_file_invalid', null, 'Invalid runtime source.' );
		}
		if ( is_link( $runtime_file ) || ( false !== $actual_file && ! hash_equals( $expected, $actual_file ) ) ) {
			$this->fail( 'symlink_in_runtime', null, 'Invalid runtime source.' );
		}
		if ( ! is_file( $runtime_file ) || false === $actual_file ) {
			$this->fail( 'candidate_unreadable', null, 'Invalid runtime source.' );
		}

		return $actual_file;
	}

	private function regular_file( string $root, string $relative ): string {
		if ( '' === $relative || str_contains( $relative, "\0" ) || str_starts_with( $relative, '/' ) || preg_match( '#(?:\\A|/)\.\.(?:/|\\z)#', $relative ) ) {
			$this->fail( 'candidate_files_missing', null, 'Invalid runtime source.' );
		}
		$expected = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		$actual   = realpath( $expected );
		if ( is_link( $expected ) || ( false !== $actual && $actual !== $expected ) ) {
			$this->fail( 'symlink_in_runtime', null, 'Invalid runtime source.' );
		}
		if ( ! is_file( $expected ) || false === $actual ) {
			$this->fail( 'candidate_files_missing', null, 'Invalid runtime source.' );
		}

		return $actual;
	}

	private function php_version( string $value ): string {
		$normalized = SelectedRuntimeState::normalize_php_version( $value );
		if ( null === $normalized ) {
			throw new RuntimeException( 'Invalid runtime version.' );
		}
		$this->version( $normalized );
		return $normalized;
	}

	private function wordpress_version( string $value ): string {
		$normalized = SelectedRuntimeState::normalize_word_press_version( $value );
		if ( null === $normalized ) {
			throw new RuntimeException( 'Invalid runtime version.' );
		}
		$this->version( $normalized );
		return $normalized;
	}

	/** @return array{core:list<string>,prerelease:list<string>} */
	private function version( string $value ): array {
		$pattern = '/\Av?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
			. '(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?'
			. '(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D';
		if ( ! preg_match( $pattern, $value, $match ) ) {
			throw new RuntimeException( 'Invalid runtime version.' );
		}
		$prerelease = isset( $match[4] ) ? explode( '.', $match[4] ) : array();
		foreach ( $prerelease as $identifier ) {
			if ( preg_match( '/\A[0-9]+\z/D', $identifier ) && ! preg_match( '/\A(?:0|[1-9]\d*)\z/D', $identifier ) ) {
				throw new RuntimeException( 'Invalid runtime version.' );
			}
		}
		return array(
			'core'       => array( $match[1], $match[2], $match[3] ),
			'prerelease' => $prerelease,
		);
	}

	private function compare( string $left, string $right ): int {
		$left  = $this->version( $left );
		$right = $this->version( $right );
		foreach ( array( 0, 1, 2 ) as $index ) {
			$comparison = strlen( $left['core'][ $index ] ) <=> strlen( $right['core'][ $index ] );
			if ( 0 === $comparison ) {
				$comparison = strcmp( $left['core'][ $index ], $right['core'][ $index ] );
			}
			if ( 0 !== $comparison ) {
				return $comparison;
			}
		}
		if ( array() === $left['prerelease'] || array() === $right['prerelease'] ) {
			if ( array() === $left['prerelease'] ) {
				return array() === $right['prerelease'] ? 0 : 1;
			}
			return -1;
		}
		$prerelease_length = max( count( $left['prerelease'] ), count( $right['prerelease'] ) );
		for ( $index = 0; $index < $prerelease_length; ++$index ) {
			if ( ! isset( $left['prerelease'][ $index ] ) ) {
				return -1;
			}
			if ( ! isset( $right['prerelease'][ $index ] ) ) {
				return 1;
			}
			$a = $left['prerelease'][ $index ];
			$b = $right['prerelease'][ $index ];
			if ( $a === $b ) {
				continue;
			}
			$a_numeric = 1 === preg_match( '/\A[0-9]+\z/D', $a );
			$b_numeric = 1 === preg_match( '/\A[0-9]+\z/D', $b );
			if ( $a_numeric && $b_numeric ) {
				$comparison = strlen( $a ) <=> strlen( $b );
				return 0 !== $comparison ? $comparison : strcmp( $a, $b );
			}
			if ( $a_numeric !== $b_numeric ) {
				return $a_numeric ? -1 : 1;
			}
			return strcmp( $a, $b );
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $value
	 * @param list<string> $keys
	 */
	private function exact_keys( array $value, array $keys ): bool {
		return array_keys( $value ) === $keys;
	}

	private function read( string $file ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only trusted local runtime metadata bytes before WordPress bootstrap; this is not a remote request.
		$content = file_get_contents( $file );
		if ( false === $content ) {
			$this->fail( 'candidate_unreadable', null, 'Unreadable runtime copy.' );
		}
		return $content;
	}

	/**
	 * @param non-empty-list<array{package_revision:string,package_version:string,php_floor:string,runtime_file:string,source_root:string,wordpress_floor:string}> $candidates
	 * @param 'php_floor'|'wordpress_floor' $key
	 */
	private function minimum_floor( array $candidates, string $key ): string {
		$lowest = $candidates[0][ $key ];
		foreach ( $candidates as $candidate ) {
			if ( 0 > $this->compare( $candidate[ $key ], $lowest ) ) {
				$lowest = $candidate[ $key ];
			}
		}
		return $lowest;
	}

	/** @return array{reason:string,detail:?string} */
	private function failure( string $reason, ?string $detail = null ): array {
		return array(
			'reason' => $reason,
			'detail' => $detail,
		);
	}

	private function fail( string $reason, ?string $detail = null, string $message = 'Invalid runtime source.', ?\Throwable $previous = null ): never {
		$this->last_failure = $this->failure( $reason, $detail );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries fixed internal failure literals rather than an HTML response; escaping would alter the failure contract.
		throw new RuntimeException( $message, 0, $previous );
	}
}
