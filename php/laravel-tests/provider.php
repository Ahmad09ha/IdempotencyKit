<?php
declare(strict_types=1);

use IdempotencyKit\Postgres\PostgresTransactionalExecutor;
use IdempotencyKit\SqlServer\SqlServerTransactionalExecutor;

if (getenv('IK_HTTP_LAB') !== '1') throw new RuntimeException('Isolated CI only.');
if (getenv('IDEMPOTENCYKIT_INTEROP_PROVIDER') === 'mysql') {
    if (getenv('IK_MYSQL_LAB') !== '1') throw new RuntimeException('MySQL lab only.');
    $connect = static fn() => new PDO('mysql:host=127.0.0.1;dbname=ik_lab;charset=utf8mb4',
        'ik', 'ik_tests_only', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
    $executor = new \IdempotencyKit\MySql\MySqlTransactionalExecutor($connect, 1000);
} elseif (getenv('IDEMPOTENCYKIT_INTEROP_PROVIDER') === 'sqlserver') {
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
