<?php
/**
 * PHPStan coverage and PHPCS ruleset integrity guards across production, tooling, and tests.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\Architecture;

use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\File\FileExcluder;
use PHPStan\File\FileHelper;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ProductionAnalysisCoverageTest extends TestCase {
	/** Root-relative development/dependency/state boundaries; never production subdirectory names. */
	private const NON_PRODUCTION_ROOTS = array( 'tests', 'scripts', 'vendor', 'node_modules', '.git', '.phpunit.cache', '.workspaces', 'coverage' );

	/** Required local rule declarations; additions or removals require explicit review. */
	private const REQUIRED_RULES = array(
		'RANWordPressLibrary',
		'RANOwnedMethods',
		'WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid',
		'WordPress.NamingConventions.ValidVariableName',
		'WordPress.PHP.YodaConditions',
		'WordPress.NamingConventions.PrefixAllGlobals',
		'Generic.CodeAnalysis.UnusedFunctionParameter',
		'Universal.NamingConventions.NoReservedKeywordParameterNames',
		'WordPress.Security.EscapeOutput.ExceptionNotEscaped',
		'WordPress.WP.AlternativeFunctions.json_encode_json_encode',
		'WordPress.WP.AlternativeFunctions.parse_url_parse_url',
		'WordPress.WP.AlternativeFunctions',
		'WordPress.PHP.NoSilencedErrors',
		'WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents',
		'WordPress.DB.PreparedSQL.InterpolatedNotPrepared',
		'WordPress.DB.PreparedSQL.NotPrepared',
		'WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode',
		'WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode',
		'WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid',
		'WordPress.PHP.DevelopmentFunctions.error_log_var_export',
		'Universal.Operators.DisallowShortTernary.Found',
		'WordPress.WP.GlobalVariablesOverride.Prohibited',
		'WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec',
		'WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open',
		'WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec',
		'WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv',
		'Universal.Files.SeparateFunctionsFromOO.Mixed',
		'Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden',
		'Universal.Namespaces.OneDeclarationPerFile.MultipleFound',
		'Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden',
		'Generic.Files.OneObjectStructurePerFile',
		'Generic.Classes.DuplicateClassName.Found',
		'Generic.CodeAnalysis.EmptyStatement.DetectedCatch',
		'Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed',
		'WordPress.NamingConventions.ValidHookName.UseUnderscores',
		'WordPress.DB.RestrictedFunctions.mysql_mysqli_init',
		'WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect',
		'WordPress.DB.RestrictedFunctions.mysql_mysqli_report',
		'WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize',
		'WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize',
		'Squiz.PHP.Eval.Discouraged',
		'Generic.Strings.UnnecessaryStringConcat.Found',
		'Squiz.Operators.IncrementDecrementUsage.NoBrackets',
		'WordPress.Security.EscapeOutput.OutputNotEscaped',
	);

	private string $fixture;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$temp_dir      = realpath( sys_get_temp_dir() );
		$this->fixture = ( is_string( $temp_dir ) ? $temp_dir : sys_get_temp_dir() ) . '/ran-release-analysis-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private disposable analyzer fixture root.
		mkdir( $this->fixture, 0700 );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->fixture, RecursiveDirectoryIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only directories inside this test's private fixture root, children first.
				rmdir( $file->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only files created inside this test's private fixture root.
				unlink( $file->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty private fixture root.
		rmdir( $this->fixture );
	}

	public function test_every_maintained_production_file_is_directly_analyzed(): void {
		$root = dirname( __DIR__, 2 );
		self::assertSame( $this->maintained_files( $root ), $this->analyzed_files( $root, $root . '/phpstan.neon' ) );
	}

	public function test_maintained_php_cannot_override_sniff_properties_inline(): void {
		$root     = dirname( __DIR__, 2 );
		$excluded = array_values( array_diff( self::NON_PRODUCTION_ROOTS, array( 'tests', 'scripts' ) ) );
		foreach ( $this->maintained_files( $root, $excluded ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect maintained source comments without loading fixtures or changing runtime state.
			$source = file_get_contents( $root . '/' . $file );
			self::assertIsString( $source );
			self::assertFalse( $this->has_inline_property_override( $source ), $file );
		}
	}

	public function test_property_override_guard_checks_comment_forms_and_case(): void {
		foreach ( array( 'phpcs:set', '@phpcs:set', 'PHPCS:SET', '@codingStandardsChangeSetting', '@CODINGSTANDARDSCHANGESETTING' ) as $directive ) {
			foreach ( array( '// ', '# ', '/* ', '/** ' ) as $opening ) {
				$source = '<?php ' . $opening . $directive . ' WordPress.NamingConventions.PrefixAllGlobals prefixes rogue */';
				self::assertTrue( $this->has_inline_property_override( $source ), $source );
			}
			self::assertFalse( $this->has_inline_property_override( '<?php $fixture = "// ' . $directive . ' WordPress.NamingConventions.PrefixAllGlobals prefixes rogue";' ) );
		}
		self::assertFalse( $this->has_inline_property_override( '<?php // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Reviewed foreign identity.' ) );
	}

	public function test_maintained_php_allows_only_reasoned_occurrence_suppressions(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( $this->maintained_files( $root, array_values( array_diff( self::NON_PRODUCTION_ROOTS, array( 'tests', 'scripts' ) ) ) ) as $path ) {
			if ( 'src/Dependency/ArchiveSafety.php' === $path ) {
				continue; // Immutable generated bytes have a separate locked-source parity proof.
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect source tokens without executing foreign or negative fixtures.
			$source = file_get_contents( $root . '/' . $path );
			self::assertIsString( $source );
			self::assertFalse( $this->has_broad_suppression( $source ), $path );
		}
		foreach ( array( 'phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Reason.', 'PHPCS:DISABLE', 'phpcs:ignorefile', 'phpcs:ignoreFileSuffix', 'phpcs:ignore WordPress -- Reason.', 'phpcs:ignore WordPress.WP.AlternativeFunctions -- Reason.', 'phpcs:ignore WordPress.PHP.YodaConditions.NotYoda', '@codingStandardsIgnoreLine', '@CODINGSTANDARDSIGNORESTART', 'phpcs:set WordPress.NamingConventions.PrefixAllGlobals prefixes rogue', '@codingStandardsChangeSetting WordPress.NamingConventions.PrefixAllGlobals prefixes rogue' ) as $directive ) {
			foreach ( array( '// ', '# ', '/* ', '/** ' ) as $opening ) {
				self::assertTrue( $this->has_broad_suppression( '<?php ' . $opening . $directive . ' */' ), $directive );
			}
			self::assertFalse( $this->has_broad_suppression( '<?php $fixture = "' . $directive . '";' ) );
		}
		self::assertFalse( $this->has_broad_suppression( '<?php // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Required evaluation order.' ) );
	}

	private function has_broad_suppression( string $source ): bool {
		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			if ( preg_match( '/@codingStandards(?:Ignore(?:Start|End|File|Line)|ChangeSetting)|phpcs:(?:disable\b|ignoreFile|set\b)/i', $token[1] ) ) {
				return true;
			}
			if ( preg_match_all( '/phpcs:ignore\b([^\r\n]*)/i', $token[1], $matches ) ) {
				foreach ( $matches[1] as $annotation ) {
					if ( ! preg_match( '/^\s+[a-zA-Z][a-zA-Z0-9]*(?:\.[a-zA-Z0-9_]+){3}(?:\s*,\s*[a-zA-Z][a-zA-Z0-9]*(?:\.[a-zA-Z0-9_]+){3})*\s+--\s+\S/', $annotation ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	public function test_standards_profile_rejects_rule_and_severity_weakening(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the canonical local checker profile.
		$xml = file_get_contents( $root . '/.phpcs.xml' );
		self::assertIsString( $xml );
		self::assertFalse( $this->has_weakened_standard( $xml ) );
		$profile = new \DOMDocument();
		self::assertTrue( $profile->loadXML( $xml, LIBXML_NONET ) );
		$rule_refs = array();
		foreach ( $profile->getElementsByTagName( 'rule' ) as $rule ) {
			$rule_refs[] = $rule->getAttribute( 'ref' );
		}
		foreach ( $rule_refs as $ref ) {
			$mutant = new \DOMDocument();
			self::assertTrue( $mutant->loadXML( $xml, LIBXML_NONET ) );
			$xpath      = new \DOMXPath( $mutant );
			$rule_nodes = $xpath->query( '/ruleset/rule[@ref="' . $ref . '"]' );
			self::assertInstanceOf( \DOMNodeList::class, $rule_nodes );
			$rule = $rule_nodes->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $rule );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM document root for an isolated ruleset mutation.
			$document_root = $mutant->documentElement;
			self::assertInstanceOf( \DOMElement::class, $document_root );
			$document_root->removeChild( $rule );
			$mutation = $mutant->saveXML();
			self::assertIsString( $mutation );
			self::assertTrue( $this->has_weakened_standard( $mutation ), $ref );
		}
		$source   = '<?php function ran_wp_release_updater_probe( string $message ): void { json_encode( array() ); parse_url( "https://example.test/" ); throw new RuntimeException( $message ); }';
		$expected = array( 'WordPress.WP.AlternativeFunctions.json_encode_json_encode', 'WordPress.WP.AlternativeFunctions.parse_url_parse_url', 'WordPress.Security.EscapeOutput.ExceptionNotEscaped' );
		$actual   = $this->inspect_standard( $source );
		foreach ( array( 'phpcs:disable', 'PHPCS:DISABLE', 'phpcs:ignore WordPress', 'phpcs:ignoreFileSuffix', '@codingStandardsIgnoreStart' ) as $directive ) {
			$annotated = str_replace( '<?php', "<?php\n// " . $directive . "\n", $source );
			self::assertTrue( $this->has_broad_suppression( $annotated ) );
			self::assertSame( array(), array_intersect( $expected, $this->inspect_standard( $annotated ) ), 'The rejected directive must suppress actual diagnostics in the locked checker.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Pin the canonical checker invocation so command arguments cannot narrow coverage.
		$manifest = file_get_contents( $root . '/composer.json' );
		self::assertIsString( $manifest );
		$composer = json_decode( $manifest, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'phpcs --standard=.phpcs.xml --report=summary', $composer['scripts']['standards'] );
		self::assertSame( 'phpcbf --standard=.phpcs.xml --report=summary', $composer['scripts']['standards:fix'] );
		$exit_mutation = str_replace( '</ruleset>', '<config name="ignore_errors_on_exit" value="1"/><config name="ignore_warnings_on_exit" value="1"/></ruleset>', $xml );
		self::assertTrue( $this->has_weakened_standard( $exit_mutation ) );
		$this->write_fixture( 'standards/exit.php', $source );
		$this->write_fixture( 'standards/exit.xml', $exit_mutation );
		$exit_result = $this->run_command( array( PHP_BINARY, $root . '/vendor/bin/phpcs', '--standard=' . $this->fixture . '/standards/exit.xml', '--report=json', '--no-colors', '--parallel=1', '-q', $this->fixture . '/standards/exit.php' ), $root );
		self::assertSame( 0, $exit_result['exit'], 'Rejected exit configuration really makes diagnostic-bearing source green.' );
		self::assertStringContainsString( 'WordPress.Security.EscapeOutput.ExceptionNotEscaped', $exit_result['output'] );
		foreach ( $expected as $diagnostic ) {
			self::assertContains( $diagnostic, $actual );
			foreach ( array( 0, 1, 4 ) as $severity ) {
				$mutation = str_replace( '</ruleset>', '<rule ref="' . $diagnostic . '"><severity>' . $severity . '</severity></rule></ruleset>', $xml );
				self::assertTrue( $this->has_weakened_standard( $mutation ) );
				self::assertNotContains( $diagnostic, $this->inspect_standard( $source, $mutation ) );
			}
		}
		foreach ( array( '<exclude-pattern>*/src/New.php</exclude-pattern>', '<file>src/Existing.php</file>', '<rule ref="WordPress"><exclude name="WordPress.Security.EscapeOutput"/></rule>', '<rule ref="WordPress.Security.EscapeOutput"><exclude-pattern>*/probe.php</exclude-pattern></rule>', '<rule ref="WordPress.Security.EscapeOutput"><include-pattern>*/existing.php</include-pattern></rule>', '<arg name="sniffs" value="Generic.PHP.Syntax"/>', '<arg name="exclude" value="WordPress.Security.EscapeOutput"/>', '<rule ref="WordPress.NamingConventions.PrefixAllGlobals"><properties><property name="prefixes" type="array"><element value="rogue"/></property></properties></rule>' ) as $weakening ) {
			self::assertTrue( $this->has_weakened_standard( str_replace( '</ruleset>', $weakening . '</ruleset>', $xml ) ) );
		}
		$owned = '<?php namespace RAN\\WPReleaseUpdater\\V1; class Probe extends \\stdClass { public function camelCase(): void {} }';
		foreach ( array( 'phpcbf-only="true"', 'phpcs-only="false"' ) as $condition ) {
			$mutation = str_replace( '<rule ref="RANOwnedMethods"/>', '<rule ref="RANOwnedMethods" ' . $condition . '/>', $xml );
			self::assertTrue( $this->has_weakened_standard( $mutation ) );
			self::assertNotContains( 'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase', $this->inspect_standard( $owned, $mutation ) );
		}
		self::assertContains( 'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase', $this->inspect_standard( $owned ) );
		self::assertNotContains( 'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase', $this->inspect_standard( $owned, str_replace( '<rule ref="RANOwnedMethods"/>', '', $xml ) ) );
	}

	public function test_generated_exemption_does_not_cover_nested_or_suffix_neighbors(): void {
		$root  = dirname( __DIR__, 2 );
		$paths = array( 'src/Dependency/ArchiveSafety.php', 'new-root/src/Dependency/ArchiveSafety.php', 'src/Dependency/ArchiveSafety.php-extra.php', 'src/Dependency/ArchiveSafetyXphp.php' );
		foreach ( $paths as $path ) {
			$this->write_fixture( $path, '<?php throw new \RuntimeException( $message );' );
		}
		$result = $this->run_command( array( PHP_BINARY, $root . '/vendor/bin/phpcs', '--standard=' . $root . '/.phpcs.xml', '--report=json', '--no-colors', '--parallel=1', '-q', $this->fixture ), $root );
		$report = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );
		self::assertArrayNotHasKey( ltrim( $this->fixture . '/' . $paths[0], '/' ), $report['files'] );
		foreach ( array_slice( $paths, 1 ) as $path ) {
			self::assertArrayHasKey( ltrim( $this->fixture . '/' . $path, '/' ), $report['files'] );
			self::assertContains( 'WordPress.Security.EscapeOutput.ExceptionNotEscaped', array_column( $report['files'][ ltrim( $this->fixture . '/' . $path, '/' ) ]['messages'], 'source' ) );
		}
	}

	private function has_weakened_standard( string $source ): bool {
		$xml = new \DOMDocument();
		self::assertTrue( $xml->loadXML( $source, LIBXML_NONET ) );
		$xpath      = new \DOMXPath( $xml );
		$rules      = array();
		$rule_nodes = $xpath->query( '/ruleset/rule' );
		self::assertInstanceOf( \DOMNodeList::class, $rule_nodes );
		foreach ( $rule_nodes as $rule ) {
			self::assertInstanceOf( \DOMElement::class, $rule );
			$rules[] = $rule->getAttribute( 'ref' );
		}
		$required_rules = self::REQUIRED_RULES;
		sort( $rules );
		sort( $required_rules );
		if ( $required_rules !== $rules ) {
			return true;
		}
		$roots = $xpath->query( '/ruleset/file' );
		self::assertInstanceOf( \DOMNodeList::class, $roots );
		if ( 1 !== $roots->length ) {
			return true;
		}
		$root = $roots->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $root );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Read the native DOM text of the single broad checker root.
		if ( '.' !== trim( $root->textContent ) ) {
			return true;
		}
		$excluded        = array();
		$exclusion_nodes = $xpath->query( '/ruleset/exclude-pattern' );
		self::assertInstanceOf( \DOMNodeList::class, $exclusion_nodes );
		foreach ( $exclusion_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Compare native DOM text with the reviewed dependency/generated boundaries.
			$excluded[] = $node->getAttribute( 'type' ) . ':' . trim( $node->textContent );
		}
		sort( $excluded );
		if ( array( ':/.phpunit.cache/', ':/.workspaces/', ':/coverage/', ':/node_modules/', ':/vendor/', 'relative:^src/Dependency/ArchiveSafety\\.php$', 'relative:^src/Dependency/RepositoryRelativePath\\.php$', 'relative:^src/Dependency/WordPressUpdaterLock\\.php$' ) !== $excluded ) {
			return true;
		}
		$local_overrides = $xpath->query( '//rule/exclude | //rule/exclude-pattern | //rule/include-pattern | //*[@phpcs-only or @phpcbf-only]' );
		self::assertInstanceOf( \DOMNodeList::class, $local_overrides );
		$allowed_rule_exclusions = array();
		foreach ( $local_overrides as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes native parentNode and nodeName.
			$parent = $node->parentNode;
			if (
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes native nodeName.
				'exclude-pattern' !== $node->nodeName
				|| ! $parent instanceof \DOMElement
				|| 'WordPress.NamingConventions.PrefixAllGlobals' !== $parent->getAttribute( 'ref' )
			) {
				return true;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes native textContent.
			$allowed_rule_exclusions[] = $node->getAttribute( 'type' ) . ':' . trim( $node->textContent );
		}
		sort( $allowed_rule_exclusions );
		if (
			array(
				':^(?!*/src/)*/scripts/(?!*(?:/src/|/(?:bootstrap|runtime|json-manifest)\\.php$))',
				':^(?!*/src/)*/tests/(?!*(?:/src/|/(?:bootstrap|runtime|json-manifest)\\.php$))',
			) !== $allowed_rule_exclusions
		) {
			return true;
		}
		$severity_nodes = $xpath->query( '//severity' );
		self::assertInstanceOf( \DOMNodeList::class, $severity_nodes );
		foreach ( $severity_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this native property.
			if ( ! preg_match( '/^[1-9][0-9]*$/D', trim( $node->textContent ) ) || 5 > (int) $node->textContent ) {
				return true;
			}
		}
		$configs      = array();
		$config_nodes = $xpath->query( '//config' );
		self::assertInstanceOf( \DOMNodeList::class, $config_nodes );
		foreach ( $config_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$configs[] = $node->getAttribute( 'name' ) . ':' . $node->getAttribute( 'value' );
		}
		sort( $configs );
		if ( array( 'minimum_wp_version:6.5', 'testVersion:8.2-' ) !== $configs ) {
			return true;
		}
		$arguments      = array();
		$argument_nodes = $xpath->query( '//arg' );
		self::assertInstanceOf( \DOMNodeList::class, $argument_nodes );
		foreach ( $argument_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$arguments[] = $node->getAttribute( 'name' ) . ':' . $node->getAttribute( 'value' );
		}
		sort( $arguments );
		if ( array( ':sp', 'basepath:.', 'colors:', 'extensions:php', 'parallel:4' ) !== $arguments ) {
			return true;
		}
		$properties = $xpath->query( '//property' );
		self::assertInstanceOf( \DOMNodeList::class, $properties );
		if ( 1 !== $properties->length ) {
			return true;
		}
		$property = $properties->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $property );
		$values = array();
		foreach ( $property->getElementsByTagName( 'element' ) as $element ) {
			$values[] = $element->getAttribute( 'value' );
		}
		return 'prefixes' !== $property->getAttribute( 'name' ) || array( 'ran_wp_release_updater', 'RAN\\WPReleaseUpdater\\V1\\' ) !== $values;
	}

	public function test_real_occurrence_exceptions_leave_immediate_neighbors_checked(): void {
		foreach ( array(
			array( 'bootstrap.php', 'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound', '$unrelated_new_global = true;' ),
			array( 'src/Provider/GitHub/GitHubReleaseSource.php', 'WordPress.Security.EscapeOutput.ExceptionNotEscaped', 'throw new \\RuntimeException( $unreviewed_message );' ),
			array( 'src/WordPress/NativeOfferProjection.php', 'WordPress.WP.AlternativeFunctions.json_encode_json_encode', 'json_encode( array() );' ),
			array( 'bootstrap.php', 'WordPress.WP.AlternativeFunctions.parse_url_parse_url', 'parse_url( "https://example.test/" );' ),
			array( 'src/WordPress/WordPressAdminChrome.php', 'WordPress.Security.NonceVerification.Recommended', 'isset( $_GET["unverified"] );' ),
			array( 'src/WordPress/NativeOfferProjection.php', 'WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode', 'base64_encode( "unrelated" );' ),
			array( 'src/Runtime/RequestBroker.php', 'WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents', 'file_get_contents( "/tmp/unrelated" );' ),
		) as list( $path, $diagnostic, $probe ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the actual narrowed annotation without executing fixture code.
			$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $path );
			self::assertIsString( $source );
			self::assertStringContainsString( $diagnostic . ' --', $source );
			self::assertNotContains( $diagnostic, $this->inspect_standard( $source ) );
			self::assertContains( $diagnostic, $this->inspect_standard( $source . "\n" . $probe . "\n" ) );
		}
	}

	public function test_inline_property_changes_can_hide_prefix_diagnostics(): void {
		$code   = 'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound';
		$source = "<?php\nfunction rogue_function() {}\n";
		self::assertContains( $code, $this->inspect_standard( $source, null, 'src/FutureTool.php' ) );
		foreach ( array( 'phpcs:set', 'PHPCS:SET', '@codingStandardsChangeSetting' ) as $directive ) {
			$mutated = str_replace( '<?php', "<?php\n// " . $directive . ' WordPress.NamingConventions.PrefixAllGlobals prefixes rogue', $source );
			self::assertNotContains( $code, $this->inspect_standard( $mutated, null, 'src/FutureTool.php' ), $directive );
			self::assertContains( $code, $this->inspect_standard( str_replace( '<?php', '<?php function outside_function() {}', $mutated ), null, 'src/FutureTool.php' ), $directive );
		}
	}

	public function test_phpcs_profile_enforces_owned_naming_fixture_and_script_sniffs(): void {
		$clean     = "<?php\nnamespace Tests;\nclass NamingProbe extends \\PHPUnit\\Framework\\TestCase {\npublic function owned_method(): int { \$owned_value = 1; return \$owned_value; }\n}\n";
		$violation = "<?php\nnamespace Tests;\nclass NamingProbe extends \\PHPUnit\\Framework\\TestCase {\npublic function ownedMethod( \$class ): bool { \$ownedValue = 1; return \$ownedValue === 1 && null !== \$class; }\n}\nfunction unused_probe( \$unused ): int { return 1; }\n";
		$required  = array(
			'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase',
			'WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase',
			'WordPress.PHP.YodaConditions.NotYoda',
			'Generic.CodeAnalysis.UnusedFunctionParameter.Found',
			'Universal.NamingConventions.NoReservedKeywordParameterNames.classFound',
		);
		foreach ( array( 'tests/Archive/ArchiveScanResultTest.php', 'tests/Support/MysqliOptionDatabase.php', 'tests/Integration/wordpress-integration.php', 'tests/Integration/release-source-consumer-proof.php', 'tests/Performance/KernelPerformanceTest.php', 'tests/FutureRoot/NestedTest.php' ) as $path ) {
			self::assertSame( array(), array_values( array_intersect( $required, $this->inspect_standard( $clean, null, $path ) ) ), $path );
			$found = $this->inspect_standard( $violation, null, $path );
			foreach ( $required as $code ) {
				self::assertContains( $code, $found, $path . ': ' . $code );
			}
		}

		$fixture_cases = array(
			'function ownCamelCase() {} $value = $input ?: 1; $GLOBALS["wp_version"] = "6.8"; var_export(array()); base64_encode("x"); base64_decode("eA=="); serialize(array()); unserialize("a:0:{}"); mysqli_init(); mysqli_real_connect($db); mysqli_report(MYSQLI_REPORT_STRICT); echo $unescaped; eval($fixture); try { fixture_probe(); } catch (Exception $failure) {} for ($i=0; $i<count($items); ++$i) {} $value = "one" . "two"; $token = "id" . ++$sequence; apply_filters("update_plugins_github.com", false); class DuplicateFixture {} class DuplicateFixture {}' => array(
				'WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid',
				'Universal.Operators.DisallowShortTernary.Found',
				'WordPress.WP.GlobalVariablesOverride.Prohibited',
				'WordPress.PHP.DevelopmentFunctions.error_log_var_export',
				'WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode',
				'WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode',
				'WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize',
				'WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize',
				'WordPress.DB.RestrictedFunctions.mysql_mysqli_init',
				'WordPress.DB.RestrictedFunctions.mysql_mysqli_real_connect',
				'WordPress.DB.RestrictedFunctions.mysql_mysqli_report',
				'WordPress.Security.EscapeOutput.OutputNotEscaped',
				'Squiz.PHP.Eval.Discouraged',
				'Generic.CodeAnalysis.EmptyStatement.DetectedCatch',
				'Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed',
				'Generic.Strings.UnnecessaryStringConcat.Found',
				'Squiz.Operators.IncrementDecrementUsage.NoBrackets',
				'WordPress.NamingConventions.ValidHookName.UseUnderscores',
				'Generic.Classes.DuplicateClassName.Found',
			),
			'namespace { class FixtureOne {} function fixture_helper() {} } namespace Tests\Other { class FixtureTwo {} }' => array(
				'Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden',
				'Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden',
				'Universal.Namespaces.OneDeclarationPerFile.MultipleFound',
				'Universal.Files.SeparateFunctionsFromOO.Mixed',
				'Generic.Files.OneObjectStructurePerFile.MultipleFound',
			),
		);
		foreach ( array( 'tests/Integration/wordpress-integration.php', 'tests/FutureRoot/Nested/FixtureProbe.php' ) as $path ) {
			foreach ( $fixture_cases as $snippet => $codes ) {
				$found = $this->inspect_standard( '<?php ' . $snippet, null, $path );
				foreach ( $codes as $code ) {
					self::assertContains( $code, $found, $path . ': ' . $code );
				}
			}
		}

		foreach ( array( 'src/FutureProbe.php', 'runtime.php', 'bootstrap.php' ) as $path ) {
			$found = array_merge(
				$this->inspect_standard( '<?php namespace Tests;', null, $path ),
				$this->inspect_standard( '<?php $unprefixed = 1; function Tests_probe() {} class Tests_Probe {} const Tests_PROBE = 1;', null, $path )
			);
			foreach ( array( 'NonPrefixedNamespaceFound', 'NonPrefixedVariableFound', 'NonPrefixedFunctionFound', 'NonPrefixedClassFound', 'NonPrefixedConstantFound' ) as $suffix ) {
				self::assertContains( 'WordPress.NamingConventions.PrefixAllGlobals.' . $suffix, $found, $path );
			}
		}

		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect maintained harness annotations without executing the mutated probe.
		$integration = file_get_contents( $root . '/tests/Integration/wordpress-integration.php' );
		self::assertIsString( $integration );
		self::assertStringNotContainsString( 'phpcs:disable', $integration );
		self::assertContains( 'WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid', $this->inspect_standard( $integration . "\nfunction ownedProbe() {}", null, 'tests/Integration/wordpress-integration.php' ) );

		$script_probe = 'function ownedProbe() {} $post = 1; $value = $input ?: 1;';
		foreach ( array( 'scripts/lint-php.php', 'scripts/sync-updater-support.php', 'scripts/Future.php' ) as $path ) {
			$source = '<?php ';
			if ( 'scripts/Future.php' !== $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect standalone script annotations without executing the script or mutated probe.
				$source = file_get_contents( $root . '/' . $path );
				self::assertIsString( $source );
			}
			$found = $this->inspect_standard( $source . "\n" . $script_probe, null, $path );
			self::assertContains( 'WordPress.WP.GlobalVariablesOverride.Prohibited', $found, $path );
			self::assertContains( 'WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid', $found, $path );
			self::assertContains( 'Universal.Operators.DisallowShortTernary.Found', $found, $path );
		}
	}

	public function test_prefix_all_globals_stays_enforced_under_src_tests_and_ancestor_tests_directories(): void {
		$unprefixed = "<?php\nfunction unprefixed_production_helper(): void {}\n";
		self::assertContains(
			'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound',
			$this->inspect_standard( $unprefixed, null, 'src/tests/Production.php' )
		);
		self::assertContains(
			'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound',
			$this->inspect_standard( $unprefixed, null, 'tests/checkout/src/Production.php' )
		);
		self::assertNotContains(
			'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound',
			$this->inspect_standard( $unprefixed, null, 'tests/ExampleFixtureTest.php' )
		);
	}

	/** @return list<string> */
	private function inspect_standard( string $source, ?string $ruleset = null, string $relative_path = 'standards/probe.php' ): array {
		$root = dirname( __DIR__, 2 );
		$this->write_fixture( $relative_path, $source );
		$standard = $root . '/.phpcs.xml';
		if ( null !== $ruleset ) {
			$this->write_fixture( 'standards/probe.xml', $ruleset );
			$standard = $this->fixture . '/standards/probe.xml';
		}
		$result  = $this->run_command( array( PHP_BINARY, $root . '/vendor/bin/phpcs', '--standard=' . $standard, '--report=json', '--no-colors', '--parallel=1', '-q', $this->fixture . '/' . $relative_path ), $root );
		$report  = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );
		$sources = array();
		foreach ( $report['files'] as $file ) {
			foreach ( $file['messages'] as $message ) {
				$sources[] = $message['source'];
			}
		}
		return $sources;
	}

	private function has_inline_property_override( string $source ): bool {
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) && 1 === preg_match( '/(?:@?phpcs:set|@codingStandardsChangeSetting)\\b/i', $token[1] ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_every_maintained_test_is_selected_by_the_isolated_runner(): void {
		$root     = dirname( __DIR__, 2 );
		$expected = array_map( static fn ( string $file ): string => 'tests/' . $file, $this->maintained_files( $root . '/tests', array() ) );
		self::assertSame( $expected, $this->analyzed_files( $root, $root . '/phpstan-tests.neon', 8, array( $root . '/tests' ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify the canonical aggregate runs analysis, rather than only exposing the discovered file list.
		$manifest = file_get_contents( $root . '/composer.json' );
		self::assertIsString( $manifest );
		$composer = json_decode( $manifest, true, 512, JSON_THROW_ON_ERROR );
		self::assertContains( '@analyze', $composer['scripts']['check'] );
		self::assertContains( 'php scripts/analyze-tests.php', $composer['scripts']['analyze'] );

		$result = $this->run_command( array( PHP_BINARY, $root . '/scripts/analyze-tests.php', '--list' ), $root );
		self::assertSame( 0, $result['exit'], $result['output'] );
		$selected = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( $expected, array_map( static fn ( string $file ): string => str_replace( DIRECTORY_SEPARATOR, '/', substr( $file, strlen( $root ) + 1 ) ), $selected ) );
	}

	public function test_future_test_files_are_selected_and_analyzed_in_separate_symbol_worlds(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exercise the actual test profile on isolated synthetic declarations without changing repository files.
		$config = file_get_contents( $root . '/phpstan-tests.neon' );
		self::assertIsString( $config );
		$config = str_replace( 'vendor/szepeviktor/phpstan-wordpress/extension.neon', str_replace( '\\', '/', $root ) . '/vendor/szepeviktor/phpstan-wordpress/extension.neon', $config );
		$this->write_fixture( 'src/Existing.php', '<?php' );
		$this->write_fixture( 'tests/NewRoot/First.php', '<?php function add_filter(string $hook, mixed $callback, int $priority, int $accepted): void {}' );
		$this->write_fixture( 'tests/NewRoot/Nested/Second.php', '<?php add_filter("ran_test", static fn(): bool => true);' );
		$this->write_fixture( 'tests.neon', $config );
		$expected = array( 'tests/NewRoot/First.php', 'tests/NewRoot/Nested/Second.php' );
		self::assertSame( $expected, $this->analyzed_files( $this->fixture, $this->fixture . '/tests.neon', 8, array( $this->fixture . '/tests' ) ) );
		$this->write_fixture( 'level-seven.neon', str_replace( 'level: 8', 'level: 7', $config ) );
		$rejected = false;
		try {
			$this->analyzed_files( $this->fixture, $this->fixture . '/level-seven.neon', 8, array( $this->fixture . '/tests' ) );
		} catch ( AssertionFailedError $error ) {
			$rejected = true;
		}
		self::assertTrue( $rejected, 'The effective test profile must reject a Level 7 downgrade.' );
		foreach ( $expected as $file ) {
			$result = $this->analyze_fixture( $this->fixture . '/tests.neon', array( $this->fixture . '/' . $file ) );
			self::assertSame( 0, $result['exit'], $result['output'] );
		}

		$this->write_fixture( 'combined.neon', $config . "\tpaths:\n\t\t- tests\n" );
		$combined = '';
		foreach ( $expected as $file ) {
			$result    = $this->analyze_fixture( $this->fixture . '/combined.neon', array( $this->fixture . '/' . $file ) );
			$combined .= $result['output'];
		}
		self::assertStringContainsString( 'arguments.count', $combined );
		$this->write_fixture( 'tests/NewRoot/Nested/Second.php', '<?php function ran_isolated_probe(string $value): int { return $value; }' );
		$result = $this->analyze_fixture( $this->fixture . '/tests.neon', array( $this->fixture . '/tests/NewRoot/Nested/Second.php' ) );
		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'return.type', $result['output'] );
		$this->write_fixture( 'excluded.neon', $config . "\texcludePaths:\n\t\tanalyseAndScan:\n\t\t\t- tests/NewRoot/Nested/*\n" );
		self::assertSame( array( 'tests/NewRoot/Nested/Second.php' ), array_values( array_diff( $expected, $this->analyzed_files( $this->fixture, $this->fixture . '/excluded.neon', 8, array( $this->fixture . '/tests' ) ) ) ) );
	}

	public function test_serial_and_parallel_runner_preserve_discovery_isolation_and_failures(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exercise the real runner in a private fixture without modifying repository sources.
		$runner = file_get_contents( $root . '/scripts/analyze-tests.php' );
		self::assertIsString( $runner );
		$this->write_fixture( 'scripts/analyze-tests.php', $runner );
		$this->write_fixture( 'vendor/autoload.php', '<?php require ' . var_export( $root . '/vendor/autoload.php', true ) . ';' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a trusted local dependency path as fixture PHP source.
		$this->write_fixture( 'vendor/bin/phpstan', '<?php require ' . var_export( $root . '/vendor/bin/phpstan', true ) . ';' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode the locked analyzer path without copying or executing test fixtures.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preserve the real profile and its production-only symbol scan in the private fixture.
		$config = file_get_contents( $root . '/phpstan-tests.neon' );
		self::assertIsString( $config );
		$this->write_fixture( 'phpstan-tests.neon', str_replace( 'vendor/szepeviktor/phpstan-wordpress/extension.neon', $root . '/vendor/szepeviktor/phpstan-wordpress/extension.neon', $config ) );
		$this->write_fixture( 'src/Empty.php', '<?php' );
		$this->write_fixture( 'tests/First.php', '<?php function ran_isolated_probe(): int { return 1; } echo ran_isolated_probe();' );
		$this->write_fixture( 'tests/NewRoot/Second.php', '<?php function ran_isolated_probe(string $value): string { return $value; } echo ran_isolated_probe("valid");' );
		$this->write_fixture( 'tests/NewRoot/Nested/Third.php', '<?php function ran_nullable_probe(?DateTimeImmutable $value): int { return $value->getTimestamp(); } echo ran_nullable_probe(null);' );
		$this->write_fixture( 'tests/YNew.php', '<?php function ran_split_probe(): int { return 1; }' );
		$this->write_fixture( 'tests/ZLast.php', '<?php function ran_last_probe(): int { return "invalid"; }' );
		$command = array( PHP_BINARY, $this->fixture . '/scripts/analyze-tests.php' );
		foreach ( array( '1', '2', '4' ) as $workers ) {
			$environment = array_merge( getenv(), array( 'PHPSTAN_TEST_PROCESSES' => $workers ) );
			$result      = $this->run_command( $command, $this->fixture, $environment );
			self::assertSame( 1, $result['exit'], $result['output'] );
			self::assertStringContainsString( '5 files in 2 groups; ' . $workers . ' processes.', $result['output'] );
			self::assertStringContainsString( 'Third.php', $result['output'] );
			self::assertStringContainsString( 'ZLast.php', $result['output'] );
			self::assertStringContainsString( 'method.nonObject', $result['output'] );
			self::assertStringContainsString( 'return.type', $result['output'] );
			self::assertStringNotContainsString( 'arguments.count', $result['output'] );
		}
		$this->write_fixture( 'tests/NewRoot/Nested/Third.php', '<?php function ran_new_probe(): int { return 1; }' );
		$this->write_fixture( 'tests/ZLast.php', '<?php function ran_last_probe(): int { return 1; }' );
		$this->write_fixture( 'tests/CleanWordPressCaller.php', '<?php add_filter("ran_test", static fn(): bool => true);' );
		$this->write_fixture( 'tests/ForeignFilterStub.php', '<?php function add_filter(string $hook, mixed $callback, int $priority, int $accepted): void { $GLOBALS["ran_probe"][] = array($hook, $callback, $priority, $accepted); }' );
		foreach ( array(
			'false' => '1',
			'true'  => '4',
		) as $github_actions => $workers ) {
			$result = $this->run_command(
				$command,
				$this->fixture,
				array_merge(
					getenv(),
					array(
						'PHPSTAN_TEST_PROCESSES' => '',
						'GITHUB_ACTIONS'         => $github_actions,
					)
				)
			);
			self::assertSame( 0, $result['exit'], $result['output'] );
			self::assertStringContainsString( '7 files in 3 groups; ' . $workers . ' processes.', $result['output'] );
		}
		$result = $this->run_command( $command, $this->fixture, array_merge( getenv(), array( 'PHPSTAN_TEST_PROCESSES' => '3' ) ) );
		self::assertSame( 2, $result['exit'] );
		self::assertStringContainsString( 'must be 1, 2 or 4', $result['output'] );
	}

	public function test_batched_runner_separates_phpdoc_conflicts_and_cross_file_foreign_references(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exercise the real runner in a private fixture without modifying repository sources.
		$runner = file_get_contents( $root . '/scripts/analyze-tests.php' );
		self::assertIsString( $runner );
		$this->write_fixture( 'scripts/analyze-tests.php', $runner );
		$this->write_fixture( 'vendor/autoload.php', '<?php require ' . var_export( $root . '/vendor/autoload.php', true ) . ';' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode a trusted local dependency path as fixture PHP source.
		$this->write_fixture( 'vendor/bin/phpstan', '<?php require ' . var_export( $root . '/vendor/bin/phpstan', true ) . ';' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Encode the locked analyzer path without copying or executing test fixtures.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Preserve the real profile and its production-only symbol scan in the private fixture.
		$config = file_get_contents( $root . '/phpstan-tests.neon' );
		self::assertIsString( $config );
		$this->write_fixture( 'phpstan-tests.neon', str_replace( 'vendor/szepeviktor/phpstan-wordpress/extension.neon', $root . '/vendor/szepeviktor/phpstan-wordpress/extension.neon', $config ) );
		$this->write_fixture( 'src/Empty.php', '<?php' );

		$command     = array( PHP_BINARY, $this->fixture . '/scripts/analyze-tests.php' );
		$environment = array_merge( getenv(), array( 'PHPSTAN_TEST_PROCESSES' => '1' ) );

		// Case 1: identical native signatures with differing PHPDoc return contracts must land in separate batches.
		$this->write_fixture( 'tests/DocIntProbe.php', "<?php\n/** @return list<int> */\nfunction probe(): array { return array( 1 ); }\n/** @param list<int> \$items */\nfunction consume_int_probe( array \$items ): int { return \$items[0] ?? 0; }\necho consume_int_probe( probe() );\n" );
		$this->write_fixture( 'tests/DocStringProbe.php', "<?php\n/** @return list<string> */\nfunction probe(): array { return array( 'ok' ); }\n/** @param list<string> \$items */\nfunction consume_string_probe( array \$items ): string { return \$items[0] ?? ''; }\necho consume_string_probe( probe() );\n" );
		$phpdoc_result = $this->run_command( $command, $this->fixture, $environment );
		self::assertSame( 0, $phpdoc_result['exit'], $phpdoc_result['output'] );
		self::assertStringContainsString( '2 files in 2 groups; 1 processes.', $phpdoc_result['output'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the first fixture pair before exercising the second pair in the same private fixture root.
		unlink( $this->fixture . '/tests/DocIntProbe.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the first fixture pair before exercising the second pair in the same private fixture root.
		unlink( $this->fixture . '/tests/DocStringProbe.php' );

		// Case 2: a foreign-pool file declaring an unrelated stub and calling add_filter() must not be shadowed by an incompatible add_filter() stub.
		$this->write_fixture( 'tests/ForeignFilterStub.php', "<?php\nfunction add_filter( string \$tag, callable \$cb, int \$priority, int \$args ): bool { \$GLOBALS['ran_probe'][] = array( \$tag, \$cb, \$priority, \$args ); return true; }\n" );
		$this->write_fixture( 'tests/UnrelatedForeignCaller.php', "<?php\nfunction wp_probe(): void { \$GLOBALS['ran_probe'][] = 1; }\nadd_filter( 'hook', static fn ( mixed \$value ): mixed => \$value );\n" );
		$shadow_result = $this->run_command( $command, $this->fixture, $environment );
		self::assertSame( 0, $shadow_result['exit'], $shadow_result['output'] );
		self::assertStringContainsString( '2 files in 2 groups; 1 processes.', $shadow_result['output'] );
		self::assertStringNotContainsString( 'arguments.count', $shadow_result['output'] );
	}

	public function test_parallel_php_syntax_linter_reports_all_failures_in_sorted_order_and_validates_workers(): void {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exercise the real parallel linter in a private fixture without modifying repository sources.
		$linter = file_get_contents( $root . '/scripts/lint-php.php' );
		self::assertIsString( $linter );
		$this->write_fixture( 'scripts/lint-php.php', $linter );
		$this->write_fixture( 'src/Alpha.php', '<?php $alpha = 1;' );
		$this->write_fixture( 'tests/Beta.php', '<?php $beta = 2;' );
		$this->write_fixture( 'tests/Gamma.php', '<?php $gamma = 3;' );

		$command = array( PHP_BINARY, $this->fixture . '/scripts/lint-php.php' );
		foreach ( array( '1', '4' ) as $workers ) {
			$result = $this->run_command( $command, $this->fixture, array_merge( getenv(), array( 'PHP_LINT_PROCESSES' => $workers ) ) );
			self::assertSame( 0, $result['exit'], $result['output'] );
			self::assertStringContainsString( 'PASS PHP syntax lint (4 files)', $result['output'] );
		}

		$this->write_fixture( 'src/Alpha.php', '<?php function broken_alpha( {' );
		$this->write_fixture( 'tests/Gamma.php', '<?php function broken_gamma( {' );
		$failed = $this->run_command( $command, $this->fixture, array_merge( getenv(), array( 'PHP_LINT_PROCESSES' => '4' ) ) );
		self::assertNotSame( 0, $failed['exit'] );
		$alpha_pos = strpos( $failed['output'], 'Alpha.php' );
		$gamma_pos = strpos( $failed['output'], 'Gamma.php' );
		self::assertIsInt( $alpha_pos, $failed['output'] );
		self::assertIsInt( $gamma_pos, $failed['output'] );
		self::assertLessThan( $gamma_pos, $alpha_pos );

		foreach ( array( '0', '17', 'abc' ) as $invalid ) {
			$rejected = $this->run_command( $command, $this->fixture, array_merge( getenv(), array( 'PHP_LINT_PROCESSES' => $invalid ) ) );
			self::assertSame( 2, $rejected['exit'] );
			self::assertStringContainsString( 'between 1 and 16', $rejected['output'] );
		}
	}

	public function test_exact_negative_contract_annotations_do_not_hide_the_next_occurrence(): void {
		$cases = array(
			array( 'Archive/PackageIdentityValidatorTest.php', 'expr.resultUnused', '<?php $object = new stdClass();', 'clone $object;' ),
			array( 'Integration/real-mysql-cas-proof.php', 'function.alreadyNarrowedType', '<?php', 'if (is_array(array())) { echo 1; }' ),
			array( 'Architecture/ProductionAnalysisCoverageTest.php', 'phpstanApi.constructor', '<?php', 'new \\PHPStan\\File\\FileExcluder(new \\PHPStan\\File\\FileHelper(__DIR__), array());' ),
		);
		foreach ( $cases as [$file, $identifier, $prefix, $statement] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reuse the actual occurrence-local annotation so the negative control protects its current scope.
			$source = file_get_contents( dirname( __DIR__ ) . '/' . $file );
			self::assertIsString( $source );
			self::assertSame( 1, preg_match( '/\/\/ @phpstan-ignore ' . preg_quote( $identifier, '/' ) . '[^\r\n]*/', $source, $matches ) );
			if ( ! isset( $matches[0] ) ) {
				self::fail( 'Required source capture is missing.' );
			}
			$this->write_fixture( 'src/Probe.php', $prefix . "\n" . $statement . ' ' . $matches[0] . "\n" );
			$config = $this->fixture_config();
			$result = $this->analyze_fixture( $config );
			self::assertSame( 0, $result['exit'], $result['output'] );
			$this->write_fixture( 'src/Probe.php', $prefix . "\n" . $statement . ' ' . $matches[0] . "\n" . $statement . "\n" );
			$result = $this->analyze_fixture( $config );
			self::assertSame( 1, $result['exit'] );
			self::assertStringContainsString( $identifier, $result['output'] );
			self::assertStringNotContainsString( 'ignore.unmatchedIdentifier', $result['output'] );
		}
	}

	public function test_every_maintained_script_is_directly_analyzed(): void {
		$root     = dirname( __DIR__, 2 );
		$expected = array_map( static fn ( string $file ): string => 'scripts/' . $file, $this->maintained_files( $root . '/scripts', array() ) );
		self::assertSame( $expected, $this->analyzed_files( $root, $root . '/phpstan-tools.neon' ) );
	}

	public function test_new_and_split_scripts_are_covered_and_exclusions_are_detected(): void {
		$this->write_fixture( 'scripts/NewTool.php', '<?php' );
		$this->write_fixture( 'scripts/Nested/Split.php', '<?php' );
		$this->write_fixture( 'scripts/tests/Tool.php', '<?php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the real tool profile to exercise its effective discovery without editing repository sources.
		$config = file_get_contents( dirname( __DIR__, 2 ) . '/phpstan-tools.neon' );
		self::assertIsString( $config );
		$this->write_fixture( 'tools.neon', $config );
		$expected = array_map( static fn ( string $file ): string => 'scripts/' . $file, $this->maintained_files( $this->fixture . '/scripts', array() ) );
		self::assertSame( $expected, $this->analyzed_files( $this->fixture, $this->fixture . '/tools.neon' ) );
		$this->write_fixture( 'tools-excluded.neon', $config . "\texcludePaths:\n\t\tanalyseAndScan:\n\t\t\t- scripts/Nested/*\n" );
		self::assertSame( array( 'scripts/Nested/Split.php' ), array_values( array_diff( $expected, $this->analyzed_files( $this->fixture, $this->fixture . '/tools-excluded.neon' ) ) ) );
	}

	public function test_new_script_body_is_checked_by_the_tool_profile(): void {
		$this->write_fixture( 'scripts/NewTool.php', '<?php function ran_release_tool_probe(): int { return "invalid"; }' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Use the repository profile in an isolated fixture to prove body analysis at the configured level.
		$config = file_get_contents( dirname( __DIR__, 2 ) . '/phpstan-tools.neon' );
		self::assertIsString( $config );
		$this->write_fixture( 'tools.neon', $config );
		$result = $this->analyze_fixture( $this->fixture . '/tools.neon' );
		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'return.type', $result['output'] );
		$this->write_fixture( 'scripts/NewTool.php', '<?php function ran_release_tool_probe(): int { return 1; }' );
		$result = $this->analyze_fixture( $this->fixture . '/tools.neon' );
		self::assertSame( 0, $result['exit'], $result['output'] );
	}

	public function test_new_root_nested_and_relocated_sources_are_covered(): void {
		$this->write_fixture( 'bootstrap.php', '<?php' );
		$this->write_fixture( 'src/Original.php', '<?php' );
		$this->write_fixture( 'new-entrypoint.php', '<?php' );
		$this->write_fixture( 'new-production/Deep/Split.php', '<?php' );
		$this->write_fixture( 'src/NewArea/Nested.php', '<?php' );
		$this->write_fixture( 'src/tests/Production.php', '<?php' );
		$this->write_fixture( 'src/Dependency/ArchiveSafety.php', '<?php' );
		foreach ( self::NON_PRODUCTION_ROOTS as $directory ) {
			$this->write_fixture( $directory . '/Excluded.php', '<?php' );
		}
		$config = $this->fixture_config();
		self::assertSame( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate a production split/relocation inside the private fixture without editing real sources.
		rename( $this->fixture . '/src/Original.php', $this->fixture . '/new-production/Deep/Relocated.php' );
		self::assertSame( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) );
		self::assertContains( 'new-production/Deep/Relocated.php', $this->analyzed_files( $this->fixture, $config ) );
	}

	public function test_a_file_list_cannot_silently_omit_new_production(): void {
		$this->write_fixture( 'bootstrap.php', '<?php' );
		$this->write_fixture( 'src/NewArea/Split.php', '<?php' );
		$config = $this->fixture_config( false );
		self::assertSame( array( 'src/NewArea/Split.php' ), array_values( array_diff( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) ) ) );
	}

	public function test_extensionless_php_entrypoint_requires_analysis_coverage(): void {
		$this->write_fixture( 'src/Existing.php', '<?php' );
		$this->write_fixture( 'bin/ran-entrypoint', "#!/usr/bin/env php\n<?php\necho 'fixture';\n" );
		$this->write_fixture( 'bin/uppercase-entrypoint', '<?PHP echo 1;' );
		$this->write_fixture( 'bin/echo-entrypoint', '<?= 1;' );
		$this->write_fixture( 'src/fixture.inc', '<?php echo 1;' );
		$this->write_fixture( 'LICENSE', 'Ordinary non-PHP extensionless documentation.' );
		$config = $this->fixture_config();
		self::assertSame( array( 'bin/echo-entrypoint', 'bin/ran-entrypoint', 'bin/uppercase-entrypoint', 'src/fixture.inc' ), array_values( array_diff( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) ) ) );
	}

	public function test_templates_cannot_hide_after_html_or_under_new_suffixes(): void {
		$expected = array();
		foreach ( array( 'src', 'scripts', 'tests' ) as $scope ) {
			foreach ( array( 'phtml', 'tpl', 'invented', 'inc', 'html', 'htm', '' ) as $extension ) {
				$path = $scope . '/template' . ( '' === $extension ? '' : '.' . $extension );
				$this->write_fixture( $path, "\xEF\xBB\xBF<div>" . str_repeat( ' ', 300 ) . '</div><?= 1; ?><?PHP function ran_template_probe(): int { return "invalid"; }' );
				$expected[] = $path;
			}
		}
		$this->write_fixture( 'README.md', "Example:\n```php\n<?php echo 1;\n```" );
		$this->write_fixture( 'entrypoint.md', '<?php echo 1;' );
		$expected[] = 'entrypoint.md';
		sort( $expected );
		self::assertSame( $expected, $this->maintained_files( $this->fixture, array() ) );
	}

	public function test_bare_short_tags_are_discovered_independently_of_runtime_settings(): void {
		$source = '<div>Preview</div><? echo "ran-short-tag-executed"; ?>';
		$this->write_fixture( 'probe.phtml', $source );
		foreach ( array( '0', '1' ) as $setting ) {
			$result = $this->run_command( array( PHP_BINARY, '-d', 'short_open_tag=' . $setting, $this->fixture . '/probe.phtml' ), $this->fixture );
			self::assertSame( 0, $result['exit'] );
			self::assertSame( '1' === $setting ? '<div>Preview</div>ran-short-tag-executed' : $source, $result['output'] );
		}
		$expected = array( 'probe.phtml' );
		foreach ( array( 'src', 'scripts', 'tests' ) as $scope ) {
			foreach ( array( 'phtml', 'inc', 'html', 'htm', 'tpl', 'xml', 'invented', '' ) as $extension ) {
				$path = $scope . '/short-tag' . ( '' === $extension ? '' : '.' . $extension );
				$this->write_fixture( $path, "\xEF\xBB\xBF" . str_repeat( ' ', 300 ) . $source );
				$expected[] = $path;
			}
		}
		$this->write_fixture( 'README.md', "Example:\n```php\n<? echo 1; ?>\n```" );
		$this->write_fixture( 'entrypoint.md', '<? echo 1;' );
		$expected[] = 'entrypoint.md';
		sort( $expected );
		self::assertSame( $expected, $this->maintained_files( $this->fixture, array() ) );
	}

	public function test_only_a_genuine_leading_xml_declaration_is_treated_as_data(): void {
		$this->write_fixture( 'declaration.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><example/>' );
		self::assertSame( array(), $this->maintained_files( $this->fixture ) );
		foreach ( array( '<?xmlfoo echo "invalid"; ?>', '<?xml version="1.0"?><example/><? echo "invalid"; ?>' ) as $source ) {
			$this->write_fixture( 'declaration.xml', $source );
			self::assertSame( array( 'declaration.xml' ), $this->maintained_files( $this->fixture ) );
		}
	}

	public function test_effective_production_and_tool_ignores_are_rejected(): void {
		foreach ( array( 'production', 'tools' ) as $profile ) {
			$path = 'tools' === $profile ? 'scripts/Probe.php' : 'src/Probe.php';
			$this->write_fixture( $path, '<?php function ran_ignore_probe(): int { return "invalid"; }' );
			$config = $this->fixture_config();
			if ( 'tools' === $profile ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exercise the canonical tooling profile in the private fixture.
				$source = file_get_contents( dirname( __DIR__, 2 ) . '/phpstan-tools.neon' );
				self::assertIsString( $source );
				$this->write_fixture( 'tools.neon', $source );
				$config = $this->fixture . '/tools.neon';
			}
			$result = $this->analyze_fixture( $config );
			self::assertSame( 1, $result['exit'] );
			self::assertStringContainsString( 'return.type', $result['output'] );
			foreach ( array( false, true ) as $imported ) {
				$ignore = "parameters:\n\tignoreErrors:\n\t\t- identifier: return.type\n\t\t  path: " . $path . "\n";
				$this->write_fixture( 'ignore.neon', $ignore );
				$this->write_fixture( 'weakened.neon', "includes:\n\t- " . $config . "\n" . ( $imported ? "\t- ignore.neon\n" : $ignore ) );
				$weakened = $this->fixture . '/weakened.neon';
				$result   = $this->analyze_fixture( $weakened );
				self::assertSame( 0, $result['exit'], $result['output'] );
				$rejected = false;
				try {
					$this->analyzed_files( $this->fixture, $weakened );
				} catch ( AssertionFailedError $error ) {
					self::assertStringContainsString( 'Effective analysis ignores require explicit review.', $error->getMessage() );
					$rejected = true;
				}
				self::assertTrue( $rejected, 'The effective coverage guard must reject a suppressed diagnostic.' );
			}
		}
	}

	public function test_effective_exclusions_cannot_hide_maintained_production(): void {
		$this->write_fixture( 'bootstrap.php', '<?php' );
		$this->write_fixture( 'src/Dependency/ArchiveSafety.php', '<?php' );
		$config = $this->fixture_config( true, "\t\t\t- src/Dependency/ArchiveSafety.php\n" );
		self::assertSame( array( 'src/Dependency/ArchiveSafety.php' ), array_values( array_diff( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) ) ) );
	}

	public function test_uppercase_php_cannot_escape_independent_discovery(): void {
		$this->write_fixture( 'new-production/Split.PHP', '<?php' );
		$config = $this->fixture_config();
		self::assertSame( array( 'new-production/Split.PHP' ), $this->maintained_files( $this->fixture ) );
		self::assertSame( array( 'new-production/Split.PHP' ), array_values( array_diff( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) ) ) );
	}

	public function test_a_production_stub_is_not_counted_as_direct_analysis(): void {
		$this->write_fixture( 'src/Production.php', '<?php' );
		$config = $this->fixture_config( true, "\tstubFiles:\n\t\t- src/Production.php\n" );
		self::assertSame( array( 'src/Production.php' ), array_values( array_diff( $this->maintained_files( $this->fixture ), $this->analyzed_files( $this->fixture, $config ) ) ) );
	}

	public function test_development_constants_cannot_change_production_inference(): void {
		$this->write_fixture( 'src/Production.php', '<?php function ran_release_coverage_probe(): int { return RAN_RELEASE_COVERAGE_FIXTURE; }' );
		$this->write_fixture( 'tests/Fixture.php', '<?php const RAN_RELEASE_COVERAGE_FIXTURE = 42;' );
		$config   = $this->fixture_config();
		$isolated = $this->analyze_fixture( $config );
		self::assertSame( 1, $isolated['exit'] );
		self::assertStringContainsString( 'RAN_RELEASE_COVERAGE_FIXTURE', $isolated['output'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the isolated configuration to reproduce the analysis-only exclusion regression.
		$contents = file_get_contents( $config );
		self::assertIsString( $contents );
		$this->write_fixture( 'analysis-only.neon', str_replace( 'analyseAndScan:', 'analyse:', $contents, $replacements ) );
		self::assertSame( 1, $replacements );
		$leaked = $this->analyze_fixture( $this->fixture . '/analysis-only.neon' );
		self::assertSame( 0, $leaked['exit'], $leaked['output'] );
	}

	/**
	 * @param list<string> $paths Explicit per-file worlds, matching the test runner.
	 * @return array{exit: int, output: string}
	 */
	private function analyze_fixture( string $config, array $paths = array() ): array {
		return $this->run_command( array_merge( array( PHP_BINARY, dirname( __DIR__, 2 ) . '/vendor/bin/phpstan', 'analyse', '--configuration=' . $config, '--no-progress', '--memory-limit=512M', '--error-format=json' ), $paths ), $this->fixture );
	}

	/**
	 * @param list<string> $command Locked tool invocation.
	 * @param array<string, string>|null $environment Child-only overrides with the inherited environment.
	 * @return array{exit: int, output: string}
	 */
	private function run_command( array $command, string $directory, ?array $environment = null ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Exercise the locked analyzer on disposable source bytes to prove reflection isolation, without loading fixture code in this process.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$directory,
			$environment
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the analyzer subprocess output pipe owned by this test.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the analyzer subprocess error pipe owned by this test.
		fclose( $pipes[2] );
		return array(
			'exit'   => proc_close( $process ),
			'output' => $output,
		);
	}

	/**
	 * @param list<string> $excluded_roots Root-relative non-maintained boundaries.
	 * @return list<string>
	 */
	private function maintained_files( string $root, array $excluded_roots = self::NON_PRODUCTION_ROOTS ): array {
		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $root, RecursiveDirectoryIterator::SKIP_DOTS ),
				static function ( SplFileInfo $file ) use ( $root, $excluded_roots ): bool {
					$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
					return ! in_array( explode( DIRECTORY_SEPARATOR, $relative )[0], $excluded_roots, true );
				}
			)
		);
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && $this->is_php_source( $file ) ) {
				$files[] = str_replace( DIRECTORY_SEPARATOR, '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $files );
		return $files;
	}

	private function is_php_source( SplFileInfo $file ): bool {
		if ( 'php' === strtolower( $file->getExtension() ) ) {
			return true;
		}
		// Markdown contains documented PHP examples; all other suffixes may be executable templates.
		$documentation = 'md' === strtolower( $file->getExtension() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect complete template bytes without execution; Markdown examples retain a bounded entrypoint check.
		$source = $documentation ? file_get_contents( $file->getPathname(), false, null, 0, 256 ) : file_get_contents( $file->getPathname() );
		self::assertIsString( $source );
		// Strip only a genuine leading XML declaration; later processing instructions may be PHP.
		$source = preg_replace(
			'~\A(?:\xEF\xBB\xBF)?<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"1\.[01]"|\'1\.[01]\')(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(?:"[A-Za-z][A-Za-z0-9._-]*"|\'[A-Za-z][A-Za-z0-9._-]*\'))?(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(?:"(?:yes|no)"|\'(?:yes|no)\'))?[ \t\r\n]*\?>~',
			'',
			$source
		);
		self::assertIsString( $source );
		return 1 === preg_match( $documentation ? '/\\A(?:\\xEF\\xBB\\xBF)?(?:#![^\\r\\n]*\\r?\\n)?[ \\t\\r\\n]*<\\?/' : '/<\\?/', $source );
	}

	/**
	 * @param list<string> $paths Explicit selection for the isolated test runner.
	 * @return list<string>
	 */
	private function analyzed_files( string $root, string $config, int $level = 8, array $paths = array() ): array {
		$container = ( new ContainerFactory( $root ) )->create( $this->fixture . '/.phpunit.cache/container', array( $config ), $paths );
		self::assertSame( $level, $container->getParameter( 'level' ) );
		self::assertSame( array(), $container->getParameter( 'ignoreErrors' ), 'Effective analysis ignores require explicit review.' );
		self::assertTrue( $container->getParameter( 'reportUnmatchedIgnoredErrors' ) );

		// Use the same effective finder, extensions and exclusions as PHPStan's command.
		$files = $container->getService( 'fileFinderAnalyse' )->findFiles( array() === $paths ? $container->getParameter( 'paths' ) : $paths )->getFiles();
		// PHPStan's command removes configured stubs after discovery; their declarations are not directly analyzed bodies.
		$stub_excluder = new FileExcluder( new FileHelper( $root ), $container->getParameter( 'stubFiles' ) ); // @phpstan-ignore phpstanApi.constructor, phpstanApi.constructor (Match the locked PHPStan CLI stub filter; effective-selection regression tests protect this internal API dependency.)
		$files         = array_values( array_filter( $files, static fn ( string $file ): bool => ! $stub_excluder->isExcludedFromAnalysing( $file ) ) ); // @phpstan-ignore phpstanApi.method (Match the locked PHPStan CLI stub filter; effective-selection regression tests protect this internal API dependency.)
		$files         = array_map( static fn ( string $file ): string => str_replace( DIRECTORY_SEPARATOR, '/', substr( $file, strlen( $root ) + 1 ) ), $files );
		sort( $files );
		return $files;
	}

	private function fixture_config( bool $inclusive = true, string $additional_exclusion = '' ): string {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the real analyzer configuration for isolated positive/negative discovery controls.
		$config = file_get_contents( $root . '/phpstan.neon' );
		self::assertIsString( $config );
		$config = str_replace( 'vendor/szepeviktor/phpstan-wordpress/extension.neon', str_replace( '\\', '/', $root ) . '/vendor/szepeviktor/phpstan-wordpress/extension.neon', $config );
		if ( ! $inclusive ) {
			$config = str_replace( "\t\t- .\n", "\t\t- bootstrap.php\n", $config, $replacements );
			self::assertSame( 1, $replacements );
		}
		$this->write_fixture( 'phpstan.neon', $config . $additional_exclusion );
		return $this->fixture . '/phpstan.neon';
	}

	private function write_fixture( string $path, string $contents ): void {
		$path = $this->fixture . '/' . $path;
		if ( ! is_dir( dirname( $path ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this isolated discovery fixture's nested directories.
			mkdir( dirname( $path ), 0700, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write controlled fixture bytes without changing the real analyzed tree.
		file_put_contents( $path, $contents );
	}
}
