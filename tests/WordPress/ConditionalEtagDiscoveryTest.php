<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Support/WordPressTransientStubs.php';
require_once dirname( __DIR__ ) . '/Support/ControllableReleaseAdapter.php';
require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';

use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
use RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator;

final class ConditionalEtagDiscoveryTest extends TestCase {

	private const IDENTITY   = 'sample-plugin/sample-plugin.php';
	private const UPDATE_URI = 'https://github.com/org/sample-plugin';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		$GLOBALS['ran_wp_release_updater_test_site_transients']    = array();
		$GLOBALS['ran_wp_release_updater_test_deleted_transients'] = array();
		$GLOBALS['ran_wp_release_updater_test_set_transients']     = array();
		$GLOBALS['ran_wp_release_updater_test_transient_filters']  = array();
		$GLOBALS['ran_wp_release_updater_test_set_transient_mode'] = 'write';
		$GLOBALS['ran_wp_release_updater_test_filesystem_method']  = 'direct';
	}

	public function test_filter_update_stages_etag_and_preserves_offer_on_304_not_modified(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$updater    = $this->make_updater( $adapter );

		$adapter->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, 'W/"etag-v2"' );
		$offer                  = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $offer );
		self::assertSame( '2.0.0', $offer['version'] );
		self::assertSame( 1, $adapter->inspect_calls );

		// Persist via filter_store_update just like WordPress set_site_transient.
		$stored = $updater->filter_store_update(
			(object) array(
				'checked'  => array( self::IDENTITY => '1.0.0' ),
				'response' => array( self::IDENTITY => (object) $offer ),
			)
		);
		self::assertIsObject( $stored );
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = $stored;

		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		self::assertSame( 'W/"etag-v2"', $stored->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null );

		// Second check receives stored ETag and 304 Not Modified preserves cached offer without inspect().
		$adapter->list_response = $this->list_response( array(), true, 'W/"etag-v2"' );
		$second                 = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $second );
		self::assertSame( '2.0.0', $second['version'] );
		self::assertSame( array( array(), array( 'etag' => 'W/"etag-v2"' ) ), $adapter->list_conditionals );
		self::assertSame( 1, $adapter->inspect_calls );
	}

	public function test_refresh_target_sends_etag_preserves_offer_on_304_and_updates_rotated_etag(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$updater    = $this->make_updater( $adapter );
		$this->wire_pre_set_filter( $updater );

		$adapter->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, '"etag-initial"' );
		$first                  = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $first );
		self::assertSame( 'succeeded', $first['status'] );
		self::assertTrue( $first['offered'] );

		$adapter->list_response = $this->list_response( array(), true, '"etag-rotated"' );
		$second                 = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $second );
		self::assertSame( 'skipped', $second['status'] );
		self::assertSame( 'not_modified', $second['reason'] );
		self::assertFalse( $second['offered'] );
		self::assertSame( array( array(), array( 'etag' => '"etag-initial"' ) ), $adapter->list_conditionals );

		$transient = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$meta_prop = NativeOfferProjection::CACHE_PROPERTY;
		self::assertSame( '"etag-rotated"', $transient->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null );
		self::assertArrayHasKey( self::IDENTITY, $transient->{$meta_prop} );
	}

	public function test_admission_change_triggers_unconditional_retry_and_evicts_stale_offer(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$admitted   = true;
		$updater    = $this->make_updater(
			$adapter,
			'1.0.0',
			static function () use ( &$admitted ): bool {
				return $admitted;
			}
		);
		$this->wire_pre_set_filter( $updater );

		$adapter->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, '"etag-v2"' );
		$first                  = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $first );
		self::assertTrue( $first['offered'] );

		// Flip admission off: 304 must trigger one unconditional retry and evict the cached offer.
		$admitted               = false;
		$adapter->list_response = $this->list_response( array(), true, '"etag-v2"' );
		$retry_report           = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $retry_report );
		self::assertSame( array( array(), array( 'etag' => '"etag-v2"' ), array() ), $adapter->list_conditionals );
		self::assertFalse( $retry_report['offered'] );
	}

	public function test_etag_invalidates_on_version_change_refresh_and_read_only_stays_unconditional(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$updater    = $this->make_updater( $adapter, '1.0.0' );
		$this->wire_pre_set_filter( $updater );

		$adapter->list_response = $this->list_response( array(), false, '"etag-empty"' );
		$report                 = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $report );
		self::assertSame( 'no_candidates', $report['reason'] );

		// 304 on no_candidates preserves ETag without injecting any offer.
		$adapter->list_response = $this->list_response( array(), true, '"etag-empty"' );
		self::assertFalse( $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() ) );

		// check_releases_v1 (read-only) and plugins_api must always send unconditional requests.
		$updater->filter_check_releases( null, 'plugin', self::IDENTITY );
		$args = (object) array( 'slug' => NativeTargetValidator::information_slug( 'plugin', self::IDENTITY ) );
		$updater->filter_plugin_information( false, 'plugin_information', $args );

		// Installed version change and binding change ignore the old ETag.
		$updater->filter_update( false, $this->package_data( '1.1.0' ), self::IDENTITY, array() );
		$other_binding = $this->make_updater( $adapter, '1.0.0', null, 'automatic' );
		$other_binding->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );

		// $handle->refresh() deletes the transient and clears conditional state.
		self::assertTrue( $updater->refresh() );
		$updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertSame(
			array( array(), array( 'etag' => '"etag-empty"' ), array(), array(), array(), array(), array() ),
			$adapter->list_conditionals
		);
	}

	public function test_inspect_failure_and_malformed_etag_never_stage_conditional_state(): void {
		$descriptor                         = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter                            = $this->make_adapter( $descriptor );
		$adapter->inspect_outcomes['rel-2'] = new ReleaseFailure( 'operation_failed' );
		$updater                            = $this->make_updater( $adapter );
		$this->wire_pre_set_filter( $updater );

		$adapter->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, '"etag-poison"' );
		$failed                 = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $failed );
		self::assertSame( 'failed', $failed['status'] );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$stored    = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] ?? null;
		self::assertFalse( is_object( $stored ) && isset( $stored->{$cond_prop} ) );
		self::assertSame( array(), is_object( $stored ) && is_array( $stored->response ?? null ) ? $stored->response : array() );

		// Malformed ETag is rejected cleanly even on a settled 200 OK.
		$adapter->inspect_outcomes = array();
		$adapter->list_response    = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, "unquoted\r\nX-Evil: 1" );
		$ok                        = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $ok );
		self::assertTrue( $ok['offered'] );
		self::assertFalse( isset( $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop} ) );
	}

	public function test_admission_off_then_on_recovers_under_wordpress_save_order(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$admitted   = true;
		$updater    = $this->make_updater(
			$adapter,
			'1.0.0',
			static function () use ( &$admitted ): bool {
				return $admitted;
			}
		);
		$this->wire_transient_filters( $updater );

		$etag                  = '"etag-v2"';
		$candidates            = array( $this->candidate_from( $descriptor ) );
		$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );

		// 1. Initial WordPress check caches v2.0.0 and its ETag.
		$first = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $first );
		self::assertSame( '2.0.0', $first['version'] );

		// 2. Admission flips off: WordPress pre-check save prunes offer + ETag, and check refuses v2.
		$admitted = false;
		$blocked  = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertFalse( $blocked );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$stored    = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] ?? null;
		self::assertIsObject( $stored );
		self::assertFalse( isset( $stored->{$cond_prop}[ self::IDENTITY ] ) );

		// 3. Admission flips back on: both native check and refresh_target_v1 must offer v2.0.0.
		$admitted  = true;
		$recovered = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $recovered );
		self::assertSame( '2.0.0', $recovered['version'] );

		$refreshed = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $refreshed );
		self::assertSame( 'not_modified', $refreshed['reason'] );
		$cached_view = get_site_transient( 'update_plugins' );
		self::assertIsObject( $cached_view );
		self::assertSame( '2.0.0', $cached_view->response[ self::IDENTITY ]->version ?? null );
	}

	public function test_guard_going_false_before_save_and_corrupted_cached_token_fail_closed(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$live       = true;
		$updater    = $this->make_updater(
			$adapter,
			'1.0.0',
			null,
			'manual',
			static function () use ( &$live ): bool {
				return $live;
			}
		);
		$this->wire_transient_filters( $updater );

		$etag                  = '"etag-v2"';
		$candidates            = array( $this->candidate_from( $descriptor ) );
		$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );

		// Guard is true during check, then flips false right before WordPress saves the transient.
		$offer = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $offer );
		$live = false;
		set_site_transient(
			'update_plugins',
			(object) array(
				'checked'  => array( self::IDENTITY => '1.0.0' ),
				'response' => array( self::IDENTITY => (object) $offer ),
			)
		);
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$meta_prop = NativeOfferProjection::CACHE_PROPERTY;
		$stored    = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertFalse( isset( $stored->{$cond_prop}[ self::IDENTITY ] ) );
		self::assertFalse( isset( $stored->{$meta_prop}[ self::IDENTITY ] ) );

		// Guard returns true: next check must fetch unconditionally and offer v2.0.0.
		$live   = true;
		$second = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $second );
		self::assertSame( '2.0.0', $second['version'] );

		// Corrupt cached token while ETag still vouches for v2.0.0: 304 must fail closed and retry unconditionally.
		$raw_transient = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		$raw_transient->{$meta_prop}[ self::IDENTITY ]['offer']->package = NativeOfferProjection::METADATA_TOKEN_PREFIX . 'corrupted!!!';
		$adapter->list_conditionals                                      = array();
		$third = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $third );
		self::assertSame( '2.0.0', $third['version'] );
		self::assertContains( array(), $adapter->list_conditionals );
	}

	public function test_skipped_newer_candidate_never_saves_etag_for_admission_or_transient_inspect_failure(): void {
		$v3      = $this->make_descriptor( '3.0.0', 'v3.0.0', 'rel-3' );
		$v2      = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter = $this->make_adapter( $v2 );
		$allow3  = (object) array( 'enabled' => false );
		$updater = $this->make_updater(
			$adapter,
			'1.0.0',
			static function ( IdentityDescriptor $descriptor ) use ( $allow3 ): bool {
				return true === $allow3->enabled || '3.0.0' !== $descriptor->to_array()['version'];
			}
		);
		$this->wire_transient_filters( $updater );

		$etag                      = '"etag-v3-v2"';
		$candidates                = array( $this->candidate_from( $v3 ), $this->candidate_from( $v2 ) );
		$adapter->list_handler     = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );
		$adapter->inspect_outcomes = array(
			'rel-3' => $v3,
			'rel-2' => $v2,
		);

		// 1. v3 rejected by admission, v2 admitted: ETag MUST NOT be saved.
		$first = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $first );
		self::assertSame( '2.0.0', $first['version'] );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		self::assertFalse( isset( $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ] ) );

		// 2. Admission allows v3: next check immediately offers v3.0.0 (not stuck on 304/v2).
		$allow3->enabled = true;
		$second          = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $second );
		self::assertSame( '3.0.0', $second['version'] );

		// 3. Reset transient and simulate v3 failing inspect() with release_unavailable once while v2 succeeds.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$adapter->inspect_outcomes['rel-3']                     = new ReleaseFailure( 'release_unavailable' );
		$fallback = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $fallback );
		self::assertSame( '2.0.0', $fallback['version'] );
		self::assertFalse( isset( $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ] ) );

		// 4. Once v3 becomes inspectable, next check immediately offers v3.0.0.
		$adapter->inspect_outcomes['rel-3'] = $v3;
		$upgraded                           = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $upgraded );
		self::assertSame( '3.0.0', $upgraded['version'] );
	}

	public function test_etag_saved_under_older_runtime_version_is_evicted_and_refetches_unconditionally(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$updater    = $this->make_updater( $adapter, '1.0.0' );
		$this->wire_transient_filters( $updater );

		$etag                  = '"etag-runtime-v2"';
		$candidates            = array( $this->candidate_from( $descriptor ) );
		$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );

		// 1. Initial check stores ETag stamped with the current runtime version.
		$first = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $first );
		self::assertSame( '2.0.0', $first['version'] );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$stored    = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ] ?? null;
		self::assertIsArray( $stored );
		self::assertIsString( $stored['runtime_version'] ?? null );
		$current_ver = $stored['runtime_version'];

		// 2. Matching runtime version continues reusing 304 Not Modified.
		$adapter->list_conditionals = array();
		$second                     = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $second );
		self::assertSame( array( array( 'etag' => $etag ) ), $adapter->list_conditionals );

		// 3. Simulate an ETag persisted by an older elected runtime copy: must evict and fetch unconditionally.
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ]['runtime_version'] = '0.9.0-beta.1';
		$adapter->list_conditionals = array();
		$third                      = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $third );
		self::assertSame( '2.0.0', $third['version'] );
		self::assertSame( array( array() ), $adapter->list_conditionals );
		self::assertSame(
			$current_ver,
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ]['runtime_version'] ?? null
		);
	}

	private function wire_pre_set_filter( NativePackageUpdater $updater ): void {
		$this->wire_transient_filters( $updater );
	}

	private function wire_transient_filters( NativePackageUpdater $updater ): void {
		$GLOBALS['ran_wp_release_updater_test_transient_filters']['site_transient_update_plugins']         = array(
			static fn ( mixed $transient ): mixed => $updater->filter_cached_update( $transient ),
		);
		$GLOBALS['ran_wp_release_updater_test_transient_filters']['pre_set_site_transient_update_plugins'] = array(
			static fn ( mixed $transient ): mixed => $updater->filter_store_update( $transient ),
		);
	}

	/** Mirrors wp_update_plugins(): save current transient, run update_plugins_{host}, then save fresh transient. */
	private function run_wordpress_plugin_check( NativePackageUpdater $updater, string $installed_version ): mixed {
		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) ) {
			$current = (object) array(
				'checked'   => array(),
				'response'  => array(),
				'no_update' => array(),
			);
		}
		set_site_transient( 'update_plugins', $current );
		$offer = $updater->filter_update( false, $this->package_data( $installed_version ), self::IDENTITY, array() );
		$fresh = (object) array(
			'checked'   => array( self::IDENTITY => $installed_version ),
			'response'  => is_array( $offer ) ? array( self::IDENTITY => (object) $offer ) : array(),
			'no_update' => array(),
		);
		set_site_transient( 'update_plugins', $fresh );
		return $offer;
	}

	/**
	 * @param list<array{release_identity:string,tag:string,version:string}> $candidates
	 * @return array{candidates:list<array{release_identity:string,tag:string,version:string}>,not_modified:bool,search_exhausted:bool,conditional:array{etag:string}}
	 */
	private function list_response( array $candidates, bool $not_modified, string $etag ): array {
		return array(
			'candidates'       => $candidates,
			'not_modified'     => $not_modified,
			'search_exhausted' => false,
			'conditional'      => array( 'etag' => $etag ),
		);
	}

	private function make_descriptor( string $version, string $tag, string $release_id ): IdentityDescriptor {
		return IdentityDescriptor::create(
			array(
				'artifact_filename'          => 'sample-plugin.zip',
				'artifact_identity'          => 'asset-' . $release_id,
				'artifact_sha256'            => str_repeat( 'a', 64 ),
				'artifact_size'              => 1024,
				'assurance_facts'            => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => false,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'canonical_update_uri'       => self::UPDATE_URI,
				'channel'                    => 'stable',
				'commit_identity'            => str_repeat( 'b', 40 ),
				'installed_package_identity' => self::IDENTITY,
				'prerelease'                 => false,
				'provider_code'              => 'github',
				'release_identity'           => $release_id,
				'repository_identity'        => 'repo-1',
				'repository_locator'         => 'org/sample-plugin',
				'tag'                        => $tag,
				'target_type'                => 'plugin',
				'version'                    => $version,
			)
		);
	}

	/** @return array{release_identity:string,tag:string,version:string} */
	private function candidate_from( IdentityDescriptor $descriptor ): array {
		$facts = $descriptor->to_array();
		return array(
			'release_identity' => $facts['release_identity'],
			'tag'              => $facts['tag'],
			'version'          => $facts['version'],
		);
	}

	private function make_adapter( IdentityDescriptor $descriptor ): ControllableReleaseAdapter {
		return new ControllableReleaseAdapter( $descriptor, __FILE__, sys_get_temp_dir() );
	}

	private function make_updater(
		ControllableReleaseAdapter $adapter,
		string $installed_version = '1.0.0',
		?\Closure $admission = null,
		string $policy = 'manual',
		?\Closure $operation_guard = null
	): NativePackageUpdater {
		$updater = NativePackageUpdater::from_configuration(
			array(
				'headers'                    => array(
					'Author'      => 'Sample Author',
					'Description' => 'Sample',
					'Name'        => 'Sample Plugin',
					'PluginURI'   => self::UPDATE_URI,
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.5',
					'UpdateURI'   => self::UPDATE_URI,
					'Version'     => $installed_version,
				),
				'installed_directory'        => '/tmp/sample-plugin',
				'installed_package_identity' => self::IDENTITY,
				'policy'                     => $policy,
				'target_type'                => 'plugin',
				'update_uri'                 => self::UPDATE_URI,
			),
			array(
				'canonical_repository_locator' => 'org/sample-plugin',
				'canonical_update_uri'         => self::UPDATE_URI,
				'installed_package_identity'   => self::IDENTITY,
				'maximum_artifact_bytes'       => 1048576,
				'network_id'                   => 1,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'github',
				'release_channel'              => 'stable',
				'stable_repository_identity'   => 'repo-1',
				'target_type'                  => 'plugin',
				'theme_template'               => '',
				'update_policy'                => $policy,
				'wordpress_runtime_version'    => '6.5.0',
			),
			$adapter,
			new FakeOptionDatabase(),
			array(
				'maximum_artifact_bytes'  => 1048576,
				'maximum_entries'         => 100,
				'maximum_expanded_bytes'  => 2097152,
				'maximum_expansion_ratio' => 100,
				'theme_template'          => '',
			),
			new PackageIdentityValidator(),
			native_discovery_reuse: false,
			operation_guard: $operation_guard,
			descriptor_admission: $admission
		);
		self::assertInstanceOf( NativePackageUpdater::class, $updater );
		return $updater;
	}

	/** @return array<string,string> */
	private function package_data( string $version ): array {
		return array(
			'Name'      => 'Sample Plugin',
			'UpdateURI' => self::UPDATE_URI,
			'Version'   => $version,
		);
	}
}
