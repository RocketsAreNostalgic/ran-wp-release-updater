<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

use Closure;
use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator;

/**
 * Lazy installed-package ReleaseAdapter backed by ReleaseCustodyService so front-end target
 * registration avoids eagerly loading custody, download, and archive verification classes.
 *
 * @internal Built inside the selected runtime around built-in or custom release sources.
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
	 * @internal Shared installed-target composition for built-in and custom release source descriptors.
	 * @param array<string,mixed>                                                                $declaration
	 * @param array<string,mixed>                                                                $resolved
	 * @param Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string}  $header_loader
	 * @param array{uri:string,web_origin:string,provider_code:string,source_identity:string,list_releases:Closure,resolve_release:Closure,native_discovery_reuse:bool} $descriptor
	 * @param array{code:string,headers?:array<string,string>,raw_update_uri?:string}|null       $preloaded_headers
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_target(
		array $declaration,
		array $resolved,
		Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state,
		array $descriptor,
		?array $preloaded_headers = null
	): array {
		$fail     = array(
			'native' => null,
			'code'   => 'target_composition_failed',
		);
		$versions = SelectedRuntimeState::runtime_versions();
		if ( ! is_object( $GLOBALS['wpdb'] ?? null ) || ! function_exists( 'add_filter' ) || null === $versions ) {
			return $fail;
		}
		$uri            = $descriptor['uri'];
		$target_binding = array(
			'allow_mutable_automatic_updates' => true === ( $declaration['allow_mutable_automatic_updates'] ?? false ),
			'canonical_repository_locator'    => $declaration['repository_locator'],
			'canonical_update_uri'            => $uri,
			'installed_package_identity'      => $identity,
			'maximum_artifact_bytes'          => $declaration['maximum_artifact_bytes'],
			'network_id'                      => $network_id,
			'php_runtime_version'             => $versions[0],
			'provider_code'                   => $descriptor['provider_code'],
			'release_channel'                 => $declaration['channel'],
			'source_identity'                 => $descriptor['source_identity'],
			'stable_repository_identity'      => $declaration['repository_identity'],
			'target_type'                     => $declaration['target_type'],
			'theme_template'                  => '',
			'update_policy'                   => $declaration['update_policy'],
			'wordpress_runtime_version'       => $versions[1],
		);
		$loaded         = null !== $preloaded_headers
			? NativeTargetValidator::load_headers( static fn (): array => $preloaded_headers, $declaration['target_type'], $uri, $target_binding )
			: null;
		if ( null !== $loaded && $loaded['ok'] ) {
			$target_binding = $loaded['target_binding'];
		}
		$ok_headers      = null !== $loaded && $loaded['ok'] ? $loaded : null;
		$state           = $selected_runtime_state instanceof SelectedRuntimeState ? $selected_runtime_state : null;
		$operation_guard = $declaration['operation_guard'] ?? null;
		try {
			$adapter = new self(
				$target_binding,
				$descriptor['web_origin'],
				$descriptor['list_releases'],
				$descriptor['resolve_release'],
				$operation_guard,
				null === $state ? null : static fn (): ?string => $state->liveness_code()
			);
		} catch ( InvalidArgumentException ) {
			return $fail;
		}
		$updater = NativePackageUpdater::from_configuration(
			array(
				'installed_directory'        => dirname( $declaration['installed_file'] ),
				'headers'                    => $ok_headers['headers'] ?? null,
				'installed_package_identity' => $identity,
				'policy'                     => $declaration['update_policy'],
				'target_type'                => $declaration['target_type'],
				'update_uri'                 => $uri,
			),
			$target_binding,
			$adapter,
			$GLOBALS['wpdb'],
			archive_policy: array(
				'archive_root'   => $resolved['archive_root'],
				'header_file'    => $resolved['header_file'],
				'metadata_name'  => $ok_headers['headers']['Name'] ?? '',
				'theme_template' => $ok_headers['template'] ?? '',
			),
			selected_runtime_state: $state,
			native_discovery_reuse: $descriptor['native_discovery_reuse'],
			operation_guard: $operation_guard,
			native_mutation_begin: $declaration['native_mutation_begin'] ?? null,
			native_mutation_complete: $declaration['native_mutation_complete'] ?? null,
			descriptor_admission: $declaration['descriptor_admission'] ?? null,
			header_loader: $header_loader,
			details_assets: array_filter( array_intersect_key( $declaration, array_flip( array( 'icons', 'banners' ) ) ), 'is_array' )
		);
		$updater?->register();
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
		$facts            = NativeTargetValidator::normalize_target_binding( $target_binding );
		$canonical_origin = CanonicalUpdateUri::canonicalize_origin( $web_origin );
		if (
			null === $facts
			|| null === $canonical_origin
			|| ! str_starts_with( $facts['canonical_update_uri'], $canonical_origin . '/' )
			|| strlen( $facts['canonical_update_uri'] ) <= strlen( $canonical_origin ) + 1
			|| null === RuntimeVersion::php( $facts['php_runtime_version'] )
			|| null === RuntimeVersion::wordpress( $facts['wordpress_runtime_version'] )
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
		return $this->service()->inspect_installed( $this->target_binding['installed_package_identity'], $release_identity, $expected_tag, $allow_listed_cache );
	}

	public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
		NativeTargetValidator::assert_descriptor_binding( $descriptor, $this->target_binding );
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
		$keys = array_flip( array( 'canonical_repository_locator', 'canonical_update_uri', 'maximum_artifact_bytes', 'php_runtime_version', 'provider_code', 'release_channel', 'stable_repository_identity', 'target_type', 'wordpress_runtime_version' ) );
		if ( null === $this->service ) {
			$this->service = new ReleaseCustodyService(
				array_intersect_key( $this->target_binding, $keys ) + array(
					'source_identity' => $this->target_binding['source_identity'] ?? 'builtin:' . $this->target_binding['provider_code'],
					'web_origin'      => $this->web_origin,
				),
				$this->list_releases_callback,
				$this->resolve_release_callback,
				liveness_guard: $this->liveness_guard,
				operation_guard: $this->operation_guard
			);
		}
		return $this->service;
	}
}
