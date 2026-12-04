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
use App\MediaProcessing\Subtitles\FixingPlugins\BreakLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * BreakLines inserts a soft line break ("\n") into a single-line cue that is too
 * wide to sit on one row, splitting it into two balanced rows. The tests assert
 * that intent on REAL cue objects (so char counts, ratios and cleaned text are
 * the production values): a long single-line cue gains a break; a short cue and
 * a disabled toggle leave the cue on one line.
 *
 * Real {@see SrtLine} objects are used rather than mocks because BreakLines reads
 * a dozen derived metrics (charCount, breakRatio, longestBreak, …) that only the
 * real formatting pass computes correctly, and no cloning is involved here.
 */
final class BreakLinesTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;
    private SubFixerTextTools $utils;
    private CueAnalyzer $analyzer;
    private CueTextTransformer $transformer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private BreakLines $plugin;

    /** @var SrtLine[] Backing store the mock SrtFile reads/writes. */
    private array $working = [];

    protected function setUp(): void
    {
        $this->useConfig(new SubFixerOptions()); // BREAK_LONG_LINES_ENABLED defaults on
    }

    /** Builds the plugin and its collaborators on one set of options. */
    private function useConfig(SubFixerOptions $config): void
    {
        $this->config = $config;

        $this->printer = self::createStub(ConsoleReportPrinter::class);
        $this->printer->method('color')->willReturn('');
        $this->utils = new SubFixerTextTools($this->config);
        $this->analyzer = new CueAnalyzer();
        $this->transformer = new CueTextTransformer($this->utils, $this->printer, new FixReportCollector());

        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new BreakLines($this->config, $this->printer, new FixReportCollector(), $this->utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->srtFile->method('getLines')->willReturnCallback(function () {
            return $this->working;
        });
        $this->srtFile->method('setLines')->willReturnCallback(function (array $l): void {
            /** @var SrtLine[] $l */
            $this->working = $l;
        });

        $this->plugin->newFileInit($this->srtFile, new SubFixerStats());
    }

    // Long single-line cue gains a break

    public function testRunBreaksLongSingleLine(): void
    {
        $text = 'The quick brown fox jumped over the lazy dog while the cat slept.';
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];
        // Precondition: the cue starts on a single row.
        $this->assertStringNotContainsString("\n", $line->getText());

        $this->plugin->run();

        // A soft break was inserted, so it now occupies two rows.
        $this->assertStringContainsString("\n", $line->getText());
    }

    // Short cue is left on one line

    public function testRunLeavesShortLineUntouched(): void
    {
        $line = $this->buildLine('Hello there world.', 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        $this->assertStringNotContainsString("\n", $line->getText());
    }

    // Disabled toggle suppresses breaking

    public function testRunDoesNotBreakWhenDisabled(): void
    {
        $this->config->BREAK_LONG_LINES_ENABLED = false;

        $text = 'The quick brown fox jumped over the lazy dog while the cat slept.';
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        $this->assertStringNotContainsString("\n", $line->getText());
    }

    public function testACueAtTheBreakWidthStaysOnOneRow(): void
    {
        $text = 'A quiet voice carries through the empty room today';
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        self::assertSame([$text, false], [$line->getText(), $line->shouldBreak()]);
    }

    #[DataProvider('taggedAndCombiningCues')]
    public function testWrappingPreservesCueMarkupAndCombiningMarks(string $text, string $expected): void
    {
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        self::assertSame($expected, $line->getText());
    }

    /** @return iterable<string, array{string, string}> */
    public static function taggedAndCombiningCues(): iterable
    {
        yield 'italics' => [
            '<i>The quick brown fox jumped over the lazy dog while the cat slept.</i>',
            "<i>The quick brown fox jumped\nover the lazy dog while the cat slept.</i>",
        ];
        yield 'positioned italics' => [
            '{\an8}<i>The quick brown fox jumped over the lazy dog while the cat slept.</i>',
            "{\\an8}<i>The quick brown fox jumped over\nthe lazy dog while the cat slept.</i>",
        ];
        yield 'combining accents' => [
            "Cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301}",
            "Cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301}\ncafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301} cafe\u{0301}",
        ];
    }

    /** Two lines that each fit the wrap length but add up past the forced wrap length. */
    private const string FITTING_LINES = "Both of us knew the bridge would not hold for long\nso we crossed it before the river rose again";

    public function testKeepLineBreaksLeavesLinesThatFitAsWritten(): void
    {
        $line = $this->buildLine(self::FITTING_LINES, 1000, 6000);
        $this->working = [$line];
        $this->plugin->run();
        self::assertNotSame(self::FITTING_LINES, $line->getText(), 'The forced wrap length rewraps the lines without the switch.');

        $this->useConfig(new SubFixerOptions(['keep-line-breaks' => true]));
        $line = $this->buildLine(self::FITTING_LINES, 1000, 6000);
        $this->working = [$line];
        $this->plugin->run();

        self::assertSame(self::FITTING_LINES, $line->getText());
    }

    /**
     * Trailing spaces draw nothing, so a row that fits the wrap length keeps its break even when
     * spaces after its last word would take it past the length. Measuring them rewrapped such a
     * cue and joined its two sentences with three spaces.
     */
    public function testKeepLineBreaksMeasuresARowWithoutItsTrailingSpaces(): void
    {
        // Without the text rules, which would tidy the spaces before the measure, as a Fix that
        // runs only the line rules does.
        $this->useConfig(new SubFixerOptions(['keep-line-breaks' => true, 'normalize-text' => false, 'restyle-text' => false]));
        $text = "Both of us knew the bridge would not hold for long  
so we crossed it before the river rose again";
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];
        self::assertSame(50, $line->getLongestBreak());

        $this->plugin->run();

        self::assertSame($text, $line->getText(), 'The cue keeps its break, and its two sentences stay apart.');
    }

    public function testKeepLineBreaksStillWrapsALineOverTheWrapLength(): void
    {
        $this->useConfig(new SubFixerOptions(['keep-line-breaks' => true]));
        $text = "Wait.\nThe quick brown fox jumped over the lazy dog while the cat slept.";
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        self::assertNotSame($text, $line->getText());
        foreach (explode("\n", $line->getText()) as $row) {
            self::assertLessThanOrEqual(SubFixerOptions::DEFAULT_TOO_MANY_CHARS_BREAK, strlen($row), $row);
        }
    }

    public function testAnUnbreakableWordIsRetainedAndMarkedForLaterPasses(): void
    {
        $text = str_repeat('a', 90);
        $line = $this->buildLine($text, 1000, 6000);
        $this->working = [$line];

        $this->plugin->run();

        self::assertSame([$text, true], [$line->getText(), $line->cannotBreak()]);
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
            '00:00:06,000',
            $start,
            $end,
            $text,
        );
        // Populate the derived fields (charCount, breakRatio, …); the constructor
        // only stores the raw text. getLines() is still empty here, so the overlap
        // pass is a safe no-op.
        $line->setText($text);

        return $line;
    }
}
