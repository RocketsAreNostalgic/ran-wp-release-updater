<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Runtime;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Verifies #162: transient source/broker throws or malformed envelopes do not latch
 * a public release source terminal while the broker stays live, malformed acquire()
 * envelopes still discard owned artifacts without latching, and dead/conflict brokers
 * still latch permanently.
 */
final class ReleaseSourceRecoveryTest extends TestCase {

	#[Test]
	public function single_provider_exception_or_malformed_envelope_does_not_latch_source_terminal(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$source = $registrar->releases('github', 'plugin', 'acme/example', '123456789');
$GLOBALS['ran_wp_release_updater_v1_broker']->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 14, 'wordpress_version' => '6.8.0'));
$valid = $data['valid_list'];
$step = 0;
(new ReflectionProperty($source, 'selected'))->setValue($source, new class($step, $valid) {
	public function __construct(private int &$step, private array $valid) {}
	public function list(array $c = array()): array {
		unset($c);
		++$this->step;
		if (1 === $this->step) {
			throw new RuntimeException('Transient provider throw.');
		}
		if (2 === $this->step) {
			return array('ok' => true, 'code' => 'unexpected_shape');
		}
		return $this->valid;
	}
});
echo json_encode(array('first' => $source->list(), 'second' => $source->list(), 'third' => $source->list()));
PHP
		);

		self::assertSame( 'runtime_unavailable', $result['first']['code'] );
		self::assertNull( $result['first']['rejections'] );
		self::assertSame( 'runtime_unavailable', $result['second']['code'] );
		self::assertNull( $result['second']['rejections'] );
		self::assertSame( 'releases_listed', $result['third']['code'] );
		self::assertTrue( $result['third']['ok'] );
		self::assertNull( $result['third']['rejections'] );
	}

	#[Test]
	public function broker_release_source_throw_or_malformed_resolution_recovers_while_live(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$source = $registrar->releases('github', 'plugin', 'acme/example', '123456789');
$real = $GLOBALS['ran_wp_release_updater_v1_broker'];
$real->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 14, 'wordpress_version' => '6.8.0'));
$valid = $data['valid_list'];
$stub_handle = new class($valid) {
	public function __construct(private array $valid) {}
	public function list(array $c = array()): array { unset($c); return $this->valid; }
};
$step = 0;
$proxy = new class($stub_handle, $step) {
	public function __construct(private object $handle, private int &$step) {}
	public function diagnostics(): array { return array('state' => 'active'); }
	public function release_source(array $declaration): array {
		unset($declaration);
		++$this->step;
		if (1 === $this->step) {
			throw new RuntimeException('Transient resolution throw.');
		}
		if (2 === $this->step) {
			return array('malformed' => true);
		}
		return array('accepted' => true, 'code' => 'release_source_ready', 'source_handle' => $this->handle);
	}
};
$GLOBALS['ran_wp_release_updater_v1_broker'] = $proxy;
(new ReflectionProperty($source, 'broker'))->setValue($source, $proxy);
echo json_encode(array('first' => $source->list(), 'second' => $source->list(), 'third' => $source->list(), 'steps' => $step));
PHP
		);

		self::assertSame( 'runtime_unavailable', $result['first']['code'] );
		self::assertSame( 'runtime_unavailable', $result['second']['code'] );
		self::assertSame( 'releases_listed', $result['third']['code'] );
		self::assertTrue( $result['third']['ok'] );
		self::assertSame( 3, $result['steps'] );
	}

	#[Test]
	public function throw_or_malformed_envelope_with_dead_or_conflict_broker_still_latches_terminal(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$real = $GLOBALS['ran_wp_release_updater_v1_broker'];
$real->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 14, 'wordpress_version' => '6.8.0'));
$valid = $data['valid_list'];

// Case 1: throw while broker is displaced latches permanently even if original broker returns.
$s1 = $registrar->releases('github', 'plugin', 'acme/one', '111');
$c1 = 0;
(new ReflectionProperty($s1, 'selected'))->setValue($s1, new class($c1, $valid) {
	public function __construct(private int &$calls, private array $valid) {}
	public function list(array $c = array()): array {
		unset($c);
		++$this->calls;
		if (1 === $this->calls) {
			$GLOBALS['ran_wp_release_updater_v1_broker'] = new stdClass();
			throw new RuntimeException('Throw during displacement.');
		}
		return $this->valid;
	}
});
$displaced_first = $s1->list();
$GLOBALS['ran_wp_release_updater_v1_broker'] = $real;
$displaced_second = $s1->list();

// Case 2: malformed envelope while broker reports conflict latches permanently even if state returns active.
$s2 = $registrar->releases('github', 'plugin', 'acme/two', '222');
$state_ref = 'active';
$c2 = 0;
$conflict_broker = new class($state_ref) {
	public function __construct(private string &$state) {}
	public function diagnostics(): array { return array('state' => $this->state); }
};
$GLOBALS['ran_wp_release_updater_v1_broker'] = $conflict_broker;
(new ReflectionProperty($s2, 'broker'))->setValue($s2, $conflict_broker);
(new ReflectionProperty($s2, 'selected'))->setValue($s2, new class($state_ref, $c2, $valid) {
	public function __construct(private string &$state, private int &$calls, private array $valid) {}
	public function list(array $c = array()): array {
		unset($c);
		++$this->calls;
		if (1 === $this->calls) {
			$this->state = 'conflict';
			return array('ok' => true, 'code' => 'malformed');
		}
		return $this->valid;
	}
});
$conflict_first = $s2->list();
$state_ref = 'active';
$conflict_second = $s2->list();

