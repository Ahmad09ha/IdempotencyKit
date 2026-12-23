// Dedicated CI: both real HTTP frameworks against ONE disposable database.
// Synthetic authentication is test-only. Never point this lab at production.
import "reflect-metadata";
import test, { before, after } from "node:test";
import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { spawn, execFile } from "node:child_process";
import { promisify } from "node:util";
import { createInterface } from "node:readline";
import { readFile, writeFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";
import { setTimeout as sleep } from "node:timers/promises";
import { runHttpBaseline, readRssMiB } from "../support/http-performance-baseline.mjs";
import { runSustainedHttpStress } from "../support/http-sustained-stress.mjs";
import { runHttpSoak, soakSeconds } from "../support/http-soak.mjs";
import pg from "pg";
import sql from "mssql";
import {
  Controller, Post, Module, Inject, Injectable, Req, Res, UseGuards, UnauthorizedException, ForbiddenException,
} from "@nestjs/common";
import { IdempotencyKitModule, Idempotent } from "@idempotencykit/nestjs";
import { NestFactory } from "@nestjs/core";
import { computeScopeKey, computeRequestFingerprint } from "@idempotencykit/core";
import { PostgresTransactionalExecutor, PostgresIdempotencyStore } from "@idempotencykit/postgres";
import { SqlServerTransactionalExecutor, SqlServerIdempotencyStore } from "@idempotencykit/sqlserver";
import { verifyOperationalReport } from "../support/operational-report-fixture.mjs";
import { PostgresTransactionalHttpModule, PostgresTransactionalHttpService } from "@idempotencykit/nestjs-postgres";
import { SqlServerTransactionalHttpModule, SqlServerTransactionalHttpService } from "@idempotencykit/nestjs-sqlserver";

const provider = process.env.IDEMPOTENCYKIT_INTEROP_PROVIDER;
assert.ok(["postgres", "sqlserver", "mysql"].includes(provider), "Run the dedicated relational interop CI.");
const mysql = provider === "mysql" ? await import("../../providers/mysql/http-lab.mjs") : null;
const pgMode = provider === "postgres";
const stress = process.env.IDEMPOTENCYKIT_STRESS === "1";
const poolLimit = stress ? 8 : 20;
const admission = mysql ? new mysql.MySqlTransactionQueue(poolLimit, 128, 3000) : null;
const scopeNamespace = "relational-http-crash-test";
const operationId = "create-order";
const subject = "crash-test-user";
const tenant = "crash-test-tenant";
const route = "/orders";
const scopeFor = key => computeScopeKey({
  namespace: scopeNamespace, operationId, principalId: subject, tenantId: tenant, clientKey: key,
});
const body = '{"quantity":2,"productId":50}';
const reordered = '{"productId":50,"quantity":2}';
const fingerprint = computeRequestFingerprint({ method: "POST", operationId, path: route, bodyJson: body });
const changed = '{"quantity":3,"productId":50}';
const hostDll = fileURLToPath(new URL(
  "../../../dotnet/tests/fixtures/IdempotencyKit.Relational.CrashHost/bin/Release/net10.0/IdempotencyKit.Relational.CrashHost.dll",
  import.meta.url,
));
let pool, app, dotnetBase, nestBase, dotnetConnection, runningHost, gate;
const phpBase = process.env.IK_HTTP_LAB === "1" ? "http://127.0.0.1:18931" : null;
const bases = () => phpBase ? [dotnetBase, nestBase, phpBase] : [dotnetBase, nestBase];
const hosts = new Set();
const newKey = () => "interop-" + randomUUID();

function deferred() {
  let resolve;
  const promise = new Promise(r => { resolve = r; });
  return { promise, resolve };
}

async function bounded(promise, ms, message) {
  let timer;
  try {
    return await Promise.race([promise, new Promise((_, reject) => {
      timer = setTimeout(() => reject(new Error(message)), ms);
    })]);
  } finally { clearTimeout(timer); }
}

function startHost(stage = "retry") {
  const child = spawn("dotnet", [hostDll, provider, stage], {
    env: { ...process.env, IDEMPOTENCYKIT_CRASH_DB: dotnetConnection },
    stdio: ["ignore", "pipe", "pipe"],
  });
  const listeners = new Map();
  const seen = new Map();
  let blockedCount=0;
  let stderr = "";
  child.stderr.on("data", data => { stderr = (stderr + data).slice(-4000); });
  const lines = createInterface({ input: child.stdout });
  lines.on("line", line => {
    for (const prefix of ["IK_CRASH_LISTENING:", "IK_CRASH_BLOCKED:"]) {
      if (line.startsWith(prefix)) {
        if(prefix==="IK_CRASH_BLOCKED:")blockedCount++;
        const value = line.slice(prefix.length);
        seen.set(prefix, value);
        listeners.get(prefix)?.resolve(value);
      }
    }
  });
  // Resolve rather than reject on process exit: no unhandled rejection if the
  // parent deliberately kills the host while no signal is being awaited.
  const exit = new Promise(resolve => {
    child.once("error", error => resolve({ error }));
    child.once("exit", (code, signal) => resolve({ code, signal }));
  });
  const host = {
    pid: child.pid,
    async waitForBlocked(count){
      const end=performance.now()+15000;
      while(blockedCount<count&&performance.now()<end){
        assert.equal(child.exitCode,null,"Kestrel exited while saturating pool");
        await sleep(20);
      }
      assert.equal(blockedCount,count,"All fixture connections must be held");
    },
    async wait(prefix) {
      if (seen.has(prefix)) return seen.get(prefix);
      const signal = deferred();
      listeners.set(prefix, signal);
      try {
        return await bounded(Promise.race([
          signal.promise, exit.then(status => {
            throw new Error("Kestrel exited before " + prefix + ": " + JSON.stringify(status) + " " + stderr);
          }),
        ]), 15000, "Kestrel did not emit " + prefix);
      } finally { listeners.delete(prefix); }
    },
    async stop() {
      if (child.exitCode === null && child.signalCode === null) child.kill("SIGKILL");
      const status = await bounded(exit, 10000, "Kestrel did not exit");
      lines.close();
      hosts.delete(host);
      return status;
    },
  };
  hosts.add(host);
  return host;
}

async function request(base, key, raw = body, authenticate = true) {
  const headers = { "Content-Type": "application/json", "Idempotency-Key": key };
  if (authenticate) headers["X-Test-User"] = subject;
  const response = await fetch(base + route, {
    method: "POST", headers, body: raw, signal: AbortSignal.timeout(20000),
  });
  return {
    status: response.status, location: response.headers.get("location"),
    retryAfter: response.headers.get("retry-after"),
    bytes: Buffer.from(await response.arrayBuffer()),
  };
}

function assertConflict(response) {
  assert.equal(response.status, 409, response.bytes.toString());
  assert.equal(JSON.parse(response.bytes).code, "IDEMPOTENCY_IN_PROGRESS");
  assert.ok(response.retryAfter);
}

async function requestWithRetry(base, key, raw = body) {
  for (let i = 0; i < 20; i++) {
    const r = await request(base, key, raw);
    if (r.status !== 409) return r;
    assertConflict(r);
    await sleep(100);
  }
  assert.fail("Same-key retries never completed.");
}

function assertCreated(r) {
  assert.equal(r.status, 201, r.bytes.toString());
  const payload = JSON.parse(r.bytes);
  assert.match(payload.id, /^[a-f0-9]{32}$/);
  assert.equal(payload.quantity, 2);
  assert.equal(r.location, route + "/" + payload.id);
}

function assertReplay(r, original) {
  assertCreated(r);
  assert.deepEqual(r.bytes, original.bytes);
  assert.equal(r.location, original.location);
}

async function readState(key) {
  const scope = scopeFor(key);
  let orders, records;
  if (mysql) {
    [orders] = await pool.execute("SELECT id, quantity FROM ik_crash_orders WHERE request_key=?", [key]);
    [records] = await pool.execute(
      "SELECT scope_key_hash, request_fingerprint, state, response_body FROM idempotencykit_records WHERE scope_key_hash=?",
      [scope]);
  } else if (pgMode) {
    orders = (await pool.query("SELECT id, quantity FROM ik_crash_orders WHERE request_key=$1", [key])).rows;
    records = (await pool.query(
      "SELECT scope_key_hash, request_fingerprint, state, response_body FROM idempotencykit_records WHERE scope_key_hash=$1",
      [scope],
    )).rows;
  } else {
    orders = (await pool.request().input("key", sql.VarChar(100), key)
      .query("SELECT id, quantity FROM dbo.ik_crash_orders WHERE request_key=@key")).recordset;
    records = (await pool.request().input("scope", sql.NVarChar(67), scope)
      .query("SELECT scope_key_hash, request_fingerprint, state, response_body FROM dbo.idempotencykit_records WHERE scope_key_hash=@scope")).recordset;
  }
  return { orders, records };
}

async function assertDurable(key, response, state = readState) {
  const { orders, records } = await state(key);
  assert.equal(orders.length, 1, "Exactly one business write");
  assert.equal(records.length, 1, "Exactly one idempotency row");
  assert.equal(orders[0].id, JSON.parse(response.bytes).id);
  assert.equal(orders[0].quantity, 2);
  assert.equal(records[0].state, "completed");
  assert.equal(records[0].scope_key_hash, scopeFor(key));
  assert.equal(records[0].request_fingerprint, fingerprint);
  assert.deepEqual(Buffer.from(records[0].response_body), response.bytes);
}

class TestAuth {
  canActivate(context) {
    const req = context.switchToHttp().getRequest();
    if (req.headers["x-test-user"] !== subject) throw new UnauthorizedException();
    if (mysql && req.headers['x-deny']) throw new ForbiddenException();
    req.user = { id: subject, tenantId: tenant };
    return true;
  }
}
Injectable()(TestAuth);

const HttpModule = mysql ? mysql.MySqlTransactionalHttpModule : pgMode ? PostgresTransactionalHttpModule : SqlServerTransactionalHttpModule;
const HttpService = mysql ? mysql.MySqlTransactionalHttpService : pgMode ? PostgresTransactionalHttpService : SqlServerTransactionalHttpService;
class Orders {
  constructor(service) { this.service = service; }
  async create(req, res) {
    return this.service.handleExpress(req, res, operationId, async (transaction, raw, request) => {
      const id = randomUUID().replaceAll("-", "");
      const key = request.headers["idempotency-key"];
      const { quantity, fixtureResponse } = JSON.parse(raw);
      if (mysql) {
        await transaction.execute("INSERT INTO ik_crash_orders (id, request_key, quantity) VALUES (?,?,?)",
          [id, key, quantity]);
      } else if (pgMode) {
        await transaction.query("INSERT INTO ik_crash_orders (id, request_key, quantity) VALUES ($1,$2,$3)",
          [id, key, quantity]);
      } else {
        await new sql.Request(transaction).input("id", sql.VarChar(32), id)
          .input("key", sql.VarChar(100), key).input("qty", sql.Int, quantity)
          .query("INSERT INTO dbo.ik_crash_orders (id, request_key, quantity) VALUES (@id,@key,@qty)");
      }
      const activeGate = gate;
      if (activeGate?.key === key) {
        activeGate.entered.resolve();
        await bounded(activeGate.release.promise, 18000, "Test did not release held transaction");
      }
      // Fixture-only response injection verifies rollback at the real HTTP boundary.
      return { statusCode: [204,205,206].includes(fixtureResponse) ? fixtureResponse : 201,
        contentType: "application/json",
        body: Buffer.from(JSON.stringify({ id, quantity })),
        headers: { Location: fixtureResponse === "unicode" ? route + "/\u0627" : route + "/" + id } };
    });
  }
}
Inject(HttpService)(Orders, undefined, 0);
Controller("orders")(Orders);
UseGuards(TestAuth)(Orders);
Post()(Orders.prototype, "create", Object.getOwnPropertyDescriptor(Orders.prototype, "create"));
Req()(Orders.prototype, "create", 0);
Res()(Orders.prototype, "create", 1);

before(async () => {
  // Deliberately use isolated, loopback-only CI services and reserved test DB names.
  const migration = await readFile(new URL(
    "../../../spec/sql/" + provider + "/001_idempotencykit_records.sql", import.meta.url,
  ), "utf8");
  if (mysql) {
    pool = mysql.createLabPool(poolLimit);
    dotnetConnection = "Server=127.0.0.1;Database=ik_lab;User ID=ik;Password=ik_tests_only;SslMode=None";
    await pool.query(migration);
    await pool.query("CREATE TABLE ik_crash_orders (id varchar(32) PRIMARY KEY, request_key varchar(100) NOT NULL, quantity int NOT NULL, INDEX(request_key)) ENGINE=InnoDB");
  } else if (pgMode) {
    const url = new URL(process.env.IDEMPOTENCYKIT_INTEROP_POSTGRES_URL);
    assert.equal(url.hostname, "127.0.0.1");
    assert.equal(url.pathname, "/idk_interop");
    dotnetConnection = process.env.IDEMPOTENCYKIT_INTEROP_DOTNET_DB;
    assert.match(dotnetConnection, /^Host=127\.0\.0\.1;Port=5432;Database=idk_interop;/);
    pool = new pg.Pool({ connectionString: url.href, max: poolLimit, ...(stress && { connectionTimeoutMillis: 3000 }) });
    pool.on("error", () => {}); // Request failures remain visible to the tests.
    await pool.query(migration);
    await pool.query("CREATE TABLE ik_crash_orders (id varchar(32) PRIMARY KEY, request_key varchar(100) NOT NULL, quantity integer NOT NULL)");
  } else {
    const password = process.env.IDEMPOTENCYKIT_INTEROP_SQLSERVER_PASSWORD;
    assert.ok(password);
    const db = "idk_interop_" + randomUUID().replaceAll("-", "");
    if (phpBase) await writeFile(process.env.IK_LARAVEL_DB_FILE, db, { flag: "wx", mode: 0o600 });
    const config = { server: "127.0.0.1", port: 1433, user: "sa", password,
      options: { encrypt: true, trustServerCertificate: true },
      pool: { max: poolLimit, min: 0, ...(stress && { acquireTimeoutMillis: 3000 }) }, connectionTimeout: 3000, requestTimeout: 15000 };
    let master;
    for (let attempt = 0; attempt < 80; attempt++) {
      const candidate = new sql.ConnectionPool({ ...config, database: "master" });
      try { master = await candidate.connect(); break; }
      catch (error) {
        await candidate.close().catch(() => {});
        if (attempt === 79) throw error;
        await sleep(1000);
      }
    }
    try {
      await master.request().query("CREATE DATABASE [" + db + "]");
    } finally { await master.close(); }
    pool = await new sql.ConnectionPool({ ...config, database: db }).connect();
    pool.on("error", () => {}); // Outage is asserted at the HTTP and durable-state boundaries.
    // CI password is supplied by this job; escape it as an ADO.NET quoted value.
    dotnetConnection = 'Server=127.0.0.1,1433;Database=' + db +
      ';User ID=sa;Password="' + password.replaceAll('"', '""') +
      '";Encrypt=True;TrustServerCertificate=True;Connect Timeout=5';
    await pool.request().query(migration);
    await pool.request().query("CREATE TABLE dbo.ik_crash_orders (id varchar(32) PRIMARY KEY, request_key varchar(100) NOT NULL, quantity int NOT NULL)");
  }
  if(stress) dotnetConnection += pgMode ? ";Maximum Pool Size=8;Timeout=3" : ";Max Pool Size=8;Connect Timeout=3";
  const executor = mysql ? new mysql.MySqlTransactionalExecutor(pool, 1000, admission) : pgMode ? new PostgresTransactionalExecutor(pool, 300) :
    new SqlServerTransactionalExecutor(pool, 300);
  class FixtureModule {}
  const standardImports = [], controllers = [Orders];
  if (mysql) {
    class Quotes {
      create() { return {id:randomUUID().replaceAll("-", "")}; }
    }
    Controller("quotes")(Quotes);
    UseGuards(TestAuth)(Quotes);
    const descriptor = Object.getOwnPropertyDescriptor(Quotes.prototype, "create");
    Post()(Quotes.prototype, "create", descriptor);
    Idempotent("create-quote")(Quotes.prototype, "create", descriptor);
    controllers.push(Quotes);
    standardImports.push(IdempotencyKitModule.forRoot({
      namespace:scopeNamespace, store:new mysql.MySqlIdempotencyStore(pool),
      resolveCaller:req => ({principalId:req.user.id, tenantId:req.user.tenantId}),
    }));
  }
  Module({ imports: [...standardImports, HttpModule.forRoot({
    namespace: scopeNamespace, executor, retentionMs: 3600000,
    resolveCaller: req => ({ principalId: req.user.id, tenantId: req.user.tenantId }),
  })], controllers })(FixtureModule);
  app = await NestFactory.create(FixtureModule, { rawBody: true, logger: false });
  await app.listen(0, "127.0.0.1");
  nestBase = "http://127.0.0.1:" + app.getHttpServer().address().port;
  runningHost = startHost();
  dotnetBase = await runningHost.wait("IK_CRASH_LISTENING:");
}, { timeout: 240000 });

after(async () => {
  gate?.release.resolve();
  await Promise.allSettled([...hosts].map(host => host.stop()));
  try { await app?.close(); }
  finally { if (pool) await (pgMode || mysql ? pool.end() : pool.close()); }
}, { timeout: 30000 });

test("MySQL Standard mode replays across every framework pair", {skip:!mysql, timeout:60000}, async () => {
  async function quote(base, key, raw, auth=true) {
    const headers = {"Content-Type":"application/json","Idempotency-Key":key};
    if (auth) headers["X-Test-User"] = subject;
    const result = await fetch(base + "/quotes", {method:"POST", body:raw, headers, signal:AbortSignal.timeout(10000)});
    return {status:result.status, bytes:await result.text()};
  }
  for (const first of bases()) {
    const key = newKey();
    const original = await quote(first,key,body);
    assert.equal(original.status,201,original.bytes);
    assert.match(JSON.parse(original.bytes).id,/^[a-f0-9]{32}$/);
    for (const second of bases().filter(base => base !== first)) {
      assert.deepEqual(await quote(second,key,reordered),original);
      assert.equal((await quote(second,key,changed)).status,422);
      assert.equal((await quote(second,key,body,false)).status,401);
    }
    const scope = computeScopeKey({namespace:scopeNamespace, operationId:"create-quote",
      principalId:subject, tenantId:tenant, clientKey:key});
    const [rows] = await pool.execute("SELECT state,response_body FROM idempotencykit_records WHERE scope_key_hash=?", [scope]);
    assert.equal(rows.length,1);
    assert.equal(rows[0].state,"completed");
    assert.equal(rows[0].response_body.toString(),original.bytes);
  }
});

test("Shared HTTP runtimes replay exact bytes, headers and canonical fingerprints", { timeout: 60000 }, async () => {
  for (const [first, second] of bases().flatMap(a => bases().filter(b => a !== b).map(b => [a,b]))) {
    const key = newKey();
    const original = await request(first, key);
    assertCreated(original);
    assertReplay(await request(second, key, reordered), original);
    assert.equal((await request(second, key, changed)).status, 422);
    assert.equal((await request(second, key, body, false)).status, 401);
    if (mysql) {
      const denied = await fetch(second + route, {method:"POST", body, signal:AbortSignal.timeout(10000),
        headers:{"Content-Type":"application/json", "Idempotency-Key":key, "X-Test-User":subject, "X-Deny":"1"}});
      assert.equal(denied.status, 403);
      await denied.arrayBuffer();
      assertReplay(await request(second,key),original);
    }
    await assertDurable(key, original);
  }
});

test("NestJS holds an uncommitted claim; Kestrel reports in-progress and then replays", { timeout: 60000 }, async () => {
  const key = newKey();
  gate = { key, entered: deferred(), release: deferred() };
  const pending = request(nestBase, key).then(r => ({ r }), error => ({ error }));
  try {
    await bounded(gate.entered.promise, 10000, "NestJS never entered business transaction");
    assertConflict(await request(dotnetBase, key, reordered));
  } finally {
    gate.release.resolve();
    gate = undefined;
  }
  const { r, error } = await pending;
  if (error) throw error;
  assertCreated(r);
  assertReplay(await request(dotnetBase, key, reordered), r);
  await assertDurable(key, r);
});

test("Kestrel dies before COMMIT while NestJS competes; same key recovers once", { timeout: 60000 }, async () => {
  const key = newKey();
  const holder = startHost("before-commit");
  let pending;
  try {
    const url = await holder.wait("IK_CRASH_LISTENING:");
    pending = request(url, key).then(r => ({ r }), error => ({ error }));
    assert.equal(await holder.wait("IK_CRASH_BLOCKED:"), "before-commit");
    assertConflict(await request(nestBase, key, reordered));
    const status = await holder.stop();
    assert.equal(status.signal, "SIGKILL");
    assert.ok((await pending).error, "Killed host must not deliver response");
    const recovered = await requestWithRetry(nestBase, key, reordered);
    assertCreated(recovered);
    assertReplay(await request(dotnetBase, key), recovered);
    await assertDurable(key, recovered);
  } finally { if (hosts.has(holder)) await holder.stop(); }
});

test("Kestrel dies after COMMIT; NestJS replays the original stored result", { timeout: 60000 }, async () => {
  const key = newKey();
  const holder = startHost("after-commit");
  try {
    const url = await holder.wait("IK_CRASH_LISTENING:");
    const pending = request(url, key).then(r => ({ r }), error => ({ error }));
    assert.equal(await holder.wait("IK_CRASH_BLOCKED:"), "after-commit");
    const { orders, records } = await readState(key);
    assert.equal(orders.length, 1);
    assert.equal(records.length, 1);
    assert.equal(records[0].state, "completed");
    const expected = { bytes: Buffer.from(records[0].response_body), location: route + "/" + orders[0].id };
    assert.equal((await holder.stop()).signal, "SIGKILL");
    assert.ok((await pending).error, "Killed host must not deliver response");
    const replay = await request(nestBase, key, reordered);
    assertReplay(replay, expected);
    await assertDurable(key, replay);
  } finally { if (hosts.has(holder)) await holder.stop(); }
});

test("24 concurrent mixed-framework requests produce one committed result", { timeout: 120000 }, async () => {
  const key = newKey();
  const results = await Promise.all(Array.from({ length: 24 }, (_, i) =>
    requestWithRetry(bases()[i % bases().length], key, i % 2 ? reordered : body),
  ));
  for (const result of results) assertReplay(result, results[0]);
  await assertDurable(key, results[0]);
});

test("bounded HTTP performance baseline preserves durable correctness", {
  skip: process.env.IDEMPOTENCYKIT_PERF_BASELINE !== "1",
  timeout: 180000,
}, async () => {
  for (const [runtime,base,pid,memScope] of [
    ["dotnet",dotnetBase,runningHost.pid,"Kestrel process RSS"],
    ["node",nestBase,process.pid,"NestJS + test/load-client process RSS"],
  ]) {
    await runHttpBaseline({provider,runtime,
      request:(k,alternate)=>request(base,k,alternate?reordered:body),
      verify:assertDurable,readRss:()=>readRssMiB(pid),memScope});
  }
});

test("sustained three-level HTTP load across each runtime", {skip:!stress,timeout:300000}, async()=>{
  for(const [runtime,base,pid,memScope] of [
    ["dotnet",dotnetBase,runningHost.pid,"Kestrel process RSS"],
    ["node",nestBase,process.pid,"NestJS + test/load-client process RSS"],
  ]){
    const stressResult = await runSustainedHttpStress({provider,runtime,
      request:(k,kind)=>request(base,k,kind==="changed"?changed:kind==="reordered"?reordered:body),
      verify:assertDurable,readRss:()=>readRssMiB(pid),memScope,
      readPool:runtime==="node" && mysql ? () => admission.snapshot() :
        runtime==="node"?()=>pgMode?
        {total:pool.totalCount,idle:pool.idleCount,waiting:pool.waitingCount}:
        {size:pool.size,available:pool.available,borrowed:pool.borrowed,pending:pool.pending}:()=>null});
    if (mysql && runtime === "node") {
      assert.deepEqual(admission.snapshot(), {active:0, waiting:0});
      for (const report of stressResult.reports) {
        assert.equal(report.statuses.transport ?? 0, 0);
        assert.equal(report.statuses[503] ?? 0, 0, "Unexpected refusal under bounded load");
      }
    }
  }
});

function assertUnavailable(r){
  assert.equal(r.status,503,r.bytes.toString());
  assert.equal(JSON.parse(r.bytes).code,"IDEMPOTENCY_TRANSACTION_UNAVAILABLE");
}
async function retryAfterStorage(base,key){
  const deadline=performance.now()+60000;
  for(let i=0;i<30&&performance.now()<deadline;i++){
    const r=await request(base,key);
    if(r.status===201){assertCreated(r);return r;}
    if(r.status===409)assertConflict(r);else assertUnavailable(r);
    await sleep(Math.min(250+i*150,2000));
  }
  assert.fail("Storage recovery did not complete");
}
test("exhaust NestJS connection pool then recover without duplicate writes", {skip:!stress,timeout:60000}, async()=>{
  const leases=[];
  const oldKey=newKey(),original=await request(nestBase,oldKey);
  assertCreated(original);
  const newOperation=newKey();
  try{
    for(let i=0;i<poolLimit;i++){
      if(mysql){
        const client=await pool.getConnection();
        leases.push(()=>client.release());
      }else if(pgMode){
        const client=await pool.connect();
        leases.push(()=>client.release());
      }else{
        const tx=new sql.Transaction(pool);
        await tx.begin();
        leases.push(()=>tx.rollback());
      }
    }
    // Real driver occupancy, not an artificial mocked timeout.
    if(mysql) assert.equal(leases.length,poolLimit);
    else if(pgMode){assert.equal(pool.totalCount,poolLimit);assert.equal(pool.idleCount,0);}
    else assert.equal(pool.borrowed,poolLimit);
    const responses=await Promise.all([request(nestBase,newOperation),request(nestBase,oldKey)]);
    for(const r of responses)assertUnavailable(r);
  }finally{
    await Promise.all(leases.map(release=>release()));
  }
  let missing=await readState(newOperation);
  assert.equal(missing.orders.length,0);assert.equal(missing.records.length,0);
  assertReplay(await retryAfterStorage(nestBase,oldKey),original);
  const recovered=await retryAfterStorage(nestBase,newOperation);
  assertReplay(await request(dotnetBase,newOperation),recovered);
  await assertDurable(newOperation,recovered);await assertDurable(oldKey,original);
  console.log("IDK_POOL_RECOVERY "+provider+" node");
});

test("exhaust Kestrel connection pool then recover on the same host", {skip:!stress,timeout:90000}, async()=>{
  const holder=startHost("pool-hold");
  let pending=[];
  try{
    const base=await holder.wait("IK_CRASH_LISTENING:");
    const oldKey=newKey(),original=await request(base,oldKey);
    assertCreated(original);
    const heldKeys=Array.from({length:poolLimit},()=> "pool-held-"+randomUUID());
    pending=heldKeys.map(key=>request(base,key).then(r=>({r}),error=>({error})));
    await holder.waitForBlocked(poolLimit);
    const newOperation=newKey();
    // The fixture holds all eight leased physical connections for 12 seconds.
    // Connection acquisition timeout is 3 seconds; no extra connection is available.
    const responses=await Promise.all([request(base,newOperation),request(base,oldKey)]);
    for(const r of responses)assertUnavailable(r);
    const results=await Promise.all(pending);
    for(let i=0;i<results.length;i++){
      if(results[i].error)throw results[i].error;
      assertCreated(results[i].r);
      await assertDurable(heldKeys[i],results[i].r);
    }
    const missing=await readState(newOperation);
    assert.equal(missing.orders.length,0);assert.equal(missing.records.length,0);
    assertReplay(await retryAfterStorage(base,oldKey),original);
    const recovered=await retryAfterStorage(base,newOperation);
    assertReplay(await request(nestBase,newOperation),recovered);
    await assertDurable(newOperation,recovered);await assertDurable(oldKey,original);
    console.log("IDK_POOL_RECOVERY "+provider+" dotnet");
  }finally{
    if(hosts.has(holder))await holder.stop();
    await Promise.allSettled(pending);
  }
});

const laravelRecovery = phpBase && process.env.IK_LARAVEL_RECOVERY === "1";

async function laravelLab(engine, file, state) {
  const workers = [];
  const runtime = process.env.IK_ELOQUENT === "1" ? "eloquent" : "laravel";
  const verify = (key, response) => assertDurable(key, response, state);
  const router = fileURLToPath(new URL("../../../php/laravel-tests/router.php", import.meta.url));

  async function start(window = "") {
    const address = "127.0.0.1:" + (19000 + workers.length);
    const child = spawn("php", ["-S", address, router], {
      env: {...process.env, IK_LARAVEL_PAUSE: window, IK_SQLITE_LAB_FILE: file},
      stdio: ["ignore", "ignore", "pipe"],
    });
    const ready = deferred(), blocked = deferred();
    const exited = new Promise(resolve => child.once("exit", (code, signal) => resolve(signal ?? code)));
    const host = {base: "http://" + address, pid: child.pid, blocked: blocked.promise,
      stop() { if (child.exitCode === null && !child.signalCode) child.kill("SIGKILL"); return exited; }};
    workers.push(host);
    const lines = createInterface({input: child.stderr});
    lines.on("line", line => {
      if (line.includes("Development Server") && line.includes("started")) ready.resolve();
      if (line.endsWith("IK_LARAVEL_BLOCKED:" + window)) blocked.resolve();
      if (/Fatal error|Uncaught|Failed to listen/.test(line)) console.error(line);
    });
    await bounded(ready.promise, 10000, "PHP host failed to start");
    return host;
  }

  try {
    for (let i = 0; i < 4; i++) await start();
    const live = workers.slice();
    const base = live[0].base;
    for (const window of ["before-commit", "after-commit"]) {
      const holder = await start(window);
      const key = newKey();
      const pending = request(holder.base, key).then(r => ({r}), error => ({error}));
      await bounded(holder.blocked, 10000, "No Laravel barrier at " + window);
      let expected;
      if (window === "before-commit") {
        const competing = await request(base, key, reordered);
        if (file) assertUnavailable(competing);
        else assertConflict(competing);
      } else {
        const {orders, records} = await state(key);
        assert.equal(orders.length, 1);
        assert.equal(records.length, 1);
        assert.equal(records[0].state, "completed");
        expected = {bytes: Buffer.from(records[0].response_body), location: route + "/" + orders[0].id};
      }
      assert.equal(await holder.stop(), "SIGKILL");
      assert.ok((await pending).error, "Killed host delivered HTTP response");
      if (!expected) {
        const rolledBack = await state(key);
        assert.equal(rolledBack.orders.length, 0);
        assert.equal(rolledBack.records.length, 0);
      }
      const result = await retryAfterStorage(file ? base : nestBase, key);
      if (expected) assertReplay(result, expected);
      if (!file) assertReplay(await request(dotnetBase, key), result);
      assertReplay(await request(live[1].base, key, reordered), result);
      await verify(key, result);
      console.log("Laravel SIGKILL", engine, runtime, window, "verified");
    }

    const hot = newKey();
    const results = await Promise.all(Array.from({length:24}, (_, i) =>
      requestWithRetry(live[i % live.length].base, hot, i % 2 ? reordered : body)));
    for (const result of results) assertReplay(result, results[0]);
    await verify(hot, results[0]);

    let index = 0;
    const options = {
      provider: engine, runtime, verify,
      request: (key, kind) => request(live[index++ % live.length].base, key,
        kind === "changed" ? changed : kind === "reordered" ? reordered : body),
      readRss: () => live.reduce((sum, host) => sum + readRssMiB(host.pid), 0),
      memScope: "Four PHP server processes, summed RSS",
    };
    await runSustainedHttpStress(options);
    if (mysql && soakSeconds()) await runHttpSoak(options);
  } finally {
    await Promise.all(workers.map(host => host.stop()));
  }
}

test("Laravel recovery and sustained relational load", {skip: !laravelRecovery, timeout: 650000},
  () => laravelLab(provider, "", readState));

test("Laravel recovery and sustained SQLite load", {skip: !laravelRecovery || !pgMode, timeout: 300000}, async () => {
  const { DatabaseSync } = await import("node:sqlite");
  const { mkdtemp, rm } = await import("node:fs/promises");
  const { tmpdir } = await import("node:os");
  const dir = await mkdtemp(tmpdir() + "/ik-laravel-");
  const file = dir + "/orders.db";
  const db = new DatabaseSync(file);
  try {
    db.exec("PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA busy_timeout=5000");
    db.exec(await readFile(new URL("../../../php/packages/sqlite/migrations/001_idempotencykit_records.sql", import.meta.url), "utf8"));
    db.exec("CREATE TABLE ik_crash_orders (id TEXT PRIMARY KEY, request_key TEXT NOT NULL, quantity INTEGER NOT NULL)");
    const orders = db.prepare("SELECT id, quantity FROM ik_crash_orders WHERE request_key=?");
    const records = db.prepare("SELECT * FROM idempotencykit_records WHERE scope_key_hash=?");
    await laravelLab("sqlite", file, key => ({orders: orders.all(key), records: records.all(scopeFor(key))}));
  } finally {
    db.close();
    await rm(dir, {recursive:true, force:true});
  }
});

test("actual disposable database stop/start: fail closed and same-key recovery", {
  skip:!stress,timeout:240000,
},async()=>{
  const container=process.env.IDEMPOTENCYKIT_OUTAGE_CONTAINER;
  assert.equal(process.env.GITHUB_ACTIONS,"true","Only the dedicated CI service may be stopped");
  assert.match(container??"",/^[a-f0-9]{64}$/);
  const run=promisify(execFile);
  const docker=async(...args)=>(await run("docker",args,{timeout:45000})).stdout.trim();
  const image=await docker("inspect","--format","{{.Config.Image}}",container);
  if (mysql) assert.ok(["mysql:8.4","mariadb:11.4"].includes(image));
  else assert.equal(image,pgMode?"postgres:17":"mcr.microsoft.com/mssql/server:2022-latest");
  const oldKey=newKey(),original=await request(dotnetBase,oldKey);
  assertCreated(original);
  assertReplay(await request(nestBase,oldKey),original);
  const phpKeys = laravelRecovery ? [newKey()] : [];
  if (laravelRecovery) assertReplay(await request(phpBase, oldKey), original);
  const freshDotnet=newKey(),freshNode=newKey(),interrupted=newKey();
  // A live Node transaction has already inserted its order, but has not committed.
  gate={key:interrupted,entered:deferred(),release:deferred()};
  const active=request(nestBase,interrupted).then(r=>({r}),error=>({error}));
  let stopped=false;
  try{
    await bounded(gate.entered.promise,10000,"No active transaction to interrupt");
    await docker("stop","--time","10",container);
    stopped=true;
    assert.equal(await docker("inspect","--format","{{.State.Running}}",container),"false");
    gate.release.resolve();gate=undefined;
    const cut=await active;
    if(cut.r)assertUnavailable(cut.r);
    else assert.ok(cut.error,"Interrupted operation must not deliver success");
    const offline=await Promise.all([
      request(dotnetBase,freshDotnet),request(dotnetBase,oldKey),
      request(nestBase,freshNode),request(nestBase,oldKey),
      ...phpKeys.flatMap(k => [request(phpBase,k), request(phpBase,oldKey)]),
    ]);
    for(const r of offline)assertUnavailable(r);
    console.log("IDK_DATABASE_OFFLINE "+provider+" "+offline.length+" fail-closed");
  }finally{
    gate?.release.resolve();gate=undefined;
    // Start the exact existing CI service; never remove it or create a new DB.
    if(stopped||await docker("inspect","--format","{{.State.Running}}",container)==="false")
      await docker("start",container);
    await active;
  }
  const deadline=performance.now()+60000;
  for(;;){
    try{
      if(pgMode || mysql)await pool.query("SELECT 1");else await pool.request().query("SELECT 1");
      break;
    }catch(e){if(performance.now()>deadline)throw e;await sleep(1000);}
  }
  // Durable proof before any retry: the interrupted transaction rolled back.
  for(const key of [interrupted,freshDotnet,freshNode,...phpKeys]){
    const state=await readState(key);
    assert.equal(state.orders.length,0);assert.equal(state.records.length,0);
  }
  assertReplay(await retryAfterStorage(dotnetBase,oldKey),original);
  assertReplay(await retryAfterStorage(nestBase,oldKey),original);
  if (laravelRecovery) assertReplay(await retryAfterStorage(phpBase,oldKey),original);
  for(const [base,other,key] of [
    ...phpKeys.map(k => [phpBase,nestBase,k]),
    [dotnetBase,nestBase,freshDotnet],[nestBase,dotnetBase,freshNode],[nestBase,dotnetBase,interrupted],
  ]){
    const recovered=await retryAfterStorage(base,key);
    assertReplay(await retryAfterStorage(other,key),recovered);
    await assertDurable(key,recovered);
  }
  await assertDurable(oldKey,original);
  console.log("IDK_DATABASE_RECOVERY "+provider+" original replay + "+(3+phpKeys.length)+" safe recoveries");
});

test("read-only operational health report classifies live, expired and uncertain records", {skip:!stress || !!mysql,timeout:30000},async()=>{
  const query=await readFile(new URL("../../../ops/sql/"+provider+"/record-health.sql",import.meta.url),"utf8");
  const store=pgMode?new PostgresIdempotencyStore(pool):new SqlServerIdempotencyStore(pool);
  await verifyOperationalReport({provider,store,
    async runReport(){
      if(!pgMode)return (await pool.request().query(query)).recordset;
      const client=await pool.connect();
      try{
        await client.query("BEGIN READ ONLY");
        const result=await client.query(query);
        await client.query("COMMIT");
        return result.rows;
      }catch(e){await client.query("ROLLBACK");throw e;}
      finally{client.release();}
    },
    async expire(key,bucket){
      if(pgMode){
        const clause=bucket==="processing_expired"?
          "created_at=clock_timestamp()-interval '2 minutes',lease_expires_at=clock_timestamp()-interval '1 minute'":
          "created_at=clock_timestamp()-interval '3 minutes',completed_at=clock_timestamp()-interval '2 minutes',expires_at=clock_timestamp()-interval '1 minute'";
        assert.equal((await pool.query("UPDATE idempotencykit_records SET "+clause+" WHERE scope_key_hash=$1",[key])).rowCount,1);
      }else{
        const clause=bucket==="processing_expired"?
          "created_at=DATEADD(minute,-2,SYSUTCDATETIME()),lease_expires_at=DATEADD(minute,-1,SYSUTCDATETIME())":
          "created_at=DATEADD(minute,-3,SYSUTCDATETIME()),completed_at=DATEADD(minute,-2,SYSUTCDATETIME()),expires_at=DATEADD(minute,-1,SYSUTCDATETIME())";
        assert.equal((await pool.request().input("key",sql.NVarChar(67),key)
          .query("UPDATE dbo.idempotencykit_records SET "+clause+" WHERE scope_key_hash=@key")).rowsAffected[0],1);
      }
    },
    async readStates(keys){
      const states=[];
      for(const key of keys){
        const rows=pgMode?(await pool.query("SELECT state FROM idempotencykit_records WHERE scope_key_hash=$1",[key])).rows:
          (await pool.request().input("key",sql.NVarChar(67),key).query("SELECT state FROM dbo.idempotencykit_records WHERE scope_key_hash=@key")).recordset;
        assert.equal(rows.length,1);states.push(rows[0].state);
      }
      return states;
    },
  });
});

test("impossible JSON wire statuses and nonportable headers fail before HTTP commit", {timeout:60000},async()=>{
  for(const base of bases()){
    for(const fixtureResponse of [204,205,206,"unicode"]){
      const k=newKey(),raw=JSON.stringify({quantity:2,productId:50,fixtureResponse});
      assertUnavailable(await request(base,k,raw));
      const state=await readState(k);
      assert.equal(state.orders.length,0);
      assert.equal(state.records.length,0);
      const recovered=await request(base,k);
      assertCreated(recovered);
      assertReplay(await request(base===dotnetBase?nestBase:dotnetBase,k,reordered),recovered);
      await assertDurable(k,recovered);
    }
  }
});
test("time-bounded soak with sampled memory and drained pools", {skip:soakSeconds()===0,timeout:900000},async()=>{
  for(const [runtime,base,pid,memScope] of [
    ["dotnet",dotnetBase,runningHost.pid,"Kestrel process RSS"],
    ["node",nestBase,process.pid,"NestJS + test/load-client process RSS"],
  ]){
    const soak = await runHttpSoak({provider,runtime,
      request:(k,kind)=>request(base,k,kind==="changed"?changed:kind==="reordered"?reordered:body),
      verify:assertDurable,readRss:()=>readRssMiB(pid),memScope,
      readPool:runtime==="node" && mysql ? () => admission.snapshot() :
        runtime==="node"?()=>pgMode?
        {total:pool.totalCount,idle:pool.idleCount,waiting:pool.waitingCount}:
        {size:pool.size,available:pool.available,borrowed:pool.borrowed,pending:pool.pending}:()=>null});
    if (mysql && runtime === "node") {
      assert.equal(soak.report.statuses[503] ?? 0, 0);
      assert.deepEqual(admission.snapshot(), {active:0, waiting:0});
    }
  }
});
