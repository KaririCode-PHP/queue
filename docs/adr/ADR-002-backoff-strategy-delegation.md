# ADR-002: Retry Backoff Delegation to AsyncPrimitives\BackoffStrategy

## Status: Accepted
## Date: 2026-03-08

## Context

JobQueue's retry logic originally used hardcoded exponential backoff:

```php
$backoffSeconds = (int) (2 ** $failed->attempts);
```

This ignored AsyncPrimitives' BackoffStrategy contract, which provides four
pluggable strategies (ExponentialBackoff, LinearBackoff, FixedBackoff,
JitteredBackoff) with configurable base delay, max delay, and jitter factor.

The hardcoded approach had three problems:

1. **No jitter**: All workers retrying the same job hit the driver
   simultaneously (thundering herd on retry).
2. **No max cap**: Attempt 20 = 2²⁰ = 1,048,576 seconds (~12 days).
3. **Not testable**: No way to inject a deterministic backoff for tests.

## Decision

Accept `BackoffStrategy` as an optional constructor parameter in
`JobQueue`. Default to `ExponentialBackoff` (backward compatible).

```php
public function __construct(
    private readonly QueueDriver $driver,
    private readonly ?MetricsCollector $metrics = null,
    ?BackoffStrategy $backoff = null,
) {
    $this->backoff = $backoff ?? new ExponentialBackoff();
}
```

The retry path now delegates:

```php
$delayMs = $this->backoff->calculateDelay($failed->attempts);
$delaySeconds = (int) ceil($delayMs / 1000);
```

## Alternatives Considered

### A) Keep hardcoded, add jitter manually
Rejected: still not pluggable, violates OCP.

### B) Accept a callable instead of contract
Rejected: no type safety, no `maxDelay()` introspection.

### C) Create Queue-specific BackoffStrategy
Rejected: duplicates AsyncPrimitives' contract for no reason.

## Consequences

### Positive
- Thundering herd prevention via JitteredBackoff
- Configurable max delay prevents absurd retry windows
- Testable with deterministic FixedBackoff
- Consistent retry semantics across Queue, Async, CircuitBreaker

### Negative
- Backoff returns milliseconds, queue delays are in seconds —
  requires `ceil($ms / 1000)` conversion (trivial)
