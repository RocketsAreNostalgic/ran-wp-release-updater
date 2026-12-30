<?php
/**
 * Pure one-way fixture builders shared across WordPress updater, conditional ETag, and modal tests.
 *
 * Every method takes plain values in and returns new fixture values out; callers own all
 * test lifecycle state, temporary paths, and global harness resets.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

/**
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 */
final class NativeUpdaterTestFixture {

	public const DEFAULT_IDENTITY = 'package/package.php';
	public const DEFAULT_URI      = 'https://updates.example.test/owner/package';

	/**
	 * All WordPress test-stub and broker global keys owned by the unit test harness.
	 *
	 * @return list<string>
	 */
	public static function test_global_keys(): array {
		return array(
			'ran_wp_release_updater_test_blog_id',
			'ran_wp_release_updater_test_deleted_transients',
			'ran_wp_release_updater_test_doing_action',
			'ran_wp_release_updater_test_filesystem_method',
			'ran_wp_release_updater_test_filesystem_method_calls',
			'ran_wp_release_updater_test_filter_callbacks',
			'ran_wp_release_updater_test_hooks',
			'ran_wp_release_updater_test_observations',
			'ran_wp_release_updater_test_observer_throws',
			'ran_wp_release_updater_test_operation_failure_throws',
			'ran_wp_release_updater_test_operation_failures',
			'ran_wp_release_updater_test_removed_hooks',
			'ran_wp_release_updater_test_set_transient_mode',
			'ran_wp_release_updater_test_set_transients',
			'ran_wp_release_updater_test_site_transients',
			'ran_wp_release_updater_test_transient_filters',
			'ran_wp_release_updater_v1_broker_p16',
		);
	}

	/**
	 * Default values for WordPress transient and filesystem test stub globals.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_transient_globals(): array {
		return array(
			'ran_wp_release_updater_test_deleted_transients' => array(),
			'ran_wp_release_updater_test_site_transients' => array(),
			'ran_wp_release_updater_test_set_transients'  => array(),
			'ran_wp_release_updater_test_transient_filters' => array(),
			'ran_wp_release_updater_test_set_transient_mode' => 'write',
			'ran_wp_release_updater_test_filesystem_method' => 'direct',
		);
	}

	/**
	 * Builds an IdentityDescriptor with sensible plugin defaults and caller overrides.
	 *
	 * @param array<string,mixed> $overrides
	 * @param array<string,bool>  $assurance_overrides
	 */
	public static function descriptor( array $overrides = array(), array $assurance_overrides = array() ): IdentityDescriptor {
		$assurance = array_replace(
			array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			$assurance_overrides
		);
		$facts     = array_replace(
			array(
				'artifact_filename'          => 'package.zip',
				'artifact_identity'          => 'asset:2',
				'artifact_sha256'            => str_repeat( 'a', 64 ),
				'artifact_size'              => 1024,
				'assurance_facts'            => $assurance,
				'canonical_update_uri'       => self::DEFAULT_URI,
				'channel'                    => 'stable',
				'commit_identity'            => 'commit:2',
				'installed_package_identity' => self::DEFAULT_IDENTITY,
				'prerelease'                 => false,
				'provider_code'              => 'neutral',
				'release_identity'           => 'release:2',
				'repository_identity'        => 'repo:1',
				'repository_locator'         => 'owner/package',
				'tag'                        => 'v2.0.0',
				'target_type'                => 'plugin',
				'version'                    => '2.0.0',
			),
			$overrides
		);
		unset( $facts['fingerprint'] );
		return IdentityDescriptor::create( $facts );
	}

