<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixProvenance;
use App\MediaProcessing\Subtitles\Fixing\SubFixerFileOutcome;
use App\MediaProcessing\Subtitles\Fixing\TracedCue;
use PHPUnit\Framework\TestCase;

final class SubFixerFileOutcomeTest extends TestCase
{
    public function testExposesAllConstructorArguments(): void
    {
        $srtText = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        $reportSections = [
            'OCR fixes' => '3 lines corrected',
            'Timing' => 'shifted 2 cues',
        ];
        $console = "=== SubFixer ===\nfixed 3 lines\n";

        $outcome = new SubFixerFileOutcome(
            srtText: $srtText,
            reportSections: $reportSections,
            newTotalLines: 42,
            console: $console,
        );

        self::assertSame($srtText, $outcome->srtText);
        self::assertSame($reportSections, $outcome->reportSections);
        self::assertSame(42, $outcome->newTotalLines);
        self::assertSame($console, $outcome->console);
    }

    public function testEmptyOutcomeRoundTrips(): void
    {
        $outcome = new SubFixerFileOutcome(
            srtText: '',
            reportSections: [],
            newTotalLines: 0,
            console: '',
        );

        self::assertSame('', $outcome->srtText);
        self::assertSame([], $outcome->reportSections);
        self::assertSame(0, $outcome->newTotalLines);
        self::assertSame('', $outcome->console);
        self::assertSame([], $outcome->provenance->outputCues);
    }

    public function testItCarriesTheRunsProvenance(): void
    {
        $provenance = new FixProvenance([new TracedCue(1, 0, 1000, 'Hi', [1], [])]);

        $outcome = new SubFixerFileOutcome('', [], 0, '', $provenance);

        self::assertSame($provenance, $outcome->provenance);
    }
}
