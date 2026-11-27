<?php

declare(strict_types=1);

namespace KaririCode\Queue\Driver;

use KaririCode\AsyncPrimitives\Clock\SystemClock;
use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DriverException;
use KaririCode\Queue\Exception\QueueException;
use KaririCode\Queue\Exception\SerializationException;
use KaririCode\Queue\Serializer\JsonJobSerializer;
use Psr\Clock\ClockInterface;

/**
 * Redis driver with lease-based, at-least-once delivery.
 *
 * Data model per queue. Every key shares one hash tag, so a queue lives
 * in a single Redis Cluster slot and multi-key operations stay atomic:
 *
 *   {prefix}{queue}:jobs        HASH  id → "<readyScore>|<payload>"
 *   {prefix}{queue}:ready       ZSET  id, score = -priority·10¹³ + enqueuedAtMs
 *   {prefix}{queue}:delayed     ZSET  id, score = availableAtMs
 *   {prefix}{queue}:reserved    ZSET  id, score = leaseExpiresAtMs
 *   {prefix}{queue}:deliveries  HASH  id → reservations since the last push
 *   {prefix}{queue}:failed      LIST  dead-lettered envelopes
 *   {prefix}{queue}:poison      LIST  payloads that could not be decoded
 *   {prefix}{queue}:batch:{id}  HASH  total, completed, failed, cancelled; expires after batchTtlSeconds
 *
 * pop() runs one Lua script that promotes due delayed jobs, returns jobs
 * whose lease expired (worker crashed or stalled) to the ready set, and
 * moves the next ready job into `reserved` with a fresh lease. A job
 * leaves Redis only on acknowledge(), fail() or a new push(), so a crash
 * mid-job means redelivery, never loss (ADR-009). Laravel's Redis queue
 * follows the same pattern (reserved set + retry_after).
 *
 * Crash loops: each redelivery after an expired lease counts as a spent
 * attempt. A job that exhausts its retry budget this way is
 * dead-lettered without running again.
 *
 * Ordering: higher priority first, then FIFO by enqueue time. Jobs enqueued
 * in the same millisecond tie, and Redis breaks the tie by job ID; JobQueue
 * issues IDs in dispatch order, so its jobs keep FIFO, batches included, while
 * producers racing within one millisecond interleave. Scores stay below 2^53,
 * so they are exact as doubles.
 *
 * leaseSeconds must exceed the longest job runtime — keep it above the
 * TimeoutMiddleware limit, or a job still running is redelivered to
 * another worker. Delays and leases use the client clock; keep worker
 * hosts NTP-synchronised.
 *
 * Not supported: blocking pop (a Lua script cannot block), so workers
 * poll with adaptive backoff.
 *
 * Preconditions: $redis must be connected and authenticated before the first
 * call. The lease (RedisDriverOptions::$leaseSeconds) must exceed the
 * slowest job: a job still running when its lease expires goes to another
 * worker, so jobs run at least once. pop() never blocks; $timeoutSeconds is
 * ignored.
 *
 * Thread-safety: one Redis connection per driver: share it among the fibers
 * of a process, but give each concurrent coroutine its own driver on
 * runtimes that hook I/O (Swoole), where one connection must not serve two
 * coroutines at once (Spec V4.3.3 §12).
 *
 * Side effects: every operation is a Redis command or Lua script on the
 * queue's keys (hash-tagged {queue}): it writes jobs, moves them between
 * ready, delayed and reserved, and dead-letters or quarantines them.
 *
 * References: ADR-006 (Worker Resilience to Driver Faults); ADR-007 (Rate
 * Limiting Delegated to KaririCode\RateLimiter); ADR-013 (The Driver Owns
 * the Clock), ADR-015 (Monotonic Identifiers).
 *
 * Example:
 *
 *     use KaririCode\Queue\Driver\RedisDriver;
 *     use KaririCode\Queue\Driver\RedisDriverOptions;
 *     use KaririCode\Queue\Serializer\JsonJobSerializer;
 *     use KaririCode\Queue\Serializer\SignedJobSerializer;
 *
 *     $redis = new \Redis();
 *     $redis->connect('127.0.0.1');
 *     $serializer = new SignedJobSerializer(new JsonJobSerializer([SendInvoice::class]), $signingKey);
 *     $driver = new RedisDriver($redis, $serializer, new RedisDriverOptions(prefix: 'app:', leaseSeconds: 300));
 *
 * @since 4.0.0
 */
