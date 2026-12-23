<?php
declare(strict_types=1);

use IdempotencyKit\Core\{StoredHttpResponse, TransactionalExecutionStatus as Status};
use IdempotencyKit\Laravel\Eloquent\{EloquentSession, EloquentTransactionalExecutor, TransactionalModel};
use IdempotencyKit\Sqlite\{SqliteDatabase, SqliteTransactionalExecutor};

require __DIR__.'/vendor/autoload.php';

class OrderModel extends TransactionalModel
{
    public $timestamps = false;
    protected $table = 'ik_model_orders';
    protected $fillable = ['quantity'];
}
final class ForeignOrder extends OrderModel { protected $connection = 'other'; }

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function rejected(callable $fn, string $message): void
{
    try { $fn(); }
    catch (LogicException $e) {
        check(str_contains($e->getMessage(), $message), $e->getMessage());
        return;
    }
    throw new RuntimeException("Expected rejection: ".$message);
}

function storeOrder(EloquentSession $session, int $quantity): StoredHttpResponse
{
    $order = $session->model(OrderModel::class, ['quantity'=>$quantity]);
    check($order->save() && $order->id > 0, 'generated key');
    $loaded = $order->newQuery()->findOrFail($order->id);
    check($loaded->getConnection() === $order->getConnection() && (int)$loaded->quantity === $quantity, 'same session');
    return new StoredHttpResponse(201, 'application/json', json_encode(['id'=>$order->id], JSON_THROW_ON_ERROR),
        ['Location'=>'/orders/'.$order->id]);
}

$provider = $argv[1];
$worker = isset($argv[2]);
if ($provider === 'sqlite') {
    $file = $worker ? $argv[3] : sys_get_temp_dir().'/ik-model-'.bin2hex(random_bytes(12)).'.db';
    if (!$worker) SqliteDatabase::initialize($file);
    $connect = static fn()=>new PDO('sqlite:'.$file);
    $executor = new SqliteTransactionalExecutor($file, 10000);
    $identity = 'INTEGER PRIMARY KEY';
} else {
    check($provider === getenv('IDEMPOTENCYKIT_INTEROP_PROVIDER'), 'wrong provider');
    require __DIR__.'/provider.php';
    $identity = match ($provider) {
        'postgres' => 'bigserial PRIMARY KEY',
        'mysql' => 'bigint AUTO_INCREMENT PRIMARY KEY',
        'sqlserver' => 'bigint IDENTITY(1,1) PRIMARY KEY',
    };
}
$orm = new EloquentTransactionalExecutor($executor);
$hash = static fn(string $value) => 'v1:'.hash('sha256', $value);
if ($worker) {
    $result = $orm->execute($argv[2], $hash('7'), static fn($s)=>storeOrder($s, 7), 60000);
    echo $result->status->name;
    exit;
}
$db = $connect();
$db->exec("CREATE TABLE ik_model_orders (id $identity, quantity int NOT NULL CHECK (quantity > 0))");
$count = static fn(string $table) => (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
$before = $count('idempotencykit_records');
$case = json_decode(file_get_contents(__DIR__.'/../../spec/fixtures/orm-transactional-v1.json'), true, 512, JSON_THROW_ON_ERROR);
check($case['version'] === 1, 'contract version');
$key = $hash(random_bytes(16));
$calls = 0;
foreach ($case['attempts'] as $attempt) {
    $qty = $attempt['quantity'];
    $result = $orm->execute($key, $hash((string)$qty), static function($s) use ($qty,&$calls,&$expired) {
        ++$calls;
        $expired = $s;
        return storeOrder($s, $qty);
    }, 60000);
    check($result->status->name === $attempt['status'] && $calls === $attempt['callbacks'], 'contract outcome');
    if ($result->status === Status::Executed) $first = $result->response;
    if ($result->status === Status::Replayed) {
        check($first->body === $result->response->body && $first->headers === $result->response->headers, 'exact replay');
    }
}
rejected(fn()=>$expired->model(OrderModel::class), 'Closed');
$key = $hash(random_bytes(16));
rejected(fn()=>$orm->execute($key, $hash('4'), static function($s) {
    storeOrder($s, 4);
    throw new LogicException('abort after save');
},60000), 'abort after save');
rejected(fn()=>$orm->execute($key, $hash('4'), static fn($s)=>$s->model(ForeignOrder::class),60000), 'fresh model');
try {
    $orm->execute($key, $hash('4'), static function($s) {
        $response = storeOrder($s, 4);
        $s->track($s->model(OrderModel::class, ['quantity'=>-1]));
        return $response;
    },60000);
    throw new RuntimeException('Expected check violation');
} catch (PDOException $e) {
    check(str_starts_with((string)$e->getCode(), '23')
        || ($provider === 'mysql' && in_array($e->errorInfo[1] ?? null, [3819, 4025], true)), 'unexpected SQL error '.$e->getMessage());
}
check($count('ik_model_orders') === $case['orders'] && $count('idempotencykit_records') === $before+$case['records'], 'rollback both tables');
$retry = $orm->execute($key, $hash('4'), static function($s) {
    $s->track($s->model(OrderModel::class, ['quantity'=>4]));
    return new StoredHttpResponse(201, 'application/json', '{}');
},60000);
check($retry->status === Status::Executed && $count('ik_model_orders') === 2, 'tracked retry');
$key = $hash(random_bytes(16));
$workers = [];
for ($i=0; $i<$case['concurrentAttempts']; ++$i) {
    $handle = proc_open([PHP_BINARY, __FILE__, $provider, $key, $file ?? '-'], [1=>['pipe','w']], $pipes);
    $workers[] = [$handle,$pipes[1]];
}
$executed = 0;
foreach ($workers as [$handle,$out]) {
    $status = stream_get_contents($out);
    fclose($out);
    check(proc_close($handle) === 0 && in_array($status,['Executed','Replayed','InProgress'],true), 'worker '.$status);
    if ($status === 'Executed') ++$executed;
}
check($executed === 1 && $count('ik_model_orders') === 3 && $count('idempotencykit_records') === $before+3, 'one winner');
echo "Eloquent $provider: shared contract, generated keys, rollback, session guards, retry and 12 workers passed\n";
if ($provider === 'sqlite') {
    $db = null;
    unlink($file);
}
