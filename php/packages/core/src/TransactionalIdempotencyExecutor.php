<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

/**
 * @template TSession of object
 * The provider owns BEGIN/COMMIT/ROLLBACK. The callback must use the actual
 * supplied session and no other connection for protected SQL. Validate the
 * response before commit. Never retry the callback after ambiguous COMMIT.
 */
interface TransactionalIdempotencyExecutor
{
    /** @param callable(TSession):StoredHttpResponse $operation */
    public function execute(string $scopeKeyHash, string $requestFingerprint,
        callable $operation, int $retentionMs): TransactionalExecutionResult;
}
