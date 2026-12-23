# IdempotencyKit for PHP (development)

See the [seven-package Composer preflight](../docs/PHP_PACKAGIST.md) for versioning,
driver requirements and isolated installation checks.

## Core

Framework-independent PHP implementation of the IdempotencyKit v1 core. This is
source code only; no Composer/Packagist publication is included. PHP 8.3+ and
mbstring are required (no third-party runtime packages).

## Run

From the repository root:

```sh
composer --working-dir=php/packages/core install
php php/tests/core.php
```

The tests consume the original shared `spec/test-vectors/fingerprint-v1.json`
and `spec/fixtures/transactional-provider-v1.json` directly. The latter verifies
outcome contracts, not database behavior.

## Example

```php
require 'php/packages/core/vendor/autoload.php';

use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;

$scopeKey = RequestIdentityHasher::computeScopeKey([
    'namespace' => 'orders-api',
    'operationId' => 'orders.create.v1',
    'principalId' => 'user-25', // authenticated server-side identity
    'tenantId' => 'tenant-10', // authenticated server-side tenancy
    'clientKey' => 'order-abc-123',
]);

$fingerprint = RequestFingerprinter::compute([
    'method' => 'POST',
    'operationId' => 'orders.create.v1',
    'path' => '/orders',
    'query' => [],
    'bodyJson' => '{"productId":50,"quantity":2}', // original request text
]);
```

See [IK-CJSON/1](../spec/IDENTITY_AND_FINGERPRINT.md) for hashing semantics,
limits and trusted scope requirements. PHP uses a bounded parser retaining raw
decimal tokens and UTF-16BE byte ordering; native JSON decoding is restricted
to validated string tokens. No Unicode normalization is applied. Blank scope
checks reject whitespace including U+0085 and U+FEFF (conservative union of
.NET and JS whitespace rules); the parser enforces a maximum of 32 containers.

The Core exposes state and result enums, binary-safe response DTO, Standard-mode
store and provider-neutral Transactional-mode executor interfaces, and bounded
process-local telemetry. PHP interfaces are synchronous with millisecond
durations; future drivers own the actual transaction/session and all database
coordination. Result constructors enforce status/payload consistency.

The Core package itself contains no database adapter, middleware, Laravel
integration, HTTP replay, or storage. No exactly-once guarantee is implied.
Providers must separately pass real database concurrency, rollback,
crash/replay and authorization integration tests. See
[provider contract](../spec/PROVIDER_ARCHITECTURE_V1.md).

## PostgreSQL provider (development)

See [PostgreSQL workspace package](packages/postgres/README.md) for its PDO
connection contract, migration, real-database tests and failure boundaries.
The provider reuses the existing shared SQL schema without modification.
It implements Standard and Transactional modes, not Laravel middleware.

## SQLite provider (development)

See [SQLite workspace package](packages/sqlite/README.md). Local file-backed
WAL/FULL Standard and Transactional implementations, using the byte-identical
shared migration. Its synchronous, restricted session owns the transaction;
database-wide busy errors fail closed instead of claiming the key is busy.

## SQL Server provider (development)

See [SQL Server workspace package](packages/sqlserver/README.md) for the
PDO_SQLSRV connection contract, shared migration, and integration tests.
Separate Composer workspace avoids requiring the native SQL Server driver
for the other providers.

## HTTP integration (development)

See [HTTP v1](packages/http/README.md) for protected JSON writes and authorized
replay. Run `php php/tests/http.php` after installing the PHP workspace.
The PostgreSQL CI harness exercises PHP, ASP.NET Core and NestJS together.

## Laravel middleware (development)

See the [Laravel package](packages/laravel/README.md) for service bindings,
tenant scope, Gate authorization and the transaction session contract.
The isolated test workspace lives in laravel-tests.

## MySQL and MariaDB

Use [idempotencykit/mysql](packages/mysql/README.md) with PDO MySQL and InnoDB.
