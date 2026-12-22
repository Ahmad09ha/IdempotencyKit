<?php
declare(strict_types=1);

use IdempotencyKit\Core\IdempotencyClaimStatus as Claim;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Core\TransactionalExecutionStatus as Tx;
use IdempotencyKit\SqlServer\SqlServerIdempotencyStore;
use IdempotencyKit\SqlServer\SqlServerSupport;
use IdempotencyKit\SqlServer\SqlServerTransactionSession;
use IdempotencyKit\SqlServer\SqlServerTransactionalExecutor;

require __DIR__ . '/../sqlserver-tests/vendor/autoload.php';

function connection(string $schema = 'master'): PDO
{
    $host=getenv('IDEMPOTENCYKIT_TEST_SQLSERVER_HOST');
    $password=getenv('IDEMPOTENCYKIT_TEST_SQLSERVER_PASSWORD');
    if ($host!=='127.0.0.1' || !$password || !preg_match('/\A(?:master|ik_php_[a-f0-9]{16})\z/',$schema)) {
        throw new RuntimeException('Disposable local SQL Server test database required.');
    }
    return new PDO("sqlsrv:Server=$host,1433;Database=$schema;Encrypt=yes;TrustServerCertificate=yes;ConnectionPooling=0;ConnectRetryCount=0;LoginTimeout=5",
        'sa',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}

function check(mixed $actual, mixed $expected, string $name): void
{
    if ($actual !== $expected) throw new RuntimeException("Failed $name: " . var_export($actual, true));
}

function fails(callable $action, string $name, string $type = Throwable::class): void
{
    try {
        $action();
    } catch (Throwable $error) {
        if ($error instanceof $type) return;
        throw $error;
    }
    throw new RuntimeException("Expected failure: $name");
}

function newScope(): string
{
    return RequestIdentityHasher::computeScopeKey([
        'namespace' => 'php-tests', 'operationId' => 'orders.create.v1',
        'principalId' => 'user', 'clientKey' => bin2hex(random_bytes(16)),
    ]);
}

function hashFor(int $quantity = 2): string
{
    return RequestFingerprinter::compute(['method' => 'POST', 'operationId' => 'orders.create.v1',
        'path' => '/orders', 'bodyJson' => '{"quantity":' . $quantity . '}']);
}

function response(): StoredHttpResponse
{
    return new StoredHttpResponse(201, 'application/json; charset=utf-8',
        '{"id":1001,"label":"🧪"}', ['Location' => '/orders/1001']);
}

function order(SqlServerTransactionSession $pdo, string $scope): StoredHttpResponse
{
    $pdo->execute('INSERT INTO ik_test_orders(scope_key_hash) VALUES (?)', [$scope]);
    return response();
}

function countRows(PDO $pdo, string $table, string $scope): int
{
    // Only hard-coded test table names.
    if (!in_array($table, ['ik_test_orders', 'idempotencykit_records'], true)) throw new LogicException();
    return (int) SqlServerSupport::query($pdo, "SELECT count(*) FROM $table WHERE scope_key_hash = ?", [$scope])->fetchColumn();
}

function forbiddenCallback(): never
{
    throw new LogicException('Callback must not run.');
}

// Child processes use independent sessions, synchronized via stdin.
if (($argv[1] ?? '') === 'worker') {
    [$script, $worker, $mode, $schema, $scope, $fingerprint] = $argv;
    fgets(STDIN);
    if ($mode === 'claim') {
        $result = (new SqlServerIdempotencyStore(connection($schema)))->tryClaim($scope, $fingerprint, 60000);
        echo $result->status->value . "\n";
        exit;
    }
    $executor = new SqlServerTransactionalExecutor(fn() => connection($schema), 30000);
    $result = $executor->execute($scope, $fingerprint, function (SqlServerTransactionSession $pdo) use ($mode, $scope) {
        $result = order($pdo, $scope);
        if ($mode === 'pause-before') {
            echo "pending\n";
            fflush(STDOUT);
            if (fgets(STDIN) === false) throw new RuntimeException('Controller disconnected.');
        }
        return $result;
    }, 60000);
    echo $result->status->value . "\n";
    fflush(STDOUT);
    if ($mode === 'pause-after') fgets(STDIN);
    exit;
}

/** @return array{0:resource,1:array} */
function spawn(string $mode, string $schema, string $scope, string $fingerprint): array
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $mode, $schema, $scope, $fingerprint],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch test worker.');
    stream_set_timeout($pipes[1], 40);
    return [$process, $pipes];
}

