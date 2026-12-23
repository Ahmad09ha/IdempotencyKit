# IdempotencyKit

Make retries safe for write APIs in **ASP.NET Core, NestJS and PHP/Laravel**.

An order is committed, but the connection drops before the client receives `201 Created`. When the client retries with the same key, IdempotencyKit can return the recorded response for the original order. For writes that must survive a crash between the database commit and the HTTP response, use **Transactional mode**.

[Quick start](docs/QUICK_START.md) · [Run the Orders demo](docs/GETTING_STARTED.md) · [شرح بالعربي](docs/WALKTHROUGH_AR.md) · [Guarantees](spec/GUARANTEES.md) · [MIT](LICENSE)

**PHP release** · All seven [Composer packages](https://packagist.org/packages/idempotencykit/) are available at `v0.1.0-beta.1`. Start with the [PHP install commands](php/README.md#install-with-composer) or the [Laravel guide](php/packages/laravel/README.md).

## Pick your stack

| Application | Start here | Storage |
| --- | --- | --- |
| ASP.NET Core 10, Minimal APIs, MVC or EF Core | [.NET guide](dotnet/README.md) · [NuGet](https://www.nuget.org/packages/IdempotencyKit.Core) | PostgreSQL, SQL Server, SQLite, MySQL, MariaDB |
| NestJS 12 on Express, Node 24 | [TypeScript workspace](typescript/README.md) · [Orders app](typescript/apps/orders-api) | Same five engines |
| PHP 8.3+ with PDO | [Composer guide](php/README.md) · [Packagist](https://packagist.org/packages/idempotencykit/) | Same five engines |
| Laravel 12 or 13 with Eloquent | [Middleware, Gate and transactions](php/packages/laravel/README.md) | Same five engines |

MySQL and MariaDB share the InnoDB provider. SQLite requires a local file on one host. Choose a single storage provider per operation. Check the registry for the version you install. The source tree can include integrations ahead of a registry release.

## Try a retry

Start either [Orders demo](docs/GETTING_STARTED.md) from a clone. Run the command twice against the **same** demo. For NestJS replace port `5050` with `3000`.

~~~bash
curl -i http://127.0.0.1:5050/orders \
  -H 'Authorization: Bearer orders-demo' \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: order-demo-1' \
  -d '{"productId":42,"quantity":2}'
~~~

Expect two `201` responses with the same body and `Location`, and one new order. Keep the key and change the quantity to see `422`. Generate a fresh key for a genuinely new order. The sample token is local to the demos.

## Choose the guarantee

| Mode | Where to use it | Failure boundary |
| --- | --- | --- |
| **Standard** | Protect an existing handler with middleware or a decorator. The store claims the scoped key and captures the response. | A crash after the side effect and before recording the response can leave an uncertain outcome. Reconcile before retrying the effect. |
| **Transactional** | Write business data and the response through the transaction supplied by the provider. | They commit or roll back together. A retry can replay the committed response even after a process crash. |

A transaction covers only work on its supplied connection and session. Use a payment provider's own idempotency key for external charges and an outbox with deduplication for messages. Keep database uniqueness constraints for business rules that must also hold across different keys.

## HTTP behavior

Clients send an `Idempotency-Key` header for protected write operations; they **reuse the same key for retries of the same logical operation** and use a **new key** for a new intended operation.

| Situation | Response |
| --- | --- |
| New valid scoped key | Execute once as permitted and persist the supported result |
| Completed key + same request fingerprint | Replay previously stored status/body and allowlisted headers |
| Same key + different fingerprint | `422 Unprocessable Content` |
| Same key + currently in-progress operation | `409 Conflict` while processing. Respect `Retry-After` |
| Missing or malformed key on an endpoint requiring it | `400 Bad Request` |
| Required idempotency storage unavailable | `503 Service Unavailable` (fail closed) |
| Expired lease with unproven business outcome in Standard mode | `409 Conflict` for an uncertain outcome. Reconcile before repeating the effect |

The lookup identity must include the **service namespace, stable operation ID, authenticated principal/tenant scope, and client-provided key**, not the client key alone. Request fingerprints must consistently cover relevant method, route, query, body, and API-version information. Authentication and authorization must happen before replaying cached data.

See [HTTP Contract](spec/HTTP_CONTRACT.md) for the protocol, response handling, and open implementation decisions.


## Standard mode in your application

**ASP.NET Core:** register `IIdempotencyStore` backed by `PostgresIdempotencyStore`, a trusted `ResolveCaller` function, and the middleware after authentication/authorization:

~~~csharp
builder.Services.AddIdempotencyKit(options =>
{
    options.Namespace = "orders-api";
    options.ResolveCaller = ctx => new IdempotencyCallerScope(
        ctx.User.FindFirst(System.Security.Claims.ClaimTypes.NameIdentifier)!.Value,
        ctx.User.FindFirst("tenant_id")?.Value);
});

app.UseRouting();
app.UseAuthentication();
app.UseAuthorization();
app.UseIdempotencyKit();

app.MapPost("/orders", CreateOrder)
   .RequireAuthorization()
   .WithIdempotency("orders.create.v1");
~~~

MVC controllers use `[Idempotent("orders.create.v1")]` on authorized actions. **Implementation note:** .NET uses endpoint metadata plus **middleware before model binding**, not a pure endpoint filter, so it can fingerprint the original JSON.

**NestJS (Express):** register `IdempotencyKitModule.forRoot(...)` with the store and a trusted guard-based `resolveCaller`, then:

~~~typescript
const app = await NestFactory.create(AppModule, { rawBody: true });

// On a controller protected with your real authentication guard:
@Post()
@Idempotent("orders.create.v1")
create(@Body() dto: CreateOrderDto) {
  return this.orders.create(dto);
}
~~~

The snippets show actual API names but omit the consuming app's authentication, DI and business-service setup. See the [provider matrix](docs/QUICK_START.md) for storage setup. For complete registration, integration tests, limits and recovery guarantees, see [HTTP Standard Mode v1](docs/HTTP_STANDARD_V1.md).

**Laravel:** after binding the store and defining the Gate ability, add the middleware after authentication.

~~~php
Route::post('/quotes', CreateQuote::class)
    ->middleware(['auth:api', 'idempotency:quotes.create.v1,quotes.create,standard']);
~~~

For atomic writes follow the [Laravel transaction guide](php/packages/laravel/README.md). Use the supplied session throughout the handler.

## Sharing retries across runtimes

A retry can reach another runtime when both implementations use the same authoritative database and schema, service namespace, operation ID, authenticated principal and tenant, key, and request fingerprint contract. Keep authorization checks on every attempt. The standalone demos use separate files by default.

## Reference and operations

[Implementation and test notes](docs/IMPLEMENTATION_NOTES.md) · [Roadmap](docs/ROADMAP.md)

- [Provider setup](docs/QUICK_START.md) · [MySQL and MariaDB](docs/MYSQL_MARIADB.md) · [PHP packages](php/README.md)
- [Shared specification](spec/) · [Fingerprint rules](spec/IDENTITY_AND_FINGERPRINT.md) · [Failure scenarios](spec/FAILURE_MATRIX.md)
- [Retention and recovery](docs/OPERATIONS.md) · [Test evidence](docs/VERIFICATION.md) · [Architecture](docs/ARCHITECTURE.md)
- [Build .NET](dotnet/README.md) · [Build TypeScript](typescript/README.md) · [Run PHP tests](php/README.md) · [Release process](docs/RELEASING.md)

## Relationship with ReliableFlow

[**ReliableFlow**](https://github.com/Ahmad09ha/ReliableFlow) addresses reliable **asynchronous event publication/consumption** with an outbox/inbox pattern. IdempotencyKit addresses **incoming HTTP commands**. They complement rather than replace one another.

A future .NET sample may demonstrate one transaction containing **order creation + idempotency completion + ReliableFlow outbox event**, followed by inbox-protected event consumption. This requires deliberate shared transaction ownership and is **not implemented**.

## Boundaries and non-goals

- No claim of network-level or arbitrary external-side-effect “exactly once.”
- Use buffered JSON writes. Streaming, SSE, large files and manual response writing fall outside this contract.
- Transactional mode covers supported business mutations executed in the **same durable database transaction**.
- Key deduplication is not a substitute for domain-level uniqueness, authentication, authorization, or payment-provider idempotency keys.
- Redis, other database engines, response encryption, full performance benchmarks and a production security audit remain future work. See the [test matrix](docs/VERIFICATION.md) for coverage by provider.
- **License: [MIT](LICENSE).** Free for commercial and personal use, modification and redistribution, with retention of the copyright and permission notices. Third-party dependencies keep their own terms.

## Design references

- [IETF HTTP Idempotency-Key Header draft](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/) (draft status; details may evolve)
- [RFC 8785: JSON Canonicalization Scheme](https://www.rfc-editor.org/rfc/rfc8785)
- [RFC 9457: Problem Details for HTTP APIs](https://www.rfc-editor.org/rfc/rfc9457)
- [Stripe: Idempotent requests](https://docs.stripe.com/api/idempotent_requests)
- [ReliableFlow](https://github.com/Ahmad09ha/ReliableFlow)

