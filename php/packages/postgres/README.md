# idempotencykit/postgres

Coordinate retries on PostgreSQL using PDO and a shared records table.

[Packagist catalog](https://packagist.org/packages/idempotencykit/) · [Source and issues](https://github.com/Ahmad09ha/IdempotencyKit) · [PHP guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md)

## Install

Use PHP 8.3+ with mbstring. Pin each beta dependency explicitly in the consuming project.

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/postgres:0.1.0-beta.1
```

The installed migration is `vendor/idempotencykit/postgres/migrations/001_idempotencykit_records.sql`. Apply it once before serving requests.

## Integration

Native PDO PostgreSQL provider. PHP 8.3+, 64-bit PHP, mbstring, PDO and
pdo_pgsql. No external runtime Composer dependency except the sibling
idempotencykit/core package.

Apply the shared migration in `migrations/001_idempotencykit_records.sql`
through a managed migration tool. Use PostgreSQL 15+ on an authoritative
writable primary. No automatic schema changes are performed by the provider.

Use a dedicated idle, nonpersistent PostgreSQL PDO, with native prepared
statements, exception mode, UTF-8 encoding. Do not share a session between
overlapping requests, change its search path/settings, or wrap Standard
mode store calls in another transaction.

    $connect = static fn() => new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false,
    ]);

    $store = new IdempotencyKit\Postgres\PostgresIdempotencyStore($connect());
    $executor = new IdempotencyKit\Postgres\PostgresTransactionalExecutor($connect);
    $outcome = $executor->execute($scopeHash, $fingerprint,
        function (PDO $session) use ($productId, $quantity) {
            $sql = $session->prepare('INSERT INTO orders(product_id, quantity) VALUES (?, ?) RETURNING id');
            $sql->execute([$productId, $quantity]);
            $id = $sql->fetchColumn();
            return new IdempotencyKit\Core\StoredHttpResponse(
                201, 'application/json', json_encode(['id' => $id], JSON_THROW_ON_ERROR),
                ['Location' => '/orders/' . $id]);
        }, 86400000);

The connection factory must return a fresh, exclusively owned, nonpersistent
PDO every time. All domain SQL must use exactly the supplied PDO. The callback
is trusted application code: never issue BEGIN/COMMIT/ROLLBACK, alter
connection settings, retain the session, manipulate the idempotency table, use
another connection or perform external effects expecting rollback. Transaction
identity checks can detect accidental replacement, but cannot reverse a commit
explicitly issued by a misbehaving callback.

Standard mode claims are independently committed; an expired lease becomes
uncertain, not reclaimable. Transactional mode uses one READ COMMITTED
transaction, unique-key reservation, validated 2xx JSON response and
same-transaction completion. Only claim SQLSTATE 55P03 is translated to
in_progress. Other storage errors throw; no callback automatic retry, including
ambiguous COMMIT. Resolve retry with the same scope and fingerprint on the
authoritative primary. Response bytes, status and allowlisted headers are
validated on write and read. PHP's JSON validator rejects malformed UTF-8 and
unpaired surrogates; deeply nested responses beyond its 512-level limit also fail
closed. Authentication and fresh authorization belong to the HTTP adapter.

Integration tests use real PostgreSQL 17, separate connections/processes and
a randomly named isolated schema. Run only against a disposable test database:

    composer --working-dir=php install
    export IDEMPOTENCYKIT_TEST_POSTGRES_DSN='pgsql:host=127.0.0.1;dbname=postgres'
    export IDEMPOTENCYKIT_TEST_POSTGRES_USER=postgres
    export IDEMPOTENCYKIT_TEST_POSTGRES_PASSWORD=testpass
    php php/tests/postgres.php

The tests require privileges to create/drop the isolated schema, and to
terminate their own test backend. No Laravel integration, remote service
atomicity, cross-database transaction, or failover durability guarantee is
included. See the shared transactional and provider specifications.

The three-runtime interop harness lives in
typescript/tests/postgres-interop/three-runtime.mjs. The actual PHP, .NET and
TypeScript providers independently derive scope and fingerprint, replay exact
persisted bytes and exercise cross-runtime owner fencing and lock contention.
The CI runs this test against a fresh PostgreSQL 17 service, with no HTTP
middleware.
