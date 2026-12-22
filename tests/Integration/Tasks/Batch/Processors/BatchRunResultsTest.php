<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Config\AppDataRoot;
use App\Config\Cli\NamedFilePages;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\ComparesSeasonFilesInterface;
use App\Tasks\Batch\Contracts\NamesRowSubjectInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\OrdersFoundFilesInterface;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Contracts\SettlesLibraryFilesInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Processors\GroupCompletionTracker;
use App\Tasks\Batch\Processors\GroupCompletionTrackerFactory;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Processors\RunList;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SettledFile;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\TaskProgressReporterFactory;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\System\HeldFolderScans;
use App\Tasks\User\Rename\MediaManagerRenameLauncher;

use function DI\autowire;

use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\FastMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run that works a page of titles at a time gives the results a run that holds its whole list
 * gives: the same batches in the same order, the same rows with the same states, the same season
 * and title rows with their names, the same counts, and each title completed once, which is when
 * the run asks another app about it. See docs/TASK_ENGINE.md "A run that works a page of titles at
 * a time".
 *
 * Each case runs one task twice over one library, once by each flow, on the application's
 * container, a migrated database, and real files, with pages of three files, so a title of seven
 * files spans three pages and two work folders outside the library hold the files of one title
 * folder, the empty one, on both sides of the library in the run's order.
 */
