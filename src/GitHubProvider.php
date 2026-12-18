<?php
/**
 * First-party GitHub repository provider implementing Booster Provider API 17.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use InvalidArgumentException;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser as RepositoryBrowserContract;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\RepositoryProvider\Support\ArchivePreparationFlow;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer as WebhookNormalizerContract;
use RAN\RepositoryProvider\WebhookRequest;
use RuntimeException;

/**
 * First-party GitHub repository provider implementing Booster Provider API 17
 * resolution, browsing, archive preparation, webhook normalization/management,
 * and Protocol 13 release listing and resolution capabilities.
 */
final class GitHubProvider implements RepositoryProvider, RepositoryPathInspector, CredentialValidator, RepositoryBrowserContract, RepositoryBranchLister, WebhookNormalizerContract, ProviderCredentialPolicySupplier, RepositoryWebhookLifecycle, RepositoryReleaseSupport {
	/** MIT Octicons `mark-github` 16x16 SVG path. */
	private const GITHUB_ICON_PATH         = 'M8 0c4.42 0 8 3.58 8 8a8.013 8.013 0 0 1-5.45 7.59c-.4.08-.55-.17-.55-.38 0-.27.01-1.13.01-2.2 0-.75-.25-1.23-.54-1.48 1.78-.2 3.65-.88 3.65-3.95 0-.88-.31-1.59-.82-2.15.08-.2.36-1.02-.08-2.12 0 0-.67-.22-2.2.82-.64-.18-1.32-.27-2-.27-.68 0-1.36.09-2 .27-1.53-1.03-2.2-.82-2.2-.82-.44 1.1-.16 1.92-.08 2.12-.51.56-.82 1.28-.82 2.15 0 3.06 1.86 3.75 3.64 3.95-.23.2-.44.55-.51 1.07-.46.21-1.61.55-2.33-.66-.15-.24-.6-.83-1.23-.82-.67.01-.27.38.01.53.34.19.73.9.82 1.13.16.45.68 1.31 2.69.94 0 .67.01 1.3.01 1.49 0 .21-.15.45-.55.38A7.995 7.995 0 0 1 0 8c0-4.42 3.58-8 8-8Z';
	private const RELEASE_LIST_MAX_PAGES   = 2;
	private const RELEASE_LIST_PAGE_SIZE   = 20;
	private const RELEASE_LIST_BYTES_LIMIT = 524288;
	private const RELEASE_RESPONSE_LIMIT   = 262144;
	private const COMMIT_RESPONSE_LIMIT    = 16384;

	private ProviderMetadata $metadata;
	private ProviderCredentialStore $credentials;
	private RepositoryBrowser $browser;
	private RepositoryWebhookClient $webhook_client;
	private WebhookNormalizer $webhooks;
	private Diagnostics $diagnostics;
	private CredentialPolicy $credential_policy;
	private ArchivePreparationFlow $archive_flow;

	/**
	 * @param (callable(): bool)|null $operation_guard        Optional operation liveness check; returning false aborts outbound calls.
	 * @param (callable(): int)|null  $maximum_artifact_bytes Optional lazy release ZIP byte ceiling for pre-download checks.
	 * @return self The factory constructs this concrete first-party provider.
	 */
	public static function create(
		ProviderCredentialStore $credentials,
		AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
		?callable $operation_guard = null,
		?callable $maximum_artifact_bytes = null
	): RepositoryProvider {
		$assert_operation = null === $operation_guard ? null : static function () use ( $operation_guard ): void {
			try {
				if ( true === $operation_guard() ) {
					return;
				}
			} catch ( \Throwable ) {
				throw new OperationRefused( 'GitHub provider operation is unavailable.' );
			}
			throw new OperationRefused( 'GitHub provider operation is unavailable.' );
		};

		$provider = new self(
			$credentials,
			new RepositoryBrowser( $credentials, $assert_operation ),
			new WebhookNormalizer( $delivery_evidence, $assert_operation ),
			new RepositoryWebhookClient( $assert_operation ),
			$assert_operation,
			null === $maximum_artifact_bytes ? null : Closure::fromCallable( $maximum_artifact_bytes )
		);
		if ( function_exists( 'add_filter' ) ) {
			( new GitHubDocumentation( $provider->get_metadata() ) )->register();
		}

		return $provider;
	}

