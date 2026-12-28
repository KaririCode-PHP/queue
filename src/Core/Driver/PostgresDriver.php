<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core\Driver;

use KaririCode\AsyncPrimitives\Core\Clock\SystemClock;
use KaririCode\Queue\Contract\JobSerializer;
use KaririCode\Queue\Contract\LeaseHeartbeat;
use KaririCode\Queue\Contract\QueueDriver;
use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Enum\JobStatus;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\InconsistentBatchException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\OperationFailedException;
use KaririCode\Queue\Exception\PopFailedException;
use Pdo\Pgsql;
use Psr\Clock\ClockInterface;

/**
 * PostgreSQL queue with short row locks, expiring receipts and optional waits.
 *
 * Preconditions: install resources/postgresql.sql on a trusted search path.
 * Use a dedicated session and a serializer restricted to the application's jobs.
 * Thread-safety: one connection per process, no concurrent use with hooked I/O.
 * Side effects: SQL reads and writes, LISTEN during positive-timeout pops.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a running PostgreSQL server with resources/postgresql.sql installed
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\PostgresDriver;
 * use KaririCode\Queue\Core\Driver\PostgresDriverOptions;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 *
 * final readonly class SendInvoice implements Job {}
 *
 * $connection = new \Pdo\Pgsql('pgsql:host=127.0.0.1;dbname=shop', 'shop', getenv('DB_PASSWORD'));
 * $serializer = new JsonJobSerializer([SendInvoice::class]);
 * $driver = new PostgresDriver($connection, $serializer, new PostgresDriverOptions(leaseSeconds: 60));
 *
 * $reserved = $driver->pop('billing', timeoutSeconds: 2);
 * if ($reserved !== null) {
 *     $driver->acknowledge('billing', $reserved);
 * }
 * ```
 *
 * References: ADR-023, ADR-014, SPEC-001 §7.
 *
 * @see https://www.postgresql.org/docs/17/sql-select.html
 * @api
 */
final class PostgresDriver implements QueueDriver, LeaseHeartbeat
{
    private const string CLAIM = <<<'SQL'
        WITH next_job AS (
            SELECT queue_name,job_id FROM kc_queue_jobs
            WHERE queue_name=? AND state IN ('waiting','reserved') AND available_at <= statement_timestamp()
            ORDER BY priority DESC, position LIMIT 1 FOR UPDATE SKIP LOCKED
        )
        UPDATE kc_queue_jobs AS j SET state='reserved', receipt=?, deliveries=deliveries+1,
            available_at=clock_timestamp() + CAST(? AS integer) * interval '1 second'
        FROM next_job AS n WHERE j.queue_name=n.queue_name AND j.job_id=n.job_id
        RETURNING j.job_id,j.batch_id,j.payload,j.deliveries
        SQL;

    private const string INSERT = <<<'SQL'
        WITH inserted AS (
            INSERT INTO kc_queue_jobs(queue_name,job_id,batch_id,payload,priority,available_at)
            SELECT ?,r->>0,r->>1,r->>2,(r->>3)::integer,
                statement_timestamp() + (r->>4)::integer * interval '1 second'
            FROM jsonb_array_elements(CAST(? AS jsonb)) WITH ORDINALITY AS input(r,ord)
            ORDER BY ord
            RETURNING queue_name,batch_id
        )
        INSERT INTO kc_queue_batches(queue_name,batch_id,total)
            SELECT queue_name,batch_id,count(*) FROM inserted WHERE batch_id IS NOT NULL
            GROUP BY queue_name,batch_id ORDER BY batch_id
            ON CONFLICT (queue_name,batch_id) DO UPDATE SET total=kc_queue_batches.total+excluded.total
        SQL;

