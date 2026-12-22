import assert from "node:assert/strict";
import { execFile, spawn } from "node:child_process";
import { randomBytes, randomUUID } from "node:crypto";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";
import sql from "mssql";
import { computeScopeKey, computeRequestFingerprint } from "@idempotencykit/core";
import { SqlServerIdempotencyStore, SqlServerTransactionalExecutor } from "@idempotencykit/sqlserver";

const run = promisify(execFile);
const root = new URL("../../../", import.meta.url);
const dotnetHost = fileURLToPath(new URL("dotnet/tests/IdempotencyKit.SqlServer.ThreeRuntimeHost/bin/Release/net10.0/IdempotencyKit.SqlServer.ThreeRuntimeHost.dll", root));
const phpHost = fileURLToPath(new URL("php/tests/sqlserver-interop.php", root));
const database = "ik_interop_" + randomBytes(8).toString("hex");
const password = process.env.IDEMPOTENCYKIT_TEST_SQLSERVER_PASSWORD;
assert.ok(password);
const config = { server: "127.0.0.1", user: "sa", password,
  options: { encrypt: true, trustServerCertificate: true }, requestTimeout: 10000 };
const admin = await new sql.ConnectionPool({ ...config, database: "master" }).connect();
const pool = new sql.ConnectionPool({ ...config, database });
const runtimes = ["php", "dotnet", "node"];
const retention = 3_600_000;
const same = (a, b) => {
  assert.equal(a.scopeKey, b.scopeKey);
  assert.equal(a.fingerprint, b.fingerprint);
};
function command(runtime, key, quantity, mode, owner = "") {
  const args = [database, key, String(quantity), mode, owner];
  return runtime === "php" ? ["php", [phpHost, ...args]] : ["dotnet", [dotnetHost, ...args]];
}
async function invoke(runtime, key, quantity, mode = "execute", owner = "") {
  if (runtime !== "node") {
    const [program, args] = command(runtime, key, quantity, mode, owner);
    return JSON.parse((await run(program, args, { timeout: 20_000 })).stdout);
  }
  const scopeKey = computeScopeKey({
    namespace: "three-runtime-sqlserver-interop", operationId: "orders.create.v1", principalId: "alice",
    tenantId: "acme", clientKey: key,
  });
  const fingerprint = computeRequestFingerprint({
    method: "POST", operationId: "orders.create.v1", path: "/orders",
    bodyJson: JSON.stringify({ quantity, note: "طلب" }),
  });
  const makeResponse = id => ({
    statusCode: 201, contentType: "application/json; charset=utf-8",
    body: Buffer.from(JSON.stringify({ id, quantity, runtime: "node", note: "طلب" })),
    headers: { location: "/orders/" + id },
  });
  let callbackCalls = 0;
  let result;
  const store = new SqlServerIdempotencyStore(pool, 250);
  if (mode === "claim") result = await store.tryClaim(scopeKey, fingerprint, retention);
  else if (mode === "complete") result = {
    status: await store.tryComplete(scopeKey, fingerprint, owner, makeResponse(42), retention)
      ? "completed" : "rejected",
  };
  else result = await new SqlServerTransactionalExecutor(pool, 150).execute(scopeKey, fingerprint, async client => {
    callbackCalls++;
    const rows = await new sql.Request(client).input("key", sql.NVarChar(67), scopeKey)
      .input("quantity", sql.Int, quantity)
      .query("INSERT INTO interop_orders(scope_key_hash, quantity) OUTPUT INSERTED.id VALUES (@key,@quantity)");
    if (mode === "rollback") throw new Error("Intentional rollback.");
    return makeResponse(Number(rows.recordset[0].id));
  }, retention);
  return { scopeKey, fingerprint, status: result.status, callbackCalls,
    owner: result.ownerToken ?? null, response: result.response ? {
      ...result.response, body: Buffer.from(result.response.body).toString("base64"),
      headers: { ...result.response.headers },
    } : null };
}
async function checkRows(first, expected) {
  const query = statement => pool.request().input("key", sql.NVarChar(67), first.scopeKey).query(statement);
  const result = await query("SELECT count(*) AS n FROM interop_orders WHERE scope_key_hash=@key");
  assert.equal(result.recordset[0].n, expected);
  const { recordset } = await query("SELECT state, request_fingerprint, response_body FROM dbo.idempotencykit_records WHERE scope_key_hash=@key");
  assert.equal(recordset.length, 1);
  assert.equal(recordset[0].state, "completed");
  assert.equal(recordset[0].request_fingerprint, first.fingerprint);
  assert.equal(recordset[0].response_body.toString("base64"), first.response.body);
}
async function replay(runtime, key, quantity, first, mode = "execute") {
  const next = await invoke(runtime, key, quantity, mode);
  same(first, next);
  assert.equal(next.status, mode === "claim" ? "completed" : "replayed");
  assert.equal(next.callbackCalls, 0);
  assert.deepEqual(next.response, first.response);
  const mismatch = await invoke(runtime, key, quantity + 1, mode);
  assert.equal(mismatch.scopeKey, first.scopeKey);
  assert.notEqual(mismatch.fingerprint, first.fingerprint);
  assert.equal(mismatch.status, "fingerprint_mismatch");
  assert.equal(mismatch.callbackCalls, 0);
  assert.equal(mismatch.response, null);
}
try {
  await admin.request().batch("CREATE DATABASE [" + database + "]");
  await pool.connect();
  await pool.request().batch(readFileSync(new URL("spec/sql/sqlserver/001_idempotencykit_records.sql", root), "utf8"));
  await pool.request().batch("CREATE TABLE dbo.interop_orders(id bigint IDENTITY(1,1) PRIMARY KEY, scope_key_hash nvarchar(67) NOT NULL, quantity int NOT NULL)");
  for (const origin of runtimes) {
    const key = "tx-" + origin, quantity = 7;
    const first = await invoke(origin, key, quantity);
    assert.equal(first.status, "executed");
    assert.equal(first.callbackCalls, 1);
    assert.equal(JSON.parse(Buffer.from(first.response.body, "base64").toString()).runtime, origin);
    for (const other of runtimes.filter(x => x !== origin)) {
      await replay(other, key, quantity, first);
      await replay(other, key, quantity, first, "claim");
      console.log("PASS transactional + standard replay " + origin + " -> " + other);
    }
    await checkRows(first, 1);
  }

  for (let i = 0; i < runtimes.length; i++) {
    const origin = runtimes[i], finisher = runtimes[(i + 1) % 3], reader = runtimes[(i + 2) % 3];
    const key = "std-" + origin, quantity = 9;
    const first = await invoke(origin, key, quantity, "claim");
    assert.equal(first.status, "acquired");
    const busy = await invoke(reader, key, quantity);
    same(first, busy);
    assert.equal(busy.status, "in_progress");
    assert.equal(busy.callbackCalls, 0);
    assert.equal((await invoke(finisher, key, quantity, "complete", randomUUID())).status, "rejected");
    assert.equal((await invoke(finisher, key, quantity, "complete", first.owner)).status, "completed");
    const completed = await invoke(reader, key, quantity);
    same(first, completed);
    assert.equal(completed.status, "replayed");
    assert.equal(completed.callbackCalls, 0);
    assert.equal(JSON.parse(Buffer.from(completed.response.body, "base64").toString()).runtime, finisher);
    await replay(origin, key, quantity, completed, "claim");
    await checkRows(completed, 0);
    console.log("PASS standard fencing + cross-runtime completion " + origin + " -> " + finisher + " -> " + reader);
  }
  for (let i = 0; i < runtimes.length; i++) {
    const origin = runtimes[i], other = runtimes[(i + 1) % 3];
    const key = "rollback-" + origin;
    await assert.rejects(invoke(origin, key, 11, "rollback"), /Intentional rollback/i);
    const next = await invoke(other, key, 11);
    assert.equal(next.status, "executed");
    await checkRows(next, 1);
    console.log("PASS rollback and recovery " + origin + " -> " + other);
  }

  // One live PHP transaction holds the same key while both other drivers contend.
  const key = "held-by-php";
  const [program, args] = command("php", key, 13, "hold");
  const worker = spawn(program, args, { stdio: ["pipe", "pipe", "pipe"], timeout: 20_000 });
  let stdout = "", stderr = "", markReady;
  const ready = new Promise(resolve => { markReady = resolve; });
  const done = new Promise(resolve => {
    worker.on("error", error => resolve({ error }));
    worker.on("close", (code, signal) => resolve({ code, signal }));
  });
  worker.stdin.on("error", () => {});
  worker.stderr.setEncoding("utf8").on("data", chunk => { stderr += chunk; });
  worker.stdout.setEncoding("utf8").on("data", chunk => {
    stdout += chunk;
    if (stdout.includes("writer-held")) markReady(true);
  });
  try {
    assert.equal(await Promise.race([ready, done]), true, stderr);
    for (const runtime of ["dotnet", "node"]) {
      const result = await invoke(runtime, key, 13);
      assert.equal(result.status, "in_progress");
      assert.equal(result.callbackCalls, 0);
    }
    worker.stdin.end("commit\n");
    assert.equal((await done).code, 0, stderr);
    const first = JSON.parse(stdout.trim().split(/\r?\n/).at(-1));
    assert.equal(first.status, "executed");
    for (const other of ["dotnet", "node"]) await replay(other, key, 13, first);
    await checkRows(first, 1);
    console.log("PASS real cross-runtime lock timeout then replay");
  } finally {
    if (worker.exitCode === null && worker.signalCode === null) worker.kill();
    await done;
  }
  console.log("All 13 three-runtime SQL Server scenarios passed.");
} finally {
  await pool.close();
  try {
    await admin.request().batch("DROP DATABASE IF EXISTS [" + database + "]");
  } finally { await admin.close(); }
}
