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
use App\MediaProcessing\Subtitles\FixingPlugins\MoveSdhUp;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * MoveSdhUp lifts a *crowded* SDH cue to the top of frame ({\an8}). "Crowded" means the
 * cue (or the one before it) is too fast given the surrounding timing. Intent is asserted
 * on the {\an8} prefix and the totalCrowdedSdh counter.
 *
 * The prefix literal in the plugin is the double-quoted "{\an8}", i.e. the six bytes
 * {\an8} (\a is not a PHP escape), matched here with a single-quoted string.
 */
final class MoveSdhUpTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private MoveSdhUp $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->MOVE_SDH_UP_ENABLED = true;
        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MoveSdhUp($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Crowded SDH cue is lifted to {\an8}

    public function testRunMovesCrowdedSdhCueUp(): void
    {
        // idealEnd(1500)+GAP(25)-allowance(500) = 1025 > next.start(1000). Too fast
        $line = $this->crowdedSdhLine();
        $next = $this->neighbor(start: 1000);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertStringStartsWith('{\an8}', $line->getText());
        $this->assertSame(1, $this->stats->totalCrowdedSdh);
    }

    // Disabled: still counted, but NOT prefixed

    public function testRunCountsButDoesNotPrefixWhenMoveDisabled(): void
    {
        $this->config->MOVE_SDH_UP_ENABLED = false;

        $line = $this->crowdedSdhLine();
        $next = $this->neighbor(start: 1000);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertStringStartsNotWith('{\an8}', $line->getText());
        $this->assertSame(1, $this->stats->totalCrowdedSdh); // still flagged as crowded
    }

    // Not crowded. Left where it is

    public function testRunLeavesUncrowdedSdhCueAlone(): void
    {
        // idealEnd(900)+25-500 = 425 is NOT > next.start(1000). Not too fast
        $line = $this->crowdedSdhLine(idealEnd: 900);
        $next = $this->neighbor(start: 1000);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertStringStartsNotWith('{\an8}', $line->getText());
        $this->assertSame(0, $this->stats->totalCrowdedSdh);
    }

    // Already at top of frame. Skipped

    public function testRunSkipsCueAlreadyAn8(): void
    {
        $line = $this->crowdedSdhLine(isAn8: true);
        $next = $this->neighbor(start: 1000);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertStringStartsNotWith('{\an8}', $line->getText());
        $this->assertSame(0, $this->stats->totalCrowdedSdh);
    }

    // Not SDH. Skipped

    public function testRunSkipsNonSdhCue(): void
    {
        $line = $this->crowdedSdhLine(isSdh: false);
        $next = $this->neighbor(start: 1000);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertStringStartsNotWith('{\an8}', $line->getText());
        $this->assertSame(0, $this->stats->totalCrowdedSdh);
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function crowdedSdhLine(bool $isSdh = true, bool $isAn8 = false, int $idealEnd = 1500): SrtLine
    {
        $tracked = 'SDH text';

        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturnCallback(function () use (&$tracked): string {
            return $tracked;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$tracked): void {
            $tracked = $t;
        });
        $line->method('isSdh')->willReturn($isSdh);
        $line->method('isAn8')->willReturn($isAn8);
        $line->method('getCharCount')->willReturn(0); // makes allowance == idealDuration
        $line->method('getIdealDuration')->willReturn(500);
        $line->method('getIdealEnd')->willReturn($idealEnd);
        $line->method('getStart')->willReturn(1000);

        return $line;
    }

    /**
     * A trailing non-SDH cue: the plugin only reads getStart()/isAn8()/isSdh() off
     * it, and it is skipped on its own iteration (not SDH).
     *
     * @return SrtLine&MockObject
     */
    private function neighbor(int $start): SrtLine
    {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturn('next');
        $line->method('getStart')->willReturn($start);
        $line->method('isAn8')->willReturn(false);
        $line->method('isSdh')->willReturn(false);
        $line->method('getIdealDuration')->willReturn(500);
        $line->method('getIdealEnd')->willReturn($start + 500);
        $line->method('getCharCount')->willReturn(0);

        return $line;
    }
}
