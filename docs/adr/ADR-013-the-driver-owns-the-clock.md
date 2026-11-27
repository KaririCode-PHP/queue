# ADR-013: The Driver Owns the Clock

## Status: Accepted
## Date: 2026-10-01

## Context

Delays and leases are measured by the store (`RedisDriver` passes "now" into
its Lua script; `MemoryDriver` compares in memory), while `JobQueue` stamps
envelopes (`createdAt`, `processedAt`, `failedAt`) and UUIDv7 identifiers.
Each read the wall clock on its own, so tests of delayed jobs and expired
leases slept for over a second each (about 7.8 s across the suite), and the
queue and its store could disagree about "now". `JobQueue` and `RedisDriver`
were already at the four-parameter budget (Spec V4.3.3 §13).

## Decision

- `QueueDriver` exposes `public ClockInterface $clock { get; }` (PSR-20); the
  built-in drivers take it as a constructor argument, `SystemClock` by
  default, and decorators delegate to their inner driver.
- `JobQueue` reads time only from `$driver->clock`; envelopes receive the
  instant (`withProcessedAt()`, `withFailed($reason, $at)`) and identifiers
  come from `JobIdentifier::at($time)`.
- `RedisDriver`'s key prefix and lease move into `RedisDriverOptions`, which
  validates them, so the clock fits the parameter budget.
- `DeduplicationMiddleware` takes its own clock for the TTL window.

## Consequences

- One timeline per queue: the store and the stamps cannot disagree.
- The delay, lease and TTL tests move a manual clock; the suite runs in about
  2 s instead of sleeping.
- Custom drivers must expose a clock; decorators delegate it.

## References
- PHP-FIG PSR-20; RFC 9562 §5.7 (UUIDv7 timestamp).
- KaririCode Spec V4.3.3 §13, §19.2.
