<?php
/**
 * Fixed-origin GitHub client for repository-webhook-management/4 backed by StatelessWebhookLifecycleRunner.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use JsonException;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\Support\StatelessWebhookLifecycleRunner;
use RuntimeException;

/**
 * GitHub webhook lifecycle client delegating preflight, matching, readback, and compensation to StatelessWebhookLifecycleRunner.
 */
final class RepositoryWebhookClient {

	public function __construct( private ?\Closure $assert_operation = null ) {}

	private const ORIGIN          = 'https://api.github.com';
	private const CALL_TIMEOUT    = 8.0;
	private const TOTAL_TIMEOUT   = 25.0;
	private const LIST_PAGE_BYTES = 262144;
	private const READ_BYTES      = 65536;
	private const REMOVE_BY_HAND  = ' Or remove the webhook by hand on GitHub.';

	public function upsert(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		#[\SensitiveParameter] string $secret,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		return $this->runner( $token, $credential_kind, '' )->upsert( $repository_id, $repository, $callback_url, null, $secret );
	}

	public function check(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		return $this->runner( $token, $credential_kind, '' )->check( $repository_id, $repository, $callback_url, null );
	}

	public function ping(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		return $this->runner( $token, $credential_kind, '' )->ping( $repository_id, $repository, $callback_url, null );
	}

	public function delete(
		string $repository_id,
		string $repository,
		string $callback_url,
		#[\SensitiveParameter] string $token,
		?string $credential_kind = null
	): RepositoryWebhookOperationResult {
		$last_readback_failure = null;
		$result                = $this->runner( $token, $credential_kind, self::REMOVE_BY_HAND, $last_readback_failure )
			->delete( $repository_id, $repository, $callback_url, null );
		if ( 'remove_readback_unavailable' === $result->code() && $last_readback_failure instanceof RepositoryWebhookOperationResult ) {
			return $this->remove_readback_unavailable_result( $last_readback_failure, $result->to_array()['hook_id'] );
		}

		return $result;
	}

