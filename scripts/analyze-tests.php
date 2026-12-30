<?php
/**
 * Conflict-free batched PHPStan level-8 runner for all maintained files under tests/.
 *
 * Uses PHPStan's own file finder so every test file enters analysis automatically, partitions
 * files by token-extracted symbol signatures so global WordPress stubs never shadow clean callers
 * or incompatible overrides, and executes batches with bounded concurrency.
 */

declare(strict_types=1);

use PHPStan\DependencyInjection\ContainerFactory;

require dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Find the matching closing delimiter index for a balanced token pair.
 *
 * @param list<array{0: int, 1: string}> $tokens
 */
function ran_test_analysis_skip_balanced( array $tokens, int $start, string $open, string $close ): int {
	$count = count( $tokens );
	$depth = 0;
	for ( $index = $start; $index < $count; ++$index ) {
		$id    = $tokens[ $index ][0];
		$value = $tokens[ $index ][1];
		if ( $open === $value || ( '{' === $open && in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) || ( '[' === $open && T_ATTRIBUTE === $id ) ) {
			++$depth;
		} elseif ( $close === $value ) {
			--$depth;
			if ( 0 >= $depth ) {
				return $index;
			}
		}
	}
	return $count - 1;
}

/**
 * Normalize a function parameter list and return type, ignoring parameter names and default values.
 *
 * @param list<array{0: int, 1: string}> $tokens
 * @return array{signature: string, next: int}
 */
function ran_test_analysis_fn_signature( array $tokens, int $paren_index ): array {
	$count       = count( $tokens );
	$close_paren = ran_test_analysis_skip_balanced( $tokens, $paren_index, '(', ')' );
	$parts       = array();
	$skip_value  = false;
	$depth       = 0;

	for ( $index = $paren_index + 1; $index < $close_paren; ++$index ) {
		$id    = $tokens[ $index ][0];
		$value = $tokens[ $index ][1];
		if ( 0 === $depth && T_ATTRIBUTE === $id ) {
			$index = ran_test_analysis_skip_balanced( $tokens, $index, '[', ']' );
			continue;
		}
		if ( 0 === $depth && ',' === $value ) {
			$parts[]    = ',';
			$skip_value = false;
			continue;
		}
		if ( in_array( $value, array( '(', '[', '{' ), true ) || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			++$depth;
			continue;
		}
		if ( in_array( $value, array( ')', ']', '}' ), true ) ) {
			--$depth;
			continue;
		}
		if ( 0 !== $depth || $skip_value || T_VARIABLE === $id ) {
			continue;
		}
		if ( '=' === $value ) {
			$parts[]    = '=';
			$skip_value = true;
			continue;
		}
		$parts[] = ltrim( strtolower( $value ), '\\' );
	}

	$cursor = $close_paren + 1;
	$return = '';
	if ( $cursor < $count && ':' === $tokens[ $cursor ][1] ) {
		++$cursor;
		while ( $cursor < $count && ! in_array( $tokens[ $cursor ][1], array( '{', ';' ), true ) ) {
			$return .= ltrim( strtolower( $tokens[ $cursor ][1] ), '\\' );
			++$cursor;
		}
	}

	return array(
		'signature' => '(' . implode( ' ', $parts ) . ')' . ( '' !== $return ? ':' . $return : '' ),
		'next'      => $cursor,
	);
}

/**
 * Normalize a class-like declaration (modifiers, header, and member signatures without method bodies).
 *
 * @param list<array{0: int, 1: string}> $tokens
 * @return array{signature: string, next: int}
 */
