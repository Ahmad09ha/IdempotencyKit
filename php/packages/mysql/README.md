# idempotencykit/mysql

Use one provider for MySQL 8.4 and MariaDB 11.4 with InnoDB.

[Packagist catalog](https://packagist.org/packages/idempotencykit/) · [Source and issues](https://github.com/Ahmad09ha/IdempotencyKit) · [PHP guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md)

## Install

Use PHP 8.3+ with mbstring. Pin each beta dependency explicitly in the consuming project.

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/mysql:0.1.0-beta.1
```

The installed migration is `vendor/idempotencykit/mysql/migrations/001_idempotencykit_records.sql`. Apply it once before serving requests.

## Integration

InnoDB Standard and Transactional storage for PHP 8.3+ on 64-bit systems
with mbstring, PDO and pdo_mysql. Use the same InnoDB database for the protected writes and replay records.
The migration is in `migrations/001_idempotencykit_records.sql`.

See the [connection and transaction contract](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/docs/MYSQL_MARIADB.md).

Use an idle, nonpersistent PDO with exceptions and native prepares. Given the database credentials in your application:

```php
use IdempotencyKit\MySql\{MySqlIdempotencyStore, MySqlTransactionalExecutor};

$connect = static fn() => new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_PERSISTENT => false,
]);
$store = new MySqlIdempotencyStore($connect());
$executor = new MySqlTransactionalExecutor($connect);
```

Use the supplied PDO for all SQL in the transactional callback. Let the executor control commit and rollback.