	private function runner(
		#[\SensitiveParameter] string $token,
		?string $credential_kind,
		string $access_suffix,
		?RepositoryWebhookOperationResult &$last_readback_failure = null
	): StatelessWebhookLifecycleRunner {
		$deadline     = microtime( true ) + self::TOTAL_TIMEOUT;
		$fine_grained = false;

		$confirm_repository = function ( string $repository_id, string $repository ) use ( $token, $credential_kind, $access_suffix, $deadline, &$fine_grained ): string|RepositoryWebhookOperationResult {
			if ( '' === trim( $repository_id ) || strlen( $repository_id ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository_id ) ) {
				throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
			}
			$response = $this->request( 'GET', $this->repository_path( $repository ), $token, null, self::READ_BYTES, $deadline );
			if ( 200 !== $response['status'] ) {
				return $this->preflight_failure_result( $response, $access_suffix );
			}
			$data = json_decode( $response['body'], true, 32, JSON_BIGINT_AS_STRING );
			if ( ! is_array( $data ) || ! isset( $data['id'] ) || ! is_scalar( $data['id'] ) ) {
				return $this->result( 'failed', 'response_invalid', null, $this->unknown_configuration(), 'unknown', 'GitHub returned an invalid repository response. Nothing was changed.' );
			}
			$actual_id = trim( (string) $data['id'] );
			if ( ! hash_equals( $repository_id, $actual_id ) ) {
				return $this->result( 'failed', 'repository_identity_mismatch', null, $this->unknown_configuration(), 'unknown', 'This credential is for a different repository. Nothing was changed.' );
			}

			$scopes       = GitHubHttpClient::response_header( $response['response'], 'x-oauth-scopes' );
			$fine_grained = $this->is_fine_grained_credential( $token, $credential_kind, $response['response'] );
			if ( ! $fine_grained ) {
				$grants = '' === trim( $scopes ) ? array() : array_map( 'trim', explode( ',', strtolower( $scopes ) ) );
				if ( ! in_array( 'repo', $grants, true ) && ! in_array( 'admin:repo_hook', $grants, true ) ) {
					return $this->result( 'failed', 'classic_scope_insufficient', null, $this->unknown_configuration(), 'unknown', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' );
				}
			}

			return $actual_id;
		};

		$list_hooks = function ( string $repository, ?string $credential_profile_id, bool $pre_mutation ) use ( $token, $access_suffix, $deadline, &$fine_grained, &$last_readback_failure ): array|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$records = array();
			for ( $page = 1; $page <= 3; ++$page ) {
				$response = $this->request( 'GET', $this->hooks_path( $repository ) . '?per_page=100&page=' . $page, $token, null, self::LIST_PAGE_BYTES, $deadline );
				if ( 200 !== $response['status'] ) {
					$failure = $this->failure_result( $response, 'hook_inventory_unavailable', null, $access_suffix, $pre_mutation, $fine_grained );
					if ( ! $pre_mutation ) {
						$last_readback_failure = $failure;
					}

					return $failure;
				}
				$hooks = $this->decode_list( $response['body'] );
				if ( null === $hooks ) {
					return $pre_mutation ? $this->refused_before_change( 'hook_inventory_invalid' ) : $this->uncertain( 'hook_inventory_invalid' );
				}
				foreach ( $hooks as $hook ) {
					$records[] = $this->hook_record( $hook );
				}
				if ( count( $hooks ) < 100 ) {
					break;
				}
				if ( 3 === $page ) {
					return $pre_mutation ? $this->refused_before_change( 'hook_inventory_incomplete' ) : $this->uncertain( 'hook_inventory_incomplete' );
				}
			}

			return $records;
		};

		$create_hook = function ( string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $secret ) use ( $token, $deadline, &$fine_grained ): string|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$created = $this->request( 'POST', $this->hooks_path( $repository ), $token, $this->payload( $callback_url, $secret ), self::READ_BYTES, $deadline );
			if ( 201 !== $created['status'] ) {
				return $this->failure_result( $created, 'setup_failed_ambiguous', null, '', false, $fine_grained );
			}
			$hook_id = $this->hook_id( $this->decode_hook( $created['body'] ) );

			return null !== $hook_id ? $hook_id : $this->uncertain( 'setup_response_invalid' );
		};

		$update_hook = function ( string $repository, string $hook_id, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $secret ) use ( $token, $deadline, &$fine_grained ): bool|RepositoryWebhookOperationResult {
			unset( $credential_profile_id );
			$updated = $this->request( 'PATCH', $this->hook_path( $repository, $hook_id ), $token, $this->payload( $callback_url, $secret ), self::READ_BYTES, $deadline );
			if ( 200 !== $updated['status'] ) {
				return $this->failure_result( $updated, 'reconfigure_failed_ambiguous', $hook_id, '', false, $fine_grained );
			}

			return true;
		};

		$read_hook = function ( string $repository, string $hook_id, string $callback_url ) use ( $token, $deadline ): array|false|null {
			$readback = $this->request( 'GET', $this->hook_path( $repository, $hook_id ), $token, null, self::READ_BYTES, $deadline );
			if ( 404 === $readback['status'] ) {
				return false;
			}
			$hook = 200 === $readback['status'] ? $this->decode_hook( $readback['body'] ) : null;
			if ( null === $hook || ! hash_equals( $hook_id, (string) $this->hook_id( $hook ) ) ) {
				return null;
			}

			return $this->hook_record( $hook, $callback_url );
		};

		$delete_hook = function ( string $repository, string $hook_id ) use ( $token, $access_suffix, $deadline, &$fine_grained ): bool|RepositoryWebhookOperationResult {
			$deleted = $this->request( 'DELETE', $this->hook_path( $repository, $hook_id ), $token, null, self::READ_BYTES, $deadline );
			if ( 204 !== $deleted['status'] ) {
				return $this->failure_result( $deleted, 'remove_failed_ambiguous', $hook_id, $access_suffix, false, $fine_grained );
			}

			return true;
		};

