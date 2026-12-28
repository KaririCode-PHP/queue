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
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Inbox;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobIdentifier;
 * use KaririCode\Queue\Integration\OutboxConsumer;
 * use KaririCode\Queue\Integration\OutboxJob;
 * use KaririCode\Queue\ValueObject\InboxKey;
 *
 * $inbox = new class implements Inbox {
 *     public array $keys = [];
 *     public function once(InboxKey $key, Closure $effect): bool
 *     {
 *         $this->keys[] = $key;
 *         $effect();
 *         return true;
 *     }
 * };
 * $payload = json_encode([
 *     'eventId' => 'ev-1', 'eventType' => 'order.paid',
 *     'tenantId' => 'shop', 'correlationId' => 'order-881',
 * ]);
 * $job = new OutboxJob('ev-1', 'order.paid', $payload);
 *
 * $paid = [];
 * $consumer = new OutboxConsumer($inbox, 'billing', [
 *     'order.paid' => function (OutboxJob $job) use (&$paid): void { $paid[] = $job->eventId; },
 * ]);
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 * $envelope = new JobEnvelope($job, JobIdentifier::at($now), $now, context: $job->context());
 * $consumer->handle($job, $envelope);
 *
 * assert($paid === ['ev-1'] && $inbox->keys[0]->businessId === 'ev-1');
 * ```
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
