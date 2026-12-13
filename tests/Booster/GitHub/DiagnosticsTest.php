<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\Diagnostics;
use RAN\BoosterGitHubProvider\V1\RepositoryBrowser;
use RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub\Support\RepositoryResolverSecretsStub;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderFailure;
use RuntimeException;

final class DiagnosticsTest extends TestCase {

	private const SECRET_CANARY = 'github_pat_diagnostic_canary_secret';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override requires this exact name.
	protected function setUp(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
	}

	public function test_missing_selections_return_stable_not_configured_results_without_calling_git_hub(): void {
		$browser = $this->browser();
		$request = new ProviderDiagnosticRequest();

		$results = ( new Diagnostics( $browser ) )->diagnose( $request );

		self::assertSame(
			array(
				array(
					'status'      => ProviderDiagnosticResult::NOT_CONFIGURED,
					'code'        => 'gh.credential.not_configured',
					'message'     => 'No GitHub credential was selected.',
					'remediation' => 'Select a credential to verify access to private repositories.',
				),
				array(
					'status'      => ProviderDiagnosticResult::NOT_CONFIGURED,
					'code'        => 'gh.repository.not_configured',
					'message'     => 'No GitHub repository was selected for the reachability check.',
					'remediation' => 'Select a repository to verify its visibility and scope.',
				),
			),
			array_map( static fn( ProviderDiagnosticResult $result ): array => $result->to_array(), $results )
		);
		self::assertSame( 0, $request->get_remote_calls() );
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, array{status: string, code: string, message: string, remediation: string}}>
	 */
	public static function credential_results(): iterable {
		yield 'accepted' => array(
			self::http_response( 200, array( 'login' => 'octocat' ) ),
			array(
				'status'      => ProviderDiagnosticResult::PASSED,
				'code'        => 'gh.credential.valid',
				'message'     => 'GitHub accepted the selected credential.',
				'remediation' => 'No action is needed.',
			),
		);
		yield 'rate limited' => array(
			self::http_response( 429, array( 'message' => 'API rate limit exceeded' ) ),
			array(
				'status'      => ProviderDiagnosticResult::WARNING,
				'code'        => 'gh.credential.rate_limited',
				'message'     => 'GitHub rate-limited credential validation.',
				'remediation' => 'Try the check again after the rate limit resets.',
			),
		);
		yield 'temporarily unavailable' => array(
			self::http_response( 500, array( 'message' => 'Internal Server Error' ) ),
			array(
				'status'      => ProviderDiagnosticResult::WARNING,
				'code'        => 'gh.credential.unavailable',
				'message'     => 'GitHub credential validation could not be completed.',
				'remediation' => 'Try again and check GitHub service status if the problem continues.',
			),
		);
		yield 'invalid response' => array(
			self::http_response( 200, array() ),
			array(
				'status'      => ProviderDiagnosticResult::WARNING,
				'code'        => 'gh.credential.unavailable',
				'message'     => 'GitHub credential validation could not be completed.',
				'remediation' => 'Try again and check GitHub service status if the problem continues.',
			),
		);
		yield 'rejected' => array(
			self::http_response( 401, array( 'message' => 'Bad credentials' ) ),
			array(
				'status'      => ProviderDiagnosticResult::FAILED,
				'code'        => 'gh.credential.invalid',
				'message'     => 'GitHub did not accept the selected credential.',
				'remediation' => 'Check the token, repository access, organisation approval, and expiry.',
			),
		);
	}

