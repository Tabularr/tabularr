<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\ArrayUtils;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\BatchRunReporter;
use App\Tasks\Logging\BatchLogPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * The start banner, the elapsed-time formatter, and the scope the folder-count cache
 * invalidation is aimed at.
 *
 * The banner is the record of what a run was actually configured to do. It is the
 * first thing anyone reads when a job did something unexpected, and the whole of it is
 * eighteen independent `if`s over the run options. An Infection run left every one of those
 * conditions individually deletable (45 escapes in this file): a banner that silently
 * omits "Dry-Run: true", or prints the include filters where the excludes should be,
 * misreports the run to the only person who can tell it was wrong.
 *
 * {@see BatchRunReporterTest} covers the end summary segment by segment. This file does
 * the same for the banner. One fully-configured run compared whole, and one bare run
 * compared whole, so a condition that flips shows up as a line appearing or vanishing.
 */
final class BatchRunReporterBannerTest extends TestCase
{
    private TaskLogCapture $capture;

    #[\Override]
    protected function setUp(): void
    {
        $this->capture = new TaskLogCapture();
    }

    // The start banner

    /**
 * Every option on, every list non-empty and distinct. The banner is compared line
 * by line, so a condition reading its neighbor's option. Or dropping its own
 * line entirely. Cannot pass.
 */
    public function testTheBannerRecordsEveryConfiguredOption(): void
    {
        $reporter = $this->reporter($this->fullyConfiguredOptions(), new ProcessState());
        $reporter->displayScriptStart(SearchMode::FILESYSTEM);

        self::assertSame([
            '-------------------------------',
            'Starting File(s) Scan: 1 file',
            '/media/Show/a.mkv',
            'Starting Folder Scan: 1 folder',
            '/media/Show',
            '',
            'Include Paths: /media/Show/keep',
            'Exclude Paths: /media/Show/drop',
            'Include Filenames: keep-me',
            'Exclude Filenames: drop-me',
            'Include Extensions: mkv',
            'Exclude Extensions: avi',
            'Filters: size>1',
            'Dry-Run: true',
            'Skip Processed: true',
            'File List Source: Disk (named files are always read from disk)',
            'Remove Temporary Tracks: false',
            'Ignore Errors: true',
            'Skip Hidden: false',
            'Write to Log File: false',
            '-------------------------------',
        ], $this->bannerLines());
    }

    /** A long target list names the first five and counts the rest. */
    public function testTheBannerNamesFiveTargetsAndCountsTheRest(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('getFiles')->willReturn(array_map(static fn(int $n): string => '/media/Show/e' . $n . '.mkv', range(1, 8)));
        $runOptions->method('isSkipHidden')->willReturn(true);
        $runOptions->method('isRemoveTempTracks')->willReturn(true);
        $runOptions->method('isWriteLogFile')->willReturn(true);
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $reporter = $this->reporter($runOptions, new ProcessState());
        $reporter->displayScriptStart(SearchMode::DATABASE);

        self::assertSame([
            '-------------------------------',
            'Starting File(s) Scan: 8 files',
            '/media/Show/e1.mkv',
            '/media/Show/e2.mkv',
            '/media/Show/e3.mkv',
            '/media/Show/e4.mkv',
            '/media/Show/e5.mkv',
            '…and 3 more',
            '',
            'File List Source: Library Database (Automatic, as the task chooses for a run a person or a schedule started)',
            '-------------------------------',
        ], $this->bannerLines());
    }

    /**
 * The mirror image: nothing configured. Each line above is present because its own
 * option is set, so a bare run prints only the frame, the blank separator and the
 * source. And three of the eleven flags, which are the ones announced when they
 * are OFF rather than on.
 */
    public function testABareRunPrintsOnlyTheFrameAndTheSource(): void
    {
        $reporter = $this->reporter($this->bareOptions(), new ProcessState());
        $reporter->displayScriptStart(SearchMode::DATABASE);

        self::assertSame([
            '-------------------------------',
            '',
            'File List Source: Library Database (Automatic, as the task chooses for a run a person or a schedule started)',
            'Remove Temporary Tracks: false',
            'Skip Hidden: false',
            'Write to Log File: false',
            '-------------------------------',
        ], $this->bannerLines());
    }

