<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

/** Binary-safe response body; HTTP adapters own capture/allowlist validation. */
final readonly class StoredHttpResponse
{
    /** @param array<string,string> $headers */
    public function __construct(
        public int $statusCode,
        public string $contentType,
        public string $body,
        public array $headers = [],
    ) {}
}
