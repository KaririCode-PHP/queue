<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core;

use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Exception\InvalidInputException;
use KaririCode\Queue\Tests\Fixture\FixedEngine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;

#[CoversClass(JobIdentifier::class)]
final class JobIdentifierTest extends TestCase
{
    #[Test]
    public function equalityUsesTheWholeNormalizedValue(): void
    {
        $id = new JobIdentifier('01a21ce0-6e00-7625-a745-2301ffffffff');
        self::assertTrue($id->equals(new JobIdentifier(strtoupper($id->value))));
        self::assertFalse($id->equals(new JobIdentifier('01a21ce0-6e00-7625-a745-2301fffffffe')));
    }

    #[Test]
    public function generatedIdentifiersAreRfc9562Version7(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                (JobIdentifier::at(new \DateTimeImmutable()))->value,
            );
        }
    }

    #[Test]
    public function theTimestampPrefixIsTheCurrentUnixTimeInMilliseconds(): void
    {
        $before = (int) floor(microtime(true) * 1000);
        $id = (JobIdentifier::at(new \DateTimeImmutable()))->value;
        $after = (int) floor(microtime(true) * 1000);

        $timestamp = hexdec(str_replace('-', '', substr($id, 0, 13)));

        self::assertGreaterThanOrEqual($before, $timestamp);
        self::assertLessThanOrEqual($after, $timestamp);
    }

    #[Test]
    public function identifiersFromDifferentMillisecondsSortByCreation(): void
    {
        $time = new \DateTimeImmutable('2026-10-01 12:00:00.000000');
        $first = JobIdentifier::at($time)->value;
        $second = JobIdentifier::at($time->modify('+2 milliseconds'))->value;

        self::assertLessThan(0, strcmp($first, $second));
    }

    #[Test]
    public function givenUuidsAreNormalisedToLowercase(): void
    {
        self::assertSame(
            '0192f3a4-7b1c-7def-8a12-3456789abcde',
            (new JobIdentifier('0192F3A4-7B1C-7DEF-8A12-3456789ABCDE'))->value,
        );
    }

    #[DataProvider('invalidIdentifiers')]
    #[Test]
    public function rejectsValuesThatAreNotUuids(string $value): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionCode(4024);

        new JobIdentifier($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'empty' => [''];
        yield 'free text' => ['job-1'];
        yield 'pre-4.0 format (no version bits)' => ['19a3f2c1-0b2d-4e5f-a6b7-c8d9e0f1a2b3' . 'x'];
        yield 'a line break at the end' => ["0192f3a4-7b1c-7def-8a12-3456789abcde\n"];
        yield 'version 0' => ['0192f3a4-7b1c-0def-8a12-3456789abcde'];
        yield 'wrong variant' => ['0192f3a4-7b1c-7def-4a12-3456789abcde'];
    }

    #[Test]
    public function theTimestampBitsAreTheGivenInstant(): void
    {
        $time = new \DateTimeImmutable('2026-10-01 12:00:00.123000+00:00');
        $id = JobIdentifier::at($time)->value;

        self::assertSame((int) floor((float) $time->format('U.u') * 1000), hexdec(str_replace('-', '', substr($id, 0, 13))));
        self::assertSame('7', $id[14], 'version 7');
    }

    #[Test]
    public function theRandomBitsSitWhereRfc9562PutsThem(): void
    {
        $at = new \DateTimeImmutable('2026-11-27 12:00:00.000+00:00');
        $odd = JobIdentifier::at($at, new Randomizer(new FixedEngine(["\x01\x23\x45\x67\x89\xab\xcd\xef"])));
        $even = JobIdentifier::at($at, new Randomizer(new FixedEngine(["\x01\x22\x44\x67\x89\xab\xcd\xef"])));

        // unix_ts_ms | ver 7 + 12 bits of bytes 0-1 | var 10 + 6 bits of byte 2, byte 3 | bytes 4-9;
        // odd and even random bits show that no version or variant bit leaks into them, nor out
        self::assertSame('01a21ce0-6e00-7123-8567-89abcdef0123', $odd->value);
        self::assertSame('01a21ce0-6e00-7122-8467-89abcdef0122', $even->value);
    }
}
