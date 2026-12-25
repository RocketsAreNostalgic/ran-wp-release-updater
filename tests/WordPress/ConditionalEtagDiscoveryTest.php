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

	public function test_transient_failures_preserve_validated_offer_and_etag_across_fresh_saves(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$cond_prop  = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$meta_prop  = NativeOfferProjection::CACHE_PROPERTY;
		$check_prop = NativeOfferProjection::LAST_CHECK_PROPERTY;

		// 1. All transient transport & rate-limit faults preserve validated cached offer + stored ETag across fresh stdClass saves.
		foreach ( array(
			'rate_limited'           => new ReleaseFailure( 'rate_limited', fault: array( 'reason' => 'rate_limited' ) ),
			'rate_limited_secondary' => new ReleaseFailure( 'rate_limited', fault: array( 'reason' => 'rate_limited_secondary' ) ),
			'http_timeout'           => new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) ),
			'http_5xx'               => new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) ),
			'dns_failed'             => new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'dns_failed' ) ),
		) as $label => $transient_failure ) {
			$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
			$adapter = $this->make_adapter( $descriptor );
			$updater = $this->make_updater( $adapter, '1.0.0' );
			$this->wire_transient_filters( $updater );

			$etag                  = '"etag-v2-' . $label . '"';
			$candidates            = array( $this->candidate_from( $descriptor ) );
			$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
				? $this->list_response( array(), true, $etag )
				: $this->list_response( $candidates, false, $etag );

			$first = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
			self::assertIsArray( $first, $label );
			self::assertSame( '2.0.0', $first['version'], $label );

			$adapter->list_failure = $transient_failure;
			$carried               = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
			self::assertIsArray( $carried, $label );
			self::assertSame( '2.0.0', $carried['version'], $label );

			$stored = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
			self::assertArrayHasKey( self::IDENTITY, $stored->{$meta_prop} ?? array(), $label );
			self::assertSame( $etag, $stored->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null, $label );
			self::assertNotNull( $stored->{$check_prop}[ self::IDENTITY ]['failure_code'] ?? null, $label );

			// Next check still sends the preserved ETag and settles cleanly on 304.
			$adapter->list_failure      = null;
			$adapter->list_conditionals = array();
			$recovered                  = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
			self::assertIsArray( $recovered, $label );
			self::assertSame( array( array( 'etag' => $etag ) ), $adapter->list_conditionals, $label );
		}

		// 2. Prior no_candidates ETag (offer_fingerprint === null) is also preserved on transient failure without injecting an offer.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$empty_adapter = $this->make_adapter( $descriptor );
		$empty_updater = $this->make_updater( $empty_adapter, '1.0.0' );
		$this->wire_transient_filters( $empty_updater );
		$empty_adapter->list_response = $this->list_response( array(), false, '"etag-empty"' );
		self::assertFalse( $this->run_wordpress_plugin_check( $empty_updater, '1.0.0' ) );
		$empty_adapter->list_failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $empty_updater, '1.0.0' ) );
		self::assertSame( '"etag-empty"', $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null );

		// 3. Non-transient failure (http_401) and installed-version drift MUST NOT preserve cached offer or ETag.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$neg_adapter = $this->make_adapter( $descriptor );
		$neg_updater = $this->make_updater( $neg_adapter, '1.0.0' );
		$this->wire_transient_filters( $neg_updater );
		$neg_adapter->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, '"etag-neg"' );
		self::assertIsArray( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );

		$neg_adapter->list_failure = new ReleaseFailure( 'repository_access_unavailable', fault: array( 'reason' => 'http_401' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );
		$after_401 = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertFalse( isset( $after_401->{$meta_prop}[ self::IDENTITY ] ) );
		self::assertFalse( isset( $after_401->{$cond_prop}[ self::IDENTITY ] ) );

		// Re-seed for 1.0.0 then check under installed 1.1.0 with http_5xx: version mismatch must not carry over 1.0.0 offer/ETag.
		$neg_adapter->list_failure = null;
		self::assertIsArray( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );
		$drifted_updater = $this->make_updater( $neg_adapter, '1.1.0' );
		$this->wire_transient_filters( $drifted_updater );
		$neg_adapter->list_failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $drifted_updater, '1.1.0' ) );
		$after_drift = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertFalse( isset( $after_drift->{$meta_prop}[ self::IDENTITY ] ) );
		self::assertFalse( isset( $after_drift->{$cond_prop}[ self::IDENTITY ] ) );
	}

	public function test_fresh_std_class_save_preserves_peer_sidecars_without_resurrecting_evicted_etags(): void {
		$cond_prop  = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$check_prop = NativeOfferProjection::LAST_CHECK_PROPERTY;
		$peer_id    = 'peer-plugin/peer-plugin.php';
		$second_id  = 'second-plugin/second-plugin.php';
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter_a  = $this->make_adapter( $descriptor );
		$updater_a  = $this->make_updater( $adapter_a, '1.0.0' );

		$second_facts = array_replace(
			$descriptor->to_array(),
			array(
				'canonical_update_uri'       => 'https://github.com/org/second-plugin',
				'installed_package_identity' => $second_id,
				'repository_identity'        => 'repo-2',
				'repository_locator'         => 'org/second-plugin',
			)
		);
		unset( $second_facts['fingerprint'] );
		$second_desc = IdentityDescriptor::create( $second_facts );
		$adapter_b   = $this->make_adapter( $second_desc );
		$updater_b   = NativePackageUpdater::from_configuration(
			array(
				'headers'                    => array(
					'Author'      => 'Sample Author',
					'Description' => 'Second',
					'Name'        => 'Second Plugin',
					'PluginURI'   => 'https://github.com/org/second-plugin',
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.5',
					'UpdateURI'   => 'https://github.com/org/second-plugin',
					'Version'     => '1.0.0',
				),
				'installed_directory'        => '/tmp/second-plugin',
				'installed_package_identity' => $second_id,
				'policy'                     => 'manual',
				'target_type'                => 'plugin',
				'update_uri'                 => 'https://github.com/org/second-plugin',
			),
			array(
				'canonical_repository_locator' => 'org/second-plugin',
				'canonical_update_uri'         => 'https://github.com/org/second-plugin',
				'installed_package_identity'   => $second_id,
				'maximum_artifact_bytes'       => 1048576,
				'network_id'                   => 1,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'github',
				'release_channel'              => 'stable',
				'stable_repository_identity'   => 'repo-2',
				'target_type'                  => 'plugin',
				'theme_template'               => '',
				'update_policy'                => 'manual',
				'wordpress_runtime_version'    => '6.5.0',
			),
			$adapter_b,
			new FakeOptionDatabase(),
			array(
				'maximum_artifact_bytes'  => 1048576,
				'maximum_entries'         => 100,
				'maximum_expanded_bytes'  => 2097152,
				'maximum_expansion_ratio' => 100,
				'theme_template'          => '',
			),
			new PackageIdentityValidator()
		);
		self::assertInstanceOf( NativePackageUpdater::class, $updater_b );

		// Verify BOTH filter orders (A then B, and B then A) preserve peer C while allowing B's explicit eviction to stick.
		foreach ( array(
			'a_before_b' => array( $updater_a, $updater_b ),
			'b_before_a' => array( $updater_b, $updater_a ),
		) as $order => $updaters ) {
			$GLOBALS['ran_wp_release_updater_test_site_transients']   = array();
			$GLOBALS['ran_wp_release_updater_test_transient_filters'] = array(
				'site_transient_update_plugins'         => array(
					static fn ( mixed $t ): mixed => $updaters[0]->filter_cached_update( $t ),
					static fn ( mixed $t ): mixed => $updaters[1]->filter_cached_update( $t ),
				),
				'pre_set_site_transient_update_plugins' => array(
					static fn ( mixed $t ): mixed => $updaters[0]->filter_store_update( $t ),
					static fn ( mixed $t ): mixed => $updaters[1]->filter_store_update( $t ),
				),
			);
			$peer_cond  = array(
				'etag'              => '"peer-etag"',
				'binding_hash'      => str_repeat( 'c', 64 ),
				'installed'         => '1.0.0',
				'offer_fingerprint' => null,
				'runtime_version'   => NativeOfferProjection::packaged_runtime_version(),
			);
			$peer_check = array(
				'installed_version'         => '1.0.0',
				'offered_version'           => null,
				'failure_code'              => 'rate_limited',
				'failure_reason'            => null,
				'candidate_validation_code' => null,
				'checked_at'                => time(),
			);
			$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
				'checked'   => array(),
				'response'  => array(),
				'no_update' => array(),
				$cond_prop  => array(
					$peer_id   => $peer_cond,
					$second_id => array(
						'etag'              => '"etag-b-old"',
						'binding_hash'      => str_repeat( 'd', 64 ),
						'installed'         => '1.0.0',
						'offer_fingerprint' => null,
						'runtime_version'   => NativeOfferProjection::packaged_runtime_version(),
					),
				),
				$check_prop => array(
					$peer_id => $peer_check,
				),
			);

			// Target A gets a fresh offer; Target B fails with non-transient error (evicting B's own ETag); Core saves fresh stdClass.
			$adapter_a->list_response = $this->list_response( array( $this->candidate_from( $descriptor ) ), false, '"etag-a-new"' );
			$adapter_b->list_failure  = new ReleaseFailure( 'repository_access_unavailable', fault: array( 'reason' => 'http_401' ) );
			$offer_a                  = $updater_a->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
			self::assertIsArray( $offer_a, $order );
			self::assertFalse(
				$updater_b->filter_update(
					false,
					array(
						'Name'      => 'Second Plugin',
						'UpdateURI' => 'https://github.com/org/second-plugin',
						'Version'   => '1.0.0',
					),
					$second_id,
					array()
				),
				$order
			);

			set_site_transient(
				'update_plugins',
				(object) array(
					'checked'   => array( self::IDENTITY => '1.0.0' ),
					'response'  => array( self::IDENTITY => (object) $offer_a ),
					'no_update' => array(),
				)
			);

			$saved = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
			self::assertSame( $peer_cond, $saved->{$cond_prop}[ $peer_id ] ?? null, $order );
			self::assertSame( $peer_check, $saved->{$check_prop}[ $peer_id ] ?? null, $order );
			self::assertSame( '"etag-a-new"', $saved->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null, $order );
			self::assertArrayNotHasKey( $second_id, $saved->{$cond_prop} ?? array(), $order );
			self::assertArrayHasKey( self::IDENTITY, $saved->{$check_prop} ?? array(), $order );
			self::assertArrayHasKey( $second_id, $saved->{$check_prop} ?? array(), $order );

			// An internal in-place refresh() eviction by Target A must NOT be resurrected by Target B's filter_store_update().
			self::assertTrue( $updater_a->refresh(), $order );
			$after_refresh = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
			self::assertArrayNotHasKey( self::IDENTITY, $after_refresh->{$cond_prop} ?? array(), $order );
			self::assertSame( $peer_cond, $after_refresh->{$cond_prop}[ $peer_id ] ?? null, $order );
		}
	}

	public function test_not_modified_check_shares_one_transient_read_and_parse_token_memoizes(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter    = $this->make_adapter( $descriptor );
		$updater    = $this->make_updater( $adapter, '1.0.0' );
		$reads      = 0;
		$GLOBALS['ran_wp_release_updater_test_transient_filters']['site_transient_update_plugins']         = array(
			static function ( mixed $transient ) use ( $updater, &$reads ): mixed {
				++$reads;
				return $updater->filter_cached_update( $transient );
			},
		);
		$GLOBALS['ran_wp_release_updater_test_transient_filters']['pre_set_site_transient_update_plugins'] = array(
			static fn ( mixed $transient ): mixed => $updater->filter_store_update( $transient ),
		);

		$etag                  = '"etag-304-once"';
		$candidates            = array( $this->candidate_from( $descriptor ) );
		$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );

		// Seed initial cached offer + ETag.
		$first = $this->run_wordpress_plugin_check( $updater, '1.0.0' );
		self::assertIsArray( $first );

		// A 304 Not Modified filter_update() must perform exactly ONE site transient read across stored_conditional, cached_offer_for_not_modified, and stage_check_outcome.
		$reads  = 0;
		$second = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $second );
		self::assertSame( '2.0.0', $second['version'] );
		self::assertSame( 1, $reads );

		// parse_token() memoizes rehydrated descriptors by binding_hash + token while still enforcing target_binding checks.
		$binding      = array(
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
			'update_policy'                => 'manual',
			'wordpress_runtime_version'    => '6.5.0',
		);
		$binding_hash = NativeTargetValidator::compute_binding_hash( $binding );
		self::assertIsString( $binding_hash );
		$token = NativeOfferProjection::encode_token( $descriptor, $binding_hash );
		self::assertIsString( $token );
		$parsed_a = NativeOfferProjection::parse_token( $token, $binding_hash, $binding );
		$parsed_b = NativeOfferProjection::parse_token( $token, $binding_hash, $binding );
		self::assertInstanceOf( IdentityDescriptor::class, $parsed_a );
		self::assertSame( $parsed_a, $parsed_b );
		$wrong_binding                               = $binding;
		$wrong_binding['stable_repository_identity'] = 'repo-other';
		self::assertNull( NativeOfferProjection::parse_token( $token, $binding_hash, $wrong_binding ) );
		// Pin malformed, non-canonical JSON, wrong-schema, wrong-hash, and legacy-prefix token boundaries.
		$legacy = NativeOfferProjection::encode_token( $descriptor, $binding_hash, NativeOfferProjection::LEGACY_TOKEN_PREFIX );
		self::assertIsString( $legacy );
		self::assertInstanceOf( IdentityDescriptor::class, NativeOfferProjection::parse_token( $legacy, $binding_hash, $binding ) );
		self::assertNull( NativeOfferProjection::parse_token( $token, str_repeat( '0', 64 ), $binding ) );
		self::assertNull( NativeOfferProjection::parse_token( NativeOfferProjection::METADATA_TOKEN_PREFIX . '***invalid***', $binding_hash, $binding ) );
		$valid_payload = array(
			'binding_hash' => $binding_hash,
			'descriptor'   => $descriptor->to_array(),
			'schema'       => 1,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode controlled non-canonical JSON fixture token for boundary check.
		$non_canonical = NativeOfferProjection::METADATA_TOKEN_PREFIX . rtrim( strtr( base64_encode( json_encode( $valid_payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ), '+/', '-_' ), '=' );
		self::assertNull( NativeOfferProjection::parse_token( $non_canonical, $binding_hash, $binding ) );
		$wrong_schema_payload           = $valid_payload;
		$wrong_schema_payload['schema'] = 2;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode controlled wrong-schema fixture token for boundary check.
		$wrong_schema = NativeOfferProjection::METADATA_TOKEN_PREFIX . rtrim( strtr( base64_encode( json_encode( $wrong_schema_payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ), '=' );
		self::assertNull( NativeOfferProjection::parse_token( $wrong_schema, $binding_hash, $binding ) );
	}

	public function test_transient_preservation_guards_mid_check_refresh_version_drift_and_last_check_cap(): void {
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$cond_prop  = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$meta_prop  = NativeOfferProjection::CACHE_PROPERTY;
		$check_prop = NativeOfferProjection::LAST_CHECK_PROPERTY;
		$etag       = '"etag-guard-v2"';
		$candidates = array( $this->candidate_from( $descriptor ) );

		// 1. Admission turning false mid-discovery right before a transient failure refuses to preserve the cached offer and evicts its ETag.
		$admitted = true;
		$adapter  = $this->make_adapter( $descriptor );
		$updater  = $this->make_updater(
			$adapter,
			'1.0.0',
			static function () use ( &$admitted ): bool {
				return $admitted;
			}
		);
		$this->wire_transient_filters( $updater );
		$adapter->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );
		$adapter->list_handler = static function () use ( &$admitted ): array {
			$admitted = false;
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) );
		};
		self::assertFalse( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );
		$stored_after_admit = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertArrayNotHasKey( self::IDENTITY, $stored_after_admit->{$meta_prop} ?? array() );
		self::assertArrayNotHasKey( self::IDENTITY, $stored_after_admit->{$cond_prop} ?? array() );

		// 2. Liveness going false mid-discovery right before a transient failure refuses preservation and does not re-stage ETag.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$live     = true;
		$adapter2 = $this->make_adapter( $descriptor );
		$updater2 = $this->make_updater(
			$adapter2,
			'1.0.0',
			null,
			'manual',
			static function () use ( &$live ): bool {
				return $live;
			}
		);
		$this->wire_transient_filters( $updater2 );
		$adapter2->list_handler = fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? $this->list_response( array(), true, $etag )
			: $this->list_response( $candidates, false, $etag );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater2, '1.0.0' ) );
		$adapter2->list_handler = static function () use ( &$live ): array {
			$live = false;
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) );
		};
		self::assertFalse( $this->run_wordpress_plugin_check( $updater2, '1.0.0' ) );
		$stored_after_unlive = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertArrayNotHasKey( self::IDENTITY, $stored_after_unlive->{$meta_prop} ?? array() );
		self::assertArrayNotHasKey( self::IDENTITY, $stored_after_unlive->{$cond_prop} ?? array() );

		// 3. Fresh empty stdClass save when blocked or not live evicts THIS target's prior metadata and ETag while preserving peers.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$live                   = true;
		$adapter2->list_handler = fn (): array => $this->list_response( $candidates, false, $etag );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater2, '1.0.0' ) );
		$peer_etag              = array(
			'etag'              => '"peer-etag"',
			'binding_hash'      => str_repeat( 'c', 64 ),
			'installed'         => '1.0.0',
			'offer_fingerprint' => null,
			'runtime_version'   => NativeOfferProjection::packaged_runtime_version(),
		);
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}['peer/peer.php'] = $peer_etag;
		$live = false;
		set_site_transient(
			'update_plugins',
			(object) array(
				'checked'   => array(),
				'response'  => array(),
				'no_update' => array(),
			)
		);
		$after_empty_save = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertArrayNotHasKey( self::IDENTITY, $after_empty_save->{$meta_prop} ?? array() );
		self::assertArrayNotHasKey( self::IDENTITY, $after_empty_save->{$cond_prop} ?? array() );
		self::assertSame( $peer_etag, $after_empty_save->{$cond_prop}['peer/peer.php'] ?? null );

		// 3b. Fresh empty stdClass save when policy is disabled (blocked) also evicts pre-existing metadata and ETag while preserving peers.
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
			'checked'   => array(),
			'response'  => array(),
			'no_update' => array(),
			$meta_prop  => array(
				self::IDENTITY => array(
					'offer'   => (object) array( 'package' => NativeOfferProjection::METADATA_TOKEN_PREFIX . 'placeholder' ),
					'checked' => '1.0.0',
				),
			),
			$cond_prop  => array(
				self::IDENTITY  => $peer_etag,
				'peer/peer.php' => $peer_etag,
			),
		);
		$disabled_updater = $this->make_updater( $this->make_adapter( $descriptor ), '1.0.0', null, 'disabled' );
		$this->wire_transient_filters( $disabled_updater );
		set_site_transient(
			'update_plugins',
			(object) array(
				'checked'   => array(),
				'response'  => array(),
				'no_update' => array(),
			)
		);
		$after_disabled_save = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'];
		self::assertArrayNotHasKey( self::IDENTITY, $after_disabled_save->{$meta_prop} ?? array() );
		self::assertArrayNotHasKey( self::IDENTITY, $after_disabled_save->{$cond_prop} ?? array() );
		self::assertSame( $peer_etag, $after_disabled_save->{$cond_prop}['peer/peer.php'] ?? null );

		// 4. Mid-discovery refresh() invalidates the captured snapshot on both 304 (retry) and transient failure with null-fingerprint ETag (no ETag replay).
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$adapter3 = $this->make_adapter( $descriptor );
		$updater3 = $this->make_updater( $adapter3, '1.0.0' );
		$this->wire_transient_filters( $updater3 );
		$adapter3->list_handler      = fn (): array => $this->list_response( $candidates, false, $etag );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		$did_refresh                 = false;
		$adapter3->list_conditionals = array();
		$adapter3->list_handler      = function ( array $cond ) use ( &$did_refresh, $updater3, $candidates, $etag ): array {
			if ( ! $did_refresh && ( $cond['etag'] ?? null ) === $etag ) {
				$did_refresh = true;
				$updater3->refresh();
				return $this->list_response( array(), true, $etag );
			}
			return $this->list_response( $candidates, false, '"etag-after-refresh"' );
		};
		$retried                     = $this->run_wordpress_plugin_check( $updater3, '1.0.0' );
		self::assertIsArray( $retried );
		self::assertSame( array( array( 'etag' => $etag ), array() ), $adapter3->list_conditionals );

		// 4b. Mid-discovery refresh() right before a transient failure must not re-stage a null-fingerprint ETag.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$adapter3->list_handler                                 = fn (): array => $this->list_response( array(), false, '"etag-null-fp"' );
		self::assertFalse( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		self::assertSame( '"etag-null-fp"', $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null );
		$adapter3->list_handler = static function () use ( $updater3 ): array {
			$updater3->refresh();
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) );
		};
		self::assertFalse( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		self::assertArrayNotHasKey( self::IDENTITY, $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins']->{$cond_prop} ?? array() );

		// 5. cached_offer_for_not_modified() refuses a response entry whose stored checked version drifted from $installed_version.
		$binding      = array(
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
			'update_policy'                => 'manual',
			'wordpress_runtime_version'    => '6.5.0',
		);
		$binding_hash = NativeTargetValidator::compute_binding_hash( $binding );
		self::assertIsString( $binding_hash );
		$token = NativeOfferProjection::encode_token( $descriptor, $binding_hash );
		self::assertIsString( $token );
		$projection = new NativeOfferProjection( self::IDENTITY, self::UPDATE_URI );
		$drifted    = (object) array(
			'checked'  => array( self::IDENTITY => '1.0.0' ),
			'response' => array( self::IDENTITY => (object) array( 'package' => $token ) ),
		);
		self::assertInstanceOf( IdentityDescriptor::class, $projection->cached_offer_for_not_modified( 'plugin', $binding_hash, $binding, '1.0.0', $drifted ) );
		self::assertNull( $projection->cached_offer_for_not_modified( 'plugin', $binding_hash, $binding, '1.1.0', $drifted ) );

		// 6. Merged last_check sidecar in preserve_peer_sidecars() stays bounded to 64 entries.
		$prior_checks = array();
		for ( $i = 0; $i < 64; $i++ ) {
			$prior_checks[ 'peer-' . $i . '/p.php' ] = array( 'checked_at' => 1000 + $i );
		}
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = (object) array(
			'response'  => array(),
			'no_update' => array(),
			$check_prop => $prior_checks,
		);
		$fresh_with_extra = (object) array(
			'response'  => array(),
			'no_update' => array(),
			$check_prop => array(
				'extra-a/a.php' => array( 'checked_at' => 2000 ),
				'extra-b/b.php' => array( 'checked_at' => 2001 ),
			),
		);
		$updater3->filter_store_update( $fresh_with_extra );
		self::assertLessThanOrEqual( 64, count( $fresh_with_extra->{$check_prop} ) );
	}

	public function test_cross_prefix_sidecar_preservation_never_resurrects_evicted_etags(): void {
		$script = tempnam( sys_get_temp_dir(), 'ran-prefixed-sidecar-' );
		self::assertIsString( $script );
		$code = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
require $root . '/tests/bootstrap.php';

$GLOBALS['t_store']   = array();
$GLOBALS['t_filters'] = array();
function get_site_transient( string $name ): mixed {
	$stored = $GLOBALS['t_store'][ $name ] ?? false;
	return is_object( $stored ) ? clone $stored : $stored;
}
function set_site_transient( string $name, mixed $value, int $exp = 0 ): bool {
	unset( $exp );
	foreach ( $GLOBALS['t_filters'][ 'pre_set_site_transient_' . $name ] ?? array() as $cb ) {
		$value = $cb( $value );
	}
	$GLOBALS['t_store'][ $name ] = is_object( $value ) ? clone $value : $value;
	return true;
}

// Load a real Strauss/PHP-Scoper-style prefixed copy of NativeOfferProjection and its minimal dependencies.
foreach (
	array(
		'/src/Dependency/FailureText.php',
		'/src/Runtime/RequestProtocolValidator.php',
		'/src/Runtime/SelectedRuntimeState.php',
		'/src/Contract/IdentityDescriptor.php',
		'/src/Archive/ValidatedPackage.php',
		'/src/Provider/ReleaseCustodyService.php',
		'/src/WordPress/NativeOfferProjection.php',
	) as $rel
) {
	$src = (string) file_get_contents( $root . $rel );
	$src = preg_replace( '/\A<\?php\s*/', '', $src );
	$src = str_replace( 'declare(strict_types=1);', '', (string) $src );
	$src = str_replace(
		array( 'namespace RAN\\WPReleaseUpdater\\V1\\', 'use RAN\\WPReleaseUpdater\\V1\\' ),
		array( 'namespace AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\', 'use AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\' ),
		$src
	);
	eval( $src );
}

$cond_prop = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CONDITIONAL_PROPERTY;
$results   = array();

foreach ( array( 'unprefixed_first', 'prefixed_first' ) as $order ) {
	$unprefix = new \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection( 'alpha/alpha.php', 'https://github.com/acme/alpha' );
	$prefixed = new \AcmePrefixed\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection( 'beta/beta.php', 'https://github.com/acme/beta' );

	$cb_a = static fn ( mixed $t ): mixed => is_object( $t ) ? ( static function ( object $t ) use ( $unprefix ): object { $unprefix->prepare_transient_for_storage( $t, 'plugin', str_repeat( 'a', 64 ), array(), '1.0.0', true ); return $t; } )( $t ) : $t;
	$cb_b = static fn ( mixed $t ): mixed => is_object( $t ) ? ( static function ( object $t ) use ( $prefixed ): object { $prefixed->prepare_transient_for_storage( $t, 'plugin', str_repeat( 'b', 64 ), array(), '1.0.0', true ); return $t; } )( $t ) : $t;
	$GLOBALS['t_filters']['pre_set_site_transient_update_plugins'] = 'unprefixed_first' === $order
		? array( $cb_a, $cb_b )
		: array( $cb_b, $cb_a );

	// Seed ETags for both unprefixed target A and prefixed target B.
	$seed = array(
		'alpha/alpha.php' => array( 'etag' => '"etag-a"', 'binding_hash' => str_repeat( 'a', 64 ), 'installed' => '1.0.0', 'offer_fingerprint' => null, 'runtime_version' => '1.0.0' ),
		'beta/beta.php'   => array( 'etag' => '"etag-b"', 'binding_hash' => str_repeat( 'b', 64 ), 'installed' => '1.0.0', 'offer_fingerprint' => null, 'runtime_version' => '1.0.0' ),
	);
	$GLOBALS['t_store']['update_plugins'] = (object) array( 'response' => array(), 'no_update' => array(), $cond_prop => $seed );

	// 1. Copy A evicts via refresh() (evict_for_refresh): Copy B's filter must NOT resurrect Copy A's ETag.
	$unprefix->evict_for_refresh( 'plugin' );
	$after_refresh = $GLOBALS['t_store']['update_plugins']->{$cond_prop} ?? array();

	// 2. Reseed both, then Copy A marks eviction after HTTP 401 and WordPress saves a fresh stdClass transient.
	$GLOBALS['t_store']['update_plugins'] = (object) array( 'response' => array(), 'no_update' => array(), $cond_prop => $seed );
	$unprefix->clear_pending_etag( true );
	set_site_transient( 'update_plugins', (object) array( 'response' => array(), 'no_update' => array() ) );
	$after_401 = $GLOBALS['t_store']['update_plugins']->{$cond_prop} ?? array();

	$results[ $order ] = array(
		'refresh_a_absent'  => ! array_key_exists( 'alpha/alpha.php', $after_refresh ),
		'refresh_b_present' => '"etag-b"' === ( $after_refresh['beta/beta.php']['etag'] ?? null ),
		'http401_a_absent'  => ! array_key_exists( 'alpha/alpha.php', $after_401 ),
		'http401_b_present' => '"etag-b"' === ( $after_401['beta/beta.php']['etag'] ?? null ),
	);
}

echo json_encode( $results, JSON_THROW_ON_ERROR );
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated cross-prefix sidecar test script.
		file_put_contents( $script, $code );
		$output = array();
		$status = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Run isolated cross-prefix sidecar test.
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' 2>&1', $output, $status );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove fixture script.
			unlink( $script );
		}
		self::assertSame( 0, $status, implode( "\n", $output ) );
		$res = json_decode( implode( "\n", $output ), true, 16, JSON_THROW_ON_ERROR );
		foreach ( array( 'unprefixed_first', 'prefixed_first' ) as $order ) {
			self::assertTrue( $res[ $order ]['refresh_a_absent'], $order );
			self::assertTrue( $res[ $order ]['refresh_b_present'], $order );
			self::assertTrue( $res[ $order ]['http401_a_absent'], $order );
			self::assertTrue( $res[ $order ]['http401_b_present'], $order );
		}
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
