# ADR-007 — Rate Limiting Delegated to KaririCode\RateLimiter

**Status:** Accepted
**Date:** 2026-09-30

## Context

The development line shipped `RateLimitMiddleware`, an in-memory sliding
window inside the middleware chain. Run against a real PHP 8.4 runtime, it
showed three problems:

1. Throttling was a failure (code 4050). Every throttled run spent a retry
   attempt, so a busy queue pushed healthy jobs into the dead-letter queue.
2. The window lived in one worker's memory: N workers allowed N times the
   limit.
3. It re-implemented rate limiting, which the framework provides in
   kariricode/rate-limiter.

## Decision

- `RateLimitMiddleware` is gone. `Integration\RateLimitedDriver` decorates
  a `QueueDriver`:

  ```php
use KaririCode\Queue\Integration\RateLimitedDriver;

  $driver = new RateLimitedDriver($redisDriver, $rateLimiter);
  ```

- `pop()` calls `RateLimiter::attempt(prefix . queue)` before touching the
  backend. A denied attempt returns `null`, which every worker treats as an
  empty queue: the job is never popped, so it keeps its place and its
  attempt count.
- Consume, then pop: the limit is never exceeded, even across processes that
  share a distributed limiter. A poll on an empty queue spends one token,
  which only under-uses the budget while the queue is idle.
- Granularity is per queue; limits per tenant or per job type are separate
  queues.
- Every other operation, inspection and batches included, goes straight to
  the inner driver, and so does the clock. The driver's name is the inner
  name plus `+rate-limited`.
- The driver types against the `Resilience\RateLimiter` port of
  kariricode/contract, which the package requires; kariricode/rate-limiter
  implements it. Throttled polls are counted as `queue.rate_limited`.
- Code 4050 is not assigned (ADR-012).

## Consequences

- Throttling never fails a job and never spends attempts.
- Limits are global when the limiter keeps its state in shared storage.
- A throttled queue holds the worker that consumes it. Symfony Messenger
  documents the same trade-off for rate-limited transports and recommends a
  dedicated worker; the same advice applies here.

## Alternatives Considered

- **A middleware that releases the job instead of failing it** (Laravel's
  `RateLimited` job middleware). Rejected: the job is popped and pushed back,
  which still spends an attempt and needs a release protocol.
- **Keep the in-memory limiter.** Rejected: limits per process, and a second
  rate-limiting implementation in the ecosystem.

## References

- https://github.com/symfony/symfony/pull/41171 (Symfony 6.2, rate-limited
  transports).
- https://laravel.com/docs/12.x/queues#rate-limiting
- kariricode/contract `Resilience\RateLimiter`, `RateLimitDecision`.
- ADR-003, ADR-012.
