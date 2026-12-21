<?php
declare(strict_types=1);

namespace IdempotencyKit\Sqlite;

use PDO;
use InvalidArgumentException;
use RuntimeException;

/** Explicit initializer, never invoked from a request-time store operation. */
final class SqliteDatabase
{
    public static function initialize(string $path): void
    {
        $path = SqliteSupport::path($path);
        $pdo = SqliteSupport::connect($path, 5000, true);
        $mode = $pdo->query('PRAGMA journal_mode=WAL')->fetchColumn();
        if (strtolower((string) $mode) !== 'wal') throw new RuntimeException('Could not enable SQLite WAL.');
        $pdo->exec('PRAGMA synchronous=FULL; PRAGMA foreign_keys=ON');
        $schema = file_get_contents(__DIR__ . '/../migrations/001_idempotencykit_records.sql');
        if ($schema === false) throw new RuntimeException('Missing SQLite migration.');
        $pdo->exec($schema);
    }
}
