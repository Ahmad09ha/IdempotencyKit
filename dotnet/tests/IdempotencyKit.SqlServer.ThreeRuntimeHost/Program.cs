using System.Globalization;
using System.Text.Json;
using System.Text.RegularExpressions;
using IdempotencyKit.Core;
using IdempotencyKit.SqlServer;
using Microsoft.Data.SqlClient;

// Test-only process, using the existing public provider APIs.
if (args.Length != 5 || !Regex.IsMatch(args[0], "^ik_interop_[a-f0-9]{16}$")
    || !int.TryParse(args[2], NumberStyles.None, CultureInfo.InvariantCulture, out var quantity))
    throw new ArgumentException("Expected schema, client key, quantity, mode, owner.");

var source = new SqlConnectionStringBuilder {
    DataSource = "127.0.0.1,1433", InitialCatalog = args[0], UserID = "sa",
    Password = Environment.GetEnvironmentVariable("IDEMPOTENCYKIT_TEST_SQLSERVER_PASSWORD")
        ?? throw new InvalidOperationException("Test password required."),
    TrustServerCertificate = true, ConnectTimeout = 5
}.ConnectionString;
const string operationId = "orders.create.v1";
var scopeKey = RequestIdentityHasher.ComputeScopeKey(
    new IdempotencyRequestScope("three-runtime-sqlserver-interop", operationId, "alice", args[1], "acme"));
var fingerprint = RequestFingerprinter.Compute(new RequestFingerprintInput(
    "POST", operationId, "/orders", BodyJson: JsonSerializer.Serialize(new { quantity, note = "طلب" })));
var store = new SqlServerIdempotencyStore(source, TimeSpan.FromMilliseconds(250));
var retention = TimeSpan.FromHours(1);
var calls = 0;
string status;
string? owner = null;
StoredHttpResponse? response = null;
StoredHttpResponse MakeResponse(long id) => new(201, "application/json; charset=utf-8",
    JsonSerializer.SerializeToUtf8Bytes(new { id, quantity, runtime = "dotnet", note = "طلب" }),
    new Dictionary<string, string> { ["location"] = $"/orders/{id}" });

switch (args[3])
{
    case "claim":
        var claim = await store.TryClaimAsync(scopeKey, fingerprint, retention);
        status = claim.Status.ToString() switch
        {
            "InProgress" => "in_progress",
            "FingerprintMismatch" => "fingerprint_mismatch",
            var s => s.ToLowerInvariant()
        };
        owner = claim.OwnerToken?.ToString();
        response = claim.Response;
        break;
    case "complete":
        status = await store.TryCompleteAsync(scopeKey, fingerprint, Guid.Parse(args[4]), MakeResponse(42), retention)
            ? "completed" : "rejected";
        break;
    case "execute":
    case "hold":
    case "rollback":
        var executor = new SqlServerTransactionalExecutor(source, TimeSpan.FromMilliseconds(250));
        var outcome = await executor.ExecuteAsync(scopeKey, fingerprint, async (connection, transaction, ct) =>
        {
            calls++;
            await using var command = new SqlCommand(
                "INSERT INTO interop_orders(scope_key_hash, quantity) OUTPUT INSERTED.id VALUES (@key, @quantity)", connection, transaction);
            command.Parameters.AddWithValue("key", scopeKey);
            command.Parameters.AddWithValue("quantity", quantity);
            var id = (long)(await command.ExecuteScalarAsync(ct))!;
            if (args[3] == "hold")
            {
                Console.WriteLine("writer-held");
                if (await Console.In.ReadLineAsync(ct) != "commit") throw new InvalidOperationException("Commit signal required.");
            }
            if (args[3] == "rollback") throw new InvalidOperationException("Intentional rollback.");
            return MakeResponse(id);
        }, retention);
        status = outcome.Status.ToString() switch
        {
            "InProgress" => "in_progress",
            "FingerprintMismatch" => "fingerprint_mismatch",
            var s => s.ToLowerInvariant()
        };
        response = outcome.Response;
        break;
    default: throw new ArgumentException("Unknown mode.");
}
Console.WriteLine(JsonSerializer.Serialize(new
{
    scopeKey, fingerprint, status, callbackCalls = calls, owner,
    response = response is null ? null : new
    {
        statusCode = response.StatusCode, contentType = response.ContentType,
        body = Convert.ToBase64String(response.Body),
        headers = response.Headers.ToDictionary(pair => pair.Key.ToLowerInvariant(), pair => pair.Value)
    }
}));
