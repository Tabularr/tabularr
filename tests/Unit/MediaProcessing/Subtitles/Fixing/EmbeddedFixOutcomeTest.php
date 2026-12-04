<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use PHPUnit\Framework\TestCase;

final class EmbeddedFixOutcomeTest extends TestCase
{
    public function testAnEmbeddedOutcomeCarriesTheWrittenFile(): void
    {
        $fixed = [new SubtitleTrackSummary(2, 'eng', 'srt', 'English')];
        $unchanged = [['track' => new SubtitleTrackSummary(3, 'spa', 'srt'), 'reason' => 'Nothing to fix.']];

        $outcome = EmbeddedFixOutcome::embedded($fixed, $unchanged, '/tv/.tmp/show.1a2b3c4d.mkv');

        self::assertFalse($outcome->isDryRun());
        self::assertSame($fixed, $outcome->fixed);
        self::assertSame($unchanged, $outcome->unchanged);
        self::assertSame('/tv/.tmp/show.1a2b3c4d.mkv', $outcome->embeddedFile);
    }

    public function testADryRunWritesNoFile(): void
    {
        $outcome = EmbeddedFixOutcome::dryRun([new SubtitleTrackSummary(2, 'eng', 'srt')], []);

        self::assertTrue($outcome->isDryRun());
        self::assertNull($outcome->embeddedFile);
        self::assertCount(1, $outcome->fixed);
    }
}
