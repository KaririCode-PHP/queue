# ADR-015 — Monotonic Identifiers

**Status:** Accepted
**Date:** 2026-10-01

Related: ADR-009 (at-least-once delivery), ADR-013 (the driver owns the clock).

## Context

`RedisDriver` orders the ready jobs of a priority by a score built from the enqueue millisecond.
Redis orders members with equal scores lexicographically, and the member is the job ID.
`JobIdentifier::at()` fills everything after the millisecond at random, so jobs enqueued in the
same millisecond ran in random order, every job of a batch among them, since `dispatchBatch()`
stamps one instant. The driver's FIFO test advanced a fake clock 2 ms between pushes and never
hit the tie; a test that keeps the clock still failed for 20 jobs, dispatched one by one and as a
batch.

## Decision

1. `JobQueue` issues IDs through a `JobIdentifierSequence`, one per instance, following RFC 9562,
   §6.2, Method 1: a 42-bit counter right after the timestamp (rand_a and the top 30 bits of
   rand_b), the most the RFC recommends; seeded with 41 random bits on each new millisecond, the
   leftmost bit left at 0 as the RFC's rollover guard; raised by one per ID; 32 random bits per ID
   after it.
2. When the clock steps back, the sequence keeps the latest millisecond it used and keeps
   counting, instead of issuing a smaller ID. The RFC's general guidance on rollover is to wait for
   the clock, which a worker on an event loop should not do; the counter's size makes it moot, as
   an overflow takes 2^41 IDs within one millisecond or one regression. Should it happen, the ID
   fails validation (4024) instead of breaking the order silently.
3. `JobIdentifier::at()` stays as it was, for envelopes built by hand; it sorts by millisecond only.

## Amendment — 2026-12-28: a line break after a UUID (6.4.0)

`JobIdentifier` accepted a UUID with a line break after it, since `$` in a pattern also matches
before a final line break, and the store and the log lines received a value that is no UUID. It is
refused with `InvalidIdentifierException` (4024). Within 6.x this is an exception to Specification
4.11.0 §32.3.

## Consequences

- The jobs of one priority from one `JobQueue` run in dispatch order, batches included, even within
  a millisecond. Two producers (processes or `JobQueue` instances) enqueueing in the same
  millisecond interleave arbitrarily: without a central sequence there is no order between them.
- A retried job keeps its ID, so in the millisecond it is enqueued again it goes before jobs
  dispatched after its first dispatch.
- The first ID of a millisecond carries 73 random bits (41 + 32), as common Method 1
  implementations do; the following ones share the counter's start and differ in their 32 random
  bits, unique within the producer by construction.
- The sequence holds state, so it lives in the `JobQueue` instance (§12 forbids static state). The
  format stays a valid UUIDv7; stores need no change.

## Alternatives Considered

- **Method 3, sub-millisecond clock precision in rand_a.** It cannot order IDs stamped with the same
  instant, which is exactly what a batch is.
- **A tie-breaker in the Redis score.** Scores are doubles: at their magnitude (about 10^13) a
  millisecond holds a few hundred distinct fractions at most, and a batch can be larger.
- **A Redis list per priority.** Strict FIFO, but ADR-009 chose sorted sets because lists give no
  priorities, delays or lease deadlines.
- **Method 2, random increments.** The same guarantee with less predictable gaps, but it needs
  74-bit arithmetic that PHP integers do not offer.

## References

- RFC 9562, Universally Unique IDentifiers (UUIDs), §6.2 Monotonicity and Counters.
- Medo.Uuid7, a Method 1 implementation: 26-bit counter with a guard bit, 73 bits of entropy.
- Redis documentation, sorted sets: members with equal scores are ordered lexicographically.
