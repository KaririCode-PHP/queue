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
 *     $payload = $serializer->serialize($envelope);   // the string the driver stores
 *     $restored = $serializer->deserialize($payload); // the same envelope back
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
