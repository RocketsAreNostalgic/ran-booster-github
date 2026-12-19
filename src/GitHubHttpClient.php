<?php
/**
 * Shared GitHub HTTP helpers delegating transport/status/rate-limit classification to BoundedHttpClient.
 *
 * @package RAN\BoosterGitHubProvider
 */

declare(strict_types=1);

namespace RAN\BoosterGitHubProvider\V1;

use Closure;
use RAN\RepositoryProvider\Support\BoundedHttpClient;

/**
 * GitHub HTTP request construction, single-hop guarded transport, header access,
 * SSO detection, and BoundedHttpClient factory/delegates.
 *
 * @internal
 */
final class GitHubHttpClient {

	public const ORIGIN           = 'https://api.github.com';
	public const API_VERSION      = '2022-11-28';
	public const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';
	public const MAX_RETRY_AFTER  = 86400;

	/** @var list<int> */
	public const REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

	/**
	 * Construct a BoundedHttpClient pinned to https://api.github.com with standard GitHub API headers.
	 *
	 * @param (callable(): bool)|null                                      $operation_allowed Optional fresh operation guard.
	 * @param (callable(string, string, array<string, mixed>): mixed)|null $transport         Optional transport override.
	 */
	public static function bounded_client(
		?callable $operation_allowed = null,
		int $max_response_bytes = 262144,
		float $default_timeout = 15.0,
		?callable $transport = null
	): BoundedHttpClient {
		return new BoundedHttpClient(
			array( self::ORIGIN ),
			$max_response_bytes,
			$default_timeout,
			array(
				'Accept'               => 'application/vnd.github+json',
				'X-GitHub-Api-Version' => self::API_VERSION,
				'User-Agent'           => 'RAN-Booster',
			),
			$transport,
			$operation_allowed
		);
	}

	/**
	 * Build standard GitHub REST API request headers.
	 *
	 * @return array<string, string>
	 */
	public static function build_headers(
		string $accept = 'application/vnd.github+json',
		string $api_version = self::API_VERSION,
		?string $user_agent = 'RAN-Booster',
		#[\SensitiveParameter] string $token = '',
		?string $content_type = null
	): array {
		$headers = array(
			'Accept'               => $accept,
			'X-GitHub-Api-Version' => $api_version,
		);
		if ( null !== $user_agent ) {
			$headers['User-Agent'] = $user_agent;
		}
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $content_type ) {
			$headers['Content-Type'] = $content_type;
		}

