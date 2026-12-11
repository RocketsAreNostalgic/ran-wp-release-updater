<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Runtime;

use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Dependency\FailureText;

/**
 * Internal protocol/wire validator for RequestBroker handoff boundaries.
 *
 * @internal RequestBroker remains the sole owner of request-local lifecycle state.
 */
final class RequestProtocolValidator {

	private const MAX_DIAGNOSTICS            = 16;
	private const TERMINAL_CODES             = array(
		'declaration_invalid',
		'provider_code_invalid',
		'repository_locator_invalid',
		'repository_identity_invalid',
		'release_channel_invalid',
		'update_policy_invalid',
		'credential_resolver_invalid',
		'maximum_artifact_bytes_invalid',
		'installed_file_invalid',
		'installed_file_missing',
		'installed_file_unreadable',
		'installed_file_not_regular',
		'installed_file_symlink',
		'installed_file_outside_root',
		'installed_file_root_ambiguous',
		'installed_file_changed',
		'plugin_root_level_unsupported',
		'theme_header_file_invalid',
		'theme_nested_identity_unsupported',
		'installed_header_missing',
		'installed_header_ambiguous',
		'installed_header_invalid',
		'installed_update_uri_mismatch',
		'installed_requirement_incompatible',
		'unsupported_provider',
		'target_declaration_conflict',
		'target_composition_failed',
		'activation_boundary_missed',
		'runtime_environment_invalid',
		'runtime_selection_inactive',
		'runtime_load_failed',
		'runtime_handoff_invalid',
		'protocol_conflict_inactive',
	);
	private const CANDIDATE_VALIDATION_CODES = array(
		'archive_encrypted',
		'archive_entry_limit',
		'archive_entry_unreadable',
		'archive_file_identity_mismatch',
		'archive_header_duplicate',
		'archive_header_missing',
		'archive_header_unreadable',
		'archive_identity_verified',
		'archive_metadata_identity_mismatch',
		'archive_path_duplicate',
		'archive_path_unsafe',
		'archive_php_requirement_incompatible',
		'archive_root_mismatch',
		'archive_size_limit',
		'archive_target_policy_invalid',
		'archive_unreadable',
		'archive_update_uri_mismatch',
		'archive_version_mismatch',
		'archive_wordpress_requirement_incompatible',
		'archive_zip_extension_unavailable',
		'candidate_admission_rejected',
		'candidate_descriptor_mismatch',
		'candidate_inspection_failed',
		'candidate_invalid',
		'candidate_list_invalid',
		'candidate_not_newer',
		'candidate_validation_failed',
		'release_list_failed',
	);
	private const FAILURE_CODES              = array(
		'acquisition_failed',
		'acquisition_identity_invalid',
		'archive_changed_before_extraction',
		'archive_encrypted',
		'archive_entry_limit',
		'archive_entry_unreadable',
		'archive_file_identity_mismatch',
		'archive_header_duplicate',
		'archive_header_missing',
		'archive_header_unreadable',
		'archive_metadata_identity_mismatch',
		'archive_path_duplicate',
		'archive_path_unsafe',
		'archive_php_requirement_incompatible',
		'archive_root_mismatch',
		'archive_size_limit',
		'archive_target_policy_invalid',
		'archive_unreadable',
		'archive_update_uri_mismatch',
		'archive_version_mismatch',
		'archive_wordpress_requirement_incompatible',
		'archive_zip_extension_unavailable',
		'binding_fence_lost',
		'descriptor_admission_rejected',
		'download_digest_mismatch',
		'download_size_mismatch',
		'installed_file_changed',
		'installed_file_missing',
		'installed_file_not_regular',
		'installed_file_outside_root',
		'installed_file_symlink',
		'installed_file_unreadable',
		'installed_header_ambiguous',
		'installed_header_invalid',
		'installed_header_missing',
		'installed_requirement_incompatible',
		'installed_update_uri_mismatch',
		'outcome_uncertain',
		'policy_blocked',
		'remote_release_changed',
		'runtime_liveness_lost',
		'runtime_package_identity_invalid',
		'staged_package_identity_invalid',
		'target_is_working_copy',
		'unverified_install_result',
		'unverified_pre_download',
		'unverified_pre_download_result',
		'unverified_pre_install',
	);
	private const RELATIONSHIPS              = array( 'invalid', 'newer', 'older', 'same' );

