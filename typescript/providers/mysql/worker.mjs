import mysql from "mysql2/promise";
import { MySqlIdempotencyStore, MySqlTransactionalExecutor } from "./dist/index.js";

if (process.env.IK_MYSQL_LAB !== "1") throw new Error("Disposable CI only");
const pool = mysql.createPool({host:"127.0.0.1", user:"ik", password:"ik_tests_only", database:"ik_lab"});
const store = new MySqlIdempotencyStore(pool);
const executor = new MySqlTransactionalExecutor(pool, 1000);
const [mode, key, fp, owner] = process.argv.slice(2);
const response = {statusCode:mode === "invalid" ? 204 : 201, contentType:"application/json",
  body:Buffer.from('{ "ok":"تم" }'), headers:{location:"/orders/1"}};
let calls = 0;
try {
  const operations = {
    claim: () => store.tryClaim(key, fp, 300000),
    complete: () => store.tryComplete(key, fp, owner, response, 300000),
    extend: () => store.tryExtendLease(key, owner, 300000),
    uncertain: () => store.tryMarkUncertain(key, fp, owner),
    purge: () => store.purgeExpiredCompleted(1),
    tx: () => executor.execute(key, fp, async db => {
      calls++;
      await db.execute("INSERT INTO ik_orders(k) VALUES (?)", [key]);
      if (mode === "abort") throw new Error("injected abort");
      return response;
    }, 300000),
  };
  const result = await (operations[mode] ?? operations.tx)();
  const r = result.response;
  console.log(JSON.stringify({status:result.status ?? result, calls, token:result.ownerToken,
    body:r ? Buffer.from(r.body).toString() : null, location:r?.headers.location, code:r?.statusCode}));
} finally { await pool.end(); }
