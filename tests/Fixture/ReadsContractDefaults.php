<?php

declare(strict_types=1);

namespace KaririCode\Queue\Tests\Fixture;

use KaririCode\Queue\Contract\QueueDriver;

/** The default values of the optional arguments of pop(), peek() and failed(), as declared by a class. */
trait ReadsContractDefaults
{
    /**
     * @param class-string $class
     * @return array<string, list<mixed>>
     */
    private static function optionalArguments(string $class = QueueDriver::class): array
    {
        $defaults = [];

        foreach (['pop', 'peek', 'failed'] as $method) {
            foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $defaults[$method][] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
            }
        }

        return $defaults;
    }
}
