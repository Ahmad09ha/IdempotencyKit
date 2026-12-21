<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use InvalidArgumentException;

final class RequestFingerprinter
{
    /** @param array{method:string,operationId:string,path:string,query?:list<array{name:string,value:string}>,bodyJson?:?string} $input */
    public static function compute(array $input): string
    {
        $method = $input['method'] ?? null;
        if (!is_string($method) || preg_match('/\A[A-Za-z]+\z/', $method) !== 1) {
            throw new InvalidArgumentException('HTTP method must contain ASCII letters.');
        }
        RequestIdentityHasher::requireNonBlank($input['operationId'] ?? null, 'operationId');
        $path = $input['path'] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || str_contains($path, '?') || str_contains($path, '#')) {
            throw new InvalidArgumentException('Invalid canonical path.');
        }
        $query = $input['query'] ?? [];
        if (!is_array($query) || !array_is_list($query)) {
            throw new InvalidArgumentException('Query must be a list.');
        }
        $ordered = [];
        foreach ($query as $pair) {
            if (!is_array($pair) || !is_string($pair['name'] ?? null) || !is_string($pair['value'] ?? null)) {
                throw new InvalidArgumentException('Query names and values must be strings.');
            }
            $ordered[] = [CanonicalJson::utf16($pair['name']), CanonicalJson::utf16($pair['value']),
                '[' . CanonicalJson::quote($pair['name']) . ',' . CanonicalJson::quote($pair['value']) . ']'];
        }
        usort($ordered, static fn(array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));
        $body = $input['bodyJson'] ?? null;
        if ($body !== null && !is_string($body)) {
            throw new InvalidArgumentException('Body must be original JSON text or null.');
        }
        return CanonicalJson::hashV1('[' . implode(',', [
            CanonicalJson::quote('idempotencykit.request.v1'),
            CanonicalJson::quote(strtoupper($method)),
            CanonicalJson::quote($input['operationId']),
            CanonicalJson::quote($path),
            '[' . implode(',', array_column($ordered, 2)) . ']',
            $body === null ? '["absent"]' : '["json",' . CanonicalJson::canonicalize($body) . ']',
        ]) . ']');
    }
}
