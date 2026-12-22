# PHP HTTP v1

Create one HttpIntegration per protected endpoint with an IdempotencyStore for
Standard mode or a TransactionalIdempotencyExecutor for atomic business SQL.
Use a stable namespace and operation ID. Run authentication first. Supply the
server-verified principal and tenant, and an authorization callback that rechecks
current permissions on every request, including retries.

Pass the method, canonical path, decoded query pairs (preserve repeated names),
headers with repeated values preserved, and original JSON bytes to handle().
Reject duplicate keys before a proxy or server can discard duplicate fields.
Bound input at the transport layer and reject bodies over 65536 bytes.
Return a StoredHttpResponse from the handler without sending output. Emit the
returned status, content type, headers and bytes only after handle() returns.
Only Location, ETag and Content-Language survive capture. No streaming.

Standard callbacks take no arguments. Failed capture or completion can leave an
uncertain outcome requiring reconciliation. Set the lease above operation time.
Transactional callbacks receive the provider session. Use only that session for
business SQL. On ambiguous commit retry the same key against the primary.
External effects are outside the transaction.

Run composer install in php, then php php/tests/http.php from the repository root.
The loopback router in tests is synthetic CI authentication only. The shared
PostgreSQL wire tests run with ASP.NET Core and NestJS. Laravel is separate.
