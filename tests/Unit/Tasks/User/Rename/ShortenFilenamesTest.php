<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\ShortenFilenames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Shorten Long Paths for Windows renames a file to the name {@see RenamedNameFitter::shorten()} fits
 * to the task's target at whole words. ShortenFilenamesOptionsTest pins how the options change
 * the decision, and this mirror pins the branches around that call: a fitting path is a real
 * no-op, a name that cannot fit fails with the folder to shorten, a dry run only reports, and
 * a live run renames the file and its sidecars. A live rename runs against a small target, because a file past
 * MAX_PATH cannot be created on Windows.
 */
final class ShortenFilenamesTest extends TestCase
{
    use \Tests\Support\Tasks\StubsTitleFolderShortening;

    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use CreatesTemporaryDirectories;

    /** The task the last {@see runTask()} built, so a test can ask it for the run's closing sentence. */
    private ?ShortenFilenames $task = null;

    public function testDryRunLogsNoFaultAndPreservesTheWouldChangeReport(): void
    {
        $directory = $this->createTemporaryDirectory('shorten-dry-log');
        $path = $directory . '/Show - S01E01 ' . str_repeat('Long title ', 10) . '.mkv';
        file_put_contents($path, 'video');
        $logger = new SpyLogger();
        $result = $this->runTask($path, true, ['target_path_length' => strlen($path) - 30], logger: $logger);
        $result->log(new ResultHandler($logger));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertNotNull($outcome->report);
        self::assertMatchesRegularExpression('/^The episode title would keep \d+ of its \d+ characters, and the path would be \d+ characters, within the limit of \d+\.$/', $outcome->report->summary);
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
        self::assertContains('Dry run: the filename would be shortened.', $logger->messagesAt(LogLevel::Verbose));
        self::assertContains('Old Name: ' . PathNormalizer::forDisplay($path), $logger->messagesAt(LogLevel::Info));
        self::assertStringStartsWith('New Name: ', $logger->messagesAt(LogLevel::Info)[1]);
        self::assertSame('video', file_get_contents($path));
        $files = glob($directory . '/*');
        self::assertIsArray($files);
        self::assertCount(1, $files);
    }

    /** A series path well past MAX_PATH. The shortener cuts the episode title. */
    private function longSeriesPath(): string
    {
        return '/library/TV/Show Name/Season 01/Show Name - S01E01 [x265][1080p]'
            . str_repeat('Some Very Long Episode Description ', 8)
            . '.mkv';
    }

    /** A path that already fits the target is left alone. An actual no-op, not a dry-run one. */
    public function testAlreadyShortPathIsRealNoOp(): void
    {
        $result = $this->runTask('/library/TV/Show/Season 01/Show - S01E01 [x265].mkv', false);

        self::assertTrue($result->isSuccess() && $result->getValue() instanceof ProcessOutcome && $result->getValue()->isEvaluated() && !$result->getValue()->hasEffect());
        self::assertFalse($result->isDryRunNoOp(), 'a fitting path must be an actual no-op, never a dry-run one');
    }

    /**
     * A dry run over an over-long path reports what the title keeps, the path it would fit,
     * and the name a real run would give the file, and touches no files.
     */
    public function testLongPathInDryRunReportsTheShortening(): void
    {
        $result = $this->runTask($this->longSeriesPath(), true);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        $report = $outcome->report;
        self::assertInstanceOf(FileReport::class, $report);
        self::assertMatchesRegularExpression('/^The episode title would keep \d+ of its \d+ characters, and the path would be \d+ characters, within the limit of 259\.$/', $report->summary);
        self::assertSame(FileReport::CODE_WHOLE_NAME, $report->code);
        self::assertCount(1, $report->details, 'the name is the only detail, and the monitor marks the cut words in it');
        self::assertSame('New name', $report->details[0]->label);
        $newName = $report->details[0]->items[0]['text'];
        self::assertStringStartsWith('Show Name - S01E01 [x265][1080p]Some Very Long', $newName);
        self::assertStringEndsWith(' Description... .mkv', $newName, 'the cut ends after a whole word');
        $length = strlen(dirname($this->longSeriesPath()) . '/' . $newName);
        self::assertLessThanOrEqual(259 - strlen('.en.forced'), $length, 'the path keeps room for a forced subtitle');
        self::assertGreaterThan(259 - strlen('.en.forced') - strlen(' Description'), $length, 'the cut keeps every word that fits');
    }

    /** A live rename reports the same facts, with no new name because the monitor draws it, and the subtitle it took along. */
    public function testALiveRenameReportsTheLimitAndTheCut(): void
    {
        $dir = $this->createTemporaryDirectory('shorten');
        $name = 'Show - S01E01 [x265][1080p]' . str_repeat('Long Episode Description ', 4) . '.mkv';
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'x');
        $sidecar = substr($path, 0, -4) . '.en.srt';
        file_put_contents($sidecar, 'subtitle');
        // Room for the fixed parts, the subtitle reserve and 40 characters of title.
        $target = strlen($dir) + strlen('/Show - S01E01 [x265][1080p].mkv') + strlen('.en.forced') + 40;

