<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;

/** `.invalid` never resolves and `localhost` always does, so these cases need no network. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DnsFailureReasonTest extends TestCase {

	/** @return iterable<string,array{string,list<bool>,?string,int}> */
	public static function url_answer_cases(): iterable {
		yield 'accepted at once' => array( 'https://releases.invalid/demo.zip', array( true, true ), null, 1 );
		yield 'host does not resolve' => array( 'https://releases.invalid/demo.zip', array( false, true ), 'dns_failed', 1 );
		yield 'lookup recovers' => array( 'https://localhost/demo.zip', array( false, true ), null, 0 );
		yield 'host resolves but WordPress still refuses it' => array( 'https://localhost/demo.zip', array( false, false ), 'redirect_blocked', 0 );
	}

	/** @param list<bool> $answers */
	#[DataProvider( 'url_answer_cases' )]
	public function test_a_failed_lookup_is_told_apart_from_an_unsafe_url( string $url, array $answers, ?string $expected, int $unused_answers ): void {
		$this->answer_url_checks( $answers );

		self::assertSame( $expected, ReleaseDownloadTransport::wordpress_url_refusal( $url ) );
		self::assertCount( $unused_answers, $GLOBALS['ran_wp_release_updater_test_url_answers'] );
	}

	public function test_a_download_reports_the_failed_lookup_and_keeps_the_origin_rule_first(): void {
		$url    = 'https://releases.invalid/demo.zip';
		$reason = null;
		$this->answer_url_checks( array( false ) );
		self::assertNull( ReleaseDownloadTransport::validated_https_url( $url, array( 'https://releases.invalid' ), $reason ) );
		self::assertSame( 'dns_failed', $reason );

		$this->answer_url_checks( array( true ) );
		self::assertNull( ReleaseDownloadTransport::validated_https_url( $url, array( 'https://example.com' ), $reason ) );
		self::assertSame( 'redirect_blocked', $reason );
		self::assertCount( 1, $GLOBALS['ran_wp_release_updater_test_url_answers'] );
	}

	public function test_a_request_wordpress_refused_for_dns_is_not_an_unknown_transport_error(): void {
		$this->answer_url_checks( array( false ) );
		require_once dirname( __DIR__ ) . '/Support/temp-backup-upgrader-stubs.php';
		$refused = new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		self::assertSame( 'dns_failed', ReleaseDownloadTransport::classify_transport_error( $refused, 'https://releases.invalid/demo.zip' ) );

		$this->answer_url_checks( array( true ) );
		self::assertSame( 'transport_other', ReleaseDownloadTransport::classify_transport_error( $refused, 'https://releases.invalid/demo.zip' ) );
		self::assertSame( 'transport_other', ReleaseDownloadTransport::classify_transport_error( $refused ) );
	}

	/** @param list<bool> $answers */
	private function answer_url_checks( array $answers ): void {
		require_once dirname( __DIR__ ) . '/Support/wordpress-url-check-stubs.php';
		$GLOBALS['ran_wp_release_updater_test_url_answers'] = $answers;
	}
}
