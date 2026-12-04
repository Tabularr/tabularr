<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A task skips its per-file PHP check only when its own query selected the run's files. The
 * task's query-mode default counts as much as a Library Database choice. Named folders and `run_all`
 * run that query too, and named files walk the disk, so the check runs there. A task with no
 * query of its own reads every live file, so the check runs there too.
 */
final class AbstractBatchProcessorSkipFilteringTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>, list<string>, bool, bool}> */
    public static function cases(): iterable
    {
        yield 'the task default is query' => ['automatic', SearchMode::QUERY, [], [], false, true];
        yield 'Library Database runs a query task its query' => ['database', SearchMode::QUERY, [], [], false, true];
        yield 'Library Database lists a filesystem task' => ['database', SearchMode::FILESYSTEM, [], [], false, false];
        yield 'Disk overrides a query default' => ['disk', SearchMode::QUERY, [], ['/library/Show'], false, false];
        yield 'an unknown choice falls back to the default' => ['bogus', SearchMode::QUERY, [], [], false, true];
        yield 'the task default is filesystem' => ['automatic', SearchMode::FILESYSTEM, [], [], false, false];
        yield 'explicit files walk the disk' => ['automatic', SearchMode::QUERY, ['/library/Movie.mkv'], [], false, false];
        yield 'a Library Database run on files walks the disk' => ['database', SearchMode::QUERY, ['/library/Movie.mkv'], [], false, false];
        yield 'explicit folders run the query' => ['automatic', SearchMode::QUERY, [], ['/library/Show'], false, true];
        yield 'run_all runs the query' => ['automatic', SearchMode::QUERY, [], [], true, true];
        yield 'explicit folders in filesystem mode walk the disk' => ['automatic', SearchMode::FILESYSTEM, [], ['/library/Show'], false, false];
        yield 'files beside folders walk the disk' => ['automatic', SearchMode::QUERY, ['/library/Movie.mkv'], ['/library/Show'], false, false];
    }

    /**
     * @param list<string> $files
     * @param list<string> $directories
     */
    #[DataProvider('cases')]
    public function testTheTaskSkipsItsPhpCheckOnlyForFilesItsQuerySelected(
        string $fileSource,
        string $taskDefault,
        array $files,
        array $directories,
        bool $runAll,
        bool $expected,
    ): void {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn($fileSource);
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('isRunAll')->willReturn($runAll);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);

        $task = new SkipFilteringFixtureTask($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
        $task->defaultSearchMode = $taskDefault;

        self::assertSame($expected, $task->skipsFiltering());
    }

    public function testATriggerRunOfAQueryTaskKeepsItsPhpCheck(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(false);
        $runOptions->method('getDirectories')->willReturn(['/library/Show']);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);

        $task = new SkipFilteringFixtureTask($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
        $task->defaultSearchMode = SearchMode::QUERY;

        self::assertFalse($task->skipsFiltering());
    }

    public function testATaskWithNoQueryOfItsOwnKeepsItsPhpCheck(): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFileSource')->willReturn('automatic');
        $runOptions->method('isStartedByPersonOrSchedule')->willReturn(true);
        $runOptions->method('getFiles')->willReturn([]);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('isRunAll')->willReturn(false);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);

        $task = new SkipFilteringFixtureTask($config, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
        $task->defaultSearchMode = SearchMode::QUERY;
        $task->hasSearchQuery = false;

        self::assertFalse($task->skipsFiltering());
    }
}

#[Task(key: 'fixture-skip-filtering', label: 'Skip Filtering', writesFiles: false, mutatesFiles: false)]
final class SkipFilteringFixtureTask extends AbstractBatchProcessor
{
    public string $defaultSearchMode = SearchMode::FILESYSTEM;

    public bool $hasSearchQuery = true;

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return $this->defaultSearchMode;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->hasSearchQuery ? new BuiltQuery('SELECT mf.path FROM media_files mf') : null;
    }

    public function skipsFiltering(): bool
    {
        return $this->shouldSkipFiltering();
    }

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return Result::noOp();
    }
}
