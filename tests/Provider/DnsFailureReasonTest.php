<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

/** `.invalid` never resolves and `localhost` always does, so these cases need no network. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DnsFailureReasonTest extends TestCase {

	/** @return iterable<string,array{string,list<bool>,?string,int}> */
	public static function url_answer_cases(): iterable {
		yield 'accepted at once' => array( 'https://releases.invalid/demo.zip', array( true, true ), null, 1 );
		yield 'host does not resolve' => array( 'https://releases.invalid/demo.zip', array( false, true ), 'dns_failed', 1 );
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
		$refused = new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		self::assertSame( 'dns_failed', ReleaseDownloadTransport::classify_transport_error( $refused, 'https://releases.invalid/demo.zip' ) );

		$this->answer_url_checks( array( true ) );
		self::assertSame( 'transport_other', ReleaseDownloadTransport::classify_transport_error( $refused, 'https://releases.invalid/demo.zip' ) );
		self::assertSame( 'transport_other', ReleaseDownloadTransport::classify_transport_error( $refused ) );
	}

	public function test_each_request_passes_its_url_on_so_a_failed_lookup_is_named(): void {
		$url = 'https://releases.invalid/releases.json';

		$this->answer_url_checks( array( false ) );
		try {
			( new \ReflectionMethod( ReleaseDownloadTransport::class, 'send_stream_request' ) )->invoke( null, $url, array(), 10, 'demo.zip' );
			self::fail( 'Expected the download to fail.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'dns_failed', $failure->fault['reason'] ?? null );
		}

		$this->answer_url_checks( array( false ) );
		try {
			ReleaseDownloadTransport::request_bounded( $url, array(), 10 );
			self::fail( 'Expected the bounded metadata request to fail.' );
		} catch ( ReleaseFailure $failure ) {
			self::assertSame( 'dns_failed', $failure->fault['reason'] ?? null );
		}
	}

	public function test_a_json_manifest_names_a_failed_lookup_before_and_during_its_request(): void {
		$source = ( require dirname( __DIR__, 2 ) . '/json-manifest.php' )( 'https://releases.invalid/releases.json', array(), null, 'demo', null );
		foreach ( array(
			'before' => array( array( false ), 0 ),
			'during' => array( array( true, false ), 1 ),
		) as $stage => list( $answers, $requests ) ) {
			$this->answer_url_checks( $answers );
			$result = $source['list_releases']( array() );
			self::assertSame( 'dns_failed', $result['fault']['reason'] ?? null, $stage );
			self::assertSame( $requests, $GLOBALS['ran_wp_release_updater_test_url_requests'], $stage );
		}
	}

	public function test_ipv6_only_host_falls_back_to_dns_get_record_instead_of_misreporting_dns_failed(): void {
		$script = sys_get_temp_dir() . '/ran-ipv6-dns-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
namespace RAN\WPReleaseUpdater\V1\Provider {
	function gethostbyname( string $hostname ): string {
		return $hostname;
	}
	function dns_get_record( string $hostname, int $type = DNS_ANY ): array|false {
		$GLOBALS['ran_dns_calls'][] = array( $hostname, $type );
		return $GLOBALS['ran_dns_records'];
	}
}
namespace {
	require $argv[1] . '/tests/bootstrap.php';
	function wp_http_validate_url( string $url ): string|false {
		unset( $url );
		return false;
	}
	$GLOBALS['ran_dns_calls']   = array();
	$GLOBALS['ran_dns_records'] = array( array( 'host' => 'ipv6-only.invalid', 'type' => 'AAAA', 'ipv6' => '2001:db8::1' ) );
	$with_aaaa                  = \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::wordpress_url_refusal( 'https://ipv6-only.invalid/release.zip' );
	$GLOBALS['ran_dns_records'] = array();
	$without_records            = \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::wordpress_url_refusal( 'https://ipv6-only.invalid/release.zip' );
	echo json_encode(
		array(
			'with_aaaa'       => $with_aaaa,
			'without_records' => $without_records,
			'calls'           => $GLOBALS['ran_dns_calls'],
		),
		JSON_THROW_ON_ERROR
	);
}
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess script for IPv6 DNS fallback verification.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated namespaced DNS function seam proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated DNS fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame( 'redirect_blocked', $res['with_aaaa'] );
		self::assertSame( 'dns_failed', $res['without_records'] );
		self::assertSame(
			array(
				array( 'ipv6-only.invalid', DNS_A | DNS_AAAA ),
				array( 'ipv6-only.invalid', DNS_A | DNS_AAAA ),
			),
			$res['calls']
		);
	}

	public function test_all_dns_a_and_aaaa_records_and_ipv4_mapped_ipv6_are_validated_even_when_wordpress_accepts_url(): void {
		$script = sys_get_temp_dir() . '/ran-all-dns-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code   = <<<'PHP'
<?php
declare(strict_types=1);
namespace RAN\WPReleaseUpdater\V1\Provider {
	function gethostbyname( string $hostname ): string { return $GLOBALS['ran_dns_a'] ?? $hostname; }
	function dns_get_record( string $hostname, int $type = DNS_ANY ): array|false { unset( $hostname, $type ); return $GLOBALS['ran_dns_records']; }
}
namespace {
	require $argv[1] . '/tests/bootstrap.php';
	function wp_http_validate_url( string $url ): string|false { return ! array_key_exists( 'ran_url_answers', $GLOBALS ) || true === array_shift( $GLOBALS['ran_url_answers'] ) ? $url : false; }
	$cases = array(
		'dual_stack_loopback_aaaa'   => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'AAAA', 'ipv6' => '::1' ) ),
		'dual_stack_ula_aaaa'        => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'AAAA', 'ipv6' => 'fc00::1' ) ),
		'dual_stack_link_local_aaaa' => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'AAAA', 'ipv6' => 'fe80::1' ) ),
		'dual_stack_mapped_ipv4'     => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'AAAA', 'ipv6' => '::ffff:127.0.0.1' ) ),
		'multi_a_with_private'       => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'A', 'ip' => '169.254.169.254' ) ),
		'dual_stack_public_both'     => array( array( 'type' => 'A', 'ip' => '93.184.216.34' ), array( 'type' => 'AAAA', 'ipv6' => '2606:2800:220:1:248:1893:25c8:1946' ) ),
	);
	$out = array();
	foreach ( $cases as $name => $records ) {
		$GLOBALS['ran_dns_records'] = $records;
		$out[ $name ]               = \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::wordpress_url_refusal( 'https://dual.invalid/release.zip' );
	}
	$retry = static function ( string $url, string $ip, array $recs ): array {
		$GLOBALS['ran_dns_a'] = $ip; $GLOBALS['ran_dns_records'] = $recs; $GLOBALS['ran_url_answers'] = array( false, true );
		return array( \RAN\WPReleaseUpdater\V1\Provider\ReleaseDownloadTransport::wordpress_url_refusal( $url ), count( $GLOBALS['ran_url_answers'] ) );
	};
	list( $out['lookup_recovers'], $out['lookup_unused'] ) = $retry( 'https://dual.invalid/release.zip', '93.184.216.34', array( array( 'type' => 'A', 'ip' => '93.184.216.34' ) ) );
	list( $out['loopback_on_retry'] )                      = $retry( 'https://localhost/release.zip', '127.0.0.1', array( array( 'type' => 'A', 'ip' => '127.0.0.1' ), array( 'type' => 'AAAA', 'ipv6' => '::1' ) ) );
	echo json_encode( $out, JSON_THROW_ON_ERROR );
}
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated subprocess fixture for all-record DNS validation.
		file_put_contents( $script, $code );
		$out    = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated namespaced DNS validation proof.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $out, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated DNS fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $out ) );
		$res = json_decode( implode( "\n", $out ), true, 32, JSON_THROW_ON_ERROR );
		self::assertSame(
			array(
				'dual_stack_loopback_aaaa'   => 'redirect_blocked',
				'dual_stack_ula_aaaa'        => 'redirect_blocked',
				'dual_stack_link_local_aaaa' => 'redirect_blocked',
				'dual_stack_mapped_ipv4'     => 'redirect_blocked',
				'multi_a_with_private'       => 'redirect_blocked',
				'dual_stack_public_both'     => null,
				'lookup_recovers'            => null,
				'lookup_unused'              => 0,
				'loopback_on_retry'          => 'redirect_blocked',
			),
			$res
		);
	}

	/** @param list<bool> $answers */
	private function answer_url_checks( array $answers ): void {
		require_once dirname( __DIR__ ) . '/Support/wordpress-url-check-stubs.php';
		$GLOBALS['ran_wp_release_updater_test_url_answers']  = $answers;
		$GLOBALS['ran_wp_release_updater_test_url_requests'] = 0;
	}
}
