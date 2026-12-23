/** Admission before checkout. Use one queue per dedicated, fail-fast mysql2 pool. */
export class MySqlTransactionQueue {
  private active = 0;
  private readonly waiting = new Set<() => void>();

  constructor(private readonly limit: number, private readonly maxWaiting: number,
    private readonly waitMs: number) {
    if (!Number.isSafeInteger(limit) || limit < 1 ||
        !Number.isSafeInteger(maxWaiting) || maxWaiting < 0 ||
        !Number.isSafeInteger(waitMs) || waitMs < 1 || waitMs > 2_147_483_647)
      throw new RangeError("Invalid MySQL queue bounds.");
  }

  snapshot() {
    return {active: this.active, waiting: this.waiting.size};
  }

  private acquire(): Promise<void> {
    if (this.active < this.limit) {
      this.active++;
      return Promise.resolve();
    }
    if (this.waiting.size >= this.maxWaiting)
      return Promise.reject(new Error("MySQL transaction queue is full."));

    return new Promise<void>((resolve, reject) => {
      const deadline = performance.now() + this.waitMs;
      const expire = () => {
        this.waiting.delete(grant);
        reject(new Error("MySQL transaction queue wait expired."));
      };
      const timer = setTimeout(expire, this.waitMs);
      const grant = () => {
        clearTimeout(timer);
        this.waiting.delete(grant);
        // Timers can run late on a busy event loop.
        if (performance.now() >= deadline) return expire();
        this.active++;
        resolve();
      };
      this.waiting.add(grant);
    });
  }

  async run<T>(operation: () => Promise<T>): Promise<T> {
    await this.acquire();
    try {
      return await operation();
    } finally {
      this.active--;
      while (this.active < this.limit && this.waiting.size) {
        this.waiting.values().next().value!();
      }
    }
  }
}
