<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The serializer cannot work as set up: a job it cannot encode, a signing
 * key that is too short.
 *
 * Family: Configuration (Spec V4.3.3 §8.4). Built by SerializationException::encodeFailed(), SerializationException::weakSigningKey().
 *
 * References: ADR-012 (Contract Exception Families and Service Provider).
 *
 * @since 4.0.0
 */
final class SerializerMisuseException extends SerializationException implements Configuration {}
