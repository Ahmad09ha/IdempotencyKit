<?php
declare(strict_types=1);

namespace IdempotencyKit\SqlServer;

use Closure;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Core\TransactionalExecutionResult;
use IdempotencyKit\Core\TransactionalExecutionStatus as Status;
use IdempotencyKit\Core\TransactionalIdempotencyExecutor;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * @implements TransactionalIdempotencyExecutor<SqlServerTransactionSession>
 * The factory must return a fresh, exclusively owned non-persistent PDO.
 * The callback receives only a scoped synchronous SQL session.
 */
final class SqlServerTransactionalExecutor implements TransactionalIdempotencyExecutor
{
    private readonly Closure $connect;

    /** @param callable():PDO $connect */
    public function __construct(callable $connect, private readonly int $claimLockTimeoutMs = 2000)
    {
        SqlServerSupport::duration($claimLockTimeoutMs, 30000);
        $this->connect = Closure::fromCallable($connect);
    }

    public function execute(string $scopeKeyHash, string $requestFingerprint,
        callable $operation, int $retentionMs): TransactionalExecutionResult
    {
        SqlServerSupport::hash($scopeKeyHash);
        SqlServerSupport::hash($requestFingerprint);
        SqlServerSupport::duration($retentionMs, SqlServerSupport::YEAR_MS);
        $pdo = ($this->connect)();
        if (!$pdo instanceof PDO) throw new InvalidArgumentException('Factory must return PDO.');
        SqlServerSupport::requireConnection($pdo);
        $pdo->beginTransaction();
        try {
            if (!SqlServerSupport::acquireKeyLock($pdo,$scopeKeyHash,$this->claimLockTimeoutMs)) {
                $pdo->rollBack();
                return new TransactionalExecutionResult(Status::InProgress);
            }
            $row=SqlServerSupport::read($pdo,$scopeKeyHash);
            if ($row !== null) {
                $outcome = $row['request_fingerprint'] !== $requestFingerprint
                    ? new TransactionalExecutionResult(Status::FingerprintMismatch)
                    : match ($row['state']) {
                        'processing' => new TransactionalExecutionResult((int) $row['lease_expired'] === 1
                            ? Status::Uncertain : Status::InProgress),
                        'uncertain' => new TransactionalExecutionResult(Status::Uncertain),
                        'completed' => new TransactionalExecutionResult(Status::Replayed, SqlServerSupport::readResponse($row)),
                        default => throw new RuntimeException('Unexpected record state.'),
                    };
                $pdo->rollBack();
                return $outcome;
            }
            $owner=SqlServerSupport::newUuid();
            SqlServerSupport::insert($pdo,$scopeKeyHash,$requestFingerprint,$owner,SqlServerSupport::DAY_MS);
            $transactionId=(string)$pdo->query('SELECT CURRENT_TRANSACTION_ID()')->fetchColumn();
            $session=new SqlServerTransactionSession($pdo,$transactionId);
            try {
                $response=$operation($session);
                $session->assertUsable();
                SqlServerSupport::assertTransaction($pdo,$transactionId);
            } finally {
                $session->invalidate();
            }
            if (!$response instanceof StoredHttpResponse) throw new InvalidArgumentException('Expected stored response.');
            $safe = SqlServerSupport::validateResponse($response);
            if (!SqlServerSupport::complete($pdo, $scopeKeyHash, $requestFingerprint, $owner, $safe, $retentionMs, false)) {
                throw new RuntimeException('Transactional completion lost its claim.');
            }
            // Never retry the callback: a thrown COMMIT may have succeeded remotely.
            if (!$pdo->commit()) throw new RuntimeException('Commit not confirmed.');
            return new TransactionalExecutionResult(Status::Executed, $safe);
        } catch (Throwable $error) {
            try {
                if ($pdo->inTransaction()) $pdo->rollBack();
            } catch (Throwable) {
                // Preserve the original failure; non-persistent connection is discarded.
            }
            throw $error;
        } finally {
            // Do not return the connection to a pool, or reuse it after an error.
            unset($pdo);
        }
    }
}
