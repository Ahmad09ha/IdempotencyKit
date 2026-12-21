<?php
declare(strict_types=1);

namespace IdempotencyKit\Sqlite;

use IdempotencyKit\Core\TransactionalIdempotencyExecutor;
use IdempotencyKit\Core\TransactionalExecutionResult;
use IdempotencyKit\Core\TransactionalExecutionStatus as Status;
use IdempotencyKit\Core\StoredHttpResponse;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** @implements TransactionalIdempotencyExecutor<SqliteTransactionSession> */
final class SqliteTransactionalExecutor implements TransactionalIdempotencyExecutor
{
    private readonly string $path;
    public function __construct(string $databasePath,private readonly int $busyTimeoutMs = 250)
    {
        $this->path = SqliteSupport::path($databasePath);
        SqliteSupport::duration($busyTimeoutMs,30000);
    }

    public function execute(string $scopeKeyHash,string $requestFingerprint,callable $operation,int $retentionMs): TransactionalExecutionResult
    {
        SqliteSupport::hash($scopeKeyHash);
        SqliteSupport::hash($requestFingerprint);
        SqliteSupport::duration($retentionMs,SqliteSupport::YEAR_MS);
        $pdo = SqliteSupport::connect($this->path,$this->busyTimeoutMs);
        // A busy writer could own another key. Surface as storage failure.
        $pdo->exec('BEGIN IMMEDIATE');
        $session = null;
        try {
            $row = SqliteSupport::read($pdo,$scopeKeyHash);
            if ($row !== null) {
                $result = $row['request_fingerprint'] !== $requestFingerprint
                    ? new TransactionalExecutionResult(Status::FingerprintMismatch)
                    : match ($row['state']) {
                        'completed' => new TransactionalExecutionResult(Status::Replayed,SqliteSupport::readResponse($row)),
                        'uncertain' => new TransactionalExecutionResult(Status::Uncertain),
                        'processing' => new TransactionalExecutionResult(SqliteSupport::expire($pdo,$scopeKeyHash)
                            ? Status::Uncertain : Status::InProgress),
                        default => throw new RuntimeException('Unexpected record state.'),
                    };
                $pdo->exec('COMMIT');
                return $result;
            }
            $owner = SqliteSupport::newOwner();
            SqliteSupport::insert($pdo,$scopeKeyHash,$requestFingerprint,$owner,SqliteSupport::DAY_MS);
            $session = new SqliteTransactionSession($pdo);
            $response = $operation($session);
            $session->assertUsable();
            $session->invalidate();
            if (!$response instanceof StoredHttpResponse) throw new InvalidArgumentException('Expected stored response.');
            $safe = SqliteSupport::validateResponse($response);
            if (!SqliteSupport::complete($pdo,$scopeKeyHash,$requestFingerprint,$owner,$safe,$retentionMs,false)) {
                throw new RuntimeException('SQLite transaction lost its idempotency claim.');
            }
            $pdo->exec('COMMIT');
            return new TransactionalExecutionResult(Status::Executed,$safe);
        } catch (Throwable $error) {
            SqliteSupport::rollback($pdo);
            // Never automatically repeat an ambiguous COMMIT.
            throw $error;
        } finally {
            $session?->invalidate();
        }
    }
}
