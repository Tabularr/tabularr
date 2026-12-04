<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\Plans\SubtitleEmbedFile;
use PHPUnit\Framework\TestCase;

final class SubtitleEmbedFileTest extends TestCase
{
    public function testTheFileCarriesItsFingerprintAndTheMarksItsTrackTakes(): void
    {
        $file = new SubtitleEmbedFile('/tv/Show/S01E04.en.sdh.srt', 41_213, 1_790_000_000, 'en', false, true);

        self::assertTrue($file->fingerprint()->equals(new SourceFingerprint(41_213, 1_790_000_000)));
        self::assertSame('en', $file->language);
        self::assertFalse($file->forced);
        self::assertTrue($file->hearingImpaired);
    }
}
