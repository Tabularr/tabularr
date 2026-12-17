<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    public function testToArrayProducesSnakeCaseConfigShape(): void
    {
        $connection = new Connection(
            id     : 'sonarr-main',
            name   : 'Sonarr Main',
            type   : 'sonarr',
            enabled: true,
            address: '192.168.1.10',
            port   : 8989,
            ssl    : false,
            baseUrl: '/sonarr',
            apiKey : 'secret',
            webUrl : 'https://sonarr.example.com',
        );

        // The view partials, config.json persistence, and JSON API all depend on
        // this exact key set and ordering.
        $this->assertSame([
            'id'       => 'sonarr-main',
            'name'     => 'Sonarr Main',
            'type'     => 'sonarr',
            'enabled'  => true,
            'address'  => '192.168.1.10',
            'port'     => 8989,
            'ssl'      => false,
            'base_url' => '/sonarr',
            'api_key'  => 'secret',
            'web_url'  => 'https://sonarr.example.com',
            // Present and empty rather than absent: toArray() feeds the settings form,
            // which posts the whole shape back. A key that vanished here would be a
            // connection edit silently clearing its path mappings.
            'path_mappings' => [],
            'scan_requests' => 'off',
            // Sonarr offers a permission, so the form gets its list, which is empty until a person turns it on.
            'allowed_changes' => [],
        ], $connection->toArray());
    }

    /** The browser shape says whether a key is stored and carries no key. */
    public function testTheBrowserArrayCarriesNoKey(): void
    {
        $keyed = new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'sak-key-sentinel', '');
        $keyless = new Connection('radarr_main', 'Radarr', 'radarr', true, 'host', 7878, false, '', '', '');

        $browser = $keyed->toBrowserArray();
        $expected = $keyed->toArray();
        unset($expected['api_key']);

        $this->assertSame([...$expected, 'has_api_key' => true, 'key_from_sign_in' => false], $browser);
        $this->assertStringNotContainsString('sak-key-sentinel', (string) json_encode($browser));
        $this->assertFalse($keyless->toBrowserArray()['has_api_key']);
        $this->assertArrayNotHasKey('api_key', $keyless->toBrowserArray());
    }

    /** A stored array the controllers hold loses its key the same way. */
    public function testABrowserArrayOfAStoredArrayDropsItsKey(): void
    {
        $this->assertSame(
            ['id' => 'plex_main', 'has_api_key' => true, 'key_from_sign_in' => false],
            Connection::browserArrayOf(['id' => 'plex_main', 'api_key' => 'sak-key-sentinel']),
        );
        $this->assertSame(['id' => 'tdarr_main', 'has_api_key' => false, 'key_from_sign_in' => false], Connection::browserArrayOf(['id' => 'tdarr_main']));
    }

    /**
     * The browser learns whether a sign-in created the stored key, so the sign-in dialog can say
     * before a new sign-in that it deletes that key, and never the key or its record.
     */
    public function testTheBrowserLearnsWhetherASignInCreatedTheStoredKey(): void
    {
        $signedIn = Connection::browserArrayOf([
            'id' => 'jellyfin_main', 'api_key' => 'key-sentinel', 'signed_in_key_sha256' => Connection::signedInKeyRecord('key-sentinel'),
        ]);
        $pasted = Connection::browserArrayOf([
            'id' => 'jellyfin_main', 'api_key' => 'pasted-sentinel', 'signed_in_key_sha256' => Connection::signedInKeyRecord('key-sentinel'),
        ]);

        $this->assertSame(['id' => 'jellyfin_main', 'has_api_key' => true, 'key_from_sign_in' => true], $signedIn);
        $this->assertFalse($pasted['key_from_sign_in']);
        $this->assertSame(['id' => 'emby_main', 'has_api_key' => false, 'key_from_sign_in' => false], Connection::browserArrayOf(['id' => 'emby_main', 'api_key' => '']));
    }

    public function testTypedPropertiesAreReadable(): void
    {
        $connection = new Connection('id', 'Name', 'radarr', false, 'host', 7878, true, '', 'key', '');

        $this->assertSame('radarr', $connection->type);
        $this->assertFalse($connection->enabled);
        $this->assertTrue($connection->ssl);
        $this->assertSame(7878, $connection->port);
        $this->assertSame('key', $connection->apiKey);
    }

    /** An explicit Off is persisted because a media manager defaults to All Changes. */
    public function testAServarrOptOutIsWrittenSoItSurvivesAReload(): void
    {
        $config = $this->connection('sonarr', acceptsChanges: false)->toConfigArray();

        $this->assertArrayHasKey('scan_requests', $config);
        $this->assertSame('off', $config['scan_requests'] ?? null);
    }

    /** A *arr left at its own default writes nothing, so config.json stays free of noise. */
    public function testAServarrOptedInIsLeftOutOfTheDocument(): void
    {
        $this->assertArrayNotHasKey(
            'scan_requests',
            $this->connection('sonarr', acceptsChanges: true)->toConfigArray(),
        );
    }

    public function testNoTypeSerializesTheRetiredFlag(): void
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'tdarr'] as $type) {
            foreach ([false, true] as $acceptsChanges) {
                $connection = $this->connection($type, $acceptsChanges);
                self::assertArrayNotHasKey('notify_on_changes', $connection->toArray());
                self::assertArrayNotHasKey('notify_on_changes', $connection->toConfigArray());
            }
        }
    }

    private function connection(string $type, bool $acceptsChanges): Connection
    {
        return new Connection(
            'conn',
            'Conn',
            $type,
            true,
            'host',
            8989,
            false,
            '',
            'key',
            '',
            [],
            ($acceptsChanges ? \App\Connections\Registry\ScanRequests::All : \App\Connections\Registry\ScanRequests::Off),
        );
    }

    /**
     * Setting folder times is on unless a person turns it off, which only a Plex connection offers,
     * so config.json holds the key only while it is off.
     */
    public function testFolderTimesAreOnUntilTurnedOffAndOnlyOffIsWritten(): void
    {
        $plex = static fn(bool $on): Connection => new Connection('plex', 'Plex', 'plex', true, 'plex', 32400, false, '', 'key', '', folderTimes: $on);

        self::assertTrue($plex(true)->setsFolderTimes());
        self::assertArrayNotHasKey('folder_times', $plex(true)->toConfigArray());
        self::assertFalse($plex(false)->setsFolderTimes());
        self::assertFalse($plex(false)->toConfigArray()['folder_times'] ?? null);
        self::assertTrue($plex(true)->toArray()['folder_times'] ?? null);

        $jellyfin = new Connection('jf', 'Jellyfin', 'jellyfin', true, 'jf', 8096, false, '', 'key', '', folderTimes: false);
        self::assertFalse($jellyfin->setsFolderTimes(), 'Only a type that offers the setting sets folder times.');
        self::assertArrayNotHasKey('folder_times', $jellyfin->toConfigArray());
    }

    public function testConfigSerializationRetainsEveryFieldAndMapping(): void
    {
        $connection = new Connection(
            'fixture',
            'Fixture',
            'plex',
            false,
            'host.invalid',
            443,
            true,
            '/base',
            'fixture-key',
            'https://web.invalid',
            [['remote' => '/remote', 'local' => '/local']],
            \App\Connections\Registry\ScanRequests::All,
            [\App\Connections\Registry\ConnectionChange::WatchHistory],
        );
        $expected = $connection->toArray();
        // On is what a connection holds when config.json names nothing, so only off is written.
        unset($expected['id'], $expected['folder_times']);
        self::assertSame($expected, $connection->toConfigArray());
        self::assertFalse($connection->isUsable());

        $keyless = new Connection('tdarr', 'Tdarr', 'TDARR', true, 'host', 1, false, '', '', '');
        self::assertFalse($keyless->requiresApiKey());
        self::assertTrue($keyless->isUsable());
        $blankHost = new Connection('blank', 'Blank', 'plex', true, " \t", 1, false, '', 'key', '');
        self::assertFalse($blankHost->isUsable());
    }

    /** A fixed internet API has no address to hold, so the key alone decides whether it is usable. */
    public function testAMetadataProviderIsUsableWithoutAnAddress(): void
    {
        $withKey = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, false, '', 'key', '');
        $disabled = new Connection('tmdb', 'TMDB', 'themoviedb', false, '', 443, false, '', 'key', '');

        self::assertTrue($withKey->hasFixedBaseUrl());
        self::assertTrue($withKey->isUsable());
        self::assertFalse($disabled->isUsable());
        self::assertFalse((new Connection('p', 'Plex', 'plex', true, 'host', 1, false, '', 'key', ''))->hasFixedBaseUrl());
    }

    /**
     * The record of a key a sign-in created is written to config.json and never reaches a
     * browser, and it says yes only for the key it was taken from.
     */
    public function testTheRecordOfASignedInKeyNamesOnlyThatKeyAndStaysOnTheServer(): void
    {
        $record = Connection::signedInKeyRecord('key-a');
        $connection = new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'host', 8096, false, '', 'key-a', '', signedInKeySha256: $record);

        self::assertTrue($connection->keyIsFromSignIn());
        self::assertFalse(Connection::isSignedInKey('key-b', $record));
        self::assertFalse(Connection::isSignedInKey('', Connection::signedInKeyRecord('')));
        self::assertFalse(new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'host', 8096, false, '', 'key-a', '')->keyIsFromSignIn());
        self::assertSame($record, $connection->toConfigArray()['signed_in_key_sha256'] ?? null);
        self::assertArrayNotHasKey('signed_in_key_sha256', $connection->toBrowserArray());
        self::assertArrayNotHasKey('signed_in_key_sha256', new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'host', 8096, false, '', 'key-a', '')->toConfigArray());
    }

    /** The device a sign-in registered is written to config.json and never reaches a browser. */
    public function testTheDeviceOfASignInStaysOnTheServer(): void
    {
        $device = str_repeat('0a', 16);
        $connection = new Connection('plex', 'Plex', 'plex', true, 'host', 32400, false, '', 'key-a', '', signedInKeySha256: Connection::signedInKeyRecord('key-a'), signedInDevice: $device);

        self::assertSame($device, $connection->toConfigArray()['signed_in_device'] ?? null);
        self::assertSame($device, $connection->toArray()['signed_in_device'] ?? null);
        self::assertArrayNotHasKey('signed_in_device', $connection->toBrowserArray());
        self::assertArrayNotHasKey('signed_in_device', new Connection('plex', 'Plex', 'plex', true, 'host', 32400, false, '', 'key-a', '')->toConfigArray());
    }

    /**
     * config.json keeps a provider's Details to Keep when it is Detailed, so a save does not lose
     * it, and leaves Standard out, as the default it is. Any other type writes none.
     */
    public function testTheConfigKeepsDetailedAndLeavesStandardOut(): void
    {
        $detailed = new Connection('tmdb', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '', detailsKept: DetailsKept::Detailed);
        $standard = new Connection('tvdb', 'TheTVDB', 'thetvdb', true, '', 443, true, '', 'key', '');
        $sonarr = new Connection('sonarr', 'Sonarr', 'sonarr', true, 'host', 8989, false, '', 'key', '', detailsKept: DetailsKept::Detailed);

        self::assertSame('detailed', $detailed->toConfigArray()['details_kept'] ?? null);
        self::assertArrayNotHasKey('details_kept', $standard->toConfigArray());
        self::assertArrayNotHasKey('details_kept', $sonarr->toConfigArray());
        self::assertFalse($sonarr->keepsDetails());
    }
}
