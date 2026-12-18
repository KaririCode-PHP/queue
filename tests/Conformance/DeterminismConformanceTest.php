<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §19.2: time and randomness cross injectable boundaries. Source
 * code reads "now" through a PSR-20 clock, measures intervals with hrtime()
 * (monotonic), and draws randomness from Random\Randomizer or random_bytes();
 * wall-clock floats and non-cryptographic generators do not appear.
 */
#[CoversNothing]
final class DeterminismConformanceTest extends TestCase
{
    private const string FORBIDDEN = '/(?<![\w>:$])(microtime|time|date|mt_rand|rand|lcg_value|uniqid)\s*\(/';

    /** @return iterable<string, array{string}> */
    public static function sourceFiles(): iterable
    {
        $source = \dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                yield substr($file->getPathname(), \strlen($source) + 1) => [$file->getPathname()];
            }
        }
    }

    #[DataProvider('sourceFiles')]
    #[Test]
    public function readsNoWallClockFloatAndNoWeakRandomness(string $path): void
    {
        // comments may name the functions; only code counts
        $code = '';
        foreach (\PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            if (!$token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        self::assertDoesNotMatchRegularExpression(self::FORBIDDEN, $code);
    }
}
