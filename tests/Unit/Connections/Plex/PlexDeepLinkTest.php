<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex;

use App\Connections\Plex\PlexDeepLink;
use App\Connections\Plex\PlexModule;
use App\Connections\Registry\ConnectionProperty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins Plex's machine identifier and encoded metadata key in the web client route. */
final class PlexDeepLinkTest extends TestCase
{
    public function testItServesEveryTypeItsModuleDeclares(): void
    {
        self::assertSame(array_column(PlexModule::descriptors(), 'type'), (new PlexDeepLink())->types());
        self::assertContains(PlexDeepLink::class, PlexModule::services());
    }

    /** @param array<string, mixed> $properties */
    #[DataProvider('itemPaths')]
    public function testItemPath(string $remoteId, array $properties, string $expected): void
    {
        self::assertSame($expected, (new PlexDeepLink())->itemPath('plex', $remoteId, $properties));
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function itemPaths(): iterable
    {
        yield 'connected server' => ['9876', [ConnectionProperty::PlexMachineIdentifier->value => 'server-machine-id'], '/web/index.html#!/server/server-machine-id/details?key=%2Flibrary%2Fmetadata%2F9876'];
        yield 'encoded handles' => ['item/a b?&', [ConnectionProperty::PlexMachineIdentifier->value => 'server/a b?&'], '/web/index.html#!/server/server%2Fa%20b%3F%26/details?key=%2Flibrary%2Fmetadata%2Fitem%2Fa%20b%3F%26'];
        yield 'missing machine identifier' => ['9876', [], ''];
        yield 'empty machine identifier' => ['9876', [ConnectionProperty::PlexMachineIdentifier->value => ''], ''];
        yield 'unrelated server id' => ['9876', [ConnectionProperty::MediaServerId->value => 'other-server'], ''];
    }
}
