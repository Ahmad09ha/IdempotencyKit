<?php
declare(strict_types=1);

namespace IdempotencyKit\Postgres;

use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

/** @internal Shared SQL and validation for Standard and Transactional modes. */
final class PostgresSupport
{
    public const DAY_MS = 86400000;
    public const YEAR_MS = 31536000000;

    public static function requireConnection(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)
            || $pdo->getAttribute(PDO::ATTR_PERSISTENT)
            || $pdo->inTransaction()) {
            throw new InvalidArgumentException('Expected idle, non-persistent PostgreSQL PDO with exception mode and native prepares.');
        }
        if ($pdo->query("SHOW transaction_read_only")->fetchColumn() !== 'off') {
            throw new InvalidArgumentException('An authoritative writable PostgreSQL connection is required.');
        }
        if ($pdo->query("SHOW client_encoding")->fetchColumn() !== 'UTF8') {
            throw new InvalidArgumentException('PostgreSQL client encoding must be UTF8.');
        }
    }

    /** @param list<string|int> $args */
    public static function query(PDO $pdo, string $sql, array $args = []): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($args as $i => $arg) {
            $statement->bindValue($i + 1, $arg, is_int($arg) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        return $statement;
    }

    public static function hash(string $value): void
    {
        if (preg_match('/\Av1:[a-f0-9]{64}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Expected v1 SHA-256 hash.');
        }
    }

    public static function duration(int $value, int $max): void
    {
        if ($value < 1 || $value > $max) {
            throw new InvalidArgumentException('Duration outside supported millisecond range.');
        }
    }

    public static function uuid(string $value): void
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new InvalidArgumentException('Invalid owner UUID.');
        }
    }

    public static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function read(PDO $pdo, string $scope): ?array
    {
        $row = self::query($pdo, <<<'SQL'
            SELECT request_fingerprint, state,
                CASE WHEN lease_expires_at <= clock_timestamp() THEN 1 ELSE 0 END AS lease_expired,
                response_status, response_content_type,
                encode(response_body, 'base64') AS body_base64, response_headers::text AS response_headers
            FROM idempotencykit_records WHERE scope_key_hash = ?
            SQL, [$scope])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Normalize permitted response headers; preserve original JSON bytes. */
    public static function validateResponse(StoredHttpResponse $response): StoredHttpResponse
    {
        if ($response->statusCode < 200 || $response->statusCode > 299
            || in_array($response->statusCode, [204, 205, 206], true)
            || strlen($response->body) > 262144
            || !json_validate($response->body)
            || strlen($response->contentType) > 128
            || preg_match('/[\x00-\x08\x0a-\x1f\x7f-\xff]/', $response->contentType) === 1
            || !in_array(strtolower(trim(explode(';', $response->contentType, 2)[0])),
                ['application/json', 'application/problem+json'], true)) {
            throw new InvalidArgumentException('Unsupported stored JSON response.');
        }
        $headers = [];
        foreach ($response->headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException('Invalid replay header.');
            }
            $name = strtolower($name);
            if (!in_array($name, ['location', 'etag', 'content-language'], true)
                || array_key_exists($name, $headers) || strlen($value) > 4096
                || preg_match('/[\x00-\x08\x0a-\x1f\x7f-\xff]/', $value) === 1) {
                throw new InvalidArgumentException('Unsafe or duplicate replay header.');
            }
            $headers[$name] = $value;
        }
        return new StoredHttpResponse($response->statusCode, $response->contentType, $response->body, $headers);
    }

    public static function readResponse(array $row): StoredHttpResponse
    {
        if (!isset($row['response_status'], $row['response_content_type'], $row['body_base64'], $row['response_headers'])) {
            throw new RuntimeException('Incomplete persisted response.');
        }
        $body = base64_decode($row['body_base64'], true);
        $headers = json_decode($row['response_headers'], false, 512, JSON_THROW_ON_ERROR);
        if ($body === false || !$headers instanceof \stdClass) {
            throw new RuntimeException('Invalid persisted response.');
        }
        return self::validateResponse(new StoredHttpResponse((int) $row['response_status'],
            $row['response_content_type'], $body, (array) $headers));
    }

    public static function insert(PDO $pdo, string $scope, string $fingerprint, string $owner, int $leaseMs): bool
    {
        return self::query($pdo, <<<'SQL'
            INSERT INTO idempotencykit_records
                (scope_key_hash, request_fingerprint, state, owner_token, lease_expires_at)
            VALUES (?, ?, 'processing', CAST(? AS uuid),
                clock_timestamp() + CAST(? AS double precision) * interval '1 millisecond')
            ON CONFLICT (scope_key_hash) DO NOTHING
            RETURNING owner_token
            SQL, [$scope, $fingerprint, $owner, $leaseMs])->fetchColumn() !== false;
    }

    /** Transactional reservations are uncommitted and fenced by the transaction, not the lease. */
    public static function complete(PDO $pdo, string $scope, string $fingerprint, string $owner,
        StoredHttpResponse $response, int $retention, bool $requireLease): bool
    {
        $sql = <<<'SQL'
            UPDATE idempotencykit_records
            SET state = 'completed', owner_token = NULL, lease_expires_at = NULL,
                response_status = ?, response_content_type = ?, response_body = decode(?, 'base64'),
                response_headers = CAST(? AS jsonb), completed_at = clock_timestamp(),
                expires_at = clock_timestamp() + CAST(? AS double precision) * interval '1 millisecond'
            WHERE scope_key_hash = ? AND request_fingerprint = ?
                AND state = 'processing' AND owner_token = CAST(? AS uuid)
            SQL;
        if ($requireLease) {
            $sql .= ' AND lease_expires_at > clock_timestamp()';
        }
        return self::query($pdo, $sql, [$response->statusCode, $response->contentType,
            base64_encode($response->body), json_encode((object) $response->headers, JSON_THROW_ON_ERROR),
            $retention, $scope, $fingerprint, $owner])->rowCount() === 1;
    }
}
