<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNameAt;
use App\Connections\Registry\ConnectionRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A request's address finds the connection it went to, so a client that holds only the address
 * names the connection in the sentence for a failed request.
 */
final class ConnectionNameAtTest extends TestCase
{
    public function testARequestToAConnectionsAddressIsNamedAfterTheConnection(): void
    {
        $names = $this->namesOf([
            new Connection('jellyfin_lab', 'Lab Jellyfin', 'jellyfin', true, '192.168.1.200', 8096, false, '', 'k', ''),
            new Connection('plex_lab', 'Lab Plex', 'plex', true, '192.168.1.200', 32400, false, '', 'k', ''),
        ]);

        self::assertSame('Lab Jellyfin', $names->nameAt('http://192.168.1.200:8096/Users/abc/Items?Recursive=true', 'The media server'));
        self::assertSame('Lab Plex', $names->nameAt('http://192.168.1.200:32400/library/sections', 'Plex'));
    }

    public function testARequestToNoConnectionsAddressKeepsTheCallersName(): void
    {
        $names = $this->namesOf([new Connection('jellyfin_lab', 'Lab Jellyfin', 'jellyfin', true, '192.168.1.200', 8096, false, '', 'k', '')]);

        self::assertSame('The media server', $names->nameAt('http://192.168.1.201:8096/Users', 'The media server'));
        self::assertSame('The media server', $names->nameAt('https://192.168.1.200:8096/Users', 'The media server'));
        self::assertSame('The media server', $names->nameAt('not a url', 'The media server'));
    }

    public function testTheConnectionWithTheLongerBasePathAndThenTheOneThatIsOnIsChosen(): void
    {
        $names = $this->namesOf([
            new Connection('emby_off', 'Old Emby', 'emby', false, 'media.example', 443, true, 'emby', 'k', ''),
            new Connection('emby_on', 'Home Emby', 'emby', true, 'media.example', 443, true, 'emby', 'k', ''),
            new Connection('jellyfin_root', 'Root Jellyfin', 'jellyfin', true, 'media.example', 443, true, '', 'k', ''),
        ]);

        self::assertSame('Home Emby', $names->nameAt('https://media.example/emby/Items', 'The media server'));
        self::assertSame('Root Jellyfin', $names->nameAt('https://MEDIA.example:443/jellyfin/Items', 'The media server'));
        // A path that only begins with the same letters is not under the base path.
        self::assertSame('Root Jellyfin', $names->nameAt('https://media.example/embyx/Items', 'The media server'));
    }

    /** @param list<Connection> $connections */
    private function namesOf(array $connections): ConnectionNameAt
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);

        return new ConnectionNameAt($registry);
    }
}
