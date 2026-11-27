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
 * References: ADR-004 (Middleware Pipeline over Stamp/Trait Patterns);
 * ADR-011 (Complexity Budgets and Parameter Objects).
 *
 * Example:
 *
 *     use KaririCode\Queue\Contract\Job;
 *
 *     final readonly class SendInvoice implements Job
 *     {
 *         public function __construct(public int $invoiceId) {}
 *     }
 *
 * @since 4.0.0
 */
interface Job {}
