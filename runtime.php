<?php

/**
 * Selected-root production kernel.
 *
 * Composer autoload order cannot decide ownership when multiple physical
 * copies exist. The broker selects the root first; this entrypoint then loads
 * every lifecycle symbol from that root or fails closed if a loser already
 * defined one.
 */

declare(strict_types=1);
$ran_wp_release_updater_runtime_files = array(
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\ArchiveSafety' => 'src/Dependency/ArchiveSafety.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\FailureText'   => 'src/Dependency/FailureText.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\TargetWorkingCopy' => 'src/Dependency/TargetWorkingCopy.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\InvalidRepositoryPathException' => 'src/Dependency/InvalidRepositoryPathException.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\RepositoryRelativePath' => 'src/Dependency/RepositoryRelativePath.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\PackageDirectory' => 'src/Dependency/PackageDirectory.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\RegularFileStat' => 'src/Dependency/RegularFileStat.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressHeaders' => 'src/Dependency/WordPressHeaders.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\RuntimeVersion' => 'src/Dependency/RuntimeVersion.php',
	'RAN\\WPReleaseUpdater\\V1\\Dependency\\PluginFileIdentifier' => 'src/Dependency/PluginFileIdentifier.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\CanonicalUpdateUri' => 'src/Contract/CanonicalUpdateUri.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\IdentityDescriptor' => 'src/Contract/IdentityDescriptor.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\ProspectiveReleaseInspection' => 'src/Contract/ProspectiveReleaseInspection.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseVersion'  => 'src/Contract/ReleaseVersion.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseRejection' => 'src/Contract/ReleaseRejection.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\AutomaticEligibility' => 'src/Contract/AutomaticEligibility.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\ValidatedPackage' => 'src/Archive/ValidatedPackage.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\FileCustody'      => 'src/Archive/FileCustody.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\TemporaryArtifact' => 'src/Archive/TemporaryArtifact.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\ArchiveScanResult' => 'src/Archive/ArchiveScanResult.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\ArchiveScanner'   => 'src/Archive/ArchiveScanner.php',
	'RAN\\WPReleaseUpdater\\V1\\Archive\\PackageIdentityValidator' => 'src/Archive/PackageIdentityValidator.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\InstalledPackageResolver' => 'src/WordPress/InstalledPackageResolver.php',
	'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseAdapter'  => 'src/Contract/ReleaseAdapter.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\WordPressUpdaterLock' => 'src/WordPress/WordPressUpdaterLock.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\OwnedArchiveStore' => 'src/WordPress/OwnedArchiveStore.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\PendingInstallState' => 'src/WordPress/PendingInstallState.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\ExactInstallInvocation' => 'src/WordPress/ExactInstallInvocation.php',
	'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater' => 'src/WordPress/NativePackageUpdater.php',
	'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure'   => 'src/Runtime/ReleaseFailure.php',
	'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseSource'    => 'src/Runtime/ReleaseSource.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyService' => 'src/Provider/ReleaseCustodyService.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyAdapter' => 'src/Provider/ReleaseCustodyAdapter.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseReadUnavailable' => 'src/Provider/GitHub/GitHubReleaseReadUnavailable.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubApiClient' => 'src/Provider/GitHub/GitHubApiClient.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubArtifactCustodyFailure' => 'src/Provider/GitHub/GitHubArtifactCustodyFailure.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubArtifactStore' => 'src/Provider/GitHub/GitHubArtifactStore.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubCredentialResolver' => 'src/Provider/GitHub/GitHubCredentialResolver.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseService' => 'src/Provider/GitHub/GitHubReleaseService.php',
	'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseAdapter' => 'src/Provider/GitHub/GitHubReleaseAdapter.php',
);

$ran_wp_release_updater_runtime_root = realpath( __DIR__ );
if ( ! is_string( $ran_wp_release_updater_runtime_root ) ) {
	throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
}

