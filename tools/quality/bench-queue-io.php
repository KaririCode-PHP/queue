<?php

declare(strict_types=1);

use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\Worker\{FiberQueueWorker, QueueWorker, JobFibers};
use KaririCode\Queue\ValueObject\QueueConfiguration;

require_once __DIR__ . '/bench-queue-common.php';

// A separate process delays each one-byte response by 3 ms from receipt.
// One socket pair per request avoids head-of-line blocking in the fixture.
function echoService(array $sockets, $pipe): array
{
    $pending = $sockets;
    $due = [];
    fwrite($pipe, "ready\n");
    while ($pending || $due) {
        $now = hrtime(true);
        foreach ($due as $i => $at) {
            if ($at <= $now) {
                check(fwrite($sockets[$i], chr($i)) === 1, 'response');
                unset($due[$i]);
            }
        }
        $us = $due ? max(0, (int) ceil((min($due) - hrtime(true)) / 1000)) : 500000;
        if (!$pending) {
            if ($due && $us) {
                usleep($us);
            }
            continue;
        }
        $read = $pending;
        $w = $x = null;
        check(stream_select($read, $w, $x, 0, $us) !== false, 'select');
        foreach ($read as $i => $socket) {
            check(fread($socket, 1) === 'q', 'request');
            $due[$i] = hrtime(true) + 3000000;
            unset($pending[$i]);
        }
    }
    return ['sent' => count($sockets)];
}

function ioTrial(bool $pool, bool $blocking): array
{
    $n = 96;
    $cfg = new QueueConfiguration(workerConcurrency: 16);
    $q = new JobQueue(new MemoryDriver(), $cfg);
    $fibers = new JobFibers();
    $worker = $pool ? new FiberQueueWorker($q, $cfg, jobFibers: $fibers) : new QueueWorker($q, $cfg);
    for ($i = 0; $i < $n; ++$i) {
        [$client[$i], $server[$i]] = channel();
        check(stream_set_blocking($client[$i], $blocking), 'socket mode');
        $q->dispatch(new Probe($i));
    }
    $service = spawnTest(fn($pipe) => echoService($server, $pipe));
    check(fgets($service[1]) === "ready\n", 'service barrier');
    $counts = [];
    $active = $high = $yields = 0;
    handler($q, function (int $i) use ($client, $blocking, $pool, $fibers, &$counts, &$active, &$high, &$yields) {
        $high = max($high, ++$active);
        $socket = $client[$i];
        check(fwrite($socket, 'q') === 1, 'send');
        while (($result = fread($socket, 1)) === '') {
            check(!$blocking && !feof($socket), 'unexpected EOF');
            if ($pool) {
                ++$yields;
                $fibers->cooperate();
            } else {
                $read = [$socket];
                $w = $x = null;
                check(stream_select($read, $w, $x, 2) === 1, 'read timeout');
            }
        }
        check($result === chr($i), 'wrong response');
        --$active;
        $counts[$i] = ($counts[$i] ?? 0) + 1;
    });
    $cpu = cpuMs();
    $start = hrtime(true);
    $worker->run($n);
    $time = ms($start);
    $cpu = cpuMs() - $cpu;
    $peak = peaks();
    check(joinTest($service)['sent'] === $n && $worker->failedCount === 0 && $worker->processedCount === $n, 'I/O');
    return ledger($counts, $n) + $peak + ['timeMs' => $time, 'jobsSec' => $n * 1000 / $time,
        'cpuMs' => $cpu, 'concurrent' => $high, 'yields' => $yields];
}
