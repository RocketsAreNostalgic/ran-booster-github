<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubReleaseNativeTarget;

final class NativeTargetsTest extends TestCase {

	public function test_check_source_matches_only_exact_captured_runtime_identity(): void {
		$target = $this->target( null );
		self::assertTrue( $target->matches_check_source( 'github', '42', 'stable' ) );
		self::assertFalse( $target->matches_check_source( 'gh', '42', 'stable' ) );
		self::assertFalse( $target->matches_check_source( 'github', '042', 'stable' ) );
		self::assertFalse( $target->matches_check_source( 'github', '42', 'prerelease' ) );
	}

	public function test_construction_does_not_resolve_private_credentials(): void {
		$reads  = 0;
		$target = $this->target(
			static function () use ( &$reads ): string {
				++$reads;

				return 'github_pat_current';
			}
		);

		self::assertSame( 0, $reads );
		self::assertFalse( $target->status()->active );
		self::assertFalse( $target->refresh() );
		self::assertSame( 0, $reads );
	}

	public function test_callable_looking_access_token_remains_credential_material(): void {
		$target       = $this->target( 'strlen' );
		$access_token = ( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'access_token' ) )->getValue( $target );

		self::assertInstanceOf( \Closure::class, $access_token );
	}

	public function test_native_status_fails_closed_until_the_neutral_runtime_supplies_one(): void {
		$status = $this->target( null )->status();

		self::assertFalse( $status->active );
		self::assertSame( '', $status->offered_version );
		self::assertSame( '', $status->failure_code );
		self::assertSame( '', $status->candidate_code );
	}

	public function test_registered_neutral_updater_is_active(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new \stdClass()
		);

		$status = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
	}

	/** @param array<string, mixed> $patch */
	#[DataProvider( 'native_status_shapes' )]
	public function test_registered_neutral_updater_projects_its_bounded_status( array $patch, ?string $missing_key, bool $compatible ): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			$this->native_handle( $patch, $missing_key )
		);

		$status = $target->status();

		self::assertSame( $compatible, $status->active );
		if ( ! $compatible ) {
			self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
			self::assertSame( '', $status->offered_version );
			return;
		}
		self::assertSame( '1.2.0', $status->offered_version );
		self::assertSame( 'newer', $status->version_relationship );
		self::assertSame( 1_700_000_000, $status->last_check );
		self::assertNull( $status->next_check );
		self::assertSame( 'release_identity_verified', $status->candidate_code );
		self::assertSame( 'v1.2.0', $status->candidate_release_tag );
		self::assertSame( '1.2.0', $status->candidate_release_version );
		self::assertSame( '1.2.0', $status->candidate_package_header_version );
		self::assertSame( 'provider-release-42', $status->candidate_provider_release_id );
	}

	/** @return array<string, array{array<string, mixed>, ?string, bool}> */
	public static function native_status_shapes(): array {
		$cases       = array(
			'null outcome'                => array( array(), null, true ),
			'empty array outcome'         => array( array( 'last_native_outcome' => array() ), null, true ),
			'opaque array outcome'        => array( array( 'last_native_outcome' => array( 'unconsumed' => new \stdClass() ) ), null, true ),
			'missing last_native_outcome' => array( array(), 'last_native_outcome', false ),
			'unknown extra key'           => array( array( 'unknown' => null ), null, false ),
			'replaced required key'       => array( array( 'unknown' => null ), 'last_check', false ),
		);
		$uninspected = array(
			'candidate_header_version'  => null,
			'candidate_validation_code' => null,
		);
		foreach ( array(
			'missing advisory tag'          => array( 'candidate_tag' => null ),
			'mismatched advisory version'   => array( 'candidate_version' => '1.1.0' ),
			'unverified header on advisory' => array( 'candidate_header_version' => '1.2.0' ),
			'non-newer advisory'            => array( 'relationship' => 'older' ),
		) as $label => $invalid ) {
			$cases[ $label ] = array( array_replace( $uninspected, $invalid ), null, false );
		}
		foreach ( array( false, 1, 'outcome', new \stdClass() ) as $index => $outcome ) {
			$cases[ 'invalid outcome ' . $index ] = array( array( 'last_native_outcome' => $outcome ), null, false );
		}
		foreach ( array( 'candidate_header_version', 'candidate_tag', 'candidate_validation_code', 'candidate_version', 'failure_code', 'installed_version', 'last_check', 'offered_release_identity', 'offered_version', 'relationship' ) as $key ) {
			$cases[ 'missing ' . $key ] = array( array(), $key, false );
			$cases[ 'invalid ' . $key ] = array( array( $key => false ), null, false );
		}
		return $cases;
	}

	public function test_uninspected_native_offer_remains_active_without_claiming_proof(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$handle    = $this->native_handle(
				array(
					'candidate_validation_code' => null,
					'candidate_header_version'  => null,
				)
			);
			$registrar = new class( $handle ) {
				public string $called = '';
				public function __construct( private object $handle ) {}

				public function plugin(): object {
					$this->called = __FUNCTION__;
					return $this->handle;
				}

				public function theme(): object {
					$this->called = __FUNCTION__;
					return $this->handle;
				}
			};
			$target    = new GitHubReleaseNativeTarget( $registrar, $type, 'package/file.php', 'owner/repo', '123', null, 'stable', 'manual' );
			self::assertTrue( $target->register() );
			self::assertSame( $type, $registrar->called );
			$status = $target->status();
			self::assertTrue( $status->active );
			self::assertSame( '1.2.0', $status->offered_version );
			self::assertSame( 'newer', $status->version_relationship );
			self::assertSame( '', $status->candidate_code );
			self::assertSame( '', $status->candidate_release_tag );
			self::assertSame( '', $status->candidate_release_version );
			self::assertSame( '', $status->candidate_package_header_version );
			self::assertSame( '', $status->candidate_provider_release_id );
		}
	}

	public function test_registered_neutral_updater_projects_a_reordered_outer_status(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'native'               => array(
							'candidate_header_version'  => '1.2.0',
							'candidate_tag'             => 'v1.2.0',
							'candidate_validation_code' => 'archive_identity_verified',
							'candidate_version'         => '1.2.0',
							'failure_code'              => null,
							'installed_version'         => '1.0.0',
							'last_check'                => 1_700_000_000,
							'last_native_outcome'       => null,
							'offered_release_identity'  => 'provider-release-42',
							'offered_version'           => '1.2.0',
							'relationship'              => 'newer',
						),
						'code'                 => 'target_active',
						'hooks_registered'     => true,
						'declaration_accepted' => true,
						'state'                => 'active',
					);
				}
			}
		);

		$status = $target->status();

		self::assertTrue( $status->active );
		self::assertSame( '1.2.0', $status->offered_version );
		self::assertSame( 'release_identity_verified', $status->candidate_code );
	}

	public function test_native_offer_requires_its_opaque_identity_and_version_together(): void {
		foreach ( array(
			array( 'provider-release-42', null ),
			array( null, '1.2.0' ),
			array( "provider\x00release", '1.2.0' ),
		) as list( $identity, $version ) ) {
			$target = $this->target( null );
			( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
				$target,
				new class( $identity, $version ) {
					public function __construct( private mixed $identity, private mixed $version ) {
					}

					/** @return array<string, mixed> */
					public function status(): array {
						return array(
							'state'                => 'active',
							'declaration_accepted' => true,
							'hooks_registered'     => true,
							'code'                 => 'target_active',
							'native'               => array(
								'offered_version'          => $this->version,
								'candidate_tag'            => 'v1.2.0',
								'candidate_header_version' => '1.2.0',
								'candidate_validation_code' => 'archive_identity_verified',
								'candidate_version'        => '1.2.0',
								'failure_code'             => null,
								'installed_version'        => '1.0.0',
								'last_check'               => 1_700_000_000,
								'last_native_outcome'      => null,
								'relationship'             => 'newer',
								'offered_release_identity' => $this->identity,
							),
						);
					}
				}
			);

			self::assertFalse( $target->status()->active );
			self::assertSame( 'github_updater_status_unavailable', $target->status()->failure_code );
		}
	}

	public function test_null_native_offer_projects_no_identity(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'state'                => 'active',
						'declaration_accepted' => true,
						'hooks_registered'     => true,
						'code'                 => 'target_active',
						'native'               => array(
							'candidate_header_version'  => null,
							'candidate_tag'             => null,
							'candidate_validation_code' => null,
							'candidate_version'         => null,
							'failure_code'              => null,
							'installed_version'         => '1.0.0',
							'last_check'                => 1_700_000_000,
							'last_native_outcome'       => null,
							'offered_release_identity'  => null,
							'offered_version'           => null,
							'relationship'              => null,
						),
					);
				}
			}
		);

		$status = $target->status();
		self::assertTrue( $status->active );
		self::assertSame( '', $status->offered_version );
		self::assertSame( '', $status->candidate_provider_release_id );
	}

	/** @return iterable<string, array{string, string}> */
	public static function rejected_candidate_validation_codes(): iterable {
		foreach ( array(
			'archive_version_mismatch'                   => 'release_version_mismatch',
			'archive_header_missing'                     => 'package_header_missing',
			'archive_header_duplicate'                   => 'package_header_ambiguous',
			'archive_metadata_identity_mismatch'         => 'package_header_invalid',
			'archive_unreadable'                         => 'package_archive_unreadable',
			'archive_entry_unreadable'                   => 'package_archive_entry_unreadable',
			'archive_header_unreadable'                  => 'package_archive_header_unreadable',
			'archive_encrypted'                          => 'package_archive_encrypted',
			'archive_zip_extension_unavailable'          => 'package_zip_extension_unavailable',
			'archive_size_limit'                         => 'package_archive_too_large',
			'archive_path_unsafe'                        => 'package_archive_path_unsafe',
			'archive_file_identity_mismatch'             => 'package_archive_identity_mismatch',
			'archive_target_policy_invalid'              => 'package_archive_policy_invalid',
			'archive_changed_before_extraction'          => 'package_archive_changed',
			'archive_path_duplicate'                     => 'package_archive_path_duplicate',
			'archive_root_mismatch'                      => 'package_archive_root_invalid',
			'archive_root_not_single'                    => 'package_archive_root_invalid',
			'archive_empty'                              => 'package_archive_root_invalid',
			'archive_entry_limit'                        => 'package_archive_entry_limit',
			'archive_update_uri_mismatch'                => 'package_update_uri_invalid',
			'archive_php_requirement_incompatible'       => 'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible' => 'archive_wordpress_requirement_incompatible',
			'digest_missing'                             => 'digest_missing',
			'download_digest_mismatch'                   => 'download_digest_mismatch',
			'download_size_mismatch'                     => 'download_size_mismatch',
			'candidate_not_newer'                        => 'github_updater_release_incompatible',
			'candidate_admission_rejected'               => 'github_updater_candidate_admission_rejected',
			'candidate_descriptor_mismatch'              => 'github_updater_candidate_descriptor_mismatch',
			'candidate_inspection_failed'                => 'github_updater_candidate_inspection_failed',
			'candidate_invalid'                          => 'github_updater_candidate_invalid',
			'candidate_list_invalid'                     => 'github_updater_candidate_list_invalid',
			'candidate_validation_failed'                => 'github_updater_candidate_validation_failed',
			'release_list_failed'                        => 'github_updater_release_list_failed',
			'future_validation_code'                     => 'github_updater_candidate_unknown',
			'archive_future_reason'                      => 'github_updater_candidate_unknown',
			'ghp_1234567890abcdef1234567890abcdef'       => 'github_updater_candidate_unknown',
		) as $validation_code => $expected_code ) {
			yield $validation_code => array( $validation_code, $expected_code );
		}
	}

	#[DataProvider( 'rejected_candidate_validation_codes' )]
	public function test_candidate_validation_maps_each_known_code_and_uses_distinct_unknown_default( string $validation_code, string $expected_code ): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class( $validation_code ) {
				public function __construct( private string $validation_code ) {
				}

				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'state'                => 'active',
						'declaration_accepted' => true,
						'hooks_registered'     => true,
						'code'                 => 'target_active',
						'native'               => array(
							'candidate_header_version'  => null,
							'candidate_tag'             => 'v1.2.0',
							'candidate_validation_code' => $this->validation_code,
							'candidate_version'         => '1.2.0',
							'failure_code'              => null,
							'installed_version'         => '1.0.0',
							'last_check'                => 1_700_000_000,
							'last_native_outcome'       => null,
							'offered_release_identity'  => null,
							'offered_version'           => null,
							'relationship'              => 'newer',
						),
					);
				}
			}
		);

		$status = $target->status();

		self::assertTrue( $status->active );
		self::assertSame( $expected_code, $status->candidate_code );
		self::assertSame( 'v1.2.0', $status->candidate_release_tag );
		self::assertSame( '1.2.0', $status->candidate_release_version );
	}

	public function test_queued_and_inactive_neutral_states_do_not_claim_native_authority(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'state'                => 'queued',
						'declaration_accepted' => true,
						'hooks_registered'     => false,
						'code'                 => 'awaiting_activation',
						'native'               => null,
					);
				}
			}
		);

		self::assertFalse( $target->status()->active );
		self::assertSame( '', $target->status()->failure_code );

		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'state'                => 'inactive',
						'declaration_accepted' => false,
						'hooks_registered'     => false,
						'code'                 => 'runtime_handoff_invalid',
						'native'               => null,
					);
				}
			}
		);

		$status = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_runtime_handoff_invalid', $status->failure_code );
		self::assertLessThanOrEqual( 64, strlen( $status->failure_code ) );
	}

	public function test_repeated_registration_reflects_declined_and_throwing_public_handles(): void {
		$declined  = new class() {
			public int $calls = 0;

			public function register(): bool {
				++$this->calls;

				return false;
			}
		};
		$registrar = new class( $declined ) {
			public int $calls = 0;

			public function __construct( private object $handle ) {
			}

			public function plugin( mixed ...$arguments ): object {
				unset( $arguments );
				++$this->calls;

				return $this->handle;
			}
		};
		$target    = $this->target( null, $registrar );

		self::assertFalse( $target->register() );
		self::assertFalse( $target->register() );
		self::assertSame( 1, $registrar->calls );
		self::assertSame( 2, $declined->calls );
		self::assertSame( 'github_updater_register_declined', $target->status()->failure_code );

		$throwing = new class() {
			public function register(): bool {
				throw new \RuntimeException( 'declaration failed Authorization: Bearer ghp_secret123' );
			}
		};
		$target   = $this->target(
			null,
			new class( $throwing ) {
				public function __construct( private object $handle ) {
				}

				public function plugin( mixed ...$arguments ): object {
					unset( $arguments );

					return $this->handle;
				}
			}
		);

		self::assertFalse( $target->register() );
		self::assertSame( 'github_updater_register_failed', $target->status()->failure_code );
	}

	public function test_registered_neutral_updater_fails_closed_on_malformed_status(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, int|string|null> */
				public function status(): array {
					return array();
				}
			}
		);

		$status = $target->status();

		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
		self::assertSame( '', $status->offered_version );
		self::assertSame( '', $status->candidate_code );

		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, int|string|null> */
				public function status(): array {
					throw new \RuntimeException( 'status unavailable' );
				}
			}
		);

		$throwing_status = $target->status();

		self::assertFalse( $throwing_status->active );
		self::assertSame( 'github_updater_status_unavailable', $throwing_status->failure_code );
	}

	public function test_registration_rejects_missing_registrar_and_updater_methods(): void {
		$missing_registrar = $this->target( null );
		self::assertFalse( $missing_registrar->register() );
		self::assertSame( 'github_updater_registrar_incompatible', $missing_registrar->status()->failure_code );
		$registrar = new class() {
			public function plugin( mixed ...$arguments ): object {
				TestCase::assertCount( 7, $arguments );
				return new \stdClass();
			}
		};
		$target    = $this->target( null, $registrar );
		self::assertFalse( $target->register() );
		self::assertFalse( $target->register() );
		self::assertSame( 'github_updater_registrar_incompatible', $target->status()->failure_code );
	}

	/** @return iterable<string, array{string, string, bool}> */
	public static function register_failure_cases(): iterable {
		yield 'registrar returns null' => array( 'null_updater', 'github_updater_registrar_incompatible', false );
		yield 'registrar throws logic exception' => array( 'registrar_logic', 'github_updater_register_incompatible', false );
		yield 'registrar throws runtime exception' => array( 'registrar_runtime', 'github_updater_register_failed', false );
		yield 'updater register throws logic exception' => array( 'updater_logic', 'github_updater_register_incompatible', true );
		yield 'updater register throws runtime exception' => array( 'updater_runtime', 'github_updater_register_failed', true );
		yield 'declined with broker terminal code' => array( 'declined_inactive', 'github_updater_installed_header_missing', false );
		yield 'declined with unregistered status falls back' => array( 'declined_new', 'github_updater_register_declined', true );
	}

	#[DataProvider( 'register_failure_cases' )]
	public function test_register_failures_record_closed_status_codes_without_secrets( string $mode, string $expected_code, bool $can_recover ): void {
		$state     = (object) array(
			'refresh_calls' => 0,
			'succeed'       => false,
		);
		$active    = $this->native_status();
		$registrar = new class( $mode, $state, $active ) {
			/** @param array<string, mixed> $active */
			public function __construct( private string $mode, private \stdClass $state, private array $active ) {}

			public function plugin( mixed ...$arguments ): mixed {
				unset( $arguments );
				return match ( $this->mode ) {
					'null_updater' => null,
					'registrar_logic' => throw new \LogicException( 'bad args ghp_secret1234567890' ),
					'registrar_runtime' => throw new \RuntimeException( 'boom github_pat_secret123' ),
					default => new class( $this->mode, $this->state, $this->active ) {
						/** @param array<string, mixed> $active */
						public function __construct( private string $mode, private \stdClass $state, private array $active ) {}

						public function register(): bool {
							if ( true === ( $this->state->succeed ?? false ) ) {
								return true;
							}
							return match ( $this->mode ) {
								'updater_logic' => throw new \LogicException( 'invalid ghp_secret1234567890' ),
								'updater_runtime' => throw new \RuntimeException( 'transient ghp_secret1234567890' ),
								default => false,
							};
						}

						public function refresh(): bool {
							$this->state->refresh_calls = ( is_int( $this->state->refresh_calls ?? null ) ? $this->state->refresh_calls : 0 ) + 1;
							return true;
						}

						/** @return array<string, mixed> */
						public function status(): array {
							if ( true === ( $this->state->succeed ?? false ) ) {
								return $this->active;
							}
							return array(
								'state'                => 'declined_inactive' === $this->mode ? 'inactive' : 'new',
								'declaration_accepted' => false,
								'hooks_registered'     => false,
								'code'                 => 'declined_inactive' === $this->mode ? 'installed_header_missing' : 'target_unregistered',
								'native'               => null,
							);
						}
					},
				};
			}
		};
		$target    = $this->target( null, $registrar );
		self::assertFalse( $target->register() );
		self::assertFalse( $target->refresh() );
		self::assertSame( 0, $state->refresh_calls );
		$status = $target->status();
		self::assertFalse( $status->active );
		self::assertSame( $expected_code, $status->failure_code );
		if ( $can_recover ) {
			$state->succeed = true;
			self::assertTrue( $target->register() );
			self::assertTrue( $target->status()->active );
			self::assertSame( '', $target->status()->failure_code );
			self::assertTrue( $target->refresh() );
			self::assertSame( 1, $state->refresh_calls );
		}
	}

	/** @return iterable<string, array{?string, bool, string}> */
	public static function refresh_failure_cases(): iterable {
		yield 'unregistered target' => array( null, false, 'github_updater_not_registered' );
		yield 'missing refresh method' => array( 'missing', true, 'github_updater_refresh_unavailable' );
		yield 'declined refresh' => array( 'declined', true, 'github_updater_refresh_declined' );
		yield 'logic exception on refresh' => array( 'logic', true, 'github_updater_refresh_incompatible' );
		yield 'runtime exception on refresh' => array( 'runtime', true, 'github_updater_refresh_failed' );
	}

	#[DataProvider( 'refresh_failure_cases' )]
	public function test_refresh_failures_surface_closed_codes_and_clear_on_recovery( ?string $mode, bool $expected_active, string $expected_code ): void {
		$target = $this->target( null );
		if ( 'missing' === $mode ) {
			( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $this->native_handle( array() ) );
		} elseif ( null !== $mode ) {
			$handle = new class( $this->native_status(), $mode ) {
				public bool $succeed = false;

				/** @param array<string, mixed> $status */
				public function __construct( private array $status, private string $mode ) {}

				/** @return array<string, mixed> */
				public function status(): array {
					return $this->status;
				}

				public function refresh(): bool {
					if ( $this->succeed ) {
						return true;
					}
					if ( 'logic' === $this->mode ) {
						throw new \LogicException( 'bad state ghp_secret1234567890' );
					}
					if ( 'runtime' === $this->mode ) {
						throw new \RuntimeException( 'boom Authorization: Bearer secret' );
					}
					return false;
				}
			};
			( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $handle );
		}

		self::assertFalse( $target->refresh() );
		$status = $target->status();
		self::assertSame( $expected_active, $status->active );
		self::assertSame( $expected_code, $status->failure_code );

		if ( isset( $handle ) ) {
			$handle->succeed = true;
			self::assertTrue( $target->refresh() );
			self::assertSame( '', $target->status()->failure_code );
		}
	}

	/** @return iterable<string, array{?int, ?int, string, string}> */
	public static function refresh_broker_check_recovery_cases(): iterable {
		yield 'unchanged last_check keeps declined failure' => array( 1_700_000_000, 1_700_000_000, 'declined', 'github_updater_refresh_declined' );
		yield 'regressed last_check keeps runtime failure' => array( 1_700_000_000, 1_699_999_999, 'runtime', 'github_updater_refresh_failed' );
		yield 'advanced last_check clears declined failure' => array( 1_700_000_000, 1_700_000_060, 'declined', '' );
		yield 'still null last_check keeps runtime failure' => array( null, null, 'runtime', 'github_updater_refresh_failed' );
		yield 'newly set last_check clears runtime failure' => array( null, 1_700_000_060, 'runtime', '' );
	}

	#[DataProvider( 'refresh_broker_check_recovery_cases' )]
	public function test_refresh_failure_clears_only_after_newer_healthy_broker_check( ?int $before_check, ?int $after_check, string $mode, string $expected_code ): void {
		$handle = new class( $this->native_status( array( 'last_check' => $before_check ) ), $mode ) {
			/** @param array<string, mixed> $status */
			public function __construct( public array $status, private string $mode ) {}

			/** @return array<string, mixed> */
			public function status(): array {
				return $this->status;
			}

			public function refresh(): bool {
				return 'runtime' === $this->mode ? throw new \RuntimeException( 'boom' ) : false;
			}
		};
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $handle );

		self::assertFalse( $target->refresh() );
		$handle->status = $this->native_status( array( 'last_check' => $after_check ) );
		$status         = $target->status();
		self::assertTrue( $status->active );
		self::assertSame( $expected_code, $status->failure_code );
	}

	/** @return iterable<string, array{mixed, bool, ?int, string}> */
	public static function status_next_check_and_screening_cases(): iterable {
		yield 'positive next_check forwarded' => array( array( 'next_check' => 1_700_043_200 ), true, 1_700_043_200, '' );
		yield 'null next_check accepted' => array( array( 'next_check' => null ), true, null, '' );
		yield 'zero next_check fails closed' => array( array( 'next_check' => 0 ), false, null, 'github_updater_status_unavailable' );
		yield 'negative next_check fails closed' => array( array( 'next_check' => -5 ), false, null, 'github_updater_status_unavailable' );
		yield 'float next_check fails closed' => array( array( 'next_check' => 1_700_043_200.5 ), false, null, 'github_updater_status_unavailable' );
		yield 'string next_check fails closed' => array( array( 'next_check' => 'soon' ), false, null, 'github_updater_status_unavailable' );
		yield 'secret active failure code dropped' => array( array( 'failure_code' => 'github_pat_secret1234567890abcdef' ), true, null, 'github_updater_failure_unknown' );
	}

	/** @param array<string, mixed> $patch */
	#[DataProvider( 'status_next_check_and_screening_cases' )]
	public function test_status_forwards_valid_next_check_and_drops_unsafe_failure_codes( array $patch, bool $expected_active, ?int $expected_next_check, string $expected_failure ): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $this->native_handle( $patch ) );

		$status = $target->status();
		self::assertSame( $expected_active, $status->active );
		self::assertSame( $expected_next_check, $status->next_check );
		self::assertSame( $expected_failure, $status->failure_code );
	}

	public function test_status_distinguishes_logic_exception_and_drops_secret_inactive_code(): void {
		$target = $this->target( null );
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					throw new \LogicException( 'contract drift ghp_secret1234567890' );
				}
			}
		);
		$logic_status = $target->status();
		self::assertFalse( $logic_status->active );
		self::assertSame( 'github_updater_status_incompatible', $logic_status->failure_code );

		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue(
			$target,
			new class() {
				/** @return array<string, mixed> */
				public function status(): array {
					return array(
						'state'                => 'inactive',
						'declaration_accepted' => false,
						'hooks_registered'     => false,
						'code'                 => 'ghp_1234567890abcdef1234567890',
						'native'               => null,
					);
				}
			}
		);
		$screened = $target->status();
		self::assertFalse( $screened->active );
		self::assertSame( 'github_updater_status_unavailable', $screened->failure_code );
	}

	/**
	 * @param array<string, mixed> $patch
	 * @return array<string, mixed>
	 */
	private function native_status( array $patch = array(), ?string $missing_key = null ): array {
		$outer           = array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => array(
				'candidate_header_version'  => '1.2.0',
				'candidate_tag'             => 'v1.2.0',
				'candidate_validation_code' => 'archive_identity_verified',
				'candidate_version'         => '1.2.0',
				'failure_code'              => null,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'last_native_outcome'       => null,
				'offered_release_identity'  => 'provider-release-42',
				'offered_version'           => '1.2.0',
				'relationship'              => 'newer',
			),
		);
		$outer['native'] = array_replace( $outer['native'], $patch );
		if ( null !== $missing_key ) {
			unset( $outer['native'][ $missing_key ] );
		}
		return $outer;
	}

	/** @param array<string, mixed> $patch */
	private function native_handle( array $patch, ?string $missing_key = null ): object {
		return new class( $this->native_status( $patch, $missing_key ) ) {
			/** @param array<string, mixed> $status */
			public function __construct( private array $status ) {
			}

			public function register(): bool {
				return true;
			}

			/** @return array<string, mixed> */
			public function status(): array {
				return $this->status;
			}
		};
	}

	private function target( string|callable|null $access_token, ?object $registrar = null ): GitHubReleaseNativeTarget {
		return new GitHubReleaseNativeTarget(
			$registrar ?? new \stdClass(),
			'plugin',
			'/wordpress/wp-content/plugins/example/example.php',
			'owner/example',
			'42',
			$access_token,
			'stable',
			'manual'
		);
	}
}