function ran_test_analysis_class_signature( array $tokens, int $keyword_index ): array {
	$count = count( $tokens );
	$parts = array();
	for ( $back = $keyword_index - 1; $back >= 0; --$back ) {
		if ( ! in_array( $tokens[ $back ][0], array( T_FINAL, T_ABSTRACT, T_READONLY ), true ) ) {
			break;
		}
		$parts[] = strtolower( $tokens[ $back ][1] );
	}
	sort( $parts );

	$cursor = $keyword_index;
	while ( $cursor < $count && '{' !== $tokens[ $cursor ][1] ) {
		$parts[] = ltrim( strtolower( $tokens[ $cursor ][1] ), '\\' );
		++$cursor;
	}
	if ( $cursor >= $count ) {
		return array(
			'signature' => implode( ' ', $parts ),
			'next'      => $count - 1,
		);
	}

	$close_brace = ran_test_analysis_skip_balanced( $tokens, $cursor, '{', '}' );
	for ( $index = $cursor + 1; $index < $close_brace; ++$index ) {
		$id    = $tokens[ $index ][0];
		$value = $tokens[ $index ][1];
		if ( T_ATTRIBUTE === $id ) {
			$index = ran_test_analysis_skip_balanced( $tokens, $index, '[', ']' );
			continue;
		}
		if ( '{' === $value || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			$index = ran_test_analysis_skip_balanced( $tokens, $index, '{', '}' );
			continue;
		}
		$parts[] = T_VARIABLE === $id ? $value : ltrim( strtolower( $value ), '\\' );
	}

	return array(
		'signature' => implode( ' ', $parts ),
		'next'      => $close_brace,
	);
}

/**
 * Determine whether a declared symbol lives outside the test-owned namespace and prefix boundaries.
 */
function ran_test_analysis_is_foreign( string $kind, string $fqn ): bool {
	if ( str_starts_with( $fqn, 'RAN\\WPReleaseUpdater\\V1\\Tests\\' ) ) {
		return false;
	}
	return match ( $kind ) {
		'class' => ! str_starts_with( $fqn, 'RAN_WP_RELEASE_UPDATER_' ),
		'func'  => ! str_starts_with( $fqn, 'ran_wp_release_updater_test_' ),
		default => ! str_starts_with( $fqn, 'RAN_WP_RELEASE_UPDATER_TEST_' ),
	};
}

/**
 * Extract top-level and conditionally declared symbols and normalized signatures from a PHP file.
 *
 * @return array{has_foreign: bool, symbols: array<string, string>}
 */
