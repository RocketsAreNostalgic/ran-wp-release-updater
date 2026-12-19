<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\ProspectiveReleaseInspection;

final class ReleaseSourceSchemaTest extends TestCase {

	public function test_public_handle_fails_closed_for_malformed_same_protocol_results(): void {
		foreach ( $this->malformed_results() as $name => [$operation, $result] ) {
			$projection = $this->projection( $operation, $result );
			self::assertSame( 'runtime_unavailable', $projection['code'], $name );
			self::assertNull( $projection['value'], $name );
		}
	}

	public function test_inspection_fixture_is_exact_and_fingerprint_last(): void {
		$inspection = ProspectiveReleaseInspection::create( $this->facts() )->to_array();
		self::assertSame( 'fingerprint', array_key_last( $inspection ) );
		self::assertArrayNotHasKey( 'path', $inspection );
		self::assertArrayNotHasKey( 'provider_payload', $inspection );
	}

	public function test_public_inspection_accepts_shared_folder_lengths_and_keeps_file_limits(): void {
		foreach ( array( 100, 101, 191 ) as $length ) {
			$facts                 = $this->facts();
			$facts['package_root'] = str_repeat( 'A', $length );
			$value                 = ProspectiveReleaseInspection::create( $facts )->to_array();
			$result                = $this->projection( 'inspect', $this->envelope( 'release_inspected', $value, 'complete' ) );
			self::assertSame( 'release_inspected', $result['code'], (string) $length );
			self::assertSame( $facts['package_root'], $result['value']['package_root'] );
		}
		foreach ( array(
			'package_root' => str_repeat( 'A', 192 ),
			'main_file'    => str_repeat( 'A', 101 ) . '.php',
		) as $key => $oversized ) {
			$value = ProspectiveReleaseInspection::create( $this->facts() )->to_array();
			unset( $value['fingerprint'] );
			$value[ $key ] = $oversized;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Bind every malformed fixture fact so the length guard, not an unrelated fingerprint mismatch, must reject it.
			$value['fingerprint'] = 'v2:' . hash( 'sha256', json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			self::assertSame( 'runtime_unavailable', $this->projection( 'inspect', $this->envelope( 'release_inspected', $value, 'complete' ) )['code'] );
		}
	}

	public function test_activated_synthetic_callback_can_return_the_exact_valid_listing_shape(): void {
		$result = $this->projection(
			'list',
			$this->envelope(
				'releases_listed',
				array(
					'candidates'       => array(),
					'conditional'      => array(
						'etag'          => null,
						'last_modified' => null,
					),
					'diagnostics'      => array(
						'scanned_count' => 1,
						'dropped_count' => 1,
						'drops'         => array(
							array(
								'release_identity' => '4',
								'tag'              => '1.2.3',
								'reason'           => 'release_draft',
							),
						),
						'truncated'     => false,
					),
					'not_modified'     => false,
					'rate_limit'       => array(
						'limited'     => false,
						'remaining'   => null,
						'reset_at'    => null,
						'retry_after' => 0,
					),
					'search_exhausted' => true,
				),
				'not_applicable'
			)
		);
		self::assertSame( 'releases_listed', $result['code'] );
		self::assertTrue( $result['ok'] );
		self::assertSame( 'release_draft', $result['value']['diagnostics']['drops'][0]['reason'] );
	}

	public function test_listing_rejects_unbounded_or_unscreened_diagnostic_values(): void {
		$sample  = array(
			'release_identity' => '4',
			'tag'              => 'v1.2.3',
			'reason'           => 'release_draft',
		);
		$report  = array(
			'scanned_count' => 1,
			'dropped_count' => 1,
			'drops'         => array( $sample ),
			'truncated'     => false,
		);
		$invalid = array(
			$report + array( 'message' => 'withheld' ),
			array_replace( $report, array( 'scanned_count' => -1 ) ),
			array_replace( $report, array( 'dropped_count' => 2 ) ),
			array_replace( $report, array( 'truncated' => true ) ),
			array_replace( $report, array( 'drops' => array_fill( 0, 9, $sample ) ) ),
		);
		foreach ( array( array( 'tag' => 'secret_orchid' ), array( 'tag' => str_repeat( 'x-', 60 ) . 'x' ), array( 'release_identity' => 'secret_orchid' ), array( 'reason' => 'unknown' ), array( 'message' => 'withheld' ) ) as $change ) {
			$invalid[] = array_replace( $report, array( 'drops' => array( array_replace( $sample, $change ) ) ) );
		}
		foreach ( $invalid as $diagnostics ) {
			$value = array(
				'candidates'       => array(),
				'conditional'      => array(
					'etag'          => null,
					'last_modified' => null,
				),
				'not_modified'     => false,
				'rate_limit'       => array(
					'limited'     => false,
					'remaining'   => null,
					'reset_at'    => null,
					'retry_after' => 0,
				),
				'search_exhausted' => false,
				'diagnostics'      => $diagnostics,
			);
			ksort( $value );
			self::assertSame( 'runtime_unavailable', $this->projection( 'list', $this->envelope( 'releases_listed', $value, 'not_applicable' ) )['code'] );
		}

		$large_value = array(
			'candidates'       => array(),
			'conditional'      => array(
				'etag'          => null,
				'last_modified' => null,
			),
			'diagnostics'      => array(
				'scanned_count' => 45,
				'dropped_count' => 10,
				'drops'         => array_fill( 0, 8, $sample ),
				'truncated'     => true,
			),
			'not_modified'     => false,
			'rate_limit'       => array(
				'limited'     => false,
				'remaining'   => null,
				'reset_at'    => null,
				'retry_after' => 0,
			),
			'search_exhausted' => false,
		);
		$large       = $this->projection( 'list', $this->envelope( 'releases_listed', $large_value, 'not_applicable' ) );
		self::assertSame( 'releases_listed', $large['code'] );
		self::assertTrue( $large['ok'] );
		self::assertSame( 45, $large['value']['diagnostics']['scanned_count'] );
		self::assertTrue( $large['value']['diagnostics']['truncated'] );
	}

	public function test_failure_cleanup_combinations_are_operation_scoped(): void {
		$invalid = array(
			'ok'             => false,
			'code'           => 'invalid_configuration',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'complete',
		);
		self::assertSame( 'runtime_unavailable', $this->projection( 'inspect', $invalid )['code'] );
		$repository = array(
			'ok'             => false,
			'code'           => 'repository_access_unavailable',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'complete',
		);
		$result     = $this->projection( 'inspect', $repository );
		self::assertSame( 'repository_access_unavailable', $result['code'] );
		self::assertSame( 'complete', $result['cleanup_status'] );

		$identity_changed = array(
			'ok'             => false,
			'code'           => 'repository_identity_changed',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'not_applicable',
		);
		$identity_result  = $this->projection( 'inspect', $identity_changed );
		self::assertSame( 'repository_identity_changed', $identity_result['code'] );
		self::assertSame( 'not_applicable', $identity_result['cleanup_status'] );
		self::assertSame( 'runtime_unavailable', $this->projection( 'inspect', array_replace( $identity_changed, array( 'retry_after' => 10 ) ) )['code'] );
	}

	public function test_malformed_acquisition_cleans_the_real_owned_artifact_before_return(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array(
			'nested' => 'runtime_unavailable',
			'outer'  => 'operation_failed',
		) as $mutation => $expected_code ) {
			$directory = $root . '/.workspaces/p0.3/php-tmp/schema-artifact-' . bin2hex( random_bytes( 6 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			self::assertTrue( mkdir( $directory, 0700, true ) );
			$file   = $directory . '/proof.php';
			$script = '<?php define("FS_METHOD","direct");$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wpdb"]=new stdClass();function add_action(string $h,mixed $c,int $p=10,int $a=1):void{}function add_filter(string $h,mixed $c,int $p=10,int $a=1):void{}'
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$root=' . var_export( $root, true ) . ';$mutation=' . var_export( $mutation, true ) . ';$dir=' . var_export( $directory, true ) . ';$path=$dir."/owned.zip";file_put_contents($path,"owned");chmod($path,0600);$stat=lstat($path);$registrar=require $root."/bootstrap.php";$broker=$GLOBALS["ran_wp_release_updater_v1_broker"];$broker->activate(["php_version"=>PHP_VERSION,"runtime_protocol"=>13,"wordpress_version"=>"6.8.0"]);$state=(new ReflectionProperty($broker,"selected_runtime_state"))->getValue($broker);$artifact=new \\RAN\\WPReleaseUpdater\\V1\\Archive\\TemporaryArtifact($path,hash_file("sha256",$path),["dev"=>$stat["dev"],"ino"=>$stat["ino"],"mode"=>$stat["mode"],"nlink"=>$stat["nlink"],"uid"=>$stat["uid"],"gid"=>$stat["gid"],"size"=>$stat["size"],"mtime"=>$stat["mtime"],"ctime"=>$stat["ctime"]]);$facts=' . var_export( ProspectiveReleaseInspection::create( $this->facts() )->to_array(), true ) . ';$payload=["inspection"=>$facts,"artifact"=>$artifact];if("nested"===$mutation){$payload["inspection"]["extra"]=true;}else{$payload["extra"]=true;}$calls=0;$service=new class($payload,$calls){public function __construct(private array $payload,private int &$calls){}public function acquire(string $a,string $b,string $c):array{$this->calls++;return $this->payload;}};$real=new \\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseSource($service,$state);$public=$registrar->releases("github","plugin","acme/example","99");(new ReflectionProperty($public,"selected"))->setValue($public,$real);$result=$public->acquire("7","v1.2.3",$facts["fingerprint"]);echo json_encode(["result"=>$result,"calls"=>$calls,"exists"=>file_exists($path)]);';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
			file_put_contents( $file, $script );
			$output = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
			exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $root . '/.workspaces/p0.3/php-tmp' ) . ' ' . escapeshellarg( $file ), $output, $status );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@unlink( $file );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
			@rmdir( $directory );
			self::assertSame( 0, $status, implode( "\n", $output ) );
			$result = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( 1, $result['calls'] );
			self::assertSame( $expected_code, $result['result']['code'] );
			self::assertSame( 'complete', $result['result']['cleanup_status'] );
			self::assertFalse( $result['exists'] );
		}
	}

