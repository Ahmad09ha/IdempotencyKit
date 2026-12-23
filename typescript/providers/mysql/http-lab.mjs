import mysql from "mysql2/promise";
export { MySqlTransactionQueue, MySqlTransactionalExecutor, MySqlIdempotencyStore } from "./dist/index.js";
export { MySqlTransactionalHttpModule, MySqlTransactionalHttpService } from "./dist/nestjs/index.js";

export function createLabPool(limit) {
  if (process.env.IK_MYSQL_LAB !== "1") throw new Error("Disposable CI only");
  return mysql.createPool({
    host: "127.0.0.1", user: "ik", password: "ik_tests_only", database: "ik_lab",
    connectionLimit: limit, waitForConnections: false, connectTimeout: 3000,
  });
}
