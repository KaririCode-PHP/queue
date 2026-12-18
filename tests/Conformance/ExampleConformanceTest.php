<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §17, criterion C4: every public class and interface shows a
 * concrete example. Public means not an exception, enum, trait, abstract base
 * or @internal type. The example must parse, and every class it imports must
 * exist, so a rename cannot leave a stale example behind.
 */
#[CoversNothing]
final class ExampleConformanceTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function publicTypes(): iterable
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
            $reflection = new \ReflectionClass($type);

            if ($reflection->isEnum() || $reflection->isTrait() || ($reflection->isAbstract() && !$reflection->isInterface())
                || $reflection->isSubclassOf(\Throwable::class) || str_contains((string) $reflection->getDocComment(), '@internal')) {
                continue;
            }

            yield $relative => [$type];
        }
    }

    /** @param class-string $type */
    #[DataProvider('publicTypes')]
    #[Test]
    public function everyPublicTypeShowsAnExampleThatStillCompiles(string $type): void
    {
        $code = self::example((string) (new \ReflectionClass($type))->getDocComment());
        self::assertNotSame('', $code, "{$type}: add an \"Example:\" section (§17, C4)");

        $file = (string) tempnam(sys_get_temp_dir(), 'example');
        file_put_contents($file, "<?php\n" . $code . "\n");
        exec(escapeshellarg(\PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);
        unlink($file);
        self::assertSame(0, $status, "{$type}: the example does not parse: " . implode(' ', $output));

        preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+\w+)?;/m', $code, $imports);
        foreach ($imports[1] as $imported) {
            self::assertTrue(
                class_exists($imported) || interface_exists($imported) || enum_exists($imported) || trait_exists($imported),
                "{$type}: the example imports {$imported}, which does not exist",
            );
        }
    }

    /** The code of the first Example: (or Usage:) section, dedented. */
    private static function example(string $doc): string
    {
        $code = [];
        $inside = false;

        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $text = (string) preg_replace('/^\s*\/?\*+\/?\s?/', '', rtrim($line));

            if (preg_match('/^(Example|Usage):\s*$/', $text) === 1) {
                $inside = true;

                continue;
            }

            if (!$inside) {
                continue;
            }

            if (trim($text) === '') {
                $code[] = '';

                continue;
            }

            if (preg_match('/^\s{2,}/', $text) !== 1) {
                break;
            }

            $code[] = $text;
        }

        $lines = array_filter($code, static fn(string $line): bool => trim($line) !== '');
        $indent = $lines === [] ? 0 : min(array_map(static fn(string $line): int => \strlen($line) - \strlen(ltrim($line)), $lines));

        return trim(implode("\n", array_map(static fn(string $line): string => substr($line, $indent), $code)));
    }
}
