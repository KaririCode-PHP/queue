# ADR-012 — Exceptions, the QU Code Block 4000–4099 and the Service Provider

**Status:** Accepted
**Date:** 2026-10-01 (revised 2026-11-27)

## Context

kariricode/contract 2.11 defines the exception families of Spec V4.3.3 §8.4
and the `DI\ServiceProvider` / `DI\BindableContainer` pair. Each family
carries a promise that edges and retry policies rely on:

| Family | Contract definition | Retry |
|---|---|---|
| `Runtime` | infrastructure fault; the same call may succeed later | yes |
| `Configuration` | set up with values it cannot work with; operators fix it, callers cannot | no |
| `Protocol` | wire data in a shape its protocol does not allow | no |
| `NotFound` | lookup by identity found nothing | no |
| `Validation` | caller-supplied input broke a rule the caller controls | no |

The development line had an abstract `QueueException` root and four
abstract categories (`DriverException`, `JobException`,
`SerializationException`, `WorkerException`) with one final subclass per
family. Codes were integers inside the factories, messages interpolated the
caller's values and the messages of other exceptions, and six factories were
never called (an unsupported capability, a processing failure, max retries
exceeded, already running, not running, shutdown timeout). The Spec
identifies a failure by its family plus a code from the block that the
ecosystem registry (kariricode/exception, CODE-BLOCKS.md) gives one package;
erratum E-047 forbids repeating input unquoted in a message.

## Decision

- The registry gives kariricode/queue block 4000–4099 under the prefix QU;
  kariricode/exception 2.0.2 lists it, so the constraint is `^2.0.2`. The
  enum is `QuCode`, after the prefix. The block follows the modules:
  4000–4009 configuration, 4010–4019 drivers, 4020–4029 jobs and dispatch
  input, 4030–4039 workers, 4040–4049 serialization.
- Codes, one per outcome:

  | Code | Case | Class (family) | Thrown by |
  |---|---|---|---|
  | 4001 | `InvalidConfiguration` | `InvalidConfigurationException` (Configuration) | `QueueConfiguration`, `RedisDriverOptions`, inspection pages below 1 job or before offset 0 |
  | 4010 | `PushFailed` | `DriverFailureException` (Runtime) | `push()`, `pushBatch()`, `dispatch()`, `dispatchBatch()`, the dead-letter write of `fail()` |
  | 4011 | `PopFailed` | `DriverFailureException` (Runtime) | `pop()`, a poison payload included |
  | 4012 | `AcknowledgeFailed` | `DriverFailureException` (Runtime) | `acknowledge()` |
  | 4014 | `OperationFailed` | `DriverFailureException` (Runtime) | counts, `flush()` and inspection |
  | 4015 | `ScriptFailed` | `DriverFailureException` (Runtime) | a Lua script Redis rejected |
  | 4016 | `InconsistentBatch` | `MalformedPayloadException` (Protocol) | batch counts that do not add up |
  | 4017 | `TransactionFailed` | `DriverFailureException` (Runtime) | an `EXEC` Redis aborted |
  | 4020 | `HandlerNotFound` | `UnprocessableJobException` (Configuration) | a job class with no handler |
  | 4023 | `PermanentFailure` | `UnprocessableJobException` (Configuration) | `RetryMiddleware`, `FiberQueueWorker` |
  | 4024 | `InvalidIdentifier` | `InvalidInputException` (Validation) | `JobIdentifier` |
  | 4025 | `InvalidDispatchOption` | `InvalidInputException` (Validation) | `DispatchOptions` |
  | 4033 | `ForeignSuspension` | `WorkerMisuseException` (Configuration) | the cause of 4023 under `FiberQueueWorker` |
  | 4040 | `EncodeFailed` | `SerializerMisuseException` (Configuration) | a job that cannot be encoded |
  | 4041 | `DecodeFailed` | `MalformedPayloadException` (Protocol) | a payload that does not decode to an allowed envelope |
  | 4042 | `SignatureMismatch` | `MalformedPayloadException` (Protocol) | `SignedJobSerializer` |
  | 4043 | `WeakSigningKey` | `SerializerMisuseException` (Configuration) | a signing key under 32 bytes |

