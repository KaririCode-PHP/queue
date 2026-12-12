# ADR-018 — Retry by Category, after the Failure's Own Delay

**Status:** Accepted
**Date:** 2026-12-12

## Context

[KaririCode Specification ADR-001](https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md)
classifies a failure once and, in its decision 4, asks the queue to decide
retries by category. Its queue column dead-letters at once the failures the
caller must correct (Validation, Protocol, NotFound, Unauthenticated,
PermissionDenied), retries Conflict and DeadlineExceeded with backoff, and
retries ResourceExhausted after its delay.

The queue had two rules. `RetryMiddleware` dead-letters what
`RetryConfiguration::isTransient()` of kariricode/async-primitives does not
retry (ADR-008); that predicate read the contract families itself.
`JobQueue` waited the backoff's delay alone, so a job rejected by a rate
limiter that said "come back in 30 s" ran again after the first backoff
step and spent its retry budget on more rejections.

## Decision

- `JobQueue` waits, before a retry, the backoff's delay or the failure's own
  when that is longer: `Failure::of()->retryAfterSeconds` of
  kariricode/exception, which reads a `ResourceExhausted` failure (a rate
  limit) and a circuit breaker's `CallNotPermittedException`. The
  `onJobRetried` event and the stored delay carry the wait that was used.
- The default classification stays `RetryConfiguration::isTransient()`.
  kariricode/async-primitives 4.2 makes it read kariricode/exception's
  `Category` (its ADR-011), so the queue column of Specification ADR-001
  holds without a second copy of the rule here: the families the caller
  must correct are dead-lettered at once; Runtime, Conflict,
  ResourceExhausted and DeadlineExceeded are retried.
- Configuration and ContainerFailure, an engine `\Error` and a
  `\LogicException` are dead-lettered at once, as ADR-008 decided; an
  exception from outside the contract is retried up to the limit.
- kariricode/async-primitives `^4.2`, kariricode/exception `^2.1` and
  kariricode/contract `^2.14.1`.

## Consequences

- A rate-limited job comes back no sooner than the limiter allows, and does
  not spend its retries on rejections.
- A delay longer than the backoff's maximum is honoured: the limiter knows
  when its window resets, and the backoff does not.
- Specification ADR-001 lists "retry up to the limit" for Configuration and
  ContainerFailure in its queue column. The queue has dead-lettered them at
  once since ADR-008, and a misconfiguration fails the same way on every
  attempt; the specification's matrix is corrected to match (its erratum).

## Alternatives Considered

- **Classify in the queue itself.** Rejected: the queue, `RetryExecutor` and
  every other caller of `isTransient()` would hold their own copy of the
  rule.
- **Cap the failure's delay at the backoff's maximum.** Rejected: the job
  would run again before the window resets and meet the same rejection.

## References

- KaririCode Specification ADR-001, decision 4 and the queue column of its
  matrix; kariricode/exception ADR-005 (`Failure`); kariricode/async-
  primitives ADR-011.
- ADR-002 (backoff delegated to async-primitives), ADR-008 (failure
  classification).
