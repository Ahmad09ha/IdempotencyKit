# Laravel integration v1

Development source for Laravel 12 and 13 on 64-bit PHP 8.3+. Use local Composer
path repositories for core, http, laravel and the desired storage provider.
Apply the provider migration first. Composer discovery registers
`IdempotencyKit\Laravel\IdempotencyServiceProvider` and the `idempotency` alias.
Run `php artisan vendor:publish --tag=idempotencykit-config` to customize the
configuration. Set IDEMPOTENCYKIT_NAMESPACE to a stable service namespace.
The lease defaults to 30 seconds and retention to 24 hours. Set the lease above
the worst-case handler duration. Schedule completed-record cleanup separately.

## Bindings and authorization

Bind IdempotencyKit's IdempotencyStore for Standard routes and
TransactionalIdempotencyExecutor for Transactional routes in your app provider.
For example, after initializing a dedicated local SQLite file in WAL mode:

```php
use IdempotencyKit\Core\{IdempotencyStore, TransactionalIdempotencyExecutor};
use IdempotencyKit\Sqlite\{SqliteIdempotencyStore, SqliteTransactionalExecutor};

$this->app->bind(IdempotencyStore::class,
    fn() => new SqliteIdempotencyStore(database_path('orders.sqlite')));
$this->app->bind(TransactionalIdempotencyExecutor::class,
    fn() => new SqliteTransactionalExecutor(database_path('orders.sqlite')));
```

Run the app's authentication middleware first. Use one stable operation ID and a
defined Gate ability. Gate receives the authenticated user and the current
Request. Check current access to all resources that the response could reveal.
For tenant-aware routes set tenant_resolver to an invokable class name returning
a verified tenant ID from the authenticated user and server-side context.
A configured resolver returning null fails closed. The default null setting
is for a single tenant. Never derive identity from caller-controlled headers.

```php
Route::post('/orders', CreateOrder::class)
    ->middleware(['auth:api', 'idempotency:orders.create.v1,orders.create,transactional']);
Route::post('/quotes', CreateQuote::class)
    ->middleware(['auth:api', 'idempotency:quotes.create.v1,quotes.create,standard']);
```

Transactional controllers must perform all protected SQL using the object from
`$request->attributes->get(IdempotencyMiddleware::SESSION)` (import
`IdempotencyKit\Laravel\IdempotencyMiddleware`). PostgreSQL supplies PDO.
SQLite and SQL Server supply scoped session objects. Ordinary Eloquent calls
on a separate connection and external services are outside this transaction.
Exceptions and unsupported responses roll back transactional SQL. Retry
ambiguous outcomes with the same key. Standard mode can leave effects committed
independently and marks failed operations uncertain for reconciliation.

Return buffered JSON 2xx responses (excluding 204, 205 and 206), max 256 KiB.
Location, ETag and Content-Language are retained. Set cookies or transport
headers outside the middleware. Limit request bodies to 64 KiB at ingress,
reject duplicate key headers before any proxy merges or drops them, and use
the same path and query semantics in all runtimes. Repeated query pairs are
sorted by the v1 contract. Avoid order-sensitive duplicate parameters.
Use stateless routes. Streaming and direct output are unsupported.

CI uses isolated Composer dependencies and synthetic loopback authentication.
It exercises the Laravel router, guard and Gate, file-backed SQLite, and real
HTTP traffic against the shared PostgreSQL and SQL Server fixtures. Do not deploy the test router.
