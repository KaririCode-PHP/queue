<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (ADR-017). Versions are exact, so
// every run uses the toolchain the gates were last verified with (§32). The
// packages of the optional integrations (kariricode/async,
// kariricode/eventloop, psr/event-dispatcher) are not tools: they share
// dependencies with the runtime, so they stay in require-dev and resolve in
// the same tree.
return [
    'quality_profile' => 'kariricode',
    'root_configs' => true,
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.5',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
        'giorgiosironi/eris' => '1.2.1',
    ],
    // Spec §13.4 (E-078): the instructions of the dispatch lane, in both
    // modes, within 1% of tools/quality/devkit-instructions.json (ADR-020).
    'performance' => [
        'benchmarks' => [
            'queue-dispatch' => ['script' => 'tools/quality/lane-dispatch.php'],
        ],
        'modes' => ['opcache', 'jit'],
        'tolerance' => 0.01,
        'instruction_baseline' => 'tools/quality/devkit-instructions.json',
    ],
];
