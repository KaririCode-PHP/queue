<?php

declare(strict_types=1);

/*
 * Complexity budgets of Spec V4.3.3 §13, measured per method from tokens:
 *   cyclomatic complexity <= 10 (McCabe), nesting depth <= 3, parameters <= 4.
 * A flat switch/match counts as one decision: §13 accepts flat multi-way
 * branches ("high cyclomatic but low cognitive — acceptable").
 * Constructors of readonly classes are exempt from the parameter budget: a
 * readonly DPO/VO is the Parameter Object the budget prescribes (§5.1, E-025).
 * Cognitive complexity (<= 15) needs a dedicated analyser and is not computed here.
 * Usage: php tools/complexity.php <dir> [--report]   (exit 1 when a budget is exceeded)
 */

const BUDGET_CYCLOMATIC = 10;
const BUDGET_NESTING = 3;
const BUDGET_PARAMETERS = 4;

$dir = $argv[1] ?? 'src';
$reportOnly = in_array('--report', $argv, true);
$violations = [];
$methods = 0;

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $source = (string) file_get_contents($file->getPathname());
    $tokens = PhpToken::tokenize($source);
    $readonlyClass = preg_match('/^(final\s+|abstract\s+)*readonly\s+(final\s+)?class\b/m', $source) === 1;
    $count = count($tokens);

    for ($i = 0; $i < $count; ++$i) {
        if (!$tokens[$i]->is(T_FUNCTION)) {
            continue;
        }

        // Named methods and functions only: skip closures (function followed by "(")
        $j = $i + 1;
        while ($j < $count && $tokens[$j]->isIgnorable()) {
            ++$j;
        }
        if ($j >= $count || !$tokens[$j]->is(T_STRING)) {
            continue;
        }
        $name = $tokens[$j]->text;

        // Parameters: count top-level variables between the signature parentheses
        while ($j < $count && $tokens[$j]->text !== '(') {
            ++$j;
        }
        $depth = 0;
        $parameters = 0;
        for (; $j < $count; ++$j) {
            $text = $tokens[$j]->text;
            if ($text === '(') {
                ++$depth;
            } elseif ($text === ')') {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $tokens[$j]->is(T_VARIABLE)) {
                ++$parameters;
            }
        }

        // Body: abstract/interface methods end with ";"
        while ($j < $count && $tokens[$j]->text !== '{' && $tokens[$j]->text !== ';') {
            ++$j;
        }
        if ($j >= $count || $tokens[$j]->text === ';') {
            if ($parameters > BUDGET_PARAMETERS && !($readonlyClass && $name === '__construct')) {
                $violations[] = sprintf('%s::%s() parameters=%d', $file->getPathname(), $name, $parameters);
            }
            continue;
        }

        ++$methods;
        $braces = 0;
        $cyclomatic = 1;
        $nesting = 0;
        $maxNesting = 0;
        $controlStack = [];
        $pendingControl = false;

        for (; $j < $count; ++$j) {
            $token = $tokens[$j];

            if ($token->is([T_IF, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_MATCH, T_CATCH, T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_COALESCE])) {
                ++$cyclomatic;
            } elseif ($token->text === '?') {
                ++$cyclomatic;
            }

            if ($token->is([T_IF, T_ELSE, T_ELSEIF, T_FOR, T_FOREACH, T_WHILE, T_DO, T_SWITCH, T_TRY, T_CATCH, T_FINALLY])) {
                $pendingControl = true;
            } elseif ($token->is(T_MATCH)) {
                $pendingControl = 'match';
            }

            if ($token->text === '{' || $token->is(T_CURLY_OPEN) || $token->is(T_DOLLAR_OPEN_CURLY_BRACES)) {
                ++$braces;
                if ($pendingControl !== false && $braces > 1) {
                    $controlStack[] = $pendingControl === 'match' ? 'match' : 'control';
                    // Only control structures count; method and closure bodies do not
                    $nesting = count(array_filter($controlStack, static fn(string $kind): bool => $kind !== 'block'));
                    $maxNesting = max($maxNesting, $nesting);
                } else {
                    $controlStack[] = 'block';
                }
                $pendingControl = false;
            } elseif ($token->text === '}') {
                --$braces;
                array_pop($controlStack);
                if ($braces === 0) {
                    break;
                }
            } elseif ($token->text === ';') {
                $pendingControl = false;
            }
        }

        $controlDepth = $maxNesting;
        $problems = [];
        if ($cyclomatic > BUDGET_CYCLOMATIC) {
            $problems[] = "cyclomatic={$cyclomatic}";
        }
        if ($controlDepth > BUDGET_NESTING) {
            $problems[] = "nesting={$controlDepth}";
        }
        if ($parameters > BUDGET_PARAMETERS && !($readonlyClass && $name === '__construct')) {
            $problems[] = "parameters={$parameters}";
        }
        if ($problems !== []) {
            $violations[] = sprintf('%s::%s() %s', $file->getPathname(), $name, implode(' ', $problems));
        }
    }
}

foreach ($violations as $violation) {
    echo $violation, "\n";
}

fwrite(STDERR, sprintf("complexity: %d methods, %d over budget (cyclomatic<=%d, nesting<=%d, parameters<=%d)\n", $methods, count($violations), BUDGET_CYCLOMATIC, BUDGET_NESTING, BUDGET_PARAMETERS));
exit($violations === [] || $reportOnly ? 0 : 1);
