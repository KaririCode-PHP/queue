# ADR-014 — Inspection and Batch Progress in the Driver

**Status:** Accepted
**Date:** 2026-10-01

Related: ADR-009 (at-least-once delivery), ADR-012 (exception families).

## Context

Queue V3.1 let operators see and manage what a queue holds — `range`, `findInQueue`,
`removeFromQueue`, `moveJob`, `processingCount`, `failedCount` on the driver — and kept a
per-batch record of total, completed, failed and pending jobs. V4.0 had dropped both: a batch
only stamped a `batchId` on its envelopes, and `JobQueue::status()` filled `processing` and
`failed` with a constant 0, so it reported an empty dead-letter list whatever it held.

Counting a batch is only trustworthy if a job is counted once. Under at-least-once delivery
(ADR-009) a job can be acknowledged twice — its lease expires, another worker runs it — so
the count has to change in the same atomic step that settles the job, and only when that step
actually removed it.

## Decision

1. A narrow port, `QueueInspector`, holds the read and admin operations: `peek()`, `find()`,
   `remove()`, `move()`, `failed()`, `retryFailed()`, `status()` and `batch()`. Dashboards and
   admin commands depend on it alone; `QueueDriver` extends it, so every driver provides it and
   `JobQueue::status()` reports what the store holds.
2. The driver counts batches. `pushBatch()` adds a batch's jobs to its total; `acknowledge()`
   and `fail()` count a job once, as completed or failed, only when the call removed the job's
   record; `remove()` counts it as cancelled and `retryFailed()` makes it pending again.
   `acknowledge()` receives the envelope, like `fail()`, so the driver knows the batch without
   another read. `flush()` does not touch batch progress.
3. In Redis, each of those writes is one Lua script whose keys all carry the queue's hash tag,
   the batch record included (`{prefix}{queue}:batch:{id}`). That keeps the count atomic and the
   scripts valid in Redis Cluster. Batch records expire after `batchTtlSeconds` (7 days).
4. Consequently a batch job cannot be moved to another queue: its record lives in its own
   queue's slot. `move()` refuses it and returns false.
5. `retryFailed()` puts the job back in line before it leaves the dead-letter list: a crash in
   between leaves a duplicate, never a lost job.

## Consequences

- `BatchProgress` gives total, completed, failed, cancelled, pending and finished, and refuses
  counts that do not add up (`MalformedPayloadException`, 4016). `dispatchBatch()` returns a
  `DispatchedBatch` with the batch ID, its queue and the envelopes.
- Every driver implements eight more methods. `NullDriver` answers with empty results, which
  is the truth for a driver that keeps nothing.
- `move()` between two queues touches both queues' keys, so in Redis Cluster both must hash to
  the same slot; Redis rejects the script otherwise.
- A payload that can no longer be decoded is quarantined without being attributed to its batch,
  whose progress then stays one short of finished.

## Alternatives Considered

- **Inspection as an optional interface next to `QueueDriver`.** Callers would check
  `instanceof` and decorators would need conditional delegation; status would still be wrong
  for drivers without it.
- **Counting in the worker after acknowledging.** One more round trip per job, and a crash
  between the two writes leaves the count wrong.
- **A batch record shared by all queues.** It would allow moving batch jobs, but its key would
  live in another Redis Cluster slot, so the count could not be part of the settling script.

## References

- KaririCode Queue V3.1 (`QueueDriver` inspection operations, batch metadata hash).
- Laravel job batches (`job_batches`: total, pending and failed jobs).
- Redis documentation: `EVAL` and keys in Redis Cluster (hash tags).
