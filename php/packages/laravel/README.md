# idempotencykit/laravel

Protect authenticated Laravel routes with middleware and use Eloquent within the provider transaction.

[Packagist catalog](https://packagist.org/packages/idempotencykit/) · [Source and issues](https://github.com/Ahmad09ha/IdempotencyKit) · [PHP guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md)

## Install

Use PHP 8.3+ with mbstring. Pin each beta dependency explicitly in the consuming project. Replace sqlite with your chosen provider if needed.

```sh
composer require idempotencykit/core:0.1.0-beta.1 idempotencykit/http:0.1.0-beta.1 idempotencykit/laravel:0.1.0-beta.1 idempotencykit/sqlite:0.1.0-beta.1
```

## Integration

Laravel 12 and 13 on 64-bit PHP 8.3+. The example below uses SQLite.
Initialize the database once before handling requests. For SQLite see the initialization step below. Composer discovery registers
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
`IdempotencyKit\Laravel\IdempotencyMiddleware`). The native PostgreSQL and MySQL executors supply PDO.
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

## Eloquent in a transactional controller

Initialize the SQLite file once via `IdempotencyKit\Sqlite\SqliteDatabase::initialize(database_path('orders.sqlite'))`. Create the business tables in this same file. Replace the native executor binding above with the Eloquent wrapper in your application service provider:

```php
use IdempotencyKit\Core\TransactionalIdempotencyExecutor;
use IdempotencyKit\Laravel\Eloquent\EloquentTransactionalExecutor;
use IdempotencyKit\Sqlite\SqliteTransactionalExecutor;

$this->app->bind(TransactionalIdempotencyExecutor::class, fn() =>
    new EloquentTransactionalExecutor(
        new SqliteTransactionalExecutor(database_path('orders.sqlite'))
    )
);
```

Define `Order` as a subclass of `IdempotencyKit\Laravel\Eloquent\TransactionalModel` with a fillable quantity and the correct table and timestamp settings. Inside the authorized transactional handler, after validating the quantity:

```php
$session = $request->attributes->get(\IdempotencyKit\Laravel\IdempotencyMiddleware::SESSION);
$order = $session->model(Order::class, ['quantity' => $quantity]);
if (!$order->save()) {
    throw new \RuntimeException('Order was not saved');
}
return response()->json(['id' => $order->id], 201);
```

Keep all model access inside the callback. See the [executable Eloquent tests](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/laravel-tests/eloquent.php) for rollback and connection checks.
