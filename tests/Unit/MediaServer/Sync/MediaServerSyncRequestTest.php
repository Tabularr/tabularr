<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\MusicSectionMode;
use App\MediaServer\Sync\MediaServerSyncRequest;
use PHPUnit\Framework\TestCase;

/**
 * The defaults are the full sync the media server sync tasks ran before the request existed:
 * the sweep, no freshness gate, a full Jellyfin family walk, and no Plex extras.
 */
final class MediaServerSyncRequestTest extends TestCase
{
    public function testTheDefaultsAreAFullSync(): void
    {
        $request = new MediaServerSyncRequest();

        self::assertTrue($request->sweep);
        self::assertFalse($request->respectWatermark);
        self::assertTrue($request->fullWalk);
        self::assertFalse($request->checkFiles);
        self::assertFalse($request->enrichLeaves);
        self::assertSame(MusicSectionMode::Include, $request->musicSections);
        self::assertNull($request->progress);
        self::assertNull($request->deferredMerge);
    }
}
