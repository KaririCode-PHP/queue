# ADR-003 — Optional Ecosystem Bridges via `suggest`

**Status:** Accepted
**Date:** 2026-03-08 (revised 2026-11-27)

## Context

The queue can work with an event loop, promises, a rate limiter and a PSR-14
dispatcher. A plain installation (dispatch, then process with a built-in
driver and the plain worker) needs none of them, and should not install an
event loop or a promise library to run a worker.
During development two more bridges existed: `MetricsBridge` recorded
`queue.job.completed` and `queue.job.failed`, which `JobQueue` records
itself, so wiring it counted every job twice; `ArfaQueueProcessor` only
timed `dispatch()`, under a misleading name.

## Decision

- The runtime requires only `php` ^8.4, kariricode/async-primitives ^4.1,
  kariricode/contract ^2.11, kariricode/exception ^2.0.2 and psr/clock ^1.0.
  Everything else is a `suggest` entry naming the class it enables:

  | Package | Enables | Uses |
  |---|---|---|
  | kariricode/eventloop | `Integration\EventLoopWorker`, `Integration\CancellationBridge` | `Contract\EventLoop`, `Cancellation\CancellationToken` |
  | kariricode/async | `Integration\PromiseDispatcher` | `Contract\Promise`, `Core\Deferred` |
  | kariricode/rate-limiter | a limiter for `Integration\RateLimitedDriver` | the port, `Resilience\RateLimiter`, is in kariricode/contract |
  | psr/event-dispatcher | `Integration\EventDispatchBridge` | `EventDispatcherInterface` |
  | ext-redis | `Driver\RedisDriver` | `\Redis` |

- Bridges import those packages directly. The autoloader loads a bridge
  only when it is used, so there are no `class_exists()` guards.
- `MetricsBridge` and `ArfaQueueProcessor` were removed before 4.0.0;
  `JobQueue` records `queue.dispatch.duration` itself. `RateLimitedDriver`
  was added (ADR-007).
- The suites exercise every bridge, so the packages are in `require-dev`
  (ADR-017).

## Consequences

- A plain installation pulls no event loop, promise library or PSR-14
  package.
- Using a bridge without its package fails with PHP's class-not-found
  error; the README names the package next to each bridge.
- `RateLimitedDriver` needs nothing beyond the runtime: the port comes with
  kariricode/contract, and the application brings a limiter.

## Alternatives Considered

- **One bridge package per integration** (kariricode/queue-eventloop and so
  on). Rejected: five small packages to version together for a few classes
  each.
- **Require everything.** Rejected: a plain worker would install an event
  loop and promises it never uses.

## References

- https://getcomposer.org/doc/04-schema.md#suggest
- ADR-006, ADR-007, ADR-017.
