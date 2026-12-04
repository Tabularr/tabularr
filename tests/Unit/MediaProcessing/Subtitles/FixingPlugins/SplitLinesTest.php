<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Fixing\CueTextTransformer;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use App\MediaProcessing\Subtitles\FixingPlugins\SplitLines;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * SplitLines takes a cue whose text is too long to fit one cue and cuts it into
 * two separate cues at a sentence boundary. Growing the cue list. The tests
 * assert that intent on REAL cue objects (SplitLines duplicates a cue with
 * `clone`, which only behaves correctly on a real SrtLine, and it reads a dozen
 * derived metrics that only the real formatting pass computes): a long,
 * punctuated cue becomes two cues; a short cue and a disabled toggle leave the
 * list at one.
 */
final class SplitLinesTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;
    private SubFixerTextTools $utils;
    private CueAnalyzer $analyzer;
    private CueTextTransformer $transformer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SplitLines $plugin;
    private SubFixerStats $stats;

    /** @var SrtLine[] Backing store the mock SrtFile reads/writes. */
    private array $working = [];

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions(); // SPLIT_LONG_LINES_ENABLED + MODIFY_LINES_ENABLED default on

        $this->printer = self::createStub(ConsoleReportPrinter::class);
        $this->printer->method('color')->willReturn('');
        $this->utils = new SubFixerTextTools($this->config);
        $this->analyzer = new CueAnalyzer();
        $this->transformer = new CueTextTransformer($this->utils, $this->printer, new FixReportCollector());

        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new SplitLines($this->config, $this->printer, new FixReportCollector(), $this->utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->srtFile->method('getLines')->willReturnCallback(function () {
            return $this->working;
        });
        $this->srtFile->method('setLines')->willReturnCallback(function (array $l): void {
            /** @var SrtLine[] $l */
            $this->working = $l;
        });

        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Long punctuated cue splits into two

    public function testRunSplitsLongLineIntoTwoCues(): void
    {
        // ~98 clean chars (> TOO_MANY_CHARS_FORCE_SPLIT 90), low chars/sec over 20s,
        // with a mid-cue sentence boundary to split on.
        $text = 'This is the very first sentence in here. And now this is the second full sentence over there today.';
        $line = $this->buildLine($text, 1000, 21000);
        $this->working = [$line];
        $this->assertCount(1, $this->working);

        $this->plugin->run();

        // The single cue became at least two cues.
        $this->assertGreaterThanOrEqual(2, count($this->working));
        $this->assertGreaterThanOrEqual(1, $this->stats->totalSplitTooLong);
    }

    // Short cue is not split

    public function testRunLeavesShortLineAsOneCue(): void
    {
        $line = $this->buildLine('A short simple line.', 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        $this->assertCount(1, $this->working);
        $this->assertSame(0, $this->stats->totalSplitTooLong);
    }

    // Disabled toggle suppresses splitting

    public function testRunDoesNotSplitWhenDisabled(): void
    {
        $this->config->SPLIT_LONG_LINES_ENABLED = false;

        $text = 'This is the very first sentence in here. And now this is the second full sentence over there today.';
        $line = $this->buildLine($text, 1000, 21000);
        $this->working = [$line];

        $this->plugin->run();

        $this->assertCount(1, $this->working);
        $this->assertSame(0, $this->stats->totalSplitTooLong);
    }

    // Helpers

    private function buildLine(string $text, int $start, int $end): SrtLine
    {
        $line = new SrtLine(
            $this->config,
            $this->printer,
            $this->srtFile,
            $this->utils,
            $this->analyzer,
            $this->transformer,
            0,
            1,
            '00:00:01,000',
            '00:00:21,000',
            $start,
            $end,
            $text,
        );
        // Populate derived fields (charCount, charPerSec, …); the constructor only
        // stores the raw text. getLines() is still empty here, so the overlap pass
        // is a safe no-op.
        $line->setText($text);

        return $line;
    }
}