- Seven final classes on the kariricode/exception bases, built by named
  constructors only (a conformance test checks it). Messages are fixed
  text; a value from the caller goes through `quote()`, and what a backend or
  decoder reported is chained as the previous exception, never repeated.
- Classification: `Runtime` only for faults that can pass by themselves
  (driver I/O, an aborted transaction, a rejected script). `Configuration`
  for anything fixed by changing code, setup or environment, misuse of the
  API included: a job that suspends outside `cooperate()`, a weak key, a job
  that cannot be encoded, a missing handler, a failure classified as
  permanent. `Protocol` where stored bytes are parsed. `Validation` for input
  the caller passes and can correct: identifiers and dispatch options.
  `NotFound` is not used: lookups return `null` (`find()`, `batch()`).
- 4013, 4021, 4022, 4030–4032 and 4050–4059 belonged to the unused factories
  and to the removed `RateLimitMiddleware` (ADR-007). No version had been
  published, so they are simply not assigned; from 4.0.0 on a code is never
  renumbered or reused.
- `RetryMiddleware` without a predicate retries by family (ADR-008).
- `QueueServiceProvider` implements `DI\ServiceProvider`. `register()` only
  binds: the `QueueConfiguration`; a `JobQueue` singleton built by
  `create()` from the driver, telemetry and backoff the container has
  bound; a `QueueWorker` factory; a `WorkerPool` singleton; and the
  inspection port (ADR-014) as the queue's driver. `boot()` has nothing to
  wire. The static `create()`, `createWorker()` and
  `createPool()` serve applications without a container.

## Consequences

- Handlers branch on `$e->errorCode` (a `QuCode`) or on the family; edges,
  loggers and retry policies classify every failure without knowing these
  classes.
- Misconfigured jobs are dead-lettered on the first attempt instead of
  spending their retry budget.
- Codes are stable API; a new one takes the next free number in its range.
- The QU row of CODE-BLOCKS.md moves from "claimed" to "released" with this
  release.

## Alternatives Considered

- **Keep the abstract categories with one subclass per family.** Rejected:
  callers map the family, kariricode/exception already provides the bases,
  and six of the factories had no caller.
- **`Runtime` for API misuse.** Rejected: the contract's definition ("the
  same call may succeed later") does not hold, and retry policies would
  repeat bugs.
- **Dispatch options as Configuration** (the development line). Rejected:
  the caller passes them and can correct them, which is the definition of
  Validation.

## References

- KaririCode Spec V4.3.3 §8.4, §8.5, E-047.
- kariricode/contract 2.11 `Exception\*`, `DI\*`; kariricode/exception
  `ErrorCode`, CODE-BLOCKS.md.
- https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
- RFC 9110 §15.5 and §15.6 (the status codes edges map families to).

## Amendment — 2026-12-18: the family says who must act (6.0.0)

Specification 4.8.1 §8.4 (E-075, E-076) gives a failure the family of
whoever can fix it, and tells the request's caller (an edge's client) from
the calling code (the application that uses the package). ADR-019 gives each
code its own final class. Four codes change family; none changes its number:

| Code | Until 5.x | 6.0.0 | Who acts |
|---|---|---|---|
| 4016 | Protocol | Runtime | The counts come from the store, a dependency: data a dependency answered is never the caller's fault. |
| 4041 | Protocol | Runtime | The payload comes from the store; the driver quarantines it. |
| 4042 | Protocol | Runtime | The same: a missing or wrong signature on data from the store. |
| 4025 | Validation | Configuration | The application's code builds the `DispatchOptions` it passes, so a wrong option is misuse of the API that only a change of that code fixes. This reverses the third alternative above, which took the calling code for the caller. |

`RetryMiddleware` never sees these four: they happen before a job runs or
outside one. The other codes keep their families.
