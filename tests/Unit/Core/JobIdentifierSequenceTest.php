<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobIdentifierSequence;
use KaririCode\Queue\Exception\InvalidInputException;
use KaririCode\Queue\Tests\Fixture\FixedEngine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;

#[CoversClass(JobIdentifierSequence::class)]
final class JobIdentifierSequenceTest extends TestCase
{
    #[Test]
    public function identifiersFromOneMillisecondFollowIssueOrder(): void
    {
        $sequence = new JobIdentifierSequence();
        $now = self::at('1759320000.123');
        $ids = [];
        for ($i = 0; $i < 70_000; ++$i) { // crosses the counter's 16-bit boundary at least once
            $ids[] = $sequence->next($now)->value;
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);

        // A PHPUnit diff of 70,000 moved rows can outlive the workload itself.
        self::assertTrue($ids === $sorted, 'all 70,000 identifiers must already be ordered');
        self::assertCount(70_000, array_unique($ids));
        self::assertSame(\sprintf('%012x', 1_759_320_000_123), str_replace('-', '', substr($ids[0], 0, 13)));
    }

    #[Test]
    public function aClockThatStepsBackKeepsTheLatestMillisecond(): void
    {
        $sequence = new JobIdentifierSequence();
        $later = $sequence->next(self::at('1759320000.050'))->value;
        $earlier = $sequence->next(self::at('1759320000.010'))->value;

        self::assertGreaterThan(0, strcmp($earlier, $later), 'issued second, sorts second');
        self::assertSame(substr($later, 0, 13), substr($earlier, 0, 13), 'still on the latest millisecond');
    }

    #[Test]
    public function anInstantBeforeTheEpochIsRefused(): void
    {
        $this->expectException(InvalidInputException::class);

        (new JobIdentifierSequence())->next(new \DateTimeImmutable('1969-12-31 23:59:59'));
    }

    #[Test]
    public function theCounterAndTheRandomTailSitWhereMethodOnePutsThem(): void
    {
        // Seed draw: 0xEFCDAB8967452301 masked to 41 bits = 0x18967452301; tail draws: 0xFFFFFFFF, then 0x67452301
        $sequence = new JobIdentifierSequence(new Randomizer(new FixedEngine(["\x01\x23\x45\x67\x89\xab\xcd\xef", "\xff\xff\xff\xff\x00\x00\x00\x00"])));
        $now = new \DateTimeImmutable('2026-11-27 12:00:00.000+00:00');

        // unix_ts_ms | ver 7 + counter bits 41-30 | var 10 + counter bits 29-16 | counter bits 15-0 + 32 random bits
        self::assertSame('01a21ce0-6e00-7625-a745-2301ffffffff', $sequence->next($now)->value);
        self::assertSame('01a21ce0-6e00-7625-a745-230267452301', $sequence->next($now)->value, 'the counter goes up by one');
    }

    private static function at(string $unixWithMilliseconds): \DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('U.v', $unixWithMilliseconds);
        self::assertInstanceOf(\DateTimeImmutable::class, $time);

        return $time;
    }
}
