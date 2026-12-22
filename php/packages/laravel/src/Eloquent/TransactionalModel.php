<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel\Eloquent;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Dedicated models never fall back to the application's default connection. */
abstract class TransactionalModel extends Model
{
    private ?SessionConnection $bound = null;

    final public function bindTransaction(SessionConnection $connection): void
    {
        if ($this->bound || $this->getConnectionName() !== null || $this->exists) {
            throw new LogicException('Expected a fresh model without a configured connection.');
        }
        $connection->assertActive();
        $this->bound = $connection;
    }

    final public function getConnection(): SessionConnection
    {
        $connection = $this->bound ?? throw new LogicException('Unbound transactional model.');
        $connection->assertActive();
        if (!in_array($this->getConnectionName(), [null, $connection->getName()], true)) {
            throw new LogicException('Cannot switch transaction connection.');
        }
        return $connection;
    }

    final public function newInstance($attributes = [], $exists = false)
    {
        $model = parent::newInstance([], $exists);
        $model->bound = $this->getConnection();
        return $model->fill((array)$attributes);
    }
}
