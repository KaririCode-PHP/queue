#!/usr/bin/env php
<?php

declare(strict_types=1);

foreach (['kill', 'context', 'io', 'term'] as $module) {
    require_once __DIR__ . "/bench-queue-$module.php";
}

function emitRow(array $row): void
{
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
    flush();
}

function describe(array $series): array
{
    sort($series, SORT_NUMERIC);
    $n = count($series);
    return ['min' => min($series), 'median' => ($series[intdiv($n - 1, 2)] + $series[intdiv($n, 2)]) / 2,
        'p95' => $series[(int) ceil(.95 * $n) - 1], 'max' => max($series)];
}

$tests = [
    'kill' => fn(bool $b) => crashTrial($b),
    'context' => fn(bool $b) => contextTrial($b),
    'nonblocking' => fn(bool $b) => ioTrial($b, false),
    'blocking' => fn(bool $b) => ioTrial($b, true),
    'term' => fn(bool $b) => burstTrial($b),
];
$selection = array_slice($argv, 1) ?: array_keys($tests);
$meta = ['php' => PHP_VERSION, 'opcache.enable_cli' => ini_get('opcache.enable_cli'),
    'memory_limit' => ini_get('memory_limit'), 'zend.assertions' => ini_get('zend.assertions'),
    'extensions' => get_loaded_extensions(), 'os' => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'phpredis' => phpversion('redis'), 'composerLock' => hash_file('sha256', dirname(__DIR__, 2) . '/composer.lock')];
emitRow(['environment' => $meta]);
check(PHP_VERSION_ID >= 80400 && extension_loaded('pcntl') && extension_loaded('posix')
    && ini_get('zend.assertions') === '1' && !ini_get('opcache.enable_cli') && ini_get('memory_limit') === '64M',
    'use php -d zend.assertions=1 -d opcache.enable_cli=0 -d memory_limit=64M');
check(!array_diff($selection, array_keys($tests)), 'choose kill context nonblocking blocking term');
if (array_intersect(['kill', 'term'], $selection)) {
    $db = broker();
    emitRow(['redis' => $db->info('server')['redis_version'], 'ping' => $db->ping()]);
    $db->close();
}
if (in_array('context', $selection, true)) {
    emitRow(['rawSuspend' => runChild(fn() => rawSuspendProbe())]);
}
foreach ($selection as $name) {
    $arms = ['A' => [], 'B' => []];
    $ratios = [];
    for ($block = 0; $block <= 12; ++$block) {
        foreach (($block % 2 ? ['A', 'B'] : ['B', 'A']) as $arm) {
            $row = runChild(fn() => $tests[$name]($arm === 'B'));
            emitRow(['test' => $name, 'block' => $block, 'warmup' => !$block, 'arm' => $arm, 'data' => $row]);
            if ($block) {
                $arms[$arm][] = $row;
            }
        }
        if ($block) {
            $ratios[] = $arms['A'][$block - 1]['timeMs'] / $arms['B'][$block - 1]['timeMs'];
        }
    }
    foreach ($arms as $arm => $rows) {
        $stats = [];
        foreach ($rows[0] as $key => $value) {
            if (is_float($value) || is_int($value)) {
                $stats[$key] = describe(array_column($rows, $key));
            }
        }
        emitRow(['summary' => $name, 'arm' => $arm, 'n' => count($rows), 'stats' => $stats,
            'lostTotal' => array_sum(array_column($rows, 'lost')),
            'duplicateTotal' => array_sum(array_column($rows, 'duplicates'))]);
    }
    emitRow(['paired' => $name, 'timeAoverB' => describe($ratios)]);
}
