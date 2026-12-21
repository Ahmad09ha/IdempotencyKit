<?php
declare(strict_types=1);

use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Postgres\PostgresIdempotencyStore;
use IdempotencyKit\Postgres\PostgresTransactionalExecutor;

require __DIR__ . '/../vendor/autoload.php';

if ($argc !== 6 || !preg_match('/\Aik_interop_[a-f0-9]{16}\z/', $argv[1]) || !ctype_digit($argv[3])) {
    throw new InvalidArgumentException('Expected schema, client key, quantity, mode, owner.');
}
[, $schema, $clientKey, $quantity, $mode, $ownerToken] = $argv;
$quantity = (int) $quantity;
$connect = static function () use ($schema): PDO {
    $dsn = getenv('IDEMPOTENCYKIT_TEST_POSTGRES_DSN');
    if (!$dsn) throw new RuntimeException('Test database required.');
    $pdo = new PDO($dsn, getenv('IDEMPOTENCYKIT_TEST_POSTGRES_USER'), getenv('IDEMPOTENCYKIT_TEST_POSTGRES_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false,
    ]);
    $pdo->exec('SET search_path TO "' . $schema . '"');
    return $pdo;
};
$scopeKey = RequestIdentityHasher::computeScopeKey([
    'namespace' => 'three-runtime-interop', 'operationId' => 'orders.create.v1',
    'principalId' => 'alice', 'tenantId' => 'acme', 'clientKey' => $clientKey,
]);
$fingerprint = RequestFingerprinter::compute([
    'method' => 'POST', 'operationId' => 'orders.create.v1', 'path' => '/orders',
    'bodyJson' => json_encode(['quantity' => $quantity, 'note' => 'طلب'], JSON_THROW_ON_ERROR),
]);
$makeResponse = static fn(int $id) => new StoredHttpResponse(201, 'application/json; charset=utf-8',
    json_encode(['id' => $id, 'quantity' => $quantity, 'runtime' => 'php', 'note' => 'طلب'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ['location' => "/orders/$id"]);
$store = new PostgresIdempotencyStore($connect());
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
        $executor = new PostgresTransactionalExecutor($connect, 150);
        $outcome = $executor->execute($scopeKey, $fingerprint, function (PDO $pdo) use ($mode, $scopeKey, $quantity, $makeResponse, &$calls) {
            $calls++;
            $statement = $pdo->prepare('INSERT INTO interop_orders(scope_key_hash, quantity) VALUES (?, ?) RETURNING id');
            $statement->execute([$scopeKey, $quantity]);
            $id = (int) $statement->fetchColumn();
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
