<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract 2.11 exception families (Spec V4.3.3 §8.4): every exception the
 * package can throw implements exactly one family; abstract bases implement
 * none, so a subclass never inherits a second one.
 */
final class ExceptionFamilyConformanceTest extends TestCase
{
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    /** @return iterable<string, array{class-string}> */
    public static function exceptionClasses(): iterable
    {
        $source = \dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), 'Exception.php')) {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($source) + 1, -4);
            /** @var class-string $class */
            $class = 'KaririCode\\Queue\\' . str_replace('/', '\\', $relative);

            yield $relative => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('exceptionClasses')]
    public function testEachThrowableExceptionHasExactlyOneFamily(string $class): void
    {
        $reflection = new \ReflectionClass($class);
        $families = array_values(array_filter(
            self::FAMILIES,
            static fn(string $family): bool => $reflection->implementsInterface($family),
        ));

        if ($reflection->isAbstract()) {
            self::assertSame([], $families, "{$class} is abstract: its subclasses carry the family");

            return;
        }

        self::assertCount(1, $families, $class . ': ' . implode(', ', $families));
    }
}
