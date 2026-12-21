<?php
declare(strict_types=1);

use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Sqlite\SqliteIdempotencyStore;
use IdempotencyKit\Sqlite\SqliteTransactionalExecutor;

require __DIR__ . '/../vendor/autoload.php';

if ($argc !== 6 || !is_file($argv[1]) || !ctype_digit($argv[3])) {
    throw new InvalidArgumentException('Expected schema, client key, quantity, mode, owner.');
}
[, $file, $clientKey, $quantity, $mode, $ownerToken] = $argv;
$quantity = (int) $quantity;
$scopeKey = RequestIdentityHasher::computeScopeKey([
    'namespace' => 'three-runtime-sqlite-interop', 'operationId' => 'orders.create.v1',
    'principalId' => 'alice', 'tenantId' => 'acme', 'clientKey' => $clientKey,
]);
$fingerprint = RequestFingerprinter::compute([
    'method' => 'POST', 'operationId' => 'orders.create.v1', 'path' => '/orders',
    'bodyJson' => json_encode(['quantity' => $quantity, 'note' => 'طلب'], JSON_THROW_ON_ERROR),
]);
$makeResponse = static fn(int $id) => new StoredHttpResponse(201, 'application/json; charset=utf-8',
    json_encode(['id' => $id, 'quantity' => $quantity, 'runtime' => 'php', 'note' => 'طلب'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ['location' => "/orders/$id"]);
$store = new SqliteIdempotencyStore($file, 1500);
$owner = null;
$response = null;
$calls = 0;
switch ($mode) {
    case 'claim':
        $claim = $store->tryClaim($scopeKey, $fingerprint, 3600000);
        $status = $claim->status->value;
        $owner = $claim->ownerToken;
        $response = $claim->response;
        break;
    case 'complete':
        $status = $store->tryComplete($scopeKey, $fingerprint, $ownerToken, $makeResponse(42), 3600000)
            ? 'completed' : 'rejected';
        break;
    case 'execute':
    case 'hold':
    case 'rollback':
        $executor = new SqliteTransactionalExecutor($file, 150);
        $outcome = $executor->execute($scopeKey, $fingerprint, function (\IdempotencyKit\Sqlite\SqliteTransactionSession $session) use ($mode, $scopeKey, $quantity, $makeResponse, &$calls) {
            $calls++;
            $session->execute('INSERT INTO interop_orders(scope_key_hash, quantity) VALUES (?, ?)', [$scopeKey, $quantity]);
            $id = (int) $session->lastInsertId();
            if ($mode === 'hold') {
                echo "writer-held\n";
                fflush(STDOUT);
                if (trim((string) fgets(STDIN)) !== 'commit') throw new RuntimeException('Commit signal required.');
            }
            if ($mode === 'rollback') throw new RuntimeException('Intentional rollback.');
            return $makeResponse($id);
        }, 3600000);
        $status = $outcome->status->value;
        $response = $outcome->response;
        break;
    default:
        throw new InvalidArgumentException('Unknown mode.');
}
echo json_encode([
    'scopeKey' => $scopeKey, 'fingerprint' => $fingerprint, 'status' => $status,
    'callbackCalls' => $calls, 'owner' => $owner,
    'response' => $response === null ? null : [
        'statusCode' => $response->statusCode, 'contentType' => $response->contentType,
        'body' => base64_encode($response->body), 'headers' => (object) $response->headers,
    ],
], JSON_THROW_ON_ERROR) . "\n";
