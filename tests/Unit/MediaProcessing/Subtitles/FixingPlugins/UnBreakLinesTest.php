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
use App\MediaProcessing\Subtitles\FixingPlugins\UnBreakLines;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class UnBreakLinesTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private UnBreakLines $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new UnBreakLines($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->plugin->newFileInit($this->srtFile, new SubFixerStats());
    }


    // Skip single-line text

    public function testRunSkipsSingleLineText(): void
    {
        $line = $this->createLine('Hello world', 1); // breaksCount = 1
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame('Hello world', $line->getText());
    }

    // Unbreak when under char limit

    public function testRunUnbreaksMultiLineUnderCharLimit(): void
    {
        // MAX_CHAR_UNBREAK = 45, charCount = 20 (< 45), breaksCount = 2 (≥ 2)
        $line = $this->createLine("Hello\nworld", 2, 20, 'clean text');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringNotContainsString("\n", $line->getText());
    }

    // Skip when over char limit

    public function testRunSkipsWhenOverCharLimit(): void
    {
        $line = $this->createLine("Very long subtitle text\nsecond line", 2, 100, 'clean text');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringContainsString("\n", $line->getText());
    }

    // Skip special breaks

    public function testRunSkipsBracketWrappedText(): void
    {
        $line = $this->createLine("[SDH]\nNormal text", 2, 20, '[SDH]');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringContainsString("\n", $line->getText());
    }

    public function testRunSkipsEpisodeText(): void
    {
        $line = $this->createLine("Episode 1\nPreviously on...", 2, 20, 'cleaned', 'episode text');
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringContainsString("\n", $line->getText());
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        string $text,
        int    $breaksCount,
        int    $charCount = 100,
        string $textCleanStripTags = '',
        string $textClean = '',
    ): SrtLine {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);

        $trackedText = $text;

        $line->method('getKey')->willReturn(0);
        $line->method('setKey')->willReturnCallback(function (int $k) {});
        $line->method('getText')->willReturnCallback(function () use (&$trackedText) {
            return $trackedText;
        });
        $line->method('setText')->willReturnCallback(function (string $t) use (&$trackedText) {
            $trackedText = $t;
        });
        $line->method('getBreaksCount')->willReturn($breaksCount);
        $line->method('getCharCount')->willReturn($charCount);
        $line->method('getTextCleanStripTags')->willReturn($textCleanStripTags);
        $line->method('getTextClean')->willReturn($textClean);
        $trackedDoUnBreak = false;
        $line->method('shouldUnBreak')->willReturnCallback(function () use (&$trackedDoUnBreak) {
            return $trackedDoUnBreak;
        });
        $line->method('setShouldUnBreak')->willReturnCallback(function (bool $v) use (&$trackedDoUnBreak) {
            $trackedDoUnBreak = $v;
        });

        return $line;
    }
}
