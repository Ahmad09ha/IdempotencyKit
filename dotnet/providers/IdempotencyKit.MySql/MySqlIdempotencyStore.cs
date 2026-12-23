using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using IdempotencyKit.Core;
using MySqlConnector;

namespace IdempotencyKit.MySql;

/// <summary>
/// Native MySQL implementation of the Standard-mode idempotency store.
/// Requires the explicit migration at spec/sql/mysql/001_idempotencykit_records.sql.
/// This store does NOT make separate business writes transactional.
/// </summary>
public sealed class MySqlIdempotencyStore(MySqlDataSource dataSource) : IIdempotencyStore
{

    // Portable HTTP response field values: ASCII SP/VCHAR or HTAB only.
    // Default Kestrel encoding is ASCII; do not discover an invalid header after COMMIT.
    private static bool HasInvalidFieldValue(string value) =>
        value.Any(c => (c < ' ' && c != '\t') || c > '\u007e');

    private static readonly UTF8Encoding StrictUtf8 = new(false, true);

    private const int MaxResponseBytes = 262_144;
    private static readonly HashSet<string> SafeHeaders =
        new(StringComparer.OrdinalIgnoreCase) { "location", "etag", "content-language" };

    public async Task<IdempotencyClaimResult> TryClaimAsync(
        string scopeKeyHash, string requestFingerprint,
        TimeSpan leaseDuration, CancellationToken cancellationToken = default)
    {
        ValidateHash(scopeKeyHash, nameof(scopeKeyHash));
        ValidateHash(requestFingerprint, nameof(requestFingerprint));
        ValidateDuration(leaseDuration, nameof(leaseDuration), TimeSpan.FromHours(24));

        await using var connection = await dataSource.OpenConnectionAsync(cancellationToken);

        for (var attempt = 0; attempt < 3; attempt++)
        {
            var ownerToken = Guid.NewGuid();
            if (await InsertAsync(connection, null, scopeKeyHash, requestFingerprint, ownerToken, leaseDuration, cancellationToken))
                return new IdempotencyClaimResult(IdempotencyClaimStatus.Acquired, ownerToken);

            var record = await ReadAsync(connection, scopeKeyHash, cancellationToken);
            if (record is null) continue; // Rare concurrent purging after our failed insert.

            if (!StringComparer.Ordinal.Equals(record.Fingerprint, requestFingerprint))
                return new IdempotencyClaimResult(IdempotencyClaimStatus.FingerprintMismatch);

            if (record.State == "processing" && record.LeaseExpired)
            {
                const string uncertainSql = """
                    UPDATE idempotencykit_records
                       SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
                     WHERE scope_key_hash = @key AND request_fingerprint = @fingerprint
                       AND state = 'processing' AND lease_expires_at <= UTC_TIMESTAMP(6)
                    """;
                await using var uncertain = new MySqlCommand(uncertainSql, connection);
                uncertain.Parameters.AddWithValue("key", scopeKeyHash);
                uncertain.Parameters.AddWithValue("fingerprint", requestFingerprint);
                if (await uncertain.ExecuteNonQueryAsync(cancellationToken) == 1)
                    return new IdempotencyClaimResult(IdempotencyClaimStatus.Uncertain);

                // Another operation may have completed or extended the lease.
                record = await ReadAsync(connection, scopeKeyHash, cancellationToken);
                if (record is null) continue;
                if (record.Fingerprint != requestFingerprint)
                    return new IdempotencyClaimResult(IdempotencyClaimStatus.FingerprintMismatch);
            }

            return record.State switch
            {
                "processing" => new IdempotencyClaimResult(IdempotencyClaimStatus.InProgress),
                "uncertain" => new IdempotencyClaimResult(IdempotencyClaimStatus.Uncertain),
                "completed" => new IdempotencyClaimResult(
                    IdempotencyClaimStatus.Completed, Response: record.Response),
                _ => throw new InvalidOperationException("Unknown idempotency record state.")
            };
        }

        throw new InvalidOperationException("Idempotency record changed during claim; retry later.");
    }

    public async Task<bool> TryCompleteAsync(
        string scopeKeyHash, string requestFingerprint, Guid ownerToken,
        StoredHttpResponse response, TimeSpan retention,
        CancellationToken cancellationToken = default)
    {
        ValidateHash(scopeKeyHash, nameof(scopeKeyHash));
        ValidateHash(requestFingerprint, nameof(requestFingerprint));
        if (ownerToken == Guid.Empty) throw new ArgumentException("Owner token is required.", nameof(ownerToken));
        ValidateDuration(retention, nameof(retention), TimeSpan.FromDays(365));
        await using var connection = await dataSource.OpenConnectionAsync(cancellationToken);
        return await CompleteAsync(connection, null, scopeKeyHash, requestFingerprint, ownerToken,
            response, retention, cancellationToken);
    }

