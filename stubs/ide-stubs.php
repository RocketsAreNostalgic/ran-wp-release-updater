<?php

/**
 * Static-analysis and IDE autocomplete stubs for bootstrap.php.
 *
 * Scanned only by IDEs and PHPStan (via stubs/phpstan-extension.neon). Never loaded at runtime.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Stub;

/**
 * Typed view of the anonymous registrar object returned by bootstrap.php.
 */
interface Registrar {

	public function with_operation_guard( callable $guard ): self;

	public function with_native_mutation_callbacks( callable $begin, callable $complete ): self;

	public function with_descriptor_admission( callable $descriptor_admission ): self;

	public function with_allow_mutable_automatic_updates( bool $allow = true ): self;

	public function with_release_source(
		string $source_identity,
		string $web_origin,
		callable $list_releases,
		callable $resolve_release,
		?string $canonical_update_uri = null
	): self;

	public function with_source( object $source, ?string $canonical_update_uri = null ): self;

	/**
	 * @param list<string> $allowed_download_origins
	 */
	public function json_manifest(
		#[\SensitiveParameter] string $manifest_url,
		array $allowed_download_origins = array(),
		#[\SensitiveParameter] ?callable $credentials = null,
		?string $canonical_update_uri = null
	): self;

	/**
	 * @param array<string,string> $icons
	 * @param array<string,string> $banners
	 */
	public function plugin(
		string $plugin_file,
		?string $repository = null,
		?string $repository_id = null,
		?string $provider = null,
		string $channel = 'stable',
		string $update_policy = 'manual',
		#[\SensitiveParameter] ?callable $credentials = null,
		mixed $maximum_artifact_bytes = 52428800,
		bool $show_check_link = true,
		array $icons = array(),
		array $banners = array()
	): TargetHandle;

	public function theme(
		string $stylesheet_file,
		?string $repository = null,
		?string $repository_id = null,
		?string $provider = null,
		string $channel = 'stable',
		string $update_policy = 'manual',
		#[\SensitiveParameter] ?callable $credentials = null,
		mixed $maximum_artifact_bytes = 52428800
	): TargetHandle;

	public function releases(
		string $package_type,
		string $repository,
		string $repository_id,
		?string $provider = null,
		string $channel = 'stable',
		#[\SensitiveParameter] ?callable $credentials = null,
		mixed $maximum_artifact_bytes = 52428800
	): ReleaseSourceHandle;

	public function has_registered_target( string $target_type, string $installed_package_identity ): bool;

	/** @return array<string, mixed> */
	public function diagnostics(): array;
}

/**
 * Typed view of the anonymous target handle returned by Registrar::plugin() and Registrar::theme().
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Static-analysis stub file scanned by stubs/phpstan-extension.neon and never loaded at runtime.
interface TargetHandle {

	public function register(): bool;

	/** @return array<string, mixed> */
	public function status(): array;

	/** @return array<string, mixed> */
	public function diagnostics(): array;

	public function refresh(): bool;
}

/**
 * Typed view of the anonymous release-source handle returned by Registrar::releases().
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Static-analysis stub file scanned by stubs/phpstan-extension.neon and never loaded at runtime.
interface ReleaseSourceHandle {

	/**
	 * @param array{etag?:?string,last_modified?:?string} $conditional
	 * @return array<string, mixed>
	 */
	public function list( array $conditional = array() ): array;

	/** @return array<string, mixed> */
	public function inspect( string $release_id, string $expected_tag ): array;

	/** @return array<string, mixed> */
	public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): array;
}

/**
 * Duck-typed shape expected by Registrar::with_source(); provider classes should not implement this interface at runtime.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Static-analysis stub file scanned by stubs/phpstan-extension.neon and never loaded at runtime.
interface ReleaseSourceObject {

	public function source_identity(): string;

	public function web_origin(): string;

	/**
	 * @param array{etag:?string,last_modified:?string} $conditional
	 * @return array<string, mixed>
	 */
	public function list_releases( array $conditional ): array;

	/** @return array<string, mixed> */
	public function resolve_release( string $release_id, ?string $expected_tag = null ): array;
}
