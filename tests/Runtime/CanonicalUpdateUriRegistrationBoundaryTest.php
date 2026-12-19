<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\CanonicalUpdateUri;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Verifies the 500-byte canonical Update URI ceiling and malformed URI/origin rejection at registration.
 */
final class CanonicalUpdateUriRegistrationBoundaryTest extends TestCase {

	private const ORIGIN = 'https://updates.example.test';

	public function test_explicit_canonical_update_uri_boundary_at_500_and_501_bytes(): void {
		$uri_500       = $this->uri_of_length( CanonicalUpdateUri::MAX_URI_BYTES );
		$uri_500_slash = $this->uri_of_length( CanonicalUpdateUri::MAX_URI_BYTES - 1 ) . '/';
		$uri_501       = $this->uri_of_length( CanonicalUpdateUri::MAX_URI_BYTES + 1 );
		$uri_501_slash = $uri_500 . '/';

		self::assertSame( 500, strlen( $uri_500 ) );
		self::assertSame( 500, strlen( $uri_500_slash ) );
		self::assertSame( 501, strlen( $uri_501 ) );
		self::assertSame( 501, strlen( $uri_501_slash ) );

		$target_500        = $this->target_declaration( array( 'canonical_update_uri' => $uri_500 ) );
		$target_500_slash  = $this->target_declaration( array( 'canonical_update_uri' => $uri_500_slash ) );
		$target_501        = $this->target_declaration( array( 'canonical_update_uri' => $uri_501 ) );
		$target_501_slash  = $this->target_declaration( array( 'canonical_update_uri' => $uri_501_slash ) );
		$release_500       = $this->release_declaration( array( 'canonical_update_uri' => $uri_500 ) );
		$release_500_slash = $this->release_declaration( array( 'canonical_update_uri' => $uri_500_slash ) );
		$release_501       = $this->release_declaration( array( 'canonical_update_uri' => $uri_501 ) );
		$release_501_slash = $this->release_declaration( array( 'canonical_update_uri' => $uri_501_slash ) );

		self::assertNull( RequestProtocolValidator::declaration_code( $target_500 ) );
		self::assertNull( RequestProtocolValidator::declaration_code( $target_500_slash ) );
		self::assertSame( 'declaration_invalid', RequestProtocolValidator::declaration_code( $target_501 ) );
		self::assertSame( 'declaration_invalid', RequestProtocolValidator::declaration_code( $target_501_slash ) );
		self::assertNull( RequestProtocolValidator::release_declaration_field( $release_500 ) );
		self::assertNull( RequestProtocolValidator::release_declaration_field( $release_500_slash ) );
		self::assertSame( 'canonical_update_uri', RequestProtocolValidator::release_declaration_field( $release_501 ) );
		self::assertSame( 'canonical_update_uri', RequestProtocolValidator::release_declaration_field( $release_501_slash ) );

		self::assertSame(
			array(
				'web_origin'    => self::ORIGIN,
				'uri'           => $uri_500,
				'invalid_field' => null,
			),
			ReleaseCustodyService::resolve_declaration_uris( $release_500 )
		);
		self::assertSame(
			array(
				'web_origin'    => self::ORIGIN,
				'uri'           => null,
				'invalid_field' => 'canonical_update_uri',
			),
			ReleaseCustodyService::resolve_declaration_uris( $release_501 )
		);

		$broker = new RequestBroker();
		self::assertTrue( $broker->register_target( $target_500 )['accepted'] );
		self::assertSame( 'declaration_invalid', $broker->register_target( $target_501 )['code'] );

		$events         = array();
		$emit           = static function ( string $stage, string $code, string $reason, ?string $detail ) use ( &$events ): void {
			$events[] = array(
				'stage'  => $stage,
				'code'   => $code,
				'reason' => $reason,
				'detail' => $detail,
			);
		};
		$guarded_broker = new RequestBroker( false, null, false, $emit );
		$refused        = $guarded_broker->release_source( $release_501 );
		self::assertFalse( $refused['accepted'] );
		self::assertSame( 'invalid_configuration', $refused['code'] );
		self::assertSame( 'canonical_update_uri', $events[0]['detail'] ?? null );
	}

