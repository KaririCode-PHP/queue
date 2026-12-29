<?php

declare(strict_types=1);

namespace KaririCode\Queue\Contract;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Exception\MalformedPayloadException;
use KaririCode\Queue\Exception\SerializerMisuseException;

/**
 * Serializes and deserializes job envelopes for transport.
 *
 * Preconditions: deserialize() reads storage, which may have been tampered
 * with: implementations build only allowed classes and throw
 * MalformedPayloadException (Protocol) rather than return a partial
 * envelope; serialize() throws SerializerMisuseException for a job it cannot
 * encode.
 *
 * Thread-safety: stateless; one instance can serve any number of drivers.
 *
 * Side effects: none: serialize() and deserialize() only transform data.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Contract\Job;
 * use KaririCode\Queue\Contract\JobSerializer;
 * use KaririCode\Queue\Core\Driver\MemoryDriver;
 * use KaririCode\Queue\Core\JobEnvelope;
 * use KaririCode\Queue\Core\JobQueue;
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 *
 * final readonly class SendInvoice implements Job
 * {
 *     public function __construct(public int $invoiceId) {}
 * }
 *
 * function roundTrip(JobSerializer $serializer, JobEnvelope $envelope): JobEnvelope
 * {
 *     $payload = $serializer->serialize($envelope);   // the string a driver stores
 *
 *     return $serializer->deserialize($payload);
 * }
 *
 * $envelope = (new JobQueue(new MemoryDriver()))->dispatch(new SendInvoice(42));
 * $restored = roundTrip(new JsonJobSerializer([SendInvoice::class]), $envelope);
 *
 * assert($restored->id->equals($envelope->id) && $restored->job->invoiceId === 42);
 * ```
 *
 * References: ADR-010 (Payload Integrity for Serialized Jobs).
 *
 * @see https://cwe.mitre.org/data/definitions/502.html
 *
 * @since 4.0.0
 *
 * @api
 */
interface JobSerializer
{
    public function serialize(JobEnvelope $envelope): string;

    public function deserialize(string $payload): JobEnvelope;
}
