<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TimeLimit;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\ExportAsCsvSystemTask;
use App\Tasks\System\ViewExport\ViewCsvFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FakeMediaViewRows;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Runs Export Table View as CSV inside a temporary data root, with the table's rows played by a fake. */
final class ExportAsCsvSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int JOB_ID = 4321;

    private string $root;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('export-as-csv');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testARunWithNoViewIsRefusedBeforeItStarts(): void
    {
        $result = $this->task(self::rows([]))->validate($this->context(''));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertStringContainsString(NameMark::fromStars('the *Media Table*'), $result->getMessage());
    }

    public function testTheViewIsSavedUnderTheExportsFolderInTheRunsName(): void
    {
        $source = self::rows([['Title', 'Size'], ['Arrival', '2 GB'], ['Dune, Part Two', '=SUM(A1)']]);
        $result = $this->task($source)->execute($this->context('view=flat&sort=file.file_size&dir=desc'), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('view=flat&sort=file.file_size&dir=desc', $source->askedFor);
        $path = $this->root . '/exports/media-table-' . self::JOB_ID . '.csv';
        self::assertSame($path, ViewCsvFile::path(self::JOB_ID));
        self::assertSame(
            CsvWriter::BYTE_ORDER_MARK . "Title,Size\r\nArrival,2 GB\r\n\"Dune, Part Two\",'=SUM(A1)\r\n",
            file_get_contents($path),
        );
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        $size = filesize($path);
        self::assertIsInt($size);
        self::assertSame(
            'Wrote media-table-4321.csv, ' . (new ByteFormatter())->format($size) . NameMark::fromStars('. *Download* it from this run\'s *Task Monitor*. 2 rows saved.'),
            $outcome->terminalMessage(),
        );
    }

    /** A purged file's row is gone, so the closing line says the file leaves it out. */
    public function testTheClosingLineCountsTheFilesPurgedDuringTheRun(): void
    {
        foreach ([1 => '1 file was purged during the run and left out.', 3 => '3 files were purged during the run and left out.'] as $purged => $sentence) {
            $source = self::rows([['Title'], ['Arrival']]);
            $source->purged = $purged;
            $result = $this->task($source)->execute($this->context('view=flat'), self::createStub(TaskProgressReporter::class));
            SystemTaskLines::assertLeavesTheCountToTheBar($result);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringContainsString(' B. ' . $sentence . NameMark::fromStars(' *Download* it from'), $result->getMessage());
        }
    }

    public function testProgressCountsTheRowsWrittenAgainstTheViewsTotal(): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });

        $result = $this->task(self::rows([['A'], ['1'], ['2'], ['3'], ['4']], blockSize: 2))->execute($this->context('view=flat'), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());

        self::assertSame([
            ['running', 1, 'Reading the view'],
            ['running', 50, 'Wrote 2 of 4 rows'],
            ['running', 99, 'Wrote 4 of 4 rows'],
        ], $events);
    }

    public function testACancelStopsTheExportAndLeavesNoPartialFile(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(true);
        $source = self::rows([['A'], ['1'], ['2'], ['3']], blockSize: 1);

        $result = $this->task($source)->execute($this->context('view=flat'), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertSame(1, $source->blocksWritten, 'the source stops at the first block the run refuses');
        self::assertFileDoesNotExist(ViewCsvFile::path(self::JOB_ID));
        // The user asked for it, so it is no failure and adds no row to the Events page.
        self::assertTrue($result->isNoOp(), $result->getMessage());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
    }

    /** The run ends on its own at its limit, or the backstop kills the worker and leaves the partial file. */
    public function testTheTimeLimitStopsTheExportAndLeavesNoPartialFile(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(60);
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function () use ($clock): void {
            $clock->advance(40.0);
        });
        $source = self::rows([['A'], ['1'], ['2'], ['3']], blockSize: 1);

        $result = $this->task($source, $deadline)->execute($this->context('view=flat'), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertSame($deadline->stopReason(TimeLimit::PerRun), $result->getMessage());
        self::assertSame(2, $source->blocksWritten);
        self::assertFileDoesNotExist(ViewCsvFile::path(self::JOB_ID));
    }

    public function testAFailedReadLeavesNoPartialFile(): void
    {
        $source = self::rows([['A'], ['1']]);
        $source->failure = 'The view could not be read: database is locked';

        $result = $this->task($source)->execute($this->context('view=flat'), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('database is locked', $result->getMessage());
        self::assertFileDoesNotExist(ViewCsvFile::path(self::JOB_ID));
    }

    private function task(FakeMediaViewRows $source, ?TaskDeadline $deadline = null): ExportAsCsvSystemTask
    {
        return new ExportAsCsvSystemTask(
            $source,
            new ByteFormatter(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $deadline ?? new TaskDeadline(new SettableMonotonicClock()),
        );
    }

    private function context(string $view): TaskExecutionContext
    {
        return new TaskExecutionContext(self::JOB_ID, '09d9afa7', [ExportAsCsvSystemTask::OPTION_VIEW => $view], [], null);
    }

    /**
     * @param list<list<string>> $rows The header first.
     * @param positive-int $blockSize
     */
    private static function rows(array $rows, int $blockSize = 100): FakeMediaViewRows
    {
        return new FakeMediaViewRows($rows, $blockSize);
    }
}
