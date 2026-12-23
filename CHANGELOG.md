# Changelog

## Unreleased — 0.1.0-preview.2 (.NET and Node), 0.1.0-beta.1 (PHP)

- Add MySQL and MariaDB support across .NET, TypeScript and PHP, including ASP.NET Core, EF Core, NestJS and Laravel integrations.
- Prepare seven Composer distributions with Laravel middleware and Eloquent transaction support.
- Verify 30 local archives with per-registry inventories and SHA-256 checksums.

## Previous preview.1 preparation

- Prepare `IdempotencyKit.AspNetCore.Standard` as the Standard HTTP NuGet identity to avoid the existing public ID. No assembly, C# namespace, API, version or other package identity changes.

- Adopted the MIT license with matching SPDX metadata and license text in the NuGet and npm distribution artifacts. Registry ownership and publication approval remain separate release gates.

- Two independent implementations of scoped request hashes, Standard-mode HTTP, and explicit transaction-based HTTP APIs.
- PostgreSQL, SQL Server 2022 and single-host local SQLite: store/executor, ASP.NET Core and NestJS Express transactional adapters, and provider-specific .NET EF Core 10 bridges.
- Preview build/pack and independent package install checks for .NET 10 and Node 24; this is not a published release.
- Runnable SQLite Orders demos, implementation walkthrough and operations guide.
- Reliability verification covers real Kestrel and NestJS process-crash cases, both runtimes cooperating on the same local SQLite file and shared PostgreSQL/SQL Server HTTP replay, contention and mixed-runtime recovery. Linux SQLite permission faults and safe retry are tested. See the detailed [verification evidence](docs/VERIFICATION.md) for tested boundaries.

The existing versioned database migrations are unchanged. Embedded or packaged migrations are not applied automatically on package installation. Preview API compatibility may change; use explicit version pins when testing.

- Final readiness: reject unsupported JSON wire statuses and nonportable replay headers; verified real isolated ext4 ENOSPC recovery, six 60-second soak runs and the provider quick-start matrix. The release remains an unpublished preview candidate.
