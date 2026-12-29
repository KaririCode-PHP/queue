<?php

declare(strict_types=1);

namespace KaririCode\Queue\Integration;

use KaririCode\Queue\Contract\Job;
use KaririCode\Queue\Exception\DecodeFailedException;

/**
 * Carry an immutable ORM event, including its original JSON, across queue retries.
 *
 * Preconditions: trusted producer, public eventId, eventType, tenantId and
 * correlationId string properties. The event ID is unique within the outbox.
 * Thread-safety: immutable.
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Integration\OutboxJob;
 *
 * $payload = json_encode([
 *     'eventId' => 'ev-1', 'eventType' => 'order.paid',
 *     'tenantId' => 'shop', 'correlationId' => 'order-881',
 * ]);
 * $job = new OutboxJob('ev-1', 'order.paid', $payload);
 *
 * assert($job->context() === ['tenant_id' => 'shop', 'correlation_id' => 'order-881']);
 * ```
 *
 * References: ADR-022, SPEC-001 §11.
 *
 * @see https://github.com/KaririCode-PHP/orm
 * @api
 */
final readonly class OutboxJob implements Job
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $payload,
    ) {}

    /** @return array{tenant_id: string, correlation_id: string} */
    public function context(): array
    {
        try {
            /** @var mixed $data */
            $data = json_decode($this->payload, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw DecodeFailedException::notJson($error);
        }
        if (!$data instanceof \stdClass) {
            throw DecodeFailedException::notAnObject();
        }
        $fields = get_object_vars($data);
        if (self::required($fields, 'eventId') !== $this->eventId || self::required($fields, 'eventType') !== $this->eventType) {
            throw DecodeFailedException::jobNotAllowed();
        }

        return [
            'tenant_id' => self::required($fields, 'tenantId'),
            'correlation_id' => self::required($fields, 'correlationId'),
        ];
    }

    /** @param array<array-key, mixed> $fields */
    private static function required(array $fields, string $field): string
    {
        /** @var mixed $value */
        $value = $fields[$field] ?? null;
        if (!\is_string($value) || trim($value) === '') {
            throw DecodeFailedException::fieldNotString($field);
        }

        return $value;
    }
}
