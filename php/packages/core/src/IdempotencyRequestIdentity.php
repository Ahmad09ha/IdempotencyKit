<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

/** An authenticated logical-operation scope paired with its request fingerprint. */
final readonly class IdempotencyRequestIdentity
{
    public function __construct(
        public string $namespace,
        public string $operationId,
        public string $principalId,
        public string $clientKey,
        public string $requestFingerprint,
        public ?string $tenantId = null,
    ) {}
}