function ran_test_analysis_file_symbols( string $file ): array {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local test source tokens without executing fixtures.
	$source = file_get_contents( $file );
	if ( false === $source ) {
		return array(
			'has_foreign' => true,
			'symbols'     => array(),
		);
	}

	$tokens = array();
	foreach ( token_get_all( $source ) as $token ) {
		if ( is_string( $token ) ) {
			$tokens[] = array( 0, $token );
		} elseif ( ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			$tokens[] = array( $token[0], $token[1] );
		}
	}

	$count       = count( $tokens );
	$namespace   = '';
	$brace_depth = 0;
	$ns_depths   = array();
	$symbols     = array();
	$has_foreign = false;

	for ( $index = 0; $index < $count; ++$index ) {
		$id    = $tokens[ $index ][0];
		$value = $tokens[ $index ][1];

		if ( T_NAMESPACE === $id ) {
			$next_index = $index + 1;
			if ( isset( $tokens[ $next_index ] ) && T_NS_SEPARATOR === $tokens[ $next_index ][0] ) {
				continue;
			}
			$name = '';
			while ( $next_index < $count && ! in_array( $tokens[ $next_index ][1], array( ';', '{' ), true ) ) {
				$name .= $tokens[ $next_index ][1];
				++$next_index;
			}
			$namespace = trim( $name, '\\' );
			if ( $next_index < $count && '{' === $tokens[ $next_index ][1] ) {
				++$brace_depth;
				$ns_depths[] = $brace_depth;
			}
			$index = $next_index;
			continue;
		}

		if ( '{' === $value || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			++$brace_depth;
			continue;
		}
		if ( '}' === $value ) {
			if ( array() !== $ns_depths && end( $ns_depths ) === $brace_depth ) {
				array_pop( $ns_depths );
				$namespace = '';
			}
			$brace_depth = max( 0, $brace_depth - 1 );
			continue;
		}

		if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
			if ( $index > 0 && T_DOUBLE_COLON === $tokens[ $index - 1 ][0] ) {
				continue;
			}
			if ( ! isset( $tokens[ $index + 1 ] ) || T_STRING !== $tokens[ $index + 1 ][0] ) {
				// Skip anonymous class bodies so their methods are not mistaken for global functions.
				$cursor = $index + 1;
				if ( $cursor < $count && '(' === $tokens[ $cursor ][1] ) {
					$cursor = ran_test_analysis_skip_balanced( $tokens, $cursor, '(', ')' ) + 1;
				}
				while ( $cursor < $count && '{' !== $tokens[ $cursor ][1] ) {
					++$cursor;
				}
				if ( $cursor < $count ) {
					$index = ran_test_analysis_skip_balanced( $tokens, $cursor, '{', '}' );
				}
				continue;
			}
			$fqn                                      = ( '' !== $namespace ? $namespace . '\\' : '' ) . $tokens[ $index + 1 ][1];
			$parsed                                   = ran_test_analysis_class_signature( $tokens, $index );
			$symbols[ 'class:' . strtolower( $fqn ) ] = $parsed['signature'];
			$has_foreign                              = $has_foreign || ran_test_analysis_is_foreign( 'class', $fqn );
			$index                                    = $parsed['next'];
			continue;
		}

		if ( T_FUNCTION === $id && isset( $tokens[ $index + 1 ] ) ) {
			$name_index = '&' === $tokens[ $index + 1 ][1] ? $index + 2 : $index + 1;
			if ( isset( $tokens[ $name_index ], $tokens[ $name_index + 1 ] ) && T_STRING === $tokens[ $name_index ][0] && '(' === $tokens[ $name_index + 1 ][1] ) {
				$fqn                                     = ( '' !== $namespace ? $namespace . '\\' : '' ) . $tokens[ $name_index ][1];
				$parsed                                  = ran_test_analysis_fn_signature( $tokens, $name_index + 1 );
				$symbols[ 'func:' . strtolower( $fqn ) ] = $parsed['signature'];
				$has_foreign                             = $has_foreign || ran_test_analysis_is_foreign( 'func', $fqn );
				$index                                   = $parsed['next'];
				if ( $index < $count && '{' === $tokens[ $index ][1] ) {
					$index = ran_test_analysis_skip_balanced( $tokens, $index, '{', '}' );
				}
				continue;
			}
		}

		if ( T_CONST === $id && isset( $tokens[ $index + 1 ] ) && T_STRING === $tokens[ $index + 1 ][0] ) {
			$fqn                        = ( '' !== $namespace ? $namespace . '\\' : '' ) . $tokens[ $index + 1 ][1];
			$symbols[ 'const:' . $fqn ] = 'const';
			$has_foreign                = $has_foreign || ran_test_analysis_is_foreign( 'const', $fqn );
			continue;
		}

		if ( T_STRING === $id && 'define' === strtolower( $value ) && isset( $tokens[ $index + 1 ], $tokens[ $index + 2 ] ) && '(' === $tokens[ $index + 1 ][1] && T_CONSTANT_ENCAPSED_STRING === $tokens[ $index + 2 ][0] ) {
			$prev_id = $index > 0 ? $tokens[ $index - 1 ][0] : 0;
			if ( in_array( $prev_id, array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
				continue;
			}
			$const_name                        = ltrim( substr( $tokens[ $index + 2 ][1], 1, -1 ), '\\' );
			$symbols[ 'const:' . $const_name ] = 'const';
			$has_foreign                       = $has_foreign || ran_test_analysis_is_foreign( 'const', $const_name );
		}
	}

	return array(
		'has_foreign' => $has_foreign,
		'symbols'     => $symbols,
	);
}

/**
 * Greedily pack file entries into deterministic conflict-free batches.
 *
 * @param list<array{file: string, symbols: array<string, string>}> $entries
 * @return list<list<string>>
 */
function ran_test_analysis_pack_pool( array $entries ): array {
	/** @var list<array{files: list<string>, symbols: array<string, string>}> $groups */
	$groups = array();
	foreach ( $entries as $entry ) {
		$placed = false;
		foreach ( $groups as $group_index => $group ) {
			$conflict = false;
			foreach ( $entry['symbols'] as $key => $signature ) {
				if ( isset( $group['symbols'][ $key ] ) && $group['symbols'][ $key ] !== $signature ) {
					$conflict = true;
					break;
				}
			}
			if ( ! $conflict ) {
				$groups[ $group_index ]['files'][] = $entry['file'];
				foreach ( $entry['symbols'] as $key => $signature ) {
					$groups[ $group_index ]['symbols'][ $key ] = $signature;
				}
				$placed = true;
				break;
			}
		}
		if ( ! $placed ) {
			$groups[] = array(
				'files'   => array( $entry['file'] ),
				'symbols' => $entry['symbols'],
			);
		}
	}

	return array_map( static fn ( array $group ): array => $group['files'], $groups );
}