    internal static async Task<bool> InsertAsync(MySqlConnection connection, MySqlTransaction? transaction,
        string key, string fingerprint, Guid owner, TimeSpan lease, CancellationToken ct)
    {
        const string sql = """
            INSERT INTO idempotencykit_records
                (scope_key_hash, request_fingerprint, state, owner_token, lease_expires_at)
            VALUES (@key, @fingerprint, 'processing', @owner, TIMESTAMPADD(MICROSECOND, @lease, UTC_TIMESTAMP(6)))
            """;
        await using var insert = new MySqlCommand(sql, connection, transaction);
        insert.Parameters.AddWithValue("key", key);
        insert.Parameters.AddWithValue("fingerprint", fingerprint);
        insert.Parameters.AddWithValue("owner", owner.ToString("D"));
        insert.Parameters.AddWithValue("lease", lease.Ticks / 10);
        try
        {
            await insert.ExecuteNonQueryAsync(ct);
            return true;
        }
        catch (MySqlException error) when (error.Number == 1062) { return false; }
    }

    internal static async Task<bool> CompleteAsync(MySqlConnection connection, MySqlTransaction? transaction,
        string scopeKeyHash, string requestFingerprint, Guid ownerToken,
        StoredHttpResponse response, TimeSpan retention, CancellationToken cancellationToken)
    {
        var headers = SerializeSafeHeaders(response);

        const string sql = """
            UPDATE idempotencykit_records
               SET state = 'completed',
                   owner_token = NULL,
                   lease_expires_at = NULL,
                   response_status = @status,
                   response_content_type = @content_type,
                   response_body = @body,
                   response_headers = @headers,
                   completed_at = UTC_TIMESTAMP(6),
                   expires_at = TIMESTAMPADD(MICROSECOND, @retention, UTC_TIMESTAMP(6))
             WHERE scope_key_hash = @key AND request_fingerprint = @fingerprint
               AND state = 'processing'
               AND owner_token = @owner
            """;
        var query = transaction is null ? sql + " AND lease_expires_at > UTC_TIMESTAMP(6)" : sql;
        await using var command = new MySqlCommand(query, connection, transaction);
        command.Parameters.AddWithValue("key", scopeKeyHash);
        command.Parameters.AddWithValue("fingerprint", requestFingerprint);
        command.Parameters.AddWithValue("owner", ownerToken.ToString("D"));
        command.Parameters.AddWithValue("status", response.StatusCode);
        command.Parameters.AddWithValue("content_type", response.ContentType);
        command.Parameters.AddWithValue("body", response.Body);
        command.Parameters.AddWithValue("headers", headers);
        command.Parameters.AddWithValue("retention", retention.Ticks / 10);

        return await command.ExecuteNonQueryAsync(cancellationToken) == 1;
    }

    public async Task<bool> TryExtendLeaseAsync(
        string scopeKeyHash, Guid ownerToken, TimeSpan leaseDuration,
        CancellationToken cancellationToken = default)
    {
        ValidateHash(scopeKeyHash, nameof(scopeKeyHash));
        if (ownerToken == Guid.Empty) throw new ArgumentException("Owner token is required.", nameof(ownerToken));
        ValidateDuration(leaseDuration, nameof(leaseDuration), TimeSpan.FromHours(24));

        const string sql = """
            UPDATE idempotencykit_records
               SET lease_expires_at = TIMESTAMPADD(MICROSECOND, @lease, UTC_TIMESTAMP(6))
             WHERE scope_key_hash = @key AND state = 'processing'
               AND owner_token = @owner AND lease_expires_at > UTC_TIMESTAMP(6)
            """;
        await using var connection = await dataSource.OpenConnectionAsync(cancellationToken);
        await using var command = new MySqlCommand(sql, connection);
        command.Parameters.AddWithValue("key", scopeKeyHash);
        command.Parameters.AddWithValue("owner", ownerToken.ToString("D"));
        command.Parameters.AddWithValue("lease", leaseDuration.Ticks / 10);
        return await command.ExecuteNonQueryAsync(cancellationToken) == 1;
    }

    public async Task<bool> TryMarkUncertainAsync(
        string scopeKeyHash, string requestFingerprint, Guid ownerToken,
        CancellationToken cancellationToken = default)
    {
        ValidateHash(scopeKeyHash, nameof(scopeKeyHash));
        ValidateHash(requestFingerprint, nameof(requestFingerprint));
        if (ownerToken == Guid.Empty)
            throw new ArgumentException("Owner token is required.", nameof(ownerToken));

        const string sql = """
            UPDATE idempotencykit_records
               SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
             WHERE scope_key_hash = @key AND request_fingerprint = @fingerprint
               AND state = 'processing' AND owner_token = @owner
            """;

        await using var connection = await dataSource.OpenConnectionAsync(cancellationToken);
        await using var command = new MySqlCommand(sql, connection);
        command.Parameters.AddWithValue("key", scopeKeyHash);
        command.Parameters.AddWithValue("fingerprint", requestFingerprint);
        command.Parameters.AddWithValue("owner", ownerToken.ToString("D"));
        return await command.ExecuteNonQueryAsync(cancellationToken) == 1;
    }

