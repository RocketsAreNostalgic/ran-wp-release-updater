<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\HttpTransferPolicy;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RuntimeException;

/**
 * Host-agnostic release validation, custody orchestration, and v2 fingerprinting.
 *
 * @internal
 * @phpstan-type ListedRelease array{artifact_identity?:string,artifact_sha256?:?string,details_url:string,expected_asset_names:list<string>,prerelease:bool,publication_immutable:bool,published_at:string,release_identity:string,tag:string,version:string}
 * @phpstan-type ReleaseListing array{candidates:list<ListedRelease>,conditional:array{etag:?string,last_modified:?string},diagnostics:array{scanned_count:int,dropped_count:int,drops:list<array{release_identity:?string,tag:?string,reason:string}>,truncated:bool}|null,not_modified:bool,rate_limit:array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int},search_exhausted:bool}
 * @phpstan-import-type DownloadDescriptor from ReleaseDownloadTransport
 */
final class ReleaseCustodyService {

	private const MAX_CANDIDATES           = 8;
	private const CONFIGURATION_KEYS       = array( 'canonical_repository_locator', 'canonical_update_uri', 'maximum_artifact_bytes', 'php_runtime_version', 'provider_code', 'release_channel', 'source_identity', 'stable_repository_identity', 'target_type', 'web_origin', 'wordpress_runtime_version' );
	private const HOST_ASSURANCE_FACT_KEYS = array( 'provenance_verified', 'publication_immutable' );
	private const LIST_FAILURE_CODES       = array( 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'rate_limited', 'plan_feature_unavailable', 'release_unavailable', 'operation_failed', 'runtime_unavailable' );
	private const RESOLVE_FAILURE_CODES    = array( 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'rate_limited', 'plan_feature_unavailable', 'release_unavailable', 'operation_failed', 'runtime_unavailable', 'package_incompatible', 'invalid_release' );

	/** @var array<string, mixed> */
	private array $binding;
	private Closure $list_releases_callback;
	private Closure $resolve_release_callback;
	/** @var null|Closure():?string */
	private ?Closure $liveness_guard;
	/** @var null|Closure():bool */
	private ?Closure $operation_guard;
	/** @var array<string,array{notes:?string,changelog_html:?string,published_at:?string,release_url:?string}> Bounded display metadata captured non-blockingly on resolve_release(). */
	private array $release_display = array();

