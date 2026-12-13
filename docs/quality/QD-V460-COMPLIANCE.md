# QD-V460-COMPLIANCE: kariricode/queue

Quality record against KaririCode Specification 4.6.0 (§29.4), written from
measured runs: the CI run of pull request #7 at `1e3dcab` (2026-12-12),
[run 49044061675](https://github.com/KaririCode-PHP/queue/actions/runs/49044061675), on PHP 8.4.28 with KaririCode Devkit
1.8.0 (`kcode.phar`, SHA-256
`ceb1ad0875cf3ddeea85d073d5339d8b768903a0b3b40a8b9b3ce059338d025d`) and the
tools locked in `devkit.lock`. The component version is the next release
from this revision (4.1.0); the release adds only documentation to that
tree: the date in `CHANGELOG.md` and this record.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.6.0; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 128 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 291 methods within the §13 budgets of the Specification 4.6.0; 0 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 62 file(s) in 70 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 1015 tests, 13420 assertions | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 93%, mutation code coverage 100%, 89 escaped | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (8 passed, 0 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 10 examples: 0 passed, 0 failed, 10 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty.

## Reproduction

CI repeats every row above on each push to `main` and on each pull request
([run 49044061675](https://github.com/KaririCode-PHP/queue/actions/runs/49044061675)).
The figures are from attempt 2 of that run. Attempt 1 stopped before the
mutants: in Infection's initial test run,
`RedisDriverInspectionTest::testDeadLettersAreListedNewestFirstAndCanBeRetried`
popped the two retried dead letters in the other order. That test and the
Redis driver are outside this change; see the open items.

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
| Redis: two dead letters retried in the same millisecond can come back out of the order retried (attempt 1 of run 49044061675) | maintainers |
