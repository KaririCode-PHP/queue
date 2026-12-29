# ADR-009 — At-Least-Once Delivery in RedisDriver

**Status:** Accepted
**Date:** 2026-09-30 (revised 2026-11-27)

## Context

The first `RedisDriver` removed a job on pop and had an empty
`acknowledge()` while declaring the `Acknowledgment` capability, so a crash
in the middle of a job lost it. It promoted delayed jobs with
`ZRANGEBYSCORE` followed by a pipelined `ZREM` and `LPUSH`, so two workers
could promote the same job. It declared `AtomicBatch` but used a pipeline,
batches ignored priority and delay, delayed jobs lost their priority, and
`fail()` overwrote the `DeadLetter` status.

The review for 4.0.0 found more. A command that failed inside a `MULTI`
left the connection in the transaction, so the connection's next commands
were queued instead of run; so did a payload that failed to encode, since
encoding happened inside the `MULTI`. An `EXEC` that Redis aborted returned
`false`, which was taken for success. `failed()` broke on a dead letter
that no longer decoded, and `status()` read its counts in three round trips.

## Decision

- All keys of a queue share the hash tag `{queue}`, so they live in one
  Redis Cluster slot and multi-key operations stay atomic:

  ```
  jobs        HASH  id → "<readyScore>|<payload>"
  ready       ZSET  id, score = −priority·10¹³ + enqueuedAtMs
  delayed     ZSET  id, score = availableAtMs
  reserved    ZSET  id, score = leaseExpiresAtMs
  deliveries  HASH  id → reservations since the last push
  failed      LIST  dead-lettered envelopes
  poison      LIST  payloads that could not be decoded
  batch:{id}  HASH  total, completed, failed, cancelled (ADR-014)
  ```

- **pop** is one Lua script: promote due delayed jobs, return expired leases
  to `ready`, reserve the next job with a fresh lease and count the
  delivery. Scores travel as strings, because Lua 5.1 formats numbers with
  14 significant digits.
- **acknowledge, fail and the other writes that count batches** are Lua
  scripts too (ADR-014). `fail()` keeps the `DeadLetter` status and the
  original reason. A script that Redis rejects is reported (4015) and the
  connection's last error is cleared.
- **push, pushBatch, flush, size, status and the quarantine** run in one
  `MULTI`/`EXEC` each, through one helper. Payloads are encoded before the
  `MULTI`. A command that fails inside it discards the transaction before
  the error propagates. An `EXEC` without replies is reported (4017), never
  taken for success. A push also removes any reservation of the same id, so
  a scheduled retry is never delivered twice.
- **Crash accounting:** each redelivery after an expired lease counts as a
  spent attempt; a job that exhausts its budget this way is dead-lettered
  without running again.
- **Poison payloads** move to `poison` and `pop()` reports a
  `DriverFailureException` (4011, counted as `queue.driver.pop_error`). If
  the quarantine fails, the payload stays reserved and its lease brings it
  back. Listings leave out records that no longer decode.
- `BlockingPop` is not supported: a script cannot block.

## Amendment — 2026-12-28: a redelivery beside the first run (6.4.0)

A lease can end while its job still runs. The job is then delivered again, perhaps
to the same process, where `DeduplicationMiddleware` skips it. Acknowledging that
delivery removed the only record of a job that could still fail.

- `JobQueue` pushes a redelivery that was skipped beside a run of the same job
  back, with the attempts it arrived with and a delay of at least one second
  (`queue.job.redelivery_deferred`), and reports a failure with
  `OperationFailedException::staleLease()`.
- A redelivery that reaches another process runs there: delivery stays at least
  once.
- A payload that names another job than its record is poison: its acknowledgement
  would go to the other job, and the record would come back after every lease
  (ADR-010).

## Consequences

- No job is lost when a worker crashes, and promotion creates no duplicate
  (verified with 4 forked consumers over 60 jobs). Batches are atomic;
  poison is isolated.
- Every Redis failure is reported with its QU code and the backend's error
  chained; `RedisDriverFailureTest` drives each case against a real server
  through a scripted `\Redis`.
- At least once means a job can run twice after its lease expires: handlers
  must be idempotent.
- `leaseSeconds` must exceed the longest job; keep it above the timeout
  limit (the rule Laravel states for `retry_after`).
- Delays and leases use the time of the Redis server since 6.2.0, and the client
  clock before. The client clock still gives an envelope its timestamps.
- Workers poll with adaptive backoff.

## Alternatives Considered

- **BLMOVE into a processing list** (the reliable-queue pattern of the Redis
  documentation): no priorities, no delays, no lease deadline.
- **Redis Streams with consumer groups:** strong semantics, but priorities
  need one stream per level and delays still need a sorted set. To revisit
  for 5.0.
- **Pipelines instead of transactions:** fewer round trips, but not atomic.

## References

- https://github.com/laravel/framework/blob/12.x/src/Illuminate/Queue/RedisQueue.php
- https://redis.io/docs/latest/develop/interact/programmability/eval-intro/
- https://redis.io/docs/latest/develop/interact/transactions/
- https://redis.io/docs/latest/operate/oss_and_stack/reference/cluster-spec/#hash-tags
- https://redis.io/docs/latest/commands/lmove/
- ADR-014, ADR-015.
