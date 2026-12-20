#!/usr/bin/env php
<?php

declare(strict_types=1);

use KaririCode\AsyncPrimitives\Contract\{MetricsCollector, MetricsSnapshot};
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\{FiberQueueWorker, QueueWorker};
use KaririCode\Queue\ValueObject\{QueueConfiguration, DispatchOptions, QueueTelemetry};

require_once __DIR__ . '/bench-queue-common.php';

// Functional fault injections only. Never use a shared broker for this lab.
check(PHP_VERSION_ID >= 80400 && extension_loaded('redis') && extension_loaded('pcntl'), 'environment');
echo json_encode(['php' => PHP_VERSION, 'redis' => broker()->info('server')['redis_version'],
    'memory_limit' => ini_get('memory_limit'), 'opcache.enable_cli' => ini_get('opcache.enable_cli'),
    'extensions' => get_loaded_extensions()], JSON_THROW_ON_ERROR), "\n";

function probe(string $label, Closure $fn): void
{
    echo json_encode([$label => runChild(fn() => isolatedKeys($fn))], JSON_THROW_ON_ERROR), "\n";
}

probe('collectorFailure', function (string $p) {
    $db = broker();
    $control = redisQueue($db, $p);
    $envelope = $control->dispatch(new Probe(1));
    $collector = new class implements MetricsCollector {
        public int $faults = 0;
        public function recordLatency(string $operation, float $durationMs): void
        {
            if ($operation === 'queue.job.duration') {
                ++$this->faults;
                throw new RuntimeException('collector offline');
            }
        }
        public function increment(string $metric, int $delta = 1): void {}
        public function gauge(string $metric, int|float $value): void {}
        public function snapshot(): MetricsSnapshot { throw new LogicException('not used'); }
    };
    $queue = new JobQueue($control->driver, telemetry: new QueueTelemetry(metrics: $collector));
    $effect = static function (int $i) use ($db, $p): void {
        $db->hIncrBy($p . 'effects', (string) $i, 1);
    };
    handler($queue, $effect);
    handler($control, $effect);
    $result = $queue->processNext();
    $reserved = $control->status()->processing;
    // Advance any surviving lease without creating a new reservation.
    $db->zAdd($p . '{default}:reserved', ['xx'], 0, $envelope->id->value);
    $again = $control->processNext();
    $effects = (int) $db->hGet($p . 'effects', '1');
    check($collector->faults === 1 && $result?->ackStatus === 'ack_confirmed', 'collector interrupted ACK');
    check($reserved === 0 && $again === null && $effects === 1 && $control->status()->total === 0, 'unexpected redelivery');
    return ['faults' => $collector->faults, 'ack' => $result->ackStatus, 'reserved' => $reserved, 'effects' => $effects];
});

probe('expiredOwnership', function (string $p) {
    $a = redisQueue(broker(), $p);
    $b = redisQueue(broker(), $p);
    $batch = $a->dispatchBatch([new Probe(0), new Probe(1)]);
    $old = [$a->driver->pop('default'), $a->driver->pop('default')];
    usleep(1050000);
    $new = [$b->driver->pop('default'), $b->driver->pop('default')];
    foreach ($new as $k => $e) {
        check($e !== null && $e->id->value === $old[$k]->id->value && $e->attempts === 1, 'new lease');
    }
    $before = $b->status()->processing;
    $stale = [];
    foreach (['acknowledge', 'renew', 'release', 'push', 'fail'] as $method) {
        try {
            if ($method === 'fail') {
                $a->driver->fail('default', $old[1], 'late fail');
            } else {
                $a->driver->$method('default', $old[0]);
            }
        } catch (KaririCode\Queue\Exception\DriverFailureException $failure) {
            $stale[$method] = $failure->redisError ?? 'unexpected error';
        }
    }
    check(count($stale) === 5 && array_unique(array_values($stale)) === ['STALE_LEASE'], 'stale owner not fenced');
    $after = $b->status()->processing;
    $b->driver->fail('default', $new[1], 'new owner fail');
    $b->driver->acknowledge('default', $new[0]);
    return ['rejected' => $stale, 'beforeOldAck' => $before, 'afterOldAck' => $after, 'dlq' => $b->status()->failed,
        'sameId' => count(array_unique(array_map(fn($e) => $e->id->value, $b->driver->failed('default')))),
        'batch' => $b->batch($batch->id)];
});