    // These predicates run after the row lock has been acquired.
    private const string OWNER = " WHERE queue_name=? AND job_id=? AND state='reserved' AND receipt=? AND available_at>clock_timestamp()";
    private const string REQUEUE = <<<'SQL'
        UPDATE kc_queue_jobs SET state='waiting', receipt=NULL, deliveries=0, position=DEFAULT,
            payload=?, priority=?, available_at=clock_timestamp()+CAST(? AS integer)*interval '1 second'
        SQL;

    private readonly PostgresSession $session;
    /** @var \WeakMap<JobIdentifier, int> */
    private \WeakMap $renewAfter;

    public readonly string $name;

    public function __construct(
        Pgsql $connection,
        private readonly JobSerializer $serializer = new JsonJobSerializer(),
        private readonly PostgresDriverOptions $options = new PostgresDriverOptions(),
        public readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->name = 'postgresql';
        $this->session = new PostgresSession($connection, $options->recheckMs);
        /** @var \WeakMap<JobIdentifier, int> $timers */
        $timers = new \WeakMap();
        $this->renewAfter = $timers;
    }

    #[\Override]
    public function supports(DriverCapability $capability): bool
    {
        return match ($capability) {
            DriverCapability::Priority, DriverCapability::DelayedDispatch, DriverCapability::AtomicBatch,
            DriverCapability::BlockingPop, DriverCapability::DeadLetterQueue, DriverCapability::Acknowledgment => true,
        };
    }

    #[\Override]
    public function push(string $queueName, JobEnvelope $envelope): void
    {
        if ($envelope->leaseReceipt === null) {
            $this->pushBatch($queueName, [$envelope]);
            return;
        }
        $this->transition(queue: $queueName, job: $envelope, action: 'retry');
    }

    #[\Override]
    public function pushBatch(string $queueName, array $envelopes): void
    {
        if ($envelopes === []) {
            return;
        }
        $rows = [];
        foreach ($envelopes as $job) {
            if ($job->leaseReceipt !== null) {
                throw OperationFailedException::staleLease($queueName);
            }
            $rows[] = [$job->id->value, $job->batchId, $this->encode($job), $job->priority->value, $job->delaySeconds];
        }
        $json = json_encode($rows, JSON_THROW_ON_ERROR);
        $this->session->run(queue: $queueName, work: function () use ($queueName, $json): void {
            $this->session->execute(self::INSERT, [$queueName, $json]);
            $this->session->notify($queueName);
        }, atomic: true);
    }

    #[\Override]
    public function pop(string $queueName, int $timeoutSeconds = 0): ?JobEnvelope
    {
        $receipt = bin2hex((new \Random\Randomizer())->getBytes(16));
        $row = $this->session->run($queueName, fn() => $this->session->wait(
            queue: $queueName,
            timeout: $timeoutSeconds,
            claim: fn() => $this->session->rows(self::CLAIM, [$queueName, $receipt, $this->options->leaseSeconds])[0] ?? null,
        ));
        if ($row === null) {
            return null;
        }
        try {
            $job = $this->decode($row)->withLeaseReceipt($receipt);
        } catch (MalformedPayloadException $failure) {
            $this->quarantine(queue: $queueName, id: (string) $row['job_id'], receipt: $receipt);
            throw PopFailedException::onQueue($queueName, $failure);
        }
        for ($i = 1; $i < (int) $row['deliveries']; ++$i) {
            $job = $job->withAttemptIncremented();
            if ($job->attempts > $job->maxRetries) {
                $this->fail(queueName: $queueName, envelope: $job, reason: 'Lease expired and exhausted the retry budget.');
                return null;
            }
        }
        $this->scheduleHeartbeat($job);
        return $job;
    }

    #[\Override]
    public function acknowledge(string $queueName, JobEnvelope $envelope): void
    {
        $this->transition(queue: $queueName, job: $envelope, action: 'completed');
    }

    #[\Override]
    public function fail(string $queueName, JobEnvelope $envelope, string $reason): void
    {
        $failed = $envelope->withFailed($envelope->failReason ?? $reason, $this->clock->now())->withStatus(JobStatus::DeadLetter);
        $this->transition(queue: $queueName, job: $failed, action: 'failed');
    }

