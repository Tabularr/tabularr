<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\Models\MonitorTarget;
use App\MediaManager\Models\TrashUnmonitorPlan;
use App\MediaManager\TrashUnmonitorCoordinator;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Manage\MoveToTrash;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\FileTransferFactory;
use Tests\Support\RecordedTrashMoves;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MoveToTrashTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    private string $tempRoot;
    private string $trashDir;
    private string $seriesDir;
    private string $moviesDir;
    private string $musicDir;
    /** A library path left at the default Media Type, which is what a first-time user has. */
    private string $unknownDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory(TaskKeys::of(MoveToTrash::class)) . '/move-to-trash';
        $this->trashDir = $this->tempRoot . '/Trash';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->moviesDir = $this->tempRoot . '/Movies';
        $this->unknownDir = $this->tempRoot . '/Unsorted';
        $this->musicDir = $this->tempRoot . '/Music';

        mkdir($this->trashDir, 0777, true);
        mkdir($this->musicDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        mkdir($this->moviesDir, 0777, true);
        mkdir($this->unknownDir, 0777, true);
    }

    public function testDoFileLevelProcessMovesFileIntoProcessorTrashFolder(): void
    {
        $config = $this->createConfigMock(false);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable());
        $mediaTypeClassifier = new MediaTypeClassifier($libraryRegistry);
        $trashFileMover = new TrashFileMover(
            $config->runOptions(),
            $logger,
            $resultHandler,
            $trashPathProvider,
            $titlePathResolver,
            $mediaTypeClassifier,
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()),
        );
        $processor = new MoveToTrash($config, $logger, $resultHandler, $trashFileMover, self::createStub(LibraryChangeBroadcaster::class), $titlePathResolver, self::createStub(TrashUnmonitorCoordinator::class), new TaskRunOptions());

        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01 - Pilot.mkv';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');
        $taskRunFile = new TaskRunFile($realPath);


        $batchCtx = new BatchContext([$taskRunFile]);
        $processor->processBatch($batchCtx);

        $expectedTrashPath = $this->trashDir . '/MoveToTrash/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01 - Pilot.mkv.trashed';

        $this->assertFileDoesNotExist($realPath);
        $this->assertFileExists($expectedTrashPath);
        $outcome = $batchCtx->getOutcome($taskRunFile);
        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->changed);
        $this->assertFalse($outcome->needsUpdate);
    }

    /**
     * Each file is written to the library as it reaches the trash, before the next one moves, so
     * a run ended between two files leaves no moved file the library still lists (S3).
     */
    public function testEachMovedFileIsRecordedBeforeTheNextMoves(): void
    {
        $config = $this->createConfigMock(false);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $titlePathResolver = new TitlePathResolver($libraryRegistry, new MountMapResolver($config, $logger));
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable());
        $trashFileMover = new TrashFileMover($config->runOptions(), $logger, $resultHandler, $trashPathProvider, $titlePathResolver, new MediaTypeClassifier($libraryRegistry), $libraryRegistry, $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()));
        $processor = new MoveToTrash($config, $logger, $resultHandler, $trashFileMover, self::createStub(LibraryChangeBroadcaster::class), $titlePathResolver, self::createStub(TrashUnmonitorCoordinator::class), new TaskRunOptions());

        $files = [];
        foreach (['S01E01', 'S01E02'] as $episode) {
            $realPath = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01/Show (2020) - ' . $episode . '.mkv';
            if (!is_dir(dirname($realPath))) {
                mkdir(dirname($realPath), 0777, true);
            }
            file_put_contents($realPath, 'video');
            $files[] = new TaskRunFile($realPath);
        }
        $batch = new BatchContext($files);
        $seen = [];
        $batch->setItemReconciler(static function (array $items) use (&$seen, $files): void {
            [$file] = $items;
            // The second file has not moved yet when the first is written.
            $seen[] = [basename($file->getRealPath()), is_file($files[1]->getRealPath())];
        });

        $processor->processBatch($batch);

        self::assertSame([['Show (2020) - S01E01.mkv', true], ['Show (2020) - S01E02.mkv', false]], $seen);
    }

    public function testProcessItemUsesDefaultTrashWhenUnconfigured(): void
    {
        $this->trashDir = '';
        $config = $this->createConfigMock(false);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable());
        $mediaTypeClassifier = new MediaTypeClassifier($libraryRegistry);
        $trashFileMover = new TrashFileMover(
            $config->runOptions(),
            $logger,
            $resultHandler,
            $trashPathProvider,
            $titlePathResolver,
            $mediaTypeClassifier,
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()),
        );
        $processor = new MoveToTrash($config, $logger, $resultHandler, $trashFileMover, self::createStub(LibraryChangeBroadcaster::class), $titlePathResolver, self::createStub(TrashUnmonitorCoordinator::class), new TaskRunOptions());

        $realPath = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01 - Pilot.mkv';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');

        $result = $processor->processItem(new TaskRunFile($realPath));

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertFileDoesNotExist($realPath);
        $this->assertFileExists(dirname($realPath) . '/.trash/MoveToTrash/Show (2020) {tvdb-123}/Season 01/' . basename($realPath) . '.trashed');
    }

    /** A processor over the library on disk, whose trash is the default one in each library. */
    /** @param array<string, mixed> $options the run's task options */
    private function nfoProcessor(?RecordedTrashMoves $moves = null, ?TrashUnmonitorCoordinator $unmonitor = null, array $options = [], ?LibraryChangeBroadcaster $broadcaster = null, bool $dry = false): MoveToTrash
    {
        $this->trashDir = '';
        $config = $this->createConfigMock($dry);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $titlePathResolver = new TitlePathResolver($libraryRegistry, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable(), moves: $moves);
        $trashFileMover = new TrashFileMover($config->runOptions(), $logger, $resultHandler, $trashPathProvider, $titlePathResolver, new MediaTypeClassifier($libraryRegistry), $libraryRegistry, $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()));

        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);

        return new MoveToTrash($config, $logger, $resultHandler, $trashFileMover, $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class), $titlePathResolver, $unmonitor ?? self::createStub(TrashUnmonitorCoordinator::class), $taskRunOptions);
    }

    /**
     * A film's last video takes its folder's movie.nfo and the NFO named for it to the trash, and
     * a video that leaves another behind takes only the NFO named for it.
     */
    public function testAFilmsLastVideoTakesItsNfoFilesToTheTrash(): void
    {
        $folder = $this->moviesDir . '/Sintel (2010)';
        mkdir($folder, 0777, true);
        foreach (['Sintel (2010) [1080p].mkv', 'Sintel (2010) [2160p].mkv', 'Sintel (2010) [1080p].nfo', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $trash = $folder . '/.trash/MoveToTrash/Sintel (2010)/';
        $moves = new RecordedTrashMoves();
        $processor = $this->nfoProcessor($moves);

        self::assertTrue($processor->processItem(new TaskRunFile($folder . '/Sintel (2010) [1080p].mkv'))->isSuccess());

        self::assertFileExists($trash . 'Sintel (2010) [1080p].nfo.trashed');
        self::assertSame(
            TrashCopyRole::TRASHED_WITH,
            $moves->owed[$trash . 'Sintel (2010) [1080p].nfo.trashed']['hint']?->role,
            'The NFO file is recorded as trashed with its video, so the Trash page names the video.',
        );
        self::assertFileExists($folder . '/movie.nfo', 'The movie.nfo stays beside the video that stays.');

        self::assertTrue($processor->processItem(new TaskRunFile($folder . '/Sintel (2010) [2160p].mkv'))->isSuccess());

        self::assertFileDoesNotExist($folder . '/movie.nfo');
        self::assertSame('movie.nfo', file_get_contents($trash . 'movie.nfo.trashed'));
    }

    /**
     * The Delete dialog's Folders mode hands the run a film folder's NFO files as items of their
     * own, and movie.nfo and the NFO named for the video come before it. Each goes to the trash
     * with the video, recorded as trashed with it, so restoring the video puts them back, and an
     * NFO file about something else goes on its own.
     */
    public function testAnNfoItemBeforeItsVideoGoesToTheTrashWithIt(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'Zodiac (2007).nfo', 'movie.nfo', 'extras.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $trash = $folder . '/.trash/MoveToTrash/Zodiac (2007)/';
        $moves = new RecordedTrashMoves();
        $files = [];
        foreach (['Zodiac (2007).nfo', 'extras.nfo', 'movie.nfo', 'Zodiac (2007).mkv'] as $index => $name) {
            $file = new TaskRunFile($folder . '/' . $name);
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 70 + $index]);
            $files[$name] = $file;
        }
        $batch = new BatchContext(array_values($files));

        $this->nfoProcessor($moves)->processBatch($batch);

        foreach (['Zodiac (2007).nfo', 'movie.nfo'] as $name) {
            self::assertFileDoesNotExist($folder . '/' . $name);
            $hint = $moves->owed[$trash . $name . '.trashed']['hint'] ?? null;
            self::assertInstanceOf(TrashRecordHint::class, $hint);
            self::assertSame(TrashCopyRole::TRASHED_WITH, $hint->role, $name . ' goes as trashed with the video.');
            self::assertSame(73, $hint->mediaFileId, $name . ' names the video.');
            $outcome = $batch->getOutcome($files[$name]);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->changed, $name . ' went to the trash, so its row says it changed.');
            self::assertSame('Moved to the trash with Zodiac (2007).mkv', $outcome->report?->summary);
            self::assertSame(73, $files[$name]->getItemDataValue(\App\Tasks\Batch\Processors\OutputFileReconciler::TRASHED_WITH_ITEM), $name . ' takes no trash entry of its own.');
            self::assertSame([PathNormalizer::normalize($trash . $name . '.trashed')], array_map(static fn($output): string => PathNormalizer::normalize($output->path), $outcome->outputs));
        }
        self::assertNotSame(TrashCopyRole::TRASHED_WITH, $moves->owed[$trash . 'extras.nfo.trashed']['hint']?->role, 'An NFO file no video takes goes on its own.');
        self::assertTrue($batch->getOutcome($files['Zodiac (2007).mkv'])?->changed);
    }

    /**
     * An NFO item that comes after its video in the run went to the trash with the video already,
     * and its row says so and counts it changed, rather than that it was gone before its turn.
     */
    public function testAnNfoItemAfterItsVideoSaysItWentWithIt(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/Zodiac (2007).mkv'), new TaskRunFile($folder . '/movie.nfo')];
        $files[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 82]);
        $files[1]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 81]);
        $batch = new BatchContext($files);
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves)->processBatch($batch);

        self::assertFileDoesNotExist($folder . '/movie.nfo');
        $outcome = $batch->getOutcome($files[1]);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('Moved to the trash with Zodiac (2007).mkv', $outcome->report?->summary);
        self::assertSame('Zodiac (2007).mkv', $outcome->report->trashedWithVideo());
        self::assertSame(82, $files[1]->getItemDataValue(\App\Tasks\Batch\Processors\OutputFileReconciler::TRASHED_WITH_ITEM));
        self::assertSame(TrashCopyRole::TRASHED_WITH, $moves->owed[$folder . '/.trash/MoveToTrash/Zodiac (2007)/movie.nfo.trashed']['hint']?->role);
    }

    /**
     * A dry run says of an NFO item what a real run does with it, before its video and after it.
     *
     * @param list<string> $order
     */
    #[\PHPUnit\Framework\Attributes\TestWith([['movie.nfo', 'Zodiac (2007).mkv']], 'before its video')]
    #[\PHPUnit\Framework\Attributes\TestWith([['Zodiac (2007).mkv', 'movie.nfo']], 'after its video')]
    public function testADryRunSaysAnNfoItemWouldGoWithItsVideo(array $order): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        $files = [];
        foreach ($order as $name) {
            file_put_contents($folder . '/' . $name, $name);
            $files[$name] = new TaskRunFile($folder . '/' . $name);
        }
        $batch = new BatchContext(array_values($files));

        $this->nfoProcessor(dry: true)->processBatch($batch);

        self::assertFileExists($folder . '/movie.nfo');
        $outcome = $batch->getOutcome($files['movie.nfo']);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would move to the trash with Zodiac (2007).mkv', $outcome->report?->summary);
    }

    /**
     * On a disk that ignores letter case, as NTFS does, an NFO file named like the video in other
     * letters goes to the trash with it, recorded as trashed with it so restoring the video puts it
     * back, both when the video goes alone and when the run is given the NFO file too. On lab guest
     * 1488, 767 saw "zodiac alone (2007).nfo" stay beside "ZODIAC ALONE (2007).MKV". Read on the
     * disk the tests run on, so it runs only where that disk ignores case.
     */
    public function testAnNfoFileInOtherLettersGoesWithItsVideoOnADiskThatIgnoresCase(): void
    {
        $folder = $this->moviesDir . '/ZODIAC ALONE (2007)';
        mkdir($folder, 0777, true);
        foreach (['ZODIAC ALONE (2007).MKV', 'zodiac alone (2007).nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        if (!\App\Core\Files\FolderCase::ignoresCase($folder, ['ZODIAC ALONE (2007).MKV'])) {
            self::markTestSkipped('The disk the tests run on tells letter case apart.');
        }
        $trash = $folder . '/.trash/MoveToTrash/ZODIAC ALONE (2007)/';
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves)->processBatch(new BatchContext([new TaskRunFile($folder . '/ZODIAC ALONE (2007).MKV')]));

        self::assertFileDoesNotExist($folder . '/zodiac alone (2007).nfo');
        $hint = $moves->owed[$trash . 'zodiac alone (2007).nfo.trashed']['hint'];
        self::assertNotNull($hint);
        self::assertSame(TrashCopyRole::TRASHED_WITH, $hint->role);

        foreach (['ZODIAC ALONE (2007).MKV', 'zodiac alone (2007).nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/zodiac alone (2007).nfo'), new TaskRunFile($folder . '/ZODIAC ALONE (2007).MKV')];
        $files[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 81]);
        $files[1]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 82]);
        $batch = new BatchContext($files);

        $this->nfoProcessor($moves)->processBatch($batch);

        self::assertSame('Moved to the trash with ZODIAC ALONE (2007).MKV', $batch->getOutcome($files[0])?->report?->summary);
        self::assertSame(82, $files[0]->getItemDataValue(\App\Tasks\Batch\Processors\OutputFileReconciler::TRASHED_WITH_ITEM));
    }

    /**
     * An NFO item whose video the run refuses goes to the trash as an item of its own, as it did
     * before NFO items went with their video, because no video of the run takes it.
     */
    public function testAnNfoItemWhoseVideoIsRefusedGoesOnItsOwn(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $unmonitor = self::createStub(TrashUnmonitorCoordinator::class);
        // Radarr refuses the video alone, so movie.nfo would be free to go if nothing tied it to the video.
        $unmonitor->method('plan')->willReturnCallback(static function (string $titlePath, array $files): TrashUnmonitorPlan {
            $refusals = [];
            foreach ($files as $key => $file) {
                if (is_int($key) && is_array($file) && is_string($file['path'] ?? null) && str_ends_with($file['path'], '.mkv')) {
                    $refusals[$key] = 'Radarr could not be reached.';
                }
            }

            return new TrashUnmonitorPlan(titlePath: $titlePath, target: null, unmonitor: [], itemsByKey: [], mediaFileIds: [], refusals: $refusals, notes: [], connectionId: null);
        });
        $unmonitor->method('apply')->willReturn(Result::noOp('Nothing to unmonitor.'));
        $files = [new TaskRunFile($folder . '/movie.nfo'), new TaskRunFile($folder . '/Zodiac (2007).mkv')];
        $batch = new BatchContext($files);
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves, $unmonitor, ['unmonitor_in_media_manager' => true])->processBatch($batch);

        self::assertFileExists($folder . '/Zodiac (2007).mkv');
        self::assertTrue($batch->getOutcome($files[1])?->isFailed());
        self::assertTrue($batch->getOutcome($files[0])?->changed);
        self::assertNotSame(TrashCopyRole::TRASHED_WITH, $moves->owed[$folder . '/.trash/MoveToTrash/Zodiac (2007)/movie.nfo.trashed']['hint']?->role);
    }

    /**
     * An NFO item that waited for its video goes to the trash on its own when the video then fails
     * to move, as one whose video is refused does, recorded as a file of its own so restoring it
     * puts it back, and its row says it moved.
     */
    public function testAnNfoItemWhoseVideoFailsGoesOnItsOwn(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/movie.nfo'), new TaskRunFile($folder . '/Zodiac (2007).mkv')];
        $files[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 81]);
        $files[1]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 82]);
        // The video leaves its folder just before its move, so the move fails.
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('removingFile')->willReturnCallback(static function (string $path): void {
            if (str_ends_with($path, '.mkv')) {
                unlink($path);
            }
        });
        $batch = new BatchContext($files);
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves, broadcaster: $broadcaster)->processBatch($batch);

        self::assertTrue($batch->getOutcome($files[1])?->isFailed(), 'The video failed to move.');
        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed, 'movie.nfo went to the trash on its own.');
        self::assertSame('Moved to the trash', $outcome->report?->summary);
        self::assertFileDoesNotExist($folder . '/movie.nfo');
        $hint = $moves->owed[$folder . '/.trash/MoveToTrash/Zodiac (2007)/movie.nfo.trashed']['hint'] ?? null;
        self::assertInstanceOf(TrashRecordHint::class, $hint);
        self::assertNotSame(TrashCopyRole::TRASHED_WITH, $hint->role, 'It is recorded as a file of its own, so restoring it puts it back.');
        self::assertSame(81, $hint->mediaFileId);
    }

    /**
     * The video claims the NFO files that wait for it, so a Block Move to Trash policy on the NFO
     * file holds the video, and the NFO file takes the video's result and stays rather than going
     * to the trash on its own.
     */
    public function testAProtectedNfoItemHoldsItsVideoAndStays(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/movie.nfo'), new TaskRunFile($folder . '/Zodiac (2007).mkv')];
        $batch = new BatchContext($files);
        $policies = new \Tests\Support\TitleTagPolicyFixture();
        $policies->protect(\App\Core\Utils\PathNormalizer::normalize($folder . '/movie.nfo'), 'protect_destructive');
        $batch->setTitleTagPolicies($policies->service);
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves)->processBatch($batch);

        self::assertFileExists($folder . '/Zodiac (2007).mkv');
        self::assertFileExists($folder . '/movie.nfo');
        self::assertSame('Keep it', $batch->getOutcome($files[1])?->protectedBy);
        self::assertSame('Keep it', $batch->getOutcome($files[0])?->protectedBy);
        self::assertSame([], $moves->owed);
    }

    /**
     * A video whose NFO file comes after it in the run claims the NFO with itself, because the
     * video takes it to the trash, so no other run changes it while it moves.
     */
    public function testAVideoClaimsTheNfoFileItTakesToTheTrash(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'Zodiac (2007).nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/Zodiac (2007).mkv'), new TaskRunFile($folder . '/Zodiac (2007).nfo')];
        $files[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 82]);
        $files[1]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 81]);
        $claimed = [];
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along) use (&$claimed): Result {
            $claimed[] = [$path, $along];

            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturn(Result::success());
        $batch = new BatchContext($files);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 82, new TaskDeadline(new SettableMonotonicClock())));

        $this->nfoProcessor(new RecordedTrashMoves())->processBatch($batch);

        self::assertSame([[$folder . '/Zodiac (2007).mkv', [$folder . '/Zodiac (2007).nfo']]], $claimed);
        self::assertSame('Moved to the trash with Zodiac (2007).mkv', $batch->getOutcome($files[1])?->report?->summary);
    }

    /**
     * An NFO item whose video another app deleted before the video's turn, as Radarr deletes the
     * file an upgrade replaces, goes to the trash on its own under the claim the video took for
     * it, rather than stay with the deleted video's result.
     */
    public function testAnNfoItemWhoseVideoWasDeletedGoesOnItsOwn(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/movie.nfo'), new TaskRunFile($folder . '/Zodiac (2007).mkv')];
        $files[0]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 81]);
        $files[1]->setDbIdentityResolver(static fn(): array => ['media_file_id' => 82]);
        // The video is deleted as the run claims it, so the claim finds it gone.
        $claimed = [];
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along) use (&$claimed): Result {
            $claimed[] = [$path, $along];
            if ($path !== null && str_ends_with($path, '.mkv')) {
                unlink($path);
            }

            return Result::successWithBool(true);
        });
        $queue->method('releaseFileClaim')->willReturn(Result::success());
        $batch = new BatchContext($files);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 82, new TaskDeadline(new SettableMonotonicClock())));
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves)->processBatch($batch);

        self::assertSame([[$folder . '/Zodiac (2007).mkv', [$folder . '/movie.nfo']]], $claimed, 'The video claimed movie.nfo with itself.');
        self::assertSame('Moved or deleted before the change started', $batch->getOutcome($files[1])?->report?->summary);
        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed, 'movie.nfo went to the trash on its own.');
        self::assertSame('Moved to the trash', $outcome->report?->summary);
        self::assertFileDoesNotExist($folder . '/movie.nfo');
        $hint = $moves->owed[$folder . '/.trash/MoveToTrash/Zodiac (2007)/movie.nfo.trashed']['hint'] ?? null;
        self::assertInstanceOf(TrashRecordHint::class, $hint);
        self::assertSame(81, $hint->mediaFileId);
    }

    /**
     * An NFO item that waited for its video stays in its folder when the run stops before it
     * reaches the video, and its row says so rather than that it goes to the trash.
     */
    public function testAnNfoItemWhoseVideoTheRunNeverReachesSaysItStayed(): void
    {
        $folder = $this->moviesDir . '/Zodiac (2007)';
        mkdir($folder, 0777, true);
        foreach (['Zodiac (2007).mkv', 'movie.nfo'] as $name) {
            file_put_contents($folder . '/' . $name, $name);
        }
        $files = [new TaskRunFile($folder . '/movie.nfo'), new TaskRunFile($folder . '/Zodiac (2007).mkv')];
        $batch = new BatchContext($files);
        // Stop is asked once the first file is done.
        $batch->setDeadline(new class (new \App\Core\Utils\SystemMonotonicClock()) extends \App\Tasks\Execution\TaskDeadline {
            private int $asked = 0;

            #[\Override]
            public function stopAsked(): bool
            {
                return ++$this->asked > 1;
            }
        });
        $moves = new RecordedTrashMoves();

        $this->nfoProcessor($moves)->processBatch($batch);

        self::assertFileExists($folder . '/movie.nfo');
        self::assertFileExists($folder . '/Zodiac (2007).mkv');
        self::assertNull($batch->getOutcome($files[1]), 'The video was not reached.');
        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertFalse($outcome->changed);
        self::assertSame('Stayed in its folder, because the run stopped before it reached Zodiac (2007).mkv', $outcome->report?->summary);
        self::assertSame([], $moves->owed);
    }

    public function testDoFileLevelProcessDoesNotMoveFileDuringDryRun(): void
    {
        $config = $this->createConfigMock(true);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable());
        $mediaTypeClassifier = new MediaTypeClassifier($libraryRegistry);
        $trashFileMover = new TrashFileMover(
            $config->runOptions(),
            $logger,
            $resultHandler,
            $trashPathProvider,
            $titlePathResolver,
            $mediaTypeClassifier,
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()),
        );
        $processor = new MoveToTrash($config, $logger, $resultHandler, $trashFileMover, self::createStub(LibraryChangeBroadcaster::class), $titlePathResolver, self::createStub(TrashUnmonitorCoordinator::class), new TaskRunOptions());

        $realPath = $this->seriesDir . '/DOCUMENTARY-SD/Show/Season 01/Show - S01E01.mkv';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');
        $taskRunFile = new TaskRunFile($realPath);


        $batchCtx = new BatchContext([$taskRunFile]);
        $processor->processBatch($batchCtx);

        $this->assertFileExists($realPath);
        $this->assertSame($realPath, $taskRunFile->getRealPath());
        $outcome = $batchCtx->getOutcome($taskRunFile);
        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->wouldChange);
        $this->assertFalse($outcome->changed);
        $this->assertFalse($outcome->needsUpdate);
    }

    /** The trash report names the move and any completed unmonitor. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $dry = $case === 'dry';
        $coordinator = self::createStub(TrashUnmonitorCoordinator::class);
        $coordinator->method('plan')->willReturnCallback(self::episodePlan(...));
        $coordinator->method('apply')->willReturn($case === 'unmonitor failure' ? Result::commandFailure('remote tool /private/file') : Result::success());
        $transfer = $case === 'move failure' ? FileTransferFactory::readOnlyUnder($this->trashDir) : FileTransferFactory::sameDevice();
        [$batch, $file] = $this->trashOneFile(
            $this->createConfigMock($dry),
            self::createStub(LibraryChangeBroadcaster::class),
            $coordinator,
            ['unmonitor_in_media_manager' => in_array($case, ['unmonitored', 'unmonitor failure'], true)],
            transfer: $transfer,
        );
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        $failed = in_array($case, ['unmonitor failure', 'move failure'], true);
        self::assertSame($failed ? \App\Tasks\Batch\Results\ItemResolution::Failed : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(!$dry && !$failed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame(match ($case) {
            'dry' => 'Would move to the trash',
            'unmonitor failure' => 'Could not prepare the file for the trash',
            'move failure' => 'Could not move the file to the trash',
            default => 'Moved to the trash',
        }, $outcome->report?->summary);
        if ($case === 'unmonitored') {
            self::assertSame('Unmonitored in the media manager', $outcome->report->details[0]->text);
        }
        if ($case === 'unmonitor failure') {
            self::assertStringNotContainsString('/private', $outcome->report->summary);
            self::assertStringContainsString('remote tool', $outcome->report->details[0]->text);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['moved', 'dry', 'unmonitored', 'unmonitor failure', 'move failure'] as $case) {
            yield $case => [$case];
        }
    }

    /**
 * @return Config&Stub
 */
    private function createConfigMock(bool $isDryRun, bool $ask = false): Config
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $config->method('getScriptName')->willReturn('move_to_trash');
        $runOptions->method('isDryRun')->willReturn($isDryRun);
        $runOptions->method('getDirectories')->willReturn([]);
        // Defaults to false, matching the engine baseline: a run that was never told to
        // notify must not. See docs/CONNECTIONS.md "Scan requests".
        $runOptions->method('isAskConnectionsToRescan')->willReturn($ask);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return $config;
    }

    /**
 * Trash one real file through a real batch. The broadcaster and the unmonitor processor
 * carry the test's expectations, and the batch, its file and the file's path come back so
 * the outcome can be asserted too.
 *
 * @param LibraryChangeBroadcaster $broadcaster the mock carrying this test's expectation
 * @param array<string, mixed> $options the run's task options
 * @return array{0: BatchContext, 1: TaskRunFile, 2: string}
 */
    private function trashOneFile(
        Config $config,
        LibraryChangeBroadcaster $broadcaster,
        ?TrashUnmonitorCoordinator $unmonitor = null,
        array $options = [],
        ?string $realPath = null,
        ?\App\Core\Files\FileTransfer $transfer = null,
    ): array {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = self::createStub(ResultHandler::class);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $mediaTypeClassifier = new MediaTypeClassifier($libraryRegistry);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable(), $mediaTypeClassifier, $libraryRegistry);
        $trashFileMover = new TrashFileMover(
            $config->runOptions(),
            $logger,
            $resultHandler,
            $trashPathProvider,
            $titlePathResolver,
            $mediaTypeClassifier,
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, $transfer ?? FileTransferFactory::sameDevice()),
        );
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $processor = new MoveToTrash(
            $config,
            $logger,
            $resultHandler,
            $trashFileMover,
            $broadcaster,
            $titlePathResolver,
            $unmonitor ?? self::createStub(TrashUnmonitorCoordinator::class),
            $taskRunOptions,
        );

        $realPath ??= $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01/Show (2020) - S01E01 - Pilot.mkv';
        if (!is_dir(dirname($realPath))) {
            mkdir(dirname($realPath), 0777, true);
        }
        file_put_contents($realPath, 'video');

        $taskRunFile = new TaskRunFile($realPath);
        $taskRunFile->setDbIdentityResolver(static fn(): array => ['media_file_id' => 41]);
        $batch = new BatchContext([$taskRunFile]);
        $processor->processBatch($batch);

        return [$batch, $taskRunFile, $realPath];
    }

    // The unmonitor before the move

    /** The option off asks the media manager nothing. */
    public function testWithoutTheOptionNothingIsUnmonitored(): void
    {
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('plan');
        $unmonitor->expects(self::never())->method('apply');

        [, , $realPath] = $this->trashOneFile($this->createConfigMock(false), self::createStub(LibraryChangeBroadcaster::class), $unmonitor);

        self::assertFileDoesNotExist($realPath);
    }

    /** The option on plans the file's title, applies the plan, and then trashes the file. */
    public function testTheUnmonitorIsAppliedForTheTitleBeforeTheFileMoves(): void
    {
        $titlePath = $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}';
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::once())->method('plan')
            ->with($titlePath, self::callback(self::isThePilotAlone(...)))
            ->willReturnCallback(self::episodePlan(...));
        $unmonitor->expects(self::once())->method('apply')
            ->with(self::callback(static fn(TrashUnmonitorPlan $plan): bool => $plan->unmonitor === [58]))
            ->willReturn(Result::success('Sonarr no longer monitors episode 58.'));

        [$batch, $file, $realPath] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
        );

        self::assertFileDoesNotExist($realPath);
        self::assertTrue($batch->getOutcome($file)?->changed);
    }

    /** A file the plan refuses stays where it is, and its result says why. */
    public function testARefusedFileStaysInPlace(): void
    {
        $unmonitor = self::createStub(TrashUnmonitorCoordinator::class);
        $unmonitor->method('plan')->willReturnCallback(self::refusingPlan(...));
        $unmonitor->method('apply')->willReturn(Result::noOp('Nothing to unmonitor.'));

        [$batch, $file, $realPath] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
        );

        self::assertFileExists($realPath);
        self::assertTrue($batch->getOutcome($file)?->isFailed());
    }

    /** A failed unmonitor keeps every file of the title in place. */
    public function testAFailedUnmonitorKeepsTheFileInPlace(): void
    {
        $unmonitor = self::createStub(TrashUnmonitorCoordinator::class);
        $unmonitor->method('plan')->willReturnCallback(self::episodePlan(...));
        $unmonitor->method('apply')->willReturn(Result::runtimeFailure('Sonarr could not unmonitor episode 58: HTTP 500.'));

        [$batch, $file, $realPath] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
        );

        self::assertFileExists($realPath);
        self::assertTrue($batch->getOutcome($file)?->isFailed());
    }

    /** A dry run reads and reports the plan, and changes nothing in the media manager. */
    public function testADryRunPlansButNeverApplies(): void
    {
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::once())->method('plan')->willReturnCallback(
            static fn(string $path): TrashUnmonitorPlan => TrashUnmonitorPlan::nothing($path, [], 'Nothing to do.'),
        );
        $unmonitor->expects(self::never())->method('apply');

        [, , $realPath] = $this->trashOneFile(
            $this->createConfigMock(true),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
        );

        self::assertFileExists($realPath);
    }

    /** A Music file goes to the trash under its artist and album, with the trash directory set. */
    public function testAMusicFileIsTrashedUnderItsArtistAndAlbum(): void
    {
        $realPath = $this->musicDir . '/415/41fivin\' (1991)/01 - 41fivin\'.mp3';

        [$batch, $file] = $this->trashOneFile($this->createConfigMock(false), self::createStub(LibraryChangeBroadcaster::class), realPath: $realPath);

        self::assertFileDoesNotExist($realPath);
        self::assertFileExists($this->trashDir . '/MoveToTrash/415/41fivin\' (1991)/01 - 41fivin\'.mp3.trashed');
        self::assertTrue($batch->getOutcome($file)?->changed);
    }

    /** With no trash directory set, a Music file goes to its library's own trash, still under its artist and album. */
    public function testAMusicFileUsesItsLibraryTrashWhenNoneIsSet(): void
    {
        $this->trashDir = '';
        $realPath = $this->musicDir . '/808 State/Gorgeous (1998)/01 - Plan 9.mp3';

        $this->trashOneFile($this->createConfigMock(false), self::createStub(LibraryChangeBroadcaster::class), realPath: $realPath);

        self::assertFileDoesNotExist($realPath);
        self::assertFileExists($this->musicDir . '/.trash/MoveToTrash/808 State/Gorgeous (1998)/01 - Plan 9.mp3.trashed');
    }

    /** The trash's Unmonitor reaches Lidarr for a Music file, and the file moves after it. */
    public function testAMusicFileIsUnmonitoredInLidarrBeforeItMoves(): void
    {
        $realPath = $this->musicDir . '/808 State/Gorgeous (1998)/01 - Plan 9.mp3';
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::once())->method('plan')
            ->with($this->musicDir . '/808 State/Gorgeous (1998)', self::anything())
            ->willReturnCallback(self::albumPlan(...));
        $unmonitor->expects(self::once())->method('apply')
            ->with(self::callback(static fn(TrashUnmonitorPlan $plan): bool => $plan->unmonitor === [178] && is_file($plan->titlePath . '/01 - Plan 9.mp3')))
            ->willReturn(Result::success('Lidarr no longer monitors album 178.'));
        $unmonitor->expects(self::never())->method('afterRestore');

        [$batch, $file] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
            $realPath,
        );

        self::assertFileDoesNotExist($realPath);
        self::assertTrue($batch->getOutcome($file)?->changed);
    }

    /** A file the trash refuses is never unmonitored, because it stays where it is. */
    public function testAFileTheTrashRefusesIsNeverUnmonitored(): void
    {
        $realPath = $this->unknownDir . '/Some Folder/clip.mkv';
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('plan');
        $unmonitor->expects(self::never())->method('apply');

        [$batch, $file] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
            $realPath,
        );

        self::assertFileExists($realPath);
        self::assertStringContainsString('is set to "Unknown"', (string) $batch->getOutcome($file)?->report?->details[0]->text);
    }

    /**
     * A file unmonitored and then not moved is monitored again, because its unmonitor
     * record would otherwise outlive it and only a restore releases one.
     */
    public function testAFileThatStaysAfterItsUnmonitorIsMonitoredAgain(): void
    {
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->method('plan')->willReturnCallback(self::episodePlan(...));
        $unmonitor->method('apply')->willReturn(Result::success('Sonarr no longer monitors episode 58.'));
        $unmonitor->expects(self::once())->method('afterRestore')->with(41)
            ->willReturn(Result::successWithString('Sonarr monitors episode 58 again.'));

        [$batch, $file, $realPath] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
            transfer: FileTransferFactory::readOnlyUnder($this->trashDir),
        );

        self::assertFileExists($realPath);
        self::assertTrue($batch->getOutcome($file)?->isFailed());
    }

    /** A file that moved keeps its unmonitor. */
    public function testAFileThatMovedKeepsItsUnmonitor(): void
    {
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->method('plan')->willReturnCallback(self::episodePlan(...));
        $unmonitor->method('apply')->willReturn(Result::success('Sonarr no longer monitors episode 58.'));
        $unmonitor->expects(self::never())->method('afterRestore');

        [, , $realPath] = $this->trashOneFile(
            $this->createConfigMock(false),
            self::createStub(LibraryChangeBroadcaster::class),
            $unmonitor,
            ['unmonitor_in_media_manager' => true],
        );

        self::assertFileDoesNotExist($realPath);
    }

    /** @param array<int, array{mediaFileId: int|null, path: string}> $files */
    private static function isThePilotAlone(array $files): bool
    {
        return count($files) === 1 && str_ends_with(array_values($files)[0]['path'], 'S01E01 - Pilot.mkv');
    }

    /**
     * A plan that unmonitors episode 58 for the first file.
     *
     * @param array<int, array{mediaFileId: int|null, path: string}> $files
     */
    private static function episodePlan(string $path, array $files): TrashUnmonitorPlan
    {
        return new TrashUnmonitorPlan(
            $path,
            MonitorTarget::Episode,
            [58],
            [(int) array_key_first($files) => [58]],
            array_map(static fn(array $file): ?int => $file['mediaFileId'], $files),
            [],
            ['Sonarr tracks 1 of the 1 trashed files; 1 monitored episodes to unmonitor.'],
            1,
        );
    }

    /**
     * A plan that unmonitors Lidarr album 178 for the first file.
     *
     * @param array<int, array{mediaFileId: int|null, path: string}> $files
     */
    private static function albumPlan(string $path, array $files): TrashUnmonitorPlan
    {
        return new TrashUnmonitorPlan(
            $path,
            MonitorTarget::Album,
            [178],
            [(int) array_key_first($files) => [178]],
            array_map(static fn(array $file): ?int => $file['mediaFileId'], $files),
            [],
            ['Lidarr album 178 to unmonitor.'],
            1,
        );
    }

    /** @param array<int, array{mediaFileId: int|null, path: string}> $files */
    private static function refusingPlan(string $path, array $files): TrashUnmonitorPlan
    {
        return TrashUnmonitorPlan::refuseAll(
            $path,
            array_map(static fn(array $file): ?int => $file['mediaFileId'], $files),
            'Sonarr had no series for this folder at the last sync.',
        );
    }

    // The post-trash broadcast

    // These assert the CALL, which nothing did before. The task passed a hard-coded
    // `true` for the media-server flag, so every trashed file asked Plex to rescan
    // whether or not anybody had opted in. And because the broadcaster was only ever
    // stubbed here, the suite stayed green through the whole of it. A stub records
    // nothing; only a mock with an expectation can fail.

    /**
 * A run that asks tells the media managers and the media servers about the emptied
 * directory, so Sonarr, Radarr or Lidarr sees the file is gone before its own refresh.
 */
    public function testTrashingAsksTheConnectionsAboutTheEmptiedDirectoryWhenTheRunDid(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())
            ->method('afterDelete')
            ->with(
                [$this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01'],
                true,
                true,
                self::callback(fn(array $files): bool => count($files) === 1
                    && is_string($files[0]) && dirname($files[0]) === $this->seriesDir . '/TV-MAIN-SD/Show (2020) {tvdb-123}/Season 01'),
            );

        $broadcaster->expects(self::once())->method('removingFile')->with(self::stringContains('/Season 01/'), true);

        $this->trashOneFile($this->createConfigMock(false, true), $broadcaster);
    }

    /**
 * A run that did not ask still reaches the broadcaster, because the emptied directory is real
 * either way, with both flags `false`, so nothing is sent.
 *
 * Asserting only the armed case above would leave a task that had gone back to
 * passing a literal `true` looking perfectly correct.
 */
    public function testTrashingAsksNoConnectionWhenTheRunDidNot(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())
            ->method('afterDelete')
            ->with(self::anything(), false, false);
        $broadcaster->expects(self::once())->method('removingFile')->with(self::anything(), false);

        $this->trashOneFile($this->createConfigMock(false, false), $broadcaster);
    }

    /** A file is written down before it moves, so a run killed in the move still has it told. */
    public function testAFileIsNamedBeforeItMovesAndTakenBackWhenItStays(): void
    {
        $calls = [];
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterDelete');
        $broadcaster->expects(self::once())->method('removingFile')->willReturnCallback(static function (string $path) use (&$calls): void {
            $calls[] = 'removing ' . basename($path) . (is_file($path) ? ', there' : ', gone');
        });
        $broadcaster->expects(self::once())->method('filePutBack')->willReturnCallback(static function (string $path) use (&$calls): void {
            $calls[] = 'back ' . basename($path) . (is_file($path) ? ', there' : ', gone');
        });

        $this->trashOneFile($this->createConfigMock(false, true), $broadcaster, transfer: FileTransferFactory::readOnlyUnder($this->trashDir));

        self::assertSame(['removing Show (2020) - S01E01 - Pilot.mkv, there', 'back Show (2020) - S01E01 - Pilot.mkv, there'], $calls);
    }

    /** A dry run moves nothing, so there is no emptied directory and nothing to broadcast. */
    public function testADryRunBroadcastsNothing(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterDelete');
        $broadcaster->expects(self::never())->method('removingFile');

        $this->trashOneFile($this->createConfigMock(true, true), $broadcaster);
    }

    /**
 * @return LibraryRegistry&MockObject
 */
    /**
 * A refusal has to name the thing the user can change.
 *
 * Trash only handles Movie and Series paths, deliberately. But "media type" is not a
 * property of the file. It is the *Media Type* dropdown on the library path that covers
 * it, and its default is `Unknown`, which a first-time user has every reason to leave
 * alone. The old sentence, "Not a Movie or Series path. Refusing to trash", was
 * accurate and gave a NAS operator on a fresh install nothing to act on.
 */
    public function testRefusingAnUnknownTypedPathNamesTheSettingRatherThanTheClassification(): void
    {
        $config = $this->createConfigMock(false);
        $libraryRegistry = $this->createLibraryRegistryMock();
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $trashPathProvider = \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable());
        $mover = new TrashFileMover(
            $config->runOptions(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $trashPathProvider,
            $titlePathResolver,
            new MediaTypeClassifier($libraryRegistry),
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()),
        );

        $realPath = $this->unknownDir . '/Some Folder/clip.mkv';
        mkdir(dirname($realPath), 0777, true);
        file_put_contents($realPath, 'video');

        $result = $mover->resolveTarget($realPath, TrashFolder::of('MoveToTrash'));

        self::assertTrue($result->isFailure());
        $message = $result->getMessage();
        self::assertStringContainsString('Media Type', $message, 'the message must name the setting');
        self::assertStringContainsString('Settings', $message, 'and where to change it');
        self::assertStringContainsString(
            str_replace('\\', '/', $this->unknownDir),
            $message,
            'and which library path it is set on',
        );
    }

    /**
     * A work folder has no Media Type dropdown and no library page, so its refusal names the
     * work folder and sends nobody to a setting that does not exist.
     */
    public function testRefusingAWorkFolderFileSaysItIsInAWorkFolder(): void
    {
        $downloads = str_replace('\\', '/', $this->tempRoot . '/Downloads');
        $config = $this->createConfigMock(false);
        $libraryRegistry = FixedLibraryRegistry::of([
            new Library('media', 'Media', '', [new LibraryPath(str_replace('\\', '/', $this->moviesDir), 'movie', 1, null, false)]),
            new Library('downloads', 'Downloads', '', [new LibraryPath($downloads, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));
        $titlePathResolver = new TitlePathResolver($libraryRegistry, $mountMapResolver);
        $mover = new TrashFileMover(
            $config->runOptions(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            \Tests\Support\TrashPathProviderFactory::create($config, $this->createRuntimeContext(), $titlePathResolver, new UniquePathBuilder(), new DirectoryMaker(), FixedDirectoryWriteAccess::allWritable()),
            $titlePathResolver,
            new MediaTypeClassifier($libraryRegistry),
            $libraryRegistry,
            $this->guardedTransfer($this->tempRoot, FileTransferFactory::sameDevice()),
        );

        $result = $mover->resolveTarget($downloads . '/Release/clip.mkv', TrashFolder::of('MoveToTrash'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('in a work folder', $result->getMessage());
        self::assertStringNotContainsString('Settings', $result->getMessage());
    }

    private function createLibraryRegistryMock(): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $configured = [
            new Library('media', 'Media', '', [
                new LibraryPath(str_replace('\\', '/', $this->seriesDir), 'series', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->moviesDir), 'movie', 1, null, false),
                // A configured path left at the default Media Type. What a first-time user
                // has, and the case the refusal message has to speak to.
                new LibraryPath(str_replace('\\', '/', $this->unknownDir), 'unknown', 1, null, false),
                new LibraryPath(str_replace('\\', '/', $this->musicDir), 'music', 2, null, false),
            ]),
        ];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);
        $registry->method('findLibraryPathForPath')->willReturnCallback(function (string $path): ?LibraryPath {
            $normalized = str_replace('\\', '/', $path);
            $unknownRoot = str_replace('\\', '/', $this->unknownDir);
            if (str_starts_with($normalized, $unknownRoot . '/')) {
                return new LibraryPath($unknownRoot, 'unknown', 1, null, false);
            }

            return null;
        });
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
        $registry->method('findLibraryOrWorkFolderPathForPath')->willReturnCallback(function (string $path): ?LibraryPath {
            $normalized = str_replace('\\', '/', $path);
            $musicRoot = str_replace('\\', '/', $this->musicDir);

            return str_starts_with($normalized, $musicRoot . '/') ? new LibraryPath($musicRoot, 'music', 2, null, false) : null;
        });

        return $registry;
    }

    private function createRuntimeContext(): RuntimeProcessContext
    {
        $context = new RuntimeProcessContext();
        $context->setMainProcessName('MoveToTrash');

        return $context;
    }
}
