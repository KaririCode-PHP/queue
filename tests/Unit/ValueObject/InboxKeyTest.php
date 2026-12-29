<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Unit\ValueObject;

use KaririCode\Queue\Exception\InvalidConfigurationException;
use KaririCode\Queue\ValueObject\InboxKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(InboxKey::class)]
final class InboxKeyTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function theTenantIsPartOfTheIdentityAndCannotBeBlank(): void
    {
        $key = new InboxKey('shop', 'orders', 'ship', 'box42');
        self::assertNotEquals($key, new InboxKey('store', 'orders', 'ship', 'box42'));
        $this->expectException(InvalidConfigurationException::class);
        new InboxKey(' ', 'orders', 'ship', 'box42');
    }
}