        $result = $this->runTask($path, false, ['target_path_length' => $target]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        $report = $outcome->report;
        self::assertInstanceOf(FileReport::class, $report);
        self::assertMatchesRegularExpression('/^The episode title keeps \d+ of its \d+ characters, and the path is \d+ characters, within the limit of ' . $target . '\.$/', $report->summary);
        self::assertSame(['Sidecars'], array_column(array_map(static fn($detail): array => $detail->toArray(), $report->details), 'label'), 'a real run leaves the new name to the diff and names the subtitle it took along');
        self::assertFileDoesNotExist($path);
        self::assertLessThanOrEqual($target - strlen('.en.forced'), strlen($outcome->outputs[0]->path));
        self::assertSame('subtitle', file_get_contents(substr($outcome->outputs[0]->path, 0, -4) . '.en.srt'));
        self::assertFileDoesNotExist($sidecar);
    }

    /**
     * The sidecars follow the video even when the Long Name Handling setting fits Windows paths to
     * a limit below the task's target, because the task's fit already made room for them.
     */
    public function testSidecarsFollowWhenTheSettingsLimitIsBelowTheTarget(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-setting');
        $name = 'Show - S01E01 [x265]' . str_repeat('Long Episode Description ', 4) . '.mkv';
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'x');
        $sidecar = substr($path, 0, -4) . '.en.srt';
        file_put_contents($sidecar, 'subtitle');
        $target = strlen($dir) + strlen('/Show - S01E01 [x265].mkv') + strlen('.en.forced') + 40;
        $settingLimit = strlen($dir) + 5;

