<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin;

use App\Connections\Jellyfin\JellyfinFamilyDeepLink;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Registry\ConnectionProperty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the family's two hash routes and the optional discovered serverId. */
final class JellyfinFamilyDeepLinkTest extends TestCase
{
    public function testItServesEveryTypeItsModuleDeclares(): void
    {
        self::assertSame(array_column(JellyfinModule::descriptors(), 'type'), (new JellyfinFamilyDeepLink())->types());
        self::assertContains(JellyfinFamilyDeepLink::class, JellyfinModule::services());
    }

    /** @param array<string, mixed> $properties */
    #[DataProvider('itemPaths')]
    public function testItemPath(string $type, string $remoteId, array $properties, string $expected): void
    {
        self::assertSame($expected, (new JellyfinFamilyDeepLink())->itemPath($type, $remoteId, $properties));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string}> */
    public static function itemPaths(): iterable
    {
        yield 'jellyfin without server id' => ['jellyfin', '0769d0280f1284aa2b709a34b4ab861f', [], '/web/index.html#/details?id=0769d0280f1284aa2b709a34b4ab861f'];
        yield 'emby without server id' => ['emby', '87555', [], '/web/index.html#!/item?id=87555'];
        yield 'jellyfin with server id' => ['jellyfin', 'item', [ConnectionProperty::MediaServerId->value => 'server'], '/web/index.html#/details?id=item&serverId=server'];
        yield 'emby with server id' => ['emby', 'item', [ConnectionProperty::MediaServerId->value => 'server'], '/web/index.html#!/item?id=item&serverId=server'];
        yield 'jellyfin encoded handles' => ['jellyfin', 'item/a b?&', [ConnectionProperty::MediaServerId->value => 'server/a b?&'], '/web/index.html#/details?id=item%2Fa%20b%3F%26&serverId=server%2Fa%20b%3F%26'];
        yield 'emby encoded handles' => ['emby', 'item/a b?&', [ConnectionProperty::MediaServerId->value => 'server/a b?&'], '/web/index.html#!/item?id=item%2Fa%20b%3F%26&serverId=server%2Fa%20b%3F%26'];
        yield 'empty server id' => ['emby', 'item', [ConnectionProperty::MediaServerId->value => ''], '/web/index.html#!/item?id=item'];
        yield 'unrelated machine identifier' => ['jellyfin', 'item', [ConnectionProperty::PlexMachineIdentifier->value => 'server'], '/web/index.html#/details?id=item'];
        yield 'unknown type' => ['unknown', 'item', [], ''];
    }
}
