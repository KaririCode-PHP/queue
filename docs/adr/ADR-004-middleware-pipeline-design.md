# ADR-004 — Middleware Pipeline over Stamp and Trait Patterns

**Status:** Accepted
**Date:** 2026-03-08 (revised 2026-11-27)

## Context

Running a job involves concerns that are not the job's: a timeout, the
classification of a failure, skipping a duplicate, logging. Three patterns
were weighed:

- **Stamps read by middleware** (Symfony Messenger): metadata attached to
  the envelope decides what each middleware does; the stamps travel and are
  serialized with it, and the envelope grows with each concern.
- **Traits on the job class** (Laravel's `ShouldBeUnique`,
  `WithoutOverlapping`): the concern is fixed in the job's definition and
  cannot be composed at runtime.
- **A chain of callables** (Chain of Responsibility): each middleware wraps
  the next; the job class knows nothing of it.

## Decision

- Contract: `JobMiddleware::process(JobEnvelope $envelope, callable $next):
  void`. A middleware proceeds (`$next($envelope)`), short-circuits (returns
  without calling `$next`), transforms (`$next($envelope->withStamp(...))`)
  or catches and rethrows.
- `JobQueue::addMiddleware()` appends; the first added is the outermost
  wrapper and the handler is innermost.
- Built in: `TimeoutMiddleware` and `RetryMiddleware` (ADR-008),
  `DeduplicationMiddleware` (skips a job whose key succeeded within a TTL,
  in one worker's memory, with its own clock; ADR-013) and
  `LoggingMiddleware`, which takes the application's logger callable and
  has no default sink.
- `QueueServiceProvider::create()` adds the timeout, then the
  classification: timeout → retry → handler. Logging and deduplication are
  opt-in.
- Rate limiting is not a middleware: it happens before pop, in
  `RateLimitedDriver` (ADR-007).
- Stamps (`JobEnvelope::$stamps`) remain, as per-job parameters that a
  middleware reads (`timeout`, `dedup_key`), not as the way to compose.

## Consequences

- Middleware is added or left out per queue at runtime; job classes stay
  free of it.
- Order matters. `create()` sets the recommended order, and a test pins
  "first added is outermost".
- Each middleware adds one stack frame per job.
- Logging happens only where the application gives a logger, so nothing is
  written to `error_log()` by default.

## Alternatives Considered

- **Stamps as the composition mechanism.** Rejected: middleware state
  would be serialized with every envelope.
- **Traits on job classes.** Rejected: couples concerns to job definitions
  and rules out composition at runtime.

## References

- Gamma, E. et al. (1994). *Design Patterns*, "Chain of Responsibility".
- https://symfony.com/doc/current/messenger.html#middleware
- https://laravel.com/docs/12.x/queues#job-middleware
- ADR-007, ADR-008, ADR-013.
