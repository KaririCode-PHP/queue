# Contributing

## Gates

```bash
composer install     # from composer.lock: the runtime, plus kariricode/async, kariricode/console, kariricode/eventloop and psr/event-dispatcher for the integration tests
kcode init           # install the toolchain pinned in devkit.php into .kcode/
composer check       # cs-check, phpstan (max), psalm (1), complexity, the suites, mutation
composer security    # audit of the runtime and the toolchain, secret scan, the fail-closed tests
composer sbom        # CycloneDX 1.5 SBOM
```

[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs this repository's configs (ADR-017). Install once the release that `.github/workflows/ci.yml` pins by version and SHA-256. Mutation testing needs pcov or Xdebug.

The fail-closed suite puts a fault or a hostile payload into each control of `SECURITY.md` and expects a refusal: `kcode test --group=fail-closed`. A new test of that kind goes in the group `fail-closed`.

The Redis suites need ext-redis and a server at `REDIS_HOST` / `REDIS_PORT` (default `127.0.0.1:6379`); without them they are skipped, and CI runs them. Each test uses keys under a random prefix and deletes them afterwards. The signal tests need ext-pcntl and ext-posix.

## Code rules (KaririCode Spec V4.11.0)

- **Files.** `declare(strict_types=1)`, one type per file, PSR-4, PER Coding Style.
- **Type docblocks.** Each states the domain role, its preconditions, thread-safety and side effects, a usage example, references and an `@see` link (§17). The conformance suite checks the markers, that every example parses, and that a type an ADR discusses cites it.
- **Prohibited.** Zero-argument `get*()` methods, `set*()` methods, `toArray()`/`fromArray()`, magic methods, static state, bare `object` parameters, error suppression with `@`, `error_log()` and debug output, and imports from outside this package, kariricode/async-primitives, kariricode/contract, kariricode/exception and PSR-20 — kariricode/async, kariricode/console, kariricode/eventloop and PSR-14 only in `Integration/` (ADR-003).
- **Time.** "Now" comes from the driver's PSR-20 clock (ADR-013); durations and deadlines use `hrtime()`; randomness comes from `Random\Randomizer`.
- **Backend faults.** A driver reports a backend failure as a `DriverFailureException` (one of its final classes) with the backend's error chained or kept as typed data; nothing that fails is taken for success (ADR-009). `JobQueue` and the workers never let a backend fault or a listener stop a worker (ADR-006).
- **Complexity.** Cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 (§13; the constructor of a readonly Parameter Object is exempt, ADR-011). `tools/complexity-baseline.json` lists accepted breaches with their reasons; it is empty and may only stay so.
- **Exceptions.** One final class per `QuCode` case, on the kariricode/exception base of the family that says who must act; a private constructor fixes the code, and each named constructor states one rule and takes no text from its caller (ADR-012, ADR-019). Messages are fixed text; identifiers the application or this package defines go through `quote()`, while job and batch identifiers, rejected values and what a backend reported are typed data only. `ExceptionShapeTest` and `NamedConstructorsTest` check them. A new code takes the next free number in its module's range; a released code is never renumbered or reused.
- **Tests.** Every bug fix ships with a test that fails without it. Every test declares what it covers. Properties run on Eris (`ERIS_SEED` reproduces a run). Timing assertions leave a wide margin, so they hold on a loaded CI runner.

## Decisions and releases

- **ADRs** go in `docs/adr/` with Status, Date, and the sections Context, Decision, Consequences, Alternatives Considered and References, in that order.
- **Commits** follow Conventional Commits.
- **Releases** follow Semantic Versioning. Each release is a signed tag (`git tag -s`) on the revision whose gates passed (§32.2).
