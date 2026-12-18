<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 antipatterns: no Manager/Helper/Util types (a specific noun
 * instead) and no getters without hooks (a property hook, public readonly or
 * private(set) instead). Methods that a built-in PHP interface requires, such
 * as getIterator(), are exempt.
 */
#[CoversNothing]
final class NamingConformanceTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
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

            yield $relative => [$type];
        }
    }

    /** @param class-string $type */
    #[DataProvider('declaredTypes')]
    #[Test]
    public function typeNameIsASpecificNoun(string $type): void
    {
        $short = substr($type, (int) strrpos($type, '\\') + 1);

        self::assertDoesNotMatchRegularExpression('/(Manager|Helper|Utils?)$/', $short);
    }

    /** @param class-string $type */
    #[DataProvider('declaredTypes')]
    #[Test]
    public function declaresNoGetterMethods(string $type): void
    {
        $reflection = new \ReflectionClass($type);
        $required = [];

        foreach ($reflection->getInterfaces() as $interface) {
            if ($interface->isInternal()) {
                foreach ($interface->getMethods() as $method) {
                    $required[] = $method->getName();
                }
            }
        }

        $getters = [];

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $type
                && $method->getNumberOfRequiredParameters() === 0
                && preg_match('/^get[A-Z]/', $method->getName()) === 1
                && !\in_array($method->getName(), $required, true)) {
                $getters[] = $method->getName();
            }
        }

        self::assertSame([], $getters, "{$type}: use a property hook, public readonly or private(set)");
    }

    /** @param class-string $type */
    #[DataProvider('declaredTypes')]
    #[Test]
    public function declaresNoTrivialAccessors(string $type): void
    {
        $reflection = new \ReflectionClass($type);
        $file = $reflection->getFileName();
        self::assertIsString($file);
        $lines = file($file) ?: [];
        $accessors = [];

        $required = [];

        foreach ($reflection->getInterfaces() as $interface) {
            if ($interface->isInternal()) {
                foreach ($interface->getMethods() as $requiredMethod) {
                    $required[] = $requiredMethod->getName();
                }
            }
        }

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            // Boolean queries keep their sanctioned prefixes (§8.1); built-in protocols and magic methods are fixed by PHP
            if ($method->getDeclaringClass()->getName() !== $type || $method->isAbstract() || $method->getNumberOfParameters() > 0
                || preg_match('/^(is|has|can|should|was|needs)[A-Z]/', $name) === 1
                || str_starts_with($name, '__') || \in_array($name, $required, true)) {
                continue;
            }

            $body = implode('', \array_slice($lines, (int) $method->getStartLine(), (int) $method->getEndLine() - (int) $method->getStartLine()));

            // A body that only hands out a field is a getter without a hook
            if (preg_match('/^\s*\{\s*return \$this->\w+;\s*\}\s*$/', $body) === 1) {
                $accessors[] = $method->getName();
            }
        }

        self::assertSame([], $accessors, "{$type}: expose the field as public readonly, private(set) or a hooked property");
    }
}
