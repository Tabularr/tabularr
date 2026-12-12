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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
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
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\RemoteRenameWaitFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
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
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    private ?\Tests\Support\Library\OwedSidecarMovesFactory $owed = null;

    private ?\App\Tasks\Batch\Processors\StoppedMoveLibraryRows $libraryRows = null;

    /** @var array<string, string> The files Shorten Long Paths for Windows shortened, by path, with the names they had. */
    private array $shortened = [];

    /** @var array<string, string> The episode a person decided each file holds, where Sonarr has it under another, by path. */
    private array $chosen = [];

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
        self::assertSame('Shorten Long Paths for Windows gave the file its name, which is kept', self::summary($outcome));
        self::assertStringContainsString('Its name was Show - S01E01 - A Very Long Title That Goes On [x265].mkv before', $outcome->report?->toLogLine() ?? '');
        self::assertFileExists($file->getRealPath());
    }

    /**
     * Review 542, F10: Rename in Sonarr asks Sonarr again before it queues the rename, but the run
     * can wait in the queue, and a person can decide meanwhile that a file holds another episode
     * than the one Sonarr has it under. When it runs, the task leaves such a file with its name
     * while Sonarr's new name names another episode than the person's, because that name would be
     * the wrong episode's, and renames it once Sonarr has it under the chosen episode.
     */
    public function testAFileAPersonDecidedHoldsAnotherEpisodeKeepsItsNameUntilSonarrHasItThere(): void
    {
        $file = $this->episode('Show - S01E02 - Bo Fight.mkv');
        $this->chosen = [$file->getRealPath() => 'Bo Fight'];
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(9, $file->getRealPath(), $this->titlePath . '/Season 01/Show - S01E02 - The Quicksand Girlfriend.mkv')]);
        $this->commands->expects(self::never())->method('renameFilesAndWait');

        $outcome = self::outcome($this->runBatch([$file]), $file);

        self::assertFalse($outcome->changed);
        self::assertSame('A person chose another episode for the file than the one Sonarr has it under, so it keeps its name', self::summary($outcome));
        self::assertStringContainsString('The file holds Bo Fight, and Sonarr would name it Show - S01E02 - The Quicksand Girlfriend.mkv.', $outcome->report?->toLogLine() ?? '');
        self::assertFileExists($file->getRealPath());
    }

    /** Once a person moved the file to its episode in Sonarr, the name Sonarr gives it names that episode, and it is renamed. */
    public function testAFileAPersonDecidedIsRenamedOnceSonarrHasItUnderThatEpisode(): void
    {
        $file = $this->episode('Show - S01E02 - Bo Fight.mkv');
        $this->chosen = [$file->getRealPath() => 'Bo Fight'];
        $newPath = $this->titlePath . '/Season 01/Show - S01E10 - Bo Fight.mkv';
        $this->plan([$file->getRealPath() => MediaManagerFileRename::rename(9, $file->getRealPath(), $newPath)]);
        $this->commands->expects(self::once())->method('renameFilesAndWait')
            ->willReturnCallback(static function () use ($file, $newPath): Result {
                rename($file->getRealPath(), $newPath);
                return Result::successWithObject(ServarrCommandStatus::Completed);
            });

        self::assertTrue(self::outcome($this->runBatch([$file]), $file)->changed);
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
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();
        $moved = (new \App\Tasks\Batch\Processors\StoppedSidecarMoves($owed->repository, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $results, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class), new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveUpdates::class)))->finish();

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
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();
        $moved = (new \App\Tasks\Batch\Processors\StoppedSidecarMoves($owed->repository, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $results, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class), new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveUpdates::class)))->finish();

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
            'Name shortened to fit ' . SettingsPath::FileNaming->then('Long Name Handling') . ': ' . basename($suggested) . ' became ' . basename($written),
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
        self::assertStringEndsWith('the Long Name Handling option of this task.', $outcome->report->details[0]->text);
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
            self::assertStringContainsString($destination, $outcome->report->details[0]->text);
        }
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame($path === 'dry' ? ['New name'] : [], array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Changed, $tag->tone);
            self::assertSame('Show - S01E01 - Finale - 1080p.mkv', $tag->items[0]['text']);
        }
        self::assertSame($path === 'changed', file_exists($destination));
    }

    // helpers

    private function episode(string $name): TaskRunFile
    {
        $path = $this->titlePath . '/Season 01/' . $name;
        file_put_contents($path, 'video');

        return new TaskRunFile($path);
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
        $this->task($options, $notifyMediaServers, $dryRun, $windowsPathLimit, $longNamesSetting)->processBatch($batch);

        return $batch;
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
        $fileTransfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());

        return new RenameFilesInMediaManager(
            $config,
            $logger,
            $resultHandler,
            $titlePaths,
            MediaManagerPorts::servarrTitles(MediaManagerPorts::servarrCommands($this->servarrProcessor, $this->commands, $this->planner), $logger),
            MediaManagerPorts::servarrRenamers(MediaManagerPorts::servarrCommands($this->servarrProcessor, $this->commands, $this->planner)),
            new SidecarFiles($fileTransfer, $resultHandler, FixedLongNameConfig::policy($longNamesSetting, $windowsPathLimit), ($this->owed ??= new \Tests\Support\Library\OwedSidecarMovesFactory())->repository),
            $fileTransfer,
            RemoteRenameWaitFactory::onDisk(),
            FileTransferFactory::renamedNameFitter(windowsPathLimit: $windowsPathLimit),
            $taskRunOptions,
            $this->libraryRows ?? self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class),
            $this->shortenedNames(),
            $this->episodeMap(),
        );
    }

    private function episodeMap(): \App\MetadataProvider\EpisodeMap\EpisodeMapRepository
    {
        $map = self::createStub(\App\MetadataProvider\EpisodeMap\EpisodeMapRepository::class);
        $map->method('chosenAmong')->willReturnCallback(
            fn(array $paths): Result => Result::successWithArray(array_filter($this->chosen, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY)),
        );

        return $map;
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

}
