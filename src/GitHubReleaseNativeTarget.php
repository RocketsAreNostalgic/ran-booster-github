<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use LogicException;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\UpdaterSupport\V1\FailureText;

/**
 * Maps a managed GitHub package onto the selected provider-neutral runtime.
 *
 * Registration, refresh, and status failures are retained as closed, screened
 * `github_updater_*` codes readable via `status()` without carrying raw exception text.
 */
final class GitHubReleaseNativeTarget implements RepositoryReleaseNativeTarget {

	private const TERMINAL_REGISTER_FAILURES = array(
		'github_updater_registrar_incompatible',
		'github_updater_register_incompatible',
		'github_updater_register_failed',
	);

	private ?object $updater = null;

	private ?string $last_failure_code = null;

	private ?int $failure_last_check = null;

	/** @var (Closure(): string)|null */
	private ?Closure $access_token;

	/** @var (Closure(): int)|null */
	private ?Closure $maximum_artifact_bytes;

	/** @param string|callable|null $access_token */
	public function __construct(
		private object $registrar,
		private string $package_type,
		private string $metadata_file,
		private string $repository,
		private string $provider_repository_id,
		#[\SensitiveParameter] string|callable|null $access_token,
		private string $channel,
		private string $deployment_policy,
		?callable $maximum_artifact_bytes = null
	) {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true )
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )
			|| ! in_array( $deployment_policy, array( 'disabled', 'forced-off', 'manual', 'automatic' ), true ) ) {
			throw new LogicException( 'The GitHub release native target is incompatible.' );
		}
		$this->access_token           = is_string( $access_token )
			? static fn (): string => $access_token
			: ( null === $access_token ? null : Closure::fromCallable( $access_token ) );
		$this->maximum_artifact_bytes = null === $maximum_artifact_bytes ? null : Closure::fromCallable( $maximum_artifact_bytes );
	}

	public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
		return 'github' === $runtime_provider && $this->provider_repository_id === $repository_identity && $this->channel === $channel;
	}

	public function register(): bool {
		$this->last_failure_code  = null;
		$this->failure_last_check = null;

		try {
			if ( null === $this->updater ) {
				$method  = 'plugin' === $this->package_type ? 'plugin' : 'theme';
				$factory = array( $this->registrar, $method );
				if ( ! is_callable( $factory ) ) {
					$this->last_failure_code = 'github_updater_registrar_incompatible';
					return false;
				}
				$arguments = array(
					'github',
					$this->metadata_file,
					$this->repository,
					$this->provider_repository_id,
					$this->channel,
					$this->deployment_policy,
					$this->access_token,
				);
				if ( null !== $this->maximum_artifact_bytes ) {
					$arguments[] = ( $this->maximum_artifact_bytes )();
				}
				$updater = $factory( ...$arguments );
				if ( ! is_object( $updater ) || ! is_callable( array( $updater, 'register' ) ) ) {
					$this->last_failure_code = 'github_updater_registrar_incompatible';
					return false;
				}
				$this->updater = $updater;
			} elseif ( ! is_callable( array( $this->updater, 'register' ) ) ) {
				$this->last_failure_code = 'github_updater_registrar_incompatible';
				return false;
			}
			if ( true !== $this->updater->register() ) {
				$this->last_failure_code = 'github_updater_register_declined';
				return false;
			}

			return true;
		} catch ( LogicException ) {
			$this->last_failure_code = 'github_updater_register_incompatible';
			return false;
		} catch ( \Throwable ) {
			$this->last_failure_code = 'github_updater_register_failed';
			return false;
		}
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		if ( null !== $this->last_failure_code && in_array( $this->last_failure_code, self::TERMINAL_REGISTER_FAILURES, true ) ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: $this->last_failure_code );
		}
		if ( null === $this->updater ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: $this->last_failure_code ?? '' );
		}
		if ( ! is_callable( array( $this->updater, 'status' ) ) ) {
			return new RepositoryReleaseNativeTargetStatus(
				false,
				failure_code: $this->last_failure_code ?? 'github_updater_status_unavailable'
			);
		}

		try {
			$extracted = self::extract_next_check( $this->updater->status() );
			if ( ! $extracted['valid'] ) {
				return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
			}
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
				$extracted['outer'],
				$this->candidate_code( ... )
			);
		} catch ( LogicException ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_incompatible' );
		} catch ( \Throwable ) {
			return new RepositoryReleaseNativeTargetStatus(
				false,
				failure_code: $this->last_failure_code ?? 'github_updater_status_unavailable'
			);
		}

		$screened_broker_failure = self::screen_failure_code(
			$status->failure_code,
			$status->active ? 'github_updater_failure_unknown' : 'github_updater_status_unavailable'
		);
		if ( null !== $this->last_failure_code
			&& str_starts_with( $this->last_failure_code, 'github_updater_refresh_' )
			&& $status->active
			&& '' === $screened_broker_failure
			&& null !== $status->last_check
			&& ( null === $this->failure_last_check || $status->last_check > $this->failure_last_check ) ) {
			$this->last_failure_code  = null;
			$this->failure_last_check = null;
		}
		$failure_code = '' !== $screened_broker_failure
			? $screened_broker_failure
			: ( $this->last_failure_code ?? '' );
		$active       = $status->active && 'github_updater_register_declined' !== $this->last_failure_code;
		if ( ! $active ) {
			return $status->active || $failure_code !== $status->failure_code
				? new RepositoryReleaseNativeTargetStatus( false, failure_code: $failure_code )
				: $status;
		}
		$next_check = $extracted['next_check'];
		if ( $failure_code === $status->failure_code && $next_check === $status->next_check ) {
			return $status;
		}

		return new RepositoryReleaseNativeTargetStatus(
			true,
			$status->offered_version,
			$status->version_relationship,
			$status->last_check,
			$next_check,
			$failure_code,
			$status->candidate_code,
			$status->candidate_release_tag,
			$status->candidate_release_version,
			$status->candidate_package_header_version,
			$status->candidate_provider_release_id
		);
	}

	public function refresh(): bool {
		if ( $this->has_register_failure() ) {
			return false;
		}
		if ( null === $this->updater ) {
			$this->last_failure_code  = 'github_updater_not_registered';
			$this->failure_last_check = null;
			return false;
		}
		if ( ! is_callable( array( $this->updater, 'refresh' ) ) ) {
			return $this->record_refresh_failure( 'github_updater_refresh_unavailable' );
		}

		try {
			if ( true !== $this->updater->refresh() ) {
				return $this->record_refresh_failure( 'github_updater_refresh_declined' );
			}
			$this->last_failure_code  = null;
			$this->failure_last_check = null;

			return true;
		} catch ( LogicException ) {
			return $this->record_refresh_failure( 'github_updater_refresh_incompatible' );
		} catch ( \Throwable ) {
			return $this->record_refresh_failure( 'github_updater_refresh_failed' );
		}
	}

	private function has_register_failure(): bool {
		return 'github_updater_register_declined' === $this->last_failure_code
			|| ( null !== $this->last_failure_code && in_array( $this->last_failure_code, self::TERMINAL_REGISTER_FAILURES, true ) );
	}

	private function record_refresh_failure( string $code ): bool {
		$this->last_failure_code  = $code;
		$this->failure_last_check = $this->current_broker_last_check();
		return false;
	}

	private function current_broker_last_check(): ?int {
		if ( null === $this->updater || ! is_callable( array( $this->updater, 'status' ) ) ) {
			return null;
		}
		try {
			$outer = $this->updater->status();
		} catch ( \Throwable ) {
			return null;
		}
		if ( ! is_array( $outer ) || 'active' !== ( $outer['state'] ?? null ) || ! is_array( $outer['native'] ?? null ) ) {
			return null;
		}
		$last_check = $outer['native']['last_check'] ?? null;

		return is_int( $last_check ) && 0 < $last_check ? $last_check : null;
	}

	/**
	 * Validates and extracts an optional positive Unix `next_check` timestamp before Core's 11-key broker check.
	 *
	 * @return array{valid: bool, outer: mixed, next_check: ?int}
	 */
	private static function extract_next_check( mixed $outer ): array {
		if ( ! is_array( $outer ) || ! is_array( $outer['native'] ?? null ) || ! array_key_exists( 'next_check', $outer['native'] ) ) {
			return array(
				'valid'      => true,
				'outer'      => $outer,
				'next_check' => null,
			);
		}
		$value = $outer['native']['next_check'];
		if ( null !== $value && ( ! is_int( $value ) || 0 >= $value ) ) {
			return array(
				'valid'      => false,
				'outer'      => $outer,
				'next_check' => null,
			);
		}
		unset( $outer['native']['next_check'] );

		return array(
			'valid'      => true,
			'outer'      => $outer,
			'next_check' => $value,
		);
	}

	/** Drops any broker failure code that fails shared identifier screening rather than redacting it. */
	private static function screen_failure_code( string $code, string $fallback ): string {
		if ( '' === $code ) {
			return '';
		}

		return FailureText::identifier( $code ) === $code ? $code : $fallback;
	}

	private function candidate_code( string $value ): string {
		return match ( $value ) {
			'archive_identity_verified' => 'release_identity_verified',
			'archive_version_mismatch' => 'release_version_mismatch',
			'archive_header_missing' => 'package_header_missing',
			'archive_header_duplicate' => 'package_header_ambiguous',
			'archive_metadata_identity_mismatch' => 'package_header_invalid',
			'archive_unreadable' => 'package_archive_unreadable',
			'archive_entry_unreadable' => 'package_archive_entry_unreadable',
			'archive_header_unreadable' => 'package_archive_header_unreadable',
			'archive_encrypted' => 'package_archive_encrypted',
			'archive_zip_extension_unavailable' => 'package_zip_extension_unavailable',
			'archive_size_limit' => 'package_archive_too_large',
			'archive_path_unsafe' => 'package_archive_path_unsafe',
			'archive_file_identity_mismatch' => 'package_archive_identity_mismatch',
			'archive_target_policy_invalid' => 'package_archive_policy_invalid',
			'archive_changed_before_extraction' => 'package_archive_changed',
			'archive_path_duplicate' => 'package_archive_path_duplicate',
			'archive_root_mismatch', 'archive_root_not_single', 'archive_empty' => 'package_archive_root_invalid',
			'archive_entry_limit' => 'package_archive_entry_limit',
			'archive_update_uri_mismatch' => 'package_update_uri_invalid',
			'archive_php_requirement_incompatible' => 'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible' => 'archive_wordpress_requirement_incompatible',
			'digest_missing' => 'digest_missing',
			'download_digest_mismatch' => 'download_digest_mismatch',
			'download_size_mismatch' => 'download_size_mismatch',
			'candidate_not_newer' => 'github_updater_release_incompatible',
			'candidate_admission_rejected' => 'github_updater_candidate_admission_rejected',
			'candidate_descriptor_mismatch' => 'github_updater_candidate_descriptor_mismatch',
			'candidate_inspection_failed' => 'github_updater_candidate_inspection_failed',
			'candidate_invalid' => 'github_updater_candidate_invalid',
			'candidate_list_invalid' => 'github_updater_candidate_list_invalid',
			'candidate_validation_failed' => 'github_updater_candidate_validation_failed',
			'release_list_failed' => 'github_updater_release_list_failed',
			default => 'github_updater_candidate_unknown',
		};
	}
}