/**
 * Partition discovered test files into clean WordPress-stub and foreign-stub conflict-free batches.
 *
 * @param list<string> $files
 * @return list<list<string>>
 */
function ran_test_analysis_partition( array $files ): array {
	$clean_entries   = array();
	$foreign_entries = array();
	foreach ( $files as $file ) {
		$info  = ran_test_analysis_file_symbols( $file );
		$entry = array(
			'file'    => $file,
			'symbols' => $info['symbols'],
		);
		if ( $info['has_foreign'] ) {
			$foreign_entries[] = $entry;
		} else {
			$clean_entries[] = $entry;
		}
	}

	return array_merge(
		ran_test_analysis_pack_pool( $clean_entries ),
		ran_test_analysis_pack_pool( $foreign_entries )
	);
}

$ran_wp_release_updater_analysis_status = ( static function (): int {
	$started   = hrtime( true );
	$root      = dirname( __DIR__ );
	$config    = $root . '/phpstan-tests.neon';
	$container = ( new ContainerFactory( $root ) )->create( $root . '/.phpunit.cache/test-analysis', array( $config ), array() );
	$files     = $container->getService( 'fileFinderAnalyse' )->findFiles( array( $root . '/tests' ) )->getFiles();
	sort( $files );
	$arguments = array_slice( $GLOBALS['argv'] ?? array(), 1 );
	if ( array( '--list' ) === $arguments ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Emit machine-readable CLI selection evidence without HTML escaping. Native JSON preserves protocol or fixture bytes without requiring WordPress helpers or their fallback behavior.
		echo json_encode( $files, JSON_THROW_ON_ERROR ) . "\n";
		return 0;
	}
	if ( array() !== $arguments || array() === $files ) {
		return 2;
	}
	$workers = getenv( 'PHPSTAN_TEST_PROCESSES' );
	$workers = false === $workers || '' === $workers ? ( 'true' === getenv( 'GITHUB_ACTIONS' ) ? '4' : '1' ) : $workers;
	if ( ! in_array( $workers, array( '1', '2', '4' ), true ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Report invalid CLI configuration to standard error.
		fwrite( STDERR, "PHPSTAN_TEST_PROCESSES must be 1, 2 or 4.\n" );
		return 2;
	}
	$groups      = ran_test_analysis_partition( $files );
	$root_prefix = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
	$prefix_len  = strlen( $root_prefix );
	$status      = 0;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Report numeric CLI coverage, batch, and process counts, not HTML.
	printf( "Test analysis: %d files in %d groups; %s processes.\n", count( $files ), count( $groups ), $workers );
	foreach ( array_chunk( $groups, (int) $workers ) as $wave ) {
		$running = array();
		foreach ( $wave as $group ) {
			$relative_group = array_map(
				static function ( string $file ) use ( $root_prefix, $prefix_len ): string {
					$normalized = str_replace( '\\', '/', $file );
					return str_starts_with( $normalized, $root_prefix ) ? substr( $normalized, $prefix_len ) : $file;
				},
				$group
			);
			// Each child retains its own PHP process and conflict-free file selection. Temporary files avoid pipe deadlocks and interleaved diagnostics.
			$output = tmpfile();
			if ( false === $output ) {
				$status = 2;
				break;
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Concurrent analyzers retain isolated symbol worlds per conflict-free batch and never execute fixture source.
			$process = proc_open(
				array_merge(
					array( PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $config, '--no-progress', '--memory-limit=1G' ),
					$relative_group
				),
				array( STDIN, $output, $output ),
				$pipes,
				$root
			);
			if ( ! is_resource( $process ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the private temporary stream also removes it.
				fclose( $output );
				$status = 2;
				break;
			}
			$running[] = array( $process, $output );
		}
		foreach ( $running as list( $process, $output ) ) {
			if ( 0 !== proc_close( $process ) ) {
				$status = max( 1, $status );
			}
			rewind( $output );
			stream_copy_to_stream( $output, STDOUT );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the completed child output and remove its private temporary file.
			fclose( $output );
		}
		if ( 2 === $status ) {
			return $status;
		}
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Report numeric CLI timing for the complete test analysis stage.
	printf( "Test analysis completed in %.2f seconds.\n", ( hrtime( true ) - $started ) / 1000000000 );
	return $status;
} )();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The closure returns only an integer CLI status; exit emits no response body.
exit( $ran_wp_release_updater_analysis_status );
