<?php
declare(strict_types=1);

namespace IdempotencyKit\SqlServer;

use IdempotencyKit\Core\IdempotencyClaimResult;
use IdempotencyKit\Core\IdempotencyClaimStatus as Status;
use IdempotencyKit\Core\IdempotencyStore;
use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Standard mode: each store command is independently committed. */
final class SqlServerIdempotencyStore implements IdempotencyStore
{
    public function __construct(private readonly PDO $pdo, private readonly int $claimLockTimeoutMs=2000)
    {
        SqlServerSupport::duration($claimLockTimeoutMs,30000);
        SqlServerSupport::requireConnection($pdo);
    }

    private function requireIdle(): void
    {
        SqlServerSupport::requireConnection($this->pdo);
    }

    public function tryClaim(string $scopeKeyHash, string $requestFingerprint, int $leaseMs): IdempotencyClaimResult
    {
        $this->requireIdle();
        SqlServerSupport::hash($scopeKeyHash);
        SqlServerSupport::hash($requestFingerprint);
        SqlServerSupport::duration($leaseMs, SqlServerSupport::DAY_MS);
        $this->pdo->beginTransaction();
        try {
            if (!SqlServerSupport::acquireKeyLock($this->pdo,$scopeKeyHash,$this->claimLockTimeoutMs)) {
                $this->pdo->rollBack();
                return new IdempotencyClaimResult(Status::InProgress);
            }
            $row = SqlServerSupport::read($this->pdo,$scopeKeyHash);
            if ($row === null) {
                $owner=SqlServerSupport::newUuid();
                SqlServerSupport::insert($this->pdo,$scopeKeyHash,$requestFingerprint,$owner,$leaseMs);
                $result=new IdempotencyClaimResult(Status::Acquired,$owner);
            } elseif ($row['request_fingerprint'] !== $requestFingerprint) {
                $result=new IdempotencyClaimResult(Status::FingerprintMismatch);
            } elseif ($row['state']==='processing' && (int)$row['lease_expired']===1) {
                $changed=SqlServerSupport::query($this->pdo, <<<'SQL'
                    UPDATE dbo.idempotencykit_records SET state='uncertain', owner_token=NULL, lease_expires_at=NULL
                    WHERE scope_key_hash=? AND request_fingerprint=? AND state='processing' AND lease_expires_at<=SYSUTCDATETIME()
                    SQL,[$scopeKeyHash,$requestFingerprint])->rowCount();
                if ($changed!==1) throw new RuntimeException('Expired record changed concurrently; retry later.');
                $result=new IdempotencyClaimResult(Status::Uncertain);
            } else {
                $result=match($row['state']){
                    'processing'=>new IdempotencyClaimResult(Status::InProgress),
                    'uncertain'=>new IdempotencyClaimResult(Status::Uncertain),
                    'completed'=>new IdempotencyClaimResult(Status::Completed,response:SqlServerSupport::readResponse($row)),
                    default=>throw new RuntimeException('Unexpected record state.'),
                };
            }
            if (!$this->pdo->commit()) throw new RuntimeException('Commit not confirmed.');
            return $result;
        } catch (\Throwable $e) {
            SqlServerSupport::rollback($this->pdo);
            throw $e;
        }
    }

    public function tryComplete(string $scopeKeyHash, string $requestFingerprint, string $ownerToken,
        StoredHttpResponse $response, int $retentionMs): bool
    {
        $this->requireIdle();
        SqlServerSupport::hash($scopeKeyHash);
        SqlServerSupport::hash($requestFingerprint);
        SqlServerSupport::uuid($ownerToken);
        SqlServerSupport::duration($retentionMs, SqlServerSupport::YEAR_MS);
        return SqlServerSupport::complete($this->pdo, $scopeKeyHash, $requestFingerprint, $ownerToken,
            SqlServerSupport::validateResponse($response), $retentionMs, true);
    }

    public function tryExtendLease(string $scopeKeyHash, string $ownerToken, int $leaseMs): bool
    {
        $this->requireIdle();
        SqlServerSupport::hash($scopeKeyHash);
        SqlServerSupport::uuid($ownerToken);
        SqlServerSupport::duration($leaseMs, SqlServerSupport::DAY_MS);
        return SqlServerSupport::query($this->pdo, <<<'SQL'
            UPDATE dbo.idempotencykit_records SET lease_expires_at =
                DATEADD(millisecond, ?, DATEADD(second, ?, SYSUTCDATETIME()))
            WHERE scope_key_hash = ? AND state = 'processing' AND owner_token = CONVERT(uniqueidentifier,?)
                AND lease_expires_at > SYSUTCDATETIME()
            SQL, [$leaseMs % 1000, intdiv($leaseMs,1000), $scopeKeyHash, $ownerToken])->rowCount() === 1;
    }

    public function tryMarkUncertain(string $scopeKeyHash, string $requestFingerprint, string $ownerToken): bool
    {
        $this->requireIdle();
        SqlServerSupport::hash($scopeKeyHash);
        SqlServerSupport::hash($requestFingerprint);
        SqlServerSupport::uuid($ownerToken);
        return SqlServerSupport::query($this->pdo, <<<'SQL'
            UPDATE dbo.idempotencykit_records SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
            WHERE scope_key_hash = ? AND request_fingerprint = ?
                AND state = 'processing' AND owner_token = CONVERT(uniqueidentifier,?)
            SQL, [$scopeKeyHash, $requestFingerprint, $ownerToken])->rowCount() === 1;
    }

    public function purgeExpiredCompleted(int $batchSize): int
    {
        $this->requireIdle();
        SqlServerSupport::duration($batchSize, 1000);
        return SqlServerSupport::query($this->pdo, <<<'SQL'
            DELETE TOP (?) FROM dbo.idempotencykit_records WHERE state='completed' AND expires_at<=SYSUTCDATETIME()
            SQL, [$batchSize])->rowCount();
    }
}
