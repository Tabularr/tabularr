<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What the report does when the pipeline legitimately empties a cue, or a whole file.
 *
 * Both behaviors below were defects, and both were reachable in production: FixSubtitleFiles
 * exposes `remove_translator_notes` as a checkbox, and a subtitle whose cues are all
 * translator notes empties completely.
 *
 * The crash. Every percentage row in `printStatsTable()` divided by
 * `SubFixerStats::$newTotalLines`. At 0 that was an uncaught `DivisionByZeroError`. Not a `Result`
 * failure, a fatal that killed the run mid-report. 15 rows had the shape; one guarded
 * `percentColumn()` helper now owns all of them.
 *
 * The false alarm. `SrtLine::updateBreakRatio()` printed a red
 * "ERROR: Cannot Determine Break Ratio" whenever `getLongestBreak()` was 0. Trivially true
 * for an empty line, so it fired ~3x for every emptied cue on a completely normal path.
 *
 * Neither was caused by the translator-note reorder; both reproduce on the code that
 * predates it. They had simply never been reachable in a covered configuration, which is
 * why {@see SubFixerGoldenTest} froze the ERROR blocks as if they were the contract.
 */
final class EmptiedFileReportTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        $this->tempDir = null;

        parent::tearDown();
    }

    /**
     * The crash. Before the guard this threw DivisionByZeroError out of
     * ConsoleReportPrinter::printStatsTable() and never returned.
     */
    public function testAFileWhoseEveryCueIsRemovedDoesNotCrashTheReport(): void
    {
        $console = $this->capture("1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n");

        // Reaching this line at all is the assertion: the run completed instead of dying.
        self::assertStringContainsString('Total lines', $console);
    }

    /** 0/0 is undefined, so the percentage columns say so rather than claiming 0.00%. */
    public function testPercentageColumnsShowADashRatherThanAFabricatedZeroPercent(): void
    {
        $console = self::stripAnsi($this->capture("1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n"));

        self::assertMatchesRegularExpression('/Short lines\s+0\s+-/', $console);
        self::assertStringNotContainsString('0.00%', $console);
    }

    /** The false alarm: an emptied cue is normal, not an error. */
    public function testEmptyingACueDoesNotPrintABreakRatioError(): void
    {
        $console = $this->capture("1\n00:00:01,000 --> 00:00:04,000\n(T/N: a note)\n");

        self::assertStringNotContainsString('cannot determine the break ratio', $console);
    }

    /**
     * The other half of the diagnostic, so the fix narrows it rather than deletes it. A line
     * that HAS text but yields no break must still warn, that is what the check is for, and
     * a guard that silenced it too would be indistinguishable from deleting the check.
     *
     * The break length is measured on the *cleaned* text
     * (`getLongestLineCharCount($this->getTextClean())`), while the new guard tests the *raw*
     * text. So this is a cue that is raw-non-empty yet cleans away to nothing. A positioning
     * tag with no words is one; a lone "♪" is another. A single long word is NOT: it cleans
     * to itself and reports a break of its own length, which is why it never warned.
     */
    public function testALineWithTextButNoDeterminableBreakStillWarns(): void
    {
        $console = $this->capture("1\n00:00:01,000 --> 00:00:04,000\n" . '{\an8}' . "\n");

        self::assertStringContainsString('cannot determine the break ratio', $console);
    }

    /** Percentages must stay real whenever there is anything to divide by. */
    public function testANormalFileStillGetsRealPercentages(): void
    {
        $console = self::stripAnsi($this->capture(
            "1\n00:00:01,000 --> 00:00:04,000\nShe left before dawn.\n"
            . "\n2\n00:00:05,000 --> 00:00:08,000\nNobody came for us.\n",
        ));

        self::assertStringContainsString('%', $console);
        self::assertStringNotContainsString('cannot determine the break ratio', $console);
    }

    /** Push an SRT body through a real pipeline and return everything it printed. */
    private function capture(string $body): string
    {
        $this->tempDir = $this->createTemporaryDirectory('subfixer-empty');
        $file = $this->tempDir . '/x.srt';
        file_put_contents($file, $body);

        $factory = SubFixerPipelines::factory();
        $created = $factory->create(new SubFixerOptions(['remove-translator-notes' => true]));
        self::assertFalse($created->isFailure(), 'pipeline wiring failed: ' . $created->getMessage());

        ob_start();
        try {
            $factory->createSrtFile($created->getValue(), $file)->process();
        } finally {
            $console = (string) ob_get_clean();
        }

        return $console;
    }

    private static function stripAnsi(string $s): string
    {
        // Delegates to the single owner of the escape pattern rather than keeping a
        // second copy of the regex in a test helper.
        return DisplayUtils::stripColor($s);
    }
}
