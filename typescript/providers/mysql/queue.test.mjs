import test from "node:test";
import assert from "node:assert/strict";
import { MySqlTransactionQueue, MySqlTransactionalExecutor } from "./dist/index.js";

test("FIFO, bounded backlog and release on callback failure", async () => {
  const q = new MySqlTransactionQueue(1, 2, 5000);
  const gate = Promise.withResolvers();
  const order = [];
  const active = q.run(() => gate.promise);
  const first = q.run(async () => { order.push(1); throw new Error("abort"); });
  const second = q.run(async () => { order.push(2); });
  await assert.rejects(q.run(async () => assert.fail("overflow admitted")), /full/);
  assert.deepEqual(q.snapshot(), {active:1, waiting:2});
  gate.resolve();
  await active;
  await assert.rejects(first, /abort/);
  await second;
  assert.deepEqual(order, [1,2]);
  assert.deepEqual(q.snapshot(), {active:0, waiting:0});
});

test("expired attempts never reach checkout after the slot opens", async () => {
  const q = new MySqlTransactionQueue(1, 1, 25);
  const gate = Promise.withResolvers();
  const active = q.run(() => gate.promise);
  let checkouts = 0;
  const pool = {async getConnection() { checkouts++; throw new Error("offline"); }};
  const executor = new MySqlTransactionalExecutor(pool, 1000, q);
  const hash = "v1:" + "a".repeat(64);
  const attempt = () => executor.execute(hash, hash, () => assert.fail(), 1000);
  await assert.rejects(attempt(), /expired/);
  gate.resolve();
  await active;
  assert.equal(checkouts, 0);
  await assert.rejects(attempt(), /offline/);
  assert.equal(checkouts, 1);
  assert.deepEqual(q.snapshot(), {active:0, waiting:0});
});
