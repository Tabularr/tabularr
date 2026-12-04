<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * ConsoleReportPrinter is SubFixer's presentation layer: it turns colors, notices
 * and SubFixerStats into console strings. The tests feed a known outcome and assert the
 * rendered text. The ANSI codes color() emits, what formattedNotice/warningHeader
 * build, and the totals table printFileReport prints.
 */
final class ConsoleReportPrinterTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->printer = new ConsoleReportPrinter($this->config, new SubFixerTextTools($this->config));
    }

    // color() ANSI mapping

    public function testColorReturnsResetForEmpty(): void
    {
        $this->assertSame("\e[0m", $this->printer->color());
    }

    public function testColorMapsForegroundWithDefaultBackground(): void
    {
        // "light red" fg (\e[1;31) with the default black background (;40m).
        $this->assertSame("\e[1;31;40m", $this->printer->color('light red'));
    }

    public function testColorMapsForegroundAndExplicitBackground(): void
    {
        // "white" fg (\e[1;37) with an explicit "green" background (;42m).
        $this->assertSame("\e[1;37;42m", $this->printer->color('white', 'green'));
    }

    // formattedNotice()

    public function testFormattedNoticeIsEmptyWhenNothingToSay(): void
    {
        $this->assertSame('', $this->printer->formattedNotice());
    }

    public function testFormattedNoticeRendersNoticeAndText(): void
    {
        $out = $this->printer->formattedNotice('red', 'Skipped:', 'light gray', 'because reasons');

        $this->assertStringContainsString('Skipped:', $out);
        $this->assertStringContainsString('because reasons', $out);
        // The notice label is padded to the column width before the body.
        $this->assertStringContainsString(str_pad('Skipped:', $this->config->COLUMN_WIDTH), $out);
        $this->assertStringEndsWith("\e[0m" . PHP_EOL, $out);
    }

    // warningHeader()

    public function testWarningHeaderRendersTitleTimestampAndMessage(): void
    {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('getTxtStart')->willReturn('00:01:02,500');

        $out = $this->printer->warningHeader($line, 'light red', 'black', 'Merge Skipped:', false, 'light gray', 'black', 'gap too big');

        $this->assertStringContainsString('Merge Skipped:', $out);
        $this->assertStringContainsString('00:01:02,500', $out);
        $this->assertStringContainsString('gap too big', $out);
    }

    // printFileReport()

    public function testPrintFileReportRendersTheTable(): void
    {
        $fileStats = new SubFixerStats();
        $fileStats->totalLines = 10;
        $fileStats->newTotalLines = 10;
        $fileStats->totalModified = 5;
        $fileStats->totalMergedTooFast = 2;

        $out = $this->capture(fn() => $this->printer->printFileReport($fileStats));

        // The table was printed with those numbers.
        $this->assertStringContainsString('Total lines', $out);
        $this->assertStringContainsString('Modified lines', $out);
        // 5 modified / 10 new lines to 50.00% in the percent column.
        $this->assertStringContainsString('50.00%', $out);
    }

    public function testAReportWithNoSurvivingCuesPrintsADashPercentage(): void
    {
        $stats = new SubFixerStats();
        $stats->totalLines = 2;
        $stats->totalEmptyRemoved = 2;

        $output = $this->capture(fn() => $this->printer->printFileReport($stats));

        self::assertStringContainsString(str_pad('Modified lines', 32) . str_pad('0', 6) . str_pad('-', 8) . PHP_EOL, $output);
    }

    public function testWarningHeaderIncludesTheLiveTaggedRtlCueWhenRequested(): void
    {
        $line = self::createStub(SrtLine::class);
        $line->method('getTxtStart')->willReturn('00:01:02,500');
        $line->method('getText')->willReturn('{\an8}<i>שלום עולם</i>');

        $output = $this->printer->warningHeader($line, 'light red', 'black', 'Warning', true);

        self::assertStringEndsWith('{\an8}<i>שלום עולם</i>' . PHP_EOL . PHP_EOL, $output);
    }

    // Helpers

    private function capture(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $out = ob_get_clean();
        }
        return $out === false ? '' : $out;
    }
}
