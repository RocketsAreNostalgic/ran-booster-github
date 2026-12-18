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
		self::assertSame( GitHubProvider::PACKAGE_VERSION, $extension->version );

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

	public function test_package_version_matches_release_please_manifest_and_annotation(): void {
		$package_root = dirname( __DIR__, 3 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local manifest parity assertion in unit tests.
		$manifest_json = file_get_contents( $package_root . '/.release-please-manifest.json' );
		self::assertIsString( $manifest_json );
		$manifest = json_decode( $manifest_json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $manifest );
		self::assertSame( $manifest['.'] ?? null, GitHubProvider::PACKAGE_VERSION );

		$validator = new \ReflectionMethod( GitHubProvider::class, 'validate_display_version' );
		self::assertSame( GitHubProvider::PACKAGE_VERSION, $validator->invoke( null, GitHubProvider::PACKAGE_VERSION ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source annotation parity assertion in unit tests.
		$provider_source = file_get_contents( $package_root . '/src/GitHubProvider.php' );
		self::assertIsString( $provider_source );
		self::assertStringContainsString(
			"public const PACKAGE_VERSION = '" . GitHubProvider::PACKAGE_VERSION . "'; // x-release-please-version",
			$provider_source
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_reports_package_version_without_consulting_composer_installed_versions(): void {
		self::assertFalse( class_exists( \Composer\InstalledVersions::class, false ) );

		$composer_requested = false;
		$loader             = static function ( string $class_name ) use ( &$composer_requested ): void {
			if ( \Composer\InstalledVersions::class === $class_name ) {
				$composer_requested = true;
			}
		};
		spl_autoload_register( $loader, true, true );
		try {
			$extension = $this->provider()->get_metadata()->extension;
			self::assertFalse( $composer_requested );
			self::assertFalse( class_exists( \Composer\InstalledVersions::class, false ) );
			self::assertInstanceOf( ExtensionMetadata::class, $extension );
			self::assertSame( GitHubProvider::PACKAGE_VERSION, $extension->version );
		} finally {
			spl_autoload_unregister( $loader );
		}
	}

	public function test_isolated_psr4_subprocess_without_composer_autoloader_reports_package_version(): void {
		$package_root = dirname( __DIR__, 3 );
		$bootstrap    = $package_root . '/tests/Booster/GitHub/bootstrap.php';
		$script       = <<<'PHP'
require $argv[1];
if ( class_exists( 'Composer\\InstalledVersions', false ) || class_exists( 'Composer\\InstalledVersions' ) ) {
	fwrite( STDERR, 'Unexpected Composer\\InstalledVersions class loaded.' . PHP_EOL );
	exit( 2 );
}
$provider = RAN\BoosterGitHubProvider\V1\GitHubProvider::create(
	new RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub(),
	new RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
	static fn (): bool => true,
	static fn (): int => 52_428_800
);
$version = $provider->get_metadata()->extension?->version;
if ( ! is_string( $version ) || '' === $version ) {
	fwrite( STDERR, 'Missing extension version.' . PHP_EOL );
	exit( 3 );
}
echo $version;
PHP;
		$descriptors  = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated PHP subprocess proves zero Composer runtime dependency.
		$process = proc_open(
			array( PHP_BINARY, '-r', $script, '--', $bootstrap ),
			$descriptors,
			$pipes,
			$package_root
		);
		self::assertIsResource( $process );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes subprocess pipes cleanly in unit test.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes subprocess pipes cleanly in unit test.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes subprocess pipes cleanly in unit test.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		self::assertSame( 0, $exit_code, 'Subprocess failed: ' . (string) $stderr );
		self::assertSame( GitHubProvider::PACKAGE_VERSION, $stdout );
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
