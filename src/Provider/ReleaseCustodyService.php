<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\FileCustody;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\RegularFileStat;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RuntimeException;

/**
 * Host-agnostic release validation, Hop-1/redirect download custody, and v2 fingerprinting.
 *
 * Wraps caller-supplied array/scalar/closure host protocol callbacks inside the selected
 * runtime root so the updater retains 100% of download custody, redirect auth stripping,
 * byte-ceiling enforcement, on-disk SHA-256 hashing, and synchronous temp-file cleanup.
 *
 * @internal
 * @phpstan-type ListedRelease array{
 *   artifact_identity?:string,
 *   artifact_sha256?:?string,
 *   details_url:string,
 *   expected_asset_names:list<string>,
 *   prerelease:bool,
 *   publication_immutable:bool,
 *   published_at:string,
 *   release_identity:string,
 *   tag:string,
 *   version:string
 * }
 * @phpstan-type ReleaseListing array{
 *   candidates:list<ListedRelease>,
 *   conditional:array{etag:?string,last_modified:?string},
 *   diagnostics:array{scanned_count:int,dropped_count:int,drops:list<array{release_identity:?string,tag:?string,reason:string}>,truncated:bool}|null,
 *   not_modified:bool,
 *   rate_limit:array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int},
 *   search_exhausted:bool
 * }
 * @phpstan-type DownloadDescriptor array{
 *   url:string,
 *   allowed_origins:non-empty-list<string>,
 *   headers:array<string,string>,
 *   authorize:?Closure
 * }
 */
final class ReleaseCustodyService {

	private const MAX_CANDIDATES        = 8;
	private const MAX_REDIRECTS         = 5;
	private const DOWNLOAD_HTTP_TIMEOUT = 120;
	private const CONFIGURATION_KEYS    = array(
		'canonical_repository_locator',
		'canonical_update_uri',
		'maximum_artifact_bytes',
		'php_runtime_version',
		'provider_code',
		'release_channel',
		'source_identity',
		'stable_repository_identity',
		'target_type',
		'web_origin',
		'wordpress_runtime_version',
	);
	private const ASSURANCE_FACT_KEYS   = array(
		'exact_artifact_identity',
		'exact_commit_identity',
		'exact_reacquisition_supported',
		'exact_release_identity',
		'provenance_verified',
		'publication_immutable',
		'repository_identity_stable',
		'trusted_digest_source',
	);
	private const FORBIDDEN_STATIC_HDRS = array(
		'authorization',
		'proxy-authorization',
		'private-token',
		'cookie',
		'host',
	);
	private const LIST_FAILURE_CODES    = array(
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'rate_limited',
		'plan_feature_unavailable',
		'release_unavailable',
		'operation_failed',
		'runtime_unavailable',
	);
	private const RESOLVE_FAILURE_CODES = array(
		'credential_unavailable',
		'repository_access_unavailable',
		'repository_identity_changed',
		'rate_limited',
		'plan_feature_unavailable',
		'release_unavailable',
		'operation_failed',
		'runtime_unavailable',
		'package_incompatible',
		'invalid_release',
	);

	/** @var array<string, mixed> */
	private array $binding;
	private Closure $list_releases_callback;
	private Closure $resolve_release_callback;
	/** @var null|Closure():?string */
	private ?Closure $liveness_guard;
	/** @var null|Closure():bool */
	private ?Closure $operation_guard;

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
			! self::exact_keys( $configuration, self::CONFIGURATION_KEYS )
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