	/** @return array<string,array{string,array<string,mixed>}> */
	private function malformed_results(): array {
		$inspection    = ProspectiveReleaseInspection::create( $this->facts() )->to_array();
		$short_version = $inspection;
		unset( $short_version['fingerprint'] );
		$short_version['version'] = '1.2';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		$short_version['fingerprint'] = 'v2:' . hash( 'sha256', json_encode( $short_version, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		return array(
			'package-version-short'         => array( 'inspect', $this->envelope( 'release_inspected', $short_version, 'complete' ) ),
			'changed-without-proof-cleanup' => array(
				'acquire',
				array(
					'ok'             => false,
					'code'           => 'release_changed',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
				),
			),
			'extra-listing-path'            => array(
				'list',
				$this->envelope(
					'releases_listed',
					array(
						'candidates'       => array(),
						'conditional'      => array(
							'etag'          => null,
							'last_modified' => null,
						),
						'diagnostics'      => null,
						'not_modified'     => false,
						'rate_limit'       => array(
							'limited'     => false,
							'remaining'   => null,
							'reset_at'    => null,
							'retry_after' => 0,
						),
						'search_exhausted' => true,
						'secret_path'      => '/private',
					),
					'not_applicable'
				),
			),
			'provider-payload'              => array( 'inspect', $this->envelope( 'release_inspected', array_merge( $inspection, array( 'provider_payload' => array( 'token' => 'never-exported' ) ) ), 'complete' ) ),
			'wrong-primitive'               => array( 'list', $this->envelope( 'releases_listed', 'not-an-array', 'not_applicable' ) ),
			'operation-code-mismatch'       => array( 'inspect', $this->envelope( 'releases_listed', $inspection, 'not_applicable' ) ),
			'invalid-cleanup'               => array( 'inspect', $this->envelope( 'release_inspected', $inspection, 'retained' ) ),
			'invalid-utf8'                  => array( 'inspect', $this->envelope( 'release_inspected', array_replace( $inspection, array( 'package_root' => "\xB1" ) ), 'complete' ) ),
		);
	}

	public function test_known_rejection_is_built_by_the_selected_runtime_without_an_autoloader(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.workspaces/p0.3/php-tmp' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			mkdir( $root . '/.workspaces/p0.3/php-tmp', 0700, true );
		}
		$file   = $root . '/.workspaces/p0.3/php-tmp/rejection-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$script = '<?php define("FS_METHOD","direct");$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wpdb"]=new stdClass();'
			. 'function add_action(string $h,mixed $c,int $p=10,int $a=1):void{} function add_filter(string $h,mixed $c,int $p=10,int $a=1):void{} '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a controlled fixture path as a PHP literal for the isolated child script; this is not debug output.
			. '$registrar=require ' . var_export( $root . '/bootstrap.php', true ) . ';'
			. '$activation=$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(["php_version"=>PHP_VERSION,"runtime_protocol"=>13,"wordpress_version"=>"6.8.0"]);'
			. '$failure=\\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure::rejected("header_invalid","Version");'
			. 'echo json_encode([$activation["loaded"],$failure->rejection_reason,$failure->rejection_detail,$failure->rejections]);';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $script );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $root . '/.workspaces/p0.3/php-tmp' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		@unlink( $file );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		self::assertSame( '[true,"header_invalid","Version",[{"reason":"header_invalid","detail":"Version"}]]', implode( "\n", $output ) );
	}

