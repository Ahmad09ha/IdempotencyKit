# First preview release review — 2026-12-19

**Candidate:** `0.1.0-preview.1`. Source reviewed: `5e5c67685e019040a1572e10d6e6e427552f01b9`. Publication remains blocked; no registry writes or tags, and all eight npm library manifests remain private.

## Verified evidence

- [Main package preview](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50533428107): eleven NuGet and eight npm archives built, standalone consumer checks passed, matching MIT expression and original LICENSE in 19/19; SHA-256 inventory retained. Public registry lookup returned 19/19 not publicly found, not proof of ownership or reservation.
- [Main advisory scan](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50533428127): no known advisories in NuGet direct/transitive solution graph and npm locked runtime graph. Full npm graph has two low-severity entries (one root dependency chain): dev-only `@nestjs/cli@12.0.15` pins `minimatch@11.0.9`. [GHSA-3924-r96c-gp9w](https://github.com/advisories/GHSA-3924-r96c-gp9w) fixed in 11.0.10. Remediated with a root workspace override scoped to `@nestjs/cli`, pinning its `minimatch` to `11.0.10`. [Isolated regeneration and test](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50534663317) generated the exact lockfile change, installed the patched tree, reported zero known advisories and passed build and eight standalone package smoke checks. Remove the override when the upstream CLI updates its own pin; re-audit after removal. Final committed-head CI is required.
- [Main final readiness](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50533428144) and remaining provider, crash, mixed-runtime, stress, package workflows passed. [npm protected preflight](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50533463971) demonstrated required approval and matching hashes without registry access. NuGet connection check previously succeeded; neither result proves ownership or npm OIDC permissions.
- [License inventory run](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50533934890) resolves all eleven source library project assets: 69 distinct NuGet ID/version pairs (61 MIT, 4 Apache-2.0, 2 PostgreSQL, 2 license-file terms). npm lock graph: 263 dependency locations including development (177 non-dev); installed package metadata resolves the two legacy MIT entries busboy 1.6.0 and streamsearch 1.1.0. Full counts: MIT 238, ISC 12, BSD-3-Clause 5, Apache-2.0 4, BlueOak-1.0.0 2, BSD-2-Clause 1, 0BSD 1. These are graph locations, not number of unique npm IDs; consumers may resolve newer versions. Inventory stores per-package information and license/notice file hashes, not legal clearance.

## Third-party terms requiring attention

- [Microsoft.Data.SqlClient.SNI.runtime 6.0.3 license](https://www.nuget.org/packages/Microsoft.Data.SqlClient.SNI.runtime/6.0.3/License): Microsoft-specific terms, including conditional object-code distribution. 
- [Microsoft.Identity.Client.NativeInterop 0.20.6 license](https://www.nuget.org/packages/Microsoft.Identity.Client.NativeInterop/0.20.6/License): Microsoft-specific terms restricting redistribution. Both enter the SQL Server dependency graph, not our MIT code. Do not redistribute either binary or relicense it as MIT. Keep dependency references; consumers retrieve Microsoft packages separately and must comply with their applicable terms. The package archive gate checks for unexpected files including bundled dependency binaries. A qualified legal reviewer/maintainer must confirm this dependency-only distribution model and applicable notices before release; no blanket legal approval.
- Npgsql and its EF provider declare PostgreSQL license. Open-source dependency metadata is not proof of provenance or all notices; preserve each dependency's original terms. Verify project code ownership and any third-party contributions with the maintainer.

## Focused security review

Reviewed HTTP request identity/preparation, Standard middleware/interceptor and documented real-provider regressions. Trusted caller scope, authentication before claim, bounded request/replay values, safe-header allowlists, generic storage errors and uncertain-state handling are part of the design. App-level authorization before each replay, trusted callback/store implementation, parser/rate limits, storage access/retention and database topology are still required. This is a focused review, not a comprehensive source audit, penetration test or independent human security assessment. Do not claim production certification or exactly-once external side effects.

## Release disposition

- Keep `0.1.0-preview.1` and all publish controls closed.
- Verify the committed scoped override in final CI; keep monitoring advisories.
- Complete third-party license/ownership and independent security review disposition.
- Confirm actual registry rights, scope ownership and version availability immediately before any release.
- After explicit owner authorization, remove private flags only on the eight libraries in a separate change, rebuild/test/hash final release artifacts, and require separate approval before any NuGet push or npm staging. First npm staging creates a public placeholder; no staging until authorized. See [RELEASING.md](RELEASING.md).
