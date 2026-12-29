# QD-V4110-COMPLIANCE: kariricode/queue

Quality record of version 6.4.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-29 on revision [`78cb5d502`](https://github.com/KaririCode-PHP/queue/commit/78cb5d502cb7babf44f4b9d1636bc764cb38ae3a),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 173 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 418 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 91 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | queue-dispatch: 8,274,260 opcache (-1.52%), 7,796,154 jit (-1.32%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 1,534 tests, 18,592 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 98.06% (1,824 of 1,860), domain 97.82% (1,433 of 1,465); branches: 94.97% (1,170 of 1,232), domain 94.52% (966 of 1,022); counted on a copy of `src/` in which the 31 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 94%, 2,178 mutants, 121 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 1002 tests, 3,423 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 97 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 84 run, 15 illustrative | pass |

## Reproduction

[CI run 52435932984](https://github.com/KaririCode-PHP/queue/actions/runs/52435932984) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`. Xdebug 3.4.5 had one correction there, a bounds check that it lacks when a generator resumes and without which it can end the process.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-29, on revision
`78cb5d502cb7babf44f4b9d1636bc764cb38ae3a`. The reviewer is an AI agent (Claude) that wrote
one correction of the code with its test, the count of ended runs in `EventLoopWorker` (commit d5eadf9),
and the wording of the corrections of documents that it asked for. The coordinating agent read both line by
line. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | This review read the README, SPEC-001 and SECURITY.md whole, and every change of the changelog and the decision records, against the code. It had these texts corrected: the README, the changelog and three decision records name what 6.4.0 refuses, and the new effect of stop(), as exceptions to the compatibility promise; the README says when a stop() ends the next run, and what becomes of a job that cannot be restored for a reason that would pass; the changelog names every optional package that needs a newer version with 6.4.0, and the command that updates them together; and two outdated statements on the clock of the Redis driver and on updates are gone. |
| G3: a manual review for P0 issues | Accepted, no P0 | The findings of the earlier review are gone, and the test of each correction fails without it. On stand-ins that ran the scripts and statements of the Redis and the PostgreSQL driver, 49,000 jobs with expired leases, crashes, lost requests and lost replies were neither lost nor started again in a process that was still running them or had finished them, and each of 27,000 damaged records was read as its own job or refused at its first delivery. 6.3.0 and 6.4.0 write the same bytes, read each other's jobs and can share a queue. 900 random programs in memory gave the results of 6.3.0, except where the changelog says otherwise. Part of this was repeated with the packages that 6.4.0 requires, and the exceptions of all 43 named constructors are the same under Exception 2.2 and 3.0. This review found one regression on the way, a count of the event-loop worker, and had it corrected with a test. |
| G4: the declared levels have evidence | Accepted | This review checked every row of the ASVS 5.0 map in SECURITY.md, declared at level 1, against the code. Three rows were corrected: one now names the tests of the refused envelopes and records, one no longer claims a memory limit for the event-loop worker, and one says that PostgreSQL also delivers at least once. The 95 tests of the refusals and the conformance tests, which cover ARFA 1.3 level 1 and the declarations in composer.json, pass; those that need a server ran in CI. |

The decision covers the commits after that revision as well: they add 12 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review ran on Linux with PHP 8.4.21 against stand-ins for Redis and PostgreSQL; the tests of the drivers run against real servers in CI. It did not repeat mutation testing, the static analysis of the whole library or the instruction count. Delivery stays at least once, and a job that cannot be restored for a reason that would pass goes to the poison list at once, where no method of the library reads it. Five follow-up points are kept in a public issue. One correction of the code was written by the reviewer: the event-loop worker reports the end of a run once when the last job that `maxJobs` allows also stops it (commit d5eadf9), and the test `EventLoopWorkerTest::aRunThatItsLastJobStopsIsReportedOnce` fails without it.
