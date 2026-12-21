# IdempotencyKit SQLite for PHP (development)

Native PDO SQLite provider for local file-backed databases, PHP 8.3+ 64-bit,
pdo_sqlite, mbstring (Core), SQLite 3.42+ (shared millisecond SQL). No remote,
network-shared, in-memory or URI database configuration is supported. The
caller must ensure the filesystem is local and supports SQLite WAL locking.
No package has been published.

Initialize or apply the shared migration explicitly; request operations must
not implicitly create a new file or run DDL.

    use IdempotencyKit\Sqlite\SqliteDatabase;
    use IdempotencyKit\Sqlite\SqliteTransactionalExecutor;
    use IdempotencyKit\Sqlite\SqliteTransactionSession;
    use IdempotencyKit\Core\StoredHttpResponse;

    SqliteDatabase::initialize('/local/data/orders.db');
    $executor = new SqliteTransactionalExecutor('/local/data/orders.db', 250);
    $result = $executor->execute($scopeHash, $fingerprint,
        function (SqliteTransactionSession $session) use ($quantity) {
            $session->execute('INSERT INTO orders(quantity) VALUES (?)', [$quantity]);
            $id = $session->lastInsertId();
            return new StoredHttpResponse(201, 'application/json',
                json_encode(['id' => $id], JSON_THROW_ON_ERROR), ['location' => '/orders/' . $id]);
        }, 86400000);

The initializer enables WAL and applies the packaged, byte-identical shared
migration. Each operation uses its own non-persistent connection, enforces
WAL/FULL and foreign keys, and uses a bounded 1–30000ms busy timeout.
BEGIN IMMEDIATE reserves the single writer before the callback; unrelated
writers may also block. SQLITE_BUSY/LOCKED are storage failures, not
same-key in_progress. No automatic callback or COMMIT retry.

The session exposes execute, query and lastInsertId, not raw PDO or statement
objects. It accepts one parameterized DML/SELECT statement (no semicolons,
leading comments or explicit transaction control). Any SQL error poisons the
session even if caught by application code, preventing subsequent writes
after an automatic SQLite rollback. Session is invalidated at callback exit.
The callback must be synchronous, short and trusted: this is not a sandbox for
arbitrary SQL, and must not touch the idempotency table, use another connection
or perform external work expecting rollback. Avoid reentry into the same file.
Store responses use BLOB bytes and the same header/content restrictions as
PostgreSQL. PHP JSON validation also rejects malformed UTF-8, unpaired
surrogates and nesting beyond 512 levels.

Run from repository root:

    composer --working-dir=php install
    php php/tests/sqlite.php

Tests create a random temporary local file, run independent worker processes,
prove rollback, response replay, lease/fencing and busy behavior, and kill
workers before/after COMMIT. The separate Three Runtime SQLite Interop CI runs
13 interoperability scenarios plus real file permission denial and actual
ENOSPC on an isolated ext4 filesystem, verifying recovery and no partial commit.
These are not guarantees of cross-host filesystem locking or physical power-loss
durability. HTTP authorization and framework integration remain follow-ups.