	/**
	 * @param array<string, mixed>   $response
	 * @param array<array-key,mixed> $expected
	 */
	#[DataProvider( 'credential_results' )]
	public function test_credential_results_keep_stable_status_code_and_operator_copy(
		array $response,
		array $expected
	): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $response ) );
		$request = new ProviderDiagnosticRequest(
			'diagnostic-profile',
			clock: static fn(): float => 100.0
		);

		$results = ( new Diagnostics( $this->browser() ) )->diagnose( $request );

		self::assertSame( $expected, $results[0]->to_array() );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 1, $requests );
		self::assertSame( 'https://api.github.com/user', $requests[0]['url'] );
		self::assertSame( 10.0, $requests[0]['arguments']['timeout'] );
		self::assertSame( 1, $request->get_remote_calls() );
	}

	/**
	 * @return iterable<string, array{int, array{status: string, code: string, message: string, remediation: string}}>
	 */
	public static function repository_results(): iterable {
		yield 'reachable' => array(
			200,
			array(
				'status'      => ProviderDiagnosticResult::PASSED,
				'code'        => 'gh.repository.reachable',
				'message'     => 'GitHub returned the selected repository.',
				'remediation' => 'No action is needed.',
			),
		);
		yield 'credential rejected' => array(
			401,
			array(
				'status'      => ProviderDiagnosticResult::FAILED,
				'code'        => 'gh.repository.credential_rejected',
				'message'     => 'GitHub rejected the selected credential.',
				'remediation' => 'Check the credential and its expiry.',
			),
		);
		yield 'permission denied' => array(
			403,
			array(
				'status'      => ProviderDiagnosticResult::FAILED,
				'code'        => 'gh.repository.denied',
				'message'     => 'GitHub denied access to the selected repository.',
				'remediation' => 'Check the token permissions and organisation approval.',
			),
		);
		yield 'not found' => array(
			404,
			array(
				'status'      => ProviderDiagnosticResult::FAILED,
				'code'        => 'gh.repository.not_found',
				'message'     => 'GitHub could not find the selected repository with this credential.',
				'remediation' => 'Check the repository name and credential repository access.',
			),
		);
		yield 'rate limited' => array(
			429,
			array(
				'status'      => ProviderDiagnosticResult::WARNING,
				'code'        => 'gh.repository.rate_limited',
				'message'     => 'GitHub rate-limited the repository check.',
				'remediation' => 'Try the check again after the rate limit resets.',
			),
		);
		foreach ( array( 400, 500, 502 ) as $code ) {
			yield 'unavailable ' . $code => array(
				$code,
				array(
					'status'      => ProviderDiagnosticResult::WARNING,
					'code'        => 'gh.repository.unavailable',
					'message'     => 'GitHub repository access could not be completed.',
					'remediation' => 'Try again and check GitHub service status if the problem continues.',
				),
			);
		}
	}

	/**
	 * @param array<array-key,mixed> $expected
	 */
	#[DataProvider( 'repository_results' )]
	public function test_repository_runtime_results_keep_stable_mapping_without_logging_raw_failure(
		int $status,
		array $expected
	): void {
		$body = 200 === $status
			? array(
				'id'             => 987654321,
				'full_name'      => 'RocketsAreNostalgic/ran-booster',
				'name'           => 'ran-booster',
				'private'        => false,
				'default_branch' => 'main',
			)
			: array( 'message' => self::SECRET_CANARY );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( self::http_response( $status, $body ) ) );

		$request = new ProviderDiagnosticRequest(
			null,
			'RocketsAreNostalgic/ran-booster',
			clock: static fn(): float => 100.0
		);

		$results = ( new Diagnostics( $this->browser() ) )->diagnose( $request );

		self::assertSame( $expected, $results[1]->to_array() );
		if ( in_array( $status, array( 400, 500, 502 ), true ) ) {
			self::assertNotNull( $results[1]->failure );
		}
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 1, $requests );
		self::assertSame( 'https://api.github.com/repos/RocketsAreNostalgic/ran-booster', $requests[0]['url'] );
		self::assertSame( 10.0, $requests[0]['arguments']['timeout'] );
		self::assertSame( 65536, $requests[0]['arguments']['limit_response_size'] );
		self::assertStringNotContainsString( self::SECRET_CANARY, implode( ' ', $results[1]->to_array() ) );
	}

	public function test_remote_call_budget_is_consumed_in_credential_then_repository_order(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( self::http_response( 200, array( 'login' => 'octocat' ) ) )
		);
		$request = new ProviderDiagnosticRequest( 'diagnostic-profile', 'owner/repository', 1 );

		$results = ( new Diagnostics( $this->browser() ) )->diagnose( $request );

		self::assertSame( 'gh.credential.valid', $results[0]->code );
		self::assertSame(
			array(
				'status'      => ProviderDiagnosticResult::WARNING,
				'code'        => 'gh.repository.budget_exhausted',
				'message'     => 'This GitHub check was not run because the diagnostic budget was exhausted.',
				'remediation' => 'Run diagnostics again after other provider requests have completed.',
			),
			$results[1]->to_array()
		);
		self::assertSame( 1, $request->get_remote_calls() );
		self::assertSame( 'remote_calls', $request->get_exhaustion_reason() );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 1, $requests );
		self::assertSame( 'https://api.github.com/user', $requests[0]['url'] );
	}

	public function test_expired_deadline_skips_both_checks_without_calling_git_hub(): void {
		$now     = 100.0;
		$request = new ProviderDiagnosticRequest(
			'diagnostic-profile',
			'owner/repository',
			clock: static function () use ( &$now ): float {
				return $now;
			}
		);
		$now     = 111.0;

		$results = ( new Diagnostics( $this->browser() ) )->diagnose( $request );

		self::assertSame( 'gh.credential.budget_exhausted', $results[0]->code );
		self::assertSame( 'gh.repository.budget_exhausted', $results[1]->code );
		self::assertSame( ProviderDiagnosticResult::WARNING, $results[0]->status );
		self::assertSame( ProviderDiagnosticResult::WARNING, $results[1]->status );
		self::assertSame( 0, $request->get_remote_calls() );
		self::assertSame( 'deadline', $request->get_exhaustion_reason() );
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_diagnostics_preserve_carried_provider_failure_retry_after_and_store_unavailable(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				self::http_response( 403, array( 'message' => 'secondary rate limit' ), array( 'retry-after' => '120' ) ),
				self::http_response( 429, array( 'message' => 'primary rate limit' ), array( 'retry-after' => '90' ) ),
			)
		);
		$request = new ProviderDiagnosticRequest(
			'diagnostic-profile',
			'RocketsAreNostalgic/ran-booster',
			clock: static fn (): float => 100.0
		);

		$results = ( new Diagnostics( $this->browser() ) )->diagnose( $request );

		self::assertSame( 'gh.credential.rate_limited', $results[0]->code );
		self::assertNotNull( $results[0]->failure );
		$cred_failure = ProviderFailure::carried( $results[0]->failure );
		self::assertNotNull( $cred_failure );
		self::assertSame( 'rate_limited_secondary', $cred_failure->reason );
		self::assertSame( 120, $cred_failure->retry_after );

		self::assertSame( 'gh.repository.rate_limited', $results[1]->code );
		self::assertNotNull( $results[1]->failure );
		$repo_failure = ProviderFailure::carried( $results[1]->failure );
		self::assertNotNull( $repo_failure );
		self::assertSame( 'rate_limited', $repo_failure->reason );
		self::assertSame( 90, $repo_failure->retry_after );

		// credential_store_unavailable is preserved in both credential and repository diagnostics.
		$broken_store  = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw new RuntimeException( 'sidecar-locked-canary' );
			}
		};
		$store_results = ( new Diagnostics( new RepositoryBrowser( $broken_store ) ) )->diagnose(
			new ProviderDiagnosticRequest( 'diagnostic-profile', 'RocketsAreNostalgic/ran-booster', clock: static fn (): float => 100.0 )
		);

		self::assertSame( ProviderDiagnosticResult::WARNING, $store_results[0]->status );
		self::assertSame( 'gh.credential.store_unavailable', $store_results[0]->code );
		self::assertNotNull( $store_results[0]->failure );
		self::assertSame( 'credential_store_unavailable', ProviderFailure::carried( $store_results[0]->failure )?->reason );

		self::assertSame( ProviderDiagnosticResult::WARNING, $store_results[1]->status );
		self::assertSame( 'gh.repository.credential_unavailable', $store_results[1]->code );
		self::assertNotNull( $store_results[1]->failure );
		self::assertSame( 'credential_store_unavailable', ProviderFailure::carried( $store_results[1]->failure )?->reason );
	}

	private function browser(): RepositoryBrowser {
		return new RepositoryBrowser(
			new RepositoryResolverSecretsStub( array( 'diagnostic-profile' => self::SECRET_CANARY ) )
		);
	}

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private static function http_response( int $status, array $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => $headers,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Controlled synthetic HTTP response fixture.
			'body'     => json_encode( $body, JSON_THROW_ON_ERROR ),
		);
	}
}
