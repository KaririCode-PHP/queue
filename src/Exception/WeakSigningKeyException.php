<?php

declare(strict_types=1);

namespace KaririCode\Queue\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: WeakSigningKeyException ───────────────────────────────
// A signing key shorter than the minimum (code 4043).
// ─────────────────────────────────────────────────────────────────────

/**
 * The key given to SignedJobSerializer is shorter than the minimum. The
 * application configures the key (E-076); the lengths are typed data.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-019): a kariricode/contract Configuration failure, code QU_4043
 * (QuCode::WeakSigningKey). Its private constructor fixes the code; each
 * named constructor states one rule. It implements
 * SerializerMisuseException, so a catch of that name takes it with the
 * other failures of its block.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\Serializer\JsonJobSerializer;
 * use KaririCode\Queue\Core\Serializer\SignedJobSerializer;
 * use KaririCode\Queue\Exception\WeakSigningKeyException;
 *
 * try {
 *     new SignedJobSerializer(new JsonJobSerializer(), key: 'short');
 * } catch (WeakSigningKeyException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->length === 5 && $refused->minimum === 32);
 * ```
 *
 * References: ADR-010; NIST SP 800-107 (HMAC key length); KaririCode
 * Specification 4.8.1 §8.4; ADR-012, ADR-019.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
final class WeakSigningKeyException extends ConfigurationException implements SerializerMisuseException
{
    /** The length of the key given, in bytes. */
    public private(set) int $length = 0;

    /** The fewest bytes a key may hold. */
    public private(set) int $minimum = 0;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: QuCode::WeakSigningKey, message: $message);
    }

    public static function belowMinimum(int $length, int $minimum): self
    {
        $failure = new self('The signing key holds fewer than ' . $minimum . ' bytes.');
        $failure->length = $length;
        $failure->minimum = $minimum;

        return $failure;
    }
}
