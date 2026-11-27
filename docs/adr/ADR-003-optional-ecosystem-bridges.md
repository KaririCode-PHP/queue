# ADR-003: Optional Ecosystem Bridges via `suggest`

## Status: Accepted
## Date: 2026-03-08

## Context

Queue V4.0 can integrate with three other ecosystem libraries:

| Library | Bridge | Purpose |
|---------|--------|---------|
| EventLoop V4.1 | EventLoopWorker | Non-blocking worker via loop timers |
| EventLoop V4.1 | CancellationBridge | Coordinated shutdown of any `Stoppable` worker |
| RateLimiter V4.0 | RateLimitedDriver | Per-queue consumption throttling (ADR-007) |
| Async V4.0 | PromiseDispatcher | Promise-returning dispatch |

These integrations are valuable but not essential. A minimal Queue
installation (dispatch + process with MemoryDriver) should not require
an event loop or promise library.

## Decision

Use `composer.json` `suggest` (not `require`) for EventLoop and Async.
Bridge classes live in `src/Integration/` and import from these
packages. Autoloader only loads them when called — no `class_exists()`
guards needed.

```json
"require": {
    "php": ">=8.4",
    "kariricode/async-primitives": "^4.0"
},
"suggest": {
    "kariricode/eventloop": "^4.1 — EventLoopWorker, CancellationBridge",
    "kariricode/async": "^4.0 — PromiseDispatcher",
    "kariricode/contract": "Resilience\\RateLimiter port for RateLimitedDriver"
}
```

### Bridge Inventory

| Bridge | Source → Target | Contracts Used |
|--------|-----------------|----------------|
| EventLoopWorker | Queue → EventLoop | `Contract\EventLoop` |
| CancellationBridge | Queue → EventLoop | `Cancellation\CancellationToken`, `Queue\Contract\Stoppable` |
| RateLimitedDriver | Queue → kariricode/contract | `Resilience\RateLimiter` port (suggest) |
| PromiseDispatcher | Queue → Async + EventLoop | `Contract\Promise`, `Core\Deferred`, `Contract\EventLoop` |
| EventDispatchBridge | Queue → PSR-14 | `EventDispatcherInterface` (suggest) |

## Consequences

### Positive
- Zero coupling for minimal installations
- Full reactive pipeline when EventLoop + Async are present
- Bridges are discoverable via IDE autocompletion without guards

### Negative
- Runtime ClassNotFoundException if user calls a bridge without
  installing the suggested package (acceptable: PHP standard behavior)

## Amendment (2026-09-30)

`MetricsBridge` and `ArfaQueueProcessor` were removed before 4.0.0.
`MetricsBridge` recorded `queue.job.completed` / `queue.job.failed`, which
JobQueue already records, so wiring it double-counted. `ArfaQueueProcessor`
only timed `dispatch()` under a misleading name; JobQueue now records
`queue.dispatch.duration` itself. `RateLimitedDriver` was added (ADR-007).

