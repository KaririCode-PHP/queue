<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Spec V4.3.3 §17, criterion C3: types whose code writes, publishes events or
 * metrics, schedules work, blocks or touches process state say so in a
 * "Side effects:" paragraph of their docblock. So do contract interfaces that
 * declare operations, because their implementations must honour it (as the
 * ports of kariricode/contract do). Pure types are not forced to restate it.
 *
 * Criterion C5: a type that an accepted ADR discusses references that ADR.
 */
#[CoversNothing]
final class DocumentationConformanceTest extends TestCase
{
    private const array EFFECTS = [
        'store' => '/\$this->redis->|->(?:push|pushBatch|acknowledge|fail|release|flush)\(|->(?:set|setex|del|eval|multi|exec|zAdd|lPush|rPush)\(/',
        'events' => '/->dispatch\(|->on(?:Job|Worker|Queue)\w*\(|->emit\(|\$this->events\b/',
        'metrics' => '/->(?:increment|gauge|recordLatency)\(/',
        'log' => '/\berror_log\(|->log\(|fwrite\(\s*STDERR/',
        'process' => '/\bpcntl_(?!strsignal\b)\w+\(|\bposix_kill\(|\busleep\(|(?<![\w>:$])sleep\(|Fiber::suspend\(|new\s+\\\\?Fiber\(/',
        'loop' => '/\$this->loop->(?:delay|defer|repeat|onReadable|onWritable|onSignal|queue|run|stop)\(|->(?:delay|defer|repeat)\(\s*[\$\d]/',
        'streams' => '/\bstream_select\(|\bfopen\(|\bfwrite\(|\bfread\(/',
        'swoole' => '/\\\\?Swoole\\\\/',
    ];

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
    public function typesWithSideEffectsSayWhichOnes(string $path): void
    {
        $source = (string) file_get_contents($path);
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            if (!$token->is([\T_COMMENT, \T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        $port = str_contains($path, '/Contract/')
            && preg_match('/^\s*interface\s/m', $code) === 1
            && preg_match('/\bfunction\s+\w+\s*\(/', $code) === 1;
        $effects = array_keys(array_filter(self::EFFECTS, static fn(string $pattern): bool => preg_match($pattern, $code) === 1));

        if (!$port && $effects === []) {
            $this->addToAssertionCount(1);

            return;
        }

        self::assertMatchesRegularExpression(
            '/\/\*\*(?:(?!\*\/).)*Side effects:(?:(?!\*\/).)*\*\/\s*(?:#\[[^\]]*\]\s*)*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s/s',
            $source,
            basename($path) . ' needs a "Side effects:" paragraph (' . ($port ? 'contract' : implode(', ', $effects)) . ')',
        );
    }

    #[DataProvider('sourceFiles')]
    #[Test]
    public function typesCitedByAnAdrReferenceIt(string $path): void
    {
        $name = basename($path, '.php');
        $adrs = glob(\dirname(__DIR__, 2) . '/docs/adr/ADR-*.md') ?: [];
        $citing = [];

        foreach ($adrs as $adr) {
            $text = (string) file_get_contents($adr);

            // A superseded decision no longer governs the code
            if (preg_match('/(?:##\s*Status:|\*\*Status:\*\*)\s*Superseded/i', $text) === 1) {
                continue;
            }

            if (preg_match('/\b' . preg_quote($name, '/') . '\b/', $text) === 1 && preg_match('/^# (ADR-\d+)/', $text, $id) === 1) {
                $citing[] = $id[1];
            }
        }

        $source = (string) file_get_contents($path);
        preg_match('/\/\*\*(?:(?!\*\/).)*\*\/(?=\s*(?:#\[[^\]]*\]\s*)*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s)/s', $source, $doc);
        $missing = array_values(array_filter($citing, static fn(string $id): bool => !str_contains($doc[0] ?? '', $id)));

        self::assertSame([], $missing, "{$name} is discussed by these ADRs but does not reference them (§17, C5)");
    }

    /**
     * Criterion C2: contract interfaces with operations and classes with
     * mutable state state their non-obvious preconditions and their
     * thread-safety.
     */
    #[DataProvider('sourceFiles')]
    #[Test]
    public function statefulTypesStatePreconditionsAndThreadSafety(string $path): void
    {
        $relative = substr($path, \strlen(\dirname(__DIR__, 2) . '/src') + 1, -4);
        /** @var class-string $type */
        $type = 'KaririCode\\Queue\\' . str_replace('/', '\\', $relative);
        $reflection = new \ReflectionClass($type);
        $doc = (string) $reflection->getDocComment();

        $port = $reflection->isInterface() && str_contains($path, '/Contract/') && $reflection->getMethods() !== [];
        $stateful = !$reflection->isInterface() && !$reflection->isEnum() && !$reflection->isTrait() && !$reflection->isReadOnly()
            && array_filter(
                $reflection->getProperties(),
                static fn(\ReflectionProperty $property): bool => $property->getDeclaringClass()->getName() === $type
                    && !$property->isStatic() && !$property->isReadOnly(),
            ) !== [];

        if ((!$port && !$stateful) || $reflection->isSubclassOf(\Throwable::class) || str_contains($doc, '@internal')) {
            $this->addToAssertionCount(1);

            return;
        }

        self::assertStringContainsString('Preconditions:', $doc, "{$type}: state its non-obvious preconditions (§17, C2)");
        self::assertStringContainsString('Thread-safety:', $doc, "{$type}: state its thread-safety (§17, C2)");
    }
}
