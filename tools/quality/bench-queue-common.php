<?php

declare(strict_types=1);

use KaririCode\Queue\Contract\{Job, JobHandler};
use KaririCode\Queue\Core\{JobEnvelope, JobQueue};
use KaririCode\Queue\Core\Driver\{RedisDriver, RedisDriverOptions};
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\ValueObject\QueueConfiguration;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final readonly class Probe implements Job
{
    public function __construct(public int $i) {}
}

function handler(JobQueue $queue, Closure $fn): void
{
    $queue->registerHandler(Probe::class, new class($fn) implements JobHandler {
        public function __construct(private Closure $fn) {}
        public function handle(Job $job, JobEnvelope $envelope): void
        {
            check($job instanceof Probe, 'unexpected job type');
            ($this->fn)($job->i, $envelope);
        }
    });
}

function broker(): Redis
{
    $r = new Redis();
    check($r->connect('127.0.0.1', (int) (getenv('QUEUE_BENCH_PORT') ?: 16379), 2, null, 0, 5), 'connect');
    return $r;
}

function redisQueue(Redis $r, string $prefix, ?QueueConfiguration $cfg = null, int $lease = 1): JobQueue
{
    return new JobQueue(new RedisDriver($r, new JsonJobSerializer([Probe::class]),
        new RedisDriverOptions(prefix: $prefix, leaseSeconds: $lease)), $cfg);
}

function isolatedKeys(Closure $fn): array
{
    $prefix = 'qb:' . bin2hex(random_bytes(12)) . ':';
    try {
        return $fn($prefix);
    } finally {
        $r = broker();
        $cursor = null;
        $keys = [];
        do {
            $page = $r->scan($cursor, $prefix . '*', 500);
            if ($page !== false) {
                array_push($keys, ...$page);
            }
        } while ($cursor !== 0);
        foreach (array_chunk(array_unique($keys), 200) as $chunk) {
            $r->del($chunk);
        }
    }
}

function ms(int $start): float
{
    return (hrtime(true) - $start) / 1e6;
}

function peaks(): array
{
    $status = @file_get_contents('/proc/self/status') ?: '';
    return ['phpMiB' => memory_get_peak_usage(true) / 1048576,
        'rssMiB' => preg_match('/VmHWM:\s+(\d+)/', $status, $m) ? (int) $m[1] / 1024 : null];
}

// Count logical effects independently of the worker's processedCount.
function ledger(array $counts, int $n): array
{
    $missing = $extra = [];
    foreach ($counts as $key => $count) {
        check(ctype_digit((string) $key) && (int) $key < $n && (int) $count >= 1, 'invalid effect');
        if ((int) $count > 1) {
            $extra[$key] = (int) $count - 1;
        }
    }
    for ($i = 0; $i < $n; ++$i) {
        if (!isset($counts[$i])) {
            $missing[] = $i;
        }
    }
    return ['lost' => count($missing), 'duplicates' => array_sum($extra), 'missingIds' => $missing,
        'extraById' => $extra, 'unique' => count($counts)];
}

function channel(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    check(is_array($pair), 'socketpair');
    stream_set_timeout($pair[0], 90);
    return $pair;
}

function spawnTest(Closure $body): array
{
    [$reader, $writer] = channel();
    $pid = pcntl_fork();
    check($pid >= 0, 'fork');
    if ($pid === 0) {
        fclose($reader);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_alarm(80);
        try {
            $result = $body($writer);
            $json = json_encode($result, JSON_THROW_ON_ERROR) . "\n";
            check(fwrite($writer, $json) === strlen($json), 'short result');
            fclose($writer);
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, (string) $e . "\n");
            exit(2);
        }
    }
    fclose($writer);
    return [$pid, $reader];
}

function joinTest(array $child): array
{
    [$pid, $reader] = $child;
    $line = fgets($reader);
    fclose($reader);
    check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status)
        && pcntl_wexitstatus($status) === 0 && $line !== false, "child $pid failed, status $status");
    return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
}

function runChild(Closure $body): array
{
    return joinTest(spawnTest($body));
}

function cpuMs(): float
{
    $s = getrusage();
    return ($s['ru_utime.tv_sec'] + $s['ru_stime.tv_sec']) * 1000
        + ($s['ru_utime.tv_usec'] + $s['ru_stime.tv_usec']) / 1000;
}
