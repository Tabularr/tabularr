<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Files\DiskOps;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\SessionMembers;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Batch\Models\FileSource;
use App\Tasks\Execution\DryRunEditDialog;
use App\Tasks\Execution\EditDryRunOptions;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ExportAsCsvSystemTask;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\MoveToTrash;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Edit Options opens Run Task on a dry run's options, files, and scope, and its launch starts a
 * new dry run of a person's over the files and folders that still exist, with the options the
 * dialog does not show carried from the dry run.
 */
#[AllowMockObjectsWithoutExpectations]
final class EditDryRunOptionsTest extends TestCase
{
    use AssertsResults;
    use BuildsStoppedRunLogs;
    use CreatesTemporaryDirectories;

    private string $root = '';

    /** @var list<array<string, mixed>> */
    private array $launches = [];

    /** @var array<string, int> the live library files the stub library holds */
    private array $libraryFiles = [];

    /** @var list<string> the paths the stub library recorded as files, deleted or not */
    private array $recordedFiles = [];

    /** @var list<TaskPreset> */
    private array $presets = [];

    private int $cancels = 0;

    /** The folder whose drive or share gives no answer, or empty while every path answers. */
    private string $silentRoot = '';

    /** @return iterable<string, array{string}> */
    public static function origins(): iterable
    {
        yield 'a person' => ['manual'];
        yield 'a schedule' => [ScheduledTaskLauncher::TRIGGER_SCHEDULE];
        yield 'a Sonarr trigger' => ['sonarr'];
        yield 'an API call' => ['external'];
    }

