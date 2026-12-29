# Security Policy

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Supported versions

| Version | Supported |
|---|---|
| 6.x | yes |
| < 6.0 | no |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/queue/security/advisories/new),
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org). Please do not open a public
issue.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime
dependency or in the tools that build a release is corrected within these
calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is
acknowledged within 7 days and triaged within 14, in private, and disclosure is
coordinated. A stricter deadline of another policy comes first. An exception
records its reason, the mitigation, an owner and an expiry date.

## Threat model

The package runs inside the application's processes: the code that
dispatches and the workers that process. Its inputs are the application's
jobs, handlers and configuration, and the bytes it reads back from the
backend. Those bytes are the main boundary: anyone who can write to the
Redis instance or to the PostgreSQL tables can put a payload in front of a worker.

| Threat | Defence |
|---|---|
| PHP object injection from a forged payload (CWE-502) | `unserialize()` runs through `UnserializeGuard` with `allowed_classes` always passed: the envelope's classes plus the job classes you list, or any class when you list none, which is the default and is safe only while nobody else can write to the backend; `SignedJobSerializer` verifies an HMAC-SHA256 with `hash_equals()` before any byte is decoded (4042), and refuses keys under 32 bytes (4043) (ADR-010) |
| A payload that does not decode, retried for ever | it is moved to the queue's `poison` list, or its row is marked `poison` on PostgreSQL, and the queue keeps flowing (ADR-009); an object that PHP cannot restore, an envelope with a field missing and a payload that names another job count as one |
| Deeply nested JSON exhausting the decoder | decoding stops at a nesting depth of 64 (4041) |
| A job that kills its worker every time (crash loop) | each redelivery after an expired lease spends an attempt; a job that exhausts its budget that way is dead-lettered without running again |
| A failure that hides the original error, or a retry that repeats a bug | the dead-letter reason is the root cause; misuse and configuration failures are not retried (ADR-008, ADR-012) |
| Resource exhaustion in a worker | `workerConcurrency` bounds the fibers of a `FiberQueueWorker`; `QueueWorker` and `FiberQueueWorker` stop when the process memory passes `workerMemoryLimitMb`, `EventLoopWorker` does not; a drain timeout bounds the shutdown of a `FiberQueueWorker` |
| A worker held by a job that never returns | with ext-pcntl, outside fibers, `TimeoutMiddleware` interrupts it; elsewhere jobs need their own I/O timeouts |
| Data of one job reaching the next on a persistent worker | workers clear the `ContextStorage` after every job (ADR-016); the package holds no static state |
| Log injection through exception messages | messages are fixed text; identifiers go through `quote()`; job and batch identifiers, rejected values and what a backend reported are typed data, and a cause is chained, never repeated (E-047) |
| The signing key in a stack trace | the key parameter is `#[\SensitiveParameter]` |
| One Redis connection used by two coroutines at once (Swoole) | documented: give each coroutine its own driver (docblock of `RedisDriver`) |

Out of scope, by design:

- Confidentiality of payloads: signing protects integrity; payloads stay
  readable in the backend. Encrypt sensitive job data in the job itself.
- Securing Redis and PostgreSQL: authentication, TLS and network access are the
  deployment's.
- Exactly-once processing: delivery on Redis and PostgreSQL is at least once, so
  handlers must be idempotent.
- Cross-process deduplication: `DeduplicationMiddleware` remembers jobs in
  one process only.
- Key rotation: a signed payload verifies with one key; rotating it requires
  draining the queue.

## ASVS 5.0 requirement map

