# Release listing failures

The provider validates the updater's five-key listing envelope before interpreting
a failed result. Each known failure code has fixed copy. Unknown codes, extra or
missing keys, invalid retry values and non-listing cleanup states remain invalid
candidate data. Failed listings never become empty candidate lists.

Credential, repository-access, rate-limit, and operational/runtime release-updater
failures (`operation_failed`, `provider_unavailable`, `runtime_not_ready`,
`runtime_unavailable`) throw `ProviderRequestFailed`, preserving Core's existing
read fallback and typed failure handling. Operational/runtime envelopes map to
`transport_other` with `release_updater.<code>` as `source_code` without inventing
an HTTP status or specific transport cause. Listing-inapplicable codes and
malformed envelopes remain plain operational exceptions. The updater's coarse codes
do not prove a particular HTTP status, missing credential, expired credential,
transport cause, superseded operation or missing release asset; the provider does
not guess.

For a valid `rate_limited` listing envelope, positive integer retry delays are
clamped to 86400 seconds. Null means no delay was supplied. Zero, negative,
non-integer and malformed values are rejected. Inspection and acquisition retain
their existing strict retry and cleanup validation.

The listing exception carries `ProviderFailure` with `rate_limited`, the
bounded delay, and `release_updater.rate_limited` as `source_code`. No HTTP
status is invented.

Tests run the public provider through the locked updater with GitHub HTTP 429,
401/403/404, HTTP 500 and WordPress transport-error fixtures. Separate public
source-envelope tests cover all published failure codes and malformed shapes.
Null `retry_after` on `rate_limited` is a valid native listing result from the
locked updater when GitHub supplies no bounded retry delay; oversized delays and
the listing-inapplicable `invalid_release`, `package_incompatible`,
`release_changed` and `cleanup_failed` codes remain defensive provider-boundary
cases. Its bootstrap rejects those four listing codes, and its runtime
normalises oversized delays to `operation_failed`. These fixtures do not prove
native outcomes the producer cannot publish. Skipped-release reporting remains separate.