    /**
     * The dialog opens on the dry run's own options with Dry Run on, whoever started it, and a
     * run no person or schedule started walks the disk again, as its Retry would. The new run is
     * a person's run with the dialog's options over the dry run's.
     */
    #[DataProvider('origins')]
    public function testTheDialogOpensOnTheDryRunsOptionsAndTheNewRunIsAPersonsRun(string $origin): void
    {
        $job = $this->job(['id' => 7, 'origin' => $origin, 'trigger_source' => $origin, 'options_json' => json_encode(['dry_run' => true, 'overwrite' => true, 'log_reasoning' => true])]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        $walks = !in_array($origin, ['manual', ScheduledTaskLauncher::TRIGGER_SCHEDULE], true);
        self::assertSame(['dry_run' => true, 'overwrite' => true, 'log_reasoning' => true] + ($walks ? ['file_source' => FileSource::DISK] : []), $form['options']);
        self::assertSame(TaskKeys::of(ConvertToMkv::class), $form['task_key']);

        self::assertSucceeded($this->service($job)->launch(7, ['dry_run' => true, 'overwrite' => false], [], false));
        $launch = $this->lastLaunch();
        self::assertSame(['manual', 'manual'], [$launch['trigger_source'], $launch['origin']], 'The new run is a person\'s run.');
        self::assertSame(['dry_run' => true, 'overwrite' => false, 'log_reasoning' => true] + ($walks ? ['file_source' => FileSource::DISK] : []), $launch['options'], 'The dialog\'s options win, and the rest come from the dry run.');
        self::assertSame([], $launch['preset_ids']);
        self::assertArrayNotHasKey('plan', $launch, 'The new run plans afresh, as a launch from Run Task does.');
        self::assertArrayNotHasKey('retry_of_job_id', $launch);
        self::assertArrayNotHasKey('real_run_of_job_id', $launch, 'The new run is a dry run of its own, not the dry run\'s real run.');
        self::assertTrue($launch[TaskFirstScanGate::NOTICE_INPUT], 'A library whose first scan has not finished asks first, as Run Task does.');
        self::assertSame(0, $this->cancels, 'A finished dry run stays as it was.');
    }

    /**
     * The targets are the dry run's files and folders that still exist, in its order: a file the
     * library holds live with its id, a folder on the disk, and a file outside the library on the
     * disk. The rest are left out, and the dialog says how many of each, so the new run takes
     * exactly what the dialog counted.
     */
    public function testTheTargetsAreTheFilesAndFoldersThatStillExist(): void
    {
        $libraryFile = $this->root . '/Show/Show - S01E01.mkv';
        $folder = $this->root . '/Show/Season 02';
        mkdir($folder, 0o777, true);
        file_put_contents($libraryFile, 'x');
        // A file the library still holds live, deleted since, which no scan has seen yet.
        $deletedFile = $this->root . '/Show/Show - S01E03.mkv';
        $outsideFile = $this->root . '/outside.mkv';
        file_put_contents($outsideFile, 'x');
        $goneFile = $this->root . '/Show/Show - S01E02.mkv';
        $goneFolder = $this->root . '/Show/Season 03';
        $this->libraryFiles = [$libraryFile => 41, $deletedFile => 43];
        $this->recordedFiles = [$goneFile, $deletedFile];
        $job = $this->job(['target_paths_json' => json_encode([$libraryFile, $goneFile, $folder, $goneFolder, $outsideFile, $deletedFile])]);

        $form = self::assertSucceeded($this->service($job)->form(7));

        self::assertSame([
            ['type' => 'file', 'path' => $libraryFile, 'id' => 41],
            ['type' => 'folder', 'path' => $folder],
            ['type' => 'file', 'path' => $outsideFile],
        ], $form['targets']);
        self::assertSame('', $form['scope']);
        self::assertSame([['message' => '3 of the dry run\'s files and folders no longer exist, so this run leaves them out.', 'type' => 'warning']], $form['notices']);

        self::assertSucceeded($this->service($job)->launch(7, [], [], false));
        self::assertSame([$libraryFile, $folder, $outsideFile], $this->lastLaunch()['target_paths']);
    }

    /** One gone file, and two gone files, are each said as they read. */
    public function testTheGoneLineCountsWhatIsGone(): void
    {
        $one = $this->root . '/a.mkv';
        $this->recordedFiles = [$one, $this->root . '/b.mkv'];
        $kept = $this->root . '/kept.mkv';
        file_put_contents($kept, 'x');
        $this->libraryFiles = [$kept => 3];

        $form = self::assertSucceeded($this->service($this->job(['target_paths_json' => json_encode([$kept, $one])]))->form(7));
        self::assertSame('1 file of the dry run no longer exists, so this run leaves it out.', $form['notices'][0]['message']);

        $form = self::assertSucceeded($this->service($this->job(['target_paths_json' => json_encode([$kept, $one, $this->root . '/b.mkv'])]))->form(7));
        self::assertSame('2 files of the dry run no longer exist, so this run leaves them out.', $form['notices'][0]['message']);
    }

    /**
     * A gone path the library never held, such as the subtitle file a Bazarr trigger named, may
     * have been a file or a folder, so the line names neither alone rather than call a file a
     * folder.
     */
    public function testAGonePathTheLibraryNeverHeldIsNotCalledAFolder(): void
    {
        $kept = $this->root . '/kept.mkv';
        file_put_contents($kept, 'x');
        $this->libraryFiles = [$kept => 3];
        $job = $this->job(['target_paths_json' => json_encode([$kept, $this->root . '/Show - S01E01.en.srt'])]);

        $form = self::assertSucceeded($this->service($job)->form(7));

        self::assertSame([['message' => '1 of the dry run\'s files and folders no longer exists, so this run leaves it out.', 'type' => 'warning']], $form['notices']);
    }

    /** A dry run none of whose files and folders still exists says so, and its edited run refuses. */
    public function testNothingLeftRefusesTheLaunch(): void
    {
        $job = $this->job(['target_paths_json' => json_encode([$this->root . '/gone.mkv'])]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame([], $form['targets']);
        self::assertSame('None of the files and folders of the dry run exists any more, so there is nothing to run on.', $form['notices'][0]['message']);

        $launch = $this->service($job)->launch(7, [], [], false);
        self::assertTrue($launch->isInvalidArgumentFailure());
        self::assertSame([], $this->launches, 'Nothing launched.');
    }

    /**
     * A file or folder on a drive or share that gives no answer is not called gone, because it
     * may come back, and the dialog says why the run leaves it out. The disk is asked through the
     * guard that keeps a silent share from holding the request, so no path is opened here.
     */
    public function testAPathOnStorageThatDoesNotAnswerIsNotCalledGone(): void
    {
        $kept = $this->root . '/kept.mkv';
        file_put_contents($kept, 'x');
        $this->silentRoot = $this->root . '/share';
        $silentFile = $this->silentRoot . '/Show - S01E01.mkv';
        $silentFolder = $this->silentRoot . '/Season 02';
        $gone = $this->root . '/gone.mkv';
        $this->libraryFiles = [$kept => 3, $silentFile => 4];
        $this->recordedFiles = [$gone];
        $job = $this->job(['target_paths_json' => json_encode([$kept, $silentFile, $silentFolder, $gone])]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame([['type' => 'file', 'path' => $kept, 'id' => 3]], $form['targets']);
        self::assertSame([
            ['message' => '1 file of the dry run no longer exists, so this run leaves it out.', 'type' => 'warning'],
            ['message' => '2 of the dry run\'s files and folders are on a drive or network share that did not answer, so this run leaves them out.', 'type' => 'warning'],
        ], $form['notices']);

        self::assertSucceeded($this->service($job)->launch(7, [], [], false));
        self::assertSame([$kept], $this->lastLaunch()['target_paths']);
    }

    /** A dry run whose every path is on storage that gives no answer says so, and its launch refuses. */
    public function testNothingReachedRefusesTheLaunchAndSaysWhy(): void
    {
        $this->silentRoot = $this->root . '/share';
        $job = $this->job(['target_paths_json' => json_encode([$this->silentRoot . '/a.mkv', $this->silentRoot . '/Season 01'])]);
        $sentence = 'None of the files and folders of the dry run could be reached, because their drive or network share did not answer, so there is nothing to run on.';

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame([], $form['targets']);
        self::assertSame([['message' => $sentence, 'type' => 'warning']], $form['notices']);

        $launch = $this->service($job)->launch(7, [], [], false);
        self::assertTrue($launch->isInvalidArgumentFailure());
        self::assertSame($sentence, $launch->getMessage());
        self::assertSame([], $this->launches, 'Nothing launched.');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusalSentences(): iterable
    {
        yield 'a real run' => [['options_json' => json_encode(['dry_run' => false])], NameMark::fromStars('Task run #7 is not a dry run, so it has no *Edit Options*.')];
        yield 'a dry run being stopped' => [['status' => 'running', 'cancel_requested_at' => '2026-12-13 10:00:00'], 'Dry run #7 is being stopped, so its options can be edited once it has stopped.'];
        yield 'a dry run of a task Run Task does not start' => [['task_key' => TaskKeys::of(CopyFiles::class)], NameMark::fromStars('*Run Task* does not start Copy Files, so its dry run has no *Edit Options*.')];
    }

    /**
     * A refusal says which of its reasons holds, because a second tab whose launch meets a dry
     * run the first tab's launch is stopping shows it to a person.
     *
     * @param array<string, mixed> $row
     */
    #[DataProvider('refusalSentences')]
    public function testARefusalSaysWhyEditOptionsIsNotOffered(array $row, string $sentence): void
    {
        $job = $this->job($row);

        self::assertSame($sentence, $this->service($job)->form(7)->getMessage());
        self::assertSame($sentence, $this->service($job)->launch(7, [], [], false)->getMessage());
    }

    /** A whole-scope run names its scope, and its edited run covers the whole scope again. */
    public function testAWholeScopeRunCoversItsWholeScopeAgain(): void
    {
        $job = $this->job(['target_paths_json' => '[]', 'target_summary' => 'All libraries', 'options_json' => json_encode(['dry_run' => true, 'run_all' => true])]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame([], $form['targets']);
        self::assertSame('All libraries', $form['scope']);
        self::assertSame([], $form['notices']);
        self::assertArrayNotHasKey('run_all', $form['options'], 'The scope is a launch key, never an option the form holds.');

        self::assertSucceeded($this->service($job)->launch(7, ['dry_run' => true], [], false));
        $launch = $this->lastLaunch();
        self::assertTrue($launch['run_all']);
        self::assertSame([], $launch['target_paths']);
    }

    /** A task with a fixed target of its own names it itself, so the dry run gives no scope. */
    public function testAFixedTargetTaskHasNoScope(): void
    {
        $job = $this->job(['task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class), 'target_paths_json' => null, 'options_json' => json_encode(['dry_run' => true, 'connection_ids' => ['7']])]);

        $form = self::assertSucceeded($this->service($job)->form(7));

        self::assertSame('', $form['scope']);
        self::assertSame(['7'], $form['options']['connection_ids']);
    }

    /**
     * A task whose target is the table's view opens on the dry run's view, never the table's
     * current one, and its edited run reads that view, because the dialog does not send it.
     */
    public function testATableViewTaskKeepsTheDryRunsView(): void
    {
        $view = ['view' => 'filter=abc&sort=size', 'view_summary' => 'Filter: Big files. Sort: Size, descending. Columns: Name.'];
        $job = $this->job(['task_key' => TaskKeys::of(ExportAsCsvSystemTask::class), 'target_paths_json' => '[]', 'options_json' => json_encode(['dry_run' => true] + $view)]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame($view['view_summary'], $form['view_summary']);
        self::assertSame('', $form['scope'], 'The view is the target, so the dialog names no scope.');

        self::assertSucceeded($this->service($job)->launch(7, ['dry_run' => true, 'run_time_limit_seconds' => 60], [], false));
        $options = $this->lastOptions();
        self::assertSame([$view['view'], $view['view_summary'], 60], [$options['view'], $options['view_summary'], $options['run_time_limit_seconds']]);
    }

    /**
     * Edit Tracks' job keeps recipes, so the dialog chooses each preset whose recipe the dry run
     * used, in the dry run's order, whatever order the recipe's keys were saved in, and says how
     * many recipes no preset has any more. Its edited run takes the presets the dialog posts.
     */
    public function testEditTracksChoosesThePresetsWhoseRecipesTheDryRunUsed(): void
    {
        $key = TaskKeys::of(EditTracks::class);
        $first = ['audio' => ['keep' => ['eng']], 'mode' => 'keep'];
        $second = ['subtitles' => ['remove' => ['forced']], 'default' => ['audio' => 'eng']];
        $changed = ['audio' => ['keep' => ['fre']]];
        $this->presets = [
            new TaskPreset(5, 'Second', $key, null, ['track_recipe' => ['default' => ['audio' => 'eng'], 'subtitles' => ['remove' => ['forced']]]], '', '', null, null),
            new TaskPreset(7, 'First', $key, null, ['track_recipe' => $first], '', '', null, null),
            new TaskPreset(9, 'Other task', TaskKeys::of(ConvertToMkv::class), null, ['track_recipe' => $changed], '', '', null, null),
        ];
        $file = $this->root . '/movie.mkv';
        file_put_contents($file, 'x');
        $this->libraryFiles = [$file => 12];
        $job = $this->job(['task_key' => $key, 'target_paths_json' => json_encode([$file]), 'options_json' => json_encode(['dry_run' => true, 'track_recipes' => [$first, $second, $changed]])]);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame(['7', '5'], $form['preset_ids']);
        self::assertSame('A preset the dry run used was changed or deleted since, so it is not chosen.', $form['notices'][0]['message']);
        self::assertArrayNotHasKey('track_recipes', $form['options'], 'The presets carry the recipes, so the options carry none.');

        self::assertSucceeded($this->service($job)->launch(7, ['dry_run' => true], [7, 5], false));
        $launch = $this->lastLaunch();
        self::assertSame([7, 5], $launch['preset_ids']);
        self::assertArrayNotHasKey('track_recipes', $this->lastOptions());
    }

    /**
     * Edit Options is offered while the dry run waits or works, and its edited run then stops the
     * dry run, which the dialog says first and the answer says after.
     */
    public function testAWorkingDryRunStopsWhenTheEditedRunStarts(): void
    {
        $job = $this->job(['status' => 'running']);

        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame([['message' => 'Dry run #7 has not finished, so it stops when this run starts.', 'type' => 'info']], $form['notices']);

        $payload = self::assertSucceeded($this->service($job)->launch(7, [], [], false));
        self::assertIsArray($payload);
        self::assertTrue($payload['stopped_dry_run']);
        self::assertSame(1, $this->cancels);
    }

    /** A first-scan notice launches nothing yet, so the working dry run goes on until the person answers. */
    public function testAFirstScanNoticeLeavesTheDryRunWorking(): void
    {
        $job = $this->job(['status' => 'running']);
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 0, 'first_scan_notice' => ['message' => 'Wait.']]));

        self::assertSucceeded($this->service($job, $handler)->launch(7, [], [], false));
        self::assertSame(0, $this->cancels);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedRuns(): iterable
    {
        yield 'a real run' => [['options_json' => json_encode(['dry_run' => false])]];
        yield 'a dry run being stopped' => [['status' => 'running', 'cancel_requested_at' => '2026-12-13 10:00:00']];
        yield 'a dry run of a task Run Task does not start' => [['task_key' => TaskKeys::of(CopyFiles::class)]];
    }

    /**
     * A real run, a dry run being stopped, and a dry run of a task Run Task does not start have no
     * Edit Options, and a launch for one is refused, whatever a request names.
     *
     * @param array<string, mixed> $row
     */
    #[DataProvider('refusedRuns')]
    public function testEditOptionsRefusesARunItIsNotOfferedFor(array $row): void
    {
        $job = $this->job($row);

        self::assertFalse(EditDryRunOptions::isOffered($job, (new TaskRegistry())->get($job->taskKey)?->isTaskPickerEligible() ?? false));
        self::assertTrue($this->service($job)->form(7)->isInvalidArgumentFailure());
        self::assertTrue($this->service($job)->launch(7, [], [], false)->isInvalidArgumentFailure());
        self::assertSame([], $this->launches);
    }

    /** @return iterable<string, array{class-string, string, array<string, mixed>}> */
    public static function dialogTasks(): iterable
    {
        yield 'Set Episode Order in Media Servers' => [SetEpisodeOrderSystemTask::class, 'set-episode-order', ['series' => ['12=order:tvdbDvd'], 'connection_ids' => [3], 'save_first' => false]];
        yield 'Restore Watch History' => [WatchHistoryRestoreSystemTask::class, 'watch-history-restore', ['save' => 'plex-2026-12-20', 'accounts' => ['1'], 'title_ids' => [12], 'clear' => true]];
        yield 'Move to Trash' => [MoveToTrash::class, 'delete', ['ask_connections_to_rescan' => true]];
        yield 'Delete Title' => [DeleteTitle::class, 'delete', ['remove_from_media_manager' => true]];
    }

    /**
     * A dry run of a task its own dialog starts offers Edit Options, whose answer names that dialog
     * with the dry run's options, and the launch through Run Task is refused, because the dialog's
     * own button starts the new run.
     *
     * @param class-string $class
     * @param array<string, mixed> $options
     */
    #[DataProvider('dialogTasks')]
    public function testADryRunOfATaskItsOwnDialogStartsOpensThatDialog(string $class, string $dialog, array $options): void
    {
        $job = $this->job(['task_key' => TaskKeys::of($class), 'options_json' => json_encode(['dry_run' => true] + $options), 'target_paths_json' => json_encode([])]);
        $definition = (new TaskRegistry())->get($job->taskKey);
        self::assertNotNull($definition);

        self::assertTrue(EditDryRunOptions::isOffered($job, DryRunEditDialog::of($definition->getClassName(), $definition->isTaskPickerEligible()) !== null));
        $form = self::assertSucceeded($this->service($job)->form(7));
        self::assertSame($dialog, $form['dialog']);
        foreach ($options as $key => $value) {
            self::assertSame($value, $form['options'][$key] ?? null, $key);
        }
        self::assertTrue($this->service($job)->launch(7, [], [], false)->isInvalidArgumentFailure());
        self::assertSame([], $this->launches);
    }

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('edit-dry-run'));
    }

    /** @param array<string, mixed> $row */
    private function job(array $row): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow($row + [
            'id' => 7,
            'task_key' => TaskKeys::of(ConvertToMkv::class),
            'status' => 'completed',
            'trigger_source' => 'manual',
            'origin' => 'manual',
            'target_paths_json' => json_encode([$this->root]),
            'options_json' => json_encode(['dry_run' => true]),
        ]));
    }

    private function service(TaskJob $job, ?TaskHandler $handler = null): EditDryRunOptions
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        if ($handler === null) {
            $handler = self::createStub(TaskHandler::class);
            $handler->method('launch')->willReturnCallback(function (array $input): Result {
                $launch = [];
                foreach ($input as $key => $value) {
                    $launch[(string) $key] = $value;
                }
                $this->launches[] = $launch;

                return Result::successWithArray(['job_id' => 99]);
            });
        }
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('requestCancel')->willReturnCallback(function (): Result {
            $this->cancels++;

            return Result::successWithInt(1);
        });
        $lifecycle->method('forceCancelFinalize')->willReturn(Result::successWithInt(1));
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileIdsByPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(
            array_filter($this->libraryFiles, static fn(string $path): bool => in_array($path, $paths, true), ARRAY_FILTER_USE_KEY),
        ));
        $files->method('findRecordedFilePaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(
            array_values(array_filter($this->recordedFiles, static fn(string $path): bool => in_array($path, $paths, true))),
        ));
        $presets = self::createStub(TaskPresetRepository::class);
        $presets->method('listAll')->willReturnCallback(fn(): Result => Result::successWithArray($this->presets));
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        $registry = new TaskRegistry();
        $service = new TaskLifecycleService(
            $handler,
            $jobs,
            $lifecycle,
            $mercure,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            $registry,
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );

