# ADR-009: At-Least-Once Delivery in RedisDriver

## Status: Accepted
## Date: 2026-09-30

## Context

The first RedisDriver:
- removed the job on pop and had an empty `acknowledge()` while declaring
  the `Acknowledgment` capability — a crash mid-job lost the job;
- promoted delayed jobs with `ZRANGEBYSCORE` followed by a pipelined
  `ZREM` + `LPUSH`, so two workers could promote the same job;
- declared `AtomicBatch` but used a pipeline, and batches ignored priority
  and delay;
- dropped the priority of delayed jobs and overwrote `DeadLetter` status
  with `Failed`.

## Decision

All keys of a queue share the hash tag `{queue}`, so they live in one
Redis Cluster slot and multi-key operations stay atomic:

```
jobs        HASH  id → "<readyScore>|<payload>"
ready       ZSET  id, score = enqueuedAtMs − priority·10¹³
delayed     ZSET  id, score = availableAtMs
reserved    ZSET  id, score = leaseExpiresAtMs
deliveries  HASH  id → reservations since the last push
failed      LIST  dead-lettered envelopes
poison      LIST  payloads that could not be decoded
```

- **push / pushBatch** — one MULTI/EXEC per call. A push also removes any
  reservation of the same id, so a scheduled retry is never delivered
  twice. The ready score orders by priority, then FIFO; values stay below
  2^53 and are exact as doubles.
- **pop** — one Lua script (scripts execute atomically): promote due
  delayed jobs, return expired leases to `ready`, reserve the next job with
  a fresh lease and increment its delivery counter. Scores travel as
  strings because Lua 5.1 formats numbers with 14 significant digits.
- **acknowledge / fail** — MULTI removing every trace of the id; `fail()`
  keeps `DeadLetter` status and the original reason.
- **Crash accounting** — each redelivery after an expired lease counts as a
  spent attempt. A job that exhausts its budget this way is dead-lettered
  without running again (poison-pill protection).
- **Poison payloads** — moved to `poison`; `pop()` reports a
  DriverException (counted as `queue.driver.pop_error`) and the queue keeps
  flowing.
- `BlockingPop` and `JobRemoval` are declared unsupported.

## Alternatives Considered

- **BLMOVE into a processing list** (the "reliable queue" pattern in the
  Redis docs): no priorities, no delays, no lease deadline.
- **Redis Streams with consumer groups**: strong semantics, but priorities
  need one stream per level and delays still need a sorted set. Revisit
  for 5.0.

## Consequences

### Positive
- No job loss on worker crash; no duplicate from delayed promotion
  (verified with 4 forked consumers over 60 jobs); atomic batches; poison
  isolation.

### Negative
- At-least-once means a job can run twice after a lease expires: handlers
  must be idempotent.
- `leaseSeconds` must exceed the longest job — keep it above the
  TimeoutMiddleware limit (the same rule Laravel states for `retry_after`
  and the worker timeout).
- Delays and leases use the client clock; worker hosts must be
  NTP-synchronised.
- No blocking pop: workers poll with adaptive backoff.

## References
- Laravel RedisQueue (reserved sorted set + `retry_after`):
  https://github.com/laravel/framework/blob/12.x/src/Illuminate/Queue/RedisQueue.php
- Redis — scripting and atomicity:
  https://redis.io/docs/latest/develop/interact/programmability/eval-intro/
- Redis Cluster — hash tags:
  https://redis.io/docs/latest/operate/oss_and_stack/reference/cluster-spec/#hash-tags
- Redis LMOVE — reliable queue pattern:
  https://redis.io/docs/latest/commands/lmove/

## Amendment — 2026-10-01

Jobs enqueued in the same millisecond share a score, and Redis orders equal scores by member, the
job ID. With IDs random below the millisecond, those jobs, every job of one batch among them, ran in
no particular order; the tests advanced a fake clock 2 ms between pushes and never exercised the tie.
ADR-015 restores FIFO: job IDs now increase in dispatch order within a millisecond.
