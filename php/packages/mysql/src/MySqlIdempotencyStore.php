<?php
declare(strict_types=1);

namespace IdempotencyKit\MySql;

use IdempotencyKit\Core\IdempotencyClaimResult;
use IdempotencyKit\Core\IdempotencyClaimStatus as Status;
use IdempotencyKit\Core\IdempotencyStore;
use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Standard mode: each store command is independently committed. */
final class MySqlIdempotencyStore implements IdempotencyStore
{
    public function __construct(private readonly PDO $pdo)
    {
        MySqlSupport::requireConnection($pdo);
    }

    private function requireIdle(): void
    {
        if (!$this->pdo->getAttribute(PDO::ATTR_AUTOCOMMIT) || $this->pdo->inTransaction()
            || $this->pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
            throw new InvalidArgumentException('Standard store requires an idle PDO with native prepares and exception mode.');
        }
    }

    public function tryClaim(string $scopeKeyHash, string $requestFingerprint, int $leaseMs): IdempotencyClaimResult
    {
        $this->requireIdle();
        MySqlSupport::hash($scopeKeyHash);
        MySqlSupport::hash($requestFingerprint);
        MySqlSupport::duration($leaseMs, MySqlSupport::DAY_MS);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $owner = MySqlSupport::newUuid();
            if (MySqlSupport::insert($this->pdo, $scopeKeyHash, $requestFingerprint, $owner, $leaseMs)) {
                return new IdempotencyClaimResult(Status::Acquired, $owner);
            }
            $row = MySqlSupport::read($this->pdo, $scopeKeyHash);
            if ($row === null) continue;
            if ($row['request_fingerprint'] !== $requestFingerprint) {
                return new IdempotencyClaimResult(Status::FingerprintMismatch);
            }
            if ($row['state'] === 'processing' && (int) $row['lease_expired'] === 1) {
                $changed = MySqlSupport::query($this->pdo, <<<'SQL'
                    UPDATE idempotencykit_records SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
                    WHERE scope_key_hash = ? AND request_fingerprint = ? AND state = 'processing'
                        AND lease_expires_at <= UTC_TIMESTAMP(6)
                    SQL, [$scopeKeyHash, $requestFingerprint])->rowCount();
                if ($changed === 1) return new IdempotencyClaimResult(Status::Uncertain);
                $row = MySqlSupport::read($this->pdo, $scopeKeyHash);
                if ($row === null) continue;
                if ($row['request_fingerprint'] !== $requestFingerprint) {
                    return new IdempotencyClaimResult(Status::FingerprintMismatch);
                }
            }
            return match ($row['state']) {
                'processing' => new IdempotencyClaimResult(Status::InProgress),
                'uncertain' => new IdempotencyClaimResult(Status::Uncertain),
                'completed' => new IdempotencyClaimResult(Status::Completed, response: MySqlSupport::readResponse($row)),
                default => throw new RuntimeException('Unexpected record state.'),
            };
        }
        throw new RuntimeException('Record changed during claim; retry later.');
    }

    public function tryComplete(string $scopeKeyHash, string $requestFingerprint, string $ownerToken,
        StoredHttpResponse $response, int $retentionMs): bool
    {
        $this->requireIdle();
        MySqlSupport::hash($scopeKeyHash);
        MySqlSupport::hash($requestFingerprint);
        MySqlSupport::uuid($ownerToken);
        MySqlSupport::duration($retentionMs, MySqlSupport::YEAR_MS);
        return MySqlSupport::complete($this->pdo, $scopeKeyHash, $requestFingerprint, $ownerToken,
            MySqlSupport::validateResponse($response), $retentionMs, true);
    }

    public function tryExtendLease(string $scopeKeyHash, string $ownerToken, int $leaseMs): bool
    {
        $this->requireIdle();
        MySqlSupport::hash($scopeKeyHash);
        MySqlSupport::uuid($ownerToken);
        MySqlSupport::duration($leaseMs, MySqlSupport::DAY_MS);
        return MySqlSupport::query($this->pdo, <<<'SQL'
            UPDATE idempotencykit_records SET lease_expires_at =
                TIMESTAMPADD(MICROSECOND, ? * 1000, UTC_TIMESTAMP(6))
            WHERE scope_key_hash = ? AND state = 'processing' AND owner_token = ?
                AND lease_expires_at > UTC_TIMESTAMP(6)
            SQL, [$leaseMs, $scopeKeyHash, $ownerToken])->rowCount() === 1;
    }

    public function tryMarkUncertain(string $scopeKeyHash, string $requestFingerprint, string $ownerToken): bool
    {
        $this->requireIdle();
        MySqlSupport::hash($scopeKeyHash);
        MySqlSupport::hash($requestFingerprint);
        MySqlSupport::uuid($ownerToken);
        return MySqlSupport::query($this->pdo, <<<'SQL'
            UPDATE idempotencykit_records SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
            WHERE scope_key_hash = ? AND request_fingerprint = ?
                AND state = 'processing' AND owner_token = ?
            SQL, [$scopeKeyHash, $requestFingerprint, $ownerToken])->rowCount() === 1;
    }

    public function purgeExpiredCompleted(int $batchSize): int
    {
        $this->requireIdle();
        MySqlSupport::duration($batchSize, 1000);
        return MySqlSupport::query($this->pdo, <<<'SQL'
            DELETE FROM idempotencykit_records
            WHERE state = 'completed' AND expires_at <= UTC_TIMESTAMP(6)
            ORDER BY expires_at, scope_key_hash LIMIT ?
            SQL, [$batchSize])->rowCount();
    }
}
