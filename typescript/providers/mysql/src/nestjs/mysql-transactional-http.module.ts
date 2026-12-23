import { DynamicModule, Module } from "@nestjs/common";
import { MySqlTransactionalHttpService } from "./mysql-transactional-http.service.js";
import {
  MYSQL_TRANSACTIONAL_HTTP_OPTIONS,
} from "./mysql-transactional-http-options.js";
import type {
  MySqlTransactionalHttpOptions,
} from "./mysql-transactional-http-options.js";

/**
 * Separate from the Standard-mode global interceptor. Transactional endpoints
 * MUST call MySqlTransactionalHttpService.handleExpress directly.
 */
@Module({})
export class MySqlTransactionalHttpModule {
  static forRoot(options: MySqlTransactionalHttpOptions): DynamicModule {
    if (!options || !options.namespace?.trim() || !options.executor ||
        typeof options.resolveCaller !== "function")
      throw new Error("namespace, executor, and trusted resolveCaller are required.");

    const retention = options.retentionMs ?? 86_400_000;
    if (!Number.isSafeInteger(retention) ||
        retention < 1 || retention > 31_536_000_000)
      throw new RangeError("Retention must be between 1 ms and 365 days.");

    return {
      module: MySqlTransactionalHttpModule,
      providers: [
        { provide: MYSQL_TRANSACTIONAL_HTTP_OPTIONS, useValue: options },
        MySqlTransactionalHttpService,
      ],
      exports: [MySqlTransactionalHttpService],
    };
  }
}