		$this->binding                  = self::ordered( $configuration, self::CONFIGURATION_KEYS );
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
		$raw_wordpress = $GLOBALS['wp_version'] ?? null;
		$wordpress     = is_string( $raw_wordpress ) ? RuntimeVersion::wordpress( $raw_wordpress ) : null;
		$php           = RuntimeVersion::php( PHP_VERSION );
		if ( ! is_string( $wordpress ) || ! is_string( $php ) ) {
			throw new RuntimeException( 'The release runtime is unavailable.' );
		}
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
		$source     = $declaration['source'] ?? null;
		$web_origin = is_array( $source ) && is_string( $source['web_origin'] ?? null )
			? CanonicalUpdateUri::canonicalize_origin( $source['web_origin'] )
			: null;
		if ( null === $web_origin ) {
			return array(
				'web_origin'    => null,
				'uri'           => null,
				'invalid_field' => 'source',
			);
		}
		$locator = $declaration['repository_locator'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $locator, 512 ) ) {
			return array(
				'web_origin'    => $web_origin,
				'uri'           => null,
				'invalid_field' => 'repository_locator',
			);
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			$declared = is_string( $declaration['canonical_update_uri'] )
				? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] )
				: null;
			if ( null === $declared || ! str_starts_with( $declared, $web_origin . '/' ) || strlen( $declared ) <= strlen( $web_origin ) + 1 ) {
				return array(
					'web_origin'    => $web_origin,
					'uri'           => null,
					'invalid_field' => 'canonical_update_uri',
				);
			}
			return array(
				'web_origin'    => $web_origin,
				'uri'           => $declared,
				'invalid_field' => null,
			);
		}
		$derived = CanonicalUpdateUri::canonicalize( $web_origin . '/' . $locator );
		if ( null === $derived ) {
			return array(
				'web_origin'    => $web_origin,
				'uri'           => null,
				'invalid_field' => 'repository_locator',
			);
		}
		return array(
			'web_origin'    => $web_origin,
			'uri'           => $derived,
			'invalid_field' => null,
		);
	}

	/**
	 * @internal Release-source operation.
	 * @param array{etag?:string,last_modified?:string} $conditional
	 * @return ReleaseListing
	 */
	public function list( array $conditional = array(), bool $asset_binding = false ): array {
		try {
			$this->assert_live();
			$result = $this->list_releases( $conditional, $asset_binding );
			$this->assert_live();
			return $result;
		} catch ( ReleaseFailure $failure ) {
			throw $failure;
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'invalid_configuration', null, 'not_applicable', $exception );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
	}

	/**
	 * @internal Release-source operation.
	 * @return array<string, mixed>
	 */
	public function inspect( string $release_identity, string $expected_tag ): array {
		try {
			$this->assert_live();
			$result = $this->inspect_prospective( $release_identity, $expected_tag );
			$this->assert_live();
			return $result->to_array();
		} catch ( ReleaseFailure $failure ) {
			throw $failure;
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'invalid_release', null, 'not_applicable', $exception );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
	}

	/**
	 * @internal Release-source operation.
	 * @return array{inspection:array<string,mixed>,artifact:TemporaryArtifact}
	 */
	public function acquire( string $release_identity, string $expected_tag, ?string $expected_fingerprint = null ): array {
		if ( null !== $expected_fingerprint && 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) {
			throw new ReleaseFailure( 'invalid_release' );
		}
		try {
			$this->assert_live();
			list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
			list( $fresh, $artifact )                = $this->prospective_proof( $release_identity, $expected_tag, true );
			return self::finalize_acquire(
				$fresh,
				$artifact,
				$expected_fingerprint,
				function (): void {
					$this->assert_live();
				}
			);
		} catch ( ReleaseFailure $failure ) {
			throw $failure;
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'invalid_release', null, 'not_applicable', $exception );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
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
			$clean = ! $artifact instanceof TemporaryArtifact || ( $artifact->discard() || $artifact->discard() );
			throw new ReleaseFailure( 'release_changed', null, $clean ? 'complete' : 'failed' );
		}
		try {
			$assert_live();
		} catch ( ReleaseFailure $failure ) {
			$clean   = $artifact->discard() || $artifact->discard();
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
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
		$candidates  = array();
		$seen        = array();
		$diagnostics = array(
			'scanned_count' => 0,
			'dropped_count' => 0,
			'drops'         => array(),
			'truncated'     => false,
		);
		foreach ( $raw_candidates as $item ) {
			++$diagnostics['scanned_count'];
			$reason    = '';
			$candidate = $this->listed_release( $item, $reason, $asset_binding );
			if ( null === $candidate ) {
				++$diagnostics['dropped_count'];
				if ( count( $diagnostics['drops'] ) < self::MAX_CANDIDATES ) {
					$diagnostics['drops'][] = ReleaseRejection::sample(
						is_array( $item ) ? ( $item['release_identity'] ?? null ) : null,
						is_array( $item ) ? ( $item['tag'] ?? null ) : null,
						$reason
					);
				} else {
					$diagnostics['truncated'] = true;
				}
				continue;
			}
			if ( ! isset( $seen[ $candidate['release_identity'] ] ) ) {
				$seen[ $candidate['release_identity'] ] = true;
				$candidates[]                           = $candidate;
			}
		}

		self::sort_listed_releases( $candidates );
		if ( count( $candidates ) > self::MAX_CANDIDATES ) {
			$search_exhausted = true;
		}
		return array(
			'candidates'       => array_slice( $candidates, 0, self::MAX_CANDIDATES ),
			'conditional'      => $next_conditional,
			'diagnostics'      => $diagnostics['scanned_count'] <= 40 ? $diagnostics : null,
			'not_modified'     => false,
			'rate_limit'       => $rate_limit,
			'search_exhausted' => $search_exhausted,
		);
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
		?string $expected_tag = null
	): IdentityDescriptor {
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $installed_package_identity, 255 ) ) {
			throw new InvalidArgumentException( 'The installed package identity is invalid.' );
		}
		list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
		list( $facts )                           = $this->resolve_facts( $release_identity, $expected_tag );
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

	public function acquire_installed( IdentityDescriptor $descriptor ): TemporaryArtifact {
		$facts = $descriptor->to_array();
		if ( ! $this->matches_configuration( $facts ) ) {
			throw new InvalidArgumentException( 'The release descriptor does not match the bound target.' );
		}
		list( $fresh, $download ) = $this->resolve_facts( $facts['release_identity'], $facts['tag'] );
		$fresh_descriptor         = IdentityDescriptor::create(
			array_merge(
				$fresh,
				array(
					'installed_package_identity' => $facts['installed_package_identity'],
					'provider_code'              => $this->binding['provider_code'],
				)
			)
		);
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

	public function inspect_prospective(
		string $release_identity,
		?string $expected_tag = null
	): ProspectiveReleaseInspection {
		list( $release_identity, $expected_tag ) = $this->inspect_input( $release_identity, $expected_tag );
		list( $inspection, $artifact )           = $this->prospective_proof( $release_identity, $expected_tag, false );
		unset( $artifact );
		return $inspection;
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
	 * @param array<string, mixed>                              $release
	 * @param array<string, mixed>                              $binding
	 * @param null|callable(\Throwable, bool):ReleaseFailure    $failure_mapper
	 * @return array{ProspectiveReleaseInspection,?TemporaryArtifact}
	 */
	public static function complete_prospective_proof(
		TemporaryArtifact $artifact,
		array $release,
		array $binding,
		string $provider_code,
		bool $retain_artifact,
		?callable $failure_mapper = null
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
					$path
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
			$clean = false;
			try {
				$clean = $artifact->discard() || $artifact->discard();
			} catch ( \Throwable ) {
				$clean = false;
			}
			$failure = null !== $failure_mapper
				? $failure_mapper( $exception, $clean )
				: self::post_allocation_failure( $exception, $clean );
			throw $failure;
		}
		if ( ! $retain_artifact ) {
			if ( ! ( $artifact->discard() || $artifact->discard() ) ) {
				throw new ReleaseFailure( 'cleanup_failed', null, 'failed' );
			}
			return array( $inspection, null );
		}
		return array( $inspection, $artifact );
	}

	/**
	 * Resolves one exact release through the host closure and enforces every custody invariant.
	 *
	 * @return array{0:array<string,mixed>,1:DownloadDescriptor}
	 */
	private function resolve_facts( string $expected_release, ?string $expected_tag ): array {
		$this->assert_live();
		try {
			$raw = ( $this->resolve_release_callback )( $expected_release, $expected_tag );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
		$this->assert_live();
		$data = $this->unpack_envelope( $raw, 'resolve' );

		$repository_identity = $data['repository_identity'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $repository_identity ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		if ( ! hash_equals( $this->binding['stable_repository_identity'], $repository_identity ) ) {
			throw new ReleaseFailure( 'repository_identity_changed', fault: array( 'reason' => 'repository_identity_changed' ) );
		}

		$release_identity = $data['release_identity'] ?? null;
		$tag              = $data['tag'] ?? null;
		$draft            = $data['draft'] ?? false;
		$prerelease       = $data['prerelease'] ?? null;
		if (
			! IdentityDescriptor::is_bounded_opaque_identity( $release_identity )
			|| ! hash_equals( $expected_release, $release_identity )
			|| ! is_bool( $draft )
			|| ! is_bool( $prerelease )
			|| ! is_string( $tag )
		) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( $draft ) {
			throw ReleaseFailure::rejected( 'release_draft' );
		}
		$version = self::version_from_tag( $tag );
		if ( null === $version ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'tag_not_version', $tag );
		}
		if ( null !== $expected_tag && ! hash_equals( $expected_tag, $tag ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'tag_mismatch', 'found ' . $tag . ', expected ' . $expected_tag );
		}
		$is_prerelease = $prerelease || ReleaseVersion::is_prerelease( $version );
		if ( 'stable' === $this->binding['release_channel'] && $is_prerelease ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'prerelease_not_allowed', $tag );
		}
		if ( ! $this->valid_release_page( $data['details_url'] ?? null ) ) {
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
			|| ( null !== $artifact_sha256 && ( ! is_string( $artifact_sha256 ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 ) ) )
		) {
			throw ReleaseFailure::rejected( 'asset_metadata_invalid' );
		}
		if ( null !== $artifact_size && $artifact_size > $this->binding['maximum_artifact_bytes'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'asset_too_large', $artifact_size . ' bytes, limit ' . $this->binding['maximum_artifact_bytes'] );
		}

		$raw_assurance = $data['assurance_facts'] ?? null;
		$commit        = $data['commit_identity'] ?? null;
		$assurance     = self::normalize_assurance_facts( $raw_assurance, $artifact_sha256, $commit );

		$download = $this->validate_download_descriptor( $data['download'] ?? null );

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

	/**
	 * Executes updater-owned Hop-1 download and redirect following with auth stripping, byte ceiling, and on-disk SHA-256.
	 *
	 * Validates the Hop-1 URL and executes the one-request authorizer before allocating any temp file so
	 * `credential_unavailable` and Hop-1 validation errors preserve `cleanup_status = 'not_applicable'`.
	 *
	 * @param DownloadDescriptor $download
	 */
	private function download_archive(
		string $filename,
		?int $expected_size,
		?string $expected_sha256,
		#[\SensitiveParameter] array $download
	): TemporaryArtifact {
		list( $current_url, $current_origin, $headers, $credential_present ) = $this->prepare_hop1_request( $download );

		$path             = null;
		$initial_identity = null;
		try {
			list( $path, $initial_identity ) = self::allocate_temp_file( $filename );
			$response                        = $this->stream_download(
				$current_url,
				$current_origin,
				$download['allowed_origins'],
				$headers,
				$this->binding['maximum_artifact_bytes'],
				$path
			);
			self::require_http_success( self::response_code( $response ), false, $credential_present );
			list( $identity, $sha256 ) = self::verify_downloaded_file(
				$path,
				$this->binding['maximum_artifact_bytes'],
				$expected_size,
				$expected_sha256
			);
			$this->assert_live();
			return new TemporaryArtifact( $path, $sha256, $identity, $this->liveness_guard );
		} catch ( \Throwable $exception ) {
			if ( is_string( $path ) && is_array( $initial_identity ) ) {
				$clean = self::remove_temp_file( $path, $initial_identity );
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
				throw self::post_allocation_failure( $exception, $clean );
			}
			if ( $exception instanceof ReleaseFailure ) {
				throw $exception;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception );
		}
	}

	/**
	 * @internal Shared post-stream byte-ceiling, optional size parity, and on-disk SHA-256 verification.
	 * @return array{0:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int},1:string}
	 */
	public static function verify_downloaded_file(
		string $path,
		int $maximum_artifact_bytes,
		?int $expected_size,
		?string $expected_sha256
	): array {
		$identity = FileCustody::identity( $path );
		if ( null === $identity || $identity['size'] < 1 ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( $identity['size'] > $maximum_artifact_bytes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'asset_too_large', $identity['size'] . ' bytes, limit ' . $maximum_artifact_bytes );
		}
		if ( null !== $expected_size && $identity['size'] !== $expected_size ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'download_size_mismatch', 'downloaded ' . $identity['size'] . ' bytes, expected ' . $expected_size );
		}
		$sha256 = hash_file( 'sha256', $path );
		if ( ! is_string( $sha256 ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( null !== $expected_sha256 && ! hash_equals( $expected_sha256, $sha256 ) ) {
			throw ReleaseFailure::rejected( 'download_digest_mismatch' );
		}
		return array( $identity, $sha256 );
	}

	/**
	 * Validates the Hop-1 URL and executes the optional Hop-1 authorizer before any temp-file allocation.
	 *
	 * @param DownloadDescriptor $download
	 * @return array{0:string,1:string,2:array<string,string>,3:bool}
	 */
	private function prepare_hop1_request( #[\SensitiveParameter] array $download ): array {
		$hop1_reason = null;
		$current_url = self::validated_https_url( $download['url'], $download['allowed_origins'], $hop1_reason );
		if ( null === $current_url ) {
			$failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => $hop1_reason ?? 'redirect_blocked' ) );
			throw $failure;
		}
		$current_origin = self::url_origin( $current_url );
		if ( null === $current_origin ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'redirect_blocked' ) );
		}
		$headers = array( 'User-Agent' => 'ran-wp-release-updater' );
		foreach ( $download['headers'] as $name => $value ) {
			$headers[ $name ] = $value;
		}
		$credential_present = false;
		if ( null !== $download['authorize'] ) {
			list( $headers, $credential_present ) = $this->apply_hop1_authorizer( $current_url, $headers, $download['authorize'] );
		}
		return array( $current_url, $current_origin, $headers, $credential_present );
	}

	/**
	 * @param non-empty-list<string> $allowed_origins
	 * @param array<string,string>   $headers
	 * @return array<string,mixed>
	 */
	private function stream_download(
		string $current_url,
		string $current_origin,
		array $allowed_origins,
		#[\SensitiveParameter] array $headers,
		int $limit,
		string $filename
	): array {
		$credentials_bound = true;
		for ( $redirects = 0; ; ++$redirects ) {
			$this->assert_live();
			$response = self::send_stream_request( $current_url, $headers, $limit, $filename );
			$this->assert_live();
			$status = self::response_code( $response );
			if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}
			if ( $redirects >= self::MAX_REDIRECTS ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'redirect_blocked' ) );
			}
			self::reset_stream_target( $filename );
			$redirect_reason = null;
			$next_url        = self::validated_https_url( self::response_header( $response, 'location' ), null, $redirect_reason );
			if ( null === $next_url ) {
				$failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => $redirect_reason ?? 'redirect_blocked' ) );
				throw $failure;
			}
			$next_origin = self::url_origin( $next_url );
			if ( null === $next_origin ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'redirect_blocked' ) );
			}
			if ( ! hash_equals( $current_origin, $next_origin ) || ! in_array( $next_origin, $allowed_origins, true ) ) {
				$credentials_bound = false;
			}
			if ( ! $credentials_bound ) {
				$headers = self::strip_auth_headers( $headers );
			}
			$current_url    = $next_url;
			$current_origin = $next_origin;
		}
	}

	/**
	 * Invokes the one-request Hop-1 authorizer and enforces the strict cross-host header allowlist.
	 *
	 * Only `Authorization` (`Bearer`, `Basic`, `token`) and `Private-Token` are admitted; `Cookie`,
	 * arbitrary headers, and CR/LF/control characters fail closed.
	 *
	 * @param array<string,string> $headers
	 * @return array{0:array<string,string>,1:bool}
	 */
	private function apply_hop1_authorizer(
		string $url,
		#[\SensitiveParameter] array $headers,
		#[\SensitiveParameter] Closure $authorize
	): array {
		try {
			$auth = $authorize( $url );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'credential_unavailable', null, 'not_applicable', $exception, fault: array( 'reason' => 'credential_resolver_failed' ) );
		}
		if ( null === $auth || array() === $auth ) {
			return array( $headers, false );
		}
		if ( ! is_array( $auth ) || array_is_list( $auth ) ) {
			throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
		}
		$seen_lower = array();
		foreach ( $auth as $raw_name => $raw_value ) {
			if ( ! is_string( $raw_name ) || ! is_string( $raw_value ) || '' === $raw_value || 4096 < strlen( $raw_value ) ) {
				throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
			}
			$lower = strtolower( $raw_name );
			if ( isset( $seen_lower[ $lower ] ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_value ) ) {
				throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
			}
			$seen_lower[ $lower ] = true;
			if ( 'authorization' === $lower ) {
				if ( 1 !== preg_match( '/\A(?:Bearer|Basic|token) [\x21-\x7E]+\z/Di', $raw_value ) ) {
					throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
				}
				$headers['Authorization'] = $raw_value;
				continue;
			}
			if ( 'private-token' === $lower ) {
				if ( 1 !== preg_match( '/\A[\x21-\x7E]+\z/D', $raw_value ) ) {
					throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
				}
				$headers['Private-Token'] = $raw_value;
				continue;
			}
			throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
		}
		return array( $headers, true );
	}

	/**
	 * Strips Hop-1 auth and content-negotiation headers permanently when leaving the Hop-1 origin.
	 *
	 * @param array<string,string> $headers
	 * @return array<string,string>
	 */
	private static function strip_auth_headers( #[\SensitiveParameter] array $headers ): array {
		$stripped = array();
		foreach ( $headers as $name => $value ) {
			$lower = strtolower( $name );
			if ( in_array( $lower, array( 'authorization', 'proxy-authorization', 'private-token', 'cookie', 'accept' ), true ) ) {
				continue;
			}
			$stripped[ $name ] = $value;
		}
		return $stripped;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,mixed>
	 */
	private static function send_stream_request( string $url, #[\SensitiveParameter] array $headers, int $limit, string $filename ): array {
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! function_exists( 'is_wp_error' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'transport_other' ) );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'filename'            => $filename,
				'headers'             => $headers,
				'limit_response_size' => PHP_INT_MAX === $limit ? PHP_INT_MAX : $limit + 1,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'stream'              => true,
				'timeout'             => self::DOWNLOAD_HTTP_TIMEOUT,
			)
		);
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			$failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => self::classify_transport_error( $response ) ) );
			throw $failure;
		}
		self::response_code( $response );
		return $response;
	}

	/** @internal Shared HTTP status-to-ReleaseFailure classifier for built-in and custom release sources. */
	public static function require_http_success( int $status, bool $missing_is_read_unavailable, ?bool $credential_present ): void {
		if ( 200 <= $status && 299 >= $status ) {
			return;
		}
		list( $code, $reason ) = match ( true ) {
			402 === $status => array( 'plan_feature_unavailable', 'plan_feature_unavailable' ),
			429 === $status => array( 'rate_limited', 'rate_limited' ),
			401 === $status => array( 'repository_access_unavailable', 'http_401' ),
			403 === $status => array( 'repository_access_unavailable', 'http_403' ),
			404 === $status => array( $missing_is_read_unavailable ? 'repository_access_unavailable' : 'release_unavailable', 'http_404' ),
			422 === $status => array( 'operation_failed', 'http_422' ),
			$status >= 500 && $status <= 599 => array( 'operation_failed', 'http_5xx' ),
			default => array( 'operation_failed', 'response_invalid' ),
		};
		$failure = new ReleaseFailure(
			$code,
			null,
			'not_applicable',
			null,
			null,
			null,
			array(),
			array(
				'reason'             => $reason,
				'http_status'        => $status,
				'credential_present' => $credential_present,
			)
		);
		throw $failure;
	}

	/**
	 * Normalizes an ISO-8601 UTC or offset timestamp (e.g. `+00:00`, `-00:00`, `+02:00`) to canonical UTC `Z`.
	 *
	 * @internal Shared between built-in and custom release sources.
	 */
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
	 * @internal Classifies a WordPress HTTP error into a closed transport fault reason.
	 */
	public static function classify_transport_error( mixed $response ): string {
		if ( ! $response instanceof \WP_Error ) {
			return 'transport_other';
		}
		$code    = strtolower( (string) $response->get_error_code() );
		$message = is_callable( array( $response, 'get_error_message' ) ) ? strtolower( (string) $response->get_error_message() ) : '';
		if (
			str_contains( $code, 'timeout' )
			|| str_contains( $code, 'timed_out' )
			|| 1 === preg_match( '/\bcurl error 28\b|operation timed out|timed out|\btimeout\b/', $message )
		) {
			return 'http_timeout';
		}
		if (
			str_contains( $code, 'dns' )
			|| str_contains( $code, 'resolve' )
			|| 1 === preg_match( '/\bcurl error 6\b|could(?: not|n\'t) resolve host|name or service not known|nodename nor servname|temporary failure in name resolution|getaddrinfo/', $message )
		) {
			return 'dns_failed';
		}
		if (
			str_contains( $code, 'ssl' )
			|| str_contains( $code, 'tls' )
			|| str_contains( $code, 'cert' )
			|| 1 === preg_match( '/\bcurl error (?:35|51|58|59|60|66|77|80|83|90|91)\b|\b(?:ssl|tls)\b|certificate/', $message )
		) {
			return 'tls_failed';
		}
		return 'transport_other';
	}

	/**
	 * @internal Checks standard Azure/S3/generic signed download URL expiry parameters.
	 */
	public static function signed_url_expired( string $query ): bool {
		if ( '' === $query ) {
			return false;
		}
		$values = array();
		foreach ( explode( '&', $query ) as $pair ) {
			list( $raw_key, $raw_value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$key                         = strtolower( rawurldecode( $raw_key ) );
			if ( ! in_array( $key, array( 'se', 'expires', 'x-amz-date', 'x-amz-expires' ), true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $values ) ) {
				return true;
			}
			$values[ $key ] = rawurldecode( $raw_value );
		}
		if ( array() === $values ) {
			return false;
		}
		$families = ( array_key_exists( 'se', $values ) ? 1 : 0 )
			+ ( array_key_exists( 'expires', $values ) ? 1 : 0 )
			+ ( ( array_key_exists( 'x-amz-date', $values ) || array_key_exists( 'x-amz-expires', $values ) ) ? 1 : 0 );
		if ( 1 !== $families ) {
			return true;
		}
		if ( array_key_exists( 'se', $values ) ) {
			if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z/D', $values['se'] ) ) {
				return true;
			}
			$expires_at = self::exact_utc_date( '!Y-m-d\TH:i:s\Z', substr( $values['se'], 0, 19 ) . 'Z' );
			return null === $expires_at || $expires_at <= time();
		}
		if ( array_key_exists( 'expires', $values ) ) {
			return 1 !== preg_match( '/\A\d{1,12}\z/D', $values['expires'] ) || (int) $values['expires'] <= time();
		}
		if (
			! isset( $values['x-amz-date'], $values['x-amz-expires'] )
			|| 1 !== preg_match( '/\A\d{8}T\d{6}Z\z/D', $values['x-amz-date'] )
			|| 1 !== preg_match( '/\A\d{1,7}\z/D', $values['x-amz-expires'] )
		) {
			return true;
		}
		$issued_at = self::exact_utc_date( '!Ymd\THis\Z', $values['x-amz-date'] );
		return null === $issued_at || $issued_at + (int) $values['x-amz-expires'] <= time();
	}

	/**
	 * @param mixed $value
	 * @return array<string, mixed>
	 */
	private function unpack_envelope( mixed $value, string $stage ): array {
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

	/** @return DownloadDescriptor */
	private function validate_download_descriptor( #[\SensitiveParameter] mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$allowed_keys = array( 'url', 'allowed_origins', 'headers', 'authorize' );
		if ( array() !== array_diff( array_keys( $value ), $allowed_keys ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$raw_origins = $value['allowed_origins'] ?? null;
		if ( ! is_array( $raw_origins ) || ! array_is_list( $raw_origins ) || array() === $raw_origins || 8 < count( $raw_origins ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$origins = array();
		foreach ( $raw_origins as $origin ) {
			$canonical = is_string( $origin ) ? CanonicalUpdateUri::canonicalize_origin( $origin ) : null;
			if ( null === $canonical || ! hash_equals( $canonical, $origin ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$origins[] = $canonical;
		}
		$url        = $value['url'] ?? null;
		$url_reason = null;
		if ( ! is_string( $url ) || null === self::validated_https_url( $url, $origins, $url_reason, false ) ) {
			if ( 'signed_url_expired' === $url_reason ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'signed_url_expired' ) );
			}
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$headers     = array();
		$seen_lower  = array();
		$raw_headers = $value['headers'] ?? array();
		if ( ! is_array( $raw_headers ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		foreach ( $raw_headers as $name => $header_value ) {
			if (
				! is_string( $name )
				|| ! is_string( $header_value )
				|| '' === $name
				|| 64 < strlen( $name )
				|| 1024 < strlen( $header_value )
				|| 1 !== preg_match( '/\A[A-Za-z0-9-]+\z/D', $name )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $header_value )
			) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$lower = strtolower( $name );
			if ( isset( $seen_lower[ $lower ] ) || in_array( $lower, self::FORBIDDEN_STATIC_HDRS, true ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			if ( 'accept' === $lower && 1 !== preg_match( '/\A[A-Za-z0-9!#$%&\'*+.^_`|~\/,;=\s-]+\z/D', $header_value ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
			$seen_lower[ $lower ] = true;
			$headers[ $name ]     = $header_value;
		}
		$authorize = $value['authorize'] ?? null;
		if ( null !== $authorize && ! is_callable( $authorize ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		return array(
			'url'             => $url,
			'allowed_origins' => $origins,
			'headers'         => $headers,
			'authorize'       => null === $authorize ? null : Closure::fromCallable( $authorize ),
		);
	}

	/** @return ListedRelease|null */
	private function listed_release( mixed $release, string &$reason, bool $include_binding ): ?array {
		$reason = 'release_metadata_invalid';
		if (
			! is_array( $release )
			|| ! is_bool( $release['prerelease'] ?? null )
			|| ! is_string( $release['tag'] ?? null )
			|| ( array_key_exists( 'draft', $release ) && ! is_bool( $release['draft'] ) )
		) {
			return null;
		}
		if ( ! is_bool( $release['publication_immutable'] ?? null ) ) {
			$reason = 'release_immutable_invalid';
			return null;
		}
		if ( true === ( $release['draft'] ?? false ) ) {
			$reason = 'release_draft';
			return null;
		}
		$release_identity = $release['release_identity'] ?? null;
		if ( ! IdentityDescriptor::is_bounded_opaque_identity( $release_identity ) ) {
			return null;
		}
		$tag     = $release['tag'];
		$version = self::version_from_tag( $tag );
		if ( null !== $version && array_key_exists( 'version', $release ) && null !== $release['version'] ) {
			if ( ! is_string( $release['version'] ) || 0 !== ReleaseVersion::compare( $release['version'], $version ) ) {
				return null;
			}
		}
		$prerelease   = $release['prerelease'] || ( is_string( $version ) && ReleaseVersion::is_prerelease( $version ) );
		$published_at = self::normalize_utc_timestamp( $release['published_at'] ?? null );
		$reason       = match ( true ) {
			null === $version => 'tag_not_version',
			'stable' === $this->binding['release_channel'] && $prerelease => 'prerelease_not_allowed',
			null === $published_at => 'release_publication_invalid',
			! $this->valid_release_page( $release['details_url'] ?? null ) => 'release_page_invalid',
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
			if ( null === $sha256 || ( is_string( $sha256 ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $sha256 ) ) ) {
				$asset_binding = array(
					'artifact_identity' => $release['artifact_identity'],
					'artifact_sha256'   => $sha256,
				);
			}
		}

		return $asset_binding + array(
			'details_url'           => $release['details_url'],
			'expected_asset_names'  => array_slice( $asset_names, 0, 2 ),
			'prerelease'            => $prerelease,
			'publication_immutable' => $release['publication_immutable'],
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
		if ( null !== ( $facts['artifact_size'] ?? null ) && ( ! is_int( $facts['artifact_size'] ) || $facts['artifact_size'] > $this->binding['maximum_artifact_bytes'] ) ) {
			return false;
		}
		return true;
	}

	private function valid_release_page( mixed $url ): bool {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) || str_contains( $url, '\\' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$parts = parse_url( $url );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| ! is_string( $parts['host'] ?? null )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['port'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
			|| ! is_string( $parts['path'] ?? null )
			|| '' === $parts['path']
		) {
			return false;
		}
		$origin = CanonicalUpdateUri::canonicalize_origin( 'https://' . $parts['host'] );
		return null !== $origin && hash_equals( $this->binding['web_origin'], $origin );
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'runtime_unavailable', null, 'not_applicable', $exception );
		}
		if ( null !== $code ) {
			throw new ReleaseFailure( 'runtime_unavailable' );
		}
	}

	/**
	 * @param list<string>|null $allowed_origins
	 */
	private static function validated_https_url( ?string $url, ?array $allowed_origins, ?string &$reason = null, bool $require_wp_safe_url = true ): ?string {
		$reason = null;
		if (
			null === $url
			|| '' === $url
			|| strlen( $url ) > 4096
			|| 1 === preg_match( '/[\x00-\x1f\x7f]/', $url )
			|| str_contains( $url, '\\' )
		) {
			$reason = 'redirect_blocked';
			return null;
		}
		if ( $require_wp_safe_url && ( ! function_exists( 'wp_http_validate_url' ) || false === wp_http_validate_url( $url ) ) ) {
			$reason = 'redirect_blocked';
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$parts = parse_url( $url );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| ! is_string( $parts['host'] ?? null )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| isset( $parts['fragment'] )
		) {
			$reason = 'redirect_blocked';
			return null;
		}
		$origin = CanonicalUpdateUri::canonicalize_origin( 'https://' . $parts['host'] );
		if ( null === $origin ) {
			$reason = 'redirect_blocked';
			return null;
		}
		if ( null !== $allowed_origins && ! in_array( $origin, $allowed_origins, true ) ) {
			$reason = 'redirect_blocked';
			return null;
		}
		if ( self::signed_url_expired( (string) ( $parts['query'] ?? '' ) ) ) {
			$reason = 'signed_url_expired';
			return null;
		}
		return $url;
	}

	private static function url_origin( string $url ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$host = parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? CanonicalUpdateUri::canonicalize_origin( 'https://' . $host ) : null;
	}

	/**
	 * @internal Shared private temporary-file allocation with `0600` tightening and identity verification.
	 * @return array{0:string,1:array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}}
	 */
	public static function allocate_temp_file( string $filename ): array {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			throw new RuntimeException( 'WordPress temporary-file custody is unavailable.' );
		}
		$path = wp_tempnam( $filename );
		if ( ! is_string( $path ) || '' === $path ) {
			throw new RuntimeException( 'A private temporary file could not be created.' );
		}
		$created = FileCustody::identity( $path );
		if ( null === $created ) {
			$clean = FileCustody::absent( $path );
			throw new ReleaseFailure( 'operation_failed', null, $clean ? 'complete' : 'failed' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten temporary file permissions without rejecting Windows/ACL/setgid hosts.
			@chmod( $path, 0600 );
		} catch ( \Throwable ) {
			clearstatcache( true, $path );
		}
		$identity = FileCustody::identity( $path );
		if ( null === $identity ) {
			$clean = self::remove_temp_file( $path, $created );
			throw new ReleaseFailure( 'operation_failed', null, $clean ? 'complete' : 'failed' );
		}
		return array( $path, $identity );
	}

	/**
	 * @internal Shared identity-checked private temporary-file removal; never throws.
	 * @param array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int} $identity
	 */
	public static function remove_temp_file( string $path, array $identity ): bool {
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$current = FileCustody::identity( $path );
			if ( ! is_array( $current ) || $current['dev'] !== $identity['dev'] || $current['ino'] !== $identity['ino'] ) {
				return FileCustody::absent( $path );
			}
			if ( FileCustody::delete( $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validates host-reported assurance facts and enforces the digestless immutability/provenance cap.
	 *
	 * @return array<string, bool>
	 */
	private static function normalize_assurance_facts( mixed $raw_assurance, ?string $artifact_sha256, mixed $commit ): array {
		if ( ! is_array( $raw_assurance ) || ! self::exact_keys( $raw_assurance, self::ASSURANCE_FACT_KEYS ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		foreach ( self::ASSURANCE_FACT_KEYS as $key ) {
			if ( ! is_bool( $raw_assurance[ $key ] ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
		}
		$trusted_digest = null !== $artifact_sha256;
		if ( $raw_assurance['trusted_digest_source'] !== $trusted_digest ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( $raw_assurance['exact_commit_identity'] ) {
			if ( ! IdentityDescriptor::is_bounded_opaque_identity( $commit ) ) {
				throw new ReleaseFailure( 'package_incompatible' );
			}
		} elseif ( null !== $commit && ! IdentityDescriptor::is_bounded_opaque_identity( $commit ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		return array(
			'exact_artifact_identity'       => $raw_assurance['exact_artifact_identity'],
			'exact_commit_identity'         => $raw_assurance['exact_commit_identity'],
			'exact_reacquisition_supported' => $raw_assurance['exact_reacquisition_supported'],
			'exact_release_identity'        => $raw_assurance['exact_release_identity'],
			'provenance_verified'           => $trusted_digest ? $raw_assurance['provenance_verified'] : false,
			'publication_immutable'         => $trusted_digest ? $raw_assurance['publication_immutable'] : false,
			'repository_identity_stable'    => $raw_assurance['repository_identity_stable'],
			'trusted_digest_source'         => $trusted_digest,
		);
	}

	/**
	 * Clears any 3xx redirect response bytes written to the stream target before following Location.
	 *
	 * @internal Shared between built-in and custom release download custody.
	 */
	public static function reset_stream_target( string $filename ): void {
		$stat = RegularFileStat::read( $filename );
		if ( null === $stat ) {
			throw new RuntimeException( 'The stream target cannot be reset.' );
		}
		if ( 0 === $stat['size'] ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Truncate the verified local stream target in place before following a redirect.
		$handle = @fopen( $filename, 'r+b' );
		if ( ! is_resource( $handle ) ) {
			throw new RuntimeException( 'The stream target cannot be reset.' );
		}
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Confirm the opened descriptor matches the verified regular file before truncating in place.
			$open = @fstat( $handle );
			if (
				! is_array( $open )
				|| 0100000 !== ( (int) $open['mode'] & 0170000 )
				|| (int) $open['dev'] !== (int) $stat['dev']
				|| (int) $open['ino'] !== (int) $stat['ino']
				|| ! ftruncate( $handle, 0 )
			) {
				throw new RuntimeException( 'The stream target cannot be reset.' );
			}
			fflush( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native stream opened by this custody layer.
			fclose( $handle );
			clearstatcache( true, $filename );
		}
	}

	/** @param array<string,mixed> $response */
	private static function response_code( array $response ): int {
		if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'transport_other' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( is_string( $status ) && 1 === preg_match( '/\A[1-5]\d{2}\z/D', $status ) ) {
			$status = (int) $status;
		}
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		return $status;
	}

	/** @param array<string,mixed> $response */
	private static function response_header( array $response, string $name ): ?string {
		if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'transport_other' ) );
		}
		$value = wp_remote_retrieve_header( $response, $name );
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : null;
	}

	/** @internal Shared post-allocation ReleaseFailure normalizer preserving cleanup status. */
	public static function post_allocation_failure( \Throwable $exception, bool $clean ): ReleaseFailure {
		$cleanup = $clean ? 'complete' : 'failed';
		if ( $exception instanceof ReleaseFailure ) {
			return new ReleaseFailure( $exception->release_code, $exception->retry_after, $cleanup, $exception, null, null, $exception->rejections, $exception->fault );
		}
		if ( 1002 === $exception->getCode() ) {
			return new ReleaseFailure( 'runtime_unavailable', null, $cleanup, $exception );
		}
		return new ReleaseFailure( 'operation_failed', null, $cleanup, $exception );
	}

	private static function exact_utc_date( string $format, string $value ): ?int {
		$date   = \DateTimeImmutable::createFromFormat( $format, $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if (
			false === $date
			|| ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) )
			|| $date->format( substr( $format, 1 ) ) !== $value
		) {
			return null;
		}
		return $date->getTimestamp();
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
		if ( ! is_array( $value ) ) {
			return array(
				'etag'          => null,
				'last_modified' => null,
			);
		}
		$etag          = $value['etag'] ?? null;
		$last_modified = $value['last_modified'] ?? null;
		return array(
			'etag'          => is_string( $etag ) && self::valid_etag( $etag ) ? $etag : null,
			'last_modified' => is_string( $last_modified ) && self::valid_last_modified( $last_modified ) ? $last_modified : null,
		);
	}

	/** @return array{limited:bool,remaining:?int,reset_at:?int,retry_after:?int} */
	private static function normalize_rate_limit( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array(
				'limited'     => false,
				'remaining'   => null,
				'reset_at'    => null,
				'retry_after' => 0,
			);
		}
		$limited     = true === ( $value['limited'] ?? false );
		$remaining   = is_int( $value['remaining'] ?? null ) && $value['remaining'] >= 0 ? $value['remaining'] : null;
		$reset_at    = is_int( $value['reset_at'] ?? null ) && $value['reset_at'] >= 0 ? $value['reset_at'] : null;
		$retry_after = is_int( $value['retry_after'] ?? null ) && $value['retry_after'] >= 1 && $value['retry_after'] <= 86400
			? $value['retry_after']
			: ( $limited ? null : 0 );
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
	 * @internal Shared strict exact-key array validator.
	 * @param list<string> $keys
	 */
	public static function exact_keys( mixed $value, array $keys ): bool {
		if ( ! is_array( $value ) || count( $value ) !== count( $keys ) ) {
			return false;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @internal Shared deterministic key-ordering helper.
	 * @param array<string, mixed> $value
	 * @param list<string> $keys
	 * @return array<string, mixed>
	 */
	public static function ordered( array $value, array $keys ): array {
		$ordered = array();
		foreach ( $keys as $key ) {
			$ordered[ $key ] = $value[ $key ];
		}
		return $ordered;
	}
}