        return new EditDryRunOptions($jobs, $registry, $service, $files, $presets, self::createStub(ResultHandler::class), $this->guard());
    }

    /**
     * The disk guard, which answers every path in this process except one under the silent root,
     * which gets no answer, as a share that does not answer gets none.
     */
    private function guard(): UnreachableRootGuard
    {
        $mounts = new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file');
        if ($this->silentRoot === '') {
            return new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new InProcessDiskQuestions(), $mounts);
        }

        return new class ($this->silentRoot, $mounts) extends UnreachableRootGuard {
            public function __construct(private readonly string $silent, MountTable $mounts)
            {
                parent::__construct(new SpyLogger(), new SettableMonotonicClock(), new InProcessDiskQuestions(), $mounts);
            }

            public function ask(array $questions, ?float $patienceSeconds = null): array
            {
                $answers = [];
                foreach ($questions as $index => $question) {
                    if (!str_starts_with($question[1], $this->silent . '/')) {
                        $answers[$index] = DiskOps::answer($question[0], $question[1]);
                    }
                }

                return $answers;
            }
        };
    }

    /** @return array<string, mixed> the options the last launch asked for */
    private function lastOptions(): array
    {
        $options = $this->lastLaunch()['options'];
        self::assertIsArray($options);
        $named = [];
        foreach ($options as $key => $value) {
            $named[(string) $key] = $value;
        }

        return $named;
    }

    /** @return array<string, mixed> */
    private function lastLaunch(): array
    {
        $launch = end($this->launches);
        self::assertIsArray($launch);
        self::assertIsArray($launch['options']);

        return $launch;
    }
}
