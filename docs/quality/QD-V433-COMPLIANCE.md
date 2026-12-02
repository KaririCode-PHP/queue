# QD-V433: kariricode/queue 4.0.0 — compliance with Spec V4.3.3

**Status:** Measured · **Date:** 2026-11-27 · PHP 8.4.28, Redis 7.0.15, PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.5, Eris 1.2.1 (all pinned in `devkit.php`, ADR-017)

Reproduce with `composer check` and `composer security`; each number below
comes from that run, with ext-redis and a Redis server reachable, so the
Redis suites ran. Runtime: kariricode/async-primitives 4.1.0,
kariricode/contract 2.12.1, kariricode/exception 2.0.2, psr/clock 1.0.0;
integrations under test: kariricode/async 4.2.0, kariricode/eventloop 4.2.0,
psr/event-dispatcher 1.0.0.

Toolchain amended 2026-12-02: the complexity check, the secret scan and
the SBOM run from KaririCode Devkit 1.3.1 (`kcode complexity`,
`kcode secret:scan` with its self-test, `kcode sbom`), and CI pins kcode
1.3.1 by version and SHA-256. The copies in `tools/` are gone; the tool
versions pinned in `devkit.php` do not change.

## 1. Gates (§29.1)

| Gate | Command | Result |
|---|---|---|
| Style | `composer cs-check` (PER-CS 2.0) | pass: 0 files to fix |
| Static analysis | `composer phpstan` (level max; src, tests, tools) | pass: 0 errors |
| Static analysis | `composer psalm` (errorLevel 1, no baseline) | pass: 0 errors |
| Complexity | `composer complexity` | pass: 291 methods within budget, 0 accepted breaches; cognitive complexity 0 errors |
| Unit and integration | `composer test-unit` | 323 tests, all pass |
| Conformance | `composer test-conformance` | 691 tests, 2108 assertions, all pass |
| Coverage | PHPUnit with pcov | lines 99.84% (1232 of 1234), methods 99.22% (253 of 255) |
| Mutation | `composer mutation` (MSI and covered MSI ≥ 80) | pass: MSI 93.64%, covered MSI 93.64% (1415 mutants: 1282 killed, 38 timed out, 5 errored, 90 escaped) |
| Security | `composer security` | `composer audit --locked`: 0 advisories (runtime and toolchain); secret scan: clean |
| SBOM | `composer sbom` | CycloneDX 1.5, 4 runtime components |

The property-based tests draw their inputs at random, so the number of
assertions varies from run to run; `ERIS_SEED` reproduces a run.

The two uncovered lines run only without ext-pcntl: `GracefulShutdown`
without a signal handler (ADR-001). CI installs ext-pcntl, so they cannot
run there.

The soft budget of 10 public methods is exceeded by the four drivers (17:
the `QueueDriver` and `QueueInspector` operations, ADR-014), `JobEnvelope`
(14: its `with…()` transitions and stamp readers) and `JobQueue` (11).

The 90 escaped mutants are equivalent, or change values no test can pin
without controlling the machine:

| Mutants | Why they survive |
|---|---|
| 17 `(int)` casts removed, around `hrtime(true)` and the `format('U')` and `format('v')` of instants | PHP's arithmetic gives the same int on 64-bit; the casts are there for Psalm's strict operands |
| 6 `(string)` casts removed from Lua script arguments | phpredis sends an integer as its decimal string |
| 24 changes in `RedisDriver`'s handling of replies Redis never gives for these commands: the fallback of `integer()`, `scriptReply()` and `script()` for a non-integer reply, `sumOfFirst()` and `strings()` on replies of another shape, a stored record without its separator, the guards of `reservation()` on the pop script's three-element reply, a third count in `size()`, `array_values()` on a list | no real server produces those replies, so the paths agree on every reply it does produce |
| 12 changes to durations: `1_000_000` off by one in `JobQueue` and `LoggingMiddleware`, and the rounding of `LoggingMiddleware`'s duration (one decimal, `floor()`, `ceil()`) | they differ by parts per million, or only after rounding a real duration a test cannot know exactly |
| 5 changes to `MemoryGuard`'s threshold (`1023` or `1025` for a factor, `>` for `>=`) | they move the limit by a kilobyte or a byte, below what a test can steer `memory_get_usage()` to |
| 3 defaults of `maxJobs` changed to `-1` | any value below 1 means no limit |
| 3 `try`/`finally` blocks unwrapped around `processNext()` and `processEnvelope()` | neither throws: `processEnvelope()` catches every failure and the pop goes through `tryPop()` |
| 3 marker values set to `false` (`JobFibers`, `DeduplicationMiddleware`, `FiberQueueWorker`'s yielded set) | only the key's presence is read |
| 4 in `EventLoopWorker`: the generation counter decremented, a 1 ms delay for the first poll and after a job, the `return` after a stop removed | any change of the counter separates the chains; one millisecond is below what the loop's timers let a test see; the code after the `return` does not reschedule a stopped worker |
| 3 in `FiberQueueWorker`: `\|\|` for `&&` on a fiber that is never null, the `return` after a fiber error removed, `<=` for `<` on the drain deadline | the next check forgets the terminated fiber the same way; the deadline differs by one nanosecond |
| 4 in `MemoryDriver`: `-1` or `1` for the availability of a job without delay, pending and reserved looked up in the other order, the offset of `failed()`'s page check | every such value is below now; a job is never pending and reserved at once; that offset is always valid |
| 1 in `JobQueue`: the null-safe call removed in the dead-letter counter | it sits in a `try` whose `catch` counts nothing without a collector either |
| 2 in `JobIdentifier`: one more random byte drawn, a 13-character final group | the extra byte is not used; only 12 characters remain |
| 3 more: `singleton: false` for the provider's `QueueInspector`, the `(float)` cast of an int `timeout` stamp, the `throw` of a malformed signature removed | the inspector resolves to the singleton queue's driver either way; PHP widens an int to a float parameter; the signature comparison that follows fails with the same 4042 |

## 2. Rules (§29.2), checked by `tests/Conformance`

| Rule | Result |
|---|---|
| One type per file, strict types, namespace | 62 of 62 types |
| Classes final | 46 of 46 classes |
| Exception families (§8.4) | 7 of 7 classes, one family each, on kariricode/exception bases; named constructors only |
| Codes (registry 4000–4099, prefix QU) | 17 codes, unique, in the module ranges of ADR-012; the row in CODE-BLOCKS.md of kariricode/exception |
| No echo of input (E-047) | fixed messages; values from the caller through `quote()`; what a backend or decoder reported is chained |
| Zero-argument getters, setters, magic methods (§18) | 0 |
| Static or writable public state (§18) | 0 |
| Untyped constants | 0 |
| Time and randomness (§19.2) | "now" from the driver's PSR-20 clock; durations and deadlines on `hrtime()`; randomness from `Random\Randomizer` |
| Error suppression, eval, debug output | 0 |
| Docblocks C1–C5 (§17) | 62 of 62 types; every example parses; types an ADR discusses cite it |
| ADRs with the canonical sections | 17 of 17 |
| Imports (§31) | this package, kariricode/async-primitives, kariricode/contract, kariricode/exception and PSR-20; kariricode/eventloop, kariricode/async and PSR-14 in `Integration/` only (ADR-003) |
| Bare `object` parameters | 0 |

## 3. Accepted deviations

| # | Item | Reason |
|---|---|---|
| 1 | `@psalm-suppress PropertyNotSetInConstructor` on virtual properties of the drivers, `FiberQueueWorker` and `WorkerPool` | they are computed by a get hook and store nothing |
| 2 | `UnserializeGuard`, `MemoryGuard` and two methods of `JobFibers` public and `@internal` | shared by the serializers and the workers; PHP has no package-private types |
| 3 | `require-dev` holds kariricode/async, kariricode/eventloop and psr/event-dispatcher | the integration suites need them in the runtime's dependency tree (ADR-017) |

## 4. Open items

1. The release tag is created by the GitHub release form and is not signed
   (§32); signing needs the maintainer's key.
2. Only `QueueWorker` reports worker lifecycle callbacks; `FiberQueueWorker`
   and `EventLoopWorker` report through metrics only (SPEC-001 §12.2).
3. Brokers other than Redis (AMQP, SQS, Redis Streams) and cross-process
   deduplication are not provided (SPEC-001 §15).