    public function renew(string $queueName, JobEnvelope $envelope): void
    {
        $this->transition(queue: $queueName, job: $envelope, action: 'renew');
        $this->scheduleHeartbeat($envelope);
    }

    public function release(string $queueName, JobEnvelope $envelope): void
    {
        $this->transition(queue: $queueName, job: $envelope, action: 'release');
    }

    #[\Override]
    public function heartbeat(string $queueName, JobEnvelope $envelope): void
    {
        if ($this->options->heartbeat && hrtime(true) >= ($this->renewAfter[$envelope->id] ?? 0)) {
            $this->renew($queueName, $envelope);
        }
    }

    private function scheduleHeartbeat(JobEnvelope $job): void
    {
        if ($this->options->heartbeat) {
            $this->renewAfter[$job->id] = (int) hrtime(true) + intdiv($this->options->leaseSeconds * 1_000_000_000, 3);
        }
    }

    /** @param 'completed'|'failed'|'retry'|'renew'|'release' $action */
    private function transition(string $queue, JobEnvelope $job, string $action): void
    {
        $this->session->run(queue: $queue, work: function () use ($queue, $job, $action): void {
            $row = $this->lock($queue, $job->id->value);
            if ($this->alreadySettled($row['state'] ?? null, $action)) {
                return;
            }
            if ($row === null || $row['batch_id'] !== $job->batchId) {
                throw OperationFailedException::staleLease($queue);
            }
            [$sql, $args] = $this->mutation($job, $action);
            $updated = $this->session->execute($sql . self::OWNER, [...$args, $queue, $job->id->value, $job->leaseReceipt]);
            if ($updated->rowCount() !== 1) {
                throw OperationFailedException::staleLease($queue);
            }
            if ($action === 'completed' || $action === 'failed') {
                $this->countBatch(queue: $queue, batch: $row['batch_id'], action: $action);
            } elseif ($action !== 'renew') {
                $this->session->notify($queue);
            }
        }, atomic: true);
    }

    private function alreadySettled(?string $state, string $action): bool
    {
        return match ($action) {
            'completed' => $state === null,
            'failed' => $state === null || $state === 'failed',
            default => false,
        };
    }

    /**
     * @param 'completed'|'failed'|'retry'|'renew'|'release' $action
     * @return array{string, list<int|string>}
     */
    private function mutation(JobEnvelope $job, string $action): array
    {
        return match ($action) {
            'completed' => ['DELETE FROM kc_queue_jobs', []],
            'failed' => ["UPDATE kc_queue_jobs SET state='failed',receipt=NULL,position=DEFAULT,payload=?", [$this->encode($job)]],
            'renew' => ["UPDATE kc_queue_jobs SET available_at=clock_timestamp()+CAST(? AS integer)*interval '1 second'", [$this->options->leaseSeconds]],
            'release' => ["UPDATE kc_queue_jobs SET state='waiting',receipt=NULL,deliveries=deliveries-1,available_at=clock_timestamp()", []],
            'retry' => [self::REQUEUE, [$this->encode($job), $job->priority->value, $job->delaySeconds]],
        };
    }

    private function quarantine(string $queue, string $id, string $receipt): void
    {
        $this->session->run(queue: $queue, work: function () use ($queue, $id, $receipt): void {
            $row = $this->lock($queue, $id);
            $changed = $this->session->execute("UPDATE kc_queue_jobs SET state='poison',receipt=NULL" . self::OWNER, [$queue, $id, $receipt]);
            if ($changed->rowCount() === 1) {
                $this->countBatch(queue: $queue, batch: $row['batch_id'] ?? null, action: 'failed');
            }
        }, atomic: true);
    }

