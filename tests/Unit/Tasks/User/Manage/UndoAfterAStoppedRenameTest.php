<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\RenameEditEngine;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\SubtitleRenamePolicy;
use App\Library\Rename\TemplateContextSource;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FormerNamesShowingFileTransfer;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * The Undo of a rename that was stopped after its video moved puts the sidecars back with the video,
 * also when Undo was launched before any run moved the sidecars the stopped run left behind. Undo's
 * list of sidecars is read when it is launched, and the run of the Undo itself moves those sidecars
 * to the video's new name first, so the run has to read again which sidecars the video took along.
 */
final class UndoAfterAStoppedRenameTest extends TestCase
{
    use \Tests\Support\Library\FinishesStoppedRenames;
    use CreatesMigratedJobDatabase;

    /** The stopped rename is job 1 of the migrated database and the Undo is job 2. */
    private const int STOPPED_JOB = 1;
    private const int UNDO_JOB = 2;

    private string $folder;
    private OwedSidecarMoveRepository $owed;
    private TaskResultRepository $results;
    private ?FormerNamesShowingFileTransfer $transfer = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("UPDATE jobs SET task_key = 'ee3206ea', status = 'canceled' WHERE id = " . self::STOPPED_JOB);
        $this->owed = new OwedSidecarMoveRepository($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->library, $this->logger, new SqliteRunnerFactory()), new \App\Library\Rename\OwedRenameRows($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Core\Process\RuntimeProcessContext(), new \App\Core\Files\VolumeIdentity()));
        $this->results = new TaskResultRepository($this->library, new SqliteRunnerFactory(), $this->logger, new JobListedFileRepository($this->library, new SqliteRunnerFactory(), $this->logger));
        $this->folder = $this->createTemporaryDirectory('undo-stopped-rename');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testAnUndoLaunchedBeforeTheSidecarsFollowedPutsThemBackWithTheVideo(): void
    {
        // The stopped run moved the video and the NFO file, and ended before the subtitle and
        // before it recorded the NFO file's move for Undo.
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        self::assertTrue($this->results->appendToGroupList(self::STOPPED_JOB, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        self::assertTrue($this->owed->write($old . '.mkv', $new . '.mkv', [new SidecarMove($old . '.nfo', $new . '.nfo'), new SidecarMove($old . '.en.srt', $new . '.en.srt')], new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());

        // Undo is launched now, so its plan names the video alone, as RenameUndoLauncher builds it
        // from a list that names no sidecar yet.
        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $new . '.mkv', 'new_name' => 'Show - S01E01 Old.mkv'],
        ]]);

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv', 'Show - S01E01 Old.nfo'], $this->names(), 'the sidecars go back with the video');
    }

    public function testAnUndoLaunchedAfterTheSidecarsFollowedMovesEachBackOnce(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        self::assertTrue($this->results->appendToGroupList(self::STOPPED_JOB, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        self::assertTrue($this->owed->write($old . '.mkv', $new . '.mkv', [new SidecarMove($old . '.en.srt', $new . '.en.srt')], new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());
        $this->recovery()->finish();

        // Undo is launched after the recovery, so its plan names the subtitle the recovery recorded.
        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $new . '.mkv', 'new_name' => 'Show - S01E01 Old.mkv', 'sidecars' => [['path' => $new . '.en.srt', 'new_name' => 'Show - S01E01 Old.en.srt']]],
        ]]);

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
    }

    /** A share shows the video at its old name for a minute after the rename was killed, and the Undo gives it that name. */
    public function testAnUndoGivesBackANameTheShareStillShows(): void
    {
        $this->files(['Show - S01E01 New.mkv']);
        $this->transfer = FileTransferFactory::showingFormerNames();
        $this->transfer->show($this->folder . '/Show - S01E01 Old.mkv', $this->folder . '/Show - S01E01 New.mkv');

        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $this->folder . '/Show - S01E01 New.mkv', 'new_name' => 'Show - S01E01 Old.mkv'],
        ]]);

        self::assertSame(['Show - S01E01 Old.mkv'], $this->names());
    }

    /**
     * Runs the Undo as its run does: the stopped run's sidecars follow their video first, see
     * {@see \App\Tasks\Batch\Processors\BatchProcessor}, and then Rename Files renames by the plan.
     *
     * @param array<string, mixed> $plan
     */
    private function runTheUndo(array $plan): void
    {
        $registry = new TaskPlanRegistry();
        $parsed = RenamePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess());
        $renamePlan = $parsed->getValue();
        self::assertInstanceOf(RenamePlan::class, $renamePlan);
        $entries = [];
        foreach ($renamePlan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($renamePlan, $entries);

        $this->recovery()->finish();

        $batch = new BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), array_keys($entries)));
        $batch->setResultRecorder(new TaskResultRecorder($this->results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), self::UNDO_JOB));
        $this->renameFiles($registry)->processBatch($batch);
    }

    private function renameFiles(TaskPlanRegistry $registry): RenameFiles
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($this->folder);
        $options = new TaskRunOptions();
        $options->initialize([]);
        $policy = new SubtitleRenamePolicy(new SubtitleNameParser(new LanguageUtils()), new RenameRuleEngine());

        return new RenameFiles(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $registry,
            self::createStub(LibraryChangeBroadcaster::class),
            $this->transfer ?? FileTransferFactory::sameDevice(),
            self::createStub(TemplateContextSource::class),
            $policy,
            new RenameEditEngine($policy, new RenameRuleEngine()),
            $this->sidecarFiles(),
            FileTransferFactory::renamedNameFitter('fit_file_names', 259),
            $options,
            self::createStub(EpisodeRenameRunFactory::class),
            $titlePaths,
            new FollowingSidecars($this->sidecarFiles(), FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy()),
            \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
            self::shortenedNames(),
            (new \Tests\Support\Library\OwedNameTradesFactory())->recorded(),
            new RecordingFileRecords(),
        );
    }

    private function recovery(): StoppedSidecarMoves
    {
        return self::stoppedRenames(
            $this->owed,
            results: $this->results,
            runRecord: new StoppedRunRecord($this->results, new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry()), new TaskRegistry(), new ResultHandler($this->logger)),
            logger: $this->logger,
        );
    }

    private function sidecarFiles(): SidecarFiles
    {
        return new SidecarFiles(FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy(), $this->owed);
    }

    /** @param list<string> $names */
    private function files(array $names): void
    {
        foreach ($names as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    /** The record of shortened names, which an Undo hands on to each name it puts back. */
    private static function shortenedNames(): \App\Library\Rename\ShortenedFileNameRepository
    {
        $names = self::createStub(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->method('putBack')->willReturn(\App\Core\Models\Result::success());

        return $names;
    }
}
