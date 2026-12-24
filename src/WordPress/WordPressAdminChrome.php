<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Dependency\FailureText;
use RAN\WPReleaseUpdater\V1\Runtime\RequestBroker;
use RAN\WPReleaseUpdater\V1\Runtime\SelectedRuntimeState;

/**
 * Minimal native WordPress admin chrome registered once by the elected runtime copy.
 *
 * Owns:
 * - Site Health direct status check (`site_status_tests`).
 * - Plugins screen "Check for updates" row-meta link (`plugin_row_meta`), nonce/capability-checked
 *   `admin_post_ran_wp_release_updater_check` action, and dismissible `admin_notices` feedback.
 * - Conditional `WP_CLI` `ran-release-updater status` command (zero overhead on web requests).
 *
 * @internal
 */
final class WordPressAdminChrome {

	private const ACTION_CHECK     = 'ran_wp_release_updater_check';
	private const NOTICE_NONCE_KEY = 'ran_wru_nonce';
	private const NOTICE_RESULT    = 'ran_wru_check';
	private const NOTICE_REASON    = 'ran_wru_reason';
	private const NOTICE_TARGET    = 'ran_wru_target';

	/** @var array<string,bool> Map of plugin_file identity => show_check_link */
	private array $plugin_links = array();
	private bool $registered    = false;

