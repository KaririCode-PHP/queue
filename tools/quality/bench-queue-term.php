<?php

declare(strict_types=1);

use KaririCode\Queue\Core\Worker\{FiberQueueWorker, GracefulShutdown, JobFibers, QueueWorker};
use KaririCode\Queue\ValueObject\QueueConfiguration;

require_once __DIR__ . '/bench-queue-common.php';

function burstTrial(bool $zeroDrain): array
{
    return isolatedKeys(function (string $p) use ($zeroDrain) {
        $producer = runChild(function () use ($p) {
            $db = broker();
            $q = redisQueue($db, $p);
            $start = hrtime(true);
            for ($i = 0; $i < 10000; $i += 250) {
                $q->dispatchBatch(array_map(fn($j) => new Probe($j), range($i, $i + 249)));
            }
            check($q->status()->pending === 10000, 'incomplete burst');
            return ['injectionMs' => ms($start)] + peaks();
        });
        $child = spawnTest(function ($pipe) use ($zeroDrain, $p) {
            $cfg = new QueueConfiguration(workerMemoryLimitMb: 32, workerConcurrency: 32,
                workerDrainTimeoutSeconds: $zeroDrain ? 0.0 : 2.0);
            $db = broker();
            $q = redisQueue($db, $p, $cfg);
            $fibers = new JobFibers();
            $worker = new FiberQueueWorker($q, $cfg, jobFibers: $fibers);
            $signals = new GracefulShutdown();
            $signals->onShutdown($worker->stop(...));
            $signals->register();
            $taken = $high = 0;
            $activeIds = [];
            handler($q, function (int $i) use (&$taken, &$high, &$activeIds, $pipe, $fibers, $db, $p, $worker) {
                $high = max($high, $worker->activeFiberCount);
                $idx = ++$taken;
                $db->hIncrBy($p . 'started', (string) $i, 1);
                if ($idx > 128) {
                    // Keep 32 jobs live until the real signal arrives, then require more than one tick.
                    $buffer = str_repeat('x', 131072);
                    $activeIds[] = $i;
                    if ($idx === 160) {
                        fwrite($pipe, "ready\n");
                    }
                    while ($worker->isRunning()) {
                        $fibers->cooperate();
                    }
                    for ($j = 0; $j < 4; ++$j) {
                        $fibers->cooperate();
                    }
                    check(strlen($buffer) === 131072, 'held buffer');
                }
                $db->hIncrBy($p . 'effect', (string) $i, 1);
            });
            $worker->run();
            $stopped = hrtime(true);
            check($signals->wasSignaled() && $high === 32 && $taken === 160, 'SIGTERM barrier');
            return ['stopped' => $stopped, 'activeIds' => $activeIds, 'high' => $high,
                'done' => $worker->processedCount, 'failed' => $worker->failedCount] + peaks();
        });
        [$pid, $pipe] = $child;
        check(fgets($pipe) === "ready\n", 'barrier');
        $start = hrtime(true);
        check(posix_kill($pid, SIGTERM), 'SIGTERM');
        $initial = joinTest($child);
        $exitMs = ms($start);
        $db = broker();
        $cfg = new QueueConfiguration(workerMinSleepMs: 1, workerMaxSleepMs: 2, workerMemoryLimitMb: 32);
        $q = redisQueue($db, $p, $cfg);
        $s = $q->status();
        $done = $db->hLen($p . 'effect');
        check($done === $initial['done'] && $done + $s->pending + $s->processing === 10000
            && $s->failed === 0 && $s->pending === 9840, 'snapshot mismatch');
        $db->close();
        $replacement = runChild(function () use ($cfg, $p, $done) {
            $db = broker();
            $q = redisQueue($db, $p, $cfg);
            handler($q, function (int $i) use ($p, $db) {
                $db->hIncrBy($p . 'started', (string) $i, 1);
                $db->hIncrBy($p . 'effect', (string) $i, 1);
            });
            $worker = new QueueWorker($q, $cfg);
            $worker->run(10000 - $done);
            check($q->status()->total === 0 && $worker->failedCount === 0, 'replacement');
            return ['done' => $worker->processedCount] + peaks();
        });
        $allMs = ms($start);
        $db = broker();
        $counts = ledger($db->hGetAll($p . 'effect'), 10000);
        $deliveries = ledger($db->hGetAll($p . 'started'), 10000);
        $ids = array_keys($deliveries['extraById']);
        check(count($ids) === $s->processing && !array_diff($ids, $initial['activeIds']), 'redelivery ids');
        return $counts + ['timeMs' => ($initial['stopped'] - $start) / 1e6, 'exitMs' => $exitMs,
            'allMs' => $allMs, 'doneAtExit' => $done, 'untouched' => $s->pending,
            'reservedAtExit' => $s->processing, 'immediateRequeues' => $s->pending - 9840,
            'redeliveries' => $deliveries['duplicates'], 'redeliveredIds' => $ids,
            'phpMiB' => $initial['phpMiB'], 'rssMiB' => $initial['rssMiB'],
            'first' => $initial, 'replacement' => $replacement, 'producer' => $producer];
    });
}