final class BatchRunResultsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int JOB = 9;

    public const array SHOWS = [
        'Alpha (2020)/Season 01/Alpha - S01E01.mkv',
        'Alpha (2020)/Season 01/Alpha - S01E02.mkv',
        'Alpha (2020)/Season 02/Alpha - S02E01.mkv',
        'Alpha (2020)/Alpha - S01E03.mkv',
        'Beta (2019)/Season 01/Beta - S01E01.mkv',
        'Beta (2019)/Season 01/Beta - S01E02.mkv',
        'Big (2001)/Season 01/Big - S01E01.mkv',
        'Big (2001)/Season 01/Big - S01E02.mkv',
        'Big (2001)/Season 01/Big - S01E03.mkv',
        'Big (2001)/Season 01/Big - S01E04.mkv',
        'Big (2001)/Season 02/Big - S02E01.mkv',
        'Big (2001)/Season 02/Big - S02E02.mkv',
        'Big (2001)/Season 02/Big - S02E03.mkv',
        'Early.mkv',
        'Gamma/Specials/Gamma - S00E01.mkv',
        'Late.mkv',
        'Loose Episode.mkv',
    ];

    /** Files beside the videos, written after the scan, so the library holds no row of them. */
    private const array EXTRAS = [
        'Alpha (2020)/Season 01/Alpha - S01E01.en.srt',
        'Beta (2019)/notes.txt',
        'Early.en.srt',
    ];

    private string $root = '';
    private string $shows = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private SpyLogger $logger;
    private string|false $previousDataDir = false;

    /** @var list<string> The titles the last run completed, in the order it completed them. */
    private array $titles = [];

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
        putenv('TASK_ID=run-results-test');
        putenv('TASK_JOB_ID=' . self::JOB);
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        putenv('TASK_ID');
        putenv('TASK_JOB_ID');
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** @return iterable<string, array{class-string<RunResultsTask>, string, string, string}> */
    public static function runs(): iterable
    {
        foreach ([RunResultsFileTask::class, RunResultsTitleTask::class, RunResultsSeasonTask::class] as $task) {
            foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON] as $mode) {
                foreach (['every library on disk', 'every library from the database', 'folders around the library', 'a named folder with a named file and a gone file'] as $scope) {
                    yield substr(strrchr($task, '\\') ?: $task, 1) . ', ' . $mode . ', ' . $scope => [$task, $mode, $scope, SearchMode::FILESYSTEM];
                }
            }
            // A run in batches of a folder names its folders, and a folder named inside another
            // takes its own files out of the batch of the folder around it.
            foreach (['folders around the library', 'a named folder with a named file and a gone file', 'a folder named inside another'] as $scope) {
                yield substr(strrchr($task, '\\') ?: $task, 1) . ', ' . BatchMode::DIRECTORY . ', ' . $scope => [$task, BatchMode::DIRECTORY, $scope, SearchMode::FILESYSTEM];
            }
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function modesOfASeasonComparison(): iterable
    {
        foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::DIRECTORY, BatchMode::ALL] as $mode) {
            foreach ([false, true] as $byPage) {
                yield $mode . ($byPage ? ', by pages' : ', with the whole list') => [$mode, $byPage];
            }
        }
    }

    /**
     * A task that compares the files of each season with each other works in batches of one season
     * whatever batch mode the run asks for, because a batch of a title or of every file would
     * compare a file with other seasons, and a batch of one file with none.
     */
    #[DataProvider('modesOfASeasonComparison')]
    public function testATaskThatComparesTheFilesOfASeasonWorksInBatchesOfOneSeason(string $mode, bool $byPage): void
    {
        $options = ['directories' => [$this->root . '/A-work', $this->shows, $this->root . '/Z-work'], 'check_file_use' => false, 'ask_connections_to_rescan' => false];

        $season = $this->runOnce(RunResultsSeasonComparingTask::class, SearchMode::FILESYSTEM, ['batch_mode' => BatchMode::SEASON] + $options, $byPage);
        $asked = $this->runOnce(RunResultsSeasonComparingTask::class, SearchMode::FILESYSTEM, ['batch_mode' => $mode] + $options, $byPage);

        self::assertIsArray($season['batches']);
        self::assertGreaterThan(1, count($season['batches']), 'The library holds more than one season.');
        self::assertSame($season, $asked);
    }

    /** @param class-string<RunResultsTask> $class */
    #[DataProvider('runs')]
    public function testARunByPageGivesTheResultsOfARunWithTheWholeList(string $class, string $mode, string $scope, string $searchMode): void
    {
        $options = match ($scope) {
            'every library on disk' => ['run_all' => true],
            'every library from the database' => ['run_all' => true, 'file_source' => 'database'],
            'folders around the library' => ['directories' => [$this->root . '/A-work', $this->shows, $this->root . '/Z-work']],
            'a folder named inside another' => ['directories' => [$this->shows, $this->shows . '/Alpha (2020)/Season 01']],
            default => [
                'directories' => [$this->shows . '/Big (2001)'],
                'files' => [$this->shows . '/Big (2001)/Season 01/Big - S01E02.mkv', $this->shows . '/Gone (2000)/Gone.mkv', $this->shows . '/Beta (2019)/Season 01/Beta - S01E02.mkv'],
            ],
        };
        $options += ['batch_mode' => $mode, 'check_file_use' => false, 'ask_connections_to_rescan' => false];

        $whole = $this->runOnce($class, $searchMode, $options, false);
        $byPage = $this->runOnce($class, $searchMode, $options, true);

        self::assertNotSame([], $whole['batches'], 'The run works on some files.');
        self::assertSame($whole, $byPage);
        self::assertSame(array_values(array_unique($this->titles)), $this->titles, 'Each title completes once.');
    }

    /** @return iterable<string, array{class-string<RunResultsTask>, string, string}> */
    public static function steppedRuns(): iterable
    {
        foreach ([RunResultsSidecarTask::class, RunResultsNarrowingTask::class, RunResultsOrderingTask::class, RunResultsStartTask::class, RunResultsProvidingTask::class] as $task) {
            foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON] as $mode) {
                foreach (['every library on disk', 'folders around the library'] as $scope) {
                    yield substr(strrchr($task, '\\') ?: $task, 1) . ', ' . $mode . ', ' . $scope => [$task, $mode, $scope];
                }
            }
        }
    }

    /**
     * A processor that leaves sidecars out, narrows the found files, or orders them gets the same
     * files in the same order by pages, where it is asked a buffer of three found files at a
     * time, as with the whole list, where it is asked once, and its run starts once either way.
     *
     * @param class-string<RunResultsTask> $class
     */
    #[DataProvider('steppedRuns')]
    public function testAProcessorsStepsOverTheFoundFilesGiveTheSameRunByPage(string $class, string $mode, string $scope): void
    {
        $options = match ($scope) {
            'every library on disk' => ['run_all' => true],
            default => ['directories' => [$this->root . '/A-work', $this->shows, $this->root . '/Z-work']],
        };
        $options += ['batch_mode' => $mode, 'check_file_use' => false, 'ask_connections_to_rescan' => false];

        $starts = in_array($class, [RunResultsNarrowingTask::class, RunResultsStartTask::class], true) ? 1 : 0;
        RunResultsProvidingTask::$root = $this->shows;
        $whole = $this->runOnce($class, SearchMode::FILESYSTEM, $options, false);
        self::assertSame($starts, RunResultsTask::$begun, 'The run with the whole list starts the task once.');
        $seen = RunResultsStartTask::$seen;
        $byPage = $this->runOnce($class, SearchMode::FILESYSTEM, $options, true);
        self::assertSame($starts, RunResultsTask::$begun, 'The run by pages starts the task once.');
        sort($seen);
        $seenByPage = RunResultsStartTask::$seen;
        sort($seenByPage);
        self::assertSame($seen, $seenByPage, 'The task saw every file of the run once at its start.');

        self::assertSame($whole, $byPage);
        $subtitles = array_filter($this->rows(), static fn(string $row): bool => str_contains($row, '.en.srt'));
        self::assertCount(in_array($class, [RunResultsSidecarTask::class, RunResultsProvidingTask::class], true) ? 0 : 2, $subtitles, 'A run that carries sidecars lists no subtitle of a video, a task that provides its files lists its own, and another run lists both.');
    }

    /**
     * Each batch mode a run by reference can have. A run in batches of a named folder needs a
     * folder, and a run by reference names none, which only the command line's `--batch-mode`
     * could ask for, and the command line starts no run by reference.
     *
     * @return iterable<string, array{string}>
     */
    public static function relocatedRuns(): iterable
    {
        foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON] as $mode) {
            yield $mode => [$mode];
        }
    }

    /**
     * A task that relocates sources, as Shorten Long Paths for Windows, Move Files, and Accept
     * Staged Output do, works a page at a time when its files come by reference, as a Run for Real
     * on the files a dry run found names them, and gives the results of its whole list. A named
     * file that is gone but that the task says is elsewhere now, as Accept finds the original of a
     * split its stopped install sent to the trash, stays an item of the run, listed after the files
     * the run found, and a gone file the task does not know of is listed as not found after it.
     */
    #[DataProvider('relocatedRuns')]
    public function testATaskThatRelocatesSourcesGivesTheSameResultsByPage(string $mode): void
    {
        RunResultsRelocatingTask::$movedTo = [$this->shows . '/Gone (2000)/Moved.mkv' => $this->shows . '/Beta (2019)/Season 01/Beta - S01E01.mkv'];
        $named = [$this->shows . '/Gone (2000)/Gone.mkv', $this->shows . '/Big (2001)/Season 01/Big - S01E02.mkv', $this->shows . '/Gone (2000)/Moved.mkv'];
        $options = [
            'batch_mode' => $mode,
            'check_file_use' => false,
            'ask_connections_to_rescan' => false,
        ];

        $whole = $this->runOnce(RunResultsRelocatingTask::class, SearchMode::FILESYSTEM, ['files' => $named] + $options, false);
        $this->listOpened = 0;
        $pages = new NamedFilePages(static function () use ($named): \Generator {
            yield $named;
        });
        $byPage = $this->runOnce(RunResultsRelocatingTask::class, SearchMode::FILESYSTEM, $options, true, $pages);

        self::assertGreaterThan(0, $this->listOpened, 'The run works a page at a time.');
        self::assertSame($whole, $byPage);
        $rows = $byPage['rows'];
        self::assertIsArray($rows);
        self::assertSame('Shows/Gone (2000)/Moved.mkv', strstr(RowCast::string($rows[1] ?? ''), ' | ', true), 'The moved file is listed after the files the run found and before the gone file.');
    }

    /**
     * A task that relocates the files a run names one by one, as Move Files and Accept Staged
     * Output do with the files their plan names, keeps its whole list, because the run holds the
     * named files already, so a working table saves it no memory, and a real move of 12,183 files
     * measured slower by pages.
     */
    public function testATaskThatRelocatesTheFilesARunNamesKeepsItsWholeList(): void
    {
        RunResultsRelocatingTask::$movedTo = [];
        $options = [
            'files' => [$this->shows . '/Big (2001)/Season 01/Big - S01E01.mkv', $this->shows . '/Big (2001)/Season 01/Big - S01E02.mkv'],
            'batch_mode' => BatchMode::TITLE,
            'check_file_use' => false,
            'ask_connections_to_rescan' => false,
        ];

        $whole = $this->runOnce(RunResultsRelocatingTask::class, SearchMode::FILESYSTEM, $options, false);
        $this->listOpened = 0;
        $byPage = $this->runOnce(RunResultsRelocatingTask::class, SearchMode::FILESYSTEM, $options, true);

        self::assertSame(0, $this->listOpened, 'The run never opened its working table.');
        self::assertSame($whole, $byPage);
        self::assertNotSame([], $whole['rows']);
    }

    /** @return iterable<string, array{class-string<RunResultsTask>}> */
    public static function sharedNames(): iterable
    {
        yield 'by title' => [RunResultsTitleTask::class];
        yield 'by season' => [RunResultsSeasonTask::class];
    }

    /**
     * Rows that share a name with a row in another folder are named apart by their place, more
     * names than a page holds, the same by pages as with the whole list.
     *
     * @param class-string<RunResultsTask> $class
     */
    #[DataProvider('sharedNames')]
    public function testRowsThatShareANameAreNamedApartAPageOfNamesAtATime(string $class): void
    {
        foreach (self::SHOWS as $file) {
            $this->write($this->root . '/Copies/' . $file);
        }
        $options = ['directories' => [$this->shows, $this->root . '/Copies'], 'batch_mode' => BatchMode::TITLE, 'check_file_use' => false, 'ask_connections_to_rescan' => false];

        $whole = $this->runOnce($class, SearchMode::FILESYSTEM, $options, false);
        $byPage = $this->runOnce($class, SearchMode::FILESYSTEM, $options, true);

        self::assertSame($whole, $byPage);
        $units = $byPage['units'];
        self::assertIsArray($units);
        $named = array_filter($units, static fn(mixed $unit): bool => is_string($unit) && str_contains($unit, 'Copies'));
        self::assertGreaterThan(3, count($named), 'More names are shared than a page of three holds.');
    }

    /** @return iterable<string, array{class-string<RunResultsTask>, string, string}> */
    public static function caseSiblings(): iterable
    {
        foreach ([RunResultsFileTask::class, RunResultsTitleTask::class, RunResultsSeasonTask::class] as $task) {
            foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON, BatchMode::DIRECTORY] as $mode) {
                foreach (['the library', 'a folder named in a third spelling'] as $scope) {
                    yield substr(strrchr($task, '\\') ?: $task, 1) . ', ' . $mode . ', ' . $scope => [$task, $mode, $scope];
                }
            }
        }
    }

    /**
     * Two title folders whose names differ only in letter case are two titles where the folder
     * tells case apart, as ext4 does, and one title where it does not, as NTFS and an ext4
     * casefold folder do, where the second folder is the first one. Both flows keep them apart or
     * together as the disk lists them, and the run by pages gives the same results as the run
     * with the whole list. The test runs on the filesystem of the temp folder, so it covers each
     * kind of folder on a machine whose temp folder is of that kind.
     *
     * @param class-string<RunResultsTask> $class
     */
    #[DataProvider('caseSiblings')]
    public function testTitleFoldersThatDifferOnlyInCaseAreApartOrTogetherAsTheFolderComparesThem(string $class, string $mode, string $scope): void
    {
        $this->write($this->shows . '/Case (2020)/Season 01/Case - S01E01.mkv');
        $this->write($this->shows . '/Case (2020)/Season 01/Case - S01E02.mkv');
        $this->write($this->shows . '/case (2020)/Season 01/case - S01E03.mkv');
        $this->write($this->shows . '/case (2020)/Season 02/case - S02E01.mkv');
        $onDisk = array_values(array_filter(scandir($this->shows) ?: [], static fn(string $name): bool => strcasecmp($name, 'case (2020)') === 0));
        sort($onDisk);
        $options = [
            'directories' => $scope === 'the library' ? [$this->shows] : [$this->shows . '/CASE (2020)'],
            'batch_mode' => $mode,
            'check_file_use' => false,
            'ask_connections_to_rescan' => false,
        ];

        $whole = $this->runOnce($class, SearchMode::FILESYSTEM, $options, false);
        $byPage = $this->runOnce($class, SearchMode::FILESYSTEM, $options, true);

        self::assertSame($whole, $byPage);
        $titles = $byPage['titles'];
        $listed = $byPage['rows'];
        self::assertIsArray($titles);
        self::assertIsArray($listed);
        $caseTitles = array_values(array_filter($titles, static fn(mixed $title): bool => is_string($title) && strcasecmp(basename($title), 'case (2020)') === 0));
        $rows = array_filter($listed, static fn(mixed $row): bool => is_string($row) && stripos($row, 'case (2020)') !== false);
        if ($scope === 'the library') {
            sort($caseTitles);
            self::assertSame(array_map(fn(string $name): string => $this->shows . '/' . $name, $onDisk), $caseTitles, 'Each folder the disk lists is one title.');
            self::assertCount(4, $rows, 'Each file of both spellings is listed once.');

            return;
        }
        // A folder named in a spelling the disk does not hold is no folder where names differ by
        // case, and the one folder where they do not.
        $found = is_dir($this->shows . '/CASE (2020)');
        self::assertCount($found ? 1 : 0, $caseTitles, 'The named folder is one title where the disk finds it.');
        self::assertCount($found ? 4 : 0, $rows, 'Its files are listed once where the disk finds it.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function folderFileRuns(): iterable
    {
        foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON, BatchMode::DIRECTORY, BatchMode::ALL] as $mode) {
            foreach ([false, true] as $byPage) {
                yield $mode . ($byPage ? ', by pages' : ', with the whole list') => [$mode, $byPage];
            }
        }
    }

    /**
     * A task that settles a file of each title folder before the title's first video, as Write NFO
     * Files settles the tvshow.nfo of a series, writes that file's result on its own row in every
     * batch mode, and the row of each video keeps the video's own. A batch's files are freed when
     * it ends, so a file of a later batch can be made where one of them was: here a first folder
     * of many videos, then a folder of many titles, whose settled files a batch of a folder makes
     * one after another, each where a file of the first batch was.
     */
    #[DataProvider('folderFileRuns')]
    public function testAFileATaskSettlesBeforeEachTitleKeepsItsOwnRowInEveryBatchMode(string $mode, bool $byPage): void
    {
        $titles = [];
        $videos = 0;
        for ($show = 1; $show <= 40; $show++) {
            $title = sprintf('Show %02d (2000)', $show);
            $titles[] = $title;
            for ($episode = 1; $episode <= ($show === 1 ? 60 : 1 + $show % 3); $episode++) {
                $this->write(sprintf('%s/%s/Season 01/Show %02d - S01E%02d.mkv', $this->shows, $title, $show, $episode));
                $videos++;
            }
        }
        foreach (BatchRunResultsTest::SHOWS as $file) {
            unlink($this->shows . '/' . $file);
        }
        foreach (self::EXTRAS as $file) {
            @unlink($this->shows . '/' . $file);
        }
        $options = [
            'directories' => [$this->shows . '/Show 01 (2000)', $this->shows],
            'batch_mode' => $mode,
            'check_file_use' => false,
            'ask_connections_to_rescan' => false,
        ];

        $this->runOnce(RunResultsFolderFileTask::class, SearchMode::FILESYSTEM, $options, $byPage);

        $rows = $this->reports();
        self::assertCount(40 + $videos, $rows);
        foreach ($titles as $title) {
            self::assertSame('3 | Shows/' . $title . ' | Wrote the folder file of ' . $title, $rows['Shows/' . $title . '/folder.nfo'] ?? null, 'The folder file of ' . $title . ' has its own result on its own row.');
        }
        foreach ($rows as $path => $row) {
            if (str_ends_with($path, '.mkv')) {
                self::assertSame('3 |  | ', $row, 'The video ' . $path . ' keeps its own result.');
            }
        }
    }

    /** @return array<string, string> Each listed row's state, subject, and report summary, by its path below the root. */
    private function reports(): array
    {
        $result = $this->db()->query('SELECT COALESCE(mf.file_path, jf.file_path) AS path, l.state AS state, jf.report_json AS report
            FROM runtime.job_listed_files l LEFT JOIN media_files mf ON mf.id = l.media_file_id LEFT JOIN runtime.job_files jf ON jf.id = l.job_file_id
            WHERE l.job_id = ' . self::JOB . ' ORDER BY l.seq');
        self::assertNotFalse($result);
        $reports = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $report = json_decode(RowCast::string($row['report'] ?? null) ?: '{}', true);
            $report = is_array($report) ? $report : [];
            $reports[$this->below(RowCast::string($row['path'] ?? null))] = RowCast::int($row['state'] ?? null) . ' | ' . RowCast::string($report['subject'] ?? null) . ' | ' . RowCast::string($report['summary'] ?? null);
        }

        return $reports;
    }

    /**
     * A run in a batch of many files hands each file's result to the run before the next file
     * starts, whatever its batch mode, so the batch holds the result of no file it handed off. The
     * rows of quick files are written in groups of
     * {@see SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_ITEMS} as the run goes, and a group that
     * waits is held for a stop to write, so a run that is stopped keeps the result of every file
     * it finished. It gives the rows and the job row a run in batches of one file gives.
     */
    #[DataProvider('batchesOfManyFiles')]
    public function testARunHandsEachFilesResultToTheRunAsItEnds(string $mode): void
    {
        $group = SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_ITEMS;
        $count = 2 * $group + 7;
        for ($episode = 1; $episode <= $count; $episode++) {
            $file = sprintf('%s/Many (2020)/Season 01/Many - S01E%04d.mkv', $this->shows, $episode);
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, 'x');
        }
        $written = [];
        $held = [];
        RunResultsTask::$onItem = function (BatchContext $batch) use (&$written, &$held): void {
            $written[] = (int) $this->db()->querySingle('SELECT count(*) FROM runtime.job_listed_files WHERE job_id = ' . self::JOB . ' AND state NOT IN (0, 1)');
            $outcomes = (new \ReflectionProperty(BatchContext::class, 'outcomes'))->getValue($batch);
            $held[] = is_array($outcomes) ? count($outcomes) : 0;
        };
        $options = ['directories' => [$this->shows], 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        try {
            $many = $this->runOnce(RunResultsFileTask::class, SearchMode::FILESYSTEM, ['batch_mode' => $mode] + $options, false);
        } finally {
            RunResultsTask::$onItem = null;
        }
        $single = $this->runOnce(RunResultsFileTask::class, SearchMode::FILESYSTEM, ['batch_mode' => BatchMode::SINGLE] + $options, false);

        self::assertGreaterThan($count, count($written), 'Each file was worked on.');
        // A group is written once it holds its count of files, or sooner once its first file has
        // waited its time, which a slow machine reaches and which starts the next group there, so
        // no more than a group's count less one of the files before this one wait unwritten.
        foreach ($written as $index => $rows) {
            self::assertGreaterThanOrEqual($index - $group + 1, $rows, 'The files before this one are written a group at a time as the run goes.');
            self::assertLessThanOrEqual($index, $rows);
        }
        self::assertLessThanOrEqual(1, max([0, ...$held]), 'The batch holds the result of no file it handed off.');
        self::assertSame($single['rows'], $many['rows']);
        self::assertSame($single['job'], $many['job']);
        self::assertSame($single['counts'], $many['counts']);
    }

    /** @return iterable<string, array{string}> */
    public static function batchesOfManyFiles(): iterable
    {
        yield 'every file' => [BatchMode::ALL];
        yield 'a season' => [BatchMode::SEASON];
        yield 'a title' => [BatchMode::TITLE];
    }

    /** @return iterable<string, array{class-string<RunResultsTask>, string}> */
    public static function foundRuns(): iterable
    {
        foreach ([RunResultsFileTask::class, RunResultsTitleTask::class, RunResultsSeasonTask::class] as $task) {
            foreach ([BatchMode::SINGLE, BatchMode::TITLE, BatchMode::SEASON, BatchMode::ALL] as $mode) {
                yield substr(strrchr($task, '\\') ?: $task, 1) . ', ' . $mode => [$task, $mode];
            }
        }
    }

    /**
     * A real run that reads the files its dry run found from the dry run's rows a page at a time
     * gives the results of a real run that names them as paths, with a found file that is gone
     * since and more found files than a page holds.
     *
     * @param class-string<RunResultsTask> $class
     */
    #[DataProvider('foundRuns')]
    public function testARealRunThatReadsItsDryRunsFoundFilesByPagesGivesTheResultsOfTheirPaths(string $class, string $mode): void
    {
        $options = ['run_all' => true, 'batch_mode' => $mode, 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        RunResultsTask::$wouldChange = static fn(string $path): bool => !str_contains($path, 'E02');
        try {
            $this->runOnce($class, SearchMode::FILESYSTEM, ['dry_run' => true] + $options, false);
        } finally {
            RunResultsTask::$wouldChange = null;
        }
        // The dry run's rows become another run's, which the real run, this test's job, names.
        foreach (['job_listed_files', 'job_files', 'job_data_groups', 'job_file_reasons'] as $table) {
            self::assertTrue($this->db()->exec('UPDATE runtime.' . $table . ' SET job_id = 8 WHERE job_id = ' . self::JOB));
        }
        $history = $this->service(TaskFileHistoryRepository::class);
        $found = $history->foundFilesOfDryRun(8);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $paths = array_values(array_unique(array_column($found->getValue(), 'path')));
        self::assertGreaterThan(3, count($paths), 'The dry run found more files than a page of three holds.');
        unlink($this->shows . '/Alpha (2020)/Season 01/Alpha - S01E01.mkv');

        $named = $this->runOnce($class, SearchMode::FILESYSTEM, ['run_all' => false, 'files' => $paths] + $options, true);
        $pages = new NamedFilePages(static function (NamedFilePages $pages) use ($history): \Generator {
            $after = 0;
            do {
                $read = $history->foundFilePageOfDryRun(8, $after, 3);
                if ($read->isFailure()) {
                    $pages->fail($read);

                    return;
                }
                $rows = $read->getValue();
                if ($rows !== []) {
                    $after = $rows[count($rows) - 1]['seq'];
                    yield array_column($rows, 'path');
                }
            } while (count($rows) === 3);
        });
        $byPages = $this->runOnce($class, SearchMode::FILESYSTEM, ['run_all' => false] + $options, true, $pages);

        self::assertNotSame([], $named['rows']);
        self::assertSame($named, $byPages);
    }

    /** @return iterable<string, array{string}> How the run ends: Stop, or a worker that was killed, which the sweep of a dead worker ends as failed. */
    public static function ends(): iterable
    {
        yield 'Stop' => ['canceled'];
        yield 'a killed worker' => ['failed'];
    }

    /**
     * A task that writes files reads the identity rows of each page's own files and never the
     * rows of its whole scope, so the read is as large as a page, and it gives the results the
     * run with the whole list gives, which reads the rows of its scope at once.
     */
    public function testAWritingTaskReadsTheIdentityRowsOfEachPageAlone(): void
    {
        $options = ['directories' => [$this->shows], 'batch_mode' => BatchMode::SINGLE, 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        $reads = $this->service(MediaFileScopeRepository::class);
        self::assertInstanceOf(CountingScopeRepository::class, $reads);

        $whole = $this->runOnce(RunResultsWritingTask::class, SearchMode::FILESYSTEM, $options, false);
        self::assertSame([1, []], [$reads->prefixReads, $reads->idReads], 'The run with the whole list reads its scope once.');

        $reads->prefixReads = 0;
        $byPage = $this->runOnce(RunResultsWritingTask::class, SearchMode::FILESYSTEM, $options, true);

        self::assertSame($whole, $byPage);
        self::assertSame(0, $reads->prefixReads, 'The run by page never reads its whole scope.');
        self::assertGreaterThan(1, count($reads->idReads), 'It reads a page at a time.');
        self::assertLessThanOrEqual(7, max([0, ...$reads->idReads]), 'No read holds more than the largest title.');
        self::assertSame(count(self::SHOWS) + count(self::EXTRAS), array_sum($reads->idReads), 'Each listed file is read once.');
    }

    /**
     * Stop asked while the run lists its files ends the run before its list is whole, so its row
     * still says it is finding files, and the end of the run keeps none of the rows it wrote. A
     * worker killed then leaves the same rows, which the sweep of a dead worker ends the same way.
     */
    #[DataProvider('ends')]
    public function testAStopWhileTheRunListsItsFilesKeepsNoRows(string $status): void
    {
        $this->clearJob();
        $this->service(RunOptions::class)->beginRun(['run_all' => true, 'batch_mode' => BatchMode::SEASON, 'check_file_use' => false, 'ask_connections_to_rescan' => false]);
        $task = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
        $stop = function (): void {
            $this->db()->exec('UPDATE jobs SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = ' . self::JOB);
        };

        $this->runStoppable($task, $stop, null);

        self::assertSame([], $task->batches, 'The run works on no file.');
        self::assertGreaterThan(0, (int) $this->db()->querySingle('SELECT count(*) FROM runtime.job_data_groups WHERE seq IS NOT NULL AND job_id = ' . self::JOB), 'The run wrote some season rows before Stop.');
        self::assertTrue(self::stillFinding(RowCast::string($this->db()->querySingle('SELECT progress_stages_json FROM jobs WHERE id = ' . self::JOB))));

        self::assertSame(0, $this->service(TaskJobLifecycleRepository::class)->finalizeUnresolvedJobFiles(self::JOB, $status)->getValue());

        self::assertSame([], $this->rows());
        self::assertSame([], $this->units());
    }

    /**
     * A run that waited and looks again, as Ask Connections to Rescan does when a server is busy,
     * is the same run, so it lists its files again under the rows of its first look. Stop asked
     * while it lists them again ends it with the rows its first look worked kept as they were,
     * and only the rows the new listing added are taken away.
     */
    #[DataProvider('ends')]
    public function testAStopWhileARunThatWaitedListsItsFilesAgainKeepsTheRowsOfItsFirstLook(string $status): void
    {
        $this->clearJob();
        $options = ['run_all' => true, 'batch_mode' => BatchMode::SEASON, 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        $this->service(RunOptions::class)->beginRun($options);
        $task = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
        $this->runStoppable($task, null, null);
        $first = $this->rows();
        $firstUnits = $this->units();
        self::assertCount(count(self::SHOWS) + count(self::EXTRAS), $first, 'The first look listed and worked every file.');

        // A file added while the run waited is listed by its second look.
        $this->write($this->shows . '/Beta (2019)/Season 01/Beta - S01E03.mkv');
        $this->db()->exec("UPDATE jobs SET status = 'running', finished_at = NULL, progress_stages_json = NULL WHERE id = " . self::JOB);
        $this->service(RunOptions::class)->beginRun($options);
        $again = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
        $this->runStoppable($again, function (): void {
            $this->db()->exec('UPDATE jobs SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = ' . self::JOB);
        }, null);
        self::assertSame([], $again->batches, 'The second look works on no file.');

        self::assertTrue($this->service(TaskJobLifecycleRepository::class)->finalizeUnresolvedJobFiles(self::JOB, $status)->isSuccess());

        self::assertSame($first, $this->rows(), 'The rows the first look worked stay as they were.');
        self::assertSame($firstUnits, $this->units(), 'The season rows of the first look stay as they were.');
    }

    /**
     * Stop asked while the run works ends it between two batches, with the files it never reached
     * listed as not reached, and a run started again gives every row a full run gives. A worker
     * killed then leaves its rows to the sweep of a dead worker, which lists them the same way.
     */
    #[DataProvider('ends')]
    public function testAStopWhileTheRunWorksLeavesTheRestNotReachedAndARunAgainEqualsAFullRun(string $status): void
    {
        $options = ['run_all' => true, 'batch_mode' => BatchMode::SEASON, 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        $full = $this->runOnce(RunResultsSeasonTask::class, SearchMode::FILESYSTEM, $options, true);

        $this->clearJob();
        $this->service(RunOptions::class)->beginRun($options);
        $task = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
        $this->runStoppable($task, null, function () use ($task): void {
            if (count($task->batches) === 2) {
                $this->db()->exec('UPDATE jobs SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = ' . self::JOB);
            }
        });
        self::assertTrue($this->service(TaskJobLifecycleRepository::class)->finalizeUnresolvedJobFiles(self::JOB, $status)->isSuccess());

        self::assertCount(2, $task->batches, 'The run stops after the batch in work.');
        $rows = $this->rows();
        self::assertCount(count(self::SHOWS) + count(self::EXTRAS), $rows, 'The run keeps a row for every file it listed.');
        // A canceled run names why each file it never reached was skipped, and a failed one does not.
        $notReached = (int) $this->db()->querySingle("SELECT count(*) FROM runtime.job_listed_files l LEFT JOIN runtime.job_file_reasons r ON r.job_id = l.job_id AND r.reason_id = l.reason_id WHERE l.job_id = " . self::JOB . ' AND l.state = 4 AND ' . ($status === 'canceled' ? "r.summary = 'Not reached before the run was canceled'" : 'l.reason_id IS NULL'));
        $worked = 0;
        foreach ($task->batches as $batch) {
            $decoded = json_decode($batch, true, 512, JSON_THROW_ON_ERROR);
            $worked += is_array($decoded) && is_array($decoded[1] ?? null) ? count($decoded[1]) : 0;
        }
        self::assertSame(count(self::SHOWS) + count(self::EXTRAS) - $worked, $notReached, 'The files of the batches it never reached say so.');

        $again = $this->runOnce(RunResultsSeasonTask::class, SearchMode::FILESYSTEM, $options, true);
        self::assertSame($full, $again);
    }

    /**
     * A Stop stored after the run worked its last file is no stop of the run, because the run
     * reached every file, so the run never reads it and its Process files step is done. A Stop
     * stored between two batches is read before the next batch, which the run never starts.
     */
    public function testAStopAfterTheLastFileIsNoStopOfTheRunAndOneBetweenTwoBatchesIs(): void
    {
        $options = ['run_all' => true, 'batch_mode' => BatchMode::SEASON, 'check_file_use' => false, 'ask_connections_to_rescan' => false];
        $stop = function (): void {
            $this->db()->exec('UPDATE jobs SET cancel_requested_at = CURRENT_TIMESTAMP WHERE id = ' . self::JOB);
        };
        $this->clearJob();
        $this->service(RunOptions::class)->beginRun($options);
        $items = 0;
        RunResultsTask::$onItem = static function () use (&$items): void {
            $items++;
        };
        try {
            $this->runStoppable(new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM), null, null);
            $total = $items;
            self::assertGreaterThan(2, $total);

            $this->clearJob();
            $this->service(RunOptions::class)->beginRun($options);
            $items = 0;
            RunResultsTask::$onItem = static function () use (&$items, $total, $stop): void {
                if (++$items === $total) {
                    $stop();
                }
            };
            $last = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
            $read = $this->runStoppable($last, null, null);
        } finally {
            RunResultsTask::$onItem = null;
        }
        self::assertSame($total, $items, 'The run worked every file.');
        self::assertFalse($read, 'A Stop stored after the last file is not read as a stop of the run.');

        $this->clearJob();
        $this->service(RunOptions::class)->beginRun($options);
        $between = new RunResultsSeasonTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), SearchMode::FILESYSTEM);
        $read = $this->runStoppable($between, null, static function () use ($between, $stop): void {
            if (count($between->batches) === 1) {
                $stop();
            }
        });
        self::assertTrue($read, 'A Stop stored during the first batch is read before the second.');
        self::assertCount(1, $between->batches);
    }

    /**
     * Runs a task by pages with a real stage list and a Stop the run reads at once: `$onUnits`
     * runs after the run wrote the season rows of its first page of titles, and `$onBatch` after
     * each batch it starts. It answers whether the run read a Stop.
     *
     * @param (\Closure(): void)|null $onUnits
     * @param (\Closure(): void)|null $onBatch
     */
    private function runStoppable(RunResultsTask $task, ?\Closure $onUnits, ?\Closure $onBatch): bool
    {
        $container = $this->container;
        self::assertNotNull($container);
        $deadline = $container->make(TaskDeadline::class, ['clock' => new FastMonotonicClock(1_000_000.0)]);
        self::assertInstanceOf(TaskDeadline::class, $deadline);
        $deadline->bindJob(self::JOB, $this->service(TaskJobLifecycleRepository::class), $this->service(ResultHandler::class));
        $list = $container->make(StoppingRunList::class, ['pageRows' => 3, 'onUnits' => $onUnits ?? static function (): void {}]);
        $factory = $container->make(BatchProcessorFactory::class, ['runList' => $list, 'deadline' => $deadline]);
        self::assertInstanceOf(BatchProcessorFactory::class, $factory);
        $stages = new BatchRunStages();
        $reporter = $this->service(TaskProgressReporterFactory::class)->create(self::JOB, 'run-results-test');
        $reporter->setStageSnapshotProvider(static fn() => $stages->snapshot());
        $listener = $this->service(WorkerBatchProgressListenerFactory::class)->create($reporter, self::JOB, 'run-results-test', null, $stages);
        $task->onBatch = $onBatch;
        ob_start();
        try {
            $factory->create($task, $listener, listsGoneFiles: true)->run(self::JOB);

            return $deadline->stopWasRead();
        } finally {
            ob_end_clean();
            $deadline->releaseJob();
        }
    }

    private static function stillFinding(string $json): bool
    {
        $problem = null;

        return BatchRunStages::stillFindingFiles(StageSnapshot::fromJson($json, $problem));
    }

    private function clearJob(): void
    {
        $this->db()->exec('DELETE FROM runtime.job_listed_files WHERE job_id = ' . self::JOB . '; DELETE FROM runtime.job_files WHERE job_id = ' . self::JOB . '; DELETE FROM runtime.job_data_groups WHERE job_id = ' . self::JOB . '; DELETE FROM runtime.job_file_reasons WHERE job_id = ' . self::JOB . '; DELETE FROM task_processed_files; DELETE FROM jobs');
        $this->db()->exec("INSERT INTO jobs (id, task_key, status, worker_pid, started_at) VALUES (" . self::JOB . ", 'run-results-test', 'running', " . getmypid() . ', CURRENT_TIMESTAMP)');
    }

    /**
     * A task that settles its own library files, as List Library File History does, works a page
     * at a time, as every other run does, because by pages it measured faster than with its whole
     * list and held less memory, and it gives the same results.
     */
    public function testATaskThatSettlesItsOwnLibraryFilesWorksByPages(): void
    {
        RunResultsSettlingTask::$root = $this->shows;
        $options = ['batch_mode' => BatchMode::TITLE];
        $whole = $this->runOnce(RunResultsSettlingTask::class, SearchMode::FILESYSTEM, $options, false);
        $this->listOpened = 0;
        $byPage = $this->runOnce(RunResultsSettlingTask::class, SearchMode::FILESYSTEM, $options, true);

        self::assertGreaterThan(0, $this->listOpened, 'The run works a page at a time.');
        self::assertSame($whole, $byPage);
        self::assertNotSame([], $whole['rows']);
    }

    /** How many times a run of {@see runOnce()} opened its working table. */
    private int $listOpened = 0;

    /**
     * @param class-string<RunResultsTask> $class
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function runOnce(string $class, string $searchMode, array $options, bool $byPage, ?NamedFilePages $pages = null): array
    {
        $this->clearJob();
        RunResultsTask::$begun = 0;
        RunResultsStartTask::$seen = [];
        $this->service(RunOptions::class)->beginRun($options);
        $this->service(RunOptions::class)->setNamedFilePages($pages);
        $task = new $class($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), $searchMode);
        $tracker = new CountingTrackerFactory(
            $this->service(TitlePathResolver::class),
            $this->service(LibraryChangeBroadcaster::class),
            $this->service(RunOptions::class),
            $this->service(MediaManagerRenameLauncher::class),
            $this->service(ResultHandler::class),
            $this->service(HeldFolderScans::class),
        );
        $container = $this->container;
        self::assertNotNull($container);
        $list = $byPage ? new CountingRunList($this->service(MainDatabase::class), new SqliteRunnerFactory(), $this->logger, function (): void {
            $this->listOpened++;
        }) : null;
        $factory = $container->make(BatchProcessorFactory::class, [
            'groupCompletionTrackerFactory' => $tracker,
            'runList' => $list,
        ]);
        self::assertInstanceOf(BatchProcessorFactory::class, $factory);
        $listener = $this->service(WorkerBatchProgressListenerFactory::class)->create(self::createStub(TaskProgressReporter::class), self::JOB, 'run-results-test', null);
        $opened = $this->listOpened;
        ob_start();
        try {
            $factory->create($task, $listener, listsGoneFiles: true)->run(self::JOB);
        } finally {
            ob_end_clean();
        }
        $state = $this->service(ProcessState::class);
        $this->titles = $tracker->titles;
        if ($list instanceof RunList && $this->listOpened > $opened) {
            self::assertSame($state->getTotalItems(), $list->count(), 'The run listed its files in the working table.');
        }

        return [
            'batches' => $task->batches,
            'rows' => $this->rows(),
            'units' => $this->units(),
            'job' => $this->job(),
            'counts' => [$state->getTotalItems(), $state->getScopeFileCount(), $state->getUnseenFiles()],
            'titles' => $tracker->titles,
        ];
    }

    /** @return list<string> Each listed row as its path below the root, its state, and its unit's key. */
    private function rows(): array
    {
        $result = $this->db()->query('SELECT COALESCE(mf.file_path, jf.file_path) AS path, l.state AS state, l.reason_id AS reason, g.group_key AS unit
            FROM runtime.job_listed_files l LEFT JOIN media_files mf ON mf.id = l.media_file_id LEFT JOIN runtime.job_files jf ON jf.id = l.job_file_id
            LEFT JOIN runtime.job_data_groups g ON g.id = l.unit_id
            WHERE l.job_id = ' . self::JOB . ' ORDER BY l.seq');
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = implode(' | ', [$this->below(RowCast::string($row['path'] ?? null)), RowCast::int($row['state'] ?? null), RowCast::int($row['reason'] ?? null), $this->below(RowCast::string($row['unit'] ?? null))]);
        }

        return $rows;
    }

    /** @return list<string> */
    private function units(): array
    {
        $result = $this->db()->query('SELECT group_key, group_label, seq, state, counts_json, report_json FROM runtime.job_data_groups WHERE job_id = ' . self::JOB . ' AND seq IS NOT NULL ORDER BY seq');
        self::assertNotFalse($result);
        $units = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $units[] = implode(' | ', [$this->below(RowCast::string($row['group_key'] ?? null)), RowCast::string($row['group_label'] ?? null), RowCast::int($row['seq'] ?? null), RowCast::int($row['state'] ?? null), RowCast::string($row['counts_json'] ?? null), RowCast::string($row['report_json'] ?? null)]);
        }

        return $units;
    }

    /** @return array<string, mixed> */
    private function job(): array
    {
        $result = $this->db()->query('SELECT scope_file_count, result_total, report_unit, unit_counts_json FROM jobs WHERE id = ' . self::JOB);
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function below(string $path): string
    {
        return str_replace($this->root . '/', '', $path);
    }

    private function write(string $file): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, random_bytes(70_000));
        touch($file, time() - 86400);
    }

    private function scan(): void
    {
        $runOptions = $this->service(Config::class)->runOptions();
        $runOptions->beginRun(['run_all' => true, 'directories' => [], 'files' => []]);
        $result = $this->service(LibraryScanner::class)->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(count(self::SHOWS), (int) $this->db()->querySingle('SELECT count(*) FROM media_files WHERE deleted_at IS NULL'), 'The scan lists every file of the library.');
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        self::assertNotNull($this->container);
        $service = $this->container->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('run-results'));
        $this->shows = $this->root . '/Shows';
        mkdir($this->shows);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0, 'library_read_only' => false],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $this->logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, $this->logger);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $this->logger,
            new RuntimeDatabase($this->logger, $this->root),
            new CacheSchema($this->logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->shows . "', 'series', 1)");
        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class       => $main,
            Config::class             => new Config([], $this->root . '/config.json'),
            LoggerInterface::class    => $this->logger,
            RuntimeDatabase::class    => new RuntimeDatabase($this->logger, $this->root),
            CacheSchema::class        => new CacheSchema($this->logger),
            LibraryRegistry::class    => FixedLibraryRegistry::withPaths([new LibraryPath($this->shows, 'series', 1, null, false)]),
            ConnectionRegistry::class => StubConnectionRegistry::empty(),
            MediaFileScopeRepository::class => autowire(CountingScopeRepository::class),
        ]);
        $this->container = $builder->build();
        foreach (self::SHOWS as $file) {
            $this->write($this->shows . '/' . $file);
        }
        $this->scan();
        foreach (['A-work/One.mkv', 'A-work/Sub/Two.mkv', 'Z-work/Three.mkv'] as $file) {
            $this->write($this->root . '/' . $file);
        }
        foreach (self::EXTRAS as $file) {
            $this->write($this->shows . '/' . $file);
        }
    }
}

