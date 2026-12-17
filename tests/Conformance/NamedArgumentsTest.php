<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Named arguments (KaririCode Specification §30), measured over src/: a
 * method call, a static call or `new` with three or more arguments names
 * every one of them; a spread is left aside. The parser is the one kcode
 * installs with the toolchain.
 */
#[CoversNothing]
final class NamedArgumentsTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../src';

    /**
     * Calls that stay positional, by file and method: phpredis is an
     * extension whose stubs and releases do not agree on the names of its
     * parameters, and the suite runs without it; a positional call binds
     * by order in each version.
     */
    private const array POSITIONAL = ['Core/Driver/RedisDriver.php' => ['lRange', 'zRange', 'hSet', 'zAdd', 'eval', 'hIncrBy']];

    /** The calls §30 reaches; a function call is left to the style of the function. */
    private const array CALLS = [Node\Expr\MethodCall::class, Node\Expr\NullsafeMethodCall::class, Node\Expr\StaticCall::class, Node\Expr\New_::class];

    #[Test]
    public function callsWithThreeOrMoreArgumentsNameThem(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $positional = [];

        foreach (self::files() as $relative => $file) {
            $calls = (new NodeFinder())->findInstanceOf($parser->parse((string) file_get_contents($file)) ?? [], Node\Expr\CallLike::class);

            foreach ($calls as $call) {
                if (!in_array(needle: $call::class, haystack: self::CALLS, strict: true) || $call->isFirstClassCallable() || self::positional($relative, $call)) {
                    continue;
                }

                $arguments = array_filter($call->getArgs(), static fn(Node\Arg $argument): bool => !$argument->unpack);

                if (count($arguments) >= 3 && array_filter($arguments, static fn(Node\Arg $argument): bool => $argument->name === null) !== []) {
                    $positional[] = $relative . ':' . $call->getStartLine();
                }
            }
        }

        self::assertSame([], $positional, '§30: name the arguments of every call with three or more');
    }

    private static function positional(string $relative, Node\Expr\CallLike $call): bool
    {
        $name = match (true) {
            $call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier => $call->name->toString(),
            $call instanceof Node\Expr\New_ && $call->class instanceof Node\Name => 'new ' . $call->class->getLast(),
            default => null,
        };

        return $name !== null && in_array(needle: $name, haystack: self::POSITIONAL[$relative] ?? [], strict: true);
    }

    /**
     * @return array<string, string> the PHP files of src/, by path relative to it
     */
    private static function files(): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen(self::SOURCE) + 1))] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }
}
