<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel\Eloquent;

use IdempotencyKit\Sqlite\SqliteTransactionSession;
use IdempotencyKit\SqlServer\SqlServerTransactionSession;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\{MySqlGrammar, PostgresGrammar, SQLiteGrammar, SqlServerGrammar};
use Illuminate\Database\Query\Processors\Processor;
use LogicException;
use PDO;
use Throwable;

/** @internal A DML bridge. Only the underlying provider owns the transaction. */
final class SessionConnection extends Connection
{
    private bool $failed = false;

    public function __construct(private PDO|SqliteTransactionSession|SqlServerTransactionSession|null $session)
    {
        $driver = match (true) {
            $session instanceof PDO && $session->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                && $session->inTransaction() => 'pgsql',
            $session instanceof PDO && $session->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                && $session->inTransaction() => 'mysql',
            $session instanceof SqliteTransactionSession => 'sqlite',
            $session instanceof SqlServerTransactionSession => 'sqlsrv',
            default => throw new LogicException('Expected an active provider transaction.'),
        };
        parent::__construct(static fn() => throw new LogicException('Raw PDO unavailable.'), '', '', [
            'driver' => $driver, 'name' => 'idempotencykit-transaction',
        ]);
        $this->setQueryGrammar(match ($driver) {
            'mysql' => new MySqlGrammar($this),
            'pgsql' => new PostgresGrammar($this),
            'sqlite' => new SQLiteGrammar($this),
            'sqlsrv' => new SqlServerGrammar($this),
        });
        $this->setPostProcessor(new class extends Processor {
            public function processInsertGetId(Builder $query, $sql, $values, $sequence = null)
            {
                $connection = $query->getConnection();
                if ($connection->getDriverName() === 'mysql') {
                    return $connection->insertWithGeneratedKey($sql, $values);
                }
                $key = $query->getGrammar()->wrap($sequence ?: 'id');
                // PostgreSQL already emits RETURNING. Collect keys in the same statement.
                if ($connection->getDriverName() === 'sqlite') {
                    $sql .= ' returning '.$key;
                } elseif ($connection->getDriverName() === 'sqlsrv') {
                    $pos = stripos($sql, ' values ');
                    if ($pos === false) throw new LogicException('Expected an insert with values.');
                    $sql = substr_replace($sql, ' output inserted.'.$key, $pos, 0);
                }
                $rows = $connection->select($sql, $values, false);
                if (count($rows) !== 1) throw new LogicException('Missing generated key.');
                return array_values((array)$rows[0])[0] ?? throw new LogicException('Null key.');
            }
        });
    }

    public function assertActive(): void
    {
        if ($this->failed || !$this->session) throw new LogicException('Closed or failed transaction.');
        if ($this->session instanceof PDO) {
            if (!$this->session->inTransaction()) throw new LogicException('Lost PDO transaction.');
        } else {
            $this->session->assertUsable();
        }
    }

    public function close(): void { $this->session = null; }

    /** @internal Read the generated key before any other statement on this connection. */
    public function insertWithGeneratedKey(string $sql, array $values): string
    {
        $this->assertActive();
        try {
            if ($this->getDriverName() !== 'mysql' || !$this->session instanceof PDO
                || !preg_match('/\A\s*INSERT\b/i', $sql) || $this->runDml($sql, $values, false) !== 1) {
                throw new LogicException('Expected a single MySQL insert.');
            }
            $id = $this->session->lastInsertId();
            if (!$id || !ctype_digit($id)) throw new LogicException('Missing generated key.');
            return $id;
        } catch (Throwable $e) {
            $this->failed = true;
            throw $e;
        }
    }

    private function runDml(string $sql, array $bindings, bool $read): int|array
    {
        $this->assertActive();
        try {
            if (!preg_match('/\A\s*(SELECT|INSERT|UPDATE|DELETE)\b/i', $sql)
                || str_contains($sql, ';') || str_contains($sql, "\0") || !array_is_list($bindings)) {
                throw new LogicException('Expected one bound DML statement.');
            }
            $args = $this->prepareBindings($bindings);
            if ($this->session instanceof PDO) {
                $statement = $this->session->prepare($sql);
                $statement->execute($args);
                return $read ? $statement->fetchAll(PDO::FETCH_OBJ) : $statement->rowCount();
            }
            if (!$read) return $this->session->execute($sql, $args);
            return array_map(static fn(array $row) => (object)$row, $this->session->query($sql, $args));
        } catch (Throwable $e) {
            $this->failed = true;
            throw $e;
        }
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        if ($fetchUsing) throw new LogicException('Custom fetch modes are unsupported.');
        return $this->runDml($query, $bindings, true);
    }

    public function statement($query, $bindings = [])
    {
        $this->runDml($query, $bindings, false);
        return true;
    }

    public function affectingStatement($query, $bindings = [])
    {
        return $this->runDml($query, $bindings, false);
    }
}
