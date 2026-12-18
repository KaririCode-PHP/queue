# ADR-020 — The Dispatch Lane

**Status:** Accepted (6.0.0)
**Date:** 2026-12-18

## Context

An application dispatches jobs while it serves a request: the order is
saved, the receipt goes to a queue. That part of the package is on the
request path, and Specification 4.8.1 §13.4 (E-078) asks a component on the
request path for instruction lanes: a script whose instructions Devkit
counts under Valgrind in the `opcache` and `jit` modes, against a committed
baseline, with a tolerance of 1%. Instructions, unlike time, do not move
with the load of the machine, so a change that makes dispatching dearer
fails the lane.

The worker side is not on the request path: a worker runs jobs in its own
process, at its own pace.

## Decision

- One lane, `queue-dispatch` (`tools/quality/lane-dispatch.php`): a pass
  dispatches 100 jobs through `JobQueue` to a fresh in-memory driver, half
  of them with dispatch options (a queue, a delay, a retry limit), and
  encodes each envelope as the Redis driver stores it: JSON, signed with
  HMAC-SHA256. The clock is fixed, so every pass mints its identifiers on
  the same path.
- The lane checks its own totals (50 jobs on each queue, a signature on
  every payload) and fails when they are off.
- `devkit.php` declares the lane; `composer perf-cachegrind` runs it, and
  `tools/quality/devkit-instructions.json` holds the baseline, measured on
  PHP 8.4.28: 8,292,233 instructions per pass with `opcache` and 7,820,752
  with `jit`, about 83 thousand and 78 thousand per dispatch.

## Consequences

- A change that adds work to `dispatch()`, the envelope or the encoders
  fails the lane until its baseline is updated in the same pull request,
  where a reviewer sees the cost.
- The lane leaves out the network round trip to Redis, which the
  instructions of PHP do not measure.
- CI does not run the lane: it needs Valgrind and the PHP build of the
  baseline. `composer perf-cachegrind` repeats it locally.

## Alternatives Considered

- **A lane over the Redis driver.** Rejected: the time and instructions of
  a round trip belong to Redis and the network, not to the package.
- **A worker lane.** Rejected: the worker is not on the request path; its
  cost is the job's own.

## References

- KaririCode Specification 4.8.1 §13.4, E-078.
- KaririCode Devkit 1.9.0, `perf:cachegrind`.
- ADR-010 (payload integrity), ADR-015 (monotonic identifiers), ADR-017
  (quality gates through Devkit).
