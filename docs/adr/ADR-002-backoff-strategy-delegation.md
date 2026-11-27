# ADR-002 — Retry Backoff Delegated to AsyncPrimitives' BackoffStrategy

**Status:** Accepted
**Date:** 2026-03-08

## Context

The first retry path waited `2 ** $attempts` seconds. That had no jitter,
so workers retrying jobs that failed together hit the backend together; no
cap, so attempt 20 waited 2²⁰ seconds (about 12 days); and no seam for a
deterministic delay in tests. kariricode/async-primitives already defines
`Contract\BackoffStrategy` (`calculateDelay(int $attempt): int`, in
milliseconds) with `ExponentialBackoff`, `LinearBackoff`, `FixedBackoff`
and `JitteredBackoff`.

## Decision

- `JobQueue` takes a `?BackoffStrategy` (its fourth constructor argument,
  after the driver, the configuration and the telemetry; ADR-011). The
  default is `ExponentialBackoff`, in the provider's `create()` too.
- The retry delay is `ceil(calculateDelay($attempts) / 1000)` seconds: the
  strategy counts milliseconds, an envelope carries its delay in whole
  seconds.
- The strategy only spaces retries. Whether a job is retried at all depends
  on `maxRetries` and on the failure (ADR-008).

## Consequences

- Jitter (`JitteredBackoff`) spreads retries of jobs that failed together;
  each strategy caps its delay.
- Tests inject a strategy that returns 0 (`tests/Fixture/ZeroBackoff.php`)
  instead of waiting.
- Queue retries and `RetryExecutor` of async-primitives share one notion of
  backoff.
- A delay below one second rounds up to one second.

## Alternatives Considered

- **Keep the formula and add jitter by hand.** Rejected: still not
  replaceable, and a second backoff implementation in the ecosystem.
- **A callable instead of the contract.** Rejected: no type, and no
  `hasJitter()`.
- **A queue-specific strategy interface.** Rejected: it would duplicate the
  contract for no gain.

## References

- kariricode/async-primitives `Contract\BackoffStrategy`, `Retry\*`.
- ADR-008, ADR-011.
- https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/
