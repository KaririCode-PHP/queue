# ADR-005: Fiber-Native Workers for In-Process Concurrency

## Status: Accepted
## Date: 2026-03-08

## Context

Traditional PHP queue workers (Laravel, Symfony) process one job at a
time per OS process. Concurrency requires running N processes via
Supervisor, each paying for its own interpreter and application boot.

PHP 8.1+ Fibers enable cooperative multitasking within a single
process. A single worker can process N jobs concurrently using N
fibers, each consuming ~8 KB stack.

### Memory (measured)

Measured on 2026-09-30 with the static PHP 8.4.23 CLI used by the test
harness, Queue runtime loaded, default `fiber.stack_size`:

| Setup | RSS |
|---|---|
| 1 worker process, idle | 31.3 MB |
| same process + 16 suspended fibers | 31.4 MB |
| same process + 1000 suspended fibers | 39.9 MB (~9 KB RSS + ~17 KB heap per fiber) |

N separate worker processes each pay their own interpreter and heap. RSS
counts shared text pages once per process, so real usage (PSS) is below
N × 31 MB, but it grows with N, while fibers add kilobytes. Figures for
other frameworks are not claimed: they depend on each application's boot
footprint and were not measured.

Fibers only help code that suspends (non-blocking I/O through the
EventLoop). A blocking handler — PDO, curl without multi, sleep() — holds
the process, and the fibers then run one after another.

## Decision

Provide two worker implementations:

1. **QueueWorker**: Traditional single-job polling with adaptive
   sleep. Safe for I/O-heavy jobs that block.

2. **FiberQueueWorker**: Pops up to N jobs and runs each in a Fiber.
   Fibers yield at I/O points (`Fiber::suspend()`), allowing the
   worker to interleave jobs. Best for network-bound jobs (HTTP
   calls, DB queries via async drivers).

### Key constraint

Fibers are **cooperative** — a CPU-intensive job blocks all other
fibers. FiberQueueWorker is recommended only for I/O-bound workloads.
CPU-bound jobs should use QueueWorker + WorkerPool (multiple processes).

## Consequences

### Positive
- Concurrency for I/O-bound jobs at kilobytes per in-flight job (measured above)
- Single-process deployment (no Supervisor)
- Compatible with EventLoopWorker bridge for full non-blocking I/O

### Negative
- Fiber-unaware code (blocking `file_get_contents`, synchronous PDO)
  will not benefit from concurrency
- Debugging fiber stacks is harder than process stacks

## Amendment (2026-09-30): cooperative scheduling

The first implementation resumed every suspended fiber on each cycle and
slept `pollIntervalMs` after every cycle. Measured consequences: 40
synchronous jobs at concurrency 4 took 2.0 s, because the sleep capped
throughput at concurrency ÷ poll interval; and a job suspended by an
EventLoop `Suspension` was resumed with `null`, continuing as if its I/O had
completed.

Now:
- only fibers that yielded through `JobFibers::cooperate()` are
  resumed; a WeakMap marks worker-owned fibers, so `cooperate()` is a no-op
  anywhere else;
- a fiber suspended by another scheduler receives
  `JobException::permanentFailure()` with `WorkerException` 4033 as the
  cause, so it reaches the dead-letter queue with an explicit reason instead
  of holding a slot or running on a fake value;
- the loop sleeps only when a cycle did no work (same 40 jobs: under 0.5 s);
- `processedCount()` counts finished jobs, and `drainTimeoutSeconds` bounds
  shutdown, after which remaining fibers are counted as abandoned.

Jobs that await event-loop I/O belong in EventLoopWorker, where awaiting a
`Suspension` is covered by the integration suite.

## Amendment — 2026-10-01 (Spec V4.3.3 §12)

The set of job fibers moved from a static `WeakMap` on `FiberQueueWorker`
to a `JobFibers` instance each worker owns (`$worker->jobFibers`, or one
passed to its constructor). Handlers that cooperate receive it explicitly,
and a worker can no longer suspend fibers of another worker.
