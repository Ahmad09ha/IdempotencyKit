<?php
declare(strict_types=1);

use IdempotencyKit\Postgres\PostgresTransactionalExecutor;
use IdempotencyKit\SqlServer\SqlServerTransactionalExecutor;

if (getenv('IK_HTTP_LAB') !== '1') throw new RuntimeException('Isolated CI only.');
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
