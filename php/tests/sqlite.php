<?php
declare(strict_types=1);

use IdempotencyKit\Core\IdempotencyClaimStatus as Claim;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Core\TransactionalExecutionStatus as Tx;
use IdempotencyKit\Sqlite\SqliteDatabase;
use IdempotencyKit\Sqlite\SqliteIdempotencyStore;
use IdempotencyKit\Sqlite\SqliteSupport;
use IdempotencyKit\Sqlite\SqliteTransactionSession;
use IdempotencyKit\Sqlite\SqliteTransactionalExecutor;

require __DIR__ . '/../vendor/autoload.php';

function same(mixed $actual,mixed $expected,string $label): void {
    if ($actual !== $expected) throw new RuntimeException("Failed $label: " . var_export($actual,true));
}
function fails(callable $action,string $label,string $class = Throwable::class): void {
    try { $action(); } catch (Throwable $error) {
        if ($error instanceof $class) return;
        throw $error;
    }
    throw new RuntimeException("Expected failure: $label");
}
function scope(): string {
    return RequestIdentityHasher::computeScopeKey(['namespace'=>'sqlite-tests','operationId'=>'orders.create',
        'principalId'=>'user','clientKey'=>bin2hex(random_bytes(16))]);
}
function fp(int $quantity = 2): string {
    return RequestFingerprinter::compute(['method'=>'POST','operationId'=>'orders.create','path'=>'/orders',
        'bodyJson'=>'{"quantity":'.$quantity.'}']);
}
function response(): StoredHttpResponse {
    return new StoredHttpResponse(201,'application/json; charset=utf-8','{"id":7,"note":"طلب"}',['Location'=>'/orders/7']);
}
function order(SqliteTransactionSession $session,string $scope): StoredHttpResponse {
    $session->execute('INSERT INTO orders(scope_key_hash) VALUES (?)',[$scope]);
    return response();
}
function forbidden(): never { throw new LogicException('Callback must not run.'); }
function rows(string $file,string $table,string $scope): int {
    if (!in_array($table,['orders','idempotencykit_records'],true)) throw new LogicException();
    $pdo = SqliteSupport::connect($file,1000);
    return (int) SqliteSupport::query($pdo,"SELECT count(*) FROM $table WHERE scope_key_hash=?",[$scope])->fetchColumn();
}
function spawnWorker(string $mode,string $file,string $scope,string $fp): array {
    $process = proc_open([PHP_BINARY,__FILE__,'worker',$mode,$file,$scope,$fp],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Worker spawn failed.');
    stream_set_timeout($pipes[1],40);
    return [$process,$pipes];
}
function signalWorker(array $worker): void { fwrite($worker[1][0],"go\n"); fflush($worker[1][0]); }
function readWorker(array $worker): string {
    $line = fgets($worker[1][1]);
    if ($line === false) throw new RuntimeException('Worker produced no output.');
    return trim($line);
}
function finishWorker(array $worker,bool $kill=false): void {
    if ($kill) proc_terminate($worker[0],9);
    fclose($worker[1][0]); fclose($worker[1][1]);
    $err = stream_get_contents($worker[1][2]); fclose($worker[1][2]);
    $code = proc_close($worker[0]);
    if (!$kill && $code !== 0) throw new RuntimeException("Worker failed: $err");
}
function parallel(string $mode,string $file,string $scope,string $fp,int $n): array {
    $workers = [];
    try {
        for ($i=0;$i<$n;$i++) $workers[] = spawnWorker($mode,$file,$scope,$fp);
        foreach ($workers as $worker) signalWorker($worker);
        $status = [];
        foreach ($workers as $i=>$worker) {
            $status[] = readWorker($worker);
            unset($workers[$i]);
            finishWorker($worker);
        }
        return array_count_values($status);
    } finally {
        foreach ($workers as $worker) finishWorker($worker,true);
    }
}

if (($argv[1] ?? '') === 'worker') {
    [,,$mode,$file,$key,$hash] = $argv;
    fgets(STDIN);
    if ($mode === 'claim') {
        echo (new SqliteIdempotencyStore($file,30000))->tryClaim($key,$hash,60000)->status->value . "\n";
        exit;
    }
    $result = (new SqliteTransactionalExecutor($file,30000))->execute($key,$hash,
        function (SqliteTransactionSession $session) use ($mode,$key) {
            $response = order($session,$key);
            if ($mode === 'before') {
                echo "pending\n"; fflush(STDOUT);
                if (fgets(STDIN) === false) throw new RuntimeException('Missing commit signal.');
            }
            return $response;
        },60000);
    echo $result->status->value . "\n"; fflush(STDOUT);
    if ($mode === 'after') fgets(STDIN);
    exit;
}
$directory = sys_get_temp_dir() . '/ik-php-sqlite-' . bin2hex(random_bytes(8));
if (!mkdir($directory,0700)) throw new RuntimeException('Could not create test directory.');
$file = $directory . '/orders.db';
try {
    same(file_get_contents(__DIR__.'/../../spec/sql/sqlite/001_idempotencykit_records.sql'),
        file_get_contents(__DIR__.'/../packages/sqlite/migrations/001_idempotencykit_records.sql'),'shared migration');
    SqliteDatabase::initialize($file);
    $db = SqliteSupport::connect($file,1000);
    $db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY, scope_key_hash TEXT NOT NULL)');
    $db->exec('CREATE TABLE unique_test(id INTEGER PRIMARY KEY)');
    $db->exec('INSERT INTO unique_test VALUES (1)');
    $db = null;
    $store = new SqliteIdempotencyStore($file,1000);
    $executor = new SqliteTransactionalExecutor($file,1000);
    $hash = fp();
    $tests = [];
    $tests['file only and WAL/FULL/foreign keys'] = function () use ($file,$directory) {
        foreach ([':memory:','file:test?mode=memory',''] as $invalid)
            fails(fn()=>new SqliteIdempotencyStore($invalid),'invalid path',InvalidArgumentException::class);
        fails(fn()=>(new SqliteIdempotencyStore($directory.'/missing.db'))->tryClaim(scope(),fp(),1000),'no implicit create');
        same(file_exists($directory.'/missing.db'),false,'no file created');
        $db=SqliteSupport::connect($file,1000);
        same(strtolower($db->query('PRAGMA journal_mode')->fetchColumn()),'wal','wal');
        same((int)$db->query('PRAGMA synchronous')->fetchColumn(),2,'full');
        same((int)$db->query('PRAGMA foreign_keys')->fetchColumn(),1,'foreign keys');
        $badFile=$directory.'/no-wal.db'; $bad=new PDO('sqlite:'.$badFile); $bad->exec('CREATE TABLE sample(x)'); $bad=null;
        fails(fn()=>(new SqliteIdempotencyStore($badFile))->tryClaim(scope(),fp(),1000),'non-WAL rejected');
    };
    $tests['claim, conflict, owner fencing and exact BLOB replay'] = function () use ($store,$file,$hash) {
        $key=scope(); $claim=$store->tryClaim($key,$hash,60000);
        same($claim->status,Claim::Acquired,'claim');
        same($store->tryClaim($key,$hash,60000)->status,Claim::InProgress,'processing');
        same($store->tryClaim($key,fp(3),60000)->status,Claim::FingerprintMismatch,'mismatch');
        same($store->tryComplete($key,$hash,SqliteSupport::newOwner(),response(),60000),false,'wrong token');
        same($store->tryComplete($key,$hash,$claim->ownerToken,response(),60000),true,'complete');
        same($store->tryComplete($key,$hash,$claim->ownerToken,response(),60000),false,'stale');
        $replay=$store->tryClaim($key,$hash,60000);
        same($replay->status,Claim::Completed,'replay');
        same($replay->response->body,response()->body,'raw bytes');
        same($replay->response->headers,['location'=>'/orders/7'],'headers');
        $db=SqliteSupport::connect($file,1000);
        same(SqliteSupport::query($db,'SELECT typeof(response_body) FROM idempotencykit_records WHERE scope_key_hash=?',[$key])->fetchColumn(),'blob','BLOB');
    };
    $tests['32 independent claims have one owner'] = function () use ($file,$hash) {
        $key=scope(); $stats=parallel('claim',$file,$key,$hash,32);
        same($stats['acquired']??0,1,'owner'); same($stats['in_progress']??0,31,'contenders');
    };
    $tests['expired lease uncertain, never reacquired'] = function () use ($store,$file,$hash) {
        $key=scope(); $claim=$store->tryClaim($key,$hash,60000);
        same($store->tryExtendLease($key,SqliteSupport::newOwner(),60000),false,'foreign extend');
        same($store->tryExtendLease($key,$claim->ownerToken,60000),true,'extend');
        $db=SqliteSupport::connect($file,1000);
        SqliteSupport::query($db,'UPDATE idempotencykit_records SET lease_expires_at=0 WHERE scope_key_hash=?',[$key]);
        same($store->tryClaim($key,$hash,1000)->status,Claim::Uncertain,'expired');
        same($store->tryClaim($key,$hash,1000)->status,Claim::Uncertain,'no takeover');
        same($store->tryExtendLease($key,$claim->ownerToken,1000),false,'expired extend');
        same($store->tryComplete($key,$hash,$claim->ownerToken,response(),1000),false,'expired complete');
    };
    $tests['purge only expired completed'] = function () use ($store,$file,$hash) {
        $key=scope(); $claim=$store->tryClaim($key,$hash,60000);
        $store->tryComplete($key,$hash,$claim->ownerToken,response(),60000);
        $uncertain=scope(); $u=$store->tryClaim($uncertain,$hash,60000);
        same($store->tryMarkUncertain($uncertain,$hash,SqliteSupport::newOwner()),false,'foreign uncertain');
        same($store->tryMarkUncertain($uncertain,$hash,$u->ownerToken),true,'uncertain');
        $db=SqliteSupport::connect($file,1000);
        SqliteSupport::query($db,'UPDATE idempotencykit_records SET expires_at=0 WHERE scope_key_hash=?',[$key]);
        same($store->purgeExpiredCompleted(1000)>=1,true,'purge');
        same(rows($file,'idempotencykit_records',$key),0,'expired');
        same(rows($file,'idempotencykit_records',$uncertain),1,'retained uncertain');
    };
    $tests['transaction atomic commit, replay and mismatch'] = function () use ($executor,$file,$hash) {
        $key=scope();
        $result=$executor->execute($key,$hash,fn($session)=>order($session,$key),60000);
        same($result->status,Tx::Executed,'executed');
        same(rows($file,'orders',$key),1,'order');
        $replay=$executor->execute($key,$hash,forbidden(...),60000);
        same($replay->status,Tx::Replayed,'replayed');
        same($replay->response->body,$result->response->body,'bytes');
        same($executor->execute($key,fp(3),forbidden(...),60000)->status,Tx::FingerprintMismatch,'mismatch');
    };
    $tests['callback rollback permits retry'] = function () use ($executor,$file,$hash) {
        $key=scope();
        fails(fn()=>$executor->execute($key,$hash,function ($session) use ($key) {
            order($session,$key); throw new RuntimeException('failed');
        },60000),'callback failure');
        same(rows($file,'orders',$key),0,'rollback order');
        same(rows($file,'idempotencykit_records',$key),0,'rollback claim');
        same($executor->execute($key,$hash,fn($session)=>order($session,$key),60000)->status,Tx::Executed,'retry');
    };
    $tests['unsafe response rollback and corrupt replay fail closed'] = function () use ($executor,$store,$file,$hash) {
        foreach ([
            new StoredHttpResponse(201,'application/json','{}',['set-cookie'=>'secret']),
            new StoredHttpResponse(201,'application/json',str_repeat(' ',262145)),
            new StoredHttpResponse(201,'application/json',"\"\xff\""),
            new StoredHttpResponse(204,'application/json','{}'),
            new StoredHttpResponse(201,"application/json\r\n",'{}'),
            new StoredHttpResponse(201,'application/json','{}',['ETag'=>'a','etag'=>'b']),
        ] as $bad) {
            $key=scope();
            fails(fn()=>$executor->execute($key,$hash,function ($session) use ($key,$bad) {
                order($session,$key); return $bad;
            },60000),'invalid response',InvalidArgumentException::class);
            same(rows($file,'orders',$key),0,'business rollback');
            same(rows($file,'idempotencykit_records',$key),0,'claim rollback');
            $claim=$store->tryClaim($key,$hash,60000);
            fails(fn()=>$store->tryComplete($key,$hash,$claim->ownerToken,$bad,60000),'invalid standard response',InvalidArgumentException::class);
        }
        $key=scope(); $executor->execute($key,$hash,fn($s)=>order($s,$key),60000);
        $db=SqliteSupport::connect($file,1000);
        SqliteSupport::query($db,"UPDATE idempotencykit_records SET response_headers=? WHERE scope_key_hash=?",['{"set-cookie":"secret"}',$key]);
        fails(fn()=>$executor->execute($key,$hash,forbidden(...),60000),'corrupt transaction');
        fails(fn()=>$store->tryClaim($key,$hash,1000),'corrupt standard');
    };
    $tests['24 concurrent transactions exactly one durable order'] = function () use ($file,$hash) {
        $key=scope(); $stats=parallel('execute',$file,$key,$hash,24);
        same($stats['executed']??0,1,'owner'); same($stats['replayed']??0,23,'replay');
        same(rows($file,'orders',$key),1,'one order');
    };
    $tests['busy writer is storage error for same and different key'] = function () use ($file,$hash) {
        $key=scope(); $worker=spawnWorker('before',$file,$key,$hash); $done=false;
        try {
            signalWorker($worker); same(readWorker($worker),'pending','held');
            same(rows($file,'orders',$key),0,'invisible');
            $contender=new SqliteTransactionalExecutor($file,50);
            fails(fn()=>$contender->execute($key,$hash,forbidden(...),60000),'same-key busy',PDOException::class);
            fails(fn()=>$contender->execute(scope(),$hash,forbidden(...),60000),'other-key busy',PDOException::class);
            signalWorker($worker); same(readWorker($worker),'executed','committed'); $done=true;
        } finally { finishWorker($worker,!$done); }
        same((new SqliteTransactionalExecutor($file))->execute($key,$hash,forbidden(...),60000)->status,Tx::Replayed,'after lock');
    };
    $tests['standard and transaction coexist'] = function () use ($store,$executor,$file,$hash) {
        $key=scope(); $claim=$store->tryClaim($key,$hash,60000);
        same($executor->execute($key,$hash,forbidden(...),60000)->status,Tx::InProgress,'standard processing');
        $db=SqliteSupport::connect($file,1000);
        SqliteSupport::query($db,'UPDATE idempotencykit_records SET lease_expires_at=0 WHERE scope_key_hash=?',[$key]);
        same($executor->execute($key,$hash,forbidden(...),60000)->status,Tx::Uncertain,'expired');
        same($store->tryClaim($key,$hash,1000)->status,Claim::Uncertain,'persisted uncertain');
        $key=scope(); $claim=$store->tryClaim($key,$hash,60000); $store->tryComplete($key,$hash,$claim->ownerToken,response(),60000);
        same($executor->execute($key,$hash,forbidden(...),60000)->status,Tx::Replayed,'std to tx');
        $key=scope(); $executor->execute($key,$hash,fn($s)=>order($s,$key),60000);
        same($store->tryClaim($key,$hash,1000)->status,Claim::Completed,'tx to std');
    };
    $tests['restricted session and rollback conflict poison'] = function () use ($executor,$file,$hash) {
        $key=scope(); $retained=null;
        fails(function () use ($executor,$key,$hash,&$retained) {
            $executor->execute($key,$hash,function ($session) use ($key,&$retained) {
                $retained=$session; order($session,$key);
                try { $session->execute('INSERT OR ROLLBACK INTO unique_test VALUES (1)'); } catch (PDOException) {}
                fails(fn()=>$session->execute('INSERT INTO orders(scope_key_hash) VALUES (?)',[$key]),'poisoned session');
                return response();
            },60000);
        },'poisoned callback');
        same(rows($file,'orders',$key),0,'no autocommit leak');
        same(rows($file,'idempotencykit_records',$key),0,'claim rolled back');
        fails(fn()=>$retained->query('SELECT 1'),'retained session invalidated');
        foreach (['COMMIT','ROLLBACK','PRAGMA journal_mode=DELETE','ATTACH DATABASE ? AS other','SELECT 1; COMMIT'] as $sql) {
            $key=scope();
            fails(fn()=>$executor->execute($key,$hash,function ($session) use ($sql,$key) {
                order($session,$key); $session->execute($sql); return response();
            },60000),'restricted SQL',InvalidArgumentException::class);
            same(rows($file,'orders',$key),0,'control rollback');
        }
    };
    $tests['SIGKILL before commit rolls both writes back'] = function () use ($file,$hash,$executor) {
        $key=scope(); $worker=spawnWorker('before',$file,$key,$hash);
        try { signalWorker($worker); same(readWorker($worker),'pending','before'); }
        finally { finishWorker($worker,true); }
        same($executor->execute($key,$hash,fn($s)=>order($s,$key),60000)->status,Tx::Executed,'retry');
        same(rows($file,'orders',$key),1,'one order');
    };
    $tests['SIGKILL after commit preserves replay'] = function () use ($file,$hash,$executor) {
        $key=scope(); $worker=spawnWorker('after',$file,$key,$hash);
        try { signalWorker($worker); same(readWorker($worker),'executed','after'); }
        finally { finishWorker($worker,true); }
        same($executor->execute($key,$hash,forbidden(...),60000)->status,Tx::Replayed,'replay');
        same(rows($file,'orders',$key),1,'one order');
    };
    foreach ($tests as $name=>$test) { $test(); echo "PASS $name\n"; }
    echo count($tests)." PHP SQLite integration scenarios passed.\n";
} finally {
    unset($tests,$db,$store,$executor);
    foreach (glob($directory.'/*') as $path) unlink($path);
    rmdir($directory);
}