        $result = $this->runTask($path, false, ['target_path_length' => $target], new FixedLongNameConfig(['library.long_names' => 'fit_windows_paths'], $settingLimit));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertCount(2, $outcome->outputs, 'the sidecar is one of the outputs');
        self::assertFileDoesNotExist($sidecar);
    }

    /**
     * A run that ends after it renamed the video and before its sidecars followed leaves the
     * sidecars written down, and the next run of a task that writes files brings each one to the
     * video's new name. Before, the sidecars kept the old name, which no video had any more, and
     * no later run found them.
     */
    public function testARunStoppedAfterTheVideoLeavesItsSidecarsForTheNextRun(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-stopped');
        $stem = $dir . '/Show - S01E01 [x265]' . str_repeat('Long Episode Description ', 4);
        foreach (['.mkv', '-thumb.jpg', '.en.forced.srt', '.en.srt', '.nfo'] as $suffix) {
            file_put_contents($stem . $suffix, $suffix);
        }
        $target = strlen($dir) + strlen('/Show - S01E01 [x265].mkv') + strlen('.en.forced') + 40;
        $owed = new OwedSidecarMovesFactory();

        $stopped = null;
        try {
            // The worker ends as it starts the first sidecar's rename, after the video's.
            $result = $this->runTask($stem . '.mkv', false, ['target_path_length' => $target], engine: FileTransferFactory::stoppingAfterMoves(1), owed: $owed->repository);
            self::fail('The run was to stop, and it ended: ' . ($result->isSuccess() ? 'finished' : $result->getMessage()));
            // @phpstan-ignore catch.swallowedException (the throw stands in for a process that ends at this step)
        } catch (\RuntimeException $stop) {
            $stopped = $stop->getMessage();
        }
        self::assertStringStartsWith('The run stopped', (string) $stopped);
        $video = array_values(array_filter(scandir($dir) ?: [], static fn(string $name): bool => str_ends_with($name, '.mkv')));
        self::assertCount(1, $video);
        self::assertNotSame(basename($stem) . '.mkv', $video[0], 'the video has its shorter name');
        self::assertFileExists($stem . '.en.srt', 'the stop left the subtitle at the old name');
        self::assertSame(1, $owed->count(), 'the sidecars were written down before the video moved');

        // The worker that wrote the row is gone, as one a person ends is.
        self::assertTrue($owed->db->exec('UPDATE owed_sidecar_moves SET worker_pid = 0'));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();
        $moved = (new StoppedSidecarMoves($owed->repository, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $results, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class), new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveUpdates::class), (new \Tests\Support\Library\OwedNameTradesFactory())->stopped(self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class))))->finish();

        $newStem = $dir . '/' . substr($video[0], 0, -4);
        self::assertSame(4, $moved);
        foreach (['-thumb.jpg', '.en.forced.srt', '.en.srt', '.nfo'] as $suffix) {
            self::assertSame($suffix, file_get_contents($newStem . $suffix), $suffix . ' is beside its video');
            self::assertFileDoesNotExist($stem . $suffix);
        }
        self::assertSame(0, $owed->count());
    }

    /**
     * A sidecar the run could not rename after the video, as one that another program holds open
     * on Windows, stays written down, so the next run of a task that writes files moves it beside
     * the video once it is let go. Before, the row went with the run and the subtitle kept the old
     * name for good.
     */
    public function testASidecarHeldOpenDuringTheRunFollowsAtTheNextRun(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-held');
        $stem = $dir . '/Show - S01E01 [x265]' . str_repeat('Long Episode Description ', 4);
        foreach (['.mkv', '.en.srt', '.nfo'] as $suffix) {
            file_put_contents($stem . $suffix, $suffix);
        }
        $target = strlen($dir) + strlen('/Show - S01E01 [x265].mkv') + strlen('.en.forced') + 40;
        $owed = new OwedSidecarMovesFactory();

        $result = $this->runTask($stem . '.mkv', false, ['target_path_length' => $target], engine: FileTransferFactory::refusingToRenameFrom($stem . '.en.srt'), owed: $owed->repository);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($stem . '.en.srt', 'the held subtitle kept its name');
        self::assertSame(1, $owed->count(), 'its move waits for the next run');
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListItemsStartingWith')->willReturn(Result::successWithArray([]));
        $logger = new SpyLogger();
        $moved = (new StoppedSidecarMoves($owed->repository, FileTransferFactory::sidecarFiles(), FileTransferFactory::sameDevice(), $results, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class), new ResultHandler($logger), $logger, self::createStub(\App\Tasks\Batch\Processors\StoppedMoveUpdates::class), (new \Tests\Support\Library\OwedNameTradesFactory())->stopped(self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class))))->finish();

        self::assertSame(1, $moved);
        self::assertFileDoesNotExist($stem . '.en.srt');
        self::assertSame(0, $owed->count());
    }

    /** A video keeps room for the longest sidecar beside it, beyond the standard forced subtitle. */
    public function testALongerSidecarCutsTheVideoFurther(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-reserve');
        $name = 'Show - S01E01 [x265]' . str_repeat('Long Episode Description ', 4) . '.mkv';
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'x');
        $sidecar = substr($path, 0, -4) . '.english.commentary.srt';
        file_put_contents($sidecar, 'subtitle');
        $target = strlen($dir) + strlen('/Show - S01E01 [x265].mkv') + strlen('.english.commentary') + 40;

        $result = $this->runTask($path, false, ['target_path_length' => $target]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $moved = substr($outcome->outputs[0]->path, 0, -4) . '.english.commentary.srt';
        self::assertFileExists($moved);
        self::assertLessThanOrEqual($target, strlen($moved));
    }

    /** A live run over an over-long path attempts the rename. A missing source surfaces as a filesystem failure. */
    public function testLiveRunAttemptsRenameAndReportsFsFailureWhenSourceMissing(): void
    {
        $result = $this->runTask($this->longSeriesPath(), false);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
    }

    public function testUnchangedReportMeasuresTheMappedClientPath(): void
    {
        $result = $this->runTask('/long/server/library/Short.mkv', false, ['target_path_length' => 80], mountMap: new MountMap(['M:' => '/long/server/library']));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('The path is 12 characters, within the limit of 80', $outcome->report?->summary);
        self::assertFalse($outcome->hasEffect());
    }

    /**
     * A name that cannot reach the target with the fewest characters kept fails, rather than being
     * skipped or cut further, and its report gives the lengths and names the folder to shorten.
     */
    public function testANameThatCannotFitFailsWithTheFolderToShorten(): void
    {
        $result = $this->runTask($this->longSeriesPath(), false, ['target_path_length' => 64]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isFailed());
        self::assertFalse($outcome->hasEffect());
        self::assertSame(ShortenFilenames::TOO_LONG, $outcome->report?->summary);
        self::assertSame(FileReport::CODE_WHOLE_NAME, $outcome->report->code);
        self::assertStringStartsWith('The path is ' . strlen($this->longSeriesPath()) . ' characters, and it has to be 54 or fewer, so that a file ending in .en.forced.srt beside it also fits within 64. The folders take 32 of its characters.', $outcome->report->details[0]->text);
        self::assertSame('Shorten the name of the folder "Show Name", whose name is 9 characters long.', $outcome->report->details[1]->text);
        self::assertStringStartsWith('To keep the first 14 characters of the episode title, it would have to lose ', $outcome->report->details[2]->text);
        self::assertStringEndsWith(', which is more than its name has.', $outcome->report->details[2]->text);
    }

    /** A dry run reports the same failure, as one that would happen. */
    public function testADryRunReportsAFileThatWouldFail(): void
    {
        $result = $this->runTask($this->longSeriesPath(), true, ['target_path_length' => 64]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isFailed());
        self::assertSame(ShortenFilenames::WOULD_BE_TOO_LONG, $outcome->report?->summary);
        self::assertSame('1 file would fail, because its name cannot be shortened enough. A shorter name for the folder "Show Name" does not make enough room on its own, because its file names are too long even with the fewest characters kept.', $this->task?->closingNote());
    }

    /** A subtitle is never cut apart from its video, so one too long fails with the length of its whole name. */
    public function testASubtitleIsNeverCut(): void
    {
        $subtitle = '/library/TV/Show Name/Season 01/Show Name - S01E01 - ' . trim(str_repeat('Word ', 30)) . '.en.srt';
        $result = $this->runTask($subtitle, true, ['target_path_length' => 100]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->wouldChange);
        self::assertTrue($outcome->isFailed());
        self::assertNotNull($outcome->report);
        self::assertStringContainsString('A subtitle is never shortened on its own', $outcome->report->toLogLine());
        self::assertStringContainsString('To keep the whole name, it would have to lose ', $outcome->report->toLogLine());
    }

    /**
     * A sidecar of a video that could not be shortened is no row of its own, because it follows
     * its video, and it keeps the name that pairs it with the video. The run's closing sentence
     * counts the video once.
     */
    public function testASidecarOfAVideoThatFailedKeepsItsName(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-failed-along');
        $video = $dir . '/Show Name/Season 01/Show - S01E01 - ' . trim(str_repeat('Word ', 30)) . ' [x265].mkv';
        mkdir(dirname($video), 0o777, true);
        file_put_contents($video, 'video');
        file_put_contents(substr($video, 0, -4) . '.en.srt', 'subtitle');
        $files = ['subtitle' => new TaskRunFile(substr($video, 0, -4) . '.en.srt'), 'video' => new TaskRunFile($video)];
        $batch = new BatchContext(array_values($files));

        self::assertTrue($this->runTask($video, false, ['target_path_length' => strlen($dir) + 70, 'fewest_title_characters' => 14], batch: $batch, roots: [$dir])->isSuccess());

        self::assertTrue($batch->getOutcome($files['video'])?->isFailed());
        self::assertNull($batch->getOutcome($files['subtitle']), 'the subtitle is no row of the run');
        self::assertFileExists($files['subtitle']->getRealPath());
        // The folders take strlen($dir) + 21, the 14 characters of "Word Word Word" make a
        // 44-character name, and a subtitle needs 10 more, so the folder has to lose 5.
        self::assertSame('1 file failed, because its name could not be shortened enough. Shorten the name of the folder "Show Name" by at least 5 characters.', $this->task?->closingNote());
    }

    /** @return iterable<string, array{string}> */
    public static function reportPaths(): iterable
    {
        foreach (['within', 'unstructured', 'dry', 'changed', 'failed'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path): void
    {
        $dir = $this->createTemporaryDirectory('shorten-report');
        $source = $dir . '/Show [1080p]' . str_repeat('Description ', 6) . '.mkv';
        $target = strlen($dir . '/Show [1080p].mkv') + strlen('.en.forced') + 45;
        if ($path === 'within') {
            $source = $dir . '/Short.mkv';
        } elseif ($path === 'unstructured') {
            $source = $dir . '/' . str_repeat('Long ', 20) . '.mkv';
        }
        if ($path !== 'failed') {
            file_put_contents($source, 'video');
        }
        $result = $this->runTask($source, $path === 'dry', ['target_path_length' => $target]);
        if ($path === 'failed') {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame('Could not rename the file', $report->summary);
            self::assertStringContainsString(PathNormalizer::forDisplay($dir), $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        $changes = in_array($path, ['changed', 'unstructured'], true);
        self::assertSame([true, $changes, $path === 'dry', false], [$outcome->isEvaluated(), $outcome->changed, $outcome->wouldChange, $outcome->matched]);
        self::assertNotNull($outcome->report);
        $summary = $outcome->report->summary;
        if ($path === 'within') {
            self::assertSame('The path is ' . strlen($source) . ' characters, within the limit of ' . $target, $summary);
            self::assertSame([], $outcome->report->details);
            return;
        }
        self::assertMatchesRegularExpression('/^The title ' . ($path === 'dry' ? 'would keep' : 'keeps') . ' \d+ of its \d+ characters, and the path ' . ($path === 'dry' ? 'would be' : 'is') . ' \d+ characters, within the limit of ' . $target . '\.$/', $summary);
        $tags = array_values(array_filter($outcome->report->details, static fn($detail): bool => $detail->kind === 'tags'));
        self::assertSame($path === 'dry' ? ['New name'] : [], array_column($tags, 'label'));
        foreach ($tags as $tag) {
            self::assertSame(FileReportTagTone::Changed, $tag->tone);
        }
    }

    // helpers

    /**
     * @param array<string, mixed> $options
     * @param list<string> $roots the library roots the folder advice measures from
     * @return Result<mixed>
     */
    private function runTask(string $path, bool $dryRun, array $options = [], ?FixedLongNameConfig $longNames = null, ?MountMap $mountMap = null, ?LoggerInterface $logger = null, ?BatchContext $batch = null, array $roots = ['/library/TV'], ?FileTransfer $engine = null, ?OwedSidecarMoveRepository $owed = null): Result
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);

        $logger ??= self::createStub(LoggerInterface::class);
        $longNames ??= new FixedLongNameConfig(['library.long_names' => 'fit_file_names'], mounts: $mountMap ?? new MountMap([]));
        $transfer = $this->temporaryTransfer($engine ?? FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policyOver($longNames, HostPlatform::Linux);
        $sidecarFiles = new SidecarFiles($transfer, new ResultHandler($logger), $policy, $owed ?? OwedSidecarMovesFactory::repository());

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new ShortenFilenames(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            new RenamedNameFitter($policy, $sidecarFiles),
            new MountMapResolver($longNames, $logger, HostPlatform::Linux),
            $sidecarFiles,
            $runOptions,
            $transfer,
            LibraryPathGuardFactory::withRoots($roots),
            self::inertTitleFolders(),
        );
        $this->task = $task;
        if ($batch !== null) {
            // The run hands the task its files in the order the task asks for, one batch for each.
            $byPath = [];
            foreach ($batch->getTaskRunFiles() as $file) {
                $byPath[$file->getRealPath()] = $file;
            }
            self::assertTrue($task->prepareDiscovery()->isSuccess());
            // The run leaves out every sidecar of a video in its folder, as BatchFileDiscoverer
            // does for a task that carries sidecars, which testTheTaskCarriesSidecars() pins.
            foreach (SidecarFiles::withoutSidecars(array_keys($byPath)) as $foundPath) {
                $batch->setTaskRunFiles([$byPath[$foundPath]]);
                $task->processBatch($batch);
            }

            return Result::success();
        }

        return $task->processItem(new TaskRunFile($path));
    }

    /**
     * A video with a long name and its English subtitle, the batch that lists the subtitle
     * first, as a run over a folder does, and a target that leaves 40 characters of title.
     *
     * @return array{video: TaskRunFile, subtitle: TaskRunFile, batch: BatchContext, target: int}
     */
    private function videoWithSubtitleListedFirst(): array
    {
        $dir = $this->createTemporaryDirectory('shorten-along');
        $video = $dir . '/Show - S01E01 [x265][1080p]' . str_repeat('Long Episode Description ', 4) . '.mkv';
        file_put_contents($video, 'video');
        file_put_contents(substr($video, 0, -4) . '.en.srt', 'subtitle');
        $files = ['subtitle' => new TaskRunFile(substr($video, 0, -4) . '.en.srt'), 'video' => new TaskRunFile($video)];

        return [
            ...$files,
            'batch' => new BatchContext(array_values($files)),
            'target' => strlen($dir) + strlen('/Show - S01E01 [x265][1080p].mkv') + strlen('.en.forced') + 40,
        ];
    }

    /**
     * A subtitle is no row of its own, because the video's rename takes it along, and the
     * video's row names it under Sidecars with its new name, as every renaming task names them.
     */
    public function testASubtitleRenamedWithItsVideoIsNamedOnTheVideosRow(): void
    {
        ['video' => $video, 'subtitle' => $subtitle, 'batch' => $batch, 'target' => $target] = $this->videoWithSubtitleListedFirst();
        $oldSubtitle = $subtitle->getRealPath();

        self::assertTrue($this->runTask('', false, ['target_path_length' => $target], batch: $batch)->isSuccess());

        $videoOutcome = $batch->getOutcome($video);
        self::assertTrue($videoOutcome?->changed);
        $newSubtitle = substr($videoOutcome->outputs[0]->path, 0, -4) . '.en.srt';
        self::assertSame('subtitle', file_get_contents($newSubtitle));
        self::assertFileDoesNotExist($oldSubtitle);
        self::assertNull($batch->getOutcome($subtitle), 'the subtitle is no row of the run');
        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary], array_map(static fn($output) => $output->kind, $videoOutcome->outputs));
        self::assertSame([$newSubtitle, $oldSubtitle], [$videoOutcome->outputs[1]->path, $videoOutcome->outputs[1]->fromPath]);
        $sidecars = array_values(array_filter($videoOutcome->report->details ?? [], static fn($detail): bool => $detail->label === 'Sidecars'));
        self::assertCount(1, $sidecars);
        self::assertSame([['text' => basename($newSubtitle), 'title' => 'From ' . basename($oldSubtitle)]], $sidecars[0]->items);
    }

    /** The run lists no sidecar of a video as a file of its own, because the video's rename takes it along. */
    public function testTheTaskCarriesSidecars(): void
    {
        self::assertContains(CarriesSidecarsInterface::class, class_implements(ShortenFilenames::class));
    }

    /**
     * Two episodes whose titles share their first four words, each with a subtitle, in a folder
     * whose limit keeps only those four words, so both videos would be cut to one name.
     *
     * @return array{one: TaskRunFile, two: TaskRunFile, oneSubtitle: TaskRunFile, twoSubtitle: TaskRunFile, batch: BatchContext, target: int, cut: string}
     */
    private function twins(): array
    {
        $dir = $this->createTemporaryDirectory('shorten-twins') . '/Twins Show/Season 01';
        mkdir($dir, 0o777, true);
        $stem = $dir . '/Twins Show - S01E05 - Alpha Beta Gamma Delta %s Long Ending That Goes On [x264]-GRP';
        $files = [];
        foreach (['One', 'Two'] as $which) {
            $video = sprintf($stem, $which);
            file_put_contents($video . '.mkv', 'video ' . $which);
            file_put_contents($video . '.en.srt', 'subtitle ' . $which);
            $files[strtolower($which)] = new TaskRunFile($video . '.mkv');
            $files[strtolower($which) . 'Subtitle'] = new TaskRunFile($video . '.en.srt');
        }
        $cut = $dir . '/Twins Show - S01E05 - Alpha Beta Gamma Delta... [x264]-GRP.mkv';

        return [
            ...$files,
            'batch' => new BatchContext([$files['one'], $files['oneSubtitle'], $files['two'], $files['twoSubtitle']]),
            'target' => strlen($cut) + strlen('.en.forced'),
            'cut' => $cut,
        ];
    }

    /**
     * The contents of every file below `$dir`, by name, which a lost or replaced file would change.
     *
     * @return array<string, string>
     */
    private static function contentsBelow(string $dir): array
    {
        $contents = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $contents[$file->getFilename()] = (string) file_get_contents($file->getPathname());
        }
        ksort($contents);

        return $contents;
    }

    /**
     * Two videos that would get the same shorter name both fail in a dry run, with the reason
     * that names the other file, rather than the first taking the name and the second failing.
     * Their subtitles are no rows, and no folder is advised, because no name was too long.
     */
    public function testADryRunFailsBothOfTwoFilesWhoseShorterNamesAreTheSame(): void
    {
        $twins = $this->twins();

        self::assertTrue($this->runTask('', true, ['target_path_length' => $twins['target']], batch: $twins['batch'], roots: [dirname($twins['cut'], 2)])->isSuccess());

        foreach (['one' => 'two', 'two' => 'one'] as $which => $other) {
            $outcome = $twins['batch']->getOutcome($twins[$which]);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isFailed(), $which . ' fails');
            self::assertSame(ShortenFilenames::WOULD_BE_SAME_SHORTER_NAME, $outcome->report?->summary);
            self::assertSame(
                ['Its shorter name would be "' . basename($twins['cut']) . '", which is also the shorter name of "' . basename($twins[$other]->getRealPath()) . '" in the same folder, so neither file would be renamed. Shorten one of the two names by hand, so that the words that tell them apart stay.'],
                array_column(array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details), 'text'),
            );
            self::assertNull($twins['batch']->getOutcome($twins[$which . 'Subtitle']));
        }
        self::assertSame('', $this->task?->closingNote(), 'no name was too long, so no folder is to be shortened');
    }

    /**
     * The real run fails both videos before any rename, so neither loses the words that tell it
     * apart and no file is lost. A second run fails them the same way.
     */
    public function testARealRunAndTheNextOneFailBothOfTwoFilesWhoseShorterNamesAreTheSame(): void
    {
        $twins = $this->twins();
        $show = dirname($twins['cut'], 2);
        $before = self::contentsBelow($show);

        self::assertTrue($this->runTask('', false, ['target_path_length' => $twins['target']], batch: $twins['batch'], roots: [$show])->isSuccess());

        foreach (['one', 'two'] as $which) {
            $outcome = $twins['batch']->getOutcome($twins[$which]);
            self::assertNotNull($outcome);
            self::assertTrue($outcome->isFailed(), $which . ' fails');
            self::assertSame(ShortenFilenames::SAME_SHORTER_NAME, $outcome->report?->summary);
            self::assertStringContainsString('so neither file is renamed.', $outcome->report->toLogLine());
            self::assertFileExists($twins[$which]->getRealPath());
        }
        self::assertSame($before, self::contentsBelow($show), 'every file keeps its name and its content');
        self::assertFileDoesNotExist($twins['cut']);

        // The next run lists the pair again and fails both for the same reason.
        $oneAgain = new TaskRunFile($twins['one']->getRealPath());
        $twoAgain = new TaskRunFile($twins['two']->getRealPath());
        $next = new BatchContext([$oneAgain, $twoAgain]);
        self::assertTrue($this->runTask('', false, ['target_path_length' => $twins['target']], batch: $next, roots: [$show])->isSuccess());
        self::assertSame(ShortenFilenames::SAME_SHORTER_NAME, $next->getOutcome($oneAgain)?->report?->summary);
        self::assertSame(ShortenFilenames::SAME_SHORTER_NAME, $next->getOutcome($twoAgain)?->report?->summary);
        self::assertSame($before, self::contentsBelow($show));
    }

    /**
     * A file whose shorter name is taken by a file already on disk, which this run does not
     * shorten, still fails with the reason that the name is taken.
     */
    public function testAFileWhoseShorterNameIsOnDiskFailsAsTaken(): void
    {
        $twins = $this->twins();
        $show = dirname($twins['cut'], 2);
        file_put_contents($twins['cut'], 'already there');
        $one = new TaskRunFile($twins['one']->getRealPath());
        $batch = new BatchContext([$one]);
        unlink($twins['two']->getRealPath());
        unlink($twins['twoSubtitle']->getRealPath());

        self::assertTrue($this->runTask('', false, ['target_path_length' => $twins['target']], batch: $batch, roots: [$show])->isSuccess());

        self::assertSame(ShortenFilenames::NAME_TAKEN, $batch->getOutcome($one)?->report?->summary);
        self::assertSame('already there', file_get_contents($twins['cut']));
    }

    /**
     * A title whose cut to its floor would not be shorter fails with that reason and the folder
     * advice for the whole title alone, never with a loss for the floor that is larger than the
     * loss for the whole name. The floor of 16 keeps "Alpha Beta Gamma" of "Alpha Beta Gamma I".
     */
    public function testAFileWhoseCutWouldNotBeShorterIsAdvisedForItsWholeTitle(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-short-last') . '/Short Last Word (2020)/Season 01';
        mkdir($dir, 0o777, true);
        $video = $dir . '/Short Last Word (2020) - S01E01 - Alpha Beta Gamma I [WEBDL-1080p][x264]-GRP.mkv';
        file_put_contents($video, 'video');
        $files = [new TaskRunFile($video)];
        $batch = new BatchContext($files);

        self::assertTrue($this->runTask('', true, ['target_path_length' => strlen($video) + strlen('.en.forced') - 12, 'fewest_title_characters' => 16], batch: $batch, roots: [dirname($dir, 2)])->isSuccess());

        $outcome = $batch->getOutcome($files[0]);
        self::assertNotNull($outcome);
        self::assertSame(ShortenFilenames::WOULD_BE_TOO_LONG, $outcome->report?->summary);
        $lines = array_column(array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details), 'text');
        self::assertSame('A cut of the episode title that keeps at least 16 characters would not make the name shorter, because the three dots that mark it are as long as what it drops, so the title is never cut.', $lines[1]);
        self::assertSame('Shorten the name of the folder "Short Last Word (2020)", whose name is 22 characters long.', $lines[2]);
        self::assertSame('To keep the whole episode title, it would have to lose 12 characters.', $lines[3]);
        self::assertCount(4, $lines, 'no line for the floor, which would be longer than the whole title');
        self::assertStringContainsString('by at least 12 characters', (string) $this->task?->closingNote());
    }

    /** A title without spaces is cut after a character, and the report counts characters. */
    public function testATitleWithoutSpacesIsReportedInCharacters(): void
    {
        $title = '誰も知らない長い旅の終わりについに家に帰ってきたあの夜の物語';
        $path = '/library/TV/Show/Season 01/Show - S01E01 - ' . $title . ' [WEBDL-1080p]-GRP.mkv';
        $result = $this->runTask($path, true, ['target_path_length' => mb_strlen($path) - 10, 'fewest_title_characters' => 3]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertMatchesRegularExpression('/^The episode title would keep \d+ of its ' . mb_strlen($title) . ' characters, and the path would be \d+ characters, within the limit of \d+\.$/', (string) $outcome->report?->summary);
    }

    /**
     * The video's claim holds the subtitle its rename takes along, so the run logs no warning
     * that a file changed without a claim, which would also be a row on Settings, Events.
     */
    public function testASubtitleRenamedWithItsVideoIsHeldByTheVideosClaim(): void
    {
        ['video' => $video, 'subtitle' => $subtitle, 'batch' => $batch, 'target' => $target] = $this->videoWithSubtitleListedFirst();
        $logger = new SpyLogger();
        $claimed = [];
        $claims = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $claims->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed[] = [basename((string) $path), array_map(static fn(mixed $file): string => basename(is_string($file) ? $file : ''), $along)];

            return Result::successWithBool(true);
        });
        $claims->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim($claims, $logger, 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock())));

        self::assertTrue($this->runTask('', false, ['target_path_length' => $target], logger: $logger, batch: $batch)->isSuccess());

        self::assertTrue($batch->getOutcome($video)?->changed);
        self::assertSame([], array_values(array_filter($logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'without claimFileForMutation()'))));
        self::assertSame([[basename($video->getRealPath()), [basename($subtitle->getRealPath())]]], $claimed, 'the video holds its subtitle');
    }

    /**
     * The video's `.trickplay` folder and its folder in `Subs` follow its shorter name, as Rename to
     * Episode Order takes them along, the claim holds the files in them, and a dry run names them.
     * Before, they kept the old name, which no video had any more.
     */
    public function testTheVideosOwnFoldersFollowItsShorterName(): void
    {
        $dir = $this->createTemporaryDirectory('shorten-folders');
        // Windows keeps no folder name that ends in a dot or a space, so a tag follows the title
        // and the shorter name ends in the tag, not in the dots of the cut.
        $stem = 'Show - S01E01 - ' . str_repeat('Long Episode Description ', 4) . 'End [1080p]';
        file_put_contents($dir . '/' . $stem . '.mkv', 'video');
        file_put_contents($dir . '/' . $stem . '.en.srt', 'subtitle');
        $video = new TaskRunFile($dir . '/' . $stem . '.mkv');
        $subtitle = new TaskRunFile($dir . '/' . $stem . '.en.srt');
        $batch = new BatchContext([$subtitle, $video]);
        $target = strlen($dir) + strlen('/Show - S01E01 - [1080p].mkv') + strlen('.en.forced') + 40;
        mkdir($dir . '/' . $stem . '.trickplay/320 - 10x10', 0o777, true);
        file_put_contents($dir . '/' . $stem . '.trickplay/320 - 10x10/0.jpg', 'tile');
        mkdir($dir . '/Subs/' . $stem, 0o777, true);
        file_put_contents($dir . '/Subs/' . $stem . '/2_English.srt', 'english');

        self::assertTrue($this->runTask('', true, ['target_path_length' => $target], batch: $batch)->isSuccess());
        $details = array_map(static fn($detail): array => $detail->toArray(), $batch->getOutcome($video)->report->details ?? []);
        $newStem = substr($details[0]['items'][0]['text'] ?? '', 0, -4);
        self::assertSame([$newStem . '.en.srt', $newStem . '.trickplay', 'Subs/' . $newStem], array_column($details[1]['items'] ?? [], 'text'), 'A dry run names the folders.');

        $claimed = [];
        $claims = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $claims->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed = array_map(static fn(mixed $file): string => is_string($file) ? basename($file) : '', $along);

            return Result::successWithBool(true);
        });
        $claims->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $batch = new BatchContext([$subtitle, $video]);
        $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim($claims, new SpyLogger(), 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock())));
        self::assertTrue($this->runTask('', false, ['target_path_length' => $target], batch: $batch)->isSuccess());

        self::assertSame([basename($subtitle->getRealPath()), '0.jpg', '2_English.srt'], $claimed, 'The claim holds the files in the folders.');
        self::assertSame('tile', file_get_contents($dir . '/' . $newStem . '.trickplay/320 - 10x10/0.jpg'));
        self::assertSame('english', file_get_contents($dir . '/Subs/' . $newStem . '/2_English.srt'));
        self::assertDirectoryDoesNotExist($dir . '/' . $stem . '.trickplay');
        self::assertDirectoryDoesNotExist($dir . '/Subs/' . $stem);
    }

    /** A dry run names the subtitle under Sidecars on the video's row with the name it would get. */
    public function testADryRunNamesTheSubtitleItWouldRenameOnTheVideosRow(): void
    {
        ['video' => $video, 'subtitle' => $subtitle, 'batch' => $batch, 'target' => $target] = $this->videoWithSubtitleListedFirst();

        self::assertTrue($this->runTask('', true, ['target_path_length' => $target], batch: $batch)->isSuccess());

        $outcome = $batch->getOutcome($video);
        self::assertTrue($outcome?->wouldChange);
        self::assertNull($batch->getOutcome($subtitle));
        $details = array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details ?? []);
        self::assertSame(['New name', 'Sidecars'], array_column($details, 'label'));
        $newVideo = $details[0]['items'][0]['text'] ?? '';
        self::assertSame(substr($newVideo, 0, -4) . '.en.srt', $details[1]['items'][0]['text'] ?? '');
        self::assertFileExists($subtitle->getRealPath());
        self::assertFileExists($video->getRealPath());
    }
}
