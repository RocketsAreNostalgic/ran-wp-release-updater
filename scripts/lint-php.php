<?php
/**
 * Bounded parallel PHP syntax linter (`php -l`) across all maintained PHP roots.
 *
 * Uses private temporary output streams instead of non-blocking pipes so concurrent workers
 * remain deadlock-free and portable across Linux, macOS, and Windows (PHP 8.2 through 8.5),
 * while reporting every failing file deterministically in sorted path order.
 */

declare(strict_types=1);

/**
 * Discover all maintained PHP files in deterministic sorted order.
 *
 * @return list<string>
 */
function ran_php_lint_collect_files( string $root ): array {
	$paths = array(
		$root . '/bootstrap.php',
		$root . '/json-manifest.php',
		$root . '/runtime.php',
		$root . '/stubs',
		$root . '/src',
		$root . '/scripts',
		$root . '/tests',
	);
	$files = array();
	foreach ( $paths as $source_path ) {
		if ( is_file( $source_path ) && str_ends_with( $source_path, '.php' ) ) {
			$files[] = $source_path;
			continue;
		}
		if ( ! is_dir( $source_path ) ) {
			continue;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $source_path, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$files[] = $file->getPathname();
			}
		}
	}
	sort( $files, SORT_STRING );
	return $files;
}

/**
 * Resolve bounded worker concurrency from PHP_LINT_PROCESSES (1..16; default 8).
 */
function ran_php_lint_worker_count(): ?int {
	$raw = getenv( 'PHP_LINT_PROCESSES' );
	if ( false === $raw || '' === $raw ) {
		return 8;
	}
	if ( 1 !== preg_match( '/^[1-9][0-9]*$/D', $raw ) ) {
		return null;
	}
	$count = (int) $raw;
	if ( 1 > $count || 16 < $count ) {
		return null;
	}
	return $count;
}

/**
 * Launch a single `php -l` subprocess capturing stdout and stderr into a private temporary file.
 *
 * @return array{index: int, file: string, process: resource, output: resource}|null
 */
function ran_php_lint_start_job( string $root, string $file, int $index ): ?array {
	$output = tmpfile();
	if ( false === $output ) {
		return null;
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run the native PHP parser in an isolated child process and preserve its blocking exit status.
	$process = proc_open(
		array( PHP_BINARY, '-l', $file ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => $output,
			2 => $output,
		),
		$pipes,
		$root
	);
	if ( ! is_resource( $process ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the private temporary stream also removes it.
		fclose( $output );
		return null;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin immediately so the parser never waits for input.
	fclose( $pipes[0] );

	return array(
		'index'   => $index,
		'file'    => $file,
		'process' => $process,
		'output'  => $output,
	);
}

/**
 * Reap a finished lint worker and read its captured diagnostic output.
 *
 * @param array{index: int, file: string, process: resource, output: resource} $job
 * @return array{exit: int, output: string}
 */
function ran_php_lint_finish_job( array $job, int $status_exit_code ): array {
	$close_code = proc_close( $job['process'] );
	$exit_code  = -1 !== $status_exit_code ? $status_exit_code : $close_code;
	rewind( $job['output'] );
	$captured = stream_get_contents( $job['output'] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release and delete the worker's private temporary output stream.
	fclose( $job['output'] );

	return array(
		'exit'   => $exit_code,
		'output' => is_string( $captured ) ? $captured : '',
	);
}

$ran_wp_release_updater_lint_status = ( static function (): int {
	$root    = dirname( __DIR__ );
	$workers = ran_php_lint_worker_count();
	if ( null === $workers ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "PHP_LINT_PROCESSES must be an integer between 1 and 16.\n" );
		return 2;
	}

	$files        = ran_php_lint_collect_files( $root );
	$total_files  = count( $files );
	$next_index   = 0;
	$active_count = 0;
	/** @var array<int, array{index: int, file: string, process: resource, output: resource}> $active */
	$active = array();
	/** @var array<int, array{exit: int, output: string}> $failures */
	$failures     = array();
	$launch_error = null;

	while ( $next_index < $total_files || 0 < $active_count ) {
		while ( null === $launch_error && $next_index < $total_files && $active_count < $workers ) {
			$file = $files[ $next_index ];
			$job  = ran_php_lint_start_job( $root, $file, $next_index );
			if ( null === $job ) {
				$launch_error = $file;
				break;
			}
			$active[ $next_index ] = $job;
			++$active_count;
			++$next_index;
		}

		$completed_any = false;
		foreach ( $active as $job_index => $job ) {
			$status = proc_get_status( $job['process'] );
			if ( $status['running'] ) {
				continue;
			}
			$completed_any = true;
			unset( $active[ $job_index ] );
			--$active_count;
			$result = ran_php_lint_finish_job( $job, $status['exitcode'] );
			if ( 0 !== $result['exit'] ) {
				$failures[ $job['index'] ] = $result;
			}
		}

		if ( ! $completed_any && 0 < $active_count ) {
			usleep( 5000 );
		}

		if ( null !== $launch_error && 0 === $active_count ) {
			break;
		}
	}

	if ( null !== $launch_error ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
		fwrite( STDERR, "Could not start PHP lint for {$launch_error}.\n" );
		return 1;
	}

	if ( array() !== $failures ) {
		ksort( $failures, SORT_NUMERIC );
		$first_exit = 1;
		$has_exit   = false;
		foreach ( $failures as $failure ) {
			if ( ! $has_exit ) {
				$first_exit = 0 !== $failure['exit'] ? $failure['exit'] : 1;
				$has_exit   = true;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
			fwrite( STDERR, $failure['output'] );
		}
		return $first_exit;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write directly to the CLI descriptor without requiring a WordPress runtime.
	fwrite( STDOUT, sprintf( "PASS PHP syntax lint (%d files)\n", $total_files ) );
	return 0;
} )();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone CLI parser exit status emits no response body.
exit( $ran_wp_release_updater_lint_status );
