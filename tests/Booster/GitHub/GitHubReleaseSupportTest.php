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
			null,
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

		// 5. GitHub SSO challenge emits github.sso_required source code.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'x-github-sso' => 'required; url=https://github.com/orgs/owner/sso' ),
					'body'     => '{"message":"Resource protected by organization SAML enforcement."}',
				),
			)
		);
		try {
			$provider->resolve_release( $reference, '9001', 'v1.2.3' );
			self::fail( 'Expected SSO permission_denied failure.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'permission_denied', $failure->failure->reason );
			self::assertSame( 'github.sso_required', $failure->failure->source_code );
		}
	}

	/** @param array<string, string> $secrets */
	private function provider( array $secrets = array() ): GitHubProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub( $secrets ),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader()
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}
}
