<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Received;

use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use PHPUnit\Framework\TestCase;

final class ReceivedSubtitleFileTest extends TestCase
{
    public function testCarriesTheSessionScopedStagingIdentity(): void
    {
        $file = new ReceivedSubtitleFile('id', 'session-key', 'Episode.en.srt', 42, 1700000000, 1700000100);

        self::assertSame('id', $file->id);
        self::assertSame('session-key', $file->sessionKey);
        self::assertSame('Episode.en.srt', $file->name);
        self::assertSame(42, $file->size);
        self::assertSame(1700000000, $file->mtime);
        self::assertSame(1700000100, $file->createdAt);
    }
}