    public async Task<int> PurgeExpiredCompletedAsync(
        int batchSize, CancellationToken cancellationToken = default)
    {
        if (batchSize is < 1 or > 1000)
            throw new ArgumentOutOfRangeException(nameof(batchSize), "Batch size must be between 1 and 1000.");

        const string sql = """
            DELETE FROM idempotencykit_records
            WHERE state = 'completed' AND expires_at <= UTC_TIMESTAMP(6)
            ORDER BY expires_at, scope_key_hash LIMIT @batch
            """;
        await using var connection = await dataSource.OpenConnectionAsync(cancellationToken);
        await using var command = new MySqlCommand(sql, connection);
        command.Parameters.AddWithValue("batch", batchSize);
        return await command.ExecuteNonQueryAsync(cancellationToken);
    }

    internal static async Task<ExistingRecord?> ReadAsync(
        MySqlConnection connection, string key, CancellationToken cancellationToken, MySqlTransaction? transaction = null)
    {
        const string sql = """
            SELECT request_fingerprint, state,
                   lease_expires_at <= UTC_TIMESTAMP(6) AS lease_expired,
                   response_status, response_content_type, response_body, response_headers
              FROM idempotencykit_records WHERE scope_key_hash = @key
            """;
        await using var command = new MySqlCommand(sql, connection, transaction);
        command.Parameters.AddWithValue("key", key);
        await using var reader = await command.ExecuteReaderAsync(cancellationToken);
        if (!await reader.ReadAsync(cancellationToken)) return null;

        var state = reader.GetString(1);
        StoredHttpResponse? response = null;
        if (state == "completed")
        {
            var headers = JsonSerializer.Deserialize<Dictionary<string, string>>(reader.GetString(6))
                ?? throw new InvalidOperationException("Stored response headers are missing.");
            response = ValidateStoredResponse(new StoredHttpResponse(
                reader.GetInt32(3), reader.GetString(4),
                reader.GetFieldValue<byte[]>(5), headers));
        }
        return new ExistingRecord(
            reader.GetString(0), state,
            !reader.IsDBNull(2) && reader.GetBoolean(2), response);
    }

    internal static StoredHttpResponse ValidateStoredResponse(StoredHttpResponse response)
    {
        // Read-side validation is mandatory: schema constraints do not validate
        // JSON bytes or every HTTP field value. Never expose corrupt replay data.
        var headers = JsonSerializer.Deserialize<Dictionary<string, string>>(
            SerializeSafeHeaders(response))!;
        return response with { Headers = headers };
    }

    internal static string SerializeSafeHeaders(StoredHttpResponse response)
    {
        ArgumentNullException.ThrowIfNull(response);
        if (response.StatusCode is < 200 or > 299 or 204 or 205 or 206)
            throw new ArgumentException("Only successful JSON 2xx responses excluding 204, 205 and 206 are supported.", nameof(response));
        if (response.Body is null || response.Body.Length > MaxResponseBytes)
            throw new ArgumentException("Response body exceeds 256 KiB or is missing.", nameof(response));
        if (string.IsNullOrWhiteSpace(response.ContentType) || response.ContentType.Length > 128 ||
            HasInvalidFieldValue(response.ContentType))
            throw new ArgumentException("Response content type is missing, oversized, or unsafe.", nameof(response));
        var type = response.ContentType.Split(';')[0].Trim();
        if (!type.Equals("application/json", StringComparison.OrdinalIgnoreCase) &&
            !type.Equals("application/problem+json", StringComparison.OrdinalIgnoreCase))
            throw new ArgumentException("Only JSON content types are supported.", nameof(response));
        if (response.Headers is null)
            throw new ArgumentException("Response headers must be present.", nameof(response));

        // Validate JSON and UTF-8 before either mode persists a response.
        _ = StrictUtf8.GetCharCount(response.Body);
        using (JsonDocument.Parse(response.Body)) { }

        var normalized = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (var header in response.Headers)
        {
            var name = header.Key.ToLowerInvariant();
            if (!SafeHeaders.Contains(name) || normalized.ContainsKey(name))
                throw new ArgumentException("Unsafe or duplicated stored response header: " + header.Key);
            if (header.Value is null || header.Value.Length > 4096 ||
                HasInvalidFieldValue(header.Value))
                throw new ArgumentException("Unsafe stored response header value.");
            normalized.Add(name, header.Value);
        }
        return JsonSerializer.Serialize(normalized);
    }

    private static void ValidateHash(string value, string name)
    {
        if (value is null || !Regex.IsMatch(value, @"\Av1:[a-f0-9]{64}\z", RegexOptions.CultureInvariant))
            throw new ArgumentException("Expected a v1: SHA-256 hash.", name);
    }

    private static void ValidateDuration(TimeSpan duration, string name, TimeSpan maximum)
    {
        if (duration < TimeSpan.FromMilliseconds(1) || duration > maximum)
            throw new ArgumentOutOfRangeException(name, "Duration is outside the supported range.");
    }

    internal sealed record ExistingRecord(
        string Fingerprint, string State, bool LeaseExpired, StoredHttpResponse? Response);
}
