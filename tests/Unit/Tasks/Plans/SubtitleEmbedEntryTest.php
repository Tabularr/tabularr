<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\Plans\SubtitleEmbedEntry;
use App\Tasks\Plans\SubtitleEmbedFile;
use PHPUnit\Framework\TestCase;

final class SubtitleEmbedEntryTest extends TestCase
{
    public function testTheEntryTargetsItsVideoAndKeepsItsFilesInOrder(): void
    {
        $english = new SubtitleEmbedFile('/tv/Show/S01E04.en.srt', 10, 1_790_000_001, 'en', false, false);
        $forced = new SubtitleEmbedFile('/tv/Show/S01E04.en.forced.srt', 2, 1_790_000_002, 'en', true, false);
        $entry = new SubtitleEmbedEntry(12, '/tv/Show/S01E04.mkv', 1000, 1_790_000_000, [$english, $forced]);

        self::assertSame('/tv/Show/S01E04.mkv', $entry->targetPath());
        self::assertTrue($entry->fingerprint()->equals(new SourceFingerprint(1000, 1_790_000_000)));
        self::assertSame([$english, $forced], $entry->files);
    }
}
