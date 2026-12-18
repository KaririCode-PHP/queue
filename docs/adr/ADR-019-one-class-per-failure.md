# ADR-019 — One Final Class per Failure

**Status:** Accepted (6.0.0)
**Date:** 2026-12-18

## Context

Up to 5.0.0 the queue threw seven classes for seventeen codes: a class such
as `DriverFailureException` carried six codes, and its named constructors
picked the code. Some took text from their callers:
`InvalidConfigurationException::invalidValue($field, $rule)` and
`InvalidInputException::invalidDispatchOption($field, $rule)` took the rule,
`MalformedPayloadException::decodeFailed($reason)` took the reason, and
`transactionFailed()` and `scriptFailed()` put what Redis reported into the
message. The identifiers of jobs and batches appeared in messages.

KaririCode Specification 4.8.1 §8.4 asks for one `final` class per failure
on the base of its family (E-073, E-074): a private constructor that fixes
the code, one named constructor per rule that takes no text from its
caller, and typed data for what a handler needs. The family says who must
act (E-075, E-076), and a message repeats no value it was given (E-047).

## Decision

- Seventeen final classes, one per case of `QuCode`, on the bases of
  kariricode/exception. `InvalidConfigurationException` (4001) and
  `WorkerMisuseException` (4033) keep their names; the others are new:
  `PushFailedException` 4010, `PopFailedException` 4011,
  `AcknowledgeFailedException` 4012, `OperationFailedException` 4014,
  `ScriptFailedException` 4015, `InconsistentBatchException` 4016,
  `TransactionFailedException` 4017, `HandlerNotFoundException` 4020,
  `PermanentFailureException` 4023, `InvalidIdentifierException` 4024,
  `InvalidDispatchOptionException` 4025, `EncodeFailedException` 4040,
  `DecodeFailedException` 4041, `SignatureMismatchException` 4042 and
  `WeakSigningKeyException` 4043.
- `DriverFailureException`, `InvalidInputException`,
  `MalformedPayloadException`, `SerializerMisuseException` and
  `UnprocessableJobException` become interfaces of the codes they carried,
  so a `catch` of them keeps working, and `RetryMiddleware` still lets an
  `UnprocessableJobException` through. `QueueException` takes every
  failure, with `$errorCode` typed as kariricode/exception's `ErrorCode`.
- One named constructor per rule: the ranges of a setting
  (`blank`, `negative`, `notPositive`, `belowOne`, `sleepRangeInverted`)
  and of a dispatch option (`blank`, `negative`) name the setting; the
  twelve rules a payload can break each have their own constructor of
  `DecodeFailedException`, and a missing signature is apart from a wrong one.
- Typed data instead of text: `$queueName`, `$operation`, `$jobId`,
  `$batchId`, `$jobClass`, `$setting`, `$option`, `$field`, `$length`,
  `$minimum`, and `$redisError`, what Redis reported for a transaction or a
  script, which never reaches the message. Queue names, operations, job
  classes, settings and fields are identifiers of the application or of
  this package and are quoted in the message; job and batch identifiers
  are not.

## Consequences

- Breaking for code that called the 5.x factories: the README's "Upgrading
  from 5.x" maps each one.
- Breaking for a handler that read an identifier, a rule or a reason out of
  a message: it reads the typed data.
- `ExceptionShapeTest` and `NamedConstructorsTest` keep the shape and every
  named constructor's code, family, message and data on every run.

## Alternatives Considered

- **Keep the backend's text in the message, quoted.** Rejected: a
  dependency's text can carry anything (E-047); as data, a log can still
  record it.
- **A reason enum for 4041.** Rejected: twelve named constructors state the
  twelve rules, each with its own text, and `$field` names the field where
  a rule has one.

## References

- KaririCode Specification 4.8.1 §8.4, E-047, E-073 … E-076.
- ADR-008 (failure classification), ADR-010 (payload integrity), ADR-012
  (contract exception families), ADR-018 (retry by category).
