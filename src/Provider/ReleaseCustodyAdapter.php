<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator;

/**
 * Selected-runtime installed-package ReleaseAdapter backed by ReleaseCustodyService.
 *
 * @internal Built exclusively inside runtime.php around caller-supplied array/scalar/closure sources.
 */
final class ReleaseCustodyAdapter implements ReleaseAdapter {

	private ?ReleaseCustodyService $service = null;
	/** @var array{allow_mutable_automatic_updates?:bool,canonical_repository_locator:string,canonical_update_uri:string,installed_package_identity:string,maximum_artifact_bytes:int,network_id:int,php_runtime_version:string,provider_code:string,release_channel:string,source_identity?:string,stable_repository_identity:string,target_type:string,theme_template:string,update_policy:string,wordpress_runtime_version:string} */
	private array $target_binding;
	private string $web_origin;
	private Closure $list_releases_callback;
	private Closure $resolve_release_callback;
	/** @var null|Closure():?string */
	private ?Closure $liveness_guard;
	/** @var null|Closure():bool */
	private ?Closure $operation_guard;

	/**
	 * @internal Selected-runtime custom-source target composition.
	 * @param array<string,mixed>                                                                $declaration
	 * @param array<string,mixed>                                                                $resolved
	 * @param \Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
	 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null       $preloaded_headers
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_from_declaration(
		array $declaration,
		array $resolved,
		\Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state,
		?array $preloaded_headers = null
	): array {
		$source = $declaration['source'] ?? null;
		if ( ! is_array( $source ) || null !== ( $declaration['credential_resolver'] ?? null ) ) {
			return array(
				'native' => null,
				'code'   => 'declaration_invalid',
			);
		}
		$uris = ReleaseCustodyService::resolve_declaration_uris( $declaration );
		if ( null !== $uris['invalid_field'] || null === $uris['web_origin'] || null === $uris['uri'] ) {
			return array(
				'native' => null,
				'code'   => 'repository_locator' === $uris['invalid_field'] ? 'repository_locator_invalid' : 'declaration_invalid',
			);
		}
		$web_origin = $uris['web_origin'];
		$uri        = $uris['uri'];
		return self::compose_target(
			$declaration,
			$resolved,
			$header_loader,
			$identity,
			$network_id,
			$selected_runtime_state,
			$uri,
			$web_origin,
			$declaration['provider_code'],
			'custom:' . $source['identity'],
			$source['list_releases'],
			$source['resolve_release'],
			false,
			$preloaded_headers
		);
	}

	/**
	 * @internal Shared installed-target composition for built-in and custom ReleaseCustodyAdapter sources.
	 * @param array<string,mixed>                                                                $declaration
	 * @param array<string,mixed>                                                                $resolved
	 * @param \Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
	 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null       $preloaded_headers
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_target(
		array $declaration,
		array $resolved,
		\Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state,
		string $uri,
		string $web_origin,
		string $provider_code,
		string $source_identity,
		callable $list_releases,
		callable $resolve_release,
		bool $native_discovery_reuse,
		?array $preloaded_headers = null
	): array {
		$locator       = $declaration['repository_locator'];
		$repository_id = $declaration['repository_identity'];
		if ( ! is_object( $GLOBALS['wpdb'] ?? null ) || ! function_exists( 'add_filter' ) ) {
			return array(
				'native' => null,
				'code'   => 'target_composition_failed',
			);
		}
		$raw_wordpress     = $GLOBALS['wp_version'] ?? null;
		$wordpress_version = is_string( $raw_wordpress ) ? RuntimeVersion::wordpress( $raw_wordpress ) : null;
		$php_version       = RuntimeVersion::php( PHP_VERSION );
		if ( ! is_string( $wordpress_version ) || ! is_string( $php_version ) ) {
			return array(
				'native' => null,
				'code'   => 'target_composition_failed',
			);
		}
		$target_binding = array(
			'allow_mutable_automatic_updates' => true === ( $declaration['allow_mutable_automatic_updates'] ?? false ),
			'canonical_repository_locator'    => $locator,
			'canonical_update_uri'            => $uri,
			'installed_package_identity'      => $identity,
			'maximum_artifact_bytes'          => $declaration['maximum_artifact_bytes'],
			'network_id'                      => $network_id,
			'php_runtime_version'             => $php_version,
			'provider_code'                   => $provider_code,
			'release_channel'                 => $declaration['channel'],
			'source_identity'                 => $source_identity,
			'stable_repository_identity'      => $repository_id,
			'target_type'                     => $declaration['target_type'],
			'theme_template'                  => '',
			'update_policy'                   => $declaration['update_policy'],
			'wordpress_runtime_version'       => $wordpress_version,
		);
		$headers        = null;
		$metadata_name  = '';
		$theme_template = '';
		if ( null !== $preloaded_headers ) {
			$loaded = NativeTargetValidator::load_headers(
				static fn (): array => $preloaded_headers,
				$declaration['target_type'],
				$uri,
				$target_binding
			);
			if ( $loaded['ok'] ) {
				$headers        = $loaded['headers'];
				$target_binding = $loaded['target_binding'];
				$metadata_name  = $loaded['headers']['Name'];
				$theme_template = $loaded['template'];
			}
		}
		$configuration  = array(
			'installed_directory'        => dirname( $declaration['installed_file'] ),
			'headers'                    => $headers,
			'installed_package_identity' => $identity,
			'policy'                     => $declaration['update_policy'],
			'target_type'                => $declaration['target_type'],
			'update_uri'                 => $uri,
		);
		$archive_policy = array(
			'archive_root'               => $resolved['archive_root'],
			'configuration_update_uri'   => $uri,
			'header_file'                => $resolved['header_file'],
			'installed_package_identity' => $identity,
			'maximum_artifact_bytes'     => $declaration['maximum_artifact_bytes'],
			'metadata_name'              => $metadata_name,
			'offer_update_uri'           => $uri,
			'php_runtime_version'        => $php_version,
			'provider_code'              => $provider_code,
			'repository_identity'        => $repository_id,
			'repository_locator'         => $locator,
			'staged_package_update_uri'  => $uri,
			'target_type'                => $declaration['target_type'],
			'theme_template'             => $theme_template,
			'wordpress_runtime_version'  => $wordpress_version,
		);
		$state          = $selected_runtime_state instanceof SelectedRuntimeState ? $selected_runtime_state : null;
		try {
			$adapter = new self(
				$target_binding,
				$web_origin,
				$list_releases,
				$resolve_release,
				$declaration['operation_guard'],
				null === $state ? null : static fn (): ?string => $state->liveness_code()
			);
		} catch ( InvalidArgumentException ) {
			return array(
				'native' => null,
				'code'   => 'target_composition_failed',
			);
		}
		$details_assets = array();
		if ( is_array( $declaration['icons'] ?? null ) ) {
			$details_assets['icons'] = $declaration['icons'];
		}
		if ( is_array( $declaration['banners'] ?? null ) ) {
			$details_assets['banners'] = $declaration['banners'];
		}
		$updater = NativePackageUpdater::from_configuration(
			$configuration,
			$target_binding,
			$adapter,
			$GLOBALS['wpdb'],
			archive_policy: $archive_policy,
			validator: null,
			selected_runtime_state: $state,
			native_discovery_reuse: $native_discovery_reuse,
			operation_guard: $declaration['operation_guard'],
			native_mutation_begin: $declaration['native_mutation_begin'],
			native_mutation_complete: $declaration['native_mutation_complete'],
			descriptor_admission: $declaration['descriptor_admission'],
			header_loader: $header_loader,
			details_assets: $details_assets
		);
		if ( $updater instanceof NativePackageUpdater ) {
			$updater->register();
		}
		return array(
			'native' => $updater,
			'code'   => 'target_composition_failed',
		);
	}

	/** @param array<string, mixed> $target_binding */
	public function __construct(
		array $target_binding,
		string $web_origin,
		callable $list_releases,
		callable $resolve_release,
		?callable $operation_guard = null,
		?callable $liveness_guard = null
	) {
		$facts            = NativePackageUpdater::normalize_target_binding( $target_binding );
		$canonical_origin = CanonicalUpdateUri::canonicalize_origin( $web_origin );
		if (
			null === $facts
			|| null === $canonical_origin
			|| ! str_starts_with( $facts['canonical_update_uri'], $canonical_origin . '/' )
			|| strlen( $facts['canonical_update_uri'] ) <= strlen( $canonical_origin ) + 1
			|| null === ReleaseVersion::normalize_php_version( $facts['php_runtime_version'] )
			|| null === ReleaseVersion::normalize_header( $facts['wordpress_runtime_version'] )
		) {
			throw new InvalidArgumentException( 'The target binding is invalid.' );
		}
		$this->target_binding           = $facts;
		$this->web_origin               = $canonical_origin;
		$this->list_releases_callback   = Closure::fromCallable( $list_releases );
		$this->resolve_release_callback = Closure::fromCallable( $resolve_release );
		$this->liveness_guard           = null === $liveness_guard ? null : Closure::fromCallable( $liveness_guard );
		$this->operation_guard          = null === $operation_guard ? null : Closure::fromCallable( $operation_guard );
	}

