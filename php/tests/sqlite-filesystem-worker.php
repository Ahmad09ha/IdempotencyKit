<?php
declare(strict_types=1);
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Sqlite\SqliteDatabase;
use IdempotencyKit\Sqlite\SqliteTransactionalExecutor;
use IdempotencyKit\Sqlite\SqliteTransactionSession;
require __DIR__.'/../vendor/autoload.php';
[, $mode, $file] = $argv;
if ($mode === 'init') {
    SqliteDatabase::initialize($file);
    $pdo = new PDO('sqlite:'.$file);
    $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, scope_key_hash TEXT NOT NULL, payload BLOB NOT NULL)');
    exit;
}
$key = RequestIdentityHasher::computeScopeKey(['namespace'=>'filesystem-lab','operationId'=>'orders.create','principalId'=>'alice','clientKey'=>$argv[3]]);
$fp = RequestFingerprinter::compute(['method'=>'POST','operationId'=>'orders.create','path'=>'/orders','bodyJson'=>'{"quantity":1}']);
$calls = 0;
try {
    $result = (new SqliteTransactionalExecutor($file, 250))->execute($key,$fp,
        function (SqliteTransactionSession $s) use ($key,&$calls) {
            $calls++;
            $s->execute('INSERT INTO orders(scope_key_hash,payload) VALUES (?,zeroblob(262144))',[$key]);
            return new StoredHttpResponse(201,'application/json','{"id":'.$s->lastInsertId().'}',['location'=>'/orders/'.$s->lastInsertId()]);
        }, 3600000);
    echo json_encode(['status'=>$result->status->value,'body'=>base64_encode($result->response->body),'calls'=>$calls],JSON_THROW_ON_ERROR);
} catch (PDOException $e) {
    // Only recognized SQLite I/O, permission, full or open errors are accepted.
    $code = (int) ($e->errorInfo[1] ?? 0) & 255;
    if (!in_array($code,[3,8,10,13,14],true)) throw $e;
    echo json_encode(['status'=>'unavailable','code'=>$code,'calls'=>$calls],JSON_THROW_ON_ERROR);
}
