# ADR-011: Complexity Budgets and Parameter Objects

## Status: Accepted
## Date: 2026-10-01

## Context

Spec V4.3.3 §13 caps methods at four parameters, "else Parameter Object".
Measuring the package with `tools/complexity.php` found 17 methods over that
budget across the async stack. Twelve were constructors; six of them belong
to readonly classes (`JobEnvelope` with 14 fields, `QueueConfiguration`,
`QueueStatus`, and three configuration objects in the sibling packages).

The Spec itself settles what those six are:

- §5.1 and erratum E-025 anchor the DPO to its canonical lineage, "Command /
  Input Model / Parameter Object", with no method but `__construct`;
- §30 makes constructor promotion mandatory for readonly classes and named
  arguments mandatory at call sites with three or more parameters, which
  reduces the remaining coupling to connascence of name (§15).

Applying the budget to their constructors would demand a Parameter Object to
build the Parameter Object. The other eleven findings were services and
ordinary methods, where the budget means what it says.

§13 also states that a flat multi-way branch is acceptable even when it
raises cyclomatic complexity ("high cyclomatic but low cognitive").

## Decision

- Constructors of readonly classes (DPO/VO) are exempt from the parameter
  budget. Every other method, private ones included, stays at four.
- A flat `switch`/`match` counts as one decision in the cyclomatic budget.
- `tools/complexity.php` encodes both rules, so `composer complexity` is the
  single authority (E-006).
- The over-budget services take Parameter Objects instead of loose arguments:

| Before | After |
|---|---|
| `dispatch(Job, ?string, ?JobPriority, int, ?int)` | `dispatch(Job, ?DispatchOptions)` |
| `JobQueue(driver, metrics, backoff, events, config)` | `JobQueue(driver, ?QueueConfiguration, ?QueueTelemetry, ?BackoffStrategy)` |
| `QueueWorker(manager, queueName, minSleepMs, maxSleepMs, backoffMultiplier, memoryLimitMb, eventHandler, metrics)` | `QueueWorker(manager, ?QueueConfiguration, ?QueueTelemetry)` |
| `FiberQueueWorker(...7)` / `EventLoopWorker(...8)` | same pattern; `maxJobs` moves to `EventLoopWorker::start()` |
| `QueueServiceProvider::create(...6, bool $withDefaultMiddleware)` | `create(?driver, ?config, ?telemetry, ?backoff)`; the flag argument is gone — a manager without middleware is `new JobQueue(...)` |

Worker settings live in `QueueConfiguration` (`workerBackoffMultiplier`,
`workerConcurrency` and `workerDrainTimeoutSeconds` were added), so the three
workers read the same fields. `QueueTelemetry` groups the metrics collector
and the lifecycle handler, a pair that travelled together through the
manager and every worker.

## Alternatives Considered

- **Split large value objects into nested ones** (e.g. `JobEnvelope` into
  schedule and lifecycle parts) only to meet the count. Rejected: §14 —
  "decompose for clarity, never to hit a line count".
- **Builders.** Named arguments already give readable, order-independent
  construction; a builder would add a mutable type for no gain.
- **Raise the budget.** It would also relax services, where long parameter
  lists do signal too many collaborators.

## Consequences

### Positive
- `composer complexity` passes in all four packages with the rule written
  down, not argued case by case.
- One worker configuration shared by the three worker types.

### Negative
- API change for every caller of `dispatch()`, the workers and the provider
  (4.0.0 is unreleased, so it ships in the first release).
- A Spec erratum is needed for the exemption to bind other components; until
  then it is this package's interpretation.

## References
- KaririCode Spec V4.3.3 §5.1, §13, §14, §15, §30; erratum E-025.
- Fowler, M. (2018). *Refactoring*, 2nd ed., "Introduce Parameter Object".
- Page-Jones, M. (1996). *What Every Programmer Should Know About
  Object-Oriented Design* (connascence).
