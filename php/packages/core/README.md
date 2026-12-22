# idempotencykit/core

Framework-independent PHP 8.3+ core (development source, not published).
Requires mbstring and no third-party Composer runtime dependencies.
Implements IK-CJSON/1 scope and request hashing, record states, binary-safe
response and result contracts, provider interfaces, and bounded local telemetry.

See the [workspace documentation](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/php/README.md) for examples and tests.
Hashing is not itself a storage claim, HTTP replay, or transaction guarantee.
