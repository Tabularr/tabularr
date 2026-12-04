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
use App\MediaProcessing\Subtitles\FixingPlugins\FixMusic;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * FixMusic normalizes a musical cue to `♪ <i>text</i> ♪` and, when the cue also carries
 * dialogue outside the notes, splits that dialogue onto a new cue. Intent is asserted on
 * the rewritten text, the number of resulting cues, and the split counters.
 */
final class FixMusicTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private FixMusic $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->SPLIT_MUSIC_LINES_ENABLED = true;
        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        // cleanLine gates the split path: a non-empty result means "there is real
        // dialogue to peel off". Echo the input so any leftover text counts as present.
        $utils->method('cleanLine')->willReturnArgument(0);

        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new FixMusic($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Disabled. The cue is left untouched

    public function testRunLeavesMusicUntouchedWhenSplittingDisabled(): void
    {
        $this->config->SPLIT_MUSIC_LINES_ENABLED = false;

        $line = $this->createLine('♪ hello world ♪');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('♪ hello world ♪', $line->getText());
    }

    // Pure music cue is normalized to ♪ <i>…</i> ♪

    public function testRunNormalizesPureMusicCue(): void
    {
        $line = $this->createLine('♪ hello world ♪');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('♪ <i>hello world</i> ♪', $line->getText());
    }

    public function testRunStripsExistingItalicTagsInsideNotes(): void
    {
        // Italic tags between the notes are stripped, then re-applied once.
        $line = $this->createLine('♪ <i>hello</i> ♪');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('♪ <i>hello</i> ♪', $line->getText());
    }

    // Mixed cue. Dialogue is split onto a second cue

    public function testRunSplitsDialogueBeforeNotesOntoNewCue(): void
    {
        $captured = null;
        $line = $this->createLine('Hey ♪ la la ♪');
        $this->srtFile->method('getLines')->willReturn([$line]);
        $this->srtFile->method('setLines')->willReturnCallback(function (array $lines) use (&$captured): void {
            $captured = $lines;
        });

        $this->plugin->run();

        $this->assertIsArray($captured);
        $this->assertCount(2, $captured); // original music cue + split dialogue cue
        $this->assertSame(1, $this->stats->totalSplitMixed);
        $this->assertSame(0, $this->stats->totalSplitRemoved);
    }

    // A non-music cue is ignored

    public function testRunIgnoresCueWithoutMusicNotes(): void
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
        $line->method('isLyric')->willReturn(false);
        $line->method('setLyricSplit')->willReturnCallback(function (bool $b): void {});

        return $line;
    }
}
