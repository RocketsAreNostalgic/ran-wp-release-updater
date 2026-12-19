<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RuntimeException;

/**
 * Zero-privilege GitHub release source backed exclusively by ReleaseCustodyService and ReleaseCustodyAdapter.
 *
 * Translates GitHub Releases REST API payloads into standard custody envelopes while delegating
 * download streaming, redirect auth stripping, SHA-256 verification, and temp-file custody to Core.
 *
 * @internal
 */
final class GitHubReleaseSource {

	private const MAX_CANDIDATES           = 8;
	private const MAX_PAGES                = 2;
	private const PAGE_SIZE                = 20;
	private const RELEASE_LIST_BYTES_LIMIT = 524288;
	private const RELEASE_RESPONSE_LIMIT   = 262144;
	private const COMMIT_RESPONSE_LIMIT    = 16384;
	private const WEB_ORIGIN               = 'https://github.com';
	private const DOWNLOAD_ALLOWED_ORIGINS = array( 'https://api.github.com' );
	private const DOWNLOAD_REDIRECT_HOSTS  = array(
		'https://api.github.com',
		'https://github-releases.githubusercontent.com',
		'https://objects.githubusercontent.com',
		'https://release-assets.githubusercontent.com',
	);
	private const CONFIGURATION_KEYS       = array(
		'canonical_repository_locator',
		'canonical_update_uri',
		'maximum_artifact_bytes',
		'php_runtime_version',
		'release_channel',
		'stable_repository_identity',
		'target_type',
		'wordpress_runtime_version',
	);

	private GitHubApiClient $client;
	private GitHubCredentialResolver $credentials;
	/** @var null|callable():?string */
	private $liveness_guard;
	/** @var null|callable():bool */
	private $operation_guard;

	public function __construct(
		private string $locator,
		private string $stable_repository_identity,
		private string $canonical_update_uri,
		private string $release_channel,
		private int $maximum_artifact_bytes,
		?GitHubCredentialResolver $credentials = null,
		?callable $liveness_guard = null,
		?callable $operation_guard = null
	) {
		$this->credentials     = $credentials ?? new GitHubCredentialResolver();
		$this->liveness_guard  = $liveness_guard;
		$this->operation_guard = $operation_guard;
		$this->client          = new GitHubApiClient(
			function (): void {
				$this->assert_live();
			}
		);
	}

	/**
	 * @internal Builds a ReleaseCustodyService backed by this GitHub source for standalone or prospective use.
	 * @param array<string, mixed> $configuration
	 */
	public static function create_service(
		array $configuration,
		?GitHubCredentialResolver $credentials = null,
		?callable $liveness_guard = null,
		?callable $operation_guard = null
	): ReleaseCustodyService {
		if (
			! ReleaseCustodyService::exact_keys( $configuration, self::CONFIGURATION_KEYS )
			|| ! self::valid_locator( $configuration['canonical_repository_locator'] )
			|| ! is_int( $configuration['maximum_artifact_bytes'] )
			|| 0 >= $configuration['maximum_artifact_bytes']
			|| ! is_string( $configuration['stable_repository_identity'] )
			|| self::canonical_decimal( $configuration['stable_repository_identity'] ) !== $configuration['stable_repository_identity']
			|| ! self::valid_release_uri( $configuration['canonical_update_uri'], $configuration['canonical_repository_locator'] )
			|| ! in_array( $configuration['target_type'], array( 'plugin', 'theme' ), true )
			|| ! in_array( $configuration['release_channel'], array( 'stable', 'prerelease' ), true )
			|| ! is_string( $configuration['php_runtime_version'] )
			|| null === ReleaseVersion::normalize_php_version( $configuration['php_runtime_version'] )
			|| ! is_string( $configuration['wordpress_runtime_version'] )
			|| null === ReleaseVersion::normalize_header( $configuration['wordpress_runtime_version'] )
		) {
			throw new InvalidArgumentException( 'The GitHub release configuration is invalid.' );
		}

		$source = new self(
			$configuration['canonical_repository_locator'],
			$configuration['stable_repository_identity'],
			$configuration['canonical_update_uri'],
			$configuration['release_channel'],
			$configuration['maximum_artifact_bytes'],
			$credentials,
			$liveness_guard,
			$operation_guard
		);

		return new ReleaseCustodyService(
			array(
				'canonical_repository_locator' => $configuration['canonical_repository_locator'],
				'canonical_update_uri'         => $configuration['canonical_update_uri'],
				'maximum_artifact_bytes'       => $configuration['maximum_artifact_bytes'],
				'php_runtime_version'          => $configuration['php_runtime_version'],
				'provider_code'                => 'github',
				'release_channel'              => $configuration['release_channel'],
				'source_identity'              => 'builtin:github',
				'stable_repository_identity'   => $configuration['stable_repository_identity'],
				'target_type'                  => $configuration['target_type'],
				'web_origin'                   => self::WEB_ORIGIN,
				'wordpress_runtime_version'    => $configuration['wordpress_runtime_version'],
			),
			$source->list_releases( ... ),
			$source->resolve_release( ... ),
			$liveness_guard,
			$operation_guard
		);
	}

