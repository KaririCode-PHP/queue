<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\Queue\Contract\Inbox;
use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Contract\JobHandler;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Exception\DecodeFailedException;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PermanentFailureException;
use KaririCode\Queue\ValueObject\InboxKey;

/**
 * Apply the effect of a relayed event once per tenant, consumer and event type.
 *
 * Preconditions: the effect and Inbox use the same database transaction.
 * Authenticate tenant identity before producing the event.
 * Thread-safety: give each concurrent transaction its own connection.
 * Side effects: one inbox receipt and its effect, or neither on rollback.
 * Example:
 *
 *     $queue->registerHandler(OutboxJob::class, $consumer);
 *
 * References: ADR-022, SPEC-001 §11.
 *
 * @see https://www.enterpriseintegrationpatterns.com/patterns/messaging/IdempotentReceiver.html
 * @api
 */
final readonly class OutboxConsumer implements JobHandler
{
    /** @param array<string, \Closure(OutboxJob): void> $effects */
    public function __construct(private Inbox $inbox, private string $consumer, private array $effects)
    {
        if (trim($consumer) === '' || $effects === []) {
            throw InvalidConfigurationException::blank('outbox consumer or effects');
        }
    }

    #[\Override]
    public function handle(Job $job, JobEnvelope $envelope): void
    {
        try {
            if (!$job instanceof OutboxJob) {
                throw DecodeFailedException::jobNotAllowed();
            }
            $effect = $this->effects[$job->eventType] ?? throw DecodeFailedException::jobNotAllowed();
            $context = $job->context();
            if (($envelope->context['tenant_id'] ?? null) !== $context['tenant_id']
                || ($envelope->context['correlation_id'] ?? null) !== $context['correlation_id']) {
                throw DecodeFailedException::jobNotAllowed();
            }
        } catch (DecodeFailedException $error) {
            throw PermanentFailureException::ofJob($envelope->id->value, $error);
        }

        $key = new InboxKey(tenantId: $context['tenant_id'], consumer: $this->consumer, operation: $job->eventType, businessId: $job->eventId);
        $this->inbox->once($key, static function () use ($effect, $job): void {
            $effect($job);
        });
    }
}
