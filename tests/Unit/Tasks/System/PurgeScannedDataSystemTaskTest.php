<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Libraries\LibraryRemoval;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\WorkFolderService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\PurgeScannedDataSystemTask;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Purge Scanned Data purges one library, one path, a work folder, or the orphaned files in a
 * job, and removes the library, the path, or the work folder once a whole purge succeeds.
 */
#[AllowMockObjectsWithoutExpectations]
final class PurgeScannedDataSystemTaskTest extends TestCase
{
    private LibraryDataPurger&MockObject $purger;
    private LibraryRemoval&MockObject $removal;
    private WorkFolderService&MockObject $workFolders;
    private TaskProgressReporter&MockObject $reporter;
    private bool $dryRun = false;

    protected function setUp(): void
    {
        $this->purger = $this->createMock(LibraryDataPurger::class);
        $this->removal = $this->createMock(LibraryRemoval::class);
        $this->workFolders = $this->createMock(WorkFolderService::class);
        $this->reporter = $this->createMock(TaskProgressReporter::class);
    }

    public function testALibraryPurgeReportsItsProgressAndRemovesTheLibraryAfterIt(): void
    {
        $this->purger->expects(self::once())->method('purgeByLibrary')->with(7)
            ->willReturnCallback(static function (int $id, ?\Closure $progress): Result {
                self::assertNotNull($progress);
                self::assertTrue($progress('files', 1000, 2000));
                self::assertTrue($progress('titles', 50, 100));

                return Result::successWithArray(['files_deleted' => 2000, 'titles_deleted' => 100]);
            });
        $messages = [];
        $this->reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages): void {
            $messages[] = [$percent, $message];
        });
        $this->removal->expects(self::once())->method('removeLibrary')->with('movies')->willReturn(Result::success());

        $outcome = $this->outcome(['purge_library_id' => 7, 'then_remove' => 'library', 'remove_key' => 'movies']);

        self::assertSame([
            [1, 'Finding the scanned data of Movies.'],
            [42, 'Removed 1,000 of 2,000 files.'],
            [92, 'Removed 50 of 100 titles.'],
        ], $messages);
        self::assertSame('Purged the scanned data of Movies: 2,000 files and 100 titles. The library was removed.', $outcome);
    }

    /** A run stopped partway removes nothing, because the scope still has rows the library's paths find. */
    public function testAStoppedPurgeKeepsTheLibraryAndSaysToPurgeAgain(): void
    {
        $this->reporter->method('isCancelRequested')->willReturn(true);
        $this->purger->method('purgeByLibrary')->willReturnCallback(static function (int $id, ?\Closure $progress): Result {
            self::assertNotNull($progress);
            self::assertFalse($progress('files', 2000, 30000), 'A stop request ends the purge after its batch.');

            return Result::successWithArray(['files_deleted' => 2000, 'titles_deleted' => 0]);
        });
        $this->removal->expects(self::never())->method('removeLibrary');

        $outcome = $this->outcome(['purge_library_id' => 7, 'then_remove' => 'library', 'remove_key' => 'movies']);

        self::assertSame('The purge of Movies stopped after it removed 2,000 files and 0 titles. Purge it again to remove the rest.', $outcome);
    }

    public function testAFailedPurgeRemovesNothing(): void
    {
        $this->purger->method('purgeByPath')->willReturn(Result::databaseFailure('locked'));
        $this->removal->expects(self::never())->method('removePath');

        $result = $this->task()->execute($this->context(['purge_path' => '/media/old', 'then_remove' => 'path', 'remove_key' => 'movies']), $this->reporter);

        self::assertTrue($result->isFailure());
    }

    public function testAWorkFolderIsForgottenOnceItsRowsArePurged(): void
    {
        $this->purger->expects(self::once())->method('purgeByPath')->with('/work/downloads')
            ->willReturn(Result::successWithArray(['files_deleted' => 3, 'titles_deleted' => 1]));
        $this->workFolders->expects(self::once())->method('forget')->with('downloads')->willReturn(Result::success());

        $outcome = $this->outcome(['purge_path' => '/work/downloads', 'then_remove' => 'work-folder', 'remove_key' => 'downloads']);

        self::assertStringEndsWith('3 files and 1 title. The work folder was removed.', $outcome);
    }

    public function testARemovalRefusedAfterThePurgeSaysTheDataIsGone(): void
    {
        $this->purger->method('purgeByPath')->willReturn(Result::successWithArray(['files_deleted' => 3, 'titles_deleted' => 1]));
        $this->removal->method('removePath')->willReturn(Result::invalidArgumentFailure('Path not found.'));

        $result = $this->task()->execute($this->context(['purge_path' => '/media/old', 'then_remove' => 'path', 'remove_key' => 'movies']), $this->reporter);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('was purged, but the path itself could not be removed: Path not found.', $result->getMessage());
    }

    public function testTheOrphanedFilesPurgeSaysWhyItPurgedNothing(): void
    {
        $this->purger->method('purgeOrphanedFiles')->willReturn(Result::successWithArray(['files_deleted' => 0, 'titles_deleted' => 0], 'No library paths are configured, so nothing can be called orphaned.'));

        self::assertSame('No library paths are configured, so nothing can be called orphaned.', $this->outcome(['purge_orphaned_files' => true]));
    }

    public function testADryRunPurgesNothing(): void
    {
        $this->dryRun = true;
        $this->purger->expects(self::never())->method('purgeByLibrary');

        $result = $this->task()->execute($this->context(['purge_library_id' => 7]), $this->reporter);

        self::assertTrue($result->isNoOp());
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('refusedLaunches')]
    public function testALaunchThatNamesNoOneScopeOrAMismatchedRemovalIsRefused(array $options): void
    {
        $this->purger->expects(self::never())->method(self::anything());

        self::assertTrue($this->task()->validate($this->context($options))->isFailure());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedLaunches(): array
    {
        return [
            'no scope'                    => [[]],
            'two scopes'                  => [['purge_library_id' => 7, 'purge_path' => '/media/old']],
            'a library removed by a path' => [['purge_path' => '/media/old', 'then_remove' => 'library', 'remove_key' => 'movies']],
            'a removal with no key'       => [['purge_library_id' => 7, 'then_remove' => 'library']],
            'an unknown removal'          => [['purge_library_id' => 7, 'then_remove' => 'everything', 'remove_key' => 'movies']],
        ];
    }

    /** @param array<string, mixed> $options */
    private function outcome(array $options): string
    {
        $result = $this->task()->execute($this->context($options), $this->reporter);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome->message;
    }

    /** @param array<string, mixed> $options */
    private function context(array $options): TaskExecutionContext
    {
        return new TaskExecutionContext(5, TaskKeys::of(PurgeScannedDataSystemTask::class), $options, [], null);
    }

    private function task(): PurgeScannedDataSystemTask
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('loadNameMap')->willReturn([7 => 'Movies']);
        $statistics = self::createStub(LibraryStatisticsCache::class);
        $statistics->method('markAllStale')->willReturn(Result::success());
        $runOptions = new RunOptions($this->dryRun ? ['dry-run' => true] : []);
        $taskOptions = new TaskRunOptions();

        return new PurgeScannedDataSystemTask(
            $this->purger,
            $this->removal,
            $this->workFolders,
            $libraries,
            $statistics,
            $runOptions,
            self::createStub(ResultHandler::class),
            $taskOptions,
            new TaskOptionApplier($runOptions, $taskOptions, self::createStub(ExtensionGroupService::class)),
        );
    }
}
