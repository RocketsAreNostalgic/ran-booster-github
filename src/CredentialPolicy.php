<?php
/**
 * GitHub credential normalization, constant resolution, and submission validation policy.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;

/**
 * GitHub credential policy delegating shared normalization and constant handling to StandardCredentialPolicy.
 */
final readonly class CredentialPolicy implements ProviderCredentialPolicy {

	private const TOKEN_CONSTANT  = 'RAN_BOOSTER_GITHUB_TOKEN';
	private const MIN_TOKEN_BYTES = 40;
	private const MAX_TOKEN_BYTES = 255;

	private StandardCredentialPolicy $policy;

	public function __construct() {
		$this->policy = new StandardCredentialPolicy(
			ProviderCode::parse( 'gh' ),
			self::credential_kinds(),
			host_validator: static function ( string $kind, array $configuration ): array {
				if ( 'classic' === $kind ) {
					return array();
				}
				$owner = $configuration['owner'] ?? '';
				if ( ! GitHubRepositoryIdentity::is_valid_owner( $owner ) ) {
					// Core revalidates the closed reason and safe fixed copy.
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_CONFIGURATION,
						'Enter the GitHub user or organisation selected as the token\'s resource owner, not an email address.'
					);
				}

				return array( 'owner' => $owner );
			},
			submission_validator: static function ( array $metadata, #[\SensitiveParameter] string $secret ): void {
				$kind = $metadata['kind'] ?? '';
				if ( 'classic' === $kind && ! str_starts_with( $secret, 'ghp_' ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
						'This token does not look like a classic personal access token. Choose Fine-grained personal access token if it is a fine-grained token.'
					);
				}
				if ( 'fine-grained' === $kind && ! str_starts_with( $secret, 'github_pat_' ) ) {
					$message = str_starts_with( $secret, 'ghp_' )
						? 'This token looks like a classic personal access token. Choose Classic personal access token or paste a fine-grained token.'
						: 'This token does not look like a fine-grained personal access token. Choose Classic personal access token if it is a classic token.';
					throw new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $message );
				}

				$length = strlen( $secret );
				if ( $length < self::MIN_TOKEN_BYTES
					|| $length > self::MAX_TOKEN_BYTES
					|| 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $secret )
				) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::INVALID_SECRET_SHAPE,
						'Enter a GitHub personal access token containing 40 to 255 letters, numbers, or underscores.'
					);
				}
			},
			constant_names: array( self::TOKEN_CONSTANT ),
			from_constants: static function ( #[\SensitiveParameter] array $constants ): ?array {
				$token = $constants[ self::TOKEN_CONSTANT ] ?? '';
				if ( ! is_string( $token ) || '' === trim( $token ) ) {
					return null;
				}

				return array(
					'label'         => 'Deployment configuration',
					'kind'          => 'classic',
					'configuration' => array(),
					'secret'        => trim( $token ),
				);
			}
		);
	}

	/**
	 * Shared GitHub credential-kind metadata consumed by both CredentialPolicy and ProviderAdminMetadata.
	 *
	 * @return list<CredentialKindMetadata>
	 */
	public static function credential_kinds(): array {
		return array(
			new CredentialKindMetadata(
				'classic',
				'Classic personal access token',
				'Personal access token',
				'ghp_...',
				array(),
				'Classic PAT'
			),
			new CredentialKindMetadata(
				'fine-grained',
				'Fine-grained personal access token',
				'Personal access token',
				'github_pat_...',
				array(
					new CredentialFieldMetadata(
						'owner',
						'Resource owner',
						'text',
						true,
						'organization-or-user',
						'Enter the GitHub username or organization selected as the token resource owner, not an email address.'
					),
				),
				'Fine-grained PAT'
			),
		);
	}

	public function get_provider(): ProviderCode {
		return $this->policy->get_provider();
	}

	public function normalize_credential( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
		return $this->policy->normalize_credential( $metadata, $secret );
	}

	public function validate_submitted_credential(
		array $metadata,
		#[\SensitiveParameter] string $secret
	): void {
		$this->policy->validate_submitted_credential( $metadata, $secret );
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
		return $this->policy->credential_from_constants( $constants );
	}
}