	/** Shared validation for the persisted record and its identical status projection. */
	public static function valid_native_outcome( mixed $value ): bool {
		if ( null === $value ) {
			return true;
		}
		if ( ! is_array( $value ) || ! self::exact_keys( $value, array( 'outcome', 'source', 'wordpress_code', 'release_identity', 'version', 'last_observed_step', 'recorded_at' ) ) ) {
			return false;
		}
		return in_array( $value['outcome'], array_merge( array( 'uncertain', 'verified_success' ), self::FAILURE_CODES ), true )
			&& in_array( $value['source'], array( 'wordpress', 'release_updater' ), true )
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Preserve the exact lowercase source wire value.
			&& ( null === $value['wordpress_code'] || ( 'wordpress' === $value['source'] && is_string( $value['wordpress_code'] ) && self::screen_wordpress_code( $value['wordpress_code'] ) === $value['wordpress_code'] ) )
			&& ( 'verified_success' !== $value['outcome'] || ( 'release_updater' === $value['source'] && null === $value['wordpress_code'] ) )
			&& self::opaque( $value['release_identity'], 191 )
			&& is_string( $value['version'] ) && ReleaseVersion::normalize_header( $value['version'] ) === $value['version']
			&& ( null === $value['last_observed_step'] || in_array( $value['last_observed_step'], array( 'archive_admitted', 'extraction_admitted', 'staging_verified', 'install_result_captured', 'completion_observed' ), true ) )
			&& is_int( $value['recorded_at'] ) && $value['recorded_at'] > 0 && $value['recorded_at'] <= 9007199254740991;
	}

	/** Keep foreign identifiers unchanged; their source is carried separately. */
	public static function screen_wordpress_code( string $code ): ?string {
		return FailureText::identifier( $code ) === $code && FailureText::strict( $code, 64 ) === $code ? $code : null;
	}

	public static function is_native_failure_code( string $code ): bool {
		return in_array( $code, self::FAILURE_CODES, true );
	}

	public static function is_candidate_validation_code( string $code ): bool {
		return in_array( $code, self::CANDIDATE_VALIDATION_CODES, true );
	}

	public static function owned_by( object $value, string $root ): bool {
		try {
			$file = ( new \ReflectionClass( $value ) )->getFileName();
		} catch ( \ReflectionException ) {
			return false;
		}
		return is_string( $file ) && str_starts_with( $file, $root . DIRECTORY_SEPARATOR );
	}

