<?php

declare(strict_types=1);

namespace KaririCode\Queue\Core;

use KaririCode\Queue\Exception\InvalidInputException;
use Random\Randomizer;

/**
 * Issues UUIDv7 job IDs that increase in the order they are issued, even
 * within one millisecond, so a store that orders ties by ID (Redis does)
 * keeps first in, first out.
 *
 * It follows RFC 9562, §6.2, Method 1: a 42-bit counter after the timestamp
 * (rand_a and the top 30 bits of rand_b), seeded with 41 random bits on each
 * new millisecond (its leftmost bit stays 0 to guard against rollover) and
 * raised by one per ID; the last 32 bits are random per ID. When the clock
 * steps back, the sequence stays on the latest millisecond it used and keeps
 * counting, so the order survives an NTP correction. Overflowing the counter
 * would take 2^41 IDs within one millisecond or one clock regression; the ID
 * would then fail validation instead of breaking the order silently.
 *
 * Preconditions: instants from 1970 on; an earlier one yields an invalid
 * identifier (InvalidInputException, 4024).
 *
 * Thread-safety: one sequence per producer. next() never suspends, so fibers
 * may share it; separate processes or JobQueue instances each keep their own
 * order, and their IDs within one millisecond interleave arbitrarily.
 *
 * Side effects: next() advances the sequence and draws from its randomizer.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Queue\Core\JobIdentifierSequence;
 *
 * $ids = new JobIdentifierSequence();
 * $now = new DateTimeImmutable('2026-03-01 12:00:00');
 *
 * $first = $ids->next($now);
 * $second = $ids->next($now);   // the same millisecond still sorts after
 *
 * assert(strcmp($second->value, $first->value) > 0);
 * ```
 *
 * References: ADR-015 (Monotonic Identifiers); RFC 9562, §6.2.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9562#section-6.2
 *
 * @since 4.0.0
 *
 * @api
 */
final class JobIdentifierSequence
{
    private const int COUNTER_SEED_MAX = (1 << 41) - 1;

    private int $lastMs = PHP_INT_MIN;

    private int $counter = 0;

    public function __construct(
        private readonly Randomizer $randomizer = new Randomizer(),
    ) {}

    public function next(\DateTimeImmutable $time): JobIdentifier
    {
        $ms = (int) $time->format('U') * 1000 + (int) $time->format('v');
        if ($ms > $this->lastMs) {
            $this->lastMs = $ms;
            $this->counter = $this->randomizer->getInt(0, self::COUNTER_SEED_MAX);
        } else {
            ++$this->counter; // same millisecond, or the clock stepped back
        }

        return new JobIdentifier(\sprintf(
            '%08x-%04x-7%03x-%04x-%04x%08x',
            $this->lastMs >> 16,
            $this->lastMs & 0xFFFF,
            $this->counter >> 30,
            0x8000 | (($this->counter >> 16) & 0x3FFF),
            $this->counter & 0xFFFF,
            $this->randomizer->getInt(0, 0xFFFFFFFF),
        ));
    }
}
