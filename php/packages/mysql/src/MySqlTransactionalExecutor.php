<?php
declare(strict_types=1);

namespace IdempotencyKit\MySql;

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
final class MySqlTransactionalExecutor implements TransactionalIdempotencyExecutor
{
    private readonly Closure $connect;

    /** @param callable():PDO $connect */
    public function __construct(callable $connect, private readonly int $claimLockTimeoutMs = 2000)
    {
        MySqlSupport::duration($claimLockTimeoutMs, 30000);
        $this->connect = Closure::fromCallable($connect);
    }

    public function execute(string $scopeKeyHash, string $requestFingerprint,
        callable $operation, int $retentionMs): TransactionalExecutionResult
    {
        MySqlSupport::hash($scopeKeyHash);
        MySqlSupport::hash($requestFingerprint);
        MySqlSupport::duration($retentionMs, MySqlSupport::YEAR_MS);
        $pdo = ($this->connect)();
        if (!$pdo instanceof PDO) throw new InvalidArgumentException('Factory must return PDO.');
        MySqlSupport::requireConnection($pdo);
        $timeout = (int)ceil($this->claimLockTimeoutMs / 1000);
        $pdo->exec("SET SESSION innodb_lock_wait_timeout = $timeout");
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $owner = MySqlSupport::newUuid();
            try {
                $inserted = MySqlSupport::insert($pdo, $scopeKeyHash, $requestFingerprint, $owner, MySqlSupport::DAY_MS);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) !== 1205) throw $error;
                $pdo->rollBack();
                return new TransactionalExecutionResult(Status::InProgress);
            }
            if (!$inserted) {
                $row = MySqlSupport::read($pdo, $scopeKeyHash);
                if ($row === null) throw new RuntimeException('Conflicting record disappeared; retry later.');
                $outcome = $row['request_fingerprint'] !== $requestFingerprint
                    ? new TransactionalExecutionResult(Status::FingerprintMismatch)
                    : match ($row['state']) {
                        'processing' => new TransactionalExecutionResult((int) $row['lease_expired'] === 1
                            ? Status::Uncertain : Status::InProgress),
                        'uncertain' => new TransactionalExecutionResult(Status::Uncertain),
                        'completed' => new TransactionalExecutionResult(Status::Replayed, MySqlSupport::readResponse($row)),
                        default => throw new RuntimeException('Unexpected record state.'),
                    };
                $pdo->rollBack();
                return $outcome;
            }
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $pdo->exec('SAVEPOINT ik_callback');
            $response = $operation($pdo);
            if (!$pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
                || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
                throw new RuntimeException('Callback must not replace or control its transaction or connection settings.');
            }
            $pdo->exec('RELEASE SAVEPOINT ik_callback');
            if (!$response instanceof StoredHttpResponse) throw new InvalidArgumentException('Expected stored response.');
            $safe = MySqlSupport::validateResponse($response);
            if (!MySqlSupport::complete($pdo, $scopeKeyHash, $requestFingerprint, $owner, $safe, $retentionMs, false)) {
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
