<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Integration;

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Queue\Core\JobQueue;
use KaririCode\Queue\Provider\QueueServiceProvider;
use KaririCode\Queue\Tests\Fixture\ArrayContainer;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use KaririCode\Queue\Tests\Fixture\ScriptedHandler;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** recipe/queue.php against a real Redis: what another writer leaves there never becomes an object. */
#[CoversNothing]
#[Group('security')]
#[RequiresPhpExtension('redis')]
final class RecipeTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function onlyAJobThatTheApplicationSignedRuns(): void
    {
        $variables = ['REDIS_HOST' => (string) (getenv('REDIS_HOST') ?: '127.0.0.1'), 'REDIS_PORT' => (string) (getenv('REDIS_PORT') ?: 6379), 'QUEUE_NAME' => 'kc_recipe_' . bin2hex(random_bytes(4)), 'QUEUE_KEY' => str_repeat('k', 32)];
        $redis     = new \Redis();

        try {
            $redis->connect($variables['REDIS_HOST'], (int) $variables['REDIS_PORT'], 1.0);
        } catch (\RedisException $exception) {
            self::markTestSkipped('Redis is not reachable: ' . $exception->getMessage());
        }

        $ran   = new \ArrayObject();
        $queue = self::queue($variables);
        $queue->registerHandler(SampleJob::class, new ScriptedHandler(onHandle: static function () use ($ran): void {
            $ran->append(true);
        }));
        $stored = 'kc_queue:{' . $variables['QUEUE_NAME'] . '}:jobs';

        try {
            $queue->dispatch(new SampleJob());
            self::assertTrue($queue->processNext()?->success);

            $envelope = $queue->dispatch(new SampleJob());
            $signed   = $redis->hGet($stored, $envelope->id->value);
            self::assertIsString($signed);
            $unsigned = preg_replace('/[0-9a-f]{64}\.(?=\{)/', '', $signed, count: $signatures);
            self::assertSame(1, $signatures);
            $redis->hSet($stored, $envelope->id->value, $unsigned);
            $queue->processNext();

            self::assertCount(1, $ran, 'the job without a signature did not run');
        } finally {
            $keys = $redis->keys('kc_queue:{' . $variables['QUEUE_NAME'] . '}*');
            $redis->del(\is_array($keys) ? $keys : []);
        }
    }

    /** @param array<string, string> $variables */
    private static function queue(array $variables): JobQueue
    {
        /** @var \Closure(EnvironmentResolver): array{providers: non-empty-list<QueueServiceProvider>} $recipe */
        $recipe    = require \dirname(__DIR__, 2) . '/recipe/queue.php';
        $container = new ArrayContainer();
        $recipe(new class ($variables) implements EnvironmentResolver {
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
        })['providers'][0]->register($container);
        $queue = $container->get(JobQueue::class);
        self::assertInstanceOf(JobQueue::class, $queue);

        return $queue;
    }
}