probe('partialExec', function (string $p) {
    $db = broker();
    $db->set($p . '{default}:ready', 'deliberately-wrong-type');
    $q = redisQueue($db, $p);
    $thrown = null;
    try {
        $q->dispatch(new Probe(0));
    } catch (Throwable $e) {
        $thrown = $e::class;
    }
    $error = $db->getLastError();
    $db->del($p . '{default}:ready'); // remove only the injected fault
    return ['thrown' => $thrown, 'redisError' => $error, 'stored' => $db->hLen($p . '{default}:jobs'),
        'pending' => $q->status()->pending, 'poppable' => $q->driver->pop('default') !== null];
});

probe('ackFailure', function (string $p) {
    // Only ACK fails. All other writes, EVAL and reads reach a real server.
    $db = new class extends Redis {
        public bool $inject = true;
        public function eval(string $script, array $args = [], int $num_keys = 0): mixed
        {
            if ($this->inject && $num_keys === 7 && ($args[$num_keys + 3] ?? null) === '') {
                $this->inject = false;
                throw new RedisException('fixture: ACK unavailable');
            }
            return parent::eval($script, $args, $num_keys);
        }
    };
    $db->connect('127.0.0.1', (int) (getenv('QUEUE_BENCH_PORT') ?: 16379), 2);
    $q = redisQueue($db, $p);
    $q->dispatch(new Probe(0));
    $runs = 0;
    handler($q, function () use (&$runs) { ++$runs; });
    $result = $q->processNext();
    $reported = $result?->success;
    $ack = $result?->ackStatus;
    check($reported === false && $result->handlerSucceeded && $ack === 'ack_uncertain', 'silent ACK failure');
    $reserved = $q->status()->processing;
    usleep(1050000);
    $second = $q->processNext()?->success;
    check(!$db->inject, 'injection not reached');
    return compact('reported', 'ack', 'reserved', 'second', 'runs');
});

probe('leaseExhaustion', function (string $p) {
    $q = redisQueue(broker(), $p);
    $q->dispatch(new Probe(0), new DispatchOptions(maxRetries: 0));
    check($q->driver->pop('default') !== null, 'reservation');
    usleep(1050000);
    $delivery = $q->driver->pop('default');
    return ['secondDelivery' => $delivery !== null, 'dlq' => $q->status()->failed];
});

foreach ([QueueWorker::class, FiberQueueWorker::class] as $class) {
    probe($class, function () use ($class) {
        $cfg = new QueueConfiguration(workerMemoryLimitMb: 6, workerConcurrency: 4);
        $q = new JobQueue(new MemoryDriver(), $cfg);
        for ($i = 0; $i < 80; ++$i) {
            $q->dispatch(new Probe($i));
        }
        $held = [];
        handler($q, function (int $i) use (&$held) {
            $held[] = str_repeat(chr($i), 131072);
        });
        $worker = new $class($q, $cfg);
        $worker->run(80);
        check($worker->processedCount > 0 && $worker->processedCount < 80 && $q->status()->pending + $worker->processedCount === 80, 'admission failed');
        return ['softMiB' => 6, 'processed' => $worker->processedCount, 'pending' => $q->status()->pending] + peaks();
    });
}

probe('replayRace', function (string $p) {
    $db = broker();
    $q = redisQueue($db, $p);
    $batch = $q->dispatchBatch([new Probe(0)]);
    $item = $q->driver->pop('default');
    check($item !== null, 'empty batch');
    $q->driver->fail('default', $item, 'retry me');
    $db->close();
    $children = [];
    for ($i = 0; $i < 4; ++$i) {
        $children[] = spawnTest(function () use ($p, $item) {
            $db = broker();
            $db->incr($p . 'barrier');
            while ((int) $db->get($p . 'barrier') < 4) {
                usleep(1000);
            }
            return ['won' => (int) redisQueue($db, $p)->driver->retryFailed('default', $item->id->value)];
        });
    }
    $wins = array_sum(array_column(array_map('joinTest', $children), 'won'));
    $q = redisQueue(broker(), $p);
    $s = $q->status();
    check($wins === 1 && $s->pending === 1 && $s->failed === 0 && $q->batch($batch->id)?->pending === 1, 'DLQ race');
    return ['wins' => $wins, 'ready' => $s->pending, 'dlq' => $s->failed];
});
