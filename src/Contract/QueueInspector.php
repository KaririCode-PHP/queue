<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\BatchProgress;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\Exception\InvalidConfigurationException;

/**
 * Read and administer what a queue store holds: waiting jobs, dead letters,
 * per-queue counts and batch progress.
 *
 * Tools that only inspect — dashboards, admin commands — depend on this
 * port alone; every QueueDriver provides it.
 *
 * Preconditions: limit is at least 1 and offset at least 0
 * (InvalidConfigurationException, 4001, otherwise). remove() and move() act
 * only on waiting or delayed jobs, since a job in flight belongs to its
 * worker, and move() refuses batch jobs, whose progress is counted in their
 * own queue. Every result is a snapshot: jobs keep moving while you read.
 *
 * Thread-safety: each write is one atomic step in the store, so workers and
 * inspectors never see half a move; a page from peek() or failed() can still
 * be stale by the time it is used.
 *
 * Side effects: remove(), move() and retryFailed() change the store, and
 * remove() and retryFailed() update batch progress; the other methods only
 * read.
 *
 * Example:
 *
 *     $waiting = $inspector->peek('emails', limit: 20);
 *     foreach ($inspector->failed('emails') as $deadLetter) {
 *         $inspector->retryFailed('emails', $deadLetter->id->value);
 *     }
 *
 * References: ADR-014 (Inspection and Batch Progress in the Driver).
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/DeadLetterChannel.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface QueueInspector
{
    /**
     * Waiting jobs in the order pop() would take them; delayed jobs excluded.
     *
     * @return list<JobEnvelope>
     */
    public function peek(string $queueName, int $limit = 50, int $offset = 0): array;

    /**
     * A waiting, delayed or in-flight job, or null when the queue no longer holds it.
     */
    public function find(string $queueName, string $jobId): ?JobEnvelope;

    /**
     * Remove a waiting or delayed job — a batch job counts as cancelled; false when there was none to remove.
     */
    public function remove(string $queueName, string $jobId): bool;

    /**
     * Move a waiting or delayed job, keeping its ID and place in line; false when absent, in flight or in a batch.
     */
    public function move(string $jobId, string $fromQueue, string $toQueue): bool;

    /**
     * Dead-lettered jobs, most recent first.
     *
     * @return list<JobEnvelope>
     */
    public function failed(string $queueName, int $limit = 50): array;

    /**
     * Put a dead-lettered job back in line with its attempts and failure cleared; false when it is not there.
     */
    public function retryFailed(string $queueName, string $jobId): bool;

    public function status(string $queueName): QueueStatus;

    public function batch(string $queueName, string $batchId): ?BatchProgress;
}
