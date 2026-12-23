# IdempotencyKit for .NET

MIT-licensed project source; see the `LICENSE` in this package. Third-party dependencies retain their own license terms.

Preview packages target .NET 10. IdempotencyKit helps write APIs recognize a retry and replay a recorded HTTP response without repeating a committed business write **when that write and its response share one supported database transaction**.

- Core and ASP.NET Core Standard mode: scoped request keys, fingerprints, leases and HTTP response replay. A crash can leave the business outcome uncertain.
- PostgreSQL, SQL Server 2022, MySQL 8.4, MariaDB 11.4 and single-host local SQLite: provider-specific store, explicit transaction executor, ASP.NET Core endpoint and EF Core bridge.
- MySQL and MariaDB use the same MySql packages. Choose a compatible EF Core 10 driver that uses MySqlConnector for the EF adapter. See [InnoDB setup](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/docs/MYSQL_MARIADB.md).
- No exactly-once guarantee for external HTTP calls, emails, payments, or writes outside the supplied transaction.

See the [getting started guide](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/docs/GETTING_STARTED.md), [guarantees](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/spec/GUARANTEES.md), and [test evidence](https://github.com/Ahmad09ha/IdempotencyKit/blob/main/docs/VERIFICATION.md). Database core packages include the versioned SQL migration under `sql/`; apply it as part of deployment, not per request.

## Preview and third-party dependencies

This is an experimental preview, not a production-certified or independently security-assessed release. Review the deployment and recovery constraints before use.

The MIT license covers IdempotencyKit's own code, not external packages. NuGet resolves external dependencies as separate packages from the consumer's configured sources. In particular, the SQL Server dependency graph includes Microsoft.Data.SqlClient.SNI.runtime (6.0.3 in the reviewed graph) and Microsoft.Identity.Client.NativeInterop (0.20.6 in the reviewed graph), which have Microsoft-specific license terms rather than MIT. See their [SNI runtime license](https://www.nuget.org/packages/Microsoft.Data.SqlClient.SNI.runtime/6.0.3/License) and [NativeInterop license](https://www.nuget.org/packages/Microsoft.Identity.Client.NativeInterop/0.20.6/License). These binaries are not included in IdempotencyKit's NuGet archives. Consumers are responsible for checking the licenses of the exact dependency versions they resolve, including any redistribution, notices, privacy and export requirements. Do not assume this notice grants rights to third-party software.
