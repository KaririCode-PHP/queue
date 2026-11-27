# ADR-004: Middleware Pipeline over Stamp/Trait Patterns

## Status: Accepted
## Date: 2026-03-08

## Context

Queue processing requires cross-cutting concerns: retry, timeout, rate
limiting, deduplication, logging. Three patterns were evaluated:

### A) Symfony's Stamp/Envelope pattern
Stamps are metadata attached to an envelope. Middleware reads stamps to
decide behavior. Complex to implement, requires stamp serialization,
and the envelope grows with each middleware.

### B) Laravel's trait-based approach
Traits like `ShouldBeUnique`, `WithoutOverlapping` are mixed into job
classes. Tightly couples concerns to job definition. Cannot compose
at runtime. Violates SRP.

### C) Chain of Responsibility (callable chain)
Each middleware wraps the next handler. Clean composition, runtime
configurable, zero coupling to job classes.

## Decision

Adopt Chain of Responsibility with the `JobMiddleware` contract:

```php
interface JobMiddleware
{
    public function process(JobEnvelope $envelope, callable $next): void;
}
```

Pipeline is built from inside out in `JobQueue`:

```
Logging → Timeout → Dedup → Retry → Handler

Rate limiting is no longer a middleware: it happens before pop, in
`RateLimitedDriver` (ADR-007). `RetryMiddleware` classifies failures;
retry scheduling stays in JobQueue (ADR-008).
```

Each middleware can:
- **Proceed**: `$next($envelope)`
- **Short-circuit**: return without calling `$next`
- **Transform**: `$next($envelope->withX(...))`
- **Catch/retry**: wrap `$next` in try/catch

## Consequences

### Positive
- Runtime composable — add/remove middleware per queue
- Job classes stay clean — zero middleware awareness
- Simpler than Symfony stamps (no serialization)
- More flexible than Laravel traits (runtime config)

### Negative
- Stack depth grows with middleware count (O(n) frames)
- Order matters — misconfigured order can cause subtle bugs

### Mitigation
- QueueServiceProvider enforces recommended order
- Each middleware is independently testable