    /**
     * The source line names the source the run used and why: named files, the source a retry
     * kept from the run it retries or a real run kept from its dry run, a choice made for the
     * run, or Automatic for the way the run started. A filesystem scan that found no files and
     * a query that returned none are not the same problem.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: list<string>, 4: string, 5?: int|null, 6?: int|null, 7?: bool}>
     */
    public static function sources(): iterable
    {
        yield 'the task query for a person' => [SearchMode::QUERY, 'automatic', true, [], "File List Source: Library Database, through the task's query (Automatic, as the task chooses for a run a person or a schedule started)"];
        yield 'the listing for a person' => [SearchMode::DATABASE, 'automatic', true, [], 'File List Source: Library Database (Automatic, as the task chooses for a run a person or a schedule started)'];
        yield 'a walk for a person' => [SearchMode::FILESYSTEM, 'automatic', true, [], 'File List Source: Disk (Automatic, as the task chooses for a run a person or a schedule started)'];
        yield 'a walk for a trigger' => [SearchMode::FILESYSTEM, 'automatic', false, [], 'File List Source: Disk (Automatic, because a trigger or another app started the run)'];
        yield 'a walk chosen for the run' => [SearchMode::FILESYSTEM, 'disk', true, [], 'File List Source: Disk (chosen for this run)'];
        yield 'the listing chosen for a trigger run' => [SearchMode::DATABASE, 'database', false, [], 'File List Source: Library Database (chosen for this run)'];
        yield 'the query chosen for the run' => [SearchMode::QUERY, 'Database', true, [], "File List Source: Library Database, through the task's query (chosen for this run)"];
        yield 'named files under Library Database' => [SearchMode::FILESYSTEM, 'database', true, ['/media/a.mkv'], 'File List Source: Disk (named files are always read from disk)'];
        yield 'a walk a retry kept' => [SearchMode::FILESYSTEM, 'disk', true, [], 'File List Source: Disk (kept from run #47, which this run retries)', 47];
        yield 'the listing a retry kept' => [SearchMode::DATABASE, 'database', true, [], 'File List Source: Library Database (kept from run #47, which this run retries)', 47];
        yield 'a retry on Automatic' => [SearchMode::FILESYSTEM, 'automatic', false, [], 'File List Source: Disk (Automatic, because a trigger or another app started the run)', 47];
        yield 'named files a retry names' => [SearchMode::FILESYSTEM, 'disk', true, ['/media/a.mkv'], 'File List Source: Disk (named files are always read from disk)', 47];
        yield 'a walk a real run kept' => [SearchMode::FILESYSTEM, 'disk', true, [], 'File List Source: Disk (kept from dry run #812, which this run runs for real)', null, 812];
        yield 'the listing a real run kept' => [SearchMode::DATABASE, 'database', true, [], 'File List Source: Library Database (kept from dry run #812, which this run runs for real)', null, 812];
        yield 'a real run on Automatic' => [SearchMode::DATABASE, 'automatic', true, [], 'File List Source: Library Database (Automatic, as the task chooses for a run a person or a schedule started)', null, 812];
        yield 'a walk where the library lacks the files' => [SearchMode::FILESYSTEM, 'automatic', true, [], 'File List Source: Disk (Automatic, because a folder of the run is outside every library or its library has not finished its first scan)', null, null, true];
    }

    /** @param list<string> $files */
    #[DataProvider('sources')]
    public function testTheSourceLineNamesTheSourceAndWhy(string $source, string $fileSource, bool $startedByPerson, array $files, string $expected, ?int $retriedJobId = null, ?int $realRunOfJobId = null, bool $walksWhereTheLibraryLacksFiles = false): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('walksWhereTheLibraryLacksFiles')->willReturn($walksWhereTheLibraryLacksFiles);
        $runOptions->method('getRetriedJobId')->willReturn($retriedJobId);
        $runOptions->method('getRealRunOfJobId')->willReturn($realRunOfJobId);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('getFileSource')->willReturn($fileSource);
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn($startedByPerson);
        $reporter = $this->reporter($runOptions, new ProcessState());
        $reporter->displayScriptStart($source);

