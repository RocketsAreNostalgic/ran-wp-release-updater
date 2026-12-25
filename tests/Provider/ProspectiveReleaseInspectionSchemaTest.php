<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;

final class ProspectiveReleaseInspectionSchemaTest extends TestCase {

	public function test_package_root_uses_the_shared_folder_bound_while_main_file_keeps_its_bound(): void {
		foreach ( array(
			100 => true,
			101 => true,
			191 => true,
			192 => false,
		) as $length => $accepted ) {
			$facts                 = $this->facts();
			$facts['package_root'] = str_repeat( 'A', $length );
			try {
				$inspection = ProspectiveReleaseInspection::create( $facts );
				self::assertTrue( $accepted );
				self::assertSame( $facts['package_root'], $inspection->to_array()['package_root'] );
			} catch ( \InvalidArgumentException ) {
				self::assertFalse( $accepted, (string) $length );
			}
		}
		$facts              = $this->facts();
		$facts['main_file'] = str_repeat( 'A', 101 ) . '.php';
		$this->expectException( \InvalidArgumentException::class );
		ProspectiveReleaseInspection::create( $facts );
	}

	public function test_wire_schema_has_fingerprint_last_and_its_digest_binds_every_fact(): void {
		$inspection = ProspectiveReleaseInspection::create( $this->facts() );
		$wire       = $inspection->to_array();
		self::assertSame( 'fingerprint', array_key_last( $wire ) );
		self::assertSame(
			array(
				'artifact_filename',
				'artifact_identity',
				'artifact_sha256',
				'artifact_size',
				'assurance_facts',
				'canonical_update_uri',
				'channel',
				'commit_identity',
				'main_file',
				'maximum_artifact_bytes',
				'package_root',
				'php_runtime_version',
				'provider_code',
				'release_identity',
				'repository_identity',
				'repository_locator',
				'tag',
				'target_type',
				'version',
				'wordpress_runtime_version',
				'fingerprint',
			),
			array_keys( $wire )
		);

		$facts = $this->facts();
		foreach ( $facts as $key => $value ) {
			if ( 'assurance_facts' === $key ) {
				foreach ( $value as $assurance => $bool ) {
					$changed                                  = $facts;
					$changed['assurance_facts'][ $assurance ] = ! $bool;
					if ( 'trusted_digest_source' === $assurance && false === $changed['assurance_facts'][ $assurance ] ) {
						$changed['assurance_facts']['publication_immutable'] = false;
						$changed['assurance_facts']['provenance_verified']   = false;
					}
					self::assertNotSame( $inspection->fingerprint_value(), ProspectiveReleaseInspection::create( $changed )->fingerprint_value(), $assurance );
				}
				continue;
			}
			if ( 'target_type' === $key ) {
				$changed                = $facts;
				$changed['target_type'] = 'theme';
				$changed['main_file']   = 'style.css';
				self::assertNotSame( $inspection->fingerprint_value(), ProspectiveReleaseInspection::create( $changed )->fingerprint_value(), $key );
				continue;
			}
			$changed         = $facts;
			$changed[ $key ] = $this->changed( $key, $value );
			self::assertNotSame( $inspection->fingerprint_value(), ProspectiveReleaseInspection::create( $changed )->fingerprint_value(), $key );
		}

		$reordered                    = array_reverse( $facts, true );
		$reordered['assurance_facts'] = array_reverse( $facts['assurance_facts'], true );
		self::assertSame( $inspection->fingerprint_value(), ProspectiveReleaseInspection::create( $reordered )->fingerprint_value() );
	}

	public function test_create_rejects_malformed_contract_fields(): void {
		$bad_cases = array(
			'version'                   => 'broken',
			'tag'                       => 'bad tag',
			'provider_code'             => 'BAD!',
			'channel'                   => 'nightly',
			'canonical_update_uri'      => 'http://example.com/acme/pkg',
			'artifact_filename'         => 'not-a-zip.tar',
			'php_runtime_version'       => 'invalid',
			'wordpress_runtime_version' => 'invalid',
			'release_identity'          => '',
			'repository_identity'       => '',
			'repository_locator'        => '',
			'artifact_identity'         => '',
		);
		foreach ( $bad_cases as $field => $bad_value ) {
			$facts           = $this->facts();
			$facts[ $field ] = $bad_value;
			try {
				ProspectiveReleaseInspection::create( $facts );
				self::fail( 'Expected InvalidArgumentException for ' . $field );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$facts = $this->facts();
		$facts['assurance_facts']['exact_commit_identity'] = false;
		$facts['commit_identity']                          = "bad\ncommit";
		$this->expectException( \InvalidArgumentException::class );
		ProspectiveReleaseInspection::create( $facts );
	}

	/** @return array<string,mixed> */
	private function facts(): array {
		return array(
			'artifact_filename'         => 'example.zip',
			'artifact_identity'         => '8',
			'artifact_sha256'           => str_repeat( 'a', 64 ),
			'artifact_size'             => 12,
			'assurance_facts'           => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			'canonical_update_uri'      => 'https://github.com/acme/example',
			'channel'                   => 'stable',
			'commit_identity'           => str_repeat( 'b', 40 ),
			'main_file'                 => 'example.php',
			'maximum_artifact_bytes'    => 100,
			'package_root'              => 'example',
			'php_runtime_version'       => '8.2.0',
			'provider_code'             => 'github',
			'release_identity'          => '7',
			'repository_identity'       => '99',
			'repository_locator'        => 'acme/example',
			'tag'                       => 'v1.2.3',
			'target_type'               => 'plugin',
			'version'                   => '1.2.3',
			'wordpress_runtime_version' => '6.8.0',
		);
	}

	private function changed( string $key, mixed $value ): mixed {
		return match ( $key ) {
			'artifact_size' => 13, 'maximum_artifact_bytes' => 101, 'artifact_sha256' => str_repeat( 'c', 64 ), 'channel' => 'prerelease', 'main_file' => 'other.php', 'canonical_update_uri' => 'https://github.com/acme/changed', 'php_runtime_version' => '8.3.0', 'wordpress_runtime_version' => '6.9.0', 'version' => '1.2.4', 'tag' => 'v1.2.4', 'artifact_filename' => 'changed.zip', default => (string) $value . 'x' };
	}
}
