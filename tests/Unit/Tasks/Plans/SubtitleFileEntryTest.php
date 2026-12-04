<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\Plans\SubtitleFileEntry;
use PHPUnit\Framework\TestCase;

final class SubtitleFileEntryTest extends TestCase
{
    public function testTheEntryTargetsItsSubtitleAndIsDatedByItsFingerprint(): void
    {
        $entry = new SubtitleFileEntry(12, '/tv/Show/S01E04.en.srt', 41213, 1_790_000_000, ['10000:abc' => 'keep']);

        self::assertSame('/tv/Show/S01E04.en.srt', $entry->targetPath());
        self::assertTrue($entry->fingerprint()->equals(new SourceFingerprint(41213, 1_790_000_000)));
        self::assertFalse($entry->fingerprint()->equals(new SourceFingerprint(41213, 1_790_000_001)));
    }
}
