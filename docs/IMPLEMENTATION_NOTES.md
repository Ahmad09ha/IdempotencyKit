# Implementation and test notes

For installation and framework selection start with the [quick start](QUICK_START.md). These notes describe the core contracts and selected provider tests. For InnoDB, see [MySQL and MariaDB](MYSQL_MARIADB.md). For the PHP test workspaces, see the [PHP guide](../php/README.md).

## Build and test the workspaces

The standalone SQLite examples need no database server. Set the documented environment variables to use real PostgreSQL or SQL Server in their integration suites.

**.NET 10 SDK** (from the repository root):

~~~bash
cd dotnet
dotnet restore IdempotencyKit.slnx
dotnet build IdempotencyKit.slnx --configuration Release
dotnet test IdempotencyKit.slnx --configuration Release
dotnet run --project samples/Orders.AspNetCore
~~~

**NestJS 12 / TypeScript 6**, with a current **Node 24 LTS** and npm:

~~~bash
cd typescript
npm ci
npm run build
npm test
npm run start:orders
~~~

The .NET Orders sample defaults to `127.0.0.1:5050`, and the NestJS sample to `127.0.0.1:3000`. Both have `POST /orders` and a safe local-only demo token. Run `node typescript/apps/orders-api/smoke.mjs http://127.0.0.1:5050` from the repository root (or use port 3000) to create, replay and check that exactly one order was committed. See the [full demo commands](../docs/GETTING_STARTED.md#run-the-orders-demos).

See [Getting Started](../docs/GETTING_STARTED.md), [.NET workspace](../dotnet/README.md), and [NestJS workspace](../typescript/README.md).

## Implemented: request identity and fingerprint v1

The first core milestone now has actual code in both languages, plus shared golden test vectors under [`spec/test-vectors/fingerprint-v1.json`](../spec/test-vectors/fingerprint-v1.json).

- **.NET:** `RequestIdentityHasher.ComputeScopeKey(...)` and `RequestFingerprinter.Compute(...)`
- **TypeScript:** `computeScopeKey(...)` and `computeRequestFingerprint(...)` from `@idempotencykit/core`
- Inputs include an authenticated scope, key, method, operation ID, path, decoded query pairs, and original JSON body text.
- SHA-256 results are prefixed `v1:`. The custom canonicalization format **IK-CJSON/1 is not RFC 8785/JCS**; consult [the exact algorithm and limits](../spec/IDENTITY_AND_FINGERPRINT.md).

This deterministic fingerprinting is the foundation for all supported database providers. Fingerprints alone do not protect an HTTP endpoint: use the implemented Standard-mode or explicit Transactional-mode integrations with trusted authentication, authorization and supported response handling.

## Implemented: PostgreSQL Standard-mode store

**Migration (required):** [`spec/sql/postgres/001_idempotencykit_records.sql`](../spec/sql/postgres/001_idempotencykit_records.sql). Execute it using your database migration pipeline before calling the store.

- **.NET:** [`PostgresIdempotencyStore`](../dotnet/src/IdempotencyKit.Postgres/PostgresIdempotencyStore.cs), implementing `IIdempotencyStore` through Npgsql 10.
- **TypeScript:** [`PostgresIdempotencyStore`](../typescript/packages/postgres/src/postgres-idempotency-store.ts), implementing the same contract through node-postgres.
- **Claim decisions:** `Acquired`, `InProgress`, `Completed`, `FingerprintMismatch`, `Uncertain`.
- **Owner fencing:** only a matching, unexpired owner can complete or extend a lease.
- **Response data:** bounded successful JSON response bytes and a strict safe-header allowlist.
- **Conservative expiry:** expired processing claims become `Uncertain`, never automatically reexecuted.
- **Cleanup:** explicit batch deletion of expired **completed** records only.

For the exact state machine, failure boundaries and API examples, read [PostgreSQL Store v1](../spec/POSTGRES_STORE_V1.md).

**Warning:** Standard-mode HTTP protection still has a crash window if a business handler commits independently of its replay record. The explicit PostgreSQL Transactional Mode avoids that gap only for database commands correctly using its provided connection and transaction. Do not stack Standard-mode HTTP annotations over Transactional Mode for the same key.


## Implemented: HTTP Standard mode

- **ASP.NET Core:** `AddIdempotencyKit`, `UseIdempotencyKit`, `.WithIdempotency("operation.id")` and MVC `[Idempotent("operation.id")]`.
- **NestJS:** `IdempotencyKitModule.forRoot` and `@Idempotent("operation.id")` with a global, guard-aware interceptor and `rawBody: true`.
- **Both:** PostgreSQL claims, completed-response replay, 409 in-progress conflicts, 422 fingerprint mismatches, 400 required-key handling, and conservative uncertain outcomes.
- **End-to-end verification:** dedicated real PostgreSQL tests for HTTP handlers, not just mock storage tests.

Read [HTTP Standard Mode v1](../docs/HTTP_STANDARD_V1.md) for actual application setup and important limitations.


## Implemented: shared transactional provider contracts

- **.NET:** `ITransactionalIdempotencyExecutor<TConnection,TTransaction>` and `TransactionalExecutionResult` in `IdempotencyKit.Core`. Each database supplies its own typed ADO.NET connection and transaction. The PostgreSQL executor implements the interface without breaking its existing concrete API.
- **TypeScript:** `TransactionalIdempotencyExecutor<TSession>`, `TransactionalExecutionStatuses` and result types in `@idempotencykit/core`. PostgreSQL implements `TransactionalIdempotencyExecutor<PoolClient>`.
- **Cross-language fixture:** [`transactional-provider-v1.json`](../spec/fixtures/transactional-provider-v1.json) verifies identical outcome mapping. Real PostgreSQL tests verify the interface still commits business writes and replay results atomically.
- **What is not shared:** SQL syntax, lock acquisition, transaction ownership internals, schema migrations and topology limits.

See the [Provider Architecture v1](../spec/PROVIDER_ARCHITECTURE_V1.md). **PostgreSQL, SQL Server and SQLite now have implemented core, EF Core and explicit transactional HTTP integrations. SQLite remains local-file/single-host only.**

## Implemented: SQLite Standard + Transactional database core

- **Schema and durability:** [SQLite v1 migration](../spec/sql/sqlite/001_idempotencykit_records.sql), local on-disk WAL + synchronous FULL, explicit one-time initialization.
- **.NET 10:** `IdempotencyKit.Sqlite` provides `SqliteIdempotencyStore` and `SqliteTransactionalExecutor` using the supplied `SqliteConnection` + `SqliteTransaction` for the same-database SQL and replay record COMMIT.
- **Node 24:** `@idempotencykit/sqlite` uses built-in `node:sqlite`, a restricted statement session and an in-process per-file queue for async callbacks.
- **Concurrency:** `BEGIN IMMEDIATE` reserves SQLite's **single writer for the whole file**. An unrelated `SQLITE_BUSY` or `SQLITE_LOCKED` is a **storage error**, not evidence of a matching in-progress key.
- **Verification:** **24 passing real file-backed tests** (10 .NET + 14 Node), 100 concurrent same-key requests, conservative uncertain leases, replay, cleanup, rollback, and Node SIGKILL before and after COMMIT. [SQLite CI](https://github.com/Ahmad09ha/IdempotencyKit/actions/workflows/sqlite-ci.yml).
- **Limits:** one local host, local file only; no network-mounted WAL, multi-host distributed claims or atomic external payment/email effects.

**P4 now implemented:** `SqliteEfCoreTransactionalExecutor<TContext>`, ASP.NET Core `MapSqliteTransactionalPost` and NestJS Express `SqliteTransactionalHttpModule` / `SqliteTransactionalHttpService.handleExpress`. The SQLite-specific HTTP suite confirms that **unrelated writer contention is 503, not 409**, and actual NestJS process SIGKILL before/after COMMIT preserves safe same-key retries. See [SQLite EF Core + HTTP v1](../docs/SQLITE_EFCORE_HTTP_V1.md) and [SQLite Store v1](../docs/SQLITE_STORE_V1.md).

## Implemented: SQL Server Standard + Transactional core

- **Migration:** [SQL Server records schema](../spec/sql/sqlserver/001_idempotencykit_records.sql), applied to the **same SQL Server database** as the business domain tables.
- **.NET:** `SqlServerIdempotencyStore` implements `IIdempotencyStore`; `SqlServerTransactionalExecutor` implements `ITransactionalIdempotencyExecutor<SqlConnection,SqlTransaction>`.
- **TypeScript:** `SqlServerIdempotencyStore` and `SqlServerTransactionalExecutor` (callback receives a `mssql.Transaction`). Use `new sql.Request(transaction)` for **all** business SQL.
- **Concurrency:** transaction-owned `sys.sp_getapplock` keyed by the **scoped SHA-256 hash**, plus a unique database key. A same-key lock timeout returns `InProgress` without a second callback; unexpected database errors fail closed.
- **Safety:** completed-result replay, mismatch rejection, Standard-mode owner/lease fencing, uncertain state, bounded JSON responses and one-transaction SQL business writes.
- **Tests:** real SQL Server 2022 CI for both languages, including 100 concurrent same-key transaction attempts. See [SQL Server Store v1](../spec/SQLSERVER_STORE_V1.md) and [CI results](https://github.com/Ahmad09ha/IdempotencyKit/actions/workflows/sqlserver-ci.yml).

**Now included in separate provider-specific packages:** `SqlServerEfCoreTransactionalExecutor<TContext>`, ASP.NET Core `MapSqlServerTransactionalPost`, NestJS `SqlServerTransactionalHttpModule` / `SqlServerTransactionalHttpService.handleExpress`. See [SQL Server EF Core + HTTP v1](../docs/SQLSERVER_EFCORE_HTTP_V1.md). **Verified on real SQL Server 2022:** full ASP.NET Core and NestJS process-crash recovery, and shared-database mixed-framework HTTP replay/contestation. **Still excluded:** Azure SQL failover certification, stable package publication and external-effect exactly-once claims. PostgreSQL integrations are unaffected.

## Implemented: PostgreSQL Transactional Mode v1

Both implementations now provide an **explicit atomic database operation API**, separate from the Standard-mode HTTP middleware/interceptor.

- **.NET / Npgsql:** `PostgresTransactionalExecutor.ExecuteAsync(scopeKeyHash, fingerprint, callback, retention, cancellationToken)`. The callback receives the shared `NpgsqlConnection` and `NpgsqlTransaction`.
- **TypeScript / node-postgres:** `PostgresTransactionalExecutor.execute(scopeKeyHash, fingerprint, callback, retentionMs)`. The callback receives the transaction's `pg.PoolClient`.
- Both create an **uncommitted unique-key reservation**, execute business SQL on the same transaction, validate/store the supported JSON response **before COMMIT**, and commit both together.
- Real PostgreSQL integration tests cover one committed business row under 24 simultaneous callers, rollback on handler/response failures, completed-result replay, Standard-mode interoperability, database-backend termination before commit, and separate Node worker-process SIGKILL before/after COMMIT.

**Transactional HTTP and EF Core are now available through explicit APIs:** ASP.NET Core `MapTransactionalPost`, NestJS `PostgresTransactionalHttpService.handleExpress`, and .NET `PostgresEfCoreTransactionalExecutor<TContext>`. Standard-mode `[Idempotent]` / `@Idempotent()` annotations **must not** wrap the same transactional operation.

Read [Transactional Mode v1](../spec/TRANSACTIONAL_MODE_V1.md) and [Transactional HTTP + EF Core v1](../docs/TRANSACTIONAL_HTTP_AND_EFCORE_V1.md) for setup, recovery requirements, and limitations. Both PostgreSQL and SQL Server now have verified **same-database** transactional implementations; neither guarantees "exactly once" for payments or other external effects.

