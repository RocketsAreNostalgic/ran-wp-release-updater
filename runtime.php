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
		'RAN\\WPReleaseUpdater\\V1\\Dependency\\WordPressUpgraderSupport' => 'src/Dependency/WordPressUpgraderSupport.php',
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
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\ReleaseDiscoveryCoordinator' => 'src/WordPress/ReleaseDiscoveryCoordinator.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\PackageDetailsModal' => 'src/WordPress/PackageDetailsModal.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\WordPressAdminChrome' => 'src/WordPress/WordPressAdminChrome.php',
		'RAN\\WPReleaseUpdater\\V1\\WordPress\\NativePackageUpdater' => 'src/WordPress/NativePackageUpdater.php',
		'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure' => 'src/Runtime/ReleaseFailure.php',
		'RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseSource' => 'src/Runtime/ReleaseSource.php',
		'RAN\\WPReleaseUpdater\\V1\\Runtime\\SelectedRuntimeKernel' => 'src/Runtime/SelectedRuntimeKernel.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseDownloadTransport' => 'src/Provider/ReleaseDownloadTransport.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyService' => 'src/Provider/ReleaseCustodyService.php',
		'RAN\\WPReleaseUpdater\\V1\\Provider\\ReleaseCustodyAdapter' => 'src/Provider/ReleaseCustodyAdapter.php',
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
			$screened = null === $detail ? null : (
				class_exists( \RAN\WPReleaseUpdater\V1\Dependency\FailureText::class, false )
					? \RAN\WPReleaseUpdater\V1\Dependency\FailureText::strict( $detail, 120 )
					: ( class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false ) ? \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_runtime_detail( $detail ) : null )
			);
			$failure_observer( $stage, $code, $reason, $screened, $target_type, $submission_id );
		}
		: null;
	$resolve_file = static function ( string $file ) use ( $norm_runtime_root ): string {
		if ( ! is_file( $file ) || ! is_readable( $file ) || 0 >= (int) filesize( $file ) ) {
			throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
		}
		$real = realpath( $file );
		if ( ! is_string( $real ) || ! is_file( $real ) || ! is_readable( $real ) || 0 >= (int) filesize( $real ) || ! str_starts_with( str_replace( '\\', '/', $real ), $norm_runtime_root . '/' ) ) {
			throw new RuntimeException( 'A lifecycle symbol was loaded outside the selected runtime root.', 102 );
		}
		return $real;
	};

	foreach ( $runtime_files as $runtime_class => $relative ) {
		$symbol      = str_starts_with( $runtime_class, $ns_prefix )
			? $runtime_class
			: $ns_prefix . substr( $runtime_class, strlen( $canonical_ns ) );
		$file        = $runtime_root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		$real_target = $resolve_file( $file );
		if ( class_exists( $symbol, false ) || interface_exists( $symbol, false ) ) {
			$loaded_file = ( new ReflectionClass( $symbol ) )->getFileName();
			if ( ! is_string( $loaded_file ) || realpath( $loaded_file ) !== $real_target ) {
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
		$fail_lazy   = static function ( Throwable $error ) use ( $selected_state, $emit_runtime_failure ): void {
			static $reported = false;
			// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define revoke().)
			if ( $selected_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState && method_exists( $selected_state, 'revoke' ) ) {
				$selected_state->revoke( 'runtime_load_failed' );
			}
			if ( $reported || null === $emit_runtime_failure ) {
				return;
			}
			$reported = true;
			$reason   = $error instanceof \RuntimeException && 102 === $error->getCode()
				? 'candidate_unreadable'
				: ( $error instanceof \ParseError ? 'runtime_parse_error' : ( $error instanceof \Error ? 'runtime_fatal_error' : 'runtime_load_threw' ) );
			try {
				$detail = class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false )
					? \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_exception_class( $error )
					: null;
				$emit_runtime_failure( 'runtime_load', 'runtime_load_failed', $reason, $detail );
			} catch ( Throwable ) {
				unset( $reason );
			}
		};
		$load_symbol = static function ( string $symbol ) use ( $classmap, $resolve_file, $fail_lazy ): void {
			$file = $classmap[ $symbol ] ?? null;
			if ( null === $file || class_exists( $symbol, false ) || interface_exists( $symbol, false ) ) {
				return;
			}
			clearstatcache( true, $file );
			try {
				require_once $resolve_file( $file );
				if ( ! class_exists( $symbol, false ) && ! interface_exists( $symbol, false ) ) {
					throw new RuntimeException( 'A lifecycle file is missing or unreadable in the selected runtime root.', 102 );
				}
			} catch ( Throwable $error ) {
				$fail_lazy( $error );
				throw $error;
			}
		};
		spl_autoload_register( $load_symbol, true, true );
		$preload_all = static function () use ( $classmap, $load_symbol ): void {
			static $preloaded = false;
			if ( $preloaded ) {
				return;
			}
			$preloaded = true;
			foreach ( array_keys( $classmap ) as $symbol ) {
				try {
					$load_symbol( $symbol );
				} catch ( Throwable ) {
					continue;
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

	return new class(
		$GLOBALS[ $broker_key ] ?? null,
		$selected_state,
		$emit_runtime_failure,
		$broker_key,
		$runtime_root,
	) {
		private ?\RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeKernel $kernel = null;
		private ?int $network_id;

		public function __construct(
			private mixed $broker,
			private mixed $selected_runtime_state,
			private ?Closure $emit_failure,
			private string $broker_key,
			private string $runtime_root
		) {
			try {
				$network_id       = function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1;
				$this->network_id = is_int( $network_id ) && 0 < $network_id ? $network_id : null;
			} catch ( Throwable ) {
				$this->network_id = null;
			}
		}

		/** @phpstan-impure */
		private function live(): bool {
			if (
				! $this->broker instanceof \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker
				|| ( $GLOBALS[ $this->broker_key ] ?? null ) !== $this->broker
				|| \RAN\WPReleaseUpdater\V1\Runtime\RequestBroker::PROTOCOL_VERSION !== $this->broker->protocol_version()
				|| ( $this->selected_runtime_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState && ! $this->selected_runtime_state->broker_is_live() )
			) {
				return false;
			}
			$diagnostics = $this->broker->diagnostics();
			return in_array( $diagnostics['state'] ?? null, array( 'activating', 'active' ), true );
		}

		private function kernel(): \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeKernel {
			return $this->kernel ??= new \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeKernel(
				$this->broker,
				$this->selected_runtime_state,
				$this->emit_failure,
				$this->runtime_root,
				$this->network_id,
				fn (): bool => $this->live(),
				fn ( mixed $provider_code ): ?array => $this->builtin_provider( $provider_code )
			);
		}

		/**
		 * @param array<string,mixed>       $environment
		 * @param list<array<string,mixed>> $submissions
		 * @return array<string,mixed>
		 */
		public function boot( array $environment, array $submissions ): array {
			if ( ! $this->live() ) {
				throw new RuntimeException( 'Inactive runtime handoff.', 201 );
			}
			$has_rejected = $this->selected_runtime_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState
				// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define rejected_targets().)
				&& method_exists( $this->selected_runtime_state, 'rejected_targets' )
				&& array() !== $this->selected_runtime_state->rejected_targets();
			if ( array() === $submissions && true !== ( $GLOBALS['ran_wp_release_updater_conflict_health_registered'] ?? false ) && ! $has_rejected ) {
				return array(
					'accepted' => true,
					'code'     => 'runtime_active',
					'results'  => array(),
				);
			}
			return $this->kernel()->boot( $environment, $submissions );
		}

		/**
		 * @param array<string,mixed> $submission
		 * @return array<string,mixed>
		 */
		public function register_target( array $submission ): array {
			return $this->kernel()->register_target( $submission );
		}

		/**
		 * @param array<string,mixed> $declaration
		 * @return array{accepted:bool,code:string,source_handle:object|null}
		 */
		public function release_source( array $declaration ): array {
			$target_type = in_array( $declaration['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ? $declaration['target_type'] : null;
			$kernel      = null;
			$reason      = 'runtime_not_live';
			$detail      = null;
			if ( $this->live() && $this->selected_runtime_state instanceof \RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState ) {
				try {
					$kernel = $this->kernel();
				} catch ( Throwable $error ) {
					$reason = 'release_source_composition_threw';
					$detail = class_exists( \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::class, false )
						? \RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator::screen_exception_class( $error )
						: null;
				}
			}
			if ( null === $kernel ) {
				if ( null !== $this->emit_failure ) {
					( $this->emit_failure )( 'release_source', 'runtime_unavailable', $reason, $detail, $target_type );
				}
				return array(
					'accepted'      => false,
					'code'          => 'runtime_unavailable',
					'source_handle' => null,
				);
			}
			return $kernel->release_source( $declaration );
		}

		/* Built-in provider dispatch is sealed to this selected runtime. */
		/** @return array{web_origin:string,case_insensitive_locator:bool,effective_uri:Closure,invalid_field:Closure,valid_locator:Closure,describe_source:Closure}|null */
		private function builtin_provider( mixed $provider_code ): ?array {
			return match ( $provider_code ) {
				'github' => \RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource::provider_spec(),
				default  => null,
			};
		}
	};
} )( $ran_wp_release_updater_selected_state ?? null, $ran_wp_release_updater_emit_failure ?? null, $ran_wp_release_updater_selected_root ?? null );
