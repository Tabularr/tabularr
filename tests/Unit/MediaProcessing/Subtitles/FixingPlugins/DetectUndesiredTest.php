<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use App\MediaProcessing\Subtitles\FixingPlugins\DetectUndesired;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * DetectUndesired is a pure REPORTER: it never mutates a line's text or timing, it only
 * writes console chatter and appends findings to the {@see FixReportCollector}. So intent
 * is asserted by which report bucket fills for a given cue, and that a clean cue fills
 * none.
 */
final class DetectUndesiredTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;
    private FixReportCollector $reports;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private DetectUndesired $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $printer = self::createStub(ConsoleReportPrinter::class);
        $printer->method('warningHeader')->willReturn('warning');
        $this->printer = $printer;
        $this->reports = new FixReportCollector();

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new DetectUndesired($this->config, $this->printer, $this->reports, $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->plugin->newFileInit($this->srtFile, new SubFixerStats());
    }

    // A clean cue produces no findings at all

    public function testRunReportsNothingForACleanLine(): void
    {
        $line = $this->createLine();
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame([], $this->reports->sections());
    }

    // Too wide (longest break over TOO_MANY_CHARS_BREAK = 50)

    public function testRunReportsTooManyCharsBreakWhenLongestBreakExceedsLimit(): void
    {
        $line = $this->createLine(['longestBreak' => 51]); // 51 > 50
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Too Many Characters In Break', $this->reports->sections());
        $this->assertArrayNotHasKey('Too Fast', $this->reports->sections());
    }

    public function testRunDoesNotReportTooManyCharsBreakAtTheLimit(): void
    {
        $line = $this->createLine(['longestBreak' => 50]); // 50 is NOT > 50
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayNotHasKey('Too Many Characters In Break', $this->reports->sections());
    }

    // Too many chars (charCount over TOO_MANY_CHARS_FORCE_SPLIT = 90)

    public function testRunReportsTooManyCharsForceSplitWhenCharCountExceedsLimit(): void
    {
        $line = $this->createLine(['charCount' => 91]); // 91 > 90
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Too Many Characters', $this->reports->sections());
    }

    // Too fast (charPerSec over TOO_FAST_CHAR_PER_SEC = 30)

    public function testRunReportsTooFastWhenCharPerSecExceedsLimit(): void
    {
        $line = $this->createLine(['charPerSec' => 31.0]); // 31 > 30
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Too Fast', $this->reports->sections());
    }

    public function testRunDoesNotReportTooFastAtTheLimit(): void
    {
        $line = $this->createLine(['charPerSec' => 30.0]); // 30 is NOT > 30
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayNotHasKey('Too Fast', $this->reports->sections());
    }

    // Too unbalanced (breakRatio under MIN_RATIO_BREAK = 0.50)

    public function testRunReportsMinRatioBreakWhenRatioIsUnbalanced(): void
    {
        $line = $this->createLine(['breakRatio' => 0.4]); // 0.4 < 0.5
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Too Unbalanced', $this->reports->sections());
    }

    // Long duration (non-lyric over MAX_DURATION = 8000)

    public function testRunReportsDurationTooLongForNonLyricOverMax(): void
    {
        $line = $this->createLine(['duration' => 9000, 'isLyric' => false]); // 9000 > 8000
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Duration Too Long', $this->reports->sections());
    }

    public function testRunDoesNotReportDurationTooLongForLyricUnderMusicMax(): void
    {
        // 9000 exceeds MAX_DURATION (8000) but a lyric is judged against
        // MAX_DURATION_MUSIC (10000), so it must NOT be flagged.
        $line = $this->createLine(['duration' => 9000, 'isLyric' => true]);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertArrayNotHasKey('Duration Too Long', $this->reports->sections());
    }

    // Overlapping (next cue starts before this one ends)

    public function testRunReportsOverlappingWhenNextStartsBeforeCurrentEnds(): void
    {
        $first = $this->createLine(['end' => 5000]);
        $second = $this->createLine(['start' => 3000, 'end' => 8000]); // 3000 < 5000
        $this->srtFile->method('getLines')->willReturn([$first, $second]);

        $this->plugin->run();

        $this->assertArrayHasKey('Overlapping', $this->reports->sections());
    }

    public function testRunDoesNotReportOverlappingWhenCuesAreSequential(): void
    {
        $first = $this->createLine(['end' => 5000]);
        $second = $this->createLine(['start' => 5000, 'end' => 8000]); // 5000 NOT < 5000
        $this->srtFile->method('getLines')->willReturn([$first, $second]);

        $this->plugin->run();

        $this->assertArrayNotHasKey('Overlapping', $this->reports->sections());
    }

    // Helpers

    /**
     * Build a cue that is clean on every axis, then override just the metric under test.
     *
     * @param array<string, int|float|bool> $overrides
     * @return SrtLine&MockObject
     */
    private function createLine(array $overrides = []): SrtLine
    {
        $defaults = [
            'breaksCount' => 1,
            'longestBreak' => 10,   // < TOO_MANY_CHARS_BREAK (50)
            'charCount' => 20,      // < TOO_MANY_CHARS_FORCE_SPLIT (90)
            'charPerSec' => 15.0,   // < TOO_FAST_CHAR_PER_SEC (30)
            'breakRatio' => 1.0,    // >= MIN_RATIO_BREAK (0.5)
            'duration' => 3000,     // < MAX_DURATION (8000)
            'isLyric' => false,
            'start' => 100000,      // far in the future so it never overlaps a prior cue
            'end' => 103000,
        ];
        $v = array_merge($defaults, $overrides);

        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getBreaksCount')->willReturn((int) $v['breaksCount']);
        $line->method('getLongestBreak')->willReturn((int) $v['longestBreak']);
        $line->method('getCharCount')->willReturn((int) $v['charCount']);
        $line->method('getCharPerSec')->willReturn((float) $v['charPerSec']);
        $line->method('getBreakRatio')->willReturn((float) $v['breakRatio']);
        $line->method('getDuration')->willReturn((int) $v['duration']);
        $line->method('isLyric')->willReturn((bool) $v['isLyric']);
        $line->method('getStart')->willReturn((int) $v['start']);
        $line->method('getEnd')->willReturn((int) $v['end']);

        return $line;
    }
}