		return $headers;
	}

	/**
	 * Build bounded WordPress HTTP API request arguments with redirects disabled.
	 *
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	public static function build_request_args(
		float|int $timeout,
		#[\SensitiveParameter] array $headers,
		?int $limit_response_size = null,
		?string $method = null,
		#[\SensitiveParameter] ?string $body = null
	): array {
		$arguments = array();
		if ( null !== $method ) {
			$arguments['method'] = $method;
		}
		$arguments['timeout']     = $timeout;
		$arguments['redirection'] = 0;
		if ( null !== $limit_response_size ) {
			$arguments['limit_response_size'] = $limit_response_size;
		}
		$arguments['reject_unsafe_urls'] = true;
		$arguments['headers']            = $headers;
		if ( null !== $body ) {
			$arguments['body'] = $body;
		}

		return $arguments;
	}

	/**
	 * Execute one bounded, non-redirecting GitHub HTTP request with before/after operation-guard checks.
	 *
	 * @param array<string, mixed>                                  $arguments
	 * @param callable(string, string, array<string, mixed>): mixed $transport
	 * @return array{response:mixed,status:int,body:string,wp_error:bool}
	 */
	public static function send(
		string $method,
		string $url,
		#[\SensitiveParameter] array $arguments,
		callable $transport,
		?Closure $assert_operation = null
	): array {
		$request_args                       = $arguments;
		$request_args['redirection']        = 0;
		$request_args['reject_unsafe_urls'] = true;

		$assert_operation?->__invoke();
		$response = $transport( $method, $url, $request_args );
		$assert_operation?->__invoke();

		if ( self::is_wp_error_response( $response ) ) {
			return array(
				'response' => $response,
				'status'   => 0,
				'body'     => '',
				'wp_error' => true,
			);
		}

		if ( ! is_array( $response ) ) {
			return array(
				'response' => $response,
				'status'   => 0,
				'body'     => '',
				'wp_error' => false,
			);
		}

		return array(
			'response' => $response,
			'status'   => self::response_code( $response ),
			'body'     => self::response_body( $response ),
			'wp_error' => false,
		);
	}

	public static function is_redirect_status( int $status ): bool {
		return in_array( $status, self::REDIRECT_STATUSES, true );
	}

	/**
	 * Detect GitHub primary (429, or 403 with x-ratelimit-remaining: 0) and secondary
	 * (403 with numeric or HTTP-date retry-after) rate-limit responses.
	 */
	public static function is_rate_limited_response( mixed $response, int $status ): bool {
		$failure = BoundedHttpClient::classify_http_failure( $status, $response );

		return null !== $failure && in_array( $failure->reason, array( 'rate_limited', 'rate_limited_secondary' ), true );
	}

	/**
	 * Detect GitHub's `X-GitHub-SSO: required` authorization challenge on 403 responses
	 * without retaining or exposing the header's SSO URL.
	 */
	public static function is_sso_required_response( #[\SensitiveParameter] mixed $response, int $status ): bool {
		if ( 403 !== $status ) {
			return false;
		}

		foreach ( self::response_header_values( $response, 'x-github-sso' ) as $value ) {
			if ( 1 === preg_match( '/\Arequired(?:\s*;|\s|\z)/i', trim( $value ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Canonical classification for GitHub HTTP status codes and primary/secondary rate-limit signals.
	 *
	 * @return 'ok'|'bad_request'|'credential_rejected'|'plan_feature_unavailable'|'rate_limited'|'rate_limited_secondary'|'permission_denied'|'not_found'|'http_timeout'|'gone'|'response_too_large'|'ref_not_found'|'unprocessable'|'redirect_blocked'|'http_4xx_other'|'http_5xx'|'response_invalid'
	 */
	public static function classify_status( int $status, mixed $response = null ): string {
		if ( $status >= 200 && $status < 300 ) {
			return 'ok';
		}
		if ( 400 === $status ) {
			return 'bad_request';
		}
		if ( 404 === $status ) {
			return 'not_found';
		}
		if ( 410 === $status ) {
			return 'gone';
		}
		if ( 422 === $status ) {
			return 'unprocessable';
		}

		$failure = BoundedHttpClient::classify_http_failure( $status, $response );
		if ( null === $failure ) {
			return 'ok';
		}

		return match ( $failure->reason ) {
			'credential_rejected'      => 'credential_rejected',
			'plan_feature_unavailable' => 'plan_feature_unavailable',
			'rate_limited'             => 'rate_limited',
			'rate_limited_secondary'   => 'rate_limited_secondary',
			'permission_denied'        => 'permission_denied',
			'http_timeout'             => 'http_timeout',
			'response_too_large'       => 'response_too_large',
			'ref_not_found'            => 'ref_not_found',
			'redirect_blocked'         => 'redirect_blocked',
			'http_5xx'                 => 'http_5xx',
			'response_invalid'         => 'response_invalid',
			default                    => $status >= 400 && $status < 500 ? 'http_4xx_other' : 'response_invalid',
		};
	}

	public static function http_failure_reason( int $status ): string {
		return match ( true ) {
			402 === $status => 'plan_feature_unavailable',
			408 === $status => 'http_timeout',
			413 === $status => 'response_too_large',
			self::is_redirect_status( $status ) => 'redirect_blocked',
			$status >= 400 && $status < 500 => 'http_4xx_other',
			$status >= 500 && $status <= 599 => 'http_5xx',
			default => 'response_invalid',
		};
	}

	/**
	 * Parse Retry-After as whole seconds (1..86400), clamping oversized values and
	 * converting RFC 9110 IMF-fixdate strings relative to $now.
	 */
	public static function rate_limit_retry_after( #[\SensitiveParameter] mixed $response, ?int $now = null ): ?int {
		return BoundedHttpClient::classify_http_failure( 429, $response, now: $now )?->retry_after;
	}

	/**
	 * Parse X-RateLimit-Reset as a positive Unix timestamp.
	 */
	public static function rate_limit_reset_at( #[\SensitiveParameter] mixed $response ): ?int {
		return BoundedHttpClient::classify_http_failure( 429, $response )?->reset_at;
	}

	/**
	 * Classify a WordPress HTTP transport error into a closed Core transport reason
	 * without exposing raw error text.
	 *
	 * @return 'blocked_by_site'|'http_timeout'|'dns_failed'|'tls_failed'|'transport_other'
	 */
	public static function transport_reason( #[\SensitiveParameter] mixed $error ): string {
		$reason = BoundedHttpClient::classify_wp_error( $error )->reason;

		return in_array( $reason, array( 'blocked_by_site', 'http_timeout', 'dns_failed', 'tls_failed', 'transport_other' ), true )
			? $reason
			: 'transport_other';
	}

	public static function http_source_code( #[\SensitiveParameter] mixed $error ): ?string {
		return BoundedHttpClient::classify_wp_error( $error )->source_code;
	}

	public static function is_wp_error_response( mixed $response ): bool {
		if ( function_exists( __NAMESPACE__ . '\\is_wp_error' ) || function_exists( 'is_wp_error' ) ) {
			return is_wp_error( $response );
		}

		return $response instanceof \WP_Error;
	}

	public static function response_code( mixed $response ): int {
		if ( ! is_array( $response ) ) {
			return 0;
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_response_code' ) || function_exists( 'wp_remote_retrieve_response_code' ) ) {
			return (int) wp_remote_retrieve_response_code( $response );
		}

		$code = is_array( $response['response'] ?? null ) ? ( $response['response']['code'] ?? 0 ) : 0;

		return is_int( $code ) || ( is_string( $code ) && is_numeric( $code ) ) ? (int) $code : 0;
	}

	public static function response_body( mixed $response ): string {
		if ( ! is_array( $response ) ) {
			return '';
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_body' ) || function_exists( 'wp_remote_retrieve_body' ) ) {
			return (string) wp_remote_retrieve_body( $response );
		}

		return is_string( $response['body'] ?? null ) ? $response['body'] : '';
	}

	/**
	 * Report whether a named header is present on the HTTP response, even when its value is empty.
	 */
	public static function has_response_header( mixed $response, string $header ): bool {
		if ( ! is_array( $response ) ) {
			return false;
		}

		$headers = $response['headers'] ?? null;
		if ( is_array( $headers ) ) {
			$needle = strtolower( $header );
			foreach ( array_keys( $headers ) as $name ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					return true;
				}
			}
			return false;
		}

		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			return null !== $headers->getValues( $header ) || null !== $headers->getValues( strtolower( $header ) );
		}

		if ( $headers instanceof \ArrayAccess ) {
			return $headers->offsetExists( $header ) || $headers->offsetExists( strtolower( $header ) );
		}

		return array() !== self::response_header_values( $response, $header );
	}

	/**
	 * Return one normalized header string, preserving array-valued duplicate headers.
	 */
	public static function response_header( mixed $response, string $header ): string {
		$values = array();
		foreach ( self::response_header_values( $response, $header ) as $value ) {
			if ( '' !== trim( $value ) ) {
				$values[] = $value;
			}
		}

		if ( array() === $values ) {
			return '';
		}
		if ( 1 === count( $values ) ) {
			return $values[0];
		}

		$trimmed = array_values( array_unique( array_map( 'trim', $values ) ) );
		if ( 1 === count( $trimmed ) ) {
			return $values[0];
		}

		return implode( ', ', $values );
	}

	/**
	 * Return all string values carried by a response header, reading individual lines from
	 * WordPress Requests header objects via getValues() when available so duplicate headers
	 * are not lost to comma-joining.
	 *
	 * @return list<string>
	 */
	public static function response_header_values( mixed $response, string $header ): array {
		if ( ! is_array( $response ) ) {
			return array();
		}

		$headers = $response['headers'] ?? null;
		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			$values = $headers->getValues( $header );
			if ( null === $values ) {
				$values = $headers->getValues( strtolower( $header ) );
			}

			return self::header_value_list( $values );
		}

		if ( function_exists( __NAMESPACE__ . '\\wp_remote_retrieve_header' ) || function_exists( 'wp_remote_retrieve_header' ) ) {
			return self::header_value_list( wp_remote_retrieve_header( $response, $header ) );
		}

		if ( is_array( $headers ) ) {
			if ( array_key_exists( $header, $headers ) ) {
				return self::header_value_list( $headers[ $header ] );
			}
			$needle = strtolower( $header );
			foreach ( $headers as $name => $value ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					return self::header_value_list( $value );
				}
			}

			return array();
		}

		if ( $headers instanceof \ArrayAccess ) {
			$lower = strtolower( $header );
			if ( $headers->offsetExists( $header ) ) {
				return self::header_value_list( $headers->offsetGet( $header ) );
			}
			if ( $headers->offsetExists( $lower ) ) {
				return self::header_value_list( $headers->offsetGet( $lower ) );
			}
		}

		return array();
	}

	/**
	 * @return list<string>
	 */
	private static function header_value_list( mixed $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$list = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) ) {
				$list[] = $item;
			}
		}

		return $list;
	}
}
