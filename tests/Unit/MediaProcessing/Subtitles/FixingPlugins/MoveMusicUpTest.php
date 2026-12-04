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
use App\MediaProcessing\Subtitles\FixingPlugins\MoveMusicUp;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class MoveMusicUpTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private MoveMusicUp $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->config->MOVE_LYRICS_UP_ENABLED = true;

        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new MoveMusicUp($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->plugin->newFileInit($this->srtFile, new SubFixerStats());
    }


    // Skipped when not a lyric

    public function testRunSkipsNonLyricLine(): void
    {
        $line = $this->createLine('Hello', false, false, 10.0, true);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        // Text should not be prefixed
        $this->assertStringNotContainsString('{\\an8}', $line->getText());
    }

    // Skips when disabled

    public function testRunSkipsWhenMoveLyricsUpDisabled(): void
    {
        $this->config->MOVE_LYRICS_UP_ENABLED = false;

        $line = $this->createLine('♪ Song ♪', true, false, 10.0, true);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringNotContainsString('{\\an8}', $line->getText());
    }

    // Moves up when conditions met

    public function testRunMovesMusicUpWhenCrowdedAndTooFast(): void
    {
        $line = $this->createLine('♪ Song ♪', true, true, 25.0, true); // lyric, crowded, too fast
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringStartsWith('{\\an8}', $line->getText());
    }

    public function testRunMovesMusicUpWhenOverlapping(): void
    {
        // end > start means "overlapping" per the plugin logic
        $line = $this->createLine('♪ Song ♪', true, false, 10.0, true);
        // Simulate end > start (the check is $line->getEnd() > $line->getStart())
        $line->method('getEnd')->willReturn(5000);
        $line->method('getStart')->willReturn(1000);

        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringStartsWith('{\\an8}', $line->getText());
    }

    // Does not move when conditions not met

    public function testRunDoesNotMoveLyricWhenNotCrowdedAndNotTooFast(): void
    {
        $line = $this->createLine('♪ Song ♪', true, false, 10.0, false); // lyric, not crowded, slow
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertStringNotContainsString('{\\an8}', $line->getText());
    }

    // Helpers

    /**
     * @return SrtLine&MockObject
     */
    private function createLine(
        string $text,
        bool   $isLyric,
        bool   $isCrowded,
        float  $charPerSec,
        bool   $endGreaterThanStart = true,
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
        $line->method('isLyric')->willReturn($isLyric);
        $line->method('isCrowded')->willReturn($isCrowded);
        $line->method('getCharPerSec')->willReturn($charPerSec);

        if ($endGreaterThanStart) {
            $line->method('getEnd')->willReturn(5000);
            $line->method('getStart')->willReturn(1000);
        } else {
            $line->method('getEnd')->willReturn(1000);
            $line->method('getStart')->willReturn(5000);
        }

        return $line;
    }
}
