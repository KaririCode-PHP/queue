# ADR-001 — Signal Handler Composition over Reimplementation

**Status:** Accepted
**Date:** 2026-03-08

## Context

Queue workers stop gracefully on SIGTERM, SIGINT and SIGQUIT. The first
implementation carried its own `pcntl_signal()` and `pcntl_async_signals()`
code, about 56 lines that duplicated `Process\SignalHandler` of
kariricode/async-primitives: several listeners per signal, and a refusal
(`ProcessSignalException`) for signals that cannot be caught. ARFA 1.3 P2
asks components to compose the building blocks the ecosystem already has;
with two copies, a fix in one never reaches the other. The package already
requires kariricode/async-primitives (metrics, backoff, timeouts), so using
its handler adds no dependency.

## Decision

- `GracefulShutdown` takes an optional `SignalHandler`. `register()` adds
  one listener for SIGTERM, SIGINT and SIGQUIT that marks the shutdown as
  signalled and runs the `onShutdown()` callbacks in registration order.
- Without a handler given, it builds one when ext-pcntl is loaded. Without
  ext-pcntl it holds none and `register()` does nothing: workers then stop
  through `stop()` or their memory limit. A handler given without ext-pcntl
  makes `register()` throw its `ProcessSignalException` instead of failing
  silently.
- `wasSignaled()` dispatches pending signals first
  (`pcntl_signal_dispatch()`), for loops that check it between jobs.
- `WorkerPool` registers one `GracefulShutdown` that stops all its workers.

## Consequences

- One signal implementation in the stack. `SignalHandler` turns on
  asynchronous signals, so listeners run between two instructions of
  whatever is executing: they only set a flag and call `stop()`.
- Signal handlers are process-wide: registering replaces any other pcntl
  handler for those three signals (Spec V4.3.3 §12).
- The branch without ext-pcntl (two lines) runs only where the extension is
  missing; CI has it, so those lines stay out of the coverage report.

## Alternatives Considered

- **A queue-specific pcntl implementation** (the first version). Rejected:
  duplicated code that drifts from the shared one.
- **Requiring ext-pcntl.** Rejected: only shutdown by signal depends on it,
  and the package also runs where it is missing (Windows, minimal images).

## References

- kariricode/async-primitives `Process\SignalHandler`.
- KaririCode Spec V4.3.3 §12; ARFA 1.3 P2.
- https://www.php.net/manual/en/function.pcntl-signal.php
- https://man7.org/linux/man-pages/man7/signal.7.html
