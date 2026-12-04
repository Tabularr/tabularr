<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\ServiceVersionRefresh;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/**
 * A version refresh compares the dotted numbers a service reports, whatever build suffix
 * follows them, and the catalog refuses two declarations of one key.
 */
final class ServiceVersionRefreshTest extends TestCase
{
    /** @return iterable<string, array{string, string|null, bool}> */
    public static function versions(): iterable
    {
        yield 'Sonarr 5' => ['5.0.0.2742', '5.0.0.2742', true];
        yield 'Sonarr 4' => ['4.0.20.3012', '4.0.20.3012', false];
        yield 'exactly the minimum' => ['5.0', '5.0', true];
        yield 'a later major' => ['6.1', '6.1', true];
        yield 'Plex build suffix' => ['5.2.1.9685-d301f511a', '5.2.1.9685', true];
        yield 'a v prefix and spaces' => [' v5.1 ', '5.1', true];
        yield 'no number' => ['nightly', null, false];
        yield 'empty' => ['', null, false];
    }

    #[DataProvider('versions')]
    public function testItReadsTheLeadingNumbersAndComparesThemToTheMinimum(string $reported, ?string $numeric, bool $met): void
    {
        self::assertSame([$numeric, $met], [ServiceVersionRefresh::numeric($reported), self::declared('any')->isMetBy($reported)]);
    }

    public function testTheCatalogListsEveryTypesRefreshAndRefusesAKeyDeclaredTwice(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeone', ConnectionRole::MediaManager, 'Fake One', 1234, null, ScanRequests::Off, versionRefreshes: [self::declared('fake_details')]),
            new ConnectionTypeDescriptor('faketwo', ConnectionRole::MediaManager, 'Fake Two', 1235, null, ScanRequests::Off, versionRefreshes: [self::declared('fake_details')]),
        ];
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('fake_details');
            ConnectionTypes::install([FakeConnectionModule::class]);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testAMinimumThatIsNotDottedNumbersIsRefused(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeone', ConnectionRole::MediaManager, 'Fake One', 1234, null, ScanRequests::Off, versionRefreshes: [
                new ServiceVersionRefresh('v5', new OwedRefresh('fake_details', 'scan-and-update', [], 'Details', 'Shows the details.', OwedRefreshCost::Light)),
            ]),
        ];
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('not dotted numbers');
            ConnectionTypes::install([FakeConnectionModule::class]);
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testTheInstalledCatalogListsTheSonarrFiveRefresh(): void
    {
        $keys = array_map(static fn(OwedRefresh $refresh): string => $refresh->key, ConnectionTypes::versionOwedRefreshes());

        self::assertContains('sonarr_5_series_details', $keys);
        self::assertSame(array_values(array_unique($keys)), $keys);
    }

    private static function declared(string $key): ServiceVersionRefresh
    {
        return new ServiceVersionRefresh('5.0', new OwedRefresh($key, 'scan-and-update', [], 'Details', 'Shows the details.', OwedRefreshCost::Light));
    }
}