final class RedisDriver implements QueueDriver
{
    private const int PRIORITY_WEIGHT = 10_000_000_000_000;
    private const int MAINTENANCE_BATCH = 100;

    /**
     * KEYS: jobs, ready, delayed, reserved, deliveries
     * ARGV: nowMs, leaseExpiresAtMs, batchSize
     * Scores are passed as strings: Lua would round numbers to 14 digits.
     */
    private const string POP_SCRIPT = <<<'LUA'
        local function requeue(source)
          local due = redis.call('ZRANGEBYSCORE', source, '-inf', ARGV[1], 'LIMIT', 0, ARGV[3])
          for _, id in ipairs(due) do
            redis.call('ZREM', source, id)
            local entry = redis.call('HGET', KEYS[1], id)
            if entry then
              local sep = string.find(entry, '|', 1, true)
              redis.call('ZADD', KEYS[2], string.sub(entry, 1, sep - 1), id)
            end
          end
        end

        requeue(KEYS[3])
        requeue(KEYS[4])

        local popped = redis.call('ZPOPMIN', KEYS[2])
        if #popped == 0 then
          return false
        end

        local id = popped[1]
        local entry = redis.call('HGET', KEYS[1], id)
        if not entry then
          return false
        end

        redis.call('ZADD', KEYS[4], ARGV[2], id)
        local deliveries = redis.call('HINCRBY', KEYS[5], id, 1)
        local sep = string.find(entry, '|', 1, true)

        return {id, string.sub(entry, sep + 1), deliveries}
        LUA;

    /**
     * Settle a job: forget it everywhere, dead-letter it when asked, and count
     * it into its batch once — only when this call removed its record.
     *
     * KEYS: jobs, reserved, ready, delayed, deliveries, failed, batch
     * ARGV: job ID, batch field ('' for none), batch TTL, dead letter ('' for none)
     */
    private const string SETTLE_SCRIPT = <<<'LUA'
        local removed = redis.call('HDEL', KEYS[1], ARGV[1])
        redis.call('ZREM', KEYS[2], ARGV[1])
        redis.call('ZREM', KEYS[3], ARGV[1])
        redis.call('ZREM', KEYS[4], ARGV[1])
        redis.call('HDEL', KEYS[5], ARGV[1])
        if ARGV[4] ~= '' then
            redis.call('LPUSH', KEYS[6], ARGV[4])
        end
        if removed == 1 and ARGV[2] ~= '' then
            redis.call('HINCRBY', KEYS[7], ARGV[2], 1)
            redis.call('EXPIRE', KEYS[7], ARGV[3])
        end
        return removed
        LUA;

    /**
     * Remove a waiting or delayed job; one in flight is left to its worker.
     *
     * KEYS: jobs, reserved, ready, delayed, deliveries, batch
     * ARGV: job ID, '1' to count it as cancelled ('' for none), batch TTL
     */
    private const string REMOVE_SCRIPT = <<<'LUA'
        if redis.call('ZSCORE', KEYS[2], ARGV[1]) then
            return 0
        end
        if redis.call('HDEL', KEYS[1], ARGV[1]) == 0 then
            return 0
        end
        redis.call('ZREM', KEYS[3], ARGV[1])
        redis.call('ZREM', KEYS[4], ARGV[1])
        redis.call('HDEL', KEYS[5], ARGV[1])
        if ARGV[2] ~= '' then
            redis.call('HINCRBY', KEYS[6], 'cancelled', 1)
            redis.call('EXPIRE', KEYS[6], ARGV[3])
        end
        return 1
        LUA;

