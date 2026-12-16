<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleState;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleStateTest extends TestCase
{
    public function testItCarriesTheSatelliteColumnsAndTheTagIds(): void
    {
        $state = new MediaManagerTitleState(false, 'HD-1080p', 'Japanese', 'dvd', 'DVD Order', 'daily', ['1', '3']);

        self::assertFalse($state->monitored);
        self::assertSame('HD-1080p', $state->qualityProfile);
        self::assertSame('Japanese', $state->metadataLanguage);
        self::assertSame('dvd', $state->episodeOrder);
        self::assertSame('DVD Order', $state->episodeOrderName);
        self::assertSame(['1', '3'], $state->tagIds);
    }

    public function testAValueTheAppDoesNotHoldIsNull(): void
    {
        $state = new MediaManagerTitleState(null, null, null, null, null, 'daily', []);

        self::assertNull($state->monitored);
        self::assertNull($state->metadataLanguage);
    }
}
