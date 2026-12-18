<?php

declare(strict_types=1);

/*
 * Instruction lane queue-dispatch (KaririCode Specification 4.8.1 §13.4,
 * ADR-020): the work the package adds to a request that dispatches jobs.
 * Devkit passes the number of passes in $argv[1] and counts the
 * instructions of one steady pass. A pass dispatches 100 jobs through
 * JobQueue to a fresh in-memory driver, half of them with options (a
 * queue, a delay, a retry limit), and encodes each envelope as the Redis
 * driver stores it: JSON, signed with HMAC-SHA256. The clock is fixed,
 * so every pass mints its identifiers on the same path.
 */

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Core\Driver\MemoryDriver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
use KaririCode\Queue\ValueObject\DispatchOptions;
use Psr\Clock\ClockInterface;

require __DIR__ . '/../../vendor/autoload.php';

const LANE_JOBS = 100;

/** The job of the lane: a receipt to send for an order. */
final readonly class LaneReceipt implements Job
{
    public function __construct(public int $orderId, public string $email, public float $total) {}
}

/** The fixed time of the lane. */
final readonly class LaneClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $now) {}

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

$clock = new LaneClock(new DateTimeImmutable('2026-12-18T12:00:00.000+00:00'));
$encoder = new SignedJobSerializer(new JsonJobSerializer(), str_repeat('k', 32));
$options = new DispatchOptions(queue: 'mail', delaySeconds: 30, maxRetries: 5);
$jobs = [];

for ($job = 0; $job < LANE_JOBS; ++$job) {
    $jobs[] = new LaneReceipt(orderId: 1_000 + $job, email: "customer{$job}@example.com", total: 99.5 + $job);
}

$passes = max(1, (int) ($argv[1] ?? 1));
$bytes = 0;
$queue = null;

for ($pass = 0; $pass < $passes; ++$pass) {
    $queue = new JobQueue(new MemoryDriver($clock));
    $bytes = 0;

    foreach ($jobs as $index => $job) {
        $envelope = $queue->dispatch($job, $index % 2 === 0 ? null : $options);
        $bytes += strlen($encoder->serialize($envelope));
    }
}

// 50 jobs on the default queue and 50 on "mail"; every payload carries a 64-byte signature and its dot.
if ($queue === null || $queue->driver->size('default') !== 50 || $queue->driver->size('mail') !== 50 || $bytes < LANE_JOBS * 65) {
    fwrite(STDERR, "queue-dispatch: a lane total is off\n");
    exit(1);
}
