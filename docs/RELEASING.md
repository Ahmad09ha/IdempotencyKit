# Protected preview delivery

A merge builds review artifacts. Only a manual dispatch on the original repository's main branch can request a write. Each dispatch handles one ID. A separate maintainer decision is required before staging, pushing a package, creating a distribution tag or registering on Packagist.

| Target | Version | Inventory | Manual workflow | Environment | Write mode |
| --- | --- | --- | --- | --- | --- |
| NuGet | 0.1.0-preview.2 | 14 | publish-nuget.yml | nuget-release | publish-preview |
| npm | 0.1.0-preview.2 | 9 | publish-npm.yml | npm-release | stage-preview |
| Packagist | 0.1.0-beta.1 | 7 | publish-packagist.yml | packagist-release | push-split |

## Verify without writing

1. Review CI, changes, dependencies, licenses, registry ownership, and current advisories. Verify all selected IDs and account rights separately. A public 404 cannot establish ownership. Review any unexpected public name before continuing.
2. Use the successful **InnoDB package compatibility** run for NuGet/npm and **PHP Composer preflight** for PHP. Both support a manual rebuild on main if the seven-day artifacts expire. Use the same full main SHA. PR artifacts and the smaller 19-package regression inventory from Package Preview are ineligible.
3. Download the appropriate `review-<registry>-<sha>` artifact, inspect the files and inventory, and run `sha256sum -c SHA256SUMS` and `sha256sum inventory.json` inside the extracted directory. Verify the full ID, dependencies, version, reviewed source and checksums. Record the inventory hash independently.
4. Choose **verify-only**, enter the numeric review run ID, inventory SHA-256 and one exact package ID. Leave confirmation empty. This rebuilds the inventory from the archives, checks the live registry and selects the reviewed file or PHP root. Verification has no OIDC or write credential. A selected artifact expires after one day. Optional NuGet connection-check exchanges OIDC only and needs no artifact inputs.
5. Review all selected outputs before authorizing any distribution. Keep the environment variable `APPROVED_RELEASE_SHA` unset until then. Configure each environment with required reviewers, prevent self-approval, restrict deployments to main and keep the variable environment-scoped. Set it only to the approved full commit SHA for the release window. Clear it afterwards. Do not set a repository-wide value.

## After separate approval

Use the same reviewed inputs and the matching write mode above. Confirmation is case sensitive. Append a space and the exact package ID to the phrase shown below. Check the run and SHA again at the environment approval prompt. The privileged job uses the selected content without checking out repository scripts. It recomputes hashes before delivery. If run attempts change, dispatch a fresh verification. Always stop on failure, check indexing, ownership, hashes and partial results, and resume with the next missing package only. Never overwrite a release or move a tag.

### NuGet

Confirm the trusted publisher for AhmadHasan, Ahmad09ha/IdempotencyKit, publish-nuget.yml and nuget-release. Verify ownership of the eleven preview.1 IDs and availability of all three MySql IDs. A different existing version is allowed. A duplicate candidate or uncertain registry response blocks selection. Use `PUBLISH 0.1.0-preview.2`. Publish Core, AspNetCore.Standard, the four storage packages, four EF Core bridges and four ASP.NET Core adapters in dependency order. Check each package on the feed before its dependents. [NuGet trusted publishing](https://learn.microsoft.com/en-us/nuget/nuget-org/trusted-publishing).

### npm

Confirm the @idempotencykit organization and 2FA. For each configured trusted publisher authorize the exact repository, publish-npm.yml, npm-release and stage action. Use `STAGE 0.1.0-preview.2`. Staging a new name can create a public placeholder. The workflow never approves a stage. If first-use OIDC is unavailable, an authorized maintainer can bootstrap from the verified tarball only after separate approval using Node 24, npm 11.15+ and an interactive login. Use `npm stage publish ./<reviewed-file>.tgz --access public --tag next --ignore-scripts`. Review the staged content, integrity and tag before interactive 2FA approval. Do not stage twice. Verify core first, then nestjs and providers, then nestjs-postgres, nestjs-sqlite and nestjs-sqlserver. MySQL includes its own optional NestJS export. Check next and latest after each approval. [Staged publishing](https://docs.npmjs.com/staged-publishing/) and [trusted publishers](https://docs.npmjs.com/trusted-publishers/).

### Packagist

The proposed destination for each slug is `Ahmad09ha/idempotencykit-php-<slug>`. Confirm that naming before provisioning. After explicit approval create empty repositories without generated files. Scope the packagist-release environment secret PHP_SPLIT_TOKEN to contents write on those seven destinations only. Review the split roots, repeat consumer checks and confirm vendor rights. Use `PUSH SPLIT 0.1.0-beta.1`. This first-release workflow rejects existing Packagist entries and nonempty repositories. It pushes main and v0.1.0-beta.1 atomically to one destination. It never submits to Packagist. Verify the remote tree, tag and SHA before manually [submitting the public HTTPS URL](https://packagist.org/about) and enabling synchronization. Publish core before http and providers, then laravel. If a push succeeded but registration failed, reconcile registration without pushing again. See [PHP package verification](PHP_PACKAGIST.md).

## Local regression checks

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

## License decision

The maintainer explicitly approved MIT on 2026-11-25. Original project code and documentation are licensed under the [MIT License](../LICENSE) with the collective copyright notice `Copyright (c) 2026 IdempotencyKit contributors`, consistent with the existing package author metadata. MIT allows commercial use, modification and redistribution subject to retaining the copyright and permission notices; it disclaims warranties. It does not relicense third-party dependencies or imply that third-party permissions or independent security review have been audited.
