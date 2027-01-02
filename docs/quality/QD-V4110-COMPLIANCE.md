# QD-V4110-COMPLIANCE: kariricode/queue

Quality record of version 6.4.2 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2027-01-02 on revision [`e2f410236`](https://github.com/KaririCode-PHP/queue/commit/e2f4102369c7834fd1e65bf85e6e63ea0c41cdf3),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commit after it changes documents only: it adds the version, its date and these results.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 173 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 420 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 91 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | queue-dispatch: 8,329,480 opcache (-0.05%), 7,843,733 jit (+0.06%) instructions per steady pass; the change is against 6.4.1, counted on the same machine | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 1,547 tests, 16,573 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 98.08% (1,841 of 1,877), domain 97.81% (1,432 of 1,464); branches: 93.57% (1,252 of 1,338), domain 93.06% (993 of 1,067) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 94%, 2,214 mutants, 126 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 1,002 tests, 3,423 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 104 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 84 run, 15 illustrative | pass |

## Reproduction

[CI run 53290009561](https://github.com/KaririCode-PHP/queue/actions/runs/53290009561) ran every check above except coverage and the instruction counts,
which CI does not repeat. Another job ran the same 1,547 tests with PHP 8.5.14 and the lowest dependencies, and all pass.

Coverage ran on the same revision with PHP 8.4.29: PCOV for the lines and Xdebug 3.4.5 for the branches. Redis 7 and PostgreSQL 17 ran beside it, as in CI. The domain is `src/Core`.
The build of Xdebug leaves out the paths, which this count does not use, and has one correction, a bounds check for generators
that resume. The count is of `src/` as it is: PHP 8.4 compiles an unqualified call such as `substr()` to two branches, and the
second, a function of that name in the namespace, does not exist.
The instruction counts of 6.4.1 and of this revision ran on one machine, in containers without network, with PHP 8.4.29 and the
Valgrind of Debian.

## Not automated

Two gates wait for a reviewer, and are **open** for 6.4.2:

- **G2, the content:** C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6).
- **G3:** a manual review for P0 issues.

The corrections since 6.4.0 were written or integrated by an AI agent (Claude), which does not review its own work. G4 is met:
`composer.json` declares both levels, and the conformance tests check it. The review of 6.4.0 is in
[its record](https://github.com/KaririCode-PHP/queue/blob/v6.4.0/docs/quality/QD-V4110-COMPLIANCE.md); it does not cover what changed since.
