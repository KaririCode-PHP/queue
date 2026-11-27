# Security Policy

## Supported versions

| Version | Supported |
|---|---|
| 4.x | yes |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/queue/security/advisories/new),
or by e-mail to walmir.silva@kariricode.org. Please do not open a public
issue.

## Threat model

The package runs inside the application's processes: the code that
dispatches and the workers that process. Its inputs are the application's
jobs, handlers and configuration, and the bytes it reads back from the
backend. Those bytes are the main boundary: anyone who can write to the
Redis instance can put a payload in front of a worker.

| Threat | Defence |
|---|---|
| PHP object injection from a forged payload (CWE-502) | `unserialize()` always runs with an explicit `allowed_classes`: the envelope's classes plus the job classes you list; `SignedJobSerializer` verifies an HMAC-SHA256 with `hash_equals()` before any byte is decoded (4042), and refuses keys under 32 bytes (4043) (ADR-010) |
| A payload that does not decode, retried for ever | it is moved to the queue's `poison` list and the queue keeps flowing (ADR-009) |
| Deeply nested JSON exhausting the decoder | decoding stops at a nesting depth of 64 (4041) |
| A job that kills its worker every time (crash loop) | each redelivery after an expired lease spends an attempt; a job that exhausts its budget that way is dead-lettered without running again |
| A failure that hides the original error, or a retry that repeats a bug | the dead-letter reason is the root cause; misuse and configuration failures are not retried (ADR-008, ADR-012) |
| Resource exhaustion in a worker | `workerConcurrency` bounds the fibers of a `FiberQueueWorker`; workers stop when the process memory passes `workerMemoryLimitMb`; a drain timeout bounds shutdown |
| A worker held by a job that never returns | with ext-pcntl, outside fibers, `TimeoutMiddleware` interrupts it; elsewhere jobs need their own I/O timeouts |
| Data of one job reaching the next on a persistent worker | workers clear the `ContextStorage` after every job (ADR-016); the package holds no static state |
| Log injection through exception messages | messages are fixed text; values the caller passed go through `quote()`, and what a backend or decoder reported is chained, never repeated (E-047) |
| The signing key in a stack trace | the key parameter is `#[\SensitiveParameter]` |
| One Redis connection used by two coroutines at once (Swoole) | documented: give each coroutine its own driver (SPEC-001 §7.3) |

Out of scope, by design:

- Confidentiality of payloads: signing protects integrity; payloads stay
  readable in the backend. Encrypt sensitive job data in the job itself.
- Securing Redis: authentication, TLS and network access are the
  deployment's.
- Exactly-once processing: delivery on Redis is at least once, so handlers
  must be idempotent.
- Cross-process deduplication: `DeduplicationMiddleware` remembers jobs in
  one process only.
- Key rotation: a signed payload verifies with one key; rotating it requires
  draining the queue.

## ASVS 5.0, level 1

The relevant requirements are safe deserialization of untrusted data
(allow-lists and signatures before decoding), input validation of stored
payloads (every field checked, nesting bounded), resource management
(bounded concurrency, memory limits, timeouts, poison isolation), error
handling and logging that does not lose or inject (root causes recorded,
fixed messages with quoted values), and the protection of secrets in memory
dumps (`#[\SensitiveParameter]`); the threat model above maps them.
