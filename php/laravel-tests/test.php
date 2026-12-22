<?php
declare(strict_types=1);

use IdempotencyKit\Laravel\{IdempotencyMiddleware,IdempotencyServiceProvider};
use IdempotencyKit\Sqlite\{SqliteDatabase,SqliteIdempotencyStore,SqliteTransactionalExecutor};
use Illuminate\Http\{Request,Response};

require __DIR__.'/app.php';
function verify(mixed $actual,mixed $expected,string $label):void {
    if ($actual !== $expected) throw new RuntimeException("Failed $label: ".var_export($actual,true));
}
$dir=sys_get_temp_dir().'/ik-laravel-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$file=$dir.'/orders.db';
try {
    SqliteDatabase::initialize($file);
    $db=new PDO('sqlite:'.$file);
    $db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY)');
    $app=fixtureApp(new SqliteIdempotencyStore($file),new SqliteTransactionalExecutor($file));
    echo 'Laravel '. $app->version().PHP_EOL;
    verify($app['config']->get('idempotencykit.lease_ms'),30000,'merged defaults');
    verify(count(IdempotencyServiceProvider::pathsToPublish(IdempotencyServiceProvider::class,'idempotencykit-config')),1,'config publish');
    foreach (['standard','transactional'] as $mode) {
        $calls=0;
        $path='/'.$mode;
        $app['router']->match(['POST','PUT','PATCH','GET'],$path,static function(Request $r) use (&$calls,$mode) {
            $calls++;
            $session=$r->attributes->get(IdempotencyMiddleware::SESSION);
            verify($session!==null,$mode==='transactional','session');
            if ($session) $session->execute('INSERT INTO orders DEFAULT VALUES');
            if ($r->header('Idempotency-Key')==='fail') throw new RuntimeException('business error');
            return new Response('{"id":1,"note":"طلب"}',201,['Content-Type'=>'application/json',
                'Location'=>'/orders/1','X-Private'=>'secret','ETag'=>'"v1"']);
        })->middleware("idempotency:$mode,orders.create,$mode");
        $send=static function($key='one',$user='crash-test-user',$body='{"a":1,"b":2}',$extra=[],$query='',$method='POST') use($app,$path){
            $r=Request::create($path.$query,$method,[],[],[], $extra+['CONTENT_TYPE'=>'application/json',
                'HTTP_IDEMPOTENCY_KEY'=>$key,'HTTP_X_TEST_USER'=>$user],$body);
            $out=dispatchFixture($app,$r);
            verify($r->attributes->has(IdempotencyMiddleware::SESSION),false,'session cleanup');
            return $out;
        };
        verify($send(user:'')->getStatusCode(),401,'guest');
        verify($send(user:'no-tenant')->getStatusCode(),503,'missing tenant');
        verify($send(key:'')->getStatusCode(),400,'key');
        verify($send(body:'{"a":1,"a":2}')->getStatusCode(),400,'duplicate JSON key');
        verify($send(method:'GET')->getStatusCode(),405,'method');
        verify($send(body:str_repeat('x',65537))->getStatusCode(),413,'size');
        verify($send(extra:['CONTENT_TYPE'=>'text/plain'])->getStatusCode(),415,'media');
        verify($calls,0,'guards');
        $first=$send();
        verify($first->getStatusCode(),201,'created');
        verify($send(extra:['HTTP_X_DENY'=>'1'])->getStatusCode(),403,'revoked before replay');
        $retry=$send(body:'{"b":2,"a":1.0}');
        verify($retry->getContent(),$first->getContent(),'exact bytes');
        verify($retry->headers->get('Location'),'/orders/1','location');
        verify($retry->headers->has('X-Private'),false,'filtered');
        verify($send(body:'{}')->getStatusCode(),422,'mismatch');
        verify($calls,1,'replay');
        verify($send(user:'bob')->getStatusCode(),201,'separate principal');
        verify($calls,2,'isolation');
        $app->instance(FixtureTenant::class,static fn()=> 'other-tenant');
        verify($send()->getStatusCode(),201,'separate tenant');
        verify($calls,3,'tenant isolation');
        $app->forgetInstance(FixtureTenant::class);
        verify($send(extra:['HTTP_X_TENANT'=>'other-tenant'])->getStatusCode(),201,'verified scope');
        verify($calls,3,'original tenant replay');
        foreach (['PUT','PATCH'] as $method) {
            verify($send($method,method:$method)->getStatusCode(),201,'write');
            verify($send($method,method:$method)->getStatusCode(),201,'write retry');
        }
        verify($calls,5,'PUT and PATCH execute once each');
        $lock=new PDO('sqlite:'.$file);
        $lock->exec('BEGIN IMMEDIATE');
        try {
            verify($send('busy')->getStatusCode(),503,'unavailable storage');
            verify($calls,5,'no handler during outage');
        } finally { $lock->exec('ROLLBACK'); }
        verify($send('busy')->getStatusCode(),201,'storage recovered');
        verify($send('pairs',query:'?a=1&a=2')->getStatusCode(),201,'query');
        verify($send('pairs',query:'?a=2')->getStatusCode(),422,'repeat preserved');
        $store=$app->make(\IdempotencyKit\Core\IdempotencyStore::class);
        $scope=\IdempotencyKit\Core\RequestIdentityHasher::computeScopeKey([
            'namespace'=>'relational-http-crash-test','operationId'=>$mode,'principalId'=>'crash-test-user',
            'tenantId'=>'crash-test-tenant','clientKey'=>'held']);
        $fp=\IdempotencyKit\Core\RequestFingerprinter::compute(['method'=>'POST','operationId'=>$mode,
            'path'=>$path,'bodyJson'=>'{"a":1,"b":2}']);
        $claim=$store->tryClaim($scope,$fp,60000);
        $busy=$send('held');
        verify($busy->getStatusCode(),409,'processing');
        verify($busy->headers->get('Retry-After'),'1','retry guidance');
        $store->tryMarkUncertain($scope,$fp,$claim->ownerToken);
        $unknown=$send('held');
        verify($unknown->getStatusCode(),409,'uncertain');
        verify($unknown->headers->has('Retry-After'),false,'uncertain is not retryable');
        verify($calls,7,'no handler on conflict');
        $before=$db->query('SELECT count(*) FROM orders')->fetchColumn();
        verify($send('fail')->getStatusCode(),503,'failed handler');
        verify($send('fail')->getStatusCode(),$mode==='standard'?409:503,'failure retry');
        verify($db->query('SELECT count(*) FROM orders')->fetchColumn(),$before,'rollback');
        echo "PASS $mode Laravel routing, guard, Gate, isolation, replay and failure handling\n";
    }
} finally {
    foreach(glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
