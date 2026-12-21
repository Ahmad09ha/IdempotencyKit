<?php
declare(strict_types=1);

namespace IdempotencyKit\Sqlite;

use IdempotencyKit\Core\IdempotencyStore;
use IdempotencyKit\Core\IdempotencyClaimResult;
use IdempotencyKit\Core\IdempotencyClaimStatus as Status;
use IdempotencyKit\Core\StoredHttpResponse;
use RuntimeException;
use Throwable;

/** On-disk Standard mode. Database-wide busy errors propagate, never fabricate same-key status. */
final class SqliteIdempotencyStore implements IdempotencyStore
{
    private readonly string $path;

    public function __construct(string $databasePath, private readonly int $busyTimeoutMs = 250)
    {
        $this->path = SqliteSupport::path($databasePath);
        SqliteSupport::duration($busyTimeoutMs,30000);
    }

    public function tryClaim(string $scopeKeyHash, string $requestFingerprint, int $leaseMs): IdempotencyClaimResult
    {
        SqliteSupport::hash($scopeKeyHash);
        SqliteSupport::hash($requestFingerprint);
        SqliteSupport::duration($leaseMs,SqliteSupport::DAY_MS);
        $pdo = SqliteSupport::connect($this->path,$this->busyTimeoutMs);
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $row = SqliteSupport::read($pdo,$scopeKeyHash);
            if ($row === null) {
                $owner = SqliteSupport::newOwner();
                SqliteSupport::insert($pdo,$scopeKeyHash,$requestFingerprint,$owner,$leaseMs);
                $result = new IdempotencyClaimResult(Status::Acquired,$owner);
            } elseif ($row['request_fingerprint'] !== $requestFingerprint) {
                $result = new IdempotencyClaimResult(Status::FingerprintMismatch);
            } else {
                $result = match ($row['state']) {
                    'processing' => new IdempotencyClaimResult(SqliteSupport::expire($pdo,$scopeKeyHash)
                        ? Status::Uncertain : Status::InProgress),
                    'uncertain' => new IdempotencyClaimResult(Status::Uncertain),
                    'completed' => new IdempotencyClaimResult(Status::Completed,response:SqliteSupport::readResponse($row)),
                    default => throw new RuntimeException('Unexpected record state.'),
                };
            }
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            SqliteSupport::rollback($pdo);
            throw $error;
        }
    }

    public function tryComplete(string $scopeKeyHash,string $requestFingerprint,string $ownerToken,
        StoredHttpResponse $response,int $retentionMs): bool
    {
        SqliteSupport::hash($scopeKeyHash);
        SqliteSupport::hash($requestFingerprint);
        SqliteSupport::owner($ownerToken);
        SqliteSupport::duration($retentionMs,SqliteSupport::YEAR_MS);
        $safe = SqliteSupport::validateResponse($response);
        return SqliteSupport::complete(SqliteSupport::connect($this->path,$this->busyTimeoutMs),
            $scopeKeyHash,$requestFingerprint,$ownerToken,$safe,$retentionMs,true);
    }

    public function tryExtendLease(string $scopeKeyHash,string $ownerToken,int $leaseMs): bool
    {
        SqliteSupport::hash($scopeKeyHash);
        SqliteSupport::owner($ownerToken);
        SqliteSupport::duration($leaseMs,SqliteSupport::DAY_MS);
        return SqliteSupport::query(SqliteSupport::connect($this->path,$this->busyTimeoutMs),
            'UPDATE idempotencykit_records SET lease_expires_at=' . SqliteSupport::NOW
            . "+? WHERE scope_key_hash=? AND state='processing' AND owner_token=? AND lease_expires_at > "
            . SqliteSupport::NOW,[$leaseMs,$scopeKeyHash,$ownerToken])->rowCount() === 1;
    }

    public function tryMarkUncertain(string $scopeKeyHash,string $requestFingerprint,string $ownerToken): bool
    {
        SqliteSupport::hash($scopeKeyHash);
        SqliteSupport::hash($requestFingerprint);
        SqliteSupport::owner($ownerToken);
        return SqliteSupport::query(SqliteSupport::connect($this->path,$this->busyTimeoutMs),
            "UPDATE idempotencykit_records SET state='uncertain', owner_token=NULL,lease_expires_at=NULL
            WHERE scope_key_hash=? AND request_fingerprint=? AND state='processing' AND owner_token=?",
            [$scopeKeyHash,$requestFingerprint,$ownerToken])->rowCount() === 1;
    }

    public function purgeExpiredCompleted(int $batchSize): int
    {
        SqliteSupport::duration($batchSize,1000);
        return SqliteSupport::query(SqliteSupport::connect($this->path,$this->busyTimeoutMs),
            "DELETE FROM idempotencykit_records WHERE scope_key_hash IN
            (SELECT scope_key_hash FROM idempotencykit_records WHERE state='completed' AND expires_at <= "
            . SqliteSupport::NOW . ' ORDER BY expires_at LIMIT ?)',[$batchSize])->rowCount();
    }
}
