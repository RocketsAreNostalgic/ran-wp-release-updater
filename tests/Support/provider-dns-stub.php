<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

if ( ! function_exists( __NAMESPACE__ . '\\dns_get_record' ) ) {
	/**
	 * Deterministic offline DNS stub for tests that mock WordPress URL validation and HTTP.
	 *
	 * @return list<array<string,string>>
	 */
	function dns_get_record( string $hostname, int $type = DNS_ANY ): array {
		unset( $type );
		if ( str_ends_with( $hostname, '.invalid' ) ) {
			return array();
		}
		return array(
			array(
				'host' => $hostname,
				'type' => 'A',
				'ip'   => 'localhost' === $hostname ? '127.0.0.1' : '93.184.216.34',
			),
		);
	}
}
