<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobIdentifierSequence;
use KaririCode\Queue\Exception\UnprocessableJobException;
use PHPUnit\Framework\TestCase;

final class JobIdentifierSequenceTest extends TestCase
{
    public function testIdentifiersFromOneMillisecondFollowIssueOrder(): void
    {
        $sequence = new JobIdentifierSequence();
        $now = self::at('1759320000.123');
        $ids = [];
        for ($i = 0; $i < 70_000; ++$i) { // crosses the counter's 16-bit boundary at least once
            $ids[] = (string) $sequence->next($now);
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);

        self::assertSame($ids, $sorted);
        self::assertCount(70_000, array_unique($ids));
        self::assertSame(\sprintf('%012x', 1_759_320_000_123), str_replace('-', '', substr($ids[0], 0, 13)));
    }

    public function testAClockThatStepsBackKeepsTheLatestMillisecond(): void
    {
        $sequence = new JobIdentifierSequence();
        $later = (string) $sequence->next(self::at('1759320000.050'));
        $earlier = (string) $sequence->next(self::at('1759320000.010'));

        self::assertGreaterThan(0, strcmp($earlier, $later), 'issued second, sorts second');
        self::assertSame(substr($later, 0, 13), substr($earlier, 0, 13), 'still on the latest millisecond');
    }

    public function testAnInstantBeforeTheEpochIsRefused(): void
    {
        $this->expectException(UnprocessableJobException::class);

        (new JobIdentifierSequence())->next(new \DateTimeImmutable('1969-12-31 23:59:59'));
    }

    private static function at(string $unixWithMilliseconds): \DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('U.v', $unixWithMilliseconds);
        self::assertInstanceOf(\DateTimeImmutable::class, $time);

        return $time;
    }
}