echo json_encode(array(
	'displaced_first'  => $displaced_first['code'],
	'displaced_second' => $displaced_second['code'],
	'c1'               => $c1,
	'conflict_first'   => $conflict_first['code'],
	'conflict_second'  => $conflict_second['code'],
	'c2'               => $c2,
));
PHP
		);

		self::assertSame( 'runtime_unavailable', $result['displaced_first'] );
		self::assertSame( 'runtime_unavailable', $result['displaced_second'] );
		self::assertSame( 1, $result['c1'] );
		self::assertSame( 'runtime_unavailable', $result['conflict_first'] );
		self::assertSame( 'runtime_unavailable', $result['conflict_second'] );
		self::assertSame( 1, $result['c2'] );
	}

	#[Test]
	public function malformed_acquire_envelope_discards_owned_artifact_without_latching_terminal(): void {
		$result = $this->probe(
			<<<'PHP'
$registrar = require $data['bootstrap'];
$source = $registrar->releases('github', 'plugin', 'acme/example', '123456789');
$broker = $GLOBALS['ran_wp_release_updater_v1_broker'];
$broker->activate(array('php_version' => PHP_VERSION, 'runtime_protocol' => 14, 'wordpress_version' => '6.8.0'));
$declaration = (new ReflectionProperty($source, 'declaration'))->getValue($source);
$resolved = $broker->release_source($declaration);
$selected = $resolved['source_handle'];
$artifact_path = tempnam(sys_get_temp_dir(), 'ran-malformed-acq-');
file_put_contents($artifact_path, 'zip-payload');
$identity = \RAN\WPReleaseUpdater\V1\Archive\FileCustody::identity($artifact_path);
$artifact = new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact($artifact_path, hash('sha256', 'zip-payload'), $identity);
$valid_list_value = $data['valid_list']['value'];
(new ReflectionProperty($selected, 'service'))->setValue($selected, new class($artifact, $valid_list_value) {
	public function __construct(private \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact $artifact, private array $list_value) {}
	public function acquire(string $r, string $t, ?string $fp = null): array {
		unset($r, $t, $fp);
		return array('inspection' => array('invalid_shape' => true), 'artifact' => $this->artifact);
	}
	public function list(array $c = array(), bool $ab = false): array {
		unset($c, $ab);
		return $this->list_value;
	}
});
(new ReflectionProperty($source, 'selected'))->setValue($source, $selected);
$acquired = $source->acquire('1', 'v1.0.0');
$exists_after = file_exists($artifact_path);
$after_list = $source->list();
echo json_encode(array('acquired' => $acquired, 'exists_after' => $exists_after, 'after_list' => $after_list));
PHP
		);

		self::assertFalse( $result['acquired']['ok'] );
		self::assertSame( 'runtime_unavailable', $result['acquired']['code'] );
		self::assertSame( 'complete', $result['acquired']['cleanup_status'] );
		self::assertFalse( $result['exists_after'] );
		self::assertTrue( $result['after_list']['ok'] );
		self::assertSame( 'releases_listed', $result['after_list']['code'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function probe( string $body ): array {
		$tmp = dirname( __DIR__, 2 ) . '/.workspaces/p0.3/php-tmp';
		if ( ! is_dir( $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for subprocess probe scripts.
			mkdir( $tmp, 0700, true );
		}
		$file   = $tmp . '/release-source-recovery-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$data   = array(
			'bootstrap'  => dirname( __DIR__, 2 ) . '/bootstrap.php',
			'valid_list' => array(
				'ok'             => true,
				'code'           => 'releases_listed',
				'value'          => array(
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
					'search_exhausted' => false,
				),
				'retry_after'    => null,
				'cleanup_status' => 'not_applicable',
				'rejections'     => null,
			),
		);
		$prefix = '<?php '
			. 'define("FS_METHOD","direct"); class WP_Filesystem_Direct{} '
			. 'function add_action(string $hook,mixed $callback,int $priority,int $arguments):void{} '
			. 'function add_filter(string $hook,mixed $callback,int $priority,int $arguments):void{} '
			. '$GLOBALS["wp_version"]="6.8.0"; '
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode controlled fixture values as PHP literals for the isolated child script; this is not debug output.
			. '$data=' . var_export( $data, true ) . '; ';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact bytes for isolated subprocess test script.
		file_put_contents( $file, $prefix . $body );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run the fixture in a separate PHP process with escaped arguments; assertions inspect its exit status and output.
			exec( escapeshellarg( PHP_BINARY ) . ' -n -d sys_temp_dir=' . escapeshellarg( $tmp ) . ' ' . escapeshellarg( $file ), $output, $status );
		} finally {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up temporary probe script after subprocess execution.
			@unlink( $file );
		}
		self::assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true, 512, JSON_THROW_ON_ERROR );
	}
}