	/** @param (Closure(): int)|null $maximum_artifact_bytes */
	private function __construct(
		ProviderCredentialStore $credentials,
		RepositoryBrowser $browser,
		WebhookNormalizer $webhooks,
		RepositoryWebhookClient $webhook_client,
		private ?Closure $assert_operation = null,
		private ?Closure $maximum_artifact_bytes = null
	) {
		$this->credentials       = $credentials;
		$this->browser           = $browser;
		$this->webhooks          = $webhooks;
		$this->webhook_client    = $webhook_client;
		$this->diagnostics       = new Diagnostics( $browser );
		$this->credential_policy = new CredentialPolicy();
		$this->archive_flow      = new ArchivePreparationFlow(
			resolve_repository_id: fn ( RepositoryReference $repository ): string => $this->browser->resolve_verified_repository_id(
				$repository->locator,
				(string) $repository->provider_repository_id,
				$repository->credential_id,
				$repository->private
			),
			resolve_branch_head: fn ( RepositoryReference $repository, string $branch ): string => $this->browser->current_branch_head(
				$repository->locator,
				$branch,
				$repository->credential_id,
				$repository->private
			),
			resolve_immutable_ref: fn ( RepositoryReference $repository, string $ref ): string => $this->browser->commit_ref(
				$repository->locator,
				$ref,
				$repository->credential_id,
				$repository->private
			),
			build_archive_url: fn ( RepositoryReference $repository, string $ref ): string => 'https://api.github.com/repos/'
				. $this->encode_repository_name( $repository->locator )
				. '/zipball/'
				. rawurlencode( $ref ),
			allowed_origins: array( GitHubHttpClient::ORIGIN ),
			build_authorizer: fn ( RepositoryReference $repository ): ?Closure => $this->archive_authorizer( $repository ),
			operation_allowed: $this->operation_allowed_callback(),
			credentials: $credentials,
			allowed_commit_lengths: array( 40 ),
			supports_historical: true
		);
		$this->metadata          = new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com/',
			'Owner',
			new ProviderAdminMetadata(
				CredentialPolicy::credential_kinds(),
				array(
					new WebhookScopeMetadata(
						'owner',
						'GitHub owner',
						true,
						'Owner',
						'organization-or-user',
						'Use this secret for repositories belonging to one organization or user.',
						true
					),
					new WebhookScopeMetadata(
						'repository',
						'GitHub repository',
						true,
						'Repository',
						'organization-or-user/repository',
						'Use this secret only for one repository.'
					),
				),
				new ProviderSetupMetadata(
					'Public repositories need no token. For private repository browsing and archive reads, prefer a fine-grained personal access token: choose the resource owner, select only the repositories this site needs, and set Repository permissions → Contents to Read-only (Metadata: Read-only is automatic). A fine-grained token is limited to one user or organisation, so select the project repositories once and use its saved Booster profile for the packages that need it. Booster does not change that GitHub repository selection. Webhook management needs more: classic tokens need admin:repo_hook (write:repo_hook cannot remove a webhook, and repo gives far more access than Booster needs); fine-grained tokens need Repository permissions → Webhooks: Read and write, which covers set-up through removal (read-only is not enough). Keep elevated webhook-management capabilities on a separate saved credential from ordinary read access where possible. A classic personal access token with repo scope is inherently broad and cannot be limited to selected repositories or read-only access. For organisation repositories, the token owner also needs repository access and any required SSO authorisation or organisation approval.',
					array(
						array(
							'label' => 'Create and manage GitHub personal access tokens',
							'url'   => 'https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens',
						),
						array(
							'label' => 'Required fine-grained token permissions',
							'url'   => 'https://docs.github.com/en/rest/authentication/permissions-required-for-fine-grained-personal-access-tokens',
						),
						array(
							'label' => 'Organisation token policies and approval',
							'url'   => 'https://docs.github.com/en/organizations/managing-programmatic-access-to-your-organization/setting-a-personal-access-token-policy-for-your-organization',
						),
					),
					'Repository Settings → Webhooks → Add webhook',
					'Just the push event',
					'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook',
					'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries',
					releases_documentation_url: 'https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository'
				),
				new ProviderNavigationPlacement(
					ProviderNavigationPlacement::GIT_HOST,
					100
				),
				'owner/repository'
			),
			archive_api_version: 2,
			extension: new ExtensionMetadata(
				version: self::installed_version(),
				homepage_url: 'https://github.com/RocketsAreNostalgic/ran-booster-github-provider',
				support_url: 'https://github.com/RocketsAreNostalgic/ran-booster-github-provider/issues',
				short_label: 'GitHub',
				icon_paths: array( self::GITHUB_ICON_PATH ),
				icon_view_box: '0 0 16 16',
				primary_color: '#24292f',
				secondary_color: '#57606a'
			)
		);
	}

	public function get_metadata(): ProviderMetadata {
		return $this->metadata;
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->diagnostics;
	}

	public function get_credential_policy(): ProviderCredentialPolicy {
		return $this->credential_policy;
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->webhooks->get_webhook_policy();
	}

	public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
		return $this->webhooks->diagnose_webhook_readiness();
	}

	public function validate_credential( string $credential_id ): CredentialValidationResult {
		return $this->browser->validate_credential( $credential_id );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		return $this->browser->browse( $request );
	}

	public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
		$this->assert_operation?->__invoke();

		return $this->browser->list_branches( $request );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->browser->repository( $request->locator, $request->credential_id );
	}

	/**
	 * Resolve a repository-bound immutable archive URL and attach a pre-install verifier that re-checks permanent repository identity.
	 *
	 * @throws RuntimeException      When repository identity or request inputs are invalid, or the operation guard aborts.
	 * @throws StaleDeployment       When the expected branch head or selected commit no longer matches.
	 * @throws ProviderRequestFailed When repository identity changed or GitHub could not be read.
	 */
	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->archive_flow->prepare( $request );
	}

	public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
		return $this->browser->path_exists(
			$repository->locator,
			$ref,
			$path,
			$repository->credential_id,
			$repository->private
		);
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		return $this->webhooks->normalize_webhook( $request );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		if ( ! $this->is_valid_repository_locator( $repository->locator ) ) {
			return '';
		}

		return 'https://github.com/' . $this->encode_repository_name( $repository->locator );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		$update_uri = $this->expected_update_uri( $repository );
		if ( '' === $update_uri || '' === $tag || strlen( $tag ) > 100 ) {
			return '';
		}

		return $update_uri . '/releases/tag/' . rawurlencode( $tag );
	}

	/**
	 * List GitHub releases in Protocol 13 page shape without downloading archives.
	 *
	 * @throws InvalidArgumentException When repository locator or identity configuration is invalid.
	 * @throws ProviderRequestFailed    When credentials, permissions, rate limits, or transport fail.
	 */
	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		$this->assert_operation?->__invoke();
		$encoded = GitHubRepositoryIdentity::encode_repository( $repository->locator );
		if ( null === $encoded ) {
			throw new InvalidArgumentException( 'The GitHub repository locator is invalid.' );
		}

		$token            = $this->release_token( $repository );
		$client           = $this->release_http_client();
		$base_headers     = null !== $token ? array( 'Authorization' => 'Bearer ' . $token ) : array();
		$candidates       = array();
		$response_bytes   = 0;
		$search_exhausted = false;
		$next_conditional = array(
			'etag'          => null,
			'last_modified' => null,
		);
		$rate_limit       = array(
			'limited'     => false,
			'remaining'   => null,
			'reset_at'    => null,
			'retry_after' => null,
		);

		for ( $page = 1; $page <= self::RELEASE_LIST_MAX_PAGES; ++$page ) {
			$headers = $base_headers;
			if ( 1 === $page ) {
				if ( is_string( $conditional['etag'] ?? null ) && '' !== $conditional['etag'] ) {
					$headers['If-None-Match'] = $conditional['etag'];
				}
				if ( is_string( $conditional['last_modified'] ?? null ) && '' !== $conditional['last_modified'] ) {
					$headers['If-Modified-Since'] = $conditional['last_modified'];
				}
			}

			$remaining_bytes = self::RELEASE_LIST_BYTES_LIMIT - $response_bytes;
			$url             = GitHubHttpClient::ORIGIN
				. '/repos/' . $encoded . '/releases?per_page=' . self::RELEASE_LIST_PAGE_SIZE . '&page=' . $page;
			$result          = $this->send_release_conditional_json(
				$client,
				$url,
				$headers,
				min( self::RELEASE_RESPONSE_LIMIT, max( 1, $remaining_bytes ) )
			);

			if ( 1 === $page ) {
				$next_conditional = self::extract_conditional( $result['response'] );
			}
			$rate_limit = self::extract_rate_limit( $result['response'], $result['status'] );

			if ( 1 === $page && $result['not_modified'] ) {
				return array(
					'candidates'       => array(),
					'not_modified'     => true,
					'search_exhausted' => false,
					'conditional'      => $next_conditional,
					'rate_limit'       => $rate_limit,
				);
			}

			$response_bytes += strlen( $result['body'] );
			if ( $response_bytes > self::RELEASE_LIST_BYTES_LIMIT ) {
				throw new ProviderRequestFailed( new ProviderFailure( 'response_too_large' ) );
			}

			$decoded = is_array( $result['data'] ) ? $result['data'] : array();
			foreach ( $decoded as $release ) {
				if ( ! is_array( $release ) || array_is_list( $release ) ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
				}
				$candidates[] = $this->format_listed_release( $release, $asset_binding );
			}

			$page_full = self::RELEASE_LIST_PAGE_SIZE === count( $decoded );
			if ( ! $page_full ) {
				break;
			}
			if ( self::RELEASE_LIST_MAX_PAGES === $page ) {
				$search_exhausted = true;
			}
		}

		return array(
			'candidates'       => $candidates,
			'not_modified'     => false,
			'search_exhausted' => $search_exhausted,
			'conditional'      => $next_conditional,
			'rate_limit'       => $rate_limit,
		);
	}

	/**
	 * Resolve one exact GitHub release into Protocol 13 descriptor and Hop-1 download shape.
	 *
	 * @throws InvalidArgumentException  When repository locator or stable repository identity is invalid.
	 * @throws RepositoryReleaseRejected When the release or ZIP asset is missing, invalid, draft, mismatched, or lacks a digest.
	 * @throws ProviderRequestFailed     When repository identity changed, credentials fail, or GitHub cannot be read.
	 */
	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		$this->assert_operation?->__invoke();
		$encoded       = GitHubRepositoryIdentity::encode_repository( $repository->locator );
		$expected_repo = self::canonical_decimal( $repository->provider_repository_id );
		if ( null === $encoded || null === $expected_repo ) {
			throw new InvalidArgumentException( 'The GitHub repository configuration is invalid.' );
		}
		$release_id = self::canonical_decimal( $provider_release_id );
		if ( null === $release_id ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		$token        = $this->release_token( $repository );
		$client       = $this->release_http_client();
		$auth_headers = null !== $token ? array( 'Authorization' => 'Bearer ' . $token ) : array();

		// 1. Verify permanent repository identity before trusting release metadata.
		$repo_response = $this->send_release_json(
			$client,
			GitHubHttpClient::ORIGIN . '/repos/' . $encoded,
			$auth_headers,
			self::RELEASE_RESPONSE_LIMIT
		);
		$actual_repo   = self::canonical_decimal( $repo_response['data']['id'] ?? null );
		if ( null === $actual_repo ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
		if ( ! hash_equals( $expected_repo, $actual_repo ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed' ) );
		}

		// 2. Fetch the exact release record (Step 1 already confirmed repository access, so 404/410 means the release is absent).
		$release_response = $this->send_release_json(
			$client,
			GitHubHttpClient::ORIGIN . '/repos/' . $encoded . '/releases/' . $release_id,
			$auth_headers,
			self::RELEASE_RESPONSE_LIMIT,
			not_found_reason: 'ref_not_found'
		);
		$release          = $release_response['data'];
		$fetched_id       = self::canonical_decimal( $release['id'] ?? null );
		if (
			null === $fetched_id
			|| ! hash_equals( $release_id, $fetched_id )
			|| ! is_bool( $release['draft'] ?? null )
			|| ! is_bool( $release['prerelease'] ?? null )
			|| ! is_bool( $release['immutable'] ?? null )
			|| ! is_string( $release['tag_name'] ?? null )
			|| '' === $release['tag_name']
			|| ! is_string( $release['html_url'] ?? null )
			|| '' === $release['html_url']
		) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}
		if ( $release['draft'] ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		$tag = $release['tag_name'];
		if ( null !== $expected_tag && ! hash_equals( $expected_tag, $tag ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_changed' );
		}

		// 3. Validate single uploaded ZIP asset and GitHub SHA-256 digest.
		$asset = $this->resolve_zip_asset( $release['assets'] ?? null );

		// 4. Resolve exact 40-hex commit SHA for the release tag.
		$commit_headers           = $auth_headers;
		$commit_headers['Accept'] = 'application/vnd.github.sha';
		$commit_result            = $this->send_release_raw(
			$client,
			GitHubHttpClient::ORIGIN . '/repos/' . $encoded . '/commits/' . rawurlencode( $tag ),
			$commit_headers,
			self::COMMIT_RESPONSE_LIMIT
		);
		$commit_sha               = strtolower( trim( $commit_result['body'] ) );
		if ( 1 !== preg_match( '/\A[a-f0-9]{40}\z/D', $commit_sha ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		$immutable  = $release['immutable'];
		$has_digest = null !== $asset['sha256'];
		$download   = array(
			'url'             => GitHubHttpClient::ORIGIN . '/repos/' . $encoded . '/releases/assets/' . $asset['identity'],
			'allowed_origins' => array( GitHubHttpClient::ORIGIN ),
			'headers'         => array( 'Accept' => 'application/octet-stream' ),
		);
		$authorize  = $this->release_download_authorizer( $repository );
		if ( null !== $authorize ) {
			$download['authorize'] = $authorize;
		}

		return array(
			'repository_identity' => $actual_repo,
			'release_identity'    => $fetched_id,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => $release['prerelease'],
			'details_url'         => $release['html_url'],
			'commit_identity'     => $commit_sha,
			'artifact_filename'   => $asset['name'],
			'artifact_identity'   => $asset['identity'],
			'artifact_size'       => $asset['size'],
			'artifact_sha256'     => $asset['sha256'],
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => $has_digest && $immutable,
				'publication_immutable'         => $has_digest && $immutable,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => $has_digest,
			),
			'download'            => $download,
		);
	}

	public function upsert(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id,
		#[\SensitiveParameter] string $signing_secret
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->upsert( $repository_id, $repository, $callback_url, $credential['secret'], $signing_secret, $credential['kind'] );
	}

	public function check(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->check( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	public function ping(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->ping( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	public function delete(
		string $repository_id,
		string $repository,
		string $callback_url,
		?string $credential_profile_id
	): RepositoryWebhookOperationResult {
		$this->assert_repository_id( $repository_id );
		$credential = $this->webhook_credential( $credential_profile_id );
		if ( $credential instanceof RepositoryWebhookOperationResult ) {
			return $credential;
		}

		return $this->webhook_client->delete( $repository_id, $repository, $callback_url, $credential['secret'], $credential['kind'] );
	}

	/** @return (Closure(): bool)|null */
	private function operation_allowed_callback(): ?Closure {
		$assert = $this->assert_operation;

		return null === $assert ? null : static function () use ( $assert ): bool {
			$assert();
			return true;
		};
	}

	private function release_http_client(): BoundedHttpClient {
		return GitHubHttpClient::bounded_client(
			operation_allowed: $this->operation_allowed_callback(),
			max_response_bytes: self::RELEASE_RESPONSE_LIMIT,
			default_timeout: 15.0,
			transport: static function ( string $method, string $url, #[\SensitiveParameter] array $arguments ): mixed {
				$arguments['method'] = $method;
				if ( 'GET' === $method && ( function_exists( __NAMESPACE__ . '\\wp_remote_get' ) || function_exists( 'wp_remote_get' ) ) ) {
					return wp_remote_get( $url, $arguments );
				}

				return wp_remote_request( $url, $arguments );
			}
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, not_modified: bool, data: array<array-key, mixed>|null, response: array<string, mixed>, body: string}
	 */
	private function send_release_conditional_json(
		BoundedHttpClient $client,
		string $url,
		#[\SensitiveParameter] array $headers,
		int $max_bytes
	): array {
		$result = $client->request( 'GET', $url, $headers, null, 15.0, $max_bytes );
		if ( 304 === $result['status'] ) {
			return array(
				'status'       => 304,
				'not_modified' => true,
				'data'         => null,
				'response'     => $result['response'],
				'body'         => '',
			);
		}
		$failure = BoundedHttpClient::classify_http_failure( $result['status'], $result['response'], 'repository_not_found_or_no_access' );
		if ( null !== $failure ) {
			if ( 'permission_denied' === $failure->reason && GitHubHttpClient::is_sso_required_response( $result['response'], $result['status'] ) ) {
				$failure = new ProviderFailure( 'permission_denied', 403, source_code: 'github.sso_required' );
			}
			throw new ProviderRequestFailed( $failure );
		}
		if ( ! str_starts_with( ltrim( $result['body'] ), '[' ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}
		$decoded = json_decode( $result['body'], true, 512, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		return array(
			'status'       => $result['status'],
			'not_modified' => false,
			'data'         => $decoded,
			'response'     => $result['response'],
			'body'         => $result['body'],
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, data: array<array-key, mixed>, response: array<string, mixed>, body: string}
	 */
	private function send_release_json(
		BoundedHttpClient $client,
		string $url,
		#[\SensitiveParameter] array $headers,
		int $max_bytes,
		string $not_found_reason = 'repository_not_found_or_no_access'
	): array {
		$result  = $client->request( 'GET', $url, $headers, null, 15.0, $max_bytes );
		$failure = BoundedHttpClient::classify_http_failure( $result['status'], $result['response'], $not_found_reason );
		if ( null !== $failure ) {
			if ( 'permission_denied' === $failure->reason && GitHubHttpClient::is_sso_required_response( $result['response'], $result['status'] ) ) {
				$failure = new ProviderFailure( 'permission_denied', 403, source_code: 'github.sso_required' );
			}
			throw new ProviderRequestFailed( $failure );
		}
		$decoded = json_decode( $result['body'], true, 512, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		return array(
			'status'   => $result['status'],
			'data'     => $decoded,
			'response' => $result['response'],
			'body'     => $result['body'],
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, body: string, response: array<string, mixed>}
	 */
	private function send_release_raw(
		BoundedHttpClient $client,
		string $url,
		#[\SensitiveParameter] array $headers,
		int $max_bytes
	): array {
		$result = $client->request( 'GET', $url, $headers, null, 15.0, $max_bytes );
		if ( 422 === $result['status'] ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found', 422 ) );
		}
		$failure = BoundedHttpClient::classify_http_failure( $result['status'], $result['response'], 'ref_not_found' );
		if ( null !== $failure ) {
			if ( 'permission_denied' === $failure->reason && GitHubHttpClient::is_sso_required_response( $result['response'], $result['status'] ) ) {
				$failure = new ProviderFailure( 'permission_denied', 403, source_code: 'github.sso_required' );
			}
			throw new ProviderRequestFailed( $failure );
		}

		return $result;
	}

	/**
	 * @param array<array-key, mixed> $release
	 * @return array{
	 *   release_identity: string,
	 *   tag: string,
	 *   draft: bool,
	 *   prerelease: bool,
	 *   publication_immutable: ?bool,
	 *   provenance_verified: ?bool,
	 *   published_at: string,
	 *   details_url: string,
	 *   expected_asset_names: list<string>,
	 *   artifact_identity?: string,
	 *   artifact_sha256?: string
	 * }
	 */
	private function format_listed_release( array $release, bool $asset_binding ): array {
		$immutable   = is_bool( $release['immutable'] ?? null ) ? $release['immutable'] : null;
		$asset_names = array();
		$zip_assets  = array();
		if ( is_array( $release['assets'] ?? null ) && array_is_list( $release['assets'] ) ) {
			foreach ( $release['assets'] as $asset ) {
				if ( ! is_array( $asset ) || ! is_string( $asset['name'] ?? null ) || ! self::valid_zip_name( $asset['name'] ) ) {
					continue;
				}
				$asset_names[] = $asset['name'];
				$zip_assets[]  = $asset;
			}
		}

		$single_asset = 1 === count( $zip_assets ) ? $zip_assets[0] : null;
		$single_sha   = null;
		$bad_digest   = false;
		if ( is_array( $single_asset ) ) {
			$raw_digest = $single_asset['digest'] ?? null;
			if ( null !== $raw_digest ) {
				$digest = is_string( $raw_digest ) ? strtolower( $raw_digest ) : '';
				if ( 1 === preg_match( '/\Asha256:([a-f0-9]{64})\z/D', $digest, $match ) ) {
					$single_sha = $match[1];
				} else {
					$bad_digest = true;
				}
			}
		}
		$effective_immutable = null === $immutable
			? null
			: ( $immutable && ( ! is_array( $single_asset ) || null !== $single_sha ) );

		$flags_valid = is_bool( $release['draft'] ?? null ) && is_bool( $release['prerelease'] ?? null );
		$candidate   = array(
			'release_identity'      => $flags_valid ? ( self::canonical_decimal( $release['id'] ?? null ) ?? '' ) : '',
			'tag'                   => is_string( $release['tag_name'] ?? null ) ? $release['tag_name'] : '',
			'draft'                 => is_bool( $release['draft'] ?? null ) ? $release['draft'] : false,
			'prerelease'            => is_bool( $release['prerelease'] ?? null ) ? $release['prerelease'] : false,
			'publication_immutable' => $effective_immutable,
			'provenance_verified'   => $effective_immutable,
			'published_at'          => is_string( $release['published_at'] ?? null ) ? $release['published_at'] : '',
			'details_url'           => is_string( $release['html_url'] ?? null ) ? $release['html_url'] : '',
			'expected_asset_names'  => array_slice( $asset_names, 0, 2 ),
		);
		if ( $asset_binding && is_array( $single_asset ) && ! $bad_digest ) {
			$asset_id  = self::canonical_decimal( $single_asset['id'] ?? null );
			$size      = is_int( $single_asset['size'] ?? null ) && $single_asset['size'] > 0 ? $single_asset['size'] : null;
			$max_bytes = null !== $this->maximum_artifact_bytes ? ( $this->maximum_artifact_bytes )() : null;
			$size_ok   = null !== $size && ( ! is_int( $max_bytes ) || $max_bytes <= 0 || $size <= $max_bytes );
			if ( null !== $asset_id && $size_ok && 'uploaded' === ( $single_asset['state'] ?? null ) ) {
				$candidate['artifact_identity'] = $asset_id;
				if ( null !== $single_sha ) {
					$candidate['artifact_sha256'] = $single_sha;
				}
			}
		}

		return $candidate;
	}

	/**
	 * @return array{identity: string, name: string, size: int, sha256: ?string}
	 */
	private function resolve_zip_asset( mixed $assets ): array {
		if ( ! is_array( $assets ) || ! array_is_list( $assets ) ) {
			throw RepositoryReleaseRejected::for_reason( 'package_asset_missing' );
		}

		$matches = array();
		foreach ( $assets as $asset ) {
			if ( is_array( $asset ) && is_string( $asset['name'] ?? null ) && self::valid_zip_name( $asset['name'] ) ) {
				$matches[] = $asset;
			}
		}
		if ( 1 !== count( $matches ) ) {
			throw RepositoryReleaseRejected::for_reason( array() === $matches ? 'package_asset_missing' : 'package_asset_ambiguous' );
		}

		$asset      = $matches[0];
		$identity   = self::canonical_decimal( $asset['id'] ?? null );
		$size       = is_int( $asset['size'] ?? null ) && $asset['size'] > 0 ? $asset['size'] : null;
		$raw_digest = $asset['digest'] ?? null;
		$sha256     = null;
		$bad_digest = false;
		if ( null !== $raw_digest ) {
			$digest = is_string( $raw_digest ) ? strtolower( $raw_digest ) : '';
			if ( 1 === preg_match( '/\Asha256:([a-f0-9]{64})\z/D', $digest, $digest_match ) ) {
				$sha256 = $digest_match[1];
			} else {
				$bad_digest = true;
			}
		}

		$failures  = array();
		$max_bytes = null !== $this->maximum_artifact_bytes ? ( $this->maximum_artifact_bytes )() : null;
		if ( null === $identity || null === $size ) {
			$failures[] = new ProviderFailure( 'release_invalid' );
		} elseif ( is_int( $max_bytes ) && $max_bytes > 0 && $size > $max_bytes ) {
			$failures[] = new ProviderFailure( 'package_archive_too_large' );
		}
		if ( 'uploaded' !== ( $asset['state'] ?? null ) ) {
			$failures[] = new ProviderFailure( 'package_asset_missing' );
		}
		if ( $bad_digest ) {
			$failures[] = new ProviderFailure( 'digest_missing' );
		}
		if ( array() !== $failures || null === $identity || null === $size ) {
			throw RepositoryReleaseRejected::from_failures(
				array() !== $failures ? $failures : array( new ProviderFailure( 'release_invalid' ) )
			);
		}

		return array(
			'identity' => $identity,
			'name'     => $asset['name'],
			'size'     => $size,
			'sha256'   => $sha256,
		);
	}

	private function release_token( RepositoryReference $repository ): ?string {
		if ( ! $repository->private && null === $repository->credential_id ) {
			return null;
		}

		$this->assert_operation?->__invoke();
		try {
			$credential = $this->credentials->credential_material( $repository->credential_id );
		} catch ( \Throwable ) {
			$this->assert_operation?->__invoke();
			throw new ProviderRequestFailed( new ProviderFailure( 'credential_store_unavailable' ) );
		}
		$this->assert_operation?->__invoke();

		$token = is_array( $credential ) && is_string( $credential['secret'] ?? null ) ? trim( $credential['secret'] ) : '';
		if ( '' === $token ) {
			throw new ProviderRequestFailed( new ProviderFailure( null === $credential ? 'credential_missing' : 'credential_format_invalid' ) );
		}
		if ( strlen( $token ) > 512 || 1 !== preg_match( '/\A[\x21-\x7e]+\z/D', $token ) ) {
			throw new ProviderRequestFailed( new ProviderFailure( 'credential_format_invalid' ) );
		}

		return $token;
	}

	/**
	 * Build a Hop-1 download authorization closure for Protocol 13 release asset downloads.
	 *
	 * @return (Closure(string): array<string, string>)|null
	 */
	private function release_download_authorizer( RepositoryReference $repository ): ?Closure {
		if ( ! $repository->private && null === $repository->credential_id ) {
			return null;
		}

		$credential_id = $repository->credential_id;
		if ( null === $credential_id ) {
			$this->assert_operation?->__invoke();
			try {
				$material = $this->credentials->credential_material( null );
			} catch ( \Throwable ) {
				$this->assert_operation?->__invoke();
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_store_unavailable' ) );
			}
			$this->assert_operation?->__invoke();
			$resolved_id = is_array( $material ) && is_string( $material['id'] ?? null ) && '' !== $material['id']
				? $material['id']
				: null;
			if ( null !== $this->assert_operation && null === $resolved_id ) {
				throw new ProviderRequestFailed( new ProviderFailure( null === $material ? 'credential_missing' : 'credential_format_invalid' ) );
			}
			$credential_id = $resolved_id;
		}

		return function ( #[\SensitiveParameter] string $url ) use ( $credential_id, $repository ): array {
			unset( $url );
			$this->assert_operation?->__invoke();
			$ref   = new RepositoryReference( $repository->locator, $repository->provider_repository_id, $repository->private, $credential_id );
			$token = $this->release_token( $ref );

			return array(
				'Authorization' => 'Bearer ' . (string) $token,
			);
		};
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array{etag: ?string, last_modified: ?string}
	 */
	private static function extract_conditional( array $response ): array {
		$etag          = trim( GitHubHttpClient::response_header( $response, 'etag' ) );
		$last_modified = trim( GitHubHttpClient::response_header( $response, 'last-modified' ) );

		return array(
			'etag'          => '' !== $etag ? $etag : null,
			'last_modified' => '' !== $last_modified ? $last_modified : null,
		);
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int}
	 */
	private static function extract_rate_limit( array $response, int $status ): array {
		$remaining_raw = trim( GitHubHttpClient::response_header( $response, 'x-ratelimit-remaining' ) );
		$remaining     = 1 === preg_match( '/\A[0-9]+\z/D', $remaining_raw ) ? (int) $remaining_raw : null;

		return array(
			'limited'     => GitHubHttpClient::is_rate_limited_response( $response, $status ),
			'remaining'   => $remaining,
			'reset_at'    => GitHubHttpClient::rate_limit_reset_at( $response ),
			'retry_after' => GitHubHttpClient::rate_limit_retry_after( $response ),
		);
	}

	private static function valid_zip_name( string $name ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,215}\.zip\z/Di', $name );
	}

	private static function canonical_decimal( mixed $value ): ?string {
		if ( is_int( $value ) && $value > 0 ) {
			return (string) $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $value ) ) {
			return $value;
		}

		return null;
	}

	/**
	 * Resolve a saved GitHub credential for webhook management without throwing pre-HTTP
	 * exceptions that Core would classify as ambiguous remote outcomes.
	 *
	 * @return RepositoryWebhookOperationResult|array{secret:string,kind:?string}
	 */
	private function webhook_credential( ?string $credential_profile_id ): RepositoryWebhookOperationResult|array {
		$credential_profile_id = null === $credential_profile_id ? null : trim( $credential_profile_id );
		if ( null === $credential_profile_id || '' === $credential_profile_id ) {
			return $this->pre_http_webhook_failure( 'invalid_token', 'Choose a saved GitHub credential.' );
		}

		$this->assert_operation?->__invoke();
		try {
			$material = $this->credentials->credential_material( $credential_profile_id );
		} catch ( \Throwable ) {
			$this->assert_operation?->__invoke();
			return $this->pre_http_webhook_failure(
				'credential_store_unavailable',
				'Booster could not read the saved GitHub credential. Nothing was changed on GitHub.'
			);
		}
		$this->assert_operation?->__invoke();

		$secret = is_array( $material ) && is_string( $material['secret'] ?? null ) ? trim( $material['secret'] ) : '';
		if ( '' === $secret ) {
			return $this->pre_http_webhook_failure(
				null === $material ? 'credential_missing' : 'credential_format_invalid',
				'The selected GitHub credential is unavailable. Nothing was changed on GitHub.'
			);
		}

		$kind = is_string( $material['kind'] ?? null ) ? strtolower( trim( $material['kind'] ) ) : null;
		if ( ! in_array( $kind, array( 'classic', 'fine-grained' ), true ) ) {
			$kind = null;
		}

		return array(
			'secret' => $secret,
			'kind'   => $kind,
		);
	}

	private function pre_http_webhook_failure( string $code, string $remediation ): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult(
			'failed',
			$code,
			gmdate( 'Y-m-d\TH:i:s\Z' ),
			null,
			array(
				'endpoint'     => 'unknown',
				'events'       => 'unknown',
				'content_type' => 'unknown',
				'active'       => 'unknown',
			),
			'unknown',
			$remediation
		);
	}

	private function credential( ?string $credential_profile_id ): string {
		$credential_profile_id = null === $credential_profile_id ? null : trim( $credential_profile_id );
		if ( null === $credential_profile_id || '' === $credential_profile_id ) {
			throw new RuntimeException( 'Choose a saved GitHub credential.', 400 );
		}

		$this->assert_operation?->__invoke();
		$material = $this->credentials->credential_material( $credential_profile_id );
		$this->assert_operation?->__invoke();
		$secret = is_array( $material ) && is_string( $material['secret'] ?? null ) ? trim( $material['secret'] ) : '';
		if ( '' === $secret ) {
			throw new RuntimeException( 'The selected GitHub credential is unavailable.', 400 );
		}

		return $secret;
	}

	private function assert_repository_id( string $repository_id ): void {
		if ( '' === trim( $repository_id ) || strlen( $repository_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository_id ) ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
	}

	private function is_valid_repository_locator( string $locator ): bool {
		return GitHubRepositoryIdentity::is_valid_repository( $locator );
	}

	private function encode_repository_name( string $full_name ): string {
		$encoded = GitHubRepositoryIdentity::encode_repository( $full_name );
		if ( null === $encoded ) {
			throw new RuntimeException( 'GitHub repository names must use the owner/repository form.' );
		}

		return $encoded;
	}

	private function archive_authorizer( RepositoryReference $repository ): ?Closure {
		if ( ! $repository->private && null === $repository->credential_id ) {
			return null;
		}

		$credential_id = $repository->credential_id;
		$this->assert_operation?->__invoke();
		$credential = $this->credentials->credential_material( $credential_id );
		$this->assert_operation?->__invoke();
		$token = is_array( $credential ) ? ( $credential['secret'] ?? '' ) : '';

		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			if ( null !== $credential_id ) {
				throw new RuntimeException( 'The selected GitHub credential is not configured.' );
			}

			throw new RuntimeException( 'RAN_BOOSTER_GITHUB_TOKEN or the Booster secrets file is not configured.' );
		}

		$resolved_id = is_string( $credential['id'] ?? null ) && '' !== $credential['id']
			? $credential['id']
			: null;
		if ( null !== $this->assert_operation && null === $resolved_id ) {
			throw new RuntimeException( 'The selected GitHub credential identity is unavailable.' );
		}
		$lookup_id = $resolved_id ?? $credential_id;

		return function ( #[\SensitiveParameter] array $arguments ) use ( $lookup_id ): array {
			$this->assert_operation?->__invoke();
			$arguments['headers']['Authorization'] = 'Bearer ' . $this->credential( $lookup_id );

			return $arguments;
		};
	}

	/**
	 * Resolve the honest installed Composer version of this package for ExtensionMetadata,
	 * returning null when unavailable, throwing, or non-SemVer/dev.
	 */
	private static function installed_version(): ?string {
		try {
			if ( ! class_exists( \Composer\InstalledVersions::class ) ) {
				return null;
			}
			$version = \Composer\InstalledVersions::getPrettyVersion( 'ran/booster-github-provider' );
		} catch ( \Throwable ) {
			return null;
		}

		return self::validate_display_version( $version );
	}

	/**
	 * Validate a strict SemVer 2.0.0 release version (with optional leading `v`), rejecting dev builds.
	 */
	private static function validate_display_version( mixed $version ): ?string {
		if ( ! is_string( $version ) || strlen( $version ) > 80 ) {
			return null;
		}
		if ( 1 !== preg_match(
			'/\Av?(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-((?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/D',
			$version,
			$matches
		) ) {
			return null;
		}
		$prerelease = $matches[1] ?? '';
		if ( '' !== $prerelease ) {
			foreach ( explode( '.', strtolower( $prerelease ) ) as $identifier ) {
				if ( 'dev' === $identifier || str_starts_with( $identifier, 'dev-' ) || str_ends_with( $identifier, '-dev' ) ) {
					return null;
				}
			}
		}

		return $version;
	}
}
