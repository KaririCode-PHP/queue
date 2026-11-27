# ADR-013 — The Driver Owns the Clock

**Status:** Accepted
**Date:** 2026-10-01

## Context

Delays and leases are measured by the store (`RedisDriver` passes "now" to
its Lua script; `MemoryDriver` compares in memory), while `JobQueue` stamps
envelopes (`createdAt`, `processedAt`, `failedAt`) and UUIDv7 identifiers.
Each read the wall clock on its own, so tests of delayed jobs and expired
leases slept over a second each (about 7.8 s across the suite), and the
queue and its store could disagree about "now". `JobQueue` and `RedisDriver`
were already at the four-parameter budget (Spec V4.3.3 §13).

## Decision

- `QueueDriver` exposes `public ClockInterface $clock { get; }` (PSR-20).
  The built-in drivers take it as a constructor argument, the system clock
  by default; decorators delegate to their inner driver.
- `JobQueue` reads time only from `$driver->clock`. Envelopes receive the
  instant (`withProcessedAt()`, `withFailed($reason, $at)`) and identifiers
  come from that clock (ADR-015).
- `RedisDriver`'s key prefix, lease and batch lifetime move into
  `RedisDriverOptions`, which validates them, so the clock fits the
  parameter budget.
- `DeduplicationMiddleware` takes its own clock for its TTL window.

## Consequences

- One timeline per queue: the store and the stamps cannot disagree.
- Delay, lease and TTL tests move a manual clock instead of sleeping; the
  suite runs in seconds.
- A custom driver must expose a clock; a decorator delegates it.

## Alternatives Considered

- **Each part reads the wall clock** (the first version). Rejected: slow
  tests, and two notions of "now".
- **The clock on `JobQueue`.** Rejected: the store measures delays and
  leases, so the store's clock is the one that must be shared.

## References

- PHP-FIG PSR-20 (Clock); RFC 9562 §5.7 (UUIDv7 timestamp).
- KaririCode Spec V4.3.3 §13, §19.2.
- ADR-015.
