<?php


declare(strict_types=1);

use RAN\Extension\ExtensionMetadata;
use RAN\Provider\ProviderCapability;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\Support\ArchivePreparationFlow;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\Support\PaginatedBrowser;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RAN\RepositoryProvider\Support\StatelessWebhookLifecycleRunner;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
$core_root = getenv( 'RAN_BOOSTER_CORE_PATH' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
$core_root = false === $core_root ? '' : rtrim( $core_root, '/\\' );
if ( '' === $core_root || ! is_file( $core_root . '/autoload.php' ) ) {
	throw new RuntimeException( 'RAN_BOOSTER_CORE_PATH must point at the exact certified Booster checkout.' );
}

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Supply the exact WordPress or Core capability constant consumed by the host-contract fixture.
	define( 'ABSPATH', __DIR__ . '/' );
}
require $core_root . '/autoload.php';

$core_plugin = file_get_contents( $core_root . '/ran-booster.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Exact certified source contract. Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
if ( ! is_string( $core_plugin )
	|| 1 !== preg_match( "/define\( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 \);/", $core_plugin )
	|| 17 !== ( new ReflectionClass( ProviderRegistry::class ) )->getConstant( 'API_VERSION' )
) {
	throw new RuntimeException( 'Unexpected Provider API generation.' );
}
if ( ! class_exists( ProviderRegistrationContext::class ) ) {
	throw new RuntimeException( 'Provider API 17 registration context is unavailable.' );
}

/** @return string */
function ran_booster_github_provider_type_name( ?ReflectionType $type ): string {
	if ( ! $type instanceof ReflectionNamedType ) {
		throw new RuntimeException( 'The certified provider contract contains an unsupported composite or missing type.' );
	}

	$name = $type->getName();
	if ( $type->allowsNull() && 'mixed' !== $name && 'null' !== $name ) {
		return '?' . $name;
	}

	return $name;
}

/**
 * @param list<array{0:string,1:string}> $expected_parameters
 */
function ran_booster_github_provider_assert_method( string $interface_name, string $method, array $expected_parameters, string $expected_return ): void {
	$reflection = new ReflectionMethod( $interface_name, $method );
	$parameters = $reflection->getParameters();
	if ( count( $expected_parameters ) !== count( $parameters ) ) {
		throw new RuntimeException( "Unexpected parameter count for {$interface_name}::{$method}()." ); // Dependency-free CI contract failure only.
	}

	foreach ( $expected_parameters as $index => $expected_parameter ) {
		$parameter = $parameters[ $index ];
		if ( $parameter->getName() !== $expected_parameter[0] || ran_booster_github_provider_type_name( $parameter->getType() ) !== $expected_parameter[1] ) {
			throw new RuntimeException( "Unexpected parameter contract for {$interface_name}::{$method}()." ); // Dependency-free CI contract failure only.
		}
	}

	if ( ran_booster_github_provider_type_name( $reflection->getReturnType() ) !== $expected_return ) {
		throw new RuntimeException( "Unexpected return contract for {$interface_name}::{$method}()." ); // Dependency-free CI contract failure only.
	}
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
$contracts = array(
	RepositoryProvider::class                         => array(
		'get_metadata'             => array( array(), ProviderMetadata::class ),
		'get_provider_diagnostics' => array( array(), ProviderDiagnostics::class ),
		'resolve_repository'       => array( array( array( 'request', RepositoryLookupRequest::class ) ), RepositoryDescriptor::class ),
		'prepare_archive'          => array( array( array( 'request', ArchiveRequest::class ) ), PreparedArchive::class ),
	),
	RepositoryBrowser::class                          => array(
		'browse_repositories'                   => array( array( array( 'request', RepositoryBrowseRequest::class ) ), RepositoryBrowseResult::class ),
		'get_public_repository_browse_metadata' => array( array(), '?' . PublicRepositoryBrowseMetadata::class ),
	),
	RepositoryBranchLister::class                     => array(
		'list_branches' => array( array( array( 'request', RepositoryBranchListRequest::class ) ), RepositoryBranchListResult::class ),
	),
	ProviderCredentialPolicy::class                   => array(
		'get_provider'                  => array( array(), ProviderCode::class ),
		'normalize_credential'          => array( array( array( 'metadata', 'array' ), array( 'secret', 'mixed' ) ), 'array' ),
		'get_constant_names'            => array( array(), 'array' ),
		'credential_from_constants'     => array( array( array( 'constants', 'array' ) ), '?array' ),
		'validate_submitted_credential' => array( array( array( 'metadata', 'array' ), array( 'secret', 'string' ) ), 'void' ),
	),
	ProviderWebhookPolicy::class                      => array(
		'get_provider'                    => array( array(), ProviderCode::class ),
		'get_retained_headers'            => array( array(), 'array' ),
		'get_signature_header'            => array( array(), 'string' ),
		'normalize_webhook'               => array( array( array( 'metadata', 'array' ), array( 'secret', 'mixed' ) ), 'array' ),
		'authorize_webhook'               => array(
			array(
				array( 'verification', SignedWebhookVerification::class ),
				array( 'repository_authority_id', 'string' ),
				array( 'repository', 'string' ),
			),
			'bool',
		),
		'repository_target_matches'       => array( array( array( 'target', 'string' ), array( 'repository_locator', 'string' ) ), 'bool' ),
		'repository_webhook_settings_url' => array( array( array( 'locator', 'string' ) ), '?string' ),
	),
	AuthenticatedWebhookDeliveryEvidenceReader::class => array(
		'latest_authenticated_delivery' => array( array(), '?' . AuthenticatedWebhookDeliveryEvidence::class ),
		'has_webhook_profile'           => array( array(), 'bool' ),
	),
	RepositoryReleaseSupport::class                   => array(
		'expected_update_uri' => array( array( array( 'repository', RepositoryReference::class ) ), 'string' ),
		'release_details_url' => array( array( array( 'repository', RepositoryReference::class ), array( 'tag', 'string' ) ), 'string' ),
		'list_releases'       => array(
			array(
				array( 'repository', RepositoryReference::class ),
				array( 'conditional', 'array' ),
				array( 'asset_binding', 'bool' ),
			),
			'array',
		),
		'resolve_release'     => array(
			array(
				array( 'repository', RepositoryReference::class ),
				array( 'provider_release_id', 'string' ),
				array( 'expected_tag', '?string' ),
			),
			'array',
		),
	),
	RepositoryWebhookLifecycle::class                 => array(
		'upsert' => array(
			array(
				array( 'repository_id', 'string' ),
				array( 'repository', 'string' ),
				array( 'callback_url', 'string' ),
				array( 'credential_profile_id', '?string' ),
				array( 'signing_secret', 'string' ),
			),
			RepositoryWebhookOperationResult::class,
		),
		'check'  => array(
			array(
				array( 'repository_id', 'string' ),
				array( 'repository', 'string' ),
				array( 'callback_url', 'string' ),
				array( 'credential_profile_id', '?string' ),
			),
			RepositoryWebhookOperationResult::class,
		),
		'ping'   => array(
			array(
				array( 'repository_id', 'string' ),
				array( 'repository', 'string' ),
				array( 'callback_url', 'string' ),
				array( 'credential_profile_id', '?string' ),
			),
			RepositoryWebhookOperationResult::class,
		),
		'delete' => array(
			array(
				array( 'repository_id', 'string' ),
				array( 'repository', 'string' ),
				array( 'callback_url', 'string' ),
				array( 'credential_profile_id', '?string' ),
			),
			RepositoryWebhookOperationResult::class,
		),
	),
);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
foreach ( $contracts as $interface_name => $methods ) {
	if ( ! interface_exists( $interface_name ) ) {
		throw new RuntimeException( "Required Booster host contract is unavailable: {$interface_name}" ); // Dependency-free CI contract failure only.
	}

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
	$actual_methods = get_class_methods( $interface_name );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
	$expected_methods = array_keys( $methods );
	sort( $actual_methods );
	sort( $expected_methods );
	if ( $actual_methods !== $expected_methods ) {
		throw new RuntimeException( "Unexpected method set for {$interface_name}." ); // Dependency-free CI contract failure only.
	}

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Retain this process-local CLI gate binding; this script never enters the WordPress runtime.
	foreach ( $methods as $method => $signature ) {
		ran_booster_github_provider_assert_method( $interface_name, $method, $signature[0], $signature[1] );
	}
}

if ( 'repository-webhook-management' !== ( new ReflectionClass( RepositoryWebhookLifecycle::class ) )->getConstant( 'OPERATION' )
	|| 4 !== ( new ReflectionClass( RepositoryWebhookLifecycle::class ) )->getConstant( 'VERSION' )
	|| ! ( new ReflectionClass( RepositoryWebhookLifecycle::class ) )->isSubclassOf( ProviderCapability::class )
	|| array() === ( new ReflectionMethod( RepositoryWebhookLifecycle::class, 'upsert' ) )->getParameters()[4]->getAttributes( \SensitiveParameter::class )
	|| array() === ( new ReflectionMethod( ProviderCredentialPolicy::class, 'normalize_credential' ) )->getParameters()[0]->getAttributes( \SensitiveParameter::class )
	|| array() === ( new ReflectionMethod( ProviderCredentialPolicy::class, 'normalize_credential' ) )->getParameters()[1]->getAttributes( \SensitiveParameter::class )
	|| array() === ( new ReflectionMethod( ProviderCredentialPolicy::class, 'validate_submitted_credential' ) )->getParameters()[0]->getAttributes( \SensitiveParameter::class )
	|| array() === ( new ReflectionMethod( ProviderCredentialPolicy::class, 'validate_submitted_credential' ) )->getParameters()[1]->getAttributes( \SensitiveParameter::class )
) {
	throw new RuntimeException( 'Unexpected webhook lifecycle V4 or credential policy host contract.' );
}
if ( ! class_exists( ProviderFailure::class )
	|| ! ( new ReflectionClass( ProviderFailure::class ) )->hasProperty( 'source_code' )
	|| ! class_exists( ProviderRequestFailed::class )
	|| ! ( new ReflectionClass( ProviderRegistry::class ) )->hasMethod( 'supersede_github' )
) {
	throw new RuntimeException( 'Required Booster beta.51 carrier or supersession contract is unavailable.' );
}

// Historical selection, extension metadata, and API 16 release rejection contracts.
( static function (): void {
	foreach ( array(
		array( ArchiveRequest::class, 'selected_commit', '?string', null ),
		array( ProviderMetadata::class, 'archive_api_version', 'int', 1 ),
		array( ProviderMetadata::class, 'extension', '?' . ExtensionMetadata::class, null ),
		array( ProviderSetupMetadata::class, 'releases_documentation_url', '?string', null ),
	) as $contract ) {
		$property    = new ReflectionProperty( $contract[0], $contract[1] );
		$constructor = new ReflectionMethod( $contract[0], '__construct' );
		$matched     = null;
		foreach ( $constructor->getParameters() as $candidate ) {
			if ( $candidate->getName() === $contract[1] ) {
				$matched = $candidate;
				break;
			}
		}
		if ( null === $matched || ! $property->isPublic() || ran_booster_github_provider_type_name( $property->getType() ) !== $contract[2] || ! $matched->isDefaultValueAvailable() || $matched->getDefaultValue() !== $contract[3] ) {
			throw new RuntimeException( 'Required API 16 metadata or archive host contract is unavailable.' );
		}
	}

	if ( ! class_exists( ExtensionMetadata::class ) ) {
		throw new RuntimeException( 'Shared ExtensionMetadata contract is unavailable.' );
	}

	foreach ( array( RepositoryBrowser::class, RepositoryBranchLister::class, RepositoryReleaseSupport::class ) as $capability ) {
		if ( ! ( new ReflectionClass( $capability ) )->isSubclassOf( ProviderCapability::class ) ) {
			throw new RuntimeException( 'Required API 17 capability is not a ProviderCapability.' );
		}
	}

	foreach ( array(
		ArchivePreparationFlow::class,
		BoundedHttpClient::class,
		OperationRefused::class,
		PaginatedBrowser::class,
		StandardCredentialPolicy::class,
		StandardWebhookPolicy::class,
		StatelessWebhookLifecycleRunner::class,
	) as $support_class ) {
		if ( ! class_exists( $support_class ) ) {
			throw new RuntimeException( "Required API 17 Support SDK class is unavailable: {$support_class}" );
		}
	}

	if ( ! class_exists( RepositoryReleaseRejected::class )
		|| 16 !== ( new ReflectionClass( RepositoryReleaseRejected::class ) )->getConstant( 'MAX_FAILURES' ) ) {
		throw new RuntimeException( 'API 17 RepositoryReleaseRejected contract is unavailable.' );
	}
	foreach ( array(
		'for_reason'      => array( 'string', 'mixed', '?Throwable' ),
		'from_failures'   => array( 'array', '?Throwable' ),
		'failures'        => array(),
		'primary_failure' => array(),
		'primary_reason'  => array(),
		'reasons'         => array(),
	) as $method_name => $param_types ) {
		$method = new ReflectionMethod( RepositoryReleaseRejected::class, $method_name );
		if ( ! $method->isPublic() || count( $param_types ) !== count( $method->getParameters() ) ) {
			throw new RuntimeException( 'API 17 RepositoryReleaseRejected method contract is unavailable.' );
		}
		foreach ( $param_types as $index => $expected_type ) {
			if ( ran_booster_github_provider_type_name( $method->getParameters()[ $index ]->getType() ) !== $expected_type ) {
				throw new RuntimeException( 'API 17 RepositoryReleaseRejected parameter contract is unavailable.' );
			}
		}
	}
} )();
