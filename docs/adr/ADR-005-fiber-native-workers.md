# ADR-005 — Fiber-Native Workers for In-Process Concurrency

**Status:** Accepted
**Date:** 2026-03-08 (revised 2026-11-27)

## Context

A traditional PHP worker runs one job at a time; concurrency means N
processes under a supervisor, each paying for its own interpreter and
application boot. Fibers let one process hold N jobs in flight.

Measured on 2026-09-30 with the static PHP 8.4.23 CLI of the test harness,
the queue runtime loaded, default `fiber.stack_size`:

| Setup | RSS |
|---|---|
| 1 worker process, idle | 31.3 MB |
| same process + 16 suspended fibers | 31.4 MB |
| same process + 1000 suspended fibers | 39.9 MB (~9 KB RSS + ~17 KB heap per fiber) |

N worker processes each pay their own heap; RSS counts shared text pages
once per process, so real use (PSS) is below N × 31 MB but grows with N,
while fibers add kilobytes. No figure for other frameworks is claimed.
Fibers only help code that suspends; a blocking call (PDO, curl without
multi, `sleep()`) holds the process and the fibers run one after another.

The first `FiberQueueWorker` resumed every suspended fiber on each cycle and
slept the poll interval after every cycle. Forty synchronous jobs at
concurrency 4 took 2.0 s, and a job suspended by an event-loop
`Suspension` was resumed with `null`, carrying on as if its I/O had
completed. Its set of job fibers was a static `WeakMap`, shared by every
worker in the process.

## Decision

- Three workers. `QueueWorker` runs one job at a time and suits blocking
  code. `FiberQueueWorker` runs up to `workerConcurrency` jobs, each in its
  own fiber. `EventLoopWorker` polls on loop timers, each poll in a fiber,
  so its jobs can await event-loop I/O (ADR-006).
- `FiberQueueWorker` resumes only fibers that yielded through
  `JobFibers::cooperate()`. Each worker owns a `JobFibers`
  (`$worker->jobFibers`, or one passed to its constructor) that marks its
  fibers in a `WeakMap`; `cooperate()` does nothing anywhere else, another
  worker's fibers included.
- A fiber suspended by another scheduler receives
  `UnprocessableJobException::permanentFailure()` (4023) with
  `WorkerMisuseException::foreignSuspension()` (4033) as its cause, so the
  job is dead-lettered with that reason instead of holding a slot or running
  on a value nobody sent. A job that swallows it and suspends again is
  abandoned (`queue.fiber_worker.abandoned`) and stays reserved: a driver
  with leases delivers it again.
- The loop sleeps only after a cycle that did nothing, backing off from
  `workerMinSleepMs` to `workerMaxSleepMs`; the same 40 jobs take under
  0.5 s.
- `processedCount` and `failedCount` count finished jobs
  (`ObservableWorker`). `workerDrainTimeoutSeconds` bounds shutdown; fibers
  still running then are counted as abandoned. A fiber that ends in an error
  outside its job (its context storage failing to clear) is counted as
  `queue.fiber_worker.fiber_error` and forgotten, and the worker goes on.

## Consequences

- Concurrency for I/O-bound jobs at kilobytes per job in flight, in one
  process.
- Scheduling is cooperative: a CPU-bound or blocking job holds the other
  fibers. Such jobs belong in `QueueWorker`, several processes of it in a
  `WorkerPool`.
- Hard timeouts are not available inside fibers (ADR-008).
- Jobs running together need a context storage that keeps one context per
  fiber (ADR-016).
- Jobs that await event-loop I/O belong in `EventLoopWorker`, where the
  integration suite awaits a real `Suspension`.

## Alternatives Considered

- **Processes only.** Kept for CPU-bound work; rejected as the only option
  for the memory and boot cost per process.
- **Resume every suspended fiber** (the first version). Rejected: it runs
  jobs that another scheduler suspended on a value that scheduler never
  sent.
- **A static set of job fibers.** Rejected: static state (Spec V4.3.3 §12),
  and one worker could suspend another's jobs.

## References

- https://wiki.php.net/rfc/fibers
- KaririCode Spec V4.3.3 §12.
- ADR-006, ADR-008, ADR-016.
