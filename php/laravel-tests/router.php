<?php
declare(strict_types=1);

use IdempotencyKit\Laravel\IdempotencyMiddleware;
use IdempotencyKit\Laravel\Eloquent\{EloquentSession,EloquentTransactionalExecutor,TransactionalModel};
use IdempotencyKit\SqlServer\SqlServerTransactionSession;
use Illuminate\Http\{Request,Response};

if (PHP_SAPI !== 'cli-server' || getenv('IK_HTTP_LAB') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !in_array($_SERVER['REQUEST_URI'], ['/orders', '/quotes'], true)) {
    http_response_code(404);
    exit;
}
require __DIR__.'/app.php';
if (getenv('IK_SQLITE_LAB_FILE')) {
    $executor = new \IdempotencyKit\Sqlite\SqliteTransactionalExecutor(getenv('IK_SQLITE_LAB_FILE'));
} else {
    require __DIR__.'/provider.php';
}

// Only the parent process can arm a crash window. Never select it via HTTP.
function pauseAt(string $window): void
{
    if (getenv('IK_LARAVEL_PAUSE') !== $window) return;
    error_log('IK_LARAVEL_BLOCKED:'.$window);
    sleep(45);
    throw new RuntimeException('Parent missed crash window');
}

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
if (getenv('IDEMPOTENCYKIT_INTEROP_PROVIDER') === 'mysql' && !getenv('IK_SQLITE_LAB_FILE')) {
    $app->bind(\IdempotencyKit\Core\IdempotencyStore::class,
        static fn() => new \IdempotencyKit\MySql\MySqlIdempotencyStore($connect()));
    $app['router']->post('/quotes', static fn() => new Response(
        json_encode(['id'=>bin2hex(random_bytes(16))], JSON_THROW_ON_ERROR), 201, ['Content-Type'=>'application/json']
    ))->middleware('idempotency:create-quote,orders.create,standard');
}
$app['router']->post('/orders',static function(Request $request) {
    $pdo=$request->attributes->get(IdempotencyMiddleware::SESSION);
    $data=json_decode($request->getContent(),true,512,JSON_THROW_ON_ERROR);
    $id=bin2hex(random_bytes(16));
    $sql = 'INSERT INTO ik_crash_orders(id,request_key,quantity) VALUES (?,?,?)';
    $params = [$id,$request->header('Idempotency-Key'),$data['quantity']];
    if ($pdo instanceof EloquentSession) {
        $pdo->track($pdo->model(WireOrder::class, array_combine(['id','request_key','quantity'], $params)));
        if (getenv('IK_LARAVEL_PAUSE') === 'before-commit') $pdo->flush();
    } elseif ($pdo instanceof SqlServerTransactionSession || $pdo instanceof \IdempotencyKit\Sqlite\SqliteTransactionSession) $pdo->execute($sql,$params);
    else $pdo->prepare($sql)->execute($params);
    pauseAt('before-commit');
    $fixture=$data['fixtureResponse'] ?? null;
    return new Response(json_encode(['id'=>$id,'quantity'=>$data['quantity']],JSON_THROW_ON_ERROR),
        is_int($fixture)?$fixture:201,['Content-Type'=>'application/json','Location'=>'/orders/'.($fixture==='unicode'?'ا':$id)]);
})->middleware('idempotency:create-order,orders.create,transactional');
$response = dispatchFixture($app,Request::capture());
if ($response->getStatusCode() === 201) pauseAt('after-commit');
$response->send();
