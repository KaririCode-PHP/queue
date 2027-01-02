<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\AsyncPrimitives\Core\Clock\SystemClock;
use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Contract\LeaseHeartbeat;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\AcknowledgeFailedException;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\DriverFailureException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PopFailedException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Exception\ScriptFailedException;
use KaririCode\Queue\Exception\TransactionFailedException;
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
 *   {prefix}{queue}:deliveries  HASH  id → reservations since the last push, @id → receipt,
 *                                     #id → batch ID, for a payload that cannot be read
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
 * push(), pushBatch(), flush(), size() and status() use MULTI/EXEC.
 * The push script validates the entire input before writing. Local errors
 * during command queueing trigger DISCARD. Each EXEC reply is checked
 * because a runtime command error cannot roll back earlier writes.
 * Quarantine checks the current lease in a separate Lua script.
 *
 * Ordering: higher priority first, then FIFO by enqueue time. Jobs enqueued
 * in the same millisecond tie, and Redis breaks the tie by job ID; JobQueue
 * issues IDs in dispatch order, so its jobs keep FIFO, batches included, while
 * producers racing within one millisecond interleave. Scores stay below 2^53,
 * so they are exact as doubles.
 *
 * leaseSeconds must exceed the longest job runtime — keep it above the
 * TimeoutMiddleware limit, or a job still running is redelivered to
 * another worker. Redis TIME governs priority, delay and lease deadlines.
 * Each delivery has an opaque receipt. Workers older than 6.2.0 know none: stop
 * them before the first newer one starts.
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
 * References: ADR-022, ADR-021 (queue:work and the recipe); ADR-003 (Optional Ecosystem Bridges via suggest); ADR-006
 * (Worker Resilience to Driver Faults); ADR-009 (At-Least-Once Delivery in
 * RedisDriver); ADR-013 (The Driver Owns the Clock); ADR-014 (Inspection and
 * Batch Progress in the Driver); ADR-015 (Monotonic Identifiers).
 *
 * Example:
 *
 * ```php
 * // illustrative: needs ext-redis and a running Redis server
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\RedisDriver;
 * use KaririCode\Queue\Core\Driver\RedisDriverOptions;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
 * use KaririCode\Queue\ValueObject\DispatchOptions;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $redis = new \Redis();
 * $redis->connect('127.0.0.1');
 * $serializer = new SignedJobSerializer(
 *     new JsonJobSerializer([SendInvoice::class]),
 *     getenv('QUEUE_KEY'),
 * );
 * $options = new RedisDriverOptions(prefix: 'shop:', leaseSeconds: 300);
 * $queue = new JobQueue(new RedisDriver($redis, $serializer, $options));
 * $queue->dispatch(new SendInvoice(42), new DispatchOptions(queue: 'billing'));
 * ```
 *
 * @see https://redis.io/docs/latest/develop/interact/programmability/eval-intro/
 *
 * @since 4.0.0
 *
 * @api
 */
final class RedisDriver implements QueueDriver, LeaseHeartbeat
{
    private const int PRIORITY_WEIGHT = 10_000_000_000_000;
    private const int MAINTENANCE_BATCH = 100;

    // The receipt is independent of the attempt count, which resets on retry.
    // A UUID cannot collide with the prefixed hash fields of its receipt and batch.
    private const string LEASE = <<<'LUA'
        local t = redis.call('TIME')
        local now = tonumber(t[1])*1000 + math.floor(tonumber(t[2])/1000)
        local function owns(id,receipt)
            local deadline = redis.call('ZSCORE',KEYS[2],id)
            return deadline and tonumber(deadline) > now and receipt ~= ''
                and redis.call('HGET',KEYS[5],'@' .. id) == receipt
        end

        LUA;

