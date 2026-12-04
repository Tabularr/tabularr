<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;
use PHPUnit\Framework\TestCase;

/** The descriptor is a value that carries what its module declared, unchanged. */
final class ConnectionTypeDescriptorTest extends TestCase
{
    public function testItCarriesEveryFieldAsDeclared(): void
    {
        $descriptor = new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off);

        self::assertSame('fakeserver', $descriptor->type);
        self::assertSame(ConnectionRole::MediaServer, $descriptor->role);
        self::assertSame('FakeServer', $descriptor->label);
        self::assertSame(9100, $descriptor->defaultPort);
        self::assertNull($descriptor->logo);
        self::assertSame(ScanRequests::Off, $descriptor->scanRequestsDefault);
        self::assertNull($descriptor->libraryKind);
    }

    /** A media manager names the kind of media its connection serves. */
    public function testAMediaManagerCarriesItsLibraryKind(): void
    {
        $descriptor = new ConnectionTypeDescriptor('fakemanager', ConnectionRole::MediaManager, 'FakeManager', 9101, null, ScanRequests::All, MediaKind::Series);

        self::assertSame(MediaKind::Series, $descriptor->libraryKind);
    }

    public function testItDefaultsToRequiringAnApiKeyAndUsingTheLabelAsItsHeaderTag(): void
    {
        $descriptor = new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off);

        self::assertSame(ApiKeyUse::Required, $descriptor->apiKeyUse);
        self::assertNull($descriptor->headerTag);
    }

    public function testItHoldsNoService(): void
    {
        $reflection = new \ReflectionClass(ConnectionTypeDescriptor::class);

        self::assertTrue($reflection->isReadOnly());
        self::assertTrue($reflection->isFinal());
        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertTrue(
                $type->isBuiltin() || enum_exists($type->getName()) || self::isPlainValue($type->getName()),
                $property->getName() . ' is a ' . $type->getName() . ', and a descriptor holds only values.',
            );
        }
    }

    public function testAutoTagRuleTimingDefaultsToWritesAndCanBelongToRefreshes(): void
    {
        $writes = new ConnectionTypeDescriptor('fake', ConnectionRole::MediaManager, 'Fake', 9100, null, ScanRequests::Off);
        $refreshes = new ConnectionTypeDescriptor('fake', ConnectionRole::MediaManager, 'Fake', 9100, null, ScanRequests::Off, autoTagRulesOnWrite: false);

        self::assertTrue($writes->autoTagRulesOnWrite);
        self::assertFalse($refreshes->autoTagRulesOnWrite);
    }

    /** A type that declares no scan fields counts in titles and has the default weights. */
    public function testItDefaultsItsScanUnitAndWeights(): void
    {
        $descriptor = new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off);

        self::assertSame('titles', $descriptor->scanUnit);
        self::assertEquals(new ConnectionScanWeights(), $descriptor->scanWeights);
    }

    public function testItCarriesTheScanFieldsAsDeclared(): void
    {
        $weights = new ConnectionScanWeights(plainScan: 1, update: 2, deepUpdate: 3, rereadMediaInfo: 4, baseline: 5);
        $descriptor = new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off, scanUnit: 'libraries', scanWeights: $weights);

        self::assertSame('libraries', $descriptor->scanUnit);
        self::assertSame($weights, $descriptor->scanWeights);
    }

    /** A final readonly class whose every property is a builtin type is a value too. */
    private static function isPlainValue(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }
        $reflection = new \ReflectionClass($class);
        if (!$reflection->isFinal() || !$reflection->isReadOnly()) {
            return false;
        }
        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            if (!$type instanceof \ReflectionNamedType || !$type->isBuiltin()) {
                return false;
            }
        }

        return true;
    }
}
