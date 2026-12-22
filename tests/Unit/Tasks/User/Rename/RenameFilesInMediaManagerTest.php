<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\RemoteRenameWaitFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives the task through processBatch() over real files in a temporary title folder. The
 * Sonarr side is mocked at ServarrProcessor, ServarrCommandProcessor and
 * ServarrFileRenameProcessor, and a mocked RenameFiles renames the file on disk the way
 * Sonarr does, so the task's after-the-fact checks see a real result.
 */
#[AllowMockObjectsWithoutExpectations]
final class RenameFilesInMediaManagerTest extends TestCase
{
    use \Tests\Support\Library\FinishesStoppedRenames;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use ChecksKeptFileRecords;

    use CreatesTemporaryDirectories;

    private ?\Tests\Support\Library\OwedSidecarMovesFactory $owed = null;

    private ?\App\Tasks\Batch\Processors\StoppedMoveLibraryRows $libraryRows = null;

    /** @var array<string, string> The files Shorten Long Paths for Windows shortened, by path, with the names they had. */
    private array $shortened = [];

    /** @var list<list<int>> The files whose series' kept reads each run forgot. */
    private array $forgotten = [];

    private ?\App\MediaManager\MediaManagerScanSyncs $scanSyncs = null;

    private ?\App\Library\Identity\RenumberedItems $items = null;

    private ?\App\Connections\Servarr\Clients\SonarrManualImportClient $manualImport = null;
    private ?\Tests\Support\Library\OwedNameTradesFactory $trades = null;

    /** @var ?list<array<array-key, mixed>> The run's list for Undo, in the order it was written, when the run writes one. */
    private ?array $undoList = null;

    /** How many writes of {@see $undoList} were synced to the disk. */
    private int $undoSyncs = 0;

    /** Whether the run's list for Undo refuses every write, as a data folder on a full disk does. */
    private bool $undoListFails = false;

    /** The engine under the run's file moves, or null for the plain one on one device. */
    private ?\App\Core\Files\FileTransfer $engine = null;

    /** The safety policies of the run's batch, or null for none. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $policies = null;

    private string $titlePath = '';
    private ServarrContext $context;
    private ServarrProcessor&Stub $servarrProcessor;
    private ServarrCommandProcessor&MockObject $commands;
    private ServarrFileRenameProcessor&MockObject $planner;

    protected function setUp(): void
    {
        $this->titlePath = $this->createTemporaryDirectory('rename-mm') . '/Show (2020) {tvdb-1}';
        mkdir($this->titlePath . '/Season 01', 0777, true);

        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $this->context = new ServarrContext($meta, $this->titlePath, 'http://host', 'key', 1, 'Sonarr');

        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(
            Result::successWithObject(new ServarrTitleRef($this->context, 34)),
        );
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->commands->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
    }

    public function testDefaultBatchModeIsTitle(): void
    {
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
    }

    public function testRescanFirstRescansBeforeReadingSuggestionsAndVerifiesThem(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $calls = [];
        $this->commands->expects(self::once())->method('rescanAndWait')->with($this->context, 34)
            ->willReturnCallback(static function () use (&$calls): Result {
                $calls[] = 'rescan';
                return Result::successWithObject(ServarrCommandStatus::Completed);
            });
        $this->planner->expects(self::once())->method('plan')
            ->with(self::anything(), [$file], new MediaManagerRenameAdjustments(), true)
            ->willReturnCallback(static function () use (&$calls): Result {
                $calls[] = 'plan';
                return Result::successWithArray([]);
            });

        $this->runBatch([$file]);

        self::assertSame(['rescan', 'plan'], $calls);
    }

    public function testWithoutRescanFirstNothingIsRescannedOrVerified(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->planner->expects(self::once())->method('plan')
            ->with(self::anything(), [$file], new MediaManagerRenameAdjustments(), false)
            ->willReturn(Result::successWithArray([]));

        $this->runBatch([$file], ['rescan_first' => false]);
    }

    public function testTheDefaultsArePinned(): void
    {
        $attribute = (new \ReflectionClass(RenameFilesInMediaManager::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertTrue($attribute->defaults['rescan_first']);
        self::assertFalse($attribute->defaults['strip_special_characters']);
        self::assertFalse($attribute->defaults['remove_repeated_year']);
        self::assertSame(LongNamesTaskOption::APP_SETTING, $attribute->defaults[LongNamesTaskOption::KEY]);
        self::assertFalse($attribute->defaults['rename_shortened'], 'a shortened file keeps its name unless the run says otherwise');
        self::assertArrayNotHasKey('shorten_long_paths', $attribute->defaults);
        self::assertNotContains('shorten_long_paths', array_column($attribute->optionsSchema, 'key'));
    }

    /** @return iterable<string, array{string, MediaManagerRenameAdjustments}> */
    public static function adjustmentOptions(): iterable
    {
        yield 'strip_special_characters' => ['strip_special_characters', new MediaManagerRenameAdjustments(stripSpecialCharacters: true)];
        yield 'remove_repeated_year' => ['remove_repeated_year', new MediaManagerRenameAdjustments(removeRepeatedYear: true)];
    }

    #[DataProvider('adjustmentOptions')]
    public function testEachAdjustmentOptionTurnsOnItsAdjustmentAlone(string $option, MediaManagerRenameAdjustments $expected): void
    {
        $file = $this->episode('E01.mkv');
        $this->planner->expects(self::once())->method('plan')
            ->with(self::anything(), [$file], $expected, true)
            ->willReturn(Result::successWithArray([]));

        $this->runBatch([$file], [$option => true]);
    }

    public function testARescanThatDoesNotFinishSkipsEveryFileWithTheReason(): void
    {
        $first = $this->episode('E01 [EN+JA].mkv');
        $second = $this->episode('E02 [EN+JA].mkv');
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->commands->method('rescanAndWait')->willReturn(
            Result::runtimeFailure('Sonarr command 7 (RescanSeries) was still queued after 600 seconds.', LogLevel::Warning),
        );
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->planner->expects(self::never())->method('plan');

        $batch = $this->runBatch([$first, $second]);

        foreach ([$first, $second] as $file) {
            $outcome = self::outcome($batch, $file);
            self::assertTrue($outcome->isSkipped());
            self::assertSame('The rescan did not finish', self::summary($outcome));
            self::assertNotNull($outcome->report);
            self::assertStringContainsString('still queued after 600 seconds', $outcome->report->details[0]->text);
        }
        self::assertFileExists($first->getRealPath());
    }

    public function testATitleNoConnectionCoversIsSkippedWithTheReason(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::noOp('No Sonarr or Radarr connection covers "x".'));
        $this->planner->expects(self::never())->method('plan');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('No media manager title could be resolved', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('No Sonarr or Radarr connection', $outcome->report->details[0]->text);
    }

    public function testSonarrRenamesThePlannedFileAndTheMoveIsRecorded(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $newPath = $this->titlePath . '/Season 01/E01 [JA].mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->expects(self::once())->method('renameFilesAndWait')->with($this->context, 34, [1329])
            ->willReturnCallback(static function () use ($file, $newPath): Result {
                rename($file->getRealPath(), $newPath);
                return Result::successWithObject(ServarrCommandStatus::Completed);
            });

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertTrue($outcome->changed);
        self::assertCount(1, $outcome->outputs);
        self::assertSame($newPath, $outcome->outputs[0]->path);
        self::assertSame(OutputKind::Move, $outcome->outputs[0]->kind);
        self::assertSame('Renamed to the name Sonarr suggests', $outcome->report?->summary);
    }

    /**
     * A file whose name Shorten Long Paths for Windows gave it is skipped with that reason while
     * Rename Shortened Files is off, and Sonarr is not asked to rename it, so its long name does
     * not come back.
     */
    public function testAFileShortenLongPathsForWindowsShortenedKeepsItsName(): void
    {
        $file = $this->episode('Show - S01E01 - A Very Long Ti... [x265].mkv');
        $this->shortened = [$file->getRealPath() => 'Show - S01E01 - A Very Long Title That Goes On [x265].mkv'];
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E01 - A Very Long Title That Goes On [x265].mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertFalse($outcome->changed);
        self::assertSame(NameMark::fromStars('*Shorten Long Paths for Windows* gave the file its name, which is kept'), self::summary($outcome));
        self::assertStringContainsString('Its name was Show - S01E01 - A Very Long Title That Goes On [x265].mkv before', $outcome->report?->toLogLine() ?? '');
        self::assertFileExists($file->getRealPath());
    }

