<?php
/**
 * GitHub webhook secret normalization and repository/owner scope authorization policy.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RuntimeException;

/**
 * GitHub webhook policy delegating shared secret normalization, scope matching, and authorization to StandardWebhookPolicy.
 */
final readonly class WebhookPolicy implements ProviderWebhookPolicy {

	private StandardWebhookPolicy $policy;

	public function __construct() {
		$this->policy = new StandardWebhookPolicy(
			ProviderCode::parse( 'gh' ),
			array( 'x-github-event', 'x-github-delivery' ),
			'x-hub-signature-256',
			GitHubRepositoryIdentity::is_valid_repository( ... ),
			GitHubRepositoryIdentity::is_valid_owner( ... ),
			static function ( string $locator ): string {
				$encoded = GitHubRepositoryIdentity::encode_repository( $locator );
				if ( null === $encoded ) {
					throw new RuntimeException( 'GitHub repository names must use the owner/repository form.' );
				}

				return 'https://github.com/' . $encoded . '/settings/hooks';
			}
		);
	}

	public function get_provider(): ProviderCode {
		return $this->policy->get_provider();
	}

	public function get_retained_headers(): array {
		return $this->policy->get_retained_headers();
	}

	public function get_signature_header(): string {
		return $this->policy->get_signature_header();
	}

	public function normalize_webhook( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
		return $this->policy->normalize_webhook( $metadata, $secret );
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function webhook_from_constants( #[\SensitiveParameter] array $constants ): ?array {
		return $this->policy->webhook_from_constants( $constants );
	}

	public function authorize_webhook(
		SignedWebhookVerification $verification,
		string $repository_authority_id,
		string $repository
	): bool {
		return $this->policy->authorize_webhook( $verification, $repository_authority_id, $repository );
	}

	public function repository_target_matches( string $target, string $repository_locator ): bool {
		return $this->policy->repository_target_matches( $target, $repository_locator );
	}

	public function repository_webhook_settings_url( string $locator ): string {
		$url = $this->policy->repository_webhook_settings_url( $locator );
		if ( null === $url ) {
			throw new RuntimeException( 'GitHub repository names must use the owner/repository form.' );
		}

		return $url;
	}
}
