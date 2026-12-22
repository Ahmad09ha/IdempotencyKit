<?php
declare(strict_types=1);

use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\SqlServer\SqlServerIdempotencyStore;
use IdempotencyKit\SqlServer\SqlServerTransactionalExecutor;

require __DIR__ . '/../sqlserver-tests/vendor/autoload.php';

if ($argc !== 6 || !preg_match('/^ik_interop_[a-f0-9]{16}$/D', $argv[1]) || !ctype_digit($argv[3])) {
    throw new InvalidArgumentException('Expected schema, client key, quantity, mode, owner.');
}
[, $database, $clientKey, $quantity, $mode, $ownerToken] = $argv;
$quantity = (int) $quantity;
$connect = static fn() => new PDO(
    "sqlsrv:Server=127.0.0.1,1433;Database=$database;Encrypt=yes;TrustServerCertificate=yes;ConnectRetryCount=0;LoginTimeout=5",
    'sa', getenv('IDEMPOTENCYKIT_TEST_SQLSERVER_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$scopeKey = RequestIdentityHasher::computeScopeKey([
    'namespace' => 'three-runtime-sqlserver-interop', 'operationId' => 'orders.create.v1',
    'principalId' => 'alice', 'tenantId' => 'acme', 'clientKey' => $clientKey,
]);
$fingerprint = RequestFingerprinter::compute([
    'method' => 'POST', 'operationId' => 'orders.create.v1', 'path' => '/orders',
    'bodyJson' => json_encode(['quantity' => $quantity, 'note' => 'طلب'], JSON_THROW_ON_ERROR),
]);
$makeResponse = static fn(int $id) => new StoredHttpResponse(201, 'application/json; charset=utf-8',
    json_encode(['id' => $id, 'quantity' => $quantity, 'runtime' => 'php', 'note' => 'طلب'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ['location' => "/orders/$id"]);
$store = new SqlServerIdempotencyStore($connect(), 250);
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
        $executor = new SqlServerTransactionalExecutor($connect, 250);
        $outcome = $executor->execute($scopeKey, $fingerprint, function (\IdempotencyKit\SqlServer\SqlServerTransactionSession $session) use ($mode, $scopeKey, $quantity, $makeResponse, &$calls) {
            $calls++;
            $rows = $session->query('INSERT INTO interop_orders(scope_key_hash, quantity) OUTPUT INSERTED.id VALUES (?, ?)', [$scopeKey, $quantity]);
            $id = (int) $rows[0]['id'];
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
