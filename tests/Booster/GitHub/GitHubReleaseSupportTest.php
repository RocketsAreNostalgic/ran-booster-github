<?php
/**
 * Unit tests for GitHubProvider's API 17 Protocol-13 RepositoryReleaseSupport implementation.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;

final class GitHubReleaseSupportTest extends TestCase {

	private const SHA256 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const COMMIT = '0123456789abcdef0123456789abcdef01234567';

	public function test_list_releases_returns_protocol_13_candidates_with_optional_asset_binding_and_conditional_304(): void {
		$provider  = $this->provider();
		$reference = new RepositoryReference( 'owner/example', '42', false, null );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(
						'etag'                  => '"rel-etag-1"',
						'last-modified'         => 'Wed, 21 Oct 2026 07:28:00 GMT',
						'x-ratelimit-remaining' => '58',
						'x-ratelimit-reset'     => '1792567800',
					),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
					'body'     => json_encode(
						array(
							array(
								'id'           => 9001,
								'tag_name'     => 'v1.2.3',
								'draft'        => false,
								'prerelease'   => false,
								'immutable'    => true,
								'published_at' => '2026-10-21T07:28:00Z',
								'html_url'     => 'https://github.com/owner/example/releases/tag/v1.2.3',
								'assets'       => array(
									array(
										'id'     => 501,
										'name'   => 'example-1.2.3.zip',
										'state'  => 'uploaded',
										'size'   => 12345,
										'digest' => 'sha256:' . self::SHA256,
									),
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
			)
		);

		$result = $provider->list_releases( $reference, array(), true );

		self::assertFalse( $result['not_modified'] ?? null );
		self::assertFalse( $result['search_exhausted'] ?? null );
		self::assertSame( '"rel-etag-1"', $result['conditional']['etag'] ?? null );
		self::assertSame( 58, $result['rate_limit']['remaining'] ?? null );
		self::assertCount( 1, $result['candidates'] );
		$candidate = $result['candidates'][0];
		self::assertSame( '9001', $candidate['release_identity'] );
		self::assertSame( 'v1.2.3', $candidate['tag'] );
		self::assertTrue( $candidate['publication_immutable'] ?? null );
		self::assertSame( array( 'example-1.2.3.zip' ), $candidate['expected_asset_names'] ?? null );
		self::assertSame( '501', $candidate['artifact_identity'] ?? null );
		self::assertSame( self::SHA256, $candidate['artifact_sha256'] ?? null );

		// Conditional 304 short-circuits without decoding candidates.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 304 ),
					'headers'  => array(
						'etag'                  => '"rel-etag-1"',
						'x-ratelimit-remaining' => '58',
					),
					'body'     => '',
				),
			)
		);
		$not_modified = $provider->list_releases( $reference, array( 'etag' => '"rel-etag-1"' ) );
		self::assertTrue( $not_modified['not_modified'] ?? null );
		self::assertSame( array(), $not_modified['candidates'] );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertSame( '"rel-etag-1"', $requests[0]['arguments']['headers']['If-None-Match'] ?? null );

		// Unsolicited 304 on page 1 without conditional headers fails closed as response_invalid.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 304 ),
					'headers'  => array(),
					'body'     => '',
				),
			)
		);
		try {
			$provider->list_releases( $reference, array() );
			self::fail( 'Expected unsolicited page 1 HTTP 304 to fail closed.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'response_invalid', $failure->failure->reason );
		}

		// Unexpected HTTP 304 on page 2 after a full page 1 fails closed as response_invalid.
		$full_page = array();
		for ( $i = 1; $i <= 20; ++$i ) {
			$full_page[] = array(
				'id'         => 9000 + $i,
				'tag_name'   => 'v1.0.' . $i,
				'draft'      => false,
				'prerelease' => false,
				'immutable'  => false,
				'html_url'   => 'https://github.com/owner/example/releases/tag/v1.0.' . $i,
				'assets'     => array(),
			);
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array( 'etag' => '"rel-etag-p1"' ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
					'body'     => json_encode( $full_page, JSON_THROW_ON_ERROR ),
				),
				array(
					'response' => array( 'code' => 304 ),
					'headers'  => array(),
					'body'     => '',
				),
			)
		);
		try {
			$provider->list_releases( $reference, array( 'etag' => '"rel-etag-old"' ) );
			self::fail( 'Expected page 2 HTTP 304 to fail closed.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'response_invalid', $failure->failure->reason );
		}
	}

	public function test_resolve_release_returns_hop1_accept_header_and_private_authorizer(): void {
		$token     = 'ghp_' . str_repeat( 'z', 40 );
		$provider  = $this->provider( array( 'private-cred' => $token ) );
		$reference = new RepositoryReference( 'owner/example', '42', true, 'private-cred' );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/example","private":true}',
				),
				array(
					'response' => array( 'code' => 200 ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
					'body'     => json_encode(
						array(
							'id'         => 9001,
							'tag_name'   => 'v1.2.3',
							'draft'      => false,
							'prerelease' => false,
							'immutable'  => true,
							'html_url'   => 'https://github.com/owner/example/releases/tag/v1.2.3',
							'assets'     => array(
								array(
									'id'     => 501,
									'name'   => 'example-1.2.3.zip',
									'state'  => 'uploaded',
									'size'   => 12345,
									'digest' => 'sha256:' . self::SHA256,
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => self::COMMIT . "\n",
				),
			)
		);

		$resolved = $provider->resolve_release( $reference, '9001', 'v1.2.3' );

		self::assertSame( '42', $resolved['repository_identity'] );
		self::assertSame( '9001', $resolved['release_identity'] );
		self::assertSame( 'v1.2.3', $resolved['tag'] );
		self::assertSame( self::COMMIT, $resolved['commit_identity'] );
		self::assertSame( 'example-1.2.3.zip', $resolved['artifact_filename'] );
		self::assertSame( '501', $resolved['artifact_identity'] );
		self::assertSame( 12345, $resolved['artifact_size'] );
		self::assertSame( self::SHA256, $resolved['artifact_sha256'] );
		self::assertTrue( $resolved['assurance_facts']['publication_immutable'] );
		self::assertFalse( $resolved['assurance_facts']['provenance_verified'] );
		self::assertTrue( $resolved['assurance_facts']['trusted_digest_source'] );
		self::assertSame( 'https://api.github.com/repos/owner/example/releases/assets/501', $resolved['download']['url'] );
		self::assertSame( array( 'https://api.github.com' ), $resolved['download']['allowed_origins'] );
		self::assertSame( array( 'Accept' => 'application/octet-stream' ), $resolved['download']['headers'] ?? null );
		$authorize = $resolved['download']['authorize'] ?? null;
		self::assertIsCallable( $authorize );
		self::assertSame(
			array( 'Authorization' => 'Bearer ' . $token ),
			$authorize( $resolved['download']['url'] )
		);
	}

	public function test_resolve_release_rejects_repository_identity_change_and_missing_digest(): void {
		$provider  = $this->provider();
		$reference = new RepositoryReference( 'owner/example', '42', false, null );

		// 1. Repository identity mismatch fails closed before fetching release metadata.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":999,"full_name":"owner/example","private":false}',
				),
			)
		);
		try {
			$provider->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected repository_identity_changed failure.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'repository_identity_changed', $failure->failure->reason );
		}

		// 2. Pre-2025 digest: null asset is admitted as digestless (Manual-only: trusted_digest_source/publication_immutable/provenance_verified all false).
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/example","private":false}',
				),
				array(
					'response' => array( 'code' => 200 ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
					'body'     => json_encode(
						array(
							'id'         => 9001,
							'tag_name'   => 'v1.2.3',
							'draft'      => false,
							'prerelease' => false,
							'immutable'  => true,
							'html_url'   => 'https://github.com/owner/example/releases/tag/v1.2.3',
							'assets'     => array(
								array(
									'id'     => 501,
									'name'   => 'example-1.2.3.zip',
									'state'  => 'uploaded',
									'size'   => 12345,
									'digest' => null,
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => self::COMMIT . "\n",
				),
			)
		);
		$digestless = $provider->resolve_release( $reference, '9001', 'v1.2.3' );
		self::assertNull( $digestless['artifact_sha256'] );
		self::assertFalse( $digestless['assurance_facts']['trusted_digest_source'] );
		self::assertFalse( $digestless['assurance_facts']['publication_immutable'] );
		self::assertFalse( $digestless['assurance_facts']['provenance_verified'] );

		// 3. Non-null malformed asset SHA-256 digest on GitHub still fails closed with digest_missing.
		foreach ( array( '', 'sha256:not-a-hash', 123 ) as $bad_digest ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					array(
						'response' => array( 'code' => 200 ),
						'body'     => '{"id":42,"full_name":"owner/example","private":false}',
					),
					array(
						'response' => array( 'code' => 200 ),
						// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
						'body'     => json_encode(
							array(
								'id'         => 9001,
								'tag_name'   => 'v1.2.3',
								'draft'      => false,
								'prerelease' => false,
								'immutable'  => false,
								'html_url'   => 'https://github.com/owner/example/releases/tag/v1.2.3',
								'assets'     => array(
									array(
										'id'     => 501,
										'name'   => 'example-1.2.3.zip',
										'state'  => 'uploaded',
										'size'   => 12345,
										'digest' => $bad_digest,
									),
								),
							),
							JSON_THROW_ON_ERROR
						),
					),
				)
			);
			try {
				$provider->resolve_release( $reference, '9001', 'v1.2.3' );
				self::fail( 'Expected digest_missing rejection for malformed non-null digest.' );
			} catch ( RepositoryReleaseRejected $rejection ) {
				self::assertSame( 'digest_missing', $rejection->primary_reason() );
			}
		}

		// 4. Oversized asset with malformed digest emits ordered package_archive_too_large + digest_missing before commit lookup.
		$capped = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 10_000
		);
		self::assertInstanceOf( GitHubProvider::class, $capped );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
				array(
					'response' => array( 'code' => 200 ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test encodes deterministic fixture payload.
					'body'     => json_encode(
						array(
							'id'         => 9001,
							'tag_name'   => 'v1.2.3',
							'draft'      => false,
							'prerelease' => false,
							'immutable'  => false,
							'html_url'   => 'https://github.com/owner/example/releases/tag/v1.2.3',
							'assets'     => array(
								array(
									'id'     => 501,
									'name'   => 'example-1.2.3.zip',
									'state'  => 'uploaded',
									'size'   => 12345,
									'digest' => 'sha256:malformed',
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
			)
		);
		try {
			$capped->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected ordered package_archive_too_large + digest_missing rejections.' );
		} catch ( RepositoryReleaseRejected $rejection ) {
			self::assertSame( array( 'package_archive_too_large', 'digest_missing' ), $rejection->reasons() );
		}

		// 5. GitHub SSO challenge emits github.sso_required source code on resolve_release and list_releases.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'x-github-sso' => 'required; url=https://github.com/orgs/owner/sso' ),
					'body'     => '{"message":"Resource protected by organization SAML enforcement."}',
				),
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'x-github-sso' => 'required; url=https://github.com/orgs/owner/sso' ),
					'body'     => '{"message":"Resource protected by organization SAML enforcement."}',
				),
			)
		);
		try {
			$provider->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected SSO permission_denied failure on resolve_release.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'permission_denied', $failure->failure->reason );
			self::assertSame( 'github.sso_required', $failure->failure->source_code );
		}
		try {
			$provider->list_releases( $reference );
			self::fail( 'Expected SSO permission_denied failure on list_releases.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'permission_denied', $failure->failure->reason );
			self::assertSame( 'github.sso_required', $failure->failure->source_code );
		}
	}

	public function test_release_404_commit_422_and_zip_asset_edge_cases(): void {
		$limit    = 50_000;
		$reads    = 0;
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static function () use ( &$limit, &$reads ): int {
				++$reads;
				return $limit;
			}
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertSame( 0, $reads, 'maximum_artifact_bytes callable must be evaluated lazily.' );
		$reference = new RepositoryReference( 'owner/example', '42', false, null );

		// 1. 404 on /releases/{id} after repo 200 throws ref_not_found (which Core bridges to release_unavailable -> release_invalid, not repository_not_found_or_no_access).
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
				array(
					'response' => array( 'code' => 404 ),
					'body'     => '{"message":"Not Found"}',
				),
			)
		);
		try {
			$provider->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected ref_not_found failure for absent release 404.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'ref_not_found', $failure->failure->reason );
			self::assertSame( 404, $failure->failure->http_status );
		}

		// 2. 422 on /commits/{tag} maps to ProviderFailure('ref_not_found', 422).
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
				array(
					'response' => array( 'code' => 200 ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test encodes deterministic fixture payload.
					'body'     => json_encode(
						array(
							'id'         => 9001,
							'tag_name'   => 'v1.2.3',
							'draft'      => false,
							'prerelease' => false,
							'immutable'  => true,
							'html_url'   => 'https://github.com/owner/example/releases/tag/v1.2.3',
							'assets'     => array(
								array(
									'id'     => 501,
									'name'   => 'example-1.2.3.zip',
									'state'  => 'uploaded',
									'size'   => 10_000,
									'digest' => 'sha256:' . str_repeat( 'a', 64 ),
								),
								array(
									'id'     => 502,
									'name'   => 'auxiliary notes (copy).zip',
									'state'  => 'uploaded',
									'size'   => 2_000,
									'digest' => null,
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
				array(
					'response' => array( 'code' => 422 ),
					'body'     => '{"message":"No commit found for SHA: v1.2.3"}',
				),
			)
		);
		try {
			$provider->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected ref_not_found failure for commit HTTP 422.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'ref_not_found', $failure->failure->reason );
			self::assertSame( 422, $failure->failure->http_status );
		}
		self::assertGreaterThan( 0, $reads );

		// 3. list_releases skips space-containing auxiliary .zip names, drops artifact_identity on malformed digest or oversized asset, and coerces non-bool immutable to false.
		$limit = 15_000;
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test encodes deterministic fixture payload.
					'body'     => json_encode(
						array(
							array(
								'id'           => 9101,
								'tag_name'     => 'v2.0.0',
								'draft'        => false,
								'prerelease'   => false,
								'immutable'    => 'invalid',
								'published_at' => '2026-12-01T00:00:00Z',
								'html_url'     => 'https://github.com/owner/example/releases/tag/v2.0.0',
								'assets'       => array(
									array(
										'id'     => 601,
										'name'   => 'example-2.0.0.zip',
										'state'  => 'uploaded',
										'size'   => 10_000,
										'digest' => 'sha256:malformed',
									),
									array(
										'id'     => 602,
										'name'   => 'extra notes (1).zip',
										'state'  => 'uploaded',
										'size'   => 500,
										'digest' => null,
									),
								),
							),
							array(
								'id'           => 9102,
								'tag_name'     => 'v2.0.1',
								'draft'        => false,
								'prerelease'   => false,
								'immutable'    => true,
								'published_at' => '2026-12-02T00:00:00Z',
								'html_url'     => 'https://github.com/owner/example/releases/tag/v2.0.1',
								'assets'       => array(
									array(
										'id'     => 603,
										'name'   => 'example-2.0.1.zip',
										'state'  => 'uploaded',
										'size'   => 20_000,
										'digest' => 'sha256:' . str_repeat( 'b', 64 ),
									),
								),
							),
						),
						JSON_THROW_ON_ERROR
					),
				),
			)
		);
		$listed = $provider->list_releases( $reference, array(), true );
		self::assertCount( 2, $listed['candidates'] );
		$first_candidate = $listed['candidates'][0];
		self::assertTrue( array_key_exists( 'publication_immutable', $first_candidate ) );
		self::assertFalse( $first_candidate['publication_immutable'] );
		self::assertArrayNotHasKey( 'provenance_verified', $first_candidate );
		self::assertSame( array( 'example-2.0.0.zip' ), $first_candidate['expected_asset_names'] ?? null );
		self::assertArrayNotHasKey( 'artifact_identity', $first_candidate );
		self::assertArrayNotHasKey( 'artifact_identity', $listed['candidates'][1] );

		// 4. Empty JSON object {} and non-object list elements fail closed with response_invalid; malformed draft/prerelease flags clear release_identity so Protocol 13 drops them as release_metadata_invalid.
		foreach ( array( '{}', '[123]' ) as $invalid_list_body ) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					array(
						'response' => array( 'code' => 200 ),
						'body'     => $invalid_list_body,
					),
				)
			);
			try {
				$provider->list_releases( $reference );
				self::fail( 'Expected response_invalid for invalid list payload: ' . $invalid_list_body );
			} catch ( ProviderRequestFailed $failure ) {
				self::assertSame( 'response_invalid', $failure->failure->reason );
			}
		}
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '[{"id":9103,"tag_name":"v2.0.2","draft":"yes","prerelease":"yes","immutable":true,"published_at":"2026-12-03T00:00:00Z","html_url":"https://github.com/owner/example/releases/tag/v2.0.2","assets":[]}]',
				),
			)
		);
		$malformed_flags = $provider->list_releases( $reference );
		self::assertCount( 1, $malformed_flags['candidates'] );
		self::assertSame( '', $malformed_flags['candidates'][0]['release_identity'] );

		// 5. Explicit missing credential on a public repo fails closed with credential_missing.
		$explicit_missing = new RepositoryReference( 'owner/example', '42', false, 'missing-profile' );
		try {
			$provider->list_releases( $explicit_missing );
			self::fail( 'Expected credential_missing when explicit credential is absent on public repo.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'credential_missing', $failure->failure->reason );
		}
	}

	public function test_list_releases_two_page_exhaustion_and_draft_or_tag_mismatch(): void {
		$provider  = $this->provider();
		$reference = new RepositoryReference( 'owner/example', '42', false, null );
		$make_page = static function ( int $offset ): string {
			$items = array();
			for ( $index = 0; $index < 20; ++$index ) {
				$id      = $offset + $index + 1;
				$items[] = array(
					'id'           => $id,
					'tag_name'     => 'v1.0.' . $id,
					'draft'        => false,
					'prerelease'   => false,
					'immutable'    => true,
					'published_at' => '2026-12-01T00:00:00Z',
					'html_url'     => 'https://github.com/owner/example/releases/tag/v1.0.' . $id,
					'assets'       => array(),
				);
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test encodes deterministic fixture payload.
			return json_encode( $items, JSON_THROW_ON_ERROR );
		};
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $make_page( 0 ),
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $make_page( 20 ),
				),
			)
		);
		$listed = $provider->list_releases( $reference );
		self::assertCount( 40, $listed['candidates'] );
		self::assertTrue( $listed['search_exhausted'] ?? false );

		// Draft release and tag mismatch rejections.
		foreach (
			array(
				array(
					'draft'    => true,
					'tag_name' => 'v1.2.3',
					'expected' => 'release_invalid',
				),
				array(
					'draft'    => false,
					'tag_name' => 'v9.9.9',
					'expected' => 'release_changed',
				),
			) as $case
		) {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array(
					array(
						'response' => array( 'code' => 200 ),
						'body'     => '{"id":42,"full_name":"owner/example","private":false,"default_branch":"main"}',
					),
					array(
						'response' => array( 'code' => 200 ),
						// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP unit test encodes deterministic fixture payload.
						'body'     => json_encode(
							array(
								'id'         => 9001,
								'tag_name'   => $case['tag_name'],
								'draft'      => $case['draft'],
								'prerelease' => false,
								'immutable'  => true,
								'html_url'   => 'https://github.com/owner/example/releases/tag/' . $case['tag_name'],
								'assets'     => array(),
							),
							JSON_THROW_ON_ERROR
						),
					),
				)
			);
			try {
				$provider->resolve_release( $reference, '9001', 'v1.2.3' );
				self::fail( 'Expected release rejection.' );
			} catch ( RepositoryReleaseRejected $rejection ) {
				self::assertSame( $case['expected'], $rejection->primary_reason() );
			}
		}
	}

	/** @param array<string, string> $secrets */
	private function provider( array $secrets = array() ): GitHubProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub( $secrets ),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}
}
