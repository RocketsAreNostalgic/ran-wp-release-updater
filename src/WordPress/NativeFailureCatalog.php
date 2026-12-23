<?php

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\WordPress;

use RAN\WPReleaseUpdater\V1\Contract\ReleaseRejection;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\Runtime\RequestProtocolValidator;

/**
 * Stateless catalog of native updater check facts, fault projections, candidate rejections, and failure metadata.
 *
 * @internal
 * @phpstan-import-type RejectedCandidate from NativePackageUpdater
 * @phpstan-import-type CheckFault from NativePackageUpdater
 */
final class NativeFailureCatalog {

	/**
	 * Builds the normalized check-report / check-observation fact snapshot from updater status and newest rejection.
	 *
	 * @param array<string,int|string|null> $status
	 * @param RejectedCandidate|null        $newest_rejection
	 * @return array{status:string,reason:string,relationship:string|null,installed_version:string|null,candidate_version:string|null,offered_version:string|null,candidate_validation_code:string|null}
	 */
	public static function check_facts( array $status, string $reason, ?array $newest_rejection = null ): array {
		$payload = array(
			'status' => 'failed',
			'reason' => $reason,
		);
		if ( in_array( $reason, array( 'update_available', 'newer_release_observed', 'no_candidates', 'no_newer_candidate' ), true ) ) {
			$payload['status'] = 'succeeded';
		} elseif ( in_array( $reason, array( 'candidate_rejected', 'candidate_not_eligible' ), true ) ) {
			$payload['status'] = 'rejected';
		} elseif ( in_array( $reason, array( 'policy_disabled', 'policy_forced_off', 'discovery_not_admitted', 'not_modified' ), true ) ) {
			$payload['status'] = 'skipped';
		}
		foreach ( array( 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code' ) as $key ) {
			$value           = $status[ $key ] ?? null;
			$payload[ $key ] = is_string( $value ) && strlen( $value ) <= 64 ? $value : null;
		}
		if ( 'rejected' === $payload['status'] && null !== $newest_rejection ) {
			$payload['candidate_version']         = strlen( $newest_rejection['version'] ) <= 64 ? $newest_rejection['version'] : null;
			$payload['candidate_validation_code'] = strlen( $newest_rejection['validation_code'] ) <= 64 ? $newest_rejection['validation_code'] : null;
		}
		foreach ( array( 'installed_version', 'candidate_version', 'offered_version' ) as $key ) {
			if ( is_string( $payload[ $key ] ) && null === ReleaseVersion::normalize_header( $payload[ $key ] ) ) {
				$payload[ $key ] = null;
			}
		}
		if ( is_string( $payload['candidate_validation_code'] ) && ! RequestProtocolValidator::is_candidate_validation_code( $payload['candidate_validation_code'] ) ) {
			$payload['candidate_validation_code'] = null;
		}
		return $payload;
	}

	/** Determines whether a ReleaseFailure rejects only the current candidate rather than aborting discovery. */
	public static function can_reject_candidate( ReleaseFailure $failure ): bool {
		return in_array( $failure->release_code, array( 'release_unavailable', 'package_incompatible' ), true )
			&& in_array( $failure->cleanup_status, array( 'not_applicable', 'complete' ), true );
	}

	/**
	 * Tracks the newest rejected candidate by version with its coherent validation code and closed reasons.
	 *
	 * @param RejectedCandidate|null $newest_rejection
	 * @param-out RejectedCandidate  $newest_rejection
	 */
	public static function record_candidate_rejection(
		?array &$newest_rejection,
		string $version,
		string $validation_code,
		?ReleaseFailure $failure = null
	): void {
		if ( null !== $newest_rejection && 1 !== ReleaseVersion::compare( $version, $newest_rejection['version'] ) ) {
			return;
		}
		$reasons = array();
		if ( null !== $failure && array() !== $failure->rejections ) {
			foreach ( ReleaseRejection::normalize_list( $failure->rejections ) as $rejection ) {
				$code = $rejection['reason'];
				if ( ! in_array( $code, $reasons, true ) ) {
					$reasons[] = $code;
					if ( ReleaseRejection::MAX_REJECTIONS === count( $reasons ) ) {
						break;
					}
				}
			}
		}
		$newest_rejection = array(
			'version'         => $version,
			'validation_code' => $validation_code,
			'reasons'         => $reasons,
		);
	}

	/** @return CheckFault */
	public static function check_fault( string $code, ?int $retry_after = null ): array {
		return array( 'code' => $code ) + ReleaseFailure::normalize_fault( array(), $code, $retry_after );
	}

	/** @return CheckFault */
	public static function check_fault_from_throwable( \Throwable $failure ): array {
		if ( ! $failure instanceof ReleaseFailure ) {
			return self::check_fault( 'operation_failed' );
		}
		$code = ReleaseFailure::valid_code( $failure->release_code ) ? $failure->release_code : 'operation_failed';
		return array( 'code' => $code ) + ( $failure->fault ?? ReleaseFailure::normalize_fault( array(), $code, $failure->retry_after ) );
	}

	/** Maps detailed failure codes to protocol-11 fallback diagnostic codes when an older broker elected this runtime. */
	public static function diagnostic_fallback( string $code ): string {
		return match ( $code ) {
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
			'archive_zip_extension_unavailable' => 'acquisition_identity_invalid',
			'download_digest_mismatch', 'download_size_mismatch' => 'acquisition_failed',
			'confirmation_changed',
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
			'installed_update_uri_mismatch' => 'runtime_package_identity_invalid',
			default => $code,
		};
	}

	/** Maps a native updater failure code to its default operational stage. */
	public static function default_failure_stage( string $code ): string {
		return match ( $code ) {
			'policy_blocked',
			'runtime_liveness_lost',
			'unverified_pre_download',
			'unverified_pre_download_result',
			'binding_fence_lost',
			'target_is_working_copy',
			'confirmation_changed',
			'runtime_package_identity_invalid',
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
			'installed_update_uri_mismatch' => 'admission',
			'acquisition_failed',
			'release_changed',
			'download_digest_mismatch',
			'download_size_mismatch' => 'acquire',
			'acquisition_identity_invalid',
			'archive_changed_before_extraction',
			'unverified_pre_unzip_result',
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
			'archive_zip_extension_unavailable' => 'verify',
			default => 'install',
		};
	}

	/** Returns a fixed per-code English fallback message; never embeds raw exception or archive text. */
	public static function failure_message( string $code ): string {
		return match ( $code ) {
			'policy_blocked' => 'Updates are disabled for this package.',
			'runtime_liveness_lost' => 'The release updater runtime is no longer active for this request.',
			'unverified_pre_download' => 'The update package could not be admitted before download.',
			'unverified_pre_download_result' => 'Another update handler returned an unverified pre-download result.',
			'unverified_pre_unzip_result' => 'Another update handler returned an unverified pre-unzip result.',
			'binding_fence_lost' => 'The update lock could not be established or retained.',
			'target_is_working_copy' => 'Version-control working copies cannot be overwritten by release updates.',
			'release_changed' => 'The remote release changed after it was offered.',
			'acquisition_failed' => 'The release package could not be acquired or prepared in temporary storage.',
			'acquisition_identity_invalid' => 'The acquired release archive failed package identity verification.',
			'download_digest_mismatch' => 'The release archive did not match its expected SHA-256 digest.',
			'download_size_mismatch' => 'The release archive did not match its expected byte size.',
			'archive_changed_before_extraction' => 'The verified release archive changed before extraction.',
			'staged_package_identity_invalid' => 'The extracted package did not match the expected package identity or headers.',
			'unverified_pre_install' => 'The update package did not satisfy pre-install verification checks.',
			'unverified_install_result' => 'WordPress did not return a verified installation result.',
			'runtime_package_identity_invalid' => 'The installed package identity or headers could not be verified.',
			'confirmation_changed' => 'The installed package or confirmed release changed before installation.',
			'archive_encrypted' => 'Encrypted release archives are not supported.',
			'archive_entry_limit' => 'The release archive exceeds the maximum allowed entry count.',
			'archive_entry_unreadable' => 'An entry inside the release archive could not be read.',
			'archive_file_identity_mismatch' => 'The local archive file identity changed during verification.',
			'archive_header_duplicate' => 'The release archive contains duplicate package header files.',
			'archive_header_missing' => 'The release archive does not contain the expected package header file.',
			'archive_header_unreadable' => 'The package header file inside the release archive could not be read.',
			'archive_metadata_identity_mismatch' => 'The release archive package metadata does not match the installed package.',
			'archive_path_duplicate' => 'The release archive contains duplicate entry paths.',
			'archive_path_unsafe' => 'The release archive contains an unsafe entry path or entry type.',
			'archive_php_requirement_incompatible' => 'The release requires a newer PHP version than this site runs.',
			'archive_root_mismatch' => 'The release archive root directory does not match the installed package.',
			'archive_size_limit' => 'The release archive exceeds the expanded size or compression ratio limit.',
			'archive_target_policy_invalid' => 'The release archive does not satisfy the target package policy.',
			'archive_unreadable' => 'The release archive could not be opened as a valid ZIP file.',
			'archive_update_uri_mismatch' => 'The release archive Update URI does not match the configured repository.',
			'archive_version_mismatch' => 'The release archive header version does not match the selected release.',
			'archive_wordpress_requirement_incompatible' => 'The release requires a newer WordPress version than this site runs.',
			'archive_zip_extension_unavailable' => 'The PHP ZipArchive extension is required to verify release archives.',
			'installed_file_changed' => 'The installed package header file changed during verification.',
			'installed_file_missing' => 'The installed package header file could not be found.',
			'installed_file_not_regular' => 'The installed package header path is not a regular file.',
			'installed_file_outside_root' => 'The installed package header path is outside the allowed directory.',
			'installed_file_symlink' => 'The installed package header file must not be a symbolic link.',
			'installed_file_unreadable' => 'The installed package header file could not be read.',
			'installed_header_ambiguous' => 'The installed package contains duplicate header declarations.',
			'installed_header_invalid' => 'The installed package contains invalid header values.',
			'installed_header_missing' => 'The installed package is missing required header fields.',
			'installed_requirement_incompatible' => 'The installed package requirements are incompatible with this runtime.',
			'installed_update_uri_mismatch' => 'The installed package Update URI does not match the configured repository.',
			default => 'The update operation was not admitted.',
		};
	}
}
