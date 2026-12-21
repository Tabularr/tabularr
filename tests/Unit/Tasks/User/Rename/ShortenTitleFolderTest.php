<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Connections\Servarr\Services\ServarrTitleRecords;
use App\Core\Files\RemoteRenameWait;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\ShortenedFileNameRepository;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\KeptTitleFolderMove;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\ShortenFilenames;
use App\Tasks\User\Rename\TitleFolderShortening;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Shorten the Title Folder: a file that cannot fit with its own name cut to its floors has its
 * title folder's title cut, once for the title, by the most any video of the title needs, with
 * the year and the ID tag kept, through the media manager that holds the title. The new name is
 * kept on purpose before the request, the run waits for the move, the later files of the title
 * are found in the moved folder, and each shortened name is recorded. A title no media manager
 * holds, and a request the media manager refuses, leave the folder where it is.
 */
final class ShortenTitleFolderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use \Tests\Support\Tasks\HoldsFolderClaims;
    use \Tests\Support\Tasks\RecordedUndoList;

    private const string FOLDER = 'A Journey Through Another World - Raising Kids W... (2024) {tvdb-442839}';

    /** The folder 17 characters shorter, which keeps "A Journey Through Another World". */
    private const string SHORTER = 'A Journey Through Another World... (2024) {tvdb-442839}';

    private string $root = '';

    /** @var list<string> What the media manager and the kept names were asked, in order. */
    private array $asked = [];

    /** How many titles the library already holds at the shorter folder when the run moves the folder there. */
    private int $titlesAtNewFolder = 0;

    /** The mark the title's folder name had before the run, or null when it had none. */
    private ?MediaTitleFolderChoice $choiceBefore = null;

    /** @var list<array{string, string}> Each shortened name recorded, with the name it had. */
    private array $recorded = [];

    private ?ShortenFilenames $task = null;

    /** Whether the run has a job, so it claims what it changes. */
    private bool $claims = false;

    /** @var list<int> The title's years in the library. */
    private array $libraryYears = [];

    /** @var list<string> What the run held when the media manager was asked to move the folder. */
    private array $heldAtMove = [];

    /** The episode of `$number` with a title the floor of 20 characters keeps as "Alpha Beta Gamma Delta". */
    private static function episode(int $number): string
    {
        return sprintf('Show - S01E%02d - Alpha Beta Gamma Delta Epsilon Zeta Eta Theta [WEBDL-1080p]-ZR.mkv', $number);
    }

    /** The limit that the episode at its floor fits in the shorter folder and nothing shorter does. */
    private SpyLogger $logger;

    /** Whether the run writes down its moves for Undo, as a run with a job does. */
    private bool $records = false;

    private function limit(): int
    {
        return strlen($this->root . '/' . self::SHORTER . '/Season 01/Show - S01E01 - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv') + strlen('.en.forced');
    }

    /** @return array{TaskRunFile, TaskRunFile, BatchContext} */
    private function twoEpisodes(string $folder = self::FOLDER): array
    {
        $this->root = PathNormalizer::normalize($this->createTemporaryDirectory('shorten-folder'));
        $season = $this->root . '/' . $folder . '/Season 01';
        mkdir($season, 0o777, true);
        $files = [];
        foreach ([1, 2] as $number) {
            file_put_contents($season . '/' . self::episode($number), 'video ' . $number);
            $files[] = new TaskRunFile($season . '/' . self::episode($number));
        }

        return [$files[0], $files[1], new BatchContext($files)];
    }

    /**
     * @param array<string, mixed> $options
     * @param 'moves'|'refuses'|'elsewhere'|'moves unconfirmed'|'unconfirmed'|'never finishes'|'killed after it moved'|'killed before it moved'|null $manager what the media manager does, or null when none holds the title
     */
    private function runTask(BatchContext $batch, bool $dryRun, array $options, ?string $manager = 'moves'): void
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $this->logger = new SpyLogger();
        $logger = $this->logger;
        $longNames = new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: new MountMap([]));
        $transfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, OwedSidecarMovesFactory::repository());
        $fitter = new RenamedNameFitter($policy, $sidecarFiles);
        $runOptions = new TaskRunOptions();
        $runOptions->initialize(['target_path_length' => $this->limit(), ...$options]);

        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(function (string $path): string {
            $relative = substr(PathNormalizer::normalize($path), strlen($this->root) + 1);

            return $this->root . '/' . explode('/', $relative)[0];
        });
        $keeps = self::createStub(MediaTitleFolderChoiceRepository::class);
        $keeps->method('keepGivenName')->willReturnCallback(function (string $titlePath, string $name, string $managerId): Result {
            $this->asked[] = 'keep ' . $name . ' ' . $managerId;

            return Result::successWithInt(1);
        });
        $keeps->method('yearsOfTitleAt')->willReturnCallback(fn(): Result => Result::successWithArray($this->libraryYears));
        $keeps->method('findForTitlePath')->willReturnCallback(fn(): Result => Result::successWithNullableObject($this->choiceBefore, MediaTitleFolderChoice::class));
        $keeps->method('keep')->willReturnCallback(function (int $titleId, string $name, string $managerId, string $keptAt, string $reason): Result {
            $this->asked[] = 'restore ' . $titleId . ' ' . $name . ' ' . $managerId . ' ' . $keptAt . ' ' . $reason;

            return Result::successWithInt(1);
        });
        $keeps->method('forgetGivenName')->willReturnCallback(function (string $titlePath, string $name): Result {
            $this->asked[] = 'forget ' . $name;

            return Result::successWithInt(1);
        });
        $names = self::createStub(ShortenedFileNameRepository::class);
        $names->method('record')->willReturnCallback(function (string $path, string $previous): Result {
            $this->recorded[] = [PathNormalizer::normalize($path), basename($previous)];

            return Result::successWithInt(1);
        });
        $locations = self::createStub(MediaLocationMoveRepository::class);
        $locations->method('conflictsUnder')->willReturnCallback(fn(): Result => Result::successWithArray(['live_files' => 0, 'titles' => $this->titlesAtNewFolder, 'library_paths' => 0]));
        $locations->method('rewrite')->willReturnCallback(function (MediaLocationMove $move): Result {
            $this->asked[] = 'library ' . basename($move->oldPrefix) . ' > ' . basename($move->newPrefix);

            return Result::successWithArray([]);
        });
        $writes = self::createStub(MediaWriteTransaction::class);
        $writes->method('run')->willReturnCallback(static fn(callable $operation): mixed => $operation());

        $titleFolders = new TitleFolderShortening(
            $titlePaths,
            MediaManagerPorts::pathContexts($manager === null ? null : 'sonarr'),
            new KeptTitleFolderMove(
                MediaManagerPorts::router($logger, $manager === null ? null : 'sonarr'),
                new MediaManagerFolderRenamers(MediaManagerPorts::keyedLike(ServarrTitleRecords::class, $this->renamer($manager ?? 'moves', $dryRun))),
                $keeps,
                new MovedTitleFolder($locations, $writes, new RemoteRenameWait(new SettableMonotonicClock(), static fn(string $path): bool => file_exists($path)), self::createStub(LibraryChangeBroadcaster::class), new ResultHandler($logger), $logger),
                new ResultHandler($logger),
            ),
            $names,
            $fitter,
            $sidecarFiles,
            new ResultHandler($logger),
            $keeps,
        );
        $this->task = new ShortenFilenames(
            $config,
            $logger,
            new ResultHandler($logger),
            $fitter,
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            $runOptions,
            $transfer,
            LibraryPathGuardFactory::withRoots([$this->root]),
            $titleFolders,
            new RecordingFileRecords(),
        );
        self::assertTrue($this->task->prepareDiscovery()->isSuccess());
        foreach ($batch->getTaskRunFiles() as $file) {
            $single = new BatchContext($batch->getTaskRunFiles());
            $single->setTaskRunFiles([$file]);
            if ($this->records) {
                $single->setResultRecorder($this->undoListRecorder());
            }
            $this->task->processBatch($this->claims ? $this->claimsFiles($single) : $single);
            $batch->setOutcome($file, $single->getOutcome($file) ?? self::fail('no outcome for ' . basename($file->getRealPath())));
        }
    }

    /**
     * A media manager that moves the folder on the disk, as Sonarr does, refuses the request, or
     * holds the title at another folder. `moves unconfirmed` moves it and then cannot be asked
     * whether the move finished, and `unconfirmed` accepts the request, moves nothing, and cannot
     * be asked either. `killed after it moved` moves it, and the worker is killed while it waits
     * for the media manager to finish, and `killed before it moved` while it asks, before the folder moved.
     */
    private function renamer(string $does, bool $dryRun): MediaManagerFolderRenamer
    {
        $renamer = self::createStub(MediaManagerFolderRenamer::class);
        $renamer->method('moveTitleFolder')->willReturnCallback(function (string $titlePath, string $name) use ($does, $dryRun): Result {
            $this->asked[] = 'move ' . $name;
            $this->heldAtMove = $this->claimed;
            if ($does === 'killed before it moved') {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed while it asks)
                throw new \RuntimeException('The worker is killed before the media manager moved the folder.');
            }
            if ($does === 'refuses') {
                return Result::commandFailure('The media manager did not accept the title path update');
            }
            if ($does === 'elsewhere') {
                return Result::noOp('The media manager holds the title at another folder.');
            }
            $newPath = dirname($titlePath) . '/' . $name;
            if (!$dryRun && !in_array($does, ['unconfirmed', 'never finishes'], true)) {
                rename($titlePath, $newPath);
            }

            return Result::successWithObject(new MediaManagerFolderRename($name, MediaManagerFolderRenameState::Requested, newTitlePath: $newPath, itemId: 5, managerId: 'tvdb-442839'));
        });
        $renamer->method('awaitTitleFolderMove')->willReturnCallback(static function () use ($does): Result {
            if ($does === 'killed after it moved') {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed while it waits)
                throw new \RuntimeException('The worker is killed after the media manager moved the folder.');
            }

            return match (true) {
                in_array($does, ['moves unconfirmed', 'unconfirmed'], true) => Result::commandFailure('Could not read the command queue of Main.'),
                $does === 'never finishes'                                   => Result::runtimeFailure('Main did not finish within 10 minutes.'),
                default                                                      => Result::success(),
            };
        });

        return $renamer;
    }

    private function text(BatchContext $batch, TaskRunFile $file): string
    {
        return $batch->getOutcome($file)?->report?->toLogLine() ?? '';
    }

    /**
     * A media manager makes one move at a time, so when it has not finished one in ten minutes, the
     * run asks it for no other, or a run over many titles would wait ten minutes for each.
     */
    public function testTheRunAsksNoMoreOnceTheMediaManagerDidNotFinish(): void
    {
        [$one, , $batch] = $this->twoEpisodes();
        $second = 'Another Journey Through One More World - Raising Kids W... (2024) {tvdb-442840}';
        mkdir($this->root . '/' . $second . '/Season 01', 0o777, true);
        $later = new TaskRunFile($this->root . '/' . $second . '/Season 01/' . self::episode(1));
        file_put_contents($later->getRealPath(), 'video');
        $batch->setTaskRunFiles([$one, $later]);

        $this->runTask($batch, false, ['shorten_title_folder' => true], 'never finishes');

        self::assertCount(1, array_filter($this->asked, static fn(string $asked): bool => str_starts_with($asked, 'move ')));
        self::assertTrue($batch->getOutcome($one)?->isFailed());
        $left = $batch->getOutcome($later);
        self::assertNotNull($left);
        self::assertNotNull($left->deferredReason, $this->text($batch, $later));
        self::assertStringContainsString('had not finished moving "' . self::FOLDER . '"', $left->deferredReason);
    }

    /** An episode whose whole name fits in the shorter folder and does not fit in the long one, however far its title is cut. */
    private const string FITS_WHOLE = 'Show - S01E03 - Alpha Beta Gamma Delt [WEBDL-1080p]-ZR.mkv';

    /** @return array{TaskRunFile, BatchContext} The episode that fits whole in the shorter folder, after the two that need their titles cut there too. */
    private function episodeThatFitsWholeInTheShorterFolder(): array
    {
        [$one, $two] = $this->twoEpisodes();
        $three = new TaskRunFile($this->root . '/' . self::FOLDER . '/Season 01/' . self::FITS_WHOLE);
        file_put_contents($three->getRealPath(), 'video 3');

        return [$three, new BatchContext([$one, $two, $three])];
    }

    /**
     * A file that fits only because its title folder would be cut counts as one that would
     * change, because its path would change, with the folder's sentence as its reason, so the
     * banner, the Would Change tab, and the closing line count it.
     */
    public function testADryRunCountsAFileThatFitsOnlyInTheShorterFolderAsOneThatWouldChange(): void
    {
        [$three, $batch] = $this->episodeThatFitsWholeInTheShorterFolder();

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        $outcome = $batch->getOutcome($three);
        self::assertTrue($outcome?->wouldChange, $this->text($batch, $three));
        self::assertFalse($outcome->isFailed());
        $summary = $outcome->report === null ? '' : $outcome->report->summary;
        self::assertStringStartsWith('The path would be ', $summary);
        self::assertStringContainsString(' in the shorter title folder, within the limit of ' . $this->limit() . '.', $summary);
        self::assertStringContainsString('The title folder "' . self::FOLDER . '" would be renamed to "' . self::SHORTER . '" through Main, which would let the file fit.', $this->text($batch, $three));
        self::assertSame([], $outcome->outputs, 'a dry run moves nothing');
        self::assertStringEndsWith('which would let 3 files of this run fit.', $this->task?->closingNote() ?? '');
    }

    /**
     * In a real run the same file counts as renamed, with its new path as the run's output,
     * because Sonarr or Radarr moved it with its folder, though its own name stays.
     */
    public function testARealRunCountsAFileThatFitsOnlyInTheShorterFolderAsRenamed(): void
    {
        [$three, $batch] = $this->episodeThatFitsWholeInTheShorterFolder();

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        $outcome = $batch->getOutcome($three);
        $moved = $this->root . '/' . self::SHORTER . '/Season 01/' . self::FITS_WHOLE;
        self::assertTrue($outcome?->changed, $this->text($batch, $three));
        self::assertFileExists($moved);
        self::assertSame([PathNormalizer::normalize($moved)], array_map(static fn($output): string => PathNormalizer::normalize($output->path), $outcome->outputs));
        self::assertStringStartsWith('The path is ', $outcome->report === null ? '' : $outcome->report->summary);
        self::assertStringContainsString('was renamed to "' . self::SHORTER . '" through Main, which let the file fit.', $this->text($batch, $three));
        self::assertNotContains([PathNormalizer::normalize($moved), self::FITS_WHOLE], $this->recorded, 'the file keeps its own name, so no shortened name is recorded');
        self::assertStringEndsWith('which let 3 files of this run fit.', $this->task?->closingNote() ?? '');
    }

    /**
     * The run holds the folder and every file in it until Sonarr has moved it, and then claims
     * each file for its own rename alone.
     */
    public function testTheRunHoldsTheWholeFolderUntilItHasMoved(): void
    {
        [$three, $batch] = $this->episodeThatFitsWholeInTheShorterFolder();
        file_put_contents($this->root . '/' . self::FOLDER . '/poster.jpg', 'a file outside the run');
        $title = $this->root . '/' . self::FOLDER;
        $this->claims = true;

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        self::assertEqualsCanonicalizing(
            [$title, $title . '/poster.jpg', ...array_map(static fn(int $number): string => $title . '/Season 01/' . self::episode($number), [1, 2]), $title . '/Season 01/' . self::FITS_WHOLE],
            $this->heldAtMove,
        );
        self::assertSame([], $this->claimed, 'Nothing is held once the folder has moved.');
        self::assertTrue($batch->getOutcome($three)?->changed);
        self::assertSame([], array_values(array_filter($this->logger->messagesAt(\App\Core\Models\LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'without claimFileForMutation()'))));
    }

    /**
     * A file another run keeps in work past File Lock Wait leaves the title folder where it is. Each
     * file that needs the shorter folder waits for a retry, and its reason names the file in work,
     * which is not the file whose turn it was.
     */
    public function testAFileAnotherRunKeepsInWorkDefersEachFileThatNeedsTheFolder(): void
    {
        [$one, $two, $batch] = $this->twoEpisodes();
        $this->claims = true;
        $this->inWork = [self::episode(2)];

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        foreach ([$one, $two] as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertTrue($outcome?->isDeferred(), $this->text($batch, $file));
            self::assertStringContainsString('another task still worked on the file ' . self::episode(2), $outcome->deferredReason);
        }
        self::assertSame([], $this->asked, 'Sonarr is never asked.');
        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertSame([], $this->claimed);
    }

    public function testWhileTheOptionIsOffTheFileFailsAndTheFolderStays(): void
    {
        [$one, , $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, []);

        self::assertTrue($batch->getOutcome($one)?->isFailed(), $this->text($batch, $one));
        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertSame([], $this->asked);
    }

    /** A dry run lists the folder change once for the title, on each file it lets fit and in the closing sentence, and moves nothing. */
    public function testADryRunListsTheFolderChangeOncePerTitleAndMovesNothing(): void
    {
        [$one, $two, $batch] = $this->twoEpisodes();

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        foreach ([$one, $two] as $file) {
            self::assertTrue($batch->getOutcome($file)?->wouldChange, $this->text($batch, $file));
            self::assertStringContainsString('The title folder "' . self::FOLDER . '" would be renamed to "' . self::SHORTER . '" through Main, which would let the file fit.', $this->text($batch, $file));
        }
        self::assertSame(['move ' . self::SHORTER], $this->asked, 'the media manager is asked once, and no name is kept in a dry run');
        self::assertSame('The title folder "' . self::FOLDER . '" would be renamed to "' . self::SHORTER . '" through Main, which would let 2 files of this run fit.', $this->task?->closingNote());
        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertSame([], $this->recorded);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'the files and sidecars are read in the folder that exists, not in the shorter one');
    }

    /**
     * A real run keeps the new name before it asks, has the media manager move the folder once,
     * finds the second episode in the moved folder, cuts each name to its floor there, and records
     * each shortened name. The season folder keeps its name.
     */
    public function testARealRunMovesTheFolderOnceThroughTheMediaManagerAndShortensEachFileInIt(): void
    {
        [$one, $two, $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        self::assertSame(
            ['keep ' . self::SHORTER . ' ', 'move ' . self::SHORTER, 'keep ' . self::SHORTER . ' tvdb-442839', 'library ' . self::FOLDER . ' > ' . self::SHORTER],
            $this->asked,
            'once the folder moved, the title and its files keep their rows at the new folder',
        );
        self::assertDirectoryDoesNotExist($this->root . '/' . self::FOLDER);
        foreach ([1 => $one, 2 => $two] as $number => $file) {
            self::assertTrue($batch->getOutcome($file)?->changed, $this->text($batch, $file));
            self::assertFileExists($this->root . '/' . self::SHORTER . '/Season 01/' . sprintf('Show - S01E%02d - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv', $number));
        }
        self::assertStringContainsString('was renamed to "' . self::SHORTER . '" through Main, which let the file fit.', $this->text($batch, $one));
        $season = $this->root . '/' . self::SHORTER . '/Season 01/';
        self::assertSame([
            [$season . 'Show - S01E01 - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv', self::episode(1)],
            [$season . 'Show - S01E02 - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv', self::episode(2)],
        ], $this->recorded, 'each shortened name is recorded at its path in the moved folder');
        self::assertSame('The title folder "' . self::FOLDER . '" was renamed to "' . self::SHORTER . '" through Main, which let 2 files of this run fit.', $this->task?->closingNote());
        self::assertSame($this->root . '/' . self::SHORTER . '/Season 01/' . self::episode(2), $this->task->relocatedSource($two->getRealPath()), 'a later file is found in the moved folder');
        self::assertSame($this->root . '/' . self::SHORTER, $this->task->relocatedSource($this->root . '/' . self::FOLDER), 'the run asks for its rescan at the folder the title has now');
    }

    /**
     * A run writes down each file's rename and the title folder Sonarr moved for it, so its Undo
     * gives each file its long name back in the shorter folder, which keeps its name, because Sonarr
     * holds the title there.
     */
    public function testARunWritesDownItsRenamesAndTheTitleFolderItHadMovedForUndo(): void
    {
        [, , $batch] = $this->twoEpisodes();
        $this->records = true;

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        $groups = array_map(array_values(...), $this->undoLists[\App\Tasks\User\Rename\RenameMoveList::GROUP_KEY] ?? []);
        self::assertSame([['old_path' => $this->root . '/' . self::FOLDER, 'new_path' => $this->root . '/' . self::SHORTER]], $groups[\App\Tasks\User\Rename\RenameMoveList::FOLDERS_KEY] ?? null);
        $season = $this->root . '/' . self::SHORTER . '/Season 01/';
        self::assertSame([
            ['old_path' => $season . self::episode(1), 'new_path' => $season . 'Show - S01E01 - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv'],
            ['old_path' => $season . self::episode(2), 'new_path' => $season . 'Show - S01E02 - Alpha Beta Gamma Delta... [WEBDL-1080p]-ZR.mkv'],
        ], \App\Tasks\User\Rename\RenameMoveList::followingFolders(
            \App\Tasks\User\Rename\RenameMoveList::fromGroupValues($groups),
            \App\Tasks\User\Rename\RenameMoveList::foldersFromGroupValues($groups),
        ));
    }

    /**
     * The run writes the title folder's move down for Undo before it asks the media manager to move it, so a
     * worker killed after the folder moved and before the library followed it leaves the folder in the run's
     * list, and Finish Stopped Renames has the library follow it.
     */
    public function testAWorkerKilledAfterTheMediaManagerMovedTheFolderLeavesTheFolderInTheList(): void
    {
        [, , $batch] = $this->twoEpisodes();
        $this->records = true;

        try {
            $this->runTask($batch, false, ['shorten_title_folder' => true], 'killed after it moved');
            self::fail('The run ends with its worker.');
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // The run ends here, as its worker does.
        }

        self::assertDirectoryExists($this->root . '/' . self::SHORTER);
        self::assertSame(
            [['old_path' => $this->root . '/' . self::FOLDER, 'new_path' => $this->root . '/' . self::SHORTER]],
            $this->undoListItems(\App\Tasks\User\Rename\RenameMoveList::GROUP_KEY, \App\Tasks\User\Rename\RenameMoveList::FOLDERS_KEY),
        );
    }

    /**
     * A worker killed while it asked the media manager to move the title folder, after the run wrote the move
     * down and before the folder moved, leaves the move in the list until Finish Stopped Renames takes it back.
     * Undo Rename reads only the folder moves the disk shows made, so it follows none of them.
     */
    public function testAWorkerKilledBeforeTheMediaManagerMovedTheFolderLeavesUndoNoFolderToFollow(): void
    {
        [, , $batch] = $this->twoEpisodes();
        $this->records = true;

        try {
            $this->runTask($batch, false, ['shorten_title_folder' => true], 'killed before it moved');
            self::fail('The run ends with its worker.');
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // The run ends here, as its worker does.
        }

        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertDirectoryDoesNotExist($this->root . '/' . self::SHORTER);
        $folders = $this->undoListItems(\App\Tasks\User\Rename\RenameMoveList::GROUP_KEY, \App\Tasks\User\Rename\RenameMoveList::FOLDERS_KEY);
        self::assertSame([['old_path' => $this->root . '/' . self::FOLDER, 'new_path' => $this->root . '/' . self::SHORTER]], $folders, 'the move is in the list');
        self::assertSame([], \App\Tasks\User\Rename\RenameMoveList::foldersMadeFromGroupValues([\App\Tasks\User\Rename\RenameMoveList::FOLDERS_KEY => $folders]), 'Undo follows no folder move the disk does not show made');
    }

    /** A title folder the media manager did not move is taken back out of the list, so Undo looks for the files where they are. */
    public function testAFolderTheMediaManagerDidNotMoveIsNotInTheList(): void
    {
        [, , $batch] = $this->twoEpisodes();
        $this->records = true;

        $this->runTask($batch, false, ['shorten_title_folder' => true], 'refuses');

        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertSame([], $this->undoListItems(\App\Tasks\User\Rename\RenameMoveList::GROUP_KEY, \App\Tasks\User\Rename\RenameMoveList::FOLDERS_KEY));
    }

    /**
     * When the library already holds a title at the shorter folder, which a scan the folder watcher
     * started may have made, the rows stay where they are, because two titles cannot share one
     * folder, and a warning says so. The files still get their shorter names.
     */
    public function testATitleAlreadyAtTheNewFolderLeavesTheRowsAndWarns(): void
    {
        [$one, , $batch] = $this->twoEpisodes();
        $this->titlesAtNewFolder = 1;

        $this->runTask($batch, false, ['shorten_title_folder' => true]);

        self::assertTrue($batch->getOutcome($one)?->changed, $this->text($batch, $one));
        self::assertNotContains('library ' . self::FOLDER . ' > ' . self::SHORTER, $this->asked);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString('already holds a title at', $this->logger->messagesAt(LogLevel::Warning)[0]);
    }

    /** A person who turns the option on gets the shorter folder, also when its name holds no ID. */
    public function testAFolderWithNoIdIsCut(): void
    {
        [$one, , $batch] = $this->twoEpisodes('A Journey Through Another World - Raising Kids While Adventuring (2024)');

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        self::assertTrue($batch->getOutcome($one)?->wouldChange, $this->text($batch, $one));
        self::assertSame(['move A Journey Through Another World - Raising Kids... (2024)'], $this->asked);
    }

    /**
     * Replace Special Characters with a blank replacement joins the year to the title, and the
     * title's year in the library says where the title ends, so the year stays; a number in a title
     * whose naming writes no year is title text there, which the cut may take.
     */
    public function testTheTitlesYearInTheLibraryKeepsAYearJoinedToTheTitle(): void
    {
        [$one, , $batch] = $this->twoEpisodes('A Journey Through Another World - Raising Kids While Adventuring2024 {tvdb-442839}');
        $this->libraryYears = [2024];

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        self::assertTrue($batch->getOutcome($one)?->wouldChange, $this->text($batch, $one));
        self::assertSame(['move A Journey Through Another World...2024 {tvdb-442839}'], $this->asked);

        [$one, , $batch] = $this->twoEpisodes('A Journey Through Another World - Raising Kids While 2049 {tvdb-442839}');
        $this->asked = [];
        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        self::assertSame(['move A Journey Through Another World - Raising... {tvdb-442839}'], $this->asked, 'a number that is not the title\'s year is title text');
    }

    /** It is cut also when its name holds nothing but its title, and then has no three dots at its end. */
    public function testAFolderWithNothingButItsTitleIsCut(): void
    {
        [$one, , $batch] = $this->twoEpisodes('A Journey Through Another World - Raising Kids While Adventuring Again');

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        self::assertTrue($batch->getOutcome($one)?->wouldChange, $this->text($batch, $one));
        self::assertSame(['move A Journey Through Another World - Raising Kids While'], $this->asked);
    }

    public function testATitleNoMediaManagerHoldsKeepsItsFolderAndItsFilesFail(): void
    {
        [$one, , $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: null);

        self::assertTrue($batch->getOutcome($one)?->isFailed());
        self::assertStringContainsString(NameMark::fromStars('*Shorten the Title Folder* leaves the folder "') . self::FOLDER . '" as it is, because no Sonarr or Radarr holds its title.', $this->text($batch, $one));
        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertSame([], $this->asked);
    }

    /** A request the media manager refuses leaves the folder where it was, and takes back the name kept for it. */
    public function testARefusedMoveLeavesTheFolderWhereItWas(): void
    {
        [$one, $two, $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: 'refuses');

        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertTrue($batch->getOutcome($one)?->isFailed());
        self::assertTrue($batch->getOutcome($two)?->isFailed());
        self::assertStringContainsString('because Main did not move it: The media manager did not accept the title path update.', $this->text($batch, $two));
        self::assertSame(['keep ' . self::SHORTER . ' ', 'move ' . self::SHORTER, 'forget ' . self::SHORTER], $this->asked, 'the media manager is asked once');
    }

    /**
     * A media manager that accepted the move and then could not be asked whether it finished may
     * have moved the folder anyway, so the disk decides: a folder seen at its new path is moved,
     * and the title, its files, and the run's closing sentence follow it.
     */
    public function testAMoveTheMediaManagerMadeWithoutConfirmingItIsFollowed(): void
    {
        [$one, $two, $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: 'moves unconfirmed');

        self::assertDirectoryDoesNotExist($this->root . '/' . self::FOLDER);
        self::assertContains('library ' . self::FOLDER . ' > ' . self::SHORTER, $this->asked, 'the title and its files keep their rows at the new folder');
        self::assertTrue($batch->getOutcome($one)?->changed, $this->text($batch, $one));
        self::assertTrue($batch->getOutcome($two)?->changed, $this->text($batch, $two));
        self::assertSame('The title folder "' . self::FOLDER . '" was renamed to "' . self::SHORTER . '" through Main, which let 2 files of this run fit.', $this->task?->closingNote());
    }

    /**
     * A move the media manager accepted, did not make, and could not be asked about keeps the
     * folder, and the reason ends with one period, not with the period of the media manager's
     * message and another of the sentence around it.
     */
    public function testAMoveNeitherMadeNorConfirmedKeepsTheFolderAndEndsItsReasonOnce(): void
    {
        [, $two, $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: 'unconfirmed');

        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertTrue($batch->getOutcome($two)?->isFailed());
        self::assertStringContainsString('because Main was asked to move it, and did not finish: Could not read the command queue of Main.', $this->text($batch, $two));
        self::assertStringNotContainsString('of Main..', $this->text($batch, $two));
        self::assertStringNotContainsString('of Main..', $this->task?->closingNote() ?? '');
    }

    /**
     * A folder name a person kept before the run comes back when the media manager refuses the
     * move, because the folder never moved and the shortened name kept for it names no folder.
     */
    public function testARefusedMoveGivesBackTheNameKeptBefore(): void
    {
        [, , $batch] = $this->twoEpisodes();
        $this->choiceBefore = new MediaTitleFolderChoice(7, self::FOLDER, 'tvdb-442839', '2026-01-02 03:04:05');

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: 'refuses');

        self::assertSame(
            ['keep ' . self::SHORTER . ' ', 'move ' . self::SHORTER, 'restore 7 ' . self::FOLDER . ' tvdb-442839 2026-01-02 03:04:05 '],
            $this->asked,
        );
    }

    /** A media manager that holds the title at another folder moves nothing, so the name kept for the move is taken back. */
    public function testATitleTheManagerHoldsElsewhereTakesBackTheKeptName(): void
    {
        [$one, , $batch] = $this->twoEpisodes();

        $this->runTask($batch, false, ['shorten_title_folder' => true], manager: 'elsewhere');

        self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        self::assertTrue($batch->getOutcome($one)?->isFailed());
        self::assertSame(['keep ' . self::SHORTER . ' ', 'move ' . self::SHORTER, 'forget ' . self::SHORTER], $this->asked);
    }

    /**
     * A folder already beside the title folder under its shorter name keeps the title folder
     * where it is and asks the media manager nothing, in a dry run and in a real run, because
     * Sonarr and Radarr move a folder onto one that is there by moving the files into it and
     * replacing any file of the same name, and on a lab guest Radarr 6 replaced one that way.
     */
    public function testAShorterNameAlreadyBesideTheFolderKeepsTheFolderAndAsksNothing(): void
    {
        foreach ([true, false] as $dryRun) {
            [$one, , $batch] = $this->twoEpisodes();
            mkdir($this->root . '/' . self::SHORTER . '/Season 01', 0o777, true);
            $kept = $this->root . '/' . self::SHORTER . '/Season 01/' . self::episode(1);
            file_put_contents($kept, 'a file a person keeps');
            $this->asked = [];

            $this->runTask($batch, $dryRun, ['shorten_title_folder' => true]);

            self::assertTrue($batch->getOutcome($one)?->isFailed());
            self::assertStringContainsString(NameMark::fromStars('*Shorten the Title Folder* leaves the folder "') . self::FOLDER . '" as it is, because a folder or file named "' . self::SHORTER . '" is already beside it, and Main would move the files into that folder and replace any file of the same name.', $this->text($batch, $one));
            self::assertSame([], $this->asked, 'nothing is kept or asked');
            self::assertSame('a file a person keeps', file_get_contents($kept));
            self::assertDirectoryExists($this->root . '/' . self::FOLDER);
        }
    }

    /**
     * Two title folders of one run whose shorter names are the same do not both take it: the
     * first planned keeps the name and the second keeps its folder, in a dry run too, where the
     * first does not move and so cannot show the second that the name is taken.
     */
    public function testTwoTitlesOfOneRunWhoseShorterNamesAreTheSameDoNotBothTakeIt(): void
    {
        [$one, $two] = $this->twoEpisodes();
        $other = 'A Journey Through Another World - Raising Kids X... (2024) {tvdb-442839}';
        mkdir($this->root . '/' . $other . '/Season 01', 0o777, true);
        $files = [$one, $two];
        foreach ([1, 2] as $number) {
            file_put_contents($this->root . '/' . $other . '/Season 01/' . self::episode($number), 'other ' . $number);
            $files[] = new TaskRunFile($this->root . '/' . $other . '/Season 01/' . self::episode($number));
        }
        $batch = new BatchContext($files);

        $this->runTask($batch, true, ['shorten_title_folder' => true]);

        self::assertFalse($batch->getOutcome($one)?->isFailed(), $this->text($batch, $one));
        self::assertTrue($batch->getOutcome($files[2])?->isFailed());
        self::assertStringContainsString('because the title folder "' . self::FOLDER . '" of this run would take the same shorter name "' . self::SHORTER . '", and two titles cannot share a folder.', $this->text($batch, $files[2]));
        self::assertSame(['move ' . self::SHORTER], $this->asked, 'only the first title is asked about');
    }

    /** A floor the cut cannot keep leaves the folder, and says so. */
    public function testAFolderFloorThatLeavesNoRoomKeepsTheFolder(): void
    {
        [$one, , $batch] = $this->twoEpisodes();

        $this->runTask($batch, true, ['shorten_title_folder' => true, 'fewest_folder_title_characters' => 40]);

        self::assertTrue($batch->getOutcome($one)?->isFailed());
        self::assertStringContainsString(NameMark::fromStars('its files need it to lose 11 characters, and its title would then keep fewer characters than the 40 of *Fewest Characters Kept in the Folder\'s Title*.'), $this->text($batch, $one));
        self::assertSame([], $this->asked);
    }
}
