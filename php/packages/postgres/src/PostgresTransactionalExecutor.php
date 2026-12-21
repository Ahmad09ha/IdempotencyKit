<?php
declare(strict_types=1);

namespace IdempotencyKit\Postgres;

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
 * @implements TransactionalIdempotencyExecutor<PDO>
 * The factory must return a fresh, exclusively owned non-persistent PDO.
 * The callback must use exactly that PDO and must not control transactions.
 */
final class PostgresTransactionalExecutor implements TransactionalIdempotencyExecutor
{
    private readonly Closure $connect;

    /** @param callable():PDO $connect */
    public function __construct(callable $connect, private readonly int $claimLockTimeoutMs = 2000)
    {
        PostgresSupport::duration($claimLockTimeoutMs, 30000);
        $this->connect = Closure::fromCallable($connect);
    }

    public function execute(string $scopeKeyHash, string $requestFingerprint,
        callable $operation, int $retentionMs): TransactionalExecutionResult
    {
        PostgresSupport::hash($scopeKeyHash);
        PostgresSupport::hash($requestFingerprint);
        PostgresSupport::duration($retentionMs, PostgresSupport::YEAR_MS);
        $pdo = ($this->connect)();
        if (!$pdo instanceof PDO) throw new InvalidArgumentException('Factory must return PDO.');
        PostgresSupport::requireConnection($pdo);
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            PostgresSupport::query($pdo, "SELECT set_config('lock_timeout', ?, true)",
                [$this->claimLockTimeoutMs . 'ms']);
            $owner = PostgresSupport::newUuid();
            try {
                $inserted = PostgresSupport::insert($pdo, $scopeKeyHash, $requestFingerprint, $owner, PostgresSupport::DAY_MS);
            } catch (PDOException $error) {
                if (($error->errorInfo[0] ?? $error->getCode()) !== '55P03') throw $error;
                $pdo->rollBack();
                return new TransactionalExecutionResult(Status::InProgress);
            }
            if (!$inserted) {
                $row = PostgresSupport::read($pdo, $scopeKeyHash);
                if ($row === null) throw new RuntimeException('Conflicting record disappeared; retry later.');
                $outcome = $row['request_fingerprint'] !== $requestFingerprint
                    ? new TransactionalExecutionResult(Status::FingerprintMismatch)
                    : match ($row['state']) {
                        'processing' => new TransactionalExecutionResult((int) $row['lease_expired'] === 1
                            ? Status::Uncertain : Status::InProgress),
                        'uncertain' => new TransactionalExecutionResult(Status::Uncertain),
                        'completed' => new TransactionalExecutionResult(Status::Replayed, PostgresSupport::readResponse($row)),
                        default => throw new RuntimeException('Unexpected record state.'),
                    };
                $pdo->rollBack();
                return $outcome;
            }
            $pdo->exec("SET LOCAL lock_timeout = '0'");
            // Capture transaction identity to detect accidental transaction replacement.
            $transactionId = $pdo->query('SELECT pg_current_xact_id()::text')->fetchColumn();
            $response = $operation($pdo);
            if (!$pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
                || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)
                || $pdo->query('SELECT pg_current_xact_id()::text')->fetchColumn() !== $transactionId) {
                throw new RuntimeException('Callback must not replace or control its transaction or connection settings.');
            }
            if (!$response instanceof StoredHttpResponse) throw new InvalidArgumentException('Expected stored response.');
            $safe = PostgresSupport::validateResponse($response);
            if (!PostgresSupport::complete($pdo, $scopeKeyHash, $requestFingerprint, $owner, $safe, $retentionMs, false)) {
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
