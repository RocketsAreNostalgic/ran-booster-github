<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\Extension\ExtensionMetadata;

final class GitHubProviderMetadataTest extends TestCase {

	public function test_git_hub_owns_its_credential_vocabulary(): void {
		$admin = $this->provider()->get_metadata()->admin;

		self::assertNotNull( $admin );
		self::assertSame(
			array( 'fine-grained', 'classic' ),
			array_map( static fn ( $kind ): string => $kind->code, $admin->credential_kinds )
		);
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

	/** @return iterable<string, array{mixed, ?string}> */
	public static function display_versions(): iterable {
		yield 'stable release' => array( '1.0.0', '1.0.0' );
		yield 'prefixed stable release' => array( 'v1.0.0', 'v1.0.0' );
		yield 'beta prerelease' => array( '1.0.0-beta.35', '1.0.0-beta.35' );
		yield 'prefixed beta prerelease' => array( 'v1.0.0-beta.35', 'v1.0.0-beta.35' );
		yield 'rc with build metadata' => array( '1.2.3-rc.1+build.4', '1.2.3-rc.1+build.4' );
		yield 'zero major minor patch' => array( '0.0.0', '0.0.0' );
		yield 'zero numeric prerelease' => array( '1.2.3-0', '1.2.3-0' );
		yield 'alphanumeric prerelease starting with zero' => array( '1.2.3-0a', '1.2.3-0a' );
		yield 'leading zero major' => array( '01.2.3', null );
		yield 'leading zero minor' => array( '1.02.3', null );
		yield 'leading zero patch' => array( '1.2.03', null );
		yield 'leading zero numeric prerelease' => array( '1.2.3-01', null );
		yield 'leading zero dotted numeric prerelease' => array( '1.2.3-beta.01', null );
		yield 'empty prerelease identifier' => array( '1.2.3-beta..1', null );
		yield 'trailing dot prerelease' => array( '1.2.3-beta.', null );
		yield 'empty build identifier' => array( '1.2.3+build..1', null );
		yield 'dev prerelease with build metadata' => array( '1.2.3-dev+123', null );
		yield 'uppercase dev prerelease with build metadata' => array( '1.2.3-DEV+123', null );
		yield 'plain dev prerelease' => array( '1.2.3-dev', null );
		yield 'dotted dev prerelease' => array( '1.2.3-beta.dev', null );
		yield 'dev-prefixed prerelease' => array( '1.2.3-dev.1', null );
		yield 'hyphenated dev suffix prerelease' => array( '1.2.3-beta.1-dev', null );
		yield 'composer dev branch' => array( 'dev-main', null );
		yield 'two-part version' => array( '1.2', null );
		yield 'overlong version' => array( '1.0.0-' . str_repeat( 'a', 75 ), null );
		yield 'null version' => array( null, null );
	}

	#[DataProvider( 'display_versions' )]
	public function test_display_version_validator_enforces_strict_semver_and_rejects_dev_builds( mixed $input, ?string $expected ): void {
		$validator = new \ReflectionMethod( GitHubProvider::class, 'validate_display_version' );

		self::assertSame( $expected, $validator->invoke( null, $input ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_throwing_composer_autoloader_does_not_prevent_provider_construction(): void {
		self::assertFalse( class_exists( \Composer\InstalledVersions::class, false ) );

		$autoloader_invoked = false;
		$loader             = static function ( string $class_name ) use ( &$autoloader_invoked ): void {
			if ( \Composer\InstalledVersions::class === $class_name ) {
				$autoloader_invoked = true;
				throw new \RuntimeException( 'broken-composer-autoloader' );
			}
		};
		spl_autoload_register( $loader, true, true );
		try {
			$extension = $this->provider()->get_metadata()->extension;
			self::assertTrue( $autoloader_invoked );
			self::assertInstanceOf( ExtensionMetadata::class, $extension );
			self::assertNull( $extension->version );
		} finally {
			spl_autoload_unregister( $loader );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_missing_or_throwing_installed_versions_lookup_falls_back_to_null_cleanly(): void {
		$can_get_vendors = new \ReflectionProperty( \Composer\InstalledVersions::class, 'canGetVendors' );
		$can_get_vendors->setValue( null, false );
		$root = array(
			'name'           => 'ran/test-host',
			'pretty_version' => '1.0.0',
			'version'        => '1.0.0.0',
			'reference'      => null,
			'type'           => 'project',
			'install_path'   => __DIR__,
			'aliases'        => array(),
			'dev'            => false,
		);

		// Missing package triggers OutOfBoundsException inside getPrettyVersion(); create() still succeeds with null.
		\Composer\InstalledVersions::reload(
			array(
				'root'     => $root,
				'versions' => array(),
			)
		);
		$missing_extension = $this->provider()->get_metadata()->extension;
		self::assertInstanceOf( ExtensionMetadata::class, $missing_extension );
		self::assertNull( $missing_extension->version );

		// Valid SemVer pretty version is surfaced cleanly.
		\Composer\InstalledVersions::reload(
			array(
				'root'     => $root,
				'versions' => array(
					'ran/booster-github-provider' => array(
						'pretty_version'  => '1.0.0-beta.35',
						'version'         => '1.0.0.0-beta35',
						'reference'       => null,
						'type'            => 'library',
						'install_path'    => __DIR__,
						'aliases'         => array(),
						'dev_requirement' => false,
					),
				),
			)
		);
		$valid_extension = $this->provider()->get_metadata()->extension;
		self::assertInstanceOf( ExtensionMetadata::class, $valid_extension );
		self::assertSame( '1.0.0-beta.35', $valid_extension->version );

		// Invalid dev-tagged pretty version yields null.
		\Composer\InstalledVersions::reload(
			array(
				'root'     => $root,
				'versions' => array(
					'ran/booster-github-provider' => array(
						'pretty_version'  => '1.2.3-dev+123',
						'version'         => '1.2.3.0-dev',
						'reference'       => null,
						'type'            => 'library',
						'install_path'    => __DIR__,
						'aliases'         => array(),
						'dev_requirement' => false,
					),
				),
			)
		);
		$dev_extension = $this->provider()->get_metadata()->extension;
		self::assertInstanceOf( ExtensionMetadata::class, $dev_extension );
		self::assertNull( $dev_extension->version );
	}

	private function provider(): GitHubProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);

		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}
}
