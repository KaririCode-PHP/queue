<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Queue\Exception\QuCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * QuCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-012).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function quCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(QuCode::class);

        self::assertSame('QU', $table->prefix);
        self::assertSame([4000, 4099], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $rows = array_values(array_filter(
            file(self::REGISTRY, FILE_IGNORE_NEW_LINES) ?: [],
            static fn(string $line): bool => str_contains($line, '| kariricode/queue |'),
        ));

        self::assertCount(1, $rows, 'one block for kariricode/queue');
        self::assertMatchesRegularExpression('/\A\| 4000–4099 \| QU \| kariricode\/queue \| (released|claimed) \|/u', $rows[0]);
    }

    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'configuration' => [4000, 4009],
            'drivers' => [4010, 4019],
            'jobs and dispatch input' => [4020, 4029],
            'workers' => [4030, 4039],
            'serialization' => [4040, 4049],
        ];

        foreach (QuCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
