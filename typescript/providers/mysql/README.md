# @idempotencykit/mysql

Development preview for Node 24+ (ES modules), MySQL 8.4 and MariaDB 11.4.
Apply `dist/sql/001_idempotencykit_records.sql` on the writable InnoDB primary.
Use authenticated caller scopes and authorize every replay.

```js
import { createPool } from "mysql2/promise";
import { MySqlIdempotencyStore, MySqlTransactionalExecutor, MySqlTransactionQueue } from "@idempotencykit/mysql";

const pool = createPool({ ...connectionOptions, connectionLimit: 8, waitForConnections: false });
const store = new MySqlIdempotencyStore(pool);
const executor = new MySqlTransactionalExecutor(pool, 1000, new MySqlTransactionQueue(8, 128, 3000));
```

For Standard mode pass the store to the HTTP integration. For atomic writes use
the executor's supplied connection for all business SQL. Never issue DDL, commit
or roll back inside callbacks. The optional queue applies to the executor only.
Use a dedicated pool under load. External effects need separate coordination.

The optional `@idempotencykit/mysql/nestjs` entry exports
MySqlTransactionalHttpModule and MySqlTransactionalHttpService. Install the
matching @idempotencykit/nestjs preview, NestJS 12 common and core, and use
Express with raw body capture. See [the integration guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/docs/MYSQL_MARIADB.md).
