# MySQL and MariaDB development providers

The shared InnoDB schema supports Standard and Transactional mode across
.NET 10, TypeScript on Node 24 and PHP 8.3+ (64-bit). The integration matrix
targets MySQL 8.4 and MariaDB 11.4. These are development sources. The
published package lists, HTTP adapters and ORM integrations are unchanged.

Apply [the migration](../spec/sql/mysql/001_idempotencykit_records.sql)
once on the writable primary using a migration identity. Verify existing
tables separately. CREATE TABLE IF NOT EXISTS leaves an existing definition
untouched. Use InnoDB for the business tables as well. Use strict SQL mode,
utf8mb4 and autocommit outside explicit transactions. Route all claims,
completion and recovery reads to the same authoritative database.

| Runtime | Entry points | Connection |
| --- | --- | --- |
| .NET | IdempotencyKit.MySql.MySqlIdempotencyStore and MySqlTransactionalExecutor | MySqlConnector MySqlDataSource with connection reset enabled |
| TypeScript | MySqlIdempotencyStore and MySqlTransactionalExecutor under typescript/providers/mysql | dedicated mysql2/promise pool with default binary and number decoding |
| PHP | IdempotencyKit\MySql\MySqlIdempotencyStore and MySqlTransactionalExecutor | idle PDO for Standard, factory returning a fresh nonpersistent PDO for Transactional, native prepares and exception mode |

## Semantics

* Authorize every request before replay. Use the shared Core scope and fingerprint.
* Standard mode fences writes by owner token. An expired processing claim becomes
  uncertain. Reconcile it before taking further action. Only expired completed
  rows are eligible for bounded cleanup.
* Transactional mode reserves the primary key inside a READ COMMITTED transaction.
  A duplicate key reads the existing outcome. Only an InnoDB lock wait timeout
  during reservation maps to in-progress. The lock budget rounds up to whole
  seconds. Deadlocks and business SQL failures propagate without callback retries.
* Use the supplied connection and transaction for all business SQL. Callbacks are
  trusted. Do not commit, roll back, change session settings, execute implicit
  commit statements such as DDL, or use nontransactional tables. The savepoint
  checks transaction continuity but cannot undo an explicit or implicit commit.
* Retry an ambiguous commit with the same key. Network calls and other external
  effects need their own coordination. The stored response is limited to
  256 KiB of valid JSON with portable replay headers.

## Verification

The [isolated workflow](../.github/workflows/mysql-interop.yml) builds the
.NET fixture, the private TypeScript provider against the local Core workspace,
and a local Composer path fixture. The three workers exercise the same server
and [transactional outcome fixture](../spec/fixtures/transactional-provider-v1.json).
The lab uses disposable loopback databases and synthetic credentials. It creates
test tables and deliberately induces contention. Never target application data.