/** Counts each title the run completes, by its folder, in the order it completes them. */
final class CountingTrackerFactory extends GroupCompletionTrackerFactory
{
    /** @var list<string> */
    public array $titles = [];

    public function __construct(
        private readonly TitlePathResolver $resolver,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly RunOptions $options,
        private readonly MediaManagerRenameLauncher $launcher,
        private readonly ResultHandler $handler,
        private readonly HeldFolderScans $held,
    ) {
        parent::__construct($resolver, $broadcaster, $options, $launcher, $handler, $held);
    }

    #[\Override]
    public function create(): GroupCompletionTracker
    {
        $onTitle = function (string $title): void {
            $this->titles[] = $title;
        };

        return new class ($this->resolver, $this->broadcaster, $this->options, $this->launcher, $this->handler, $this->held, $onTitle) extends GroupCompletionTracker {
            /** @param \Closure(string): void $onTitle */
            public function __construct(TitlePathResolver $resolver, LibraryChangeBroadcaster $broadcaster, RunOptions $options, MediaManagerRenameLauncher $launcher, ResultHandler $handler, HeldFolderScans $held, private readonly \Closure $onTitle)
            {
                parent::__construct($resolver, $broadcaster, $options, $launcher, $handler, $held);
            }

            #[\Override]
            protected function onGroupComplete(string $type, int $groupId): void
            {
                if ($type === 'title') {
                    $title = \Closure::bind(fn(): string => $this->titlePathOf[$groupId] ?? '?', $this, GroupCompletionTracker::class)();
                    ($this->onTitle)(is_string($title) ? $title : '?');
                }
                parent::onGroupComplete($type, $groupId);
            }
        };
    }
}

