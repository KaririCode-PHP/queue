# QD-V480-COMPLIANCE: kariricode/queue

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `cf189c8c08dd859d1181c6f01bff50c6f3de6dfd`
(2026-12-18), [run 50288970198](https://github.com/KaririCode-PHP/queue/actions/runs/50288970198), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 6.0.0, released from this revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 148 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 325 methods within the §13 budgets of the Specification 4.8.0; 0 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 78 file(s) in 121 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | queue-dispatch 8,292,233 (opcache) and 7,820,752 (jit) instructions per steady pass, PHP 8.4.28, with `opcache.file_update_protection=0`; a pass dispatches 100 jobs to the in-memory driver and encodes each as JSON signed with HMAC-SHA256 (local run; ADR-020) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 1204 tests, 14786 assertions | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 94%, mutation code coverage 100%, 92 escaped | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 10 examples: 0 passed, 0 failed, 10 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty.

## Reproduction

CI repeats every row above on each push to `main` and on each pull request
([run 50288970198](https://github.com/KaririCode-PHP/queue/actions/runs/50288970198)), with Redis 7 as a service for the integration suite,
except the instruction counts, which need Valgrind and the PHP build of the
baseline: `composer perf-cachegrind` repeats them locally (ADR-020).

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
