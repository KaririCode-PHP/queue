#!/usr/bin/env php
<?php

declare(strict_types=1);

use KaririCode\Queue\Core\Driver\{PostgresDriver, PostgresDriverOptions};
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Worker\{FiberQueueWorker, JobFibers};
use Pdo\Pgsql;

require_once __DIR__ . '/bench-queue-common.php';

check(getenv('QUEUE_TEST_PG') === '1', 'Use disposable PostgreSQL and set QUEUE_TEST_PG=1');
check(extension_loaded('pdo_pgsql') && extension_loaded('pcntl') && extension_loaded('posix'), 'extensions');

function database(string $schema): Pgsql
{
    $db = Pgsql::connect('pgsql:dbname=' . (getenv('PGDATABASE') ?: 'postgres'));
    $db->exec("SET search_path TO $schema");
    $db->exec("SET statement_timeout TO '5s'");
    return $db;
}

function pgDriver(string $schema, int $lease = 1, bool $heartbeat = false): PostgresDriver
{
    return new PostgresDriver(database($schema), options: new PostgresDriverOptions($lease, $heartbeat, 500));
}

function pgLine(array $data): void
{
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
}

function pgWake(string $schema, int $phase, bool $listen): array
{
    $child = spawnTest(static function ($pipe) use ($schema, $phase) {
        $producer = new JobQueue(pgDriver($schema));
        check(fgets($pipe) === "go\n", 'no start');
        usleep($phase * 1000);
        $start = hrtime(true);
        $job = $producer->dispatch(new Probe($phase));
        return ['start' => $start, 'id' => $job->id->value];
    });
    $driver = pgDriver($schema, 10);
    check($driver->pop('default') === null, 'not idle');
    fwrite($child[1], "go\n");
    $end = hrtime(true) + 3_000_000_000;
    $calls = 0;
    do {
        if (!$listen) {
            usleep(50000);
        }
        ++$calls;
        $job = $driver->pop('default', $listen ? 2 : 0);
    } while (!$job && hrtime(true) < $end);
    $taken = hrtime(true);
    $sent = joinTest($child);
    check($job !== null && $job->id->value === $sent['id'] && $job->attempts === 0, 'unexpected delivery');
    $driver->acknowledge('default', $job);
    return ['ms' => ($taken - $sent['start']) / 1e6, 'phaseMs' => $phase, 'popCalls' => $calls] + peaks();
}

function pgCrash(string $schema, string $key, bool $once): array
{
    $driver = pgDriver($schema);
    $batch = (new JobQueue($driver))->dispatchBatch([new Probe(1)]);
    $id = $batch->envelopes[0]->id->value;
    unset($driver);
    $apply = static function (PDO $db) use ($once, $key): void {
        $sql = $once ? 'INSERT INTO protected_effects VALUES (?) ON CONFLICT DO NOTHING' : 'INSERT INTO effects VALUES (?)';
        $db->prepare($sql)->execute([$key]);
    };
    [$pid, $pipe] = spawnTest(static function ($pipe) use ($schema, $apply, $id) {
        $driver = pgDriver($schema);
        $job = $driver->pop('default');
        check($job !== null && $job->id->value === $id, 'victim');
        $apply(database($schema));
        fwrite($pipe, "committed\n");
        sleep(10);
        throw new RuntimeException('kill missed');
    });
    check(fgets($pipe) === "committed\n", 'effect barrier');
    $start = hrtime(true);
    check(posix_kill($pid, SIGKILL), 'kill');
    check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'signal');
    fclose($pipe);
    $driver = pgDriver($schema);
    $job = $driver->pop('default', 4);
    $ms = ms($start);
    check($job !== null && $job->id->value === $id && $job->attempts === 1, 'recovery');
    $db = database($schema);
    $apply($db);
    $driver->acknowledge('default', $job);
    $table = $once ? 'protected_effects' : 'effects';
    $stmt = $db->prepare("SELECT count(*) FROM $table WHERE id=?");
    $stmt->execute([$key]);
    $n = (int) $stmt->fetchColumn();
    check($n === ($once ? 1 : 2) && $driver->status('default')->total === 0 && $driver->batch('default',$batch->id)?->completed === 1, 'effect accounting');
    return ['ms' => $ms, 'signal' => 9, 'job' => $id, 'lost' => 0, 'redeliveries' => 1, 'extraEffects' => $n-1] + peaks();
}