function signal(array $worker): void
{
    if (fwrite($worker[1][0], "go\n") === false) throw new RuntimeException('Worker start failed.');
    fflush($worker[1][0]);
}

function readWorker(array $worker): string
{
    $line = fgets($worker[1][1]);
    if ($line === false) throw new RuntimeException('Worker did not emit expected output.');
    return trim($line);
}

function finish(array $worker, bool $kill = false): void
{
    if ($kill) proc_terminate($worker[0], 9);
    fclose($worker[1][0]);
    fclose($worker[1][1]);
    $errors = stream_get_contents($worker[1][2]);
    fclose($worker[1][2]);
    $code = proc_close($worker[0]);
    if (!$kill && $code !== 0) throw new RuntimeException("Worker failed ($code): $errors");
}

function parallel(string $mode, string $schema, string $scope, string $fingerprint, int $count): array
{
    $workers = [];
    try {
        for ($i = 0; $i < $count; $i++) $workers[] = spawn($mode, $schema, $scope, $fingerprint);
        foreach ($workers as $worker) signal($worker);
        $statuses = [];
        foreach ($workers as $i => $worker) {
            $statuses[] = readWorker($worker);
            unset($workers[$i]);
            finish($worker);
        }
        return array_count_values($statuses);
    } finally {
        foreach ($workers as $worker) finish($worker, true);
    }
}

