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
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Execution\Models\LongNamesTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Rename\RenameTemporaryEpisodeNames;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\RemoteRenameWaitFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RunOptionsFactory;

/**
 * The task renames only files whose names carry a placeholder title, never rescans first and
 * applies no adjustment. The rename itself is AbstractMediaManagerRename's, which
 * RenameFilesInMediaManagerTest covers.
 */
#[AllowMockObjectsWithoutExpectations]
final class RenameTemporaryEpisodeNamesTest extends TestCase
{
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private const string TITLE = '/library/series/Show {tvdb-1}';

    private ServarrFileRenameProcessor&MockObject $planner;
    private ServarrCommandProcessor&MockObject $commands;

    /** @var list<string>|null The paths handed to plan(), or null when it was not called. */
    private ?array $planned = null;

    protected function setUp(): void
    {
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
        $this->planner->method('plan')->willReturnCallback(function (ServarrTitleRef $title, array $files): Result {
            $this->planned = [];
            foreach ($files as $file) {
                self::assertInstanceOf(TaskRunFile::class, $file);
                $this->planned[] = $file->getRealPath();
            }
            return Result::successWithArray([]);
        });
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
    }

    public function testOnlyFilesWithAPlaceholderTitleAreRenamed(): void
    {
        $this->runBatch(['Show - S01E01 - TBA - 1080p', 'Show - S01E02 - Finale - 1080p', 'Show - S01E03 - TBA - 1080p']);

        self::assertSame([
            self::TITLE . '/Show - S01E01 - TBA - 1080p.mkv',
            self::TITLE . '/Show - S01E03 - TBA - 1080p.mkv',
        ], $this->planned);
    }

    public function testNoRescanIsSentAndNoAdjustmentIsApplied(): void
    {
        $this->commands->expects(self::never())->method('rescanAndWait');
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
        $this->planner->expects(self::once())->method('plan')
            ->with(self::anything(), self::anything(), new MediaManagerRenameAdjustments(), false)
            ->willReturn(Result::successWithArray([]));

        $this->runBatch(['Show - S01E01 - TBA - 1080p']);
    }

    public function testATitleWithNoPlaceholderIsNotLookedUp(): void
    {
        $this->runBatch(['Show TBAR x', 'Show - Final', 'Show-TBA']);

        self::assertNull($this->planned);
    }

    public function testAPlaceholderAtTheEndOfTheNameIsMatched(): void
    {
        $this->runBatch(['Show - S01E01 - TBA', 'Show - S01E02 - TBD [1080p]', 'Show - S01E03 - TBA(1)', 'Show - S01E04 - TBAR']);

        self::assertSame([
            self::TITLE . '/Show - S01E01 - TBA.mkv',
            self::TITLE . '/Show - S01E02 - TBD [1080p].mkv',
            self::TITLE . '/Show - S01E03 - TBA(1).mkv',
        ], $this->planned);
    }

    public function testTbdIsAPlaceholderByDefault(): void
    {
        self::assertSame(['TBA', 'TBD'], RenameTemporaryEpisodeNames::DEFAULT_PLACEHOLDER_TITLES);

        $this->runBatch(['Show - S01E01 - TBD - Episode']);

        self::assertSame([self::TITLE . '/Show - S01E01 - TBD - Episode.mkv'], $this->planned);
    }

    public function testThePlaceholderOptionReplacesTheDefaults(): void
    {
        $this->runBatch(['Show - TBA - Episode', 'Show - Episode 5 - 1080p'], ['placeholder_titles' => ['Episode 5']]);

        self::assertSame([self::TITLE . '/Show - Episode 5 - 1080p.mkv'], $this->planned);
    }