    /**
     * Move a waiting or delayed job between queues, keeping its place in time.
     *
     * KEYS: from jobs, from reserved, from ready, from delayed, from deliveries,
     *       to jobs, to ready, to delayed
     * ARGV: job ID, record for the target queue, ready score
     */
    private const string MOVE_SCRIPT = <<<'LUA'
        if redis.call('ZSCORE', KEYS[2], ARGV[1]) then
            return 0
        end
        if redis.call('HDEL', KEYS[1], ARGV[1]) == 0 then
            return 0
        end
        local availableAt = redis.call('ZSCORE', KEYS[4], ARGV[1])
        redis.call('ZREM', KEYS[3], ARGV[1])
        redis.call('ZREM', KEYS[4], ARGV[1])
        redis.call('HDEL', KEYS[5], ARGV[1])
        redis.call('HSET', KEYS[6], ARGV[1], ARGV[2])
        if availableAt then
            redis.call('ZADD', KEYS[8], availableAt, ARGV[1])
        else
            redis.call('ZADD', KEYS[7], ARGV[3], ARGV[1])
        end
        return 1
        LUA;

    /**
     * Drop a dead letter that was put back in line, and uncount it as failed.
     *
     * KEYS: failed, batch
     * ARGV: dead-letter payload, '1' to uncount it ('' for none), batch TTL
     */
    private const string RETRY_FAILED_SCRIPT = <<<'LUA'
        local removed = redis.call('LREM', KEYS[1], 1, ARGV[1])
        if removed == 1 and ARGV[2] ~= '' then
            redis.call('HINCRBY', KEYS[2], 'failed', -1)
            redis.call('EXPIRE', KEYS[2], ARGV[3])
        end
        return removed
        LUA;

    /** Which script each operation runs. */
    private const array SCRIPTS = [
        'acknowledge' => self::SETTLE_SCRIPT,
        'fail' => self::SETTLE_SCRIPT,
        'remove' => self::REMOVE_SCRIPT,
        'move' => self::MOVE_SCRIPT,
        'retryFailed' => self::RETRY_FAILED_SCRIPT,
    ];

    private readonly JobSerializer $serializer;

    private readonly string $prefix;

    private readonly int $leaseSeconds;

    private readonly int $batchTtlSeconds;

    public function __construct(
        private readonly \Redis $redis,
        ?JobSerializer $serializer = null,
        ?RedisDriverOptions $options = null,
        public readonly ClockInterface $clock = new SystemClock(),
    ) {
        $options ??= new RedisDriverOptions();
        $this->serializer = $serializer ?? new JsonJobSerializer();
        $this->prefix = $options->prefix;
        $this->leaseSeconds = $options->leaseSeconds;
        $this->batchTtlSeconds = $options->batchTtlSeconds;
    }

    #[\Override]
    public function supports(DriverCapability $capability): bool
    {
        return match ($capability) {
            DriverCapability::Priority,
            DriverCapability::DelayedDispatch,
            DriverCapability::AtomicBatch,
            DriverCapability::DeadLetterQueue,
            DriverCapability::Acknowledgment => true,
            DriverCapability::BlockingPop => false,
        };
    }

    // ── Producing ────────────────────────────────────────────────────────

    #[\Override]
    public function push(string $queueName, JobEnvelope $envelope): void
    {
        $this->pushAll($queueName, [$envelope]);
    }

