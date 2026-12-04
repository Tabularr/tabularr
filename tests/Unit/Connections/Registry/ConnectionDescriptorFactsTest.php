<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** API key requirements and media table header tags come from each type's descriptor. */
final class ConnectionDescriptorFactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakekeyless', ConnectionRole::MediaServer, 'Keyless', 9100, null, ScanRequests::Off, apiKeyUse: ApiKeyUse::None, headerTag: 'KL'),
            new ConnectionTypeDescriptor('fakekeyed', ConnectionRole::MediaServer, 'Keyed', 9101, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([FakeConnectionModule::class]);
        self::resetHeaderTags();
    }

    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        self::resetHeaderTags();
        parent::tearDown();
    }

    public function testAKeylessTypeIsUsableWithoutACredentialIncludingUppercaseTypes(): void
    {
        foreach (['fakekeyless', 'FAKEKEYLESS'] as $type) {
            $connection = new Connection('fixture', 'Fixture', $type, true, 'host.invalid', 9100, false, '', '', '');

            self::assertFalse($connection->requiresApiKey());
            self::assertTrue($connection->isUsable());
        }
    }

    public function testDefaultAndUnknownTypesRequireACredential(): void
    {
        foreach (['fakekeyed', 'unknown'] as $type) {
            $keyless = new Connection('fixture', 'Fixture', $type, true, 'host.invalid', 9101, false, '', '', '');
            $keyed = new Connection('fixture', 'Fixture', $type, true, 'host.invalid', 9101, false, '', 'fixture-key', '');

            self::assertTrue($keyless->requiresApiKey());
            self::assertFalse($keyless->isUsable());
            self::assertTrue($keyed->isUsable());
        }
    }

    public function testHeaderTagsUseTheDeclaredTagOrDefaultToTheLabel(): void
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();

        self::assertSame(['KL', 'KL-T'], $tags['fakekeyless_title']);
        self::assertSame(['KL', 'KL-F'], $tags['fakekeyless_file']);
        self::assertSame(['Keyed', 'Keyed-T'], $tags['fakekeyed_title']);
        self::assertSame(['Keyed', 'Keyed-F'], $tags['fakekeyed_file']);
    }

    /** The header tag fold is rebuilt when this test replaces the catalog. */
    private static function resetHeaderTags(): void
    {
        (new \ReflectionProperty(MediaColumnReferenceCatalog::class, 'groupHeaderTagsMemo'))->setValue(null, null);
    }

    /**
     * The file kinds whose new or changed files make a scan ask each service about a title again:
     * a media manager tracks videos and audio, Plex reads subtitles too, and Jellyfin and Emby
     * also read NFO files and images. A type that names none reads every kind.
     */
    public function testEachServiceNamesTheFileKindsThatMakeItReadATitleAgain(): void
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $categories = [];
        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb'] as $type) {
            $categories[$type] = \App\Connections\Registry\ConnectionTypes::find($type)?->changedFileCategories;
        }

        self::assertSame([
            'sonarr' => ['video', 'audio'],
            'radarr' => ['video', 'audio'],
            'lidarr' => ['video', 'audio'],
            'plex' => ['video', 'audio', 'subtitle'],
            'jellyfin' => ['video', 'audio', 'subtitle', 'text', 'image'],
            'emby' => ['video', 'audio', 'subtitle', 'text', 'image'],
            'themoviedb' => null,
        ], $categories);
    }
}
