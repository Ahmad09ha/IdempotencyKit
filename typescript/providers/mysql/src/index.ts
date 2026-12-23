/// <reference types="node" preserve="true" />
import { MySqlTransactionQueue } from "./transaction-queue.js";
export { MySqlTransactionQueue };
import { randomUUID } from "node:crypto";
import type { Pool, PoolConnection, ResultSetHeader, RowDataPacket } from "mysql2/promise";
import type {
  TransactionalIdempotencyExecutor, TransactionalIdempotencyResult,
  IdempotencyClaimResult, IdempotencyStore, StoredHttpResponse,
} from "@idempotencykit/core";

const HASH = /^v1:[a-f0-9]{64}$/;
const SAFE_HEADERS = new Set(["location", "etag", "content-language"]);
const MAX_BODY_BYTES = 262_144;
const ONE_DAY_MS = 86_400_000;
const ONE_YEAR_MS = 365 * ONE_DAY_MS;

type ExistingRow = RowDataPacket & {
  request_fingerprint: string;
  state: "processing" | "completed" | "uncertain";
  lease_expired: number | null;
  response_status: number | null;
  response_content_type: string | null;
  response_body: Buffer | null;
  response_headers: string | null;
};

type Client = Pool | PoolConnection;

async function reserve(db: Client, key: string, fingerprint: string, owner: string, lease: number) {
  try {
    await db.execute(
      `INSERT INTO idempotencykit_records
         (scope_key_hash, request_fingerprint, state, owner_token, lease_expires_at)
       VALUES (?, ?, 'processing', ?, TIMESTAMPADD(MICROSECOND, ? * 1000, UTC_TIMESTAMP(6)))`,
      [key, fingerprint, owner, lease]);
    return true;
  } catch (error) {
    if ((error as {errno?:number}).errno === 1062) return false;
    throw error;
  }
}

async function read(db: Client, key: string): Promise<ExistingRow | undefined> {
  const [rows] = await db.execute<ExistingRow[]>(
    `SELECT request_fingerprint, state, lease_expires_at <= UTC_TIMESTAMP(6) AS lease_expired,
            response_status, response_content_type, response_body, response_headers
       FROM idempotencykit_records WHERE scope_key_hash = ?`, [key]);
  return rows[0];
}

async function complete(db: Client, key: string, fingerprint: string, owner: string,
  response: StoredHttpResponse, retention: number, requireLease: boolean) {
  const headers = validateResponse(response);
  const [result] = await db.execute<ResultSetHeader>(
    `UPDATE idempotencykit_records
        SET state = 'completed', owner_token = NULL, lease_expires_at = NULL,
            response_status = ?, response_content_type = ?, response_body = ?, response_headers = ?,
            completed_at = UTC_TIMESTAMP(6), expires_at = TIMESTAMPADD(MICROSECOND, ? * 1000, UTC_TIMESTAMP(6))
      WHERE scope_key_hash = ? AND request_fingerprint = ? AND state = 'processing' AND owner_token = ?`
      + (requireLease ? " AND lease_expires_at > UTC_TIMESTAMP(6)" : ""),
    [response.statusCode, response.contentType, Buffer.from(response.body), JSON.stringify(headers),
     retention, key, fingerprint, owner]);
  return result.affectedRows === 1 ? headers : null;
}

export class MySqlIdempotencyStore implements IdempotencyStore {
  constructor(private readonly pool: Pool) {}

  async tryClaim(
    scopeKeyHash: string, requestFingerprint: string, leaseMs: number,
  ): Promise<IdempotencyClaimResult> {
    validateHash(scopeKeyHash);
    validateHash(requestFingerprint);
    validateMs(leaseMs, ONE_DAY_MS);

    for (let attempt = 0; attempt < 3; attempt++) {
      const ownerToken = randomUUID();
      if (await reserve(this.pool, scopeKeyHash, requestFingerprint, ownerToken, leaseMs)) return { status: "acquired", ownerToken };

      let record = await read(this.pool, scopeKeyHash);
      if (!record) continue;
      if (record.request_fingerprint !== requestFingerprint)
        return { status: "fingerprint_mismatch" };

      if (record.state === "processing" && record.lease_expired) {
        const [changed] = await this.pool.execute<ResultSetHeader>(
          `UPDATE idempotencykit_records
              SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
            WHERE scope_key_hash = ? AND request_fingerprint = ?
              AND state = 'processing' AND lease_expires_at <= UTC_TIMESTAMP(6)`,
          [scopeKeyHash, requestFingerprint],
        );
        if (changed.affectedRows === 1) return { status: "uncertain" };
        record = await read(this.pool, scopeKeyHash);
        if (!record) continue;
        if (record.request_fingerprint !== requestFingerprint)
          return { status: "fingerprint_mismatch" };
      }

      if (record.state === "processing") return { status: "in_progress" };
      if (record.state === "uncertain") return { status: "uncertain" };
      if (record.state === "completed") return {
        status: "completed", response: readResponse(record),
      };
      throw new Error("Unexpected idempotency record state.");
    }

    throw new Error("Idempotency record changed during claim; retry later.");
  }

