<?php

declare(strict_types=1);

use KaririCode\Queue\Core\Middleware\DeduplicationMiddleware;
use KaririCode\Queue\Core\Worker\QueueWorker;
use KaririCode\Queue\ValueObject\QueueConfiguration;

require_once __DIR__ . '/bench-queue-common.php';

function crashTrial(bool $atomic): array
{
    return isolatedKeys(function (string $p) use ($atomic) {
        $cfg = new QueueConfiguration(workerMinSleepMs: 1, workerMaxSleepMs: 2);
        $r = broker();
        $queue = redisQueue($r, $p, $cfg);
        $batch = $queue->dispatchBatch(array_map(fn($i) => new Probe($i), range(0, 63)));
        $batchId = $batch->id;
        unset($queue, $batch);
        $r->close();

        // B makes the conditional write itself the effect. No external API is involved.
        $execute = function (int $i, Redis $db) use ($atomic, $p): void {
            $db->hIncrBy($p . 'attempt', (string) $i, 1);
            if ($atomic) {
                $db->hSetNx($p . 'effect', (string) $i, '1');
            } else {
                $db->hIncrBy($p . 'effect', (string) $i, 1);
            }
        };
        [$pid, $pipe] = spawnTest(function ($pipe) use ($p, $cfg, $execute) {
            $db = broker();
            $q = redisQueue($db, $p, $cfg);
            $q->addMiddleware(new DeduplicationMiddleware());
            $taken = 0;
            handler($q, function (int $i) use ($db, $execute, &$taken, $pipe) {
                $execute($i, $db);
                if (++$taken === 32) {
                    fwrite($pipe, json_encode(['victim' => $i] + peaks()) . "\n");
                    sleep(20); // barrier after the effect and before returning to ACK
                    throw new RuntimeException('SIGKILL missing');
                }
            });
            (new QueueWorker($q, $cfg))->run(64);
            throw new RuntimeException('did not kill worker');
        });
        $before = json_decode((string) fgets($pipe), true, flags: JSON_THROW_ON_ERROR);
        $start = hrtime(true);
        check(posix_kill($pid, SIGKILL), 'kill');
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status)
            && pcntl_wtermsig($status) === SIGKILL, 'not SIGKILL');
        fclose($pipe);
        $db = broker();
        $q = redisQueue($db, $p, $cfg);
        $snapshot = $q->status();
        check($snapshot->processing === 1 && $snapshot->pending === 32, 'unexpected crash window');
        $q->addMiddleware(new DeduplicationMiddleware());
        $recovered = null;
        handler($q, function (int $i) use ($execute, $db, &$recovered, $before, $start) {
            if ($i === $before['victim']) {
                $recovered = ms($start);
            }
            $execute($i, $db);
        });
        $worker = new QueueWorker($q, $cfg);
        $worker->run(33);
        $settledMs = ms($start);
        $progress = $q->batch($batchId);
        check($progress?->completed === 64 && $q->status()->total === 0 && $recovered !== null, 'batch incomplete');
        $effects = ledger($db->hGetAll($p . 'effect'), 64);
        $attempts = ledger($db->hGetAll($p . 'attempt'), 64);
        return $effects + ['timeMs' => $recovered, 'batchDoneMs' => $settledMs,
            'batchCompleted' => $progress->completed, 'redeliveries' => $attempts['duplicates'],
            'redeliveredIds' => $attempts['extraById'], 'signal' => pcntl_wtermsig($status),
            'killedWorker' => $before, 'replacement' => peaks(),
            'phpMiB' => max($before['phpMiB'], peaks()['phpMiB']),
            'rssMiB' => max($before['rssMiB'], peaks()['rssMiB'])];
    });
}
