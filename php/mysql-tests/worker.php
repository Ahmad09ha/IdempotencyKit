<?php
declare(strict_types=1);

use IdempotencyKit\MySql\{MySqlIdempotencyStore, MySqlTransactionalExecutor};
use IdempotencyKit\Core\StoredHttpResponse;

if (getenv('IK_MYSQL_LAB') !== '1') exit(1);
require __DIR__.'/vendor/autoload.php';
$connect = static fn() => new PDO('mysql:host=127.0.0.1;dbname=ik_lab;charset=utf8mb4', 'ik', 'ik_tests_only',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
     PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
$store = new MySqlIdempotencyStore($connect());
$executor = new MySqlTransactionalExecutor($connect, 1000);
[, $mode, $key, $fp] = $argv;
$owner = $argv[4] ?? '';
$response = new StoredHttpResponse($mode === 'invalid' ? 204 : 201, 'application/json',
    '{ "ok":"تم" }', ['location'=>'/orders/1']);
$calls = 0;
$result = match ($mode) {
    'claim' => $store->tryClaim($key, $fp, 300000),
    'complete' => $store->tryComplete($key, $fp, $owner, $response, 300000),
    'extend' => $store->tryExtendLease($key, $owner, 300000),
    'uncertain' => $store->tryMarkUncertain($key, $fp, $owner),
    'purge' => $store->purgeExpiredCompleted(1),
    default => $executor->execute($key, $fp, static function(PDO $db) use ($key, &$calls, $mode, $response) {
        ++$calls;
        $db->prepare('INSERT INTO ik_orders(k) VALUES (?)')->execute([$key]);
        if ($mode === 'abort') throw new RuntimeException('injected abort');
        return $response;
    }, 300000),
};
$r = $result->response ?? null;
echo json_encode(['status'=>$result->status->value ?? $result, 'calls'=>$calls,
    'token'=>$result->ownerToken ?? null, 'body'=>$r?->body, 'location'=>$r?->headers['location'] ?? null,
    'code'=>$r?->statusCode], JSON_THROW_ON_ERROR);
