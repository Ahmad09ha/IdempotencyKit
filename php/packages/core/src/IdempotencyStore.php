<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

/** Standard mode only: no atomicity for separate transactions or external effects. */
interface IdempotencyStore
{
    public function tryClaim(string $scopeKeyHash, string $requestFingerprint, int $leaseMs): IdempotencyClaimResult;

    public function tryComplete(string $scopeKeyHash, string $requestFingerprint, string $ownerToken,
        StoredHttpResponse $response, int $retentionMs): bool;

    public function tryExtendLease(string $scopeKeyHash, string $ownerToken, int $leaseMs): bool;

    /** Mark an owned processing request uncertain after a handler or capture failure. */
    public function tryMarkUncertain(string $scopeKeyHash, string $requestFingerprint, string $ownerToken): bool;

    public function purgeExpiredCompleted(int $batchSize): int;
}
