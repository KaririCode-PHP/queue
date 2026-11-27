# ADR-006: Worker Resilience to Driver Faults

## Status: Accepted
## Date: 2026-03-08

## Context

A deep review of the worker layer revealed a systemic reliability bug.
All three worker types obtain jobs through a pop operation that could
throw on transient backend failures (Redis connection loss, network
partition, serialization error on a corrupt payload):

| Worker | Pop path | Failure mode |
|--------|----------|--------------|
| QueueWorker | `manager->processNext()` → `driver->pop()` | `run()` loop crashes |
| EventLoopWorker | `poll()` → `processNext()` → `driver->pop()` | Timer chain breaks **silently** — loop keeps running, worker is dead |
| FiberQueueWorker | `driver()->pop()` (direct) | `spawnFibers()` throws, `run()` crashes |

`processEnvelope()` already wraps the handler chain in try/catch and
converts handler exceptions into `JobResult::failure`. The gap was the
raw `pop()` call, which sits *outside* that protection.

The EventLoopWorker case is the most dangerous: because polling is
re-scheduled at the end of `poll()`, an exception before that line
means `scheduleNextPoll()` is never reached. The event loop continues
running other callbacks while the queue worker is permanently dead with
no crash signal.

## Decision

Introduce a single resilient pop path on `JobQueue`:

```php
public function tryPop(?string $queueName = null): ?JobEnvelope
{
    $queue = $queueName ?? $this->defaultQueue;

    try {
        return $this->driver->pop($queue);
    } catch (\Throwable $throwable) {
        $this->metrics?->increment('queue.driver.pop_error');

        return null;
    }
}
```

All three workers route through `tryPop()`:
- `processNext()` calls `tryPop()` internally (covers QueueWorker + EventLoopWorker).
- `FiberQueueWorker::spawnFibers()` calls `manager->tryPop()` instead of `driver()->pop()`.

A driver fault is treated as "no work available", so the worker backs
off (adaptive interval grows) and retries on the next cycle. When the
backend recovers, the worker resumes automatically — no restart, no
Supervisor intervention.

## Alternatives Considered

### A) Catch in each worker loop
Rejected: three copies of the same try/catch, drift risk.

### B) Let it crash, rely on Supervisor/systemd restart
Rejected: doesn't help EventLoopWorker (silent death, no process exit);
loses in-flight adaptive backoff state; not graceful.

### C) Retry pop N times inside tryPop before giving up
Rejected: blocks the loop; adaptive backoff already provides retry
cadence at the worker level.

## Consequences

### Positive
- A transient backend outage degrades to "idle worker" not "dead worker"
- Automatic recovery when the backend returns
- `queue.driver.pop_error` metric makes outages observable
- Single resilience point — all workers benefit, zero duplication
- EventLoopWorker silent-death class of bug eliminated

### Negative
- A *persistent* backend failure looks like a permanently empty queue
  (mitigated: the `pop_error` metric distinguishes the two for alerting)

## Amendment (2026-09-30): faults after the handler ran

The first version covered `pop()` only. The same class of bug existed
after the handler:

- a failed `acknowledge()` was caught as a handler failure, so a job that
  had succeeded was re-enqueued and executed again;
- a failed retry `push()` or dead-letter `fail()` escaped
  `processEnvelope()` and stopped the worker.

Each backend call is now isolated: acknowledge errors are counted
(`queue.driver.ack_error`) and the job stays successful; a failed retry push
falls back to the dead-letter queue (`queue.driver.push_error`); a failed
dead-letter write is counted (`queue.driver.dead_letter_error`). No backend
fault escapes `processNext()`. With RedisDriver, a job whose ack or
dead-letter write was lost is still reserved and comes back after its
lease (ADR-009): at-least-once, never lost.

EventLoopWorker also honours `stop()` requested by the job it is running
(for example a token bound through CancellationBridge): the poll chain
re-checks `isRunning()` before scheduling the next timer.

## References
- ADR-005 — Fiber-Native Workers (FiberQueueWorker pop path)
- `JobQueue::tryPop()`, `processNext()`