    /**
     * Found by 551 on guest 1212: a kept read of Plex outlived a rename, so after Rename in Sonarr
     * the dialog of the server's count read the old file names and matched no file of Tabularr's. A
     * run that renamed a file forgets the kept reads of its series on every media server, so the
     * next look reads the server again.
     */
    public function testARunThatRenamedAFileForgetsTheKeptReadsOfItsSeries(): void
    {
        $file = $this->episode('Show - S01E02 - Bo Fight.mkv');
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 77]);
        $newPath = $this->titlePath . '/Season 01/Show - S01E02 - The Quicksand Girlfriend.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(9, $file->getRealPath(), $newPath)]);
        $this->commands->method('renameFilesAndWait')
            ->willReturnCallback(static function () use ($file, $newPath): Result {
                rename($file->getRealPath(), $newPath);
                return Result::successWithObject(ServarrCommandStatus::Completed);
            });

        self::assertTrue(self::outcome($this->runBatch([$file]), $file)->changed);
        self::assertSame([[77]], $this->forgotten);
    }

    /** A run that renamed no file keeps the kept reads, because every name they read is still on disk. */
    public function testARunThatRenamedNothingKeepsTheKeptReads(): void
    {
        $file = $this->episode('Show - S01E02 - The Quicksand Girlfriend.mkv');
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 77]);
        $this->plan([]);

        $this->runBatch([$file]);

        self::assertSame([], $this->forgotten);
    }

    /** With Rename Shortened Files on, a shortened file is renamed to the name Sonarr suggests like any other. */
    public function testRenameShortenedFilesRenamesAShortenedFile(): void
    {
        $file = $this->episode('Show - S01E01 - A Very Long Ti... [x265].mkv');
        $this->shortened = [$file->getRealPath() => 'Show - S01E01 - A Very Long Title That Goes On [x265].mkv'];
        $newPath = $this->titlePath . '/Season 01/Show - S01E01 - A Very Long Title That Goes On [x265].mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->expects(self::once())->method('renameFilesAndWait')
            ->willReturnCallback(static function () use ($file, $newPath): Result {
                rename($file->getRealPath(), $newPath);
                return Result::successWithObject(ServarrCommandStatus::Completed);
            });

        self::assertTrue(self::outcome($this->runBatch([$file], ['rename_shortened' => true]), $file)->changed);
    }

    public function testASidecarSonarrLeftBehindFollowsTheVideo(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        touch($this->titlePath . '/Season 01/E01 [EN+JA].es.srt');
        $newPath = $this->titlePath . '/Season 01/E01 [JA].mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function () use ($file, $newPath): Result {
            rename($file->getRealPath(), $newPath);
            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        $this->runBatch([$file]);

        self::assertFileExists($this->titlePath . '/Season 01/E01 [JA].es.srt');
        self::assertFileDoesNotExist($this->titlePath . '/Season 01/E01 [EN+JA].es.srt');
    }

    /**
     * Sonarr renames every file named after the video itself, so the library rows of those sidecars
     * follow them once Sonarr answers, as the recovery of a stopped run has them follow, and the
     * next library scan counts none of them as missing. The `.trickplay` folder, which Sonarr leaves,
     * the task renames itself, and its files are outputs of the rename.
     */
    public function testTheLibraryRowsOfTheSidecarsSonarrRenamedFollowThem(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $old = substr($file->getRealPath(), 0, -4);
        $new = $this->titlePath . '/Season 01/E01 [JA]';
        foreach (['.en.srt', '.edl', '-thumb.jpg'] as $ending) {
            file_put_contents($old . $ending, $ending);
        }
        mkdir($old . '.trickplay');
        file_put_contents($old . '.trickplay/0.jpg', 'tile');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $new . '.mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function () use ($old, $new): Result {
            foreach (['.mkv', '.en.srt', '.edl', '-thumb.jpg'] as $ending) {
                rename($old . $ending, $new . $ending);
            }

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $followed = [];
        $this->libraryRows = self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class);
        $this->libraryRows->method('follow')->willReturnCallback(static function (string $from, string $to) use (&$followed): ?\App\Tasks\Batch\Results\MediaMutationFact {
            $followed[basename($from)] = basename($to);

            return null;
        });

        $outcome = self::outcome($this->runBatch([$file]), $file);

        ksort($followed);
        self::assertSame([
            'E01 [EN+JA]-thumb.jpg' => 'E01 [JA]-thumb.jpg',
            'E01 [EN+JA].edl' => 'E01 [JA].edl',
            'E01 [EN+JA].en.srt' => 'E01 [JA].en.srt',
        ], $followed);
        self::assertFileExists($new . '.trickplay/0.jpg');
        self::assertSame([$new . '.mkv', $new . '.trickplay/0.jpg'], array_map(static fn($output): string => $output->path, $outcome->outputs));
    }

    /**
     * The run plans a title's renames from what Sonarr suggests before the first of them, so it writes the
     * moves of the title's files down with one sync before Sonarr is asked to rename any, which a worker
     * killed at any point then leaves in the list for Undo, and each file's own step writes no move again.
     */
    public function testATitlesRenamesAreWrittenDownWithOneSyncBeforeTheFirstIsAsked(): void
    {
        $one = $this->episode('E01 Old.mkv');
        $two = $this->episode('E02 Old.mkv');
        $plan = [
            $one->getRealPath() => MediaManagerFileRename::rename(1329, $one->getRealPath(), $this->titlePath . '/Season 01/E01 New.mkv'),
            $two->getRealPath() => MediaManagerFileRename::rename(1330, $two->getRealPath(), $this->titlePath . '/Season 01/E02 New.mkv'),
        ];
        $this->plan($plan);
        $this->undoList = [];
        $seen = null;
        $this->commands->method('renameFilesAndWait')->willReturnCallback(function (ServarrContext $context, int $itemId, array $fileIds) use ($plan, &$seen): Result {
            $seen ??= [array_column($this->undoList ?? [], 'old_path'), $this->undoSyncs];
            foreach ($plan as $rename) {
                if ($fileIds === [$rename->fileId]) {
                    rename($rename->oldPath, $rename->newPath);
                }
            }

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        $this->runBatch([$one, $two]);

        self::assertSame([[$one->getRealPath(), $two->getRealPath()], 1], $seen, 'both moves are on the disk, with one sync, before Sonarr renames the first');
        self::assertSame([$one->getRealPath(), $two->getRealPath()], array_column($this->undoList, 'old_path'), 'each file\'s own step writes no move again');
        self::assertSame(1, $this->undoSyncs);
    }

    /**
     * The subtitle Sonarr renames with its video is in the run's list for Undo before Sonarr is asked to
     * rename the video, so a worker killed while Sonarr renames leaves Undo knowing the subtitle, and the
     * run writes it down once.
     */
    public function testASidecarSonarrRenamesIsWrittenDownWithItsVideoBeforeSonarrIsAsked(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $old = substr($file->getRealPath(), 0, -4);
        $new = $this->titlePath . '/Season 01/E01 [JA]';
        file_put_contents($old . '.en.srt', 'subtitle');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $new . '.mkv')]);
        $this->undoList = [];
        $seen = null;
        $this->commands->method('renameFilesAndWait')->willReturnCallback(function () use ($old, $new, &$seen): Result {
            $seen = array_column($this->undoList ?? [], 'old_path');
            foreach (['.mkv', '.en.srt'] as $ending) {
                rename($old . $ending, $new . $ending);
            }

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        $this->runBatch([$file]);

        self::assertSame([$old . '.mkv', $old . '.en.srt'], $seen, 'the subtitle is in the list before Sonarr renames, after the video the title\'s plan wrote down ahead');
        self::assertSame([
            ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'],
            ['old_path' => $old . '.en.srt', 'new_path' => $new . '.en.srt', RenameMoveList::SIDECAR_OF_KEY => $new . '.mkv'],
        ], $this->undoList, 'each move is in the list once');
    }

    /**
     * Sonarr gives a second subtitle of one language a file name of its own format, `.2.en.srt` where
     * Tabularr has `.en.2.srt`, so the run finds it in the title's folder by the file itself, and its
     * library row has the new file name when the run ends, with no library scan of the title.
     */
    public function testTheLibraryRowOfASubtitleSonarrNamedInItsOwnFormatFollowsIt(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $old = substr($file->getRealPath(), 0, -4);
        $new = $this->titlePath . '/Season 01/E01 [JA]';
        file_put_contents($old . '.en.srt', 'first');
        file_put_contents($old . '.en.2.srt', 'second');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $new . '.mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function () use ($old, $new): Result {
            rename($old . '.mkv', $new . '.mkv');
            rename($old . '.en.srt', $new . '.en.srt');
            rename($old . '.en.2.srt', $new . '.2.en.srt');

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $followed = [];
        $this->libraryRows = self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class);
        $this->libraryRows->method('follow')->willReturnCallback(static function (string $from, string $to) use (&$followed): ?\App\Tasks\Batch\Results\MediaMutationFact {
            $followed[basename($from)] = basename($to);

            return null;
        });

        $this->runBatch([$file]);

        ksort($followed);
        self::assertSame([
            'E01 [EN+JA].en.2.srt' => 'E01 [JA].2.en.srt',
            'E01 [EN+JA].en.srt' => 'E01 [JA].en.srt',
        ], $followed);
    }

    public function testARenameSonarrReportsCompleteButDidNotMakeIsAFailure(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/E01 [JA].mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $outcome = self::outcome($this->runBatch([$file], [], true), $file);

        self::assertTrue($outcome->isFailed());
        self::assertStringContainsString('reported the rename complete', self::summary($outcome));
    }

    public function testAFailedRenameCommandIsAFailure(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/E01 [JA].mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(Result::commandFailure('Sonarr command 9 (RenameFiles) ended as failed.'));

        $outcome = self::outcome($this->runBatch([$file], [], true), $file);

        self::assertTrue($outcome->isFailed());
        self::assertSame('The rename did not finish', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('ended as failed', $outcome->report->details[0]->text);
    }

    /**
     * The sidecars of a video whose rename Sonarr may still finish go to the next run, which moves
     * them once the video has its new name, though the worker that gave up on it still runs.
     */
    public function testTheSidecarsOfARenameWithNoAnswerFollowTheVideoAtTheNextRun(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $old = substr($file->getRealPath(), 0, -4);
        file_put_contents($old . '.en.srt', 'subtitle');
        $new = $this->titlePath . '/Season 01/E01 [JA]';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $new . '.mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(
            Result::runtimeFailure('Stopped waiting for Sonarr command 9 (RenameFiles) after 3 failed status reads.', LogLevel::Warning),
        );

        self::assertTrue(self::outcome($this->runBatch([$file], [], true), $file)->isSkipped());
        // Sonarr renames the video after the run stopped waiting, and the subtitle it does not track stays.
        rename($file->getRealPath(), $new . '.mkv');
        $owed = $this->owed;
        self::assertNotNull($owed);
        $moved = self::followed(self::stoppedRenames($owed->repository)->finish());

        self::assertSame(1, $moved);
        self::assertSame('subtitle', file_get_contents($new . '.en.srt'));
        self::assertSame(0, $owed->count());
    }

    /**
     * Sonarr reports the rename complete before this host sees the new name, as a share on another
     * host can show the old name for a while, so the sidecars follow at the next run once it does.
     */
    public function testTheSidecarsOfARenameSonarrReportsCompleteBeforeItIsSeenFollowAtTheNextRun(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $old = substr($file->getRealPath(), 0, -4);
        file_put_contents($old . '.en.srt', 'subtitle');
        $new = $this->titlePath . '/Season 01/E01 [JA]';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $new . '.mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        self::assertTrue(self::outcome($this->runBatch([$file], [], true), $file)->isFailed());
        // The new name shows on this host after the run gave up looking for it.
        rename($file->getRealPath(), $new . '.mkv');
        $owed = $this->owed;
        self::assertNotNull($owed);
        $moved = self::followed(self::stoppedRenames($owed->repository)->finish());

        self::assertSame(1, $moved);
        self::assertSame('subtitle', file_get_contents($new . '.en.srt'));
        self::assertSame(0, $owed->count());
    }

    /**
     * A rename with no answer may still happen in Sonarr, so the file is skipped and keeps its name
     * here.
     */
    public function testARenameWithNoAnswerSkipsTheFileWithTheReason(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/E01 [JA].mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(
            Result::runtimeFailure('Stopped waiting for Sonarr command 9 (RenameFiles) after 3 failed status reads.', LogLevel::Warning),
        );

        $outcome = self::outcome($this->runBatch([$file], [], true), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The rename did not finish', self::summary($outcome));
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('after 3 failed status reads', $outcome->report->details[0]->text);
        self::assertFileExists($file->getRealPath());
    }

    public function testAPlannedSkipIsSkippedWithItsReasonAndNothingIsSent(): void
    {
        $file = $this->episode('E04 [EN+JA].mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::skip(1331, $file->getRealPath(), 'Sonarr still lists audio languages EN+JA, and the file has ES+JA.')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The suggested name is out of date', self::summary($outcome));
        self::assertStringContainsString('still lists audio languages EN+JA', $outcome->report?->details[0]->text ?? '');
    }

    public function testASuggestionThatLeavesTheTitleFolderIsSkippedAndTheFileStays(): void
    {
        $file = $this->episode('E05.mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::leavesTitleFolder(1332, $file->getRealPath(), 'Sonarr suggests "../../outside/E05.mkv" for "E05.mkv", which is not a path inside the title folder, so the file keeps its name.')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The suggested name leaves the title folder', self::summary($outcome));
        self::assertStringContainsString('not a path inside the title folder', $outcome->report?->details[0]->text ?? '');
        self::assertFileExists($file->getRealPath());
    }

    public function testAFileWithNoSuggestionIsEvaluated(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->plan([]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        self::assertTrue(self::outcome($this->runBatch([$file]), $file)->isEvaluated());
    }

    public function testADryRunReportsTheNameAndRenamesNothing(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/E01 [JA].mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file], [], false, true), $file);

        self::assertTrue($outcome->wouldChange);
        self::assertFileExists($file->getRealPath());
    }

    public function testAnAdjustedNameIsWrittenByTheAppAndTheTitleIsRescannedAfter(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $newPath = $this->titlePath . '/Season 01/E01 short.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->commands->expects(self::exactly(2))->method('rescanAndWait')
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $outcome = self::outcome($this->runBatch([$file], ['remove_repeated_year' => true]), $file);

        self::assertFileExists($newPath);
        self::assertFileDoesNotExist($file->getRealPath());
        self::assertSame($newPath, $outcome->outputs[0]->path ?? null);
        self::assertSame('Renamed to the adjusted name Sonarr suggests', $outcome->report?->summary);
    }

    /**
     * Sonarr leaves a part ending out of the name it gives, so the file keeps its ending: the app
     * writes Sonarr's name with the ending and Sonarr rescans the title after, because Sonarr
     * renames only to its own suggestion.
     */
    public function testAPartEndingSurvivesTheRename(): void
    {
        $file = $this->episode('Show - S01E03 - Old Title - part1.mkv');
        $suggested = $this->titlePath . '/Season 01/Show - S01E03 - New Title.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $suggested)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->commands->expects(self::exactly(2))->method('rescanAndWait')
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $outcome = self::outcome($this->runBatch([$file]), $file);

        $kept = $this->titlePath . '/Season 01/Show - S01E03 - New Title - part1.mkv';
        self::assertFileExists($kept);
        self::assertFileDoesNotExist($suggested);
        self::assertSame($kept, $outcome->outputs[0]->path ?? null);
    }

    /**
     * The second part of an episode is a file Sonarr does not manage, so Sonarr's rename preview
     * gives it no name. It is named from the first part's new name with its own ending, so the two
     * still stack in Plex.
     */
    public function testTheSecondPartIsNamedFromTheFirstPartsNewName(): void
    {
        $first = $this->episode('Show - S01E03 - Old Title - part1.mkv');
        $second = $this->episode('Show - S01E03 - Old Title - part2.mkv');
        $suggested = $this->titlePath . '/Season 01/Show - S01E03 - New Title.mkv';
        $this->plan([$first->getRealPath() => MediaManagerFileRename::rename(1329, $first->getRealPath(), $suggested)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $batch = $this->runBatch([$first, $second]);

        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E03 - New Title - part1.mkv');
        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E03 - New Title - part2.mkv');
        self::assertTrue(self::outcome($batch, $second)->changed);
    }

    /** A part file whose name is Sonarr's with its ending already keeps it, with nothing to rename. */
    public function testAPartFileNamedAsSonarrNamesItIsLeftAsItIs(): void
    {
        $file = $this->episode('Show - S01E03 - New Title - part1.mkv');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E03 - New Title.mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertFalse($outcome->changed);
        self::assertFileExists($file->getRealPath());
        self::assertSame("Sonarr's file naming format already matches this file", self::summary($outcome));
    }

    /**
     * Reorder Files hands the run the episodes a person chose. Sonarr moves every file in
     * one Manual Import before the names are read, so each file gets the name of its new episode, and
     * Tabularr reads the series from Sonarr again after.
     */
    public function testChosenEpisodesMoveTheFilesInOneStepBeforeTheRename(): void
    {
        $first = $this->episode('Show - S01E01 - Murmurations.mkv', 501);
        $second = $this->episode('Show - S01E02 - Pilot.mkv', 502);
        $order = [];
        $this->manualImport([$first, $second]);
        $this->commands->expects(self::once())->method('manualImportAndWait')->willReturnCallback(static function (ServarrContext $context, int $itemId, array $files) use (&$order): Result {
            /** @var list<array{episodeIds: list<int>}> $files */
            $order[] = 'move ' . implode(',', array_map(static fn(array $file): string => implode('+', $file['episodeIds']), $files));

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $this->planner->method('plan')->willReturnCallback(static function () use (&$order, $first, $second): Result {
            $order[] = 'plan';

            return Result::successWithArray([
                $first->getRealPath()  => MediaManagerFileRename::rename(2035, $first->getRealPath(), dirname($first->getRealPath()) . '/Show - S01E02 - Murmurations.mkv'),
                $second->getRealPath() => MediaManagerFileRename::rename(2036, $second->getRealPath(), dirname($second->getRealPath()) . '/Show - S01E01 - Pilot.mkv'),
            ]);
        });
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function (ServarrContext $context, int $itemId, array $fileIds) use ($first, $second): Result {
            $from = $fileIds === [2035] ? $first->getRealPath() : $second->getRealPath();
            rename($from, dirname($from) . ($fileIds === [2035] ? '/Show - S01E02 - Murmurations.mkv' : '/Show - S01E01 - Pilot.mkv'));

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $synced = $this->syncsTitles();
        $placed = [];
        $this->items = $this->createMock(\App\Library\Identity\RenumberedItems::class);
        $this->items->expects(self::exactly(2))->method('place')->willReturnCallback(static function (int $fileId, int $season, array $episodes) use (&$placed): Result {
            $placed[$fileId] = [$season, $episodes];

            return Result::successWithArray([]);
        });

        $this->runBatch([$first, $second], [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes([501 => [1229], 502 => [1228]], [], [501 => [1, 2], 502 => [1, 1]]))->toText()]);

        self::assertSame(['move 1229,1228', 'plan'], $order);
        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E02 - Murmurations.mkv');
        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E01 - Pilot.mkv');
        self::assertSame([[$this->titlePath]], $synced->getArrayCopy());
        self::assertSame([501 => [1, [2]], 502 => [1, [1]]], $placed, 'Tabularr puts each moved file on its new episode, also where Sonarr kept its name');
    }

    /** A move Sonarr refuses renames no file of the series, so no file gets another episode's name. */
    public function testAMoveSonarrRefusesRenamesNothing(): void
    {
        $file = $this->episode('Show - S01E01 - Murmurations.mkv', 501);
        $this->manualImport([$file]);
        $this->commands->method('manualImportAndWait')->willReturn(Result::commandFailure('Sonarr answered 500'));
        $this->planner->expects(self::never())->method('plan');
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file], [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes([501 => [1229]]))->toText()]), $file);

        self::assertFileExists($file->getRealPath());
        self::assertSame('Sonarr did not move the files to the episodes chosen for them', self::summary($outcome));
    }

    /**
     * Two files a person chose as the parts of one episode: part 1 moves to the episode and gets
     * Sonarr's name with " - part1", and part 2, which Sonarr still has on its old episode, is named
     * from part 1's new name with " - part2", whatever Sonarr suggests for it.
     */
    public function testFilesChosenAsPartsGetPartEndings(): void
    {
        $first = $this->episode('Show - S01E03 - Crowd.mkv', 503);
        $second = $this->episode('Show - S01E07 - Crowd continued.mkv', 507);
        $this->manualImport([$first, $second]);
        $this->commands->expects(self::once())->method('manualImportAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->plan([
            $first->getRealPath()  => MediaManagerFileRename::rename(2037, $first->getRealPath(), dirname($first->getRealPath()) . '/Show - S01E05 - A Crowd of Demons.mkv'),
            $second->getRealPath() => MediaManagerFileRename::rename(2038, $second->getRealPath(), dirname($second->getRealPath()) . '/Show - S01E07 - Downward Spiral.mkv'),
        ]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->syncsTitles();
        $parted = [];
        $this->items = $this->items($parted);

        $this->runBatch([$first, $second], [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes([503 => [1232]], [[503, 507]]))->toText()]);

        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E05 - A Crowd of Demons - part1.mkv');
        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E05 - A Crowd of Demons - part2.mkv');
        self::assertFileDoesNotExist($this->titlePath . '/Season 01/Show - S01E07 - Downward Spiral.mkv');
        self::assertSame([503 => 1, 507 => 2], $parted, 'each file\'s item becomes its part of the episode, so Join Video Parts finds the parts in the library');
    }

    /**
     * Part 1 of a group a person chose may already have the name Sonarr gives its episode, so Sonarr
     * suggests no new one. It still gets " - part1", so the two parts stack and Sonarr's rescan
     * leaves part 2 to Tabularr, as measured on a lab Sonarr.
     */
    public function testPartOneWhoseNameSonarrKeepsStillGetsItsEnding(): void
    {
        $first = $this->episode('Show - S01E07 - Downward Spiral.mkv', 507);
        $second = $this->episode('Show - S01E06 - Diabolic.mkv', 506);
        $this->plan([]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->syncsTitles();

        $this->runBatch([$first, $second], [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes([], [[507, 506]]))->toText()]);

        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E07 - Downward Spiral - part1.mkv');
        self::assertFileExists($this->titlePath . '/Season 01/Show - S01E07 - Downward Spiral - part2.mkv');
    }

    /**
     * A suggested name past 255 bytes follows the Long Name Handling setting by default. The app
     * writes the shortened name, because Sonarr renames only to its own suggestion, and the
     * title is rescanned after.
     */
    public function testALongSuggestedNameIsShortenedAndWrittenByTheApp(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $suggested = $this->titlePath . '/Season 01/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $suggested)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->commands->expects(self::exactly(2))->method('rescanAndWait')
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertTrue($outcome->changed);
        $written = $outcome->outputs[0]->path;
        self::assertSame(dirname($suggested), dirname($written));
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $written);
        self::assertLessThanOrEqual(255, strlen(basename($written)));
        self::assertFileExists($written);
        self::assertFileDoesNotExist($file->getRealPath());
        self::assertSame(
            'Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ' . basename($suggested) . ' became ' . basename($written),
            $outcome->report?->details[0]->text,
        );
    }

    /** The Long Name Handling option overrides the setting, so Refuse skips the file and asks Sonarr for nothing. */
    public function testTheLongNamesOptionRefusesALongSuggestedName(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $suggested = $this->titlePath . '/Season 01/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $suggested)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file], ['rescan_first' => false, LongNamesTaskOption::KEY => 'refuse']), $file);

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The new name is too long', $outcome->report?->summary);
        self::assertStringEndsWith(NameMark::fromStars('the *Long Name Handling* option of this task.'), $outcome->report->details[0]->text);
        self::assertFileExists($file->getRealPath());
    }

    /** Fit Windows paths cuts a suggestion past the app's Windows Path Limit, which the old checkbox did. */
    public function testFitWindowsPathsShortensASuggestionPastThePathLimit(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $suggested = $this->titlePath . '/Season 01/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 8)) . ' [WEBDL-1080p]-GRP.mkv';
        self::assertLessThan(255, strlen(basename($suggested)));
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $suggested)]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $limit = strlen($suggested) - 20;

        $outcome = self::outcome($this->runBatch([$file], ['rescan_first' => false, LongNamesTaskOption::KEY => 'fit_windows_paths'], windowsPathLimit: $limit), $file);

        self::assertTrue($outcome->changed);
        $written = $outcome->outputs[0]->path;
        self::assertStringEndsWith('... [WEBDL-1080p]-GRP.mkv', $written);
        self::assertLessThanOrEqual($limit - strlen('.en.forced'), strlen($written));
    }

    /**
     * The sidecar follows under the run's Long Name Handling choice rather than the setting. Under
     * the setting's Fit Windows Paths its path would pass the limit and it would stay behind.
     */
    public function testASidecarFollowsUnderTheLongNamesOptionRatherThanTheSetting(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        touch($this->titlePath . '/Season 01/E01 [EN+JA].es.srt');
        $newPath = $this->titlePath . '/Season 01/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 8)) . ' [WEBDL-1080p]-GRP.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function () use ($file, $newPath): Result {
            rename($file->getRealPath(), $newPath);
            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        $this->runBatch(
            [$file],
            ['rescan_first' => false, LongNamesTaskOption::KEY => 'fit_file_names'],
            windowsPathLimit: strlen($newPath),
            longNamesSetting: 'fit_windows_paths',
        );

        self::assertFileExists(substr($newPath, 0, -strlen('.mkv')) . '.es.srt');
        self::assertFileDoesNotExist($this->titlePath . '/Season 01/E01 [EN+JA].es.srt');
    }

    /** The run's title completion tells the media servers, once, from this flag. */
    public function testARenameIsMarkedAsNeedingAnUpdate(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $newPath = $this->titlePath . '/Season 01/E01 [JA].mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $newPath)]);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function () use ($file, $newPath): Result {
            rename($file->getRealPath(), $newPath);
            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        self::assertTrue(self::outcome($this->runBatch([$file]), $file)->needsUpdate);
    }


    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'already named' => ['unchanged', "Archive TV's file naming format already matches this file"];
        yield 'planned skip' => ['skip', 'The suggested name is out of date'];
        yield 'dry run' => ['dry', 'Would rename to the name Archive TV suggests'];
        yield 'renamed' => ['changed', 'Renamed to the name Archive TV suggests'];
        yield 'command failed' => ['failed', 'The rename did not finish'];
        yield 'command timeout' => ['timeout', 'The rename did not finish'];
        yield 'missing result' => ['missing', 'The media manager reported the rename complete, but the file is missing'];
        yield 'plan failed' => ['plan', 'Could not read the suggested file names'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary): void
    {
        $dir = $this->createTemporaryDirectory('manager-report');
        $source = $dir . '/Show - S01E01 - TBA - 1080p.mkv';
        $destination = $dir . '/Show - S01E01 - Finale - 1080p.mkv';
        file_put_contents($source, 'video');
        $file = new TaskRunFile($source);
        $plan = $path === 'unchanged' ? [] : [$source => ($path === 'skip'
            ? \App\MediaManager\Models\MediaManagerFileRename::skip(12, $source, 'The suggested name is unavailable.')
            : \App\MediaManager\Models\MediaManagerFileRename::rename(12, $source, $destination))];
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
        $this->planner->method('plan')->willReturn($path === 'plan' ? Result::commandFailure('planner /private/video.mkv') : Result::successWithArray($plan));
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->commands->expects(self::never())->method('rescanAndWait');
        $called = in_array($path, ['changed', 'failed', 'timeout', 'missing'], true);
        $this->commands->expects($called ? self::once() : self::never())->method('renameFilesAndWait')
            ->willReturnCallback(static function () use ($path, $source, $destination): Result {
                if ($path === 'changed') {
                    rename($source, $destination);
                }
                return match ($path) {
                    'failed' => Result::commandFailure('command /private/video.mkv ended as failed'),
                    'timeout' => Result::runtimeFailure('command /private/video.mkv was still queued'),
                    default => Result::successWithObject(\App\Connections\Servarr\Models\ServarrCommandStatus::Completed),
                };
            });
        $this->context = new ServarrContext($this->context->getMeta(), $this->titlePath, 'http://host', 'key', 1, 'Archive TV');
        $this->servarrProcessor = self::createStub(ServarrProcessor::class);
        $this->servarrProcessor->method('resolveTitle')->willReturn(Result::successWithObject(new ServarrTitleRef($this->context, 34)));
        $task = $this->task(['rescan_first' => false], dryRun: $path === 'dry');
        $batch = new BatchContext([$file]);
        $task->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertSame(in_array($path, ['unchanged', 'dry', 'changed'], true), $outcome->isEvaluated());
        self::assertSame(in_array($path, ['failed', 'missing'], true), $outcome->isFailed());
        self::assertSame(in_array($path, ['skip', 'timeout', 'plan'], true), $outcome->isSkipped());
        self::assertSame([$path === 'changed', $path === 'dry', false], [$outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertStringNotContainsString($dir, $outcome->report->summary);
        self::assertStringNotContainsString('/private', $outcome->report->summary);
        if (in_array($path, ['failed', 'timeout', 'plan'], true)) {
            self::assertStringContainsString('/private/video.mkv', $outcome->report->details[0]->text);
        }
        if ($path === 'missing') {
            self::assertStringContainsString(PathNormalizer::forDisplay($destination), $outcome->report->details[0]->text);
        }
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame($path === 'dry' ? ['New name'] : [], array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $tag->tone);
            self::assertSame('Show - S01E01 - Finale - 1080p.mkv', $tag->items[0]['text']);
        }
        self::assertSame($path === 'changed', file_exists($destination));
    }

    /** @return iterable<string, array{list<int>, array<string, mixed>}> */
    public static function swaps(): iterable
    {
        foreach (['Sonarr writes the names' => [], 'Tabularr writes the names' => ['remove_repeated_year' => true]] as $who => $options) {
            yield 'two files trade names, ' . $who => [[2, 1], $options];
            yield 'three files trade names in a ring, ' . $who => [[2, 3, 1], $options];
            yield 'two pairs, ' . $who => [[2, 1, 4, 3], $options];
            yield 'each file takes the name of the next one, ' . $who => [[2, 3, 4, 5], $options];
            yield 'each file takes the name of the one before, ' . $who => [[0, 1, 2, 3], $options];
            yield 'a file follows a ring, ' . $who => [[2, 3, 1, 5, 6], $options];
        }
    }

    /**
     * Sonarr gives a file no name another file has and answers as if it had. The files of one run are
     * renamed in the order that frees each name first, and the files of a ring trade names, so each
     * is renamed once, with its subtitle, and each has one outcome of its own.
     *
     * @param list<int> $targets The episode whose name each file gets, the first file being episode 1.
     * @param array<string, mixed> $options
     */
    #[DataProvider('swaps')]
    public function testFilesThatWantEachOthersNamesAllGetThem(array $targets, array $options): void
    {
        $files = [];
        $plan = [];
        foreach ($targets as $index => $target) {
            $file = $this->episode('Show - S01E0' . ($index + 1) . '.mkv');
            file_put_contents($file->getRealPath(), 'video ' . ($index + 1));
            file_put_contents(substr($file->getRealPath(), 0, -4) . '.en.srt', 'subtitle ' . ($index + 1));
            $files[] = $file;
            $plan[$file->getRealPath()] = MediaManagerFileRename::rename(100 + $index, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E0' . $target . '.mkv');
        }
        $this->plan($plan);
        $asked = $this->sonarrRenames($plan);
        $this->commands->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $batch = $this->runBatch($files, ['rescan_first' => false, ...$options]);

        foreach ($targets as $index => $target) {
            $name = $this->titlePath . '/Season 01/Show - S01E0' . $target;
            self::assertSame('video ' . ($index + 1), file_get_contents($name . '.mkv'));
            self::assertSame('subtitle ' . ($index + 1), file_get_contents($name . '.en.srt'));
            $outcome = self::outcome($batch, $files[$index]);
            self::assertTrue($outcome->changed, self::summary($outcome));
            self::assertSame([$name . '.mkv', $name . '.en.srt'], array_map(static fn(\App\Tasks\Batch\Results\OutputFile $output): string => $output->path, $outcome->outputs));
        }
        self::assertCount(count($targets) * 2, array_diff((array) scandir($this->titlePath . '/Season 01'), ['.', '..']));
        $ids = $asked->getArrayCopy();
        sort($ids);
        self::assertSame($options === [] ? array_map(static fn(int $index): int => 100 + $index, array_keys($targets)) : [], $ids, 'Sonarr is asked once for each file it names');
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * Sonarr counts each subtitle it finds as one of the episode its name numbers, and with each rename it
     * makes it renames those of every episode of the series after that episode's video, here the video of
     * another file, so what is beside the files waits until Sonarr has renamed their videos. A part of the
     * old name that Sonarr read as the subtitle's title stays in the name it gives, so a subtitle that has
     * its new name before Sonarr's next rename gets it back.
     *
     * @param array<int, int> $targets The episode Sonarr has each file on, by the number in the file's name.
     */
    #[TestWith([[1 => 2, 2 => 1]])]
    #[TestWith([[1 => 2, 2 => 3, 3 => 1]])]
    #[TestWith([[1 => 2, 2 => 3, 3 => 4]])]
    #[TestWith([[1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6]])]
    #[TestWith([[1 => 2, 2 => 1, 3 => 4, 4 => 5]])]
    #[TestWith([[1 => 2, 2 => 1, 3 => 4, 4 => 3]])]
    public function testNoSubtitleGoesWithTheVideoSonarrCountsItFor(array $targets): void
    {
        $path = fn(int $number): string => $this->titlePath . '/Season 01/Show - S01E0' . $number;
        $files = [];
        $plan = [];
        $videos = [];
        foreach ($targets as $number => $target) {
            $files[$number] = $this->episode('Show - S01E0' . $number . '.mkv');
            file_put_contents($path($number) . '.mkv', 'video ' . $number);
            file_put_contents($path($number) . '.en.srt', 'subtitle ' . $number);
            $plan[$path($number) . '.mkv'] = MediaManagerFileRename::rename($number, $path($number) . '.mkv', $path($target) . '.mkv');
            $videos[$target] = $path($number);
        }
        $this->plan($plan);
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function (ServarrContext $context, int $itemId, array $fileIds) use ($path, $targets, &$videos): Result {
            $target = $targets[RowCast::int($fileIds[0] ?? 0)] ?? 0;
            if (is_file($videos[$target] . '.mkv') && !file_exists($path($target) . '.mkv')) {
                rename($videos[$target] . '.mkv', $path($target) . '.mkv');
                $videos[$target] = $path($target);
            }
            foreach ($videos as $episode => $video) {
                if (is_file($path($episode) . '.en.srt')) {
                    rename($path($episode) . '.en.srt', $video . '.1] - Title.en.srt');
                }
            }

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $this->commands->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));

        $batch = $this->runBatch(array_values($files), ['rescan_first' => false]);

        foreach ($targets as $number => $target) {
            self::assertSame('video ' . $number, file_get_contents($path($target) . '.mkv'));
            self::assertSame('subtitle ' . $number, @file_get_contents($path($target) . '.en.srt'));
            self::assertSame([$path($target) . '.mkv', $path($target) . '.en.srt'], array_map(static fn(\App\Tasks\Batch\Results\OutputFile $output): string => $output->path, self::outcome($batch, $files[$number])->outputs));
        }
        self::assertSame(0, $this->trades?->count());
    }

    /** Sonarr may still rename a video it gave no answer about, so what is beside it waits for the next run. */
    public function testWhatIsBesideAVideoSonarrMayStillRenameGoesOnWaiting(): void
    {
        $file = $this->episode('Show - S01E01.mkv');
        $subtitle = $this->titlePath . '/Season 01/Show - S01E01.en.srt';
        file_put_contents($subtitle, 'subtitle');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E02.mkv')]);
        $this->commands->method('renameFilesAndWait')->willReturn(Result::runtimeFailure('Sonarr gave no answer'));

        $this->runBatch([$file], ['rescan_first' => false]);

        self::assertFileDoesNotExist($subtitle);
        self::assertSame(1, $this->trades?->count());
        self::assertTrue($this->trades->repository->all()->getValue()[0]->isHoldAlone());
    }

    /** A file whose new name a file outside the run has keeps its name, says whose name it is, and Sonarr is not asked. */
    public function testANameAFileOutsideTheRunHasIsNotAskedFor(): void
    {
        $file = $this->episode('Show - S01E01.mkv');
        $after = $this->episode('Show - S01E03.mkv');
        $other = $this->episode('Show - S01E02.mkv');
        $this->plan([
            $file->getRealPath()  => MediaManagerFileRename::rename(1, $file->getRealPath(), $other->getRealPath()),
            $after->getRealPath() => MediaManagerFileRename::rename(2, $after->getRealPath(), $file->getRealPath()),
        ]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $batch = $this->runBatch([$file, $after], ['rescan_first' => false]);

        self::assertSame('Another file is named Show - S01E02.mkv, so both files keep their names', self::summary(self::outcome($batch, $file)));
        self::assertTrue(self::outcome($batch, $file)->isSkipped());
        self::assertSame('Another file is named Show - S01E01.mkv, so both files keep their names', self::summary(self::outcome($batch, $after)));
    }

    /** A dry run says what the run would do with files that follow each other, trade names, or meet a name that stays taken. */
    public function testADryRunReadsTheNamesItsOwnRenamesWouldFree(): void
    {
        $files = array_map(fn(int $number): TaskRunFile => $this->episode('Show - S01E0' . $number . '.mkv'), [1, 2, 3, 4, 5, 6]);
        $path = fn(int $number): string => $this->titlePath . '/Season 01/Show - S01E0' . $number . '.mkv';
        $plan = [];
        foreach ([1 => 2, 2 => 1, 3 => 4, 4 => 7, 5 => 6] as $from => $to) {
            $plan[$path($from)] = MediaManagerFileRename::rename($from, $path($from), $path($to));
        }
        $this->plan($plan);

        $batch = $this->runBatch(array_slice($files, 0, 5), ['rescan_first' => false], dryRun: true);

        self::assertSame([true, true, true, true, false], array_map(static fn(TaskRunFile $file): bool => self::outcome($batch, $file)->wouldChange, array_slice($files, 0, 5)));
        self::assertSame('Another file is named Show - S01E06.mkv, so both files keep their names', self::summary(self::outcome($batch, $files[4])));
    }

    /** A trade Sonarr does not begin leaves every file where it was, and each row says what Sonarr answered. */
    public function testATradeSonarrRefusesKeepsBothNames(): void
    {
        $first = $this->episode('Show - S01E01.mkv');
        $second = $this->episode('Show - S01E02.mkv');
        $this->plan([
            $first->getRealPath()  => MediaManagerFileRename::rename(1, $first->getRealPath(), $second->getRealPath()),
            $second->getRealPath() => MediaManagerFileRename::rename(2, $second->getRealPath(), $first->getRealPath()),
        ]);
        $this->commands->expects(self::once())->method('renameFilesAndWait')->willReturn(Result::commandFailure('Sonarr answered 500'));
        file_put_contents($first->getRealPath(), 'video 1');

        $batch = $this->runBatch([$first, $second], ['rescan_first' => false]);

        self::assertSame('video 1', file_get_contents($first->getRealPath()));
        foreach ([$first, $second] as $file) {
            $outcome = self::outcome($batch, $file);
            self::assertTrue($outcome->isSkipped());
            self::assertSame('The rename did not finish', self::summary($outcome));
            self::assertStringContainsString('Sonarr answered 500', (string) ($outcome->report?->details[0] ?? null)?->text);
        }
        self::assertSame(0, $this->trades?->count());
    }

    /** A trade the data folder cannot write down renames no file, Sonarr is not asked, and each file says it could not be renamed. */
    public function testATradeTheDatabaseCannotWriteDownRenamesNoFile(): void
    {
        [$first, $second] = $this->swap();
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->trades = new \Tests\Support\Library\OwedNameTradesFactory();
        self::assertTrue($this->trades->db->exec("CREATE TEMP TRIGGER refuse_trade BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'name-trade' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END"));

        $batch = $this->runBatch([$first, $second], ['rescan_first' => false]);

        self::assertSame(['video 1', 'video 2'], [file_get_contents($first->getRealPath()), file_get_contents($second->getRealPath())]);
        foreach ([$first, $second] as $file) {
            self::assertFalse(self::outcome($batch, $file)->changed);
            self::assertSame('Could not rename the file', self::summary(self::outcome($batch, $file)));
        }
        self::assertSame(0, $this->trades->count());
    }

    /**
     * A share that goes away in the middle of a trade leaves it written down for Finish Stopped Renames, and each file
     * says that its rename did not finish and why.
     */
    public function testATradeAShareLeftHalfDoneWaitsForTheNextRun(): void
    {
        [$first, $second] = $this->swap();
        $this->sonarrRenames($this->plannedSwap($first, $second));
        $this->engine = FileTransferFactory::failingAfterMoves(1, staysAway: true);

        $batch = $this->runBatch([$first, $second], ['rescan_first' => false]);

        foreach ([$first, $second] as $file) {
            $outcome = self::outcome($batch, $file);
            self::assertTrue($outcome->isSkipped());
            self::assertSame('The rename did not finish', self::summary($outcome));
            self::assertStringContainsString('could not be renamed now. another program has it open', (string) ($outcome->report?->details[0] ?? null)?->text);
        }
        self::assertSame(1, $this->trades?->count(), 'the trade stays written down for the next run');
    }

    /** A file of a trade that a safety policy protects keeps every file of the trade at its name, and Sonarr is not asked. */
    public function testATradeWithAProtectedFileRenamesNoFile(): void
    {
        [$first, $second] = $this->swap();
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $fixture = new \Tests\Support\TitleTagPolicyFixture();
        $fixture->protect($second->getRealPath());
        $this->policies = $fixture->service;

        $batch = $this->runBatch([$first, $second], ['rescan_first' => false]);

        self::assertSame(['video 1', 'video 2'], [file_get_contents($first->getRealPath()), file_get_contents($second->getRealPath())]);
        foreach ([$first, $second] as $file) {
            self::assertFalse(self::outcome($batch, $file)->changed);
        }
        self::assertSame(0, $this->trades?->count());
    }

    /**
     * The files beside videos that Sonarr gives other episode numbers cannot be written down, so no file is renamed,
     * Sonarr is not asked, and every subtitle stays beside its video.
     */
    public function testFilesBesideRenumberedVideosThatCannotBeWrittenDownRenameNoFile(): void
    {
        $files = [];
        $plan = [];
        foreach ([1 => 3, 2 => 4] as $number => $to) {
            $files[$number] = $this->episode('Show - S01E0' . $number . '.mkv');
            file_put_contents(substr($files[$number]->getRealPath(), 0, -4) . '.en.srt', 'subtitle ' . $number);
            $plan[$files[$number]->getRealPath()] = MediaManagerFileRename::rename($number, $files[$number]->getRealPath(), $this->titlePath . '/Season 01/Show - S01E0' . $to . '.mkv');
        }
        $this->plan($plan);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->trades = new \Tests\Support\Library\OwedNameTradesFactory();
        self::assertTrue($this->trades->db->exec("CREATE TEMP TRIGGER refuse_hold BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'name-trade' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END"));

        $batch = $this->runBatch(array_values($files), ['rescan_first' => false]);

        foreach ($files as $number => $file) {
            self::assertFileExists($file->getRealPath());
            self::assertSame('subtitle ' . $number, file_get_contents($this->titlePath . '/Season 01/Show - S01E0' . $number . '.en.srt'));
            self::assertFalse(self::outcome($batch, $file)->changed);
        }
        self::assertSame(0, $this->trades->count());
    }

    /** A rename whose entry for Undo cannot be written down is not asked of Sonarr, and the subtitle stays beside its video. */
    public function testAFileWhoseUndoEntryCannotBeWrittenKeepsItsName(): void
    {
        $file = $this->episode('Show - S01E01.mkv');
        $subtitle = $this->titlePath . '/Season 01/Show - S01E01.en.srt';
        file_put_contents($subtitle, 'subtitle');
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(1, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E01 - Pilot.mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->undoList = [];
        $this->undoListFails = true;

        $batch = $this->runBatch([$file], ['rescan_first' => false]);

        self::assertFileExists($file->getRealPath());
        self::assertSame('subtitle', file_get_contents($subtitle));
        self::assertFalse(self::outcome($batch, $file)->changed);
        self::assertSame([], $this->undoList);
    }

    /**
     * Two files that Sonarr has on each other's episodes, with what each holds.
     *
     * @return array{TaskRunFile, TaskRunFile}
     */
    private function swap(): array
    {
        $first = $this->episode('Show - S01E01.mkv');
        $second = $this->episode('Show - S01E02.mkv');
        file_put_contents($first->getRealPath(), 'video 1');
        file_put_contents($second->getRealPath(), 'video 2');
        $this->plan($this->plannedSwap($first, $second));

        return [$first, $second];
    }

    /** @return array<string, MediaManagerFileRename> */
    private function plannedSwap(TaskRunFile $first, TaskRunFile $second): array
    {
        return [
            $first->getRealPath()  => MediaManagerFileRename::rename(1, $first->getRealPath(), $second->getRealPath()),
            $second->getRealPath() => MediaManagerFileRename::rename(2, $second->getRealPath(), $first->getRealPath()),
        ];
    }

    /** Sonarr's Manual Import deletes the subtitles and other files it knows of beside a file it moves to another episode. */
    public function testTheFilesBesideVideosWaitWhileSonarrMovesThem(): void
    {
        $file = $this->episode('Show - S01E01.mkv', 501);
        $subtitle = $this->titlePath . '/Season 01/Show - S01E01.en.srt';
        file_put_contents($subtitle, 'subtitle');
        $this->manualImport([$file]);
        $this->commands->expects(self::once())->method('manualImportAndWait')->willReturnCallback(static function () use ($subtitle): Result {
            self::assertFileDoesNotExist($subtitle);

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });
        $this->plan([]);
        $this->syncsTitles();

        $this->runBatch([$file], [RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES => (new ChosenEpisodes([501 => [1229]], [], [501 => [1, 2]]))->toText()]);

        self::assertSame('subtitle', file_get_contents($subtitle));
    }

    // helpers

    /**
     * Sonarr renaming one file at a time: it moves a file it finds at the path it knows to a name that
     * is free, moves the bytes of nothing else, and answers as if it had done it either way.
     *
     * @param array<string, MediaManagerFileRename> $plan
     * @return \ArrayObject<int, int> The file ids it renamed, in order.
     */
    private function sonarrRenames(array $plan): \ArrayObject
    {
        /** @var \ArrayObject<int, int> $renamed */
        $renamed = new \ArrayObject();
        $this->commands->method('renameFilesAndWait')->willReturnCallback(static function (ServarrContext $context, int $itemId, array $fileIds) use ($plan, $renamed): Result {
            foreach ($plan as $rename) {
                if ($fileIds === [$rename->fileId] && is_file($rename->oldPath) && !file_exists($rename->newPath)) {
                    rename($rename->oldPath, $rename->newPath);
                    $renamed->append($rename->fileId);
                }
            }

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        return $renamed;
    }

    private function episode(string $name, int $mediaFileId = 0): TaskRunFile
    {
        $path = $this->titlePath . '/Season 01/' . $name;
        file_put_contents($path, 'video');
        $file = new TaskRunFile($path);
        if ($mediaFileId > 0) {
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $mediaFileId, 'media_entry_ids' => [], 'title_path' => dirname($path, 2)]);
        }

        return $file;
    }

    /**
     * Has Sonarr's Manual Import list these files as the ones it manages.
     *
     * @param list<TaskRunFile> $files
     */
    private function manualImport(array $files): void
    {
        $listed = [];
        foreach ($files as $index => $file) {
            $listed[] = ['path' => $file->getRealPath(), 'relativePath' => 'Season 01/' . basename($file->getRealPath()), 'episodeFileId' => 2030 + $index, 'quality' => [], 'languages' => []];
        }
        $this->manualImport = self::createStub(\App\Connections\Servarr\Clients\SonarrManualImportClient::class);
        $this->manualImport->method('files')->willReturn(Result::successWithArray($listed));
    }

    /** A Sonarr sync that records the title folders it reads again. */
    /** @return \ArrayObject<int, array<int, string>> */
    private function syncsTitles(): \ArrayObject
    {
        /** @var \ArrayObject<int, array<int, string>> $record */
        $record = new \ArrayObject();
        $sync = self::createStub(\App\MediaManager\MediaManagerScanSync::class);
        $sync->method('types')->willReturn([$this->context->getType()]);
        $sync->method('syncChangedTitles')->willReturnCallback(static function (string $type, array $paths) use ($record): \App\MediaManager\MediaManagerSyncStats {
            /** @var array<int, string> $paths */
            $record->append($paths);

            return new \App\MediaManager\MediaManagerSyncStats();
        });
        $this->scanSyncs = new \App\MediaManager\MediaManagerScanSyncs([$this->context->getType() => $sync]);

        return $record;
    }

    /** @param array<string, MediaManagerFileRename> $plan */
    private function plan(array $plan): void
    {
        $this->planner->method('plan')->willReturn(Result::successWithArray($plan));
    }

    /**
     * @param list<TaskRunFile> $files
     * @param array<string, mixed> $options
     */
    private function runBatch(array $files, array $options = [], bool $notifyMediaServers = false, bool $dryRun = false, int $windowsPathLimit = 259, string $longNamesSetting = 'fit_file_names'): BatchContext
    {
        $batch = new BatchContext($files);
        if ($this->policies !== null) {
            $batch->setTitleTagPolicies($this->policies);
        }
        if ($this->undoList !== null) {
            $batch->setResultRecorder($this->undoListRecorder());
        }
        $this->task($options, $notifyMediaServers, $dryRun, $windowsPathLimit, $longNamesSetting)->processBatch($batch);

        return $batch;
    }

    /** A recorder of job 7 whose list for Undo is {@see $undoList}, which takes items back as the real list does. */
    private function undoListRecorder(): \App\Tasks\Results\TaskResultRecorder
    {
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(function (int $jobId, string $group, string $list, array $item, bool $isSynced = false): Result {
            if ($list === RenameMoveList::LIST_KEY && $this->undoListFails) {
                return Result::databaseFailure('the disk is full');
            }
            if ($list === RenameMoveList::LIST_KEY) {
                $this->undoList[] = $item;
                $this->undoSyncs += $isSynced ? 1 : 0;
            }

            return Result::successWithInt(1);
        });
        $results->method('groupListItemsStartingWith')->willReturnCallback(function (string $group, string $list, string $field, string $prefix): Result {
            $rows = [];
            foreach ($this->undoList ?? [] as $index => $item) {
                if (str_starts_with(\App\Core\Utils\Cast::toString($item[$field] ?? ''), $prefix)) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item, 'since' => null];
                }
            }

            return Result::successWithArray($rows);
        });
        $results->method('rewriteGroupListItem')->willReturnCallback(function (int $jobId, string $group, string $list, int $position, ?array $item): Result {
            if ($item === null && $this->undoList !== null) {
                $this->undoList = array_values(array_diff_key($this->undoList, [$position => true]));
            }

            return Result::successWithInt(1);
        });

        return new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), new SpyLogger(), 7);
    }

    private static function summary(ProcessOutcome $outcome): string
    {
        return $outcome->report === null ? '' : $outcome->report->summary;
    }

    private static function outcome(BatchContext $batch, TaskRunFile $file): ProcessOutcome
    {
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /** @param array<string, mixed> $options */
    private function task(array $options = [], bool $notifyMediaServers = false, bool $dryRun = false, int $windowsPathLimit = 259, string $longNamesSetting = 'fit_file_names'): RenameFilesInMediaManager
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(
            RunOptionsFactory::with(['ask_connections_to_rescan' => $notifyMediaServers, 'dry_run' => $dryRun]),
        );
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($this->titlePath);
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $fileTransfer = $this->temporaryTransfer($this->engine ?? FileTransferFactory::sameDevice());

        return new RenameFilesInMediaManager(
            $config,
            $logger,
            $resultHandler,
            $titlePaths,
            MediaManagerPorts::servarrTitles(MediaManagerPorts::servarrCommands($this->servarrProcessor, $this->commands, $this->planner, $this->manualImport), $logger),
            MediaManagerPorts::servarrRenamers(MediaManagerPorts::servarrCommands($this->servarrProcessor, $this->commands, $this->planner, $this->manualImport)),
            new SidecarFiles($fileTransfer, $resultHandler, FixedLongNameConfig::policy($longNamesSetting, $windowsPathLimit), ($this->owed ??= new \Tests\Support\Library\OwedSidecarMovesFactory())->repository),
            $fileTransfer,
            RemoteRenameWaitFactory::onDisk(),
            FileTransferFactory::renamedNameFitter(windowsPathLimit: $windowsPathLimit),
            $taskRunOptions,
            $this->libraryRows ?? self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class),
            ($this->trades ??= new \Tests\Support\Library\OwedNameTradesFactory())->trades($fileTransfer, $logger),
            $this->shortenedNames(),
            $this->keptOrders(),
            $this->scanSyncs ?? new \App\MediaManager\MediaManagerScanSyncs([]),
            $this->items ?? $this->items(),
            $this->fileRecords(),
        );
    }

    /**
     * Items that answer every placement, and note each file named as a part with its part.
     *
     * @param array<int, int> $parted
     */
    private function items(array &$parted = []): \App\Library\Identity\RenumberedItems
    {
        $items = self::createStub(\App\Library\Identity\RenumberedItems::class);
        $items->method('place')->willReturn(Result::successWithArray([]));
        $items->method('asPart')->willReturnCallback(static function (int $fileId, int $part) use (&$parted): Result {
            $parted[$fileId] = $part;

            return Result::successWithInt($fileId);
        });

        return $items;
    }

    private function keptOrders(): \App\MediaServer\EpisodeOrders\KeptOrderRepository
    {
        $kept = self::createStub(\App\MediaServer\EpisodeOrders\KeptOrderRepository::class);
        $kept->method('forgetSeriesOf')->willReturnCallback($this->forgetSeriesOf(...));

        return $kept;
    }

    /**
     * Records the files whose series' kept reads a run forgot.
     *
     * @param list<int> $fileIds
     * @return Result<int>
     */
    private function forgetSeriesOf(array $fileIds): Result
    {
        $this->forgotten[] = $fileIds;

        return Result::successWithInt(1);
    }

    private function shortenedNames(): \App\Library\Rename\ShortenedFileNameRepository
    {
        $names = self::createStub(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->method('shortenedAmong')->willReturnCallback(
            fn(array $paths): Result => Result::successWithArray(array_filter($this->shortened, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)),
        );

        return $names;
    }

    public function testASecondBatchDoesNotRescanAnUnchangedTitle(): void
    {
        $first = $this->episode('First.mkv');
        $second = $this->episode('Second.mkv');
        $newPath = $this->titlePath . '/Season 01/First renamed.mkv';
        $this->planner->method('plan')->willReturnOnConsecutiveCalls(
            Result::successWithArray([$first->getRealPath() => MediaManagerFileRename::rename(1, $first->getRealPath(), $newPath)]),
            Result::successWithArray([]),
        );
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $task = $this->task(['rescan_first' => false, 'remove_repeated_year' => true]);
        $firstBatch = new BatchContext([$first]);
        $task->processBatch($firstBatch);
        $changed = self::outcome($firstBatch, $first);
        self::assertTrue($changed->changed);
        self::assertSame([], $changed->report?->details);
        $secondBatch = new BatchContext([$second]);
        $task->processBatch($secondBatch);
        $unchanged = self::outcome($secondBatch, $second);
        self::assertSame([true, false, false], [$unchanged->isEvaluated(), $unchanged->changed, $unchanged->isSkipped()]);
        self::assertSame('video', file_get_contents($second->getRealPath()));
    }

    /** Sonarr follows a file it renames itself, so only what Tabularr renames in its place is written down. */
    public function testWhatSonarrRecordsIsKeptForTheFilesTabularrRenamesForIt(): void
    {
        $first = $this->episode('Show - S01E01.mkv');
        $second = $this->episode('Show - S01E02.mkv');
        $third = $this->episode('Show - S01E03.mkv');
        foreach ([$first, $second, $third] as $number => $file) {
            file_put_contents($file->getRealPath(), 'video ' . $number);
        }
        $new = dirname($third->getRealPath()) . '/Show - S01E04.mkv';
        $this->plan([
            $first->getRealPath()  => MediaManagerFileRename::rename(1, $first->getRealPath(), $second->getRealPath()),
            $second->getRealPath() => MediaManagerFileRename::rename(2, $second->getRealPath(), $first->getRealPath()),
            $third->getRealPath()  => MediaManagerFileRename::rename(3, $third->getRealPath(), $new),
        ]);
        $this->commands->method('renameFilesAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $this->fileRecords = new RecordingFileRecords();
        $this->runBatch([$first, $second, $third], ['rescan_first' => false]);

        self::assertCount(1, $this->fileRecords->kept);
        self::assertSame([$first->getRealPath() => $second->getRealPath(), $second->getRealPath() => $first->getRealPath()], $this->fileRecords->kept[0]['moves']);
        self::assertSame(RenamedFilePlace::Held, $this->fileRecords->kept[0]['place']);
    }

    /**
     * What Sonarr records for the files cannot be written down, so no file is renamed: neither the files of a trade,
     * which Tabularr renames in Sonarr's place, nor a file whose adjusted name Tabularr writes itself, and each says
     * it could not be renamed.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRecordsThatCannotBeWrittenDownRenameNoFile(bool $isTrade): void
    {
        $first = $this->episode('Show - S01E01.mkv');
        $second = $this->episode('Show - S01E02.mkv');
        foreach ([$first, $second] as $number => $file) {
            file_put_contents($file->getRealPath(), 'video ' . $number);
        }
        $this->plan($isTrade ? [
            $first->getRealPath()  => MediaManagerFileRename::rename(1, $first->getRealPath(), $second->getRealPath()),
            $second->getRealPath() => MediaManagerFileRename::rename(2, $second->getRealPath(), $first->getRealPath()),
        ] : [$first->getRealPath() => MediaManagerFileRename::rename(1, $first->getRealPath(), $this->titlePath . '/Season 01/Show (2020) - S01E01 (2020).mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->fileRecords = new RecordingFileRecords(fails: true);

        $batch = $this->runBatch($isTrade ? [$first, $second] : [$first], ['rescan_first' => false, 'remove_repeated_year' => !$isTrade]);

        self::assertSame(['video 0', 'video 1'], [file_get_contents($first->getRealPath()), file_get_contents($second->getRealPath())]);
        $outcome = self::outcome($batch, $first);
        self::assertFalse($outcome->changed);
        self::assertStringContainsString('Could not rename the file', self::summary($outcome));
    }
}
