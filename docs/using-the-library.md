# Using the library

**GitHub provider technical documentation** · Rockets Are Nostalgic

---

This page is for developers integrating `rocketsarenostalgic/booster-github` into RAN Booster or a custom replacement plugin. It covers constructing the provider, passive construction rules, registration and supersession, and custom Composer setup.

## Construct the provider

[`GitHubProvider::create()`](../src/GitHubProvider.php) is the only public entry point; the constructor is private. Pass it from a host registration factory so Core injects scoped capabilities and live policy callables:

```php
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\RepositoryProvider;

$factory = static function (
	ProviderCredentialStore $credentials,
	AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
	ProviderRegistrationContext $registration_context
): RepositoryProvider {
	return GitHubProvider::create(
		$credentials,
		$delivery_evidence,
		$registration_context->operation_allowed( ... ),
		$registration_context->maximum_artifact_bytes( ... )
	);
};
```

| Parameter | Type | Purpose |
| --- | --- | --- |
| `$credentials` | `ProviderCredentialStore` | Scoped to the registered provider code (`gh`); cannot read another provider's credentials. |
| `$delivery_evidence` | `AuthenticatedWebhookDeliveryEvidenceReader` | Scoped to `gh`; supplies webhook profile presence and latest authenticated push delivery evidence for diagnostics. |
| `$operation_guard` | `callable(): bool` | Required. A liveness check called before and after credential reads and outbound HTTP calls. Returning `false` or throwing aborts the operation with `OperationRefused` so stale code cannot mix with a mid-request update. |
| `$maximum_artifact_bytes` | `callable(): int` | Required. A lazy ceiling in bytes for release ZIP asset size checks in `list_releases()` and `resolve_release()`. |

Forward `$registration_context->operation_allowed( ... )` and `$registration_context->maximum_artifact_bytes( ... )` lazily rather than caching their values at registration time, so every operation sees current host policy.

## Passive construction and later operations

`GitHubProvider::create()` constructs its collaborators and immutable `ProviderMetadata`. When WordPress's `add_filter()` function is available, it also attaches a single package-local callback on `ran_booster_documentation_sections_after_provider_gh`, bound by object identity to that exact `ProviderMetadata` instance. The callback renders only when Core passes that same metadata object; it never reads credentials, contacts GitHub, or writes state.

Construction registers no other hooks, activates nothing, and makes no network requests. Later calls to capability methods (`resolve_repository()`, `browse_repositories()`, `list_branches()`, `prepare_archive()`, `list_releases()`, `resolve_release()`, `upsert()`, and so on) do read scoped credentials and perform outbound HTTPS calls to `https://api.github.com`. Core retains orchestration, release custody, native update registration, and final mutation authority.

## Register or replace GitHub support

Before loading any class from this library in an external plugin, check that Booster is running in single-site mode (`! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'single_site_supported' === RAN_BOOSTER_RUNTIME_MODE`) and provides exact Provider API `17` (`defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && 17 === RAN_BOOSTER_PROVIDER_API_VERSION`). Checking for an exact API version keeps a site from breaking if a future Booster release changes an interface.

Booster keeps the `gh` code for GitHub. It fires `ran_booster_register_providers` first, then builds its own copy of this library. If a plugin has called `ProviderRegistry::supersede_github()`, Booster uses that instead, and doesn't fall back to its own copy if the plugin's fails.

**If you build your replacement on this library, give your copy a namespace prefix.** Booster refuses a replacement whose class is still in `RAN\BoosterGitHubProvider`, and GitHub is then unavailable until you fix or deactivate your plugin. Your factory calls `create()` on the prefixed class, with the same four values.

[How do I replace GitHub support?](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/01-git-providers.md#how-do-i-replace-github-support) in Booster's guide has the code, the other rules, and what happens when two plugins try. [RAN Booster GitHub Example](https://github.com/RocketsAreNostalgic/ran-booster-github-example) shows how to add the prefix when you build the plugin.

## Custom Composer roots and translations

Because `rocketsarenostalgic/booster-github` and `rocketsarenostalgic/updater-support` are not on Packagist, any custom Composer root must declare their Git VCS `repositories` and prerelease stability itself — Composer does not inherit `repositories` from dependencies. Pin immutable release tags, keep your lockfile, and qualify the full assembled host before deploying. Never replace files inside an installed Booster bundle.

The library ships English documentation strings (`src/GitHubDocumentation.php`) and a POT catalog (`languages/ran-booster-github-provider.pot`). `GitHubTranslations` can load a runtime `languages/ran-booster-github-provider-<locale>.mo` file if present, though no compiled `.mo` files ship in this package today. The French and Spanish `.po` files under `tests/fixtures/documentation-i18n/` are test fixtures only.

When you change `src/GitHubDocumentation.php` or a translation, run `bash scripts/check-documentation-catalog.sh`. It needs WP-CLI and GNU gettext.

For local development setup and quality checks, see [Contributing](../CONTRIBUTING.md).

## Where next

- [Failure reporting and contract boundaries](failure-reporting.md): how GitHub HTTP, transport, credential, branch, archive, webhook, and release errors map to Core contracts.
- [Release listing failures](release-list-failures.md): release listing bounds, conditional requests, and failure behavior.
- [Git providers](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/01-git-providers.md): Booster's overview of building a provider or replacing GitHub support.
- [Provider reference](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/03-provider-reference.md): Core's complete Provider API reference.
