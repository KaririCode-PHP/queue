<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §19.2, as the ecosystem settled it (contract analysis: Clock is
 * PSR-20, randomness is Random\Randomizer): code reads "now" only through an
 * injected Psr\Clock\ClockInterface and draws randomness only through a
 * Randomizer, so tests can control both. hrtime() stays allowed: durations,
 * deadlines and timers need a monotonic clock, which PSR-20 does not offer.
 */
#[CoversNothing]
final class ClockAndRandomnessConformanceTest extends TestCase
{
    private const array FORBIDDEN = [
        'wall-clock read' => '/(?<![\w>$:])(?:time|microtime|date|gmdate|strtotime|mktime)\s*\(/',
        'implicit now' => '/new\s+\\\\?DateTime(?:Immutable)?\(\s*(?:[\'"]now[\'"]\s*)?[,)]/',
        'raw randomness' => '/(?<![\w>$:])(?:random_bytes|random_int|mt_rand|rand|uniqid|lcg_value)\s*\(/',
    ];

    /** @return iterable<string, array{string}> */
    public static function sourceFiles(): iterable
    {
        $source = \dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            // The system clock is where "now" is allowed to come from
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && $file->getFilename() !== 'SystemClock.php') {
                yield substr($file->getPathname(), \strlen($source) + 1) => [$file->getPathname()];
            }
        }
    }

    #[DataProvider('sourceFiles')]
    #[Test]
    public function readsTimeAndRandomnessOnlyThroughInjectedServices(string $path): void
    {
        // Comments may name the functions; only code counts
        $code = '';
        foreach (\PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            if (!$token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        foreach (self::FORBIDDEN as $what => $pattern) {
            self::assertDoesNotMatchRegularExpression($pattern, $code, "{$what} in " . basename($path));
        }
    }
}