    /** @return array<string, string|null>|null */
    private function lock(string $queue, string $id): ?array
    {
        return $this->session->rows('SELECT batch_id,state FROM kc_queue_jobs WHERE queue_name=? AND job_id=? FOR UPDATE', [$queue, $id])[0] ?? null;
    }

    /** @param 'completed'|'failed'|'cancelled'|'replay' $action */
    private function countBatch(string $queue, ?string $batch, string $action): void
    {
        if ($batch === null) {
            return;
        }
        $change = match ($action) {
            'completed' => 'completed=completed+1',
            'failed' => 'failed=failed+1',
            'cancelled' => 'cancelled=cancelled+1',
            'replay' => 'failed=failed-1',
        };
        $result = $this->session->execute('UPDATE kc_queue_batches SET ' . $change . ' WHERE queue_name=? AND batch_id=?', [$queue, $batch]);
        if ($result->rowCount() !== 1) {
            throw OperationFailedException::onQueue(operation: 'batch', queueName: $queue, previous: InconsistentBatchException::countsDoNotAddUp($batch));
        }
    }

    #[\Override]
    public function size(string $queueName): int
    {
        return $this->status($queueName)->pending;
    }

    #[\Override]
    public function flush(string $queueName): int
    {
        $sql = "WITH removed AS (DELETE FROM kc_queue_jobs WHERE queue_name=? AND state IN ('waiting','reserved') RETURNING state)
            SELECT count(*) AS n FROM removed WHERE state='waiting'";

        return $this->session->run($queueName, fn(): int => (int) $this->session->rows($sql, [$queueName])[0]['n']);
    }

    #[\Override]
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array
    {
        $sql = "SELECT job_id,payload,batch_id FROM kc_queue_jobs WHERE queue_name=?
            AND state IN ('waiting','reserved') AND available_at <= statement_timestamp()
            ORDER BY priority DESC,position LIMIT ? OFFSET ?";

        return $this->page(queue: $queueName, sql: $sql, limit: $limit, offset: $offset);
    }

    #[\Override]
    public function failed(string $queueName, int $limit = 50): array
    {
        $sql = "SELECT job_id,payload,batch_id FROM kc_queue_jobs WHERE queue_name=? AND state='failed'
            ORDER BY position DESC LIMIT ? OFFSET ?";

        return $this->page(queue: $queueName, sql: $sql, limit: $limit, offset: 0);
    }

    /** @return list<JobEnvelope> */
    private function page(string $queue, string $sql, int $limit, int $offset): array
    {
        if ($limit < 1) {
            throw InvalidConfigurationException::belowOne('limit');
        }
        if ($offset < 0) {
            throw InvalidConfigurationException::negative('offset');
        }
        $rows = $this->session->run($queue, fn() => $this->session->rows($sql, [$queue, $limit, $offset]));
        $jobs = [];
        foreach ($rows as $row) {
            try {
                $jobs[] = $this->decode($row);
            } catch (MalformedPayloadException) {
                // Only the owner of a reservation can quarantine a corrupt row.
            }
        }

        return $jobs;
    }

    #[\Override]
    public function find(string $queueName, string $jobId): ?JobEnvelope
    {
        $sql = "SELECT job_id,payload,batch_id FROM kc_queue_jobs WHERE queue_name=? AND job_id=? AND state IN ('waiting','reserved')";
        $row = $this->session->run($queueName, fn() => $this->session->rows($sql, [$queueName, $jobId])[0] ?? null);

        return $row === null ? null : $this->decode($row);
    }

    #[\Override]
    public function remove(string $queueName, string $jobId): bool
    {
        return $this->session->run(queue: $queueName, work: function () use ($queueName, $jobId): bool {
            $row = $this->session->rows("DELETE FROM kc_queue_jobs WHERE queue_name=? AND job_id=? AND state='waiting' RETURNING batch_id", [$queueName, $jobId])[0] ?? null;
            if ($row === null) {
                return false;
            }
            $this->countBatch(queue: $queueName, batch: $row['batch_id'], action: 'cancelled');
            return true;
        }, atomic: true);
    }

