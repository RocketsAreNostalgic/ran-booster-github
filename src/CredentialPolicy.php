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

	private const TOKEN_CONSTANT             = 'RAN_BOOSTER_GH_TOKEN';
	private const CLASSIC_CONSTANT_KEYS      = array( 'kind', 'token' );
	private const FINE_GRAINED_CONSTANT_KEYS = array( 'kind', 'owner', 'token' );
	private const MIN_TOKEN_BYTES            = 40;
	private const MAX_TOKEN_BYTES            = 255;

	private StandardCredentialPolicy $policy;

	public function __construct() {
		$this->policy = new StandardCredentialPolicy(
			ProviderCode::parse( 'gh' ),
			self::credential_kinds(),
			host_validator: static function ( string $kind, #[\SensitiveParameter] array $configuration ): array {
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
			submission_validator: static function ( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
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
			constant_names: array( self::TOKEN_CONSTANT )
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
						'The GitHub username or organization selected as the token’s resource owner when you created it (not an email address). Booster uses this to label and filter credentials by scope; it is not sent to GitHub for authentication.'
					),
				),
				'Fine-grained PAT'
			),
			new CredentialKindMetadata(
				'classic',
				'Classic personal access token',
				'Personal access token',
				'ghp_...',
				array(),
				'Classic PAT'
			),
		);
	}

	public function get_provider(): ProviderCode {
		return $this->policy->get_provider();
	}

	public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
		return $this->policy->normalize_credential( $metadata, $secret );
	}

	public function validate_submitted_credential(
		#[\SensitiveParameter] array $metadata,
		#[\SensitiveParameter] string $secret
	): void {
		$this->policy->validate_submitted_credential( $metadata, $secret );
	}

	public function get_constant_names(): array {
		return $this->policy->get_constant_names();
	}

	public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
		$value = $constants[ self::TOKEN_CONSTANT ] ?? null;
		if ( null === $value ) {
			return null;
		}

		if ( is_string( $value ) ) {
			if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				throw new InvalidCredentialInput(
					InvalidCredentialInput::INVALID_SECRET_SHAPE,
					'The credential secret cannot contain control characters.'
				);
			}
			$token = trim( $value, ' ' );
			if ( '' === $token ) {
				throw new InvalidCredentialInput(
					InvalidCredentialInput::INVALID_SECRET_SHAPE,
					'RAN_BOOSTER_GH_TOKEN must be a non-empty personal access token or associative array.'
				);
			}
			if ( str_starts_with( $token, 'github_pat_' ) ) {
				throw new InvalidCredentialInput(
					InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
					'Fine-grained personal access tokens in RAN_BOOSTER_GH_TOKEN must use an associative array with kind, owner, and token.'
				);
			}

			$normalized = $this->normalize_credential(
				array(
					'label'         => 'Deployment configuration',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				$token
			);
			$this->validate_submitted_credential(
				array(
					'label'         => $normalized['label'],
					'kind'          => $normalized['kind'],
					'configuration' => $normalized['configuration'],
				),
				$normalized['secret']
			);

			return $normalized;
		}

		if ( ! is_array( $value ) || array() === $value || array_is_list( $value ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_GH_TOKEN must be a personal access token string or an associative array.'
			);
		}

		$kind = $value['kind'] ?? null;
		if ( ! is_string( $kind ) || ! in_array( $kind, array( 'classic', 'fine-grained' ), true ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_GH_TOKEN array configuration requires kind to be classic or fine-grained.'
			);
		}

		$allowed_keys = 'classic' === $kind ? self::CLASSIC_CONSTANT_KEYS : self::FINE_GRAINED_CONSTANT_KEYS;
		if ( array() !== array_diff( array_keys( $value ), $allowed_keys ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_CONFIGURATION,
				'RAN_BOOSTER_GH_TOKEN contains unsupported fields.'
			);
		}

		$raw_token = $value['token'] ?? null;
		if ( ! is_string( $raw_token ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_token ) ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_SECRET_SHAPE,
				'RAN_BOOSTER_GH_TOKEN requires a single-line personal access token string.'
			);
		}
		$token = trim( $raw_token, ' ' );
		if ( '' === $token ) {
			throw new InvalidCredentialInput(
				InvalidCredentialInput::INVALID_SECRET_SHAPE,
				'RAN_BOOSTER_GH_TOKEN requires a non-empty personal access token string.'
			);
		}

		$configuration = array();
		if ( 'fine-grained' === $kind ) {
			$raw_owner = $value['owner'] ?? '';
			if ( ! is_string( $raw_owner )
				|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_owner )
				|| ! GitHubRepositoryIdentity::is_valid_owner( trim( $raw_owner, ' ' ) )
			) {
				throw new InvalidCredentialInput(
					InvalidCredentialInput::INVALID_CONFIGURATION,
					'Enter the GitHub user or organisation selected as the token\'s resource owner, not an email address.'
				);
			}
			$configuration = array( 'owner' => trim( $raw_owner, ' ' ) );
		}

		$normalized = $this->normalize_credential(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => $kind,
				'configuration' => $configuration,
			),
			$token
		);
		$this->validate_submitted_credential(
			array(
				'label'         => $normalized['label'],
				'kind'          => $normalized['kind'],
				'configuration' => $normalized['configuration'],
			),
			$normalized['secret']
		);

		return $normalized;
	}
}