    public function testThePlaceholderIsMatchedCaseSensitively(): void
    {
        $this->runBatch(['Show - tba - Episode']);

        self::assertNull($this->planned);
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
        $task = $this->task([], $path === 'dry', 'Archive TV');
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

    /**
     * A dry run names the subtitle that follows the video to the suggested name, as the real
     * run renames it after Sonarr renames the video, and the real run's report names it too.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testTheReportNamesTheSidecarsThatFollowTheVideo(bool $dryRun): void
    {
        $dir = $this->createTemporaryDirectory('manager-sidecars');
        $source = $dir . '/Show - S01E01 - TBA - 1080p.mkv';
        $destination = $dir . '/Show - S01E01 - Finale - 1080p.mkv';
        file_put_contents($source, 'video');
        file_put_contents($dir . '/Show - S01E01 - TBA - 1080p.en.srt', 'subtitle');
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
        $this->planner->method('plan')->willReturn(Result::successWithArray([$source => MediaManagerFileRename::rename(12, $source, $destination)]));
        $this->commands = $this->createMock(ServarrCommandProcessor::class);
        $this->commands->expects($dryRun ? self::never() : self::once())->method('renameFilesAndWait')
            ->willReturnCallback(static function () use ($source, $destination): Result {
                rename($source, $destination);

                return Result::successWithObject(ServarrCommandStatus::Completed);
            });
        $file = new TaskRunFile($source);
        $batch = new BatchContext([$file]);

        $this->task([], $dryRun, 'Archive TV')->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        $sidecars = array_values(array_filter($outcome->report->details ?? [], static fn($detail): bool => $detail->label === 'Sidecars'));
        self::assertCount(1, $sidecars);
        self::assertSame([['text' => 'Show - S01E01 - Finale - 1080p.en.srt', 'title' => 'From Show - S01E01 - TBA - 1080p.en.srt']], $sidecars[0]->items);
        self::assertSame($dryRun, file_exists($dir . '/Show - S01E01 - TBA - 1080p.en.srt'));
    }

    /**
     * A suggested name past 255 bytes is shortened, and the app writes it because Sonarr
     * renames only to its own suggestion. The title is rescanned after, as for an adjusted name.
     */
    public function testALongSuggestedNameIsShortenedAndWrittenByTheApp(): void
    {
        [$source, $suggested] = $this->longSuggestion();
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->commands->expects(self::once())->method('rescanAndWait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $file = new TaskRunFile($source);
        $batch = new BatchContext([$file]);

        $this->task([])->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed);
        $written = $outcome->outputs[0]->path;
        self::assertSame(dirname($suggested), dirname($written));
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $written);
        self::assertFileExists($written);
        self::assertFileDoesNotExist($source);
        self::assertSame(
            'Name shortened to fit ' . NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')) . ': ' . basename($suggested) . ' became ' . basename($written),
            $outcome->report?->details[0]->text,
        );
    }

    /** The task's Long Name Handling option overrides the setting, so Refuse skips the file and asks Sonarr for nothing. */
    public function testTheLongNamesOptionRefusesALongSuggestedName(): void
    {
        [$source] = $this->longSuggestion();
        $this->commands->expects(self::never())->method('renameFilesAndWait');
        $this->commands->expects(self::never())->method('rescanAndWait');
        $file = new TaskRunFile($source);
        $batch = new BatchContext([$file]);

        $this->task([LongNamesTaskOption::KEY => 'refuse'])->processBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The new name is too long', $outcome->report?->summary);
        self::assertFileExists($source);
    }

    /**
     * A placeholder file in a temporary folder whose planned rename is a 302-byte name.
     *
     * @return array{string, string} The file and the name the planner suggests.
     */
    private function longSuggestion(): array
    {
        $dir = $this->createTemporaryDirectory('manager-long');
        $source = $dir . '/Show - S01E01 - TBA - 1080p.mkv';
        $suggested = $dir . '/Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.mkv';
        file_put_contents($source, 'video');
        $this->planner = $this->createMock(ServarrFileRenameProcessor::class);
        $this->planner->method('plan')->willReturn(Result::successWithArray([
            $source => MediaManagerFileRename::rename(12, $source, $suggested),
        ]));

        return [$source, $suggested];
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $options
     */
    private function runBatch(array $names, array $options = []): void
    {
        $files = array_map(static fn(string $name): TaskRunFile => new TaskRunFile(self::TITLE . '/' . $name . '.mkv'), $names);
        $this->task($options)->processBatch(new BatchContext($files));
    }

    /** @param array<string, mixed> $options */
    private function task(array $options, bool $dryRun = false, string $connectionName = ''): RenameTemporaryEpisodeNames
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn(self::TITLE);
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('resolveTitle')->willReturn(
            Result::successWithObject(new ServarrTitleRef(new ServarrContext($meta, self::TITLE, 'http://host', 'key', connectionName: $connectionName), 3)),
        );
        $taskRunOptions = new TaskRunOptions();
        $taskRunOptions->initialize($options);
        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $fileTransfer = $this->temporaryTransfer(FileTransferFactory::sameDevice());

        return new RenameTemporaryEpisodeNames(
            $config,
            $logger,
            $resultHandler,
            $titlePaths,
            MediaManagerPorts::servarrTitles(MediaManagerPorts::servarrCommands($servarr, $this->commands, $this->planner), $logger),
            MediaManagerPorts::servarrRenamers(MediaManagerPorts::servarrCommands($servarr, $this->commands, $this->planner)),
            new SidecarFiles($fileTransfer, $resultHandler, FixedLongNameConfig::policy(), \Tests\Support\Library\OwedSidecarMovesFactory::repository()),
            $fileTransfer,
            RemoteRenameWaitFactory::onDisk(),
            FileTransferFactory::renamedNameFitter(),
            $taskRunOptions,
            self::createStub(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows::class),
            \Tests\Support\Library\OwedNameTradesFactory::service($fileTransfer),
            new RecordingFileRecords(),
        );
    }

    public function testAPlaceholderIsFoundInANameThatIsNotUtf8(): void
    {
        $this->runBatch(["Show \xE9 - S01E01 - TBA - 1080p", "Show \xE9 - S01E02 - Finale"]);

        self::assertSame([self::TITLE . "/Show \xE9 - S01E01 - TBA - 1080p.mkv"], $this->planned);
    }
}
