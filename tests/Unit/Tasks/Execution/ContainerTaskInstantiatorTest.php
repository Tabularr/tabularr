<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\ContainerTaskInstantiator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

final class ContainerTaskInstantiatorTest extends TestCase
{
    public function testInstantiateDelegatesToContainer(): void
    {
        $expected = new stdClass();

        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())
            ->method('get')
            ->with(stdClass::class)
            ->willReturn($expected);

        $instantiator = new ContainerTaskInstantiator($container);

        $result = $instantiator->instantiate(stdClass::class);

        $this->assertSame($expected, $result);
    }

    public function testInstantiateReturnsContainerResultAsIs(): void
    {
        $obj = new class {
            public string $name = 'test';
        };

        $container = self::createStub(ContainerInterface::class);
        $container->method('get')->willReturn($obj);

        $instantiator = new ContainerTaskInstantiator($container);

        /** @phpstan-ignore argument.type */
        $result = $instantiator->instantiate('SomeClass');

        $this->assertSame($obj, $result);
    }
}
