<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Cover;

use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkSource;
use App\Core\Http\HttpClient;
use App\Library\Models\ArtworkKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\TinyImages;

/** Covers {@see JellyfinFamilyArtworkSource}: both types and the kind map. */
final class JellyfinFamilyArtworkSourceTest extends TestCase
{
    public function testEachKindMapsToItsImageTypeOnBothServers(): void
    {
        $requested = [];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url) use (&$requested): array {
            $requested[] = $url;
            return ['ok' => true, 'status' => 200, 'body' => TinyImages::jpeg(), 'error' => null, 'errno' => 0, 'content_type' => 'image/jpeg'];
        });
        $source = new JellyfinFamilyArtworkSource(new JellyfinFamilyArtworkClient($http, new \Tests\Support\Logging\SpyLogger()));

        self::assertSame(['jellyfin', 'emby'], $source->types());
        foreach (ArtworkKind::cases() as $kind) {
            if ($kind === ArtworkKind::SquareArt) {
                self::assertNull($source->fetchArt('http://jf', 'token', '0769d0280f1284aa', $kind));
                continue;
            }
            self::assertSame(TinyImages::jpeg(), $source->fetchArt('http://jf', 'token', '0769d0280f1284aa', $kind)?->body);
        }
        self::assertSame([
            'http://jf/Items/0769d0280f1284aa/Images/Primary?maxWidth=500&quality=90',
            'http://jf/Items/0769d0280f1284aa/Images/Backdrop?maxWidth=1280&quality=90',
            'http://jf/Items/0769d0280f1284aa/Images/Banner',
            'http://jf/Items/0769d0280f1284aa/Images/Logo',
        ], $requested);
    }
}
