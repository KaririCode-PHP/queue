#!/usr/bin/env php
<?php

declare(strict_types=1);

// Independent replay of the full experiment log, no Redis or Composer required.
function verify(bool $ok, string $why): void
{
    if (!$ok) {
        throw new RuntimeException($why);
    }
}

$rows = $stats = $warm = [];
$input = fopen($argv[1] ?? 'php://stdin', 'r');
while (($line = fgets($input)) !== false) {
    $v = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if (isset($v['environment'])) {
        $env = $v['environment'];
    }
    if (isset($v['redis'])) {
        verify($v['ping'] === true || str_contains((string) $v['ping'], 'PONG'), 'ping');
        $broker = $v['redis'];
    }
    if (isset($v['rawSuspend'])) {
        $raw = $v['rawSuspend'];
    }
    if (isset($v['summary'])) {
        $stats[$v['summary']][$v['arm']] = $v;
    }
    if (!isset($v['test'])) {
        continue;
    }
    $t = $v['test'];
    $b = $v['block'];
    $a = $v['arm'];
    $r = $v['data'];
    verify(!isset($rows[$t][$b][$a]) && $v['warmup'] === ($b === 0), 'block');
    $rows[$t][$b][$a] = $r;
}

verify(isset($env, $broker, $raw) && $raw['failed'] === 1 && $raw['dlq'] === 1, 'preflight / raw suspension');
$expected = ['kill' => 64, 'context' => 200, 'nonblocking' => 96, 'blocking' => 96, 'term' => 10000];
verify(count($rows) === 5, 'need full run');
$csv = [['test','arm','n','median_ms','p95_ms','max_php_MiB','max_RSS_MiB','median_jobs_per_s','p95_jobs_per_s',
    'lost_total','extra_effects_total','redeliveries_total','wrong_tenant_total','completed_before_exit_total']];
foreach ($expected as $t => $jobs) {
    verify(count($rows[$t]) === 13, $t);
    foreach (range(0, 12) as $b) {
        verify(array_keys($rows[$t][$b]) === ($b % 2 ? ['A','B'] : ['B','A']), 'pair order');
        foreach ($rows[$t][$b] as $a => $r) {
            verify($r['unique'] + $r['lost'] === $jobs && $r['lost'] === count($r['missingIds'])
                && $r['duplicates'] === array_sum($r['extraById']) && $r['timeMs'] > 0, 'accounting');
            if ($t === 'kill') {
                verify($r['signal'] === 9 && $r['batchCompleted'] === 64
                    && isset($r['redeliveredIds'][$r['killedWorker']['victim']]), 'barrier');
            } elseif ($t === 'context') {
                verify($r['concurrent'] === 200 && $r['checks'] === 800 && $r['clears'] === 200
                    && ($a === 'A' ? $r['otherTenant'] > 0 : $r['mismatchJobs'] === 0), 'context');
            } elseif ($t === 'term') {
                verify($r['first']['high'] === 32 && $r['doneAtExit'] + $r['replacement']['done'] === 10000
                    && $r['doneAtExit'] + $r['untouched'] + $r['reservedAtExit'] === 10000
                    && $r['redeliveries'] === count($r['redeliveredIds']), 'shutdown accounting');
            } else {
                verify(abs($r['timeMs'] * $r['jobsSec'] - 96000) < 0.001, 'throughput');
            }
        }
    }
    foreach (['A','B'] as $a) {
        $series = array_column(array_slice($rows[$t], 1), $a);
        $s = $stats[$t][$a];
        foreach ($s['stats'] as $k => $metrics) {
            $values = array_column($series, $k);
            sort($values, SORT_NUMERIC);
            verify(count($values) === 12 && $metrics['p95'] == $values[11]
                && $metrics['median'] == ($values[5] + $values[6]) / 2, "invalid summary $t/$a/$k");
        }
        $m = $s['stats'];
        $totals = [];
        foreach (['lost','duplicates','redeliveries','otherTenant','doneAtExit'] as $k) {
            $totals[] = isset($m[$k]) ? array_sum(array_column($series, $k)) : '';
        }
        verify($totals[0] === $s['lostTotal'] && $totals[1] === $s['duplicateTotal'], 'totals');
        $csv[] = [$t, $a, count($series), $m['timeMs']['median'], $m['timeMs']['p95'], $m['phpMiB']['max'],
            $m['rssMiB']['max'] ?? '', $m['jobsSec']['median'] ?? '', $m['jobsSec']['p95'] ?? '', ...$totals];
    }
}
foreach ($csv as $line) {
    fputcsv(STDOUT, $line, escape: '');
}
fwrite(STDERR, "Verified 120 measurements and 10 warm-ups. This verifies accounting, not release readiness.\n");