/** A task that records its batches and says it read each file, in each report unit. */
abstract class RunResultsTask extends AbstractBatchProcessor
{
    /** How many times a run started its narrowing. */
    public static int $begun = 0;

    /** @var list<string> Each batch as its mode, label, and meta, and its files. */
    public array $batches = [];

    /** @var (\Closure(): void)|null What happens after each batch starts. */
    public ?\Closure $onBatch = null;

    /** @var (\Closure(BatchContext): void)|null What happens as each file is worked on, with its batch. */
    public static ?\Closure $onItem = null;

    /** @var (\Closure(string): bool)|null Which files the task would change, or null for none. */
    public static ?\Closure $wouldChange = null;

    protected ?BatchContext $batch = null;

    public function __construct(Config $config, LoggerInterface $logger, ResultHandler $resultHandler, private readonly string $searchMode)
    {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return $this->searchMode;
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->batches[] = json_encode([
            $batch->getBatchData(),
            array_map(static fn(TaskRunFile $file): string => $file->getRealPath(), $batch->getTaskRunFiles()),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if ($this->onBatch !== null) {
            ($this->onBatch)();
        }
        $this->batch = $batch;
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        if (self::$onItem !== null && $this->batch !== null) {
            (self::$onItem)($this->batch);
        }
        if (self::$wouldChange !== null && (self::$wouldChange)($taskRunFile->getRealPath())) {
            return Result::dryRunNoOp('Would change ' . basename($taskRunFile->getRealPath()));
        }
        return Result::successWithObject(ProcessOutcome::unchanged(FileReport::summary('Read ' . basename($taskRunFile->getRealPath()))));
    }
}

#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsFileTask extends RunResultsTask {}

#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false, reportUnit: ReportUnit::Title)]
final class RunResultsTitleTask extends RunResultsTask {}

#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false, reportUnit: ReportUnit::Season)]
final class RunResultsSeasonTask extends RunResultsTask {}

/** Compares the files of each season with each other, as Find Mixed Release Groups does. */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false, reportUnit: ReportUnit::Season)]
final class RunResultsSeasonComparingTask extends RunResultsTask implements ComparesSeasonFilesInterface {}