	public function test_derived_update_uri_boundary_at_500_and_501_bytes_and_short_explicit_override(): void {
		$locator_500 = str_repeat( 'a', CanonicalUpdateUri::MAX_URI_BYTES - strlen( self::ORIGIN ) - 1 );
		$locator_501 = $locator_500 . 'b';
		$locator_512 = str_repeat( 'c', 512 );

		self::assertSame( 500, strlen( self::ORIGIN . '/' . $locator_500 ) );
		self::assertSame( 501, strlen( self::ORIGIN . '/' . $locator_501 ) );

		$target_500  = $this->target_declaration( array( 'repository_locator' => $locator_500 ) );
		$target_501  = $this->target_declaration( array( 'repository_locator' => $locator_501 ) );
		$release_500 = $this->release_declaration( array( 'repository_locator' => $locator_500 ) );
		$release_501 = $this->release_declaration( array( 'repository_locator' => $locator_501 ) );
		$override    = $this->target_declaration(
			array(
				'repository_locator'   => $locator_512,
				'canonical_update_uri' => self::ORIGIN . '/short/pkg',
			)
		);

		self::assertNull( RequestProtocolValidator::declaration_code( $target_500 ) );
		self::assertSame( 'declaration_invalid', RequestProtocolValidator::declaration_code( $target_501 ) );
		self::assertNull( RequestProtocolValidator::declaration_code( $override ) );
		self::assertNull( RequestProtocolValidator::release_declaration_field( $release_500 ) );
		self::assertSame( 'repository_locator', RequestProtocolValidator::release_declaration_field( $release_501 ) );

		self::assertSame(
			array(
				'web_origin'    => self::ORIGIN,
				'uri'           => self::ORIGIN . '/' . $locator_500,
				'invalid_field' => null,
			),
			ReleaseCustodyService::resolve_declaration_uris( $release_500 )
		);
		self::assertSame(
			array(
				'web_origin'    => self::ORIGIN,
				'uri'           => null,
				'invalid_field' => 'repository_locator',
			),
			ReleaseCustodyService::resolve_declaration_uris( $release_501 )
		);

		$broker = new RequestBroker();
		self::assertTrue( $broker->register_target( $target_500 )['accepted'] );
		self::assertSame( 'declaration_invalid', $broker->register_target( $target_501 )['code'] );
	}

	/** @return iterable<string, array{string}> */
	public static function malformed_registration_uris(): iterable {
		yield 'parent dot segment' => array( 'https://updates.example.test/owner/../pkg' );
		yield 'current dot segment' => array( 'https://updates.example.test/owner/./pkg' );
		yield 'trailing dot segment' => array( 'https://updates.example.test/owner/..' );
		yield 'double trailing slash' => array( 'https://updates.example.test/owner/pkg//' );
		yield 'empty segment' => array( 'https://updates.example.test/owner//pkg' );
		yield 'ipv4 literal' => array( 'https://127.0.0.1/owner/pkg' );
		yield 'short ipv4 literal' => array( 'https://127.1/owner/pkg' );
		yield 'hex ipv4 literal' => array( 'https://0x7f000001/owner/pkg' );
		yield 'punycode host' => array( 'https://xn--bcher-kva.example/owner/pkg' );
		yield 'leading hyphen label' => array( 'https://-updates.example.test/owner/pkg' );
		yield 'trailing host dot' => array( 'https://updates.example.test./owner/pkg' );
	}

