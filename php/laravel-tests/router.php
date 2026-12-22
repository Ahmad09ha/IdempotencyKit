<?php
declare(strict_types=1);

use IdempotencyKit\Laravel\IdempotencyMiddleware;
use IdempotencyKit\Postgres\PostgresTransactionalExecutor;
use Illuminate\Http\{Request,Response};

if (PHP_SAPI !== 'cli-server' || getenv('IK_HTTP_LAB') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || $_SERVER['REQUEST_URI'] !== '/orders') {
    http_response_code(404);
    exit;
}
require __DIR__.'/app.php';
$connect = static fn() => new PDO('pgsql:host=127.0.0.1;port=5432;dbname=idk_interop',
    'postgres',getenv('IDEMPOTENCYKIT_TEST_POSTGRES_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$app=fixtureApp(null,new PostgresTransactionalExecutor($connect,250));
$app['router']->post('/orders',static function(Request $request) {
    $pdo=$request->attributes->get(IdempotencyMiddleware::SESSION);
    $data=json_decode($request->getContent(),true,512,JSON_THROW_ON_ERROR);
    $id=bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO ik_crash_orders(id,request_key,quantity) VALUES (?,?,?)')
        ->execute([$id,$request->header('Idempotency-Key'),$data['quantity']]);
    $fixture=$data['fixtureResponse'] ?? null;
    return new Response(json_encode(['id'=>$id,'quantity'=>$data['quantity']],JSON_THROW_ON_ERROR),
        is_int($fixture)?$fixture:201,['Content-Type'=>'application/json','Location'=>'/orders/'.($fixture==='unicode'?'ا':$id)]);
})->middleware('idempotency:create-order,orders.create,transactional');
dispatchFixture($app,Request::capture())->send();