        self::assertContains($expected, $this->bannerLines());
    }

    // Elapsed time

    /**
 * The elapsed figure is a real duration in the unit that fits it. It is the only
 * number in the summary that is not a count, and reading "0.02 secs" on a run that
 * took an hour would hide the very thing it exists to show.
 *
 * @return iterable<string, array{float, string}>
 */
    public static function elapsedUnits(): iterable
    {
        // Values chosen so the rounded figure has decimals: an exact 2.0 cannot tell
        // round() from floor() or ceil().
        yield 'under a minute' => [1.5, '/\(1\.\d+ secs\)$/'];
        yield 'minutes' => [125.0, '/\(2\.08 mins\)$/'];
        yield 'hours' => [7500.0, '/\(2\.08 hours\)$/'];
    }

    #[DataProvider('elapsedUnits')]
    public function testTheElapsedTimeIsReportedInTheUnitThatFitsIt(float $secondsAgo, string $pattern): void
    {
        $reporter = $this->reporter($this->progressOptions(), new ProcessState());
        $reporter->displayScriptEnd((hrtime(true) / 1_000_000_000) - $secondsAgo);

        $summary = trim($this->capture->flushJobLogBuffer() ?? '');

        self::assertMatchesRegularExpression($pattern, $summary);
    }

    /**
 * A minute is minutes, not seconds. The boundary matters because a run just over it
 * is the common case for a per-title job, and the two branches format differently.
 */
    public function testAMinuteIsAlreadyReportedInMinutes(): void
    {
        $reporter = $this->reporter($this->progressOptions(), new ProcessState());
        $reporter->displayScriptEnd((hrtime(true) / 1_000_000_000) - 63.0);

        self::assertMatchesRegularExpression(
            '/\(1\.05 mins\)$/',
            trim($this->capture->flushJobLogBuffer() ?? ''),
        );
    }

    // Fixtures

    /** @return list<string> */
    private function bannerLines(): array
    {
        $text = $this->capture->flushJobLogBuffer() ?? '';

        // The capture sink frames every entry as `[LEVEL] <timestamp>: <text>`; the
        // banner's claim is the text, not the framing.
        return array_map(
            static fn(string $line): string => (string) preg_replace(
                '/^\[[A-Z]+\] \d{4}-\d{2}-\d{2} [\d:.]+ [+-]\d{2}:\d{2}: /',
                '',
                rtrim($line, "\r"),
            ),
            explode("\n", rtrim($text, "\r\n")),
        );
    }

    private function fullyConfiguredOptions(): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('getFiles')->willReturn(['/media/Show/a.mkv']);
        $runOptions->method('getDirectories')->willReturn(['/media/Show']);
        $runOptions->method('getIncludePaths')->willReturn(['/media/Show/keep']);
        $runOptions->method('getExcludePaths')->willReturn(['/media/Show/drop']);
        $runOptions->method('getIncludeFilenames')->willReturn(['keep-me']);
        $runOptions->method('getExcludeFilenames')->willReturn(['drop-me']);
        $runOptions->method('getIncludeExtensions')->willReturn(['mkv']);
        $runOptions->method('getExcludeExtensions')->willReturn(['avi']);
        $runOptions->method('getFilters')->willReturn(['size>1']);
        $runOptions->method('isDryRun')->willReturn(true);
        $runOptions->method('isSkipProcessed')->willReturn(true);
        $runOptions->method('isRemoveTempTracks')->willReturn(false);
        $runOptions->method('isIgnoreErrors')->willReturn(true);
        $runOptions->method('isSkipHidden')->willReturn(false);
        $runOptions->method('isWriteLogFile')->willReturn(false);

        return $runOptions;
    }

    /**
 * Nothing configured. `isRemoveTempTracks`, `isSkipHidden` and `isWriteLogFile` still print, because
 * those three announce themselves when OFF. The run options default them on.
 */
    private function bareOptions(): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getIncludePaths')->willReturn([]);
        $runOptions->method('getExcludePaths')->willReturn([]);
        $runOptions->method('getIncludeFilenames')->willReturn([]);
        $runOptions->method('getExcludeFilenames')->willReturn([]);
        $runOptions->method('getIncludeExtensions')->willReturn([]);
        $runOptions->method('getExcludeExtensions')->willReturn([]);
        $runOptions->method('getFilters')->willReturn([]);
        $runOptions->method('isDryRun')->willReturn(false);
        $runOptions->method('isSkipProcessed')->willReturn(false);
        $runOptions->method('isRemoveTempTracks')->willReturn(false);
        $runOptions->method('isIgnoreErrors')->willReturn(false);
        $runOptions->method('isSkipHidden')->willReturn(false);
        $runOptions->method('isWriteLogFile')->willReturn(false);
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);

        return $runOptions;
    }

    private function progressOptions(): RunOptions
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isShowProgress')->willReturn(true);
        $runOptions->method('isDryRun')->willReturn(false);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);

        return $runOptions;
    }

    private function reporter(
        RunOptions $runOptions,
        ProcessState $state,
    ): BatchRunReporter {
        $loggerConfig = self::createStub(Config::class);

        // `isArrayReallyEmpty` decides whether the Filters line prints; a real
        // ArrayUtils keeps that decision the production one.
        return new BatchRunReporter(
            new \App\Core\Utils\SystemMonotonicClock(),
            $runOptions,
            new Logger(
                LogThreshold::Info,
                LogThreshold::Info,
                new LogClock($loggerConfig),
                'test',
                0,
                new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
                [],
                $this->capture,
                LogThreshold::Info,
            ),
            new ArrayUtils(),
            $state,
            $this->silentPresenter(),
        );
    }

    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturnArgument(1);

        return new BatchLogPresenter(
            new Logger(
                LogThreshold::Silent,
                LogThreshold::Silent,
                new LogClock($config),
                'test',
                0,
                new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
                [],
                new TaskLogCapture(),
            ),
            self::createStub(ProcessState::class),
        );
    }
}
