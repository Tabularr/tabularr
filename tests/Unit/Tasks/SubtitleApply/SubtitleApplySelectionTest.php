<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\SubtitleApply\SubtitleApplySelection;
use PHPUnit\Framework\TestCase;

final class SubtitleApplySelectionTest extends TestCase
{
    public function testAPreviewedSelectionCarriesItsFingerprint(): void
    {
        $selection = new SubtitleApplySelection('external:4:/tv/S01E04.en.srt', 4, 41213, 1_790_000_000, []);

        $fingerprint = $selection->fingerprint();
        self::assertNotNull($fingerprint);
        self::assertTrue($fingerprint->equals(new SourceFingerprint(41213, 1_790_000_000)));
    }

    public function testAnUnpreviewedSelectionHasNone(): void
    {
        self::assertNull((new SubtitleApplySelection('external:4:/tv/S01E04.en.srt', 4, null, null, []))->fingerprint());
        self::assertNull((new SubtitleApplySelection('external:4:/tv/S01E04.en.srt', 4, 12, null, []))->fingerprint());
    }
}
