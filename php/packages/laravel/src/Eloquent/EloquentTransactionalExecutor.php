<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel\Eloquent;

use IdempotencyKit\Core\{TransactionalExecutionResult, TransactionalIdempotencyExecutor};

/** @implements TransactionalIdempotencyExecutor<EloquentSession> */
final readonly class EloquentTransactionalExecutor implements TransactionalIdempotencyExecutor
{
    public function __construct(private TransactionalIdempotencyExecutor $provider) {}

    public function execute(string $scopeKeyHash, string $requestFingerprint,
        callable $operation, int $retentionMs): TransactionalExecutionResult
    {
        return $this->provider->execute($scopeKeyHash, $requestFingerprint, static function ($transaction) use ($operation) {
            $connection = new SessionConnection($transaction);
            try {
                $session = new EloquentSession($connection);
                $response = $operation($session);
                $session->flush();
                return $response;
            } finally {
                $connection->close();
            }
        }, $retentionMs);
    }
}