function pgWorkers(string $schema): array
{
    $driver = pgDriver($schema, 30);
    $batch = (new JobQueue($driver))->dispatchBatch(array_map(static fn($i) => new Probe($i), range(0, 999)));
    unset($driver);
    $children = [];
    for ($i=0; $i<4; ++$i) {
        $children[] = spawnTest(static function ($pipe) use ($schema) {
            $driver = pgDriver($schema, 30);
            fwrite($pipe, "ready\n");
            check(fgets($pipe) === "go\n", 'start barrier');
            $seen = [];
            while (($job = $driver->pop('default')) !== null) {
                check($job->job instanceof Probe, 'type');
                $seen[] = $job->job->i;
                $driver->acknowledge('default', $job);
            }
            return $seen;
        });
    }
    foreach ($children as [, $pipe]) {
        check(fgets($pipe) === "ready\n", 'workers');
    }
    foreach ($children as [, $pipe]) {
        fwrite($pipe, "go\n");
    }
    $runs = array_map('joinTest', $children);
    $ids = array_merge(...$runs);
    sort($ids);
    $driver = pgDriver($schema);
    check($ids === range(0,999) && $driver->batch('default',$batch->id)?->completed === 1000 && !$driver->status('default')->total, 'concurrency');
    return ['workers' => array_map('count', $runs), 'unique' => count(array_unique($ids)), 'lost'=>0,'duplicates'=>0];
}

function pgLongJob(string $schema): array
{
    $driver = pgDriver($schema, heartbeat: true);
    $other = pgDriver($schema);
    $queue = new JobQueue($driver);
    $queue->dispatch(new Probe(1));
    $fibers = new JobFibers();
    handler($queue, static function () use ($other, $fibers): void {
        for ($i = 0; $i < 3; ++$i) {
            usleep(380000);
            $fibers->cooperate();
        }
        check($other->pop('default') === null, 'heartbeat failed');
    });
    $worker = new FiberQueueWorker($queue, jobFibers: $fibers);
    $worker->run(1);
    check($worker->processedCount === 1 && !$worker->failedCount && !$queue->status()->total, 'renewal');
    return ['leaseSeconds'=>1, 'yields'=>3, 'completed'=>1];
}

function pgTrials(string $schema): void
{
    pgLine(['concurrency' => pgWorkers($schema)]);
    pgLine(['heartbeat' => pgLongJob($schema)]);
    foreach (['wake', 'kill'] as $name) {
        $stats = [];
        for ($block = 0; $block <= 12; ++$block) {
            foreach ($block % 2 ? ['A','B'] : ['B','A'] as $arm) {
                $result = runChild(static fn() => $name === 'wake'
                    ? pgWake($schema, 5 + ($block*13 % 40), $arm === 'B')
                    : pgCrash($schema, "$block-$arm", $arm === 'B'));
                pgLine(['test'=>$name,'block'=>$block,'warmup'=>$block===0,'arm'=>$arm]+$result);
                if ($block) {
                    $stats[$arm][] = $result;
                }
            }
        }
        foreach ($stats as $arm=>$runs) {
            $series = array_column($runs,'ms');
            sort($series);
            pgLine(['summary'=>$name,'arm'=>$arm,'n'=>count($series),'medianMs'=>($series[5]+$series[6])/2,'p95Ms'=>$series[11],
                'phpMiB'=>max(array_column($runs,'phpMiB')),'maxRssMiB'=>max(array_column($runs,'rssMiB') ?: [null])]);
        }
    }
}

$schema = 'kc_chaos_' . bin2hex(random_bytes(10));
$db = database($schema);
pgLine(['php'=>PHP_VERSION,'memory_limit'=>ini_get('memory_limit'),'opcache.enable_cli'=>ini_get('opcache.enable_cli'),
    'postgres'=>$db->getAttribute(PDO::ATTR_SERVER_VERSION),'extensions'=>get_loaded_extensions()]);
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec(file_get_contents(__DIR__ . '/../../resources/postgresql.sql'));
    $db->exec('CREATE TABLE effects(id text); CREATE TABLE protected_effects(id text PRIMARY KEY)');
    unset($db);
    pgTrials($schema);
} finally {
    unset($db);
    database($schema)->exec("DROP SCHEMA $schema CASCADE");
}
