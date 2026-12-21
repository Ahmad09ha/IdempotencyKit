<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use Closure;
use Throwable;

/** Local bounded observation; no identity, payload, route or error details. */
final class IdempotencyTelemetry
{
    /** @var array<int,Closure> */
    private static array $observers = [];
    private static int $nextId = 0;

    /** @param callable(array{stage:string,outcome:string,durationMs:float}):void $listener */
    public static function subscribe(callable $listener): Closure
    {
        $id = self::$nextId++;
        self::$observers[$id] = Closure::fromCallable($listener);
        return static function () use ($id): void { unset(self::$observers[$id]); };
    }

    public static function observeClaim(callable $claim): IdempotencyClaimResult
    {
        $start = hrtime(true);
        $outcome = 'error';
        try {
            $result = $claim();
            if (!$result instanceof IdempotencyClaimResult) {
                throw new \UnexpectedValueException('Expected claim result.');
            }
            $outcome = $result->status === IdempotencyClaimStatus::Completed ? 'replayed' : $result->status->value;
            return $result;
        } finally {
            self::publish('standard.claim', $outcome, $start);
        }
    }

    public static function observeTransaction(callable $execute): TransactionalExecutionResult
    {
        $start = hrtime(true);
        $outcome = 'error';
        try {
            $result = $execute();
            if (!$result instanceof TransactionalExecutionResult) {
                throw new \UnexpectedValueException('Expected transactional result.');
            }
            $outcome = $result->status->value;
            return $result;
        } finally {
            self::publish('transactional.execute', $outcome, $start);
        }
    }

    /** Start time must come from hrtime(true). */
    public static function recordStandardExecution(int|float $startedAt, bool $persisted): void
    {
        self::publish('standard.execute', $persisted ? 'completed' : 'unconfirmed', $startedAt);
    }

    private static function publish(string $stage, string $outcome, int|float $startedAt): void
    {
        $event = ['stage' => $stage, 'outcome' => $outcome,
            'durationMs' => max(0.0, (hrtime(true) - $startedAt) / 1000000.0)];
        foreach (self::$observers as $observer) {
            try {
                $observer($event);
            } catch (Throwable) {
                // Telemetry must not change execution or replay outcomes.
            }
        }
    }
}
