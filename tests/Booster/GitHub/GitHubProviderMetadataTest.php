<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\Extension\ExtensionMetadata;

final class GitHubProviderMetadataTest extends TestCase {

	public function test_git_hub_owns_its_credential_vocabulary(): void {
		$admin = $this->provider()->get_metadata()->admin;

		self::assertNotNull( $admin );
		$classic      = $admin->get_credential_kind( 'classic' );
		$fine_grained = $admin->get_credential_kind( 'fine-grained' );

		self::assertNotNull( $classic );
		self::assertSame( 'Classic personal access token', $classic->label );
		self::assertSame( 'Classic PAT', $classic->short_label );
		self::assertNotNull( $fine_grained );
		self::assertSame( 'Fine-grained personal access token', $fine_grained->label );
		self::assertSame( 'Fine-grained PAT', $fine_grained->short_label );
	}

	public function test_git_hub_publishes_extension_metadata_and_releases_documentation_url(): void {
		$metadata  = $this->provider()->get_metadata();
		$extension = $metadata->extension;
		$setup     = $metadata->admin?->setup;

		self::assertInstanceOf( ExtensionMetadata::class, $extension );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github-provider', $extension->homepage_url );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github-provider/issues', $extension->support_url );
		self::assertSame( 'GitHub', $extension->short_label );
		self::assertSame( '0 0 16 16', $extension->icon_view_box );
		self::assertIsArray( $extension->icon_paths );
		self::assertCount( 1, $extension->icon_paths );
		self::assertIsString( $extension->icon_paths[0] );
		self::assertStringStartsWith( 'M8 0c4.42 0 8 3.58 8 8', $extension->icon_paths[0] );
		self::assertSame( '#24292f', $extension->primary_color );
		self::assertSame( '#57606a', $extension->secondary_color );
		// In a non-release dev checkout, version stays honestly null rather than leaking a branch/dev ref.
		if ( null !== $extension->version ) {
			self::assertMatchesRegularExpression( '/\Av?[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?\z/D', $extension->version );
		}

		self::assertNotNull( $setup );
		self::assertSame(
			'https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository',
			$setup->releases_documentation_url
		);
		self::assertSame(
			'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook',
			$setup->webhook_documentation_url
		);
		self::assertSame(
			'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries',
			$setup->delivery_documentation_url
		);
	}

	private function provider(): GitHubProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			new \stdClass()
		);

		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}
}