foreach ( $ran_wp_release_updater_runtime_files as $ran_wp_release_updater_runtime_class => $ran_wp_release_updater_runtime_relative ) {
	$ran_wp_release_updater_runtime_file     = $ran_wp_release_updater_runtime_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $ran_wp_release_updater_runtime_relative );
	$ran_wp_release_updater_runtime_expected = realpath( $ran_wp_release_updater_runtime_file );
	if (
		is_link( $ran_wp_release_updater_runtime_file )
		|| ( is_file( $ran_wp_release_updater_runtime_file ) && is_string( $ran_wp_release_updater_runtime_expected ) && ! hash_equals( $ran_wp_release_updater_runtime_file, $ran_wp_release_updater_runtime_expected ) )
	) {
		throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 101 );
	}
	if ( ! is_file( $ran_wp_release_updater_runtime_file ) || ! is_string( $ran_wp_release_updater_runtime_expected ) ) {
		throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
	}
	if ( class_exists( $ran_wp_release_updater_runtime_class, false ) || interface_exists( $ran_wp_release_updater_runtime_class, false ) ) {
		$ran_wp_release_updater_runtime_loaded = ( new ReflectionClass( $ran_wp_release_updater_runtime_class ) )->getFileName();
		$ran_wp_release_updater_runtime_actual = is_string( $ran_wp_release_updater_runtime_loaded ) ? realpath( $ran_wp_release_updater_runtime_loaded ) : false;
		if (
			! is_string( $ran_wp_release_updater_runtime_actual )
			|| ! hash_equals( $ran_wp_release_updater_runtime_expected, $ran_wp_release_updater_runtime_actual )
		) {
			throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 103 );
		}
		continue;
	}
	require_once $ran_wp_release_updater_runtime_expected;
}

unset(
	$ran_wp_release_updater_runtime_actual,
	$ran_wp_release_updater_runtime_class,
	$ran_wp_release_updater_runtime_expected,
	$ran_wp_release_updater_runtime_file,
	$ran_wp_release_updater_runtime_files,
	$ran_wp_release_updater_runtime_loaded,
	$ran_wp_release_updater_runtime_relative,
	$ran_wp_release_updater_runtime_root
);

$ran_wp_release_updater_broker_origin = static function ( mixed $broker, mixed $provenance ): bool {
	if ( ! is_object( $broker ) || ! is_array( $provenance ) || ( $provenance['broker'] ?? null ) !== $broker || ( $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null ) !== $broker ) {
		return false;
	}
	try {
		$source = ( new ReflectionClass( $broker ) )->getFileName();
		$source = is_string( $source ) ? realpath( $source ) : false;
	} catch ( Throwable ) {
		return false;
	}
	if ( ! is_string( $source ) || ( $provenance['source'] ?? null ) !== $source || 'RequestBroker.php' !== basename( $source ) ) {
		return false;
	}
	$root = realpath( dirname( $source, 3 ) );
	return is_string( $root ) && ( $provenance['root'] ?? null ) === $root && realpath( $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Runtime' . DIRECTORY_SEPARATOR . 'RequestBroker.php' ) === $source;
};

$ran_wp_release_updater_runtime_failure_observer = $ran_wp_release_updater_emit_failure ?? null;
$ran_wp_release_updater_emit_runtime_failure     = $ran_wp_release_updater_runtime_failure_observer instanceof Closure
	? static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ) use ( $ran_wp_release_updater_runtime_failure_observer ): void {
		$screened = null !== $detail ? \RAN\WPReleaseUpdater\V1\Dependency\FailureText::strict( $detail, 120 ) : null;
		try {
			$ran_wp_release_updater_runtime_failure_observer( $stage, $code, $reason, $screened, $target_type, $submission_id );
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Observer errors must never disrupt runtime composition or release-source creation.
		} catch ( Throwable ) {
		}
	}
	: null;

/* The sealed catalog is deliberately local to this selected runtime. */
$ran_wp_release_updater_provider_catalog = array(
	'github' => array(
		'native'                => static function ( array $d, array $resolved, Closure $header_loader, string $identity, int $network_id, mixed $selected_runtime_state ): array {
			return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseAdapter::compose_from_declaration( $d, $resolved, $header_loader, $identity, network_id: $network_id, selected_runtime_state: $selected_runtime_state );
		},
		'release'               => static function ( array $d, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState $state ): object {
			$service = \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService::from_release_declaration( $d, $state );
			return new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource( $service, $state, array_key_exists( 'rejection_reasons', $d ) && true === $d['rejection_reasons'] );
		},
		'invalid_release_field' => static function ( array $d ): ?string {
			return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService::invalid_release_field( $d );
		},
		'effective_uri'         => static function ( array $d ): ?string {
			return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService::effective_declaration_uri( $d );
		},
	),
);

