# MySQL and MariaDB with InnoDB

The shared InnoDB schema supports Standard and Transactional mode across
.NET 10, TypeScript on Node 24 and PHP 8.3+ (64-bit). The integration matrix
targets MySQL 8.4 and MariaDB 11.4. See the [PHP package](../php/packages/mysql/README.md) for installation and the [provider matrix](QUICK_START.md) for .NET and Node.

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

## HTTP integration

Configure the same service namespace, operation ID, trusted tenant and
principal on every host that should share keys. Authenticate and authorize
before returning a stored response. Use a single mode per operation.

| Framework | Standard | Transactional |
| --- | --- | --- |
| ASP.NET Core | Register MySqlIdempotencyStore as IIdempotencyStore and use WithIdempotency after UseIdempotencyKit | Register MySqlDataSource, call AddMySqlTransactionalIdempotency and MapMySqlTransactionalPost |
| NestJS Express | Pass MySqlIdempotencyStore to IdempotencyKitModule.forRoot and decorate the guarded handler with Idempotent | Register MySqlTransactionalHttpModule.forRoot with an executor and resolveCaller, then call MySqlTransactionalHttpService.handleExpress with raw body capture enabled |
| Laravel 12 and 13 | Bind IdempotencyStore to a request-scoped MySqlIdempotencyStore | Bind TransactionalIdempotencyExecutor to MySqlTransactionalExecutor and use the session attribute on the authenticated transactional route |

The ASP.NET Core adapter lives under dotnet/providers. Build the TypeScript
workspace before compiling the private MySQL provider. The NestJS entry
point is dist/nestjs/index.js. Applications supply their own guards and
authorization checks. The synthetic headers in the loopback test lab are
only for tests.

For Eloquent, wrap the PHP executor in EloquentTransactionalExecutor and use
dedicated TransactionalModel subclasses bound through the supplied session.
A single auto-increment insert obtains its generated key from that same PDO
before another query can run. Call save explicitly for generated IDs needed
in a response. Track deferred models through the session. Ordinary writes
on the application's default connection remain independent.

## Bounded transaction admission in Node

Use a shared executor and one queue per dedicated pool. For example, use
`new MySqlTransactionalExecutor(pool, 1000, new MySqlTransactionQueue(8, 128, 3000))`
with a mysql2 pool configured with connectionLimit 8 and waitForConnections
false. At most eight attempts enter connection checkout. Up to 128 more wait
in FIFO order for at most three seconds. Excess and expired attempts fail
before checkout. The HTTP adapter maps the failure to 503. Retry with the
same key. This timeout only governs admission, not SQL or commit.

The queue is optional. Standard-mode calls and unrelated consumers of the
same pool bypass it. Reserve capacity or use a dedicated pool. The snapshot
reports active attempts and pending waiters, not physical driver connections.

## EF Core 10

The development bridge in dotnet/providers/IdempotencyKit.EntityFrameworkCore.MySql
takes a MySqlTransactionalExecutor and a factory creating a new DbContext on
the supplied MySqlConnector connection. Configure the database dialect for the
target instance and disable automatic retry strategies. The bridge enlists
the context in the existing transaction, checks its identity and saves pending
changes before recording the response. Save explicitly to obtain generated
IDs before forming the response. Never control the transaction in the callback.

The bridge depends on EF Core Relational. The disposable integration host uses
Microting.EntityFrameworkCore.MySql 10.0.16 and MySqlConnector 2.6.2 solely
for compatibility testing. For Microting configure `AllowUserVariables=True;UseAffectedRows=False`
on the data source before opening connections. These tests do not certify other EF drivers.

## Local package verification

MySQL and MariaDB share distribution IDs. The .NET provider, ASP.NET Core and
EF Core adapters use IdempotencyKit.MySql, IdempotencyKit.AspNetCore.MySql and
IdempotencyKit.EntityFrameworkCore.MySql. The Node package is @idempotencykit/mysql
with a /nestjs subpath. PHP uses idempotencykit/mysql. No additional MariaDB
package is required.

Run the steps in [the read-only preview workflow](../.github/workflows/mysql-preview.yml)
on a clean checkout. The NuGet feed combines all 14 packages. The npm staging
script converts the private local Core reference to the matching preview version
inside a temporary copy, tests a minimal and a nine-package consumer, then
retains the verified tarball in the supplied local directory. Never distribute
the private workspace directly. The [PHP matrix](PHP_PACKAGIST.md) tests seven
packages including the mysql driver. Database workflows exercise the sources
separately from these installation tests.

## Verification

The [isolated workflow](../.github/workflows/mysql-interop.yml) builds the
.NET fixture, the private TypeScript provider against the local Core workspace,
and a local Composer path fixture. The three workers exercise the same server
and [transactional outcome fixture](../spec/fixtures/transactional-provider-v1.json).
The lab uses disposable loopback databases and synthetic credentials. It creates
test tables and deliberately induces contention. Never target application data.

The shared HTTP suite runs on real Kestrel, NestJS Express and Laravel hosts.
Each database runs the Laravel 12 HTTP path with native PDO and the Laravel 13
path with Eloquent. Both Laravel majors also execute the direct Eloquent
contract. The lab uses dedicated CI service containers for database stop/start.
The PostgreSQL and SQL Server operational-report queries are provider-specific
and excluded here. The HTTP tests use MySqlConnector directly for .NET.

The InnoDB CI matrix also exercises a 60-second soak per runtime at 16
concurrent requests. The Node stress test requires zero transport failures
and zero 503s during its 8, 32 and 128 concurrency windows. Deliberate pool
exhaustion and database interruption remain separate failure tests.
