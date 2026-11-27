# ADR-001: Signal Handler Composition over Reimplementation

## Status: Accepted
## Date: 2026-03-08

## Context

Queue workers need POSIX signal handling (SIGTERM, SIGINT, SIGQUIT) for
graceful shutdown. The initial implementation duplicated ~56 lines of
`pcntl_signal` / `pcntl_async_signals` logic already present in
`AsyncPrimitives\Process\SignalHandler` (76 lines, composable listener API).

This violated two ARFA 1.3 principles:

- **P2 (Reactive Flow Composition)**: Components should compose
  existing building blocks, not reimplement them.
- Ecosystem duplication increases bug surface — a fix in SignalHandler
  would not propagate to Queue's copy.

Since Queue already requires `kariricode/async-primitives` (for
MetricsCollector), using SignalHandler introduces zero new dependencies.

## Decision

Refactor `GracefulShutdown` to delegate signal registration to
`AsyncPrimitives\Process\SignalHandler` via constructor injection.

### Integration

```
GracefulShutdown::__construct(?SignalHandler $signalHandler = null)
    → auto-creates SignalHandler when pcntl available
    → null when pcntl unavailable (graceful degradation)
```

### Degradation

When `ext-pcntl` is unavailable (Docker alpine, Windows), the handler
is `null` and `register()` is a no-op. Workers stop only via explicit
`stop()` call or memory limit.

## Consequences

### Positive
- Zero code duplication — single signal handling implementation
- Bug fixes in AsyncPrimitives' SignalHandler propagate automatically
- Consistent behavior across Queue workers and Async fiber workers
- GracefulShutdown reduced from 56 to 42 meaningful lines

### Negative
- Tighter coupling to AsyncPrimitives' Process namespace (acceptable:
  already a required dependency)

## References
- `AsyncPrimitives\Process\SignalHandler` — composable multi-listener API
- ARFA 1.3 §13.1 — Zero Circular Dependencies
