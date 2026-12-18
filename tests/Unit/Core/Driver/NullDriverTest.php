<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\Core\Driver;

use KaririCode\Queue\Core\Driver\NullDriver;
use KaririCode\Queue\Core\JobEnvelope;
use KaririCode\Queue\Core\JobIdentifier;
use KaririCode\Queue\Enum\DriverCapability;
use KaririCode\Queue\Tests\Fixture\ReadsContractDefaults;
use KaririCode\Queue\Tests\Fixture\SampleJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(NullDriver::class)]
final class NullDriverTest extends TestCase
{
    use ReadsContractDefaults;

    #[Test]
    public function countsWhatItAcceptsAndKeepsNothing(): void
    {
        $driver = new NullDriver();
        $envelope = self::envelope();

        $driver->push('q', $envelope);
        $driver->pushBatch('q', [self::envelope(), self::envelope()]);
        $driver->acknowledge('q', $envelope);
        $driver->fail('q', $envelope, 'boom');

        self::assertSame(3, $driver->pushCount);
        self::assertNull($driver->pop('q'));
        self::assertSame([0, 0], [$driver->size('q'), $driver->flush('q')]);
        self::assertSame([[], [], null, null], [$driver->peek('q'), $driver->failed('q'), $driver->find('q', $envelope->id->value), $driver->batch('q', 'b-1')]);
        self::assertFalse($driver->remove('q', $envelope->id->value));
        self::assertFalse($driver->move($envelope->id->value, 'q', 'other'));
        self::assertFalse($driver->retryFailed('q', $envelope->id->value));
        self::assertTrue($driver->status('q')->isEmpty());
    }

    #[Test]
    public function supportsNothingAndNamesItself(): void
    {
        $driver = new NullDriver();

        self::assertSame([], array_values(array_filter(DriverCapability::cases(), $driver->supports(...))));
        self::assertSame('null', $driver->name);
    }

    #[Test]
    public function optionalArgumentsKeepTheContractsDefaults(): void
    {
        $driver = new NullDriver();

        self::assertSame(self::optionalArguments(), self::optionalArguments(NullDriver::class));
        self::assertNull($driver->pop('q'));
        self::assertSame([], $driver->peek('q'));
        self::assertSame([], $driver->failed('q'));
    }

    private static function envelope(): JobEnvelope
    {
        $now = new \DateTimeImmutable();

        return new JobEnvelope(job: new SampleJob(), id: JobIdentifier::at($now), createdAt: $now);
    }
}
