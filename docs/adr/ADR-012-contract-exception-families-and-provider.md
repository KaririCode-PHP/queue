# ADR-012: Contract Exception Families and Service Provider

## Status: Accepted
## Date: 2026-10-01

## Context

`kariricode/contract` 2.11.0 adds six exception families (Spec V4.3.3 §8.4)
and the `DI\ServiceProvider` / `DI\BindableContainer` pair. Each exception
implements exactly one family, and the families carry a promise the edge and
retry policies rely on:

| Family | Contract definition | Retry |
|---|---|---|
| `Runtime` | infrastructure fault; the same call may succeed later | yes |
| `Configuration` | set up with values it cannot work with; operators fix it, callers cannot | no |
| `Protocol` | wire data in a shape its protocol does not allow | no |
| `NotFound` | lookup by identity found nothing | no |
| `Validation` | caller-supplied input broke a rule the caller controls | no |

Before this change none of the 24 exception classes of the async stack
implemented a family, several classes mixed failures of different kinds,
and both retry paths (`RetryMiddleware`, `RetryExecutor`) repeated every
failure by default.

## Decision

**Classification rules** for these infrastructure packages:

- `Runtime` only for faults that can pass by themselves: timeouts, exhausted
  pools, driver I/O, crashed workers, failures after every retry.
- `Configuration` for anything fixed by changing code, setup or environment,
  **including misuse of the API** (illegal state, invalid argument from
  application code). Classifying misuse as `Runtime` would make retry
  policies repeat bugs; as `Validation`, the edge would answer 422 for a
  server-side defect.
- `Protocol` where stored payloads are parsed: decode failures, signature
  mismatches and identifiers inside a payload (wrapped by the serializer).
- `NotFound` for an unknown loop callback identifier.
- `Validation` is not used: these packages never validate end-user input.

**Structure.** Root bases (`QueueException`, `AsyncException`,
`EventLoopException`, `AsyncPrimitivesException`) are abstract and implement no
family. A category whose failures span families (`DriverException`,
`JobException`, `SerializationException`, `WorkerException` here) is
abstract too and gets one final subclass per family; its factories stay
where they were and return the subclass, so `catch (DriverException)` and
`JobException::permanentFailure()` keep working. Codes are unchanged.

| Category (Queue) | Runtime | Configuration | Protocol |
|---|---|---|---|
| `DriverException` | `DriverFailureException` | `UnsupportedCapabilityException` | — |
| `JobException` | `JobFailedException` | `UnprocessableJobException` | — |
| `SerializationException` | — | `SerializerMisuseException` | `MalformedPayloadException` |
| `WorkerException` | `ShutdownTimeoutException` | `WorkerMisuseException` | — |
| `QueueException` | — | `InvalidConfigurationException` | — |

**Retry by family.** With no predicate, `RetryMiddleware` and
`RetryExecutor` ask `RetryConfiguration::isTransient()`: a `Runtime` failure
is retried, any other family goes straight to the dead-letter path, and a
throwable outside the contract is retried as before.

**Provider.** `QueueServiceProvider` implements `DI\ServiceProvider`:
`register()` only binds (a `JobQueue` singleton, a `QueueWorker`
factory, a `WorkerPool` singleton) and resolves the driver, telemetry and
backoff from the container at build time; `boot()` has nothing to wire. The
static `create()` / `createWorker()` helpers stay for use without a
container.

## Alternatives Considered

- **One family per category, moving minority factories elsewhere.** Would
  break `JobException::permanentFailure()` and `catch` blocks for no gain.
- **`Runtime` for API misuse.** Contradicts the contract's own definition
  ("the same call may succeed later") and drives pointless retries.

## Consequences

### Positive
- The edge, loggers and retry policies classify every failure of the stack
  without knowing its classes; a conformance test keeps it that way.
- Misconfigured jobs are dead-lettered on the first attempt instead of
  consuming their retry budget.

### Negative
- `kariricode/contract` ^2.11 becomes a runtime dependency of all four
  packages, so their lock files wait for that tag.
- API misuse under `Configuration` is this stack's reading of the contract;
  the contract should say it explicitly (proposed for 2.12). Cancellation
  (`EventLoop\CancelledException`) is `Runtime` and retry policies should
  not repeat it.

## References
- KaririCode Contract 2.11.0, `Exception\*` and `DI\*` docblocks.
- KaririCode Spec V4.3.3 §8.4, §8.5, §20.1.
- RFC 9110 §15.5 and §15.6 (status codes the edge maps families to).
