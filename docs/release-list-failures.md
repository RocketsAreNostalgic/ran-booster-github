# Release listing failures

**GitHub provider technical documentation** · Rockets Are Nostalgic

---

This page is for Booster and provider developers. It explains how `GitHubProvider::list_releases()` bounds GitHub API requests, handles conditional responses and malformed candidate fields, and maps listing failures to Core's `ProviderFailure` contract.

## Request bounds and conditional responses

`list_releases()` queries `GET /repos/{owner}/{repo}/releases` directly through Core's `BoundedHttpClient` without downloading release ZIPs:

| Bound | Value | Effect when reached |
| --- | --- | --- |
| Page size | 20 releases per page | Requests `per_page=20`. Stops early when a page returns fewer than 20 items. |
| Maximum pages | 2 pages (40 releases) | Sets `search_exhausted: true` if page 2 returns a full 20-item page. |
| Single-page body cap | 262,144 bytes | Enforced per HTTP request; overflow throws `ProviderRequestFailed` with `response_too_large`. |
| Cumulative listing body cap | 524,288 bytes | Checked across all pages; overflow throws `ProviderRequestFailed` with `response_too_large`. |

On page 1, non-empty `etag` and `last_modified` values from `$conditional` are sent as `If-None-Match` and `If-Modified-Since`. A `304 Not Modified` response returns `not_modified: true` with an empty candidate list, updated `conditional` headers, and current `rate_limit` metadata (`limited`, `remaining`, `reset_at`, `retry_after`).

## How listing failures are reported

Failed listings never return an empty candidate list. Every error fails closed:

| Condition | Exception / `ProviderFailure::$reason` | Notes |
| --- | --- | --- |
| Invalid `owner/repository` locator | `InvalidArgumentException` | Checked before credential lookup or HTTP requests. |
| Operation guard rejects | `OperationRefused` | Checked before and after credential reads and HTTP calls. |
| Missing, invalid, or unreadable credential | `ProviderRequestFailed`: `credential_missing`, `credential_format_invalid`, or `credential_store_unavailable` | Applies to private repositories and to public repositories when an explicit `$credential_id` is supplied. |
| HTTP 401 / 403 / 404 | `ProviderRequestFailed`: `credential_rejected`, `permission_denied`, or `repository_not_found_or_no_access` | HTTP 403 with `X-GitHub-SSO: required` adds `source_code: 'github.sso_required'`. |
| HTTP 429 or rate-limit 403 | `ProviderRequestFailed`: `rate_limited` or `rate_limited_secondary` | Retains validated `retry_after` (1..86,400 s) and `reset_at`. |
| Redirect (301, 302, 303, 307, or 308) | `ProviderRequestFailed`: `redirect_blocked` | Redirects are never followed. |
| HTTP 402, 408, 410, or 413 | `ProviderRequestFailed`: `plan_feature_unavailable`, `http_timeout`, `ref_not_found`, or `response_too_large` | In that order. |
| Other 4xx, or 5xx | `ProviderRequestFailed`: `http_4xx_other` or `http_5xx` | Keeps the HTTP status. |
| WordPress HTTP transport error | `ProviderRequestFailed`: `blocked_by_site`, `http_timeout`, `dns_failed`, `tls_failed`, or `transport_other` | Carries `source_code: 'wp_http.<WP_Error::get_error_code()>'`; raw message text is never forwarded. |
| Oversized page or cumulative response | `ProviderRequestFailed`: `response_too_large` | Core maps this to `provider_unavailable`. |
| Non-array JSON body (such as `{}`) or non-object list item (such as `[123]`) | `ProviderRequestFailed`: `response_invalid` | Requires a JSON array whose elements are JSON objects. |

## Defensive candidate normalization

Individual release objects that decode cleanly are normalized so Core's release custody layer can screen and report skipped releases deterministically:

- If `draft` or `prerelease` is not a boolean, `release_identity` is emitted as `''` so Core drops the entry as invalid release metadata.
- `publication_immutable` is `true` only when GitHub says the release is immutable and, if it has exactly one `.zip` asset, that asset has a valid SHA-256. Otherwise it's `false`.
- Auxiliary `.zip` asset names that fail the safe filename pattern (such as names with spaces) are ignored. Up to two matching ZIP names are forwarded in `expected_asset_names`.
- When `$asset_binding` is `true`, `artifact_identity` (and optional `artifact_sha256`) are included only when there is exactly one valid uploaded `.zip` asset, its size is within the `$maximum_artifact_bytes` ceiling, and any non-null digest matches `sha256:<64 hex chars>`.

## Where next

- [Failure reporting and contract boundaries](failure-reporting.md): full HTTP, transport, branch, credential, archive, webhook, and `resolve_release()` contract rules.
- [Using the library](using-the-library.md): constructing and registering `GitHubProvider`.
- [Releases for a provider](https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/extensions/07-provider-releases.md): Booster's overview of provider release support.
