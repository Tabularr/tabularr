<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\QueuedReadEvent;
use PHPUnit\Framework\TestCase;

final class QueuedReadEventTest extends TestCase
{
    public function testItNamesEachQueuedTaskOnce(): void
    {
        self::assertSame(
            ['connection-saved' => ['message' => 'Plex is added, and Get Latest from Plex is queued to read every title in the libraries it serves.']],
            QueuedReadEvent::of('Plex is added', ['Get Latest from Plex', '', 'Get Latest from Plex'], QueuedReadEvent::READ_LIBRARIES),
        );
        self::assertSame(
            'TMDB and TheTVDB are added, and Get Latest from TMDB and Get Latest from TheTVDB are queued to fetch every movie and series.',
            QueuedReadEvent::of('TMDB and TheTVDB are added', ['Get Latest from TMDB', 'Get Latest from TheTVDB'], QueuedReadEvent::FETCH_PROVIDER)[QueuedReadEvent::NAME]['message'] ?? '',
        );
    }

    public function testASaveThatQueuedNothingSaysNothing(): void
    {
        self::assertSame([], QueuedReadEvent::of('Plex is saved', ['', ''], QueuedReadEvent::READ_LIBRARIES));
    }
}