#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: true)]
final class RunResultsWritingTask extends RunResultsTask {}

/** Says where a named file it moved is now, as Accept finds the original of a stopped split's install in the trash. */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsRelocatingTask extends RunResultsTask implements RelocatesSourcesInterface
{
    /** @var array<string, string> Where each moved file is now, by its path. */
    public static array $movedTo = [];

    public function relocatedSource(string $path): ?string
    {
        return self::$movedTo[$path] ?? null;
    }
}

/** Leaves the sidecars of each video out, as a task that renames a video with its sidecars does. */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsSidecarTask extends RunResultsTask implements CarriesSidecarsInterface {}

/**
 * Drops every second episode, keeps the folders the run saw, which its start empties, and takes the
 * notes file of each such folder after every file it found.
 */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsNarrowingTask extends RunResultsTask implements NarrowsFoundFilesInterface
{
    use NarrowsInBuffers;

    /** @var array<string, true> */
    private array $folders = [];

    public function beginNarrowing(): void
    {
        self::$begun++;
        $this->folders = [];
    }

    public function narrowBuffer(array $files): array
    {
        foreach ($files as $file) {
            $this->folders[dirname($file)] = true;
        }

        // A notes file is one the task takes after every other file, so it never takes it twice.
        return array_values(array_filter($files, static fn(string $file): bool => !str_contains($file, 'E02') && basename($file) !== 'notes.txt'));
    }

    public function filesAfterNarrowing(): array
    {
        $notes = [];
        foreach (array_keys($this->folders) as $folder) {
            if (is_file($folder . '/notes.txt')) {
                $notes[] = $folder . '/notes.txt';
            }
        }

        return $notes;
    }
}

