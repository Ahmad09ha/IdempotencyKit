<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

enum TransactionalExecutionStatus: string
{
    case Executed = 'executed';
    case Replayed = 'replayed';
    case InProgress = 'in_progress';
    case FingerprintMismatch = 'fingerprint_mismatch';
    case Uncertain = 'uncertain';

    public function hasResponse(): bool
    {
        return $this === self::Executed || $this === self::Replayed;
    }
}
