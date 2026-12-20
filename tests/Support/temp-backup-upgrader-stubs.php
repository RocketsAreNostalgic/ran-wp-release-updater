<?php

declare(strict_types=1);

// Isolated WordPress upgrader and hook stubs loaded only inside separate-process unit tests.

if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found -- Mirror WordPress global error class for isolated unit tests.
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public mixed $data = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
	}
}
if ( ! class_exists( 'WP_Upgrader_Skin' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Mirror WordPress Core skin identity.
	class WP_Upgrader_Skin {
		public mixed $result = null;
	}
}
if ( ! class_exists( 'WP_Upgrader' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Mirror WordPress Core WP_Upgrader private temp_backups/temp_restores properties.
	class WP_Upgrader {
		public mixed $result = null;
		public WP_Upgrader_Skin $skin;
		/** @var list<array<string,mixed>> */
		private array $temp_backups = array();
		/** @var list<array<string,mixed>> */
		private array $temp_restores = array();

		public function __construct( ?WP_Upgrader_Skin $skin = null ) {
			$this->skin = $skin ?? new WP_Upgrader_Skin();
		}
		public function restore_temp_backup(): void {
			foreach ( $this->temp_restores as $entry ) {
				$GLOBALS['ran_wp_release_updater_test_tbd_restored'][] = $entry;
			}
		}
		public function delete_temp_backup(): void {
			foreach ( $this->temp_backups as $entry ) {
				$GLOBALS['ran_wp_release_updater_test_tbd_deleted'][] = $entry;
			}
		}
	}
}
if ( ! class_exists( 'Plugin_Upgrader' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Mirror WordPress Core Plugin_Upgrader identity.
	class Plugin_Upgrader extends WP_Upgrader {}
}
if ( ! class_exists( 'Theme_Upgrader' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, Generic.Classes.DuplicateClassName.Found, Generic.Files.OneObjectStructurePerFile.MultipleFound -- Mirror WordPress Core Theme_Upgrader identity.
	class Theme_Upgrader extends WP_Upgrader {}
}
if ( ! function_exists( 'add_filter' ) ) {
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global filter registration with callback deduplication.
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $arguments = 1 ): bool {
		unset( $arguments );
		$existing = $GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ][ $priority ] ?? array();
		if ( ! in_array( $callback, $existing, true ) ) {
			$GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ][ $priority ][] = $callback;
		}
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global action registration.
	function add_action( string $hook, mixed $callback, int $priority = 10, int $arguments = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $arguments );
	}
}
if ( ! function_exists( 'remove_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global action removal.
	function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
		$list = $GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ][ $priority ] ?? array();
		$kept = array();
		$hit  = false;
		foreach ( $list as $registered ) {
			if ( $registered === $callback ) {
				$hit = true;
				continue;
			}
			$kept[] = $registered;
		}
		$GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ][ $priority ] = $kept;
		return $hit;
	}
}
if ( ! function_exists( 'remove_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global filter removal.
	function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
		return remove_action( $hook, $callback, $priority );
	}
}
if ( ! function_exists( 'do_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global action dispatch.
	function do_action( string $hook, mixed ...$args ): void {
		$previous = $GLOBALS['ran_wp_release_updater_test_tbd_doing'] ?? null;
		$GLOBALS['ran_wp_release_updater_test_tbd_doing'] = $hook;
		$priorities                                       = $GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ] ?? array();
		ksort( $priorities );
		try {
			foreach ( array_keys( $priorities ) as $priority ) {
				foreach ( $GLOBALS['ran_wp_release_updater_test_tbd_hooks'][ $hook ][ $priority ] ?? array() as $callback ) {
					$callback( ...$args );
				}
			}
		} finally {
			$GLOBALS['ran_wp_release_updater_test_tbd_doing'] = $previous;
		}
	}
}
if ( ! function_exists( 'doing_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress global doing_action check.
	function doing_action( string $hook ): bool {
		return ( $GLOBALS['ran_wp_release_updater_test_tbd_doing'] ?? null ) === $hook;
	}
}
if ( ! function_exists( 'get_filesystem_method' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Mirror WordPress direct filesystem method probe.
	function get_filesystem_method(): string {
		return 'direct';
	}
}
