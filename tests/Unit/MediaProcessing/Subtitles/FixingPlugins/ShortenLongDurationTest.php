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
use App\MediaProcessing\Subtitles\FixingPlugins\ShortenLongDuration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ShortenLongDurationTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&MockObject */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private ShortenLongDuration $plugin;
    private FixReportCollector $reports;

    protected function setUp(): void
    {
        // Real options. Readonly MAX_DURATION=8000, MAX_DURATION_MUSIC=10000 are hardcoded.
        // SHORTEN_LONG_DURATION_ENABLED defaults to false; we toggle it per test.
        $this->config = new SubFixerOptions();
        $this->config->SHORTEN_LONG_DURATION_ENABLED = true;

        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->reports = new FixReportCollector();
        $this->plugin = new ShortenLongDuration($this->config, $this->printer, $this->reports, $utils, $srtLineFactory);

        $this->srtFile = $this->createMock(SrtFile::class);
        $this->stats = new SubFixerStats();

        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }


    // No-op when duration is within limits

    public function testRunDoesNothingWhenDurationIsWithinLimits(): void
    {
        $line = $this->createLine(0, 1000, 5000, false); // 4s < 8s max
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(5000, $line->getEnd());
    }

    // Shorten non-lyric

    public function testRunShortensNonLyricLineExceedingMaxDuration(): void
    {
        $line = $this->createLine(0, 1000, 12000, false); // 11s > 8s max
        $this->configureLines([$line]);

        $this->plugin->run();

        // 1000 + 8000 = 9000
        $this->assertSame(9000, $line->getEnd());
    }

    // Shorten lyric

    public function testRunShortensLyricLineExceedingMaxMusicDuration(): void
    {
        $line = $this->createLine(0, 1000, 15000, true); // 14s > 10s music max
        $this->configureLines([$line]);

        $this->plugin->run();

        // 1000 + 10000 = 11000
        $this->assertSame(11000, $line->getEnd());
    }

    // Lyric under music limit not shortened even if over regular limit

    public function testRunDoesNotShortenLyricUnderMusicLimit(): void
    {
        // 9s lyric: exceeds MAX_DURATION (8) but not MAX_DURATION_MUSIC (10)
        $line = $this->createLine(0, 1000, 10000, true);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(10000, $line->getEnd());
    }

    // Only non-lyric condition

    public function testRunDoesNotShortenNonLyricUnderMaxDuration(): void
    {
        $line = $this->createLine(0, 1000, 8000, false); // exactly 7s. No change
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(8000, $line->getEnd());
    }

    // The two limits, at their boundaries

    public function testACueExactlyAtTheLimitIsLeftAlone(): void
    {
        // `duration > MAX. Shorten`: exactly the limit is not over it, and clamping it
        // anyway would rewrite every file that already conforms.
        $line = $this->createLine(0, 1000, 1000 + $this->config->MAX_DURATION, false);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(1000 + $this->config->MAX_DURATION, $line->getEnd());
    }

    public function testACueOneMillisecondOverTheLimitIsClampedToIt(): void
    {
        $line = $this->createLine(0, 1000, 1000 + $this->config->MAX_DURATION + 1, false);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(1000 + $this->config->MAX_DURATION, $line->getEnd());
    }

    public function testALyricExactlyAtTheMusicLimitIsLeftAlone(): void
    {
        $line = $this->createLine(0, 1000, 1000 + $this->config->MAX_DURATION_MUSIC, true);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(1000 + $this->config->MAX_DURATION_MUSIC, $line->getEnd());
    }

    public function testALyricOneMillisecondOverTheMusicLimitIsClampedToIt(): void
    {
        $line = $this->createLine(0, 1000, 1000 + $this->config->MAX_DURATION_MUSIC + 1, true);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame(1000 + $this->config->MAX_DURATION_MUSIC, $line->getEnd());
    }

    public function testTheClampIsMeasuredFromTheCuesOwnStartNotFromZero(): void
    {
        // An hour into the file: a clamp that forgot the start would send the cue back
        // to the beginning of the subtitle.
        $start = 3_600_000;
        $line = $this->createLine(0, $start, $start + 30_000, false);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertSame($start + $this->config->MAX_DURATION, $line->getEnd());
    }

    public function testTheWholePassIsSkippedWhenTheFeatureIsOff(): void
    {
        // The knob is read once per run, before the loop, and a long cue is left
        // exactly as long as it was.
        $this->config->SHORTEN_LONG_DURATION_ENABLED = false;
        $line = $this->createLine(0, 1000, 60_000, false);
        $this->srtFile->method('getLines')->willReturn([$line]);
        // The early return also skips the write-back, which is the tell.
        $this->srtFile->expects($this->never())->method('setLines');

        $this->plugin->run();

        $this->assertSame(60_000, $line->getEnd());
    }

    public function testEachCueIsJudgedOnItsOwnAcrossAFile(): void
    {
        $short = $this->createLine(0, 0, 2_000, false);
        $longDialogue = $this->createLine(1, 10_000, 40_000, false);
        $longLyric = $this->createLine(2, 50_000, 90_000, true);
        $this->configureLines([$short, $longDialogue, $longLyric]);

        $this->plugin->run();

        $this->assertSame(2_000, $short->getEnd());
        $this->assertSame(10_000 + $this->config->MAX_DURATION, $longDialogue->getEnd());
        $this->assertSame(50_000 + $this->config->MAX_DURATION_MUSIC, $longLyric->getEnd());
    }

    public function testALongCueIsReportedSoTheUserCanSeeWhatWasCut(): void
    {
        // The report is the only record that a cue was shortened; a silent clamp is a
        // timing change nobody asked to review.
        $this->srtFile->realPath = '/media/Show - S01E01.en.srt';
        $line = $this->createLine(0, 1000, 40_000, false);
        $this->configureLines([$line]);

        $this->plugin->run();

        $this->assertArrayHasKey('Duration Too Long', $this->reports->sections());
        // The file the cue came from, so a report over a whole directory is actionable.
        $this->assertStringContainsString('Show - S01E01.en.srt', $this->reports->sections()['Duration Too Long'] ?? '');
    }

    // Helpers

    /**
     * @param SrtLine[] $lines
     */
    private function configureLines(array $lines): void
    {
        $this->srtFile->method('getLines')->willReturn($lines);
        $this->srtFile->expects($this->once())->method('setLines')->with($lines);
    }

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(int $key, int $start, int $end, bool $isLyric): SrtLine
    {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedEnd = $end;

        $line->method('getKey')->willReturn($key);
        $line->method('setKey')->willReturnCallback(function (int $k) {});
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd) {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd) {
            $trackedEnd = $e;
        });
        $line->method('getDuration')->willReturnCallback(function () use (&$trackedEnd, $start) {
            return $trackedEnd - $start;
        });
        $line->method('isLyric')->willReturn($isLyric);

        return $line;
    }
}
