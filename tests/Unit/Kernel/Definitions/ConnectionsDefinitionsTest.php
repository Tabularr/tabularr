<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel\Definitions;

use App\Connections\Registry\ConnectionPort;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeServer\FakeServerConnectionTester;
use Tests\Support\Connections\FakeServer\FakeServerModule;

/** The module list names each adapter's module once, and the registries collect the services of the installed modules. */
final class ConnectionsDefinitionsTest extends TestCase
{
    public function testEveryModuleDeclaresATypeAndIsListedOnce(): void
    {
        foreach (ConnectionsDefinitions::MODULES as $module) {
            self::assertNotSame([], $module::descriptors(), $module);
        }
        self::assertSame(ConnectionsDefinitions::MODULES, array_values(array_unique(ConnectionsDefinitions::MODULES)));
    }

    /** A module installed beside the shipped ones reaches the registries, which is how a test adds a type. */
    public function testServicesImplementingReadsTheInstalledModules(): void
    {
        $container = self::createStub(Container::class);
        $container->method('get')->willReturnCallback(static fn(string $id): object => class_exists($id) ? (new \ReflectionClass($id))->newInstanceWithoutConstructor() : new \stdClass());

        $shipped = ConnectionsDefinitions::servicesImplementing($container, ConnectionTester::class);
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeServerModule::class]);
        try {
            $testers = ConnectionsDefinitions::servicesImplementing($container, ConnectionTester::class);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }

        self::assertCount(count($shipped) + 1, $testers);
        self::assertInstanceOf(FakeServerConnectionTester::class, end($testers));
    }

    public function testKeyedByTypeRefusesATypeTwoServicesServe(): void
    {
        $first = new \ArrayObject(['a', 'b']);
        $second = new \stdClass();

        self::assertSame(['a' => $first, 'b' => $first], ConnectionsDefinitions::keyedByType([$first], static fn(object $service): array => ['a', 'b']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The connection type "b" is served by both ArrayObject and stdClass.');
        ConnectionsDefinitions::keyedByType([$first, $second], static fn(object $service): array => $service === $first ? ['a', 'b'] : ['b']);
    }

    /** Every type has a tester, and every port service serves only the types of the module that lists it. */
    public function testEveryTypeIsTestedAndEveryServiceServesItsOwnModulesTypes(): void
    {
        $tested = [];
        foreach (ConnectionsDefinitions::MODULES as $module) {
            $types = array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, $module::descriptors());
            foreach ($module::services() as $service) {
                if (!is_a($service, ConnectionPort::class, true)) {
                    continue;
                }
                $served = (new \ReflectionClass($service))->newInstanceWithoutConstructor()->types();
                self::assertSame([], array_diff($served, $types), $service);
                if (is_a($service, ConnectionTester::class, true)) {
                    $tested = [...$tested, ...$served];
                }
            }
        }
        sort($tested);
        $all = array_map(static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type, ConnectionTypes::all());
        sort($all);

        self::assertSame($all, $tested);
    }

    public function testItDefinesOnlyClassesOfTheConnectionsNamespace(): void
    {
        $keys = array_keys(ConnectionsDefinitions::definitions());

        self::assertNotSame([], $keys);
        foreach ($keys as $key) {
            self::assertStringStartsWith('App\Connections\\', $key);
        }
    }
}