The package declares level 1; level 2 and 3 rows are listed where the package
already helps. ASVS verifies applications, so each row names what the
package does and what stays with the application; the threat model above
gives the reasoning. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V2.2.1 input validation | 1 | `JsonJobSerializer`, the default, type-checks every field of a stored payload before it builds the envelope, and the error names the field; `PhpJobSerializer` refuses an envelope with a field missing or of another type, or with an identifier that is no UUID (4041); a payload that names another job than its record is refused by the Redis and the PostgreSQL driver; JSON decoding stops at a nesting depth of 64 (4041); a queue configuration with illegal worker settings cannot be built | — | `anInvalidFieldIsNamedInTheMessage`, `nestingStopsAtTheJsonDepthLimit`, `malformedJsonPayloadsRaiseMalformedPayloadException`, `anObjectThatDoesNotFitItsClassIsAMalformedPayload`, `theNativePayloadOfAnEnvelopeThatIsNotWholeIsMalformed`, `aPayloadThatNamesAnotherJobIsQuarantined`, `aSubstitutedPayloadIsQuarantinedBeforeDelivery`, `aQueueConfigurationExistsOnlyWithLegalWorkerSettings` |
| V11.4.1 approved hashes | 1 | payload signatures are HMAC-SHA256; keys under 32 bytes are refused (4043) | — | `shortSigningKeysAreRefused`, `aSignatureWithNothingAfterItIsRefused` |
| V1.5.2 safe deserialization | 2 | `SignedJobSerializer` checks the HMAC before the inner serializer sees a byte, so an unsigned, altered or foreign payload never reaches `unserialize()`; `PhpJobSerializer` and `JsonJobSerializer` restore only the envelope's classes and the job classes listed in `allowedClasses` | pass `allowedClasses`, sign, or both, whenever another process can write to the backend: by default (`null`) any class is admitted | `tamperedSignedPayloadIsRejectedBeforeDecoding`, `unsignedPayloadIsRejected`, `payloadSignedWithAnotherKeyIsRejected`, `allowListBlocksUndeclaredClasses`, `thePhpAllowListBlocksUndeclaredClasses`, `thePhpAllowListAdmitsEveryListedClass` |
| V13.3.1 secrets management | 2 | the signing key is a constructor argument marked `#[\SensitiveParameter]`, kept out of stack traces | read it from the environment or a secret store, and share it with every producer and worker | `aRefusedKeyStaysOutOfTheStackTrace` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; both locks audited | keep the application's own inventory | `composer security`, `composer sbom` |
| V15.2.2 resource-demanding functionality | 2 | `workerConcurrency` bounds the fibers of a `FiberQueueWorker`; `QueueWorker` and `FiberQueueWorker`, not `EventLoopWorker`, stop after the jobs in hand once process memory passes `workerMemoryLimitMb`; a drain timeout bounds the shutdown of a `FiberQueueWorker`; with ext-pcntl, outside fibers, `TimeoutMiddleware` interrupts a job that overruns; a payload that does not decode moves to the `poison` list and the queue keeps flowing | give jobs their own I/O timeouts where pcntl cannot interrupt them | `atConcurrencyOneJobsRunOneAfterAnotherUntilStopped`, `aWorkerOverItsMemoryLimitStopsAfterTheJobInHand`, `drainAbandonsJobsThatNeverFinish`, `hardTimeoutInterruptsARunningJob`, `undecodablePayloadIsQuarantinedAndDoesNotBlockTheQueue` |
| V16.4.1 log injection | 2 | messages are fixed text; identifiers go through `quote()` of the kariricode/exception base; job and batch identifiers, rejected values and what a backend reported are typed data, and a cause is chained, never repeated (E-047) | — | `NamedConstructorsTest`, `aQueueNameCannotForgeALogLine` |
| V16.5.3 fail securely | 2 | a job that exhausts its budget, redeliveries after an expired lease included, is dead-lettered with its root cause; misuse and configuration failures are not retried; a job without a handler goes straight to the dead letters | make handlers idempotent: delivery on Redis and PostgreSQL is at least once | `crashLoopingJobIsDeadLetteredWithoutRunningAgain`, `permanentFailureSkipsRetriesAndKeepsTheRootCause`, `missingHandlerGoesStraightToDeadLetter`, `aDeadLetterKeepsTheReasonItWasFailedWith` |
| V11.2.4 constant time | 3 | the signature is compared with `hash_equals()` | — | code (`SignedJobSerializer`) |

Shared state across jobs on persistent workers: the package declares no
static properties or variables, and workers clear the `ContextStorage`
after every job (`declaresNoStaticProperties`,
`eachJobLeavesAnEmptyContextBehind`).

## Supply chain

- Runtime dependencies: `kariricode/contract` (shared interfaces),
  `kariricode/exception` (the bases of the exceptions),
  `kariricode/async-primitives` (metrics, backoff, time limits and signals) and
  `psr/clock`. The application installs the packages of the
  [optional parts](README.md#requirements) that it uses.
- `composer.lock` and `devkit.lock` are committed. `composer security` audits the
  runtime and the toolchain, scans the tree for secrets and runs the fail-closed
  tests.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as a build artifact.
- CI checks the SHA-256 of KaririCode DevKit before it runs, pins every action by
  its full commit SHA and runs the dependency review on pull requests.
- Each release is a signed tag (Specification 4.11.0 §32.2).
