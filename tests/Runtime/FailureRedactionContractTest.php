<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseSource;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/** Proves Class A withheld facts (exception text, URLs, tokens, paths, OS errors) never leave ReleaseFailure or ReleaseSource. */
final class FailureRedactionContractTest extends TestCase {

	/** @return array<string,array{string}> */
	public static function hostile_failure_payloads(): array {
		return array(
			'github pat'           => array( 'ghp_1234567890abcdefghijklmnopqrstuvwx' ),
			'authorization header' => array( 'Authorization: Bearer secretTokenValue99' ),
			'signed url'           => array( 'https://user:pass@objects.githubusercontent.com/private/pkg.zip?X-Amz-Signature=abcdef0123456789' ),
			'sha256 digest'        => array( 'sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef' ),
			'absolute wp path'     => array( '/var/www/site/wp-content/plugins/private-plugin/private-plugin.php' ),
			'os errno warning'     => array( 'fopen(/var/www/private/package.zip): Failed to open stream: Permission denied (errno=13)' ),
			'html markup'          => array( '<script>alert("xss")</script>' ),
		);
	}

	#[DataProvider( 'hostile_failure_payloads' )]
	public function test_release_failure_and_release_source_never_leak_hostile_exception_text( string $hostile ): void {
		$previous = new \RuntimeException( 'Upstream failed: ' . $hostile );
		$failure  = new ReleaseFailure(
			'package_incompatible',
			null,
			'complete',
			$previous,
			'tag_not_version',
			$hostile,
			array(),
			array(
				'reason' => 'http_5xx',
				'detail' => $hostile,
			)
		);

		self::assertSame( 'Release operation failed.', $failure->getMessage() );
		self::assertSame( 'tag_not_version', $failure->rejection_reason );
		self::assertNull( $failure->rejection_detail );
		self::assertIsArray( $failure->fault );
		self::assertNull( $failure->fault['detail'] );

		if ( ! defined( 'FS_METHOD' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Supply the WordPress FS_METHOD constant so ReleaseSource inspect() and acquire() pass the direct-filesystem gate.
			define( 'FS_METHOD', 'direct' );
		}
		$state  = new SelectedRuntimeState();
		$broker = new RequestBroker( false, $state );
		$state->bind( $broker );
		( new \ReflectionProperty( $broker, 'state' ) )->setValue( $broker, 'active' );
		$previous_broker                             = $GLOBALS['ran_wp_release_updater_v1_broker'] ?? null;
		$previous_fs_method                          = $GLOBALS['ran_wp_release_updater_test_filesystem_method'] ?? null;
		$had_previous_broker                         = array_key_exists( 'ran_wp_release_updater_v1_broker', $GLOBALS );
		$had_previous_fs                             = array_key_exists( 'ran_wp_release_updater_test_filesystem_method', $GLOBALS );
		$GLOBALS['ran_wp_release_updater_v1_broker'] = $broker;
		$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = 'direct';

		try {
			foreach ( array(
				array( $failure, 'package_incompatible' ),
				array( $previous, 'operation_failed' ),
			) as list( $throwable, $expected_code ) ) {
				$service = new class( $throwable ) {
					public int $calls = 0;

					public function __construct( private \Throwable $error ) {}

					/** @param array<string,mixed> $conditional */
					public function list( array $conditional = array(), bool $asset_binding = false ): never {
						unset( $conditional, $asset_binding );
						++$this->calls;
						throw $this->error;
					}

					public function inspect( string $release_id, string $expected_tag ): never {
						unset( $release_id, $expected_tag );
						++$this->calls;
						throw $this->error;
					}

					public function acquire( string $release_id, string $expected_tag, ?string $expected_fingerprint = null ): never {
						unset( $release_id, $expected_tag, $expected_fingerprint );
						++$this->calls;
						throw $this->error;
					}
				};
				foreach ( array( false, true ) as $report_rejection ) {
					$source = new ReleaseSource( $service, $state, $report_rejection );
					foreach ( array(
						$source->list(),
						$source->inspect( 'release:1', 'v1.0.0' ),
						$source->acquire( 'release:1', 'v1.0.0' ),
					) as $envelope ) {
						self::assertFalse( $envelope['ok'] );
						self::assertSame( $expected_code, $envelope['code'] );
						if ( $report_rejection && $throwable instanceof ReleaseFailure ) {
							self::assertSame(
								array(
									array(
										'reason' => 'tag_not_version',
										'detail' => null,
									),
								),
								$envelope['rejections']
							);
						}
						self::assert_value_excludes_string( $envelope, $hostile );
					}
				}
				self::assertSame( 6, $service->calls );
			}
		} finally {
			if ( $had_previous_broker ) {
				$GLOBALS['ran_wp_release_updater_v1_broker'] = $previous_broker;
			} else {
				unset( $GLOBALS['ran_wp_release_updater_v1_broker'] );
			}
			if ( $had_previous_fs ) {
				$GLOBALS['ran_wp_release_updater_test_filesystem_method'] = $previous_fs_method;
			} else {
				unset( $GLOBALS['ran_wp_release_updater_test_filesystem_method'] );
			}
		}
	}

	private static function assert_value_excludes_string( mixed $value, string $needle ): void {
		if ( is_string( $value ) ) {
			self::assertStringNotContainsString( $needle, $value );
			return;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) ) {
					self::assertStringNotContainsString( $needle, $key );
				}
				self::assert_value_excludes_string( $item, $needle );
			}
			return;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $item ) {
				self::assertStringNotContainsString( $needle, $key );
				self::assert_value_excludes_string( $item, $needle );
			}
		}
	}
}
