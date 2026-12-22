<?php
declare(strict_types=1);

namespace IdempotencyKit\SqlServer;

use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

/** @internal Shared SQL and validation for Standard and Transactional modes. */
final class SqlServerSupport
{
    public const DAY_MS = 86400000;
    public const YEAR_MS = 31536000000;

    public static function requireConnection(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlsrv'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $pdo->inTransaction()) {
            throw new InvalidArgumentException('Expected idle SQL Server PDO in exception mode.');
        }
        // Dedicated connection factory; use native prepared statements and no pooling.
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->exec('SET IMPLICIT_TRANSACTIONS OFF; SET TRANSACTION ISOLATION LEVEL READ COMMITTED; SET XACT_ABORT ON; SET NOCOUNT OFF; SET TEXTSIZE 2147483647');
        if ((int) $pdo->query('SELECT @@TRANCOUNT')->fetchColumn() !== 0) {
            throw new InvalidArgumentException('Expected no active SQL Server transaction.');
        }
    }

    public static function acquireKeyLock(PDO $pdo, string $key, int $wait): bool
    {
        $statement = self::query($pdo, "DECLARE @code int; EXEC @code=sys.sp_getapplock @Resource=?, @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=?, @DbPrincipal='public'; SELECT @code AS lock_code", ['IdempotencyKit:v1:'.$key,$wait]);
        try {
            do {
                if ($statement->columnCount() > 0) {
                    $row = $statement->fetch(PDO::FETCH_ASSOC);
                    if (isset($row['lock_code'])) {
                        $code = (int) $row['lock_code'];
                        if ($code >= 0) return true;
                        if ($code === -1) return false;
                        throw new RuntimeException('SQL Server key lock failed: '.$code);
                    }
                }
            } while ($statement->nextRowset());
            throw new RuntimeException('Missing SQL Server application lock status.');
        } finally {
            $statement->closeCursor();
        }
    }

    public static function assertTransaction(PDO $pdo,string $transactionId): void
    {
        $statement=$pdo->query('SELECT @@TRANCOUNT AS depth, XACT_STATE() AS state, CURRENT_TRANSACTION_ID() AS transaction_id');
        try { $tx=$statement->fetch(PDO::FETCH_ASSOC); } finally { $statement->closeCursor(); }
        if (!$pdo->inTransaction() || !is_array($tx) || (int)$tx['depth']!==1
            || (int)$tx['state']!==1 || (string)$tx['transaction_id']!==$transactionId) {
            throw new RuntimeException('Expected same committable transaction.');
        }
    }

    public static function rollback(PDO $pdo): void
    {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (\Throwable) {}
    }

    /** @param list<string|int> $args */
    public static function query(PDO $pdo, string $sql, array $args = []): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($args as $i => $arg) {
            $type = match(true){ is_int($arg)=>PDO::PARAM_INT, $arg===null=>PDO::PARAM_NULL, is_string($arg),is_float($arg)=>PDO::PARAM_STR, default=>throw new InvalidArgumentException("Unsupported SQL parameter.") };
            $statement->bindValue($i + 1, $arg, $type);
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
        $statement = self::query($pdo, <<<'SQL'
            SELECT request_fingerprint, state,
                CASE WHEN lease_expires_at <= SYSUTCDATETIME() THEN 1 ELSE 0 END AS lease_expired,
                response_status, response_content_type,
                CONVERT(varchar(max), response_body, 2) AS body_hex, response_headers
            FROM dbo.idempotencykit_records WHERE scope_key_hash = ?
            SQL, [$scope]);
        try {
            $row=$statement->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } finally { $statement->closeCursor(); }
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
        if (!isset($row['response_status'], $row['response_content_type'], $row['body_hex'], $row['response_headers'])) {
            throw new RuntimeException('Incomplete persisted response.');
        }
        $body = hex2bin($row['body_hex']);
        $headers = json_decode($row['response_headers'], false, 512, JSON_THROW_ON_ERROR);
        if ($body === false || !$headers instanceof \stdClass) {
            throw new RuntimeException('Invalid persisted response.');
        }
        return self::validateResponse(new StoredHttpResponse((int) $row['response_status'],
            $row['response_content_type'], $body, (array) $headers));
    }

    public static function insert(PDO $pdo, string $scope, string $fingerprint, string $owner, int $leaseMs): void
    {
        self::query($pdo, <<<'SQL'
            INSERT INTO dbo.idempotencykit_records
                (scope_key_hash, request_fingerprint, state, owner_token, lease_expires_at)
            VALUES (?, ?, 'processing', CONVERT(uniqueidentifier,?),
                DATEADD(millisecond, ?, DATEADD(second, ?, SYSUTCDATETIME())))
            SQL, [$scope, $fingerprint, $owner, $leaseMs % 1000, intdiv($leaseMs,1000)])->closeCursor();
    }

    public static function complete(PDO $pdo, string $scope, string $fingerprint, string $owner,
        StoredHttpResponse $response, int $retention, bool $requireLease): bool
    {
        $sql = <<<'SQL'
            UPDATE dbo.idempotencykit_records
            SET state='completed', owner_token=NULL, lease_expires_at=NULL,
                response_status=?, response_content_type=?, response_body=CONVERT(varbinary(max), CONVERT(varchar(max),?), 2),
                response_headers=?, completed_at=SYSUTCDATETIME(),
                expires_at=DATEADD(millisecond, ?, DATEADD(second, ?, SYSUTCDATETIME()))
            WHERE scope_key_hash=? AND request_fingerprint=? AND state='processing'
                AND owner_token=CONVERT(uniqueidentifier,?)
                AND DATALENGTH(CONVERT(varbinary(max), CONVERT(varchar(max),?),2))=?
            SQL;
        if ($requireLease) $sql .= ' AND lease_expires_at > SYSUTCDATETIME()';
        return self::query($pdo,$sql,[$response->statusCode,$response->contentType,
            bin2hex($response->body),json_encode((object)$response->headers,JSON_THROW_ON_ERROR),
            $retention%1000,intdiv($retention,1000),$scope,$fingerprint,$owner,bin2hex($response->body),strlen($response->body)])->rowCount() === 1;
    }
}
