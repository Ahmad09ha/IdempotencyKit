<?php
declare(strict_types=1);

use IdempotencyKit\Laravel\IdempotencyMiddleware;
use IdempotencyKit\Laravel\Eloquent\{EloquentSession,EloquentTransactionalExecutor,TransactionalModel};
use IdempotencyKit\SqlServer\SqlServerTransactionSession;
use Illuminate\Http\{Request,Response};

if (PHP_SAPI !== 'cli-server' || getenv('IK_HTTP_LAB') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || $_SERVER['REQUEST_URI'] !== '/orders') {
    http_response_code(404);
    exit;
}
require __DIR__.'/app.php';
require __DIR__.'/provider.php';

final class WireOrder extends TransactionalModel
{
    protected $table = 'ik_crash_orders';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = ['id', 'request_key', 'quantity'];
}

if (getenv('IK_ELOQUENT') === '1') $executor = new EloquentTransactionalExecutor($executor);
$app=fixtureApp(null,$executor);
$app['router']->post('/orders',static function(Request $request) {
    $pdo=$request->attributes->get(IdempotencyMiddleware::SESSION);
    $data=json_decode($request->getContent(),true,512,JSON_THROW_ON_ERROR);
    $id=bin2hex(random_bytes(16));
    $sql = 'INSERT INTO ik_crash_orders(id,request_key,quantity) VALUES (?,?,?)';
    $params = [$id,$request->header('Idempotency-Key'),$data['quantity']];
    if ($pdo instanceof EloquentSession) {
        $pdo->track($pdo->model(WireOrder::class, array_combine(['id','request_key','quantity'], $params)));
    } elseif ($pdo instanceof SqlServerTransactionSession) $pdo->execute($sql,$params);
    else $pdo->prepare($sql)->execute($params);
    $fixture=$data['fixtureResponse'] ?? null;
    return new Response(json_encode(['id'=>$id,'quantity'=>$data['quantity']],JSON_THROW_ON_ERROR),
        is_int($fixture)?$fixture:201,['Content-Type'=>'application/json','Location'=>'/orders/'.($fixture==='unicode'?'ا':$id)]);
})->middleware('idempotency:create-order,orders.create,transactional');
dispatchFixture($app,Request::capture())->send();
