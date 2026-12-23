# idempotencykit/core

Compute the identity of a logical operation and the fingerprint of its input. Add a storage provider and an HTTP adapter to coordinate requests.

[Packagist catalog](https://packagist.org/packages/idempotencykit/) · [Source and issues](https://github.com/Ahmad09ha/IdempotencyKit) · [PHP guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md)

## Install

Use PHP 8.3+ with mbstring. Pin each beta dependency explicitly in the consuming project.

```sh
composer require idempotencykit/core:0.1.0-beta.1
```

Save this as `identity.php` next to `composer.json` and run `php identity.php`.

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;

$scopeKey = RequestIdentityHasher::computeScopeKey([
    'namespace' => 'orders-api',
    'operationId' => 'orders.create.v1',
    'principalId' => 'user-25', // authenticated server-side identity
    'tenantId' => 'tenant-10', // authenticated server-side tenancy
    'clientKey' => 'order-abc-123',
]);

$fingerprint = RequestFingerprinter::compute([
    'method' => 'POST',
    'operationId' => 'orders.create.v1',
    'path' => '/orders',
    'query' => [],
    'bodyJson' => '{"productId":50,"quantity":2}', // original request text
]);

echo 'Scope bytes: ', strlen($scopeKey), PHP_EOL;
echo 'Fingerprint bytes: ', strlen($fingerprint), PHP_EOL;
```

## Integration

Framework-independent PHP 8.3+ core.
Requires mbstring and no third-party Composer runtime dependencies.
Implements IK-CJSON/1 scope and request hashing, record states, binary-safe
response and result contracts, provider interfaces, and bounded local telemetry.

See the [workspace documentation](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md) for examples and tests.
Hashing is not itself a storage claim, HTTP replay, or transaction guarantee.
