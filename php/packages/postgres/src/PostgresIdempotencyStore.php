<?php
declare(strict_types=1);

namespace IdempotencyKit\Postgres;

use IdempotencyKit\Core\IdempotencyClaimResult;
use IdempotencyKit\Core\IdempotencyClaimStatus as Status;
use IdempotencyKit\Core\IdempotencyStore;
use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Standard mode: each store command is independently committed. */
final class PostgresIdempotencyStore implements IdempotencyStore
{
    public function __construct(private readonly PDO $pdo)
    {
        PostgresSupport::requireConnection($pdo);
    }

    private function requireIdle(): void
    {
        if ($this->pdo->inTransaction()
            || $this->pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
            throw new InvalidArgumentException('Standard store requires an idle PDO with native prepares and exception mode.');
        }
    }

    public function tryClaim(string $scopeKeyHash, string $requestFingerprint, int $leaseMs): IdempotencyClaimResult
    {
        $this->requireIdle();
        PostgresSupport::hash($scopeKeyHash);
        PostgresSupport::hash($requestFingerprint);
        PostgresSupport::duration($leaseMs, PostgresSupport::DAY_MS);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $owner = PostgresSupport::newUuid();
            if (PostgresSupport::insert($this->pdo, $scopeKeyHash, $requestFingerprint, $owner, $leaseMs)) {
                return new IdempotencyClaimResult(Status::Acquired, $owner);
            }
            $row = PostgresSupport::read($this->pdo, $scopeKeyHash);
            if ($row === null) continue;
            if ($row['request_fingerprint'] !== $requestFingerprint) {
                return new IdempotencyClaimResult(Status::FingerprintMismatch);
            }
            if ($row['state'] === 'processing' && (int) $row['lease_expired'] === 1) {
                $changed = PostgresSupport::query($this->pdo, <<<'SQL'
                    UPDATE idempotencykit_records SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
                    WHERE scope_key_hash = ? AND request_fingerprint = ? AND state = 'processing'
                        AND lease_expires_at <= clock_timestamp()
                    SQL, [$scopeKeyHash, $requestFingerprint])->rowCount();
                if ($changed === 1) return new IdempotencyClaimResult(Status::Uncertain);
                $row = PostgresSupport::read($this->pdo, $scopeKeyHash);
                if ($row === null) continue;
                if ($row['request_fingerprint'] !== $requestFingerprint) {
                    return new IdempotencyClaimResult(Status::FingerprintMismatch);
                }
            }
            return match ($row['state']) {
                'processing' => new IdempotencyClaimResult(Status::InProgress),
                'uncertain' => new IdempotencyClaimResult(Status::Uncertain),
                'completed' => new IdempotencyClaimResult(Status::Completed, response: PostgresSupport::readResponse($row)),
                default => throw new RuntimeException('Unexpected record state.'),
            };
        }
        throw new RuntimeException('Record changed during claim; retry later.');
    }

    public function tryComplete(string $scopeKeyHash, string $requestFingerprint, string $ownerToken,
        StoredHttpResponse $response, int $retentionMs): bool
    {
        $this->requireIdle();
        PostgresSupport::hash($scopeKeyHash);
        PostgresSupport::hash($requestFingerprint);
        PostgresSupport::uuid($ownerToken);
        PostgresSupport::duration($retentionMs, PostgresSupport::YEAR_MS);
        return PostgresSupport::complete($this->pdo, $scopeKeyHash, $requestFingerprint, $ownerToken,
            PostgresSupport::validateResponse($response), $retentionMs, true);
    }

    public function tryExtendLease(string $scopeKeyHash, string $ownerToken, int $leaseMs): bool
    {
        $this->requireIdle();
        PostgresSupport::hash($scopeKeyHash);
        PostgresSupport::uuid($ownerToken);
        PostgresSupport::duration($leaseMs, PostgresSupport::DAY_MS);
        return PostgresSupport::query($this->pdo, <<<'SQL'
            UPDATE idempotencykit_records SET lease_expires_at =
                clock_timestamp() + CAST(? AS double precision) * interval '1 millisecond'
            WHERE scope_key_hash = ? AND state = 'processing' AND owner_token = CAST(? AS uuid)
                AND lease_expires_at > clock_timestamp()
            SQL, [$leaseMs, $scopeKeyHash, $ownerToken])->rowCount() === 1;
    }

    public function tryMarkUncertain(string $scopeKeyHash, string $requestFingerprint, string $ownerToken): bool
    {
        $this->requireIdle();
        PostgresSupport::hash($scopeKeyHash);
        PostgresSupport::hash($requestFingerprint);
        PostgresSupport::uuid($ownerToken);
        return PostgresSupport::query($this->pdo, <<<'SQL'
            UPDATE idempotencykit_records SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
            WHERE scope_key_hash = ? AND request_fingerprint = ?
                AND state = 'processing' AND owner_token = CAST(? AS uuid)
            SQL, [$scopeKeyHash, $requestFingerprint, $ownerToken])->rowCount() === 1;
    }

    public function purgeExpiredCompleted(int $batchSize): int
    {
        $this->requireIdle();
        PostgresSupport::duration($batchSize, 1000);
        return PostgresSupport::query($this->pdo, <<<'SQL'
            WITH expired AS (
                SELECT scope_key_hash FROM idempotencykit_records
                WHERE state = 'completed' AND expires_at <= clock_timestamp()
                ORDER BY expires_at LIMIT ? FOR UPDATE SKIP LOCKED
            )
            DELETE FROM idempotencykit_records r USING expired e WHERE r.scope_key_hash = e.scope_key_hash
            SQL, [$batchSize])->rowCount();
    }
}