	/** @param array<string, mixed> $configuration */
	public function __construct(
		array $configuration,
		callable $list_releases,
		callable $resolve_release,
		?callable $liveness_guard = null,
		?callable $operation_guard = null
	) {
		$web_origin    = is_string( $configuration['web_origin'] ?? null )
			? CanonicalUpdateUri::canonicalize_origin( $configuration['web_origin'] )
			: null;
		$canonical_uri = is_string( $configuration['canonical_update_uri'] ?? null )
			? CanonicalUpdateUri::canonicalize( $configuration['canonical_update_uri'] )
			: null;
		if (
			! IdentityDescriptor::exact_keys( $configuration, self::CONFIGURATION_KEYS )
			|| null === $web_origin
			|| null === $canonical_uri
			|| ! hash_equals( $canonical_uri, $configuration['canonical_update_uri'] )
			|| ! str_starts_with( $canonical_uri, $web_origin . '/' )
			|| strlen( $canonical_uri ) <= strlen( $web_origin ) + 1
			|| ! IdentityDescriptor::is_provider_code( $configuration['provider_code'] )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $configuration['source_identity'] )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $configuration['canonical_repository_locator'], 512 )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $configuration['stable_repository_identity'] )
			|| ! is_int( $configuration['maximum_artifact_bytes'] )
			|| 0 >= $configuration['maximum_artifact_bytes']
			|| ! in_array( $configuration['target_type'], array( 'plugin', 'theme' ), true )
			|| ! in_array( $configuration['release_channel'], array( 'stable', 'prerelease' ), true )
			|| ! is_string( $configuration['php_runtime_version'] )
			|| null === ReleaseVersion::normalize_php_version( $configuration['php_runtime_version'] )
			|| ! is_string( $configuration['wordpress_runtime_version'] )
			|| null === ReleaseVersion::normalize_header( $configuration['wordpress_runtime_version'] )
		) {
			throw new InvalidArgumentException( 'The release custody configuration is invalid.' );
		}

		$this->binding                  = IdentityDescriptor::ordered( $configuration, self::CONFIGURATION_KEYS );
		$this->list_releases_callback   = Closure::fromCallable( $list_releases );
		$this->resolve_release_callback = Closure::fromCallable( $resolve_release );
		$this->liveness_guard           = null === $liveness_guard ? null : Closure::fromCallable( $liveness_guard );
		$this->operation_guard          = null === $operation_guard ? null : Closure::fromCallable( $operation_guard );
	}

	/**
	 * @internal Selected-runtime composition for a custom per-target prospective source.
	 * @param array<string, mixed> $declaration
	 */
	public static function from_release_declaration( array $declaration, SelectedRuntimeState $state ): self {
		$source = $declaration['source'] ?? null;
		if ( ! is_array( $source ) || null !== ( $declaration['credential_resolver'] ?? null ) ) {
			throw new InvalidArgumentException( 'The custom release declaration is invalid.' );
		}
		$resolved = self::resolve_declaration_uris( $declaration );
		if ( null !== $resolved['invalid_field'] || null === $resolved['web_origin'] || null === $resolved['uri'] ) {
			throw new InvalidArgumentException( 'The custom release origin or canonical Update URI is invalid.' );
		}
		$versions = SelectedRuntimeState::runtime_versions();
		if ( null === $versions ) {
			throw new RuntimeException( 'The release runtime is unavailable.' );
		}
		list( $php, $wordpress ) = $versions;
		return new self(
			array(
				'canonical_repository_locator' => $declaration['repository_locator'],
				'canonical_update_uri'         => $resolved['uri'],
				'maximum_artifact_bytes'       => $declaration['maximum_artifact_bytes'],
				'php_runtime_version'          => $php,
				'provider_code'                => $declaration['provider_code'],
				'release_channel'              => $declaration['channel'],
				'source_identity'              => 'custom:' . $source['identity'],
				'stable_repository_identity'   => $declaration['repository_identity'],
				'target_type'                  => $declaration['target_type'],
				'web_origin'                   => $resolved['web_origin'],
				'wordpress_runtime_version'    => $wordpress,
			),
			$source['list_releases'],
			$source['resolve_release'],
			static fn (): ?string => $state->release_readiness_code(),
			$declaration['operation_guard']
		);
	}

	/**
	 * @internal Returns the first invalid field for a custom release declaration, or null when valid.
	 * @param array<string, mixed> $declaration
	 */
	public static function invalid_release_field( array $declaration ): ?string {
		return self::resolve_declaration_uris( $declaration )['invalid_field'];
	}

	/**
	 * @internal Derives and validates web_origin, locator, and optional canonical_update_uri for a custom source.
	 * @param array<string, mixed> $declaration
	 * @return array{web_origin:?string,uri:?string,invalid_field:?string}
	 */
	public static function resolve_declaration_uris( array $declaration ): array {
		$fail       = static fn ( string $field, ?string $origin = null ): array => array(
			'web_origin'    => $origin,
			'uri'           => null,
			'invalid_field' => $field,
		);
		$source     = $declaration['source'] ?? null;
		$web_origin = is_array( $source ) && is_string( $source['web_origin'] ?? null ) ? CanonicalUpdateUri::canonicalize_origin( $source['web_origin'] ) : null;
		if ( null === $web_origin ) {
			return $fail( 'source' );
		}
		$locator = $declaration['repository_locator'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $locator, 512 ) ) {
			return $fail( 'repository_locator', $web_origin );
		}
		$has_declared = array_key_exists( 'canonical_update_uri', $declaration );
		$uri          = $has_declared
			? ( is_string( $declaration['canonical_update_uri'] ) ? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] ) : null )
			: CanonicalUpdateUri::canonicalize( $web_origin . '/' . $locator );
		if ( null === $uri || ! str_starts_with( $uri, $web_origin . '/' ) || strlen( $uri ) <= strlen( $web_origin ) + 1 ) {
			return $fail( $has_declared ? 'canonical_update_uri' : 'repository_locator', $web_origin );
		}
		return array(
			'web_origin'    => $web_origin,
			'uri'           => $uri,
			'invalid_field' => null,
		);
	}

	/**
	 * @internal Release-source operation.
	 * @param array{etag?:string,last_modified?:string} $conditional
	 * @return ReleaseListing
	 */
	public function list( array $conditional = array(), bool $asset_binding = false ): array {
		return $this->run_release_op(
			'invalid_configuration',
			function () use ( $conditional, $asset_binding ): array {
				$result = $this->list_releases( $conditional, $asset_binding );
				$this->assert_live();
				return $result;
			}
		);
	}

	/**
	 * @internal Release-source operation.
	 * @return array<string, mixed>
	 */
	public function inspect( string $release_identity, string $expected_tag ): array {
		return $this->run_release_op(
			'invalid_release',
			function () use ( $release_identity, $expected_tag ): array {
				list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
				list( $result, $artifact )               = $this->prospective_proof( $release_identity, $expected_tag, false );
				unset( $artifact );
				$this->assert_live();
				return $result->to_array();
			}
		);
	}

	/**
	 * @internal Release-source operation.
	 * @return array{inspection:array<string,mixed>,artifact:TemporaryArtifact}
	 */
	public function acquire( string $release_identity, string $expected_tag, ?string $expected_fingerprint = null ): array {
		if ( null !== $expected_fingerprint && 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) {
			throw new ReleaseFailure( 'invalid_release' );
		}
		return $this->run_release_op(
			'invalid_release',
			function () use ( $release_identity, $expected_tag, $expected_fingerprint ): array {
				list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
				list( $fresh, $artifact )                = $this->prospective_proof( $release_identity, $expected_tag, true );
				return self::finalize_acquire( $fresh, $artifact, $expected_fingerprint, fn () => $this->assert_live() );
			}
		);
	}

	/**
	 * @template T of array<string, mixed>
	 * @param Closure():T $operation
	 * @return T
	 */
	private function run_release_op( string $invalid_code, Closure $operation ): array {
		try {
			$this->assert_live();
			return $operation();
		} catch ( ReleaseFailure $failure ) {
			throw $failure;
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( $invalid_code, null, 'not_applicable', $exception );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
	}

	/**
	 * @internal Shared acquire() fingerprint verification, post-acquire liveness check, and synchronous discard.
	 * @param callable():void $assert_live
	 * @return array{inspection:array<string,mixed>,artifact:TemporaryArtifact}
	 */
	public static function finalize_acquire(
		ProspectiveReleaseInspection $fresh,
		?TemporaryArtifact $artifact,
		?string $expected_fingerprint,
		callable $assert_live
	): array {
		if ( ! $artifact instanceof TemporaryArtifact || ( null !== $expected_fingerprint && ! hash_equals( $expected_fingerprint, $fresh->fingerprint_value() ) ) ) {
			$clean = ! $artifact instanceof TemporaryArtifact || self::safe_discard( $artifact );
			throw new ReleaseFailure( 'release_changed', null, $clean ? 'complete' : 'failed' );
		}
		try {
			$assert_live();
		} catch ( ReleaseFailure $failure ) {
			$clean   = self::safe_discard( $artifact );
			$rethrow = new ReleaseFailure( $failure->release_code, $failure->retry_after, $clean ? 'complete' : 'failed', $failure, null, null, $failure->rejections, $failure->fault );
			throw $rethrow;
		}
		return array(
			'inspection' => $fresh->to_array(),
			'artifact'   => $artifact,
		);
	}

	/**
	 * @param array{etag?:string,last_modified?:string} $conditional
	 * @return ReleaseListing
	 */
	public function list_releases( array $conditional = array(), bool $asset_binding = false ): array {
		$conditional = self::conditional( $conditional );
		$this->assert_live();
		try {
			$raw = ( $this->list_releases_callback )( $conditional, $asset_binding );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
		$this->assert_live();
		$envelope = $this->unpack_envelope( $raw, 'list' );

		$not_modified     = $envelope['not_modified'] ?? false;
		$search_exhausted = $envelope['search_exhausted'] ?? false;
		if ( ! is_bool( $not_modified ) || ! is_bool( $search_exhausted ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		$next_conditional = self::normalize_conditional_response( $envelope['conditional'] ?? null );
		$rate_limit       = self::normalize_rate_limit( $envelope['rate_limit'] ?? null );
		if ( $rate_limit['limited'] ) {
			$failure = new ReleaseFailure(
				'rate_limited',
				$rate_limit['retry_after'],
				'not_applicable',
				null,
				null,
				null,
				array(),
				array(
					'reason'      => 'rate_limited',
					'retry_after' => $rate_limit['retry_after'],
					'reset_at'    => $rate_limit['reset_at'],
					'remaining'   => $rate_limit['remaining'],
				)
			);
			throw $failure;
		}
		if ( $not_modified ) {
			return array(
				'candidates'       => array(),
				'conditional'      => $next_conditional,
				'diagnostics'      => null,
				'not_modified'     => true,
				'rate_limit'       => $rate_limit,
				'search_exhausted' => false,
			);
		}

		$raw_candidates = $envelope['candidates'] ?? null;
		if ( ! is_array( $raw_candidates ) || ! array_is_list( $raw_candidates ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		$has_source_diagnostics = array_key_exists( 'diagnostics', $envelope ) && null !== $envelope['diagnostics'];
		$diagnostics            = $has_source_diagnostics
			? self::normalize_source_diagnostics( $envelope['diagnostics'], count( $raw_candidates ) )
			: array(
				'scanned_count' => 0,
				'dropped_count' => 0,
				'drops'         => array(),
				'truncated'     => false,
			);
		$candidates             = array();
		$seen                   = array();
		foreach ( $raw_candidates as $item ) {
			if ( ! $has_source_diagnostics ) {
				++$diagnostics['scanned_count'];
			}
			$reason    = '';
			$candidate = self::project_listed_candidate(
				$item,
				$this->binding['release_channel'],
				fn ( mixed $url ): bool => $this->valid_release_page( $url ),
				$reason,
				$asset_binding,
				$this->binding['canonical_update_uri']
			);
			if ( null === $candidate ) {
				self::record_listing_drop(
					$diagnostics,
					is_array( $item ) ? ( $item['release_identity'] ?? null ) : null,
					is_array( $item ) ? ( $item['tag'] ?? null ) : null,
					$reason
				);
				continue;
			}
			if ( ! isset( $seen[ $candidate['release_identity'] ] ) ) {
				$seen[ $candidate['release_identity'] ] = true;
				$candidates[]                           = $candidate;
			}
		}

		self::sort_listed_releases( $candidates );
		return array(
			'candidates'       => array_slice( $candidates, 0, self::MAX_CANDIDATES ),
			'conditional'      => $next_conditional,
			'diagnostics'      => $diagnostics,
			'not_modified'     => false,
			'rate_limit'       => $rate_limit,
			'search_exhausted' => $search_exhausted,
		);
	}

	/**
	 * @internal Appends a dropped listing sample up to the bounded MAX_CANDIDATES cap and flags truncation.
	 * @param array{scanned_count:int,dropped_count:int,drops:list<array{release_identity:?string,tag:?string,reason:string}>,truncated:bool} $diagnostics
	 */
	public static function record_listing_drop( array &$diagnostics, mixed $release_identity, mixed $tag, string $reason ): void {
		++$diagnostics['dropped_count'];
		if ( count( $diagnostics['drops'] ) < self::MAX_CANDIDATES ) {
			$diagnostics['drops'][] = ReleaseRejection::sample( $release_identity, $tag, $reason );
		} else {
			$diagnostics['truncated'] = true;
		}
	}

	/**
	 * @internal Shared deterministic descending release ordering (version, 3-part tag preference, release identity).
	 * @template T of array{version:string,tag:string,release_identity:string}
	 * @param list<T> $candidates
	 * @param-out list<T> $candidates
	 */
	public static function sort_listed_releases( array &$candidates ): void {
		usort(
			$candidates,
			static function ( array $left, array $right ): int {
				$comparison = ReleaseVersion::compare( $right['version'], $left['version'] );
				if ( null === $comparison ) {
					throw new RuntimeException( 'The release version is invalid.' );
				}
				if ( 0 !== $comparison ) {
					return $comparison;
				}
				$form = self::two_part_tag( $left['tag'] ) <=> self::two_part_tag( $right['tag'] );
				return 0 !== $form ? $form : strcmp( $left['release_identity'], $right['release_identity'] );
			}
		);
	}

	public function inspect_installed(
		string $installed_package_identity,
		string $release_identity,
		?string $expected_tag = null,
		bool $allow_listed_cache = false
	): IdentityDescriptor {
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $installed_package_identity, 255 ) ) {
			throw new InvalidArgumentException( 'The installed package identity is invalid.' );
		}
		list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
		list( $facts )                           = $this->resolve_facts( $release_identity, $expected_tag, null, true, $allow_listed_cache );
		return $this->build_descriptor( $facts, $installed_package_identity );
	}

	public function acquire_installed( IdentityDescriptor $descriptor ): TemporaryArtifact {
		$facts = $descriptor->to_array();
		if ( ! $this->matches_configuration( $facts ) ) {
			throw new InvalidArgumentException( 'The release descriptor does not match the bound target.' );
		}
		list( $fresh, $download ) = $this->resolve_facts( $facts['release_identity'], $facts['tag'], $facts, true );
		$fresh_descriptor         = $this->build_descriptor( $fresh, $facts['installed_package_identity'] );
		if ( ! hash_equals( $descriptor->fingerprint_value(), $fresh_descriptor->fingerprint_value() ) ) {
			throw new ReleaseFailure( 'release_changed' );
		}
		return $this->download_archive(
			$fresh['artifact_filename'],
			$fresh['artifact_size'],
			$fresh['artifact_sha256'],
			$download
		);
	}

	/** @param array<string, mixed> $facts */
	private function build_descriptor( array $facts, string $installed_package_identity ): IdentityDescriptor {
		return IdentityDescriptor::create(
			array_merge(
				$facts,
				array(
					'installed_package_identity' => $installed_package_identity,
					'provider_code'              => $this->binding['provider_code'],
				)
			)
		);
	}

	/** @return array{ProspectiveReleaseInspection,?TemporaryArtifact} */
	private function prospective_proof(
		string $release_identity,
		?string $expected_tag,
		bool $retain_artifact
	): array {
		list( $release, $download ) = $this->resolve_facts( $release_identity, $expected_tag );
		$artifact                   = $this->download_archive(
			$release['artifact_filename'],
			$release['artifact_size'],
			$release['artifact_sha256'],
			$download
		);
		return self::complete_prospective_proof(
			$artifact,
			$release,
			$this->binding,
			$this->binding['provider_code'],
			$retain_artifact
		);
	}

	/**
	 * @internal Shared prospective archive validation, v2 inspection construction, and synchronous discard.
	 * @param array<string, mixed> $release
	 * @param array<string, mixed> $binding
	 * @return array{ProspectiveReleaseInspection,?TemporaryArtifact}
	 */
	public static function complete_prospective_proof(
		TemporaryArtifact $artifact,
		array $release,
		array $binding,
		string $provider_code,
		bool $retain_artifact
	): array {
		$observed_sha256 = $artifact->sha256();
		$observed_size   = $artifact->size();
		try {
			$validator = new PackageIdentityValidator();
			$package   = $artifact->inspect(
				fn ( string $path ): ?array => $validator->inspect_prospective(
					array(
						'artifact_sha256'           => $observed_sha256,
						'artifact_size'             => $observed_size,
						'canonical_update_uri'      => $release['canonical_update_uri'],
						'maximum_artifact_bytes'    => $binding['maximum_artifact_bytes'],
						'php_runtime_version'       => $binding['php_runtime_version'],
						'target_type'               => $release['target_type'],
						'version'                   => $release['version'],
						'wordpress_runtime_version' => $binding['wordpress_runtime_version'],
					),
					$path,
					true
				)
			);
			if ( ! is_array( $package ) ) {
				throw new ReleaseFailure( 'operation_failed' );
			}
			if ( isset( $package['rejections'] ) ) {
				throw ReleaseFailure::rejected_all( $package['rejections'] );
			}
			$inspection = ProspectiveReleaseInspection::create(
				array(
					'artifact_filename'         => $release['artifact_filename'],
					'artifact_identity'         => $release['artifact_identity'],
					'artifact_sha256'           => $observed_sha256,
					'artifact_size'             => $observed_size,
					'assurance_facts'           => $release['assurance_facts'],
					'canonical_update_uri'      => $release['canonical_update_uri'],
					'channel'                   => $release['channel'],
					'commit_identity'           => $release['commit_identity'],
					'main_file'                 => $package['main_file'],
					'maximum_artifact_bytes'    => $binding['maximum_artifact_bytes'],
					'package_root'              => $package['package_root'],
					'php_runtime_version'       => $binding['php_runtime_version'],
					'provider_code'             => $provider_code,
					'release_identity'          => $release['release_identity'],
					'repository_identity'       => $release['repository_identity'],
					'repository_locator'        => $release['repository_locator'],
					'tag'                       => $release['tag'],
					'target_type'               => $release['target_type'],
					'version'                   => $release['version'],
					'wordpress_runtime_version' => $binding['wordpress_runtime_version'],
				)
			);
		} catch ( \Throwable $exception ) {
			$failure = ReleaseDownloadTransport::post_allocation_failure( $exception, self::safe_discard( $artifact ) );
			throw $failure;
		}
		if ( ! $retain_artifact ) {
			if ( ! self::safe_discard( $artifact ) ) {
				throw new ReleaseFailure( 'cleanup_failed', null, 'failed' );
			}
			return array( $inspection, null );
		}
		return array( $inspection, $artifact );
	}

	private static function safe_discard( TemporaryArtifact $artifact ): bool {
		try {
			return $artifact->discard() || $artifact->discard();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Resolves one exact release through the host closure and enforces every custody invariant.
	 *
	 * @param array<string,mixed>|null $locked_descriptor_facts
	 * @return array{0:array<string,mixed>,1:DownloadDescriptor}
	 */
	private function resolve_facts(
		string $expected_release,
		?string $expected_tag,
		?array $locked_descriptor_facts = null,
		bool $throw_invalid_argument = false,
		bool $allow_listed_cache = false
	): array {
		$this->assert_live();
		try {
			$raw = $allow_listed_cache && str_starts_with( $this->binding['source_identity'], 'builtin:' )
				? ( $this->resolve_release_callback )( $expected_release, $expected_tag, $locked_descriptor_facts, true )
				: ( $this->resolve_release_callback )( $expected_release, $expected_tag, $locked_descriptor_facts );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
		$this->assert_live();
		try {
			$data = $this->unpack_envelope( $raw, 'resolve' );
		} catch ( ReleaseFailure $failure ) {
			if (
				$throw_invalid_argument
				&& 'invalid_release' === $failure->release_code
				&& str_starts_with( $this->binding['source_identity'], 'builtin:' )
			) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Chains internal ReleaseFailure.
				throw new InvalidArgumentException( 'The release input is invalid.', 0, $failure );
			}
			throw $failure;
		}

		$repository_identity = $data['repository_identity'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $repository_identity ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		if ( ! hash_equals( $this->binding['stable_repository_identity'], $repository_identity ) ) {
			throw new ReleaseFailure( 'repository_identity_changed', fault: array( 'reason' => 'repository_identity_changed' ) );
		}

		$release_identity = $data['release_identity'] ?? null;
		$tag              = $data['tag'] ?? null;
		$draft            = array_key_exists( 'draft', $data ) ? $data['draft'] : false;
		$prerelease       = array_key_exists( 'prerelease', $data ) ? $data['prerelease'] : false;
		if (
			! IdentityDescriptor::is_bounded_opaque_identity( $release_identity )
			|| ! hash_equals( $expected_release, $release_identity )
			|| ! is_bool( $draft )
			|| ! is_bool( $prerelease )
			|| ! is_string( $tag )
		) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$validated     = self::validate_resolved_tag( $tag, $draft, $prerelease, $expected_tag, $this->binding['release_channel'] );
		$version       = $validated['version'];
		$is_prerelease = $validated['prerelease'];
		$details_url   = array_key_exists( 'details_url', $data ) ? $data['details_url'] : $this->binding['canonical_update_uri'];
		if ( ! $this->valid_release_page( $details_url ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}

		$artifact_filename = $data['artifact_filename'] ?? null;
		$artifact_identity = $data['artifact_identity'] ?? null;
		$artifact_size     = $data['artifact_size'] ?? null;
		$artifact_sha256   = $data['artifact_sha256'] ?? null;
		if (
			! is_string( $artifact_filename )
			|| ! self::valid_zip_name( $artifact_filename )
			|| ! IdentityDescriptor::is_bounded_opaque_identity( $artifact_identity )
			|| ( null !== $artifact_size && ( ! is_int( $artifact_size ) || $artifact_size < 1 ) )
			|| ( null !== $artifact_sha256 && ! IdentityDescriptor::is_sha256( $artifact_sha256 ) )
		) {
			throw ReleaseFailure::rejected( 'asset_metadata_invalid' );
		}
		if ( null !== $artifact_size && $artifact_size > $this->binding['maximum_artifact_bytes'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'asset_too_large', $artifact_size . ' bytes, limit ' . $this->binding['maximum_artifact_bytes'] );
		}

		$raw_assurance = array_key_exists( 'assurance_facts', $data ) ? $data['assurance_facts'] : array();
		$commit        = $data['commit_identity'] ?? null;
		$assurance     = self::normalize_assurance_facts( $raw_assurance, $artifact_sha256, $commit );

		$download = ReleaseDownloadTransport::validate_download_descriptor( $data['download'] ?? null );

		// Capture optional display metadata for the plugins_api modal; malformed or oversized notes never fail resolution.
		if ( 16 <= count( $this->release_display ) ) {
			$this->release_display = array_slice( $this->release_display, -15, null, true );
		}
		$raw_notes                                  = is_string( $data['release_notes'] ?? null ) ? $data['release_notes'] : ( is_string( $data['notes'] ?? null ) ? $data['notes'] : null );
		$raw_html                                   = is_string( $data['changelog_html'] ?? null ) ? $data['changelog_html'] : null;
		$raw_published                              = is_string( $data['published_at'] ?? null ) ? substr( trim( $data['published_at'] ), 0, 64 ) : null;
		$this->release_display[ $release_identity ] = array(
			'notes'          => null !== $raw_notes ? substr( $raw_notes, 0, 65536 ) : null,
			'changelog_html' => null !== $raw_html ? substr( $raw_html, 0, 65536 ) : null,
			'published_at'   => null !== $raw_published && '' !== $raw_published ? $raw_published : null,
			'release_url'    => is_string( $details_url ) ? $details_url : null,
		);

		return array(
			array(
				'artifact_filename'    => $artifact_filename,
				'artifact_identity'    => $artifact_identity,
				'artifact_sha256'      => $artifact_sha256,
				'artifact_size'        => $artifact_size,
				'assurance_facts'      => $assurance,
				'canonical_update_uri' => $this->binding['canonical_update_uri'],
				'channel'              => $this->binding['release_channel'],
				'commit_identity'      => $commit,
				'prerelease'           => $is_prerelease,
				'release_identity'     => $release_identity,
				'repository_identity'  => $repository_identity,
				'repository_locator'   => $this->binding['canonical_repository_locator'],
				'tag'                  => $tag,
				'target_type'          => $this->binding['target_type'],
				'version'              => $version,
			),
			$download,
		);
	}

	/** @param DownloadDescriptor $download */
	private function download_archive(
		string $filename,
		?int $expected_size,
		?string $expected_sha256,
		#[\SensitiveParameter] array $download
	): TemporaryArtifact {
		return ReleaseDownloadTransport::download_archive(
			$filename,
			$expected_size,
			$expected_sha256,
			$download,
			$this->binding['maximum_artifact_bytes'],
			function (): void {
				$this->assert_live();
			},
			$this->liveness_guard
		);
	}

	/** Normalizes ISO-8601 UTC/offset timestamps to canonical UTC Z. */
	public static function normalize_utc_timestamp( mixed $value ): ?string {
		if ( ! is_string( $value ) || 64 < strlen( $value ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/D', $value, $matches ) ) {
			return null;
		}
		$base   = $matches[1];
		$offset = $matches[3];
		if ( 'Z' !== $offset ) {
			$hours   = (int) substr( $offset, 1, 2 );
			$minutes = (int) substr( $offset, 4, 2 );
			if ( $hours > 23 || $minutes > 59 ) {
				return null;
			}
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $base . ( 'Z' === $offset ? '+00:00' : $offset ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if (
			false === $parsed
			|| ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) )
			|| $parsed->format( 'Y-m-d\TH:i:s' ) !== $base
		) {
			return null;
		}
		$utc = $parsed->setTimezone( new \DateTimeZone( 'UTC' ) );
		return $utc->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * @param mixed $value
	 * @return array<string, mixed>
	 */
	private function unpack_envelope( #[\SensitiveParameter] mixed $value, string $stage ): array {
		if ( ! is_array( $value ) || ! is_bool( $value['ok'] ?? null ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		if ( true === $value['ok'] ) {
			return $value;
		}
		$allowed     = 'resolve' === $stage ? self::RESOLVE_FAILURE_CODES : self::LIST_FAILURE_CODES;
		$code        = is_string( $value['code'] ?? null ) && in_array( $value['code'], $allowed, true )
			? $value['code']
			: 'operation_failed';
		$retry_after = is_int( $value['retry_after'] ?? null ) ? $value['retry_after'] : null;
		$rejections  = is_array( $value['rejections'] ?? null ) ? $value['rejections'] : array();
		$fault       = is_array( $value['fault'] ?? null ) ? $value['fault'] : null;
		$failure     = new ReleaseFailure( $code, $retry_after, 'not_applicable', null, null, null, $rejections, $fault );
		throw $failure;
	}

	/**
	 * Validates source-supplied listing diagnostics strictly against ReleaseRejection's closed wire contract.
	 *
	 * @return array{scanned_count:int,dropped_count:int,drops:list<array{release_identity:?string,tag:?string,reason:string}>,truncated:bool}
	 */
	private static function normalize_source_diagnostics( mixed $raw, int $raw_candidate_count ): array {
		if (
			! is_array( $raw )
			|| ! ReleaseRejection::valid_diagnostics( $raw )
			|| $raw['scanned_count'] < $raw['dropped_count'] + $raw_candidate_count
		) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		/** @var array{scanned_count:int,dropped_count:int,drops:list<array{release_identity:?string,tag:?string,reason:string}>,truncated:bool} $raw */
		return $raw;
	}

	/**
	 * Validates draft/tag/expected-tag/channel rules for a resolved release and returns normalized version and prerelease flag.
	 *
	 * @internal Shared by built-in GitHub and host-agnostic release resolution.
	 * @return array{version:string,prerelease:bool}
	 */
	public static function validate_resolved_tag(
		string $tag,
		bool $draft,
		bool $prerelease,
		?string $expected_tag,
		string $channel
	): array {
		if ( $draft ) {
			throw ReleaseFailure::rejected( 'release_draft' );
		}
		$version = self::version_from_tag( $tag );
		if ( null === $version ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'tag_not_version', $tag );
		}
		if ( null !== $expected_tag && ! hash_equals( $expected_tag, $tag ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'tag_mismatch', 'found ' . $tag . ', expected ' . $expected_tag );
		}
		$is_prerelease = $prerelease || ReleaseVersion::is_prerelease( $version );
		if ( 'stable' === $channel && $is_prerelease ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw ReleaseFailure::rejected( 'prerelease_not_allowed', $tag );
		}
		return array(
			'version'    => $version,
			'prerelease' => $is_prerelease,
		);
	}

	/**
	 * Projects and validates a candidate listing item against channel, timestamp, page, and asset bounds.
	 *
	 * @internal Shared by built-in GitHub and host-agnostic release listing.
	 * @param callable(mixed):bool $valid_page
	 * @return ListedRelease|null
	 */
	public static function project_listed_candidate(
		mixed $release,
		string $channel,
		callable $valid_page,
		string &$reason,
		bool $include_binding,
		?string $default_details_url = null,
		bool $require_explicit_flags = false
	): ?array {
		$reason = 'release_metadata_invalid';
		if ( ! is_array( $release ) ) {
			return null;
		}
		$raw_draft      = array_key_exists( 'draft', $release ) ? $release['draft'] : ( $require_explicit_flags ? null : false );
		$raw_prerelease = array_key_exists( 'prerelease', $release ) ? $release['prerelease'] : ( $require_explicit_flags ? null : false );
		$raw_immutable  = array_key_exists( 'publication_immutable', $release ) ? $release['publication_immutable'] : ( $require_explicit_flags ? null : false );
		$raw_details    = array_key_exists( 'details_url', $release ) ? $release['details_url'] : $default_details_url;
		if ( ! is_bool( $raw_draft ) || ! is_bool( $raw_prerelease ) || ! is_string( $release['tag'] ?? null ) ) {
			return null;
		}
		if ( ! is_bool( $raw_immutable ) ) {
			$reason = 'release_immutable_invalid';
			return null;
		}
		if ( $raw_draft ) {
			$reason = 'release_draft';
			return null;
		}
		$release_identity = $release['release_identity'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $release_identity ) || ( $require_explicit_flags && ! is_string( $release['published_at'] ?? null ) ) ) {
			return null;
		}
		$tag     = $release['tag'];
		$version = self::version_from_tag( $tag );
		if ( null !== $version && array_key_exists( 'version', $release ) && null !== $release['version'] ) {
			if ( ! is_string( $release['version'] ) || 0 !== ReleaseVersion::compare( $release['version'], $version ) ) {
				return null;
			}
		}
		$prerelease   = $raw_prerelease || ( is_string( $version ) && ReleaseVersion::is_prerelease( $version ) );
		$published_at = self::normalize_utc_timestamp( $release['published_at'] ?? null );
		$reason       = match ( true ) {
			null === $version => 'tag_not_version',
			'stable' === $channel && $prerelease => 'prerelease_not_allowed',
			null === $published_at => 'release_publication_invalid',
			! $valid_page( $raw_details ) => 'release_page_invalid',
			default => '',
		};
		if ( '' !== $reason ) {
			return null;
		}

		$asset_names = array();
		if ( is_array( $release['expected_asset_names'] ?? null ) && array_is_list( $release['expected_asset_names'] ) ) {
			foreach ( $release['expected_asset_names'] as $name ) {
				if ( is_string( $name ) && self::valid_zip_name( $name ) ) {
					$asset_names[] = $name;
				}
			}
		}
		$asset_binding = array();
		if ( $include_binding && array_key_exists( 'artifact_identity', $release ) && IdentityDescriptor::is_bounded_opaque_identity( $release['artifact_identity'] ) ) {
			$sha256 = $release['artifact_sha256'] ?? null;
			if ( null === $sha256 || IdentityDescriptor::is_sha256( $sha256 ) ) {
				$asset_binding = array(
					'artifact_identity' => $release['artifact_identity'],
					'artifact_sha256'   => $sha256,
				);
			}
		}

		return $asset_binding + array(
			'details_url'           => $raw_details,
			'expected_asset_names'  => array_slice( $asset_names, 0, 2 ),
			'prerelease'            => $prerelease,
			'publication_immutable' => $raw_immutable,
			'published_at'          => $published_at,
			'release_identity'      => $release_identity,
			'tag'                   => $tag,
			'version'               => $version,
		);
	}

	/** @return array{string,?string} */
	private function inspect_input( string $release_identity, ?string $expected_tag ): array {
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $release_identity ) ) {
			throw new InvalidArgumentException( 'The release identity is invalid.' );
		}
		if ( null !== $expected_tag && null === self::version_from_tag( $expected_tag ) ) {
			throw new InvalidArgumentException( 'The expected release tag is invalid.' );
		}
		return array( $release_identity, $expected_tag );
	}

	/** @param array<string, mixed> $facts */
	private function matches_configuration( array $facts ): bool {
		$pairs = array(
			'canonical_update_uri' => 'canonical_update_uri',
			'channel'              => 'release_channel',
			'provider_code'        => 'provider_code',
			'repository_identity'  => 'stable_repository_identity',
			'repository_locator'   => 'canonical_repository_locator',
			'target_type'          => 'target_type',
		);
		foreach ( $pairs as $fact => $configuration ) {
			if ( ! is_string( $facts[ $fact ] ?? null ) || ! hash_equals( $this->binding[ $configuration ], $facts[ $fact ] ) ) {
				return false;
			}
		}
		return null === ( $facts['artifact_size'] ?? null )
			|| ( is_int( $facts['artifact_size'] ) && $facts['artifact_size'] <= $this->binding['maximum_artifact_bytes'] );
	}

	/**
	 * Validates an HTTPS page URL against $expected_origin (no query, fragment, port, or userinfo) and returns its non-empty path.
	 *
	 * @internal Shared release-page URL check backed by HttpTransferPolicy.
	 */
	public static function valid_https_page_path( mixed $url, string $expected_origin ): ?string {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || str_contains( $url, '?' ) || str_contains( $url, '#' ) ) {
			return null;
		}
		$origin = HttpTransferPolicy::normalize_origin( $url, true );
		if ( null === $origin || ! hash_equals( $expected_origin, $origin ) ) {
			return null;
		}
		// Reject explicit ports (including :443) and missing paths after the scheme + host.
		$after_scheme = substr( $url, strlen( 'https://' ) );
		$slash        = strpos( $after_scheme, '/' );
		if ( false === $slash || str_contains( substr( $after_scheme, 0, $slash ), ':' ) ) {
			return null;
		}
		$path = substr( $after_scheme, $slash );
		return '' !== $path && '/' !== $path ? $path : null;
	}

	private function valid_release_page( mixed $url ): bool {
		return null !== self::valid_https_page_path( $url, $this->binding['web_origin'] );
	}

	private function assert_live(): void {
		self::assert_guards_live( $this->operation_guard, $this->liveness_guard );
	}

	/**
	 * @internal Shared operation/liveness guard enforcement for built-in and custom release services.
	 * @param null|callable():bool    $operation_guard
	 * @param null|callable():?string $liveness_guard
	 */
	public static function assert_guards_live( ?callable $operation_guard, ?callable $liveness_guard ): void {
		try {
			if ( null !== $operation_guard && true !== $operation_guard() ) {
				throw new RuntimeException( 'Provider operation is unavailable.' );
			}
		} catch ( \Throwable ) {
			throw new ReleaseFailure( 'runtime_unavailable' );
		}
		if ( null === $liveness_guard ) {
			return;
		}
		try {
			$code = $liveness_guard();
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'runtime_unavailable', null, 'not_applicable', $exception );
		}
		if ( null !== $code ) {
			throw new ReleaseFailure( 'runtime_unavailable' );
		}
	}

	/**
	 * Validates optional host assurance facts and derives the canonical 8-key assurance map.
	 *
	 * @return array<string, bool>
	 */
	private static function normalize_assurance_facts( mixed $raw_assurance, ?string $artifact_sha256, mixed $commit ): array {
		if ( ! is_array( $raw_assurance ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		foreach ( $raw_assurance as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::HOST_ASSURANCE_FACT_KEYS, true ) || ! is_bool( $value ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
		}
		if ( null !== $commit && ! IdentityDescriptor::is_bounded_opaque_identity( $commit ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$trusted_digest        = null !== $artifact_sha256;
		$publication_immutable = $raw_assurance['publication_immutable'] ?? false;
		$provenance_verified   = $raw_assurance['provenance_verified'] ?? false;
		return array(
			'exact_artifact_identity'       => true,
			'exact_commit_identity'         => null !== $commit,
			'exact_reacquisition_supported' => true,
			'exact_release_identity'        => true,
			'provenance_verified'           => $trusted_digest && $provenance_verified,
			'publication_immutable'         => $trusted_digest && $publication_immutable,
			'repository_identity_stable'    => true,
			'trusted_digest_source'         => $trusted_digest,
		);
	}

	/**
	 * @internal Shared conditional request validation.
	 * @param array{etag?:string,last_modified?:string} $conditional
	 * @return array{etag:?string,last_modified:?string}
	 */
	public static function conditional( array $conditional ): array {
		if ( array_diff( array_keys( $conditional ), array( 'etag', 'last_modified' ) ) ) {
			throw new InvalidArgumentException( 'The conditional state is invalid.' );
		}
		$etag          = $conditional['etag'] ?? null;
		$last_modified = $conditional['last_modified'] ?? null;
		if (
			( null !== $etag && ! self::valid_etag( $etag ) )
			|| ( null !== $last_modified && ! self::valid_last_modified( $last_modified ) )
		) {
			throw new InvalidArgumentException( 'The conditional state is invalid.' );
		}
		return array(
			'etag'          => $etag,
			'last_modified' => $last_modified,
		);
	}

	/** @return array{etag:?string,last_modified:?string} */
	private static function normalize_conditional_response( mixed $value ): array {
		$etag          = is_array( $value ) ? ( $value['etag'] ?? null ) : null;
		$last_modified = is_array( $value ) ? ( $value['last_modified'] ?? null ) : null;
		return array(
			'etag'          => is_string( $etag ) && self::valid_etag( $etag ) ? $etag : null,
			'last_modified' => is_string( $last_modified ) && self::valid_last_modified( $last_modified ) ? $last_modified : null,
		);
	}

	/** @return array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int} */
	private static function normalize_rate_limit( mixed $value ): array {
		$value       = is_array( $value ) ? $value : array();
		$limited     = true === ( $value['limited'] ?? false );
		$remaining   = is_int( $value['remaining'] ?? null ) && $value['remaining'] >= 0 ? $value['remaining'] : null;
		$reset_at    = is_int( $value['reset_at'] ?? null ) && $value['reset_at'] >= 0 ? $value['reset_at'] : null;
		$retry_after = $limited
			? ( is_int( $value['retry_after'] ?? null ) && $value['retry_after'] >= 1 && $value['retry_after'] <= 86400 ? $value['retry_after'] : null )
			: 0;
		return array(
			'limited'     => $limited,
			'remaining'   => $remaining,
			'reset_at'    => $reset_at,
			'retry_after' => $retry_after,
		);
	}

	/** @internal Shared release-tag normalization helper. */
	public static function version_from_tag( string $tag ): ?string {
		if ( strlen( $tag ) > ReleaseVersion::MAX_LENGTH + 1 ) {
			return null;
		}
		$version    = str_starts_with( $tag, 'v' ) ? substr( $tag, 1 ) : $tag;
		$normalized = ReleaseVersion::normalize_header( $version );
		return null === $normalized ? null : ReleaseVersion::normalize( $normalized );
	}

	/** @internal Shared tie-breaker preferring 3-part tags over 2-part tags. */
	public static function two_part_tag( string $tag ): int {
		return 1 === preg_match( '/\Av?\d+\.\d+\z/D', $tag ) ? 1 : 0;
	}

	/** @internal Shared safe release ZIP filename validator. */
	public static function valid_zip_name( string $name ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di', $name );
	}

	/** @internal Shared HTTP ETag validator. */
	public static function valid_etag( mixed $value ): bool {
		return is_string( $value )
			&& strlen( $value ) <= 512
			&& 1 === preg_match( '/\A(?:W\/)?"[\x21\x23-\x7E]*"\z/D', $value );
	}

	/** @internal Shared HTTP IMF-fixdate Last-Modified validator. */
	public static function valid_last_modified( mixed $value ): bool {
		return is_string( $value )
			&& strlen( $value ) <= 128
			&& 1 === preg_match(
				'/\A(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} '
				. '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} '
				. '[0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/D',
				$value
			);
	}

	/**
	 * @internal Returns optional non-blocking display metadata captured for a resolved release.
	 * @return array{notes:?string,changelog_html:?string,published_at:?string,release_url:?string}
	 */
	public function release_display_metadata( string $release_identity ): array {
		return $this->release_display[ $release_identity ] ?? array(
			'notes'          => null,
			'changelog_html' => null,
			'published_at'   => null,
			'release_url'    => null,
		);
	}
}
