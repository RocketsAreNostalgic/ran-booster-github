<?php

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1\Tests\Booster\GitHub;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\UpdaterSupport\V1\FailureText;

final class CredentialPolicyTest extends TestCase {

	/** @return array<string, array{string, string, string, string}> */
	public static function invalid_input(): array {
		return array(
			'email owner' => array( 'fine-grained', 'person@example.test', 'github_pat_example', InvalidCredentialInput::INVALID_CONFIGURATION ),
		);
	}

	#[DataProvider( 'invalid_input' )]
	public function test_rejects_only_closed_actionable_input_failures( string $kind, string $owner, string $token, string $reason ): void {
		try {
			( new CredentialPolicy() )->normalize_credential(
				array(
					'label'         => 'Repository access',
					'kind'          => $kind,
					'configuration' => array( 'owner' => $owner ),
				),
				$token
			);
			self::fail( 'The recognized input mismatch must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( $reason, $failure->reason );
			self::assertStringNotContainsString( $token, $failure->getMessage() );
		}
	}

	private const CLASSIC_SELECTED_MISMATCH   = 'This token does not look like a classic personal access token. Choose Fine-grained personal access token if it is a fine-grained token.';
	private const FINE_SELECTED_CLASSIC_TOKEN = 'This token looks like a classic personal access token. Choose Classic personal access token or paste a fine-grained token.';
	private const FINE_SELECTED_OTHER_TOKEN   = 'This token does not look like a fine-grained personal access token. Choose Classic personal access token if it is a classic token.';

	/** @return array<string, array{string, string, string, string|null}> */
	public static function invalid_submitted_token(): array {
		return array(
			'classic uses fine prefix'           => array( 'classic', 'github_pat_' . str_repeat( 'a', 40 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, self::CLASSIC_SELECTED_MISMATCH ),
			'classic has unknown prefix'         => array( 'classic', 'future_' . str_repeat( 'a', 40 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, self::CLASSIC_SELECTED_MISMATCH ),
			'fine-grained uses classic prefix'   => array( 'fine-grained', 'ghp_' . str_repeat( 'a', 40 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, self::FINE_SELECTED_CLASSIC_TOKEN ),
			'fine-grained has unknown prefix'    => array( 'fine-grained', 'future_' . str_repeat( 'a', 40 ), InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, self::FINE_SELECTED_OTHER_TOKEN ),
			'token is truncated'                 => array( 'classic', 'ghp_short', InvalidCredentialInput::INVALID_SECRET_SHAPE, null ),
			'token is over the defensive bound'  => array( 'classic', 'ghp_' . str_repeat( 'a', 252 ), InvalidCredentialInput::INVALID_SECRET_SHAPE, null ),
			'token contains punctuation'         => array( 'classic', 'ghp_' . str_repeat( 'a', 35 ) . '-', InvalidCredentialInput::INVALID_SECRET_SHAPE, null ),
			'token contains a control character' => array( 'fine-grained', 'github_pat_' . str_repeat( 'a', 29 ) . "\n", InvalidCredentialInput::INVALID_SECRET_SHAPE, null ),
		);
	}

	#[DataProvider( 'invalid_submitted_token' )]
	public function test_newly_submitted_tokens_use_closed_prefix_and_shape_validation( string $kind, string $token, string $reason, ?string $message ): void {
		$policy = new CredentialPolicy();

		try {
			$policy->validate_submitted_credential(
				array(
					'label'         => 'Repository access',
					'kind'          => $kind,
					'configuration' => array( 'owner' => 'example-owner' ),
				),
				$token
			);
			self::fail( 'The malformed submitted token must be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( $reason, $failure->reason );
			self::assertStringNotContainsString( $token, $failure->getMessage() );
			self::assertSame( $failure->getMessage(), FailureText::display( $failure->getMessage(), 255 ), 'Core\'s shared display screen must keep the message.' );
			if ( null !== $message ) {
				self::assertSame( $message, $failure->getMessage() );
			}
		}
	}

	public function test_submitted_token_length_remains_variable_within_the_defensive_bounds(): void {
		$policy = new CredentialPolicy();

		foreach ( array(
			array( 'classic', 'ghp_' . str_repeat( 'a', 36 ) ),
			array( 'fine-grained', 'github_pat_' . str_repeat( 'b', 29 ) ),
			array( 'classic', 'ghp_' . str_repeat( 'c', 251 ) ),
		) as [ $kind, $token ] ) {
			$policy->validate_submitted_credential(
				array(
					'label'         => 'Repository access',
					'kind'          => $kind,
					'configuration' => array( 'owner' => 'example-owner' ),
				),
				$token
			);
			self::addToAssertionCount( 1 );
		}
	}

	public function test_unknown_prefixes_remain_available_for_future_or_legacy_formats(): void {
		$policy  = new CredentialPolicy();
		$fine    = $policy->normalize_credential(
			array(
				'label'         => 'Fine-grained access',
				'kind'          => 'fine-grained',
				'configuration' => array( 'owner' => 'example-owner' ),
			),
			'future_token_format'
		);
		$classic = $policy->normalize_credential(
			array(
				'label'         => 'Classic access',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => '' ),
			),
			'github_pat_future-or-mismatched-format'
		);

		self::assertSame( 'future_token_format', $fine['secret'] );
		self::assertSame( 'github_pat_future-or-mismatched-format', $classic['secret'] );
	}

	public function test_credential_kinds_list_fine_grained_before_classic_and_declare_only_gh_token_constant(): void {
		$policy = new CredentialPolicy();
		$kinds  = CredentialPolicy::credential_kinds();

		self::assertSame(
			array( 'fine-grained', 'classic' ),
			array_map( static fn ( $kind ): string => $kind->code, $kinds )
		);
		self::assertCount( 2, $kinds );
		self::assertCount( 1, $kinds[0]->fields );
		self::assertSame( 'owner', $kinds[0]->fields[0]->key );
		self::assertSame(
			'The GitHub username or organization selected as the token’s resource owner when you created it (not an email address). Booster uses this to label and filter credentials by scope; it is not sent to GitHub for authentication.',
			$kinds[0]->fields[0]->description
		);
		self::assertSame( array( 'RAN_BOOSTER_GH_TOKEN' ), $policy->get_constant_names() );
	}

	public function test_ran_booster_gh_token_accepts_classic_string_and_structured_arrays_and_ignores_legacy_constant(): void {
		$policy        = new CredentialPolicy();
		$classic_token = 'ghp_' . str_repeat( 'a', 36 );
		$fine_token    = 'github_pat_' . str_repeat( 'b', 29 );

		self::assertNull( $policy->credential_from_constants( array() ) );
		self::assertNull( $policy->credential_from_constants( array( 'RAN_BOOSTER_GH_TOKEN' => null ) ) );
		self::assertNull( $policy->credential_from_constants( array( 'RAN_BOOSTER_GITHUB_TOKEN' => $classic_token ) ) );

		// String shorthand: classic PAT.
		self::assertSame(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'classic',
				'configuration' => array(),
				'secret'        => $classic_token,
			),
			$policy->credential_from_constants( array( 'RAN_BOOSTER_GH_TOKEN' => ' ' . $classic_token . ' ' ) )
		);

		// Structured array: classic PAT.
		self::assertSame(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'classic',
				'configuration' => array(),
				'secret'        => $classic_token,
			),
			$policy->credential_from_constants(
				array(
					'RAN_BOOSTER_GH_TOKEN' => array(
						'kind'  => 'classic',
						'token' => ' ' . $classic_token . ' ',
					),
				)
			)
		);

		// Structured array: fine-grained PAT with valid owner.
		self::assertSame(
			array(
				'label'         => 'Deployment configuration',
				'kind'          => 'fine-grained',
				'configuration' => array( 'owner' => 'rockets-org' ),
				'secret'        => $fine_token,
			),
			$policy->credential_from_constants(
				array(
					'RAN_BOOSTER_GH_TOKEN' => array(
						'kind'  => 'fine-grained',
						'owner' => ' rockets-org ',
						'token' => ' ' . $fine_token . ' ',
					),
				)
			)
		);
	}

	/** @return iterable<string, array{mixed, string}> */
	public static function invalid_gh_token_constants(): iterable {
		$classic_token = 'ghp_' . str_repeat( 'a', 36 );
		$fine_token    = 'github_pat_' . str_repeat( 'b', 29 );

		yield 'empty string' => array( '   ', InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'string with newline' => array( $classic_token . "\n", InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'plain string with short token' => array( 'ghp_short', InvalidCredentialInput::INVALID_SECRET_SHAPE );
		yield 'plain string with unsupported prefix' => array( 'not_a_github_token_12345678901234567890', InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH );
		yield 'fine-grained string shorthand' => array( $fine_token, InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH );
		yield 'integer value' => array( 123, InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'empty array' => array( array(), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'indexed list' => array( array( 'classic', $classic_token ), InvalidCredentialInput::INVALID_CONFIGURATION );
		yield 'unknown kind' => array(
			array(
				'kind'  => 'oauth',
				'token' => $classic_token,
			),
			InvalidCredentialInput::INVALID_CONFIGURATION,
		);
		yield 'classic array with extra key' => array(
			array(
				'kind'  => 'classic',
				'token' => $classic_token,
				'owner' => 'rockets-org',
			),
			InvalidCredentialInput::INVALID_CONFIGURATION,
		);
		yield 'fine-grained array with extra key' => array(
			array(
				'kind'  => 'fine-grained',
				'owner' => 'rockets-org',
				'token' => $fine_token,
				'extra' => 'unexpected',
			),
			InvalidCredentialInput::INVALID_CONFIGURATION,
		);
		yield 'fine-grained array missing owner' => array(
			array(
				'kind'  => 'fine-grained',
				'token' => $fine_token,
			),
			InvalidCredentialInput::INVALID_CONFIGURATION,
		);
		yield 'fine-grained array invalid email owner' => array(
			array(
				'kind'  => 'fine-grained',
				'owner' => 'person@example.test',
				'token' => $fine_token,
			),
			InvalidCredentialInput::INVALID_CONFIGURATION,
		);
		yield 'classic array with fine-grained prefix' => array(
			array(
				'kind'  => 'classic',
				'token' => $fine_token,
			),
			InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
		);
		yield 'fine-grained array with classic prefix' => array(
			array(
				'kind'  => 'fine-grained',
				'owner' => 'rockets-org',
				'token' => $classic_token,
			),
			InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
		);
		yield 'classic array with short token' => array(
			array(
				'kind'  => 'classic',
				'token' => 'ghp_short',
			),
			InvalidCredentialInput::INVALID_SECRET_SHAPE,
		);
		yield 'classic array with empty token' => array(
			array(
				'kind'  => 'classic',
				'token' => '',
			),
			InvalidCredentialInput::INVALID_SECRET_SHAPE,
		);
		yield 'classic array with whitespace-only token' => array(
			array(
				'kind'  => 'classic',
				'token' => '   ',
			),
			InvalidCredentialInput::INVALID_SECRET_SHAPE,
		);
		yield 'fine-grained array with control char in token' => array(
			array(
				'kind'  => 'fine-grained',
				'owner' => 'rockets-org',
				'token' => $fine_token . "\r",
			),
			InvalidCredentialInput::INVALID_SECRET_SHAPE,
		);
	}

	#[DataProvider( 'invalid_gh_token_constants' )]
	public function test_ran_booster_gh_token_rejects_malformed_shapes_fail_closed( mixed $value, string $expected_reason ): void {
		$policy = new CredentialPolicy();

		try {
			$policy->credential_from_constants( array( 'RAN_BOOSTER_GH_TOKEN' => $value ) );
			self::fail( 'Expected invalid RAN_BOOSTER_GH_TOKEN value to be rejected.' );
		} catch ( InvalidCredentialInput $failure ) {
			self::assertSame( $expected_reason, $failure->reason );
			self::assertSame( $failure->getMessage(), FailureText::display( $failure->getMessage(), 255 ) );
		}
	}

	public function test_registered_policy_handles_core_undefined_constant_map_cleanly(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'gh' ), new CredentialPolicy(), null );
		$policy              = $catalog->credential_policy( 'gh' );
		$undefined_constants = array_fill_keys( $policy->get_constant_names(), null );
		self::assertSame( array( 'RAN_BOOSTER_GH_TOKEN' => null ), $undefined_constants );
		self::assertNull( $policy->credential_from_constants( $undefined_constants ) );
	}

	public function test_ran_booster_gh_token_array_rejections_never_leak_token_into_exception_traces(): void {
		$policy          = new CredentialPolicy();
		$fine_canary     = 'github_pat_trace_canary_' . str_repeat( 'a', 24 );
		$classic_canary  = 'ghp_trace_canary_' . str_repeat( 'b', 30 );
		$cases           = array(
			'classic array with fine-grained prefix' => array(
				array(
					'kind'  => 'classic',
					'token' => $fine_canary,
				),
				$fine_canary,
			),
			'fine-grained array with classic prefix' => array(
				array(
					'kind'  => 'fine-grained',
					'owner' => 'rockets-org',
					'token' => $classic_canary,
				),
				$classic_canary,
			),
			'swapped owner and token'                => array(
				array(
					'kind'  => 'fine-grained',
					'owner' => $fine_canary,
					'token' => $fine_canary,
				),
				$fine_canary,
			),
			'control-prefixed token in owner'        => array(
				array(
					'kind'  => 'fine-grained',
					'owner' => "\t" . $fine_canary,
					'token' => $fine_canary,
				),
				$fine_canary,
			),
			'plain string with invalid shape'        => array(
				'ghp_canary12345',
				'ghp_canary12345',
			),
		);
		$previous_ignore = ini_get( 'zend.exception_ignore_args' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Enable exception arguments only during this isolated test assertion to prove SensitiveParameter redaction.
		ini_set( 'zend.exception_ignore_args', '0' );
		try {
			foreach ( $cases as $label => [ $constant_value, $canary ] ) {
				try {
					$policy->credential_from_constants( array( 'RAN_BOOSTER_GH_TOKEN' => $constant_value ) );
					self::fail( 'Expected rejection for case: ' . $label );
				} catch ( InvalidCredentialInput $failure ) {
					self::assertStringNotContainsString( $canary, $failure->getMessage(), $label );
					$ran_args = array();
					foreach ( $failure->getTrace() as $frame ) {
						$class = $frame['class'] ?? '';
						if ( str_starts_with( $class, 'RAN\\' ) ) {
							$ran_args[] = $frame['args'] ?? array();
						}
					}
					self::assertNotEmpty( $ran_args, 'Expected RAN\\ trace frames for case: ' . $label );
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test-only deep trace-argument serialization to assert SensitiveParameter redaction.
					self::assertStringNotContainsString( $canary, print_r( $ran_args, true ), $label );
				}
			}
		} finally {
			if ( is_string( $previous_ignore ) ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore previous ini value after isolated test assertion.
				ini_set( 'zend.exception_ignore_args', $previous_ignore );
			}
		}
	}
}
