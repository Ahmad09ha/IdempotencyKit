<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel\Eloquent;

use LogicException;

final class EloquentSession
{
    private array $pending = [];

    /** @internal */
    public function __construct(private readonly SessionConnection $connection) {}

    /** @template T of TransactionalModel
     * @param class-string<T> $class
     * @return T
     */
    public function model(string $class, array $attributes = []): TransactionalModel
    {
        $this->connection->assertActive();
        if (!is_subclass_of($class, TransactionalModel::class)) throw new LogicException('Expected TransactionalModel.');
        $model = new $class();
        $model->bindTransaction($this->connection);
        return $model->fill($attributes);
    }

    public function track(TransactionalModel $model): void
    {
        if ($model->getConnection() !== $this->connection) throw new LogicException('Foreign transaction.');
        $this->pending[spl_object_id($model)] = $model;
    }

    public function flush(): void
    {
        $this->connection->assertActive();
        foreach ($this->pending as $model) {
            if ($model->getConnection() !== $this->connection || ((!$model->exists || $model->isDirty()) && !$model->save())) {
                throw new LogicException('Model save rejected.');
            }
        }
        $this->connection->assertActive();
    }
}
