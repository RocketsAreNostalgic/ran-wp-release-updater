<?php

/**
 * Selected-root production kernel.
 *
 * Composer autoload order cannot decide ownership when multiple physical
 * copies exist. The broker selects the root first; this entrypoint then loads
 * any unloaded lifecycle symbols from that selected root.
 */

declare(strict_types=1);

return ( static function ( mixed $selected_state, mixed $failure_observer, mixed $selected_root = null ): object {
	$runtime_files = array(
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\ArchiveSafety' => 'src/Dependency/ArchiveSafety.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\FailureText' => 'src/Dependency/FailureText.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\HttpTransferPolicy' => 'src/Dependency/HttpTransferPolicy.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\TargetWorkingCopy' => 'src/Dependency/TargetWorkingCopy.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\InvalidRepositoryPathException' => 'src/Dependency/InvalidRepositoryPathException.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\RepositoryRelativePath' => 'src/Dependency/RepositoryRelativePath.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\PackageDirectory' => 'src/Dependency/PackageDirectory.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\RegularFileStat' => 'src/Dependency/RegularFileStat.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\TemporaryArchive' => 'src/Dependency/TemporaryArchive.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\TemporaryArchiveException' => 'src/Dependency/TemporaryArchiveException.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressHeaders' => 'src/Dependency/WordPressHeaders.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\RuntimeVersion' => 'src/Dependency/RuntimeVersion.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\PluginFileIdentifier' => 'src/Dependency/PluginFileIdentifier.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressDirectFilesystem' => 'src/Dependency/WordPressDirectFilesystem.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressUpdaterLockException' => 'src/Dependency/WordPressUpdaterLockException.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressUpdaterLock' => 'src/Dependency/WordPressUpdaterLock.php',
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\ZipArchiveInspector' => 'src/Dependency/ZipArchiveInspector.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\CanonicalUpdateUri' => 'src/Contract/CanonicalUpdateUri.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\IdentityDescriptor' => 'src/Contract/IdentityDescriptor.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\ProspectiveReleaseInspection' => 'src/Contract/ProspectiveReleaseInspection.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseVersion' => 'src/Contract/ReleaseVersion.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseRejection' => 'src/Contract/ReleaseRejection.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\AutomaticEligibility' => 'src/Contract/AutomaticEligibility.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\ValidatedPackage' => 'src/Archive/ValidatedPackage.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\FileCustody' => 'src/Archive/FileCustody.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\TemporaryArtifact' => 'src/Archive/TemporaryArtifact.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\ArchiveScanResult' => 'src/Archive/ArchiveScanResult.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\ArchiveScanner' => 'src/Archive/ArchiveScanner.php',
		'RAN\\WPReleaseUpdater\\V1\\Archive\\PackageIdentityValidator' => 'src/Archive/PackageIdentityValidator.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\InstalledPackageResolver' => 'src/WordPress/InstalledPackageResolver.php',
		'RAN\\WPReleaseUpdater\\V1\\Contract\\ReleaseAdapter' => 'src/Contract/ReleaseAdapter.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\WordPressUpdaterLock' => 'src/WordPress/WordPressUpdaterLock.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\DiscoveryResult' => 'src/WordPress/DiscoveryResult.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\InstallAttempt' => 'src/WordPress/InstallAttempt.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\ExactInstallInvocation' => 'src/WordPress/ExactInstallInvocation.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativeFailureCatalog' => 'src/WordPress/NativeFailureCatalog.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativeTargetValidator' => 'src/WordPress/NativeTargetValidator.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativeOfferProjection' => 'src/WordPress/NativeOfferProjection.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\PackageDetailsModal' => 'src/WordPress/PackageDetailsModal.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\WordPressAdminChrome' => 'src/WordPress/WordPressAdminChrome.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater' => 'src/WordPress/NativePackageUpdater.php',
		'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure' => 'src/Runtime/ReleaseFailure.php',
		'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseSource' => 'src/Runtime/ReleaseSource.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport' => 'src/Provider/ReleaseDownloadTransport.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyService' => 'src/Provider/ReleaseCustodyService.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyAdapter' => 'src/Provider/ReleaseCustodyAdapter.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseReadUnavailable' => 'src/Provider/GitHub/GitHubReleaseReadUnavailable.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubApiClient' => 'src/Provider/GitHub/GitHubApiClient.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubCredentialResolver' => 'src/Provider/GitHub/GitHubCredentialResolver.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\GitHub\\GitHubReleaseSource' => 'src/Provider/GitHub/GitHubReleaseSource.php',
	);

	$runtime_root = is_string( $selected_root ) && '' !== $selected_root ? realpath( $selected_root ) : realpath( __DIR__ );
	if ( ! is_string( $runtime_root ) || ! is_dir( $runtime_root ) ) {
		throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
	}
	$norm_runtime_root = rtrim( str_replace( '\\', '/', $runtime_root ), '/' );
	$canonical_ns      = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1' ) ) . '\\';
	$ns_prefix         = substr( \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class, 0, -strlen( 'Runtime\\RequestBroker' ) );
	$is_frontend       = function_exists( 'is_admin' )
		&& ! is_admin()
		&& ! ( defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' ) )
		&& ! ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) );
	$classmap          = array();

	$emit_runtime_failure = $failure_observer instanceof Closure
		? static function ( string $stage, string $code, string $reason, ?string $detail = null, ?string $target_type = null, ?int $submission_id = null ) use ( $failure_observer ): void {
			$screened = null !== $detail ? \RAN\WPReleaseUpdater\V1\Dependency\FailureText::strict( $detail, 120 ) : null;
			$failure_observer( $stage, $code, $reason, $screened, $target_type, $submission_id );
		}
		: null;

	foreach ( $runtime_files as $runtime_class => $relative ) {
		$symbol = str_starts_with( $runtime_class, $ns_prefix )
			? $runtime_class
			: $ns_prefix . substr( $runtime_class, strlen( $canonical_ns ) );
		$file   = $runtime_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		if ( ! is_file( $file ) ) {
			throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
		}
		$real_target = realpath( $file );
		if (
			! is_string( $real_target )
			|| ! is_file( $real_target )
			|| ! str_starts_with( str_replace( '\\', '/', $real_target ), $norm_runtime_root . '/' )
		) {
			throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
		}
		if ( class_exists( $symbol, false ) || interface_exists( $symbol, false ) ) {
			$loaded_file = ( new ReflectionClass( $symbol ) )->getFileName();
			$real_loaded = is_string( $loaded_file ) ? realpath( $loaded_file ) : false;
			if (
				! is_string( $real_loaded )
				|| $real_loaded !== $real_target
				|| ! str_starts_with( str_replace( '\\', '/', $real_loaded ), $norm_runtime_root . '/' )
			) {
				throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
			}
			continue;
		}
		if ( ! $is_frontend ) {
			require_once $real_target;
			if ( ! class_exists( $symbol, false ) && ! interface_exists( $symbol, false ) ) {
				throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
			}
			continue;
		}
		$classmap[ $symbol ] = $file;
	}

	if ( array() !== $classmap ) {
		$load_symbol = static function ( string $symbol ) use ( $classmap, $norm_runtime_root ): void {
			$file = $classmap[ $symbol ] ?? null;
			if ( null === $file || class_exists( $symbol, false ) || interface_exists( $symbol, false ) ) {
				return;
			}
			if ( ! is_file( $file ) ) {
				throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
			}
			$real = realpath( $file );
			if (
				! is_string( $real )
				|| ! is_file( $real )
				|| ! str_starts_with( str_replace( '\\', '/', $real ), $norm_runtime_root . '/' )
			) {
				throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
			}
			require_once $real;
			if ( ! class_exists( $symbol, false ) && ! interface_exists( $symbol, false ) ) {
				throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
			}
		};
		spl_autoload_register( $load_symbol, true, true );
		$preload_all = static function () use ( $classmap, $load_symbol, $emit_runtime_failure ): void {
			static $preloaded = false;
			if ( $preloaded ) {
				return;
			}
			$preloaded   = true;
			$first_error = null;
			foreach ( array_keys( $classmap ) as $symbol ) {
				try {
					$load_symbol( $symbol );
				} catch ( Throwable $error ) {
					$first_error ??= $error;
				}
			}
			if ( null !== $first_error && null !== $emit_runtime_failure ) {
				$reason = $first_error instanceof \RuntimeException && 102 === $first_error->getCode()
					? 'candidate_unreadable'
					: ( $first_error instanceof \ParseError ? 'runtime_parse_error' : ( $first_error instanceof \Error ? 'runtime_fatal_error' : 'runtime_load_threw' ) );
				$detail = null;
				try {
					if (
						class_exists( \RAN\WPReleaseUpdater\V1\Dependency\FailureText::class, false )
						&& class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false )
					) {
						$detail = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_exception_class( $first_error );
					}
					$emit_runtime_failure( 'runtime_load', 'runtime_load_failed', $reason, $detail );
				} catch ( Throwable ) {
					unset( $detail );
				}
			}
		};
		if ( function_exists( 'add_filter' ) ) {
			$preload_filter = static function ( mixed $value ) use ( $preload_all ): mixed {
				$preload_all();
				return $value;
			};
			add_filter( 'upgrader_package_options', $preload_filter, -1000 );
			add_filter( 'upgrader_pre_install', $preload_filter, -1000 );
		}
		if ( function_exists( 'add_action' ) ) {
			add_action( 'delete_plugin', $preload_all, -1000 );
			add_action( 'delete_theme', $preload_all, -1000 );
		}
	}

	$broker_key = implode( '\\', array( 'RAN', 'WPReleaseUpdater', 'V1', 'Runtime', 'RequestBroker' ) ) === \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class
		? 'ran_wp_release_updater_v1_broker_p16'
		: 'ran_wp_release_updater_v1_broker_p16_' . hash( 'sha256', \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::class );

	/* The sealed catalog is deliberately local to this selected runtime. */
	$provider_catalog = array(
		'github' => array(
			'native'                => static function (
				array $d,
				array $resolved,
				Closure $header_loader,
				string $identity,
				int $network_id,
				mixed $selected_runtime_state,
				?array $preloaded_headers = null
			): array {
				/** @var array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null $preloaded_headers */
				return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::compose_from_declaration( $d, $resolved, $header_loader, $identity, network_id: $network_id, selected_runtime_state: $selected_runtime_state, preloaded_headers: $preloaded_headers );
			},
			'release'               => static function ( array $d, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState $state ): object {
				$service = \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::from_release_declaration( $d, $state );
				return new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource( $service, $state );
			},
			'invalid_release_field' => static function ( array $d ): ?string {
				return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::invalid_release_field( $d );
			},
			'effective_uri'         => static function ( array $d ): ?string {
				return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::effective_declaration_uri( $d );
			},
			'web_origin'            => static fn (): string => \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::WEB_ORIGIN,
			'valid_locator'         => static function ( string $locator ): bool {
				return \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::valid_locator( $locator );
			},
		),
	);

	return new class(
		$GLOBALS[ $broker_key ] ?? null,
		$selected_state,
		$provider_catalog,
		$emit_runtime_failure,
		$broker_key,
		$runtime_root,
	) {
		/** @var array<string,array{declaration:array<string,mixed>,handle:object,identity:string}> */
		private array $targets = array();
		/** @var list<array{target_type:?string,slug:?string,code:string}> */
		private array $failed_targets = array();
		private ?int $network_id;
		private ?\RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome $admin_chrome = null;

		/** @param array<string,array{native:Closure,release:Closure,invalid_release_field?:Closure,effective_uri?:Closure,web_origin?:Closure|string,valid_locator?:Closure}> $provider_catalog */
		public function __construct( private mixed $broker, private mixed $selected_runtime_state, private array $provider_catalog, private ?Closure $emit_failure, private string $broker_key, private string $runtime_root ) {
			$this->network_id = $this->network_id();
		}
		private function admin_chrome(): ?\RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome {
			if ( null !== $this->admin_chrome ) {
				return $this->admin_chrome;
			}
			$is_admin = function_exists( 'is_admin' ) && is_admin();
			$is_cron  = defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' );
			$is_cli   = defined( 'WP_CLI' ) && true === constant( 'WP_CLI' );
			if ( ( ! $is_admin && ! $is_cron && ! $is_cli ) || ! $this->broker instanceof \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker ) {
				return null;
			}
			$state              = $this->selected_runtime_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState ? $this->selected_runtime_state : null;
			$this->admin_chrome = new \RAN\WPReleaseUpdater\V1\WordPress\WordPressAdminChrome(
				$this->broker,
				$state,
				fn (): array => $this->target_summaries()
			);
			return $this->admin_chrome;
		}
		private function live(): bool {
			if (
				! $this->broker instanceof \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker
				|| ( $GLOBALS[ $this->broker_key ] ?? null ) !== $this->broker
				|| \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::PROTOCOL_VERSION !== $this->broker->protocol_version()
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
			if (
				array() !== $submissions
				|| (
					$this->selected_runtime_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState
					// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define rejected_targets().)
					&& method_exists( $this->selected_runtime_state, 'rejected_targets' )
					&& array() !== $this->selected_runtime_state->rejected_targets()
				)
			) {
				$this->admin_chrome()?->register();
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
				return $this->failure( $id, 'runtime_environment_invalid', $d );
			}
			try {
				$installed = new \RAN\WPReleaseUpdater\V1\WordPress\InstalledPackageResolver(
					defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
					is_array( $GLOBALS['wp_plugin_paths'] ?? null ) ? $GLOBALS['wp_plugin_paths'] : array(),
					is_array( $GLOBALS['wp_theme_directories'] ?? null ) ? array_values( $GLOBALS['wp_theme_directories'] ) : array(),
				);
				$resolved  = $installed->resolve_location( $d );
				if ( 'installed_location_verified' !== ( $resolved['code'] ?? null ) ) {
					return $this->failure( $id, is_string( $resolved['code'] ?? null ) ? $resolved['code'] : 'installed_file_invalid', $d );
				}
				$type              = $d['target_type'];
				$resolved_file     = $resolved['file'];
				$canonical_file    = $resolved['canonical_file'];
				$containment_root  = $resolved['containment_root'];
				$header_loader     = static fn (): array => $installed->read_headers( $resolved_file, $type, $canonical_file, $containment_root );
				$identity          = $resolved['installed_package_identity'];
				$preloaded_headers = null;
				$normalized_error  = $this->normalize_target_defaults( $d, $resolved, $header_loader, $preloaded_headers );
				if ( null !== $normalized_error ) {
					return $this->failure( $id, $normalized_error, $d );
				}
				$key = hash(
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
					return $this->failure( $id, 'target_declaration_conflict', $d );
				}
				$raw_d = $d;
				$d     = $this->materialize_source( $d );
				if ( null === $d ) {
					return $this->failure( $id, 'declaration_invalid', $raw_d );
				}
				$has_custom_source = isset( $d['source'] ) && is_array( $d['source'] );
				$provider          = $has_custom_source
				? static function ( array $declaration, array $resolved_target, Closure $loader, string $pkg_identity, int $net_id, mixed $state, ?array $loaded_headers = null ): array {
					/** @var array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null $loaded_headers */
					return \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter::compose_from_declaration( $declaration, $resolved_target, $loader, $pkg_identity, $net_id, $state, $loaded_headers );
				}
				: ( $this->provider_catalog[ $d['provider_code'] ?? '' ]['native'] ?? null );
				if ( ! $provider instanceof Closure ) {
					return $this->failure( $id, 'unsupported_provider', $raw_d );
				}
				if (
				is_object( $this->selected_runtime_state )
				&& is_callable( array( $this->selected_runtime_state, 'operation_started' ) )
				&& true === $this->selected_runtime_state->operation_started( $type )
				) {
						$handle                = $this->deferred_handle();
						$this->targets[ $key ] = array(
							'declaration' => $raw_d,
							'handle'      => $handle,
							'identity'    => $identity,
						);
						return $this->accepted( $id, 'declaration_deferred_operation_started', $key, $handle );
				}
				$target_state = is_object( $this->selected_runtime_state ) && is_callable( array( $this->selected_runtime_state, 'for_target' ) )
					? $this->selected_runtime_state->for_target( $key )
					: $this->selected_runtime_state;
				$composition  = $provider( $d, $resolved, $header_loader, $identity, $this->network_id, $target_state, $preloaded_headers );
			} catch ( Throwable $error ) {
				$this->emit( 'target_composition', 'target_composition_failed', 'target_composition_threw', \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_exception_class( $error ), $target_type, $id );
				return $this->failure( $id, 'target_composition_failed', $d );
			}
			$native = is_array( $composition ) ? ( $composition['native'] ?? null ) : null;
			if ( ! $native instanceof \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater ) {
				$code = is_string( $composition['code'] ?? null ) ? $composition['code'] : 'target_composition_failed';
				if ( 'target_composition_failed' === $code ) {
					$this->emit( 'target_composition', $code, $this->composition_failure_reason( $d ), null, $target_type, $id );
				}
				return $this->failure( $id, $code, $raw_d );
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
				'declaration' => $raw_d,
				'handle'      => $handle,
				'identity'    => $identity,
			);
			$this->admin_chrome()?->register();
			if ( 'plugin' === $type ) {
				$this->admin_chrome()?->register_plugin_target( $identity, ! isset( $raw_d['show_check_link'] ) || true === $raw_d['show_check_link'] );
			}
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
			$declaration = $this->materialize_source( $declaration );
			if ( null === $declaration ) {
				$this->emit( 'release_source', 'invalid_configuration', 'release_declaration_invalid', 'source', $target_type );
				return $this->release_failure( 'invalid_configuration' );
			}
			$has_custom_source = isset( $declaration['source'] ) && is_array( $declaration['source'] );
			$compose           = $has_custom_source
			? static function ( array $d, \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState $runtime_state ): object {
				$service = \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::from_release_declaration( $d, $runtime_state );
				return new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource( $service, $runtime_state );
			}
			: ( $this->provider_catalog[ $declaration['provider_code'] ?? '' ]['release'] ?? null );
			if ( ! $compose instanceof Closure ) {
				$this->emit( 'release_source', 'unsupported_provider', 'unsupported_provider', null, $target_type );
				return $this->release_failure( 'unsupported_provider' );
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
					$detail = \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_exception_class( $error );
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
			foreach ( array( 'target_type', 'provider_code', 'repository_identity', 'channel', 'update_policy', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard', 'native_mutation_begin', 'native_mutation_complete', 'descriptor_admission' ) as $fact ) {
				if ( $first[ $fact ] !== $next[ $fact ] ) {
					return false;
				}
			}
			$is_github_builtin = ! isset( $first['source'] ) && ! isset( $first['source_spec'] ) && ! isset( $next['source'] ) && ! isset( $next['source_spec'] ) && 'github' === ( $first['provider_code'] ?? '' );
			$first_locator     = is_string( $first['repository_locator'] ?? null ) ? ( $is_github_builtin ? strtolower( $first['repository_locator'] ) : $first['repository_locator'] ) : $first['repository_locator'];
			$next_locator      = is_string( $next['repository_locator'] ?? null ) ? ( $is_github_builtin ? strtolower( $next['repository_locator'] ) : $next['repository_locator'] ) : $next['repository_locator'];
			if ( $first_locator !== $next_locator ) {
				return false;
			}
			if ( ( true === ( $first['allow_mutable_automatic_updates'] ?? false ) ) !== ( true === ( $next['allow_mutable_automatic_updates'] ?? false ) ) ) {
				return false;
			}
			if ( ( false !== ( $first['show_check_link'] ?? true ) ) !== ( false !== ( $next['show_check_link'] ?? true ) ) ) {
				return false;
			}
			if ( ( $first['icons'] ?? array() ) !== ( $next['icons'] ?? array() ) || ( $first['banners'] ?? array() ) !== ( $next['banners'] ?? array() ) ) {
				return false;
			}
			$first_uri = $this->effective_declaration_uri( $first );
			$next_uri  = $this->effective_declaration_uri( $next );
			if ( null === $first_uri || null === $next_uri ) {
				return false;
			}
			$cmp_first = $is_github_builtin ? strtolower( $first_uri ) : $first_uri;
			$cmp_next  = $is_github_builtin ? strtolower( $next_uri ) : $next_uri;
			if ( ! hash_equals( $cmp_first, $cmp_next ) ) {
				return false;
			}
			return ( $first['source'] ?? null ) === ( $next['source'] ?? null )
				&& $this->canonical_source_spec( $first['source_spec'] ?? null ) === $this->canonical_source_spec( $next['source_spec'] ?? null );
		}
		/**
		 * Canonicalizes manifest `source_spec` for duplicate detection across copies and origin ordering/case variants.
		 *
		 * @return mixed
		 */
		private function canonical_source_spec( mixed $spec ): mixed {
			if ( ! is_array( $spec ) || 'manifest' !== ( $spec['mode'] ?? null ) ) {
				return $spec;
			}
			unset( $spec['package_root'] );
			$web_origin = is_string( $spec['web_origin'] ?? null ) ? strtolower( $spec['web_origin'] ) : '';
			$origins    = '' !== $web_origin ? array( $web_origin => true ) : array();
			if ( is_array( $spec['allowed_download_origins'] ?? null ) ) {
				foreach ( $spec['allowed_download_origins'] as $origin ) {
					if ( ! is_string( $origin ) || '' === $origin ) {
						return $spec;
					}
					$origins[ strtolower( $origin ) ] = true;
				}
			}
			$list = array_keys( $origins );
			sort( $list, SORT_STRING );
			$spec['web_origin']               = $web_origin;
			$spec['allowed_download_origins'] = $list;
			return $spec;
		}
		/**
		 * Resolves omitted `repository` (from installed `Update URI`) and `json_manifest()`-only
		 * `repository_id` (from installed package folder slug) prior to duplicate comparison.
		 *
		 * @param array<string,mixed>                                                            $declaration
		 * @param array<string,mixed>                                                            $resolved
		 * @param Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
		 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null   $preloaded_headers
		 */
		private function normalize_target_defaults( array &$declaration, array $resolved, Closure $header_loader, ?array &$preloaded_headers = null ): ?string {
			$is_manifest = is_array( $declaration['source_spec'] ?? null ) && 'manifest' === ( $declaration['source_spec']['mode'] ?? null );
			if ( null === ( $declaration['repository_identity'] ?? null ) ) {
				if ( ! $is_manifest ) {
					return 'repository_identity_invalid';
				}
				$slug = 'plugin' === ( $declaration['target_type'] ?? null )
					? dirname( (string) ( $resolved['installed_package_identity'] ?? '' ) )
					: (string) ( $resolved['installed_package_identity'] ?? '' );
				if ( ! \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::opaque( $slug, 191 ) ) {
					return 'repository_identity_invalid';
				}
				$declaration['repository_identity'] = $slug;
			}
			if ( null === ( $declaration['repository_locator'] ?? null ) ) {
				if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
					return 'repository_locator_invalid';
				}
				$has_custom    = isset( $declaration['source'] ) || isset( $declaration['source_spec'] );
				$provider_code = is_string( $declaration['provider_code'] ?? null ) ? $declaration['provider_code'] : '';
				$catalog_entry = $has_custom ? null : ( $this->provider_catalog[ $provider_code ] ?? null );
				$raw_origin    = $has_custom
					? ( ( $declaration['source'] ?? $declaration['source_spec'] )['web_origin'] ?? null )
					: ( is_array( $catalog_entry ) ? ( ( $catalog_entry['web_origin'] ?? null ) instanceof Closure ? ( $catalog_entry['web_origin'] )() : ( $catalog_entry['web_origin'] ?? null ) ) : null );
				if ( ! is_string( $raw_origin ) ) {
					return $has_custom ? 'declaration_invalid' : 'unsupported_provider';
				}
				$web_origin = \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize_origin( $raw_origin );
				if ( null === $web_origin ) {
					return 'declaration_invalid';
				}
				$header_result = $header_loader();
				if ( 'installed_header_verified' !== ( $header_result['code'] ?? null ) || ! is_array( $header_result['headers'] ?? null ) ) {
					return is_string( $header_result['code'] ?? null ) ? $header_result['code'] : 'installed_header_invalid';
				}
				$preloaded_headers = $header_result;
				$raw_uri           = $header_result['headers']['UpdateURI'] ?? '';
				$header_uri        = is_string( $raw_uri ) ? \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( $raw_uri ) : null;
				if ( null === $header_uri ) {
					return 'installed_header_invalid';
				}
				$prefix = $web_origin . '/';
				if ( ! str_starts_with( $header_uri, $prefix ) ) {
					return 'installed_update_uri_mismatch';
				}
				$inferred = substr( $header_uri, strlen( $prefix ) );
				if ( '' === $inferred || str_ends_with( strtolower( $inferred ), '.git' ) || ! \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::opaque( $inferred, 512 ) ) {
					return 'installed_update_uri_mismatch';
				}
				$locator_validator = is_array( $catalog_entry ) ? ( $catalog_entry['valid_locator'] ?? null ) : null;
				if ( $locator_validator instanceof Closure && true !== $locator_validator( $inferred ) ) {
					return 'installed_update_uri_mismatch';
				}
				$declaration['repository_locator'] = $inferred;
			}
			return null;
		}
		/**
		 * Materializes a deferred `source_spec` from bootstrap.php into the internal `source` contract.
		 *
		 * @param array<string,mixed> $declaration
		 * @return array<string,mixed>|null
		 */
		private function materialize_source( array $declaration ): ?array {
			if ( ! array_key_exists( 'source_spec', $declaration ) ) {
				return $declaration;
			}
			$spec = $declaration['source_spec'];
			if ( ! is_array( $spec ) || ! is_string( $spec['mode'] ?? null ) ) {
				return null;
			}
			unset( $declaration['source_spec'] );
			$web_origin  = is_string( $spec['web_origin'] ?? null ) ? $spec['web_origin'] : '';
			$repository  = is_string( $declaration['repository_locator'] ?? null ) ? $declaration['repository_locator'] : '';
			$raw_uri     = is_string( $declaration['canonical_update_uri'] ?? null ) ? $declaration['canonical_update_uri'] : ( $web_origin . '/' . $repository );
			$details_url = \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( $raw_uri );
			if ( 'manifest' === $spec['mode'] ) {
				$file = $this->runtime_root . DIRECTORY_SEPARATOR . 'json-manifest.php';
				if ( ! is_file( $file ) ) {
					return null;
				}
				/** @var array<string,Closure> $factories */
				static $factories = array();
				if ( ! isset( $factories[ $file ] ) ) {
					$loaded = require $file;
					if ( ! $loaded instanceof Closure ) {
						return null;
					}
					$factories[ $file ] = $loaded;
				}
				$creds  = is_callable( $spec['credentials'] ?? null )
					? ( $spec['credentials'] instanceof Closure ? $spec['credentials'] : Closure::fromCallable( $spec['credentials'] ) )
					: null;
				$source = $factories[ $file ]( (string) ( $spec['manifest_url'] ?? '' ), is_array( $spec['allowed_download_origins'] ?? null ) ? $spec['allowed_download_origins'] : array(), $creds, (string) ( $declaration['repository_identity'] ?? '' ), $details_url );
				if ( ! is_array( $source ) ) {
					return null;
				}
				$declaration['source'] = $source;
				return $declaration;
			}
			$list_cb               = 'object' === $spec['mode']
				? static fn ( mixed ...$args ): mixed => $spec['object']->list_releases( ...$args )
				: $spec['list_releases'];
			$resolve_cb            = 'object' === $spec['mode']
				? static fn ( mixed ...$args ): mixed => $spec['object']->resolve_release( ...$args )
				: $spec['resolve_release'];
			$declaration['source'] = array(
				'identity'        => (string) ( $spec['identity'] ?? '' ),
				'web_origin'      => $web_origin,
				'list_releases'   => static function ( mixed ...$args ) use ( $list_cb, $details_url ): mixed {
					$result = $list_cb( ...$args );
					if ( is_array( $result ) && true === ( $result['ok'] ?? null ) && is_array( $result['candidates'] ?? null ) ) {
						foreach ( $result['candidates'] as $i => $c ) {
							if ( ! is_array( $c ) ) {
								continue;
							}
							$c['publication_immutable'] = array_key_exists( 'publication_immutable', $c ) ? $c['publication_immutable'] : false;
							$c['prerelease']            = array_key_exists( 'prerelease', $c ) ? $c['prerelease'] : false;
							if ( null !== $details_url && ! array_key_exists( 'details_url', $c ) ) {
								$c['details_url'] = $details_url;
							}
							$result['candidates'][ $i ] = $c;
						}
					}
					return $result;
				},
				'resolve_release' => static function ( mixed ...$args ) use ( $resolve_cb, $details_url ): mixed {
					$result = $resolve_cb( ...$args );
					if ( is_array( $result ) && true === ( $result['ok'] ?? null ) ) {
						$result['prerelease'] = array_key_exists( 'prerelease', $result ) ? $result['prerelease'] : false;
						if ( null !== $details_url && ! array_key_exists( 'details_url', $result ) ) {
							$result['details_url'] = $details_url;
						}
					}
					return $result;
				},
			);
			return $declaration;
		}
		/** @param array<string,mixed> $declaration */
		private function effective_declaration_uri( array $declaration ): ?string {
			if ( array_key_exists( 'source', $declaration ) || array_key_exists( 'source_spec', $declaration ) ) {
				$src  = $declaration['source'] ?? $declaration['source_spec'] ?? array();
				$uris = \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService::resolve_declaration_uris( $declaration + array( 'source' => $src ) );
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
		/**
		 * @return list<array{target_type:?string,slug:?string,state:string,code:string,installed_version:?string,offered_version:?string,failure_code:?string,failure_reason:?string,candidate_validation_code:?string}>
		 */
		private function target_summaries(): array {
			$summaries = array();
			foreach ( $this->failed_targets as $failed ) {
				$summaries[] = array(
					'target_type'               => $failed['target_type'],
					'slug'                      => $failed['slug'],
					'state'                     => 'inactive',
					'code'                      => $failed['code'],
					'installed_version'         => null,
					'offered_version'           => null,
					'failure_code'              => null,
					'failure_reason'            => null,
					'candidate_validation_code' => null,
				);
			}
			foreach ( $this->targets as $entry ) {
				$declaration    = $entry['declaration'];
				$handle         = $entry['handle'];
				$status         = is_callable( array( $handle, 'status' ) ) ? $handle->status() : array();
				$status         = is_array( $status ) ? $status : array();
				$native         = is_array( $status['native'] ?? null ) ? $status['native'] : array();
				$raw_file       = is_string( $declaration['installed_file'] ?? null ) ? $declaration['installed_file'] : null;
				$target_type    = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
				$persisted      = null !== $target_type
					? \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::read_check_outcome( $target_type, $entry['identity'] )
					: null;
				$failure_code   = is_string( $native['failure_code'] ?? null ) ? $native['failure_code'] : ( $persisted['failure_code'] ?? null );
				$failure_reason = null !== $failure_code && ( $persisted['failure_code'] ?? null ) === $failure_code
					? ( $persisted['failure_reason'] ?? null )
					: null;
				$summaries[]    = array(
					'target_type'               => $target_type,
					'slug'                      => null !== $raw_file ? \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::copy_slug_from_path( dirname( $raw_file ) ) : null,
					'state'                     => is_string( $status['state'] ?? null ) ? $status['state'] : 'inactive',
					'code'                      => is_string( $status['code'] ?? null ) ? $status['code'] : 'declaration_invalid',
					'installed_version'         => is_string( $native['installed_version'] ?? null ) ? $native['installed_version'] : ( $persisted['installed_version'] ?? null ),
					'offered_version'           => is_string( $native['offered_version'] ?? null ) ? $native['offered_version'] : ( $persisted['offered_version'] ?? null ),
					'failure_code'              => $failure_code,
					'failure_reason'            => $failure_reason,
					'candidate_validation_code' => is_string( $native['candidate_validation_code'] ?? null ) ? $native['candidate_validation_code'] : ( $persisted['candidate_validation_code'] ?? null ),
				);
			}
			return $summaries;
		}
		/**
		 * @param array<string,mixed>|null $declaration
		 * @return array<string,mixed>
		 */
		private function failure( int $id, string $code, ?array $declaration = null ): array {
			$this->admin_chrome()?->register();
			if ( null !== $declaration && 32 > count( $this->failed_targets ) ) {
				$raw_file               = is_string( $declaration['installed_file'] ?? null ) ? $declaration['installed_file'] : null;
				$this->failed_targets[] = array(
					'target_type' => in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null,
					'slug'        => null !== $raw_file ? \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::copy_slug_from_path( dirname( $raw_file ) ) : null,
					'code'        => $code,
				);
			}
			return array(
				'submission_id' => $id,
				'accepted'      => false,
				'code'          => $code,
				'target_key'    => null,
				'target_handle' => null,
			);
		}
	};
} )( $ran_wp_release_updater_selected_state ?? null, $ran_wp_release_updater_emit_failure ?? null, $ran_wp_release_updater_selected_root ?? null );