	public function test_rejections_keep_their_contract_without_an_autoloader_whether_or_not_a_source_opts_in(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.workspaces/p0.3/php-tmp' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			mkdir( $root . '/.workspaces/p0.3/php-tmp', 0700, true );
		}
		$file   = $root . '/.workspaces/p0.3/php-tmp/noautoload-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$script = '<?php define("FS_METHOD","direct");$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wpdb"]=new stdClass();'
			. 'function add_action(string $h,mixed $c,int $p=10,int $a=1):void{} function add_filter(string $h,mixed $c,int $p=10,int $a=1):void{} '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a controlled fixture path as a PHP literal for the isolated child script; this is not debug output.
			. '$registrar=require ' . var_export( $root . '/bootstrap.php', true ) . ';'
			. '$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(["php_version"=>PHP_VERSION,"runtime_protocol"=>13,"wordpress_version"=>"6.8.0"]);'
			. '$out=[];foreach([false,true] as $opt){$source=$registrar->releases("github","plugin","acme/example","99","stable",null,52428800,$opt);$source->list();'
			. '$selected=(new ReflectionProperty($source,"selected"))->getValue($source);'
			. '(new ReflectionProperty($selected,"service"))->setValue($selected,new class{public function inspect(string $i,string $t):array{throw \\RAN\\WPReleaseUpdater\\V1\\Runtime\\ReleaseFailure::rejected_all([["reason"=>"header_update_uri_mismatch","detail"=>"https://github.com/acme/other"],["reason"=>"header_version_mismatch","detail"=>"found 1.2.0, expected 1.2.3"]]);}});'
			. '$out[]=$source->inspect("7","v1.2.3");}'
			. 'echo json_encode($out);';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $script );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $root . '/.workspaces/p0.3/php-tmp' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		@unlink( $file );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$results = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'package_incompatible', $results[0]['code'] );
		self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ), array_keys( $results[0] ) );
		self::assertSame( 'package_incompatible', $results[1]['code'] );
		self::assertSame(
			array(
				array(
					'reason' => 'header_update_uri_mismatch',
					'detail' => 'https://github.com/acme/other',
				),
				array(
					'reason' => 'header_version_mismatch',
					'detail' => 'found 1.2.0, expected 1.2.3',
				),
			),
			$results[1]['rejections']
		);
	}

	public function test_a_new_bootstrap_treats_an_older_broker_refusing_the_declaration_as_a_plain_failure(): void {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.workspaces/p0.3/php-tmp' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			mkdir( $root . '/.workspaces/p0.3/php-tmp', 0700, true );
		}
		$file   = $root . '/.workspaces/p0.3/php-tmp/oldbroker-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$script = '<?php define("FS_METHOD","direct");$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wpdb"]=new stdClass();'
			. 'function add_action(string $h,mixed $c,int $p=10,int $a=1):void{} function add_filter(string $h,mixed $c,int $p=10,int $a=1):void{} '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a controlled fixture path as a PHP literal for the isolated child script; this is not debug output.
			. '$registrar=require ' . var_export( $root . '/bootstrap.php', true ) . ';'
			. '$GLOBALS["ran_wp_release_updater_v1_broker"]->activate(["php_version"=>PHP_VERSION,"runtime_protocol"=>13,"wordpress_version"=>"6.8.0"]);'
			. '$source=$registrar->releases("github","plugin","acme/example","99","stable",null,52428800,true);'
			. '$old=new class{public function release_source(array $d):array{return ["accepted"=>false,"code"=>9===count($d)?"invalid_configuration":"release_source_ready","source_handle"=>null];} public function diagnostics():array{return ["state"=>"active"];}};'
			. '(new ReflectionProperty($source,"broker"))->setValue($source,$old);'
			. '$first=$source->inspect("7","v1.2.3");$second=$source->inspect("7","v1.2.3");echo json_encode([$first,$second]);';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $script );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $root . '/.workspaces/p0.3/php-tmp' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		@unlink( $file );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$results = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		foreach ( $results as $result ) {
			self::assertSame( 'invalid_configuration', $result['code'] );
			self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status', 'rejections' ), array_keys( $result ) );
			self::assertNull( $result['rejections'] );
		}
	}

	public function test_undeclared_source_treats_a_rejections_key_as_malformed(): void {
		$result = $this->projection( 'inspect', $this->rejected( array( array( 'no_package_zip', null ) ) ) );
		self::assertSame( 'runtime_unavailable', $result['code'] );
		self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ), array_keys( $result ) );
	}

	public function test_declared_source_passes_valid_rejections_through(): void {
		foreach ( array(
			'single'   => array(
				array( 'multiple_package_zips', '2 ZIP assets' ),
			),
			'future'   => array(
				array( 'a_reason_added_later', null ),
			),
			'multiple' => array(
				array( 'header_update_uri_mismatch', 'https://github.com/acme/other' ),
				array( 'header_version_mismatch', 'found 1.2.0, expected 1.2.3' ),
				array( 'header_requires_php_unmet', '9.0' ),
				array( 'header_requires_wp_unmet', '7.9' ),
			),
		) as $label => $pairs ) {
			$result   = $this->projection( 'inspect', $this->rejected( $pairs ), true );
			$expected = array_map(
				static fn ( array $pair ): array => array(
					'reason' => $pair[0],
					'detail' => $pair[1],
				),
				$pairs
			);
			self::assertSame( 'package_incompatible', $result['code'], $label );
			self::assertSame( $expected, $result['rejections'], $label );
		}
	}

	public function test_declared_source_rejects_malformed_rejections(): void {
		$base = $this->rejected( array( array( 'no_package_zip', null ) ) );
		foreach ( array(
			'missing key'         => array_diff_key( $base, array( 'rejections' => 1 ) ),
			'legacy singular key' => array_diff_key( $base, array( 'rejections' => 1 ) ) + array(
				'rejection' => array(
					'reason' => 'no_package_zip',
					'detail' => null,
				),
			),
			'singular object'     => array_replace(
				$base,
				array(
					'rejections' => array(
						'reason' => 'no_package_zip',
						'detail' => null,
					),
				)
			),
			'empty list'          => array_replace( $base, array( 'rejections' => array() ) ),
			'non-list keys'       => array_replace(
				$base,
				array(
					'rejections' => array(
						1 => array(
							'reason' => 'no_package_zip',
							'detail' => null,
						),
					),
				)
			),
			'too many entries'    => array_replace(
				$base,
				array(
					'rejections' => array_fill(
						0,
						17,
						array(
							'reason' => 'no_package_zip',
							'detail' => null,
						)
					),
				)
			),
			'bad reason'          => $this->rejected( array( array( 'Not A Reason', null ) ) ),
			'bad second reason'   => $this->rejected(
				array(
					array( 'asset_too_large', '100 bytes, limit 50' ),
					array( 'Not A Reason', null ),
				)
			),
			'newline detail'      => $this->rejected( array( array( 'header_invalid', "a\nb" ) ) ),
			'long detail'         => $this->rejected( array( array( 'header_invalid', str_repeat( 'a', 121 ) ) ) ),
			'empty detail'        => $this->rejected( array( array( 'header_invalid', '' ) ) ),
			'extra field'         => array_replace(
				$base,
				array(
					'rejections' => array(
						array(
							'reason' => 'x',
							'detail' => null,
							'url'    => 'https://example.test',
						),
					),
				)
			),
			'wrong code'          => array_replace( $base, array( 'code' => 'operation_failed' ) ),
			'on success'          => array_replace(
				$this->envelope( 'release_inspected', array(), 'complete' ),
				array(
					'rejections' => array(
						array(
							'reason' => 'no_package_zip',
							'detail' => null,
						),
					),
				)
			),
		) as $name => $malformed ) {
			self::assertSame( 'runtime_unavailable', $this->projection( 'inspect', $malformed, true )['code'], $name );
		}
	}

	public function test_rate_limited_envelope_accepts_null_and_clamped_retry_after_without_changing_shape(): void {
		foreach ( array( null, 1, 86400 ) as $retry_after ) {
			$result = $this->projection(
				'list',
				array(
					'ok'             => false,
					'code'           => 'rate_limited',
					'value'          => null,
					'retry_after'    => $retry_after,
					'cleanup_status' => 'not_applicable',
				)
			);
			self::assertFalse( $result['ok'] );
			self::assertSame( 'rate_limited', $result['code'] );
			self::assertSame( $retry_after, $result['retry_after'] );
			self::assertSame( array( 'ok', 'code', 'value', 'retry_after', 'cleanup_status' ), array_keys( $result ) );
		}

		$too_high = $this->projection(
			'list',
			array(
				'ok'             => false,
				'code'           => 'rate_limited',
				'value'          => null,
				'retry_after'    => 86401,
				'cleanup_status' => 'not_applicable',
			)
		);
		self::assertSame( 'runtime_unavailable', $too_high['code'] );
	}

	public function test_release_failure_fault_normalization_drops_hostile_details_whole(): void {
		$hostile = array(
			'ghp_1234567890abcdefghijklmnopqrstuvwx',
			'github_pat_11ABCDEFG_secretvalue',
			'Bearer secretTokenValue99',
			'https://user:pass@api.github.com/repos/private/repo?sig=abcdef1234567890',
			hash( 'sha256', 'secret-digest' ),
			'/var/www/html/wp-content/plugins/private/main.php',
			'<script>alert(1)</script>',
		);
		foreach ( $hostile as $candidate ) {
			$failure = new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure(
				'operation_failed',
				null,
				'not_applicable',
				null,
				null,
				null,
				array(),
				array(
					'reason'      => 'http_timeout',
					'detail'      => $candidate,
					'http_status' => 504,
				)
			);
			self::assertIsArray( $failure->fault );
			self::assertSame( 'http_timeout', $failure->fault['reason'], $candidate );
			self::assertNull( $failure->fault['detail'], $candidate );
			self::assertSame( 504, $failure->fault['http_status'], $candidate );
		}

		$safe = new \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure(
			'repository_access_unavailable',
			null,
			'not_applicable',
			null,
			null,
			null,
			array(),
			array(
				'reason'             => 'http_401',
				'detail'             => 'status 401',
				'http_status'        => 401,
				'credential_present' => true,
			)
		);
		self::assertSame(
			array(
				'reason'             => 'http_401',
				'detail'             => 'status 401',
				'http_status'        => 401,
				'retry_after'        => null,
				'reset_at'           => null,
				'remaining'          => null,
				'credential_present' => true,
			),
			$safe->fault
		);
	}

	/**
	 * @param list<array{string,?string}> $items
	 * @return array<string,mixed>
	 */
	private function rejected( array $items ): array {
		return array(
			'ok'             => false,
			'code'           => 'package_incompatible',
			'value'          => null,
			'retry_after'    => null,
			'cleanup_status' => 'complete',
			'rejections'     => array_map(
				static fn ( array $item ): array => array(
					'reason' => $item[0],
					'detail' => $item[1],
				),
				$items
			),
		);
	}

	/** @return array<string,mixed> */
	private function envelope( string $code, mixed $value, string $cleanup ): array {
		return array(
			'ok'             => true,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => $cleanup,
		);
	}

	/**
	 * @return array<string,mixed>
	 * @param array<string,mixed> $result
	 */
	private function projection( string $operation, array $result, bool $rejection_reasons = false ): array {
		$root = dirname( __DIR__, 2 );
		if ( ! is_dir( $root . '/.workspaces/p0.3/php-tmp' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real directories for isolated runtime and installed-package fixtures with the specified permissions.
			mkdir( $root . '/.workspaces/p0.3/php-tmp', 0700, true );
		}
		$file   = $root . '/.workspaces/p0.3/php-tmp/schema-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$script = '<?php '
			. 'define("FS_METHOD","direct");$GLOBALS["wp_version"]="6.8.0";$GLOBALS["wpdb"]=new stdClass();'
			. 'function add_action(string $h,mixed $c,int $p=10,int $a=1):void{} function add_filter(string $h,mixed $c,int $p=10,int $a=1):void{} '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$operation=' . var_export( $operation, true ) . ';$result=' . var_export( $result, true ) . ';$registrar=require ' . var_export( $root . '/bootstrap.php', true ) . ';'
			. '$broker=$GLOBALS["ran_wp_release_updater_v1_broker"];$activation=$broker->activate(["php_version"=>PHP_VERSION,"runtime_protocol"=>13,"wordpress_version"=>"6.8.0"]);'
			. '$source=$registrar->releases("github","plugin","acme/example","99"' . ( $rejection_reasons ? ',"stable",null,52428800,true' : '' ) . ');$property=new ReflectionProperty($source,"selected");'
			. '$property->setValue($source,new class($result){public function __construct(private array $result){} public function list(array $c=[]):array{return $this->result;} public function inspect(string $i,string $t):array{return $this->result;} public function acquire(string $i,string $t,string $f):array{return $this->result;}});'
			. '$projected=match($operation){"list"=>$source->list(),"acquire"=>$source->acquire("7","v1.2.3","v2:".str_repeat("a",64)),default=>$source->inspect("7","v1.2.3")};echo json_encode(["activation"=>$activation,"projected"=>$projected]);';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated runtime and installed-package fixtures; WordPress helpers would alter the boundary under test.
		file_put_contents( $file, $script );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
		exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $root . '/.workspaces/p0.3/php-tmp' ) . ' ' . escapeshellarg( $file ), $output, $status );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort fixture teardown tolerates paths already removed by the scenario. Remove native fixture entries directly, preserving the surrounding ownership and link-handling checks.
		@unlink( $file );
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$decoded = json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
		self::assertTrue( $decoded['activation']['loaded'], 'The synthetic callback must run after real activation.' );
		return $decoded['projected'];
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
}
