<?php
declare(strict_types=1);

use IdempotencyKit\Core\{StoredHttpResponse,RequestFingerprinter,RequestIdentityHasher};
use IdempotencyKit\Http\HttpIntegration;
use IdempotencyKit\Sqlite\{SqliteDatabase,SqliteIdempotencyStore,SqliteTransactionalExecutor};

require __DIR__.'/../vendor/autoload.php';

function checkHttp(mixed $actual,mixed $expected,string $name):void {
    if ($actual !== $expected) throw new RuntimeException("Failed $name: ".var_export($actual,true));
}
$dir=sys_get_temp_dir().'/ik-http-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$file=$dir.'/orders.db';
try {
    SqliteDatabase::initialize($file);
    $store=new SqliteIdempotencyStore($file);
    $tx=new SqliteTransactionalExecutor($file);
    $fixture=json_decode(file_get_contents(__DIR__.'/../../spec/fixtures/transactional-provider-v1.json'),true,512,JSON_THROW_ON_ERROR);
    foreach (['standard'=>$store,'transactional'=>$tx] as $mode=>$provider) {
        $http=new HttpIntegration($provider,'test',$mode);
        $calls=0;
        $handler=static function(...$session) use (&$calls,$mode) {
            checkHttp(count($session),$mode==='standard'?0:1,'session');
            ++$calls;
            return new StoredHttpResponse(201,'application/json','{"id":1,"note":"طلب"}',
                ['Location'=>'/orders/1','Set-Cookie'=>'secret','Authorization'=>'secret']);
        };
        $send=static function(string $key,array $options=[]) use ($http,$handler) {
            return $http->handle($options['user']??'alice',$options['tenant']??'acme',
                $options['auth']??static fn()=>true,$options['method']??'POST','/orders',$options['query']??[],
                $options['headers']??['Idempotency-Key'=>$key,'Content-Type'=>'application/json'],
                $options['body']??'{"a":1,"b":2}',$options['handler']??$handler);
        };
        foreach ([
            [['user'=>''],401], [['auth'=>fn()=>false],403], [['auth'=>fn()=>throw new Exception()],503],
            [['method'=>'GET'],405], [['headers'=>[]],400],
            [['headers'=>['Idempotency-Key'=>['k','k']]],400],
            [['headers'=>['Idempotency-Key'=>'k','Content-Type'=>'text/plain']],415],
            [['headers'=>['Idempotency-Key'=>'k','Content-Encoding'=>'gzip']],415],
            [['body'=>str_repeat(' ',65537)],413], [['body'=>'{'],400],
            [['body'=>'{"x":1,"x":2}'],400], [['body'=>"\xff"],400],
        ] as [$options,$status]) checkHttp($send('k',$options)->statusCode,$status,'guard');
        checkHttp($send('bad key')->statusCode,400,'malformed key');
        checkHttp($calls,0,'rejected before handler');
        $first=$send('k');
        checkHttp($first->statusCode,201,'created');
        checkHttp($first->headers,['location'=>'/orders/1'],'safe headers');
        checkHttp($send('k',['auth'=>fn()=>false])->statusCode,403,'revoked permission');
        checkHttp($send('k',['body'=>'{"b":2,"a":1.0}'])->body,$first->body,'canonical replay');
        checkHttp($send('k',['body'=>'{}'])->statusCode,422,'mismatch');
        checkHttp($send('k',['query'=>[['name'=>'x','value'=>'1']]])->statusCode,422,'query mismatch');
        checkHttp($calls,1,'one handler call');
        $send('k',['user'=>'bob']); $send('k',['tenant'=>'other']);
        checkHttp($calls,3,'scope isolation');
        $scope=RequestIdentityHasher::computeScopeKey(['namespace'=>'test','operationId'=>$mode,
            'principalId'=>'alice','tenantId'=>'acme','clientKey'=>'held']);
        $fp=RequestFingerprinter::compute(['method'=>'POST','operationId'=>$mode,'path'=>'/orders','bodyJson'=>'{"a":1,"b":2}']);
        $claim=$store->tryClaim($scope,$fp,60000);
        $busy=$send('held');
        checkHttp($busy->statusCode,409,'busy');
        checkHttp($busy->headers,['retry-after'=>'1'],'retry guidance');
        $store->tryMarkUncertain($scope,$fp,$claim->ownerToken);
        $unknown=$send('held');
        checkHttp($unknown->statusCode,409,'uncertain');
        checkHttp($unknown->headers,[],'no automatic retry');
        checkHttp($calls,3,'no duplicate');
        foreach (['PUT','PATCH'] as $method) {
            $boundary='"'.str_repeat('a',65534).'"';
            $options=['method'=>$method,'body'=>$boundary];
            checkHttp($send($method,$options)->statusCode,201,'64 KiB boundary');
            checkHttp($send($method,$options)->statusCode,201,'write replay');
        }
        checkHttp($calls,5,'PUT and PATCH each execute once');
        $lock=new PDO('sqlite:'.$file);
        $lock->exec('BEGIN IMMEDIATE');
        try {
            checkHttp($send('unavailable')->statusCode,503,'storage unavailable');
            checkHttp($calls,5,'no execution on storage outage');
        } finally { $lock->exec('ROLLBACK'); }
        checkHttp($send('unavailable')->statusCode,201,'recovery after outage');
        $bad=[fn()=>throw new Exception('secret'),fn()=>new StoredHttpResponse(204,'application/json','{}'),
            fn()=>new StoredHttpResponse(201,'application/json','{}',['Location'=>"bad\r\nvalue"]),
            fn()=>new StoredHttpResponse(201,'application/json','"'.str_repeat('a',262143).'"')];
        foreach($bad as $i=>$fn) {
            checkHttp($send("bad-$i",['handler'=>$fn])->statusCode,503,'invalid response');
            checkHttp($send("bad-$i")->statusCode,$mode==='standard'?409:201,'uncertain or rollback');
        }
        if ($mode==='transactional') {
            $observed=['executed'=>$first,'replayed'=>$send('k'),'in_progress'=>$busy,
                'fingerprint_mismatch'=>$send('k',['body'=>'{}']),'uncertain'=>$unknown];
            foreach($fixture['statuses'] as $row) {
                checkHttp($observed[$row['typescript']]->statusCode===201,$row['response'],'shared outcome '.$row['dotnet']);
            }
        }
        echo "PASS $mode HTTP guards, replay, isolation, fencing and failure recovery\n";
    }
} finally {
    foreach(glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