	/**
	 * @param (\Closure():list<array{target_type:?string,slug:?string,state:string,code:string,installed_version:?string,offered_version:?string,failure_code:?string,failure_reason?:?string,candidate_validation_code:?string}>)|null $target_summaries
	 */
	public function __construct(
		private RequestBroker $broker,
		private ?SelectedRuntimeState $selected_state = null,
		private ?\Closure $target_summaries = null
	) {}

	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		$is_admin         = function_exists( 'is_admin' ) && is_admin();
		$is_cron          = defined( 'DOING_CRON' ) && true === constant( 'DOING_CRON' );
		if ( ( $is_admin || $is_cron ) && function_exists( 'add_filter' ) ) {
			add_filter( 'site_status_tests', array( $this, 'filter_site_status_tests' ), 10, 1 );
		}
		if ( $is_admin ) {
			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'plugin_row_meta', array( $this, 'filter_plugin_row_meta' ), 10, 2 );
			}
			if ( function_exists( 'add_action' ) ) {
				add_action( 'admin_post_' . self::ACTION_CHECK, array( $this, 'handle_check_for_updates_action' ), 10, 0 );
				add_action( 'admin_notices', array( $this, 'render_check_notice' ), 10, 0 );
				add_action( 'network_admin_notices', array( $this, 'render_check_notice' ), 10, 0 );
			}
		}
		if ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'ran-release-updater status', array( $this, 'cli_status' ) );
		}
	}

	/** Tracks whether a registered plugin target opts into the Plugins screen Check link. */
	public function register_plugin_target( string $plugin_identity, bool $show_check_link ): void {
		$this->plugin_links[ $plugin_identity ] = $show_check_link;
	}

	/**
	 * @param mixed $tests
	 * @return mixed
	 */
	public function filter_site_status_tests( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}
		$tests['direct']['ran_wp_release_updater_status'] = array(
			'label' => 'RAN WP Release Updater status',
			'test'  => array( $this, 'site_health_test' ),
		);
		return $tests;
	}

	/**
	 * Site Health direct test reporting runtime conflicts, inactive targets, and failed update checks.
	 *
	 * @return array{label:string,status:'good'|'recommended'|'critical',badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public function site_health_test(): array {
		$diag      = $this->broker->diagnostics();
		$summaries = $this->collect_target_summaries();
		$issues    = array();
		$critical  = false;

		$state = is_string( $diag['state'] ?? null ) ? $diag['state'] : 'inactive';
		if ( 'active' !== $state && 'collecting' !== $state ) {
			$critical = 'conflict' === $state;
			$code     = 'runtime_inactive';
			if ( is_array( $diag['diagnostics'] ?? null ) && array() !== $diag['diagnostics'] ) {
				$first = $diag['diagnostics'][0] ?? null;
				if ( is_array( $first ) && is_string( $first['code'] ?? null ) ) {
					$code = self::safe_code( $first['code'] ) ?? 'runtime_inactive';
				}
			}
			$issues[] = 'Runtime status: ' . $state . ' (' . $code . ')';
		}

		foreach ( $summaries as $target ) {
			$label = FailureText::strict( $target['slug'] ?? ( $target['target_type'] ?? 'package' ), 64 ) ?? 'package';
			$code  = self::safe_code( $target['code'] ) ?? 'inactive';
			if ( 'active' !== $target['state'] ) {
				$issues[] = $label . ': ' . $target['state'] . ' (' . $code . ')';
				continue;
			}
			$failure = $target['failure_code'];
			if ( null !== $failure ) {
				$safe_fail   = self::safe_code( $failure ) ?? 'update_failed';
				$safe_reason = isset( $target['failure_reason'] ) && is_string( $target['failure_reason'] )
					? self::safe_code( $target['failure_reason'] )
					: null;
				$detail      = null !== $safe_reason && $safe_reason !== $safe_fail ? $safe_fail . ': ' . $safe_reason : $safe_fail;
				$issues[]    = $label . ': last update error (' . $detail . ')';
				continue;
			}
			$validation = $target['candidate_validation_code'];
			if ( null !== $validation && ! in_array( $validation, array( 'candidate_not_newer', 'archive_identity_verified' ), true ) ) {
				$safe_val = self::safe_code( $validation ) ?? 'check_failed';
				$issues[] = $label . ': last check issue (' . $safe_val . ')';
			}
		}

		if ( array() === $issues ) {
			$version = FailureText::strict( $this->selected_runtime_version(), 64 ) ?? 'unknown';
			return array(
				'label'       => 'Release updater targets are healthy',
				'status'      => 'good',
				'badge'       => array(
					'label' => 'Updates',
					'color' => 'blue',
				),
				'description' => '<p>' . self::esc_html( 'Active runtime copy ' . $version . ' (protocol ' . RequestBroker::PROTOCOL_VERSION . ') with ' . count( $summaries ) . ' enrolled target(s).' ) . '</p>',
				'actions'     => '',
				'test'        => 'ran_wp_release_updater_status',
			);
		}

		$list_items = array_map(
			static fn ( string $line ): string => '<li>' . self::esc_html( $line ) . '</li>',
			$issues
		);
		return array(
			'label'       => $critical ? 'Release updater runtime conflict detected' : 'One or more release updater targets need attention',
			'status'      => $critical ? 'critical' : 'recommended',
			'badge'       => array(
				'label' => 'Updates',
				'color' => $critical ? 'red' : 'orange',
			),
			'description' => '<p>Some release-tracked packages are inactive or reported an update-check failure:</p><ul>' . implode( '', $list_items ) . '</ul>',
			'actions'     => '',
			'test'        => 'ran_wp_release_updater_status',
		);
	}

	/**
	 * Adds a capability- and nonce-checked "Check for updates" link to registered plugin rows.
	 *
	 * @param mixed $links
	 * @param mixed $plugin_file
	 * @return mixed
	 */
	public function filter_plugin_row_meta( mixed $links, mixed $plugin_file ): mixed {
		if (
			! is_array( $links )
			|| ! is_string( $plugin_file )
			|| true !== ( $this->plugin_links[ $plugin_file ] ?? false )
			|| ! function_exists( 'current_user_can' )
			|| ! current_user_can( 'update_plugins' )
			|| ! function_exists( 'admin_url' )
			|| ! function_exists( 'wp_create_nonce' )
		) {
			return $links;
		}
		$nonce   = (string) wp_create_nonce( self::ACTION_CHECK . '_' . $plugin_file );
		$network = function_exists( 'is_network_admin' ) && is_network_admin() ? '&network=1' : '';
		$url     = admin_url( 'admin-post.php?action=' . self::ACTION_CHECK . '&target=' . rawurlencode( $plugin_file ) . $network . '&_wpnonce=' . rawurlencode( $nonce ) );
		$href    = function_exists( 'esc_url' ) ? esc_url( $url ) : self::esc_attr( $url );
		$links[] = '<a href="' . $href . '">Check for updates</a>';
		return $links;
	}

	/** WordPress `admin_post_` hook entrypoint (void return). */
	public function handle_check_for_updates_action(): void {
		$this->handle_check_for_updates( true );
	}

	/**
	 * Handles the Plugins screen "Check for updates" action, verifying capability and nonce.
	 *
	 * @return array{result:string,reason:?string,redirect:?string}
	 */
	public function handle_check_for_updates( bool $terminate = true ): array {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_plugins' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( 'Sorry, you are not allowed to check for plugin updates.', '', array( 'response' => 403 ) );
			}
			return array(
				'result'   => 'forbidden',
				'reason'   => 'capability_denied',
				'redirect' => null,
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Target identity is matched strictly against registered targets and verified via check_admin_referer() immediately below.
		$raw_target = isset( $_GET['target'] ) && is_string( $_GET['target'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['target'] ) : $_GET['target'] ) : '';
		$target     = trim( (string) $raw_target );
		if ( '' === $target || true !== ( $this->plugin_links[ $target ] ?? false ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( 'Unknown update target.', '', array( 'response' => 400 ) );
			}
			return array(
				'result'   => 'invalid',
				'reason'   => 'target_unknown',
				'redirect' => null,
			);
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( self::ACTION_CHECK . '_' . $target );
		}

		$report           = function_exists( 'apply_filters' )
			? apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', $target )
			: null;
		$reason           = is_array( $report ) && is_string( $report['reason'] ?? null ) ? $report['reason'] : 'unexpected_failure';
		$has_cached_offer = false;
		if ( 'not_modified' === $reason && function_exists( 'get_site_transient' ) ) {
			$transient        = get_site_transient( 'update_plugins' );
			$has_cached_offer = is_object( $transient )
				&& isset( $transient->response )
				&& is_array( $transient->response )
				&& isset( $transient->response[ $target ] );
		}
		$result = match ( true ) {
			'update_available' === $reason || ( 'not_modified' === $reason && $has_cached_offer ) => 'update_available',
			in_array( $reason, array( 'no_candidates', 'no_newer_candidate' ), true ) => 'up_to_date',
			'not_modified' === $reason => 'unchanged',
			default => 'failed',
		};
		$safe_reason = self::safe_code( $reason ) ?? 'unexpected_failure';
		$safe_target = FailureText::strict( dirname( $target ), 64 ) ?? 'plugin';
		$nonce       = function_exists( 'wp_create_nonce' ) ? (string) wp_create_nonce( self::NOTICE_NONCE_KEY ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce already verified via check_admin_referer() above; strictly matched to '1'.
		$from_net = isset( $_GET['network'] ) && '1' === $_GET['network'] && function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'network_admin_url' );
		$base     = $from_net
			? (string) network_admin_url( 'plugins.php' )
			: ( function_exists( 'self_admin_url' ) ? (string) self_admin_url( 'plugins.php' ) : 'plugins.php' );
		$query    = http_build_query(
			array(
				self::NOTICE_RESULT    => $result,
				self::NOTICE_REASON    => $safe_reason,
				self::NOTICE_TARGET    => $safe_target,
				self::NOTICE_NONCE_KEY => $nonce,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$redirect = $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . $query;
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $redirect );
			if ( $terminate ) {
				exit;
			}
		}
		return array(
			'result'   => $result,
			'reason'   => $safe_reason,
			'redirect' => $redirect,
		);
	}

	/** Renders a standard WordPress admin notice after a manual "Check for updates" redirect. */
	public function render_check_notice(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified via wp_verify_nonce() immediately below.
		$nonce = isset( $_GET[ self::NOTICE_NONCE_KEY ] ) && is_string( $_GET[ self::NOTICE_NONCE_KEY ] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET[ self::NOTICE_NONCE_KEY ] ) : $_GET[ self::NOTICE_NONCE_KEY ] ) : '';
		if ( ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( (string) $nonce, self::NOTICE_NONCE_KEY ) ) {
			return;
		}
		if ( ! isset( $_GET[ self::NOTICE_RESULT ] ) || ! is_string( $_GET[ self::NOTICE_RESULT ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against a closed literal set below.
		$result = (string) ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET[ self::NOTICE_RESULT ] ) : $_GET[ self::NOTICE_RESULT ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Screened strictly through FailureText::strict() immediately below.
		$raw_target = isset( $_GET[ self::NOTICE_TARGET ] ) && is_string( $_GET[ self::NOTICE_TARGET ] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET[ self::NOTICE_TARGET ] ) : $_GET[ self::NOTICE_TARGET ] ) : 'plugin';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Matched against closed snake_case diagnostic identifier format below.
		$raw_reason = isset( $_GET[ self::NOTICE_REASON ] ) && is_string( $_GET[ self::NOTICE_REASON ] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET[ self::NOTICE_REASON ] ) : $_GET[ self::NOTICE_REASON ] ) : 'unexpected_failure';
		$target     = FailureText::strict( (string) $raw_target, 64 ) ?? 'plugin';
		$reason     = self::safe_code( (string) $raw_reason ) ?? 'unexpected_failure';

		$class   = 'failed' === $result ? 'notice-warning' : 'notice-info';
		$message = match ( $result ) {
			'update_available' => 'Update available for ' . $target . '.',
			'up_to_date'       => $target . ' is up to date.',
			'unchanged'        => 'No release changes found for ' . $target . ' since the last check.',
			'failed'           => 'Update check failed for ' . $target . ' (' . $reason . ').',
			default            => '',
		};
		if ( '' === $message ) {
			return;
		}
		if ( function_exists( 'esc_attr' ) && function_exists( 'esc_html' ) ) {
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Non-WordPress fallback uses htmlspecialchars() via self::esc_attr() and self::esc_html().
		echo '<div class="notice ' . self::esc_attr( $class ) . ' is-dismissible"><p>' . self::esc_html( $message ) . '</p></div>';
	}

	/**
	 * Lightweight WP-CLI `ran-release-updater status` command.
	 *
	 * @param list<string>        $args
	 * @param array<string,mixed> $assoc_args
	 */
	public function cli_status( array $args = array(), array $assoc_args = array() ): void {
		unset( $args, $assoc_args );
		if ( ! class_exists( '\\WP_CLI' ) ) {
			return;
		}
		$diag    = $this->broker->diagnostics();
		$version = $this->selected_runtime_version();
		$state   = is_string( $diag['state'] ?? null ) ? $diag['state'] : 'unknown';
		\WP_CLI::log( sprintf( 'Runtime: %s (protocol %d, state: %s)', $version, RequestBroker::PROTOCOL_VERSION, $state ) );
		$rows = array();
		foreach ( $this->collect_target_summaries() as $t ) {
			$rows[] = array(
				'type'      => $t['target_type'] ?? 'unknown',
				'target'    => $t['slug'] ?? 'unknown',
				'state'     => $t['state'],
				'code'      => $t['code'],
				'installed' => $t['installed_version'] ?? '-',
				'offered'   => $t['offered_version'] ?? '-',
				'failure'   => $t['failure_code'] ?? $t['candidate_validation_code'] ?? '-',
			);
		}
		if ( array() === $rows ) {
			\WP_CLI::log( 'No release-updater targets enrolled.' );
			return;
		}
		if ( function_exists( '\\WP_CLI\\Utils\\format_items' ) ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'type', 'target', 'state', 'code', 'installed', 'offered', 'failure' ) );
			return;
		}
		foreach ( $rows as $row ) {
			\WP_CLI::log( implode( "\t", $row ) );
		}
	}

	private function selected_runtime_version(): string {
		return NativeOfferProjection::runtime_version( $this->selected_state );
	}

	/**
	 * @return list<array{target_type:?string,slug:?string,state:string,code:string,installed_version:?string,offered_version:?string,failure_code:?string,failure_reason?:?string,candidate_validation_code:?string}>
	 */
	private function collect_target_summaries(): array {
		$summaries = array();
		// @phpstan-ignore function.alreadyNarrowedType (Older protocol-16 SelectedRuntimeState copies may not define rejected_targets().)
		$rejected = null !== $this->selected_state && method_exists( $this->selected_state, 'rejected_targets' )
			? $this->selected_state->rejected_targets()
			: array();
		foreach ( $rejected as $entry ) {
			$summaries[] = array(
				'target_type'               => $entry['target_type'],
				'slug'                      => $entry['slug'],
				'state'                     => 'inactive',
				'code'                      => $entry['code'],
				'installed_version'         => null,
				'offered_version'           => null,
				'failure_code'              => null,
				'candidate_validation_code' => null,
			);
		}
		if ( null !== $this->target_summaries ) {
			foreach ( ( $this->target_summaries )() as $item ) {
				$summaries[] = $item;
			}
		}
		return $summaries;
	}

	/** Validates closed snake_case diagnostic codes without dropping documented codes such as credential_unavailable. */
	private static function safe_code( ?string $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $value ) ? $value : null;
	}

	private static function esc_html( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function esc_attr( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
