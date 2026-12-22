<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\MoveBackPlan;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\RenameUndoLauncher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Undo turns a finished rename job's move list into an explicit rename-files run. */
#[AllowMockObjectsWithoutExpectations]
final class RenameUndoLauncherTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;
    use UnreadableMediaFiles;

    private const array MOVES = ['moves' => [
        ['old_path' => 'D:/tv/a.mkv', 'new_path' => 'D:/tv/b.mkv'],
        ['old_path' => 'D:/tv/c.mkv', 'new_path' => 'D:/tv/a.mkv'],
    ]];

    public function testLaunchesTheMovesBackwardsWithTheJobsChoices(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key'        => TaskKeys::of(RenameFiles::class),
            'plan'           => [
                'version'                => 1,
                'mode'                   => 'explicit',
                'undo_of'                => 9,
                'ask_connections_to_rescan' => true,
                'preserve_subtitle_tags' => false,
                'entries'                => [
                    ['media_file_id' => 31, 'path' => 'D:/tv/a.mkv', 'new_name' => 'c.mkv'],
                    ['media_file_id' => 32, 'path' => 'D:/tv/b.mkv', 'new_name' => 'a.mkv'],
                ],
            ],
            'trigger_source' => 'manual',
        ])->willReturn(Result::successWithArray(['job_id' => 10]));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['D:/tv/a.mkv', ['id' => 31, 'media_item_id' => 1]],
            ['D:/tv/b.mkv', ['id' => 32, 'media_item_id' => 2]],
        ]));

        $result = $this->launcher(
            $this->job(['plan_json' => '{"ask_connections_to_rescan":true}']),
            self::MOVES,
            $files,
            $handler,
        )->launch(9);

        self::assertTrue($result->isSuccess());
        self::assertSame(['job_id' => 10, 'undone_files' => 2], $result->getValue());
    }

    /**
     * An undo whose records the database did not answer about launches nothing and says so,
     * because skipping those files would put back the other names alone, or call the files not
     * in the library.
     */
    public function testAnUndoWhoseRecordReadFailsLaunchesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $result = $this->launcher($this->job(), self::MOVES, $this->unreadableMediaFiles($this->createTemporaryDirectory('undo-unread')), $handler)->launch(9);

        self::assertSame(
            [true, 'Task #9 cannot be undone, because the database did not answer about D:\\tv\\a.mkv.'],
            [$result->isDatabaseFailure(), $result->getMessage()],
        );
    }

    public function testAFileWithNoRecordAtItsNewPathUsesTheRecordOfItsOldPath(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(self::callback(
                static fn(array $input): bool => is_array($input['plan'] ?? null) && $input['plan']['entries'] === [
                    ['media_file_id' => 40, 'path' => 'D:/tv/new.mkv', 'new_name' => 'old.mkv'],
                ],
            ))
            ->willReturn(Result::successWithArray(['job_id' => 10]));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['D:/tv/new.mkv', null],
            ['D:/tv/old.mkv', ['id' => 40, 'media_item_id' => 1]],
        ]));

        $result = $this->launcher($this->job(), ['moves' => [['old_path' => 'D:/tv/old.mkv', 'new_path' => 'D:/tv/new.mkv']]], $files, $handler)
            ->launch(9);

        self::assertTrue($result->isSuccess());
    }

    /** A sidecar's move rides on its video's entry, tracked or not, and is no entry of its own. */
    public function testASidecarGoesBackWithItsVideo(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(self::callback(
                static fn(array $input): bool => is_array($input['plan'] ?? null) && $input['plan']['entries'] === [
                    ['media_file_id' => 50, 'path' => 'D:/tv/Film.mkv', 'new_name' => 'Movie.mkv', 'sidecars' => [
                        ['path' => 'D:/tv/Film.en.srt', 'new_name' => 'Movie.en.srt'],
                        ['path' => 'D:/tv/Film.nfo', 'new_name' => 'Movie.nfo'],
                    ]],
                ],
            ))
            ->willReturn(Result::successWithArray(['job_id' => 10]));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['D:/tv/Film.mkv', ['id' => 50, 'media_item_id' => 1]],
        ]));

        $result = $this->launcher($this->job(), ['moves' => [
            ['old_path' => 'D:/tv/Movie.mkv', 'new_path' => 'D:/tv/Film.mkv'],
            ['old_path' => 'D:/tv/Movie.en.srt', 'new_path' => 'D:/tv/Film.en.srt', 'sidecar_of' => 'D:/tv/Film.mkv'],
            ['old_path' => 'D:/tv/Movie.nfo', 'new_path' => 'D:/tv/Film.nfo', 'sidecar_of' => 'D:/tv/Film.mkv'],
        ]], $files, $handler)->launch(9);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue()['undone_files'] ?? null);
    }

    /**
     * A later run of Rename Files to Episode Order carries a subtitle this job left at the video's old name on
     * to the video's new name, and writes the move down as its own. This job's undo takes the subtitle
     * back with the video, so it does not stay at a name that another file comes back to. A sidecar a
     * later run moved from another name, and one of a job before this one, stay where they are.
     */
    public function testASubtitleALaterRunCarriedOnGoesBackWithItsVideo(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(self::callback(
                static fn(array $input): bool => is_array($input['plan'] ?? null) && $input['plan']['entries'] === [
                    ['media_file_id' => 52, 'path' => 'D:/tv/Show S01E02.mkv', 'new_name' => 'Show S01E01.mkv'],
                    ['media_file_id' => 51, 'path' => 'D:/tv/Show S01E03.mkv', 'new_name' => 'Show S01E02.mkv', 'sidecars' => [
                        ['path' => 'D:/tv/Show S01E03.nfo', 'new_name' => 'Show S01E02.nfo'],
                        ['path' => 'D:/tv/Show S01E03.en.srt', 'new_name' => 'Show S01E02.en.srt'],
                        ['path' => 'D:/tv/Subs/Show S01E03.fr.srt', 'new_name' => 'Show S01E02.fr.srt', 'subfolder' => 'Subs'],
                    ]],
                ],
            ))
            ->willReturn(Result::successWithArray(['job_id' => 10]));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['D:/tv/Show S01E03.mkv', ['id' => 51, 'media_item_id' => 5]],
            ['D:/tv/Show S01E02.mkv', ['id' => 52, 'media_item_id' => 4]],
        ]));
        $later = [
            ['job_id' => 12, 'index' => 0, 'item' => ['old_path' => 'D:/tv/Show S01E02.en.srt', 'new_path' => 'D:/tv/Show S01E03.en.srt', 'sidecar_of' => 'D:/tv/Show S01E03.mkv'], 'since' => null],
            ['job_id' => 12, 'index' => 1, 'item' => ['old_path' => 'D:/tv/Subs/Show S01E02.fr.srt', 'new_path' => 'D:/tv/Subs/Show S01E03.fr.srt', 'sidecar_of' => 'D:/tv/Show S01E03.mkv'], 'since' => null],
            ['job_id' => 13, 'index' => 0, 'item' => ['old_path' => 'D:/tv/Other.en.srt', 'new_path' => 'D:/tv/Show S01E03.de.srt', 'sidecar_of' => 'D:/tv/Show S01E03.mkv'], 'since' => null],
            ['job_id' => 13, 'index' => 1, 'item' => ['old_path' => 'D:/tv/Show S01E05.en.srt', 'new_path' => 'D:/tv/Show S01E06.en.srt', 'sidecar_of' => 'D:/tv/Show S01E06.mkv'], 'since' => null],
        ];

        $result = $this->launcher($this->job(), ['moves' => [
            ['old_path' => 'D:/tv/Show S01E02.mkv', 'new_path' => 'D:/tv/Show S01E03.mkv', 'item_id' => 5],
            ['old_path' => 'D:/tv/Show S01E02.nfo', 'new_path' => 'D:/tv/Show S01E03.nfo', 'sidecar_of' => 'D:/tv/Show S01E03.mkv'],
            ['old_path' => 'D:/tv/Show S01E01.mkv', 'new_path' => 'D:/tv/Show S01E02.mkv', 'item_id' => 4],
        ]], $files, $handler, $later)->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** An undo that cannot read what later runs carried on launches nothing, because it could leave a subtitle at a name a file comes back to. */
    public function testAnUndoThatCannotReadTheLaterRunsLaunchesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $result = $this->launcher($this->job(), self::MOVES, self::createStub(MediaFileRepository::class), $handler, Result::databaseFailure('database is locked'))->launch(9);

        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
    }

    public function testAJobWithoutMovesIsRefused(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $result = $this->launcher($this->job(), [], self::createStub(MediaFileRepository::class), $handler)->launch(9);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Task #9 has no renames to undo. Undo lasts as long as the task history.', $result->getMessage());
    }

    public function testAnEarlierNamePastTheNameLimitRefusesTheWholeUndo(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $long = str_repeat('a', 252) . '.mkv';

        $result = $this->launcher(
            $this->job(),
            ['moves' => [['old_path' => 'D:/tv/' . $long, 'new_path' => 'D:/tv/b.mkv']]],
            self::createStub(MediaFileRepository::class),
            $handler,
        )->launch(9);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('Task #9 cannot be undone. The name ' . $long . ' is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit('D:/tv')) . ', past the 255 a file name can hold.', $result->getMessage());
    }

    public function testARunningJobAndAnotherTaskAreRefused(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $files = self::createStub(MediaFileRepository::class);

        $running = $this->launcher($this->job(['status' => 'running']), self::MOVES, $files, $handler)->launch(9);
        $other = $this->launcher($this->job(['task_key' => TaskKeys::of(\App\Tasks\User\Manage\CopyFiles::class)]), self::MOVES, $files, $handler)->launch(9);

        self::assertTrue($running->isInvalidArgumentFailure());
        self::assertTrue($other->isInvalidArgumentFailure());
        self::assertSame('Task #9 is still running.', $running->getMessage());
        self::assertSame('Task #9 is not a rename.', $other->getMessage());
    }

    public function testTheUndoOfARenameToAnEpisodeOrderPutsFilesBackInTheirFoldersWithTheirWatchHistory(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/Season 02/S02E01.mkv', 'new_path' => '/tv/Show/Season 01/S01E13.mkv'],
            ['old_path' => '/tv/Show/Season 02/S02E01.srt', 'new_path' => '/tv/Show/Season 01/S01E13.srt', 'sidecar_of' => '/tv/Show/Season 01/S01E13.mkv'],
            ['old_path' => '/tv/Show/Season 01/S01E05.mkv', 'new_path' => '/tv/Show/Season 01/S01E04.mkv'],
        ]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(RenameToEpisodeOrder::class), 'options_json' => json_encode(['save_watch_history' => true, 'ask_connections_to_rescan' => true])]);

        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());

        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame([true, true, true], [$plan['renumbers'] ?? null, $plan['put_watch_history_back'] ?? null, $plan['ask_connections_to_rescan'] ?? null]);
        self::assertSame([
            ['media_file_id' => 4, 'path' => '/tv/Show/Season 01/S01E04.mkv', 'new_name' => 'S01E05.mkv'],
            ['media_file_id' => 4, 'path' => '/tv/Show/Season 01/S01E13.mkv', 'new_name' => 'S02E01.mkv', 'sidecars' => [['path' => '/tv/Show/Season 01/S01E13.srt', 'new_name' => 'S02E01.srt']], 'new_folder' => '/tv/Show/Season 02'],
        ], $plan['entries'] ?? null);
        self::assertTrue(RenamePlan::fromArray($plan)->isSuccess());
    }

    /**
     * The undo of Move Episodes into Season Folders moves each episode back to its series folder with
     * its sidecars, takes the run's choice to ask the connections to rescan from its options, and
     * names the folders the run made, which alone it removes when it leaves them empty.
     */
    public function testTheUndoOfAMoveIntoSeasonFoldersMovesEpisodesBackAndNamesTheFoldersTheRunMade(): void
    {
        $moves = [
            RenameMoveList::LIST_KEY => [
                ['old_path' => '/tv/Show/Show S01E06.mkv', 'new_path' => '/tv/Show/Season 01/Show S01E06.mkv'],
                ['old_path' => '/tv/Show/Show S01E06.en.srt', 'new_path' => '/tv/Show/Season 01/Show S01E06.en.srt', 'sidecar_of' => '/tv/Show/Season 01/Show S01E06.mkv'],
                ['old_path' => '/tv/Show/Show S02E01.mkv', 'new_path' => '/tv/Show/Season 02/Show S02E01.mkv'],
            ],
            RenameMoveList::MADE_FOLDERS_KEY => [['path' => '/tv/Show/Season 02']],
        ];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(MoveEpisodesIntoSeasonFolders::class), 'options_json' => json_encode(['ask_connections_to_rescan' => true])]);

        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());

        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertTrue($plan['ask_connections_to_rescan'] ?? null);
        self::assertSame(['/tv/Show/Season 02'], $plan[RenameMoveList::MADE_FOLDERS_KEY] ?? null);
        self::assertSame([
            ['media_file_id' => 4, 'path' => '/tv/Show/Season 02/Show S02E01.mkv', 'new_name' => 'Show S02E01.mkv', 'new_folder' => '/tv/Show'],
            ['media_file_id' => 4, 'path' => '/tv/Show/Season 01/Show S01E06.mkv', 'new_name' => 'Show S01E06.mkv', 'sidecars' => [['path' => '/tv/Show/Season 01/Show S01E06.en.srt', 'new_name' => 'Show S01E06.en.srt']], 'new_folder' => '/tv/Show'],
        ], $plan['entries'] ?? null);
        $parsed = RenamePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $parsedPlan = $parsed->getValue();
        self::assertInstanceOf(RenamePlan::class, $parsedPlan);
        self::assertSame(['/tv/Show/Season 02'], $parsedPlan->madeFolders);
    }

    /**
     * The undo of Move Files moves each file back to the folder it came from, in another title folder
     * or library, as a Move Files run of its own, so it takes every check a move takes. A title
     * folder the run moved whole goes back whole, and the folders the run made are named, so only
     * they are removed once they are empty. Each subtitle follows its video back by its name.
     */
    public function testTheUndoOfMoveFilesIsAMoveFilesRunThatPutsEachFileBack(): void
    {
        $moves = [
            RenameMoveList::LIST_KEY => [
                ['old_path' => '/tv/KIDS/Show/Season 01/Show S01E01.mkv', 'new_path' => '/tv/Adults/Show/Season 01/Show S01E01.mkv'],
                ['old_path' => '/tv/KIDS/Show/Season 01/Show S01E01.en.srt', 'new_path' => '/tv/Adults/Show/Season 01/Show S01E01.en.srt', 'sidecar_of' => '/tv/Adults/Show/Season 01/Show S01E01.mkv'],
                ['old_path' => '/tv/KIDS/Show/Season 01/Show S01E02.mkv', 'new_path' => '/tv/Adults/Show/Season 01/Show S01E02.mkv'],
            ],
            RenameMoveList::MADE_FOLDERS_KEY => [['path' => '/tv/Adults/Show'], ['path' => '/tv/Adults/Show/Season 01']],
            RenameMoveList::MOVED_FOLDERS_KEY => [['old_path' => '/tv/KIDS/Show', 'new_path' => '/tv/Adults/Show']],
        ];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['/tv/Adults/Show/Season 01/Show S01E01.mkv', ['id' => 41, 'media_item_id' => 7]],
            ['/tv/Adults/Show/Season 01/Show S01E02.mkv', ['id' => 42, 'media_item_id' => 8]],
        ]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray(['job_id' => 10]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class), 'plan_json' => json_encode(['ask_connections_to_rescan' => true])]);

        $result = $this->launcher($job, $moves, $files, $handler)->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, Cast::toStringKeyedArray($result->getValue())['undone_files'] ?? null);
        self::assertSame(TaskKeys::of(MoveFiles::class), $launched['task_key'] ?? null);
        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame([
            'version'                   => 1,
            'destination_dir'           => '/tv/KIDS/Show/Season 01',
            'ask_connections_to_rescan' => true,
            'take_sidecars'             => true,
            'entries'                   => [
                ['media_file_id' => 42, 'path' => '/tv/Adults/Show/Season 01/Show S01E02.mkv', 'new_path' => '/tv/KIDS/Show/Season 01/Show S01E02.mkv'],
                ['media_file_id' => 41, 'path' => '/tv/Adults/Show/Season 01/Show S01E01.mkv', 'new_path' => '/tv/KIDS/Show/Season 01/Show S01E01.mkv'],
            ],
            'prune_roots'               => ['/tv/Adults/Show'],
            'undo_of'                   => 9,
            'made_folders'              => ['/tv/Adults/Show', '/tv/Adults/Show/Season 01'],
        ], $plan);
        $parsed = \App\Tasks\Plans\MovePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $movePlan = $parsed->getValue();
        self::assertInstanceOf(\App\Tasks\Plans\MovePlan::class, $movePlan);
        self::assertSame(9, $movePlan->undoOf);
        self::assertSame(['/tv/Adults/Show', '/tv/Adults/Show/Season 01'], $movePlan->madeFolders);
    }

    /**
     * A file the run moved out of every library has no row at its new place, so the undo names the
     * record the library closed and marks the file as returning, beside the files still listed.
     */
    public function testTheUndoOfMoveFilesTakesAlongFilesThatLeftEveryLibrary(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/E01.mkv', 'new_path' => '/archive/Show/E01.mkv'],
            ['old_path' => '/tv/Show/E02.mkv', 'new_path' => '/tv2/Show/E02.mkv'],
            ['old_path' => '/tv/Show/E03.mkv', 'new_path' => '/archive/Show/E03.mkv'],
        ]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['/archive/Show/E01.mkv', null],
            ['/tv2/Show/E02.mkv', ['id' => 42, 'media_item_id' => 8, 'deleted_at' => null]],
            ['/archive/Show/E03.mkv', null],
        ]));
        // The library no longer has a record of the third file, as after a purge.
        $files->method('findIdOfMovedFile')->willReturnCallback(static fn(string $path): Result => $path === '/tv/Show/E01.mkv' ? Result::successWithInt(41) : Result::success());
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray(['job_id' => 10]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);

        $result = $this->launcher($job, $moves, $files, $handler)->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // The launch counts the files not back yet without reading their records, so the file the
        // library has no record of any more is counted, and the run skips it.
        self::assertSame(3, Cast::toStringKeyedArray($result->getValue())['undone_files'] ?? null);
        self::assertSame([
            ['media_file_id' => 42, 'path' => '/tv2/Show/E02.mkv', 'new_path' => '/tv/Show/E02.mkv'],
            ['media_file_id' => 41, 'returning' => true, 'path' => '/archive/Show/E01.mkv', 'new_path' => '/tv/Show/E01.mkv'],
        ], Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null);
    }

    /** A scan that could not read the folder for a while closed the row at the new place, and the file is tracked there still. */
    public function testAFileWhoseRowAtItsNewPlaceIsClosedIsUndoneByThatRow(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 42, 'media_item_id' => 8, 'deleted_at' => '2026-12-01 00:00:00']));
        $files->method('findIdOfMovedFile')->willReturn(Result::success());
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(self::callback(static fn(array $launch): bool => Cast::toStringKeyedArray($launch['plan'] ?? null)['entries'] === [['media_file_id' => 42, 'path' => '/b/a.mkv', 'new_path' => '/a/a.mkv']]))
            ->willReturn(Result::successWithArray([]));

        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);
        self::assertTrue($this->launcher($job, [RenameMoveList::LIST_KEY => [['old_path' => '/a/a.mkv', 'new_path' => '/b/a.mkv']]], $files, $handler)->launch(9)->isSuccess());
    }

    /** The files may have gone back with a later undo or by hand, and then the undo has nothing to move. */
    public function testAnUndoOfMoveFilesWhoseFilesWentBackSinceSaysThatTheyAreBack(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);
        $undone = $this->launcher($job, [RenameMoveList::LIST_KEY => [['old_path' => __FILE__, 'new_path' => __FILE__ . '.gone']]], self::createStub(MediaFileRepository::class), $handler)->launch(9);

        self::assertTrue($undone->isFailure());
        self::assertSame('The files that task #9 moved are already back where they were.', $undone->getMessage());
    }

    /**
     * An undo that was stopped after it moved a file and before it wrote that down left the file back on
     * the disk with no library row. The next Undo Move gives it its row, and open tables show it.
     */
    public function testAFileThatAStoppedUndoBroughtBackIsListedAgain(): void
    {
        $path = str_replace('\\', '/', __FILE__);
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $fact = MediaMutationFact::independentAdded(41);
        $rows = $this->createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::once())->method('follow')->with($path . '.gone', $path)->willReturn($fact);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishFileInserted')->with(9, 41)->willReturn(Result::success());
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);

        $undone = $this->launcher($job, [RenameMoveList::LIST_KEY => [['old_path' => $path, 'new_path' => $path . '.gone']]], self::createStub(MediaFileRepository::class), $handler, [], $rows, $publisher)->launch(9);

        self::assertTrue($undone->isFailure());
        self::assertSame('The files that task #9 moved are already back where they were.', $undone->getMessage());
    }

    /**
     * A move that was stopped after it took a file out of every library and before it closed the file's
     * row left the row open at the old place. The undo has the row follow the file first, which closes
     * it as a finished move does, and then brings the file back under it with the files still listed.
     */
    public function testAFileThatAStoppedMoveTookOutOfEveryLibraryComesBack(): void
    {
        // Whether the row has followed the file, which the library reads after it.
        $library = new \ArrayObject(['followed' => false]);
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['/archive/Show/E01.mkv', null],
            ['/tv2/Show/E02.mkv', ['id' => 42, 'media_item_id' => 8, 'deleted_at' => null]],
        ]));
        $files->method('findIdOfMovedFile')->willReturnCallback(static function (string $path) use ($library): Result {
            return $library['followed'] === true && $path === '/tv/Show/E01.mkv' ? Result::successWithInt(41) : Result::success();
        });
        $rows = $this->createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::once())->method('follow')->with('/tv/Show/E01.mkv', '/archive/Show/E01.mkv')
            ->willReturnCallback(static function () use ($library): MediaMutationFact {
                $library['followed'] = true;

                return MediaMutationFact::movedOutOfEveryLibrary(41, '/tv/Show/E01.mkv');
            });
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray(['job_id' => 10]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/E02.mkv', 'new_path' => '/tv2/Show/E02.mkv'],
            ['old_path' => '/tv/Show/E01.mkv', 'new_path' => '/archive/Show/E01.mkv'],
        ]];
        // An open Media Table takes the row away from the old place until the file is back.
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishFileRemoved')->with(9, 41)->willReturn(Result::success());

        $result = $this->launcher($job, $moves, $files, $handler, [], $rows, $publisher)->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['media_file_id' => 41, 'returning' => true, 'path' => '/archive/Show/E01.mkv', 'new_path' => '/tv/Show/E01.mkv'],
            ['media_file_id' => 42, 'path' => '/tv2/Show/E02.mkv', 'new_path' => '/tv/Show/E02.mkv'],
        ], Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null);
    }

    /**
     * A move into another library that was stopped before it wrote the file's row down left the row at the
     * old place. The row follows the file to its new place, and the undo takes the file back under it.
     */
    public function testAFileThatAStoppedMoveTookToAnotherLibraryComesBack(): void
    {
        // Whether the row has followed the file, which the library reads after it.
        $library = new \ArrayObject(['followed' => false]);
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnCallback(FileRowLookup::answering(
            static function (string $path) use ($library): ?array {
                return $library['followed'] === true && $path === '/tv2/Show/E01.mkv' ? ['id' => 43, 'media_item_id' => 8, 'deleted_at' => null] : null;
            },
        ));
        $files->method('findIdOfMovedFile')->willReturn(Result::success());
        $rows = $this->createMock(StoppedMoveLibraryRows::class);
        $rows->expects(self::once())->method('follow')->with('/tv/Show/E01.mkv', '/tv2/Show/E01.mkv')
            ->willReturnCallback(static function () use ($library): MediaMutationFact {
                $library['followed'] = true;

                return MediaMutationFact::independentAdded(43);
            });
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with(self::callback(static fn(array $launch): bool => Cast::toStringKeyedArray($launch['plan'] ?? null)['entries'] === [['media_file_id' => 43, 'path' => '/tv2/Show/E01.mkv', 'new_path' => '/tv/Show/E01.mkv']]))
            ->willReturn(Result::successWithArray([]));
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishFileInserted')->with(9, 43)->willReturn(Result::success());

        self::assertTrue($this->launcher($job, [RenameMoveList::LIST_KEY => [['old_path' => '/tv/Show/E01.mkv', 'new_path' => '/tv2/Show/E01.mkv']]], $files, $handler, [], $rows, $publisher)->launch(9)->isSuccess());
    }

    public function testAnUndoOfMoveFilesWithoutAnyRecordSaysWhyItCannot(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(null));
        $files->method('findIdOfMovedFile')->willReturn(Result::success());
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $job = $this->job(['task_key' => TaskKeys::of(MoveFiles::class)]);

        $result = $this->launcher($job, [RenameMoveList::LIST_KEY => [['old_path' => '/a/a.mkv', 'new_path' => '/b/a.mkv']]], $files, $handler)->launch(9);

        self::assertTrue($result->isFailure());
        self::assertSame('Tabularr no longer has a record of the files that task #9 moved, so it cannot move them back.', $result->getMessage());
    }

    /**
     * The undo of an import that moved files takes each one back to the folder it was dropped from,
     * outside the library, as Move Files, with its choice of rescans from the run's options.
     */
    public function testTheUndoOfAMovingImportMovesEachFileBackToWhereItWasDroppedFrom(): void
    {
        $moves = [
            RenameMoveList::LIST_KEY => [['old_path' => 'C:/Users/me/Downloads/Film (2001).mkv', 'new_path' => 'D:/Movies/Film (2001)/Film (2001).mkv']],
            RenameMoveList::MADE_FOLDERS_KEY => [['path' => 'D:/Movies/Film (2001)']],
        ];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 5, 'media_item_id' => 3]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(\App\Tasks\User\Manage\ImportFiles::class), 'options_json' => json_encode(['ask_connections_to_rescan' => false])]);

        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());

        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame(TaskKeys::of(MoveFiles::class), $launched['task_key'] ?? null);
        self::assertSame([['media_file_id' => 5, 'path' => 'D:/Movies/Film (2001)/Film (2001).mkv', 'new_path' => 'C:/Users/me/Downloads/Film (2001).mkv']], $plan['entries'] ?? null);
        self::assertSame('C:/Users/me/Downloads', $plan['destination_dir'] ?? null);
        self::assertFalse($plan['ask_connections_to_rescan'] ?? null);
        self::assertSame([], $plan['prune_roots'] ?? null);
        self::assertSame(['D:/Movies/Film (2001)'], $plan['made_folders'] ?? null);

        // An import resolves Ask Connections to Rescan from its option tiers and stores no choice,
        // so its Undo asks the connections as the run wrote down that it did.
        $moves[RenameMoveList::ASKED_CONNECTIONS_KEY] = [['asked' => true]];
        $job = $this->job(['task_key' => TaskKeys::of(\App\Tasks\User\Manage\ImportFiles::class)]);
        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());
        self::assertTrue(Cast::toStringKeyedArray($launched['plan'] ?? null)['ask_connections_to_rescan'] ?? null);
    }

    /** An import on Windows wrote its paths down with backslashes, and the library stores slashes. */
    public function testTheUndoOfAnImportFindsTheFilesWhosePathsWereWrittenDownWithBackslashes(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [['old_path' => 'C:\\Downloads\\Film (2001).mkv', 'new_path' => 'D:\\Movies\\Film (2001)\\Film (2001).mkv']]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnCallback(static fn(string $path): Result => $path === 'D:/Movies/Film (2001)/Film (2001).mkv'
            ? FileRowLookup::found(['id' => 5, 'media_item_id' => 3])
            : FileRowLookup::found(null));
        $files->method('findIdOfMovedFile')->willReturn(Result::success());
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });

        self::assertTrue($this->launcher($this->job(['task_key' => TaskKeys::of(\App\Tasks\User\Manage\ImportFiles::class)]), $moves, $files, $handler)->launch(9)->isSuccess());

        self::assertSame(
            [['media_file_id' => 5, 'path' => 'D:/Movies/Film (2001)/Film (2001).mkv', 'new_path' => 'C:/Downloads/Film (2001).mkv']],
            Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null,
        );
    }

    /**
     * The undo of Shorten Long Paths for Windows gives each file its long name back in the title
     * folder Sonarr shortened, which keeps its name. An earlier name past the name limit does not
     * refuse the whole undo: the run skips that file alone and says which name and why. A file that
     * only moved with the folder has nothing to put back.
     */
    public function testTheUndoOfAShorteningGivesBackEveryNameInTheShorterFolderAndLeavesEachTooLongNameToTheRun(): void
    {
        $long = str_repeat('a', 252) . '.mkv';
        // Undo follows a folder move the disk shows made, so the shorter folder is there and the long one is gone.
        $tv = PathNormalizer::normalize($this->createTemporaryDirectory('undo-shortening'));
        mkdir($tv . '/Short Folder/Season 01', 0777, true);
        $moves = [
            RenameMoveList::LIST_KEY => [
                ['old_path' => $tv . '/Long Folder/Season 01/Show - S01E01 - Long Title.mkv', 'new_path' => $tv . '/Short Folder/Season 01/Show - S01E01 - Lo....mkv'],
                ['old_path' => $tv . '/Long Folder/Season 01/Show - S01E01 - Long Title.en.srt', 'new_path' => $tv . '/Short Folder/Season 01/Show - S01E01 - Lo....en.srt', 'sidecar_of' => $tv . '/Short Folder/Season 01/Show - S01E01 - Lo....mkv'],
                ['old_path' => $tv . '/Long Folder/Season 01/Show - S01E02.mkv', 'new_path' => $tv . '/Short Folder/Season 01/Show - S01E02.mkv'],
                ['old_path' => $tv . '/Other/' . $long, 'new_path' => $tv . '/Other/Short.mkv'],
            ],
            RenameMoveList::FOLDERS_KEY => [['old_path' => $tv . '/Long Folder', 'new_path' => $tv . '/Short Folder']],
        ];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });

        $result = $this->launcher($this->job(['task_key' => TaskKeys::of(\App\Tasks\User\Rename\ShortenFilenames::class)]), $moves, $files, $handler)->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['media_file_id' => 4, 'path' => $tv . '/Other/Short.mkv', 'new_name' => $long],
            ['media_file_id' => 4, 'path' => $tv . '/Short Folder/Season 01/Show - S01E01 - Lo....mkv', 'new_name' => 'Show - S01E01 - Long Title.mkv', 'sidecars' => [['path' => $tv . '/Short Folder/Season 01/Show - S01E01 - Lo....en.srt', 'new_name' => 'Show - S01E01 - Long Title.en.srt']]],
        ], Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null);
    }

    /** A run that made no folder names none, so its undo leaves every folder, which a run of a rename task does not say. */
    public function testAnUndoOfARunThatMadeNoFolderLeavesEveryFolder(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [['old_path' => '/tv/Show/Show S01E06.mkv', 'new_path' => '/tv/Show/Season 01/Show S01E06.mkv']]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $plans = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$plans): Result {
            $plans[] = Cast::toStringKeyedArray($launch['plan'] ?? null);

            return Result::successWithArray([]);
        });

        $moved = $this->launcher($this->job(['task_key' => TaskKeys::of(MoveEpisodesIntoSeasonFolders::class)]), $moves, $files, $handler)->launch(9);
        $renamed = $this->launcher($this->job(), [RenameMoveList::LIST_KEY => [['old_path' => '/tv/a.mkv', 'new_path' => '/tv/b.mkv']]], $files, $handler)->launch(9);

        self::assertSame([true, true], [$moved->isSuccess(), $renamed->isSuccess()]);

        self::assertSame([], $plans[0][RenameMoveList::MADE_FOLDERS_KEY] ?? null);
        self::assertArrayNotHasKey(RenameMoveList::MADE_FOLDERS_KEY, $plans[1]);
    }

    /** A run that was killed wrote the rename down and did not make it. */
    public function testARenameThatNeverHappenedHasNothingToUndo(): void
    {
        $folder = $this->createTemporaryDirectory('undo');
        file_put_contents($folder . '/S01E02.mkv', 'never renamed');
        file_put_contents($folder . '/S01E05.mkv', 'renamed');
        $files = self::createStub(MediaFileRepository::class);
        // The library knows both at the old names, because the run ended before it was told.
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            [$folder . '/S01E02.mkv', ['id' => 4, 'media_item_id' => 12]],
            [$folder . '/S01E04.mkv', ['id' => 5, 'media_item_id' => 13]],
            [$folder . '/S01E05.mkv', null],
            [$folder . '/S01E03.mkv', null],
        ]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => $folder . '/S01E04.mkv', 'new_path' => $folder . '/S01E05.mkv', 'item_id' => 13],
            ['old_path' => $folder . '/S01E02.mkv', 'new_path' => $folder . '/S01E03.mkv', 'item_id' => 12],
        ]];

        self::assertTrue($this->launcher($this->job(['task_key' => TaskKeys::of(RenameToEpisodeOrder::class)]), $moves, $files, $handler)->launch(9)->isSuccess());

        self::assertSame([['media_file_id' => 5, 'path' => $folder . '/S01E05.mkv', 'new_name' => 'S01E04.mkv']], Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null);
    }

    /** A later rename may have given a name of this one to another file. */
    public function testAFileThatHasTheNameOfAnotherIsNotPutBack(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/S01E02.mkv', 'new_path' => '/tv/Show/S01E03.mkv', 'item_id' => 12],
            ['old_path' => '/tv/Show/S01E01.mkv', 'new_path' => '/tv/Show/S01E02.mkv', 'item_id' => 11],
        ]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([
            ['/tv/Show/S01E03.mkv', ['id' => 4, 'media_item_id' => 13]],
            ['/tv/Show/S01E02.mkv', ['id' => 3, 'media_item_id' => 11]],
        ]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });

        self::assertTrue($this->launcher($this->job(['task_key' => TaskKeys::of(RenameToEpisodeOrder::class)]), $moves, $files, $handler)->launch(9)->isSuccess());

        self::assertSame(['/tv/Show/S01E02.mkv'], array_column(Cast::toList(Cast::toStringKeyedArray($launched['plan'] ?? null)['entries'] ?? null), 'path'));
    }

    public function testAMissingJobIsNotFound(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::fileNotFoundFailure('gone'));

        $result = (new RenameUndoLauncher(
            $jobs,
            self::createStub(TaskResultRepository::class),
            self::createStub(MediaFileRepository::class),
            self::createStub(TaskHandler::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new TaskRegistry(),
            self::createStub(MoveBackPlan::class),
        ))->launch(9);

        self::assertTrue($result->isFileNotFoundFailure());
    }

    /** @param array<string, mixed> $row */
    private function job(array $row = []): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($row + ['id' => 9, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 2]));
    }

    /**
     * @param array<string, mixed> $groupValues The job's groups.
     * @param list<array{job_id: int, index: int, item: array<string, mixed>, since: ?int}>|Result<mixed> $later The moves of later jobs that hold `sidecar_of`, or their read's failure.
     */
    private function launcher(TaskJob $job, array $groupValues, MediaFileRepository $files, TaskHandler $handler, array|Result $later = [], ?StoppedMoveLibraryRows $rows = null, ?MercurePublisher $publisher = null): RenameUndoLauncher
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturn(Result::successWithArray($groupValues));
        $results->method('groupListItemsWithFieldAfter')->willReturn($later instanceof Result ? $later : Result::successWithArray($later));
        $results->method('findGroupValuesExceptList')->willReturn(Result::successWithArray(array_diff_key($groupValues, [RenameMoveList::LIST_KEY => true])));
        $moves = is_array($groupValues[RenameMoveList::LIST_KEY] ?? null) ? array_values($groupValues[RenameMoveList::LIST_KEY]) : [];
        $results->method('groupListPageOfJob')->willReturnCallback(static function (int $jobId, string $groupKey, string $listKey, ?int $before, int $limit) use ($moves): Result {
            $page = [];
            for ($position = min(count($moves), $before ?? PHP_INT_MAX) - 1; $position >= 0 && count($page) < $limit; $position--) {
                $page[] = ['position' => $position, 'item' => Cast::toStringKeyedArray($moves[$position])];
            }

            return Result::successWithArray($page);
        });
        $logger = self::createStub(LoggerInterface::class);
        $moveBack = new MoveBackPlan(
            $results,
            $files,
            $rows ?? self::createStub(StoppedMoveLibraryRows::class),
            new TaskRowMutationDispatcher($publisher ?? self::createStub(MercurePublisher::class), new ResultHandler($logger)),
            new ResultHandler($logger),
            $logger,
            $jobs,
        );
        // The undo run reads its plan when it starts, so the launch it is handed is the one with the
        // plan that run makes, or the reason it stops.
        $run = self::createStub(TaskHandler::class);
        $run->method('launch')->willReturnCallback(static function (array $launch) use ($handler, $moveBack): Result {
            $launch = Cast::toStringKeyedArray($launch);
            $plan = Cast::toStringKeyedArray($launch['plan'] ?? null);
            if (!MovePlan::readsMovesAtStart($plan)) {
                return $handler->launch($launch);
            }
            $read = $moveBack->plan($plan);
            if ($read->isFailure()) {
                return $read;
            }
            unset($launch['target_paths']);

            return $handler->launch(['plan' => $read->getValue()] + $launch);
        });

        return new RenameUndoLauncher(
            $jobs,
            $results,
            $files,
            $run,
            new ResultHandler($logger),
            $logger,
            new TaskRegistry(),
            $moveBack,
        );
    }

    /**
     * The undo of Move Files starts its run with a plan that names the run it undoes and the folders
     * its files are in now, and reads no library record, so the request does not grow with the files.
     */
    public function testTheUndoOfMoveFilesStartsItsRunWithoutAnEntryForEachFile(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/KIDS/Show/Season 01/E01.mkv', 'new_path' => '/tv/Adults/Show/Season 01/E01.mkv'],
            ['old_path' => '/tv/KIDS/Show/Season 02/E01.mkv', 'new_path' => '/tv/Adults/Show/Season 02/E01.mkv'],
            ['old_path' => '/tv/KIDS/Show/Season 01/E02.mkv', 'new_path' => '/tv/Adults/Show/Season 01/E02.mkv'],
        ]];
        $files = $this->createMock(MediaFileRepository::class);
        $files->expects(self::never())->method('findMediaFileIdentityByPath');
        $files->expects(self::never())->method('findIdOfMovedFile');
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray(['job_id' => 10]);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($this->job(['task_key' => TaskKeys::of(MoveFiles::class)])));
        $results = $this->createMock(TaskResultRepository::class);
        $results->method('findGroupValuesExceptList')->willReturn(Result::successWithArray([]));
        $results->method('groupListPageOfJob')->willReturnCallback(static fn(int $jobId, string $groupKey, string $listKey, ?int $before): Result => Result::successWithArray($before === null ? [
            ['position' => 2, 'item' => $moves[RenameMoveList::LIST_KEY][2]],
            ['position' => 1, 'item' => $moves[RenameMoveList::LIST_KEY][1]],
            ['position' => 0, 'item' => $moves[RenameMoveList::LIST_KEY][0]],
        ] : []));
        $results->expects(self::never())->method('findGroupValues');
        $logger = self::createStub(LoggerInterface::class);
        $moveBack = new MoveBackPlan($results, $files, self::createStub(StoppedMoveLibraryRows::class), new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), new ResultHandler($logger)), new ResultHandler($logger), $logger, $jobs);

        $result = (new RenameUndoLauncher($jobs, $results, $files, $handler, new ResultHandler($logger), $logger, new TaskRegistry(), $moveBack))->launch(9);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3, Cast::toStringKeyedArray($result->getValue())['undone_files'] ?? null);
        self::assertSame(['/tv/Adults/Show/Season 01', '/tv/Adults/Show/Season 02'], $launched['target_paths'] ?? null);
        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame([], $plan['entries'] ?? null);
        self::assertTrue(MovePlan::readsMovesAtStart($plan));
        self::assertSame('/tv/KIDS/Show/Season 01', $plan['destination_dir'] ?? null);
        $parsed = MovePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $parsed = $parsed->getValue();
        self::assertInstanceOf(MovePlan::class, $parsed);
        self::assertTrue($parsed->readsMovesAtStart);
        self::assertSame([], $parsed->targetPaths());
    }

    /**
     * A move a stopped run wrote down ahead and never made is not a file to move back, so the start of
     * the undo counts only the files that moved, holds only the folders they are in now, and an undo of
     * a run whose every written move was never made starts no run at all.
     */
    public function testTheStartOfAnUndoCountsOnlyTheFilesThatMoved(): void
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('undo-start'));
        mkdir("$folder/Old", 0777, true);
        mkdir("$folder/New", 0777, true);
        foreach (['moved.mkv' => 'New', 'never.mkv' => 'Old', 'never2.mkv' => 'Old'] as $name => $where) {
            file_put_contents("$folder/$where/$name", $name);
        }
        $moves = [
            ['old_path' => "$folder/Old/moved.mkv", 'new_path' => "$folder/New/moved.mkv"],
            ['old_path' => "$folder/Old/never.mkv", 'new_path' => "$folder/Elsewhere/never.mkv"],
        ];
        $launch = function (array $moves, TaskHandler $handler): Result {
            $jobs = self::createStub(TaskJobRepository::class);
            $jobs->method('getById')->willReturn(Result::successWithObject($this->job(['task_key' => TaskKeys::of(MoveFiles::class)])));
            $results = self::createStub(TaskResultRepository::class);
            $results->method('findGroupValuesExceptList')->willReturn(Result::successWithArray([]));
            $results->method('groupListPageOfJob')->willReturnCallback(static fn(int $jobId, string $groupKey, string $listKey, ?int $before): Result => Result::successWithArray($before === null
                ? array_map(static fn(int $position): array => ['position' => $position, 'item' => $moves[$position]], array_reverse(array_keys($moves)))
                : []));
            $logger = self::createStub(LoggerInterface::class);
            $files = self::createStub(MediaFileRepository::class);
            $moveBack = new MoveBackPlan($results, $files, self::createStub(StoppedMoveLibraryRows::class), new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), new ResultHandler($logger)), new ResultHandler($logger), $logger, $jobs);

            return (new RenameUndoLauncher($jobs, $results, $files, $handler, new ResultHandler($logger), $logger, new TaskRegistry(), $moveBack))->launch(9);
        };
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$launched): Result {
            $launched = $request;

            return Result::successWithArray(['job_id' => 10]);
        });

        $result = $launch($moves, $handler);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, Cast::toStringKeyedArray($result->getValue())['undone_files'] ?? null, 'the file that never moved is not counted');
        self::assertSame(["$folder/New"], $launched['target_paths'] ?? null);

        $none = $this->createMock(TaskHandler::class);
        $none->expects(self::never())->method('launch');
        $refused = $launch([['old_path' => "$folder/Old/never2.mkv", 'new_path' => "$folder/Elsewhere/never2.mkv"]], $none);

        self::assertTrue($refused->isFailure());
        self::assertSame('The files that task #9 moved are already back where they were.', $refused->getMessage());
    }

    /**
     * The undo run writes the entries it reads at its start as its own rows, and the plan it writes down
     * holds none, so what reads the run's plan later, such as the titles a stopped run moved whole, reads
     * every entry a page at a time.
     */
    public function testTheUndoRunWritesThePlanItReadsAtItsStartAsItsOwn(): void
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('undo-plan'));
        mkdir("$folder/New", 0777, true);
        file_put_contents("$folder/New/moved.mkv", 'moved');
        $moves = [['old_path' => "$folder/Old/moved.mkv", 'new_path' => "$folder/New/moved.mkv"]];
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (12, '61183c70')"));
        $rows = \App\Tasks\Jobs\JobPlanEntryRepository::on((new \App\Core\Database\SqliteRunnerFactory())->createStatementRunner($db, $logger));
        $jobs = $this->createMock(TaskJobRepository::class);
        $jobs->method('planEntries')->willReturn($rows);
        $written = [];
        $jobs->expects(self::once())->method('replacePlan')->willReturnCallback(static function (int $jobId, array $plan) use (&$written): Result {
            $written = [$jobId, $plan];

            return Result::success();
        });
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValuesExceptList')->willReturn(Result::successWithArray([]));
        $results->method('groupListPageOfJob')->willReturnCallback(static fn(int $jobId, string $groupKey, string $listKey, ?int $before): Result => Result::successWithArray($before === null ? [['position' => 0, 'item' => $moves[0]]] : []));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(Result::successWithArray(['id' => 41, 'deleted_at' => null]));
        $moveBack = new MoveBackPlan($results, $files, self::createStub(StoppedMoveLibraryRows::class), new TaskRowMutationDispatcher(self::createStub(MercurePublisher::class), new ResultHandler($logger)), new ResultHandler($logger), $logger, $jobs);

        $plan = $moveBack->plan(['version' => 1, 'destination_dir' => "$folder/Old", 'entries' => [], 'undo_of' => 9, MovePlan::READS_MOVES_AT_START => true], 12);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertSame(12, $written[0] ?? null);
        self::assertArrayNotHasKey('entries', Cast::toStringKeyedArray($written[1] ?? []), 'the plan written down holds no entry');
        self::assertFalse(MovePlan::readsMovesAtStart(Cast::toStringKeyedArray($written[1] ?? [])));
        $page = $rows->pageByPath(12, null, 10);
        self::assertTrue($page->isSuccess());
        self::assertSame([['media_file_id' => 41, 'path' => "$folder/New/moved.mkv", 'new_path' => "$folder/Old/moved.mkv"]], array_column($page->getValue(), 'entry'), 'the run\'s rows hold its entries');
        $db->close();
    }

    public function testFoldersAndThePlexmatchLinesGoBackWithTheirVideo(): void
    {
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/Season 02/S02E01.mkv', 'new_path' => '/tv/Show/Season 01/S01E13.mkv', RenameMoveList::LINES_KEY => ['/tv/Show/Season 02/S02E01.mkv' => '5:1']],
            ['old_path' => '/tv/Show/Season 02/S02E01.trickplay', 'new_path' => '/tv/Show/Season 01/S01E13.trickplay', 'sidecar_of' => '/tv/Show/Season 01/S01E13.mkv'],
            ['old_path' => '/tv/Show/Season 02/subs/S02E01', 'new_path' => '/tv/Show/Season 01/Subs/S01E13', 'sidecar_of' => '/tv/Show/Season 01/S01E13.mkv'],
        ]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(RenameToEpisodeOrder::class), 'options_json' => '{}']);

        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());

        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame([[
            'media_file_id' => 4, 'path' => '/tv/Show/Season 01/S01E13.mkv', 'new_name' => 'S02E01.mkv',
            'sidecars' => [
                ['path' => '/tv/Show/Season 01/S01E13.trickplay', 'new_name' => 'S02E01.trickplay'],
                ['path' => '/tv/Show/Season 01/Subs/S01E13', 'new_name' => 'S02E01', 'subfolder' => 'subs'],
            ],
            'new_folder' => '/tv/Show/Season 02',
            'plexmatch' => ['/tv/Show/Season 02/S02E01.mkv' => '5:1'],
        ]], $plan['entries'] ?? null);
        self::assertTrue(RenamePlan::fromArray($plan)->isSuccess());
    }

    /** Rename Files in Media Manager writes down each file of a folder beside the video, and the folder goes back whole. */
    public function testAFolderWhoseFilesWereWrittenDownGoesBackWhole(): void
    {
        $video = '/tv/Show/Season 01/S01E02.mkv';
        $moves = [RenameMoveList::LIST_KEY => [
            ['old_path' => '/tv/Show/Season 01/S01E01.mkv', 'new_path' => $video],
            ['old_path' => '/tv/Show/Season 01/S01E01.en.srt', 'new_path' => '/tv/Show/Season 01/S01E02.en.srt', 'sidecar_of' => $video],
            ['old_path' => '/tv/Show/Season 01/S01E01.trickplay/320/0.jpg', 'new_path' => '/tv/Show/Season 01/S01E02.trickplay/320/0.jpg', 'sidecar_of' => $video],
            ['old_path' => '/tv/Show/Season 01/S01E01.trickplay/320/1.jpg', 'new_path' => '/tv/Show/Season 01/S01E02.trickplay/320/1.jpg', 'sidecar_of' => $video],
            ['old_path' => '/tv/Show/Season 01/Subs/S01E01/2_English.srt', 'new_path' => '/tv/Show/Season 01/Subs/S01E02/2_English.srt', 'sidecar_of' => $video],
        ]];
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::found(['id' => 4]));
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $launch) use (&$launched): Result {
            $launched = $launch;

            return Result::successWithArray([]);
        });
        $job = $this->job(['task_key' => TaskKeys::of(RenameToEpisodeOrder::class), 'options_json' => '{}']);

        self::assertTrue($this->launcher($job, $moves, $files, $handler)->launch(9)->isSuccess());

        $plan = Cast::toStringKeyedArray($launched['plan'] ?? null);
        self::assertSame([[
            'media_file_id' => 4, 'path' => $video, 'new_name' => 'S01E01.mkv',
            'sidecars' => [
                ['path' => '/tv/Show/Season 01/S01E02.en.srt', 'new_name' => 'S01E01.en.srt'],
                ['path' => '/tv/Show/Season 01/S01E02.trickplay', 'new_name' => 'S01E01.trickplay'],
                ['path' => '/tv/Show/Season 01/Subs/S01E02', 'new_name' => 'S01E01', 'subfolder' => 'Subs'],
            ],
        ]], $plan['entries'] ?? null);
        self::assertTrue(RenamePlan::fromArray($plan)->isSuccess());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function runsAndEpisodes(): iterable
    {
        yield 'names a person typed' => [['plan_json' => '{"mode":"explicit"}'], false];
        yield 'names a template made' => [['plan_json' => '{"mode":"template","template":"x"}'], true];
        yield 'names the Rename from Template task made' => [['task_key' => TaskKeys::of(\App\Tasks\User\Rename\RenameFromTemplate::class)], true];
        yield 'names Sonarr gave' => [['task_key' => TaskKeys::of(\App\Tasks\User\Rename\RenameFilesInMediaManager::class)], true];
        yield 'the undo of names a template made' => [['plan_json' => '{"mode":"explicit","undo_of":4,"keeps_episodes":true}'], true];
        yield 'names the rules of a task made' => [['task_key' => TaskKeys::of(\App\Tasks\User\Rename\StripSpecialCharacters::class)], false];
    }

    /**
     * A name that was made from the episode Sonarr has the file on goes back without changing that episode.
     *
     * @param array<string, mixed> $job
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runsAndEpisodes')]
    public function testTheUndoKeepsTheEpisodesOfNamesThatWereMadeFromThem(array $job, bool $keeps): void
    {
        $plan = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$plan): Result {
            $plan = Cast::toStringKeyedArray($request['plan'] ?? null);

            return Result::successWithArray(['job_id' => 10]);
        });
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findMediaFileIdentityByPath')->willReturnMap(FileRowLookup::map([['D:/tv/a.mkv', ['id' => 31, 'media_item_id' => 1]], ['D:/tv/b.mkv', ['id' => 32, 'media_item_id' => 2]]]));

        self::assertTrue($this->launcher($this->job($job), self::MOVES, $files, $handler)->launch(9)->isSuccess());
        self::assertSame($keeps, $plan['keeps_episodes'] ?? false);
    }
}
