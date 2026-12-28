<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\Queue\Exception\InvalidIdentifierException;
use KaririCode\Queue\Exception\InvalidInputException;
use Random\Randomizer;

/**
 * Job identifier in RFC 9562 UUID format; generated IDs are version 7.
 *
 * A UUIDv7 starts with a 48-bit Unix timestamp in milliseconds, so IDs
 * generated in different milliseconds sort by creation time. Within one
 * millisecond the order is random (the optional monotonic counter of
 * RFC 9562 §6.2 is not used).
 *
 * Any RFC 9562 UUID is accepted when an ID is given (versions 1–8, variant
 * 10xx) and stored in lowercase; anything else raises
 * InvalidIdentifierException::notUuid() (4024).
 *
 * at() fills everything after the millisecond at random, so IDs from one
 * millisecond sort arbitrarily; JobQueue issues its IDs through a
 * JobIdentifierSequence instead, which keeps dispatch order.
 *
 * Preconditions: the constructor accepts any RFC 9562 UUID, in either case,
 * and keeps it in lowercase in $value; anything else throws
 * InvalidInputException (4024).
 *
 * Thread-safety: immutable.
 *
 * Side effects: at() reads the randomizer it is given; nothing else.
 *
 * References: ADR-012 (Exceptions, the QU Code Block 4000–4099 and the
 * Service Provider); ADR-013 (The Driver Owns the Clock); ADR-015 (Monotonic
 * Identifiers).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\JobIdentifier;
 *
 * $id = JobIdentifier::at(new DateTimeImmutable('2026-03-01 12:00:00'));   // a new UUIDv7
 * $known = new JobIdentifier('01920F3E-5A4B-7C3D-9E8F-0A1B2C3D4E5F');
 *
 * assert($id->value[14] === '7');
 * assert($known->value === '01920f3e-5a4b-7c3d-9e8f-0a1b2c3d4e5f');   // kept in lowercase
 * ```
 *
 * @see https://www.rfc-editor.org/rfc/rfc9562
 *
 * @since 4.0.0
 *
 * @api
 */
final readonly class JobIdentifier
{
    private const string PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    public string $value;

    /** An existing identifier; a new one comes from at(). */
    public function __construct(string $value)
    {
        $normalized = strtolower($value);

        if (preg_match(self::PATTERN, $normalized) !== 1) {
            throw InvalidIdentifierException::notUuid($value);
        }

        $this->value = $normalized;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * A version-7 identifier for $time: its first 48 bits are $time in Unix
     * milliseconds, so identifiers sort by creation time (RFC 9562 §5.7).
     */
    public static function at(\DateTimeImmutable $time, Randomizer $randomizer = new Randomizer()): self
    {
        return new self(self::generate(self::milliseconds($time), $randomizer->getBytes(10)));
    }

    private static function milliseconds(\DateTimeImmutable $time): int
    {
        // Integer arithmetic: going through a float loses the last millisecond for distant instants
        return (int) $time->format('U') * 1000 + (int) $time->format('v');
    }

    private static function generate(int $milliseconds, string $random): string
    {
        $timestamp = str_pad(dechex($milliseconds), 12, '0', \STR_PAD_LEFT);
        $versionAndRandA = 0x7000 | (((\ord($random[0]) << 8) | \ord($random[1])) & 0x0FFF);
        $variantByte = 0x80 | (\ord($random[2]) & 0x3F);
        $hex = $timestamp . sprintf('%04x%02x', $versionAndRandA, $variantByte) . bin2hex(substr($random, 3));

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
