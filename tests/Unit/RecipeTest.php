<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit;

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\Exception\PushFailedException;
use KaririCode\Queue\Exception\WeakSigningKeyException;
use KaririCode\Queue\Integration\Console\QueueWorkCommand;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\Tests\Fixture\ArrayContainer;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** recipe/queue.php, which kcli add queue copies to config/packages/queue.php. */
#[CoversClass(InvalidConfigurationException::class)]
final class RecipeTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>}> */
    public static function ports(): iterable
    {
        yield 'not set'      => [[]];
        yield 'empty'        => [['REDIS_PORT' => '']];
        yield 'the first'    => [['REDIS_PORT' => '1']];
        yield 'the last'     => [['REDIS_PORT' => '65535']];
        yield 'another host' => [['REDIS_HOST' => 'redis', 'REDIS_PORT' => '6380']];
    }

    /** @return iterable<string, array{string}> */
    public static function wrongPorts(): iterable
    {
        foreach (['many', '6379abc', '0', '-1', '65536', '6379.5'] as $port) {
            yield $port => [$port];
        }
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('ports')]
    public function aPortIsAcceptedWithoutAServer(array $variables): void
    {
        $recipe = self::recipe($variables);

        self::assertInstanceOf(QueueServiceProvider::class, $recipe['providers'][0]);
        self::assertSame([QueueWorkCommand::class], $recipe['commands']);
    }

    #[Test]
    #[DataProvider('wrongPorts')]
    public function anotherValueStopsTheApplicationAndIsNotRepeated(string $port): void
    {
        $this->expectExceptionObject(InvalidConfigurationException::notAPort('REDIS_PORT'));

        self::recipe(['REDIS_PORT' => $port]);
    }

    #[Test]
    #[RequiresPhpExtension('redis')]
    public function aHandlerIsRegisteredWithTheServerAway(): void
    {
        $container = new ArrayContainer();
        $provider  = self::recipe(['REDIS_PORT' => '1', 'QUEUE_KEY' => str_repeat('k', 32)])['providers'][0];
        self::assertInstanceOf(QueueServiceProvider::class, $provider);
        $provider->register($container);

        $queue = $container->get(JobQueue::class);
        self::assertInstanceOf(JobQueue::class, $queue);
        $queue->registerHandler(SampleJob::class, new ScriptedHandler());

        $this->expectException(PushFailedException::class);
        $queue->dispatch(new SampleJob());
    }

    /** @return iterable<string, array{array<string, string>, class-string<\Throwable>}> */
    public static function weakKeys(): iterable
    {
        yield 'not set'          => [[], InvalidConfigurationException::class];
        yield 'empty'            => [['QUEUE_KEY' => ''], InvalidConfigurationException::class];
        yield 'less than 32 bytes' => [['QUEUE_KEY' => str_repeat('k', 31)], WeakSigningKeyException::class];
    }

    /**
     * @param array<string, string> $variables
     * @param class-string<\Throwable> $refusal
     */
    #[Test]
    #[DataProvider('weakKeys')]
    #[RequiresPhpExtension('redis')]
    #[Group('fail-closed')]
    public function theQueueDoesNotWorkWithoutAKey(array $variables, string $refusal): void
    {
        $container = new ArrayContainer();
        $provider  = self::recipe($variables)['providers'][0];
        self::assertInstanceOf(QueueServiceProvider::class, $provider);
        $provider->register($container);

        $this->expectException($refusal);
        $container->get(JobQueue::class);
    }

    /**
     * @param array<string, string> $variables
     *
     * @return array{providers: non-empty-list<object>, commands: list<class-string>}
     */
    private static function recipe(array $variables): array
    {
        /** @var \Closure(EnvironmentResolver): array{providers: non-empty-list<object>, commands: list<class-string>} $recipe */
        $recipe = require \dirname(__DIR__, 2) . '/recipe/queue.php';

        return $recipe(new class ($variables) implements EnvironmentResolver {
            /** @param array<string, string> $variables */
            public function __construct(private array $variables) {}

            #[\Override]
            public function get(string $name): ?string
            {
                return $this->variables[$name] ?? null;
            }

            #[\Override]
            public function has(string $name): bool
            {
                return isset($this->variables[$name]);
            }
        });
    }
}
