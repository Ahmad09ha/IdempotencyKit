# Build, verify and publish IdempotencyKit

The current release automation covers **11 NuGet packages for .NET 10** and **eight npm packages for Node 24 (ES modules)**. NestJS HTTP packages target NestJS 12 on Express. Select just the library and provider you use; do not publish the root workspace or either Orders sample. The .NET and npm candidate is `0.1.0-preview.2`. Composer simulates `0.1.0-beta.1`.

The [expanded InnoDB compatibility checks](MYSQL_MARIADB.md#local-package-verification)
prepare 14 NuGet, nine npm and seven Composer packages locally. The protected
publication lists have not been expanded. Confirm registry ownership, review
the additional artifacts and approve any release separately.

## Current review scope

The [previous inventory](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/51376081945) found preview.1 on all eleven original NuGet IDs. Do not reuse it. Review the three seven-day Actions artifacts named `review-<registry>-<sha>` from the same commit. Each contains the tested archives, `inventory.json` and `SHA256SUMS`. Run `sha256sum -c SHA256SUMS` inside each extracted directory. For pull requests the SHA identifies the GitHub test merge. Rebuild and verify on main before any release decision.

- NuGet and npm review artifacts include MySQL. The protected 19-package manifest excludes it. Never use the current manual workflow for a full 30-package rollout.
- npm preflight performs no staging. Confirm scope permissions, package publisher setup and 2FA separately.
- Composer ZIPs simulate seven versioned distributions. Prepare and verify the seven independent repository roots as described in [PHP preparation](PHP_PACKAGIST.md). Keep version fields out of composer.json.
- Verify registry ownership, version availability, dependency terms and security review before separate approval. HTTP 404 cannot establish ownership.

## 1. Preview without publishing

From the repository root, with .NET 10, Node 24, npm and Python 3 installed:

~~~bash
dotnet pack dotnet/IdempotencyKit.slnx -c Release -o artifacts/nuget
python3 scripts/verify-nuget-packages.py artifacts/nuget

cd typescript
npm ci
npm run build
npm run pack:smoke
~~~

Use a fresh NuGet output directory per version. The independent consumer tests install compiled artifacts from outside the source workspaces. They check all package IDs and public entry points, internal references and declarations, and run a file-backed SQLite claim. The package CI job runs this same gate without any registry credentials. The provider integration workflows separately exercise PostgreSQL, SQL Server 2022 and SQLite. No smoke job authenticates to or publishes on a registry.

For an npm tarball you can inspect yourself after the build, run `npm pack -w @idempotencykit/nestjs-sqlite` in `typescript/`. On the release-candidate branch, library manifests are prepared for publication; packing itself does not publish. The root workspace and sample remain private. Public artifacts include JavaScript, TypeScript declarations and a README; provider-core artifacts include the versioned SQL migration. NuGet artifacts include the matching DLL/XML docs, README and provider-core migration. Build the artifacts from the reviewed release commit and record that commit with the release.

## 2. Distribution preflight (no publish)

The existing Package Preview workflow now retains the **same** eight npm tarballs that passed the isolated install/type/runtime smoke check, alongside the eleven verified NuGet packages. The `distribution-preflight` job reads those artifacts, verifies the package family/version, records the checkout commit, package metadata and SHA-256 hashes, and uploads `release-manifest.json`, `SHA256SUMS` and `registry-preflight.json`. Download the three artifacts from the same run and keep the `nuget/` and `npm/` paths when checking hashes. These are MIT-licensed preview build artifacts, not published registry releases. The archive gate verifies identical license text and SPDX metadata on all 19 artifacts.

The registry report queries public metadata only, with no credentials. A 404 means no public package was found, **not** that the name is free or the scope is owned. An existing name or candidate version needs owner/immutability verification; unknown/network responses need rechecking. Nothing is staged, reserved, published, tagged or granted write access.

## 3. Decide what gets released

- MIT is the maintainer-approved repository license. The [root LICENSE](../LICENSE), npm library manifests and their lockfile metadata, and the NuGet SPDX expression must agree. Each artifact includes the root license text. Third-party dependencies retain their own licenses; review their terms before release.
- Own the package names on nuget.org and the `@idempotencykit` npm account/organization scope. The scope is not created by GitHub and may not be available. If a different scope is needed, rename package names, internal dependency keys and imports together, regenerate the lockfile, and retest.
- Have an authorized maintainer approve the contents, security findings and release commit. Keep packages labeled preview while compatibility/production gates are open. Document database migrations and changes in the changelog. One release version spans the package family: set the .NET source version in `dotnet/src/Directory.Build.props` and keep all eight npm versions and their internal dependency versions in sync; also update sample references, regenerate `typescript/package-lock.json`, and rerun all CI and standalone smoke checks.
- Only after approval to prepare a candidate remove `"private": true` from the eight npm **library** manifests in a separately reviewed change. This is not authorization to publish. Leave it on the root workspace and sample, and keep .NET tests/samples non-packable. Pack again, review the actual archive, and freeze the version. Registry versions are immutable: fix mistakes in a new version.

## 4. Publish NuGet (.NET)

Use the existing NuGet trusted publishing policy and protected `nuget-release` environment after explicit authorization and a separate reviewed workflow change. The current workflow only verifies authentication. Do not create a long-lived API key. See [NuGet Trusted Publishing](https://learn.microsoft.com/en-us/nuget/nuget-org/trusted-publishing).

Publish in dependency order:

1. `IdempotencyKit.Core`.
2. `IdempotencyKit.AspNetCore.Standard` and the three provider cores `IdempotencyKit.Postgres`, `IdempotencyKit.SqlServer`, `IdempotencyKit.Sqlite`.
3. The three `IdempotencyKit.EntityFrameworkCore.<Provider>` and three `IdempotencyKit.AspNetCore.<Provider>` packages.

Publish only the exact verified archives from the approved source and manifest, after checking their SHA-256 hashes, using the protected OIDC job when separately enabled.

Wait for validation/indexing and confirm the version on NuGet.org before installing in a clean app. In Visual Studio or Rider's NuGet UI, select nuget.org and enable prerelease packages. The CLI equivalent for SQLite HTTP is:

~~~bash
dotnet package add IdempotencyKit.AspNetCore.Sqlite --version 0.1.0-preview.2
~~~

For EF Core, also add the separate `IdempotencyKit.EntityFrameworkCore.Sqlite` package if needed. PostgreSQL/SQL Server have equivalent packages. For Standard mode, choose `IdempotencyKit.AspNetCore.Standard` and the desired provider core instead. The C# namespace and assembly are still `IdempotencyKit.AspNetCore`. Run the provider migration using your deployment process; package installation alone is not a database migration.

## 5. Publish npm (NestJS)

Use the staged bootstrap procedure below after explicit authorization. Do not directly publish from a workspace. Review the exact tested tarballs, source SHA, and checksums instead. Stage and approve in dependency order: `core`; then `postgres`, `sqlserver`, `sqlite`, `nestjs`; then `nestjs-postgres`, `nestjs-sqlserver`, `nestjs-sqlite`. Verify the version exists before proceeding to dependent packages. Use public access and the `next` dist-tag.

Verify in a fresh NestJS 12 + Express project. For SQLite HTTP:

~~~bash
npm install @idempotencykit/nestjs-sqlite@0.1.0-preview.2
~~~

The framework peer dependencies belong to the host app; provider core and internal dependencies are installed from npm. Add the provider core as a direct dependency if your application also imports it to initialize the database. For Standard mode, use `@idempotencykit/nestjs` and the desired database provider. Follow the [integration examples](GETTING_STARTED.md) to wire trusted app authentication, the required raw JSON body and PostgreSQL/SQL Server migrations or SQLite initialization.

**This guide does not certify production deployment.** Keep unsupported adapters/topologies out of release claims, including Fastify and SQLite on a shared network filesystem. See [verification and limits](VERIFICATION.md).

## 6. Trusted publishing — maintainer setup, not enabled

The current plan is NuGet OIDC publication and an interactive npm staged bootstrap, followed by npm OIDC staging, restricted to the release workflow/environment after separate authorization. Do not enable write credentials on PR, build, or inventory jobs.

| Registry | Required owner-side setup |
| --- | --- |
| NuGet | Sign in at nuget.org, select the intended individual/organization owner, create the trusted publishing policy for GitHub owner `Ahmad09ha`, repo `IdempotencyKit`, the final approved workflow filename and environment. Permit only the needed new-package/new-version operations and narrow package scope. The eventual publish job uses `NuGet/login` to exchange OIDC for a short-lived API key. |
| npm | Create/verify access to the `@idempotencykit` user/org scope. First publication requires registry-side authorization; use the current first-package procedure and 2FA. For existing packages, configure trusted publishers for each package, exact repository/workflow/environment and permitted publish action. Use a supported npm CLI (11.5.1+) and Node 24 on a hosted runner; keep provenance enabled and prefer prerelease tag `next`. |

Sources: [NuGet trusted publishing](https://learn.microsoft.com/en-us/nuget/nuget-org/trusted-publishing), [npm trusted publishers](https://docs.npmjs.com/trusted-publishers/), [npm scoped public packages](https://docs.npmjs.com/creating-and-publishing-scoped-public-packages/). Recheck registry procedures when activating because they can change. No token, password, 2FA code or private credential belongs in source or chat. Do not claim ownership from public metadata. No actual publish workflow, tag or policy is activated until the license, package ownership and release approval are settled.

## 7. License decision (approved)

The maintainer explicitly approved MIT on 2026-11-25. Original project code and documentation are licensed under the [MIT License](../LICENSE) with the collective copyright notice `Copyright (c) 2026 IdempotencyKit contributors`, consistent with the existing package author metadata. MIT allows commercial use, modification and redistribution subject to retaining the copyright and permission notices; it disclaims warranties. It does not relicense third-party dependencies or imply that third-party permissions or independent security review have been audited.

## 8. Historical preview.1 identity review

The [verified public registry preflight](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/45614664107) reported one existing public NuGet ID, `IdempotencyKit.AspNetCore`; the other ten NuGet IDs and eight npm names were not publicly found. The maintainer approved `IdempotencyKit.AspNetCore.Standard` as the alternative if the old name is not theirs. Actual ownership could not be established from public metadata. This branch prepares the safer alternative for review rather than assuming the right to publish under the existing name.

The only identity change is the Standard HTTP NuGet `PackageId`. The source directory, project references, CLR assembly (`IdempotencyKit.AspNetCore.dll`), root namespace, public APIs, all other package IDs and version stay unchanged. Verify the real nuspec dependencies of all three transactional HTTP adapters, absence of the old dependency in every artifact, license text and isolated consumer restore. Registry metadata is rechecked on the candidate build; a 404 does not reserve a name. The npm scope and actual NuGet publishing rights still require account-side confirmation. At that preflight stage the library manifests remained private. Registry writes stay disabled, and version `0.1.0-preview.1` remains pending release approval and ownership/security gates.


### NuGet OIDC connection verification (completed, no publication)

The maintainer created the **IdempotencyKit Release** policy on nuget.org for package owner `AhmadHasan`, repository `Ahmad09ha/IdempotencyKit`, workflow `publish-nuget.yml`, environment `nuget-release`, and Push new packages and package versions. The policy screen shows Active. It lists the eleven exact package IDs (including `IdempotencyKit.AspNetCore.Standard`), without broad wildcard, staging or unlist/relist permissions.

Before running the connection check, the repository owner must create the GitHub Actions environment `nuget-release` in repository Settings > Environments and restrict deployment branches/tags to the selected branch `main` only. Configure a required reviewer for the environment; if the sole maintainer is the reviewer, leave Prevent self-review unchecked so that an intentional approval is possible. Do not run the check until these controls are saved and reviewed.

The existing `.github/workflows/publish-nuget.yml` is a manually dispatched **authentication-only** workflow. It requests OIDC only for the isolated job referencing the protected environment on the original repository's main branch. The official NuGet/login action is pinned to its v1.2.0 commit. It has no package push command, no checkout and no upload of credentials. The temporary scoped credential is not printed or reused. The username is the public account name, not a secret. [Connection check](https://github.com/Ahmad09ha/IdempotencyKit/actions/runs/50532252611) succeeded. This proves token exchange, not package ownership, package-name reservation or a successful release.

No publish step is enabled. Adding a publish job and performing the immutable preview release requires a separate reviewed change and explicit maintainer approval, all applicable release gates, third-party rights review and independent security review disposition. Do not add long-lived API keys. The npm organization `@idempotencykit` is created with 2FA enforcement; first-publication authorization and package-level trusted publishing are still separate steps.

References: [NuGet trusted publishing](https://learn.microsoft.com/en-us/nuget/nuget-org/trusted-publishing), [official NuGet/login](https://github.com/NuGet/login), [GitHub environment protection](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments).


### npm release workflow preparation (no registry writes)

The new `.github/workflows/publish-npm.yml` is a **protected preflight**, not an active publisher. Pull requests verify the eight release-candidate tarballs using the existing standalone smoke check. The manual dispatch on the original repository's `main` branch additionally requires environment `npm-release` and checks the hashes of the same artifacts. It requests no OIDC token, uses no npm credential and never stages or publishes. The candidate change removes the library private guards and sets explicit public access, `next` and the official registry defaults; it does not enable registry writes. The root and sample must always remain private.

Owner-side environment setup: `npm-release`, required maintainer reviewer, selected deployment branch `main` only, bypass disabled. For a sole maintainer self-review must be permitted. Confirm the settings are saved before dispatching; this repo file cannot enforce the environment configuration by itself.

#### First registry release (only after explicit approval)

As documented by [npm staged publishing](https://docs.npmjs.com/staged-publishing/), staging a new public package creates a publicly visible placeholder `0.0.0-stage`. Therefore even the first staging operation is a registry mutation and must **not** be used as a connectivity test. The staged preview's contents become public only after maintainer approval with 2FA.

1. Complete the release gates above (scope rights, third-party licenses, independent security review disposition, explicit maintainer authorization), select the reviewed commit, remove the private guard only from the eight library manifests and rebuild/retest the actual artifacts. Use Node 24 and npm CLI 11.15.0 or newer for staging. Confirm every tarball's metadata, dependencies, version, license and hashes again.
2. For a new package, bootstrap interactively as an authorized npm organization member with 2FA and a local login session; no token in GitHub or chat. npm's documented trusted-publisher setup is package-specific, via existing package settings. After explicit authorization to create the public placeholder, stage the reviewed tarball using `npm stage publish <reviewed-tarball.tgz> --access public --tag next`. Do not run it on private preview artifacts or samples. Review the stage and approve separately with 2FA only when authorized to make that version public. Verify the published version and integrity before proceeding in dependency order (core, provider cores and nestjs, then the three NestJS provider adapters). Staging/approval is not atomic across packages; reconcile partial success before retrying.
3. Once each package exists, configure its trusted publisher on npmjs.com: GitHub Actions, owner `Ahmad09ha`, repository `IdempotencyKit`, workflow filename `publish-npm.yml`, environment `npm-release`, allow staged publishing only. Do not grant direct publishing or tag management. Do not configure prematurely: npm documents a two-day expiry for new trust configurations before successful first publication validation. Complete the first approved OIDC stage/publication in that window and verify it actually validated; no connectivity-only publish.
4. A subsequent reviewed change can add a separate protected, manually dispatched OIDC staging job to this workflow using a GitHub-hosted runner and job-level `id-token: write`, without long-lived npm tokens. Build and install dependencies without OIDC privileges; stage only the verified release tarballs, with explicit public access and tag `next`, under the protected environment. Use npm CLI >=11.15.0 and check the version before enabling writes. Keep npm's automatic provenance enabled where supported. Require interactive maintainer review/2FA for final publication. After OIDC has been proven, restrict traditional publishing tokens in each package's settings.
5. `npm whoami`, a dry run, a successful GitHub environment approval, or a public metadata 404 does not prove trusted publishing authorization. No registry authentication or package creation is attempted by this preflight.

References: [npm trusted publishers](https://docs.npmjs.com/trusted-publishers/), [npm stage CLI](https://docs.npmjs.com/cli/v11/commands/npm-stage/), [npm staged publishing](https://docs.npmjs.com/staged-publishing/).

## 9. Release-candidate artifacts (no registry writes)

The candidate branch builds all 19 archives with the eight library manifests prepared for publication, while the protected workflows still cannot push or stage packages. `Package Preview (No Publish)` verifies explicit candidate metadata, root/sample private flags, MIT text, the exact package family, and records checksums plus source SHA. Preserve the artifacts from one successful run. Do not merge or publish merely because CI is green; review the release contents, scope/rights, remaining risks and separate explicit registry-write authorization first. If a new source commit is selected, rebuild and verify it before releasing.

## 10. Protected NuGet workflow for the original eleven packages

This draft must not be merged or dispatched in publish mode without explicit maintainer authorization and confirmation of the dependency-only distribution terms. Do NuGet first, npm staged bootstrap second. The NuGet workflow verifies the successful Package Preview run for exactly the dispatched main SHA, checks the manifest and all eleven NuGet archives in dependency order, and rechecks read-only registry metadata. Use `verify-candidate` first with the successful main package workflow run ID; note the printed MANIFEST_SHA256 and review the artifacts/CI. This mode has no OIDC or registry writes. Once separately approved, use `publish-preview`, the same run ID, the reviewed manifest hash, and type `PUBLISH 0.1.0-preview.2`; approve the protected `nuget-release` deployment only if everything matches. The job downloads the exact verified files and checks SHA-256 before requesting the short-lived credential. No automatic triggers and no long-lived API key. If any push fails, stop and reconcile each package's exact version and owner; do not rerun blindly or use skip-duplicate. Check indexing and install by explicit prerelease version after successful publication. No npm staging or publication is performed by this workflow.
