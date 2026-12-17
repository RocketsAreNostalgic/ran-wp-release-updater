<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider\GitHub;

use InvalidArgumentException;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Dependency\RuntimeVersion;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

/** Installed-package wrapper around the shared GitHub release service. */
final class GitHubReleaseAdapter implements ReleaseAdapter {

	private GitHubReleaseService $service;
	/** @var array{allow_mutable_automatic_updates?:bool,canonical_repository_locator:string,canonical_update_uri:string,installed_package_identity:string,maximum_artifact_bytes:int,network_id:int,php_runtime_version:string,provider_code:string,release_channel:string,source_identity?:string,stable_repository_identity:string,target_type:string,theme_template:string,update_policy:string,wordpress_runtime_version:string} */
	private array $target_binding;

	/**
	 * @internal Selected-runtime GitHub declaration composition.
	 * @param array<string,mixed> $declaration
	 * @param array<string,mixed> $resolved
	 * @param \Closure():array{code:string,headers?:array<string,string>,raw_update_uri?:string} $header_loader
	 * @return array{native:?NativePackageUpdater,code:string}
	 */
	public static function compose_from_declaration(
		array $declaration,
		array $resolved,
		\Closure $header_loader,
		string $identity,
		int $network_id,
		mixed $selected_runtime_state
	): array {
		$locator       = $declaration['repository_locator'];
		$repository_id = $declaration['repository_identity'];
		if ( 1 !== preg_match( '/\\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\\/(?!\\.{1,2}\\z)[A-Za-z0-9_.-]{1,100}\\z/D', $locator ) ) {
			return array(
				'native' => null,
				'code'   => 'repository_locator_invalid',
			);
		}
		if ( 1 !== preg_match( '/\\A[1-9][0-9]{0,18}\\z/D', $repository_id ) ) {
			return array(
				'native' => null,
				'code'   => 'repository_identity_invalid',
			);
		}
		try {
			$uri = \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( 'https://github.com/' . $locator );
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
				? \RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri::canonicalize( $declaration['canonical_update_uri'] )
				: null;
			if ( null === $declared || ! hash_equals( $uri, $declared ) ) {
				return array(
					'native' => null,
					'code'   => 'declaration_invalid',
				);
			}
		}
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
			'provider_code'                   => 'github',
			'release_channel'                 => $declaration['channel'],
			'source_identity'                 => 'builtin:github',
			'stable_repository_identity'      => $repository_id,
			'target_type'                     => $declaration['target_type'],
			'theme_template'                  => '',
			'update_policy'                   => $declaration['update_policy'],
			'wordpress_runtime_version'       => $wordpress_version,
		);
		$resolver       = new GitHubCredentialResolver( $declaration['credential_resolver'] );
		$configuration  = array(
			'installed_directory'        => dirname( $declaration['installed_file'] ),
			'headers'                    => null,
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
			'metadata_name'              => '',
			'offer_update_uri'           => $uri,
			'php_runtime_version'        => $php_version,
			'provider_code'              => 'github',
			'repository_identity'        => $repository_id,
			'repository_locator'         => $locator,
			'staged_package_update_uri'  => $uri,
			'target_type'                => $declaration['target_type'],
			'theme_template'             => '',
			'wordpress_runtime_version'  => $wordpress_version,
		);
		return array(
			'native' => self::register_from_configuration(
				$configuration,
				$target_binding,
				$resolver,
				$GLOBALS['wpdb'],
				$archive_policy,
				null,
				$selected_runtime_state,
				null === $declaration['credential_resolver'],
				$declaration['operation_guard'],
				$declaration['native_mutation_begin'],
				$declaration['native_mutation_complete'],
				$declaration['descriptor_admission'],
				$header_loader,
			),
			'code'   => 'target_composition_failed',
		);
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @param array<string, mixed> $target_binding
	 * @param array<string, mixed> $archive_policy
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
			$adapter = new self( $target_binding, $credentials, $operation_guard, null === $selected_runtime_state ? null : static fn(): ?string => $selected_runtime_state->liveness_code() );
		} catch ( InvalidArgumentException ) {
			return null;
		}
		$updater = NativePackageUpdater::from_configuration( $configuration, $target_binding, $adapter, $wpdb, archive_policy: $archive_policy, validator: $validator, selected_runtime_state: $selected_runtime_state, native_discovery_reuse: $native_discovery_reuse, operation_guard: $operation_guard, native_mutation_begin: $native_mutation_begin, native_mutation_complete: $native_mutation_complete, descriptor_admission: $descriptor_admission, header_loader: $header_loader );
		if ( $updater instanceof NativePackageUpdater ) {
			$updater->register();
		}
		return $updater;
	}

	/** @param array<string, mixed> $target_binding */
	public function __construct(
		array $target_binding,
		?GitHubCredentialResolver $credentials = null,
		?callable $operation_guard = null,
		?callable $liveness_guard = null
	) {
		$facts = NativePackageUpdater::normalize_target_binding( $target_binding );
		if ( null === $facts || 'github' !== $facts['provider_code'] ) {
			throw new InvalidArgumentException( 'The GitHub binding is invalid.' );
		}
		$this->target_binding = $facts;
		$this->service        = new GitHubReleaseService(
			array(
				'canonical_repository_locator' => $facts['canonical_repository_locator'],
				'canonical_update_uri'         => $facts['canonical_update_uri'],
				'maximum_artifact_bytes'       => $facts['maximum_artifact_bytes'],
				'php_runtime_version'          => $facts['php_runtime_version'],
				'release_channel'              => $facts['release_channel'],
				'stable_repository_identity'   => $facts['stable_repository_identity'],
				'target_type'                  => $facts['target_type'],
				'wordpress_runtime_version'    => $facts['wordpress_runtime_version'],
			),
			$credentials,
			liveness_guard: $liveness_guard,
			operation_guard: $operation_guard
		);
	}

	/** @return array<string, mixed> */
	public function list_releases( array $conditional = array() ): array {
		return $this->service->list_releases( $conditional );
	}

	public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
		return $this->service->inspect_installed(
			$this->target_binding['installed_package_identity'],
			$release_identity,
			$expected_tag
		);
	}

	public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
		NativePackageUpdater::assert_descriptor_binding( $descriptor, $this->target_binding );
		return $this->service->acquire_installed( $descriptor );
	}
}