/** Reads every file of the run at its start, title folder by title folder, and checks each title holds its files. */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsStartTask extends RunResultsTask implements RunStartProcessorInterface
{
    use StartsRunFromTitles;

    /** @var list<string> Every file the run's start read. */
    public static array $seen = [];

    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        self::$begun++;
        foreach ($titles->titles() as $title) {
            $files = $titles->filesOf([$title->titlePath]);
            if (count($files) !== $title->files || ($files[0] ?? '') !== $title->firstFile) {
                self::$seen[] = 'The title ' . $title->titlePath . ' does not hold its own files.';
            }
            array_push(self::$seen, ...$files);
        }
    }
}

/**
 * Provides the library's videos in an order of its own, the last first, with a file that is gone,
 * and settles the files of one series itself, as an upload it could not place.
 */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
/** A working table of three rows a page that counts how often a run opens it. */
final class CountingRunList extends RunList
{
    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger, private readonly \Closure $onOpen)
    {
        parent::__construct($mainDatabase, $runnerFactory, $logger, 3);
    }

    #[\Override]
    public function open(): Result
    {
        ($this->onOpen)();

        return parent::open();
    }
}

/**
 * Provides the library's videos as a report of the library does, each settled as the library file
 * it reads, as List Library File History settles them.
 */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsSettlingTask extends RunResultsTask implements SettlesLibraryFilesInterface
{
    public static string $root = '';

    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        return array_map(static fn(string $file): string => self::$root . '/' . $file, BatchRunResultsTest::SHOWS);
    }

    public function settledOutcome(string $path): ProcessOutcome
    {
        return new ProcessOutcome(ItemResolution::Evaluated, writeRunHistory: false);
    }

    public function settledFile(string $path): ?SettledFile
    {
        return null;
    }
}

