<?php
declare(strict_types=1);

return [
    'namespace' => env('IDEMPOTENCYKIT_NAMESPACE'),
    'lease_ms' => 30000,
    'retention_ms' => 86400000,
    // Set to a trusted resolver class for tenant-scoped applications.
    'tenant_resolver' => null,
];
