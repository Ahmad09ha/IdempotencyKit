<?php
declare(strict_types=1);

use IdempotencyKit\Laravel\IdempotencyMiddleware;
use IdempotencyKit\Postgres\PostgresTransactionalExecutor;
use IdempotencyKit\SqlServer\{SqlServerTransactionSession,SqlServerTransactionalExecutor};
use Illuminate\Http\{Request,Response};

if (PHP_SAPI !== 'cli-server' || getenv('IK_HTTP_LAB') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || $_SERVER['REQUEST_URI'] !== '/orders') {
    http_response_code(404);
    exit;
}
require __DIR__.'/app.php';
if (getenv('IDEMPOTENCYKIT_INTEROP_PROVIDER') === 'sqlserver') {
    $db = file_get_contents(getenv('IK_LARAVEL_DB_FILE'));
    if (!preg_match('/^idk_interop_[a-f0-9]{32}$/D', $db)) throw new RuntimeException('Invalid lab database');
    $connect = static fn() => new PDO("sqlsrv:Server=127.0.0.1,1433;Database=$db;Encrypt=yes;TrustServerCertificate=yes;ConnectionPooling=0;ConnectRetryCount=0;LoginTimeout=5",
        'sa',getenv('IDEMPOTENCYKIT_INTEROP_SQLSERVER_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $executor = new SqlServerTransactionalExecutor($connect,250);
} else {
    $connect = static fn() => new PDO('pgsql:host=127.0.0.1;port=5432;dbname=idk_interop',
        'postgres',getenv('IDEMPOTENCYKIT_TEST_POSTGRES_PASSWORD'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $executor = new PostgresTransactionalExecutor($connect,250);
}
$app=fixtureApp(null,$executor);
$app['router']->post('/orders',static function(Request $request) {
    $pdo=$request->attributes->get(IdempotencyMiddleware::SESSION);
    $data=json_decode($request->getContent(),true,512,JSON_THROW_ON_ERROR);
    $id=bin2hex(random_bytes(16));
    $sql = 'INSERT INTO ik_crash_orders(id,request_key,quantity) VALUES (?,?,?)';
    $params = [$id,$request->header('Idempotency-Key'),$data['quantity']];
    if ($pdo instanceof SqlServerTransactionSession) $pdo->execute($sql,$params);
    else $pdo->prepare($sql)->execute($params);
    $fixture=$data['fixtureResponse'] ?? null;
    return new Response(json_encode(['id'=>$id,'quantity'=>$data['quantity']],JSON_THROW_ON_ERROR),
        is_int($fixture)?$fixture:201,['Content-Type'=>'application/json','Location'=>'/orders/'.($fixture==='unicode'?'ا':$id)]);
})->middleware('idempotency:create-order,orders.create,transactional');
dispatchFixture($app,Request::capture())->send();
