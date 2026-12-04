<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleRef;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleRefTest extends TestCase
{
    public function testItCarriesTheConnectionTheTypeTheRemoteIdAndTheTitleFolder(): void
    {
        $ref = new MediaManagerTitleRef(4, 'sonarr', '211', '/tv/Show');

        self::assertSame(4, $ref->connectionId);
        self::assertSame('sonarr', $ref->type);
        self::assertSame('211', $ref->remoteId);
        self::assertSame('/tv/Show', $ref->titlePath);
    }
}
