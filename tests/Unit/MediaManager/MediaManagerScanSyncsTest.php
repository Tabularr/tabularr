<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use PHPUnit\Framework\TestCase;

/** The registry answers each type with the sync that serves it, and an unknown type with null. */
final class MediaManagerScanSyncsTest extends TestCase
{
    public function testItAnswersEachTypeWithItsSync(): void
    {
        $servarr = self::createStub(MediaManagerScanSync::class);
        $fake = self::createStub(MediaManagerScanSync::class);
        $syncs = new MediaManagerScanSyncs(['sonarr' => $servarr, 'radarr' => $servarr, 'fakemanager' => $fake]);

        self::assertSame($servarr, $syncs->forType('sonarr'));
        self::assertSame($servarr, $syncs->forType('radarr'));
        self::assertSame($fake, $syncs->forType('fakemanager'));
    }

    public function testATypeNoModuleServesHasNoSync(): void
    {
        $syncs = new MediaManagerScanSyncs(['sonarr' => self::createStub(MediaManagerScanSync::class)]);

        self::assertNull($syncs->forType('plex'));
        self::assertNull($syncs->forType(''));
    }
}
