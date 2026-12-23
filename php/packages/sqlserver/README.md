# idempotencykit/sqlserver

Coordinate retries on SQL Server 2022 using PDO_SQLSRV.

[Packagist catalog](https://packagist.org/packages/idempotencykit/) · [Source and issues](https://github.com/Ahmad09ha/IdempotencyKit) · [PHP guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md)

## Install

Use PHP 8.3+ with mbstring. Pin each beta dependency explicitly in the consuming project.

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/sqlserver:0.1.0-beta.1
```

The installed migration is `vendor/idempotencykit/sqlserver/migrations/001_idempotencykit_records.sql`. Apply it once before serving requests.

## Integration

PHP 8.3+, 64-bit PHP, Microsoft's PDO_SQLSRV extension and SQL Server 2022.
The shared migration is `migrations/001_idempotencykit_records.sql`. Apply it
using a separate migration identity to the same database as the business tables.

- `SqlServerIdempotencyStore`: Standard mode, independently committed claims,
  fenced completion/lease extension, uncertainty and completed-only retention purge.
- `SqlServerTransactionalExecutor`: same-database business SQL and replay response
  are committed atomically. Pass a factory returning a dedicated, idle PDO_SQLSRV
  session in exception mode; native prepared statements; disable connection pooling
  where supported (on Linux/macOS configure unixODBC pooling rather than relying
  on ConnectionPooling). Disable idle auto-reconnection for dedicated transactional
  sessions. Use encrypted connections with certificate verification.
- The transaction-owned application lock is identical to the .NET and TypeScript
  providers: `IdempotencyKit:v1:` + scope hash. Only an application-lock timeout
  is classified as in-progress; deadlocks, connection failures and SQL failures
  are surfaced. Never automatically repeat a callback on an uncertain commit.

The trusted callback receives a restricted synchronous SQL session (execute/query),
not raw PDO or statements. Single DML/SELECT only; any SQL error poisons the
session, even if caught by the callback. The session checks transaction identity
and committability and invalidates on exit. This is not a sandbox for untrusted
SQL, and callers must not access the idempotency table or control transactions. External effects and independent connections
are not atomic. Standard mode does not make independent business commits atomic.
Expired processing records are uncertain, not automatically reacquired.

Response validation follows v1 (JSON body, <=262144 bytes, allowed replay headers).
Response bytes are stored as varbinary(max), with no JSON reserialization.

The separate `php/sqlserver-tests` Composer workspace keeps the optional native
driver out of the Core/SQLite/PostgreSQL jobs. CI uses a disposable local SQL
Server 2022 instance. The same CI runs PHP, .NET and TypeScript against a shared disposable database
for six-direction replay, mismatch, fencing, rollback and real lock contention.
Azure SQL and clustering/failover have not been tested.
