# Failure reporting and contract boundaries

**GitHub provider technical documentation** · Rockets Are Nostalgic

---

This page is for Booster and provider developers. It documents how `rocketsarenostalgic/booster-github` translates GitHub API, transport, credential, branch, browse, archive, webhook, and release errors into Core's closed failure contracts.

## HTTP and transport failures

Browse, lookup, branch, revision, path, and release requests throw `ProviderRequestFailed` carrying a `ProviderFailure`. Every outbound request goes to `https://api.github.com` with redirects disabled (`redirection: 0`) and `reject_unsafe_urls: true`.

| Signal | `ProviderFailure::$reason` | Notes |
| --- | --- | --- |
| HTTP 401 | `credential_rejected` (or `credential_expired` during validation) | Preserves HTTP status `401`. |
| HTTP 403 (non-rate-limit) | `permission_denied` | Adds `source_code: 'github.sso_required'` when `X-GitHub-SSO` is `required`, with or without a URL after it; never retains the SSO URL. |
| HTTP 403 with `X-RateLimit-Remaining: 0`, or any HTTP 429 not in the next row | `rate_limited` | Retains validated `retry_after` (1..86,400 s) and positive Unix `reset_at`. |
| HTTP 403 or 429 with a valid `Retry-After`, while `X-RateLimit-Remaining` is above 0 (or missing, for a 403) | `rate_limited_secondary` | Retains validated `retry_after` (1..86,400 s) and `reset_at`. |
| HTTP 301, 302, 303, 307, 308 | `redirect_blocked` | Redirects are never followed and never treated as a rename. |
| HTTP 404 | `repository_not_found_or_no_access`, `owner_not_found`, or `ref_not_found` | Depends on endpoint and probe outcome (see below). |
| HTTP 410 | `ref_not_found` | For branch, commit, and release requests, without probing. Other requests give `http_4xx_other`. |
| HTTP 422 (commit lookup) | `ref_not_found` | Reported on `/commits/{ref}` lookups. |
| Other HTTP 4xx / 5xx | `http_4xx_other` / `http_5xx` | Preserves numeric HTTP status. Release requests are more exact: 402 gives `plan_feature_unavailable`, 408 gives `http_timeout`, and 413 gives `response_too_large`. |
| Response over our size limit | `response_too_large` | Core maps `response_too_large` to `provider_unavailable`. |
| Malformed JSON or unexpected payload shape | `response_invalid` | No HTTP status attached. |
| `WP_Error` code `http_request_not_executed` | `blocked_by_site` | Emits `source_code: 'wp_http.http_request_not_executed'`. |
| `WP_Error` timeout, DNS, or TLS code/message | `http_timeout`, `dns_failed`, or `tls_failed` | Classified via Core's `BoundedHttpClient::classify_wp_error()` from the error code, or from known cURL, timeout, DNS, and TLS wording in the message. Also emits `source_code: 'wp_http.<code>'`. Raw error text is never forwarded. |
| Any other `WP_Error` | `transport_other` | Emits `source_code: 'wp_http.<code>'`; raw message text is never forwarded. |

## Source codes (`ProviderFailure::$source_code`)

Only two origins emit a `source_code`:

- **`wp_http.<WP_Error::get_error_code()>`** for WordPress HTTP transport errors. The `wp_http.` prefix identifies WordPress's HTTP layer; a filter or another plugin can supply that error code, so it does not prove WordPress core authored it.
- **`github.sso_required`** for HTTP 403 responses whose `X-GitHub-SSO` header requires SAML single sign-on.

All other HTTP and local failures leave `source_code` as `null`. GitHub error messages, response bodies, and exception codes never supply a `source_code`.

Core screens each complete reference (including its origin prefix) against a 64-byte cap without trimming, lowercasing, truncating, or rewriting it. Rejected, non-string, or overlong references are omitted and never alter the closed failure reason, retry metadata, or user-facing wording.

## Branch-head checks and 404 probing

A 404 on a branch or commit lookup becomes `ref_not_found` only after one bounded, redirect-disabled probe (`GET /repos/{owner}/{repo}/branches?per_page=1`, 65,536-byte cap, no pagination) proves `Contents: Read-only` access with the same authentication. Repository metadata access alone does not establish Contents permission on a private repository.

- If the probe itself fails with a transport error, HTTP 401, a rate limit, or HTTP 5xx, that failure is reported instead.
- Any other refused or malformed probe — or a probe that returns the requested branch again — keeps `repository_not_found_or_no_access` rather than claiming the branch was deleted.
- HTTP 410 carries `ref_not_found` without probing.
- Branch redirects carry `redirect_blocked`; the provider never follows the redirect, infers a rename, or returns its target.
- Successful branch checks require an exact match on the requested branch name and a valid 40-character commit SHA.

Subdirectory checks (`repository_path_exists()`) run the same Contents probe on a credentialed 404 before returning `false`, so an unreadable repository fails closed with `repository_not_found_or_no_access` instead of claiming a path is missing.

## Credential validation and policy

