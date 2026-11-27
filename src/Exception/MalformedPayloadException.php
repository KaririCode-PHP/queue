<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Protocol;

/**
 * A stored payload could not be decoded or failed its integrity check.
 *
 * Family: Protocol (Spec V4.3.3 §8.4). Built by SerializationException::decodeFailed(), SerializationException::signatureMismatch().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider), ADR-014 (Inspection and Batch Progress in the Driver).
 *
 * @since 4.0.0
 */
final class MalformedPayloadException extends SerializationException implements Protocol {}