  async tryComplete(
    scopeKeyHash: string, requestFingerprint: string,
    ownerToken: string, response: StoredHttpResponse, retentionMs: number,
  ): Promise<boolean> {
    validateHash(scopeKeyHash);
    validateHash(requestFingerprint);
    validateUuid(ownerToken);
    validateMs(retentionMs, ONE_YEAR_MS);
    return (await complete(this.pool, scopeKeyHash, requestFingerprint, ownerToken, response, retentionMs, true)) !== null;
  }

  async tryExtendLease(
    scopeKeyHash: string, ownerToken: string, leaseMs: number,
  ): Promise<boolean> {
    validateHash(scopeKeyHash);
    validateUuid(ownerToken);
    validateMs(leaseMs, ONE_DAY_MS);

    const [result] = await this.pool.execute<ResultSetHeader>(
      `UPDATE idempotencykit_records
          SET lease_expires_at =
            TIMESTAMPADD(MICROSECOND, ? * 1000, UTC_TIMESTAMP(6))
        WHERE scope_key_hash = ? AND state = 'processing'
          AND owner_token = ? AND lease_expires_at > UTC_TIMESTAMP(6)`,
      [leaseMs, scopeKeyHash, ownerToken],
    );
    return result.affectedRows === 1;
  }

  async tryMarkUncertain(
    scopeKeyHash: string, requestFingerprint: string, ownerToken: string,
  ): Promise<boolean> {
    validateHash(scopeKeyHash);
    validateHash(requestFingerprint);
    validateUuid(ownerToken);
    const [result] = await this.pool.execute<ResultSetHeader>(
      `UPDATE idempotencykit_records
          SET state = 'uncertain', owner_token = NULL, lease_expires_at = NULL
        WHERE scope_key_hash = ? AND request_fingerprint = ?
          AND state = 'processing' AND owner_token = ?`,
      [scopeKeyHash, requestFingerprint, ownerToken],
    );
    return result.affectedRows === 1;
  }

  async purgeExpiredCompleted(batchSize: number): Promise<number> {
    if (!Number.isSafeInteger(batchSize) || batchSize < 1 || batchSize > 1000)
      throw new RangeError("Batch size must be between 1 and 1000.");

    const [result] = await this.pool.execute<ResultSetHeader>(
      `DELETE FROM idempotencykit_records WHERE state = 'completed' AND expires_at <= UTC_TIMESTAMP(6)
        ORDER BY expires_at, scope_key_hash LIMIT ${batchSize}`,
    );
    return result.affectedRows ?? 0;
  }

}

export class MySqlTransactionalExecutor implements TransactionalIdempotencyExecutor<PoolConnection> {
  constructor(private readonly pool: Pool, private readonly claimLockTimeoutMs = 2000,
    private readonly queue?: MySqlTransactionQueue) {
    validateMs(claimLockTimeoutMs, 30000);
  }

  async execute(key: string, fingerprint: string, operation: (db: PoolConnection) => Promise<StoredHttpResponse>,
    retentionMs: number): Promise<TransactionalIdempotencyResult> {
    validateHash(key);
    validateHash(fingerprint);
    validateMs(retentionMs, ONE_YEAR_MS);
    const attempt = () => this.executeAdmitted(key, fingerprint, operation, retentionMs);
    return this.queue ? this.queue.run(attempt) : attempt();
  }

