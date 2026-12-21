<?php
declare(strict_types=1);

namespace IdempotencyKit\Core;

use InvalidArgumentException;

final class RequestIdentityHasher
{
    /** @param array{namespace:string,operationId:string,principalId:string,clientKey:string,tenantId?:?string} $scope */
    public static function computeScopeKey(array $scope): string
    {
        foreach (['namespace', 'operationId', 'principalId'] as $field) {
            self::requireNonBlank($scope[$field] ?? null, $field);
        }
        $key = $scope['clientKey'] ?? null;
        if (!is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{1,255}\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid client key.');
        }
        $tenant = $scope['tenantId'] ?? null;
        if ($tenant !== null && !is_string($tenant)) {
            throw new InvalidArgumentException('Tenant ID must be string or null.');
        }
        return CanonicalJson::hashV1('[' . implode(',', [
            CanonicalJson::quote('idempotencykit.scope.v1'),
            CanonicalJson::quote($scope['namespace']),
            CanonicalJson::quote($scope['operationId']),
            $tenant === null ? 'null' : CanonicalJson::quote($tenant),
            CanonicalJson::quote($scope['principalId']),
            CanonicalJson::quote($key),
        ]) . ']');
    }

    /** Unicode whitespace, including BOM (JS trim); reject invalid UTF-8. */
    public static function requireNonBlank(mixed $value, string $field): void
    {
        if (!is_string($value) || preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}\x{FEFF}]/u', $value) !== 1) {
            throw new InvalidArgumentException('Required field: ' . $field);
        }
    }
}
