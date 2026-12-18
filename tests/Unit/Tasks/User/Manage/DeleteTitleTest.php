<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Models\TitleRemovalPlan;
use App\Connections\Servarr\Updates\ServarrTitleRemovalProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Files\TrashCopyRole;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerTitleRemovers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\DeleteTitle;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;

/**
 * Covers {@see DeleteTitle}.
 *
 * The load-bearing assertions are the ordering ones. Every file is checked against the
 * trash before any media manager hears anything, the removal is sent only once every file
 * of the title is in the trash, and a removal that is refused, or a file that stays, puts
 * the title's trashed files back. A title is then never removed while its files are on
 * disk, and a delete that cannot finish leaves the title as it was.
 */
final class DeleteTitleTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;

    private string $tempRoot;
    /** The owed trash records the task under test wrote, read by the tests of a stop. */
    private \Tests\Support\RecordedTrashMoves $trashMoves;
    private string $trashDir;
    private string $seriesDir;
    private string $moviesDir;
    private string $musicDir;
    /** A library path left at the default Media Type, which the trash refuses. */
    private string $unknownDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory(TaskKeys::of(DeleteTitle::class)) . '/delete-title';
        $this->trashDir = $this->tempRoot . '/Trash';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->moviesDir = $this->tempRoot . '/Movies';
        $this->musicDir = $this->tempRoot . '/Music';
        $this->unknownDir = $this->tempRoot . '/Unsorted';

        mkdir($this->trashDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        mkdir($this->moviesDir, 0777, true);
        mkdir($this->musicDir, 0777, true);
        mkdir($this->unknownDir, 0777, true);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testDeletingALinkedTitleKeepsTheLinkAndUntrackedFiles(string $kind): void
    {
        $target = $this->tempRoot . '/outside';
        mkdir($target);
        file_put_contents($target . '/episode.mkv', 'video');
        file_put_contents($target . '/poster.jpg', 'cover');
        $title = $this->moviesDir . '/Movie (2020)';
        $this->createDirectoryLink($kind, $target, $title);
        $file = new TaskRunFile($title . '/episode.mkv');
        $batch = new BatchContext([$file]);
        $task = $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false);

        $task->processBatch($batch);

        self::assertTrue($batch->getOutcome($file)?->changed);
        self::assertNotFalse(readlink($title));
        self::assertSame('cover', file_get_contents($target . '/poster.jpg'));
        self::assertFileDoesNotExist($target . '/episode.mkv');
        self::assertFileExists($this->trashDir . '/DeleteTitle/Movie (2020)/episode.mkv.trashed');
    }

    /** A title delete preserves the source on transfer refusal and uses the streamed rung across devices. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deleteTransfers')]
    public function testDeleteUsesTheTransferEngine(string $mode): void
    {
        [$batch, $paths, $files] = $this->titleBatch(['S01E01']);
        $transfer = match ($mode) {
            'cross-device' => FileTransferFactory::crossDevice(),
            'read-only' => FileTransferFactory::readOnlyUnder($this->trashDir),
            default => FileTransferFactory::crossDevice(true),
        };
        $task = $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false, transfer: $transfer);
        $result = $task->processItem($files[0]);
        $trash = $this->trashDir . '/DeleteTitle/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01.mkv.trashed';
        $success = $mode === 'cross-device';
        $outcome = $result->isSuccess() ? $result->getValue() : null;

        self::assertSame([$success, !$success, $success ? null : 'video', $success ? 'video' : null, $success ? \App\Tasks\Batch\Results\OutputKind::Trash : null], [
            $result->isSuccess(), $result->isFailure(), is_file($paths[0]) ? file_get_contents($paths[0]) : null,
            is_file($trash) ? file_get_contents($trash) : null, $outcome?->outputs[0]->kind,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function deleteTransfers(): array
    {
        return ['cross-device' => ['cross-device'], 'read-only trash' => ['read-only'], 'stream failure' => ['stream-failure']];
    }

    /** A claim held by another run preserves the title file. */
    public function testAnotherRunsClaimStopsTheTitleDelete(): void
    {
        [$batch, $paths, $files] = $this->titleBatch(['S01E01']);
        $task = $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false);
        $this->denyMutation($task, $files[0]);
        $result = $task->processItem($files[0]);

        self::assertSame([true, 'video'], [$result->isRuntimeFailure(), file_get_contents($paths[0])]);
    }

    /** The title's batch mode is what makes "delete the whole title" one run. */
    public function testTheTaskBatchesByTitle(): void
    {
        self::assertSame(BatchMode::TITLE, $this->task($this->removalReturning(Result::noOp('none')))->getDefaultBatchMode());
    }

    /** List exclusion is a further block, not part of the default delete. */
    public function testListExclusionIsOffByDefault(): void
    {
        $default = (new \ReflectionClass(DeleteTitle::class))
            ->getConstant('DEFAULT_ADD_LIST_EXCLUSION');

        self::assertSame(false, $default);
    }

    /**
 * The whole point of the feature: with the option on and Servarr answering, every
 * file of the title lands in the trash.
 */
    public function testEveryFileOfTheTitleIsTrashedAfterServarrAcceptsTheRemoval(): void
    {
        $removal = $this->removalReturning(Result::successWithString('Removed the series from Sonarr.'));
        $task = $this->task($removal);

        [$batch, $paths] = $this->titleBatch(['S01E01', 'S01E02']);
        $task->processBatch($batch);

        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileExists($this->trashDir . '/DeleteTitle/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01.mkv.trashed');
        self::assertFileExists($this->trashDir . '/DeleteTitle/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E02.mkv.trashed');
    }

    /** A protected file the batch never held keeps the title in its media manager and every file on disk. */
    public function testATitleHoldingAProtectedFileIsNotDeleted(): void
    {
        $asked = 0;
        $removal = $this->removalReturning(Result::successWithString('Removed the series from Sonarr.'), onRemove: static function () use (&$asked): Result {
            $asked++;

            return Result::successWithString('Removed the series from Sonarr.');
        });
        [$batch, $paths, $files] = $this->titleBatch(['S01E01', 'S01E02']);
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect(PathNormalizer::normalize(dirname($paths[0])) . '/Show (2020) - S01E03.mkv', 'protect_destructive');
        $batch->setTitleTagPolicies($fixture->service);

        $this->task($removal)->processBatch($batch);

        self::assertSame(0, $asked);
        foreach ($files as $index => $file) {
            self::assertSame('Keep it', $batch->getOutcome($file)?->protectedBy);
            self::assertFileExists($paths[$index]);
        }
    }

    /**
 * A refused removal puts every trashed file back. The title stays in its media manager,
 * so its files stay in the library.
 */
    public function testAFailedServarrRemovalLeavesEveryFileOnDisk(): void
    {
        $removal = $this->removalReturning(Result::runtimeFailure('Sonarr said no.'));
        $task = $this->task($removal);

        [$batch, $paths, $taskRunFiles] = $this->titleBatch(['S01E01', 'S01E02']);
        $task->processBatch($batch);

        foreach ($paths as $path) {
            self::assertSame('video', file_get_contents($path), 'A refused Servarr removal must not delete anything.');
        }
        self::assertSame([], $this->filesUnder($this->trashDir), 'Nothing is left in the trash.');
        self::assertSame([], $this->foldersUnder($this->trashDir), 'The trash folders the run made are gone too.');
        foreach ($taskRunFiles as $taskRunFile) {
            $outcome = $batch->getOutcome($taskRunFile);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isFailed(), 'The run must report failure, not look clean.');
            self::assertSame('The title was not removed, so its files were put back', $outcome->report?->summary);
            self::assertStringContainsString('Sonarr said no', $outcome->report->details[0]->text, 'Each file row keeps the rejection in Details.');
        }
    }

    /** The removal is sent once every file of the title is in the trash, never before. */
    public function testTheRemovalIsSentOnlyOnceEveryFileIsInTheTrash(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01', 'S01E02']);
        $seen = [];
        $removal = $this->removalReturning(Result::successWithString('Removed.'), onRemove: function () use ($paths, &$seen): Result {
            $seen[] = array_map(static fn(string $path): bool => is_file($path), $paths);

            return Result::successWithBool(true, 'Removed the series from Sonarr.');
        });

        $this->task($removal)->processBatch($batch);

        self::assertSame([[false, false]], $seen, 'One removal, sent with both files already gone from the library.');
    }

    /**
     * A file that cannot go to the trash keeps the title in its media manager, and the files
     * that did go are put back, so the title is whole again.
     */
    public function testAFileThatStaysPutsTheOthersBackAndRemovesNothing(): void
    {
        [$batch, $paths, $files] = $this->titleBatch(['S01E01', 'S01E02']);
        $removal = $this->removalReturning(
            Result::successWithString('Removed.'),
            onRemove: static fn(): Result => self::fail('A title with a file still on disk must not be removed.'),
        );
        // The second file passes the checks and then cannot be moved, because it is gone.
        unlink($paths[1]);

        $this->task($removal)->processBatch($batch);

        self::assertSame('video', file_get_contents($paths[0]), 'The file that went is back.');
        self::assertSame([], $this->filesUnder($this->trashDir));
        self::assertSame([], $this->foldersUnder($this->trashDir), 'The trash folders the run made are gone too.');
        $report = $batch->getOutcome($files[0])?->report;
        self::assertNotNull($report);
        self::assertStringContainsString('1 of the 2 files', $report->details[0]->text);
        self::assertTrue($batch->getOutcome($files[0])?->isFailed());
        self::assertTrue($batch->getOutcome($files[1])?->isFailed());
    }

    /** A file the trash refuses stops the delete before any media manager is asked anything. */
    public function testAFileTheTrashRefusesMovesNothingAndAsksNoMediaManager(): void
    {
        $removal = $this->createMock(ServarrTitleRemovalProcessor::class);
        $removal->expects(self::never())->method('plan');
        $removal->expects(self::never())->method('remove');
        [, $paths, $files] = $this->titleBatch(['S01E01']);
        $refused = $this->unknownDir . '/Clip/clip.mkv';
        mkdir(dirname($refused), 0777, true);
        file_put_contents($refused, 'video');
        $refusedFile = new TaskRunFile($refused);
        $batch = new BatchContext([$files[0], $refusedFile]);

        $this->task($removal)->processBatch($batch);

        self::assertSame(['video', 'video'], [file_get_contents($paths[0]), file_get_contents($refused)]);
        self::assertStringContainsString('is set to "Unknown"', $batch->getOutcome($refusedFile)?->report?->details[0]->text ?? '');
        self::assertSame('A file of this title cannot go to the trash', $batch->getOutcome($files[0])?->report?->summary);
    }

    /**
     * An album's files go to the trash under its artist and album, with a configured trash
     * directory and with the default one inside the library, and Lidarr removes the album
     * only after them.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('trashRoots')]
    public function testAnAlbumIsDeletedWithItsFilesUnderItsArtistAndAlbum(bool $configured): void
    {
        if (!$configured) {
            $this->trashDir = '';
        }
        [$batch, $paths, $files] = $this->albumBatch('808 State', 'Gorgeous (1998)', ['01 - Plan 9', '02 - Moses']);
        $removed = [];
        $removal = $this->removalReturning(Result::successWithString('Removed.'), 'lidarr', function (TitleRemovalPlan $plan) use ($paths, &$removed): Result {
            $removed[] = [$plan->titlePath, is_file($paths[0]), is_file($paths[1])];

            return Result::successWithBool(true, 'Removed the album from Lidarr and verified its album-level import-list exclusion.');
        });

        $this->task($removal)->processBatch($batch);

        $root = $configured ? $this->trashDir . '/DeleteTitle' : $this->musicDir . '/.trash/DeleteTitle';
        self::assertSame([[$this->musicDir . '/808 State/Gorgeous (1998)', false, false]], $removed);
        self::assertFileExists($root . '/808 State/Gorgeous (1998)/01 - Plan 9.mp3.trashed');
        self::assertFileExists($root . '/808 State/Gorgeous (1998)/02 - Moses.mp3.trashed');
        self::assertDirectoryDoesNotExist($this->musicDir . '/808 State/Gorgeous (1998)', 'The emptied album folder goes.');
        self::assertDirectoryExists($this->musicDir . '/808 State', 'The artist folder holds other albums.');
        self::assertTrue($batch->getOutcome($files[0])?->changed);
    }

    /** @return array<string, array{bool}> */
    public static function trashRoots(): array
    {
        return ['configured trash directory' => [true], 'default trash in the library' => [false]];
    }

    /**
     * An album Lidarr removed without the exclusion the run asked for is still removed, so
     * its files stay in the trash, and each one says the exclusion is missing.
     */
    public function testARemovalWithoutItsExclusionKeepsTheFilesInTheTrashAndSaysSo(): void
    {
        [$batch, $paths, $files] = $this->albumBatch('808 State', 'Don Solaris (1996)', ['01 - Intro']);
        $removal = $this->removalReturning(
            Result::successWithString('Removed.'),
            'lidarr',
            static fn(): Result => Result::successWithBool(false, 'Lidarr removed album ID 9, but no album-level import-list exclusion appeared.'),
        );

        $this->task($removal)->processBatch($batch);

        self::assertFileDoesNotExist($paths[0]);
        self::assertFileExists($this->trashDir . '/DeleteTitle/808 State/Don Solaris (1996)/01 - Intro.mp3.trashed');
        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed);
        self::assertSame(
            'Lidarr removed album ID 9, but no album-level import-list exclusion appeared. The files stay in the trash.',
            $outcome->report?->details[0]->text,
        );
    }

    /**
 * A no-op removal (no connection, never synced, Lidarr) is not an error: the user
 * asked for the files to go, and "no Servarr link" is not a reason to keep them.
 */
    public function testANoOpRemovalStillTrashesTheFiles(): void
    {
        $task = $this->task($this->removalReturning(Result::noOp('was never synced to Sonarr')));

        [$batch, $paths] = $this->titleBatch(['S01E01']);
        $task->processBatch($batch);

        self::assertFileDoesNotExist($paths[0]);
    }

    /** With the option off, Servarr is never contacted at all. */
    public function testTheServarrRemovalIsSkippedEntirelyWhenTheOptionIsOff(): void
    {
        $removal = $this->createMock(ServarrTitleRemovalProcessor::class);
        $removal->expects(self::never())->method('plan');
        $removal->expects(self::never())->method('remove');

        $task = $this->task($removal, removeFromMediaManager: false);

        [$batch, $paths] = $this->titleBatch(['S01E01']);
        $task->processBatch($batch);

        self::assertFileDoesNotExist($paths[0], 'The files still go; only the Servarr call is skipped.');
    }

    /**
 * A dry run must not change anything anywhere. Least of all on someone else's
 * server, where the exclusion it would add is not undone by "we did not commit".
 */
    public function testADryRunNeitherContactsServarrNorMovesFiles(): void
    {
        $removal = $this->createMock(ServarrTitleRemovalProcessor::class);
        $removal->expects(self::never())->method('plan');
        $removal->expects(self::never())->method('remove');

        $task = $this->task($removal, dryRun: true);

        [$batch, $paths] = $this->titleBatch(['S01E01']);
        $task->processBatch($batch);

        self::assertFileExists($paths[0]);
    }

    /**
 * Batch mode is a DEFAULT, not a guarantee.
 *
 * {@see \App\Tasks\Batch\Processors\BatchProcessor} lets the run's own batch mode win
 * over {@see DeleteTitle::getDefaultBatchMode()} (CLI `--batch`), so this task can be
 * handed a batch spanning several titles. Removing only the first and then trashing
 * every file would keep the option's promise for one title and break it for the rest
 *. Silently, and only on the runs that were configured that way.
 */
    public function testEveryDistinctTitleInTheBatchIsRemovedNotJustTheFirst(): void
    {
        $seen = [];
        $removal = $this->removalReturning(Result::successWithString('Removed.'), onRemove: function (TitleRemovalPlan $plan) use (&$seen): Result {
            $seen[] = $plan->titlePath;

            return Result::successWithBool(true, 'Removed.');
        });

        $task = $this->task($removal);
        [$batch, $paths] = $this->multiTitleBatch([
            'Show A (2020) {tvdb-1}' => ['S01E01', 'S01E02'],
            'Show B (2021) {tvdb-2}' => ['S01E01'],
        ]);

        $task->processBatch($batch);

        self::assertCount(2, $seen, 'One removal per DISTINCT title — three files, two titles.');
        self::assertStringContainsString('Show A (2020) {tvdb-1}', $seen[0]);
        self::assertStringContainsString('Show B (2021) {tvdb-2}', $seen[1]);
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    /**
 * A refusal on the second title puts that title's files back and leaves the first one
 * deleted. Each title ends in step with its media manager: removed with its files in the
 * trash, or kept with its files in the library.
 */
    public function testARefusedTitleKeepsItsFilesWhileARemovedTitleStaysInTheTrash(): void
    {
        $removal = $this->removalReturning(Result::successWithString('Removed.'), onRemove: static fn(TitleRemovalPlan $plan): Result => str_contains($plan->titlePath, 'Show B')
            ? Result::runtimeFailure('Sonarr refused.')
            : Result::successWithBool(true, 'Removed.'));

        $task = $this->task($removal);
        [$batch, $paths] = $this->multiTitleBatch([
            'Show A (2020) {tvdb-1}' => ['S01E01'],
            'Show B (2021) {tvdb-2}' => ['S01E01'],
        ]);

        $task->processBatch($batch);

        self::assertFileDoesNotExist($paths[0], 'Show A was removed, so its file stays in the trash.');
        self::assertSame('video', file_get_contents($paths[1]), 'Show B was kept, so its file is back.');
    }

    /**
 * The folder skeleton goes with the files. A title whose episodes are all in the
 * trash but whose `Show (2020)/Season 01/` remains still shows up in folder views and
 * in Servarr's own scans as something that exists.
 *
 * The title directory is the ceiling. Everything above it belongs to other titles.
 */
    public function testTheEmptiedSeasonAndTitleFoldersAreRemovedButNothingAboveThem(): void
    {
        $task = $this->task($this->removalReturning(Result::noOp('nothing to remove')));
        [$batch] = $this->titleBatch(['S01E01', 'S01E02']);

        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        self::assertDirectoryExists($titleDir . '/Season 01');

        $task->processBatch($batch);

        self::assertDirectoryDoesNotExist($titleDir . '/Season 01');
        self::assertDirectoryDoesNotExist($titleDir);
        self::assertDirectoryExists(
            $this->seriesDir . '/TV-MAIN-SD',
            'The walk stops at the title directory — its parent holds other titles.',
        );
        self::assertDirectoryExists($this->seriesDir, 'The library root is never pruned.');
    }

    /**
     * A deleted series takes its tvshow.nfo, its season.nfo, and its episodes' NFO files to the
     * trash, each recorded as a copy of a video it went with, and the emptied folders go.
     */
    public function testADeletedSeriesTakesItsNfoFilesToTheTrash(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01', 'S01E02']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        foreach (['tvshow.nfo', 'Season 01/season.nfo', 'Season 01/Show (2020) - S01E01.nfo', 'Season 01/Show (2020) - S01E02.nfo'] as $name) {
            file_put_contents($titleDir . '/' . $name, $name);
        }

        $this->task($this->removalReturning(Result::successWithBool(true)))->processBatch($batch);

        $trash = $this->trashDir . '/DeleteTitle/Show (2020) {tvdb-123}/';
        self::assertSame('tvshow.nfo', file_get_contents($trash . 'tvshow.nfo.trashed'));
        self::assertSame('Season 01/season.nfo', file_get_contents($trash . 'Season 01/season.nfo.trashed'));
        self::assertFileExists($trash . 'Season 01/Show (2020) - S01E02.nfo.trashed');
        self::assertDirectoryDoesNotExist($titleDir, 'The title folder holds nothing now, so it goes.');
        $nfo = [];
        foreach ($this->trashMoves->owed as $owed) {
            if (str_ends_with($owed['source'], '.nfo')) {
                $nfo[basename($owed['source'])] = [$owed['hint']?->originalPath === $owed['source'], $owed['hint']?->heldTitlePath, $owed['hint']?->role];
            }
        }
        ksort($nfo);
        self::assertSame([
            'Show (2020) - S01E01.nfo' => [true, null, TrashCopyRole::TRASHED_WITH],
            'Show (2020) - S01E02.nfo' => [true, null, TrashCopyRole::TRASHED_WITH],
            'season.nfo'               => [true, null, TrashCopyRole::TRASHED_WITH],
            'tvshow.nfo'               => [true, null, TrashCopyRole::TRASHED_WITH],
        ], $nfo, 'Each NFO file is a copy recorded with its path as trashed with its video, so a restore of the video puts it back.');
        self::assertFileDoesNotExist($paths[0]);
    }

    /**
     * Delete Title on a title whose NFO file changed seconds ago deferred the NFO file's own row,
     * "may still be open for writing", and then its title sweep moved that same file to the trash,
     * so the row stayed Deferred for a file in the trash. The sweep leaves an NFO file the run
     * deferred where it is, so the title waits for Retry Deferred, and takes the others.
     */
    public function testTheTitleSweepLeavesAnNfoFileTheRunDeferred(): void
    {
        [, $paths, $episodes] = $this->titleBatch(['S01E01', 'S01E02']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        $files = $episodes;
        foreach (['tvshow.nfo', 'Season 01/season.nfo', 'Season 01/Show (2020) - S01E02.nfo'] as $name) {
            file_put_contents($titleDir . '/' . $name, $name);
        }
        array_unshift($files, new TaskRunFile($titleDir . '/Season 01/Show (2020) - S01E02.nfo'));
        // The admission of the batch deferred tvshow.nfo, which the batch then holds no longer.
        $state = new ProcessState();
        $state->incrementTotalDeferred(\App\Library\FileUse\FileUseCause::RecentModification, null, $titleDir . '/tvshow.nfo');

        $this->task($this->removalReturning(Result::successWithBool(true)), processState: $state)->processBatch(new BatchContext($files));

        self::assertFileExists($titleDir . '/tvshow.nfo', 'The title sweep left the NFO file the run deferred where it is.');
        $trash = $this->trashDir . '/DeleteTitle/Show (2020) {tvdb-123}/';
        self::assertFileDoesNotExist($trash . 'tvshow.nfo.trashed');
        self::assertFileExists($trash . 'Season 01/season.nfo.trashed', 'Every other NFO file of the title goes.');
        self::assertFileExists($trash . 'Season 01/Show (2020) - S01E02.nfo.trashed');
        self::assertFileDoesNotExist($paths[0]);
        self::assertDirectoryExists($titleDir, 'The title folder still holds the deferred NFO file.');
    }

    /**
     * A library that lists NFO files hands the run each NFO file as a file of its own, and each
     * still goes to the trash as trashed with the video it belongs to: the one it is named for, or
     * else the first video at or below its folder, so a restore of that video puts it back. Its
     * own row then takes no trash entry of its own when the run's outputs are recorded.
     */
    public function testAnNfoFileTheLibraryListsGoesAsTrashedWithItsVideo(): void
    {
        [, $paths, $episodes] = $this->titleBatch(['S01E01', 'S01E02']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        $ids = [$paths[0] => 11, $paths[1] => 12];
        $files = $episodes;
        foreach (['tvshow.nfo' => 21, 'Season 01/season.nfo' => 22, 'Season 01/Show (2020) - S01E02.nfo' => 23, 'poster.jpg' => 24] as $name => $id) {
            file_put_contents($titleDir . '/' . $name, $name);
            $file = new TaskRunFile($titleDir . '/' . $name);
            $ids[$titleDir . '/' . $name] = $id;
            array_unshift($files, $file);
        }
        foreach ($files as $file) {
            $id = $ids[$file->getRealPath()];
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $id, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        }

        $batch = new BatchContext($files);
        $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false)->processBatch($batch);

        $owed = [];
        foreach ($this->trashMoves->owed as $move) {
            $owed[basename($move['source'])] = [$move['hint']?->role, $move['hint']?->mediaFileId];
        }
        ksort($owed);
        self::assertSame([
            'Show (2020) - S01E01.mkv' => ['', 11],
            'Show (2020) - S01E02.mkv' => ['', 12],
            'Show (2020) - S01E02.nfo' => [TrashCopyRole::TRASHED_WITH, 12],
            'poster.jpg'               => ['', 24],
            'season.nfo'               => [TrashCopyRole::TRASHED_WITH, 11],
            'tvshow.nfo'               => [TrashCopyRole::TRASHED_WITH, 11],
        ], $owed);
        $with = [];
        foreach ($files as $file) {
            $with[basename($file->getRealPath())] = $file->getItemDataValue(\App\Tasks\Batch\Processors\OutputFileReconciler::TRASHED_WITH_ITEM);
        }
        ksort($with);
        self::assertSame(['Show (2020) - S01E01.mkv' => null, 'Show (2020) - S01E02.mkv' => null, 'Show (2020) - S01E02.nfo' => 12, 'poster.jpg' => null, 'season.nfo' => 11, 'tvshow.nfo' => 11], $with);
        $summaries = [];
        foreach ($files as $file) {
            $summaries[basename($file->getRealPath())] = $batch->getOutcome($file)?->report?->summary;
        }
        ksort($summaries);
        self::assertSame([
            'Show (2020) - S01E01.mkv' => 'Moved to the trash',
            'Show (2020) - S01E02.mkv' => 'Moved to the trash',
            'Show (2020) - S01E02.nfo' => 'Moved to the trash with Show (2020) - S01E02.mkv',
            'poster.jpg'               => 'Moved to the trash',
            'season.nfo'               => 'Moved to the trash with Show (2020) - S01E01.mkv',
            'tvshow.nfo'               => 'Moved to the trash with Show (2020) - S01E01.mkv',
        ], $summaries, 'An NFO file that goes with a video names it, as Move to Trash does.');
        $videos = [];
        foreach ($files as $file) {
            $videos[basename($file->getRealPath())] = $batch->getOutcome($file)?->report?->trashedWithVideo();
        }
        ksort($videos);
        self::assertSame(['Show (2020) - S01E01.mkv' => null, 'Show (2020) - S01E02.mkv' => null, 'Show (2020) - S01E02.nfo' => 'Show (2020) - S01E02.mkv', 'poster.jpg' => null, 'season.nfo' => 'Show (2020) - S01E01.mkv', 'tvshow.nfo' => 'Show (2020) - S01E01.mkv'], $videos, 'The monitor reads the video from the report.');
    }

    /** A dry run names the video each NFO file the library lists would go to the trash with. */
    public function testADryRunNamesTheVideoAnNfoFileWouldGoWith(): void
    {
        [, $paths, $episodes] = $this->titleBatch(['S01E01']);
        $nfo = new TaskRunFile(dirname($paths[0]) . '/Show (2020) - S01E01.nfo');
        file_put_contents($nfo->getRealPath(), 'nfo');
        $nfo->setDbIdentityResolver(static fn(): array => ['media_file_id' => 21, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        $episodes[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 11, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        $batch = new BatchContext([$nfo, ...$episodes]);

        $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false, dryRun: true)->processBatch($batch);

        self::assertFileExists($nfo->getRealPath());
        self::assertTrue($batch->getOutcome($nfo)?->wouldChange);
        self::assertSame('Would move to the trash with Show (2020) - S01E01.mkv', $batch->getOutcome($nfo)->report?->summary);
    }

    /** A deleted film takes its movie.nfo and the NFO named for its video. */
    public function testADeletedFilmTakesItsMovieNfoAndItsOwnNfo(): void
    {
        $folder = $this->moviesDir . '/Sintel (2010)';
        mkdir($folder, 0777, true);
        foreach (['Sintel (2010).mkv', 'Sintel (2010).nfo', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $file = new TaskRunFile($folder . '/Sintel (2010).mkv');

        $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false)->processBatch(new BatchContext([$file]));

        $trash = $this->trashDir . '/DeleteTitle/Sintel (2010)/';
        self::assertSame('movie.nfo', file_get_contents($trash . 'movie.nfo.trashed'));
        self::assertSame('Sintel (2010).nfo', file_get_contents($trash . 'Sintel (2010).nfo.trashed'));
        self::assertDirectoryDoesNotExist($folder);
    }

    /** A title whose removal was refused keeps its NFO files with the files put back. */
    public function testATitlePutBackKeepsItsNfoFiles(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        file_put_contents($titleDir . '/tvshow.nfo', 'show');

        $this->task($this->removalReturning(Result::commandFailure('refused')))->processBatch($batch);

        self::assertFileExists($paths[0]);
        self::assertSame('show', file_get_contents($titleDir . '/tvshow.nfo'));
    }

    /** A folder that holds another title's video keeps that title's NFO files and the folder's own. */
    public function testAFolderOfSeveralFilmsKeepsTheOtherFilmsNfoFiles(): void
    {
        $folder = $this->moviesDir . '/Films';
        mkdir($folder, 0777, true);
        foreach (['Film A (2001).mkv', 'Film A (2001).nfo', 'Film B (2002).mkv', 'Film B (2002).nfo', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $file = new TaskRunFile($folder . '/Film A (2001).mkv');

        $this->task($this->removalReturning(Result::noOp('none')), removeFromMediaManager: false)->processBatch(new BatchContext([$file]));

        self::assertFileDoesNotExist($folder . '/Film A (2001).nfo');
        self::assertFileExists($folder . '/Film B (2002).nfo');
        self::assertFileExists($folder . '/movie.nfo');
    }

    /** A dry run moves no NFO file. */
    public function testADryRunMovesNoNfoFile(): void
    {
        [$batch] = $this->titleBatch(['S01E01']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        file_put_contents($titleDir . '/tvshow.nfo', 'show');

        $this->task($this->removalReturning(Result::noOp('none')), dryRun: true)->processBatch($batch);

        self::assertFileExists($titleDir . '/tvshow.nfo');
    }

    /**
 * `rmdir()` refuses a directory that is not empty, and that refusal is a feature: a
 * folder still holding artwork this app never tracked keeps everything, including itself.
 */
    public function testAFolderStillHoldingAnUntrackedFileSurvives(): void
    {
        $task = $this->task($this->removalReturning(Result::noOp('nothing to remove')));
        [$batch] = $this->titleBatch(['S01E01']);

        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        file_put_contents($titleDir . '/poster.jpg', 'jpeg');

        $task->processBatch($batch);

        self::assertDirectoryDoesNotExist($titleDir . '/Season 01', 'The season did empty, so it goes.');
        self::assertDirectoryExists($titleDir, 'A poster this app never tracked keeps its folder.');
        self::assertFileExists($titleDir . '/poster.jpg');
    }

    /** A dry run touches nothing on disk. Directories included. */
    public function testADryRunLeavesTheDirectoriesAlone(): void
    {
        $task = $this->task($this->removalReturning(Result::noOp('nothing to remove')), dryRun: true);
        [$batch] = $this->titleBatch(['S01E01']);

        $task->processBatch($batch);

        self::assertDirectoryExists($this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01');
    }

    // The post-delete broadcast

    // These assert the CALL, which nothing did before. The task passed a hard-coded
    // `true` for the media-server flag, so deleting a title always asked Plex to rescan
    // the emptied folders whether or not anybody had opted in. And because the
    // broadcaster was only ever stubbed here, the suite stayed green through all of it.
    // A stub records nothing; only a mock with an expectation can fail.

    /**
 * The directories the delete emptied reach the broadcaster, with the media-server
 * half armed by the run.
 *
 * Servarr is `false` unconditionally and on purpose: this task's *arr work is the
 * "Remove from Sonarr/Radarr/Lidarr" option, which already ran as a deletion. Asking the
 * same *arr to rescan a folder it was just told to forget would be nonsense.
 */
    public function testDeletingBroadcastsTheEmptiedDirectoriesWhenTheRunAsksForNotification(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $captured = null;
        $broadcaster->expects(self::once())
            ->method('afterDelete')
            ->willReturnCallback(function (array $paths, bool $updateMediaManager, bool $notify, array $removedFiles) use (&$captured): void {
                $captured = [$paths, $updateMediaManager, $notify, $removedFiles];
            });
        $broadcaster->expects(self::once())->method('removingFile')->with(self::stringEndsWith('S01E01 - Pilot.mkv'), true);
        $broadcaster->expects(self::never())->method('filePutBack');

        [$batch] = $this->titleBatch(['S01E01 - Pilot']);
        $this->task(
            $this->removalReturning(Result::success('removed')),
            broadcaster: $broadcaster,
            notifyMediaServers: true,
        )->processBatch($batch);

        self::assertIsArray($captured, 'The broadcaster was never called.');
        self::assertNotEmpty($captured[0], 'The emptied directories must be named, not an empty list.');
        self::assertFalse($captured[1], 'A delete must never ask the *arr to rescan what it just removed.');
        self::assertTrue($captured[2]);
        self::assertCount(1, $captured[3], 'The file that went is named at the path it had.');
        self::assertIsString($captured[3][0]);
        self::assertStringEndsWith('S01E01 - Pilot.mkv', $captured[3][0]);
    }

    /**
 * THE HALF THAT WAS BROKEN. A run that did not ask for notification still reaches
 * the broadcaster. The folders really were emptied. But with the media-server flag
 * `false`, so nothing goes to Plex, Jellyfin or Emby.
 *
 * Asserting only the armed case above would leave a task that had gone back to
 * passing a literal `true` looking perfectly correct.
 */
    public function testDeletingAsksForNoMediaServerNotificationWhenTheRunDidNot(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())
            ->method('afterDelete')
            ->with(self::anything(), false, false);

        [$batch] = $this->titleBatch(['S01E01 - Pilot']);
        $this->task(
            $this->removalReturning(Result::success('removed')),
            broadcaster: $broadcaster,
            notifyMediaServers: false,
        )->processBatch($batch);
    }

    /** A file that goes back to its place is owed no server. */
    public function testAFilePutBackIsTakenBack(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('removingFile')->with(self::stringEndsWith('S01E01 - Pilot.mkv'), true);
        $broadcaster->expects(self::once())->method('filePutBack')->with(self::stringEndsWith('S01E01 - Pilot.mkv'));
        $broadcaster->expects(self::never())->method('afterDelete');

        [$batch] = $this->titleBatch(['S01E01 - Pilot']);
        $this->task(
            $this->removalReturning(Result::runtimeFailure('Sonarr refused')),
            broadcaster: $broadcaster,
            notifyMediaServers: true,
        )->processBatch($batch);
    }

    /** A dry run trashes nothing, so there is no emptied directory and nothing to broadcast. */
    public function testADryRunBroadcastsNothing(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterDelete');

        [$batch] = $this->titleBatch(['S01E01 - Pilot']);
        $this->task(
            $this->removalReturning(Result::success('removed')),
            dryRun: true,
            broadcaster: $broadcaster,
            notifyMediaServers: true,
        )->processBatch($batch);
    }

    /** Deleting a title preserves the selected directory and its ancestors. */
    public function testDeletionPreservesTheDirectorySelectedByTheRun(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01 - Pilot']);
        $selected = dirname($paths[0]);
        $task = $this->task(
            $this->removalReturning(Result::success('removed')),
            selectedDirectories: [$selected],
        );

        $task->processBatch($batch);

        self::assertFileDoesNotExist($paths[0]);
        self::assertDirectoryExists($selected);
        self::assertDirectoryExists(dirname($selected));
        self::assertDirectoryExists(dirname($selected, 2));
    }

    /**
     * A title whose removal waits for its files holds each file for it, so a run ended before
     * the removal puts them back. Once the removal went out, the files are released (goal 2).
     */
    public function testFilesAreHeldForTheTitleUntilItsRemovalWentOut(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01', 'S01E02']);
        $held = [];
        $removal = $this->removalReturning(Result::successWithBool(true), onRemove: function () use (&$held): Result {
            $held = array_map(static fn(array $owed): ?string => $owed['hint']?->heldTitlePath, $this->trashMoves->owed);

            return Result::successWithBool(true, 'removed');
        });

        $this->task($removal)->processBatch($batch);

        self::assertCount(2, $held);
        self::assertSame([$this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}'], array_values(array_unique($held)));
        self::assertSame([[0, $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}']], $this->trashMoves->released);
        self::assertFileDoesNotExist($paths[0]);
    }

    /** With the removal off, nothing is held and nothing is released. */
    public function testATrashOnlyDeleteHoldsNothing(): void
    {
        [$batch] = $this->titleBatch(['S01E01']);

        $this->task($this->removalReturning(Result::successWithBool(true)), removeFromMediaManager: false)->processBatch($batch);

        self::assertCount(1, $this->trashMoves->owed);
        self::assertNull(array_values($this->trashMoves->owed)[0]['hint']?->heldTitlePath);
        self::assertSame([], $this->trashMoves->released);
    }

    /** A refused removal puts the files back and takes their records with them. */
    public function testARefusedRemovalTakesTheRecordsBack(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01']);

        $this->task($this->removalReturning(Result::commandFailure('refused')))->processBatch($batch);

        self::assertFileExists($paths[0]);
        self::assertSame([], $this->trashMoves->owed);
        self::assertSame([], $this->trashMoves->released);
    }

    /** The folder of one title as the run's target sends the title to the trash and keeps the folder (S14). */
    public function testTheFolderOfOneTitleAsTheTargetIsDeleted(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01 - Pilot', 'S01E02']);
        $titleDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        $task = $this->task($this->removalReturning(Result::successWithBool(true)), selectedDirectories: [$titleDir]);

        $task->processBatch($batch);

        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);

        }
        self::assertDirectoryExists($titleDir, 'The folder the run was pointed at stays.');
    }

    /** A folder holding more than one title is refused before anything moves, in words that say why. */
    public function testAFolderHoldingOtherTitlesIsRefusedBeforeAnythingMoves(): void
    {
        [$batch, $paths] = $this->titleBatch(['S01E01 - Pilot']);
        $task = $this->task($this->removalReturning(Result::successWithBool(true)), selectedDirectories: [$this->seriesDir . '/TV-MAIN-SD']);

        $task->processBatch($batch);

        self::assertFileExists($paths[0]);
        $outcome = $batch->getOutcome($batch->getTaskRunFiles()[0]);
        self::assertNotNull($outcome);
        self::assertStringContainsString('holds more than the title Show (2020) {tvdb-123}', (string) $outcome->report?->toJson());
    }

    // Helpers

    /** Each file reports the completed trash move or the rolled-back removal. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        [$batch, $paths, $files] = $this->titleBatch(['S01E01', 'S01E02']);
        $dry = str_starts_with($case, 'dry');
        $remove = !in_array($case, ['trash only', 'dry trash only'], true);
        $removal = $this->removalReturning($case === 'rejected' ? Result::commandFailure('remote rejection /private/path') : Result::successWithBool(true));
        $this->task($removal, removeFromMediaManager: $remove, dryRun: $dry, connectionType: str_contains($case, 'unmanaged') ? null : 'sonarr')->processBatch($batch);
        foreach ($files as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame($case === 'rejected' ? \App\Tasks\Batch\Results\ItemResolution::Failed : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
            self::assertSame(!$dry && $case !== 'rejected', $outcome->changed);
            self::assertSame($dry, $outcome->wouldChange);
            self::assertFalse($outcome->matched);
            self::assertSame(match ($case) {
                'dry remove' => 'Would move to the trash, and remove the title from Main if it is held there at this folder',
                'dry trash only', 'dry unmanaged' => 'Would move to the trash',
                'rejected' => 'The title was not removed, so its files were put back',
                default => 'Moved to the trash',
            }, $outcome->report?->summary);
            if ($case === 'remove') {
                self::assertSame('Removed the title from Main', $outcome->report->details[0]->text);
            }
            if ($case === 'rejected') {
                self::assertStringNotContainsString('/private', $outcome->report->summary);
                self::assertStringContainsString('remote rejection', $outcome->report->details[0]->text);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['remove', 'trash only', 'dry remove', 'dry trash only', 'rejected', 'unmanaged', 'dry unmanaged'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param list<string> $selectedDirectories */
    private function task(
        ServarrTitleRemovalProcessor $removal,
        bool                         $removeFromMediaManager = true,
        bool                         $dryRun = false,
        ?LibraryChangeBroadcaster    $broadcaster = null,
        bool                         $notifyMediaServers = false,
        ?\App\Core\Files\FileTransfer $transfer = null,
        array                        $selectedDirectories = [],
        ?string                      $connectionType = 'sonarr',
        ?ProcessState                $processState = null,
    ): DeleteTitle {
        $config = $this->createConfigMock($dryRun, $notifyMediaServers, $selectedDirectories);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create(
            $config,
            $this->createRuntimeContext(),
            $titlePathResolver,
            new UniquePathBuilder(),
            new DirectoryMaker(),
            FixedDirectoryWriteAccess::allWritable(),
            new MediaTypeClassifier($libraryRegistry),
            $libraryRegistry,
            $this->trashMoves = new \Tests\Support\RecordedTrashMoves(),
        );
        $trashFileMover = new TrashFileMover(
            $config->runOptions(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $trashPathProvider,
            $titlePathResolver,
            new MediaTypeClassifier($libraryRegistry),
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, $transfer ?? FileTransferFactory::sameDevice()),
        );

        $options = new TaskRunOptions();
        $options->initialize(['remove_from_media_manager' => $removeFromMediaManager]);

        return new DeleteTitle(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $trashFileMover,
            $titlePathResolver,
            MediaManagerPorts::router(self::createStub(LoggerInterface::class), $connectionType),
            new MediaManagerTitleRemovers(MediaManagerPorts::keyedLike(ServarrTitleRemovalProcessor::class, $removal)),
            $options,
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $this->trashMoves,
            $processState ?? new ProcessState(),
        );
    }

    /**
     * A removal whose plan resolves each title, or answers `$result` when it is a no-op,
     * and whose removal answers `$result` as a removal, or whatever `$onRemove` returns.
     *
     * @param Result<mixed> $result
     * @param (\Closure(TitleRemovalPlan): Result<mixed>)|null $onRemove
     */
    private function removalReturning(Result $result, string $service = 'sonarr', ?\Closure $onRemove = null): ServarrTitleRemovalProcessor
    {
        $meta = ServarrTypeMeta::forType($service);
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, '/media', 'http://' . $service, 'api-key', 1);
        $removal = self::createStub(ServarrTitleRemovalProcessor::class);
        $removal->method('plan')->willReturnCallback(
            static fn(string $titlePath, bool $exclusion): Result => $result->isNoOp()
                ? $result
                : Result::successWithObject(new TitleRemovalPlan($titlePath, $context, 9, 'album-mbid', $exclusion)),
        );
        $message = $result->getMessage();
        $removal->method('remove')->willReturnCallback(
            $onRemove ?? static fn(): Result => $result->isFailure() ? $result : Result::successWithBool(true, $message),
        );

        return $removal;
    }

    /**
     * One album's tracks, on disk under its artist and wrapped in a TITLE batch.
     *
     * @param list<string> $tracks
     * @return array{0: BatchContext, 1: list<string>, 2: list<TaskRunFile>}
     */
    private function albumBatch(string $artist, string $album, array $tracks): array
    {
        $albumDir = $this->musicDir . '/' . $artist . '/' . $album;
        mkdir($albumDir, 0777, true);
        // Another album keeps the artist folder from emptying.
        mkdir($this->musicDir . '/' . $artist . '/Other (2001)', 0777, true);
        file_put_contents($this->musicDir . '/' . $artist . '/Other (2001)/01 - Other.mp3', 'audio');

        $paths = [];
        $taskRunFiles = [];
        foreach ($tracks as $track) {
            $path = $albumDir . '/' . $track . '.mp3';
            file_put_contents($path, 'audio');
            $paths[] = $path;
            $taskRunFiles[] = new TaskRunFile($path);
        }

        return [new BatchContext($taskRunFiles), $paths, $taskRunFiles];
    }

    /** @return list<string> Every file under `$root`, empty when it is not a directory. */
    /** @return list<string> */
    private function foldersUnder(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $folders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isDir()) {
                $folders[] = $entry->getPathname();
            }
        }

        return $folders;
    }

    /** @return list<string> */
    private function filesUnder(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
 * One title's worth of episodes, on disk and wrapped in a TITLE batch.
 *
 * @param list<string> $episodes
 * @return array{0: BatchContext, 1: list<string>, 2: list<TaskRunFile>}
 */
    private function titleBatch(array $episodes): array
    {
        $seasonDir = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01';
        mkdir($seasonDir, 0777, true);

        $paths = [];
        $taskRunFiles = [];
        foreach ($episodes as $episode) {
            $path = $seasonDir . '/Show (2020) - ' . $episode . '.mkv';
            file_put_contents($path, 'video');
            $paths[] = $path;
            $taskRunFiles[] = new TaskRunFile($path);
        }

        return [new BatchContext($taskRunFiles), $paths, $taskRunFiles];
    }

    /**
 * Several titles in ONE batch. What a `--batch all` run hands this task.
 *
 * @param array<string, list<string>> $titles Title Folder name => episode labels.
 * @return array{0: BatchContext, 1: list<string>, 2: list<TaskRunFile>}
 */
    private function multiTitleBatch(array $titles): array
    {
        $paths = [];
        $taskRunFiles = [];

        foreach ($titles as $titleFolder => $episodes) {
            $seasonDir = $this->seriesDir . '/TV-MAIN-SD/' . $titleFolder . '/Season 01';
            mkdir($seasonDir, 0777, true);

            foreach ($episodes as $episode) {
                $path = $seasonDir . '/' . $titleFolder . ' - ' . $episode . '.mkv';
                file_put_contents($path, 'video');
                $paths[] = $path;
                $taskRunFiles[] = new TaskRunFile($path);
            }
        }

        return [new BatchContext($taskRunFiles), $paths, $taskRunFiles];
    }

    /**
     * @param list<string> $selectedDirectories
     * @return Config&Stub
     */
    private function createConfigMock(bool $isDryRun, bool $notifyMediaServers = false, array $selectedDirectories = []): Config
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $config->method('getScriptName')->willReturn('delete_title');
        $masterOptions->method('isDryRun')->willReturn($isDryRun);
        $masterOptions->method('getDirectories')->willReturn($selectedDirectories);
        // Defaults to false, matching the engine baseline: a run that was never told to
        // notify must not. See docs/CONNECTIONS.md "Scan requests".
        $masterOptions->method('isAskConnectionsToRescan')->willReturn($notifyMediaServers);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return $config;
    }

    /** @return LibraryRegistry&Stub */
    private function createLibraryRegistryMock(): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $configured = [
            new Library('media', 'Media', '', [
                new LibraryPath(str_replace('\\', '/', $this->seriesDir), 'series', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->moviesDir), 'movie', 1, null, false),
                new LibraryPath(str_replace('\\', '/', $this->musicDir), 'music', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->unknownDir), 'unknown', 1, null, false),
            ]),
        ];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);
        $registry->method('getMediaKindForPath')->willReturnCallback(function (string $path): ?MediaKind {
            $normalized = str_replace('\\', '/', $path);
            if (str_starts_with($normalized, str_replace('\\', '/', $this->seriesDir) . '/')) {
                return MediaKind::Series;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->moviesDir) . '/')) {
                return MediaKind::Movie;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->musicDir) . '/')) {
                return MediaKind::Music;
            }

            return null;
        });
        $registry->method('findLibraryOrWorkFolderPathForPath')->willReturnCallback(static function (string $path) use ($configured): ?LibraryPath {
            foreach ($configured[0]->paths as $libraryPath) {
                if (str_starts_with(str_replace('\\', '/', $path), $libraryPath->path . '/')) {
                    return $libraryPath;
                }
            }

            return null;
        });
        $registry->method('findLibraryPathForPath')->willReturnCallback(
            fn(string $path): ?LibraryPath => str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $this->unknownDir) . '/')
                ? new LibraryPath(str_replace('\\', '/', $this->unknownDir), 'unknown', 1, null, false)
                : null,
        );

        return $registry;
    }

    private function createRuntimeContext(): RuntimeProcessContext
    {
        $context = new RuntimeProcessContext();
        $context->setMainProcessName('DeleteTitle');

        return $context;
    }
}
