<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

/**
 * Marker interface for dispatchable jobs.
 *
 * Concrete job classes carry the payload data as constructor
 * properties. The job handler is resolved by the job's FQCN.
 *
 * Unlike Laravel (which couples handler logic into the job via
 * handle()), KaririCode separates the message (Job) from the
 * handler (JobHandler), following Symfony Messenger's proven
 * pattern with cleaner PHP 8.4 typing.
 *
 * Preconditions: a job carries data only, and that data must survive the
 * configured JobSerializer — no closures, resources or open connections;
 * handlers are found by the job's class name.
 *
 * Thread-safety: make it immutable (a readonly class), so the same instance
 * can be serialized and handled anywhere.
 *
 * Side effects: none; work happens in its JobHandler.
 *
 * References: ADR-004 (Middleware Pipeline over Stamp and Trait Patterns);
 * ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobQueue;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * $queue = new JobQueue(new MemoryDriver());
 * $envelope = $queue->dispatch(new SendInvoice(42));
 *
 * assert($envelope->job->invoiceId === 42);
 * ```
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/CommandMessage.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface Job {}
