# ADR-007: Rate Limiting Delegated to KaririCode\RateLimiter

## Status: Accepted
## Date: 2026-09-30

## Context

The 4.0.0 development line shipped `RateLimitMiddleware`, an in-memory
sliding-window log inside the middleware chain. Review against a real
PHP 8.4 runtime found three problems:

1. Throttling was reported as a failure (`QueueException` 4050). Every
   throttled run consumed a retry attempt, so a busy queue pushed healthy
   jobs into the dead-letter queue.
2. The window lived in one worker's memory: N workers allowed N × limit.
3. It re-implemented rate limiting, which the framework already provides
   in `kariricode/rate-limiter` (error range 8300–8399).

## Decision

Remove `RateLimitMiddleware`. Add `Integration\RateLimitedDriver`, a
`QueueDriver` decorator:

```php
$driver = new RateLimitedDriver(new RedisDriver($redis), $rateLimiter);
```

- `pop()` calls `RateLimiter::attempt(prefix . queue)` before touching the
  backend. A denied token returns `null`, which every worker already treats
  as an empty queue (adaptive backoff). The job is never popped: it keeps
  its position and its attempt count.
- Consume, then pop: the limit is never exceeded, even across processes
  that share a distributed limiter. A poll on an empty queue spends one
  token, which only under-uses the budget while the queue is idle.
- Granularity is per queue. Limits per tenant or per job type are
  modelled as separate queues.
- The driver types against the `KaririCode\Contract\Resilience\RateLimiter`
  port (`kariricode/contract` 2.10, Spec V4.0 §13.1); `kariricode/rate-limiter`
  4.0 implements it.
- Metric: `queue.rate_limited`. Code 4050 is no longer raised; the
  4050–4059 range stays reserved.

## Alternatives Considered

- **Middleware that releases instead of failing** — the model of
  Laravel's `RateLimited` job middleware: the job is popped, found to be
  over the limit and pushed back, which still consumes an attempt.
  Rejected: needs a release protocol and still burns attempts.
- **Keep the in-memory limiter** — rejected: per-process limits and a
  second rate-limiting implementation in the ecosystem.

## Consequences

### Positive
- Throttling never fails a job and never spends attempts.
- Limits are global when the RateLimiter uses shared storage.

### Negative
- A throttled queue blocks the worker that consumes it. Symfony Messenger
  documents the same trade-off for rate-limited transports and recommends
  a dedicated worker; the same advice applies here.
- `kariricode/contract` (port) and `kariricode/rate-limiter` (implementation)
  become `suggest` dependencies.

## References
- Symfony Messenger — transport rate limiter (PR #41171, Symfony 6.2):
  https://github.com/symfony/symfony/pull/41171
- Laravel — job middleware, rate limiting:
  https://laravel.com/docs/12.x/queues#rate-limiting
- kariricode/contract 2.10.0 — `Resilience\RateLimiter`, `RateLimitDecision`
- ADR-003 — Optional ecosystem bridges
