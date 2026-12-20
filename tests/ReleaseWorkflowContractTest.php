<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests;

use PHPUnit\Framework\TestCase;

final class ReleaseWorkflowContractTest extends TestCase {

	public function test_shared_profile_a_and_json_version_updater_are_exact(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$workflow = (string) file_get_contents( dirname( __DIR__ ) . '/.github/workflows/release-please.yml' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$ci = (string) file_get_contents( dirname( __DIR__ ) . '/.github/workflows/ci.yml' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$config = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/release-please-config.json' ), true, 512, JSON_THROW_ON_ERROR );

		self::assertStringContainsString( 'workflow_run:', $workflow );
		self::assertStringContainsString( 'workflows: [CI]', $workflow );
		self::assertStringContainsString( 'types: [completed]', $workflow );
		self::assertStringContainsString( 'branches: [main]', $workflow );
		self::assertStringContainsString( 'permissions: {}', $workflow );
		self::assertStringContainsString( 'uses: RocketsAreNostalgic/.github/.github/workflows/release-profile-a.yml@289352e08cdf10b15d07c4e1c890f385afc3d3f5', $workflow );
		self::assertStringContainsString( 'expected-workflow-path: .github/workflows/ci.yml', $workflow );
		self::assertStringContainsString( 'release-pr-head: release-please--branches--main--components--rocketsarenostalgic/wp-release-updater', $workflow );
		foreach ( array( 'actions: write', 'contents: write', 'issues: write', 'pull-requests: write' ) as $permission ) {
			self::assertStringContainsString( $permission, $workflow );
		}
		self::assertArrayNotHasKey( 'skip-github-release', $config );
		self::assertArrayNotHasKey( 'skip-github-release', $config['packages']['.'] );
		self::assertTrue( $config['always-update'] ?? false );
		self::assertStringContainsString( 'actions/setup-node@48b55a011bda9f5d6aeb4c2d9c7362e8dae4041e # v6.4.0', $ci );
		self::assertStringContainsString( "node-version: '24.21.0'", $ci );
		self::assertSame( 'json', $config['packages']['.']['extra-files'][0]['type'] );
		self::assertSame( 'runtime-copy.json', $config['packages']['.']['extra-files'][0]['path'] );
		self::assertSame( '$.package_version', $config['packages']['.']['extra-files'][0]['jsonpath'] );
	}

	public function test_quality_fan_in_requires_every_verification_lane(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$ci = (string) file_get_contents( dirname( __DIR__ ) . '/.github/workflows/ci.yml' );

		$required_needs = <<<'YAML'
  quality:
    if: ${{ always() }}
    needs:
      - baseline
      - javascript
      - mysql-cas
      - windows-portability
      - wordpress-installed-integration
YAML;

		self::assertStringContainsString( $required_needs, $ci );

		foreach (
			array(
				'BASELINE_RESULT: ${{ needs.baseline.result }}' => 'test "$BASELINE_RESULT" = success',
				'JAVASCRIPT_RESULT: ${{ needs.javascript.result }}' => 'test "$JAVASCRIPT_RESULT" = success',
				'MYSQL_CAS_RESULT: ${{ needs.mysql-cas.result }}' => 'test "$MYSQL_CAS_RESULT" = success',
				'WINDOWS_RESULT: ${{ needs.windows-portability.result }}' => 'test "$WINDOWS_RESULT" = success',
				'WORDPRESS_RESULT: ${{ needs.wordpress-installed-integration.result }}' => 'test "$WORDPRESS_RESULT" = success',
			) as $result_binding => $success_guard
		) {
			self::assertStringContainsString( $result_binding, $ci );
			self::assertStringContainsString( $success_guard, $ci );
		}
	}

	public function test_bootstrap_and_archive_contracts_remain_release_safe(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$config = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/release-please-config.json' ), true, 512, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$manifest = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/.release-please-manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$copy = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/runtime-copy.json' ), true, 512, JSON_THROW_ON_ERROR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$changelog = (string) file_get_contents( dirname( __DIR__ ) . '/CHANGELOG.md' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local bytes for repository contract assertions without requiring WordPress filesystem initialization.
		$attributes = (string) file_get_contents( dirname( __DIR__ ) . '/.gitattributes' );

		self::assertMatchesRegularExpression( '/^[a-f0-9]{40}$/', $config['bootstrap-sha'] );
		self::assertSame( '0.1.0-beta.1', $config['packages']['.']['initial-version'] );
		self::assertSame( $manifest['.'], $copy['package_version'] );
		self::assertSame( 1, preg_match( '/^## \[([^\]]+)\]/m', $changelog, $changelog_match ) );
		self::assertSame( $manifest['.'], $changelog_match[1] ?? null );
		foreach ( array( '/.github export-ignore', '/scripts export-ignore', '/tests export-ignore', '/release-please-config.json export-ignore' ) as $rule ) {
			self::assertStringContainsString( $rule, $attributes );
		}
		foreach ( array( '/composer.json export-ignore', '/bootstrap.php export-ignore', '/json-manifest.php export-ignore', '/runtime.php export-ignore', '/src export-ignore', '/stubs export-ignore' ) as $rule ) {
			self::assertStringNotContainsString( $rule, $attributes );
		}
	}
}
