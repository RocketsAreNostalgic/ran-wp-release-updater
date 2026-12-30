<?php
/**
 * Verifies conditional ETag discovery, 304 Not Modified offer reuse, eviction, transient-fault
 * preservation, peer sidecar isolation, and cross-prefix sidecar coexistence.
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Support/WordPressTransientStubs.php';
require_once dirname( __DIR__ ) . '/Support/ControllableReleaseAdapter.php';
require_once dirname( __DIR__ ) . '/Support/FakeOptionDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\WPReleaseUpdater\V1\Archive\PackageIdentityValidator;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;
use RAN\WPReleaseUpdater\V1\Tests\Support\ControllableReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Tests\Support\FakeOptionDatabase;
use RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator;

/**
 * @phpstan-import-type TargetBinding from NativePackageUpdater
 */
final class ConditionalEtagDiscoveryTest extends TestCase {

	private const IDENTITY   = 'sample-plugin/sample-plugin.php';
	private const UPDATE_URI = 'https://github.com/org/sample-plugin';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function setUp(): void {
		foreach ( NativeUpdaterTestFixture::test_global_keys() as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		SelectedRuntimeState::reset_direct_filesystem_cache();
		foreach ( NativeUpdaterTestFixture::default_transient_globals() as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this inherited lifecycle method name.
	protected function tearDown(): void {
		foreach ( NativeUpdaterTestFixture::test_global_keys() as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		SelectedRuntimeState::reset_direct_filesystem_cache();
		parent::tearDown();
	}

	public function test_filter_update_stages_etag_and_preserves_offer_on_304_not_modified(): void {
		$descriptor             = $this->make_descriptor();
		$adapter                = $this->make_adapter( $descriptor );
		$updater                = $this->make_updater( $adapter );
		$adapter->list_response = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, 'W/"etag-v2"' );
		$offer                  = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $offer );
		self::assertSame( array( '2.0.0', 1 ), array( $offer['version'], $adapter->inspect_calls ) );

		// Persist via filter_store_update just like WordPress set_site_transient.
		$stored = $updater->filter_store_update( NativeUpdaterTestFixture::transient_object( array( self::IDENTITY => (object) $offer ), array( self::IDENTITY => '1.0.0' ) ) );
		self::assertIsObject( $stored );
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = $stored;
		self::assertSame( 'W/"etag-v2"', $stored->{NativeOfferProjection::CONDITIONAL_PROPERTY}[ self::IDENTITY ]['etag'] ?? null );

		// Second check receives stored ETag and 304 Not Modified preserves cached offer without inspect().
		$adapter->list_response = NativeUpdaterTestFixture::list_response( array(), true, false, 'W/"etag-v2"' );
		$second                 = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $second );
		self::assertSame( array( '2.0.0', 1, array( array(), array( 'etag' => 'W/"etag-v2"' ) ) ), array( $second['version'], $adapter->inspect_calls, $adapter->list_conditionals ) );
	}

	public function test_refresh_target_sends_etag_preserves_offer_on_304_and_updates_rotated_etag(): void {
		list( $updater, $adapter, $descriptor ) = $this->etag_subject( '"etag-initial"' );
		$adapter->list_handler                  = null;
		$adapter->list_response                 = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, '"etag-initial"' );
		$first                                  = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $first );
		self::assertSame( array( 'succeeded', true ), array( $first['status'], $first['offered'] ) );

