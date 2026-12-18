<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\AlbumsWithoutMediaCleaner;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Identity\MediaIdentityPurgeRepository;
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
use App\Web\PresetPreview\ShippedExtensionGroups;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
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
    private MediaIdentityPurgeRepository&MockObject $titles;
    private bool $dryRun = false;

    protected function setUp(): void
    {
        $this->purger = $this->createMock(LibraryDataPurger::class);
        $this->removal = $this->createMock(LibraryRemoval::class);
        $this->workFolders = $this->createMock(WorkFolderService::class);
        $this->reporter = $this->createMock(TaskProgressReporter::class);
        $this->titles = $this->createMock(MediaIdentityPurgeRepository::class);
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
        $armed = false;
        // Each batch's line states rows already committed, so it is marked to be written, because a
        // cancel stops the worker before it can say more and the monitor keeps the last line written.
        $this->reporter->method('writeNextLine')->willReturnCallback(static function () use (&$armed): void {
            $armed = true;
        });
        $this->reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages, &$armed): void {
            $messages[] = [$percent, $message, $armed];
            $armed = false;
        });
        $this->removal->expects(self::once())->method('removeLibrary')->with('movies')->willReturn(Result::success());

        $outcome = $this->outcome(['purge_library_id' => 7, 'then_remove' => 'library', 'remove_key' => 'movies']);

        self::assertSame([
            [5, 'Finding the scanned data of Movies.', false],
            [42, 'Removed 1,000 of 2,000 files.', true],
            [92, 'Removed 50 of 100 titles.', true],
        ], $messages);
        self::assertSame('The scanned data of Movies is gone, along with 100 titles. The library was removed.', $outcome);
    }

    /**
     * Each batch's line is written inside the batch's transaction too, with the percent the line
     * after the commit carries, so a purge Cancel Task stops right after a commit keeps a line that
     * counts that batch.
     */
    public function testEachBatchWritesItsLineInsideItsTransaction(): void
    {
        $this->purger->expects(self::once())->method('purgeByLibrary')->with(7)
            ->willReturnCallback(static function (int $id, ?\Closure $progress, ?\Closure $committing): Result {
                self::assertNotNull($committing);
                $committing('files', 1000, 2000);
                $committing('titles', 100, 100);

                return Result::successWithArray(['files_deleted' => 2000, 'titles_deleted' => 100]);
            });
        $lines = [];
        $this->reporter->method('writeCommittedLine')->willReturnCallback(static function (int $percent, string $message) use (&$lines): void {
            $lines[] = [$percent, $message];
        });
        $this->removal->method('removeLibrary')->willReturn(Result::success());

        $this->outcome(['purge_library_id' => 7, 'then_remove' => 'library', 'remove_key' => 'movies']);

        self::assertSame([[42, 'Removed 1,000 of 2,000 files.'], [99, 'Removed 100 of 100 titles.']], $lines);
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

        self::assertSame('The purge of Movies stopped early. Purge it again to remove the rest.', $outcome);
    }

    public function testAFailedPurgeRemovesNothing(): void
    {
        $this->purger->method('purgeByPath')->willReturn(Result::databaseFailure('locked'));
        $this->removal->expects(self::never())->method('removePath');

        $result = $this->task()->execute($this->context(['purge_path' => '/media/old', 'then_remove' => 'path', 'remove_key' => 'movies']), $this->reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
    }

    public function testAWorkFolderIsForgottenOnceItsRowsArePurged(): void
    {
        $this->purger->expects(self::once())->method('purgeByPath')->with('/work/downloads')
            ->willReturn(Result::successWithArray(['files_deleted' => 3, 'titles_deleted' => 1]));
        $this->workFolders->expects(self::once())->method('forget')->with('downloads')->willReturn(Result::success());

        $outcome = $this->outcome(['purge_path' => '/work/downloads', 'then_remove' => 'work-folder', 'remove_key' => 'downloads']);

        self::assertStringEndsWith('along with 1 title. The work folder was removed.', $outcome);
    }

    public function testARemovalRefusedAfterThePurgeSaysTheDataIsGone(): void
    {
        $this->purger->method('purgeByPath')->willReturn(Result::successWithArray(['files_deleted' => 3, 'titles_deleted' => 1]));
        $this->removal->method('removePath')->willReturn(Result::invalidArgumentFailure('Path not found.'));

        $result = $this->task()->execute($this->context(['purge_path' => '/media/old', 'then_remove' => 'path', 'remove_key' => 'movies']), $this->reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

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
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isNoOp());
    }

    /**
     * Remove Empty Titles on Settings, Database runs here, with the titles the person checked
     * among those that hold their tags or choices.
     */
    public function testTheEmptyTitlesArePurgedWithTheTitlesThePersonChecked(): void
    {
        $this->purger->expects(self::once())->method('purgeTitlesEmptiedByMoves')->with([7, 9])
            ->willReturn(Result::successWithArray(['files_deleted' => 4, 'titles_deleted' => 3]));
        $messages = [];
        $this->reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$messages): void {
            $messages[] = [$percent, $message];
        });

        $outcome = $this->outcome(['purge_titles' => PurgeScannedDataSystemTask::PURGE_EMPTY_TITLES, 'purge_title_ids' => '7,9']);

        self::assertSame([[6, 'Removing the empty titles.']], $messages);
        self::assertSame('', $outcome);
    }

    public function testRemoveEmptyTitlesSaysWhyItRemovedNothing(): void
    {
        $this->purger->expects(self::once())->method('purgeTitlesEmptiedByMoves')->with([])
            ->willReturn(Result::successWithArray(['files_deleted' => 0, 'titles_deleted' => 0], 'There is no empty title to remove.'));

        self::assertSame('There is no empty title to remove.', $this->outcome(['purge_titles' => PurgeScannedDataSystemTask::PURGE_EMPTY_TITLES]));
    }

    /** Remove Albums runs here with the albums the person chose, and checks them again in the purge. */
    public function testTheChosenAlbumsArePurged(): void
    {
        $album = ['id' => 3, 'title' => 'A', 'artist' => 'B', 'title_path' => '/m/B/A', 'files' => ['/m/B/A/cover.jpg']];
        $this->titles->method('listAlbumsWithoutMedia')->willReturn(Result::successWithArray([$album, ['id' => 4] + $album]));
        $this->purger->expects(self::once())->method('purgeTitles')->with([3, 4], 'albums without audio or video')
            ->willReturn(Result::successWithArray(['files_deleted' => 2, 'titles_deleted' => 2]));

        self::assertSame('', $this->outcome(['purge_titles' => PurgeScannedDataSystemTask::PURGE_ALBUMS_WITHOUT_MEDIA, 'purge_title_ids' => '3,4']));
    }

    public function testAnAlbumThatChangedSinceTheListStopsThePurge(): void
    {
        $this->titles->method('listAlbumsWithoutMedia')->willReturn(Result::successWithArray([]));
        $this->purger->expects(self::never())->method('purgeTitles');

        $result = $this->task()->execute($this->context(['purge_titles' => PurgeScannedDataSystemTask::PURGE_ALBUMS_WITHOUT_MEDIA, 'purge_title_ids' => '3']), $this->reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertSame(AlbumsWithoutMediaCleaner::CHANGED, $result->getMessage());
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
            'titles with a library'       => [['purge_library_id' => 7, 'purge_titles' => 'empty-titles']],
            'unknown titles'              => [['purge_titles' => 'every-title']],
            'albums with none chosen'     => [['purge_titles' => 'albums-without-media']],
            'titles with a removal'       => [['purge_titles' => 'empty-titles', 'then_remove' => 'library', 'remove_key' => 'movies']],
        ];
    }

    /** @param array<string, mixed> $options */
    private function outcome(array $options): string
    {
        $result = $this->task()->execute($this->context($options), $this->reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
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
            new AlbumsWithoutMediaCleaner($this->titles, new AudioVideoExtensions(new ShippedExtensionGroups()), $this->purger, self::createStub(ResultHandler::class)),
            $libraries,
            $statistics,
            $runOptions,
            self::createStub(ResultHandler::class),
            $taskOptions,
            new TaskOptionApplier($runOptions, $taskOptions, self::createStub(ExtensionGroupService::class)),
        );
    }
}
