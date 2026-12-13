# ADR-008 — Failure Classification and Timeout Semantics

**Status:** Accepted
**Date:** 2026-09-30 (revised 2026-11-27)

## Context

Running the component on PHP 8.4 exposed four defects in how failures were
read:

1. `RetryMiddleware` declared a `?callable` property, a compile error that
   broke the default provider setup. Once loaded, it rewrote every failure
   as "max retries exceeded", because `canRetry()` is false while a job is
   processing: the original error was lost and the predicate had no effect.
2. `maxRetries: 1` produced no retry (`attempts < maxRetries`, with the
   counter already incremented for the current run).
3. `TimeoutMiddleware` only set a flag in its SIGALRM handler, without
   enabling asynchronous signals, and failed the job after it had finished:
   the retry ran completed work a second time.
4. A job with no registered handler was retried as if the failure would
   pass.

## Decision

Retries:

- `JobQueue` alone schedules retries. `maxRetries` counts retries after the
  first run: a job runs at most `maxRetries + 1` times.
- A failure is permanent when it is an `UnprocessableJobException`:
  `handlerNotFound()` (4020) or `permanentFailure()` (4023), both
  Configuration failures. A permanent failure goes straight to the
  dead-letter queue (`queue.job.permanent_failure`) and the recorded reason
  is its root cause.
- `RetryMiddleware` only classifies, as Symfony's
  `UnrecoverableMessageHandlingException` does. With a predicate, a failure
  it rejects is wrapped in `permanentFailure()`. Without one,
  `RetryConfiguration::isTransient()` of kariricode/async-primitives
  decides: a Runtime failure is retried; another contract family, an engine
  `\Error` or a `\LogicException` is permanent; any other exception is
  retried (ADR-012). Since 4.1.0 the predicate reads kariricode/exception's
  `Category`, and a retry waits at least the failure's own delay (ADR-018).

Timeouts:

- `TimeoutMiddleware` delegates the alarm to `TimeoutExecutor` of
  kariricode/async-primitives (^4.1). In hard mode (ext-pcntl, outside a
  fiber) a SIGALRM interrupts the job, which fails with `TimeoutException`
  through the normal path; the previous handler, the async-signal state and
  an enclosing alarm are restored.
- In soft mode (no ext-pcntl, or inside `FiberQueueWorker`, since
  `alarm(2)` gives one SIGALRM per process) the job cannot be interrupted.
  A job that finished late is counted as `queue.job.timeout_overrun` and is
  not failed. The middleware decides by whether the job returned, not by the
  exception type, so a `TimeoutException` thrown by the job itself still
  fails it.
- The limit is the envelope's `timeout` stamp, else `jobTimeoutSeconds`
  (60 s by default); 0 disables it.

## Consequences

- Predicates work, dead-letter reasons show the real error, and
  `maxRetries` means what its name says.
- Misconfigured jobs are dead-lettered at once instead of spending their
  retry budget.
- Hard timeouts interrupt the job instead of running it again. Their
  resolution is one second, and code blocked in a C call without a timeout
  of its own is interrupted only when control returns to PHP.
- `FiberQueueWorker` cannot enforce hard timeouts; its jobs should carry I/O
  timeouts of their own.

## Alternatives Considered

- **Exit the worker on timeout** (Laravel stops the process and relies on
  the supervisor). Rejected as a library default: it would take down every
  fiber and loop callback in the process.
- **Fail late in soft mode** (the first version). Rejected: it repeats side
  effects.

## References

- https://symfony.com/doc/current/messenger.html#avoiding-retrying
- https://laravel.com/docs/12.x/queues#timeout
- https://man7.org/linux/man-pages/man2/alarm.2.html
- https://www.php.net/manual/en/function.pcntl-async-signals.php
- kariricode/async-primitives `Timeout\TimeoutExecutor`,
  `Retry\RetryConfiguration`.
- ADR-002, ADR-012.