	/**
	 * Builds a GitHub-style plugin IdentityDescriptor for PackageDetailsModal proofs.
	 *
	 * @param array<string,mixed> $overrides
	 */
	public static function modal_descriptor( string $identity = 'acme/acme.php', array $overrides = array() ): IdentityDescriptor {
		return self::descriptor(
			array_replace(
				array(
					'artifact_filename'          => 'acme-2.0.0.zip',
					'artifact_identity'          => 'asset-200',
					'artifact_size'              => 2048,
					'canonical_update_uri'       => 'https://github.com/acme/example-plugin',
					'commit_identity'            => str_repeat( 'b', 40 ),
					'installed_package_identity' => $identity,
					'provider_code'              => 'github',
					'release_identity'           => 'rel-200',
					'repository_identity'        => '123456789',
					'repository_locator'         => 'acme/example-plugin',
				),
				$overrides
			),
			array( 'provenance_verified' => false )
		);
	}

	/**
	 * Clones an IdentityDescriptor with overridden facts and/or assurance flags.
	 *
	 * @param array<string,mixed> $overrides
	 * @param array<string,bool>  $assurance_overrides
	 */
	public static function with_facts(
		IdentityDescriptor $descriptor,
		array $overrides = array(),
		array $assurance_overrides = array()
	): IdentityDescriptor {
		$facts = $descriptor->to_array();
		unset( $facts['fingerprint'] );
		if ( array() !== $assurance_overrides ) {
			$facts['assurance_facts'] = array_replace( $facts['assurance_facts'], $assurance_overrides );
		}
		return IdentityDescriptor::create( array_replace( $facts, $overrides ) );
	}

	/** @return array{release_identity:string,tag:string,version:string} */
	public static function candidate( IdentityDescriptor $descriptor ): array {
		$facts = $descriptor->to_array();
		return array(
			'release_identity' => $facts['release_identity'],
			'tag'              => $facts['tag'],
			'version'          => $facts['version'],
		);
	}

	/** @return array{release_identity:string,tag:string,version:string} */
	public static function candidate_entry( string $release_identity, string $tag, string $version ): array {
		return array(
			'release_identity' => $release_identity,
			'tag'              => $tag,
			'version'          => $version,
		);
	}

	/**
	 * Builds a provider list_releases() response payload.
	 *
	 * @param list<array<string,mixed>> $candidates
	 * @return array<string,mixed>
	 */
	public static function list_response(
		array $candidates = array(),
		bool $not_modified = false,
		bool $search_exhausted = false,
		?string $etag = null
	): array {
		$response = array(
			'candidates'       => $candidates,
			'not_modified'     => $not_modified,
			'search_exhausted' => $search_exhausted,
		);
		if ( null !== $etag ) {
			$response['conditional'] = array( 'etag' => $etag );
		}
		return $response;
	}

	/**
	 * Builds a NativePackageUpdater configuration array.
	 *
	 * @param array<string,mixed> $overrides
	 * @param array<string,mixed> $header_overrides
	 * @return array<string,mixed>
	 */
	public static function config( array $overrides = array(), array $header_overrides = array() ): array {
		$uri     = is_string( $overrides['update_uri'] ?? null ) ? $overrides['update_uri'] : self::DEFAULT_URI;
		$headers = array_replace(
			array(
				'Author'      => 'A',
				'Description' => 'D',
				'Name'        => 'Package',
				'PluginURI'   => $uri,
				'RequiresPHP' => '8.2',
				'RequiresWP'  => '6.8',
				'UpdateURI'   => $uri,
				'Version'     => '1.0.0',
			),
			$header_overrides
		);
		return array_replace(
			array(
				'installed_directory'        => '/tmp/package',
				'headers'                    => $headers,
				'installed_package_identity' => self::DEFAULT_IDENTITY,
				'policy'                     => 'manual',
				'target_type'                => 'plugin',
				'update_uri'                 => $uri,
			),
			$overrides
		);
	}

