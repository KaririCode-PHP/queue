<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Exception\JobException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobIdentifierTest extends TestCase
{
    public function testGeneratedIdentifiersAreRfc9562Version7(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                (JobIdentifier::at(new \DateTimeImmutable()))->value,
            );
        }
    }

    public function testTheTimestampPrefixIsTheCurrentUnixTimeInMilliseconds(): void
    {
        $before = (int) floor(microtime(true) * 1000);
        $id = (JobIdentifier::at(new \DateTimeImmutable()))->value;
        $after = (int) floor(microtime(true) * 1000);

        $timestamp = hexdec(str_replace('-', '', substr($id, 0, 13)));

        self::assertGreaterThanOrEqual($before, $timestamp);
        self::assertLessThanOrEqual($after, $timestamp);
    }

    public function testIdentifiersFromDifferentMillisecondsSortByCreation(): void
    {
        $time = new \DateTimeImmutable('2026-10-01 12:00:00.000000');
        $first = JobIdentifier::at($time)->value;
        $second = JobIdentifier::at($time->modify('+2 milliseconds'))->value;

        self::assertLessThan(0, strcmp($first, $second));
    }

    public function testGivenUuidsAreNormalisedToLowercase(): void
    {
        self::assertSame(
            '0192f3a4-7b1c-7def-8a12-3456789abcde',
            (new JobIdentifier('0192F3A4-7B1C-7DEF-8A12-3456789ABCDE'))->value,
        );
    }

    #[DataProvider('invalidIdentifiers')]
    public function testRejectsValuesThatAreNotUuids(string $value): void
    {
        $this->expectException(JobException::class);
        $this->expectExceptionCode(4024);

        new JobIdentifier($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'empty' => [''];
        yield 'free text' => ['job-1'];
        yield 'pre-4.0 format (no version bits)' => ['19a3f2c1-0b2d-4e5f-a6b7-c8d9e0f1a2b3' . 'x'];
        yield 'version 0' => ['0192f3a4-7b1c-0def-8a12-3456789abcde'];
        yield 'wrong variant' => ['0192f3a4-7b1c-7def-4a12-3456789abcde'];
    }

    public function testTheTimestampBitsAreTheGivenInstant(): void
    {
        $time = new \DateTimeImmutable('2026-10-01 12:00:00.123000+00:00');
        $id = JobIdentifier::at($time)->value;

        self::assertSame((int) floor((float) $time->format('U.u') * 1000), hexdec(str_replace('-', '', substr($id, 0, 13))));
        self::assertSame('7', $id[14], 'version 7');
    }
}
