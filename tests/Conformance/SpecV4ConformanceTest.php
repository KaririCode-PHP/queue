<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Core\JobResult;
use KaririCode\Queue\Core\QueueStatus;
use KaririCode\Queue\ValueObject\QueueConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Structural checks from KaririCode Specification V4.0 / ARFA 1.3.
 */
final class SpecV4ConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** Optional integrations: namespace prefix => package that must be suggested. */
    private const array OPTIONAL = [
        'KaririCode\\EventLoop\\' => 'kariricode/eventloop',
        'KaririCode\\Async\\' => 'kariricode/async',
        'Psr\\EventDispatcher\\' => 'psr/event-dispatcher',
    ];

    /** @return iterable<string, array{string}> */
    public static function sourceFiles(): iterable
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                yield substr($file->getPathname(), strlen(self::ROOT . '/src/')) => [$file->getPathname()];
            }
        }
    }

    #[DataProvider('sourceFiles')]
    public function testDeclaresStrictTypes(string $path): void
    {
        self::assertStringContainsString('declare(strict_types=1);', (string) file_get_contents($path));
    }

    #[DataProvider('sourceFiles')]
    public function testSectionMarkersAreSeventyTwoCharacters(string $path): void
    {
        foreach (file($path) ?: [] as $number => $line) {
            $line = trim($line);

            if (str_starts_with($line, '// ──') && str_ends_with($line, '─')) {
                self::assertSame(72, mb_strlen($line), 'line ' . ($number + 1));
            }
        }

        $this->addToAssertionCount(1);
    }

    #[DataProvider('sourceFiles')]
    public function testHasNoArraySerializationMethods(string $path): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/function\s+(toArray|fromArray|jsonSerialize)\s*\(/',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('sourceFiles')]
    public function testHasNoCallableTypedProperties(string $path): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/(private|protected|public)\s+(readonly\s+)?\??callable\s+\$/',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('sourceFiles')]
    public function testRaisesExceptionsThroughSemanticFactories(string $path): void
    {
        if (str_contains($path, '/Exception/')) {
            $this->addToAssertionCount(1);

            return;
        }

        self::assertDoesNotMatchRegularExpression(
            '/new\s+\\\\?[\w\\\\]*Exception\s*\(/',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('sourceFiles')]
    public function testDocblocksAvoidBoilerplateSummaries(string $path): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/\*\s+(Gets the |Represents a |Executes the \w+ operation)/',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('sourceFiles')]
    public function testDocblocksCarryNoFileLevelMetadataTags(string $path): void
    {
        self::assertDoesNotMatchRegularExpression(
            '/^\s*\*\s@(package|author|license)\b/m',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('sourceFiles')]
    public function testReadonlyClassesDoNotRepeatReadonlyOnMembers(string $path): void
    {
        $source = (string) file_get_contents($path);

        if (preg_match('/^(final |abstract )*readonly class/m', $source) !== 1) {
            $this->addToAssertionCount(1);

            return;
        }

        self::assertDoesNotMatchRegularExpression('/\b(public|protected|private) readonly /', $source);
    }


    public function testErrorCodesStayInsideTheQueueRangeAndAreUnique(): void
    {
        $codes = [];

        foreach (glob(self::ROOT . '/src/Exception/*.php') ?: [] as $file) {
            preg_match_all('/new \w+\(.*?,\s*(\d{4})\s*[,)]/s', (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $code) {
                $codes[] = (int) $code;
            }
        }

        self::assertNotEmpty($codes);
        self::assertSame(array_unique($codes), $codes, 'duplicate error code');

        foreach ($codes as $code) {
            self::assertGreaterThanOrEqual(4000, $code);
            self::assertLessThanOrEqual(4099, $code);
        }
    }

    public function testValueObjectsAreReadonly(): void
    {
        foreach ([JobEnvelope::class, JobIdentifier::class, JobResult::class, QueueStatus::class, QueueConfiguration::class] as $class) {
            self::assertTrue((new \ReflectionClass($class))->isReadOnly(), $class);
        }
    }

    public function testComposerDeclaresArfaConformance(): void
    {
        $composer = $this->composer();

        self::assertSame(1, $composer['extra']['arfa']['level'] ?? null);
        self::assertSame('1.3', $composer['extra']['arfa']['version'] ?? null);
    }

    public function testRuntimeRequiresAsyncPrimitivesTheContractAndPsrClockOnly(): void
    {
        self::assertSame(['php', 'kariricode/async-primitives', 'kariricode/contract', 'psr/clock'], array_keys($this->composer()['require']));
    }

    public function testOptionalIntegrationsAreDeclaredAsSuggestions(): void
    {
        $suggest = $this->composer()['suggest'] ?? [];

        foreach (self::sourceFiles() as [$path]) {
            preg_match_all('/^use\s+([^;\s]+);/m', (string) file_get_contents($path), $imports);

            foreach ($imports[1] as $import) {
                foreach (self::OPTIONAL as $prefix => $package) {
                    if (str_starts_with($import, $prefix)) {
                        self::assertArrayHasKey($package, $suggest, "{$import} used by {$path}");
                    }
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function composer(): array
    {
        return json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
