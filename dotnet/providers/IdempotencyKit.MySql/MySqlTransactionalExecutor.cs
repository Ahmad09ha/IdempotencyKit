using System.Data;
using System.Text.RegularExpressions;
using IdempotencyKit.Core;
using MySqlConnector;

namespace IdempotencyKit.MySql;

/// <summary>
/// Observable outcome for an explicit, same-MySQL-transaction operation.
/// Only Executed and Replayed carry an HTTP response.
/// </summary>
public enum TransactionalIdempotencyStatus
{
    Executed,
    Replayed,
    InProgress,
    FingerprintMismatch,
    Uncertain
}

public sealed record TransactionalIdempotencyResult(
    TransactionalIdempotencyStatus Status,
    StoredHttpResponse? Response = null);

/// <summary>
/// Runs a business mutation and its completed replay response in ONE MySQL
/// transaction. The supplied callback MUST use the provided connection AND
/// transaction for every business write. Never run external side effects inside
/// this callback assuming they can be rolled back.
/// </summary>
public sealed class MySqlTransactionalExecutor
    : ITransactionalIdempotencyExecutor<MySqlConnection, MySqlTransaction>
{
    private readonly MySqlDataSource _dataSource;
    private readonly TimeSpan _claimLockTimeout;

    /// <param name="claimLockTimeout">
    /// Maximum time to wait for a concurrent uncommitted claim. A lock timeout
    /// returns InProgress without invoking the callback. Default 2 seconds.
    /// </param>
    public MySqlTransactionalExecutor(
        MySqlDataSource dataSource, TimeSpan? claimLockTimeout = null)
    {
        _dataSource = dataSource ?? throw new ArgumentNullException(nameof(dataSource));
        _claimLockTimeout = claimLockTimeout ?? TimeSpan.FromSeconds(2);
        if (_claimLockTimeout < TimeSpan.FromMilliseconds(1) ||
            _claimLockTimeout > TimeSpan.FromSeconds(30))
            throw new ArgumentOutOfRangeException(nameof(claimLockTimeout));
    }

    /// <summary>
    /// If a new record is claimed, execute the caller's SQL against the supplied
    /// connection/transaction, validate the response, store it, and commit
    /// atomically. Existing completed records are replayed without callback
    /// execution. Any exception before commit rolls the transaction back.
    ///
    /// IMPORTANT: If MySQL acknowledges the commit but the connection
    /// fails before the acknowledgement reaches this process, the outcome can
    /// be ambiguous. Surface the error; a caller must inspect/retry using
    /// the SAME scoped key against the authoritative database, never use a
    /// new key or blindly replay unrelated external side effects.
    /// </summary>
    public async Task<TransactionalIdempotencyResult> ExecuteAsync(
        string scopeKeyHash,
        string requestFingerprint,
        Func<MySqlConnection, MySqlTransaction, CancellationToken,
            Task<StoredHttpResponse>> operation,
        TimeSpan retention,
        CancellationToken cancellationToken = default)
    {
        ValidateHash(scopeKeyHash, nameof(scopeKeyHash));
        ValidateHash(requestFingerprint, nameof(requestFingerprint));
        ArgumentNullException.ThrowIfNull(operation);

        if (retention < TimeSpan.FromMilliseconds(1) ||
            retention > TimeSpan.FromDays(365))
            throw new ArgumentOutOfRangeException(nameof(retention));

        await using var connection = await _dataSource.OpenConnectionAsync(cancellationToken);
        await using var transaction = await connection.BeginTransactionAsync(
            IsolationLevel.ReadCommitted, cancellationToken);

        async Task RunAsync(string sql)
        {
            await using var command = new MySqlCommand(sql, connection, transaction);
            await command.ExecuteNonQueryAsync(cancellationToken);
        }

        int seconds = (int)Math.Ceiling(_claimLockTimeout.TotalSeconds);
        await RunAsync($"SET SESSION innodb_lock_wait_timeout = {seconds}");
        var owner = Guid.NewGuid();
        bool inserted;
        try
        {
            inserted = await MySqlIdempotencyStore.InsertAsync(connection, transaction,
                scopeKeyHash, requestFingerprint, owner, TimeSpan.FromDays(1), cancellationToken);
        }
        catch (MySqlException error) when (error.Number == 1205)
        {
            return new(TransactionalIdempotencyStatus.InProgress);
        }
        await RunAsync("SET SESSION innodb_lock_wait_timeout = DEFAULT");
        if (!inserted)
        {
            var row = await MySqlIdempotencyStore.ReadAsync(connection, scopeKeyHash, cancellationToken, transaction)
                ?? throw new InvalidOperationException("Claim disappeared during inspection.");
            if (row.Fingerprint != requestFingerprint)
                return new(TransactionalIdempotencyStatus.FingerprintMismatch);
            return row.State switch
            {
                "completed" => new(TransactionalIdempotencyStatus.Replayed, row.Response),
                "processing" when !row.LeaseExpired => new(TransactionalIdempotencyStatus.InProgress),
                "processing" or "uncertain" => new(TransactionalIdempotencyStatus.Uncertain),
                _ => throw new InvalidOperationException("Unexpected record state.")
            };
        }

        await RunAsync("SAVEPOINT ik_callback");
        var response = await operation(connection, transaction, cancellationToken);
        await RunAsync("RELEASE SAVEPOINT ik_callback");
        var safe = MySqlIdempotencyStore.ValidateStoredResponse(response);
        if (!await MySqlIdempotencyStore.CompleteAsync(connection, transaction, scopeKeyHash,
            requestFingerprint, owner, safe, retention, cancellationToken))
            throw new InvalidOperationException("Transactional claim lost.");
        await transaction.CommitAsync(cancellationToken);
        return new(TransactionalIdempotencyStatus.Executed, safe);
    }

    async Task<TransactionalExecutionResult>
        ITransactionalIdempotencyExecutor<MySqlConnection, MySqlTransaction>.ExecuteAsync(
            string scopeKeyHash,
            string requestFingerprint,
            Func<MySqlConnection, MySqlTransaction, CancellationToken,
                Task<StoredHttpResponse>> operation,
            TimeSpan retention,
            CancellationToken cancellationToken)
    {
        var result = await ExecuteAsync(
            scopeKeyHash, requestFingerprint, operation, retention, cancellationToken);
        var status = result.Status switch
        {
            TransactionalIdempotencyStatus.Executed => TransactionalExecutionStatus.Executed,
            TransactionalIdempotencyStatus.Replayed => TransactionalExecutionStatus.Replayed,
            TransactionalIdempotencyStatus.InProgress => TransactionalExecutionStatus.InProgress,
            TransactionalIdempotencyStatus.FingerprintMismatch =>
                TransactionalExecutionStatus.FingerprintMismatch,
            TransactionalIdempotencyStatus.Uncertain => TransactionalExecutionStatus.Uncertain,
            _ => throw new InvalidOperationException("Unknown MySQL transactional status.")
        };
        return new TransactionalExecutionResult(status, result.Response);
    }

    private static void ValidateHash(string? value, string argumentName)
    {
        if (value is null ||
            !Regex.IsMatch(value, @"\Av1:[0-9a-f]{64}\z",
                RegexOptions.CultureInvariant))
            throw new ArgumentException(
                "Expected a v1: SHA-256 hash.", argumentName);
    }
}
