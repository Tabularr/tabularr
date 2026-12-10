<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Cover;

use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/**
 * A person photo the Jellyfin or Emby sync stored names the connection that stored it, and this
 * source fetches it from that connection alone, with its own key, and only while the caller hands
 * that connection over as one in use that holds a title the person is credited on.
 */
final class JellyfinFamilyCastPhotoSourceTest extends TestCase
{
    public function testTheAddressNamesTheTypeTheConnectionThePersonAndThePhoto(): void
    {
        self::assertSame('emby://emby_main/Items/7708/Images/Primary?tag=a477c28c', JellyfinFamilyCastPhotoSource::photoUrl('emby', 'emby_main', '7708', 'a477c28c'));
        self::assertNull(JellyfinFamilyCastPhotoSource::photoUrl('jellyfin', 'jellyfin_main', 'p1', null), 'a person the server holds no photo of has none');
        self::assertNull(JellyfinFamilyCastPhotoSource::photoUrl('jellyfin', 'jelly fin', 'p1', 'abc'), 'a key that would not read back is no address');
        self::assertSame('jellyfin_main', JellyfinFamilyCastPhotoSource::connectionKeyOf('jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=abc'));
        self::assertNull(JellyfinFamilyCastPhotoSource::connectionKeyOf('https://metadata-static.plex.tv/people/abc.jpg'));
    }

    public function testThePhotoIsFetchedFromTheConnectionThatStoredItWithItsKey(): void
    {
        $asked = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url, array $headers, array $options) use (&$asked): array {
            $asked[] = [$url, $headers, $options['follow_location'] ?? null];

            return ['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(), 'error' => null, 'content_type' => 'image/jpeg', 'headers' => []];
        });
        $source = new JellyfinFamilyCastPhotoSource(self::registry(), $http, new \Tests\Support\Logging\SpyLogger());

        $photo = $source->fetchPhoto('jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=abc', [self::connection('jellyfin_other', 'jellyfin'), self::connection('jellyfin_main', 'jellyfin')]);

        self::assertNotNull($photo);
        self::assertSame('http://jellyfin_main.test:8096/Items/p1/Images/Primary?tag=abc&maxWidth=185&quality=90', $asked[0][0]);
        self::assertContains('X-Emby-Token: key-jellyfin_main', $asked[0][1]);
        self::assertFalse($asked[0][2]);
        self::assertCount(1, $asked);
    }

    /**
     * A photo of a connection the caller does not hand over, because it is off or holds no title
     * of the person, is not fetched, and neither is one of another type, a Plex address, or a
     * relative path, which any server would answer.
     */
    public function testNoOtherAddressIsFetched(): void
    {
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('get');
        $source = new JellyfinFamilyCastPhotoSource(self::registry(), $http, new \Tests\Support\Logging\SpyLogger());
        $connections = [self::connection('jellyfin_main', 'jellyfin')];

        foreach ([
            'jellyfin://jellyfin_off/Items/p1/Images/Primary?tag=abc',
            'emby://jellyfin_main/Items/p1/Images/Primary?tag=abc',
            'https://metadata-static.plex.tv/people/abc.jpg',
            '/library/metadata/1/thumb/2',
            'jellyfin://jellyfin_main/Items/p1/Images/Backdrop?tag=abc',
            'jellyfin://jellyfin_main@evil/Items/p1/Images/Primary?tag=abc',
        ] as $url) {
            self::assertNull($source->fetchPhoto($url, $connections), $url);
        }
    }

    private static function connection(string $key, string $type): Connection
    {
        return new Connection($key, $key, $type, true, $key . '.test', 8096, false, '', 'key-' . $key, '');
    }

    private static function registry(): ConnectionRegistry
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturnCallback(static fn(Connection $connection): string => 'http://' . $connection->address . ':' . $connection->port);

        return $registry;
    }
}