    #[\Override]
    public function move(string $jobId, string $fromQueue, string $toQueue): bool
    {
        return $this->session->run(queue: $fromQueue, work: function () use ($jobId, $fromQueue, $toQueue): bool {
            $row = $this->session->rows("SELECT job_id,batch_id,payload FROM kc_queue_jobs WHERE queue_name=? AND job_id=?
                AND state='waiting' AND batch_id IS NULL FOR UPDATE", [$fromQueue, $jobId])[0] ?? null;
            if ($row === null) {
                return false;
            }
            $payload = $this->encode($this->decode($row)->withQueue($toQueue));
            $this->session->execute('UPDATE kc_queue_jobs SET queue_name=?,payload=? WHERE queue_name=? AND job_id=?', [$toQueue, $payload, $fromQueue, $jobId]);
            $this->session->notify($toQueue);

            return true;
        }, atomic: true);
    }

    #[\Override]
    public function retryFailed(string $queueName, string $jobId): bool
    {
        return $this->session->run(queue: $queueName, work: function () use ($queueName, $jobId): bool {
            $row = $this->session->rows("SELECT job_id,batch_id,payload FROM kc_queue_jobs WHERE queue_name=? AND job_id=? AND state='failed' FOR UPDATE", [$queueName, $jobId])[0] ?? null;
            if ($row === null) {
                return false;
            }
            $job = $this->decode($row)->withFailureCleared();
            $this->session->execute(self::REQUEUE . ' WHERE queue_name=? AND job_id=?', [$this->encode($job), $job->priority->value, 0, $queueName, $jobId]);
            $this->countBatch(queue: $queueName, batch: $row['batch_id'], action: 'replay');
            $this->session->notify($queueName);

            return true;
        }, atomic: true);
    }

    #[\Override]
    public function status(string $queueName): QueueStatus
    {
        $sql = "SELECT count(*) FILTER (WHERE state='waiting') AS pending,
            count(*) FILTER (WHERE state='reserved') AS processing,
            count(*) FILTER (WHERE state IN ('failed','poison')) AS failed
            FROM kc_queue_jobs WHERE queue_name=?";
        $row = $this->session->run($queueName, fn() => $this->session->rows($sql, [$queueName])[0]);

        return new QueueStatus(
            name: $queueName,
            pending: (int) $row['pending'],
            capturedAt: $this->clock->now(),
            processing: (int) $row['processing'],
            failed: (int) $row['failed'],
        );
    }

    #[\Override]
    public function batch(string $queueName, string $batchId): ?BatchProgress
    {
        $sql = 'SELECT total,completed,failed,cancelled FROM kc_queue_batches WHERE queue_name=? AND batch_id=?';
        $row = $this->session->run($queueName, fn() => $this->session->rows($sql, [$queueName, $batchId])[0] ?? null);

        return $row === null ? null : new BatchProgress(
            id: $batchId,
            total: (int) $row['total'],
            completed: (int) $row['completed'],
            failed: (int) $row['failed'],
            cancelled: (int) $row['cancelled'],
        );
    }

    private function encode(JobEnvelope $job): string
    {
        return base64_encode($this->serializer->serialize($job->withLeaseReceipt(null)));
    }

    /** @param array<string, string|null> $row */
    private function decode(array $row): JobEnvelope
    {
        $bytes = base64_decode((string) $row['payload'], true);
        if ($bytes === false) {
            throw DecodeFailedException::jobDataNotBase64();
        }
        $job = $this->serializer->deserialize($bytes);
        if ($job->id->value !== $row['job_id'] || $job->batchId !== $row['batch_id']) {
            throw DecodeFailedException::ofAnotherRecord();
        }

        return $job->withLeaseReceipt(null);
    }
}