		$ping_hook = function ( string $repository, string $hook_id ) use ( $token, $deadline, &$fine_grained ): bool|RepositoryWebhookOperationResult {
			$ping = $this->request( 'POST', $this->hook_path( $repository, $hook_id ) . '/pings', $token, array(), self::READ_BYTES, $deadline );
			if ( 200 > $ping['status'] || 300 <= $ping['status'] ) {
				return $this->failure_result( $ping, 'ping_request_failed_ambiguous', $hook_id, '', false, $fine_grained );
			}

			return true;
		};

		$assert = $this->assert_operation;

		return new StatelessWebhookLifecycleRunner(
			$confirm_repository,
			$list_hooks,
			$create_hook,
			$update_hook,
			$read_hook,
			$delete_hook,
			$ping_hook,
			operation_allowed: null === $assert ? null : static function () use ( $assert ): bool {
				$assert();
				return true;
			},
			clock: fn (): string => $this->now()
		);
	}

	/**
	 * Convert one decoded GitHub hook payload into a StatelessWebhookLifecycleRunner record.
	 *
	 * @param array<string, mixed> $hook
	 * @return array{id:?string,url:?string,configuration:array{endpoint:string,events:string,content_type:string,active:string},extra_state:'matched'|'mismatched'|'unknown'}
	 */
	private function hook_record( array $hook, ?string $callback_url = null ): array {
		$config = is_array( $hook['config'] ?? null ) ? $hook['config'] : array();
		$url    = is_string( $config['url'] ?? null ) ? $config['url'] : null;

		return array(
			'id'            => $this->hook_id( $hook ),
			'url'           => $url,
			'configuration' => $this->configuration( $hook, $callback_url ?? ( $url ?? '' ) ),
			'extra_state'   => $this->ssl_verification( $hook ),
		);
	}

	/**
	 * Determine whether the token is a fine-grained PAT rather than a classic/OAuth token.
	 */
	private function is_fine_grained_credential( #[\SensitiveParameter] string $token, ?string $credential_kind, #[\SensitiveParameter] mixed $response ): bool {
		if ( str_starts_with( $token, 'github_pat_' ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\Agh[pousr]_/', $token ) ) {
			return false;
		}
		if ( 'fine-grained' === $credential_kind ) {
			return true;
		}
		if ( 'classic' === $credential_kind ) {
			return false;
		}

		return ! GitHubHttpClient::has_response_header( $response, 'x-oauth-scopes' );
	}

	/**
	 * Pre-flight GET /repos/{owner}/{repo} failure mapping: preserves exact transport,
	 * redirect, 4xx, rate-limit, and SSO causes while reporting 5xx as `assessment_unavailable`.
	 *
	 * @param array{status:int,body:string,response:mixed,transport_error:?string} $response
	 */
	private function preflight_failure_result( array $response, string $access_suffix ): RepositoryWebhookOperationResult {
		if ( null !== $response['transport_error'] ) {
			return $this->transport_failure_result( $response['transport_error'], null, true );
		}

		$status         = $response['status'];
		$classification = GitHubHttpClient::classify_status( $status, $response['response'] );
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return $this->rate_limit_result( $classification, $response['response'], null, true );
		}
		if ( 'permission_denied' === $classification && GitHubHttpClient::is_sso_required_response( $response['response'], $status ) ) {
			return $this->result( 'failed', 'sso_authorization_required', null, $this->unknown_configuration(), 'unknown', 'This credential needs GitHub organisation SSO authorisation for this repository.' . $access_suffix );
		}

		return match ( $classification ) {
			'credential_rejected' => $this->result( 'failed', 'credential_rejected', null, $this->unknown_configuration(), 'unknown', 'GitHub rejected the selected credential. Choose a valid credential and try again.' . $access_suffix ),
			'permission_denied' => $this->result( 'failed', 'permission_denied', null, $this->unknown_configuration(), 'unknown', 'The selected credential cannot manage webhooks on this repository.' . $access_suffix ),
			'not_found' => $this->result( 'failed', 'repository_not_found_or_no_access', null, $this->unknown_configuration(), 'unknown', 'GitHub could not find the repository, or the credential cannot manage its webhooks.' . $access_suffix ),
			'redirect_blocked' => $this->result( 'failed', 'redirect_blocked', null, $this->unknown_configuration(), 'unknown', 'GitHub redirected the request somewhere that is not allowed. Nothing was changed on GitHub.' ),
			'plan_feature_unavailable' => $this->result( 'failed', 'plan_feature_unavailable', null, $this->unknown_configuration(), 'unknown', 'This GitHub plan does not include the requested webhook feature.' ),
			'http_timeout' => $this->transport_failure_result( 'http_timeout', null, true ),
			'response_too_large' => $this->result( 'failed', 'response_too_large', null, $this->unknown_configuration(), 'unknown', 'GitHub rejected the webhook request as too large. Nothing was changed on GitHub.' ),
			'bad_request', 'unprocessable', 'gone', 'http_4xx_other' => $this->result( 'failed', 'http_4xx_other', null, $this->unknown_configuration(), 'unknown', 'GitHub rejected the fixed webhook inputs.' ),
			default => $this->result( 'failed', 'assessment_unavailable', null, $this->unknown_configuration(), 'unknown', 'GitHub could not be reached. Nothing was changed on GitHub.' ),
		};
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array{status:int,body:string,response:mixed,transport_error:?string}
	 */
	private function request( string $method, string $path, #[\SensitiveParameter] string $token, #[\SensitiveParameter] ?array $body, int $limit, float $deadline ): array {
		$remaining = $deadline - microtime( true );
		if ( $remaining <= 0 ) {
			return array(
				'status'          => 0,
				'body'            => '',
				'response'        => array(),
				'transport_error' => 'http_timeout',
			);
		}
		$encoded_body = null;
		if ( null !== $body ) {
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fixed bounded provider payload; JSON exceptions fail closed.
				$encoded_body = json_encode( $body, JSON_THROW_ON_ERROR );
			} catch ( JsonException ) {
				return array(
					'status'          => 0,
					'body'            => '',
					'response'        => array(),
					'transport_error' => 'request_encoding_failed',
				);
			}
		}
		$headers   = GitHubHttpClient::build_headers(
			api_version: GitHubHttpClient::API_VERSION,
			token: $token,
			content_type: null !== $body ? 'application/json' : null
		);
		$arguments = GitHubHttpClient::build_request_args(
			min( self::CALL_TIMEOUT, $remaining ),
			$headers,
			$limit,
			$method,
			$encoded_body
		);
		$result    = GitHubHttpClient::send(
			$method,
			self::ORIGIN . $path,
			$arguments,
			static function ( string $request_method, string $request_url, #[\SensitiveParameter] array $request_args ): mixed {
				$request_args['method'] = $request_method;
				return wp_remote_request( $request_url, $request_args );
			},
			$this->assert_operation
		);
		if ( $result['wp_error'] ) {
			return array(
				'status'          => 0,
				'body'            => '',
				'response'        => $result['response'],
				'transport_error' => GitHubHttpClient::transport_reason( $result['response'] ),
			);
		}
		return array(
			'status'          => $result['status'],
			'body'            => $result['body'],
			'response'        => $result['response'],
			'transport_error' => null,
		);
	}

	private function hooks_path( string $repository ): string {
		return $this->repository_path( $repository ) . '/hooks';
	}

	private function hook_path( string $repository, string $hook_id ): string {
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,18}\z/D', $hook_id ) ) {
			throw new RuntimeException( 'The GitHub hook identity is invalid.', 400 );
		}
		return $this->hooks_path( $repository ) . '/' . rawurlencode( $hook_id );
	}

	private function repository_path( string $repository ): string {
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $repository ) ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
		$encoded = GitHubRepositoryIdentity::encode_repository( trim( $repository, ' ' ) );
		if ( null === $encoded ) {
			throw new RuntimeException( 'The GitHub repository identity is invalid.', 400 );
		}
		return '/repos/' . $encoded;
	}

	/** @return array<string,mixed>|null */
	private function decode_hook( string $body ): ?array {
		$data = json_decode( $body, true, 32, JSON_BIGINT_AS_STRING );
		return is_array( $data ) && null !== $this->hook_id( $data ) ? $data : null;
	}

	/** @return list<array<string,mixed>>|null */
	private function decode_list( string $body ): ?array {
		$raw = json_decode( $body, false, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$data = json_decode( $body, true, 32, JSON_BIGINT_AS_STRING );
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			return null;
		}
		foreach ( $data as $index => $hook ) {
			if ( ! $raw[ $index ] instanceof \stdClass || ! is_array( $hook ) || null === $this->hook_id( $hook ) ) {
				return null;
			}
		}
		return $data;
	}

	/** @param array<string,mixed>|null $hook */
	private function hook_id( ?array $hook ): ?string {
		$id = $hook['id'] ?? null;
		$id = is_int( $id ) || is_string( $id ) ? trim( (string) $id ) : '';
		return 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/D', $id ) ? $id : null;
	}

	/**
	 * Evaluate Core's closed 4-key webhook configuration map; `endpoint` remains strictly URL-matched for hook discovery.
	 *
	 * @param array<string,mixed> $hook
	 * @return array{endpoint:string,events:string,content_type:string,active:string}
	 */
	private function configuration( array $hook, string $callback_url ): array {
		$config = is_array( $hook['config'] ?? null ) ? $hook['config'] : array();
		$events = is_array( $hook['events'] ?? null ) ? $hook['events'] : null;
		return array(
			'endpoint'     => is_string( $config['url'] ?? null ) ? ( hash_equals( $callback_url, $config['url'] ) ? 'matched' : 'mismatched' ) : 'unknown',
			'events'       => is_array( $events ) ? ( array( 'push' ) === $events ? 'matched' : 'mismatched' ) : 'unknown',
			'content_type' => is_string( $config['content_type'] ?? null ) ? ( 'json' === $config['content_type'] ? 'matched' : 'mismatched' ) : 'unknown',
			'active'       => is_bool( $hook['active'] ?? null ) ? ( $hook['active'] ? 'matched' : 'mismatched' ) : 'unknown',
		);
	}

	/**
	 * Evaluate GitHub's `config.insecure_ssl` setting (`'0'` / `0` means TLS verification is enabled).
	 *
	 * @param array<string,mixed> $hook
	 * @return 'matched'|'mismatched'|'unknown'
	 */
	private function ssl_verification( array $hook ): string {
		$config = is_array( $hook['config'] ?? null ) ? $hook['config'] : array();
		if ( ! array_key_exists( 'insecure_ssl', $config ) ) {
			return 'unknown';
		}

		$insecure_ssl = $config['insecure_ssl'];
		if ( '0' === $insecure_ssl || 0 === $insecure_ssl ) {
			return 'matched';
		}
		if ( '1' === $insecure_ssl || 1 === $insecure_ssl || true === $insecure_ssl ) {
			return 'mismatched';
		}

		return 'unknown';
	}

	/** @return array<string,mixed> */
	private function payload( string $callback_url, #[\SensitiveParameter] string $secret ): array {
		return array(
			'name'   => 'web',
			'active' => true,
			'events' => array( 'push' ),
			'config' => array(
				'url'          => $callback_url,
				'content_type' => 'json',
				'insecure_ssl' => '0',
				'secret'       => $secret,
			),
		);
	}

	/**
	 * Reports a failed /hooks* request by what the response proves.
	 *
	 * @param array{status:int,body:string,response:mixed,transport_error:?string} $response
	 */
	private function failure_result(
		array $response,
		string $fallback_code,
		?string $hook_id = null,
		string $access_suffix = '',
		bool $nothing_changed = false,
		bool $fine_grained = false
	): RepositoryWebhookOperationResult {
		if ( null !== $response['transport_error'] ) {
			return $this->transport_failure_result( $response['transport_error'], $hook_id, $nothing_changed );
		}

		$status         = $response['status'];
		$classification = GitHubHttpClient::classify_status( $status, $response['response'] );
		if ( in_array( $classification, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return $this->rate_limit_result( $classification, $response['response'], $hook_id, $nothing_changed );
		}
		if ( 'permission_denied' === $classification ) {
			if ( GitHubHttpClient::is_sso_required_response( $response['response'], $status ) ) {
				return $this->result( 'failed', 'sso_authorization_required', $hook_id, $this->unknown_configuration(), 'unknown', 'This credential needs GitHub organisation SSO authorisation for this repository.' . $access_suffix );
			}
			return $fine_grained
				? $this->result( 'failed', 'fine_grained_permission_denied', $hook_id, $this->unknown_configuration(), 'unknown', 'This fine-grained token needs the Webhooks permission (read and write) on this repository.' . $access_suffix )
				: $this->result( 'failed', 'permission_denied', $hook_id, $this->unknown_configuration(), 'unknown', 'The selected credential cannot manage webhooks on this repository.' . $access_suffix );
		}

		return match ( $classification ) {
			'credential_rejected' => $this->result( 'failed', 'credential_rejected', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub rejected the selected credential. Choose a valid credential and try again.' . $access_suffix ),
			'not_found' => $this->result( 'failed', 'repository_not_found_or_no_access', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub could not find the repository, or the credential cannot manage its webhooks.' . $access_suffix ),
			'redirect_blocked' => $this->result( 'failed', 'redirect_blocked', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub redirected the request somewhere that is not allowed. Nothing was changed on GitHub.' ),
			'plan_feature_unavailable' => $this->result( 'failed', 'plan_feature_unavailable', $hook_id, $this->unknown_configuration(), 'unknown', 'This GitHub plan does not include the requested webhook feature.' ),
			'http_timeout' => $this->transport_failure_result( 'http_timeout', $hook_id, $nothing_changed ),
			'response_too_large' => $this->result( 'failed', 'response_too_large', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub rejected the webhook request as too large.' ),
			'bad_request', 'unprocessable', 'gone', 'http_4xx_other' => $this->result( 'failed', 'http_4xx_other', $hook_id, $this->unknown_configuration(), 'unknown', 'GitHub rejected the fixed webhook inputs.' ),
			default => $nothing_changed ? $this->refused_before_change( $fallback_code ) : $this->uncertain( $fallback_code, $hook_id ),
		};
	}

	private function transport_failure_result( string $code, ?string $hook_id, bool $nothing_changed ): RepositoryWebhookOperationResult {
		if ( 'request_encoding_failed' === $code ) {
			return $this->result( 'failed', 'request_encoding_failed', $hook_id, $this->unknown_configuration(), 'unknown', 'The webhook request payload could not be encoded. Nothing was changed on GitHub.' );
		}

		$state       = $nothing_changed ? 'failed' : 'ambiguous';
		$remediation = match ( $code ) {
			'http_timeout' => $nothing_changed
				? 'GitHub took too long to respond. Nothing was changed on GitHub.'
				: 'GitHub took too long to respond; the outcome is unknown.',
			'dns_failed' => $nothing_changed
				? 'This site could not look up GitHub. Nothing was changed on GitHub.'
				: 'This site could not look up GitHub; the outcome is unknown.',
			'tls_failed' => $nothing_changed
				? 'This site could not make a secure connection to GitHub. Nothing was changed on GitHub.'
				: 'This site could not make a secure connection to GitHub; the outcome is unknown.',
			'blocked_by_site' => $nothing_changed
				? 'This site blocks outbound requests to GitHub. Nothing was changed on GitHub.'
				: 'This site blocks outbound requests to GitHub; the outcome is unknown.',
			default => $nothing_changed
				? 'GitHub could not be reached. Nothing was changed on GitHub.'
				: 'GitHub could not be reached; the outcome is unknown.',
		};

		return $this->result( $state, $code, $hook_id, $this->unknown_configuration(), 'unknown', $remediation );
	}

	private function rate_limit_result( string $code, #[\SensitiveParameter] mixed $response, ?string $hook_id, bool $nothing_changed ): RepositoryWebhookOperationResult {
		$state = $nothing_changed ? 'failed' : 'ambiguous';
		$base  = $nothing_changed
			? 'GitHub rate limited the request. Nothing was changed on GitHub.'
			: 'GitHub rate limited the request. Wait, then validate; the outcome was not confirmed.';
		$wait  = $this->rate_limit_wait_suffix( $response );

		return $this->result( $state, $code, $hook_id, $this->unknown_configuration(), 'unknown', $base . $wait );
	}

	private function rate_limit_wait_suffix( #[\SensitiveParameter] mixed $response ): string {
		$seconds = GitHubHttpClient::rate_limit_retry_after( $response );
		if ( null === $seconds ) {
			$reset_at = GitHubHttpClient::rate_limit_reset_at( $response );
			$now      = time();
			if ( null !== $reset_at && $reset_at > $now && $reset_at <= $now + GitHubHttpClient::MAX_RETRY_AFTER ) {
				$seconds = $reset_at - $now;
			}
		}
		if ( null === $seconds || $seconds < 1 ) {
			return '';
		}
		if ( $seconds < 60 ) {
			return ' Try again in less than a minute.';
		}
		$minutes = (int) ceil( $seconds / 60 );

		return 1 === $minutes
			? ' Try again in about 1 minute.'
			: ' Try again in about ' . $minutes . ' minutes.';
	}

	/** Refusal stopped before any remote mutation, so nothing on GitHub changed. */
	private function refused_before_change( string $code ): RepositoryWebhookOperationResult {
		return $this->result( 'failed', $code, null, $this->unknown_configuration(), 'unknown', 'Inspect the provider state before retrying; automatic retry is disabled.' );
	}

	private function remove_readback_unavailable_result(
		RepositoryWebhookOperationResult $readback_failure,
		?string $hook_id
	): RepositoryWebhookOperationResult {
		if ( in_array(
			$readback_failure->code(),
			array(
				'http_timeout',
				'dns_failed',
				'tls_failed',
				'blocked_by_site',
				'transport_other',
				'rate_limited',
				'rate_limited_secondary',
			),
			true
		) ) {
			$detail = $readback_failure->to_array()['remediation'];
			if ( '' !== $detail ) {
				return $this->result(
					'ambiguous',
					'remove_readback_unavailable',
					$hook_id,
					$this->unknown_configuration(),
					'unknown',
					'Webhook removal could not be confirmed: ' . $detail
				);
			}
		}

		return $this->uncertain( 'remove_readback_unavailable', $hook_id );
	}

	private function uncertain( string $code, ?string $hook_id = null ): RepositoryWebhookOperationResult {
		return $this->result( 'ambiguous', $code, $hook_id, $this->unknown_configuration(), 'unknown', 'Inspect the provider state before retrying; automatic retry is disabled.' );
	}

	/** @param array{endpoint:string,events:string,content_type:string,active:string} $configuration */
	private function result( string $state, string $code, ?string $hook_id, array $configuration, string $delivery, string $remediation ): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult( $state, $code, $this->now(), $hook_id, $configuration, $delivery, $remediation );
	}

	/** @return array{endpoint:string,events:string,content_type:string,active:string} */
	private function unknown_configuration(): array {
		return array(
			'endpoint'     => 'unknown',
			'events'       => 'unknown',
			'content_type' => 'unknown',
			'active'       => 'unknown',
		);
	}

	private function now(): string {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}
}
