<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use InvalidArgumentException;

final readonly class IdempotencyClaimResult
{
    public function __construct(
        public IdempotencyClaimStatus $status,
        public ?string $ownerToken = null,
        public ?StoredHttpResponse $response = null,
    ) {
        if (($status === IdempotencyClaimStatus::Acquired) !== ($ownerToken !== null && $ownerToken !== '')
            || ($status !== IdempotencyClaimStatus::Acquired && $ownerToken !== null)
            || ($status === IdempotencyClaimStatus::Completed) !== ($response !== null)) {
            throw new InvalidArgumentException('Claim result payload does not match status.');
        }
    }
}
