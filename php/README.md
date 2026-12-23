# IdempotencyKit for PHP

Start with PHP 8.3+ and mbstring. For database providers use 64-bit PHP, PDO and the driver for your database. [Browse releases on Packagist](https://packagist.org/packages/idempotencykit/).

## Install with Composer

All seven packages are published on Packagist at `v0.1.0-beta.1`. Choose one database driver. MySQL and MariaDB share the `mysql` package.

In a new directory, install Core to try the [request identity example](packages/core/README.md). Core computes keys and fingerprints. Persistent replay requires storage and an integration.

```sh
composer require idempotencykit/core:0.1.0-beta.1
```

For a standalone PHP HTTP endpoint backed by PostgreSQL:

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/http:0.1.0-beta.1 idempotencykit/postgres:0.1.0-beta.1
```

For Laravel 12 or 13 with MySQL or MariaDB:

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/http:0.1.0-beta.1 idempotencykit/laravel:0.1.0-beta.1 idempotencykit/mysql:0.1.0-beta.1
```

Explicit beta pins allow these packages without changing the entire project's minimum stability. After installation, run `composer show "idempotencykit/*"` to inspect the resolved versions.

## Connect the components

| Integration guide | When to use it | Setup | Packagist |
| --- | --- | --- | --- |
| [core](packages/core/README.md) | Custom integrations | Compute the scope from a trusted principal and tenant | [idempotencykit/core](https://packagist.org/packages/idempotencykit/core) |
| [http](packages/http/README.md) | Framework-independent JSON endpoints | Authenticate and authorize every request before replay | [idempotencykit/http](https://packagist.org/packages/idempotencykit/http) |
| [postgres](packages/postgres/README.md) | PostgreSQL | pdo_pgsql | [idempotencykit/postgres](https://packagist.org/packages/idempotencykit/postgres) |
| [mysql](packages/mysql/README.md) | MySQL or MariaDB | pdo_mysql and InnoDB | [idempotencykit/mysql](https://packagist.org/packages/idempotencykit/mysql) |
| [sqlite](packages/sqlite/README.md) | Local single-host file | pdo_sqlite, SQLite 3.42+, WAL | [idempotencykit/sqlite](https://packagist.org/packages/idempotencykit/sqlite) |
| [sqlserver](packages/sqlserver/README.md) | SQL Server | pdo_sqlsrv and a compatible ODBC driver | [idempotencykit/sqlserver](https://packagist.org/packages/idempotencykit/sqlserver) |
| [laravel](packages/laravel/README.md) | Laravel middleware and Eloquent | Bind the provider, set IDEMPOTENCYKIT_NAMESPACE and define the route Gate | [idempotencykit/laravel](https://packagist.org/packages/idempotencykit/laravel) |

1. Apply `vendor/idempotencykit/<provider>/migrations/001_idempotencykit_records.sql` to the writable business database. For SQLite follow the file initialization instructions.
2. Choose Standard mode for a claim and recorded response, or Transactional mode for a write and response committed on one supplied session.
3. Send the same `Idempotency-Key` and JSON on retries. Check that the second call returns the stored response and that there is only one business row. Change the body with the same key to test HTTP 422.
4. Keep completed records longer than the retry window. Reconcile uncertain operations before repeating side effects. [Operations guide](../docs/OPERATIONS.md).

## Run the source tests

From the [monorepo](https://github.com/Ahmad09ha/IdempotencyKit) root:

```sh
composer --working-dir=php/packages/core install
php php/tests/core.php
composer --working-dir=php install
php php/tests/http.php
```

The workspace requires the PostgreSQL and SQLite extensions. See [Composer verification](../docs/PHP_PACKAGIST.md), [shared identity rules](../spec/IDENTITY_AND_FINGERPRINT.md) and [provider contracts](../spec/PROVIDER_ARCHITECTURE_V1.md).
