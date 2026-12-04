<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleSourceDetails;
use PHPUnit\Framework\TestCase;

final class SubtitleSourceDetailsTest extends TestCase
{
    public function testARead(): void
    {
        $details = SubtitleSourceDetails::read(new SourceFingerprint(41_200, 1_700_000_000), 614, 'es');

        self::assertSame(614, $details->cueCount);
        self::assertSame('es', $details->readsAs);
        self::assertSame('', $details->unreadable);
        self::assertTrue($details->fingerprint()?->equals(new SourceFingerprint(41_200, 1_700_000_000)));
    }

    public function testAnEmbeddedReadHasNoFingerprint(): void
    {
        self::assertNull(SubtitleSourceDetails::read(null, 611, '')->fingerprint());
    }

    public function testAFileWithoutTextAndAnUnreadableOne(): void
    {
        $image = SubtitleSourceDetails::withoutText(new SourceFingerprint(2, 3));
        $unreadable = SubtitleSourceDetails::unreadable(null, 'No file at /tv/a.srt.');

        self::assertNull($image->cueCount);
        self::assertSame(2, $image->fingerprint()?->size);
        self::assertSame('No file at /tv/a.srt.', $unreadable->unreadable);
        self::assertNull($unreadable->fingerprint());
    }
}
