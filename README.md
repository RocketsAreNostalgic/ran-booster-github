# RAN Booster GitHub Provider

> Requires Provider API 17 (`RepositoryReleaseSupport` + `RepositoryWebhookLifecycle` v4). CI pins Core (`47b8b421f3dd2058c01fe4396ddfced9365ced5c`, post-`#2160`) for the Provider API 17 / v4 contract definitions; in-plugin release-workflow assistance is retired in favour of Core's standalone tag-triggered workflow snippet (`RocketsAreNostalgic/ran-booster#1252`).

`rocketsarenostalgic/booster-github` is the first-party GitHub implementation for
[RAN Booster](https://github.com/RocketsAreNostalgic/ran-booster). It is a
**Composer library**, not an installable WordPress plugin. Ordinary Booster
users install Booster, which pins and bundles an immutable Provider release in
its runtime archive; they do not install or activate this package separately.

## What it provides

The Provider resolves and browses GitHub repositories, prepares archives,
validates credentials, normalizes and manages webhooks, supplies diagnostics,
and lists and resolves GitHub releases for Booster Core's shared release
custody and update pipeline.

Booster supplies the public provider contracts and owns registration, credential
custody, policy, deployment orchestration and administrator screens. This package
implements those contracts under `RAN\BoosterGitHubProvider\V1`; it has no
production dependency on the whole `ran/booster` Composer package. Bundling does
not grant it a private host API or extra mutation authority.

## Versions and compatibility

Published package versions are listed in
[GitHub Releases](https://github.com/RocketsAreNostalgic/ran-booster-github/releases).
This revision's Composer dependencies and host compatibility requirements are listed below.
[Composer metadata](composer.json) declares PHP and package dependencies; the
WordPress and Provider API requirements are host contracts, not Composer checks.

| Requirement | Contract |
| --- | --- |
| PHP | `^8.3` |
| WordPress host | WordPress 7.0+ through a compatible Booster host |
| Outer Provider API | Exactly `17`; not compatible with API 16 or earlier |
| Webhook lifecycle capability | Stateless `RepositoryWebhookLifecycle` (`repository-webhook-management/4`) |
| Shared repository paths | `ran/updater-support ^1.0.0-beta.12`, locked `beta.16` |
| Release custody & updater | Owned by Booster Core (`ran/wp-release-updater` Protocol 13); this library has no direct `ran/wp-release-updater` dependency |

The package version, `V1` PHP namespace, and outer Provider API are separate
contracts. Do not infer host compatibility from matching version numbers.

**Use the Provider version bundled with your chosen Booster release.** CI qualifies the API 17 / v4 contract definitions against Core (`47b8b421f3dd`), as named in the `host-contract` job in [CI](.github/workflows/ci.yml). Earlier API 16 or webhook v3 hosts are not supported. Package analysis and unit tests do not substitute for installed-site or UI acceptance.

This is prerelease software. Pin an immutable release and retain the consuming
application's lockfile. Public contracts and prerelease persistence formats can
change between betas. Review [release notes](CHANGELOG.md) and the host's
compatibility contract before adopting a different version.

## Deliberate development use

For package development or a controlled host-integration experiment, clone this
repository and select the release or development revision you intend to test.
To inspect and validate a published package, choose its immutable tag from
GitHub Releases and set `provider_tag` to that exact tag before running:

```bash
git clone https://github.com/RocketsAreNostalgic/ran-booster-github.git
cd ran-booster-github
git checkout --detach "${provider_tag:?Set provider_tag to an immutable published tag}"
composer install --no-interaction --prefer-dist --no-progress
composer check
```

The local gate requires PHP 8.3+, Composer and Node 24.21.0. Node serves the
release-control tests, not a browser frontend. See [CONTRIBUTING.md](CONTRIBUTING.md)
for the additional required host-backed checks and exact candidate checkout.
Composer installation alone does not provide WordPress, Booster's interfaces,
registration or an operational standalone application.

When changing the Provider-owned GitHub documentation or its translations, also
run `bash scripts/check-documentation-catalog.sh`. It requires WP-CLI 2.12 and
GNU gettext (`msgfmt` and `msgunfmt`) to regenerate and compare the package POT,
compile its test-only localization fixtures, and inspect the committed release archive.
The package ships English source strings and the POT only. Its package-relative
loader can resolve a future `languages/ran-booster-github-provider-*.mo` runtime
catalog, but no production translation or locale delivery is claimed here. The
French and Spanish PO files under `tests/fixtures/documentation-i18n` are test
fixtures compiled into temporary MOs by that check.

A custom Composer root must declare the required VCS repositories and explicit
prerelease allowances itself: Composer does not inherit dependency repository
configuration. Use the package's metadata and the selected host's locked
composition as references, then qualify that complete composition. Do not replace
files inside an installed Booster bundle or register a second bundled Provider.

## Construction and registration

The public factory is
[`GitHubProvider::create()`](src/GitHubProvider.php); its constructor is private.
It returns the host's `RepositoryProvider` contract. The factory accepts four
inputs: a provider-scoped credential store, authenticated webhook-delivery
evidence, an operation-guard callable, and an artifact-limit callable.

The following is the factory portion of a host composition. It is not a
standalone plugin bootstrap:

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

The host supplies these capabilities deliberately:

- `ProviderCredentialStore` and `AuthenticatedWebhookDeliveryEvidenceReader`
  are bound to the registered provider code; neither offers an arbitrary
  provider selector.
- `ProviderRegistrationContext` supplies fresh operation-level authorization
  (`operation_allowed()`) and the host-resolved artifact-size policy
  (`maximum_artifact_bytes()`). Forward both callables lazily as above so
  operations use live host policy; the context is not a service locator.

Booster registers the returned aggregate as `gh` with
`ProviderRegistry::register_with_credential_store( 'gh', $factory )` before firing
`ran_booster_register_providers`, then seals the registry. An external
composition must check the exact API-17 marker and supported runtime mode before
loading the implementation. Ordinary Booster already owns `gh`: trying to
register it again is rejected before the second factory receives credentials.
The [Example plugin](https://github.com/RocketsAreNostalgic/ran-booster-github-example)
is the maintained Composer consumer. It uses Core's explicit replacement selection
and consent boundary rather than registering a second `gh` implementation.

For the complete contract and lifecycle, use Core's
[Provider extension contract](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/provider-extension-contract.md)
and [registration and coexistence guide](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/provider-registration-and-coexistence.md).
Read the revision matching your host; these main-branch links describe current
development contracts.

## Passive construction and later operations

`GitHubProvider::create()` constructs collaborators and metadata. When WordPress
filter functions are available, it also attaches one package-local documentation
callback bound to that exact immutable metadata object. The callback contributes
only when Core supplies the same object as the optional ownership argument; it
does not read credentials, inspect selection, contact GitHub, or write state.
Construction does not otherwise register operational hooks, activate a plugin,
or fetch GitHub data; it stores only the injected contracts and lazy policy
callables.

Registration and later capability calls are separate lifecycle steps. Explicit
operations may read credentials or make network requests. Passive construction
is not a promise that all provider methods are side-effect free. Core retains
orchestration, release custody, native update registration, and final mutation
authority.

## Support and contributing

Report provider-specific defects in [this repository's issues](https://github.com/RocketsAreNostalgic/ran-booster-github/issues).
Host API, registry, custody, deployment and UI issues belong in
[Booster's tracker](https://github.com/RocketsAreNostalgic/ran-booster/issues).
Follow [SECURITY.md](SECURITY.md) for private vulnerability reporting and its
fallback contact procedure; keep sensitive details out of public issues.

Maintainers should use [CONTRIBUTING.md](CONTRIBUTING.md) for quality commands,
[RELEASING.md](RELEASING.md) for publication and trust requirements, and
[AGENTS.md](AGENTS.md) for the repository engineering contract. The package is
licensed under [GPL-2.0-or-later](LICENSE).

## Legal and trademark notices

Rockets Are Nostalgic™ and RAN Booster™ are trademarks of Rockets Are Nostalgic.
The GPL lets you use, modify, and share this package, including its code and
documentation, but it does not grant rights to use those names or our logos as
the brand of your own version or to suggest affiliation or endorsement.

GitHub and WordPress are trademarks of their respective owners. Rockets Are
Nostalgic is independent and is not affiliated with, sponsored by, or endorsed
by GitHub, Inc. or the WordPress Foundation. See [NOTICE.md](NOTICE.md) for
third-party icon attribution and notices.

## Host failure reporting and contract boundaries

Branch-head failures carry Core's `ProviderFailure` via `ProviderRequestFailed`. A branch 404 becomes `ref_not_found` only after one bounded,
redirect-disabled branch-list request proves Contents read access with the same
authentication. Repository metadata access alone does not establish that
permission. An unavailable or malformed probe keeps
`repository_not_found_or_no_access`; it does not prove that a branch was deleted.
A probe that observes the requested branch again also keeps that uncertainty.
The probe requests at most one branch, caps the response at 65,536 bytes and
never paginates. A 410 carries `ref_not_found` without a probe.

Branch redirects carry `redirect_blocked`. The provider never follows the
redirect, infers a rename or carries its destination.
Successful branch checks still require the requested branch name and a valid
commit. These producer outcomes do not implement Core's branch-check wording or
deleted-push Activity.

Browse, lookup, revision, branch and path request failures also carry `ProviderFailure`.
Authentication rejection, permission denial, rate limits and real HTTP
4xx/5xx replies retain their known status; rate limits retain validated numeric
retry/reset facts. A refused redirect stays blocked. Invalid replies and bounded
browse-body overflows carry their existing response reasons. Core maps a carried
`response_too_large` to `provider_unavailable`, including the 413 case.

WordPress's documented `http_request_not_executed` code establishes
`blocked_by_site`. Its generic `http_request_failed` code establishes only
`transport_other`: the provider never derives timeout, DNS, TLS or unsafe-URL
causes from its message.

Credential validation keeps its existing result factories and attaches `ProviderFailure`.
Missing material, invalid stored shape and a failed store
read are distinct from GitHub rejecting authentication or denying permission.
If a 401 also supplies a valid expiration header whose date has passed, the
failure carries `credential_expired` and that UTC date. Missing or malformed
headers do not prove expiration; success and permission denial retain their
actual outcomes.

Partial repository lists keep the existing coarse contract. Transport/upstream
failures and rejected repository entries use `PROVIDER`; actual local call,
result and byte bounds use `LIMIT`. Valid repositories remain available, and
intentional public/private filtering is not a rejected-entry report. Fine-grained
partial causes, counts and retry facts need a future Core contract. Diagnostics
distinguishes authentication rejection from permission denial and retains an
unexpected failure for Core to log without showing its message.

Transport failures carry `wp_http.` followed by the original string from
`WP_Error::get_error_code()` in `ProviderFailure::source_code`.
This origin identifies WordPress's HTTP layer: a filter or another plugin can
supply that error code. It does not establish that WordPress core authored it.
GitHub SAML SSO 403 challenges carry `github.sso_required`.

Core screens each whole reference, including its origin, without changing its
spelling. Its 64-byte limit includes the origin. Rejected, non-string and
overlong diagnostics are omitted; the provider does not trim, lowercase,
truncate, coerce or retry another spelling.
The reference never changes the closed failure reason, legacy code, retry facts
or wording. Other HTTP-status and local failures keep an absent source code;
GitHub messages, headers, bodies and exception codes do not supply one.

Release listings return bounded candidate metadata, `search_exhausted`,
conditional validation headers, and rate-limit facts for Core's Protocol 13
custody layer. `resolve_release()` verifies repository identity, release
metadata, ZIP asset rules, and exact commit resolution, returning Hop-1
download descriptors (`Accept: application/octet-stream` and a fresh on-demand
`authorize` closure for private repositories) while Core owns archive download,
verification, inspection, and installation. Domain release rejections carry
every independent bounded reason in check order via `RepositoryReleaseRejected`,
while operational/transport release failures carry `ProviderFailure` via
`ProviderRequestFailed`.

Provider API 17 and stateless `RepositoryWebhookLifecycle`
(`repository-webhook-management/4`) replace earlier API 16 and API 14 / webhook v3
contracts, and in-plugin release-workflow assistance (`RepositoryReleaseWorkflowManagementV3`/`V4`)
is retired. Core owns webhook installation storage, durable activity history,
release custody, and replacement selection (`ProviderRegistry::supersede_github`);
`GitHubProvider::create()` keeps passive construction and guarded operation lifetime.

`ProviderMetadata::archive_api_version` is 2. A selected commit must be a canonical
lowercase 40-character GitHub SHA. The provider rechecks repository identity, current
access and exact commit resolution both when preparing and immediately before mutation;
it never substitutes the current branch head. Neutral 64-character identities are
refused before credential or network access.