	/**
	 * @internal Builds a ReleaseCustodyAdapter backed by this GitHub source for installed targets.
	 * @param array<string, mixed> $target_binding
	 */
	public static function create_adapter(
		array $target_binding,
		?GitHubCredentialResolver $credentials = null,
		?callable $operation_guard = null,
		?callable $liveness_guard = null
	): ReleaseCustodyAdapter {
		$facts = NativePackageUpdater::normalize_target_binding( $target_binding );
		if (
			null === $facts
			|| 'github' !== $facts['provider_code']
			|| ! self::valid_locator( $facts['canonical_repository_locator'] )
			|| self::canonical_decimal( $facts['stable_repository_identity'] ) !== $facts['stable_repository_identity']
			|| ! self::valid_release_uri( $facts['canonical_update_uri'], $facts['canonical_repository_locator'] )
		) {
			throw new InvalidArgumentException( 'The GitHub binding is invalid.' );
		}

		$source = new self(
			$facts['canonical_repository_locator'],
			$facts['stable_repository_identity'],
			$facts['canonical_update_uri'],
			$facts['release_channel'],
			$facts['maximum_artifact_bytes'],
			$credentials,
			$liveness_guard,
			$operation_guard
		);

		return new ReleaseCustodyAdapter(
			$target_binding,
			self::WEB_ORIGIN,
			$source->list_releases( ... ),
			$source->resolve_release( ... ),
			$operation_guard,
			$liveness_guard
		);
	}