    // Validate every key and counter before the first write. EXEC does not roll back.
    private const string PUSH_SCRIPT = self::LEASE . <<<'LUA'
        local types = {'hash','zset','zset','zset','hash'}
        for i,key in ipairs(KEYS) do
            local t = redis.call('TYPE', key).ok
            if t ~= 'none' and t ~= (types[i] or 'hash') then
                return 'WRONGTYPE key #' .. i
            end
            if i > 5 then
                local n = redis.call('HGET',key,'total') or '0'
                if not string.match(n, '^%d+$') or tostring(tonumber(n)) ~= n or #n > 13 then
                    return 'INVALID_BATCH_TOTAL'
                end
            end
        end
        local seen = {}
        for i = 2,#ARGV,6 do
            local id, receipt = ARGV[i], ARGV[i+5]
            if seen[id] then return 'DUPLICATE_ID' end
            seen[id] = true
            if receipt ~= '' or redis.call('ZSCORE',KEYS[2],id) then
                if not owns(id,receipt) then return 'STALE_LEASE' end
            end
        end
        for i = 2,#ARGV,6 do
            local id, weight, payload, delay, batch = unpack(ARGV,i,i+4)
            local score = string.format('%.0f',now - tonumber(weight))
            local due = delay == '' and '' or now + tonumber(delay)
            redis.call('HSET',KEYS[1],id,score .. '|' .. payload)
            redis.call('HDEL',KEYS[5],id,'@' .. id)
            redis.call('ZREM',KEYS[2],id)
            if due == '' then
                redis.call('ZREM',KEYS[4],id)
                redis.call('ZADD',KEYS[3],score,id)
            else
                redis.call('ZREM',KEYS[3],id)
                redis.call('ZADD',KEYS[4],due,id)
            end
            if batch ~= '' then
                local key = KEYS[tonumber(batch)]
                redis.call('HINCRBY',key,'total',1)
                redis.call('EXPIRE',key,ARGV[1])
                -- The key is '…batch:{id}', and KEYS[1] is '…jobs'
                redis.call('HSET',KEYS[5],'#' .. id,string.sub(key,#KEYS[1] + 3))
            end
        end
        return 1
        LUA;

    private const string RECONCILE_SCRIPT = <<<'LUA'
        local idx = tonumber(ARGV[1])
        local page = redis.call(idx == 1 and 'HSCAN' or 'ZSCAN',KEYS[idx],ARGV[2],'COUNT',100)
        local out = {page[1]}
        for i = 1,#page[2],2 do
            local id = page[2][i]
            if idx == 1 then
                if not redis.call('ZSCORE',KEYS[2],id) and not redis.call('ZSCORE',KEYS[3],id)
                    and not redis.call('ZSCORE',KEYS[4],id) then table.insert(out,id) end
            elseif redis.call('HEXISTS',KEYS[1],id) == 0 then table.insert(out,id) end
        end
        return out
        LUA;

    /**
     * KEYS: jobs, ready, delayed, reserved, deliveries
     * ARGV: receipt, lease duration in ms, batchSize
     * Scores are passed as strings: Lua would round numbers to 14 digits.
     */
    private const string POP_SCRIPT = self::LEASE . <<<'LUA'
        local function requeue(source)
          local due = redis.call('ZRANGEBYSCORE', source, '-inf', now, 'LIMIT', 0, ARGV[3])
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

        redis.call('ZADD', KEYS[4], now + tonumber(ARGV[2]), id)
        redis.call('HSET', KEYS[5], '@' .. id, ARGV[1])
        local deliveries = redis.call('HINCRBY', KEYS[5], id, 1)
        local sep = string.find(entry, '|', 1, true)

        return {id, string.sub(entry, sep + 1), deliveries, ARGV[1]}
        LUA;

    /**
     * Settle a job: forget it everywhere, dead-letter it when asked, and count
     * it into its batch once — only when this call removed its record.
     *
     * KEYS: jobs, reserved, ready, delayed, deliveries, failed, batch
     * ARGV: job ID, batch field ('' for none), batch TTL, dead letter ('' for none)
     */
    private const string SETTLE_SCRIPT = self::LEASE . <<<'LUA'
        if redis.call('HEXISTS',KEYS[1],ARGV[1]) == 0 then return 0 end
        if not owns(ARGV[1],ARGV[5]) then return -1 end
        if ARGV[4] ~= '' then redis.call('LLEN',KEYS[6]) end
        if ARGV[2] ~= '' then
            local count = redis.call('HGET',KEYS[7],ARGV[2]) or '0'
            if not string.match(count,'^%d+$') or #count > 13 or tostring(tonumber(count)) ~= count then
                return redis.error_reply('INVALID_BATCH_COUNTER')
            end
        end
        local removed = redis.call('HDEL', KEYS[1], ARGV[1])
        redis.call('ZREM', KEYS[2], ARGV[1])
        redis.call('ZREM', KEYS[3], ARGV[1])
        redis.call('ZREM', KEYS[4], ARGV[1])
        redis.call('HDEL', KEYS[5], ARGV[1], '@' .. ARGV[1], '#' .. ARGV[1])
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
        redis.call('HDEL', KEYS[5], ARGV[1], '@' .. ARGV[1], '#' .. ARGV[1])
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
        redis.call('HDEL', KEYS[5], ARGV[1], '@' .. ARGV[1])
        redis.call('HSET', KEYS[6], ARGV[1], ARGV[2])
        if availableAt then
            redis.call('ZADD', KEYS[8], availableAt, ARGV[1])
        else
            redis.call('ZADD', KEYS[7], ARGV[3], ARGV[1])
        end
        return 1
        LUA;

    // Compare the exact serialized entry and requeue inside one Redis call.
    // Never remove a dead letter when a live copy or invalid counter exists.
    private const string RETRY_FAILED_SCRIPT = self::LEASE . <<<'LUA'
        local id = ARGV[4]
        if redis.call('HEXISTS',KEYS[1],id) == 1 then return 0 end
        for i=2,4 do
            if redis.call('ZSCORE',KEYS[i],id) then return 0 end
        end
        redis.call('HLEN',KEYS[5])
        if not redis.call('LPOS',KEYS[6],ARGV[1]) then return 0 end
        if ARGV[2] ~= '' then
            local count = redis.call('HGET',KEYS[7],'failed')
            if not count or not string.match(count,'^[1-9]%d*$') or #count > 13 then
                return redis.error_reply('INVALID_BATCH_COUNTER')
            end
        end
        local score = string.format('%.0f',now - tonumber(ARGV[5]))
        redis.call('HSET',KEYS[1],id,score .. '|' .. ARGV[6])
        redis.call('ZADD',KEYS[3],score,id)
        redis.call('HDEL',KEYS[5],id,'@' .. id)
        redis.call('LREM',KEYS[6],1,ARGV[1])
        if ARGV[2] ~= '' then
            redis.call('HINCRBY',KEYS[7],'failed',-1)
            redis.call('EXPIRE',KEYS[7],ARGV[3])
            redis.call('HSET',KEYS[5],'#' .. id,string.sub(KEYS[7],#KEYS[1] + 3))
        end
        return 1
        LUA;

    private const string MAINTAIN_SCRIPT = self::LEASE . <<<'LUA'
        local id = ARGV[1]
        if not owns(id,ARGV[2]) then return -1 end
        if ARGV[3] ~= 'release' then
            redis.call('ZADD',KEYS[2],now + tonumber(ARGV[3]),id)
        else
            local record = redis.call('HGET',KEYS[1],id)
            local sep = string.find(record,'|',1,true)
            redis.call('ZADD',KEYS[3],string.sub(record,1,sep-1),id)
            redis.call('ZREM',KEYS[2],id)
            redis.call('HDEL',KEYS[5],id,'@' .. id)
        end
        return 1
        LUA;

    private const string QUARANTINE_SCRIPT = self::LEASE . <<<'LUA'
        if not owns(ARGV[1],ARGV[2]) then return -1 end
        redis.call('LPUSH',KEYS[6],ARGV[3])
        redis.call('ZREM',KEYS[2],ARGV[1])
        redis.call('HDEL',KEYS[1],ARGV[1])
        redis.call('HDEL',KEYS[5],ARGV[1],'@' .. ARGV[1],'#' .. ARGV[1])
        -- A batch that has expired, or whose counter is no number, must not keep the payload in the queue
        local count = redis.call('HGET',KEYS[7],'failed') or '0'
        if ARGV[4] ~= '' and redis.call('HEXISTS',KEYS[7],'total') == 1 and string.match(count,'^%d+$') and #count <= 13 then
            redis.call('HINCRBY',KEYS[7],'failed',1)
            redis.call('EXPIRE',KEYS[7],ARGV[5])
        end
        return 1
        LUA;

    /** Which script each operation runs. */
    private const array SCRIPTS = [
        'acknowledge' => self::SETTLE_SCRIPT,
        'fail' => self::SETTLE_SCRIPT,
        'renew' => self::MAINTAIN_SCRIPT,
        'release' => self::MAINTAIN_SCRIPT,
        'remove' => self::REMOVE_SCRIPT,
        'move' => self::MOVE_SCRIPT,
        'retryFailed' => self::RETRY_FAILED_SCRIPT,
    ];

    private readonly JobSerializer $serializer;

    private readonly string $prefix;

    private readonly int $leaseSeconds;

    /** @var \WeakMap<\KaririCode\Queue\Core\JobIdentifier, int>|null */
    private ?\WeakMap $deadlines;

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
        /** @var \WeakMap<\KaririCode\Queue\Core\JobIdentifier, int> $timers */
        $timers = new \WeakMap();
        $this->deadlines = $options->heartbeat ? $timers : null;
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
     * Validate all envelopes before writing them in a single Lua command.
     */
    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        $this->pushAll(queueName: $queueName, envelopes: $envelopes, countBatches: true);
    }

    // ── Consuming ────────────────────────────────────────────────────────

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $started = (int) hrtime(true);
        $reservation = $this->reserve($queueName);

        if ($reservation === null) {
            return null;
        }

        [$jobId, $payload, $deliveries, $receipt] = $reservation;

        try {
            $envelope = $this->decode($jobId, $payload);
        } catch (MalformedPayloadException $exception) {
            $this->quarantine(queueName: $queueName, jobId: $jobId, payload: $payload, receipt: $receipt);

            throw PopFailedException::onQueue($queueName, $exception);
        }

        if ($this->deadlines !== null) {
            $this->deadlines[$envelope->id] = $started + $this->intervalNs();
        }
        return $this->accountForCrashedDeliveries(queueName: $queueName, envelope: $envelope->withLeaseReceipt($receipt), deliveries: $deliveries);
    }

    /** The job of a record. One that names another identifier could never be settled: its acknowledgement would go there. */
    private function decode(string $jobId, string $payload): JobEnvelope
    {
        $envelope = $this->serializer->deserialize($payload);

        return $envelope->id->value === $jobId ? $envelope : throw DecodeFailedException::ofAnotherRecord();
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        $this->settle(operation: 'acknowledge', queueName: $queueName, envelope: $envelope, deadLetter: '');
    }

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        $deadLetter = $envelope->status === JobStatus::DeadLetter
            ? $envelope
            : $envelope->withFailed($envelope->failReason ?? $reason, $this->clock->now())->withStatus(JobStatus::DeadLetter);
        $this->settle(operation: 'fail', queueName: $queueName, envelope: $envelope, deadLetter: $this->serializer->serialize($deadLetter->withLeaseReceipt(null)));
    }

    // ── Inspection ───────────────────────────────────────────────────────

    /**
     * Jobs waiting to run (ready + delayed); reserved jobs are excluded.
     */
    #[\Override]
    public function size(string $queueName): int
    {
        $counts = $this->transaction(operation: 'size', queueName: $queueName, commands: function (\Redis $redis) use ($queueName): void {
            $redis->zCard($this->key($queueName, 'ready'));
            $redis->zCard($this->key($queueName, 'delayed'));
        });

        return self::sumOfFirst($counts, 2);
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        $result = $this->transaction(operation: 'flush', queueName: $queueName, commands: function (\Redis $redis) use ($queueName): void {
            $redis->zCard($this->key($queueName, 'ready'));
            $redis->zCard($this->key($queueName, 'delayed'));
            $redis->del($this->jobKeys($queueName));
        });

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
            throw OperationFailedException::onQueue(operation: 'failed', queueName: $queueName, previous: $exception);
        }

        $envelopes = [];

        foreach (self::strings($payloads) as $payload) {
            $envelope = $this->decodeRecord('0|' . $payload); // an undecodable dead letter is left out, as peek() does
            if ($envelope !== null) {
                $envelopes[] = $envelope;
            }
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
            throw OperationFailedException::onQueue(operation: 'peek', queueName: $queueName, previous: $exception);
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
            throw OperationFailedException::onQueue(operation: 'find', queueName: $queueName, previous: $exception);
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

        return $this->script(operation: 'remove', queueName: $queueName, keys: $keys, arguments: [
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
            throw OperationFailedException::onQueue(operation: 'move', queueName: $fromQueue, previous: $exception);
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

        return $this->script(operation: 'move', queueName: $fromQueue, keys: $keys, arguments: [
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
            throw OperationFailedException::onQueue(operation: 'retryFailed', queueName: $queueName, previous: $exception);
        }
        foreach (self::strings($payloads) as $payload) {
            $deadLetter = $this->decodeRecord('0|' . $payload);
            if ($deadLetter === null || $deadLetter->id->value !== $jobId) {
                continue;
            }
            return $this->script(operation: 'retryFailed', queueName: $queueName, keys: [
                ...$this->jobKeys($queueName),
                $this->key($queueName, 'failed'),
                $this->batchKey($queueName, $deadLetter->batchId ?? ''),
            ], arguments: [
                $payload,
                $deadLetter->batchId === null ? '' : '1',
                (string) $this->batchTtlSeconds,
                $jobId,
                (string) ($deadLetter->priority->value * self::PRIORITY_WEIGHT),
                $this->serializer->serialize($deadLetter->withFailureCleared()->withLeaseReceipt(null)),
            ]) === 1;
        }

        return false;
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        // One transaction: the counts are a snapshot of a single moment
        $counts = array_values($this->transaction(operation: 'status', queueName: $queueName, commands: function (\Redis $redis) use ($queueName): void {
            $redis->zCard($this->key($queueName, 'ready'));
            $redis->zCard($this->key($queueName, 'delayed'));
            $redis->zCard($this->key($queueName, 'reserved'));
            $redis->lLen($this->key($queueName, 'failed'));
            $redis->lLen($this->key($queueName, 'poison'));
        }));

        return new QueueStatus(
            name: $queueName,
            pending: self::sumOfFirst($counts, 2),
            capturedAt: $this->clock->now(),
            processing: self::integer($counts[2] ?? null),
            failed: self::integer($counts[3] ?? null) + self::integer($counts[4] ?? null),
        );
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        try {
            $counts = self::hash($this->redis->hGetAll($this->batchKey($queueName, $batchId)));
        } catch (\RedisException $exception) {
            throw OperationFailedException::onQueue(operation: 'batch', queueName: $queueName, previous: $exception);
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
        $keys = $this->jobKeys($queueName);
        $arguments = [(string) $this->batchTtlSeconds];
        $indices = [];
        foreach ($envelopes as $envelope) {
            $index = '';
            if ($countBatches && $envelope->batchId !== null) {
                $key = $this->batchKey($queueName, $envelope->batchId);
                if (!isset($indices[$key])) {
                    $keys[] = $key;
                    $indices[$key] = (string) \count($keys);
                }
                $index = $indices[$key];
            }
            array_push($arguments, ...$this->entry($envelope, $index));
        }

        $this->transaction(operation: 'push', queueName: $queueName, commands: static function (\Redis $redis) use ($keys, $arguments): void {
            $redis->eval(self::PUSH_SCRIPT, [...$keys, ...$arguments], \count($keys));
        });
    }

    /** @return list<string> */
    private function entry(JobEnvelope $envelope, string $index): array
    {
        return [
            $envelope->id->value,
            (string) ($envelope->priority->value * self::PRIORITY_WEIGHT),
            $this->serializer->serialize($envelope->withLeaseReceipt(null)),
            $envelope->isDelayed() ? (string) ($envelope->delaySeconds * 1000) : '',
            $index,
            $envelope->leaseReceipt ?? '',
        ];
    }

    /**
     * Report a page of orphan IDs without making a repair decision. Scan each
     * source from cursor '0' until the returned cursor is '0'. Like SCAN, a
     * multi-page pass may repeat IDs when writers are active.
     *
     * @param 'jobs'|'reserved'|'ready'|'delayed' $source
     * @return array{cursor: string, ids: list<string>}
     */
    public function reconcile(string $queueName, string $source = 'jobs', string $cursor = '0'): array
    {
        $index = array_search(needle: $source, haystack: ['jobs', 'reserved', 'ready', 'delayed'], strict: true);
        if ($index === false || !ctype_digit($cursor)) {
            throw InvalidConfigurationException::notPositive('scan source or cursor');
        }

        try {
            $values = self::strings($this->redis->eval(self::RECONCILE_SCRIPT, [...$this->jobKeys($queueName), (string) ($index + 1), $cursor], 5));
        } catch (\RedisException $error) {
            throw OperationFailedException::onQueue(operation: 'reconcile', queueName: $queueName, previous: $error);
        }
        if ($values === []) {
            throw ScriptFailedException::errorReply(operation: 'reconcile', queueName: $queueName, redisError: $this->consumeError());
        }

        return ['cursor' => array_shift($values), 'ids' => $values];
    }

    private function consumeError(): string
    {
        $error = $this->redis->getLastError() ?? 'EXEC returned no replies';
        $this->redis->clearLastError();
        return $error;
    }

    /**
     * Runs $commands inside MULTI/EXEC and returns their replies. A failure
     * before EXEC discards the transaction, so the connection never stays
     * in MULTI mode, and an EXEC that Redis aborted is reported, not taken
     * for success.
     *
     * @param \Closure(\Redis): void $commands
     *
     * @return array<array-key, mixed>
     */
    private function transaction(string $operation, string $queueName, \Closure $commands): array
    {
        try {
            $this->redis->multi();

            try {
                $commands($this->redis);
            } catch (\Throwable $error) {
                $this->redis->discard();

                throw $error;
            }

            $replies = $this->redis->exec();
        } catch (\RedisException $exception) {
            throw $operation === 'push'
                ? PushFailedException::onQueue($queueName, $exception)
                : OperationFailedException::onQueue(operation: $operation, queueName: $queueName, previous: $exception);
        }

        return $this->replies(replies: $replies, operation: $operation, queueName: $queueName);
    }

    /**
     * The replies of EXEC; phpredis returns false instead when Redis aborted
     * the transaction (EXECABORT).
     *
     * @return array<array-key, mixed>
     */
    private function replies(mixed $replies, string $operation, string $queueName): array
    {
        if (!\is_array($replies) || $replies === []) {
            throw TransactionFailedException::aborted(operation: $operation, queueName: $queueName, redisError: $this->consumeError());
        }
        foreach ($replies as $offset => $reply) {
            if (!\is_int($reply) || ($reply < 0 || ($operation === 'push' && $reply !== 1))) {
                $error = $this->consumeError();
                throw TransactionFailedException::partial(
                    operation: $operation,
                    queueName: $queueName,
                    redisError: \is_string($reply) ? $reply : $error,
                    offset: (int) $offset,
                );
            }
        }
        return $replies;
    }

    /**
     * Run the pop script: promote due jobs, reclaim expired leases, reserve one.
     *
     * @return array{string, string, int, string}|null job id, payload and deliveries
     */
    private function reserve(string $queueName): ?array
    {
        try {
            $result = self::reservation($this->redis->eval(self::POP_SCRIPT, [
                $this->key($queueName, 'jobs'),
                $this->key($queueName, 'ready'),
                $this->key($queueName, 'delayed'),
                $this->key($queueName, 'reserved'),
                $this->key($queueName, 'deliveries'),
                bin2hex((new \Random\Randomizer())->getBytes(16)),
                (string) ($this->leaseSeconds * 1000),
                (string) self::MAINTENANCE_BATCH,
            ], 5));
            if ($result === null && $this->redis->getLastError() !== null) {
                throw ScriptFailedException::errorReply(operation: 'pop', queueName: $queueName, redisError: $this->consumeError());
            }
            return $result;
        } catch (\RedisException $exception) {
            throw PopFailedException::onQueue($queueName, $exception);
        }
    }

    /**
     * The job ID, payload and delivery count the pop script returned, or
     * null when it reserved nothing.
     *
     * @return array{string, string, int, string}|null
     */
    private static function reservation(mixed $reply): ?array
    {
        if (\is_array($reply) && isset($reply[0], $reply[1], $reply[2], $reply[3]) && \is_string($reply[0]) && \is_string($reply[1]) && \is_int($reply[2]) && \is_string($reply[3])) {
            return [$reply[0], $reply[1], $reply[2], $reply[3]];
        }

        return null;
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
            $this->fail(queueName: $queueName, envelope: $envelope->withFailed('Lease expired on every delivery; retry budget exhausted.', $this->clock->now()), reason: 'lease expired');

            return null;
        }

        return $envelope;
    }

    private function quarantine(string $queueName, string $jobId, string $payload, string $receipt): void
    {
        try {
            // The payload cannot be read, so the batch comes from beside the record
            $batchId = $this->redis->hGet($this->key($queueName, 'deliveries'), '#' . $jobId);
            $batchId = \is_string($batchId) ? $batchId : '';
            $this->transaction(operation: 'quarantine', queueName: $queueName, commands: function (\Redis $redis) use ($queueName, $jobId, $payload, $receipt, $batchId): void {
                $redis->eval(self::QUARANTINE_SCRIPT, [
                    ...$this->jobKeys($queueName),
                    $this->key($queueName, 'poison'),
                    $this->batchKey($queueName, $batchId),
                    $jobId, $receipt, $payload, $batchId, (string) $this->batchTtlSeconds,
                ], 7);
            });
        } catch (DriverFailureException|\RedisException) {
            // Do not erase the reservation when quarantine is unavailable.
        }
    }

    /**
     * The sum of the leading integer replies of an EXEC result.
     *
     * @param array<array-key, mixed> $replies
     */
    private static function sumOfFirst(array $replies, int $count): int
    {
        $replies = array_values($replies);
        $sum = 0;

        for ($index = 0; $index < $count; ++$index) {
            $sum += isset($replies[$index]) && \is_int($replies[$index]) ? $replies[$index] : 0;
        }

        return $sum;
    }

    private function key(string $queueName, string $suffix): string
    {
        return $this->prefix . '{' . $queueName . '}:' . $suffix;
    }

    private function intervalNs(): int
    {
        return (int) ((float) $this->leaseSeconds * (1_000_000_000.0 / 3.0));
    }

    #[\Override]
    public function heartbeat(string $queueName, JobEnvelope $envelope): void
    {
        $timers = $this->deadlines;
        if ($timers === null) {
            return;
        }
        $now = (int) hrtime(true);
        if ($now >= ($timers[$envelope->id] ?? 0)) {
            $this->renew($queueName, $envelope);
            $timers[$envelope->id] = $now + $this->intervalNs();
        }
    }

    /** Extend only a current, unexpired delivery. */
    public function renew(string $queueName, JobEnvelope $envelope): void
    {
        $this->script(operation: 'renew', queueName: $queueName, keys: $this->jobKeys($queueName), arguments: [
            $envelope->id->value, $envelope->leaseReceipt ?? '', (string) ($this->leaseSeconds * 1000),
        ]);
    }

    /** Return a current delivery to ready without spending a crash attempt. */
    public function release(string $queueName, JobEnvelope $envelope): void
    {
        $this->script(operation: 'release', queueName: $queueName, keys: $this->jobKeys($queueName), arguments: [
            $envelope->id->value, $envelope->leaseReceipt ?? '', 'release',
        ]);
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
        $this->script(operation: $operation, queueName: $queueName, keys: [
            ...$this->jobKeys($queueName),
            $this->key($queueName, 'failed'),
            $this->batchKey($queueName, $envelope->batchId ?? ''),
        ], arguments: [
            $envelope->id->value,
            $envelope->batchId === null ? '' : ($operation === 'acknowledge' ? 'completed' : 'failed'),
            (string) $this->batchTtlSeconds,
            $deadLetter,
            $envelope->leaseReceipt ?? '',
        ]);
    }

    /**
     * Run the operation's script; ARGV[1] is the job ID for acknowledge.
     *
     * @param 'acknowledge'|'fail'|'remove'|'move'|'retryFailed'|'renew'|'release' $operation
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    private function script(string $operation, string $queueName, array $keys, array $arguments): int
    {
        try {
            $reply = self::scriptReply($this->redis->eval(self::SCRIPTS[$operation], [...$keys, ...$arguments], \count($keys)));
        } catch (\RedisException $exception) {
            throw match ($operation) {
                'acknowledge' => AcknowledgeFailedException::forJob($arguments[0] ?? '', $exception),
                'fail' => PushFailedException::onQueue($queueName . ':failed', $exception),
                default => OperationFailedException::onQueue(operation: $operation, queueName: $queueName, previous: $exception),
            };
        }
        if ($reply === -1) {
            throw ScriptFailedException::errorReply(operation: $operation, queueName: $queueName, redisError: 'STALE_LEASE');
        }
        $error = $reply === null ? $this->consumeError() : null;
        if ($error !== null) {
            $this->redis->clearLastError();

            throw ScriptFailedException::errorReply(operation: $operation, queueName: $queueName, redisError: $error);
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
        } catch (MalformedPayloadException) {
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

    private static function assertPage(int $limit, int $offset): void
    {
        if ($limit < 1) {
            throw InvalidConfigurationException::belowOne('limit');
        }
        if ($offset < 0) {
            throw InvalidConfigurationException::negative('offset');
        }
    }
}
