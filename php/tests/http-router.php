<?php
declare(strict_types=1);

use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Http\HttpIntegration;
use IdempotencyKit\Postgres\PostgresTransactionalExecutor;

// Synthetic authentication for the loopback CI fixture only.
if (PHP_SAPI !== 'cli-server' || getenv('IK_HTTP_LAB') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || $_SERVER['REQUEST_URI'] !== '/orders') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../vendor/autoload.php';
$connect = static fn() => new PDO('pgsql:host=127.0.0.1;port=5432;dbname=idk_interop',
    'postgres',getenv('IDEMPOTENCYKIT_TEST_POSTGRES_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$http = new HttpIntegration(new PostgresTransactionalExecutor($connect,250),'relational-http-crash-test','create-order');
$principal = ($_SERVER['HTTP_X_TEST_USER'] ?? '') === 'crash-test-user' ? 'crash-test-user' : null;
$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
$raw = file_get_contents('php://input',false,null,0,65537);
if ($raw === false) { http_response_code(503); exit; }
$result = $http->handle($principal,'crash-test-tenant',static fn()=>true,
    $_SERVER['REQUEST_METHOD'],'/orders',[],getallheaders(),$raw,static function(PDO $pdo) use($raw,$key) {
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $id=bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO ik_crash_orders(id,request_key,quantity) VALUES (?,?,?)')
            ->execute([$id,$key,$data['quantity']]);
        $fixture=$data['fixtureResponse'] ?? null;
        return new StoredHttpResponse(is_int($fixture)?$fixture:201,'application/json',
            json_encode(['id'=>$id,'quantity'=>$data['quantity']],JSON_THROW_ON_ERROR),
            ['Location'=>'/orders/'.($fixture==='unicode'?'ا':$id)]);
    });
http_response_code($result->statusCode);
header('Content-Type: '.$result->contentType);
foreach ($result->headers as $name=>$value) header($name.': '.$value);
echo $result->body;
