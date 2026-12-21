<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

enum IdempotencyRecordState: string
{
    case Processing = 'processing';
    case Completed = 'completed';
    case Uncertain = 'uncertain';

    public function isCompleted(): bool
    {
        return $this === self::Completed;
    }
}
