# PHP package verification

For installation, see the [Composer guide](../php/README.md) and [Packagist catalog](https://packagist.org/packages/idempotencykit/). This page describes maintainer checks.

The seven libraries under `php/packages` are the release units. The workspace and
test projects are private development tools. The preflight runs in temporary
directories with read-only repository access. It creates no remote repositories,
tags, releases or registry entries.

| Package under idempotencykit/ | Direct internal requirements | Platform or framework |
| --- | --- | --- |
| core | none | PHP ^8.3, mbstring |
| mysql | core | 64-bit, PDO, pdo_mysql for MySQL and MariaDB |
| postgres | core | 64-bit, PDO, pdo_pgsql |
| sqlserver | core | 64-bit, PDO, pdo_sqlsrv, compatible ODBC driver |
| sqlite | core | 64-bit, PDO, pdo_sqlite, local SQLite 3.42+ with WAL |
| http | core | PHP ^8.3 |
| laravel | core, http | 64-bit, laravel/framework ^12.0 or ^13.0 |

All packages require PHP ^8.3. Applications choose their provider independently.
Apply the matching provider migration in `migrations/001_idempotencykit_records.sql`.
The four copies must match the shared specification byte for byte.

## Candidate versions

The PHP beta version is `0.1.0-beta.1`. The stable `0.1.0` case only
simulates future resolution. Neither version has been released by this check.
Composer derives package versions from VCS tags. Internal constraints stay at
`^0.1` (below 0.2.0). The local workspaces retain `0.1.x-dev` path aliases.
Preview consumers must explicitly permit beta stability for the dependency
chain, including core and http. The isolated preview fixture uses a beta floor
and prefers stable dependencies. Keep production stability policy separate.

## Verification

On a clean checkout with Composer 2, PHP and the listed drivers, Python 3 and Git,
run both commands for each Laravel major (12 and 13).

```sh
python3 php/tools/package_preflight.py 12 0.1.0-beta.1
python3 php/tools/package_preflight.py 12 0.1.0
```

CI targets PHP 8.3, 8.4 and 8.5. Each run validates seven manifests, builds
temporary distribution ZIPs from tracked package files, checks isolated
dependency graphs, verifies actual platform requirements and audits the
resolved framework dependencies. Public repositories are excluded for
idempotencykit/*, with local distribution metadata supplying the candidate.
The combined installation runs the middleware and SQLite Eloquent tests.
The regular database workflows cover live PostgreSQL and SQL Server.
Resolved framework versions are recorded in CI. This matrix exercises current
compatible releases and does not certify every historical patch.

The [delivery workflow](RELEASING.md#packagist) verifies every split against tracked source files. The preflight remains read-only.

## First distribution of a package

All seven packages are now published at `v0.1.0-beta.1`. The steps below document the initial bootstrap. The first-push workflow requires empty destinations. Preserve existing tags and use a new version for subsequent releases.

1. Confirm Packagist vendor ownership and all seven names. A public 404 only
   indicates missing public metadata at check time.
2. Prepare seven separate distribution repositories, one per package, each with
   its own composer.json, LICENSE, README and runtime files at the root.
   Verify the split contents against the reviewed monorepo commit.
3. Review release notes, advisories and candidate tags together. Dependency
   order is core, then providers and http, then laravel. Repeat installation
   verification against the actual split sources before registration.
4. Obtain explicit release approval. Publishing credentials and write operations
   are deliberately absent from this workflow.

References: [Packagist submission](https://packagist.org/about),
[Composer versions](https://getcomposer.org/doc/articles/versions.md) and
[repository types](https://getcomposer.org/doc/05-repositories.md).
