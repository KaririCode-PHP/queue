# ADR-011 — Complexity Budgets and Parameter Objects

**Status:** Accepted
**Date:** 2026-10-01

## Context

KaririCode Spec V4.3.3 §13 caps methods at four parameters, "else Parameter
Object". Measured with `tools/complexity.php`, the async stack had 17
methods over that budget. Twelve were constructors, six of them of readonly
classes: `JobEnvelope` with 14 fields, `QueueConfiguration`, `QueueStatus`,
and three configuration objects of the sibling packages.

The Spec settles what those six are. §5.1 and erratum E-025 anchor the data
object to its lineage, "Command / Input Model / Parameter Object", with no
method but `__construct`; §30 makes constructor promotion mandatory for
readonly classes and named arguments mandatory at call sites with three or
more parameters, which leaves connascence of name (§15). Applying the budget
to their constructors would demand a Parameter Object to build the Parameter
Object. The other findings were services and ordinary methods, where the
budget means what it says. §13 also accepts a flat multi-way branch that
raises cyclomatic complexity ("high cyclomatic but low cognitive").

## Decision

- The constructor of a readonly class whose parameters are all promoted is
  exempt from the parameter budget. Every other method, private ones
  included, stays at four.
- A `match` counts as one decision in the cyclomatic budget.
- `tools/complexity.php` encodes both rules, so `composer complexity` is the
  single authority (E-006). `tools/complexity-baseline.json` lists accepted
  breaches with a reason each; it can only shrink, and it is empty.
- Services over the budget take Parameter Objects:

  | Before | After |
  |---|---|
  | `dispatch(Job, ?string, ?JobPriority, int, ?int)` | `dispatch(Job, ?DispatchOptions)` |
  | `JobQueue(driver, metrics, backoff, events, config)` | `JobQueue(driver, ?QueueConfiguration, ?QueueTelemetry, ?BackoffStrategy)` |
  | `QueueWorker(manager, queueName, minSleepMs, maxSleepMs, backoffMultiplier, memoryLimitMb, eventHandler, metrics)` | `QueueWorker(queue, ?QueueConfiguration, ?QueueTelemetry)` |
  | `FiberQueueWorker(...7)`, `EventLoopWorker(...8)` | the same pattern; `maxJobs` moves to `EventLoopWorker::start()` |
  | `QueueServiceProvider::create(...6, bool $withDefaultMiddleware)` | `create(?driver, ?config, ?telemetry, ?backoff)`; without middleware, build `new JobQueue(...)` |

- Worker settings live in `QueueConfiguration`, so the three workers read
  the same fields. `QueueTelemetry` groups what observes the queue: the
  metrics collector, the lifecycle handler and the context ports (ADR-016).

## Consequences

- `composer complexity` passes with the rule written down, not argued case
  by case, and with no accepted breach.
- One worker configuration for the three worker types.
- Every caller of `dispatch()`, the workers and the provider uses the new
  signatures; 4.0.0 is the first release, so no published API changes.
- The exemption binds other components only once the Spec adopts it as an
  erratum; until then it is this package's reading.

## Alternatives Considered

- **Split large value objects** (`JobEnvelope` into schedule and lifecycle
  parts) only to meet the count. Rejected: §14, "decompose for clarity,
  never to hit a line count".
- **Builders.** Named arguments already give readable, order-independent
  construction; a builder adds a mutable type for nothing.
- **Raise the budget.** It would also relax services, where long parameter
  lists do signal too many collaborators.

## References

- KaririCode Spec V4.3.3 §5.1, §13, §14, §15, §30; errata E-006, E-025.
- Fowler, M. (2018). *Refactoring*, 2nd ed., "Introduce Parameter Object".
- Page-Jones, M. (1996). *What Every Programmer Should Know About
  Object-Oriented Design* (connascence).
