# NestJS / TypeScript workspace

## Try the Orders app from source

Use Node 24 and NestJS 12 with Express. From the repository root:

```sh
cd typescript
npm ci
npm run start:orders
```

Follow the [retry demo](../docs/GETTING_STARTED.md) on port 3000. In your own application enable `rawBody: true`, register `IdempotencyKitModule.forRoot` with a store and trusted caller resolver, and put `@Idempotent("orders.create.v1")` on a guarded JSON handler. [Full registration](../docs/HTTP_STANDARD_V1.md).

For atomic writes use the provider's transactional service and its supplied session. The [MySQL and MariaDB provider](../docs/MYSQL_MARIADB.md) lives in `typescript/providers/mysql`. Its NestJS adapter is a subpath export.

## Package map

- `@idempotencykit/core`: scoped hashes, deterministic JSON fingerprints, `IdempotencyStore`, and generic `TransactionalIdempotencyExecutor<TSession>` / canonical outcome types.
- `@idempotencykit/postgres`: PostgreSQL Standard-mode store and `PostgresTransactionalExecutor` implementing the shared `TransactionalIdempotencyExecutor<PoolClient>`.
- `@idempotencykit/sqlserver`: SQL Server 2022 Standard-mode store and `SqlServerTransactionalExecutor` using transaction-owned `sp_getapplock` and the same `mssql.Transaction` for domain writes.
- `@idempotencykit/sqlite`: file-backed SQLite Standard/Transactional core using built-in Node 24 `node:sqlite`; guarded callback session and process-local file queue.
- `@idempotencykit/nestjs-sqlite`: `SqliteTransactionalHttpModule.forRoot` + `SqliteTransactionalHttpService.handleExpress` on authenticated NestJS Express routes (`rawBody: true`).
- `@idempotencykit/nestjs-sqlserver`: `SqlServerTransactionalHttpModule.forRoot` + `SqlServerTransactionalHttpService.handleExpress` on guarded NestJS Express routes (`rawBody: true`).
- `@idempotencykit/nestjs`: Standard-mode module, decorator and interceptor.
- `@idempotencykit/nestjs-postgres`: `PostgresTransactionalHttpModule.forRoot` and `PostgresTransactionalHttpService.handleExpress` for guarded transaction-aware Express routes; requires `rawBody: true`.
- `@idempotencykit/orders-api`: local-only SQLite Orders demo with an authenticated transaction-aware `POST /orders`.

**Provider expansion:** SQL Server Standard + Transactional core and explicit NestJS 12 Express HTTP support are implemented and tested; SQLite core and explicit NestJS 12 Express HTTP are implemented and real on-disk tested, including full HTTP process SIGKILL. See [SQLite EF Core + HTTP](../docs/SQLITE_EFCORE_HTTP_V1.md). The shared transactional outcome fixture is executed in both languages; see [Provider Architecture v1](../spec/PROVIDER_ARCHITECTURE_V1.md).

## Build

~~~bash
cd typescript
npm ci
npm run build
~~~

## PostgreSQL tests

Apply the migration `../spec/sql/postgres/001_idempotencykit_records.sql`. Set `IDEMPOTENCYKIT_TEST_POSTGRES_URL` to an **isolated** test database, e.g. `postgresql://postgres:testpass@127.0.0.1:5432/postgres`, then:

~~~bash
npm test
~~~

When the environment variable is absent, the PostgreSQL-specific Node tests **skip**; CI always supplies a real PostgreSQL 17 server to exercise them. The test suite covers Standard-mode claims, replay and leases, plus Transactional-mode business-table rollbacks, 24-way concurrency, completion replay and PostgreSQL backend termination.

## Programmatic storage usage (illustration)

~~~typescript
import pg from "pg";
import { PostgresIdempotencyStore } from "@idempotencykit/postgres";
const pool = new pg.Pool({ connectionString: process.env.DATABASE_URL });
const store = new PostgresIdempotencyStore(pool);
const claim = await store.tryClaim(scopeKeyHash, fingerprint, 30_000);
// Check claim.status before deciding whether to execute the business handler.
~~~

Caller must authenticate/authorize, construct the scoped identity, handle the claim outcome and use the correct policy for Standard-mode uncertain results. **Routes with `@Idempotent(...)` can now be protected when the module, PostgreSQL store, trusted auth guard and raw-body capture are configured correctly. This is Standard mode only.**

Use `PostgresTransactionalExecutor.execute(...)` for business callbacks or `PostgresTransactionalHttpService.handleExpress(...)` for guarded NestJS Express routes. Do **not** wrap transactional operations with Standard-mode `@Idempotent`. See [Transactional HTTP + EF Core](../docs/TRANSACTIONAL_HTTP_AND_EFCORE_V1.md).

The [packaging workflow](../.github/workflows/mysql-preview.yml) tests the workspace tarballs and separate MySQL provider locally.

See [HTTP integration](../docs/HTTP_STANDARD_V1.md), [PostgreSQL Store](../spec/POSTGRES_STORE_V1.md), and [Getting Started](../docs/GETTING_STARTED.md).
