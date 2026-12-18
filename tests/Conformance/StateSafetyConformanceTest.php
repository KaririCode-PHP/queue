<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §12 (E-029): no mutable static or global state, which leaks
 * across requests and coroutines on persistent runtimes. PHP static
 * properties cannot be readonly, so every one of them is mutable; static
 * variables inside functions are the same hazard.
 */
#[CoversNothing]
final class StateSafetyConformanceTest extends TestCase
{
    /** @return iterable<string, array{class-string, string}> */
    public static function declaredTypes(): iterable
    {
        $source = \dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($source) + 1, -4);
            /** @var class-string $type */
            $type = 'KaririCode\\Queue\\' . str_replace('/', '\\', $relative);

            yield $relative => [$type, $file->getPathname()];
        }
    }

    /** @param class-string $type */
    #[DataProvider('declaredTypes')]
    #[Test]
    public function declaresNoStaticProperties(string $type, string $path): void
    {
        $static = array_map(
            static fn(\ReflectionProperty $property): string => $property->getName(),
            array_filter(
                (new \ReflectionClass($type))->getProperties(\ReflectionProperty::IS_STATIC),
                static fn(\ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === $type,
            ),
        );

        self::assertSame([], array_values($static), "{$type}: keep state on an instance");
    }

    /** @param class-string $type */
    #[DataProvider('declaredTypes')]
    #[Test]
    public function declaresNoStaticVariables(string $type, string $path): void
    {
        self::assertDoesNotMatchRegularExpression('/^\s*static\s+\$\w+/m', (string) file_get_contents($path), "{$type}: static variable");
    }
}