`validate_credential()` returns Core's `CredentialValidationResult` factories with `ProviderFailure` attached:

- Missing credentials (`credential_missing`), bad stored shape (`credential_format_invalid`), and failed credential-store reads (`credential_store_unavailable`) stay distinct from GitHub rejecting authentication (401) or denying permission (403).
- On HTTP 401, if `GitHub-Authentication-Token-Expiration` is a valid date that has passed, the failure carries `credential_expired` and that date in UTC. Missing or malformed expiration headers remain unknown and do not claim expiration.
- `CredentialPolicy` requires `ghp_` for classic tokens and `github_pat_` plus a valid GitHub owner (not an email address) for fine-grained tokens, with 40 to 255 ASCII letters, numbers, or underscores. In `wp-config.php`, `RAN_BOOSTER_GH_TOKEN` takes a classic token as a string, or as an array with `kind` and `token`. A fine-grained token has to be an array with `kind`, `owner`, and `token`. A bad value throws, usually `InvalidCredentialInput`. The string form isn't checked for the `ghp_` prefix, the length, or which characters it uses.

## Partial lists and diagnostics

Repository browsing (`browse_repositories()`) and branch listing (`list_branches()`) return what they have when the list is incomplete, with one of Core's four reasons:

| Reason | When |
| --- | --- |
| `RATE_LIMIT` | GitHub is limiting requests |
| `AUTHORIZATION` | GitHub refused the token, or it lacks permission |
| `LIMIT` | We reached our own limit on calls, time, results, or size |
| `PROVIDER` | Any other GitHub or network error, or an invalid entry was skipped |

If the first page fails, the error is thrown instead. Browsing public repositories with a saved token also throws whenever the reason would be `RATE_LIMIT` or `AUTHORIZATION`. Intentional public/private filtering is not reported as a skipped entry.

`Diagnostics` reports separate codes for authentication rejection (`gh.repository.credential_rejected`, 401), permission denial (`gh.repository.denied`, 403), missing repository (`gh.repository.not_found`, 404), and rate limits (`gh.repository.rate_limited`, 429 or a rate-limited 403). Unexpected exceptions are passed to Core for logging without rendering their messages.

## Archives, webhooks, and releases

- **Archives (`archive_api_version: 2`):** selected commits must be canonical lowercase 40-character GitHub SHAs; 64-character neutral identities are refused before credential or network access. For a push or a selected commit, `prepare_archive()` checks the repository's permanent ID, access, and the exact commit, both while preparing and again just before files change. Any other request is checked only while preparing. It never silently substitutes the current branch head.
- **Webhooks (`repository-webhook-management/4`):** `upsert()`, `check()`, `ping()`, and `delete()` validate saved credentials without throwing pre-HTTP exceptions, returning `RepositoryWebhookOperationResult`. When something goes wrong, its state is `failed` if nothing changed on GitHub, `partial` if the change left the webhook incomplete or not as asked, and `ambiguous` if the change couldn't be confirmed. Core owns `last_verified_at`, `last_verified_secret_id`, and durable activity history.
- **Releases (`RepositoryReleaseSupport`):** `resolve_release()` checks one exact release, in the order below. [Release listing failures](release-list-failures.md) covers the list.

### What `resolve_release()` refuses

| Check | Reason | Thrown as |
| --- | --- | --- |
| The release ID is a whole number, checked before asking GitHub | `release_invalid` | `RepositoryReleaseRejected` |
| The repository's permanent ID matches | `repository_identity_changed` | `ProviderRequestFailed` |
| The release has the ID asked for, isn't a draft, and has all its required fields | `release_invalid` | `RepositoryReleaseRejected` |
| The tag is the expected one | `release_changed` | `RepositoryReleaseRejected` |
| There's exactly one `.zip` with a safe name, even if it's still uploading | `package_asset_missing` or `package_asset_ambiguous` | `RepositoryReleaseRejected` |
| The ZIP has a valid ID and size | `release_invalid` | `RepositoryReleaseRejected` |
| The ZIP is within the size limit | `package_archive_too_large` | `RepositoryReleaseRejected` |
| The ZIP has finished uploading | `package_asset_missing` | `RepositoryReleaseRejected` |
| The SHA-256 is valid, if GitHub gives one | `digest_missing` | `RepositoryReleaseRejected` |
| The tag leads to a 40-character commit | `response_invalid` | `ProviderRequestFailed` |

One `RepositoryReleaseRejected` can carry several reasons about the ZIP. GitHub and network errors always throw `ProviderRequestFailed`.

## Where next

- [Release listing failures](release-list-failures.md): release listing bounds, conditional responses, and error handling.
- [Using the library](using-the-library.md): construction, passive lifecycle, and registration.
- [Provider reference](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/03-provider-reference.md): Core's failure reasons and provider interfaces.
- [Provider Support SDK](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/02-provider-support-sdk.md): shared `BoundedHttpClient`, `ArchivePreparationFlow`, and `StatelessWebhookLifecycleRunner` behavior.
