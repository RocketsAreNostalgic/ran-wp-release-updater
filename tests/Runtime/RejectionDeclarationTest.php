<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseService;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

final class RejectionDeclarationTest extends TestCase {

	/** @return array<string,mixed> */
	private function declaration(): array {
		return array(
			'provider_code'          => 'github',
			'target_type'            => 'plugin',
			'repository_locator'     => 'acme/example',
			'repository_identity'    => '99',
			'channel'                => 'stable',
			'credential_resolver'    => null,
			'maximum_artifact_bytes' => 52428800,
			'operation_guard'        => null,
		);
	}

	/** @return array<string,array{mixed}> */
	public static function flag_provider(): array {
		return array(
			'true'   => array( true ),
			'false'  => array( false ),
			'one'    => array( 1 ),
			'string' => array( 'true' ),
			'null'   => array( null ),
		);
	}

	public function test_an_absent_flag_is_accepted(): void {
		self::assertNull( RequestProtocolValidator::release_declaration_code( $this->declaration() ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'flag_provider' )]
	public function test_the_broker_validator_rejects_retired_rejection_reasons_key( mixed $flag ): void {
		$declaration                      = $this->declaration();
		$declaration['rejection_reasons'] = $flag;
		self::assertSame( 'invalid_configuration', RequestProtocolValidator::release_declaration_code( $declaration ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'flag_provider' )]
	public function test_the_github_composition_rejects_retired_rejection_reasons_key( mixed $flag ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Seed the WordPress version consumed by the composition under test.
		$GLOBALS['wp_version']            = '6.8.0';
		$declaration                      = $this->declaration();
		$declaration['rejection_reasons'] = $flag;
		$state                            = ( new \ReflectionClass( SelectedRuntimeState::class ) )->newInstanceWithoutConstructor();
		$this->expectException( \InvalidArgumentException::class );
		GitHubReleaseService::from_release_declaration( $declaration, $state );
	}
}