    /**
     * Atomic (MULTI/EXEC): either every envelope is enqueued or none is.
     */
    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        $this->pushAll($queueName, $envelopes, countBatches: true);
    }

    // ── Consuming ────────────────────────────────────────────────────────

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $reservation = $this->reserve($queueName);

        if ($reservation === null) {
            return null;
        }

        [$jobId, $payload, $deliveries] = $reservation;

        try {
            $envelope = $this->serializer->deserialize($payload);
        } catch (SerializationException $exception) {
            $this->quarantine($queueName, $jobId, $payload);

            throw DriverException::popFailed($queueName, $exception);
        }

        return $this->accountForCrashedDeliveries($queueName, $envelope, $deliveries);
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        $this->settle('acknowledge', $queueName, $envelope, '');
    }

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        $deadLetter = $envelope->status === JobStatus::DeadLetter
            ? $envelope
            : $envelope->withFailed($envelope->failReason ?? $reason, $this->clock->now())->withStatus(JobStatus::DeadLetter);
        $this->settle('fail', $queueName, $envelope, $this->serializer->serialize($deadLetter));
    }

    // ── Inspection ───────────────────────────────────────────────────────

    /**
     * Jobs waiting to run (ready + delayed); reserved jobs are excluded.
     */
    #[\Override]
    public function size(string $queueName): int
    {
        try {
            $counts = $this->redis->multi()
                ->zCard($this->key($queueName, 'ready'))
                ->zCard($this->key($queueName, 'delayed'))
                ->exec();
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('size', $queueName, $exception);
        }

        return self::sumOfFirst($counts, 2);
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        try {
            $result = $this->redis->multi()
                ->zCard($this->key($queueName, 'ready'))
                ->zCard($this->key($queueName, 'delayed'))
                ->del(
                    $this->key($queueName, 'ready'),
                    $this->key($queueName, 'delayed'),
                    $this->key($queueName, 'reserved'),
                    $this->key($queueName, 'jobs'),
                    $this->key($queueName, 'deliveries'),
                )
                ->exec();
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('flush', $queueName, $exception);
        }

        return self::sumOfFirst($result, 2);
    }

    /**
     * Most recent dead-lettered envelopes, newest first.
     *
     * @return list<JobEnvelope>
     */
    #[\Override]
    public function failed(string $queueName, int $limit = 50): array
    {
        self::assertPage($limit, 0);
        try {
            $payloads = $this->redis->lRange($this->key($queueName, 'failed'), 0, $limit - 1);
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('failed', $queueName, $exception);
        }

        $envelopes = [];

        foreach (self::strings($payloads) as $payload) {
            $envelopes[] = $this->serializer->deserialize($payload);
        }

        return $envelopes;
    }

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        self::assertPage($limit, $offset);
        try {
            $ids = self::strings($this->redis->zRange($this->key($queueName, 'ready'), $offset, $offset + $limit - 1));
            $records = $ids === [] ? [] : self::strings($this->redis->hMGet($this->key($queueName, 'jobs'), $ids));
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('peek', $queueName, $exception);
        }
        $envelopes = [];
        foreach ($records as $record) {
            $envelope = $this->decodeRecord($record);
            if ($envelope !== null) {
                $envelopes[] = $envelope;
            }
        }

        return $envelopes;
    }

    #[\Override]
    public function find(string $queueName, string $jobId): ?JobEnvelope
    {
        try {
            $record = $this->redis->hGet($this->key($queueName, 'jobs'), $jobId);
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('find', $queueName, $exception);
        }

        return $this->decodeRecord($record);
    }

    #[\Override]
    public function remove(string $queueName, string $jobId): bool
    {
        $envelope = $this->find($queueName, $jobId);
        if ($envelope === null) {
            return false;
        }
        $keys = [...$this->jobKeys($queueName), $this->batchKey($queueName, $envelope->batchId ?? '')];

        return $this->script('remove', $queueName, $keys, [
            $jobId,
            $envelope->batchId === null ? '' : '1',
            (string) $this->batchTtlSeconds,
        ]) === 1;
    }

    #[\Override]
    public function move(string $jobId, string $fromQueue, string $toQueue): bool
    {
        try {
            $record = $this->redis->hGet($this->key($fromQueue, 'jobs'), $jobId);
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('move', $fromQueue, $exception);
        }
        $envelope = $this->decodeRecord($record);
        // A batch job stays put: its progress is counted in its own queue (ADR-014)
        if ($envelope === null || $envelope->batchId !== null || !\is_string($record)) {
            return false;
        }
        $readyScore = (string) strstr($record, '|', true);
        $keys = [
            ...$this->jobKeys($fromQueue),
            $this->key($toQueue, 'jobs'),
            $this->key($toQueue, 'ready'),
            $this->key($toQueue, 'delayed'),
        ];

        return $this->script('move', $fromQueue, $keys, [
            $jobId,
            $readyScore . '|' . $this->serializer->serialize($envelope->withQueue($toQueue)),
            $readyScore,
        ]) === 1;
    }

    #[\Override]
    public function retryFailed(string $queueName, string $jobId): bool
    {
        try {
            $payloads = $this->redis->lRange($this->key($queueName, 'failed'), 0, -1);
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('retryFailed', $queueName, $exception);
        }
        foreach (self::strings($payloads) as $payload) {
            $deadLetter = $this->decodeRecord('0|' . $payload);
            if ($deadLetter === null || (string) $deadLetter->id !== $jobId) {
                continue;
            }
            // Back in line first: a crash in between leaves a duplicate, never a lost job
            $this->pushAll($queueName, [$deadLetter->withFailureCleared()]);

            return $this->script('retryFailed', $queueName, [
                $this->key($queueName, 'failed'),
                $this->batchKey($queueName, $deadLetter->batchId ?? ''),
            ], [
                $payload,
                $deadLetter->batchId === null ? '' : '1',
                (string) $this->batchTtlSeconds,
            ]) === 1;
        }

        return false;
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        $pending = $this->size($queueName);
        try {
            $processing = self::integer($this->redis->zCard($this->key($queueName, 'reserved')));
            $failed = self::integer($this->redis->lLen($this->key($queueName, 'failed')));
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('status', $queueName, $exception);
        }

        return new QueueStatus(name: $queueName, pending: $pending, capturedAt: $this->clock->now(), processing: $processing, failed: $failed);
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        try {
            $counts = self::hash($this->redis->hGetAll($this->batchKey($queueName, $batchId)));
        } catch (\RedisException $exception) {
            throw DriverException::operationFailed('batch', $queueName, $exception);
        }
        if ($counts === []) {
            return null;
        }

        return new BatchProgress(
            id: $batchId,
            total: self::counter($counts, 'total'),
            completed: self::counter($counts, 'completed'),
            failed: self::counter($counts, 'failed'),
            cancelled: self::counter($counts, 'cancelled'),
        );
    }

    // ── Internal ─────────────────────────────────────────────────────────

    /**
     * @param list<JobEnvelope> $envelopes
     */
    private function pushAll(string $queueName, array $envelopes, bool $countBatches = false): void
    {
        try {
            $transaction = $this->redis->multi();

            foreach ($envelopes as $envelope) {
                $this->enqueue($transaction, $queueName, $envelope);
            }

            if ($countBatches) {
                $this->countBatches($transaction, $queueName, $envelopes);
            }

            $transaction->exec();
        } catch (\RedisException $exception) {
            throw DriverException::pushFailed($queueName, $exception);
        }
    }

    /**
     * Queue commands for one envelope inside an open MULTI.
     *
     * A push also releases any reservation of the same ID, so a retry
     * scheduled by JobQueue is never redelivered twice.
     */
    private function enqueue(\Redis $transaction, string $queueName, JobEnvelope $envelope): void
    {
        $jobId = (string) $envelope->id;
        $now = $this->nowMs();
        $readyScore = $now - $envelope->priority->value * self::PRIORITY_WEIGHT;

        $transaction
            ->hSet($this->key($queueName, 'jobs'), $jobId, $readyScore . '|' . $this->serializer->serialize($envelope))
            ->hDel($this->key($queueName, 'deliveries'), $jobId)
            ->zRem($this->key($queueName, 'reserved'), $jobId);

        if ($envelope->isDelayed()) {
            $transaction
                ->zRem($this->key($queueName, 'ready'), $jobId)
                ->zAdd($this->key($queueName, 'delayed'), $now + $envelope->delaySeconds * 1000, $jobId);

            return;
        }

        $transaction
            ->zRem($this->key($queueName, 'delayed'), $jobId)
            ->zAdd($this->key($queueName, 'ready'), $readyScore, $jobId);
    }

    /**
     * Run the pop script: promote due jobs, reclaim expired leases, reserve one.
     *
     * @return array{string, string, int}|null job id, payload and deliveries
     */
    private function reserve(string $queueName): ?array
    {
        $now = $this->nowMs();

        try {
            $reply = $this->redis->eval(self::POP_SCRIPT, [
                $this->key($queueName, 'jobs'),
                $this->key($queueName, 'ready'),
                $this->key($queueName, 'delayed'),
                $this->key($queueName, 'reserved'),
                $this->key($queueName, 'deliveries'),
                (string) $now,
                (string) ($now + $this->leaseSeconds * 1000),
                (string) self::MAINTENANCE_BATCH,
            ], 5);
        } catch (\RedisException $exception) {
            throw DriverException::popFailed($queueName, $exception);
        }

        if (!\is_array($reply)) {
            return null;
        }

        $jobId = $reply[0] ?? null;
        $payload = $reply[1] ?? null;
        $deliveries = $reply[2] ?? null;

        return \is_string($jobId) && \is_string($payload) && \is_int($deliveries)
            ? [$jobId, $payload, $deliveries]
            : null;
    }

    /**
     * Earlier reservations of this stored state ended without ack, fail or push:
     * each one was a spent attempt. A budget exhausted that way dead-letters the job.
     */
    private function accountForCrashedDeliveries(string $queueName, JobEnvelope $envelope, int $deliveries): ?JobEnvelope
    {
        for ($crashed = 1; $crashed < $deliveries; ++$crashed) {
            $envelope = $envelope->withAttemptIncremented();
        }

        if ($deliveries > 1 && $envelope->attempts > $envelope->maxRetries) {
            $this->fail($queueName, $envelope->withFailed('Lease expired on every delivery; retry budget exhausted.', $this->clock->now()), 'lease expired');

            return null;
        }

        return $envelope;
    }

    private function quarantine(string $queueName, string $jobId, string $payload): void
    {
        try {
            $this->redis->multi()
                ->zRem($this->key($queueName, 'reserved'), $jobId)
                ->hDel($this->key($queueName, 'jobs'), $jobId)
                ->hDel($this->key($queueName, 'deliveries'), $jobId)
                ->lPush($this->key($queueName, 'poison'), $payload)
                ->exec();
        } catch (\RedisException) {
            // Left reserved: the lease expires and quarantine is retried on the next delivery
        }
    }

    /**
     * Sum the leading integer replies of an EXEC result.
     */
    private static function sumOfFirst(mixed $replies, int $count): int
    {
        $sum = 0;

        for ($index = 0; $index < $count; ++$index) {
            $value = \is_array($replies) ? ($replies[$index] ?? 0) : 0;
            $sum += \is_int($value) ? $value : 0;
        }

        return $sum;
    }

    private function key(string $queueName, string $suffix): string
    {
        return $this->prefix . '{' . $queueName . '}:' . $suffix;
    }

    private function nowMs(): int
    {
        // Integer arithmetic: going through a float can lose the last millisecond
        $now = $this->clock->now();

        return (int) $now->format('U') * 1000 + (int) $now->format('v');
    }

    /** @psalm-suppress PropertyNotSetInConstructor virtual: computed by its get hook, nothing is stored */
    public string $name {
        get => 'redis';
    }

    /**
     * @param 'acknowledge'|'fail' $operation
     */
    private function settle(string $operation, string $queueName, JobEnvelope $envelope, string $deadLetter): void
    {
        $this->script($operation, $queueName, [
            ...$this->jobKeys($queueName),
            $this->key($queueName, 'failed'),
            $this->batchKey($queueName, $envelope->batchId ?? ''),
        ], [
            (string) $envelope->id,
            $envelope->batchId === null ? '' : ($operation === 'acknowledge' ? 'completed' : 'failed'),
            (string) $this->batchTtlSeconds,
            $deadLetter,
        ]);
    }

    /**
     * Run the operation's script; ARGV[1] is the job ID for acknowledge.
     *
     * @param 'acknowledge'|'fail'|'remove'|'move'|'retryFailed' $operation
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    private function script(string $operation, string $queueName, array $keys, array $arguments): int
    {
        try {
            $reply = self::scriptReply($this->redis->eval(self::SCRIPTS[$operation], [...$keys, ...$arguments], \count($keys)));
        } catch (\RedisException $exception) {
            throw match ($operation) {
                'acknowledge' => DriverException::acknowledgeFailed($arguments[0] ?? '', $exception),
                'fail' => DriverException::pushFailed($queueName . ':failed', $exception),
                default => DriverException::operationFailed($operation, $queueName, $exception),
            };
        }
        $error = $reply === null ? $this->redis->getLastError() : null;
        if ($error !== null) {
            $this->redis->clearLastError();

            throw DriverException::scriptFailed($operation, $queueName, $error);
        }

        return $reply ?? 0;
    }

    /**
     * The keys that hold a job of the queue: record, lease, ready line, delay and delivery count.
     *
     * @return list<string>
     */
    private function jobKeys(string $queueName): array
    {
        return [
            $this->key($queueName, 'jobs'),
            $this->key($queueName, 'reserved'),
            $this->key($queueName, 'ready'),
            $this->key($queueName, 'delayed'),
            $this->key($queueName, 'deliveries'),
        ];
    }

    /** Same hash slot as the queue's keys, so the scripts can count atomically in Redis Cluster too. */
    private function batchKey(string $queueName, string $batchId): string
    {
        return $this->key($queueName, 'batch:' . $batchId);
    }

    /** The envelope in a "readyScore|payload" record, or null when absent or no longer decodable. */
    private function decodeRecord(mixed $record): ?JobEnvelope
    {
        $separator = \is_string($record) ? strpos($record, '|') : false;
        if (!\is_string($record) || $separator === false) {
            return null;
        }
        try {
            return $this->serializer->deserialize(substr($record, $separator + 1));
        } catch (QueueException) {
            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function counter(array $values, string $key): int
    {
        return isset($values[$key]) && is_numeric($values[$key]) ? (int) $values[$key] : 0;
    }

    /**
     * The string items of a phpredis reply, in order; anything else (false, a pipelined Redis) is dropped.
     *
     * @return list<string>
     */
    private static function strings(mixed $reply): array
    {
        return \is_array($reply) ? array_values(array_filter($reply, 'is_string')) : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function hash(mixed $reply): array
    {
        return \is_array($reply) ? $reply : [];
    }

    private static function integer(mixed $reply): int
    {
        return \is_int($reply) ? $reply : 0;
    }

    /** The integer a script returned, 0 for any other reply, or null when it failed. */
    private static function scriptReply(mixed $reply): ?int
    {
        return $reply === false ? null : (\is_int($reply) ? $reply : 0);
    }

    /**
     * @param list<JobEnvelope> $envelopes
     */
    private function countBatches(\Redis $transaction, string $queueName, array $envelopes): void
    {
        // Keys of numeric batch IDs become integers in a PHP array: cast them back below
        /** @var array<array-key, int> $sizes */
        $sizes = [];
        foreach ($envelopes as $envelope) {
            if ($envelope->batchId !== null) {
                $sizes[$envelope->batchId] = ($sizes[$envelope->batchId] ?? 0) + 1;
            }
        }
        foreach ($sizes as $batchId => $size) {
            $key = $this->batchKey($queueName, (string) $batchId);
            $transaction->hIncrBy($key, 'total', $size);
            $transaction->expire($key, $this->batchTtlSeconds);
        }
    }

    private static function assertPage(int $limit, int $offset): void
    {
        if ($limit < 1) {
            throw QueueException::invalidConfiguration('limit', 'must be >= 1');
        }
        if ($offset < 0) {
            throw QueueException::invalidConfiguration('offset', 'must be >= 0');
        }
    }
}
