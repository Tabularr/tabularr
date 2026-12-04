<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\UploadSubtitleEntry;
use PHPUnit\Framework\TestCase;

final class UploadSubtitleEntryTest extends TestCase
{
    public function testTargetPathStaysBesideTheVideo(): void
    {
        $entry = new UploadSubtitleEntry('id', 'session', 'received.srt', 10, 'hash', 4, '/shows/Episode.mkv', 'Episode.en.srt', false, 'skip');

        self::assertSame('/shows/Episode.en.srt', $entry->targetPath());
    }
}
