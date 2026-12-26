<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyAdapter;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RuntimeException;

/**
 * Zero-privilege GitHub release source backed by ReleaseCustodyService and ReleaseCustodyAdapter.
 *
 * @internal
 */
final class GitHubReleaseSource {

	private const MAX_CANDIDATES           = 8;
	private const MAX_PAGES                = 2;
	private const PAGE_SIZE                = 20;
	private const PAGE_SIZES               = array( 20, 10, 5, 2, 1 );
	private const MAX_LIST_REQUESTS        = 20;
	private const RELEASE_LIST_BYTES_LIMIT = 2097152;
	private const RELEASE_RESPONSE_LIMIT   = 1048576;
	private const COMMIT_RESPONSE_LIMIT    = 16384;
	private const API_ORIGIN               = 'https://api.github.com';
	public const WEB_ORIGIN                = 'https://github.com';
	private const DOWNLOAD_ALLOWED_ORIGINS = array( self::API_ORIGIN );
	private const DOWNLOAD_REDIRECT_HOSTS  = array(
		self::API_ORIGIN,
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

	/** @var null|callable():mixed */
	private $credentials;
	/** @var null|callable():?string */
	private $liveness_guard;
	/** @var null|callable():bool */
	private $operation_guard;
	/** @var array<string, array<string, mixed>> Request-local release payloads cached during passive discovery listing. */
	private array $listed_releases = array();

	/** @param null|callable():mixed $credentials */
	public function __construct(
		private string $locator,
		private string $stable_repository_identity,
		private string $canonical_update_uri,
		private string $release_channel,
		private int $maximum_artifact_bytes,
		#[\SensitiveParameter] ?callable $credentials = null,
		?callable $liveness_guard = null,
		?callable $operation_guard = null,
		private bool $defer_discovery_details = false,
		private string $discovery_commit_policy = 'none'
	) {
		$this->credentials     = $credentials;
		$this->liveness_guard  = $liveness_guard;
		$this->operation_guard = $operation_guard;
	}

	/**
	 * @internal Builds a ReleaseCustodyService backed by this GitHub source for standalone or prospective use.
	 * @param array<string, mixed>  $configuration
	 * @param null|callable():mixed $credentials
	 */
	public static function create_service(
		array $configuration,
		#[\SensitiveParameter] ?callable $credentials = null,
		?callable $liveness_guard = null,
		?callable $operation_guard = null
	): ReleaseCustodyService {
		if ( ! IdentityDescriptor::exact_keys( $configuration, self::CONFIGURATION_KEYS )
			|| ! self::valid_locator( $configuration['canonical_repository_locator'] )
			|| ! is_string( $configuration['stable_repository_identity'] )
			|| self::canonical_decimal( $configuration['stable_repository_identity'] ) !== $configuration['stable_repository_identity']
			|| ! is_string( $configuration['canonical_update_uri'] )
			|| ! hash_equals( self::WEB_ORIGIN . '/' . $configuration['canonical_repository_locator'], $configuration['canonical_update_uri'] )
			|| ! is_int( $configuration['maximum_artifact_bytes'] ) || 0 >= $configuration['maximum_artifact_bytes']
			|| ! is_string( $configuration['release_channel'] ) ) {
			throw new InvalidArgumentException( 'The GitHub release configuration is invalid.' );
		}
		$source = new self( $configuration['canonical_repository_locator'], $configuration['stable_repository_identity'], $configuration['canonical_update_uri'], $configuration['release_channel'], $configuration['maximum_artifact_bytes'], $credentials, $liveness_guard, $operation_guard );
		return new ReleaseCustodyService(
			$configuration + array(
				'provider_code'   => 'github',
				'source_identity' => 'builtin:github',
				'web_origin'      => self::WEB_ORIGIN,
			),
			$source->list_releases( ... ),
			$source->resolve_release( ... ),
			$liveness_guard,
			$operation_guard
		);
	}

	/**
	 * @internal Sealed runtime provider descriptor consumed by runtime.php and SelectedRuntimeKernel.
	 * @return array{web_origin:string,case_insensitive_locator:bool,effective_uri:Closure,invalid_field:Closure,valid_locator:Closure,describe_source:Closure}
	 */
	public static function provider_spec(): array {
		return array(
			'web_origin'               => self::WEB_ORIGIN,
			'case_insensitive_locator' => true,
			'effective_uri'            => self::effective_declaration_uri( ... ),
			'invalid_field'            => self::invalid_release_field( ... ),
			'valid_locator'            => self::valid_locator( ... ),
			'describe_source'          => self::describe_source( ... ),
		);
	}

	/**
	 * @internal Validates a GitHub target or prospective release declaration and returns the unified source descriptor.
	 * @param array<string, mixed> $declaration
	 * @return array{error:string}|array{uri:string,web_origin:string,provider_code:string,source_identity:string,list_releases:Closure,resolve_release:Closure,native_discovery_reuse:bool}
	 */
	public static function describe_source( array $declaration, ?Closure $liveness_guard, bool $for_target ): array {
		if ( ! $for_target ) {
			$keys = array( 'provider_code', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard' );
			if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
				$keys[] = 'canonical_update_uri';
			}
			if ( ! IdentityDescriptor::exact_keys( $declaration, $keys ) || 'github' !== $declaration['provider_code'] ) {
				return array( 'error' => 'declaration_invalid' );
			}
		}
		$locator       = $declaration['repository_locator'] ?? null;
		$repository_id = $declaration['repository_identity'] ?? null;
		if ( null === self::derived_uri( $locator ) ) {
			return array( 'error' => 'repository_locator_invalid' );
		}
		if ( ! is_string( $repository_id ) || self::canonical_decimal( $repository_id ) !== $repository_id ) {
			return array( 'error' => 'repository_identity_invalid' );
		}
		$uri           = self::effective_declaration_uri( $declaration );
		$credential_cb = $declaration['credential_resolver'] ?? null;
		$operation_cb  = $declaration['operation_guard'] ?? null;
		if (
			null === $uri
			|| ( null !== $credential_cb && ! is_callable( $credential_cb ) )
			|| ( null !== $operation_cb && ! is_callable( $operation_cb ) )
			|| ! is_string( $declaration['channel'] ?? null )
			|| ! is_int( $declaration['maximum_artifact_bytes'] ?? null )
			|| 0 >= $declaration['maximum_artifact_bytes']
		) {
			return array( 'error' => 'declaration_invalid' );
		}
		$commit_policy = ! $for_target ? 'none' : match ( true ) {
			null !== ( $declaration['descriptor_admission'] ?? null ) => 'always',
			'automatic' === ( $declaration['update_policy'] ?? null ) && true !== ( $declaration['allow_mutable_automatic_updates'] ?? false ) => 'immutable',
			default => 'none',
		};
		$source = new self(
			$locator,
			$repository_id,
			$uri,
			$declaration['channel'],
			$declaration['maximum_artifact_bytes'],
			$credential_cb,
			$liveness_guard,
			$operation_cb,
			defer_discovery_details: $for_target,
			discovery_commit_policy: $commit_policy
		);
		return array(
			'uri'                    => $uri,
			'web_origin'             => self::WEB_ORIGIN,
			'provider_code'          => 'github',
			'source_identity'        => 'builtin:github',
			'list_releases'          => $source->list_releases( ... ),
			'resolve_release'        => $source->resolve_release( ... ),
			'native_discovery_reuse' => null === $credential_cb,
		);
	}

	/**
	 * @internal Sealed-catalog composition for a prospective GitHub release source.
	 * @param array<string, mixed> $declaration
	 */
	public static function from_release_declaration( array $declaration, SelectedRuntimeState $state ): ReleaseCustodyService {
		$liveness   = static fn (): ?string => $state->release_readiness_code();
		$descriptor = self::describe_source( $declaration, $liveness, false );
		if ( isset( $descriptor['error'] ) ) {
			throw new InvalidArgumentException( 'The release declaration is invalid.' );
		}
		return ReleaseCustodyService::from_descriptor( $declaration, $descriptor, $liveness );
	}

	/**
	 * @param array<string,mixed>                                                            $declaration
	 * @param array<string,mixed>                                                            $resolved
	 * @param Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
	 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null   $preloaded_headers
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_from_declaration(
		array $declaration,
		array $resolved,
		Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state,
		?array $preloaded_headers = null
	): array {
		$state      = $selected_runtime_state instanceof SelectedRuntimeState ? $selected_runtime_state : null;
		$descriptor = self::describe_source( $declaration, null === $state ? null : static fn (): ?string => $state->liveness_code(), true );
		return isset( $descriptor['error'] )
			? array(
				'native' => null,
				'code'   => $descriptor['error'],
			)
			: ReleaseCustodyAdapter::compose_target( $declaration, $resolved, $header_loader, $identity, $network_id, $selected_runtime_state, $descriptor, $preloaded_headers );
	}

	/**
	 * @internal Resolves the canonical Update URI for a built-in GitHub declaration, or null when invalid.
	 * @param array<string, mixed> $declaration
	 */
	public static function effective_declaration_uri( array $declaration ): ?string {
		$derived = self::derived_uri( $declaration['repository_locator'] ?? null );
		if ( null === $derived ) {
			return null;
		}
		if ( array_key_exists( 'canonical_update_uri', $declaration ) ) {
			$declared = is_string( $declaration['canonical_update_uri'] ) ? CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] ) : null;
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
		$id = $declaration['repository_identity'] ?? null;
		if ( ! is_string( $id ) || self::canonical_decimal( $id ) !== $id ) {
			return 'repository_identity';
		}
		if ( null === self::derived_uri( $declaration['repository_locator'] ?? null ) ) {
			return 'repository_locator';
		}
		return null === self::effective_declaration_uri( $declaration ) ? 'canonical_update_uri' : null;
	}