final class RunResultsProvidingTask extends RunResultsTask implements ProvidesOwnFilesInterface
{
    public static string $root = '';

    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $files = [];
        foreach (array_reverse(BatchRunResultsTest::SHOWS) as $file) {
            $files[] = self::$root . '/' . $file;
        }
        $files[] = self::$root . '/Gone (2000)/Gone.mkv';

        return $files;
    }

    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return str_contains($path, '/Beta (2019)/') ? ProcessOutcome::skipped()->withReport(FileReport::summary('Settled by the task')) : null;
    }
}

/**
 * Takes each file whose name begins with Late just before the first file of its folder, as a
 * rename that frees a name for another file of its folder orders them.
 */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsOrderingTask extends RunResultsTask implements OrdersFoundFilesInterface
{
    public function orderFoundFiles(array $files): array
    {
        $ordered = $files;
        foreach ($files as $file) {
            if (!str_starts_with(basename($file), 'Late')) {
                continue;
            }
            $ordered = array_values(array_filter($ordered, static fn(string $one): bool => $one !== $file));
            foreach ($ordered as $index => $one) {
                if (dirname($one) === dirname($file)) {
                    array_splice($ordered, $index, 0, [$file]);
                    break;
                }
            }
        }

        return $ordered;
    }
}

/**
 * Settles a file of each title folder before the title's first video, as Write NFO Files settles the
 * tvshow.nfo of a series, and names the title as the row's subject.
 */
