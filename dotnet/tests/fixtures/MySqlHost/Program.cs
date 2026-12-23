using System.Text;
using System.Text.Json;
using IdempotencyKit.Core;
using IdempotencyKit.MySql;
using MySqlConnector;

if (Environment.GetEnvironmentVariable("IK_MYSQL_LAB") != "1") throw new InvalidOperationException();
await using var source = new MySqlDataSourceBuilder(
    "Server=127.0.0.1;Database=ik_lab;User ID=ik;Password=ik_tests_only;SslMode=None").Build();
var store = new MySqlIdempotencyStore(source);
var executor = new MySqlTransactionalExecutor(source, TimeSpan.FromSeconds(1));
string mode = args[0], key = args[1], fp = args[2];
var owner = args.Length > 3 ? Guid.Parse(args[3]) : Guid.Empty;
var ttl = TimeSpan.FromMinutes(5);
var response = new StoredHttpResponse(201, "application/json", Encoding.UTF8.GetBytes("{ \"ok\":\"تم\" }"),
    new Dictionary<string,string>{{"location","/orders/1"}});
int calls = 0;
void Report(object status, StoredHttpResponse? r = null, Guid? token = null)
{
    Console.WriteLine(JsonSerializer.Serialize(new {
        status = status.ToString(), token, calls, body = r == null ? null : Encoding.UTF8.GetString(r.Body),
        location = r?.Headers["location"], code = r?.StatusCode
    }));
}

switch (mode)
{
    case "claim":
        var c = await store.TryClaimAsync(key, fp, ttl);
        Report(c.Status, c.Response, c.OwnerToken);
        break;
    case "complete": Report(await store.TryCompleteAsync(key, fp, owner, response, ttl)); break;
    case "extend": Report(await store.TryExtendLeaseAsync(key, owner, ttl)); break;
    case "uncertain": Report(await store.TryMarkUncertainAsync(key, fp, owner)); break;
    case "purge": Report(await store.PurgeExpiredCompletedAsync(1)); break;
    default:
        var result = await executor.ExecuteAsync(key, fp, async (db, tx, ct) =>
        {
            calls++;
            await using var cmd = new MySqlCommand("INSERT INTO ik_orders(k) VALUES (@k)", db, tx);
            cmd.Parameters.AddWithValue("k", key);
            await cmd.ExecuteNonQueryAsync(ct);
            if (mode == "abort") throw new InvalidOperationException("injected abort");
            return mode == "invalid" ? response with { StatusCode = 204 } : response;
        }, ttl);
        Report(result.Status, result.Response);
        break;
}
