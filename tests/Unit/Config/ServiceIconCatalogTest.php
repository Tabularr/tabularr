<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Web\Presenters\ServiceMark;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/**
 * A connection type's mark comes from its descriptor, and a type that names no icon shows
 * the generic letter mark, so a new type needs no SVG.
 */
final class ServiceIconCatalogTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    /**
     * The four marks of services that are no connection type, and one mark per catalog type
     * that names an icon. `ConnectionTypeInventoryTest` writes out today's connection marks.
     */
    public function testTheCatalogHoldsTheOtherMarksAndOneMarkPerTypeWithAnIcon(): void
    {
        $expected = [
            'mediainfo' => ['logo' => 'mediainfo', 'title' => 'MediaInfo metadata'],
            'servarr' => ['logo' => 'servarr', 'title' => 'Media manager metadata'],
            'mkvtoolnix' => ['logo' => 'mkvtoolnix', 'title' => 'MKVToolNix'],
            'ffprobe' => ['logo' => 'ffmpeg', 'title' => 'FFprobe'],
        ];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->logo !== null) {
                $title = $descriptor->role === ConnectionRole::MediaServer ? $descriptor->label . ' metadata' : $descriptor->label;
                $expected[$descriptor->type] = ['logo' => $descriptor->logo, 'title' => $title];
            }
        }

        self::assertSame($expected, ServiceIconCatalog::all());
    }

    public function testEveryLookupAgreesWithTheListAndIgnoresCaseAndSpace(): void
    {
        foreach (ServiceIconCatalog::all() as $key => $icon) {
            self::assertSame($icon['logo'], ServiceIconCatalog::logo(' ' . strtoupper($key) . ' '));
            self::assertSame($icon['title'], ServiceIconCatalog::title($key));
        }
        self::assertSame('', ServiceIconCatalog::logo('unknown'));
        self::assertSame('', ServiceIconCatalog::title('unknown'));
    }

    public function testANewTypeThatNamesAnIconGetsItsMarkFromTheDescriptor(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, 'plex', ScanRequests::Off),
            new ConnectionTypeDescriptor('fakemanager', ConnectionRole::MediaManager, 'FakeManager', 9101, 'sonarr', ScanRequests::All),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);

        self::assertSame(['logo' => 'plex', 'title' => 'FakeServer metadata'], ServiceIconCatalog::all()['fakeserver']);
        self::assertSame('FakeManager', ServiceIconCatalog::title('fakemanager'));
        self::assertTrue(ServiceIconCatalog::hasLogo('fakeserver'));
        self::assertArrayNotHasKey('plex', ServiceIconCatalog::all(), 'A type no installed module declares has no mark.');
    }

    public function testANewTypeWithNoIconShowsTheGenericMark(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);

        self::assertArrayNotHasKey('fakeserver', ServiceIconCatalog::all());
        self::assertSame('', ServiceIconCatalog::logo('fakeserver'));
        self::assertFalse(ServiceIconCatalog::hasLogo('fakeserver'));
        self::assertSame(
            '<span class="settings-mark settings-mark--letter" aria-hidden="true">F</span>',
            ServiceMark::html('fakeserver'),
        );
    }
}
