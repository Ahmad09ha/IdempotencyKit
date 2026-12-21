<?php
declare(strict_types=1);

namespace IdempotencyKit\Sqlite;

use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** @internal */
final class SqliteSupport
{
    public const NOW = "CAST(unixepoch('subsec') * 1000 AS INTEGER)";
    public const DAY_MS = 86400000;
    public const YEAR_MS = 31536000000;

    public static function path(string $path): string
    {
        if (trim($path) === '' || str_contains($path, "\0") || strcasecmp($path, ':memory:') === 0
            || str_starts_with(strtolower($path), 'file:') || preg_match('/\A(?:\\\\\\\\|\/\/)/', $path)) {
            throw new InvalidArgumentException('SQLite requires a local file path, not memory or URI.');
        }
        if (file_exists($path)) {
            $real = realpath($path);
            if ($real === false || !is_file($real)) throw new InvalidArgumentException('Expected database file.');
            return $real;
        }
        $directory = realpath(dirname($path));
        if ($directory === false || !is_dir($directory) || is_link($path)) {
            throw new InvalidArgumentException('Database parent directory must exist.');
        }
        return $directory . DIRECTORY_SEPARATOR . basename($path);
    }

    public static function connect(string $path, int $busyMs, bool $initialize = false): PDO
    {
        self::duration($busyMs, 30000);
        if (!$initialize && !is_file($path)) throw new RuntimeException('Initialize SQLite database before use.');
        $flags = PDO::SQLITE_OPEN_READWRITE | ($initialize ? PDO::SQLITE_OPEN_CREATE : 0);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT => false,
            PDO::SQLITE_ATTR_OPEN_FLAGS => $flags,
        ]);
        if (version_compare((string) $pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.42.0', '<')) {
            throw new RuntimeException('SQLite 3.42+ required for shared millisecond time expressions.');
        }
        $pdo->exec('PRAGMA busy_timeout=' . $busyMs);
        if (!$initialize) {
            if (strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()) !== 'wal') {
                throw new RuntimeException('SQLite requires WAL; initialize database first.');
            }
            $pdo->exec('PRAGMA synchronous=FULL; PRAGMA foreign_keys=ON');
            if ((int) $pdo->query('PRAGMA synchronous')->fetchColumn() !== 2
                || (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
                throw new RuntimeException('Required SQLite durability settings not applied.');
            }
        }
        return $pdo;
    }

    /** @param list<int|string|float|null> $args */
    public static function query(PDO $pdo, string $sql, array $args = [], ?int $blobIndex = null): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($args as $i => $value) {
            $type = $i === $blobIndex ? PDO::PARAM_LOB : match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                is_string($value), is_float($value) => PDO::PARAM_STR,
                default => throw new InvalidArgumentException('Unsupported SQL parameter.'),
            };
            $statement->bindValue($i + 1, $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    public static function hash(string $hash): void
    {
        if (preg_match('/\Av1:[a-f0-9]{64}\z/', $hash) !== 1) throw new InvalidArgumentException('Expected v1 hash.');
    }

    public static function duration(int $value, int $max): void
    {
        if ($value < 1 || $value > $max) throw new InvalidArgumentException('Duration outside supported bounds.');
    }

    public static function owner(string $value): void
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new InvalidArgumentException('Invalid owner UUID.');
        }
    }

    public static function newOwner(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function rollback(PDO $pdo): void
    {
        // SQLite can already have rolled back on FULL/IOERR/ROLLBACK conflicts.
        try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
    }

    public static function read(PDO $pdo, string $scope): ?array
    {
        $row = self::query($pdo, "SELECT *, typeof(response_body) AS body_type, lease_expires_at <= " . self::NOW
            . ' AS expired FROM idempotencykit_records WHERE scope_key_hash=?', [$scope])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function insert(PDO $pdo, string $scope, string $fingerprint, string $owner, int $lease): void
    {
        self::query($pdo, "INSERT INTO idempotencykit_records(scope_key_hash,request_fingerprint,state,owner_token,lease_expires_at)
            VALUES (?,?,'processing',?," . self::NOW . '+?)', [$scope, $fingerprint,$owner,$lease]);
    }

    public static function expire(PDO $pdo, string $scope): bool
    {
        return self::query($pdo, "UPDATE idempotencykit_records SET state='uncertain', owner_token=NULL,lease_expires_at=NULL
            WHERE scope_key_hash=? AND state='processing' AND (lease_expires_at IS NULL OR lease_expires_at <= "
            . self::NOW . ')', [$scope])->rowCount() === 1;
    }

    public static function validateResponse(StoredHttpResponse $response): StoredHttpResponse
    {
        if ($response->statusCode < 200 || $response->statusCode > 299
            || in_array($response->statusCode, [204,205,206], true)
            || strlen($response->body) > 262144 || !json_validate($response->body)
            || strlen($response->contentType) > 128
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f-\xff]/', $response->contentType) === 1
            || !in_array(strtolower(trim(explode(';', $response->contentType, 2)[0])),
                ['application/json','application/problem+json'], true)) {
            throw new InvalidArgumentException('Unsupported stored JSON response.');
        }
        $headers = [];
        foreach ($response->headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) throw new InvalidArgumentException('Invalid replay header.');
            $name = strtolower($name);
            if (!in_array($name, ['location','etag','content-language'], true)
                || array_key_exists($name,$headers) || strlen($value) > 4096
                || preg_match('/[\x00-\x08\x0a-\x1f\x7f-\xff]/', $value) === 1) {
                throw new InvalidArgumentException('Unsafe or duplicate replay header.');
            }
            $headers[$name] = $value;
        }
        return new StoredHttpResponse($response->statusCode,$response->contentType,$response->body,$headers);
    }

    public static function readResponse(array $row): StoredHttpResponse
    {
        if (!isset($row['response_status'],$row['response_content_type'],$row['response_body'],$row['response_headers'])
            || $row['body_type'] !== 'blob' || !is_int($row['response_status']) || !is_string($row['response_body'])) throw new RuntimeException('Incomplete stored SQLite response.');
        $headers = json_decode($row['response_headers'], false, 512, JSON_THROW_ON_ERROR);
        if (!$headers instanceof \stdClass) throw new RuntimeException('Invalid headers.');
        return self::validateResponse(new StoredHttpResponse((int)$row['response_status'],
            $row['response_content_type'],$row['response_body'],(array)$headers));
    }

    public static function complete(PDO $pdo, string $scope, string $fingerprint, string $owner,
        StoredHttpResponse $response, int $retention, bool $requireLease): bool
    {
        $sql = "UPDATE idempotencykit_records SET state='completed',owner_token=NULL,lease_expires_at=NULL,
           response_status=?,response_content_type=?,response_body=?,response_headers=?,completed_at="
           . self::NOW . ',expires_at=' . self::NOW . "+? WHERE scope_key_hash=? AND request_fingerprint=?
            AND state='processing' AND owner_token=?";
        if ($requireLease) $sql .= ' AND lease_expires_at > ' . self::NOW;
        return self::query($pdo,$sql,[$response->statusCode,$response->contentType,$response->body,
            json_encode((object)$response->headers,JSON_THROW_ON_ERROR),$retention,$scope,$fingerprint,$owner],2)->rowCount() === 1;
    }
}
