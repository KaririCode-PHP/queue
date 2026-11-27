# ADR-008: Failure Classification and Timeout Semantics

## Status: Accepted
## Date: 2026-09-30

## Context

Running the component on PHP 8.4 exposed four defects in how failures
were interpreted:

1. `RetryMiddleware` declared a `?callable` property — a compile error that
   broke the default provider setup. Once loaded, it rewrote every failure
   as "max retries exceeded", because `canRetry()` is false while a job is
   `Processing`: the original error was lost and the `isRetriable`
   predicate had no effect.
2. `maxRetries: 1` produced zero retries (`attempts < maxRetries`, with
   the counter already incremented for the current run).
3. `TimeoutMiddleware` only set a flag in its SIGALRM handler, without
   enabling async signals, and then failed the job after it had finished.
   The retry executed completed work a second time. It also built
   `TimeoutException` through a private constructor.
4. A job with no registered handler was retried as if the failure were
   transient.

## Decision

Retry policy
- `JobQueue` is the only owner of retry scheduling.
- `maxRetries` counts retries after the first run: total runs =
  `maxRetries + 1`.
- A failure is permanent when `JobException::isPermanent()` is true —
  `permanentFailure()` (4023) or `handlerNotFound()` (4020). Permanent
  failures go straight to the dead-letter queue, and the recorded reason
  is the root cause.
- `RetryMiddleware` only classifies: a rejected exception is wrapped in
  `JobException::permanentFailure()`, the counterpart of Symfony's
  `UnrecoverableMessageHandlingException`.

Timeout
- Hard mode (ext-pcntl, outside a Fiber): `pcntl_async_signals(true)` and
  a SIGALRM handler that throws `TimeoutException::exceeded()`, so the job
  is interrupted and fails through the normal path. The previous handler
  and async-signal state are restored, and a flag disarms the handler
  before cleanup so a late alarm cannot abort the `finally` block.
- Soft mode (no pcntl, or inside FiberQueueWorker — `alarm(2)` delivers one
  SIGALRM per process, which concurrent fibers would share): the job cannot
  be interrupted. An overrun is counted as `queue.job.timeout_overrun`; the
  job is not failed.

## Alternatives Considered

- **Exit the worker on timeout** (Laravel's worker stops the process and
  relies on the supervisor to restart it). Rejected as the default for a
  library: it would take down every fiber and loop callback in the process.
- **Fail late in soft mode** (previous behaviour) — rejected: duplicates
  side effects.

## Consequences

### Positive
- Predicates work, dead-letter reasons show the real error, and
  `maxRetries` means what its name says.
- Hard timeouts interrupt the job instead of re-running it.

### Negative
- Hard-timeout resolution is one second (`pcntl_alarm`); code blocked in a
  C call without its own timeout is interrupted only when control returns
  to PHP.
- FiberQueueWorker cannot enforce hard timeouts; jobs should carry I/O
  timeouts of their own.

## Amendment (2026-09-30): one timeout mechanism in the ecosystem

`TimeoutMiddleware` delegates the alarm handling to AsyncPrimitives 4.1's
`TimeoutExecutor`, which implements the same hard/soft rules (and also
restores an enclosing alarm). The queue keeps only its policy: a job that
finished late is counted as an overrun, not failed. The middleware decides
this by whether the job returned — not by the exception type — so a
`TimeoutException` thrown by the job itself still fails it (covered by
`testATimeoutExceptionThrownByTheJobIsAFailureNotAnOverrun`). The package
requires `kariricode/async-primitives` ^4.1.

## References
- Symfony Messenger — avoiding retries:
  https://symfony.com/doc/current/messenger.html#avoiding-retrying
- Laravel — job timeouts require ext-pcntl:
  https://laravel.com/docs/12.x/queues#timeout
- alarm(2): https://man7.org/linux/man-pages/man2/alarm.2.html
- PHP manual, pcntl_async_signals():
  https://www.php.net/manual/en/function.pcntl-async-signals.php
