import assert from "node:assert/strict";
import { randomUUID, createHash } from "node:crypto";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { readFile } from "node:fs/promises";
import mysql from "mysql2/promise";

assert.equal(process.env.IK_MYSQL_LAB, "1");
const db = await mysql.createConnection({host:"127.0.0.1", user:"ik", password:"ik_tests_only", database:"ik_lab"});
const fixture = JSON.parse(await readFile("spec/fixtures/transactional-provider-v1.json","utf8"));
const commands = [
  ["dotnet", "dotnet/tests/fixtures/MySqlHost/bin/Release/net10.0/MySqlHost.dll"],
  ["node", "typescript/providers/mysql/worker.mjs"],
  ["php", "php/mysql-tests/worker.php"],
];
const hash = () => "v1:" + createHash("sha256").update(randomUUID()).digest("hex");
const fp = hash();
async function run(i, mode, key, fingerprint = fp, token) {
  const [cmd, file] = commands[i];
  const args = [file, mode, key, fingerprint];
  if (token) args.push(token);
  const {stdout} = await promisify(execFile)(cmd, args, {timeout:25000});
  const r = JSON.parse(stdout);
  r.status = String(r.status).replaceAll("_","").toLowerCase();
  if (["executed","replayed","completed"].includes(r.status)) {
    assert.equal(r.code, 201);
    assert.equal(r.body, '{ "ok":"تم" }');
    assert.equal(r.location, "/orders/1");
  } else assert.equal(r.body, null);
  if (mode === "tx") {
    const contract = fixture.statuses.find(x => x.dotnet.toLowerCase() === r.status);
    assert.ok(contract);
    assert.equal(r.calls, contract.callback === "once" ? 1 : 0);
    assert.equal(r.body !== null, contract.response);
  }
  return r;
}
async function expect(status, ...args) {
  const result = await run(...args);
  assert.equal(result.status, status, args.slice(0,2).join(" "));
  return result;
}
async function counts(key, orders, records) {
  const [[row]] = await db.execute(
    "SELECT (SELECT COUNT(*) FROM ik_orders WHERE k=?) AS n, " +
    "(SELECT COUNT(*) FROM idempotencykit_records WHERE scope_key_hash=?) AS r", [key,key]);
  assert.equal(row.n, orders);
  assert.equal(row.r, records);
}
try {
  console.log((await db.query("SELECT VERSION() AS engine"))[0]);
  const schema = await readFile("spec/sql/mysql/001_idempotencykit_records.sql","utf8");
  await db.query(schema);
  await db.query(schema);
  await db.query("CREATE TABLE ik_orders (k VARCHAR(67) NOT NULL) ENGINE=InnoDB");
  for (const i of [0,1,2]) {
    const next = (i+1)%3, other = (i+2)%3;
    const key = hash();
    await expect("executed", i, "tx", key);
    for (const reader of [next,other]) {
      await expect("replayed", reader, "tx", key);
      await expect("completed", reader, "claim", key);
      await expect("fingerprintmismatch", reader, "tx", key, hash());
    }
    await counts(key,1,1);
    const standard = hash();
    const {token} = await expect("acquired",i,"claim",standard);
    await expect("inprogress",next,"tx",standard);
    await expect("fingerprintmismatch",other,"claim",standard,hash());
    await expect("false",other,"complete",standard,fp,randomUUID());
    await expect("true",next,"extend",standard,fp,token);
    await expect("true",other,"complete",standard,fp,token);
    await expect("replayed",i,"tx",standard);
    await expect("false",next,"uncertain",standard,fp,token);
    await counts(standard,0,1);
    const expired = hash();
    const lease = await expect("acquired",i,"claim",expired);
    await db.execute("UPDATE idempotencykit_records SET lease_expires_at=UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE scope_key_hash=?", [expired]);
    await expect("false",i,"extend",expired,fp,lease.token);
    await expect("false",next,"complete",expired,fp,lease.token);
    await expect("uncertain",other,"claim",expired);
    await expect("uncertain",i,"tx",expired);
    const marked = hash();
    const owner = await expect("acquired",i,"claim",marked);
    await expect("true",other,"uncertain",marked,fp,owner.token);
    await expect("uncertain",next,"tx",marked);
    await db.execute("UPDATE idempotencykit_records SET completed_at=UTC_TIMESTAMP(6)-INTERVAL 2 SECOND, expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE scope_key_hash=?", [standard]);
    await expect("1",i,"purge",standard);
    await counts(standard,0,0);
    await counts(expired,0,1);
    for (const mode of ["abort","invalid"]) {
      const rollback = hash();
      await assert.rejects(run(i,mode,rollback), mode === "abort" ? /injected abort/ : /successful JSON|Unsupported stored JSON|Only JSON 2xx/);
      await counts(rollback,0,0);
      await expect("executed",next,"tx",rollback);
      await counts(rollback,1,1);
    }
    console.log(commands[i][0], "standard, replay, fencing, expiry, cleanup, rollback and retry passed");
  }
  const shared = hash();
  const claims = await Promise.all(Array.from({length:12}, (_,i) => run(i%3,"claim",shared)));
  const winners = claims.filter(r => r.status === "acquired");
  assert.equal(winners.length,1);
  assert.equal(claims.filter(r => r.status === "inprogress").length,11);
  await expect("true",0,"complete",shared,fp,winners[0].token);
  for (const i of [0,1,2]) await expect("completed",i,"claim",shared);
  await counts(shared,0,1);
  console.log("12 concurrent Standard claims passed with one owner");

  const held = hash();
  await db.beginTransaction();
  await db.execute("INSERT INTO idempotencykit_records (scope_key_hash,request_fingerprint,state,owner_token,lease_expires_at) VALUES (?,?,'processing',?,UTC_TIMESTAMP(6)+INTERVAL 1 DAY)", [held,fp,randomUUID()]);
  await Promise.all([0,1,2].map(i => expect("inprogress",i,"tx",held)));
  await db.rollback();
  await counts(held,0,0);
  const race = await Promise.all(Array.from({length:24}, (_,i) => run(i%3,"tx",held)));
  assert.equal(race.filter(r => r.status === "executed").length,1);
  assert.ok(race.every(r => ["executed","replayed","inprogress"].includes(r.status)));
  await counts(held,1,1);
  for (const i of [0,1,2]) await expect("replayed",i,"tx",held);
  console.log("Lock timeout and 24 mixed workers passed with one durable order");
} finally { await db.end(); }