  private async executeAdmitted(key: string, fingerprint: string,
    operation: (db: PoolConnection) => Promise<StoredHttpResponse>,
    retentionMs: number): Promise<TransactionalIdempotencyResult> {
    const db = await this.pool.getConnection();
    let reusable = false;
    try {
      await db.query("SET SESSION innodb_lock_wait_timeout = " + Math.ceil(this.claimLockTimeoutMs / 1000));
      await db.query("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
      await db.beginTransaction();
      const owner = randomUUID();
      let acquired;
      try {
        acquired = await reserve(db, key, fingerprint, owner, ONE_DAY_MS);
      } catch (error) {
        if ((error as {errno?:number}).errno !== 1205) throw error;
        await db.rollback();
        return { status: "in_progress" };
      }
      await db.query("SET SESSION innodb_lock_wait_timeout = DEFAULT");
      if (!acquired) {
        const row = await read(db, key);
        await db.rollback();
        reusable = true;
        if (!row) throw new Error("Record disappeared during claim.");
        if (row.request_fingerprint !== fingerprint) return { status: "fingerprint_mismatch" };
        if (row.state === "completed") return { status: "replayed", response: readResponse(row) };
        if (row.state === "uncertain" || row.lease_expired) return { status: "uncertain" };
        if (row.state === "processing") return { status: "in_progress" };
        throw new Error("Unexpected record state.");
      }
      await db.query("SAVEPOINT ik_callback");
      const response = await operation(db);
      await db.query("RELEASE SAVEPOINT ik_callback");
      const headers = await complete(db, key, fingerprint, owner, response, retentionMs, false);
      if (!headers) throw new Error("Transactional claim lost.");
      await db.commit();
      reusable = true;
      return { status: "executed", response: { ...response, headers } };
    } catch (error) {
      try { await db.rollback(); } catch { /* Discard failed connection below. */ }
      throw error;
    } finally {
      if (reusable) db.release();
      else db.destroy();
    }
  }
}

function readResponse(row: ExistingRow): StoredHttpResponse {
  if (row.response_status === null || row.response_content_type === null ||
      row.response_body === null || row.response_headers === null)
    throw new Error("Incomplete stored completed response.");
  const headers: unknown = JSON.parse(row.response_headers);
  if (headers === null || typeof headers !== "object" || Array.isArray(headers))
    throw new Error("Invalid stored response header data.");
  const response = {
    statusCode: row.response_status,
    contentType: row.response_content_type,
    body: new Uint8Array(row.response_body),
    headers: headers as Record<string, string>,
  };
  return { ...response, headers: validateResponse(response) };
}

function validateHash(value: string): void {
  if (typeof value !== "string" || !HASH.test(value))
    throw new Error("Expected a v1: SHA-256 hash.");
}

function validateUuid(value: string): void {
  if (typeof value !== "string" ||
    !/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value))
    throw new Error("Expected a non-empty UUID owner token.");
}

function validateMs(value: number, maximum: number): void {
  if (!Number.isSafeInteger(value) || value < 1 || value > maximum)
    throw new RangeError("Duration must be an integer in milliseconds within supported bounds.");
}

function validateResponse(response: StoredHttpResponse): Record<string, string> {
  if (!response || !Number.isInteger(response.statusCode) ||
      response.statusCode < 200 || response.statusCode > 299 || [204, 205, 206].includes(response.statusCode))
    throw new Error("Only JSON 2xx responses excluding 204, 205 and 206 may be persisted.");
  if (!(response.body instanceof Uint8Array) || response.body.byteLength > MAX_BODY_BYTES)
    throw new Error("Response body exceeds 256 KiB or is invalid.");
  if (typeof response.contentType !== "string" ||
      response.contentType.length > 128 || /[\x00-\x08\x0a-\x1f\x7f-\uffff]/.test(response.contentType) ||
      !["application/json", "application/problem+json"].includes(
        response.contentType.split(";")[0]!.trim().toLowerCase()))
    throw new Error("Only JSON responses can be stored.");
  if (response.headers === null || typeof response.headers !== "object" ||
      Array.isArray(response.headers))
    throw new Error("Response headers must be an object.");

  // Validate stored and newly captured bytes identically, in both modes.
  JSON.parse(new TextDecoder("utf-8", { fatal: true }).decode(response.body));
  const safe: Record<string, string> = Object.create(null) as Record<string, string>;
  for (const [original, value] of Object.entries(response.headers)) {
    const name = original.toLowerCase();
    if (!SAFE_HEADERS.has(name) || Object.hasOwn(safe, name))
      throw new Error("Unsafe or duplicate response header: " + original);
    if (typeof value !== "string" || value.length > 4096 || /[\x00-\x08\x0a-\x1f\x7f-\uffff]/.test(value))
      throw new Error("Unsafe response header value.");
    safe[name] = value;
  }
  return safe;
}
