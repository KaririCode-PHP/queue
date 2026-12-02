# ADR-017 — Quality Gates through KaririCode Devkit, with the Root Configs

**Status:** Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1)
**Date:** 2026-11-27

## Context

The reviewed 4.0.0 tarball ran PHPUnit, PHPStan, Psalm, PHP-CS-Fixer and
Infection from `require-dev` with caret constraints, kept a Psalm baseline
of 43 accepted issues, and ran mutation testing outside `composer check`.
KaririCode Spec V4.3.3 §29.1 asks for style, PHPStan at level max, Psalm at
level 1 without a baseline, the complexity budgets, the suites, a mutation
score of at least 80 and a security check; §32 asks for a committed lock, an
SBOM and CI actions pinned by commit SHA. The ecosystem installs its
toolchain with KaririCode Devkit: kcode 1.2.1 runs a component's committed
configs when `devkit.php` sets `'root_configs' => true`.

Unlike kariricode/async, whose optional integrations need only two PSR
interface packages with no dependencies, the queue's suites exercise
kariricode/async, kariricode/eventloop and psr/event-dispatcher. The first
two depend on kariricode/contract, kariricode/exception and
kariricode/async-primitives, which the runtime requires as well.

## Decision

- `devkit.php` pins PHPUnit 11.5.56, PHPStan 2.3.7 with
  tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer
  3.95.27, Infection 0.35.5 and Eris 1.2.1; kcode installs them into
  `.kcode/`.
- `require-dev` holds only the packages of the optional integrations
  (kariricode/async ^4.2, kariricode/eventloop ^4.2, psr/event-dispatcher
  ^1.0). They share dependencies with the runtime, so they resolve in the
  runtime's tree; installed into `.kcode/` they would load a second copy of
  those classes.
- The configs live at the root and point into `.kcode/vendor/`:
  `phpstan.neon` (level max over src and tests), `psalm.xml` (level 1,
  no baseline, a `\Fiber` stub because Psalm has no generics for it),
  `phpunit.xml.dist` (unit, integration and conformance suites),
  `infection.json5` (MSI and covered MSI at least 80) and
  `.php-cs-fixer.dist.php` (PER-CS). `kcode complexity` checks the §13
  budgets (ADR-011), `kcode secret:scan` the tracked files and
  `kcode sbom` writes a CycloneDX 1.5 SBOM. The baseline's issues were
  fixed, not carried over.
- `composer check` runs style, PHPStan, Psalm, complexity, the suites and
  mutation testing in CI order; `composer security` audits the runtime lock
  and the toolchain lock and scans for secrets; `composer sbom` writes the
  SBOM.
- `composer.lock` is committed, resolved from Packagist.
- CI installs kcode by version and SHA-256, runs the gates on PHP 8.4 and
  the suites on PHP 8.5 with the lowest dependencies the constraints allow,
  both with ext-redis and a Redis service, so the Redis suites run instead of
  skipping. Actions are pinned by commit SHA.
- Every test declares what it covers; conformance tests cover nothing.

Amended 2026-12-02: the complexity check, the secret scan and the SBOM
run from KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
`kcode sbom`), which ships them since 1.3.0. The copies in `tools/` are
gone, `tools/complexity-baseline.json` lists the accepted breaches, CI
pins kcode 1.3.1 by version and SHA-256, and the tool versions pinned in
`devkit.php` do not change.

## Consequences

- The same gates and commands as kariricode/eventloop, async-primitives,
  async and exception.
- `composer install` alone does not bring the tools; contributors install
  kcode once (README, CONTRIBUTING).
- Without ext-redis or a reachable server, the Redis suites skip locally;
  CI runs them.
- The two lines that run only without ext-pcntl, in the graceful shutdown,
  stay out of the coverage report (ADR-001).

## Alternatives Considered

- **Tools in `require-dev`** (the tarball). Rejected: their dependency trees
  would enter the component's lock and audit surface, and versions would
  drift between components.
- **The integration packages in `devkit.php`.** Rejected: a second copy of
  the classes they share with the runtime.
- **kcode's generated configs.** Rejected: the committed configs are what
  the Spec and the conformance tests read.

## References

- KaririCode Spec V4.3.3 §13, §29.1, §32.
- kariricode/async ADR-009 (the same move, without `require-dev`).
- https://cyclonedx.org/specification/overview/
