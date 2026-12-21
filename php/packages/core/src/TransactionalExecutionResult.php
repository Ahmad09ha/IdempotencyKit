<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use InvalidArgumentException;

final readonly class TransactionalExecutionResult
{
    public function __construct(
        public TransactionalExecutionStatus $status,
        public ?StoredHttpResponse $response = null,
    ) {
        if ($status->hasResponse() !== ($response !== null)) {
            throw new InvalidArgumentException('Transactional result payload does not match status.');
        }
    }
}
