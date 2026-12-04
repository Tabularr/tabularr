<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;

/**
 * Each media server's short prefix, plex to p, jellyfin to j and emby to eb, is its
 * descriptor's table alias. The media table's column groups and the merge both read it from
 * there, so neither holds a copy that a new type could be missing from.
 *
 * The libraries page marks each connection that is a media server from its descriptor's
 * role, which SettingsLibrariesBootstrapViewTest pins, so no JavaScript copy of the types
 * remains.
 */
final class MediaServerPrefixVocabularyTest extends TestCase
{
    public function testEveryServiceHasItsOwnPrefix(): void
    {
        $prefixes = array_map(static fn(MediaServerService $s): string => $s->tableAlias(), MediaServerService::cases());

        self::assertNotContains('', $prefixes, 'A media server has no prefix, so its aliases collide with the unprefixed names.');
        self::assertSame($prefixes, array_values(array_unique($prefixes)), 'Two media servers share a prefix, so their columns share names.');
    }

    /** The floor. Every assertion above iterates the media server types, which must not come back empty. */
    public function testTheTypesWereActuallyRead(): void
    {
        self::assertGreaterThanOrEqual(3, count(MediaServerService::cases()));
    }
}