$schema = 'ik_php_' . bin2hex(random_bytes(8));
$admin = null;
for ($i=0;$i<30;$i++) {
    try { $admin=connection(); break; } catch (PDOException $e) { if($i===29)throw $e; sleep(2); }
}
$admin->exec('CREATE DATABASE [' . $schema . ']');
$pdo = null;
$store = null;
try {
    $pdo = connection($schema);
    $sql = file_get_contents(__DIR__ . '/../../spec/sql/sqlserver/001_idempotencykit_records.sql');
    if ($sql === false) throw new RuntimeException('Missing shared migration.');
    $pdo->exec($sql);
    $pdo->exec('CREATE TABLE ik_test_orders (id bigint IDENTITY(1,1) PRIMARY KEY, scope_key_hash varchar(67) NOT NULL)');
    $store = new SqlServerIdempotencyStore($pdo);
    $executor = new SqlServerTransactionalExecutor(fn() => connection($schema));
    $hash = hashFor();
    $tests = [];
    $tests['claim, mismatch, fencing and byte-exact replay'] = function () use ($store, $hash) {
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 20000);
        check($claim->status, Claim::Acquired, 'acquire');
        check($store->tryClaim($scope, $hash, 20000)->status, Claim::InProgress, 'busy');
        check($store->tryClaim($scope, hashFor(3), 20000)->status, Claim::FingerprintMismatch, 'mismatch');
        check($store->tryComplete($scope, $hash, SqlServerSupport::newUuid(), response(), 60000), false, 'foreign token');
        check($store->tryComplete($scope, $hash, $claim->ownerToken, response(), 60000), true, 'complete');
        check($store->tryComplete($scope, $hash, $claim->ownerToken, response(), 60000), false, 'stale token');
        $replay = $store->tryClaim($scope, $hash, 20000);
        check($replay->status, Claim::Completed, 'replay');
        check($replay->response->body, response()->body, 'exact bytes');
        check($replay->response->headers, ['location' => '/orders/1001'], 'normalized headers');
        check($replay->response->statusCode, 201, 'status');
    };
    $tests['32 concurrent claims have one owner'] = function () use ($schema, $pdo, $hash) {
        $scope = newScope();
        $counts = parallel('claim', $schema, $scope, $hash, 32);
        check($counts['acquired'] ?? 0, 1, 'owner count');
        check($counts['in_progress'] ?? 0, 31, 'busy count');
        check(countRows($pdo, 'idempotencykit_records', $scope), 1, 'one row');
    };
    $tests['expired lease is uncertain and cannot finish'] = function () use ($store, $pdo, $hash) {
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 60000);
        SqlServerSupport::query($pdo, "UPDATE idempotencykit_records SET lease_expires_at = DATEADD(second,-1,SYSUTCDATETIME()) WHERE scope_key_hash = ?", [$scope]);
        check($store->tryClaim($scope, $hash, 1000)->status, Claim::Uncertain, 'expired');
        check($store->tryClaim($scope, $hash, 1000)->status, Claim::Uncertain, 'no takeover');
        check($store->tryExtendLease($scope, $claim->ownerToken, 1000), false, 'stale extend');
        check($store->tryComplete($scope, $hash, $claim->ownerToken, response(), 1000), false, 'stale complete');
    };
    $tests['lease extension and explicit uncertain fencing'] = function () use ($store, $hash) {
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 5000);
        check($store->tryExtendLease($scope, SqlServerSupport::newUuid(), 10000), false, 'foreign extend');
        check($store->tryExtendLease($scope, $claim->ownerToken, 10000), true, 'extend');
        check($store->tryMarkUncertain($scope, $hash, SqlServerSupport::newUuid()), false, 'foreign uncertain');
        check($store->tryMarkUncertain($scope, $hash, $claim->ownerToken), true, 'mark uncertain');
        check($store->tryClaim($scope, $hash, 1000)->status, Claim::Uncertain, 'uncertain persisted');
    };
    $badResponses = [
        new StoredHttpResponse(201, 'application/json', '{}', ['Set-Cookie' => 'secret']),
        new StoredHttpResponse(201, "application/json\r\n", '{}'),
        new StoredHttpResponse(201, 'application/json', str_repeat(' ', 262145)),
        new StoredHttpResponse(204, 'application/json', '{}'),
        new StoredHttpResponse(201, 'application/json', "\"\xff\""),
        new StoredHttpResponse(201, 'application/json', '{}', ['ETag' => '1', 'etag' => '2']),
        new StoredHttpResponse(201, 'application/json', '{'),
    ];
    $tests['unsafe responses fail before storage'] = function () use ($store, $hash, $badResponses) {
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 60000);
        foreach ($badResponses as $bad) {
            fails(fn() => $store->tryComplete($scope, $hash, $claim->ownerToken, $bad, 1000), 'invalid response', InvalidArgumentException::class);
        }
        check($store->tryComplete($scope, $hash, $claim->ownerToken, response(), 60000), true, 'valid after bad');
    };
    $tests['purge only expired completed records'] = function () use ($store, $pdo, $hash) {
        $completed = newScope(); $uncertain = newScope(); $processing = newScope();
        $c = $store->tryClaim($completed, $hash, 60000);
        check($store->tryComplete($completed, $hash, $c->ownerToken, response(), 60000), true, 'complete before purge');
        SqlServerSupport::query($pdo, "UPDATE idempotencykit_records SET completed_at = DATEADD(second,-2,SYSUTCDATETIME()), expires_at = DATEADD(second,-1,SYSUTCDATETIME()) WHERE scope_key_hash = ?", [$completed]);
        $u = $store->tryClaim($uncertain, $hash, 60000);
        $store->tryMarkUncertain($uncertain, $hash, $u->ownerToken);
        $store->tryClaim($processing, $hash, 60000);
        check($store->purgeExpiredCompleted(1000) >= 1, true, 'purge count');
        check(countRows($pdo, 'idempotencykit_records', $completed), 0, 'expired deleted');
        check(countRows($pdo, 'idempotencykit_records', $uncertain), 1, 'uncertain retained');
        check(countRows($pdo, 'idempotencykit_records', $processing), 1, 'processing retained');
        check($store->tryClaim($completed, $hash, 1000)->status, Claim::Acquired, 'reacquire after retention');
    };
    $tests['transaction commits and replays atomically'] = function () use ($executor, $pdo, $hash) {
        $scope = newScope();
        $result = $executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000);
        check($result->status, Tx::Executed, 'executed');
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'committed business');
        check(countRows($pdo, 'idempotencykit_records', $scope), 1, 'committed response');
        $replay = $executor->execute($scope, $hash, forbiddenCallback(...), 60000);
        check($replay->status, Tx::Replayed, 'replayed');
        check($replay->response->body, $result->response->body, 'replay bytes');
        check($executor->execute($scope, hashFor(3), forbiddenCallback(...), 60000)->status, Tx::FingerprintMismatch, 'mismatch');
    };
    $tests['callback failure rolls back both writes'] = function () use ($executor, $pdo, $hash) {
        $scope = newScope();
        fails(fn() => $executor->execute($scope, $hash, function (SqlServerTransactionSession $session) use ($scope) {
            order($session, $scope);
            throw new RuntimeException('business failure');
        }, 60000), 'callback failure', RuntimeException::class);
        check(countRows($pdo, 'ik_test_orders', $scope), 0, 'business rollback');
        check(countRows($pdo, 'idempotencykit_records', $scope), 0, 'claim rollback');
        check($executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000)->status, Tx::Executed, 'retry');
    };
    $tests['invalid response rolls back and corrupted replay fails closed'] = function () use ($executor, $pdo, $store, $hash, $badResponses) {
        foreach ($badResponses as $bad) {
            $scope = newScope();
            fails(fn() => $executor->execute($scope, $hash, function (SqlServerTransactionSession $session) use ($scope, $bad) {
                order($session, $scope);
                return $bad;
            }, 60000), 'invalid transaction response', InvalidArgumentException::class);
            check(countRows($pdo, 'ik_test_orders', $scope), 0, 'bad response rollback');
            check(countRows($pdo, 'idempotencykit_records', $scope), 0, 'bad response claim rollback');
        }
        $scope = newScope();
        $executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000);
        $pdoStatement = SqlServerSupport::query($pdo, "UPDATE idempotencykit_records SET response_headers = '{\"set-cookie\":\"secret\"}' WHERE scope_key_hash = ?", [$scope]);
        fails(fn() => $executor->execute($scope, $hash, forbiddenCallback(...), 60000), 'corrupt tx replay', InvalidArgumentException::class);
        fails(fn() => $store->tryClaim($scope, $hash, 1000), 'corrupt std replay', InvalidArgumentException::class);
    };
    $tests['24 concurrent transactions execute once'] = function () use ($schema, $pdo, $hash) {
        $scope = newScope();
        $counts = parallel('transaction', $schema, $scope, $hash, 24);
        check($counts['executed'] ?? 0, 1, 'executed count');
        check($counts['replayed'] ?? 0, 23, 'replayed count');
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'one domain write');
    };
    $tests['same-key application lock timeout safe'] = function () use ($schema, $pdo, $hash) {
        $scope = newScope();
        $worker = spawn('pause-before', $schema, $scope, $hash);
        $done = false;
        try {
            signal($worker);
            check(readWorker($worker), 'pending', 'worker pending');
                $contender = new SqlServerTransactionalExecutor(fn() => connection($schema), 50);
            check($contender->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::InProgress, 'lock timeout');
            signal($worker);
            check(readWorker($worker), 'executed', 'owner committed');
            $done = true;
        } finally {
            finish($worker, !$done);
        }
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'one order');
    };
    $tests['Standard and Transactional interoperate'] = function () use ($store, $executor, $pdo, $hash) {
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 60000);
        check($executor->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::InProgress, 'standard processing');
        SqlServerSupport::query($pdo, "UPDATE idempotencykit_records SET lease_expires_at = DATEADD(second,-1,SYSUTCDATETIME()) WHERE scope_key_hash = ?", [$scope]);
        check($executor->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::Uncertain, 'expired standard');
        $store->tryMarkUncertain($scope, $hash, $claim->ownerToken);
        check($executor->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::Uncertain, 'uncertain standard');
        $scope = newScope();
        $claim = $store->tryClaim($scope, $hash, 60000);
        $store->tryComplete($scope, $hash, $claim->ownerToken, response(), 60000);
        check($executor->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::Replayed, 'standard -> tx');
        $scope = newScope();
        $executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000);
        check($store->tryClaim($scope, $hash, 1000)->status, Claim::Completed, 'tx -> standard');
    };
    $tests['backend termination before commit rolls back'] = function () use ($executor, $pdo, $hash) {
        $scope = newScope(); $calls = 0;
        fails(function () use ($executor, $scope, $hash, $pdo, &$calls) {
            $executor->execute($scope, $hash, function (SqlServerTransactionSession $session) use ($pdo, $scope, &$calls) {
            $calls++;
            $result = order($session, $scope);
            $pid = (int) $session->query('SELECT @@SPID AS session_id')[0]['session_id'];
            if ($pid < 51) throw new LogicException('Expected test user session.');
            $pdo->exec('KILL '. $pid);
            return $result;
            }, 60000);
        }, 'connection terminated');
        check($calls, 1, 'no automatic callback retry');
        // No callback automatic retry. Resolve through same scoped key on new session.
        check(countRows($pdo, 'ik_test_orders', $scope), 0, 'terminated business invisible');
        check($executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000)->status, Tx::Executed, 'safe retry');
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'one order after retry');
    };
    $tests['SIGKILL before commit rolls back, retry executes'] = function () use ($schema, $executor, $pdo, $hash) {
        $scope = newScope();
        $worker = spawn('pause-before', $schema, $scope, $hash);
        try {
            signal($worker);
            check(readWorker($worker), 'pending', 'before commit');
        } finally {
            finish($worker, true);
        }
        check($executor->execute($scope, $hash, fn(SqlServerTransactionSession $session) => order($session, $scope), 60000)->status, Tx::Executed, 'retry after kill');
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'one order');
    };
    $tests['SIGKILL after commit replays without callback'] = function () use ($schema, $executor, $pdo, $hash) {
        $scope = newScope();
        $worker = spawn('pause-after', $schema, $scope, $hash);
        try {
            signal($worker);
            check(readWorker($worker), 'executed', 'after commit');
        } finally {
            finish($worker, true);
        }
        check($executor->execute($scope, $hash, forbiddenCallback(...), 60000)->status, Tx::Replayed, 'replay after kill');
        check(countRows($pdo, 'ik_test_orders', $scope), 1, 'one order');
    };
    $tests['invalid parameters and ambient transaction rejected'] = function () use ($store, $executor, $pdo, $hash) {
        fails(fn() => $store->tryClaim('bad', $hash, 1), 'bad hash', InvalidArgumentException::class);
        fails(fn() => $store->tryClaim(newScope(), $hash, 0), 'bad lease', InvalidArgumentException::class);
        fails(fn() => $executor->execute(newScope(), $hash, forbiddenCallback(...), 0), 'bad retention', InvalidArgumentException::class);
        $pdo->beginTransaction();
        try {
            fails(fn() => $store->tryClaim(newScope(), $hash, 1000), 'ambient standard tx', InvalidArgumentException::class);
            $bad = new SqlServerTransactionalExecutor(fn() => $pdo);
            fails(fn() => $bad->execute(newScope(), $hash, forbiddenCallback(...), 1000), 'ambient transactional tx', InvalidArgumentException::class);
        } finally {
            $pdo->rollBack();
        }
    };
    $tests['shared key application lock and unrelated key progress'] = function () use ($schema,$hash) {
        $key=newScope();
        $holder=connection($schema);
        $holder->beginTransaction();
        try {
            // Independent raw SQL: exact shared .NET/TypeScript lock resource.
            $st=$holder->prepare("DECLARE @code int; EXEC @code=sys.sp_getapplock @Resource=?, @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=100, @DbPrincipal='public'; SELECT @code");
            $st->execute(['IdempotencyKit:v1:'.$key]);
            while ($st->columnCount()===0 && $st->nextRowset()) {}
            $code=$st->fetchColumn();
            check($code!==false && (int)$code>=0,true,'independent lock');
            $st->closeCursor();
            $other=new SqlServerIdempotencyStore(connection($schema),150);
            check($other->tryClaim($key,$hash,60000)->status,Claim::InProgress,'same key lock timeout');
            check($other->tryClaim(newScope(),$hash,60000)->status,Claim::Acquired,'different key progresses');
        } finally { $holder->rollBack(); }
    };
    $tests['caught SQL failure cannot commit partial work'] = function () use ($executor,$pdo,$hash) {
        $scope=newScope();
        fails(fn()=> $executor->execute($scope,$hash,function(SqlServerTransactionSession $session) use($scope){
            order($session,$scope);
            try { $session->execute("INSERT INTO ik_test_orders(scope_key_hash) VALUES(NULL)"); }
            catch(PDOException) {}
            fails(fn()=>order($session,$scope),'poisoned session rejects further writes',RuntimeException::class);
            return response();
        },60000),'doomed transaction');
        check(countRows($pdo,'ik_test_orders',$scope),0,'no partial business commit');
        check(countRows($pdo,'idempotencykit_records',$scope),0,'no partial reservation');
    };
    $tests['maximum body round trips without truncation'] = function () use ($store,$hash) {
        $key=newScope();
        $claim=$store->tryClaim($key,$hash,60000);
        $body='"'.str_repeat('x',262142).'"';
        $response=new StoredHttpResponse(201,'application/json',$body,['etag'=>'"v1"']);
        check($store->tryComplete($key,$hash,$claim->ownerToken,$response,31536000000),true,'maximum complete');
        check($store->tryClaim($key,$hash,60000)->response->body,$body,'maximum exact bytes');
    };
    foreach ($tests as $name => $test) {
        $test();
        echo "PASS $name\n";
    }
    echo count($tests) . " PHP SQL Server integration scenarios passed.\n";
} finally {
    unset($tests, $store, $pdo);
    $admin->exec('ALTER DATABASE ['.$schema.'] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
    $admin->exec('DROP DATABASE ['.$schema.']');
}
