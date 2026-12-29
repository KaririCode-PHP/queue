# ADR-006 — Worker Resilience to Driver Faults

**Status:** Accepted
**Date:** 2026-03-08 (revised 2026-11-27)

## Context

All three workers took jobs through a pop that could throw on a transient
backend fault (a lost Redis connection, a corrupt payload):

| Worker | Pop path | Failure mode |
|---|---|---|
| `QueueWorker` | `processNext()` → `driver->pop()` | the `run()` loop crashed |
| `EventLoopWorker` | `poll()` → `processNext()` → `driver->pop()` | the timer chain broke silently: the loop kept running, the worker was dead |
| `FiberQueueWorker` | `driver->pop()` | `spawnFibers()` threw and `run()` crashed |

The same happened after the handler: a failed `acknowledge()` was taken for
a handler failure, so a job that had succeeded ran again; a failed retry
push or dead-letter write escaped `processEnvelope()` and stopped the worker.

`EventLoopWorker` had two more defects. It polled inside the timer callback,
outside any fiber, so a job could not await an event-loop `Suspension`. And
after a `stop()` and a `start()` while a job waited, the old poll scheduled
its next timer when the job ended, so two poll chains ran.

## Decision

- `JobQueue::tryPop()` counts a pop error (`queue.driver.pop_error`) and
  returns `null`, which every worker treats as an empty queue: it backs off
  and recovers by itself when the backend returns. `processNext()` uses it;
  `FiberQueueWorker` calls it directly.
- Each backend call after the handler is isolated. A failed acknowledgement
  is counted (`queue.driver.ack_error`) and the job stays successful; a
  failed retry push falls back to the dead-letter queue
  (`queue.driver.push_error`); a failed dead-letter write is counted
  (`queue.driver.dead_letter_error`). No backend fault escapes
  `processNext()`. With `RedisDriver`, a job whose acknowledgement or
  dead-letter write was lost is still reserved and returns after its lease
  (ADR-009).
- `EventLoopWorker` runs each poll in a new fiber, so a job can await the
  loop while the loop serves others. Only the chain of the current
  `start()` schedules the next poll (a generation counter), and only while
  the worker runs: a `stop()` from the job, for example through
  `CancellationBridge`, ends the chain, and a `stop()` and `start()` while a
  job waits leave one chain.
- Event listeners are called fail-open (`queue.events.listener_error`).

## Amendment — 2026-12-28: a stop between two runs (6.4.0)

The three workers forgot a `stop()` that came while no run was in progress. A
SIGTERM before `run()`, or a token cancelled before `CancellationBridge::bind()`,
was lost, and the worker then ran without end.

- One `stop()` ends one run: the run in progress or, when there is none, the next
  one, which takes no job.
- Repeating a `stop()` that ended a run changes nothing, so a stopped worker can
  run again.
- A `stop()` after a run that ended by itself, at `maxJobs` or the memory limit,
  ends the next run; 6.3.0 ignored it. The worker cannot tell a late stop of the
  last run from an early stop of the next one, and a run without a job costs less
  than a shutdown that is lost.
- `queue:work` passes a signal that comes while the container builds the worker
  on to that worker (ADR-021).

This changes what `stop()` does within 6.x: an exception to Specification 4.11.0
§32.3, which the README names under *Compatibility*.

## Consequences

- A transient outage makes an idle worker, not a dead one, and the worker
  resumes without a restart.
- A persistent failure looks like an empty queue to the worker;
  `queue.driver.pop_error` tells the two apart for alerting.
- One place handles driver faults for the three workers.

## Alternatives Considered

- **A try/catch in each worker loop.** Rejected: three copies that drift.
- **Crash and let a supervisor restart.** Rejected: `EventLoopWorker` died
  without a process exit, and a restart loses the backoff state.
- **Retry the pop inside `tryPop()`.** Rejected: it blocks the loop, and the
  worker's backoff already paces retries.

## References

- kariricode/eventloop `Contract\EventLoop` (`delay()`, `cancel()`,
  `createSuspension()`).
- ADR-005, ADR-009.