	/** @return array<string, mixed> */
	public function list_releases( array $conditional = array() ): array {
		return $this->service()->list_releases( $conditional );
	}

	public function inspect( string $release_identity, ?string $expected_tag = null, bool $allow_listed_cache = false ): IdentityDescriptor {
		return $this->service()->inspect_installed(
			$this->target_binding['installed_package_identity'],
			$release_identity,
			$expected_tag,
			$allow_listed_cache
		);
	}

	public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
		NativePackageUpdater::assert_descriptor_binding( $descriptor, $this->target_binding );
		return $this->service()->acquire_installed( $descriptor );
	}

	/**
	 * @internal Returns optional non-blocking display metadata for the plugins_api modal.
	 * @return array{notes:?string,changelog_html:?string,published_at:?string,release_url:?string}
	 */
	public function release_display_metadata( string $release_identity ): array {
		return $this->service()->release_display_metadata( $release_identity );
	}

	private function service(): ReleaseCustodyService {
		return $this->service ??= new ReleaseCustodyService(
			array(
				'canonical_repository_locator' => $this->target_binding['canonical_repository_locator'],
				'canonical_update_uri'         => $this->target_binding['canonical_update_uri'],
				'maximum_artifact_bytes'       => $this->target_binding['maximum_artifact_bytes'],
				'php_runtime_version'          => $this->target_binding['php_runtime_version'],
				'provider_code'                => $this->target_binding['provider_code'],
				'release_channel'              => $this->target_binding['release_channel'],
				'source_identity'              => $this->target_binding['source_identity'] ?? 'builtin:' . $this->target_binding['provider_code'],
				'stable_repository_identity'   => $this->target_binding['stable_repository_identity'],
				'target_type'                  => $this->target_binding['target_type'],
				'web_origin'                   => $this->web_origin,
				'wordpress_runtime_version'    => $this->target_binding['wordpress_runtime_version'],
			),
			$this->list_releases_callback,
			$this->resolve_release_callback,
			liveness_guard: $this->liveness_guard,
			operation_guard: $this->operation_guard
		);
	}
}