	/**
	 * @internal Sealed-catalog composition for a prospective GitHub release source.
	 * @param array<string, mixed> $declaration
	 */
	public static function from_release_declaration( array $declaration, SelectedRuntimeState $state ): ReleaseCustodyService {
		$keys    = array( 'provider_code', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard' );
		$has_uri = array_key_exists( 'canonical_update_uri', $declaration );
		if ( $has_uri ) {
			$keys[] = 'canonical_update_uri';
		}
		if ( ! ReleaseCustodyService::exact_keys( $declaration, $keys ) || 'github' !== $declaration['provider_code'] ) {
			throw new InvalidArgumentException( 'The release declaration is invalid.' );
		}
		$derived_uri = CanonicalUpdateUri::canonicalize( 'https://github.com/' . $declaration['repository_locator'] );
		if ( $has_uri && ( ! is_string( $declaration['canonical_update_uri'] ) || null === $derived_uri || ! hash_equals( $derived_uri, (string) CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] ) ) ) ) {
			throw new InvalidArgumentException( 'The release declaration canonical Update URI is invalid.' );
		}
		$raw_wordpress = $GLOBALS['wp_version'] ?? null;
		$wordpress     = is_string( $raw_wordpress ) ? RuntimeVersion::wordpress( $raw_wordpress ) : null;
		$php           = RuntimeVersion::php( PHP_VERSION );
		if ( ! is_string( $wordpress ) || ! is_string( $php ) ) {
			throw new RuntimeException( 'The release runtime is unavailable.' );
		}
		return self::create_service(
			array(
				'canonical_repository_locator' => $declaration['repository_locator'],
				'canonical_update_uri'         => $derived_uri,
				'maximum_artifact_bytes'       => $declaration['maximum_artifact_bytes'],
				'php_runtime_version'          => $php,
				'release_channel'              => $declaration['channel'],
				'stable_repository_identity'   => $declaration['repository_identity'],
				'target_type'                  => $declaration['target_type'],
				'wordpress_runtime_version'    => $wordpress,
			),
			new GitHubCredentialResolver( $declaration['credential_resolver'] ),
			static fn (): ?string => $state->release_readiness_code(),
			$declaration['operation_guard']
		);
	}

	/**
	 * @internal Selected-runtime GitHub declaration composition preserving builtin:github and native_discovery_reuse.
	 * @param array<string,mixed>                                                            $declaration
	 * @param array<string,mixed>                                                            $resolved
	 * @param Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_from_declaration(
		array $declaration,
		array $resolved,
		Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state
	): array {
		$locator       = $declaration['repository_locator'];
		$repository_id = $declaration['repository_identity'];
		if ( ! self::valid_locator( $locator ) ) {
			return array(
				'native' => null,
				'code'   => 'repository_locator_invalid',
			);
		}
		if ( ! is_string( $repository_id ) || self::canonical_decimal( $repository_id ) !== $repository_id ) {
			return array(
				'native' => null,
				'code'   => 'repository_identity_invalid',
			);
		}
		try {
			$uri = CanonicalUpdateUri::canonicalize( 'https://github.com/' . $locator );
		} catch ( \Throwable ) {
			return array(
				'native' => null,
				'code'   => 'repository_locator_invalid',
			);
		}
		if ( ! is_string( $uri ) ) {
			return array(
				'native' => null,
				'code'   => 'repository_locator_invalid',
			);
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			$declared = is_string( $declaration['canonical_update_uri'] )
				? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] )
				: null;
			if ( null === $declared || ! hash_equals( $uri, $declared ) ) {
				return array(
					'native' => null,
					'code'   => 'declaration_invalid',
				);
			}
		}
		$state  = $selected_runtime_state instanceof SelectedRuntimeState ? $selected_runtime_state : null;
		$source = new self(
			$locator,
			$repository_id,
			$uri,
			$declaration['channel'],
			$declaration['maximum_artifact_bytes'],
			new GitHubCredentialResolver( $declaration['credential_resolver'] ),
			null === $state ? null : static fn (): ?string => $state->liveness_code(),
			$declaration['operation_guard']
		);
		return ReleaseCustodyAdapter::compose_target(
			$declaration,
			$resolved,
			$header_loader,
			$identity,
			$network_id,
			$selected_runtime_state,
			$uri,
			self::WEB_ORIGIN,
			'github',
			'builtin:github',
			$source->list_releases( ... ),
			$source->resolve_release( ... ),
			null === $declaration['credential_resolver']
		);
	}

	/**
	 * @param array<string, mixed>                                                                    $configuration
	 * @param array<string, mixed>                                                                    $target_binding
	 * @param array<string, mixed>                                                                    $archive_policy
	 * @param (callable():array{code:string,headers?:array<string,string>,raw_update_uri?:string})|null $header_loader
	 */
	public static function register_from_configuration(
		array $configuration,
		array $target_binding,
		?GitHubCredentialResolver $credentials,
		object $wpdb,
		array $archive_policy,
		?PackageIdentityValidator $validator = null,
		?SelectedRuntimeState $selected_runtime_state = null,
		bool $native_discovery_reuse = false,
		?callable $operation_guard = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null,
		?callable $descriptor_admission = null,
		?callable $header_loader = null
	): ?NativePackageUpdater {
		try {
			$adapter = self::create_adapter(
				$target_binding,
				$credentials,
				$operation_guard,
				null === $selected_runtime_state ? null : static fn (): ?string => $selected_runtime_state->liveness_code()
			);
		} catch ( InvalidArgumentException ) {
			return null;
		}
		$updater = NativePackageUpdater::from_configuration(
			$configuration,
			$target_binding,
			$adapter,
			$wpdb,
			archive_policy: $archive_policy,
			validator: $validator,
			selected_runtime_state: $selected_runtime_state,
			native_discovery_reuse: $native_discovery_reuse,
			operation_guard: $operation_guard,
			native_mutation_begin: $native_mutation_begin,
			native_mutation_complete: $native_mutation_complete,
			descriptor_admission: $descriptor_admission,
			header_loader: $header_loader
		);
		if ( $updater instanceof NativePackageUpdater ) {
			$updater->register();
		}
		return $updater;
	}

	/**
	 * @internal Resolves the canonical Update URI for a built-in GitHub declaration, or null when invalid.
	 * @param array<string, mixed> $declaration
	 */
	public static function effective_declaration_uri( array $declaration ): ?string {
		$locator = is_string( $declaration['repository_locator'] ?? null ) ? $declaration['repository_locator'] : '';
		$derived = '' !== $locator && self::valid_locator( $locator )
			? CanonicalUpdateUri::canonicalize( 'https://github.com/' . $locator )
			: null;
		if ( null === $derived ) {
			return null;
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			$declared = is_string( $declaration['canonical_update_uri'] )
				? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] )
				: null;
			if ( null === $declared || ! hash_equals( $derived, $declared ) ) {
				return null;
			}
		}
		return $derived;
	}

	/**
	 * @internal Returns the first invalid GitHub release declaration field, or null when valid.
	 * @param array<string, mixed> $declaration
	 */
	public static function invalid_release_field( array $declaration ): ?string {
		$identity = $declaration['repository_identity'] ?? null;
		if ( ! is_string( $identity ) || self::canonical_decimal( $identity ) !== $identity ) {
			return 'repository_identity';
		}
		$locator = $declaration['repository_locator'] ?? null;
		$derived = is_string( $locator ) ? CanonicalUpdateUri::canonicalize( 'https://github.com/' . $locator ) : null;
		if ( ! is_string( $locator ) || ! self::valid_locator( $locator ) || null === $derived ) {
			return 'repository_locator';
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			$declared = is_string( $declaration['canonical_update_uri'] ) ? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] ) : null;
			if ( null === $declared || ! hash_equals( $derived, $declared ) ) {
				return 'canonical_update_uri';
			}
		}
		return null;
	}

	/**
	 * @param array{etag:?string,last_modified:?string} $conditional
	 * @return array<string, mixed>
	 */
	public function list_releases( array $conditional, bool $asset_binding = false ): array {
		try {
			$token            = $this->resolve_credentials();
			$candidates       = array();
			$seen             = array();
			$response_bytes   = 0;
			$search_exhausted = false;
			$diagnostics      = array(
				'scanned_count' => 0,
				'dropped_count' => 0,
				'drops'         => array(),
				'truncated'     => false,
			);
			$next_conditional = array(
				'etag'          => null,
				'last_modified' => null,
			);
			$rate_limit       = array(
				'limited'     => false,
				'remaining'   => null,
				'reset_at'    => null,
				'retry_after' => 0,
			);

			for ( $page = 1; $page <= self::MAX_PAGES; ++$page ) {
				$headers         = 1 === $page ? self::conditional_headers( $conditional ) : array();
				$remaining_bytes = self::RELEASE_LIST_BYTES_LIMIT - $response_bytes;
				$response        = $this->client->request(
					$this->repository_api_url() . '/releases?per_page=' . self::PAGE_SIZE . '&page=' . $page,
					$token,
					$headers,
					min( self::RELEASE_RESPONSE_LIMIT, $remaining_bytes )
				);

				$status = GitHubApiClient::response_code( $response );
				if ( 1 === $page ) {
					$next_conditional = self::response_conditional( $response );
				}
				$rate_limit = ReleaseDownloadTransport::classify_rate_limit( $response );
				if ( 1 === $page && 304 === $status ) {
					return array(
						'ok'               => true,
						'candidates'       => array(),
						'conditional'      => $next_conditional,
						'not_modified'     => true,
						'rate_limit'       => $rate_limit,
						'search_exhausted' => false,
					);
				}
				if ( $rate_limit['limited'] ) {
					return self::failure_envelope( ReleaseDownloadTransport::rate_limit_failure( $status, $rate_limit, null !== $token ) );
				}
				ReleaseDownloadTransport::require_http_success( $status, true, null !== $token );

				$body            = GitHubApiClient::response_body( $response, self::RELEASE_RESPONSE_LIMIT );
				$response_bytes += strlen( $body );
				if ( $response_bytes > self::RELEASE_LIST_BYTES_LIMIT ) {
					throw new RuntimeException( 'The GitHub release listing is too large.' );
				}

				$decoded = self::decode_list( $body );
				foreach ( $decoded as $release ) {
					++$diagnostics['scanned_count'];
					$reason    = '';
					$candidate = $this->project_listed_release( $release, $reason, $asset_binding );
					if ( null === $candidate ) {
						++$diagnostics['dropped_count'];
						if ( count( $diagnostics['drops'] ) < self::MAX_CANDIDATES ) {
							$diagnostics['drops'][] = ReleaseRejection::sample(
								self::provider_identity( $release['id'] ?? null ),
								$release['tag_name'] ?? null,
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

				$page_full = self::PAGE_SIZE === count( $decoded );
				if ( count( $candidates ) >= self::MAX_CANDIDATES || ! $page_full ) {
					$search_exhausted = count( $candidates ) > self::MAX_CANDIDATES || $page_full;
					break;
				}
				if ( self::MAX_PAGES === $page ) {
					$search_exhausted = true;
				}
			}

			return array(
				'ok'               => true,
				'candidates'       => $candidates,
				'conditional'      => $next_conditional,
				'diagnostics'      => $diagnostics,
				'not_modified'     => false,
				'rate_limit'       => $rate_limit,
				'search_exhausted' => $search_exhausted,
			);
		} catch ( \Throwable $exception ) {
			return self::exception_envelope( $exception );
		}
	}

	/**
	 * @param array<string, mixed>|null $locked_descriptor_facts
	 * @return array<string, mixed>
	 */
	public function resolve_release(
		string $release_identity,
		?string $expected_tag = null,
		?array $locked_descriptor_facts = null
	): array {
		$expected_release = self::canonical_decimal( $release_identity );
		if ( null === $expected_release ) {
			return array(
				'ok'   => false,
				'code' => 'invalid_release',
			);
		}
		if ( null !== $expected_tag && null === ReleaseCustodyService::version_from_tag( $expected_tag ) ) {
			return array(
				'ok'   => false,
				'code' => 'invalid_release',
			);
		}
		$locked_artifact_identity = null;
		if ( null !== $locked_descriptor_facts ) {
			$locked_release   = $locked_descriptor_facts['release_identity'] ?? null;
			$locked_tag       = $locked_descriptor_facts['tag'] ?? null;
			$locked_asset     = $locked_descriptor_facts['artifact_identity'] ?? null;
			$locked_size      = $locked_descriptor_facts['artifact_size'] ?? null;
			$locked_sha256    = $locked_descriptor_facts['artifact_sha256'] ?? null;
			$locked_commit    = $locked_descriptor_facts['commit_identity'] ?? null;
			$locked_assurance = $locked_descriptor_facts['assurance_facts'] ?? null;
			$locked_decimal   = is_string( $locked_asset ) ? self::canonical_decimal( $locked_asset ) : null;
			if (
				! is_string( $locked_release )
				|| ! hash_equals( $expected_release, $locked_release )
				|| ! is_string( $locked_tag )
				|| null === ReleaseCustodyService::version_from_tag( $locked_tag )
				|| ( null !== $expected_tag && ! hash_equals( $expected_tag, $locked_tag ) )
				|| null === $locked_decimal
				|| ! hash_equals( $locked_decimal, $locked_asset )
				|| ! is_int( $locked_size )
				|| 1 > $locked_size
				|| $locked_size > $this->maximum_artifact_bytes
				|| ! is_string( $locked_sha256 )
				|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $locked_sha256 )
				|| ! is_string( $locked_commit )
				|| 1 !== preg_match( '/\A[a-f0-9]{40}\z/D', $locked_commit )
				|| ! is_array( $locked_assurance )
				|| true !== ( $locked_assurance['trusted_digest_source'] ?? false )
				|| true !== ( $locked_assurance['exact_commit_identity'] ?? false )
			) {
				return array(
					'ok'   => false,
					'code' => 'invalid_release',
				);
			}
			$locked_artifact_identity = $locked_decimal;
		}

		try {
			$token = $this->resolve_credentials();
			return null !== $locked_descriptor_facts && null !== $locked_artifact_identity
				? $this->resolve_locked_facts( $expected_release, $locked_artifact_identity, $locked_descriptor_facts, $token )
				: $this->resolve_remote_facts( $expected_release, $expected_tag, $token );
		} catch ( \Throwable $exception ) {
			return self::exception_envelope( $exception );
		}
	}

	/**
	 * Fast 2-call acquisition path when IdentityDescriptor already locks artifact_sha256 and artifact_identity.
	 *
	 * @param array<string, mixed> $locked
	 * @return array<string, mixed>
	 */
	private function resolve_locked_facts(
		string $expected_release,
		string $artifact_identity,
		array $locked,
		#[\SensitiveParameter] ?string $token
	): array {
		$repository_identity = $this->repository_identity( $token );
		$raw_assurance       = is_array( $locked['assurance_facts'] ?? null ) ? $locked['assurance_facts'] : array();
		return array(
			'ok'                  => true,
			'repository_identity' => $repository_identity,
			'release_identity'    => $expected_release,
			'tag'                 => $locked['tag'],
			'draft'               => false,
			'prerelease'          => $locked['prerelease'],
			'details_url'         => $this->canonical_update_uri . '/releases/tag/' . rawurlencode( (string) $locked['tag'] ),
			'artifact_filename'   => $locked['artifact_filename'],
			'artifact_identity'   => $artifact_identity,
			'artifact_size'       => $locked['artifact_size'],
			'artifact_sha256'     => $locked['artifact_sha256'],
			'commit_identity'     => $locked['commit_identity'],
			'assurance_facts'     => array(
				'provenance_verified'   => true === ( $raw_assurance['provenance_verified'] ?? false ),
				'publication_immutable' => true === ( $raw_assurance['publication_immutable'] ?? false ),
			),
			'download'            => $this->download_descriptor( $artifact_identity, $token ),
		);
	}

	/** @return array<string, mixed> */
	private function resolve_remote_facts(
		string $expected_release,
		?string $expected_tag,
		#[\SensitiveParameter] ?string $token
	): array {
		$repository_identity = $this->repository_identity( $token );
		$release             = $this->json_success(
			$this->client->request(
				$this->repository_api_url() . '/releases/' . $expected_release,
				$token,
				array(),
				self::RELEASE_RESPONSE_LIMIT
			),
			self::RELEASE_RESPONSE_LIMIT,
			'release',
			null !== $token
		);
		$release_identity    = self::provider_identity( $release['id'] ?? null );
		if (
			null === $release_identity
			|| ! hash_equals( $expected_release, $release_identity )
			|| ! is_bool( $release['draft'] ?? null )
			|| ! is_bool( $release['prerelease'] ?? null )
			|| ! is_bool( $release['immutable'] ?? null )
			|| ! is_string( $release['tag_name'] ?? null )
		) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		if ( $release['draft'] ) {
			throw ReleaseFailure::rejected( 'release_draft' );
		}

		$tag     = $release['tag_name'];
		$version = ReleaseCustodyService::version_from_tag( $tag );
		if ( null === $version ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'tag_not_version', $tag );
		}
		if ( null !== $expected_tag && ! hash_equals( $expected_tag, $tag ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'tag_mismatch', 'found ' . $tag . ', expected ' . $expected_tag );
		}
		if ( 'stable' === $this->release_channel && ( $release['prerelease'] || ReleaseVersion::is_prerelease( $version ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( 'prerelease_not_allowed', $tag );
		}
		if ( ! self::valid_release_page( $release['html_url'] ?? null, $this->locator ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}

		$asset    = $this->zip_asset( $release['assets'] ?? null );
		$response = $this->client->request(
			$this->repository_api_url() . '/commits/' . rawurlencode( $tag ),
			$token,
			array( 'Accept' => 'application/vnd.github.sha' ),
			self::COMMIT_RESPONSE_LIMIT
		);
		$this->require_release_success( $response, null !== $token );
		$commit_identity = strtolower( GitHubApiClient::response_body( $response, self::COMMIT_RESPONSE_LIMIT ) );
		if ( 1 !== preg_match( '/\A[a-f0-9]{40}\z/D', $commit_identity ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}

		$immutable = $release['immutable'];
		return array(
			'ok'                  => true,
			'repository_identity' => $repository_identity,
			'release_identity'    => $release_identity,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => $release['prerelease'],
			'details_url'         => $release['html_url'],
			'artifact_filename'   => $asset['name'],
			'artifact_identity'   => $asset['identity'],
			'artifact_size'       => $asset['size'],
			'artifact_sha256'     => $asset['sha256'],
			'commit_identity'     => $commit_identity,
			'assurance_facts'     => array(
				'provenance_verified'   => $immutable,
				'publication_immutable' => $immutable,
			),
			'download'            => $this->download_descriptor( $asset['identity'], $token ),
		);
	}

	/** @return array<string, mixed> */
	private function download_descriptor( string $artifact_identity, #[\SensitiveParameter] ?string $token ): array {
		return array(
			'url'              => $this->repository_api_url() . '/releases/assets/' . $artifact_identity,
			'allowed_origins'  => self::DOWNLOAD_ALLOWED_ORIGINS,
			'redirect_origins' => self::DOWNLOAD_REDIRECT_HOSTS,
			'max_redirects'    => 1,
			'headers'          => array(
				'Accept'               => 'application/octet-stream',
				'X-GitHub-Api-Version' => '2022-11-28',
			),
			'authorize'        => null === $token
				? null
				: static function ( #[\SensitiveParameter] string $url ) use ( $token ): array {
					unset( $url );
					return array( 'Authorization' => 'Bearer ' . $token );
				},
		);
	}

	/** @return array<string, mixed>|null */
	private function project_listed_release( mixed $release, string &$reason, bool $include_binding ): ?array {
		$reason = 'release_metadata_invalid';
		if (
			! is_array( $release )
			|| ! is_bool( $release['draft'] ?? null )
			|| ! is_bool( $release['prerelease'] ?? null )
			|| ! is_string( $release['tag_name'] ?? null )
		) {
			return null;
		}
		if ( ! is_bool( $release['immutable'] ?? null ) ) {
			$reason = 'release_immutable_invalid';
			return null;
		}
		if ( $release['draft'] ) {
			$reason = 'release_draft';
			return null;
		}
		$release_identity = self::provider_identity( $release['id'] ?? null );
		if ( null === $release_identity || ! is_string( $release['published_at'] ?? null ) ) {
			return null;
		}
		$version      = ReleaseCustodyService::version_from_tag( $release['tag_name'] );
		$prerelease   = $release['prerelease'] || ( is_string( $version ) && ReleaseVersion::is_prerelease( $version ) );
		$published_at = ReleaseCustodyService::normalize_utc_timestamp( $release['published_at'] );
		$reason       = match ( true ) {
			null === $version => 'tag_not_version',
			'stable' === $this->release_channel && $prerelease => 'prerelease_not_allowed',
			null === $published_at => 'release_publication_invalid',
			! self::valid_release_page( $release['html_url'] ?? null, $this->locator ) => 'release_page_invalid',
			default => '',
		};
		if ( '' !== $reason ) {
			return null;
		}

		$asset_names = array();
		if ( is_array( $release['assets'] ?? null ) ) {
			foreach ( $release['assets'] as $asset ) {
				$name = is_array( $asset ) && is_string( $asset['name'] ?? null ) ? $asset['name'] : '';
				if ( ReleaseCustodyService::valid_zip_name( $name ) ) {
					$asset_names[] = $name;
				}
			}
		}

		$asset_binding = array();
		if ( $include_binding && 1 === count( $asset_names ) ) {
			try {
				$asset         = $this->zip_asset( $release['assets'] ?? null );
				$asset_binding = array(
					'artifact_identity' => $asset['identity'],
					'artifact_sha256'   => $asset['sha256'],
				);
			} catch ( ReleaseFailure ) {
				$asset_binding = array();
			}
		}

		return $asset_binding + array(
			'details_url'           => $release['html_url'],
			'expected_asset_names'  => array_slice( $asset_names, 0, 2 ),
			'prerelease'            => $prerelease,
			'publication_immutable' => $release['immutable'],
			'published_at'          => $published_at,
			'release_identity'      => $release_identity,
			'tag'                   => $release['tag_name'],
			'version'               => $version,
		);
	}

	private function repository_identity( #[\SensitiveParameter] ?string $token ): string {
		$repository = $this->json_success(
			$this->client->request(
				$this->repository_api_url(),
				$token,
				array(),
				self::RELEASE_RESPONSE_LIMIT
			),
			self::RELEASE_RESPONSE_LIMIT,
			'repository',
			null !== $token
		);
		$actual     = self::provider_identity( $repository['id'] ?? null );
		if ( null === $actual ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		if ( ! hash_equals( $this->stable_repository_identity, $actual ) ) {
			throw new ReleaseFailure( 'repository_identity_changed', fault: array( 'reason' => 'repository_identity_changed' ) );
		}
		return $actual;
	}

	private function resolve_credentials(): ?string {
		$this->assert_live();
		$credential = $this->credentials->resolve();
		$this->assert_live();
		return $credential;
	}

	private function assert_live(): void {
		ReleaseCustodyService::assert_guards_live( $this->operation_guard, $this->liveness_guard );
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array<string, mixed>
	 */
	private function json_success(
		array $response,
		int $limit,
		string $context,
		?bool $credential_present = null
	): array {
		$status     = GitHubApiClient::response_code( $response );
		$rate_limit = ReleaseDownloadTransport::classify_rate_limit( $response );
		if ( $rate_limit['limited'] ) {
			$failure = ReleaseDownloadTransport::rate_limit_failure( $status, $rate_limit, $credential_present );
			throw $failure;
		}
		ReleaseDownloadTransport::require_http_success( $status, 'repository' === $context, $credential_present );
		try {
			return self::decode_object( GitHubApiClient::response_body( $response, $limit ) );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception, fault: array( 'reason' => 'response_invalid' ) );
		}
	}

	/** @param array<string, mixed> $response */
	private function require_release_success( array $response, ?bool $credential_present = null ): void {
		$status     = GitHubApiClient::response_code( $response );
		$rate_limit = ReleaseDownloadTransport::classify_rate_limit( $response );
		if ( $rate_limit['limited'] ) {
			$failure = ReleaseDownloadTransport::rate_limit_failure( $status, $rate_limit, $credential_present );
			throw $failure;
		}
		ReleaseDownloadTransport::require_http_success( $status, false, $credential_present );
	}

	private function repository_api_url(): string {
		list( $owner, $repository ) = explode( '/', $this->locator, 2 );
		return $this->client->api( '/repos/' . rawurlencode( $owner ) . '/' . rawurlencode( $repository ) );
	}

	/** @return array{identity:string,name:string,sha256:string,size:int} */
	private function zip_asset( mixed $assets ): array {
		if ( ! is_array( $assets ) || ! array_is_list( $assets ) ) {
			throw ReleaseFailure::rejected( 'no_package_zip' );
		}
		$matches = array_values(
			array_filter(
				$assets,
				static fn ( mixed $asset ): bool => is_array( $asset )
					&& is_string( $asset['name'] ?? null )
					&& ReleaseCustodyService::valid_zip_name( $asset['name'] )
			)
		);
		if ( 1 !== count( $matches ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected( array() === $matches ? 'no_package_zip' : 'multiple_package_zips', (string) count( $matches ) . ' ZIP assets' );
		}

		$asset      = $matches[0];
		$identity   = self::provider_identity( $asset['id'] ?? null );
		$size       = is_int( $asset['size'] ?? null ) && $asset['size'] > 0 ? $asset['size'] : null;
		$digest     = is_string( $asset['digest'] ?? null ) ? strtolower( $asset['digest'] ) : '';
		$sha256     = 1 === preg_match( '/\Asha256:([a-f0-9]{64})\z/D', $digest, $digest_match ) ? $digest_match[1] : null;
		$rejections = array();
		if ( null === $identity || null === $size ) {
			$rejections[] = array(
				'reason' => 'asset_metadata_invalid',
				'detail' => null,
			);
		}
		if ( null !== $size && $size > $this->maximum_artifact_bytes ) {
			$rejections[] = array(
				'reason' => 'asset_too_large',
				'detail' => $size . ' bytes, limit ' . $this->maximum_artifact_bytes,
			);
		}
		if ( 'uploaded' !== ( $asset['state'] ?? null ) ) {
			$rejections[] = array(
				'reason' => 'asset_not_uploaded',
				'detail' => is_string( $asset['state'] ?? null ) ? 'state ' . $asset['state'] : null,
			);
		}
		if ( null === $sha256 ) {
			$rejections[] = array(
				'reason' => 'digest_missing',
				'detail' => null,
			);
		}
		if ( array() !== $rejections || null === $identity || null === $size || null === $sha256 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw ReleaseFailure::rejected_all( $rejections );
		}

		return array(
			'identity' => $identity,
			'name'     => $asset['name'],
			'sha256'   => $sha256,
			'size'     => $size,
		);
	}

	/** @return array<string, mixed> */
	private static function failure_envelope( ReleaseFailure $failure ): array {
		return array(
			'ok'          => false,
			'code'        => $failure->release_code,
			'retry_after' => $failure->retry_after,
			'rejections'  => $failure->rejections,
			'fault'       => $failure->fault,
		);
	}

	/** @return array<string, mixed> */
	private static function exception_envelope( \Throwable $exception ): array {
		if ( $exception instanceof ReleaseFailure ) {
			return self::failure_envelope( $exception );
		}
		if ( $exception instanceof GitHubReleaseReadUnavailable && 1001 === $exception->getCode() ) {
			return array(
				'ok'    => false,
				'code'  => 'credential_unavailable',
				'fault' => array( 'reason' => $exception->fault_reason ?? 'credential_resolver_failed' ),
			);
		}
		if ( $exception instanceof GitHubReleaseReadUnavailable && null !== $exception->fault_reason ) {
			return array(
				'ok'    => false,
				'code'  => 'operation_failed',
				'fault' => array( 'reason' => $exception->fault_reason ),
			);
		}
		return array(
			'ok'   => false,
			'code' => 'operation_failed',
		);
	}

	/** @return list<array<string, mixed>> */
	private static function decode_list( string $body ): array {
		$trimmed = ltrim( $body );
		if ( '' === $trimmed || '[' !== $trimmed[0] ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response is invalid.', 0, null, 'response_invalid' );
		}
		try {
			$decoded = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new GitHubReleaseReadUnavailable( 'The GitHub response is invalid.', 0, $exception, 'response_invalid' );
		}
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			throw new GitHubReleaseReadUnavailable( 'The GitHub response is invalid.', 0, null, 'response_invalid' );
		}
		foreach ( $decoded as $item ) {
			if ( ! is_array( $item ) || array_is_list( $item ) ) {
				throw new GitHubReleaseReadUnavailable( 'The GitHub response is invalid.', 0, null, 'response_invalid' );
			}
		}
		return $decoded;
	}

	/** @return array<string, mixed> */
	private static function decode_object( string $body ): array {
		$trimmed = ltrim( $body );
		if ( '' === $trimmed || '{' !== $trimmed[0] ) {
			throw new RuntimeException( 'The GitHub response is invalid.' );
		}
		try {
			$decoded = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This exception carries internal failure data rather than an HTML response; escaping would alter the failure contract.
			throw new RuntimeException( 'The GitHub response is invalid.', 0, $exception );
		}
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'The GitHub response is invalid.' );
		}
		return $decoded;
	}

	/**
	 * @param array{etag:?string,last_modified:?string} $conditional
	 * @return array<string, string>
	 */
	private static function conditional_headers( array $conditional ): array {
		$headers = array();
		if ( null !== $conditional['etag'] ) {
			$headers['If-None-Match'] = $conditional['etag'];
		}
		if ( null !== $conditional['last_modified'] ) {
			$headers['If-Modified-Since'] = $conditional['last_modified'];
		}
		return $headers;
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array{etag:?string,last_modified:?string}
	 */
	private static function response_conditional( array $response ): array {
		$etag          = GitHubApiClient::response_header( $response, 'etag' );
		$last_modified = GitHubApiClient::response_header( $response, 'last-modified' );
		return array(
			'etag'          => is_string( $etag ) && ReleaseCustodyService::valid_etag( $etag ) ? $etag : null,
			'last_modified' => is_string( $last_modified ) && ReleaseCustodyService::valid_last_modified( $last_modified ) ? $last_modified : null,
		);
	}

	private static function valid_locator( mixed $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/(?!\.{1,2}\z)[A-Za-z0-9_.-]{1,100}\z/D', $value );
	}

	private static function canonical_decimal( mixed $value ): ?string {
		if ( is_int( $value ) && $value > 0 ) {
			return (string) $value;
		}
		return is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $value ) ? $value : null;
	}

	private static function provider_identity( mixed $value ): ?string {
		return is_int( $value ) && $value > 0 ? (string) $value : null;
	}

	private static function valid_release_uri( mixed $uri, string $locator ): bool {
		return is_string( $uri ) && hash_equals( 'https://github.com/' . $locator, $uri );
	}

	private static function valid_release_page( mixed $url, string $locator ): bool {
		if ( ! is_string( $url ) || strlen( $url ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native URL parsing preserves provider and bootstrap validation semantics independently of WordPress helpers.
		$parts = parse_url( $url );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| 'github.com' !== strtolower( (string) ( $parts['host'] ?? '' ) )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['port'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
			|| ! is_string( $parts['path'] ?? null )
		) {
			return false;
		}
		$path       = explode( '/', ltrim( $parts['path'], '/' ), 4 );
		$repository = explode( '/', $locator, 2 );
		return 4 === count( $path )
			&& 0 === strcasecmp( rawurldecode( $path[0] ), $repository[0] )
			&& 0 === strcasecmp( rawurldecode( $path[1] ), $repository[1] )
			&& 'releases' === $path[2]
			&& '' !== $path[3];
	}
}
