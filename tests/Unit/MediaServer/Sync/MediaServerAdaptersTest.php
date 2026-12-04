<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Sync\MediaServerAdapters;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMediaServerSyncAdapter;

/** The registry answers with the adapter keyed under a type, or null. */
final class MediaServerAdaptersTest extends TestCase
{
    public function testItAnswersByTypeAndNullForATypeNoAdapterServes(): void
    {
        $family = new FakeMediaServerSyncAdapter([], types: ['jellyfin', 'emby']);
        $adapters = new MediaServerAdapters(['jellyfin' => $family, 'emby' => $family]);

        self::assertSame($family, $adapters->forType('jellyfin'));
        self::assertSame($family, $adapters->forType('emby'));
        self::assertNull($adapters->forType('plex'));
        self::assertSame(['jellyfin', 'emby'], $adapters->types());
    }
}
