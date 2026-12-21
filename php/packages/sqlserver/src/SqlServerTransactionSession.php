<?php
declare(strict_types=1);

namespace IdempotencyKit\SqlServer;

use PDO;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Restricted synchronous session. Trusted application SQL only. No raw PDO or
 * statement escapes: an error poisons the session even if the callback catches it.
 */
final class SqlServerTransactionSession
{
    private bool $active = true;
    private function __clone() {}

    public function __serialize(): array
    {
        throw new RuntimeException('Transaction sessions cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new RuntimeException('Transaction sessions cannot be unserialized.');
    }
    private bool $failed = false;

    /** @internal */
    public function __construct(private ?PDO $pdo, private readonly string $transactionId) {}

    /** @param list<int|string|float|null> $parameters */
    public function execute(string $sql, array $parameters = []): int
    {
        return $this->statement($sql,$parameters,false);
    }

    /** @param list<int|string|float|null> $parameters */
    public function query(string $sql, array $parameters = []): array
    {
        return $this->statement($sql,$parameters,true);
    }

    private function statement(string $sql,array $parameters,bool $rows): array|int
    {
        $this->assertUsable();
        try {
            // Intentionally restrict to one ordinary DML or SELECT; no raw control,
            // comments before keyword, or multi-statement strings.
            if (!preg_match('/\A\s*(?:SELECT|INSERT|UPDATE|DELETE|WITH)\b/i',$sql)
                || str_contains($sql,';') || str_contains($sql,"\0")
                || !array_is_list($parameters)) {
                throw new InvalidArgumentException('Only a single parameterized DML/SELECT statement is supported.');
            }
            SqlServerSupport::assertTransaction($this->pdo,$this->transactionId);
            $statement = SqlServerSupport::query($this->pdo,$sql,$parameters);
            try {
                 $result = $rows ? $statement->fetchAll(PDO::FETCH_ASSOC) : $statement->rowCount();
            } finally {
                $statement->closeCursor();
            }
            SqlServerSupport::assertTransaction($this->pdo,$this->transactionId);
            return $result;
        } catch (Throwable $error) {
            // Includes server-side transaction abort and broken connections.
            // Never permit subsequent SQL to run outside a rolled-back transaction.
            $this->failed = true;
            throw $error;
        }
    }

    /** @internal */
    public function assertUsable(): void
    {
        if (!$this->active || $this->failed) throw new RuntimeException('SQL Server transaction session is closed or failed.');
    }

    /** @internal */
    public function invalidate(): void
    {
        $this->active = false;
        $this->pdo = null;
    }
}
