<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once dirname( __DIR__, 2 ) . '/Support/NeutralReleaseUpdaterFixtures.php';

use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\NeutralReleaseUpdaterFixtures;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;

final class ReleaseRejectionReasonTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function setUp(): void {
		NeutralReleaseUpdaterFixtures::reset();
	}

	/**
	 * Updater reason => Core `ProviderFailure::RELEASE_REASONS` code.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function reason_map(): array {
		$map  = array(
			'release_draft'              => 'release_invalid',
			'tag_not_version'            => 'release_version_invalid',
			'tag_mismatch'               => 'release_changed',
			'prerelease_not_allowed'     => 'release_incompatible',
			'no_package_zip'             => 'package_asset_missing',
			'multiple_package_zips'      => 'package_asset_ambiguous',
			'asset_not_uploaded'         => 'package_asset_missing',
			'asset_metadata_invalid'     => 'release_invalid',
			'asset_too_large'            => 'package_archive_too_large',
			'digest_missing'             => 'digest_missing',
			'download_size_mismatch'     => 'package_archive_size_invalid',
			'download_digest_mismatch'   => 'download_digest_mismatch',
			'archive_unreadable'         => 'package_archive_unreadable',
			'archive_encrypted'          => 'package_archive_unreadable',
			'archive_entry_limit'        => 'package_archive_entry_limit',
			'archive_size_limit'         => 'package_archive_too_large',
			'archive_path_unsafe'        => 'package_archive_path_unsafe',
			'archive_path_duplicate'     => 'package_archive_path_duplicate',
			'archive_root_not_single'    => 'package_archive_root_invalid',
			'no_package_header'          => 'package_header_missing',
			'package_type_mismatch'      => 'package_type_mismatch',
			'header_plugin_ambiguous'    => 'package_header_ambiguous',
			'header_name_missing'        => 'package_header_missing',
			'header_version_missing'     => 'package_header_missing',
			'header_update_uri_missing'  => 'package_update_uri_missing',
			'header_invalid'             => 'package_header_invalid',
			'header_duplicate'           => 'package_header_ambiguous',
			'header_version_mismatch'    => 'release_version_mismatch',
			'header_update_uri_mismatch' => 'package_update_uri_invalid',
			'header_requires_php_unmet'  => 'archive_php_requirement_incompatible',
			'header_requires_wp_unmet'   => 'archive_wordpress_requirement_incompatible',
		);
		$rows = array();
		foreach ( $map as $reason => $code ) {
			$rows[ $reason ] = array( $reason, $code );
		}

		return $rows;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'reason_map' )]
	public function test_each_updater_reason_maps_to_its_core_code_or_stays_generic( string $reason, string $code ): void {
		$registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture(
				$this->rejected(
					array(
						array(
							'reason' => $reason,
							'detail' => null,
						),
					)
				)
			)
		);

		$rejection = $this->rejection( $registrar );

		self::assertSame( $code, $rejection->primary_reason() );
		self::assertSame( array( $code ), $rejection->reasons() );
		self::assertSame( 'release_updater.' . $reason, $rejection->primary_failure()->source_code );
		self::assertSame( array( true ), $registrar->flags );

		$one_shot_registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture(
				$this->rejected(
					array(
						array(
							'reason' => $reason,
							'detail' => null,
						),
					)
				)
			)
		);
		$one_shot_rejection = $this->one_shot_rejection( $one_shot_registrar );

		self::assertSame( $code, $one_shot_rejection->primary_reason() );
		self::assertSame( array( $code ), $one_shot_rejection->reasons() );
		self::assertSame( 'release_updater.' . $reason, $one_shot_rejection->primary_failure()->source_code );
		self::assertSame( array( true ), $one_shot_registrar->flags );
	}

	public function test_multiple_simultaneous_rejections_pass_through_in_exact_check_order(): void {
		$rejections = array(
			array(
				'reason' => 'header_update_uri_mismatch',
				'detail' => 'https://github.com/other/repo',
			),
			array(
				'reason' => 'header_version_mismatch',
				'detail' => 'found 1.2.0, expected 1.2.3',
			),
			array(
				'reason' => 'header_requires_php_unmet',
				'detail' => '99.0',
			),
			array(
				'reason' => 'header_requires_wp_unmet',
				'detail' => '99.0',
			),
		);
		$expected   = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		$inspection_rejection = $this->rejection(
			new RejectionRegistrarFixture(
				new RejectionSourceFixture( $this->rejected( $rejections ) )
			)
		);

		self::assertSame( $expected[0], $inspection_rejection->primary_reason() );
		self::assertSame( $expected, $inspection_rejection->reasons() );
		self::assertCount( 4, $inspection_rejection->failures() );
		self::assertStringNotContainsString( 'other/repo', $inspection_rejection->getMessage() );
		self::assertStringNotContainsString( '1.2.0', $inspection_rejection->getMessage() );
		self::assertStringNotContainsString( '99.0', $inspection_rejection->getMessage() );

		$one_shot_rejection = $this->one_shot_rejection(
			new RejectionRegistrarFixture(
				new RejectionSourceFixture( $this->rejected( $rejections ) )
			)
		);

		self::assertSame( $expected, $one_shot_rejection->reasons() );
	}

	public function test_mixed_valid_and_malformed_rejections_preserve_every_valid_entry_in_order(): void {
		$rejections = array(
			array(
				'reason' => 'brand_new_unknown',
				'detail' => null,
			),
			array(
				'reason' => 'header_version_mismatch',
				'detail' => 'found 1.0.0, expected 1.2.3',
			),
			'not-an-array',
			array(
				'reason' => 'header_requires_php_unmet',
				'detail' => '9.9',
			),
			array(
				'reason' => 'header_version_mismatch',
				'detail' => null,
			),
		);

		$rejection = $this->rejection(
			new RejectionRegistrarFixture(
				new RejectionSourceFixture( $this->rejected( $rejections ) )
			)
		);

		self::assertSame(
			array( 'release_incompatible', 'release_version_mismatch', 'archive_php_requirement_incompatible' ),
			$rejection->reasons()
		);
		self::assertSame(
			array(
				'release_updater.brand_new_unknown',
				'release_updater.header_version_mismatch',
				'release_updater.header_requires_php_unmet',
			),
			array_map( static fn ( ProviderFailure $failure ): ?string => $failure->source_code, $rejection->failures() )
		);
	}

	public function test_free_text_detail_never_travels(): void {
		$registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture(
				$this->rejected(
					array(
						array(
							'reason' => 'header_version_mismatch',
							'detail' => 'found 1.2.0, expected 1.2.3',
						),
					)
				)
			)
		);

		$rejection = $this->rejection( $registrar );

		self::assertSame( 'release_version_mismatch', $rejection->primary_reason() );
		self::assertStringNotContainsString( '1.2.0', $rejection->getMessage() );
	}

	/** @return array<string,array{0:mixed}> */
	public static function malformed_rejections(): array {
		return array(
			'unknown reason'      => array(
				array(
					array(
						'reason' => 'brand_new_reason',
						'detail' => null,
					),
				),
			),
			'non string reason'   => array(
				array(
					array(
						'reason' => 7,
						'detail' => null,
					),
				),
			),
			'uppercase reason'    => array(
				array(
					array(
						'reason' => 'Header_Invalid',
						'detail' => null,
					),
				),
			),
			'oversized reason'    => array(
				array(
					array(
						'reason' => 'a' . str_repeat( 'b', 64 ),
						'detail' => null,
					),
				),
			),
			'hostile reason'      => array(
				array(
					array(
						'reason' => "header_invalid\n<script>",
						'detail' => null,
					),
				),
			),
			'extra key'           => array(
				array(
					array(
						'reason' => 'header_invalid',
						'detail' => null,
						'x'      => 1,
					),
				),
			),
			'missing detail'      => array( array( array( 'reason' => 'header_invalid' ) ) ),
			'oversized detail'    => array(
				array(
					array(
						'reason' => 'header_invalid',
						'detail' => str_repeat( 'a', 121 ),
					),
				),
			),
			'control byte detail' => array(
				array(
					array(
						'reason' => 'header_invalid',
						'detail' => "a\x00b",
					),
				),
			),
			'non string detail'   => array(
				array(
					array(
						'reason' => 'header_invalid',
						'detail' => array(),
					),
				),
			),
			'not a list'          => array(
				array(
					'reason' => 'header_invalid',
					'detail' => null,
				),
			),
			'empty list'          => array( array() ),
			'not an array'        => array( 'header_invalid' ),
			'null rejections'     => array( null ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'malformed_rejections' )]
	public function test_unknown_or_malformed_rejections_are_generic_incompatible( mixed $value ): void {
		$rejection = $this->rejection( new RejectionRegistrarFixture( new RejectionSourceFixture( $this->rejected( $value ) ) ) );

		self::assertSame( 'release_incompatible', $rejection->primary_reason() );
		self::assertSame( array( 'release_incompatible' ), $rejection->reasons() );
		$expected_source = is_array( $value ) && isset( $value[0] ) && is_array( $value[0] ) && 'brand_new_reason' === ( $value[0]['reason'] ?? null )
			? 'release_updater.brand_new_reason'
			: null;
		self::assertSame( $expected_source, $rejection->primary_failure()->source_code );
	}

	public function test_legacy_five_key_incompatible_envelope_is_unchanged(): void {
		$legacy    = $this->envelope( false, 'package_incompatible', null );
		$rejection = $this->rejection( new RejectionRegistrarFixture( new RejectionSourceFixture( $legacy ) ) );

		self::assertSame( 'release_incompatible', $rejection->primary_reason() );
		self::assertSame( array( 'release_incompatible' ), $rejection->reasons() );
	}

	public function test_rejection_is_ignored_for_other_failure_codes_and_success(): void {
		foreach ( array( 'invalid_release', 'operation_failed', 'release_changed' ) as $code ) {
			$result = $this->envelope( false, $code, null ) + array(
				'rejections' => array(
					array(
						'reason' => 'no_package_zip',
						'detail' => null,
					),
				),
			);
			try {
				$this->provider( new RejectionRegistrarFixture( new RejectionSourceFixture( $result ) ) )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
				self::fail( 'A failure carrying rejections under another code was accepted.' );
			} catch ( RepositoryReleaseRejected | \RuntimeException $failure ) {
				if ( $failure instanceof RepositoryReleaseRejected ) {
					self::assertSame( 'release_invalid', $failure->primary_reason() );
				}
			}
		}
		// A non-null rejections list beside a success is malformed and is not accepted.
		$success = $this->envelope( true, 'release_inspected', array(), 'complete' ) + array(
			'rejections' => array(
				array(
					'reason' => 'no_package_zip',
					'detail' => null,
				),
			),
		);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'GitHub could not inspect the selected release.' );
		$this->provider( new RejectionRegistrarFixture( new RejectionSourceFixture( $success ) ) )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
	}

	public function test_invalid_release_is_unaffected_by_the_opt_in_key(): void {
		$result = $this->envelope( false, 'invalid_release', null ) + array( 'rejections' => null );
		try {
			$this->provider( new RejectionRegistrarFixture( new RejectionSourceFixture( $result ) ) )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
			self::fail( 'invalid_release was not rejected.' );
		} catch ( RepositoryReleaseRejected $failure ) {
			self::assertSame( 'release_invalid', $failure->primary_reason() );
		}
	}

	public function test_older_runtime_invalid_configuration_retries_without_the_opt_in(): void {
		$registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture( $this->envelope( false, 'invalid_configuration', null ) ),
			new RejectionSourceFixture( $this->envelope( false, 'package_incompatible', null ) )
		);

		$rejection = $this->rejection( $registrar );

		self::assertSame( 'release_incompatible', $rejection->primary_reason() );
		self::assertSame( array( true, false ), $registrar->flags );

		$one_shot_registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture( $this->envelope( false, 'invalid_configuration', null ) ),
			new RejectionSourceFixture( $this->envelope( false, 'package_incompatible', null ) )
		);

		$one_shot_rejection = $this->one_shot_rejection( $one_shot_registrar );

		self::assertSame( 'release_incompatible', $one_shot_rejection->primary_reason() );
		self::assertSame( array( true, false ), $one_shot_registrar->flags );
	}

	public function test_invalid_configuration_with_the_sixth_key_also_retries_and_other_failures_do_not(): void {
		$registrar = new RejectionRegistrarFixture(
			new RejectionSourceFixture( $this->rejected( null, 'invalid_configuration', false ) ),
			new RejectionSourceFixture( $this->envelope( false, 'package_incompatible', null ) )
		);
		$this->rejection( $registrar );
		self::assertSame( array( true, false ), $registrar->flags );

		$registrar = new RejectionRegistrarFixture( new RejectionSourceFixture( $this->envelope( false, 'operation_failed', null ) ) );
		try {
			$this->provider( $registrar )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
			self::fail( 'operation_failed was accepted.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'transport_other', $failure->failure->reason );
			self::assertSame( 'release_updater.operation_failed', $failure->failure->source_code );
		}
		self::assertSame( array( true ), $registrar->flags );
	}

	public function test_registrar_without_the_opt_in_parameter_uses_its_plain_signature(): void {
		$registrar = new LegacyRejectionRegistrarFixture( new RejectionSourceFixture( $this->envelope( false, 'package_incompatible', null ) ) );

		try {
			GitHubProvider::create( new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), $registrar )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
			self::fail( 'The inspection was not rejected.' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			self::assertSame( 'release_incompatible', $rejection->primary_reason() );
		}
		self::assertSame( 1, $registrar->calls );
	}

	private function rejection( RejectionRegistrarFixture $registrar ): RepositoryReleaseRejected {
		try {
			$this->provider( $registrar )->inspect_release( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			return $rejection;
		}
		self::fail( 'The inspection was not rejected.' );
	}

	private function one_shot_rejection( RejectionRegistrarFixture $registrar ): RepositoryReleaseRejected {
		try {
			$this->provider( $registrar )->acquire_release_one_shot( 'plugin', $this->repository(), '42', 'v1.2.3', 'stable' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			return $rejection;
		}
		self::fail( 'The one-shot acquisition was not rejected.' );
	}

	private function provider( RejectionRegistrarFixture $registrar ): GitHubProvider {
		return GitHubProvider::create( new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), $registrar );
	}

	private function repository(): RepositoryReference {
		return new RepositoryReference( 'owner/example', '123456789', false, null );
	}

	/** @return array<string,mixed> */
	private function rejected( mixed $rejections, string $code = 'package_incompatible', bool $ok = false ): array {
		return $this->envelope( $ok, $code, null ) + array( 'rejections' => $rejections );
	}

	/** @return array<string,mixed> */
	private function envelope( bool $ok, string $code, mixed $value, string $cleanup = 'not_applicable' ): array {
		return array(
			'ok'             => $ok,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => $cleanup,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Structural registrar double belongs beside the mapping contract it exercises.
final class RejectionRegistrarFixture {
	/** @var list<bool> */
	public array $flags = array();
	private ?RejectionSourceFixture $plain;

	public function __construct( private RejectionSourceFixture $opted_in, ?RejectionSourceFixture $plain = null ) {
		$this->plain = $plain;
	}

	public function with_operation_guard( callable $guard ): object {
		unset( $guard );
		return $this;
	}

	public function releases( mixed ...$arguments ): object {
		$flag          = true === ( $arguments['rejection_reasons'] ?? false );
		$this->flags[] = $flag;

		return $flag || null === $this->plain ? $this->opted_in : $this->plain;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Structural release-source double belongs beside the mapping contract it exercises.
final class RejectionSourceFixture {
	/** @param array<array-key,mixed> $inspect */
	public function __construct( private array $inspect ) {}

	/** @return array<array-key,mixed> */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Structural release-source double preserves the public inspection signature.
	public function inspect( string $id, string $tag ): array {
		return $this->inspect;
	}

	/** @return array<array-key,mixed> */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Structural release-source double preserves the public acquisition signature.
	public function acquire( string $id, string $tag, ?string $fingerprint = null ): array {
		return $this->inspect;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Structural registrar double belongs beside the mapping contract it exercises.
final class LegacyRejectionRegistrarFixture {
	public int $calls = 0;

	public function __construct( private RejectionSourceFixture $source ) {}

	public function with_operation_guard( callable $guard ): object {
		unset( $guard );
		return $this;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Mirrors the protocol-7 registrar signature that predates the opt-in.
	public function releases( string $provider, string $package_type, string $repository, string $repository_id, string $channel = 'stable', ?callable $credentials = null, mixed $maximum_artifact_bytes = 52428800 ): object {
		++$this->calls;

		return $this->source;
	}
}
