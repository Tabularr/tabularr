<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Connections\Registry\ConnectionHostLabels;
use App\Core\Net\AddressRedactor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConnectionHostLabelsTest extends TestCase
{
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    use CreatesTemporaryDirectories;

    public function testEachConnectionIsNamedByItsAddressAndItsWebUrl(): void
    {
        $labels = ConnectionHostLabels::fromDocument((string) json_encode(['connections' => [
            'sonarr' => ['name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'http://media.owner-family.net', 'port' => 8989],
            'plex'   => ['name' => 'Plex', 'type' => 'plex', 'address' => '192.168.1.4', 'web_url' => 'https://watch.owner-family.net'],
        ]]), '/fixture/libraries-and-connections.json');

        self::assertSame(
            'GET http://[Sonarr]:8989/api and https://[Plex]/web and http://192.168.1.4:32400/',
            AddressRedactor::redactWith('GET http://media.owner-family.net:8989/api and https://watch.owner-family.net/web and http://192.168.1.4:32400/', $labels),
        );
    }

    /** A connection may leave the port out, and the type's default port is what the client dials. */
    public function testAMissingPortIsTheTypeDefault(): void
    {
        $labels = ConnectionHostLabels::fromDocument((string) json_encode(['connections' => [
            'radarr' => ['name' => 'Radarr', 'type' => 'radarr', 'address' => 'media.owner-family.net'],
            'sonarr' => ['name' => 'Sonarr', 'type' => 'sonarr', 'address' => 'media.owner-family.net'],
        ]]), '/fixture/libraries-and-connections.json');

        self::assertSame('[Radarr]:7878', $labels->labelFor('media.owner-family.net', 7878) . ':7878');
        self::assertSame('[Sonarr]', $labels->labelFor('media.owner-family.net', 8989));
    }

    public function testAnUnreadableDocumentNamesNothing(): void
    {
        self::assertSame('', ConnectionHostLabels::fromDocument('{not json', '/fixture/libraries-and-connections.json')->pattern());
        self::assertSame('', ConnectionHostLabels::fromDocument('{"connections":"none"}', '/fixture/libraries-and-connections.json')->pattern());
    }

    /** A renamed connection reaches the log lines once the copy beside config.json changes, without a restart. */
    public function testItRereadsTheFileWhenItChanges(): void
    {
        $configPath = $this->createTemporaryDirectory('host-labels') . '/config.json';
        $path = LibrariesAndConnectionsCopy::pathBeside($configPath);
        $write = static function (string $name) use ($path): void {
            file_put_contents($path, (string) json_encode(['connections' => [
                'sonarr' => ['name' => $name, 'type' => 'sonarr', 'address' => 'media.owner-family.net', 'port' => 8989],
            ]]));
        };
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($configPath);
        $source = new ConnectionHostLabels($config);

        $write('Sonarr');
        self::assertSame('[Sonarr]', $source->hostLabels()->labelFor('media.owner-family.net', 8989));

        $write('Sonarr 4K');
        touch($path, time() + 10);
        self::assertSame('[Sonarr]', $source->hostLabels()->labelFor('media.owner-family.net', 8989), 'it rechecks at most every few seconds');

        $recheck = new \ReflectionProperty(ConnectionHostLabels::class, 'checkedAt');
        $recheck->setValue($source, 0.0);
        self::assertSame('[Sonarr 4K]', $source->hostLabels()->labelFor('media.owner-family.net', 8989));
    }

    public function testAMissingFileNamesNothing(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->createTemporaryDirectory('host-labels') . '/absent.json');

        self::assertSame('', (new ConnectionHostLabels($config))->hostLabels()->pattern());
    }
}