	/**
	 * Builds a normalized NativePackageUpdater target binding array.
	 *
	 * @param array<string,mixed> $overrides
	 * @return TargetBinding
	 */
	public static function binding( array $overrides = array() ): array {
		$binding = NativePackageUpdater::normalize_target_binding(
			array_replace(
				array(
					'canonical_repository_locator' => 'owner/package',
					'canonical_update_uri'         => self::DEFAULT_URI,
					'installed_package_identity'   => self::DEFAULT_IDENTITY,
					'maximum_artifact_bytes'       => 52428800,
					'network_id'                   => 1,
					'php_runtime_version'          => '8.2',
					'provider_code'                => 'neutral',
					'release_channel'              => 'stable',
					'stable_repository_identity'   => 'repo:1',
					'target_type'                  => 'plugin',
					'theme_template'               => '',
					'update_policy'                => 'manual',
					'wordpress_runtime_version'    => '6.8',
				),
				$overrides
			)
		);
		if ( null === $binding ) {
			throw new \InvalidArgumentException( 'Invalid test target binding overrides.' );
		}
		return $binding;
	}

	/**
	 * Builds a NativePackageUpdater archive verification policy array.
	 *
	 * @param array<string,int|string> $overrides
	 * @return array<string,int|string>
	 */
	public static function policy( array $overrides = array() ): array {
		return array_replace(
			array(
				'archive_root'               => 'package',
				'canonical_update_uri'       => self::DEFAULT_URI,
				'header_file'                => 'package.php',
				'installed_package_identity' => self::DEFAULT_IDENTITY,
				'maximum_artifact_bytes'     => 52428800,
				'metadata_name'              => 'Package',
				'php_runtime_version'        => '8.2',
				'provider_code'              => 'neutral',
				'repository_identity'        => 'repo:1',
				'repository_locator'         => 'owner/package',
				'target_type'                => 'plugin',
				'theme_template'             => '',
				'wordpress_runtime_version'  => '6.8',
			),
			$overrides
		);
	}

	/**
	 * Builds the transient filter callback map for one or more updaters.
	 *
	 * @return array<string,list<callable>>
	 */
	public static function transient_filters( string $transient, NativePackageUpdater ...$updaters ): array {
		$cached = array();
		$store  = array();
		foreach ( $updaters as $updater ) {
			$cached[] = static fn ( mixed $value ): mixed => $updater->filter_cached_update( $value );
			$store[]  = static fn ( mixed $value ): mixed => $updater->filter_store_update( $value );
		}
		return array(
			'site_transient_' . $transient         => $cached,
			'pre_set_site_transient_' . $transient => $store,
		);
	}

	/**
	 * Builds a single conditional ETag sidecar entry.
	 *
	 * @return array{etag:string,binding_hash:string,installed:string,offer_fingerprint:?string,runtime_version:string}
	 */
	public static function conditional_entry(
		string $etag,
		string $binding_hash,
		string $installed = '1.0.0',
		?string $offer_fingerprint = null,
		?string $runtime_version = null
	): array {
		return array(
			'etag'              => $etag,
			'binding_hash'      => $binding_hash,
			'installed'         => $installed,
			'offer_fingerprint' => $offer_fingerprint,
			'runtime_version'   => $runtime_version ?? NativeOfferProjection::packaged_runtime_version(),
		);
	}

	/**
	 * Builds a minimal package header map passed to filter_update().
	 *
	 * @param array<string,string> $extra
	 * @return array<string,string>
	 */
	public static function package_data( string $version = '1.0.0', string $update_uri = self::DEFAULT_URI, array $extra = array() ): array {
		return array_replace(
			array(
				'Version'   => $version,
				'UpdateURI' => $update_uri,
			),
			$extra
		);
	}

	/**
	 * Builds a stdClass update transient fixture with optional response, checked, and sidecar properties.
	 *
	 * @param array<string,mixed>  $response
	 * @param array<string,string> $checked
	 * @param array<string,mixed>  $extra
	 */
	public static function transient_object( array $response = array(), array $checked = array(), array $extra = array() ): \stdClass {
		return (object) array_replace(
			array(
				'checked'   => $checked,
				'response'  => $response,
				'no_update' => array(),
			),
			$extra
		);
	}
}
