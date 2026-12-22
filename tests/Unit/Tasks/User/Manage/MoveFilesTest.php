<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\PathChanges;
use App\MediaManager\TitleMoveWatch;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Plexmatch\PlexmatchCarry;
use App\MediaServer\Plexmatch\PlexmatchFolderMove;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\WindowsReadDeny;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MoveFilesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;
    use ChecksKeptFileRecords;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Temp\CreatesDirectoryLinks;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;

    private string $tmp;
    private TaskPlanRegistry $registry;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('movefiles');
        $this->registry = new TaskPlanRegistry();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testMovingOutOfALinkedTitleKeepsTheLink(string $kind): void
    {
        $target = $this->tmp . '/outside';
        mkdir($target);
        file_put_contents($target . '/episode.mkv', 'video');
        $title = $this->tmp . '/linked';
        $this->createDirectoryLink($kind, $target, $title);
        $this->seedFolderRename($title, $this->tmp . '/other/dest', [$title . '/episode.mkv']);
        $task = $this->task();

        $result = $task->processItem($this->taskRunFile($title . '/episode.mkv'));
        $task->afterRun();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotFalse(readlink($title));
        self::assertDirectoryExists($target);
        self::assertSame('video', file_get_contents($this->tmp . '/other/dest/episode.mkv'));
        self::assertFileDoesNotExist($target . '/episode.mkv');
    }

    /**
     * The rename dialog on a linked title renames the link, as Sonarr and Radarr do. The files
     * and an untracked cover stay in the target, and Servarr hears one title folder change.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testRenamingALinkedTitleRenamesTheLink(string $kind): void
    {
        $target = $this->tmp . '/outside/Show';
        mkdir($target . '/Season 01', 0777, true);
        file_put_contents($target . '/Season 01/e1.mkv', 'one');
        file_put_contents($target . '/Season 01/e2.mkv', 'two');
        file_put_contents($target . '/cover.jpg', 'cover');
        $title = $this->tmp . '/Show (2020)';
        $renamed = $this->tmp . '/Show Renamed (2020)';
        $this->createDirectoryLink($kind, $target, $title);
        $this->trackDirectoryLink($renamed);
        $this->seedLinkRename($title, $renamed, ['Season 01/e1.mkv', 'Season 01/e2.mkv'], update: true);
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with(PathNormalizer::normalize($title), PathNormalizer::normalize($renamed), true)
            ->willReturn(true);
        $logger = new SpyLogger();
        $followedLinks = $this->createMock(\App\Library\Scanner\FollowedLinkRecord::class);
        $followedLinks->expects(self::once())
            ->method('renameLink')
            ->with(PathNormalizer::normalize($title), PathNormalizer::normalize($renamed))
            ->willReturn(Result::successWithInt(1));
        $task = $this->task(logger: $logger, servarrProcessor: $servarrProcessor, followedLinkRecord: $followedLinks);

        $first = $task->processItem($this->taskRunFile($title . '/Season 01/e1.mkv'));
        $relocated = $task->relocatedSource($title . '/Season 01/e2.mkv');
        $second = $task->processItem($this->taskRunFile($title . '/Season 01/e2.mkv'));
        $task->afterRun();

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(PathNormalizer::normalize($renamed . '/Season 01/e2.mkv'), $relocated);
        self::assertNull($task->relocatedSource($this->tmp . '/Real Show/e1.mkv'));
        self::assertTrue(\App\Core\Files\FilesystemLink::isLink($renamed));
        self::assertFalse(\App\Core\Files\FilesystemLink::isLink($title));
        self::assertSame('one', file_get_contents($target . '/Season 01/e1.mkv'));
        self::assertSame('cover', file_get_contents($target . '/cover.jpg'));
        self::assertSame('two', file_get_contents($renamed . '/Season 01/e2.mkv'));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertFileExists($renamed . '/Season 01/e2.mkv', 'The file of the renamed link is at the place its plan gives it, which the run writes no name down for.');
    }

    /**
     * A disk that ignores letter case, as NTFS and APFS do, answers the new spelling of a folder
     * from the old one, so the folder itself is renamed once. Every file in it goes along, an
     * untracked cover too, nothing warns of a folder left behind, Servarr hears one title folder
     * change, and the Undo puts the old spelling back.
     */
    public function testRenamingAFolderInLetterCaseAloneRenamesTheFolder(): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $first = PathNormalizer::normalize($this->makeFile('Show Name/Season 01/e1.mkv'));
        $second = PathNormalizer::normalize($this->makeFile('Show Name/Season 01/e2.mkv'));
        $this->makeFile('Show Name/cover.jpg');
        if (!is_dir($root . '/SHOW name')) {
            self::markTestSkipped('The disk the tests run on tells letter case apart.');
        }
        $this->seedLinkRename($root . '/Show Name', $root . '/SHOW name', ['Season 01/e1.mkv', 'Season 01/e2.mkv'], update: true);
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())->method('syncTitleFolderPath')->with($root . '/Show Name', $root . '/SHOW name', true)->willReturn(true);
        $logger = new SpyLogger();
        $task = $this->task(logger: $logger, servarrProcessor: $servarrProcessor);

        $outcomes = [$task->processItem($this->taskRunFile($first)), $task->processItem($this->taskRunFile($second))];
        $task->afterRun();

        foreach ($outcomes as $result) {
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame('Renamed the folder to SHOW name/Season 01', $result->getValue()->report?->summary);
        }
        self::assertContains('SHOW name', (array) scandir($root));
        self::assertNotContains('Show Name', (array) scandir($root));
        self::assertFileExists($root . '/SHOW name/cover.jpg');
        self::assertContains('e2.mkv', (array) scandir($root . '/SHOW name/Season 01'), 'The file of the renamed folder is at the place its plan gives it, which the run writes no name down for.');
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));

        $this->seedLinkRename($root . '/SHOW name', $root . '/Show Name', ['Season 01/e1.mkv', 'Season 01/e2.mkv']);
        $undo = $this->task();
        self::assertTrue($undo->processItem($this->taskRunFile($root . '/SHOW name/Season 01/e1.mkv'))->isSuccess());
        self::assertContains('Show Name', (array) scandir($root));
    }

    public function testADryRunOfACaseOnlyFolderRenameSaysItWouldRenameTheFolder(): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $file = PathNormalizer::normalize($this->makeFile('Show Name/e1.mkv'));
        if (!is_dir($root . '/SHOW name')) {
            self::markTestSkipped('The disk the tests run on tells letter case apart.');
        }
        $this->seedLinkRename($root . '/Show Name', $root . '/SHOW name', ['e1.mkv']);

        $result = $this->task(dryRun: true)->processItem($this->taskRunFile($file));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Would rename the folder to SHOW name', $result->getValue()->report?->summary);
        self::assertContains('Show Name', (array) scandir($root));
    }

    /**
     * Renaming a real title folder carries a linked season with it, as a rename of the whole
     * folder would. The season's files stay in the target, the real file moves, the old folder
     * is pruned and Servarr hears one title folder change.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testRenamingAFolderMovesALinkBelowItAsALink(string $kind): void
    {
        $target = $this->tmp . '/outside/Season 02';
        mkdir($target, 0777, true);
        file_put_contents($target . '/e1.mkv', 'one');
        file_put_contents($target . '/e2.mkv', 'two');
        $title = $this->tmp . '/Show (2020)';
        $renamed = $this->tmp . '/Show Renamed (2020)';
        mkdir($title . '/Season 01', 0777, true);
        file_put_contents($title . '/Season 01/e1.mkv', 'real');
        $this->createDirectoryLink($kind, $target, $title . '/Season 02');
        $this->trackDirectoryLink($renamed . '/Season 02');
        $this->seedLinkRename($title, $renamed, ['Season 01/e1.mkv', 'Season 02/e1.mkv', 'Season 02/e2.mkv'], update: true);
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with(PathNormalizer::normalize($title), PathNormalizer::normalize($renamed), true)
            ->willReturn(true);
        $followedLinks = $this->createMock(\App\Library\Scanner\FollowedLinkRecord::class);
        $followedLinks->expects(self::once())
            ->method('renameLink')
            ->with(PathNormalizer::normalize($title . '/Season 02'), PathNormalizer::normalize($renamed . '/Season 02'))
            ->willReturn(Result::successWithInt(1));
        $logger = new SpyLogger();
        $task = $this->task(logger: $logger, servarrProcessor: $servarrProcessor, followedLinkRecord: $followedLinks);

        $results = [];
        foreach (['Season 02/e1.mkv', 'Season 01/e1.mkv', 'Season 02/e2.mkv'] as $relative) {
            $results[] = $task->processItem($this->taskRunFile($title . '/' . $relative));
        }
        $task->afterRun();

        foreach ($results as $result) {
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
        self::assertTrue(\App\Core\Files\FilesystemLink::isLink($renamed . '/Season 02'));
        self::assertSame('one', file_get_contents($target . '/e1.mkv'));
        self::assertSame('two', file_get_contents($renamed . '/Season 02/e2.mkv'));
        self::assertSame('real', file_get_contents($renamed . '/Season 01/e1.mkv'));
        self::assertDirectoryDoesNotExist($title);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A link whose relative target names a folder inside the renamed one would reach nothing
     * from its new place, so its files move one by one and the link stays.
     */
    public function testALinkWhoseTargetIsInsideTheRenamedFolderIsNotMoved(): void
    {
        $this->requireSymlinks();
        $title = $this->tmp . '/Show (2020)';
        $renamed = $this->tmp . '/Show Renamed (2020)';
        mkdir($title . '/real', 0777, true);
        file_put_contents($title . '/real/e1.mkv', 'one');
        self::assertTrue(symlink('real', $title . '/Season 01'));
        $this->trackDirectoryLink($title . '/Season 01');
        $this->seedLinkRename($title, $renamed, ['Season 01/e1.mkv']);
        $task = $this->task();

        $result = $task->processItem($this->taskRunFile($title . '/Season 01/e1.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(is_link($title . '/Season 01'));
        self::assertFalse(is_link($renamed . '/Season 01'));
        self::assertSame('one', file_get_contents($renamed . '/Season 01/e1.mkv'));
    }

    /**
     * Renaming the link moves every file below it, so one in use defers the file that would
     * rename it and the link stays. A later file defers the same way, so no row is left behind.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testAFileInUseBelowTheLinkDefersTheRename(string $kind): void
    {
        $target = $this->tmp . '/outside';
        mkdir($target);
        file_put_contents($target . '/e1.mkv', 'one');
        file_put_contents($target . '/e2.mkv', 'two');
        $title = $this->tmp . '/Show';
        $renamed = $this->tmp . '/Renamed';
        $this->createDirectoryLink($kind, $target, $title);
        $this->trackDirectoryLink($renamed);
        $this->seedLinkRename($title, $renamed, ['e1.mkv', 'e2.mkv']);
        $task = $this->task(checkUse: true);
        $playing = PathNormalizer::normalize($title . '/e2.mkv');
        $this->attachUseCheck($task, $this->taskRunFile($title . '/e1.mkv'), static fn(string $path): \App\Library\FileUse\FileUseVerdict => PathNormalizer::normalize($path) === $playing
            ? \App\Library\FileUse\FileUseVerdict::inUse('Plex', 'Plex is playing it', \App\Library\FileUse\FileUseCause::Playback, 'plex')
            : \App\Library\FileUse\FileUseVerdict::free('test'));

        $result = $task->processItem($this->taskRunFile($title . '/e1.mkv'));

        self::assertTrue($result->isFileInUseNoOp(), $result->getMessage());
        self::assertStringContainsString('"e2.mkv" changes with it: Plex is playing it', $result->getMessage());
        self::assertTrue(\App\Core\Files\FilesystemLink::isLink($title));
        self::assertFalse(\App\Core\Files\FilesystemLink::isLink($renamed));
        self::assertNull($task->relocatedSource($title . '/e2.mkv'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testADryRunRenamesNoLink(string $kind): void
    {
        $target = $this->tmp . '/outside';
        mkdir($target);
        file_put_contents($target . '/e1.mkv', 'one');
        $title = $this->tmp . '/Show';
        $this->createDirectoryLink($kind, $target, $title);
        $this->trackDirectoryLink($this->tmp . '/Renamed');
        $this->seedLinkRename($title, $this->tmp . '/Renamed', ['e1.mkv']);

        $task = $this->task(dryRun: true);
        $result = $task->processItem($this->taskRunFile($title . '/e1.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(\App\Core\Files\FilesystemLink::isLink($title));
        self::assertFalse(\App\Core\Files\FilesystemLink::isLink($this->tmp . '/Renamed'));
        self::assertNull($task->relocatedSource($title . '/e1.mkv'));
    }

    /** A library root that is a link is moved file by file, so the library keeps its folder. */
    public function testAConfiguredRootThatIsALinkIsMovedFileByFile(): void
    {
        $target = $this->tmp . '/outside';
        mkdir($target);
        file_put_contents($target . '/e1.mkv', 'one');
        $root = $this->tmp . '/Library';
        $this->createDirectoryLink('symlink', $target, $root);
        $this->seedLinkRename($root, $this->tmp . '/Renamed', ['e1.mkv']);
        $library = new \App\Config\Model\Library('tv', 'TV', '', [new \App\Config\Model\LibraryPath($root, 'series', 1, null, false)]);

        $result = $this->task(configuredLibraries: [$library])->processItem($this->taskRunFile($root . '/e1.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(\App\Core\Files\FilesystemLink::isLink($root));
        self::assertDirectoryExists($this->tmp . '/Renamed');
        self::assertFalse(\App\Core\Files\FilesystemLink::isLink($this->tmp . '/Renamed'));
        self::assertFileDoesNotExist($target . '/e1.mkv');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testLeftoverCountBelowALinkEndsAtALoop(string $kind): void
    {
        $target = $this->tmp . '/outside';
        mkdir($target);
        file_put_contents($target . '/episode.mkv', 'video');
        file_put_contents($target . '/poster.jpg', 'cover');
        $this->createDirectoryLink($kind, $target, $target . '/loop');
        $title = $this->tmp . '/linked';
        $this->createDirectoryLink($kind, $target, $title);
        $this->seedFolderRename($title, $this->tmp . '/other/dest', [$title . '/episode.mkv']);
        $logger = new SpyLogger();
        $task = $this->task(logger: $logger);

        self::assertTrue($task->processItem($this->taskRunFile($title . '/episode.mkv'))->isSuccess());
        $task->afterRun();

        self::assertNotFalse(readlink($title));
        self::assertSame('cover', file_get_contents($target . '/poster.jpg'));
        self::assertCount(1, $logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString('1 untracked', $logger->messagesAt(LogLevel::Warning)[0]);
    }

    /** The files of another library behind a link are that library's, not leftovers of the move. */
    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testLeftoverCountLeavesOutALinkIntoAnotherLibrary(string $kind): void
    {
        $target = $this->tmp . '/outside';
        $other = $this->tmp . '/other-library';
        mkdir($target);
        mkdir($other);
        file_put_contents($target . '/episode.mkv', 'video');
        file_put_contents($target . '/poster.jpg', 'cover');
        file_put_contents($other . '/movie.mkv', 'other');
        $this->createDirectoryLink($kind, $other, $target . '/Other');
        $title = $this->tmp . '/linked';
        $this->createDirectoryLink($kind, $target, $title);
        $this->seedFolderRename($title, $this->tmp . '/other/dest', [$title . '/episode.mkv']);
        $logger = new SpyLogger();
        $libraries = [new \App\Config\Model\Library('other', 'Other', '', [
            new \App\Config\Model\LibraryPath($other, 'movie', 1, null, false),
        ])];
        $task = $this->task(logger: $logger, configuredLibraries: $libraries);

        self::assertTrue($task->processItem($this->taskRunFile($title . '/episode.mkv'))->isSuccess());
        $task->afterRun();

        self::assertCount(1, $logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString('1 untracked', $logger->messagesAt(LogLevel::Warning)[0]);
        self::assertSame('other', file_get_contents($other . '/movie.mkv'));
    }

    public function testMovesFileAndDeclaresMoveOutput(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        $this->seed($destDir, $src);

        $outcome = $this->runTask($src);
        self::assertTrue($outcome->changed); // Move declares an OutputFile to changed
        self::assertFalse($outcome->needsUpdate);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);

        self::assertFileDoesNotExist($src);
        self::assertFileExists($destDir . '/a.mkv');
    }

    public function testSkipsWhenNoPlanEntry(): void
    {
        $src = $this->makeFile('src/a.mkv');
        // registry left empty
        $outcome = $this->runTask($src);
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src);
    }

    public function testSkipsWhenDestinationAlreadyExists(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        file_put_contents($destDir . '/a.mkv', 'existing');
        $this->seed($destDir, $src);

        $logger = new SpyLogger();
        $result = $this->task(logger: $logger)->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $this->assertNormalLog($logger, 'The destination already contains this file name, so the file is skipped.');
        self::assertContains('Destination: ' . PathNormalizer::forDisplay($destDir . '/a.mkv'), $logger->messagesAt(LogLevel::Debug));
        self::assertTrue($outcome->isSkipped());
        self::assertFileExists($src); // not moved
        self::assertSame('existing', file_get_contents($destDir . '/a.mkv'));
    }

    /** A run that ended after its copy took the name and before the source went is finished by the next run, not skipped. */
    public function testAMoveThatStoppedAfterItsCopyIsFinished(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1_700_000_000);
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        copy($src, $destDir . '/a.mkv');
        touch($destDir . '/a.mkv', 1_700_000_000);
        $this->seed($destDir, $src);

        // A move leaves its copy and its source only between two disks.
        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertTrue($outcome->changed);
        self::assertSame([[$destDir . '/a.mkv', OutputKind::Move]], array_map(static fn(OutputFile $o): array => [$o->path, $o->kind], $outcome->outputs));
        self::assertFileDoesNotExist($src);
        self::assertSame('content', file_get_contents($destDir . '/a.mkv'));
    }

    /** An undo right after a killed move finds the file at both names on a share, and moves it back. */
    public function testAFileAShareStillShowsWhereItGoesBackToIsMoved(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        $transfer = FileTransferFactory::showingFormerNames();
        $transfer->show($destDir . '/a.mkv', $src);
        $this->seed($destDir, $src);

        $result = $this->task(transfer: $transfer)->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($src);
        self::assertSame('content', file_get_contents($destDir . '/a.mkv'));
    }

    /**
     * A run that ended between the rename aside of the source and its delete left the whole source
     * under a finishing name beside its copy. The next run gives it its name back and finishes the
     * move, so one file is left.
     */
    public function testAMoveThatStoppedBeforeItRemovedTheSetAsideSourceIsFinished(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1_700_000_000);
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        copy($src, $destDir . '/a.mkv');
        touch($destDir . '/a.mkv', 1_700_000_000);
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed($destDir, $src);

        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertTrue($outcome->changed);
        self::assertSame([[$destDir . '/a.mkv', OutputKind::Move]], array_map(static fn(OutputFile $o): array => [$o->path, $o->kind], $outcome->outputs));
        self::assertSame([], array_values(array_diff((array) scandir($this->tmp . '/src'), ['.', '..'])));
        self::assertSame('content', file_get_contents($destDir . '/a.mkv'));
    }

    /** A set-aside source whose copy is gone takes its name back, and the move starts again from it. */
    public function testASetAsideSourceWithoutItsCopyIsMovedFromTheStart(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed($destDir, $src);

        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], array_values(array_diff((array) scandir($this->tmp . '/src'), ['.', '..'])));
        self::assertSame('content', file_get_contents($destDir . '/a.mkv'));
    }

    /**
     * The run drops a planned file that is not at its path before any file is worked on, so the
     * names are put back when the plan is known, before the run looks for its files.
     */
    public function testThePlansSetAsideSourcesTakeTheirNamesBackBeforeTheRunLooksForItsFiles(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed($destDir, $src);
        $plan = $this->registry->getPlan();
        self::assertInstanceOf(MovePlan::class, $plan);

        $this->task(dryRun: true, transfer: FileTransferFactory::crossDevice())->restorePlannedSources($plan);
        self::assertFileDoesNotExist($src);

        $this->task(transfer: FileTransferFactory::crossDevice())->restorePlannedSources($plan);
        self::assertSame(['a.mkv'], array_values(array_diff((array) scandir($this->tmp . '/src'), ['.', '..'])));
    }

    /** A dry run changes no name, so the set-aside source stays as it is. */
    public function testADryRunLeavesASetAsideSourceUnderItsName(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed($destDir, $src);

        $dryRun = $this->task(dryRun: true, transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));

        self::assertFalse($dryRun->isFailure(), $dryRun->getMessage());
        self::assertSame(['a.mkv.1a2b3c4d.move-finishing'], array_values(array_diff((array) scandir($this->tmp . '/src'), ['.', '..'])));
    }

    /**
     * On one disk a move is a rename and leaves no copy, so the same bytes at the destination are a
     * taken name. They can be the file itself under another spelling of its folder, and finishing
     * that as a stopped move would delete it.
     */
    public function testTheSameBytesAtTheDestinationOnOneDiskAreATakenName(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1_700_000_000);
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        copy($src, $destDir . '/a.mkv');
        touch($destDir . '/a.mkv', 1_700_000_000);
        $this->seed($destDir, $src);

        self::assertTrue($this->runTask($src)->isSkipped());
        self::assertFileExists($src);
        self::assertFileExists($destDir . '/a.mkv');
    }

    /** A file of the same size and time but other bytes is somebody else's, so the source stays. */
    public function testADestinationWithOtherBytesOfTheSameSizeAndTimeIsSkipped(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1_700_000_000);
        $destDir = $this->tmp . '/dest';
        mkdir($destDir, 0777, true);
        file_put_contents($destDir . '/a.mkv', 'CONTENT');
        touch($destDir . '/a.mkv', 1_700_000_000);
        $this->seed($destDir, $src);

        self::assertTrue($this->runTask($src)->isSkipped());
        self::assertFileExists($src);
        self::assertSame('CONTENT', file_get_contents($destDir . '/a.mkv'));
    }

    public function testFolderExpandedMovePreservesSubpathAndPrunesSource(): void
    {
        // Source: <tmp>/show/season 1/ep.mkv to dest preserves the subtree.
        $src = $this->makeFile('show/season 1/ep.mkv');
        $newPath = $this->tmp . '/dest' . '/show'
            . '/season 1' . '/ep.mkv';
        $sourceFolder = $this->tmp . '/show';

        $planResult = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => $this->tmp . '/dest',
            'entries'         => [['media_file_id' => 1, 'path' => $src, 'new_path' => $newPath]],
            'prune_roots'     => [$sourceFolder],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0]]);

        $task = $this->task();
        $outcome = $task->processItem($this->taskRunFile($src));
        self::assertTrue($outcome->isSuccess());

        self::assertFileExists($newPath); // moved, subtree preserved
        self::assertFileDoesNotExist($src);

        $task->afterRun();
        self::assertDirectoryDoesNotExist($sourceFolder);
    }

    /**
     * A folder rename moves a tracked link as a link, after its target or before it, so it
     * keeps pointing at the same file and the old folder is pruned.
     */
    public function testAFolderRenameMovesATrackedLinkWithTheFileItPointsTo(): void
    {
        $this->requireSymlinks();
        $target = $this->makeFile('Show/Season 01/E01.mkv');
        $link = $this->tmp . '/Show/Season 01/E16.mkv';
        symlink('E01.mkv', $link);
        $old = $this->tmp . '/Show/Season 01';
        $new = $this->tmp . '/Show/Season 1';
        $task = $this->task();
        $this->seedFolderRename($old, $new, [$target, $link]);

        // The target moves first, so the link dangles when its own turn comes.
        self::assertTrue($task->processItem($this->taskRunFile($target))->isSuccess());
        $moved = $task->processItem($this->taskRunFile($link));
        $task->afterRun();

        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        $outcome = $moved->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertSame('Moved the link to Show/Season 1', $outcome->report?->summary);
        self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $outcome->report->details[0]->tone);
        self::assertTrue(is_link($new . '/E16.mkv'));
        self::assertSame('E01.mkv', readlink($new . '/E16.mkv'));
        self::assertSame('content', file_get_contents($new . '/E16.mkv'));
        self::assertDirectoryDoesNotExist($old);
    }

    /** A link that names the renamed folder by an absolute path would point at nothing, so it stays and says why. */
    public function testALinkThatWouldPointAtNothingStaysAndSaysWhy(): void
    {
        $this->requireSymlinks();
        $target = $this->makeFile('Show/Season 01/E01.mkv');
        $link = $this->tmp . '/Show/Season 01/E16.mkv';
        symlink($target, $link);
        $this->seedFolderRename($this->tmp . '/Show/Season 01', $this->tmp . '/Show/Season 1', [$target, $link]);

        $result = $this->task()->processItem($this->taskRunFile($link));

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString('so it stays where it is', $result->getMessage());
        self::assertTrue(is_link($link));
    }

    /** A move that fails takes away the folders it made for the file, so a refused move leaves nothing behind. */
    public function testAFailedMoveRemovesTheFoldersItMadeForTheFile(): void
    {
        $source = $this->makeFile('source/a.mkv');
        mkdir($this->tmp . '/lib/dest', 0777, true);
        $destination = $this->tmp . '/lib/dest/Show/Season 01';
        $this->seed($destination, $source);

        $result = $this->task(transfer: FileTransferFactory::crossDevice(true))->processItem($this->taskRunFile($source));

        self::assertTrue($result->isFailure());
        self::assertFileExists($source);
        self::assertDirectoryDoesNotExist($this->tmp . '/lib/dest/Show');
        self::assertDirectoryExists($this->tmp . '/lib/dest', 'a folder that was there before stays');
    }

    /** Every planned result names the file's destination or its refusal. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $source = $this->makeFile('source/a.mkv');
        $destination = $this->tmp . '/lib/dest';
        mkdir($destination, 0777, true);
        if ($case === 'outside') {
            $destination = $this->tmp . '/outside';
            mkdir($destination);
        }
        if ($case === 'same') {
            $destination = dirname($source);
        }
        if ($case === 'folder failure') {
            rmdir($destination);
            file_put_contents($destination, 'blocker');
            $destination .= '/nested';
        }
        if ($case !== 'unplanned') {
            $this->seed($destination, $source);
        }
        if ($case === 'missing') {
            unlink($source);
        }
        if ($case === 'occupied') {
            file_put_contents($destination . '/a.mkv', 'occupant');
        }
        $transfer = match ($case) {
            'folder failure' => FileTransferFactory::readOnlyUnder($destination),
            'transfer failure' => FileTransferFactory::crossDevice(true),
            default => FileTransferFactory::sameDevice(),
        };
        $task = $this->task(dryRun: $case === 'dry', transfer: $transfer);
        $result = $task->processItem($this->taskRunFile($source));
        if (in_array($case, ['folder failure', 'transfer failure'], true)) {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($case === 'folder failure' ? 'Could not create the destination folder' : 'Could not move the file', $report->summary);
            self::assertStringNotContainsString($source, $report->summary);
            self::assertFileExists($source);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $skip = in_array($case, ['unplanned', 'missing', 'same', 'occupied'], true);
        self::assertSame($skip ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(!$skip && $case !== 'dry', $outcome->changed);
        self::assertSame($case === 'dry', $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        $summary = match ($case) {
            'unplanned' => 'No plan entry for this file',
            'missing' => 'Source file is missing on disk',
            'same' => 'File is already in the destination folder',
            'occupied' => 'A file with the same name already exists at the destination',
            'dry' => 'Would move to lib/dest',
            'outside' => 'Moved to outside',
            default => 'Moved to lib/dest',
        };
        self::assertSame($summary, $outcome->report?->summary);
        if (!$skip) {
            self::assertSame('Destination', $outcome->report->details[0]->label);
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $outcome->report->details[0]->tone);
            self::assertSame([['text' => 'a.mkv', 'title' => $destination . '/a.mkv']], $outcome->report->details[0]->items);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['changed', 'outside', 'dry', 'unplanned', 'missing', 'same', 'occupied', 'folder failure', 'transfer failure'] as $case) {
            yield $case => [$case];
        }
    }

    public function testADeepDestinationFitsTheFileNameAndKeepsEveryFolder(): void
    {
        $source = $this->makeFile('src/' . str_repeat('Title', 24) . '.mkv');
        $folder = $this->tmp . '/deep/' . str_repeat('folder', 6);
        $this->seed($folder, $source);
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($folder) + 65);
        $notified = [];
        $broadcaster = self::createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(
            static function (PathChanges $changes, bool $ask, \Closure $paths) use (&$notified): void {
                $notified = ['changes' => self::changes($changes), 'paths' => self::changedFiles($paths)];
            },
        );
        $task = $this->task(policy: $policy, broadcaster: $broadcaster);
        $result = $task->processItem($this->taskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        $actual = $outcome->outputs[0]->path;
        self::assertSame($folder, dirname($actual));
        self::assertNotSame(basename($source), basename($actual));
        self::assertFileExists($actual);
        self::assertFileDoesNotExist($source);
        self::assertLessThanOrEqual(strlen($folder) + 65, strlen($actual) + 10);
        self::assertNotNull($outcome->report);
        self::assertStringContainsString(basename($source), $outcome->report->toLogLine());
        self::assertStringContainsString(basename($actual), $outcome->report->toLogLine());
        self::assertSame($actual, $this->registry->destinationFor($source, 'unfitted'));
        $task->afterRun();
        self::assertSame(['changes' => [['kind' => 'file', 'oldPath' => PathNormalizer::normalize($source), 'newPath' => $actual]], 'paths' => [$actual]], $notified);
    }

    /** @param list<string> $paths */
    private function seedFolderRename(string $old, string $new, array $paths): void
    {
        $entries = [];
        foreach ($paths as $i => $path) {
            $entries[] = ['media_file_id' => $i + 1, 'path' => $path, 'new_path' => $new . '/' . basename($path)];
        }
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => dirname($old), 'entries' => $entries, 'prune_roots' => [$old]])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, array_combine($paths, $plan->entries()));
    }

    /**
     * Plans the rename dialog's folder rename of `$old` to `$new`, each file keeping its place.
     *
     * @param list<string> $relativePaths
     */
    private function seedLinkRename(string $old, string $new, array $relativePaths, bool $update = false): void
    {
        $entries = [];
        $paths = [];
        foreach ($relativePaths as $i => $relative) {
            $paths[] = $old . '/' . $relative;
            $entries[] = ['media_file_id' => $i + 1, 'path' => $old . '/' . $relative, 'new_path' => $new . '/' . $relative];
        }
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => dirname($old), 'ask_connections_to_rescan' => $update, 'entries' => $entries, 'prune_roots' => [$old]])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, array_combine($paths, $plan->entries()));
    }

    private function requireSymlinks(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Creating a symbolic link needs a privilege the Windows development host does not hold.');
        }
    }

    /**
     * A run whose plan is read in pages, a few entries at a time, moves every file, tells the folder it
     * moved whole as one change, gives the changed files a page at a time, and removes the emptied
     * source folder, as a run that holds its plan whole does.
     */
    public function testARunWhosePlanIsReadInPagesMovesEveryFileAndTellsTheFolderMovedWhole(): void
    {
        $files = [];
        foreach (['Season 01', 'Season 02'] as $season) {
            foreach (['ep1.mkv', 'ep2.mkv', 'ep3.mkv', 'ep4.mkv'] as $name) {
                $files[] = $this->makeFile('show/' . $season . '/' . $name);
            }
        }
        $source = PathNormalizer::normalize($this->tmp . '/show');
        $destination = PathNormalizer::normalize($this->tmp . '/moved/show');
        $entries = array_map(static fn(string $path, int $i): array => ['media_file_id' => $i + 1, 'path' => $path, 'new_path' => $destination . substr(PathNormalizer::normalize($path), strlen($source))], $files, array_keys($files));
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => $this->tmp . '/moved', 'ask_connections_to_rescan' => true, 'entries' => $entries, 'prune_roots' => [$source]], 3);
        $told = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('beforeTitleFolderMove')->willReturn(TitleMoveWatch::none());
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function (PathChanges $changes, bool $ask, \Closure $paths) use (&$told): void {
            $told = ['changes' => self::changes($changes), 'files' => count(self::changedFiles($paths))];
        });
        $task = $this->task(broadcaster: $broadcaster);

        foreach ($files as $file) {
            self::assertTrue($task->processItem($this->taskRunFile($file))->isSuccess());
        }
        $task->afterRun();
        $db->close();

        self::assertSame(['changes' => [['kind' => 'folder', 'oldPath' => $source, 'newPath' => $destination]], 'files' => 8], $told);
        self::assertFileExists($destination . '/Season 02/ep4.mkv');
        self::assertDirectoryDoesNotExist($source);
    }

    /**
     * A run whose plan is read in pages tells each of two folders it moved whole as one change when the name
     * of one starts with the name of the other, as `show 2` beside `show` does, because the page of the files
     * below `show` holds none of `show 2`, whose files sort before those of `show`.
     */
    public function testARunWhosePlanIsReadInPagesTellsAFolderMovedWholeBesideASiblingWhoseNameGoesOnPastIt(): void
    {
        $files = [];
        foreach (['show', 'show 2'] as $folder) {
            foreach (['ep1.mkv', 'ep2.mkv'] as $name) {
                $files[] = $this->makeFile($folder . '/Season 01/' . $name);
            }
        }
        $sources = [PathNormalizer::normalize($this->tmp . '/show'), PathNormalizer::normalize($this->tmp . '/show 2')];
        $root = PathNormalizer::normalize($this->tmp);
        $moved = $root . '/moved';
        $entries = array_map(static fn(string $path, int $i): array => ['media_file_id' => $i + 1, 'path' => $path, 'new_path' => $moved . substr(PathNormalizer::normalize($path), strlen($root))], $files, array_keys($files));
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => $moved, 'ask_connections_to_rescan' => true, 'entries' => $entries, 'prune_roots' => $sources], 3);
        $told = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('beforeTitleFolderMove')->willReturn(TitleMoveWatch::none());
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function (PathChanges $changes) use (&$told): void {
            $told = self::changes($changes);
        });
        $task = $this->task(broadcaster: $broadcaster);

        foreach ($files as $file) {
            self::assertTrue($task->processItem($this->taskRunFile($file))->isSuccess());
        }
        $task->afterRun();
        $db->close();

        self::assertEqualsCanonicalizing([
            ['kind' => 'folder', 'oldPath' => $sources[0], 'newPath' => $moved . '/show'],
            ['kind' => 'folder', 'oldPath' => $sources[1], 'newPath' => $moved . '/show 2'],
        ], $told, 'Sonarr and Radarr hear of each title folder that moved whole as one change.');
    }

    /**
     * A run whose plan is read in pages holds a page of it, whatever its size: the lookups of every
     * file in the order the run works them and the end of the run take the same memory for a plan of
     * 60,000 entries as for one of 10,000.
     */
    public function testARunWhosePlanIsReadInPagesHoldsAPageOfIt(): void
    {
        $small = $this->memoryOfARunInPages(10_000);
        $large = $this->memoryOfARunInPages(60_000);

        self::assertLessThan(1024 * 1024, $large - $small, sprintf('The run held %d KB for 10,000 entries and %d KB for 60,000, which grows with its plan.', intdiv($small, 1024), intdiv($large, 1024)));
    }

    /** The largest memory a run in pages adds while it looks up every file of a plan of `$count` entries and ends. */
    private function memoryOfARunInPages(int $count): int
    {
        $source = PathNormalizer::normalize($this->tmp . '/library');
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $path = sprintf('%s/Series %03d (2001)/Season %02d/Series %03d (2001) - S%02dE%02d - An Episode Title Here.mkv', $source, intdiv($i, 250), intdiv($i % 250, 25) + 1, intdiv($i, 250), intdiv($i % 250, 25) + 1, $i % 25 + 1);
            $entries[] = ['media_file_id' => $i + 1, 'path' => $path, 'new_path' => str_replace('/library/', '/moved/', $path)];
        }
        $this->registry = new TaskPlanRegistry();
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => $this->tmp . '/moved', 'entries' => $entries, 'prune_roots' => [$source]], 2_000);
        $paths = array_column($entries, 'path');
        sort($paths, SORT_STRING);
        unset($entries);
        $task = $this->task();
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        foreach ($paths as $path) {
            self::assertNotNull($this->registry->entryForPath($path));
        }
        $task->afterRun();

        $grew = memory_get_peak_usage() - $before;
        $db->close();

        return $grew;
    }

    /**
     * The end of a run whose plan is read in pages gives the changes of a move that left its folders
     * in part, one change for each file, a page at a time, so the media managers and the media servers
     * are told of them while the run holds a page, for 2,500 changed files as for 300.
     */
    public function testTheEndOfARunWhosePlanIsReadInPagesGivesTheChangesOfFilesAPageAtATime(): void
    {
        $small = $this->peakWhileTheEndGivesItsChanges(300);
        $large = $this->peakWhileTheEndGivesItsChanges(2_500);

        self::assertSame(300, $small['changes']);
        self::assertSame(2_500, $large['changes']);
        self::assertLessThanOrEqual(100, $large['largestPage'], 'Each page of changes holds at most a page of the plan.');
        self::assertLessThan(512 * 1024, $large['peak'] - $small['peak'], sprintf('The end of the run held %d KB for 300 changed files and %d KB for 2,500.', intdiv($small['peak'], 1024), intdiv($large['peak'], 1024)));
    }

    /**
     * The changes the end of a run gives answer from the run's plan whether a file in a title folder came
     * with the move, so the media servers tell a folder the move made from one that held files before.
     */
    public function testTheChangesOfARunInPagesSayWhichFilesCameWithTheMove(): void
    {
        $source = PathNormalizer::normalize($this->tmp . '/library');
        $moved = PathNormalizer::normalize($this->tmp . '/moved');
        $entries = [];
        foreach (['S01E01', 'S01E02', 'S01E03', 'S01E04'] as $i => $episode) {
            $relative = '/Show (2001)/Season 01/Show - ' . $episode . '.mkv';
            $entries[] = ['media_file_id' => $i + 1, 'path' => $source . $relative, 'new_path' => $moved . $relative];
            @mkdir(dirname($moved . $relative), 0777, true);
            file_put_contents($moved . $relative, 'v');
        }
        $there = $moved . '/Show (2001)/Season 01/Show - S01E09.mkv';
        file_put_contents($there, 'v');
        $notMoved = $moved . '/Show (2001)/Season 01/Show - S01E03.mkv';
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => $moved, 'ask_connections_to_rescan' => true, 'entries' => $entries], 2);
        unlink($notMoved);
        $answers = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function (PathChanges $changes) use (&$answers, $moved, $there, $notMoved): void {
            $title = $moved . '/Show (2001)';
            $answers = [
                'moved' => $changes->brought($title . '/Season 01/Show - S01E02.mkv', $title),
                // The folder's files fall on two pages of two, and the plan answers for a file of the second.
                'moved on the second page' => $changes->brought($title . '/Season 01/Show - S01E04.mkv', $title),
                'there before' => $changes->brought($there, $title),
                'not moved' => $changes->brought($notMoved, $title),
                'folders' => count(array_filter($changes->changedFolders(), static fn(string $folder): bool => str_ends_with($folder, '/moved/Show (2001)/Season 01'))),
            ];
        });

        $this->task(broadcaster: $broadcaster)->afterRun();
        $db->close();

        self::assertSame(['moved' => true, 'moved on the second page' => true, 'there before' => false, 'not moved' => false, 'folders' => 1], $answers);
    }

    /**
     * Moves `$count` files that a run read in pages, 100 at a time, as files moved one by one rather than
     * in whole folders, and reads what the end of the run gives the broadcaster as a media manager reads it.
     *
     * @return array{changes: int, largestPage: int, peak: int}
     */
    private function peakWhileTheEndGivesItsChanges(int $count): array
    {
        $source = PathNormalizer::normalize($this->tmp . '/library-' . $count);
        $moved = PathNormalizer::normalize($this->tmp . '/moved-' . $count);
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $relative = sprintf('/Series %02d (2001)/Season 01/Series %02d (2001) - S01E%03d - An Episode Title Here.mkv', $i % 25, $i % 25, intdiv($i, 25) + 1);
            $entries[] = ['media_file_id' => $i + 1, 'path' => $source . $relative, 'new_path' => $moved . $relative];
            @mkdir(dirname($moved . $relative), 0777, true);
            file_put_contents($moved . $relative, 'v');
        }
        $this->registry = new TaskPlanRegistry();
        $db = $this->seedInPages(['version' => 1, 'destination_dir' => $moved, 'ask_connections_to_rescan' => true, 'entries' => $entries], 100);
        unset($entries);
        $told = ['changes' => 0, 'largestPage' => 0, 'peak' => 0];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function (PathChanges $changes) use (&$told): void {
            foreach ($changes->pages() as $page) {
                $told['changes'] += count($page);
                $told['largestPage'] = max($told['largestPage'], count($page));
            }
            $told['peak'] = memory_get_peak_usage();
        });
        $task = $this->task(broadcaster: $broadcaster);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $task->afterRun();

        $db->close();
        $told['peak'] -= $before;

        return $told;
    }

    public function testCompletedFolderMoveUpdatesServarrAsOneTitlePathChange(): void
    {
        $first = $this->makeFile('show/Season 01/ep1.mkv');
        $second = $this->makeFile('show/Season 01/ep2.mkv');
        $sourceFolder = $this->tmp . '/show';
        $destinationParent = $this->tmp . '/moved';
        $destinationFolder = $destinationParent . '/show';
        $firstDestination = $destinationFolder . '/Season 01' . '/ep1.mkv';
        $secondDestination = $destinationFolder . '/Season 01' . '/ep2.mkv';

        $planResult = MovePlan::fromArray([
            'version'              => 1,
            'destination_dir'      => $destinationParent,
            'ask_connections_to_rescan' => true,
            'entries'              => [
                ['media_file_id' => 1, 'path' => $first, 'new_path' => $firstDestination],
                ['media_file_id' => 2, 'path' => $second, 'new_path' => $secondDestination],
            ],
            'prune_roots'     => [$sourceFolder],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [
            $first  => $plan->entries()[0],
            $second => $plan->entries()[1],
        ]);

        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())
            ->method('syncTitleFolderPath')
            ->with(PathNormalizer::normalize($sourceFolder), PathNormalizer::normalize($destinationFolder), true)
            ->willReturn(true);
        $servarrProcessor->expects(self::never())->method('rescan');

        $task = $this->task(servarrProcessor: $servarrProcessor);
        self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
        self::assertTrue($task->processItem($this->taskRunFile($second))->isSuccess());

        $task->afterRun();
    }

    /**
     * A run writes down each file's move, each subtitle that followed it, each folder it made, and
     * each folder it moved whole, so its Undo puts every file back and removes only the folders the
     * run made. A subtitle goes into the list before the file it follows, in the same write, and a folder
     * that was there already is not written down as made.
     */
    public function testTheRunWritesDownItsMovesTheFoldersItMadeAndTheFoldersItMovedWhole(): void
    {
        $first = PathNormalizer::normalize($this->makeFile('KIDS/show/Season 01/ep1.mkv'));
        $subtitle = PathNormalizer::normalize($this->makeFile('KIDS/show/Season 01/ep1.en.srt'));
        $second = PathNormalizer::normalize($this->makeFile('KIDS/show/Season 01/ep2.mkv'));
        mkdir($this->tmp . '/Adults');
        $root = PathNormalizer::normalize($this->tmp);
        $plan = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => $root . '/Adults',
            'entries'         => [
                ['media_file_id' => 1, 'path' => $first, 'new_path' => $root . '/Adults/show/Season 01/ep1.mkv'],
                ['media_file_id' => 2, 'path' => $second, 'new_path' => $root . '/Adults/show/Season 01/ep2.mkv'],
            ],
            'prune_roots'     => [$root . '/KIDS/show'],
        ])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$first => $plan->entries()[0], $second => $plan->entries()[1]]);
        $appended = [];
        $task = $this->task();

        $this->runBatch($task, [$first, $second], $appended);
        $task->afterRun();

        self::assertSame([
            [\App\Tasks\User\Rename\RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $subtitle, 'new_path' => $root . '/Adults/show/Season 01/ep1.en.srt', \App\Tasks\User\Rename\RenameMoveList::SIDECAR_OF_KEY => $root . '/Adults/show/Season 01/ep1.mkv']],
            [\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $first, 'new_path' => $root . '/Adults/show/Season 01/ep1.mkv']],
            [\App\Tasks\User\Rename\RenameMoveList::MADE_FOLDERS_KEY, ['path' => $root . '/Adults/show']],
            [\App\Tasks\User\Rename\RenameMoveList::MADE_FOLDERS_KEY, ['path' => $root . '/Adults/show/Season 01']],
            [\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $second, 'new_path' => $root . '/Adults/show/Season 01/ep2.mkv']],
            [\App\Tasks\User\Rename\RenameMoveList::MOVED_FOLDERS_KEY, ['old_path' => $root . '/KIDS/show', 'new_path' => $root . '/Adults/show']],
        ], array_map(static fn(array $append): array => [$append[1], $append[2]], $appended));
    }

    /**
     * The Undo of a run moves each file back, says so in its report, moves the folder the run moved
     * whole back whole, so Sonarr follows it back, and removes only the folders the run made once
     * they are empty. A folder the run found there stays, though the Undo leaves it empty.
     */
    public function testAnUndoMovesTheFilesBackAndRemovesOnlyTheFoldersTheRunMade(): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $moved = PathNormalizer::normalize($this->makeFile('Adults/show/Season 01/ep1.mkv'));
        mkdir($this->tmp . '/Adults/show/Extras');
        mkdir($this->tmp . '/KIDS');
        $plan = MovePlan::fromArray([
            'version'                   => 1,
            'destination_dir'           => $root . '/KIDS/show/Season 01',
            'ask_connections_to_rescan' => true,
            'take_sidecars'             => true,
            'entries'                   => [['media_file_id' => 1, 'path' => $moved, 'new_path' => $root . '/KIDS/show/Season 01/ep1.mkv']],
            'prune_roots'               => [$root . '/Adults/show'],
            'undo_of'                   => 8,
            'made_folders'              => [$root . '/Adults/show/Season 01'],
        ])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$moved => $plan->entries()[0]]);
        $servarrProcessor = $this->createMock(ServarrProcessor::class);
        $servarrProcessor->expects(self::once())->method('syncTitleFolderPath')->with($root . '/Adults/show', $root . '/KIDS/show', true)->willReturn(true);
        $task = $this->task(servarrProcessor: $servarrProcessor, configuredLibraries: []);

        $result = $task->processItem($this->taskRunFile($moved));
        $task->afterRun();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('Moved back to KIDS/show/Season 01', $outcome->report?->summary);
        self::assertFileExists($root . '/KIDS/show/Season 01/ep1.mkv');
        self::assertDirectoryDoesNotExist($root . '/Adults/show/Season 01', 'The run made it.');
        self::assertDirectoryExists($root . '/Adults/show/Extras', 'The run did not make it.');
        self::assertDirectoryExists($root . '/Adults/show', 'The run did not make it.');
    }

    /**
     * A run of a plan knows where each file goes before it works on it, so a batch writes the moves of its
     * files down together before the first of them moves, and each file's own step writes nothing more. A
     * file whose place is taken is left to its own step, which skips it.
     */
    public function testABatchWritesTheMovesOfItsFilesDownBeforeTheFirstOfThemMoves(): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $one = PathNormalizer::normalize($this->makeFile('show/Season 01/ep1.mkv'));
        $two = PathNormalizer::normalize($this->makeFile('show/Season 01/ep2.mkv'));
        $taken = PathNormalizer::normalize($this->makeFile('show/Season 01/ep3.mkv'));
        mkdir($root . '/kids/show/Season 01', 0777, true);
        file_put_contents($root . '/kids/show/Season 01/ep3.mkv', 'there already');
        $entries = [];
        foreach ([$one, $two, $taken] as $number => $path) {
            $entries[] = ['media_file_id' => $number + 1, 'path' => $path, 'new_path' => $root . '/kids/show/Season 01/' . basename($path)];
        }
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => $root . '/kids', 'entries' => $entries])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, array_combine([$one, $two, $taken], $plan->entries()));
        $task = $this->task();
        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ static function (int $jobId, string $group, string $list, array $item) use (&$appended): Result {
            $appended[] = [$group, $list, $item];

            return Result::success();
        });

        self::assertTrue($task->writeMovesAhead([$one, $two, $taken], new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7))->isSuccess());
        $ahead = array_values(array_filter($appended, static fn(array $append): bool => $append[1] === \App\Tasks\User\Rename\RenameMoveList::LIST_KEY));
        self::assertSame([[$one, $root . '/kids/show/Season 01/ep1.mkv'], [$two, $root . '/kids/show/Season 01/ep2.mkv']], array_map(static fn(array $append): array => [$append[2]['old_path'], $append[2]['new_path']], $ahead));

        $later = [];
        $this->runBatch($task, [$one, $two], $later);

        self::assertFileExists($root . '/kids/show/Season 01/ep1.mkv');
        self::assertFileExists($root . '/kids/show/Season 01/ep2.mkv');
        self::assertSame([], array_filter($later, static fn(array $append): bool => $append[1] === \App\Tasks\User\Rename\RenameMoveList::LIST_KEY), 'each file writes nothing more');
    }

    /**
     * A run killed before its batch is written down, between that write and the first move, at every move of
     * the batch, and after it, leaves on the disk an Undo list in which every video and subtitle that moved has
     * its move, and every move of a file that did not move is one Undo Move reads as never made and moves
     * nothing for. What Sonarr and Radarr record for each video that moved was written down before it moved,
     * and a subtitle that has not followed its moved video yet is written down for the next start to move.
     * The list on the disk is every write up to the last synced one, because a kill loses what was not synced.
     */
    /** @return iterable<string, array{bool}> */
    public static function wholeOrInPages(): iterable
    {
        yield 'a plan held whole' => [false];
        yield 'a plan read in pages of two entries' => [true];
    }

    #[DataProvider('wholeOrInPages')]
    public function testARunKilledAtEachPointOfItsBatchLeavesUndoKnowingOnlyTheFilesThatMoved(bool $inPages): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $destination = $root . '/kids/show/Season 01';
        $videos = [];
        $moves = [];
        foreach ([1, 2, 3] as $number) {
            $video = PathNormalizer::normalize($this->makeFile("show/Season 01/ep$number.mkv"));
            $subtitle = PathNormalizer::normalize($this->makeFile("show/Season 01/ep$number.en.srt"));
            $videos[] = $video;
            $moves[$video] = "$destination/ep$number.mkv";
            $moves[$subtitle] = "$destination/ep$number.en.srt";
        }
        $entries = array_map(static fn(string $video, int $index): array => ['media_file_id' => $index + 1, 'path' => $video, 'new_path' => $moves[$video]], $videos, array_keys($videos));
        $raw = ['version' => 1, 'destination_dir' => $destination, 'take_sidecars' => true, 'entries' => $entries];
        $db = null;
        if ($inPages) {
            $db = $this->seedInPages($raw, 2);
        } else {
            $plan = MovePlan::fromArray($raw)->getValue();
            self::assertInstanceOf(MovePlan::class, $plan);
            $this->registry->initialize($plan, array_combine($videos, $plan->entries()));
        }
        $owed = new \Tests\Support\Library\OwedSidecarMovesFactory();
        $this->fileRecords = new RecordingFileRecords();

        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ static function (int $jobId, string $group, string $list, array $item, bool $isSynced = false) use (&$appended): Result {
            $appended[] = [$list, $item, $isSynced];

            return Result::success();
        });
        $results->method('groupListItemsStartingWith')->willReturnCallback(static function (string $group, string $list, string $field, string $prefix) use (&$appended): Result {
            $rows = [];
            foreach ($appended as $index => [$of, $item]) {
                if ($of === $list && ($item[$field] ?? '') === $prefix) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item, 'since' => null];
                }
            }

            return Result::successWithArray($rows);
        });
        $results->method('rewriteGroupListItem')->willReturnCallback(static function (int $jobId, string $group, string $list, int $position) use (&$appended): Result {
            unset($appended[$position]);

            return Result::successWithInt(1);
        });
        $recorder = new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);

        $killedHere = function (string $point) use (&$appended, $moves, $videos, $owed): void {
            // What a kill leaves of the list: every write up to the last synced one.
            $onDisk = [];
            $pending = [];
            foreach ($appended as [$list, $item, $isSynced]) {
                if ($list !== \App\Tasks\User\Rename\RenameMoveList::LIST_KEY) {
                    continue;
                }
                $pending[] = [\App\Core\Utils\Cast::toString($item['old_path'] ?? ''), \App\Core\Utils\Cast::toString($item['new_path'] ?? '')];
                if ($isSynced) {
                    array_push($onDisk, ...$pending);
                    $pending = [];
                }
            }
            clearstatcache();
            foreach ($moves as $old => $new) {
                if (!file_exists($old)) {
                    self::assertContains([$old, $new], $onDisk, basename($old) . ' moved and Undo knows it, killed ' . $point);
                }
            }
            foreach ($onDisk as [$old, $new]) {
                $made = !file_exists($old) && file_exists($new);
                self::assertTrue($made || \App\Tasks\User\Rename\MoveBackPlan::neverHappened($old, $new), 'Undo moves nothing for ' . basename($old) . ', which did not move, killed ' . $point);
            }
            $kept = array_merge(...array_map(static fn(array $call): array => array_keys($call['moves']), $this->fileRecords()->kept), ...[[]]);
            foreach ($videos as $video) {
                if (!file_exists($video)) {
                    self::assertContains($video, $kept, 'what Sonarr records for ' . basename($video) . ' was written down before it moved, killed ' . $point);
                    $subtitle = substr($video, 0, -4) . '.en.srt';
                    if (file_exists($subtitle)) {
                        self::assertGreaterThan(0, $owed->count(), basename($subtitle) . ' is written down for the next start to move after its video, killed ' . $point);
                    }
                }
            }
        };
        $points = 0;
        $transfer = FileTransferFactory::recordingMoves(static function (string $source) use ($killedHere, &$points): void {
            $killedHere('before ' . basename($source) . ' moved');
            $points++;
        });
        $task = $this->task(transfer: $transfer, owedSidecars: $owed->repository);

        $killedHere('before the batch was written down');
        self::assertTrue($task->writeMovesAhead($videos, $recorder)->isSuccess());
        $killedHere('between the batch\'s write and its first move');
        $files = array_map(static function (string $path): TaskRunFile {
            $file = new TaskRunFile($path);
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);

            return $file;
        }, $videos);
        $batch = new \App\Tasks\Batch\Models\BatchContext($files);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);
        $killedHere('after the batch');
        $task->settleMovesAhead();
        $killedHere('after the batch was settled');

        self::assertSame(6, $points, 'each video and each subtitle moved once, and each move was a point to kill the run at');
        foreach ($moves as $old => $new) {
            self::assertFileExists($new);
        }
        $db?->close();
    }

    /**
     * @param list<string> $paths
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $appended What the run wrote down, by group, list, and item.
     */
    private function runBatch(MoveFiles $task, array $paths, array &$appended): void
    {
        $files = array_map(static function (string $path): TaskRunFile {
            $file = new TaskRunFile($path);
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);

            return $file;
        }, $paths);
        $batch = new \App\Tasks\Batch\Models\BatchContext($files);
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$appended): Result {
            $appended[] = [$group, $list, $item];

            return Result::success();
        });
        $batch->setResultRecorder(new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));
        $task->processBatch($batch);
    }

    public function testThePlexmatchOfAWholeSeriesIsInItsNewFolderBeforeTheFirstVideoAndGoneBeforePlexIsTold(): void
    {
        $first = $this->makeFile('show/Season 01/ep1.mkv');
        $second = $this->makeFile('show/Season 01/ep2.mkv');
        $old = PathNormalizer::normalize($this->tmp . '/show');
        $new = PathNormalizer::normalize($this->tmp . '/moved/show');
        file_put_contents($old . '/.plexmatch', 'lines');
        $this->seedLinkRename($this->tmp . '/show', $this->tmp . '/moved/show', ['Season 01/ep1.mkv', 'Season 01/ep2.mkv'], update: true);
        $order = [];
        $move = new PlexmatchFolderMove($old, $new, false);
        $carry = $this->createMock(PlexmatchCarry::class);
        $carry->method('recordFolders')->willReturn([$old]);
        $carry->expects(self::once())->method('planWithin')->willReturnCallback(static function (array $moves, array $links) use (&$order, $move, $old): array {
            $order[] = [count($moves), $links];

            return [$old => $move];
        });
        $carry->expects(self::once())->method('begin')->with($move)->willReturnCallback(static function () use (&$order, $new): Result {
            $order[] = ['begin', is_file($new . '/Season 01/ep1.mkv')];

            return Result::successWithArray([$new]);
        });
        $carry->expects(self::once())->method('finish')->willReturnCallback(static function (PlexmatchFolderMove $of, array $moved, array $made) use (&$order, $new): void {
            $order[] = ['finish', count($moved), $made, is_file($new . '/Season 01/ep2.mkv'), is_dir($of->from)];
            unlink($of->from . '/.plexmatch');
        });
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('beforeTitleFolderMove')->willReturn(TitleMoveWatch::none());
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function () use (&$order, $old): void {
            $order[] = ['told', is_dir($old)];
        });
        $task = $this->task(broadcaster: $broadcaster, carry: $carry);

        self::assertTrue($task->processItem($this->taskRunFile($this->tmp . '/show/Season 01/ep1.mkv'))->isSuccess());
        self::assertTrue($task->processItem($this->taskRunFile($this->tmp . '/show/Season 01/ep2.mkv'))->isSuccess());
        $task->afterRun();

        self::assertSame([[2, []], ['begin', false], ['finish', 2, [$new], true, true], ['told', false]], $order);
    }

    public function testAVideoStaysWhereThePlexmatchCouldNotBePutInTheNewFolder(): void
    {
        $file = $this->makeFile('show/ep1.mkv');
        $this->seedLinkRename($this->tmp . '/show', $this->tmp . '/moved/show', ['ep1.mkv']);
        $old = PathNormalizer::normalize($this->tmp . '/show');
        $carry = self::createStub(PlexmatchCarry::class);
        $carry->method('recordFolders')->willReturn([$old]);
        $carry->method('planWithin')->willReturn([$old => new PlexmatchFolderMove($old, $old . ' 2', false)]);
        $carry->method('begin')->willReturn(Result::fileSystemFailure('read only'));

        $result = $this->task(carry: $carry)->processItem($this->taskRunFile($this->tmp . '/show/ep1.mkv'));

        self::assertTrue($result->isFailure());
        self::assertSame(['The .plexmatch of the series could not be put in its new folder', 'read only'], [$result->getMessage(), $result->getCause()?->getMessage()]);
        self::assertFileExists($file);
    }

    public function testUntrackedLeftoverKeepsSourceFolder(): void
    {
        // The tracked media file is in the plan; a cover.jpg (untracked) is not.
        $src = $this->makeFile('show/ep.mkv');
        $this->makeFile('show/cover.jpg'); // untracked leftover
        $newPath = $this->tmp . '/dest' . '/show' . '/ep.mkv';
        $sourceFolder = $this->tmp . '/show';

        $planResult = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => $this->tmp . '/dest',
            'entries'         => [['media_file_id' => 1, 'path' => $src, 'new_path' => $newPath]],
            'prune_roots'     => [$sourceFolder],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0]]);

        $task = $this->task();
        self::assertTrue($task->processItem($this->taskRunFile($src))->isSuccess());
        $task->afterRun();

        // The tracked file moved; the untracked cover and its source folder remain.
        self::assertFileExists($newPath);
        self::assertDirectoryExists($sourceFolder);
        self::assertFileExists($sourceFolder . '/cover.jpg');
    }

    /** The leftover warning comes once, after the run, and counts only files the plan does not move. */
    public function testLeftoverWarningComesOnceAndCountsOnlyUntrackedFiles(): void
    {
        $first = $this->makeFile('show/ep1.mkv');
        $second = $this->makeFile('show/ep2.mkv');
        $this->makeFile('show/cover.jpg');
        $sourceFolder = $this->tmp . '/show';
        $dest = $this->tmp . '/dest' . '/show' . DIRECTORY_SEPARATOR;

        $plan = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => $this->tmp . '/dest',
            'entries'         => [
                ['media_file_id' => 1, 'path' => $first, 'new_path' => $dest . 'ep1.mkv'],
                ['media_file_id' => 2, 'path' => $second, 'new_path' => $dest . 'ep2.mkv'],
            ],
            'prune_roots'     => [$sourceFolder],
        ])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$first => $plan->entries()[0], $second => $plan->entries()[1]]);

        $logger = new SpyLogger();
        $task = $this->task(logger: $logger);
        self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
        self::assertSame(0, count($logger->messagesAt(LogLevel::Warning)), 'no warning while tracked files are still to move');
        self::assertTrue($task->processItem($this->taskRunFile($second))->isSuccess());
        $task->afterRun();

        self::assertSame([
            'Source folder not fully cleared: ' . $sourceFolder . ' still holds 1 untracked file '
            . '(covers/.nfo/samples are not part of a tracked-file move). Move or remove it manually.',
        ], $logger->messagesAt(LogLevel::Warning));
    }

    public function testDryRunDoesNotMove(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $destDir = $this->tmp . '/dest';
        $this->seed($destDir, $src);

        $result = $this->task(true)->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('Would move to dest', $result->getValue()->report?->summary);
        self::assertSame('content', file_get_contents($src));
        self::assertDirectoryDoesNotExist($destDir);
    }

    /**
     * A move to another drive is a copy, so it asks the destination's disk for the room of the
     * video and the margin a video keeps first, as every output asks, and a disk one byte short
     * keeps the video where it is.
     */
    public function testAMoveToAnotherDriveWithoutRoomKeepsTheVideo(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $result = $this->task(transfer: FileTransferFactory::crossDeviceWithFreeSpace((float) (filesize($src) + SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES - 1)))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('a.mkv, about 7 B, was not written.', (string) $result->getCause()?->getMessage());
        self::assertSame(['content', false], [file_get_contents($src), file_exists($dest . '/a.mkv')]);
    }

    /**
     * The subtitle that follows the video to another drive asks for its room with the video, so a
     * disk with room for the video alone moves neither, and the refusal counts both.
     */
    public function testAMoveToAnotherDriveCountsTheSubtitleThatFollowsTheVideo(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $subtitle = $this->makeFile('src/a.en.srt');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $result = $this->task(transfer: FileTransferFactory::crossDeviceWithFreeSpace((float) (filesize($src) + SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES)))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('a.mkv and of the file that goes with it, about 14 B, was not written.', (string) $result->getCause()?->getMessage());
        self::assertSame([true, true, false, false], [file_exists($src), file_exists($subtitle), file_exists($dest . '/a.mkv'), file_exists($dest . '/a.en.srt')]);
    }

    /** A cross-device move preserves bytes and modification time before removing the source. */
    public function testCrossDeviceMovePreservesTheFile(): void
    {
        $src = $this->makeFile('src/a.mkv');
        touch($src, 1700000000);
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);
        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));
        clearstatcache();

        self::assertSame([true, false, 'content', 1700000000], [
            $result->isSuccess(), file_exists($src), file_get_contents($dest . '/a.mkv'), filemtime($dest . '/a.mkv'),
        ]);
    }

    /** A failed transfer preserves the source and publishes no destination. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTransfers')]
    public function testRefusedMovePreservesTheSource(string $mode): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest';
        mkdir($dest);
        $this->seed($dest, $src);
        $transfer = $mode === 'read-only' ? FileTransferFactory::readOnlyUnder($dest) : FileTransferFactory::crossDevice(true);
        $result = $this->task(transfer: $transfer)->processItem($this->taskRunFile($src));

        self::assertSame([true, 'content', false], [$result->isFileSystemFailure(), file_get_contents($src), file_exists($dest . '/a.mkv')]);
    }

    /** @return array<string, array{string}> */
    public static function refusedTransfers(): array
    {
        return ['destination refuses writes' => ['read-only'], 'cross-device stream fails' => ['stream']];
    }

    /** A claim held by another run preserves the source and leaves the destination absent. */
    public function testAnotherRunsClaimStopsTheMove(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest';
        mkdir($dest);
        $this->seed($dest, $src);
        $task = $this->task();
        $file = $this->taskRunFile($src);
        $this->denyMutation($task, $file);
        $result = $task->processItem($file);

        self::assertSame([true, 'content', false], [$result->isRuntimeFailure(), file_get_contents($src), file_exists($dest . '/a.mkv')]);
    }

    /**
     * A file whose claim is refused leaves no folder made for it, as a refused move leaves none, so
     * the next file of the run that goes there makes the folder and writes it down for Undo.
     */
    public function testAFileRefusedAtItsClaimLeavesNoFolderMadeForIt(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest/Made';
        $this->seed($dest, $src);
        $task = $this->task();
        $file = $this->taskRunFile($src);
        $this->denyMutation($task, $file);
        $result = $task->processItem($file);

        self::assertSame([true, true, false], [$result->isRuntimeFailure(), is_file($src), is_dir($this->tmp . '/dest')]);
    }

    public function testAVideosSidecarsMoveWithIt(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $this->makeFile('src/Movie (2020).en.srt');
        $this->makeFile('src/Movie (2020)-poster.jpg');
        $this->makeFile('src/Movie (2020) 2.mkv');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $outcome = $this->runTask($src);

        self::assertFileExists($dest . '/Movie (2020).en.srt');
        self::assertFileExists($dest . '/Movie (2020)-poster.jpg');
        self::assertFileDoesNotExist($this->tmp . '/src/Movie (2020).en.srt');
        self::assertFileExists($this->tmp . '/src/Movie (2020) 2.mkv');
        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary, OutputKind::MoveAuxiliary], array_column($outcome->outputs, 'kind'));
        self::assertSame(PathNormalizer::normalize($this->tmp . '/src/Movie (2020).en.srt'), PathNormalizer::normalize((string) $outcome->outputs[2]->fromPath));
    }

    /**
     * The video's `.trickplay` folder and its folder in `Subs` go with it to a folder on the same
     * drive, as Rename Files to Episode Order takes them along. Before, they stayed in the folder the
     * video left.
     */
    public function testAVideosOwnFoldersMoveWithIt(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $this->makeFile('src/Movie (2020).trickplay/320 - 10x10/0.jpg');
        $this->makeFile('src/Subs/Movie (2020)/2_English.srt');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $this->runTask($src);

        self::assertFileExists($dest . '/Movie (2020).trickplay/320 - 10x10/0.jpg');
        self::assertFileExists($dest . '/Subs/Movie (2020)/2_English.srt');
        self::assertDirectoryDoesNotExist($this->tmp . '/src/Movie (2020).trickplay');
        self::assertDirectoryDoesNotExist($this->tmp . '/src/Subs/Movie (2020)');
    }

    /** A folder is only ever renamed, so on a move to another drive the folders stay and the video and its files go. */
    public function testAVideosOwnFoldersStayOnAMoveToAnotherDrive(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $this->makeFile('src/Movie (2020).en.srt');
        $this->makeFile('src/Movie (2020).trickplay/320 - 10x10/0.jpg');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $result = $this->task(transfer: FileTransferFactory::crossDevice())->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertFileExists($dest . '/Movie (2020).en.srt');
        self::assertFileExists($this->tmp . '/src/Movie (2020).trickplay/320 - 10x10/0.jpg');
        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary], array_column($outcome->outputs, 'kind'));
    }

    /** The claim holds every sidecar the move takes, so no other run changes one while it moves, and lets them all go after. */
    public function testTheClaimHoldsEverySidecarTheMoveTakes(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $this->makeFile('src/Movie (2020).en.srt');
        $this->makeFile('src/Movie (2020)-poster.jpg');
        $this->makeFile('src/Movie (2020) 2.mkv');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);
        $claimed = [];
        $released = [];
        $queue = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed = $along;

            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$released): Result {
            $released = $along;

            return Result::successWithInt(1);
        });
        $task = $this->task();
        $file = $this->taskRunFile($src);
        $batch = new \App\Tasks\Batch\Models\BatchContext([$file]);
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim(
            $queue,
            FileTransferFactory::silentLogger(),
            84,
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        ));
        $task->processBatch($batch);

        $sidecars = [PathNormalizer::normalize($this->tmp . '/src/Movie (2020)-poster.jpg'), PathNormalizer::normalize($this->tmp . '/src/Movie (2020).en.srt')];
        $normalized = array_map(static fn(mixed $path): string => PathNormalizer::normalize(is_string($path) ? $path : ''), $claimed);
        sort($normalized);
        self::assertSame($sidecars, $normalized);
        self::assertSame($claimed, $released);
        self::assertFileExists($dest . '/Movie (2020).en.srt');
    }

    public function testASidecarThePlanMovesItselfIsMovedOnce(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $srt = $this->makeFile('src/a.en.srt');
        $dest = $this->tmp . '/dest';
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => $dest, 'entries' => [['media_file_id' => 1, 'path' => $src], ['media_file_id' => 2, 'path' => $srt]]])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0], $srt => $plan->entries()[1]]);

        $outcome = $this->runTask($src);

        self::assertSame([OutputKind::Move], array_column($outcome->outputs, 'kind'));
        self::assertFileExists($srt);
    }

    public function testAPlanCanLeaveTheSidecars(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $srt = $this->makeFile('src/a.en.srt');
        $dest = $this->tmp . '/dest';
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => $dest, 'take_sidecars' => false, 'entries' => [['media_file_id' => 1, 'path' => $src]]])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0]]);

        $outcome = $this->runTask($src);

        self::assertSame([OutputKind::Move], array_column($outcome->outputs, 'kind'));
        self::assertFileExists($srt);
    }

    public function testASidecarWhoseNameIsTakenStays(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $srt = $this->makeFile('src/a.en.srt');
        $this->makeFile('dest/a.en.srt');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);

        $outcome = $this->runTask($src);

        self::assertSame([OutputKind::Move], array_column($outcome->outputs, 'kind'));
        self::assertFileExists($srt);
    }

    /**
     * A read-only subtitle beside a writable video keeps the video where it is on a move to
     * another drive on Windows, because Windows does not delete the subtitle after its copy, and
     * the video would arrive without it. Nothing of the group is copied, and the failure is the
     * subtitle's sentence.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testAReadOnlySidecarKeepsItsVideoWhereItIsOnAMoveToAnotherDrive(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $srt = $this->makeFile('src/Movie (2020).en.srt');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);
        chmod($srt, 0444);
        $chunks = 0;
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use (&$chunks): int|false {
            $chunks++;

            return fwrite($handle, $chunk);
        });

        try {
            $result = $this->task(transfer: $transfer)->processItem($this->taskRunFile($src));
        } finally {
            chmod($srt, 0666);
        }

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(PathNormalizer::normalize($srt) . ' has the read-only attribute', $this->causeChain($result));
        self::assertSame(0, $chunks, 'no byte of the group was copied');
        self::assertSame(['content', 'content'], [file_get_contents($src), file_get_contents($srt)]);
        self::assertDirectoryDoesNotExist($dest);
    }

    /**
     * A plan that names the video and its read-only subtitle both refuses each of them, in
     * either order, so neither moves without the other.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testAReadOnlySidecarThePlanNamesKeepsItsVideoToo(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $srt = $this->makeFile('src/a.en.srt');
        $other = $this->makeFile('src/b.mkv');
        $dest = $this->tmp . '/dest';
        $plan = MovePlan::fromArray(['version' => 1, 'destination_dir' => $dest, 'entries' => [
            ['media_file_id' => 1, 'path' => $src], ['media_file_id' => 2, 'path' => $srt], ['media_file_id' => 3, 'path' => $other],
        ]])->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0], $srt => $plan->entries()[1], $other => $plan->entries()[2]]);
        chmod($srt, 0444);
        $task = $this->task(transfer: FileTransferFactory::crossDevice());

        try {
            $video = $task->processItem($this->taskRunFile($src));
            $subtitle = $task->processItem($this->taskRunFile($srt));
            $unrelated = $task->processItem($this->taskRunFile($other));
        } finally {
            chmod($srt, 0666);
        }

        self::assertSame([true, true, true], [$video->isFailure(), $subtitle->isFailure(), $unrelated->isSuccess()]);
        self::assertStringContainsString($srt . ' has the read-only attribute', $this->causeChain($video));
        self::assertSame([true, true, false, true], [is_file($src), is_file($srt), is_file($other), is_file($dest . '/b.mkv')]);
    }

    /** On one drive a move is a rename, which Windows allows for a read-only file, so the group moves. */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testAReadOnlySidecarMovesWithItsVideoOnTheSameDrive(): void
    {
        $src = $this->makeFile('src/Movie (2020).mkv');
        $srt = $this->makeFile('src/Movie (2020).en.srt');
        $dest = $this->tmp . '/dest';
        $this->seed($dest, $src);
        chmod($srt, 0444);

        try {
            $outcome = $this->runTask($src);
        } finally {
            foreach ([$srt, $dest . '/Movie (2020).en.srt'] as $path) {
                if (is_file($path)) {
                    chmod($path, 0666);
                }
            }
        }

        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary], array_column($outcome->outputs, 'kind'));
        self::assertFileExists($dest . '/Movie (2020).en.srt');
    }

    /**
     * Every message along a result's causes, so a test finds the sentence a person reads.
     *
     * @param Result<mixed> $result
     */
    private function causeChain(Result $result): string
    {
        $messages = [];
        for ($at = $result; $at !== null; $at = $at->getCause()) {
            $messages[] = $at->getMessage();
        }

        return implode("\n", $messages);
    }

    // helpers

    private function runTask(string $src): ProcessOutcome
    {
        $result = $this->task()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        return $outcome;
    }

    private function seed(string $destDir, string $srcPath): void
    {
        $planResult = MovePlan::fromArray([
            'version'         => 1,
            'destination_dir' => $destDir,
            'entries'         => [['media_file_id' => 1, 'path' => $srcPath]],
        ]);
        self::assertTrue($planResult->isSuccess());
        $plan = $planResult->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initialize($plan, [$srcPath => $plan->entries()[0]]);
    }


    /** Completion announces only finished moves, with each file destination intact. */
    public function testCompletionReportsMultipleFilesAndRejectsUnfinishedEntries(): void
    {
        $first = $this->makeFile('src/a.mkv');
        $second = $this->makeFile('src/b.mkv');
        $pending = $this->makeFile('src/pending.mkv');
        $missing = $this->tmp . '/src' . '/missing.mkv';
        $dest = $this->tmp . '/dest';
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => $dest,
            'ask_connections_to_rescan' => true,
            'entries' => array_map(static fn(string $path): array => ['media_file_id' => 1, 'path' => $path], [$pending, $missing, $first, $second]),
        ]);
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $entries = [];
        foreach ($plan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $this->registry->initialize($plan, $entries);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with(self::changesAre([
            ['kind' => 'file', 'oldPath' => PathNormalizer::normalize($first), 'newPath' => PathNormalizer::normalize($dest . '/a.mkv')],
            ['kind' => 'file', 'oldPath' => PathNormalizer::normalize($second), 'newPath' => PathNormalizer::normalize($dest . '/b.mkv')],
        ]), true, self::callback(static fn(\Closure $files): bool => self::changedFiles($files) === [PathNormalizer::normalize($dest . '/a.mkv'), PathNormalizer::normalize($dest . '/b.mkv')]));
        $task = $this->task(broadcaster: $broadcaster);
        self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
        self::assertTrue($task->processItem($this->taskRunFile($second))->isSuccess());

        $task->afterRun();
    }

    /**
     * The wait for a refresh pass happens once per plan, before the first batch moves a byte,
     * and what it saw reaches the Servarr sync after the run.
     */
    public function testTheTitleFolderWaitRunsOnceBeforeTheMovesAndReachesTheSync(): void
    {
        $first = $this->makeFile('show/Season 01/ep1.mkv');
        $second = $this->makeFile('show/Season 01/ep2.mkv');
        $sourceFolder = $this->tmp . '/show';
        $destination = $this->tmp . '/moved/show/Season 01';
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => $this->tmp . '/moved', 'ask_connections_to_rescan' => true,
            'entries' => [
                ['media_file_id' => 1, 'path' => $first, 'new_path' => $destination . '/ep1.mkv'],
                ['media_file_id' => 2, 'path' => $second, 'new_path' => $destination . '/ep2.mkv'],
            ],
            'prune_roots' => [$sourceFolder],
        ]);
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        $this->registry->initialize($plan, [$first => $plan->entries()[0], $second => $plan->entries()[1]]);
        $watch = new TitleMoveWatch([3 => 55]);
        $order = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('beforeTitleFolderMove')->willReturnCallback(
            static function (array $titlePaths, bool $update) use ($sourceFolder, $first, $watch, &$order): TitleMoveWatch {
                self::assertSame([$sourceFolder], $titlePaths);
                self::assertTrue($update);
                self::assertFileExists($first, 'The wait comes before any file moves.');
                $order[] = 'wait';
                return $watch;
            },
        );
        $broadcaster->expects(self::once())->method('afterMoveOrRename')
            ->with(self::anything(), true, self::anything(), $watch)
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'sync';
            });
        $task = $this->task(broadcaster: $broadcaster);
        $beforeBatch = new \ReflectionMethod($task, 'beforeBatch');

        foreach ([$first, $second] as $path) {
            $beforeBatch->invoke($task, self::createStub(\App\Tasks\Batch\Models\BatchContext::class));
            self::assertTrue($task->processItem($this->taskRunFile($path))->isSuccess());
        }
        $task->afterRun();

        self::assertSame(['wait', 'sync'], $order);
    }

    /**
     * A run that moves folders notes before its first move that it may move titles whole, and takes the
     * note back once it told Sonarr and Radarr at its end, before the media servers' requests wait for
     * their gap, so only a run stopped before it told Sonarr and Radarr is told of by StoppedMoveTitles.
     */
    public function testARunNotesItsTitleMovesBeforeTheFirstMoveAndTakesTheNoteBackAtItsEnd(): void
    {
        $first = $this->makeFile('show/Season 01/ep1.mkv');
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => $this->tmp . '/moved', 'ask_connections_to_rescan' => true,
            'entries' => [['media_file_id' => 1, 'path' => $first, 'new_path' => $this->tmp . '/moved/show/Season 01/ep1.mkv']],
            'prune_roots' => [$this->tmp . '/show'],
        ]);
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        $this->registry->initialize($plan, [$first => $plan->entries()[0]]);
        $order = [];
        $notes = $this->createMock(\App\Tasks\System\StoppedMoveTitles::class);
        $notes->expects(self::once())->method('open')->with(73)->willReturnCallback(static function () use (&$order, $first): Result {
            self::assertFileExists($first, 'The note comes before any file moves.');
            $order[] = 'open';

            return Result::successWithInt(1);
        });
        $notes->expects(self::once())->method('close')->with(73)->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'close';

            return Result::successWithInt(1);
        });
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->method('beforeTitleFolderMove')->willReturn(TitleMoveWatch::none());
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->willReturnCallback(static function (PathChanges $changes, bool $ask, \Closure $files, ?TitleMoveWatch $watch, ?\Closure $told) use (&$order): void {
            $order[] = 'media managers told';
            self::assertNotNull($told);
            $told();
            $order[] = 'media servers told';
        });
        $task = $this->task(broadcaster: $broadcaster, stoppedMoves: $notes);
        putenv('TASK_JOB_ID=73');
        try {
            (new \ReflectionMethod($task, 'beforeBatch'))->invoke($task, self::createStub(\App\Tasks\Batch\Models\BatchContext::class));
            self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
            $task->afterRun();
        } finally {
            putenv('TASK_JOB_ID');
        }

        self::assertSame(['open', 'media managers told', 'close', 'media servers told'], $order);
    }

    /** A dry run waits for nothing, because it moves nothing. */
    public function testADryRunWaitsForNoRefreshPass(): void
    {
        $src = $this->makeFile('show/ep.mkv');
        $this->seed($this->tmp . '/dest', $src);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('beforeTitleFolderMove');
        $task = $this->task(dryRun: true, broadcaster: $broadcaster);

        (new \ReflectionMethod($task, 'beforeBatch'))->invoke($task, self::createStub(\App\Tasks\Batch\Models\BatchContext::class));
    }

    /** A dry run preserves empty source folders and sends no completion notification. */
    public function testDryRunDoesNotPruneOrAnnounceExistingDestinations(): void
    {
        $root = $this->tmp . '/src';
        mkdir($root);
        $src = $root . '/a.mkv';
        $dest = $this->makeFile('dest/a.mkv');
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => dirname($dest),
            'entries' => [['media_file_id' => 1, 'path' => $src]], 'prune_roots' => [$root],
        ]);
        self::assertTrue($result->isSuccess());
        $this->registry->initialize($result->getValue(), []);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterMoveOrRename');
        $task = $this->task(dryRun: true, broadcaster: $broadcaster);

        (new \ReflectionMethod($task, 'afterBatch'))->invoke($task, self::createStub(\App\Tasks\Batch\Models\BatchContext::class));
        $task->afterRun();

        self::assertDirectoryExists($root);
        self::assertSame('content', file_get_contents($dest));
    }

    /** A blocked parent produces a filesystem failure while the source remains. */
    public function testMoveReportsABlockedDestinationDirectory(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $blocker = $this->makeFile('dest/blocker');
        $this->seed($blocker . '/nested', $src);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('content', file_get_contents($src));
        self::assertSame('content', file_get_contents($blocker));
    }


    /** Folder notifications cover complete subtrees while unrelated moves keep file-level notifications. */
    #[\PHPUnit\Framework\Attributes\DataProvider('independentMovePositions')]
    public function testFolderNotificationDoesNotHideLaterIndependentMoves(bool $independentFirst): void
    {
        $first = $this->makeFile('show/a.mkv');
        $second = $this->makeFile('show/b.mkv');
        $loose = $this->makeFile('loose.mkv');
        $newRoot = $this->tmp . '/dest' . '/show';
        $looseDest = $this->tmp . '/dest' . '/loose.mkv';
        $root = dirname($first);
        $rawEntries = [
            ['media_file_id' => 1, 'path' => $first, 'new_path' => $newRoot . '/a.mkv'],
            ['media_file_id' => 2, 'path' => $second, 'new_path' => $newRoot . '/b.mkv'],
        ];
        $independent = ['media_file_id' => 3, 'path' => $loose, 'new_path' => $looseDest];
        if ($independentFirst) {
            array_unshift($rawEntries, $independent);
        } else {
            $rawEntries[] = $independent;
        }
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => dirname($newRoot),
            'prune_roots' => [$this->tmp . '/unrelated', $root],
            'entries' => $rawEntries,
        ]);
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $entries = [];
        foreach ($plan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $this->registry->initialize($plan, $entries);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with(self::changesAre([
            ['kind' => 'folder', 'oldPath' => PathNormalizer::normalize($root), 'newPath' => PathNormalizer::normalize($newRoot)],
            ['kind' => 'file', 'oldPath' => PathNormalizer::normalize($loose), 'newPath' => PathNormalizer::normalize($looseDest)],
        ]), false);
        $task = $this->task(broadcaster: $broadcaster);
        foreach ([$first, $second, $loose] as $path) {
            self::assertTrue($task->processItem($this->taskRunFile($path))->isSuccess());
        }

        $task->afterRun();
    }

    /** @return array<string, array{bool}> */
    public static function independentMovePositions(): array
    {
        return ['before subtree' => [true], 'after subtree' => [false]];
    }

    /** Inconsistent folder destinations retain file-level completion notifications. */
    #[\PHPUnit\Framework\Attributes\DataProvider('incompleteFolderShapes')]
    public function testIncompleteFolderMovesNeverClaimAFolderChange(string $shape): void
    {
        $first = $this->makeFile('show/a.mkv');
        $second = $this->makeFile('show/b.mkv');
        $root = dirname($first);
        $firstDest = $this->tmp . '/dest' . '/show' . '/a.mkv';
        $secondDest = $shape === 'different root'
            ? $this->tmp . '/other' . '/b.mkv'
            : $this->tmp . '/dest' . '/show' . '/renamed.mkv';
        $result = MovePlan::fromArray([
            'version' => 1, 'destination_dir' => dirname($firstDest), 'prune_roots' => [$root],
            'entries' => [
                ['media_file_id' => 1, 'path' => $first, 'new_path' => $firstDest],
                ['media_file_id' => 2, 'path' => $second, 'new_path' => $secondDest],
            ],
        ]);
        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        $this->registry->initialize($plan, [$first => $plan->entries()[0], $second => $plan->entries()[1]]);
        $changes = [['kind' => 'file', 'oldPath' => PathNormalizer::normalize($first), 'newPath' => PathNormalizer::normalize($firstDest)]];
        if ($shape !== 'pending') {
            $changes[] = ['kind' => 'file', 'oldPath' => PathNormalizer::normalize($second), 'newPath' => PathNormalizer::normalize($secondDest)];
        }
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterMoveOrRename')->with(self::changesAre($changes), false);
        $task = $this->task(broadcaster: $broadcaster);
        self::assertTrue($task->processItem($this->taskRunFile($first))->isSuccess());
        if ($shape !== 'pending') {
            self::assertTrue($task->processItem($this->taskRunFile($second))->isSuccess());
        }

        $task->afterRun();
    }

    /** @return array<string, array{string}> */
    public static function incompleteFolderShapes(): array
    {
        return ['incomplete subtree' => ['pending'], 'different root' => ['different root'], 'renamed child' => ['renamed child']];
    }

    /**
     * Attaches a job whose claim is granted and whose use check answers `$verdictFor` per path.
     *
     * @param \Closure(string): \App\Library\FileUse\FileUseVerdict $verdictFor
     */
    private function attachUseCheck(MoveFiles $task, TaskRunFile $file, \Closure $verdictFor): void
    {
        $queue = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $probe = self::createStub(\App\Library\FileUse\FileUseProbe::class);
        $probe->method('probe')->willReturnCallback($verdictFor);
        $batch = new \App\Tasks\Batch\Models\BatchContext([$file]);
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim(
            $queue,
            FileTransferFactory::silentLogger(),
            83,
            new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
        ));
        $batch->setFileUseInspector(new \App\Library\FileUse\FileUseInspector([$probe]));
        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
    }

    /**
     * Every change the end of a run gave, the folders first and then each page of files.
     *
     * @return list<array{kind: string, oldPath: string, newPath: string}>
     */
    private static function changes(PathChanges $changes): array
    {
        $all = [];
        foreach ($changes->pages() as $page) {
            array_push($all, ...$page);
        }

        return $all;
    }

    /**
     * @param list<array{kind: string, oldPath: string, newPath: string}> $expected
     * @return \PHPUnit\Framework\Constraint\Callback<PathChanges>
     */
    private static function changesAre(array $expected): \PHPUnit\Framework\Constraint\Callback
    {
        return self::callback(static function (PathChanges $changes) use ($expected): bool {
            self::assertSame($expected, self::changes($changes));

            return true;
        });
    }

    /**
     * The changed files a run gives the broadcaster a page at a time, as one list.
     *
     * @param \Closure(): iterable<list<string>> $pages
     * @return list<string>
     */
    private static function changedFiles(\Closure $pages): array
    {
        $files = [];
        foreach ($pages() as $page) {
            array_push($files, ...$page);
        }

        return $files;
    }

    /**
     * Seeds the registry with a plan whose entries are rows of an in-memory database, read `$pageSize`
     * at a time, as a run of Move Files reads them. Gives the database, which the test closes.
     *
     * @param array<string, mixed> $raw
     */
    private function seedInPages(array $raw, int $pageSize): \App\Core\Database\SqliteConnection
    {
        $db = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $logger)))->create();
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (1, '61183c70')"));
        $rows = \App\Tasks\Jobs\JobPlanEntryRepository::on((new \App\Core\Database\SqliteRunnerFactory())->createStatementRunner($db, $logger));
        $entries = $raw['entries'] ?? [];
        self::assertIsArray($entries);
        unset($raw['entries']);
        /** @var list<array<string, mixed>> $entries */
        self::assertTrue($rows->insertEntries(1, $entries, 0, static fn(array $entry): ?string => MovePlan::folderOfEntry($raw, $entry))->isSuccess());
        $plan = MovePlan::withoutEntriesFromArray($raw)->getValue();
        self::assertInstanceOf(MovePlan::class, $plan);
        $this->registry->initializeInPages($plan, \App\Tasks\Jobs\PlanEntriesInRows::of($rows, 1, MovePlan::class, new ResultHandler($logger), $pageSize));

        return $db;
    }

    /** @param list<\App\Config\Model\Library> $configuredLibraries */
    private function task(bool $dryRun = false, ?ServarrProcessor $servarrProcessor = null, ?\App\Core\Files\FileTransfer $transfer = null, ?LoggerInterface $logger = null, ?LibraryChangeBroadcaster $broadcaster = null, ?\App\Core\Files\LongNamePolicy $policy = null, array $configuredLibraries = [], bool $checkUse = false, ?\App\Library\Scanner\FollowedLinkRecord $followedLinkRecord = null, ?PlexmatchCarry $carry = null, ?\App\Tasks\System\StoppedMoveTitles $stoppedMoves = null, ?\App\Library\Rename\OwedSidecarMoveRepository $owedSidecars = null): MoveFiles
    {
        if ($followedLinkRecord === null) {
            $followedLinkRecord = self::createStub(\App\Library\Scanner\FollowedLinkRecord::class);
            $followedLinkRecord->method('renameLink')->willReturn(Result::successWithInt(0));
        }
        $libraryRegistry = self::createStub(\App\Config\Registry\LibraryRegistry::class);
        $libraryRegistry->method('getLibrariesAndWorkFolders')->willReturn($configuredLibraries);
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn($checkUse);
        $servarrProcessor ??= self::createStub(ServarrProcessor::class);

        $libraries = self::createStub(\App\Library\Libraries\LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$this->tmp]));
        $fileTransfer = $this->guardedTransfer($this->tmp, $transfer ?? FileTransferFactory::sameDevice());

        return new MoveFiles(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $broadcaster ?? new LibraryChangeBroadcaster(
                new ServarrSyncCoordinator(
                    $servarrProcessor,
                    self::createStub(LoggerInterface::class),
                    self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class),
                    self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class),
                    $this->fileRecords(),
                ),
                self::createStub(MediaServerNotifier::class),
                self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class),
            ),
            $fileTransfer,
            new \App\Library\Access\LibraryPathGuard($libraries, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class)),
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner($policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            libraryRegistry: $libraryRegistry,
            followedLinkRecord: $followedLinkRecord,
            followingSidecars: new \App\Tasks\User\Manage\FollowingSidecars(new \App\Library\Rename\SidecarFiles($fileTransfer, self::createStub(ResultHandler::class), \Tests\Support\Config\FixedLongNameConfig::policy(), $owedSidecars ?? \Tests\Support\Library\OwedSidecarMovesFactory::repository()), $fileTransfer, self::createStub(ResultHandler::class), \Tests\Support\Config\FixedLongNameConfig::policy()),
            plexmatchCarry: $carry ?? self::createStub(PlexmatchCarry::class),
            returningFiles: (new \ReflectionClass(\App\Library\Services\ReturningFiles::class))->newInstanceWithoutConstructor(),
            fileRecords: $this->fileRecords(),
            stoppedMoves: $stoppedMoves ?? self::createStub(\App\Tasks\System\StoppedMoveTitles::class),
        );
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function makeFile(string $relative): string
    {
        $path = $this->tmp . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'content');
        return $path;
    }

    /** A source folder that cannot be listed is left, and the files moved all the same. */
    public function testASourceFolderThatCannotBeListedIsLeft(): void
    {
        $this->makeFile('show/season 1/ep.mkv');
        $folder = $this->tmp . '/show/season 1';
        $denial = PHP_OS_FAMILY === 'Windows' ? WindowsReadDeny::deny($folder, 'RD') : null;
        if ($denial === null) {
            chmod($folder, 0300);
        }
        try {
            if (@scandir($folder) !== false) {
                self::markTestSkipped('This account lists a folder it may not list.');
            }
            (new \ReflectionMethod(MoveFiles::class, 'pruneEmptyDirs'))->invoke($this->task(), $this->tmp . '/show');
        } finally {
            $denial instanceof WindowsReadDeny ? $denial->lift() : chmod($folder, 0777);
        }

        self::assertFileExists($folder . '/ep.mkv');
    }

    public function testWhatTheMediaManagerRecordsForAFileIsKeptBeforeItMoves(): void
    {
        $src = $this->makeFile('src/a.mkv');
        $dest = $this->tmp . '/dest';

        $this->assertRecordsAreKeptBeforeTheRename([$src => $dest . '/a.mkv'], RenamedFilePlace::Held, function () use ($src, $dest): Result {
            $this->seed($dest, $src);

            return $this->task()->processItem($this->taskRunFile($src));
        });
    }

    /** Every file in the folder gets another path, so what is recorded for each is written down before the folder moves. */
    public function testWhatTheMediaManagerRecordsForTheFilesOfAFolderIsKeptBeforeItsRename(): void
    {
        $root = PathNormalizer::normalize($this->tmp);
        $file = PathNormalizer::normalize($this->makeFile('Show/Season 1/e1.mkv'));
        if (!is_dir($root . '/Show/SEASON 1')) {
            self::markTestSkipped('The disk the tests run on tells letter case apart.');
        }
        $rename = function () use ($root, $file): Result {
            $this->seedLinkRename($root . '/Show/Season 1', $root . '/Show/SEASON 1', ['e1.mkv']);

            return $this->task()->processItem($this->taskRunFile($file));
        };
        $this->fileRecords = new RecordingFileRecords(fails: true);
        self::assertTrue($rename()->isFailure());
        self::assertFileExists($file);

        $records = $this->fileRecords = new RecordingFileRecords(onKeep: static fn() => self::assertFileExists($file));
        self::assertTrue($rename()->isSuccess());
        self::assertContains('SEASON 1', (array) scandir($root . '/Show'));
        self::assertSame([['moves' => [$root . '/Show/Season 1' => $root . '/Show/SEASON 1'], 'place' => RenamedFilePlace::Held]], $records->kept);
    }
}