return new class(
	$GLOBALS['ran_wp_release_updater_v1_broker'] ?? null,
	$GLOBALS['ran_wp_release_updater_v1_broker_provenance'] ?? null,
	$ran_wp_release_updater_selected_state ?? null,
	$ran_wp_release_updater_provider_catalog,
	$ran_wp_release_updater_broker_origin,
	$ran_wp_release_updater_emit_runtime_failure,
) {
	/** @var array<string,array{declaration:array<string,mixed>,handle:object}> */
	private array $targets = array();
	private ?int $network_id;

	/** @param array<string,array{native:Closure,release:Closure,invalid_release_field?:Closure,effective_uri?:Closure}> $provider_catalog */
	public function __construct( private mixed $broker, private mixed $broker_provenance, private mixed $selected_runtime_state, private array $provider_catalog, private Closure $broker_origin, private ?Closure $emit_failure ) {
		$this->network_id = $this->network_id();
	}
	private function live(): bool {
		if (
			! ( $this->broker_origin )( $this->broker, $this->broker_provenance )
			||
			! $this->broker instanceof \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker
			|| ( $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null ) !== $this->broker
			|| ! is_callable( array( $this->broker, 'protocol_version' ) )
			|| ! is_callable( array( $this->broker, 'diagnostics' ) )
			|| 13 !== $this->broker->protocol_version()
		) {
			return false;
		}
		$diagnostics = $this->broker->diagnostics();
		return in_array( $diagnostics['state'] ?? null, array( 'activating', 'active' ), true );
	}
	/**
	 * @param array<string,mixed> $environment
	 * @param list<array<string,mixed>> $submissions
	 * @return array<string,mixed>
	 */
	public function boot( array $environment, array $submissions ): array {
		if ( ! $this->live() ) {
			throw new RuntimeException( 'Inactive runtime handoff.', 201 );
		}
		$results = array();
		foreach ( $submissions as $submission ) {
			$results[] = $this->register_target( $submission );
		}
		return array(
			'accepted' => true,
			'code'     => 'runtime_active',
			'results'  => $results,
		);
	}
	/**
	 * @param array<string,mixed> $submission
	 * @return array<string,mixed>
	 */
	public function register_target( array $submission ): array {
		if ( ! $this->live() ) {
			throw new RuntimeException( 'Inactive runtime handoff.', 201 );
		}
		$id = $submission['submission_id'] ?? 0;
		$d  = $submission['declaration'] ?? null;
		if ( ! is_int( $id ) || 0 >= $id || ! is_array( $d ) ) {
			throw new RuntimeException( 'Invalid target submission.', 202 );
		}
		$target_type = in_array( $d['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $d['target_type'] : null;
		if ( null === $this->network_id ) {
			$this->emit( 'target_composition', 'runtime_environment_invalid', 'network_id_invalid', null, $target_type, $id );
			return $this->failure( $id, 'runtime_environment_invalid' );
		}
		try {
			$installed = new \RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver(
				defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
				is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ? $GLOBALS['wp_plugin_paths'] : array(),
				is_array( $GLOBALS['wp_theme_directories'] ?? null ) ? array_values( $GLOBALS['wp_theme_directories'] ) : array(),
			);
			$resolved  = $installed->resolve_location( $d );
			if ( 'installed_location_verified' !== ( $resolved['code'] ?? null ) ) {
				return $this->failure( $id, is_string( $resolved['code'] ?? null ) ? $resolved['code'] : 'installed_file_invalid' );
			}
			$type             = $d['target_type'];
			$resolved_file    = $resolved['file'];
			$canonical_file   = $resolved['canonical_file'];
			$containment_root = $resolved['containment_root'];
			$header_loader    = static fn (): array => $installed->read_headers( $resolved_file, $type, $canonical_file, $containment_root );
			$identity         = $resolved['installed_package_identity'];
			$key              = hash(
				'sha256',
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
				json_encode(
					array(
						'network_id'                 => $this->network_id,
						'target_type'                => $type,
						'installed_package_identity' => $identity,
					),
					JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				)
			);
			if ( isset( $this->targets[ $key ] ) ) {
				$target = $this->targets[ $key ];
				if ( $this->same_declaration( $target['declaration'], $d ) ) {
					return $this->accepted( $id, 'target_duplicate', $key, $target['handle'] );
				}
				return $this->failure( $id, 'target_declaration_conflict' );
			}
			$has_custom_source = isset( $d['source'] ) && is_array( $d['source'] );
			$provider          = $has_custom_source
				? static function ( array $declaration, array $resolved_target, Closure $loader, string $pkg_identity, int $net_id, mixed $state ): array {
					return \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter::compose_from_declaration( $declaration, $resolved_target, $loader, $pkg_identity, $net_id, $state );
				}
				: ( $this->provider_catalog[ $d['provider_code'] ?? '' ]['native'] ?? null );
			if ( ! $provider instanceof Closure ) {
				return $this->failure( $id, 'unsupported_provider' );
			}
			if (
				is_object( $this->selected_runtime_state )
				&& is_callable( array( $this->selected_runtime_state, 'operation_started' ) )
				&& true === $this->selected_runtime_state->operation_started( $type )
			) {
				$handle                = $this->deferred_handle();
				$this->targets[ $key ] = array(
					'declaration' => $d,
					'handle'      => $handle,
				);
				return $this->accepted( $id, 'declaration_deferred_operation_started', $key, $handle );
			}
			$target_state = is_object( $this->selected_runtime_state )
				&& is_callable( array( $this->selected_runtime_state, 'for_target' ) )
				? $this->selected_runtime_state->for_target( $key )
				: $this->selected_runtime_state;
			$composition  = $provider( $d, $resolved, $header_loader, $identity, $this->network_id, $target_state );
		} catch ( Throwable $error ) {
			$this->emit( 'target_composition', 'target_composition_failed', 'target_composition_threw', $this->exception_class( $error ), $target_type, $id );
			return $this->failure( $id, 'target_composition_failed' );
		}
		$native = is_array( $composition ) ? ( $composition['native'] ?? null ) : null;
		if ( ! $native instanceof \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater ) {
			$code = is_string( $composition['code'] ?? null ) ? $composition['code'] : 'target_composition_failed';
			if ( 'target_composition_failed' === $code ) {
				$this->emit( 'target_composition', $code, $this->composition_failure_reason( $d ), null, $target_type, $id );
			}
			return $this->failure( $id, $code );
		}
		$broker_live           = fn (): bool => $this->live();
		$handle                = new class( $native, $broker_live, $target_state ) {
			public function __construct( private object $native, private Closure $broker_live, private mixed $selected_runtime_state ) {
			}
			private function live(): bool {
				return ( $this->broker_live )()
					&& ( ! is_object( $this->selected_runtime_state )
						|| ! is_callable( array( $this->selected_runtime_state, 'broker_is_live' ) )
						|| true === $this->selected_runtime_state->broker_is_live() );
			}
			/** @return array<string,mixed> */
			public function status(): array {
				if ( ! is_callable( array( $this->native, 'status' ) ) ) {
					throw new RuntimeException( 'Invalid native handle.' );
				}
				if ( $this->live() ) {
					return array(
						'state'                => 'active',
						'declaration_accepted' => true,
						'hooks_registered'     => true,
						'code'                 => 'target_active',
						'native'               => $this->native->status(),
					);
				}
				return array(
					'state'                => 'inactive',
					'declaration_accepted' => true,
					'hooks_registered'     => true,
					'code'                 => $this->liveness_code(),
					'native'               => $this->native->status(),
				);
			}
			/** @return array{state:string,diagnostics:array<array{code:string}>} */
			public function diagnostics(): array {
				if ( ! $this->live() ) {
					return array(
						'state'       => 'inactive',
						'diagnostics' => array( array( 'code' => $this->liveness_code() ) ),
					);
				}
				if ( ! is_callable( array( $this->native, 'diagnostics' ) ) ) {
					throw new RuntimeException( 'Invalid native handle.' );
				}
				return array(
					'state'       => 'active',
					'diagnostics' => array_map( static fn( string $code ): array => array( 'code' => $code ), $this->native->diagnostics() ),
				);
			}
			public function refresh(): bool {
				if ( ! $this->live() ) {
					return false;
				}
				if ( ! is_callable( array( $this->native, 'refresh' ) ) ) {
					throw new RuntimeException( 'Invalid native handle.' );
				}
				return $this->native->refresh();
			}
			private function liveness_code(): string {
				if ( is_object( $this->selected_runtime_state ) && is_callable( array( $this->selected_runtime_state, 'liveness_code' ) ) ) {
					$code = $this->selected_runtime_state->liveness_code();
					if ( is_string( $code ) ) {
						return $code;
					}
				}
				return 'runtime_handoff_invalid';
			}
		};
		$this->targets[ $key ] = array(
			'declaration' => $d,
			'handle'      => $handle,
		);
		return $this->accepted( $id, 'target_active', $key, $handle );
	}
	/**
	 * @param array<string,mixed> $declaration
	 * @return array{accepted:bool,code:string,source_handle:object|null}
	 */
	public function release_source( array $declaration ): array {
		$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
		if ( ! $this->live() ) {
			$this->emit( 'release_source', 'runtime_unavailable', 'runtime_not_live', null, $target_type );
			return $this->release_failure( 'runtime_unavailable' );
		}
		$state = $this->selected_runtime_state;
		if ( ! $state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState ) {
			$this->emit( 'release_source', 'runtime_unavailable', 'runtime_not_live', null, $target_type );
			return $this->release_failure( 'runtime_unavailable' );
		}
		$readiness = $state->release_readiness_code();
		if ( null !== $readiness ) {
			$this->emit( 'release_source', $readiness, $readiness, null, $target_type );
			return $this->release_failure( $readiness );
		}
		$has_custom_source = isset( $declaration['source'] ) && is_array( $declaration['source'] );
		$compose           = $has_custom_source
			? static function ( array $d, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState $runtime_state ): object {
				$service = \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::from_release_declaration( $d, $runtime_state );
				return new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource( $service, $runtime_state, array_key_exists( 'rejection_reasons', $d ) && true === $d['rejection_reasons'] );
			}
			: ( $this->provider_catalog[ $declaration['provider_code'] ?? '' ]['release'] ?? null );
		if ( ! $compose instanceof Closure ) {
			$this->emit( 'release_source', 'provider_unavailable', 'unsupported_provider', null, $target_type );
			return $this->release_failure( 'provider_unavailable' );
		}
		try {
			$source = $compose( $declaration, $state );
		} catch ( \InvalidArgumentException ) {
			$field_checker = $has_custom_source
				? static fn ( array $d ): ?string => \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::invalid_release_field( $d )
				: ( $this->provider_catalog[ $declaration['provider_code'] ?? '' ]['invalid_release_field'] ?? null );
			$field         = $field_checker instanceof Closure ? $field_checker( $declaration ) : null;
			$this->emit( 'release_source', 'invalid_configuration', 'release_declaration_invalid', is_string( $field ) ? $field : null, $target_type );
			return $this->release_failure( 'invalid_configuration' );
		} catch ( Throwable $error ) {
			$raw_wp = $GLOBALS['wp_version'] ?? null;
			if ( ! is_string( $raw_wp ) || null === \RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::wordpress( $raw_wp ) ) {
				$reason = 'wp_version_invalid';
				$detail = null;
			} elseif ( null === \RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::php( PHP_VERSION ) ) {
				$reason = 'php_version_invalid';
				$detail = null;
			} else {
				$reason = 'release_source_composition_threw';
				$detail = $this->exception_class( $error );
			}
			$this->emit( 'release_source', 'runtime_unavailable', $reason, $detail, $target_type );
			return $this->release_failure( 'runtime_unavailable' );
		}
		if ( $source instanceof \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource ) {
			return array(
				'accepted'      => true,
				'code'          => 'release_source_ready',
				'source_handle' => $source,
			);
		}
		$this->emit( 'release_source', 'runtime_unavailable', 'release_source_composition_failed', null, $target_type );
		return $this->release_failure( 'runtime_unavailable' );
	}
	/** @param array<string,mixed> $declaration */
	private function composition_failure_reason( array $declaration ): string {
		if ( ! is_object( $GLOBALS['wpdb'] ?? null ) ) {
			return 'wpdb_unavailable';
		}
		if ( ! function_exists( 'add_filter' ) ) {
			return 'wordpress_hooks_unavailable';
		}
		$raw_wp = $GLOBALS['wp_version'] ?? null;
		if ( ! is_string( $raw_wp ) || null === \RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::wordpress( $raw_wp ) ) {
			return 'wp_version_invalid';
		}
		if ( null === \RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion::php( PHP_VERSION ) ) {
			return 'php_version_invalid';
		}
		if ( ( null === ( $declaration['native_mutation_begin'] ?? null ) ) !== ( null === ( $declaration['native_mutation_complete'] ?? null ) )
			|| ( null === ( $declaration['operation_guard'] ?? null ) && null !== ( $declaration['native_mutation_begin'] ?? null ) ) ) {
			return 'mutation_callbacks_invalid';
		}
		return 'target_composition_failed';
	}
	private function exception_class( Throwable $error ): ?string {
		if ( null === $this->emit_failure ) {
			return null;
		}
		$class = $error::class;
		if ( str_contains( $class, "\0" ) || str_contains( $class, '@' ) ) {
			return 'anonymous';
		}
		$separator = strrpos( $class, '\\' );
		$short     = false === $separator ? $class : substr( $class, $separator + 1 );
		return '' !== $short && 120 >= strlen( $short ) && strspn( $short, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_' ) === strlen( $short )
			? \RAN\WPReleaseUpdater\V1\Dependency\FailureText::strict( $short, 120 )
			: null;
	}
	private function emit( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ): void {
		if ( null !== $this->emit_failure ) {
			( $this->emit_failure )( $stage, $code, $reason, $detail, $target_type, $submission_id );
		}
	}
	/** @return array{accepted:false,code:string,source_handle:null} */
	private function release_failure( string $code ): array {
		return array(
			'accepted'      => false,
			'code'          => $code,
			'source_handle' => null,
		); }
	private function network_id(): ?int {
		try {
			$network_id = function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1;
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $network_id ) && 0 < $network_id ? $network_id : null;
	}
	/**
	 * @param array<string,mixed> $first
	 * @param array<string,mixed> $next
	 */
	private function same_declaration( array $first, array $next ): bool {
		foreach ( array( 'target_type', 'provider_code', 'repository_locator', 'repository_identity', 'channel', 'update_policy', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard', 'native_mutation_begin', 'native_mutation_complete', 'descriptor_admission' ) as $fact ) {
			if ( $first[ $fact ] !== $next[ $fact ] ) {
				return false;
			}
		}
		if ( ( true === ( $first['allow_mutable_automatic_updates'] ?? false ) ) !== ( true === ( $next['allow_mutable_automatic_updates'] ?? false ) ) ) {
			return false;
		}
		$first_uri = $this->effective_declaration_uri( $first );
		$next_uri  = $this->effective_declaration_uri( $next );
		if ( null === $first_uri || null === $next_uri || ! hash_equals( $first_uri, $next_uri ) ) {
			return false;
		}
		return ( $first['source'] ?? null ) === ( $next['source'] ?? null );
	}
	/** @param array<string,mixed> $declaration */
	private function effective_declaration_uri( array $declaration ): ?string {
		if ( array_key_exists( 'source', $declaration ) ) {
			$uris = \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::resolve_declaration_uris( $declaration );
			return null === $uris['invalid_field'] ? $uris['uri'] : null;
		}
		$resolver = $this->provider_catalog[ $declaration['provider_code'] ?? '' ]['effective_uri'] ?? null;
		return $resolver instanceof Closure ? $resolver( $declaration ) : null;
	}
	private function deferred_handle(): object {
		return new class() {
			/** @return array<string,mixed> */
			public function status(): array {
				return array(
					'state'                => 'deferred',
					'declaration_accepted' => true,
					'hooks_registered'     => false,
					'code'                 => 'declaration_deferred_operation_started',
					'native'               => null,
				);
			}

			/** @return array{state:string,diagnostics:list<array{code:string}>} */
			public function diagnostics(): array {
				return array(
					'state'       => 'deferred',
					'diagnostics' => array( array( 'code' => 'declaration_deferred_operation_started' ) ),
				);
			}

			public function refresh(): bool {
				return false;
			}
		};
	}
	/** @return array<string,mixed> */
	private function accepted( int $id, string $code, string $key, object $handle ): array {
		return array(
			'submission_id' => $id,
			'accepted'      => true,
			'code'          => $code,
			'target_key'    => $key,
			'target_handle' => $handle,
		);
	}
	/** @return array<string,mixed> */
	private function failure( int $id, string $code ): array {
		return array(
			'submission_id' => $id,
			'accepted'      => false,
			'code'          => $code,
			'target_key'    => null,
			'target_handle' => null,
		);
	}
};
