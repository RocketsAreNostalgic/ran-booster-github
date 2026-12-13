<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once dirname( __DIR__, 2 ) . '/Support/NeutralReleaseUpdaterFixtures.php';

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\Deployment\PreparedArtifact;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RuntimeException;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\NeutralReleaseUpdaterFixtures;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ReleaseAcquisitionTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function setUp(): void {
		NeutralReleaseUpdaterFixtures::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function tearDown(): void {
		NeutralReleaseUpdaterFixtures::cleanup();
	}

	public function test_provider_custody_transfers_only_through_bounded_core_copy(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $provider, $repository );
		NeutralReleaseUpdaterFixtures::queue( array_merge( NeutralReleaseUpdaterFixtures::proof(), NeutralReleaseUpdaterFixtures::proof() ) );

		$artifact = $provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
		self::assertSame( 'example/example.php', $artifact->identifier( 'plugin' ) );
		$provider_paths = $GLOBALS['ran_booster_release_temp_paths'];
		self::assertNotEmpty( $provider_paths );
		self::assertFileExists( $provider_paths[ count( $provider_paths ) - 1 ] );

		$prepared = ReleaseArtifactCustodian::claim( $artifact->handoff_to_core() );
		self::assertInstanceOf( PreparedArtifact::class, $prepared );
		self::assertSame( str_repeat( 'a', 40 ), $prepared->get_resolved_ref() );
		self::assertNotContains( $prepared->get_path(), $provider_paths );
		foreach ( $provider_paths as $path ) {
			self::assertFileDoesNotExist( $path );
		}
		self::assertSame( 0600, fileperms( $prepared->get_path() ) & 0777 );
		self::assertSame( 0700, fileperms( dirname( $prepared->get_path() ) ) & 0777 );
		$prepared->assert_unchanged();
		$directory = dirname( $prepared->get_path() );
		$prepared->cleanup();
		self::assertDirectoryDoesNotExist( $directory );
	}

	public function test_private_acquisition_resolves_credential_for_each_fresh_request_chain(): void {
		$public      = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $public, $repository );
		$credentials = new RepositoryResolverSecretsStub( array( 'private-release' => 'secret-token' ) );
		$private     = $this->provider( $credentials );
		NeutralReleaseUpdaterFixtures::queue( array_merge( NeutralReleaseUpdaterFixtures::proof(), NeutralReleaseUpdaterFixtures::proof() ) );

		$artifact = $private->acquire_release(
			'plugin',
			new RepositoryReference( 'owner/example', '123456789', true, 'private-release' ),
			'42',
			'v1.2.3',
			$fingerprint,
			'stable'
		);

		self::assertSame( array( 'private-release' ), $credentials->lookups );
		self::assertTrue( $artifact->discard() );
	}

	public function test_fingerprint_continuity_rejects_changed_release_and_cleans_provider_file(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $provider, $repository );
		NeutralReleaseUpdaterFixtures::queue( NeutralReleaseUpdaterFixtures::proof( version: '1.2.4', tag: 'v1.2.4' ) );

		try {
			$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.4', $fingerprint, 'stable' );
			self::fail( 'Changed prospective evidence must reject acquisition.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'release_changed', $exception->primary_reason() );
		}

		foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
			self::assertFileDoesNotExist( $path );
		}
	}

	public function test_deleted_release_between_inspection_and_acquisition_rejects_as_invalid_release(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $provider, $repository );
		NeutralReleaseUpdaterFixtures::queue(
			array(
				NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 123456789 ) ),
				NeutralReleaseUpdaterFixtures::response( 404, array( 'message' => 'Not Found' ) ),
			)
		);

		try {
			$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'A release deleted between inspect and acquire must reject as invalid_release.' );
		} catch ( RepositoryReleaseRejected $exception ) {
			self::assertSame( 'release_invalid', $exception->primary_reason() );
		}

		foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
			self::assertFileDoesNotExist( $path );
		}
	}

	public function test_acquisition_failure_is_redacted_and_cleans_inspection_artifact(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $provider, $repository );

		foreach ( array(
			'http-500'  => NeutralReleaseUpdaterFixtures::response( 500, array( 'message' => 'upstream-secret-message' ) ),
			'transport' => new \WP_Error( 'http_request_failed', 'upstream-secret-message' ),
		) as $label => $response ) {
			foreach ( array( 'acquire', 'acquire_one_shot' ) as $mode ) {
				NeutralReleaseUpdaterFixtures::reset();
				NeutralReleaseUpdaterFixtures::queue(
					array_merge(
						array_slice( NeutralReleaseUpdaterFixtures::proof(), 0, 3 ),
						array( $response )
					)
				);

				try {
					if ( 'acquire' === $mode ) {
						$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
					} else {
						$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
					}
					self::fail( 'Operational acquisition failure (' . $mode . ':' . $label . ') must throw ProviderRequestFailed.' );
				} catch ( ProviderRequestFailed $exception ) {
					self::assertStringNotContainsString( 'upstream-secret-message', $exception->getMessage(), $mode . ':' . $label );
					self::assertSame( 'transport_other', $exception->failure->reason, $mode . ':' . $label );
					self::assertNull( $exception->failure->http_status, $mode . ':' . $label );
					self::assertNull( $exception->failure->retry_after, $mode . ':' . $label );
					self::assertSame( 'release_updater.operation_failed', $exception->failure->source_code, $mode . ':' . $label );
				}
				foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
					self::assertFileDoesNotExist( $path, $mode . ':' . $label );
				}
			}
		}
	}

	public function test_real_updater_starter_asset_preserves_leading_asset_rejections_across_acquisitions(): void {
		$provider          = $this->provider( new RepositoryResolverSecretsStub() );
		$repository        = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint       = 'v2:' . str_repeat( 'b', 64 );
		$release           = NeutralReleaseUpdaterFixtures::listed_release( tag: 'v1.2.3', id: 42, immutable: true );
		$release['assets'] = array(
			array(
				'id'    => 8,
				'name'  => 'example.zip',
				'size'  => 0,
				'state' => 'starter',
			),
		);

		foreach ( array( 'acquire', 'acquire_one_shot' ) as $mode ) {
			NeutralReleaseUpdaterFixtures::reset();
			NeutralReleaseUpdaterFixtures::queue(
				array(
					NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 123456789 ) ),
					NeutralReleaseUpdaterFixtures::response( 200, $release ),
				)
			);

			try {
				if ( 'acquire' === $mode ) {
					$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
				} else {
					$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				}
				self::fail( 'Starter asset rejection must reject ' . $mode . '.' );
			} catch ( RepositoryReleaseRejected $rejection ) {
				self::assertSame( 'release_invalid', $rejection->primary_reason(), $mode );
				self::assertSame(
					array( 'release_invalid', 'package_asset_missing', 'digest_missing' ),
					$rejection->reasons(),
					$mode
				);
				self::assertSame(
					array(
						'release_updater.asset_metadata_invalid',
						'release_updater.asset_not_uploaded',
						'release_updater.digest_missing',
					),
					array_map( static fn ( ProviderFailure $failure ): ?string => $failure->source_code, $rejection->failures() ),
					$mode
				);
			}
		}
	}

	public function test_live_repository_identity_mismatch_surfaces_typed_failure_through_real_updater(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = $this->fingerprint( $provider, $repository );
		NeutralReleaseUpdaterFixtures::queue(
			array( NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 987654321 ) ) )
		);

		try {
			$provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'A live repository identity mismatch must fail acquisition.' );
		} catch ( RuntimeException $failure ) {
			self::assertInstanceOf( ProviderRequestFailed::class, $failure );
			self::assertSame( 409, $failure->getCode() );
			self::assertStringNotContainsString( '987654321', $failure->getMessage() );
			self::assertStringNotContainsString( '123456789', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'repository_identity_changed', $carried->reason );
			self::assertNull( $carried->http_status );
			self::assertNull( $carried->retry_after );
			self::assertNull( $carried->source_code );
		}

		foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
			self::assertFileDoesNotExist( $path );
		}
	}

	public function test_package_type_mismatch_rejects_acquisition_and_cleans_temporary_archive(): void {
		$provider    = $this->provider( new RepositoryResolverSecretsStub() );
		$repository  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$fingerprint = 'v2:' . str_repeat( 'b', 64 );

		foreach ( array(
			array( 'plugin', 'theme' ),
			array( 'theme', 'plugin' ),
		) as list( $requested_type, $archive_type ) ) {
			NeutralReleaseUpdaterFixtures::reset();
			NeutralReleaseUpdaterFixtures::queue( NeutralReleaseUpdaterFixtures::proof( $archive_type ) );

			try {
				$provider->acquire_release( $requested_type, $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
				self::fail( 'Acquiring a ' . $archive_type . ' archive as ' . $requested_type . ' must reject.' );
			} catch ( RepositoryReleaseRejected $exception ) {
				self::assertSame( 'package_type_mismatch', $exception->primary_reason() );
				self::assertSame( array( 'package_type_mismatch' ), $exception->reasons() );
			}

			self::assertNotEmpty( $GLOBALS['ran_booster_release_temp_paths'] );
			foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
				self::assertFileDoesNotExist( $path );
			}
		}
	}

	public function test_one_shot_acquisition_downloads_once_agrees_with_artifact_and_hands_off_custody(): void {
		foreach ( array( true, false ) as $immutable ) {
			NeutralReleaseUpdaterFixtures::reset();
			$provider   = $this->provider( new RepositoryResolverSecretsStub() );
			$repository = new RepositoryReference( 'owner/example', '123456789', false, null );
			NeutralReleaseUpdaterFixtures::queue( NeutralReleaseUpdaterFixtures::proof( immutable: $immutable ) );

			$acquired = $provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );

			// Single proof chain: repo identity, release metadata, commit sha, and one archive download.
			self::assertCount( 4, NeutralReleaseUpdaterFixtures::requests() );
			self::assertSame( '42', $acquired->inspection->provider_release_id );
			self::assertSame( 'v1.2.3', $acquired->inspection->tag );
			self::assertSame( $acquired->artifact->version(), $acquired->inspection->version );
			self::assertSame( str_repeat( 'a', 40 ), $acquired->inspection->provider_commit_id );
			self::assertSame( $acquired->artifact->package_root(), $acquired->inspection->package_root );
			self::assertSame( $acquired->artifact->main_file(), $acquired->inspection->main_file );
			self::assertMatchesRegularExpression( '/\Av2:[a-f0-9]{64}\z/D', $acquired->inspection->fingerprint );
			self::assertSame( $immutable, $acquired->inspection->publication_immutable );
			self::assertSame( $immutable, $acquired->inspection->provenance_verified );
			self::assertSame( 'example/example.php', $acquired->artifact->identifier( 'plugin' ) );

			$provider_paths = $GLOBALS['ran_booster_release_temp_paths'];
			self::assertCount( 1, $provider_paths );
			$prepared = ReleaseArtifactCustodian::claim( $acquired->artifact->handoff_to_core() );
			self::assertInstanceOf( PreparedArtifact::class, $prepared );
			self::assertSame( $acquired->inspection->provider_commit_id, $prepared->get_resolved_ref() );
			self::assertFileDoesNotExist( $provider_paths[0] );
			$prepared->assert_unchanged();
			$directory = dirname( $prepared->get_path() );
			$prepared->cleanup();
			self::assertDirectoryDoesNotExist( $directory );
		}
	}

	public function test_one_shot_acquisition_rejects_package_type_mismatch_identity_change_and_deleted_release(): void {
		$provider   = $this->provider( new RepositoryResolverSecretsStub() );
		$repository = new RepositoryReference( 'owner/example', '123456789', false, null );

		// Package type mismatch surfaces package_type_mismatch and cleans temp file.
		NeutralReleaseUpdaterFixtures::queue( NeutralReleaseUpdaterFixtures::proof( 'theme' ) );
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot acquisition of a theme as a plugin must reject as incompatible.' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			self::assertSame( 'package_type_mismatch', $rejection->primary_reason() );
			self::assertSame( array( 'package_type_mismatch' ), $rejection->reasons() );
		}
		self::assertNotEmpty( $GLOBALS['ran_booster_release_temp_paths'] );
		foreach ( $GLOBALS['ran_booster_release_temp_paths'] as $path ) {
			self::assertFileDoesNotExist( $path );
		}

		// Repository identity change surfaces typed 409 ProviderRequestFailed.
		NeutralReleaseUpdaterFixtures::reset();
		NeutralReleaseUpdaterFixtures::queue( array( NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 987654321 ) ) ) );
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot acquisition with changed repository identity must fail.' );
		} catch ( RuntimeException $failure ) {
			self::assertInstanceOf( ProviderRequestFailed::class, $failure );
			self::assertSame( 409, $failure->getCode() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'repository_identity_changed', $carried->reason );
		}

		// Deleted release rejects as release_invalid.
		NeutralReleaseUpdaterFixtures::reset();
		NeutralReleaseUpdaterFixtures::queue(
			array(
				NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 123456789 ) ),
				NeutralReleaseUpdaterFixtures::response( 404, array( 'message' => 'Not Found' ) ),
			)
		);
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot acquisition of a deleted release must reject as invalid_release.' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			self::assertSame( 'release_invalid', $rejection->primary_reason() );
		}

		// Retagged mutable release rejects as release_changed through real updater without downloading an archive.
		NeutralReleaseUpdaterFixtures::reset();
		NeutralReleaseUpdaterFixtures::queue(
			array(
				NeutralReleaseUpdaterFixtures::response( 200, array( 'id' => 123456789 ) ),
				NeutralReleaseUpdaterFixtures::response(
					200,
					NeutralReleaseUpdaterFixtures::listed_release( tag: 'v1.2.4', id: 42, immutable: false )
				),
			)
		);
		try {
			$provider->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'One-shot acquisition of a retagged mutable release must reject as release_changed.' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			self::assertSame( 'release_changed', $rejection->primary_reason() );
		}
		self::assertCount( 2, NeutralReleaseUpdaterFixtures::requests() );
		self::assertSame( array(), $GLOBALS['ran_booster_release_temp_paths'] );
	}

	public function test_release_operations_preserve_local_credential_distinctions_instead_of_carrierless_502(): void {
		$fingerprint = 'v2:' . str_repeat( 'b', 64 );
		$repository  = new RepositoryReference( 'owner/example', '123456789', true, 'selected-profile' );

		// Missing saved credential surfaces typed 401 credential_missing across acquire/inspect/list with zero HTTP calls.
		$missing_provider = $this->provider( new RepositoryResolverSecretsStub() );
		foreach ( array(
			'acquire'          => static fn ( GitHubProvider $p ): mixed => $p->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' ),
			'acquire_one_shot' => static fn ( GitHubProvider $p ): mixed => $p->acquire_release_one_shot( 'plugin', $repository, '42', 'v1.2.3', 'stable' ),
			'inspect'          => static fn ( GitHubProvider $p ): mixed => $p->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' ),
			'list'             => static fn ( GitHubProvider $p ): mixed => $p->list_release_candidates( 'plugin', $repository, 'stable' ),
		) as $label => $call ) {
			NeutralReleaseUpdaterFixtures::reset();
			try {
				$call( $missing_provider );
				self::fail( 'Missing credential must fail closed for ' . $label . '.' );
			} catch ( ProviderRequestFailed $failure ) {
				self::assertSame( 401, $failure->getCode(), $label );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried, $label );
				self::assertSame( 'credential_missing', $carried->reason, $label );
				self::assertNull( $carried->http_status, $label );
				self::assertNull( $carried->source_code, $label );
				self::assertSame( array(), NeutralReleaseUpdaterFixtures::requests(), $label );
			}
		}

		// Malformed saved credential material surfaces typed 401 credential_format_invalid without leaking secret bytes.
		foreach ( array(
			'empty'      => '',
			'whitespace' => '   ',
			'newline'    => "ghp_bad\ntoken",
			'spaces'     => 'ghp_bad token',
			'overlong'   => str_repeat( 'a', 513 ),
		) as $label => $secret ) {
			NeutralReleaseUpdaterFixtures::reset();
			$malformed_provider = $this->provider( new RepositoryResolverSecretsStub( array( 'selected-profile' => $secret ) ) );
			try {
				$malformed_provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
				self::fail( 'Malformed credential (' . $label . ') must fail closed.' );
			} catch ( ProviderRequestFailed $failure ) {
				self::assertSame( 401, $failure->getCode(), $label );
				self::assertStringNotContainsString( 'ghp_bad', $failure->getMessage(), $label );
				$carried = ProviderFailure::carried( $failure );
				self::assertNotNull( $carried, $label );
				self::assertSame( 'credential_format_invalid', $carried->reason, $label );
				self::assertNull( $carried->http_status, $label );
				self::assertNull( $carried->source_code, $label );
				self::assertSame( array(), NeutralReleaseUpdaterFixtures::requests(), $label );
			}
		}

		// Credential store outage surfaces typed 503 credential_store_unavailable through acquire_release().
		NeutralReleaseUpdaterFixtures::reset();
		$throwing_store = $this->createMock( \RAN\RepositoryProvider\ProviderCredentialStore::class );
		$throwing_store->method( 'credential_material' )->willThrowException( new RuntimeException( 'vault-locked-canary' ) );
		$store_provider = $this->provider( $throwing_store );
		try {
			$store_provider->acquire_release( 'plugin', $repository, '42', 'v1.2.3', $fingerprint, 'stable' );
			self::fail( 'Credential store outage must fail closed.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 503, $failure->getCode() );
			self::assertStringNotContainsString( 'vault-locked-canary', $failure->getMessage() );
			$carried = ProviderFailure::carried( $failure );
			self::assertNotNull( $carried );
			self::assertSame( 'credential_store_unavailable', $carried->reason );
			self::assertNull( $carried->source_code );
			self::assertSame( array(), NeutralReleaseUpdaterFixtures::requests() );
		}
	}

	public function test_fixture_proof_builds_deterministic_zip_bytes(): void {
		$first  = NeutralReleaseUpdaterFixtures::proof();
		$second = NeutralReleaseUpdaterFixtures::proof();

		self::assertSame( $first[1]['body'], $second[1]['body'] );
		self::assertSame( $first[3]['file'], $second[3]['file'] );
	}

	private function fingerprint( GitHubProvider $provider, RepositoryReference $repository ): string {
		NeutralReleaseUpdaterFixtures::queue( NeutralReleaseUpdaterFixtures::proof() );

		return $provider->inspect_release( 'plugin', $repository, '42', 'v1.2.3', 'stable' )->fingerprint;
	}

	private function provider( \RAN\RepositoryProvider\ProviderCredentialStore $credentials ): GitHubProvider&RepositoryReleaseSupport {
		$provider = GitHubProvider::create(
			$credentials,
			new class() implements AuthenticatedWebhookDeliveryEvidenceReader {
				public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
					return null;
				}

				public function has_webhook_profile(): bool {
					return false;
				}
			},
			NeutralReleaseUpdaterFixtures::registrar()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertInstanceOf( RepositoryReleaseSupport::class, $provider );

		return $provider;
	}
}