		$adapter->list_response = NativeUpdaterTestFixture::list_response( array(), true, false, '"etag-rotated"' );
		$second                 = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $second );
		self::assertSame( array( 'skipped', 'not_modified', false, array( array(), array( 'etag' => '"etag-initial"' ) ) ), array( $second['status'], $second['reason'], $second['offered'], $adapter->list_conditionals ) );
		$transient = $this->stored_transient();
		self::assertSame( '"etag-rotated"', $transient->{NativeOfferProjection::CONDITIONAL_PROPERTY}[ self::IDENTITY ]['etag'] ?? null );
		self::assertArrayHasKey( self::IDENTITY, $transient->{NativeOfferProjection::CACHE_PROPERTY} );
	}

	public function test_admission_change_triggers_unconditional_retry_and_evicts_stale_offer(): void {
		$admitted                               = true;
		list( $updater, $adapter, $descriptor ) = $this->etag_subject(
			'"etag-v2"',
			admission: static function () use ( &$admitted ): bool {
				return $admitted;
			}
		);
		$adapter->list_handler                  = null;
		$adapter->list_response                 = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, '"etag-v2"' );
		$first                                  = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $first );
		self::assertTrue( $first['offered'] );

		// Flip admission off: 304 must trigger one unconditional retry and evict the cached offer.
		$admitted               = false;
		$adapter->list_response = NativeUpdaterTestFixture::list_response( array(), true, false, '"etag-v2"' );
		$retry_report           = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $retry_report );
		self::assertSame( array( false, array( array(), array( 'etag' => '"etag-v2"' ), array() ) ), array( $retry_report['offered'], $adapter->list_conditionals ) );
	}

	public function test_etag_invalidates_on_version_change_refresh_and_read_only_stays_unconditional(): void {
		list( $updater, $adapter ) = $this->etag_subject( '"etag-empty"' );
		$adapter->list_handler     = null;
		$adapter->list_response    = NativeUpdaterTestFixture::list_response( array(), false, false, '"etag-empty"' );
		$report                    = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $report );
		self::assertSame( 'no_candidates', $report['reason'] );

		// 304 on no_candidates preserves ETag without injecting any offer.
		$adapter->list_response = NativeUpdaterTestFixture::list_response( array(), true, false, '"etag-empty"' );
		self::assertFalse( $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() ) );

		// check_releases_v1 (read-only), plugins_api, version change, binding change, and refresh() all stay unconditional.
		$updater->filter_check_releases( null, 'plugin', self::IDENTITY );
		$updater->filter_plugin_information( false, 'plugin_information', (object) array( 'slug' => NativeTargetValidator::information_slug( 'plugin', self::IDENTITY ) ) );
		$updater->filter_update( false, $this->package_data( '1.1.0' ), self::IDENTITY, array() );
		$this->make_updater( $adapter, '1.0.0', null, 'automatic' )->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertTrue( $updater->refresh() );
		$updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertSame( array( array(), array( 'etag' => '"etag-empty"' ), array(), array(), array(), array(), array() ), $adapter->list_conditionals );
	}

	public function test_inspect_failure_and_malformed_etag_never_stage_conditional_state(): void {
		list( $updater, $adapter, $descriptor ) = $this->etag_subject( '"etag-poison"' );
		$adapter->list_handler                  = null;
		$adapter->inspect_outcomes['rel-2']     = new ReleaseFailure( 'operation_failed' );
		$adapter->list_response                 = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, '"etag-poison"' );
		$failed                                 = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $failed );
		self::assertSame( 'failed', $failed['status'] );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$stored    = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] ?? null;
		self::assertFalse( is_object( $stored ) && isset( $stored->{$cond_prop} ) );
		self::assertSame( array(), is_object( $stored ) && is_array( $stored->response ?? null ) ? $stored->response : array() );

		// Malformed ETag is rejected cleanly even on a settled 200 OK.
		$adapter->inspect_outcomes = array();
		$adapter->list_response    = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, "unquoted\r\nX-Evil: 1" );
		$ok                        = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $ok );
		self::assertTrue( $ok['offered'] );
		self::assertFalse( isset( $this->stored_transient()->{$cond_prop} ) );
	}

	public function test_admission_off_then_on_recovers_under_wordpress_save_order(): void {
		$admitted        = true;
		list( $updater ) = $this->etag_subject(
			'"etag-v2"',
			admission: static function () use ( &$admitted ): bool {
				return $admitted;
			}
		);
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );

		// Admission flips off: pre-check save prunes offer + ETag, and check refuses v2.
		$admitted = false;
		self::assertFalse( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );
		self::assertFalse( isset( $this->stored_transient()->{NativeOfferProjection::CONDITIONAL_PROPERTY}[ self::IDENTITY ] ) );

		// Admission flips back on: both native check and refresh_target_v1 must offer v2.0.0.
		$admitted = true;
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		$refreshed = $updater->filter_refresh_target( null, 'plugin', self::IDENTITY );
		self::assertIsArray( $refreshed );
		self::assertSame( 'not_modified', $refreshed['reason'] );
		$cached_view = get_site_transient( 'update_plugins' );
		self::assertIsObject( $cached_view );
		self::assertSame( '2.0.0', $cached_view->response[ self::IDENTITY ]->version ?? null );
	}

	public function test_guard_going_false_before_save_and_corrupted_cached_token_fail_closed(): void {
		$live                      = true;
		list( $updater, $adapter ) = $this->etag_subject(
			'"etag-v2"',
			operation_guard: static function () use ( &$live ): bool {
				return $live;
			}
		);

		// Guard flips false right before WordPress saves the transient.
		$offer = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $offer );
		$live = false;
		set_site_transient( 'update_plugins', NativeUpdaterTestFixture::transient_object( array( self::IDENTITY => (object) $offer ), array( self::IDENTITY => '1.0.0' ) ) );
		$this->assert_evicted();

		// Guard returns true: next check fetches unconditionally and offers v2.0.0.
		$live = true;
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );

		// Corrupt cached token while ETag vouches for v2.0.0: 304 fails closed and retries unconditionally.
		$this->stored_transient()->{NativeOfferProjection::CACHE_PROPERTY}[ self::IDENTITY ]['offer']->package = NativeOfferProjection::METADATA_TOKEN_PREFIX . 'corrupted!!!';
		$adapter->list_conditionals = array();
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		self::assertContains( array(), $adapter->list_conditionals );
	}

	public function test_skipped_newer_candidate_never_saves_etag_for_admission_or_transient_inspect_failure(): void {
		$v3        = $this->make_descriptor( '3.0.0', 'v3.0.0', 'rel-3' );
		$v2        = $this->make_descriptor();
		$adapter   = $this->make_adapter( $v2 );
		$allow3    = (object) array( 'enabled' => false );
		$updater   = $this->make_updater( $adapter, '1.0.0', static fn ( IdentityDescriptor $descriptor ): bool => true === $allow3->enabled || '3.0.0' !== $descriptor->to_array()['version'] );
		$cond_prop = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$this->wire_transient_filters( $updater );
		$adapter->list_handler     = $this->etag_handler( array( NativeUpdaterTestFixture::candidate( $v3 ), NativeUpdaterTestFixture::candidate( $v2 ) ), '"etag-v3-v2"' );
		$adapter->inspect_outcomes = array(
			'rel-3' => $v3,
			'rel-2' => $v2,
		);

		// 1-2. v3 rejected by admission, v2 admitted -> ETag not saved; enabling v3 immediately offers 3.0.0.
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		self::assertFalse( isset( $this->stored_transient()->{$cond_prop}[ self::IDENTITY ] ) );
		$allow3->enabled = true;
		$this->assert_check_version( $updater, '1.0.0', '3.0.0' );

		// 3-4. v3 fails inspect() with release_unavailable once while v2 succeeds -> ETag not saved; recovery offers 3.0.0.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$adapter->inspect_outcomes['rel-3']                     = new ReleaseFailure( 'release_unavailable' );
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		self::assertFalse( isset( $this->stored_transient()->{$cond_prop}[ self::IDENTITY ] ) );
		$adapter->inspect_outcomes['rel-3'] = $v3;
		$this->assert_check_version( $updater, '1.0.0', '3.0.0' );
	}

	public function test_etag_saved_under_older_runtime_version_is_evicted_and_refetches_unconditionally(): void {
		$etag                      = '"etag-runtime-v2"';
		$cond_prop                 = NativeOfferProjection::CONDITIONAL_PROPERTY;
		list( $updater, $adapter ) = $this->etag_subject( $etag );

		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		$stored = $this->stored_transient()->{$cond_prop}[ self::IDENTITY ] ?? null;
		self::assertIsArray( $stored );
		self::assertIsString( $stored['runtime_version'] ?? null );
		$current_ver = $stored['runtime_version'];

		$adapter->list_conditionals = array();
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );
		self::assertSame( array( array( 'etag' => $etag ) ), $adapter->list_conditionals );

		// Older runtime version evicts ETag and refetches unconditionally.
		$this->stored_transient()->{$cond_prop}[ self::IDENTITY ]['runtime_version'] = '0.9.0-beta.1';
		$adapter->list_conditionals = array();
		$this->assert_check_version( $updater, '1.0.0', '2.0.0' );
		self::assertSame( array( array() ), $adapter->list_conditionals );
		self::assertSame( $current_ver, $this->stored_transient()->{$cond_prop}[ self::IDENTITY ]['runtime_version'] ?? null );
	}

	/** @return array<string,array{string,ReleaseFailure}> */
	public static function transient_failure_cases(): array {
		return array(
			'rate_limited'           => array( 'rate_limited', new ReleaseFailure( 'rate_limited', fault: array( 'reason' => 'rate_limited' ) ) ),
			'rate_limited_secondary' => array( 'rate_limited_secondary', new ReleaseFailure( 'rate_limited', fault: array( 'reason' => 'rate_limited_secondary' ) ) ),
			'http_timeout'           => array( 'http_timeout', new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) ) ),
			'http_5xx'               => array( 'http_5xx', new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) ) ),
			'dns_failed'             => array( 'dns_failed', new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'dns_failed' ) ) ),
		);
	}

	#[DataProvider( 'transient_failure_cases' )]
	public function test_transient_failures_preserve_validated_offer_and_etag_across_fresh_saves( string $label, ReleaseFailure $transient_failure ): void {
		$etag                      = '"etag-v2-' . $label . '"';
		list( $updater, $adapter ) = $this->etag_subject( $etag );
		$this->assert_check_version( $updater, '1.0.0', '2.0.0', $label );

		$adapter->list_failure = $transient_failure;
		$this->assert_check_version( $updater, '1.0.0', '2.0.0', $label );
		$stored = $this->stored_transient();
		self::assertArrayHasKey( self::IDENTITY, $stored->{NativeOfferProjection::CACHE_PROPERTY} ?? array(), $label );
		self::assertSame( $etag, $stored->{NativeOfferProjection::CONDITIONAL_PROPERTY}[ self::IDENTITY ]['etag'] ?? null, $label );
		self::assertNotNull( $stored->{NativeOfferProjection::LAST_CHECK_PROPERTY}[ self::IDENTITY ]['failure_code'] ?? null, $label );

		// Next check still sends the preserved ETag and settles cleanly on 304.
		$adapter->list_failure      = null;
		$adapter->list_conditionals = array();
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ), $label );
		self::assertSame( array( array( 'etag' => $etag ) ), $adapter->list_conditionals, $label );
	}

	public function test_empty_etag_preservation_and_non_transient_or_version_drift_eviction(): void {
		// 1. Prior no_candidates ETag (offer_fingerprint === null) is preserved on transient failure without injecting an offer.
		list( $empty_updater, $empty_adapter ) = $this->etag_subject( '"etag-empty"' );
		$empty_adapter->list_handler           = null;
		$empty_adapter->list_response          = NativeUpdaterTestFixture::list_response( array(), false, false, '"etag-empty"' );
		self::assertFalse( $this->run_wordpress_plugin_check( $empty_updater, '1.0.0' ) );
		$empty_adapter->list_failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $empty_updater, '1.0.0' ) );
		self::assertSame( '"etag-empty"', $this->stored_transient()->{NativeOfferProjection::CONDITIONAL_PROPERTY}[ self::IDENTITY ]['etag'] ?? null );

		// 2. Non-transient failure (http_401) and installed-version drift MUST NOT preserve cached offer or ETag.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		list( $neg_updater, $neg_adapter )                      = $this->etag_subject( '"etag-neg"' );
		self::assertIsArray( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );
		$neg_adapter->list_failure = new ReleaseFailure( 'repository_access_unavailable', fault: array( 'reason' => 'http_401' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );
		$this->assert_evicted();

		$neg_adapter->list_failure = null;
		self::assertIsArray( $this->run_wordpress_plugin_check( $neg_updater, '1.0.0' ) );
		$drifted_updater = $this->make_updater( $neg_adapter, '1.1.0' );
		$this->wire_transient_filters( $drifted_updater );
		$neg_adapter->list_failure = new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_5xx' ) );
		self::assertFalse( $this->run_wordpress_plugin_check( $drifted_updater, '1.1.0' ) );
		$this->assert_evicted();
	}

	public function test_fresh_std_class_save_preserves_peer_sidecars_without_resurrecting_evicted_etags(): void {
		$cond_prop  = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$check_prop = NativeOfferProjection::LAST_CHECK_PROPERTY;
		$peer_id    = 'peer-plugin/peer-plugin.php';
		$second_id  = 'second-plugin/second-plugin.php';
		$second_uri = 'https://github.com/org/second-plugin';
		$descriptor = $this->make_descriptor( '2.0.0', 'v2.0.0', 'rel-2' );
		$adapter_a  = $this->make_adapter( $descriptor );
		$updater_a  = $this->make_updater( $adapter_a, '1.0.0' );

		$second_desc = NativeUpdaterTestFixture::with_facts(
			$descriptor,
			array(
				'canonical_update_uri'       => $second_uri,
				'installed_package_identity' => $second_id,
				'repository_identity'        => 'repo-2',
				'repository_locator'         => 'org/second-plugin',
			)
		);
		$adapter_b   = $this->make_adapter( $second_desc );
		$updater_b   = $this->make_updater( $adapter_b, '1.0.0', null, 'manual', null, $second_id, $second_uri, 'org/second-plugin', 'repo-2', 'Second Plugin' );

		// Verify BOTH filter orders (A then B, and B then A) preserve peer C while allowing B's explicit eviction to stick.
		foreach ( array(
			'a_before_b' => array( $updater_a, $updater_b ),
			'b_before_a' => array( $updater_b, $updater_a ),
		) as $order => $updaters ) {
			$GLOBALS['ran_wp_release_updater_test_site_transients']   = array();
			$GLOBALS['ran_wp_release_updater_test_transient_filters'] = NativeUpdaterTestFixture::transient_filters( 'update_plugins', ...$updaters );
			$peer_cond  = NativeUpdaterTestFixture::conditional_entry( '"peer-etag"', str_repeat( 'c', 64 ) );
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
					$second_id => NativeUpdaterTestFixture::conditional_entry( '"etag-b-old"', str_repeat( 'd', 64 ) ),
				),
				$check_prop => array( $peer_id => $peer_check ),
			);

			// Target A gets a fresh offer; Target B fails with non-transient error (evicting B's own ETag); Core saves fresh stdClass.
			$adapter_a->list_response = NativeUpdaterTestFixture::list_response( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), false, false, '"etag-a-new"' );
			$adapter_b->list_failure  = new ReleaseFailure( 'repository_access_unavailable', fault: array( 'reason' => 'http_401' ) );
			$offer_a                  = $updater_a->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
			self::assertIsArray( $offer_a, $order );
			self::assertFalse( $updater_b->filter_update( false, NativeUpdaterTestFixture::package_data( '1.0.0', $second_uri, array( 'Name' => 'Second Plugin' ) ), $second_id, array() ), $order );

			set_site_transient( 'update_plugins', NativeUpdaterTestFixture::transient_object( array( self::IDENTITY => (object) $offer_a ), array( self::IDENTITY => '1.0.0' ) ) );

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
		$etag                                   = '"etag-304-once"';
		list( $updater, $adapter, $descriptor ) = $this->etag_subject( $etag );
		$reads                                  = 0;
		$GLOBALS['ran_wp_release_updater_test_transient_filters']['site_transient_update_plugins'] = array(
			static function ( mixed $transient ) use ( $updater, &$reads ): mixed {
				++$reads;
				return $updater->filter_cached_update( $transient );
			},
		);

		// Seed initial cached offer + ETag.
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );

		// A 304 Not Modified filter_update() must perform exactly ONE site transient read across stored_conditional, cached_offer_for_not_modified, and stage_check_outcome.
		$reads  = 0;
		$second = $updater->filter_update( false, $this->package_data( '1.0.0' ), self::IDENTITY, array() );
		self::assertIsArray( $second );
		self::assertSame( '2.0.0', $second['version'] );
		self::assertSame( 1, $reads );
		unset( $adapter );

		// parse_token() memoizes rehydrated descriptors by binding_hash + token while still enforcing target_binding checks.
		$binding      = $this->sample_binding();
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

	#[TestWith( array( 'admission' ) )]
	#[TestWith( array( 'liveness' ) )]
	public function test_mid_discovery_admission_or_liveness_loss_evicts_on_transient_failure( string $guard_type ): void {
		$flag                      = true;
		$toggle                    = static function () use ( &$flag ): bool {
			return $flag;
		};
		list( $updater, $adapter ) = $this->etag_subject(
			'"etag-guard-v2"',
			admission: 'admission' === $guard_type ? $toggle : null,
			operation_guard: 'liveness' === $guard_type ? $toggle : null
		);
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ), $guard_type );
		$adapter->list_handler = static function () use ( &$flag ): array {
			$flag = false;
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) );
		};
		self::assertFalse( $this->run_wordpress_plugin_check( $updater, '1.0.0' ), $guard_type );
		$this->assert_evicted( $guard_type );
	}

	public function test_transient_preservation_guards_mid_check_refresh_version_drift_and_last_check_cap(): void {
		$cond_prop  = NativeOfferProjection::CONDITIONAL_PROPERTY;
		$meta_prop  = NativeOfferProjection::CACHE_PROPERTY;
		$check_prop = NativeOfferProjection::LAST_CHECK_PROPERTY;
		$etag       = '"etag-guard-v2"';
		$peer_etag  = NativeUpdaterTestFixture::conditional_entry( '"peer-etag"', str_repeat( 'c', 64 ) );

		// 1. Fresh empty stdClass save when not live or policy-disabled evicts THIS target's prior metadata + ETag while preserving peers.
		$live                                   = true;
		list( $updater, $adapter, $descriptor ) = $this->etag_subject(
			$etag,
			operation_guard: static function () use ( &$live ): bool {
				return $live;
			}
		);
		$candidates                             = array( NativeUpdaterTestFixture::candidate( $descriptor ) );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater, '1.0.0' ) );
		$this->stored_transient()->{$cond_prop}['peer/peer.php'] = $peer_etag;
		$live = false;
		set_site_transient( 'update_plugins', NativeUpdaterTestFixture::transient_object() );
		$this->assert_evicted( 'unlive' );
		self::assertSame( $peer_etag, $this->stored_transient()->{$cond_prop}['peer/peer.php'] ?? null );

		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = NativeUpdaterTestFixture::transient_object(
			extra: array(
				$meta_prop => array(
					self::IDENTITY => array(
						'offer'   => (object) array( 'package' => NativeOfferProjection::METADATA_TOKEN_PREFIX . 'placeholder' ),
						'checked' => '1.0.0',
					),
				),
				$cond_prop => array(
					self::IDENTITY  => $peer_etag,
					'peer/peer.php' => $peer_etag,
				),
			)
		);
		$this->wire_transient_filters( $this->make_updater( $this->make_adapter( $descriptor ), '1.0.0', null, 'disabled' ) );
		set_site_transient( 'update_plugins', NativeUpdaterTestFixture::transient_object() );
		$this->assert_evicted( 'disabled' );
		self::assertSame( $peer_etag, $this->stored_transient()->{$cond_prop}['peer/peer.php'] ?? null );

		// 2. Mid-discovery refresh() invalidates the captured snapshot on 304 (retry) and on transient failure with null-fingerprint ETag.
		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		list( $updater3, $adapter3 )                            = $this->etag_subject( $etag );
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		$did_refresh                 = false;
		$adapter3->list_conditionals = array();
		$adapter3->list_handler      = static function ( array $cond ) use ( &$did_refresh, $updater3, $candidates, $etag ): array {
			if ( ! $did_refresh && ( $cond['etag'] ?? null ) === $etag ) {
				$did_refresh = true;
				$updater3->refresh();
				return NativeUpdaterTestFixture::list_response( array(), true, false, $etag );
			}
			return NativeUpdaterTestFixture::list_response( $candidates, false, false, '"etag-after-refresh"' );
		};
		self::assertIsArray( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		self::assertSame( array( array( 'etag' => $etag ), array() ), $adapter3->list_conditionals );

		$GLOBALS['ran_wp_release_updater_test_site_transients'] = array();
		$adapter3->list_handler                                 = static fn (): array => NativeUpdaterTestFixture::list_response( array(), false, false, '"etag-null-fp"' );
		self::assertFalse( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		self::assertSame( '"etag-null-fp"', $this->stored_transient()->{$cond_prop}[ self::IDENTITY ]['etag'] ?? null );
		$adapter3->list_handler = static function () use ( $updater3 ): array {
			$updater3->refresh();
			throw new ReleaseFailure( 'operation_failed', fault: array( 'reason' => 'http_timeout' ) );
		};
		self::assertFalse( $this->run_wordpress_plugin_check( $updater3, '1.0.0' ) );
		self::assertArrayNotHasKey( self::IDENTITY, $this->stored_transient()->{$cond_prop} ?? array() );

		// 3. cached_offer_for_not_modified() refuses a response entry whose stored checked version drifted from $installed_version.
		$binding      = $this->sample_binding();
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

		// 4. Merged last_check sidecar in preserve_peer_sidecars() stays bounded to 64 entries.
		$prior_checks = array();
		for ( $i = 0; $i < 64; $i++ ) {
			$prior_checks[ 'peer-' . $i . '/p.php' ] = array( 'checked_at' => 1000 + $i );
		}
		$GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] = NativeUpdaterTestFixture::transient_object( extra: array( $check_prop => $prior_checks ) );
		$fresh_with_extra = NativeUpdaterTestFixture::transient_object(
			extra: array(
				$check_prop => array(
					'extra-a/a.php' => array( 'checked_at' => 2000 ),
					'extra-b/b.php' => array( 'checked_at' => 2001 ),
				),
			)
		);
		$updater3->filter_store_update( $fresh_with_extra );
		self::assertLessThanOrEqual( 64, count( $fresh_with_extra->{$check_prop} ) );
		unset( $adapter );
	}

	public function test_cross_prefix_sidecar_preservation_never_resurrects_evicted_etags(): void {
		$script = tempnam( sys_get_temp_dir(), 'ran-prefixed-sidecar-' );
		self::assertIsString( $script );
		$code = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
require $root . '/tests/bootstrap.php';
require $root . '/tests/Support/WordPressTransientStubs.php';
require $root . '/tests/WordPress/NativeUpdaterTestFixture.php';

// Load a real Strauss/PHP-Scoper-style prefixed copy of NativeOfferProjection and its minimal dependencies.
foreach (
	[
		'/src/Dependency/FailureText.php',
		'/src/Runtime/RequestProtocolValidator.php',
		'/src/Runtime/SelectedRuntimeState.php',
		'/src/Contract/IdentityDescriptor.php',
		'/src/Archive/ValidatedPackage.php',
		'/src/Provider/ReleaseCustodyService.php',
		'/src/WordPress/NativeOfferProjection.php',
	] as $rel
) {
	$src = (string) file_get_contents( $root . $rel );
	$src = str_replace( 'declare(strict_types=1);', '', (string) preg_replace( '/\A<\?php\s*/', '', $src ) );
	$src = str_replace(
		[ 'namespace RAN\\WPReleaseUpdater\\V1\\', 'use RAN\\WPReleaseUpdater\\V1\\' ],
		[ 'namespace AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\', 'use AcmePrefixed\\RAN\\WPReleaseUpdater\\V1\\' ],
		$src
	);
	eval( $src );
}

$cond_prop = \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection::CONDITIONAL_PROPERTY;
$results   = [];
$store     = 'ran_wp_release_updater_test_site_transients';

foreach ( [ 'unprefixed_first', 'prefixed_first' ] as $order ) {
	$unprefix = new \RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection( 'alpha/alpha.php', 'https://github.com/acme/alpha' );
	$prefixed = new \AcmePrefixed\RAN\WPReleaseUpdater\V1\WordPress\NativeOfferProjection( 'beta/beta.php', 'https://github.com/acme/beta' );

	$cb_a = static fn ( mixed $t ): mixed => is_object( $t ) ? ( static function ( object $t ) use ( $unprefix ): object { $unprefix->prepare_transient_for_storage( $t, 'plugin', str_repeat( 'a', 64 ), [], '1.0.0', true ); return $t; } )( $t ) : $t;
	$cb_b = static fn ( mixed $t ): mixed => is_object( $t ) ? ( static function ( object $t ) use ( $prefixed ): object { $prefixed->prepare_transient_for_storage( $t, 'plugin', str_repeat( 'b', 64 ), [], '1.0.0', true ); return $t; } )( $t ) : $t;
	$GLOBALS['ran_wp_release_updater_test_transient_filters'] = [
		'pre_set_site_transient_update_plugins' => 'unprefixed_first' === $order ? [ $cb_a, $cb_b ] : [ $cb_b, $cb_a ],
	];

	// Seed ETags for both unprefixed target A and prefixed target B.
	$seed = [
		'alpha/alpha.php' => \RAN\WPReleaseUpdater\V1\Tests\WordPress\NativeUpdaterTestFixture::conditional_entry( '"etag-a"', str_repeat( 'a', 64 ), '1.0.0', null, '1.0.0' ),
		'beta/beta.php'   => \RAN\WPReleaseUpdater\V1\Tests\WordPress\NativeUpdaterTestFixture::conditional_entry( '"etag-b"', str_repeat( 'b', 64 ), '1.0.0', null, '1.0.0' ),
	];
	$GLOBALS[ $store ] = [ 'update_plugins' => (object) [ 'response' => [], 'no_update' => [], $cond_prop => $seed ] ];

	// 1. Copy A evicts via refresh() (evict_for_refresh): Copy B's filter must NOT resurrect Copy A's ETag.
	$unprefix->evict_for_refresh( 'plugin' );
	$after_refresh = $GLOBALS[ $store ]['update_plugins']->{$cond_prop} ?? [];

	// 2. Reseed both, then Copy A marks eviction after HTTP 401 and WordPress saves a fresh stdClass transient.
	$GLOBALS[ $store ] = [ 'update_plugins' => (object) [ 'response' => [], 'no_update' => [], $cond_prop => $seed ] ];
	$unprefix->clear_pending_etag( true );
	set_site_transient( 'update_plugins', (object) [ 'response' => [], 'no_update' => [] ] );
	$after_401 = $GLOBALS[ $store ]['update_plugins']->{$cond_prop} ?? [];

	$results[ $order ] = [
		'refresh_a_absent'  => ! array_key_exists( 'alpha/alpha.php', $after_refresh ),
		'refresh_b_present' => '"etag-b"' === ( $after_refresh['beta/beta.php']['etag'] ?? null ),
		'http401_a_absent'  => ! array_key_exists( 'alpha/alpha.php', $after_401 ),
		'http401_b_present' => '"etag-b"' === ( $after_401['beta/beta.php']['etag'] ?? null ),
	];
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

	private function stored_transient(): \stdClass {
		$stored = $GLOBALS['ran_wp_release_updater_test_site_transients']['update_plugins'] ?? null;
		self::assertInstanceOf( \stdClass::class, $stored );
		return $stored;
	}

	private function assert_evicted( string $message = '' ): void {
		$stored = $this->stored_transient();
		self::assertArrayNotHasKey( self::IDENTITY, $stored->{NativeOfferProjection::CACHE_PROPERTY} ?? array(), $message );
		self::assertArrayNotHasKey( self::IDENTITY, $stored->{NativeOfferProjection::CONDITIONAL_PROPERTY} ?? array(), $message );
	}

	private function assert_check_version( NativePackageUpdater $updater, string $installed, string $expected, string $message = '' ): void {
		$offer = $this->run_wordpress_plugin_check( $updater, $installed );
		self::assertIsArray( $offer, $message );
		self::assertSame( $expected, $offer['version'], $message );
	}

	/** @return array{NativePackageUpdater,ControllableReleaseAdapter,IdentityDescriptor} */
	private function etag_subject( string $etag, ?\Closure $admission = null, ?\Closure $operation_guard = null ): array {
		$descriptor            = $this->make_descriptor();
		$adapter               = $this->make_adapter( $descriptor );
		$updater               = $this->make_updater( $adapter, '1.0.0', $admission, 'manual', $operation_guard );
		$adapter->list_handler = $this->etag_handler( array( NativeUpdaterTestFixture::candidate( $descriptor ) ), $etag );
		$this->wire_transient_filters( $updater );
		return array( $updater, $adapter, $descriptor );
	}

	/** @param list<array{release_identity:string,tag:string,version:string}> $candidates */
	private function etag_handler( array $candidates, string $etag ): \Closure {
		return static fn ( array $cond ): array => ( $cond['etag'] ?? null ) === $etag
			? NativeUpdaterTestFixture::list_response( array(), true, false, $etag )
			: NativeUpdaterTestFixture::list_response( $candidates, false, false, $etag );
	}

	private function wire_transient_filters( NativePackageUpdater $updater ): void {
		$GLOBALS['ran_wp_release_updater_test_transient_filters'] = NativeUpdaterTestFixture::transient_filters( 'update_plugins', $updater );
	}

	/** Mirrors wp_update_plugins(): save current transient, run update_plugins_{host}, then save fresh transient. */
	private function run_wordpress_plugin_check( NativePackageUpdater $updater, string $installed_version ): mixed {
		$current = get_site_transient( 'update_plugins' );
		set_site_transient( 'update_plugins', is_object( $current ) ? $current : NativeUpdaterTestFixture::transient_object() );
		$offer = $updater->filter_update( false, $this->package_data( $installed_version ), self::IDENTITY, array() );
		set_site_transient( 'update_plugins', NativeUpdaterTestFixture::transient_object( is_array( $offer ) ? array( self::IDENTITY => (object) $offer ) : array(), array( self::IDENTITY => $installed_version ) ) );
		return $offer;
	}

	private function make_descriptor( string $version = '2.0.0', string $tag = 'v2.0.0', string $release_id = 'rel-2' ): IdentityDescriptor {
		return NativeUpdaterTestFixture::descriptor(
			array(
				'artifact_filename'          => 'sample-plugin.zip',
				'artifact_identity'          => 'asset-' . $release_id,
				'canonical_update_uri'       => self::UPDATE_URI,
				'commit_identity'            => str_repeat( 'b', 40 ),
				'installed_package_identity' => self::IDENTITY,
				'provider_code'              => 'github',
				'release_identity'           => $release_id,
				'repository_identity'        => 'repo-1',
				'repository_locator'         => 'org/sample-plugin',
				'tag'                        => $tag,
				'version'                    => $version,
			),
			array( 'provenance_verified' => false )
		);
	}

	private function make_adapter( IdentityDescriptor $descriptor ): ControllableReleaseAdapter {
		return new ControllableReleaseAdapter( $descriptor, __FILE__, sys_get_temp_dir() );
	}

	/** @return TargetBinding */
	private function sample_binding(
		string $policy = 'manual',
		string $identity = self::IDENTITY,
		string $uri = self::UPDATE_URI,
		string $locator = 'org/sample-plugin',
		string $repo_id = 'repo-1'
	): array {
		return NativeUpdaterTestFixture::binding(
			array(
				'canonical_repository_locator' => $locator,
				'canonical_update_uri'         => $uri,
				'installed_package_identity'   => $identity,
				'maximum_artifact_bytes'       => 1048576,
				'php_runtime_version'          => '8.2.0',
				'provider_code'                => 'github',
				'stable_repository_identity'   => $repo_id,
				'update_policy'                => $policy,
				'wordpress_runtime_version'    => '6.5.0',
			)
		);
	}

	private function make_updater(
		ControllableReleaseAdapter $adapter,
		string $installed_version = '1.0.0',
		?\Closure $admission = null,
		string $policy = 'manual',
		?\Closure $operation_guard = null,
		string $identity = self::IDENTITY,
		string $uri = self::UPDATE_URI,
		string $locator = 'org/sample-plugin',
		string $repo_id = 'repo-1',
		string $name = 'Sample Plugin'
	): NativePackageUpdater {
		$updater = NativePackageUpdater::from_configuration(
			NativeUpdaterTestFixture::config(
				array(
					'installed_directory'        => '/tmp/' . dirname( $identity ),
					'installed_package_identity' => $identity,
					'policy'                     => $policy,
					'update_uri'                 => $uri,
				),
				array(
					'Author'      => 'Sample Author',
					'Description' => 'Sample',
					'Name'        => $name,
					'RequiresWP'  => '6.5',
					'Version'     => $installed_version,
				)
			),
			$this->sample_binding( $policy, $identity, $uri, $locator, $repo_id ),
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
		return NativeUpdaterTestFixture::package_data( $version, self::UPDATE_URI, array( 'Name' => 'Sample Plugin' ) );
	}
}
