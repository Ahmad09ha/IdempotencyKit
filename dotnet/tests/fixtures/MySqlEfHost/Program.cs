using System.Security.Cryptography;
using System.Text.Json;
using IdempotencyKit.Core;
using IdempotencyKit.EntityFrameworkCore.MySql;
using IdempotencyKit.MySql;
using Microsoft.EntityFrameworkCore;
using MySqlConnector;

if (Environment.GetEnvironmentVariable("IK_MYSQL_LAB") != "1") return 2;
const string cs = "Server=127.0.0.1;Database=ik_lab;User ID=ik;Password=ik_tests_only;SslMode=None;AllowUserVariables=True;UseAffectedRows=False";
await using var source = new MySqlDataSourceBuilder(cs).Build();
await using var inspector = await source.OpenConnectionAsync();
var version = ServerVersion.AutoDetect(cs);
Console.WriteLine($"EF Core {typeof(DbContext).Assembly.GetName().Version} on {version}");
await using (var setup = new MySqlCommand(
    "CREATE TABLE ik_ef_orders (Id BIGINT PRIMARY KEY AUTO_INCREMENT, ScopeHash VARCHAR(67) NOT NULL, Quantity INT NOT NULL CHECK(Quantity > 0)) ENGINE=InnoDB",
    inspector))
    await setup.ExecuteNonQueryAsync();

Orders Open(MySqlConnection connection) =>
    new(new DbContextOptionsBuilder<Orders>().UseMySql(connection, version).Options);
var provider = new MySqlTransactionalExecutor(source);
var orm = new MySqlEfCoreTransactionalExecutor<Orders>(provider, Open);
var ttl = TimeSpan.FromMinutes(5);
static string Key() => "v1:" + Convert.ToHexStringLower(RandomNumberGenerator.GetBytes(32));
static void Check(bool valid, string message)
{
    if (!valid) throw new InvalidOperationException(message);
}
async Task Counts(string key, int orders, int records)
{
    await using var cmd = new MySqlCommand("""
        SELECT (SELECT COUNT(*) FROM ik_ef_orders WHERE ScopeHash=@key),
               (SELECT COUNT(*) FROM idempotencykit_records WHERE scope_key_hash=@key)
        """, inspector);
    cmd.Parameters.AddWithValue("key", key);
    await using var reader = await cmd.ExecuteReaderAsync();
    Check(await reader.ReadAsync() && reader.GetInt64(0) == orders && reader.GetInt64(1) == records,
        "Unexpected business or replay row count");
}
static StoredHttpResponse Result(long id) => new(201, "application/json",
    JsonSerializer.SerializeToUtf8Bytes(new { id }), new Dictionary<string,string> { ["location"] = "/orders/" + id });
using var fixture = JsonDocument.Parse(await File.ReadAllTextAsync("spec/fixtures/orm-transactional-v1.json"));
var spec = fixture.RootElement;
Check(spec.GetProperty("version").GetInt32() == 1, "Wrong contract");
var key = Key();
var fingerprint = Key();
var calls = 0;
StoredHttpResponse? first = null;
foreach (var attempt in spec.GetProperty("attempts").EnumerateArray())
{
    var quantity = attempt.GetProperty("quantity").GetInt32();
    var result = await orm.ExecuteAsync(key, KeyFor(quantity), async (db, ct) =>
    {
        calls++;
        var order = new Order { ScopeHash = key, Quantity = quantity };
        db.Add(order);
        await db.SaveChangesAsync(ct);
        Check(order.Id > 0, "Missing generated ID");
        return Result(order.Id);
    }, ttl);
    Check(result.Status.ToString() == attempt.GetProperty("status").GetString() &&
          calls == attempt.GetProperty("callbacks").GetInt32(), "Unexpected contract outcome");
    if (result.Status == TransactionalIdempotencyStatus.Executed) first = result.Response;
    if (result.Status == TransactionalIdempotencyStatus.Replayed)
        Check(first != null && result.Response != null && first.Body.SequenceEqual(result.Response.Body) &&
              first.Headers["location"] == result.Response.Headers["location"], "Replay changed");
}
static string KeyFor(int quantity) => "v1:" + Convert.ToHexStringLower(SHA256.HashData(BitConverter.GetBytes(quantity)));
await Counts(key, spec.GetProperty("orders").GetInt32(), spec.GetProperty("records").GetInt32());

var retry = Key();
foreach (var failFlush in new[] { false, true })
{
    try
    {
        await orm.ExecuteAsync(retry, fingerprint, async (db, ct) =>
        {
            db.Add(new Order { ScopeHash = retry, Quantity = 4 });
            await db.SaveChangesAsync(ct);
            if (!failFlush) throw new ApplicationException("abort after save");
            db.Add(new Order { ScopeHash = retry, Quantity = -1 });
            return Result(1);
        }, ttl);
        throw new InvalidOperationException("Expected rollback");
    }
    catch (ApplicationException e) when (!failFlush && e.Message == "abort after save") { }
    catch (DbUpdateException e) when (failFlush && e.InnerException is MySqlException { Number: 3819 or 4025 }) { }
    await Counts(retry, 0, 0);
}
var wrong = new MySqlEfCoreTransactionalExecutor<Orders>(provider, _ => Open(inspector));
try
{
    await wrong.ExecuteAsync(retry, fingerprint, (_, _) => throw new Exception("Foreign callback ran"), ttl);
    throw new Exception("Foreign connection accepted");
}
catch (InvalidOperationException e) when (e.Message.Contains("exact provided")) { }
await Counts(retry, 0, 0);
int winners = 0;
var attempts = await Task.WhenAll(Enumerable.Range(0, spec.GetProperty("concurrentAttempts").GetInt32())
    .Select(_ => orm.ExecuteAsync(retry, fingerprint, (db, ct) =>
    {
        Interlocked.Increment(ref winners);
        db.Add(new Order { ScopeHash = retry, Quantity = 7 });
        return Task.FromResult(Result(7));
    }, ttl)));
Check(winners == 1 && attempts.Count(r => r.Status == TransactionalIdempotencyStatus.Executed) == 1 &&
    attempts.All(r => r.Status is TransactionalIdempotencyStatus.Executed or TransactionalIdempotencyStatus.Replayed
        or TransactionalIdempotencyStatus.InProgress), "Unexpected concurrent result");
await Counts(retry, 1, 1);
Console.WriteLine("EF shared contract, rollback, failed flush, foreign connection, retry and 12 contenders passed");
return 0;

sealed class Orders(DbContextOptions<Orders> options) : DbContext(options)
{
    protected override void OnModelCreating(ModelBuilder builder) => builder.Entity<Order>().ToTable("ik_ef_orders");
}
sealed class Order
{
    public long Id { get; set; }
    public required string ScopeHash { get; set; }
    public int Quantity { get; set; }
}