	/** @param list<string> $expected */
	public static function exact_public_methods( object $value, array $expected ): bool {
		$methods = array();
		foreach ( ( new \ReflectionClass( $value ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( ! $method->isConstructor() ) {
				$methods[] = $method->getName();
			}
		}
		sort( $methods, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $expected === $methods;
	}

	public static function valid_status( mixed $status ): bool {
		if (
			! is_array( $status )
			|| ! self::exact_keys( $status, array( 'state', 'declaration_accepted', 'hooks_registered', 'code', 'native' ) )
			|| ! is_string( $status['code'] )
			|| ! is_bool( $status['declaration_accepted'] )
			|| ! is_bool( $status['hooks_registered'] )
			|| ! in_array( $status['state'], array( 'new', 'queued', 'deferred', 'active', 'inactive' ), true )
		) {
			return false;
		}
		if ( ! self::valid_native_status( $status['native'] ) ) {
			return false;
		}

		return match ( $status['state'] ) {
			'new' => false === $status['declaration_accepted']
				&& false === $status['hooks_registered']
				&& 'target_unregistered' === $status['code']
				&& null === $status['native'],
			'queued' => true === $status['declaration_accepted']
				&& false === $status['hooks_registered']
				&& 'target_queued' === $status['code']
				&& null === $status['native'],
			'deferred' => true === $status['declaration_accepted']
				&& false === $status['hooks_registered']
				&& 'declaration_deferred_operation_started' === $status['code']
				&& null === $status['native'],
			'active' => true === $status['declaration_accepted']
				&& true === $status['hooks_registered']
				&& 'target_active' === $status['code']
				&& is_array( $status['native'] ),
			'inactive' => in_array( $status['code'], self::TERMINAL_CODES, true ) && ( ! $status['hooks_registered'] || is_array( $status['native'] ) ),
		};
	}

	public static function valid_native_status( mixed $native ): bool {
		$keys = array(
			'candidate_header_version',
			'candidate_tag',
			'candidate_validation_code',
			'candidate_version',
			'failure_code',
			'installed_version',
			'last_check',
			'offered_release_identity',
			'offered_version',
			'relationship',
			'last_native_outcome',
		);
		if ( null === $native ) {
			return true;
		}
		if ( ! is_array( $native ) || ! self::exact_keys( $native, $keys ) ) {
			return false;
		}
		foreach ( array( 'candidate_header_version', 'candidate_tag', 'candidate_version', 'installed_version', 'offered_version' ) as $key ) {
			if ( null !== $native[ $key ] && ( ! is_string( $native[ $key ] ) || '' === $native[ $key ] ) ) {
				return false;
			}
		}
		if ( null !== $native['offered_release_identity'] && ! self::opaque( $native['offered_release_identity'], 191 ) ) {
			return false;
		}
		return self::valid_native_outcome( $native['last_native_outcome'] )
			&& ( null === $native['candidate_validation_code'] || in_array( $native['candidate_validation_code'], self::CANDIDATE_VALIDATION_CODES, true ) )
			&& ( null === $native['failure_code'] || in_array( $native['failure_code'], self::FAILURE_CODES, true ) )
			&& ( null === $native['last_check'] || ( is_int( $native['last_check'] ) && 0 < $native['last_check'] ) )
			&& ( null === $native['relationship'] || in_array( $native['relationship'], self::RELATIONSHIPS, true ) )
			&& ( null === $native['offered_release_identity'] ) === ( null === $native['offered_version'] );
	}

	public static function valid_diagnostics( mixed $diagnostics, string $state ): bool {
		if (
			! is_array( $diagnostics )
			|| ! self::exact_keys( $diagnostics, array( 'state', 'diagnostics' ) )
			|| $state !== $diagnostics['state']
			|| ! is_array( $diagnostics['diagnostics'] )
			|| self::MAX_DIAGNOSTICS < count( $diagnostics['diagnostics'] )
		) {
			return false;
		}
		foreach ( $diagnostics['diagnostics'] as $diagnostic ) {
			if (
				! is_array( $diagnostic )
				|| ! self::exact_keys( $diagnostic, array( 'code' ) )
				|| ! is_string( $diagnostic['code'] )
				|| ! self::valid_diagnostic_code( $diagnostic['code'] )
			) {
				return false;
			}
		}
		return true;
	}

	public static function valid_diagnostic_code( string $code ): bool {
		$runtime_codes = array(
			'activation_in_progress',
			'late_candidate_rejected',
			'runtime_active',
			'declaration_deferred_operation_started',
			'target_queued',
			'target_unregistered',
			'update_completed',
		);
		return in_array(
			$code,
			array_merge( self::TERMINAL_CODES, self::CANDIDATE_VALIDATION_CODES, self::FAILURE_CODES, $runtime_codes ),
			true
		);
	}

	/** @param array<string,mixed> $value */
	public static function declaration_code( array $value ): ?string {
		$keys = array(
			'target_type',
			'installed_file',
			'provider_code',
			'repository_locator',
			'repository_identity',
			'channel',
			'update_policy',
			'credential_resolver',
			'maximum_artifact_bytes',
			'operation_guard',
			'native_mutation_begin',
			'native_mutation_complete',
			'descriptor_admission',
		);
		if ( array_key_exists( 'allow_working_copy', $value ) ) {
			if ( ! is_bool( $value['allow_working_copy'] ) ) {
				return 'declaration_invalid';
			}
			$keys[] = 'allow_working_copy';
		}
		if (
			! self::exact_keys( $value, $keys )
			|| ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true )
		) {
			return 'declaration_invalid';
		}
		$file        = $value['installed_file'];
		$normalized  = is_string( $file ) ? str_replace( '\\', '/', $file ) : '';
		$is_absolute = str_starts_with( $normalized, '/' ) || 1 === preg_match( '/\A[A-Za-z]:\//D', $normalized );
		$is_unc      = str_starts_with( $normalized, '//' );
		$unc_parts   = $is_unc ? explode( '/', substr( $normalized, 2 ) ) : array();
		if (
			! is_string( $file )
			|| '' === $file
			|| 4096 < strlen( $file )
			|| ! $is_absolute
			|| 1 === preg_match( '/[\x00-\x1f\x7f]/', $file )
			|| ( ! $is_unc && str_contains( $normalized, '//' ) )
			|| ( $is_unc && ( 2 > count( $unc_parts ) || in_array( '', $unc_parts, true ) ) )
			|| 1 === preg_match( '#/(?:\.?\.?)(?:/|$)#', $is_unc ? substr( $normalized, 1 ) : $normalized )
		) {
			return 'installed_file_invalid';
		}
		if (
			! is_string( $value['provider_code'] )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value['provider_code'] )
		) {
			return 'provider_code_invalid';
		}
		if ( ! self::opaque( $value['repository_locator'], 255 ) ) {
			return 'repository_locator_invalid';
		}
		if ( ! self::opaque( $value['repository_identity'], 191 ) ) {
			return 'repository_identity_invalid';
		}
		if ( ! in_array( $value['channel'], array( 'stable', 'prerelease' ), true ) ) {
			return 'release_channel_invalid';
		}
		if ( ! in_array( $value['update_policy'], array( 'disabled', 'forced-off', 'manual', 'automatic' ), true ) ) {
			return 'update_policy_invalid';
		}
		if ( ! is_int( $value['maximum_artifact_bytes'] ) || 0 >= $value['maximum_artifact_bytes'] ) {
			return 'maximum_artifact_bytes_invalid';
		}
		if ( ( null !== $value['operation_guard'] && ! is_callable( $value['operation_guard'] ) )
			|| ( null === $value['native_mutation_begin'] ) !== ( null === $value['native_mutation_complete'] )
			|| ( null === $value['operation_guard'] && null !== $value['native_mutation_begin'] )
			|| ( null !== $value['native_mutation_begin'] && ! is_callable( $value['native_mutation_begin'] ) )
			|| ( null !== $value['native_mutation_complete'] && ! is_callable( $value['native_mutation_complete'] ) )
			|| ( null !== $value['descriptor_admission'] && ! is_callable( $value['descriptor_admission'] ) ) ) {
			return 'declaration_invalid';
		}
		return null === $value['credential_resolver'] || is_callable( $value['credential_resolver'] ) ? null : 'credential_resolver_invalid';
	}

	/** @param array<string,mixed> $value */
	public static function release_declaration_code( array $value ): ?string {
		$keys = array( 'provider_code', 'target_type', 'repository_locator', 'repository_identity', 'channel', 'credential_resolver', 'maximum_artifact_bytes', 'operation_guard' );
		if ( array_key_exists( 'rejection_reasons', $value ) ) {
			if ( true !== $value['rejection_reasons'] ) {
				return 'invalid_configuration';
			}
			$keys[] = 'rejection_reasons';
		}
		if ( ! self::exact_keys( $value, $keys ) || ! in_array( $value['target_type'], array( 'plugin', 'theme' ), true ) ) {
			return 'invalid_configuration';
		}
		if ( ! is_string( $value['provider_code'] ) || 1 !== preg_match( '/\\A[a-z][a-z0-9_-]{0,31}\\z/D', $value['provider_code'] ) ) {
			return 'invalid_configuration';
		}
		if ( ! self::opaque( $value['repository_locator'], 255 ) || ! self::opaque( $value['repository_identity'], 191 ) ) {
			return 'invalid_configuration';
		}
		if ( ! in_array( $value['channel'], array( 'stable', 'prerelease' ), true ) || ! is_int( $value['maximum_artifact_bytes'] ) || 0 >= $value['maximum_artifact_bytes'] ) {
			return 'invalid_configuration';
		}
		if ( null !== $value['operation_guard'] && ! is_callable( $value['operation_guard'] ) ) {
			return 'invalid_configuration';
		}
		return null === $value['credential_resolver'] || is_callable( $value['credential_resolver'] ) ? null : 'invalid_configuration';
	}

	public static function opaque( mixed $value, int $limit ): bool {
		return is_string( $value )
			&& '' !== $value
			&& strlen( $value ) <= $limit
			&& 1 === preg_match( '//u', $value )
			&& 1 === preg_match( '/\A[^\p{C}\p{Z}\s]+\z/u', $value );
	}

	/**
	 * @param array<string,mixed> $value
	 * @param list<string> $keys
	 */
	public static function exact_keys( array $value, array $keys ): bool {
		return array_keys( $value ) === $keys;
	}

	public static function is_terminal_code( string $code ): bool {
		return in_array( $code, self::TERMINAL_CODES, true );
	}
}