	#[DataProvider( 'malformed_registration_uris' )]
	public function test_malformed_canonical_update_uris_are_rejected_at_registration( string $uri ): void {
		$target  = $this->target_declaration( array( 'canonical_update_uri' => $uri ) );
		$release = $this->release_declaration( array( 'canonical_update_uri' => $uri ) );

		self::assertSame( 'declaration_invalid', RequestProtocolValidator::declaration_code( $target ) );
		self::assertSame( 'canonical_update_uri', RequestProtocolValidator::release_declaration_field( $release ) );
	}

	/** @return iterable<string, array{string}> */
	public static function malformed_registration_origins(): iterable {
		yield 'ipv4 literal' => array( 'https://127.0.0.1' );
		yield 'short ipv4 literal' => array( 'https://192.1' );
		yield 'hex ipv4 literal' => array( 'https://0x7f000001' );
		yield 'trailing slash' => array( 'https://updates.example.test/' );
		yield 'single label' => array( 'https://localhost' );
		yield 'punycode host' => array( 'https://xn--bcher-kva.example' );
		yield 'leading hyphen label' => array( 'https://-updates.example.test' );
		yield 'trailing host dot' => array( 'https://updates.example.test.' );
	}

	#[DataProvider( 'malformed_registration_origins' )]
	public function test_malformed_web_origins_are_rejected_at_registration( string $origin ): void {
		$source               = $this->source_declaration();
		$source['web_origin'] = $origin;

		$target  = $this->target_declaration( array( 'source' => $source ) );
		$release = $this->release_declaration( array( 'source' => $source ) );

		self::assertSame( 'declaration_invalid', RequestProtocolValidator::declaration_code( $target ) );
		self::assertSame( 'source', RequestProtocolValidator::release_declaration_field( $release ) );
	}

	private function uri_of_length( int $length ): string {
		$prefix = self::ORIGIN . '/';
		return $prefix . str_repeat( 'a', $length - strlen( $prefix ) );
	}

	/** @return array<string, mixed> */
	private function source_declaration(): array {
		return array(
			'identity'        => 'custom-host',
			'web_origin'      => self::ORIGIN,
			'list_releases'   => static fn (): array => array(),
			'resolve_release' => static fn (): array => array(),
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function target_declaration( array $overrides = array() ): array {
		$declaration = array(
			'target_type'              => 'plugin',
			'installed_file'           => '/var/www/wp-content/plugins/demo/demo.php',
			'provider_code'            => 'custom',
			'repository_locator'       => 'owner/demo',
			'repository_identity'      => 'repo-1',
			'channel'                  => 'stable',
			'update_policy'            => 'manual',
			'credential_resolver'      => null,
			'maximum_artifact_bytes'   => 1048576,
			'operation_guard'          => null,
			'native_mutation_begin'    => null,
			'native_mutation_complete' => null,
			'descriptor_admission'     => null,
		);
		if ( array_key_exists( 'canonical_update_uri', $overrides ) ) {
			$declaration['canonical_update_uri'] = $overrides['canonical_update_uri'];
			unset( $overrides['canonical_update_uri'] );
		}
		$declaration['source'] = $overrides['source'] ?? $this->source_declaration();
		unset( $overrides['source'] );

		return array_replace( $declaration, $overrides );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function release_declaration( array $overrides = array() ): array {
		$declaration = array(
			'provider_code'          => 'custom',
			'target_type'            => 'plugin',
			'repository_locator'     => 'owner/demo',
			'repository_identity'    => 'repo-1',
			'channel'                => 'stable',
			'credential_resolver'    => null,
			'maximum_artifact_bytes' => 1048576,
			'operation_guard'        => null,
		);
		if ( array_key_exists( 'canonical_update_uri', $overrides ) ) {
			$declaration['canonical_update_uri'] = $overrides['canonical_update_uri'];
			unset( $overrides['canonical_update_uri'] );
		}
		$declaration['source'] = $overrides['source'] ?? $this->source_declaration();
		unset( $overrides['source'] );

		return array_replace( $declaration, $overrides );
	}
}