	private static function derived_uri( mixed $locator ): ?string {
		return is_string( $locator ) && self::valid_locator( $locator ) ? CanonicalUpdateUri::canonicalize( 'https://github.com/' . $locator ) : null;
	}

	/**
	 * @param array{etag:?string,last_modified:?string} $conditional
	 * @return array<string, mixed>
	 */
	public function list_releases( array $conditional, bool $asset_binding = false ): array {
		$this->listed_releases = array();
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

			$max_items     = self::MAX_PAGES * self::PAGE_SIZE;
			$offset        = 0;
			$size_index    = 0;
			$requests      = 0;
			$first_request = true;

			while ( $offset < $max_items && $requests < self::MAX_LIST_REQUESTS && $response_bytes < self::RELEASE_LIST_BYTES_LIMIT ) {
				$per_page      = self::PAGE_SIZES[ $size_index ];
				$page          = intdiv( $offset, $per_page ) + 1;
				$page_start    = ( $page - 1 ) * $per_page;
				$request_limit = min( self::RELEASE_RESPONSE_LIMIT, self::RELEASE_LIST_BYTES_LIMIT - $response_bytes );
				$req_cond      = $first_request ? $conditional : array();
				$is_first_page = 0 === $offset && self::PAGE_SIZE === $per_page && 1 === $page;
				$first_request = false;
				++$requests;

				try {
					$http = $this->request_api(
						$this->repository_api_url() . '/releases?per_page=' . $per_page . '&page=' . $page,
						$token,
						array(),
						$request_limit,
						$req_cond
					);
				} catch ( ReleaseFailure $read_error ) {
					if ( 'response_too_large' !== ( $read_error->fault['reason'] ?? null ) ) {
						throw $read_error;
					}
					if ( $size_index + 1 < count( self::PAGE_SIZES ) ) {
						++$size_index;
						if ( $requests >= self::MAX_LIST_REQUESTS ) {
							$search_exhausted = true;
							break;
						}
						continue;
					}
					if ( $request_limit < self::RELEASE_RESPONSE_LIMIT ) {
						$search_exhausted = true;
						break;
					}
					++$diagnostics['scanned_count'];
					ReleaseCustodyService::record_listing_drop( $diagnostics, null, null, 'release_metadata_invalid' );
					++$offset;
					if ( $offset >= $max_items || $requests >= self::MAX_LIST_REQUESTS ) {
						$search_exhausted = true;
					}
					continue;
				}

				$status = $http['status'];
				if ( $is_first_page ) {
					$next_conditional = $http['conditional'];
				}
				$rate_limit = ReleaseDownloadTransport::classify_rate_limit( $http['response'] );
				if ( $is_first_page && 304 === $status ) {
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
					$failure = ReleaseDownloadTransport::rate_limit_failure( $status, $rate_limit, null !== $token );
					throw $failure;
				}
				ReleaseDownloadTransport::require_http_success( $status, true, null !== $token );

				$body            = $http['body'];
				$response_bytes += strlen( $body );
				if ( $response_bytes > self::RELEASE_LIST_BYTES_LIMIT ) {
					throw new RuntimeException( 'The GitHub release listing is too large.' );
				}
				$decoded = self::decode_list( $body );
				$skip    = max( 0, $offset - $page_start );
				foreach ( array_slice( $decoded, $skip ) as $release ) {
					++$diagnostics['scanned_count'];
					$reason    = '';
					$candidate = $this->project_listed_release( $release, $reason, $asset_binding );
					if ( null === $candidate ) {
						ReleaseCustodyService::record_listing_drop( $diagnostics, self::provider_identity( $release['id'] ?? null ), $release['tag_name'] ?? null, $reason );
						continue;
					}
					if ( ! isset( $seen[ $candidate['release_identity'] ] ) ) {
						$seen[ $candidate['release_identity'] ] = true;
						$candidates[]                           = $candidate;
						if ( $this->defer_discovery_details && is_array( $release ) && count( $this->listed_releases ) < $max_items ) {
							$this->listed_releases[ $candidate['release_identity'] ] = $release;
						}
					}
				}
				$offset    = max( $offset, $page_start + count( $decoded ) );
				$page_full = count( $decoded ) === $per_page;
				if ( count( $candidates ) >= self::MAX_CANDIDATES || ! $page_full ) {
					$search_exhausted = $page_full;
					break;
				}
				if ( $offset >= $max_items || $requests >= self::MAX_LIST_REQUESTS || $response_bytes >= self::RELEASE_LIST_BYTES_LIMIT ) {
					$search_exhausted = true;
				}
			}
			return array(
				'ok'               => true,
				'candidates'       => $candidates,
				'conditional'      => 1 === $requests ? $next_conditional : array(),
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
	public function resolve_release( string $release_identity, ?string $expected_tag = null, ?array $locked_descriptor_facts = null, bool $allow_listed_cache = false ): array {
		$invalid          = array(
			'ok'   => false,
			'code' => 'invalid_release',
		);
		$expected_release = self::canonical_decimal( $release_identity );
		if ( null === $expected_release || ( null !== $expected_tag && null === ReleaseCustodyService::version_from_tag( $expected_tag ) ) ) {
			return $invalid;
		}
		$locked_artifact_identity = null;
		if ( null !== $locked_descriptor_facts ) {
			$locked_asset   = $locked_descriptor_facts['artifact_identity'] ?? null;
			$locked_decimal = is_string( $locked_asset ) ? self::canonical_decimal( $locked_asset ) : null;
			$locked_tag     = $locked_descriptor_facts['tag'] ?? null;
			$locked_size    = $locked_descriptor_facts['artifact_size'] ?? null;
			$locked_sha256  = $locked_descriptor_facts['artifact_sha256'] ?? null;
			$locked_commit  = $locked_descriptor_facts['commit_identity'] ?? null;
			$locked_assure  = $locked_descriptor_facts['assurance_facts'] ?? null;
			if ( ! is_string( $locked_descriptor_facts['release_identity'] ?? null ) || ! hash_equals( $expected_release, $locked_descriptor_facts['release_identity'] )
				|| ! is_string( $locked_tag ) || null === ReleaseCustodyService::version_from_tag( $locked_tag )
				|| ( null !== $expected_tag && ! hash_equals( $expected_tag, $locked_tag ) )
				|| null === $locked_decimal || ! hash_equals( $locked_decimal, $locked_asset )
				|| ! is_int( $locked_size ) || 1 > $locked_size || $locked_size > $this->maximum_artifact_bytes
				|| ! is_string( $locked_sha256 ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $locked_sha256 )
				|| ! is_string( $locked_commit ) || 1 !== preg_match( '/\A[a-f0-9]{40}\z/D', $locked_commit )
				|| ! is_array( $locked_assure )
				|| true !== ( $locked_assure['trusted_digest_source'] ?? false )
				|| true !== ( $locked_assure['exact_commit_identity'] ?? false ) ) {
				return $invalid;
			}
			$locked_artifact_identity = $locked_decimal;
		}
		try {
			$token = $this->resolve_credentials();
			if ( null !== $locked_descriptor_facts && null !== $locked_artifact_identity ) {
				$this->listed_releases = array();
				return $this->resolve_locked_facts( $expected_release, $locked_artifact_identity, $locked_descriptor_facts, $token );
			}
			if ( $allow_listed_cache && $this->defer_discovery_details && isset( $this->listed_releases[ $expected_release ] ) ) {
				$listed = $this->listed_releases[ $expected_release ];
				unset( $this->listed_releases[ $expected_release ] );
				return $this->resolve_listed_facts( $listed, $expected_release, $expected_tag, $token );
			}
			$this->listed_releases = array();
			return $this->resolve_remote_facts( $expected_release, $expected_tag, $token );
		} catch ( \Throwable $exception ) {
			if ( ! $allow_listed_cache || ! ( $exception instanceof ReleaseFailure && null !== $exception->rejection_reason ) ) {
				$this->listed_releases = array();
			}
			return self::exception_envelope( $exception );
		}
	}

	/**
	 * Fast 2-call acquisition path when IdentityDescriptor already locks artifact_sha256 and artifact_identity.
	 *
	 * @param array<string, mixed> $locked
	 * @return array<string, mixed>
	 */
	private function resolve_locked_facts( string $expected_release, string $artifact_identity, array $locked, #[\SensitiveParameter] ?string $token ): array {
		$repo_id = $this->repository_identity( $token );
		$assure  = is_array( $locked['assurance_facts'] ?? null ) ? $locked['assurance_facts'] : array();
		return array(
			'ok'                  => true,
			'repository_identity' => $repo_id,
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
				'provenance_verified'   => false,
				'publication_immutable' => true === ( $assure['publication_immutable'] ?? false ),
			),
			'download'            => $this->download_descriptor( $artifact_identity, $token ),
		);
	}

	/**
	 * Passive discovery path reusing the /releases listing payload plus one /repos identity check
	 * (deferring /releases/{id} and /commits/{tag} to install time unless strict immutable auto-update needs commit proof).
	 *
	 * @param array<string, mixed> $release
	 * @return array<string, mixed>
	 */
	private function resolve_listed_facts( array $release, string $expected_release, ?string $expected_tag, #[\SensitiveParameter] ?string $token ): array {
		$repo_id      = $this->repository_identity( $token );
		$fetch_commit = 'always' === $this->discovery_commit_policy
			|| ( 'immutable' === $this->discovery_commit_policy && true === ( $release['immutable'] ?? false ) );
		return $this->build_release_envelope( $release, $expected_release, $expected_tag, $repo_id, $token, $fetch_commit );
	}

	/** @return array<string, mixed> */
	private function resolve_remote_facts( string $expected_release, ?string $expected_tag, #[\SensitiveParameter] ?string $token ): array {
		$repo_id = $this->repository_identity( $token );
		$release = $this->json_success( $this->request_api( $this->repository_api_url() . '/releases/' . $expected_release, $token, array(), self::RELEASE_RESPONSE_LIMIT ), 'release', null !== $token );
		return $this->build_release_envelope( $release, $expected_release, $expected_tag, $repo_id, $token, true );
	}

	/**
	 * Validates a GitHub release payload and builds the normalized custody envelope.
	 *
	 * @param array<string, mixed> $release
	 * @return array<string, mixed>
	 */
	private function build_release_envelope( array $release, string $expected_release, ?string $expected_tag, string $repo_id, #[\SensitiveParameter] ?string $token, bool $fetch_commit ): array {
		$release_identity = self::provider_identity( $release['id'] ?? null );
		if ( null === $release_identity || ! hash_equals( $expected_release, $release_identity )
			|| ! is_bool( $release['draft'] ?? null ) || ! is_bool( $release['prerelease'] ?? null )
			|| ! is_bool( $release['immutable'] ?? null ) || ! is_string( $release['tag_name'] ?? null ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$tag = $release['tag_name'];
		ReleaseCustodyService::validate_resolved_tag( $tag, $release['draft'], $release['prerelease'], $expected_tag, $this->release_channel );
		if ( ! self::valid_release_page( $release['html_url'] ?? null, $this->locator ) ) {
			throw new ReleaseFailure( 'package_incompatible' );
		}
		$asset  = $this->zip_asset( $release['assets'] ?? null );
		$commit = null;
		if ( $fetch_commit ) {
			$http = $this->request_api( $this->repository_api_url() . '/commits/' . rawurlencode( $tag ), $token, array( 'Accept' => 'application/vnd.github.sha' ), self::COMMIT_RESPONSE_LIMIT );
			$this->require_release_success( $http, null !== $token );
			$commit = strtolower( $http['body'] );
			if ( 1 !== preg_match( '/\A[a-f0-9]{40}\z/D', $commit ) ) {
				throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
			}
		}
		return array(
			'ok'                  => true,
			'repository_identity' => $repo_id,
			'release_identity'    => $release_identity,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => $release['prerelease'],
			'details_url'         => $release['html_url'],
			'published_at'        => is_string( $release['published_at'] ?? null ) ? $release['published_at'] : null,
			'release_notes'       => is_string( $release['body'] ?? null ) ? $release['body'] : null,
			'artifact_filename'   => $asset['name'],
			'artifact_identity'   => $asset['identity'],
			'artifact_size'       => $asset['size'],
			'artifact_sha256'     => $asset['sha256'],
			'commit_identity'     => $commit,
			'assurance_facts'     => array(
				'provenance_verified'   => false,
				'publication_immutable' => $release['immutable'],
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
			'authorize'        => null === $token ? null : static function ( #[\SensitiveParameter] string $url ) use ( $token ): array {
				unset( $url );
				return array( 'Authorization' => 'Bearer ' . $token );
			},
		);
	}

	/** @return array<string, mixed>|null */
	private function project_listed_release( mixed $release, string &$reason, bool $include_binding ): ?array {
		$reason = 'release_metadata_invalid';
		if ( ! is_array( $release ) ) {
			return null;
		}
		$asset_names = array();
		foreach ( is_array( $release['assets'] ?? null ) ? $release['assets'] : array() as $asset ) {
			if ( is_array( $asset ) && is_string( $asset['name'] ?? null ) ) {
				$asset_names[] = $asset['name'];
			}
		}
		$candidate = ReleaseCustodyService::project_listed_candidate(
			array(
				'draft'                 => $release['draft'] ?? null,
				'prerelease'            => $release['prerelease'] ?? null,
				'publication_immutable' => $release['immutable'] ?? null,
				'release_identity'      => self::provider_identity( $release['id'] ?? null ),
				'tag'                   => $release['tag_name'] ?? null,
				'published_at'          => $release['published_at'] ?? null,
				'details_url'           => $release['html_url'] ?? null,
				'expected_asset_names'  => $asset_names,
			),
			$this->release_channel,
			fn ( mixed $url ): bool => self::valid_release_page( $url, $this->locator ),
			$reason,
			false,
			null,
			true
		);
		if ( null === $candidate ) {
			return null;
		}
		if ( $include_binding && 1 === count( $candidate['expected_asset_names'] ) ) {
			try {
				$asset                          = $this->zip_asset( $release['assets'] );
				$candidate['artifact_identity'] = $asset['identity'];
				$candidate['artifact_sha256']   = $asset['sha256'];
			} catch ( ReleaseFailure ) {
				return $candidate;
			}
		}
		return $candidate;
	}

	private function repository_identity( #[\SensitiveParameter] ?string $token ): string {
		$repository = $this->json_success( $this->request_api( $this->repository_api_url(), $token, array(), self::RELEASE_RESPONSE_LIMIT ), 'repository', null !== $token );
		$actual     = self::provider_identity( $repository['id'] ?? null );
		if ( null === $actual ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		if ( ! hash_equals( $this->stable_repository_identity, $actual ) ) {
			throw new ReleaseFailure( 'repository_identity_changed', fault: array( 'reason' => 'repository_identity_changed' ) );
		}
		return $actual;
	}

	/**
	 * @param array<string, string>                       $headers
	 * @param array{etag?:?string,last_modified?:?string} $conditional
	 * @return array{response:array<string,mixed>,status:int,body:string,conditional:array{etag:?string,last_modified:?string}}
	 */
	private function request_api(
		string $url,
		#[\SensitiveParameter] ?string $token,
		#[\SensitiveParameter] array $headers,
		int $limit,
		array $conditional = array()
	): array {
		$request_headers = array_merge(
			array(
				'Accept'               => 'application/vnd.github+json',
				'User-Agent'           => 'ran-wp-release-updater',
				'X-GitHub-Api-Version' => '2022-11-28',
			),
			$headers
		);
		if ( null !== $token ) {
			$request_headers['Authorization'] = 'Bearer ' . $token;
		}
		return ReleaseDownloadTransport::request_bounded(
			$url,
			$request_headers,
			$limit,
			$conditional,
			1,
			self::DOWNLOAD_REDIRECT_HOSTS,
			self::DOWNLOAD_ALLOWED_ORIGINS,
			fn () => $this->assert_live(),
			true
		);
	}

	private function resolve_credentials(): ?string {
		$this->assert_live();
		if ( null === $this->credentials ) {
			return null;
		}
		try {
			$credential = ( $this->credentials )();
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never HTML.
			throw new ReleaseFailure( 'credential_unavailable', null, 'not_applicable', $exception, fault: array( 'reason' => 'credential_resolver_failed' ) );
		}
		if ( null !== $credential && ( ! is_string( $credential ) || 1 > strlen( $credential ) || 512 < strlen( $credential ) || 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $credential ) ) ) {
			throw new ReleaseFailure( 'credential_unavailable', fault: array( 'reason' => 'credential_format_invalid' ) );
		}
		$this->assert_live();
		return $credential;
	}

	private function assert_live(): void {
		ReleaseCustodyService::assert_guards_live( $this->operation_guard, $this->liveness_guard );
	}

	/**
	 * @param array{response:array<string,mixed>,status:int,body:string,conditional:array{etag:?string,last_modified:?string}} $http
	 * @return array<string, mixed>
	 */
	private function json_success( array $http, string $context, ?bool $credential_present = null ): array {
		$this->require_release_success( $http, $credential_present, 'repository' === $context );
		try {
			return self::decode_object( $http['body'] );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never rendered as HTML.
			throw new ReleaseFailure( 'operation_failed', null, 'not_applicable', $exception, fault: array( 'reason' => 'response_invalid' ) );
		}
	}

	/** @param array{response:array<string,mixed>,status:int,body:string,conditional:array{etag:?string,last_modified:?string}} $http */
	private function require_release_success( array $http, ?bool $credential_present = null, bool $is_repository = false ): void {
		$rate_limit = ReleaseDownloadTransport::classify_rate_limit( $http['response'] );
		if ( $rate_limit['limited'] ) {
			$failure = ReleaseDownloadTransport::rate_limit_failure( $http['status'], $rate_limit, $credential_present );
			throw $failure;
		}
		ReleaseDownloadTransport::require_http_success( $http['status'], $is_repository, $credential_present );
	}

	private function repository_api_url(): string {
		list( $owner, $repository ) = explode( '/', $this->locator, 2 );
		return self::API_ORIGIN . '/repos/' . rawurlencode( $owner ) . '/' . rawurlencode( $repository );
	}

	/** @return array{identity:string,name:string,sha256:string,size:int} */
	private function zip_asset( mixed $assets ): array {
		if ( ! is_array( $assets ) || ! array_is_list( $assets ) ) {
			throw ReleaseFailure::rejected( 'no_package_zip' );
		}
		$matches = array_values( array_filter( $assets, static fn ( mixed $a ): bool => is_array( $a ) && is_string( $a['name'] ?? null ) && ReleaseCustodyService::valid_zip_name( $a['name'] ) ) );
		if ( 1 !== count( $matches ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never rendered as HTML.
			throw ReleaseFailure::rejected( array() === $matches ? 'no_package_zip' : 'multiple_package_zips', (string) count( $matches ) . ' ZIP assets' );
		}
		$asset      = $matches[0];
		$identity   = self::provider_identity( $asset['id'] ?? null );
		$size       = is_int( $asset['size'] ?? null ) && $asset['size'] > 0 ? $asset['size'] : null;
		$digest     = is_string( $asset['digest'] ?? null ) ? strtolower( $asset['digest'] ) : '';
		$sha256     = 1 === preg_match( '/\Asha256:([a-f0-9]{64})\z/D', $digest, $m ) ? $m[1] : null;
		$rejections = array();
		$add        = static function ( string $reason, ?string $detail = null ) use ( &$rejections ): void {
			$rejections[] = array(
				'reason' => $reason,
				'detail' => $detail,
			);
		};
		if ( null === $identity || null === $size ) {
			$add( 'asset_metadata_invalid' );
		}
		if ( null !== $size && $size > $this->maximum_artifact_bytes ) {
			$add( 'asset_too_large', $size . ' bytes, limit ' . $this->maximum_artifact_bytes );
		}
		if ( 'uploaded' !== ( $asset['state'] ?? null ) ) {
			$add( 'asset_not_uploaded', is_string( $asset['state'] ?? null ) ? 'state ' . $asset['state'] : null );
		}
		if ( null === $sha256 ) {
			$add( 'digest_missing' );
		}
		if ( array() !== $rejections || null === $identity || null === $size || null === $sha256 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure data; never rendered as HTML.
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
	private static function exception_envelope( \Throwable $exception ): array {
		return $exception instanceof ReleaseFailure
			? array(
				'ok'          => false,
				'code'        => $exception->release_code,
				'retry_after' => $exception->retry_after,
				'rejections'  => $exception->rejections,
				'fault'       => $exception->fault,
			)
			: array(
				'ok'   => false,
				'code' => 'operation_failed',
			);
	}

	/** @return list<array<string, mixed>> */
	private static function decode_list( string $body ): array {
		$decoded = self::decode_json_array( $body, '[' );
		if ( null === $decoded || ! array_is_list( $decoded ) || array() !== array_filter( $decoded, static fn ( mixed $i ): bool => ! is_array( $i ) || array_is_list( $i ) ) ) {
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'response_invalid' ) );
		}
		/** @var list<array<string, mixed>> $decoded */
		return $decoded;
	}

	/** @return array<string, mixed> */
	private static function decode_object( string $body ): array {
		return self::decode_json_array( $body, '{' ) ?? throw new RuntimeException( 'The GitHub response is invalid.' );
	}

	/** @return array<array-key, mixed>|null */
	private static function decode_json_array( string $body, string $opener ): ?array {
		$trimmed = ltrim( $body );
		if ( '' === $trimmed || $opener !== $trimmed[0] ) {
			return null;
		}
		try {
			$decoded = json_decode( $body, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return null;
		}
		return is_array( $decoded ) ? $decoded : null;
	}

	/** @internal Validates a canonical two-segment GitHub owner/repository locator. */
	public static function valid_locator( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/(?!\.{1,2}\z)[A-Za-z0-9_.-]{1,100}\z/D', $value );
	}

	private static function canonical_decimal( mixed $value ): ?string {
		return is_int( $value ) && $value > 0
			? (string) $value
			: ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $value ) ? $value : null );
	}

	private static function provider_identity( mixed $value ): ?string {
		return is_int( $value ) && $value > 0 ? (string) $value : null;
	}

	private static function valid_release_page( mixed $url, string $locator ): bool {
		$raw_path = ReleaseCustodyService::valid_https_page_path( $url, self::WEB_ORIGIN );
		if ( null === $raw_path ) {
			return false;
		}
		$path = explode( '/', ltrim( $raw_path, '/' ), 4 );
		$repo = explode( '/', $locator, 2 );
		return 4 === count( $path )
			&& 0 === strcasecmp( rawurldecode( $path[0] ), $repo[0] )
			&& 0 === strcasecmp( rawurldecode( $path[1] ), $repo[1] )
			&& 'releases' === $path[2] && '' !== $path[3];
	}
}