#[Task(key: 'run-results-test', label: 'Run Results Test', writesFiles: false)]
final class RunResultsFolderFileTask extends RunResultsTask implements SettlesFoundPathsInterface, NamesRowSubjectInterface
{
    use NarrowsInBuffers;

    /** @var array<string, string> The title folder of each folder file, by its path. */
    private array $folderFiles = [];

    /** @var array<int, true> The object IDs of the files of the first batch the task works. */
    private array $earlier = [];

    public function beginNarrowing(): void
    {
        $this->folderFiles = [];
        $this->earlier = [];
    }

    public function narrowBuffer(array $files): array
    {
        $found = [];
        foreach ($files as $file) {
            $title = dirname($file);
            while (str_starts_with(basename($title), 'Season ') || basename($title) === 'Specials') {
                $title = dirname($title);
            }
            $folderFile = $title . '/folder.nfo';
            if (!isset($this->folderFiles[$folderFile])) {
                $this->folderFiles[$folderFile] = $title;
                $found[] = $folderFile;
            }
            $found[] = $file;
        }

        return $found;
    }

    public function filesAfterNarrowing(): array
    {
        return [];
    }

    public function settlePath(string $path): ?ProcessOutcome
    {
        $title = $this->folderFiles[$path] ?? null;
        if ($title === null) {
            return null;
        }
        $outcome = ProcessOutcome::unchanged(FileReport::summary('Wrote the folder file of ' . basename($title)));
        // A large batch's work runs PHP's cycle collection, which frees the files of the batch
        // before, and the work makes and frees objects in their places, so the next file the run
        // makes can take the place of one of them.
        $this->batch = null;
        gc_collect_cycles();
        $made = [];
        $freed = null;
        for ($tries = 0; $tries < 100_000 && $freed === null; $tries++) {
            $object = new \stdClass();
            if (isset($this->earlier[spl_object_id($object)])) {
                $freed = $object;
            } else {
                $made[] = $object;
            }
        }
        unset($made, $object, $freed);

        return $outcome;
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        parent::beforeBatch($batch);
        // The places in memory of the files of the first batch the task works.
        if ($this->earlier === []) {
            foreach ($batch->getTaskRunFiles() as $file) {
                $this->earlier[spl_object_id($file)] = true;
            }
        }
    }

    public function rowSubject(string $path): string
    {
        $title = $this->folderFiles[$path] ?? null;

        return $title === null ? '' : 'Shows/' . basename($title);
    }
}

/** Counts the identity prefetch reads a run makes: of a whole scope, and of a page's file IDs. */
final class CountingScopeRepository extends MediaFileScopeRepository
{
    public int $prefixReads = 0;

    /** @var list<int> The number of IDs each read of a page asked for. */
    public array $idReads = [];

    #[\Override]
    public function findLiveFilesByPathPrefix(string $directory): Result
    {
        $this->prefixReads++;

        return parent::findLiveFilesByPathPrefix($directory);
    }

    #[\Override]
    public function findLiveFilesByIds(array $ids): Result
    {
        $this->idReads[] = count($ids);

        return parent::findLiveFilesByIds($ids);
    }
}

/** A working table that calls back once the run wrote the season or title rows of its first page. */
final class StoppingRunList extends RunList
{
    private bool $called = false;

    /** @param \Closure(): void $onUnits */
    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $runnerFactory, LoggerInterface $logger, int $pageRows, private readonly \Closure $onUnits)
    {
        parent::__construct($mainDatabase, $runnerFactory, $logger, $pageRows);
    }

    #[\Override]
    public function setUnits(array $unitOf): Result
    {
        $set = parent::setUnits($unitOf);
        if (!$this->called) {
            $this->called = true;
            ($this->onUnits)();
        }

        return $set;
    }
}
