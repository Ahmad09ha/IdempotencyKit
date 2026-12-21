<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

enum IdempotencyClaimStatus: string
{
    case Acquired = 'acquired';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case FingerprintMismatch = 'fingerprint_mismatch';
    case Uncertain = 'uncertain';
}
