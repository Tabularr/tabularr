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
use App\MediaProcessing\Subtitles\FixingPlugins\FixSdh;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * FixSdh normalizes a bracketed SDH cue to `[text]` (optionally lifted to {\an8}) and,
 * when the cue also carries dialogue outside the brackets, splits that dialogue onto a new
 * cue. Intent is asserted on the rewritten text, the {\an8} prefix, and the split
 * counters/cue count.
 */
final class FixSdhTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private FixSdh $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->SPLIT_SDH_LINES_ENABLED = true;
        $this->config->MOVE_SDH_UP_ENABLED = false; // default off unless a test flips it
        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        $utils->method('cleanLine')->willReturnArgument(0);

        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new FixSdh($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Disabled. Cue is left untouched

    public function testRunLeavesSdhUntouchedWhenSplittingDisabled(): void
    {
        $this->config->SPLIT_SDH_LINES_ENABLED = false;

        $line = $this->createLine('[door creaks]');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('[door creaks]', $line->getText());
    }

    // Pure SDH cue normalized to [text]

    public function testRunNormalizesPureSdhCue(): void
    {
        $line = $this->createLine('[door creaks]');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('[door creaks]', $line->getText());
    }

    // Pure SDH cue lifted to {\an8} when moving is enabled

    public function testRunPrefixesAn8WhenMoveSdhUpEnabled(): void
    {
        $this->config->MOVE_SDH_UP_ENABLED = true;

        $line = $this->createLine('[door creaks]');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('{\an8}[door creaks]', $line->getText());
    }

    // Mixed cue. Dialogue split onto a new cue

    public function testRunSplitsDialogueBeforeBracketsOntoNewCue(): void
    {
        $captured = null;
        $line = $this->createLine('Hello [gasps]');
        $this->srtFile->method('getLines')->willReturn([$line]);
        $this->srtFile->method('setLines')->willReturnCallback(function (array $lines) use (&$captured): void {
            $captured = $lines;
        });

        $this->plugin->run();

        $this->assertIsArray($captured);
        $this->assertCount(2, $captured);
        $this->assertSame(1, $this->stats->totalSplitMixed);
        $this->assertSame(0, $this->stats->totalSplitRemoved);
    }

    // Cue without brackets is ignored

    public function testRunIgnoresCueWithoutBrackets(): void
    {
        $line = $this->createLine('Just plain dialogue');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('Just plain dialogue', $line->getText());
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(string $text): SrtLine
    {
        $tracked = $text;

        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('getKey')->willReturn(0);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getText')->willReturnCallback(function () use (&$tracked): string {
            return $tracked;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$tracked): void {
            $tracked = $t;
        });
        $line->method('getOrigText')->willReturn($text);
        $line->method('setSdhSplit')->willReturnCallback(function (bool $b): void {});

        return $line;
    }
}
