<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\RunOptions;
use App\Config\Cli\TaskOptionArgParser;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Connections\Registry\ConnectionRole;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\WorkFolderService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRunEffect;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Cli\CliTaskRunner;
use App\Tasks\Cli\SystemTaskCliExecutor;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\System\RereadMediaInfoSystemTask;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\Logging\DetachedLoggerFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\StubsTaskRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\ToolAvailabilityFactory;

/**
 * Fences `bin/run.php`'s entry point.
 *
 * `run(array $argv)` reads the argv it is handed, with the grammar the bootstrap's
 * CliArgsParser reads the same line with. `getopt()` reads the SAPI's own command line
 * instead, and a getopt-style parse stops at the first positional token, such as the path
 * after `--file`.
 *
 * What is pinned here is mostly exit codes, because this process is normally run
 * unattended by cron or a systemd unit and its exit code is the only thing anybody
 * looks at. A path that returns 0 having done nothing is indistinguishable from a
 * successful run.
 */
final class CliTaskRunnerTest extends TestCase
{
    use StubsTaskRegistry;

    private SpyLogger $logger;

    /** @var list<string> */
    private array $userTaskKeys = [];

    /** @var list<string> */
    private array $systemTaskKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new SpyLogger();
        $this->userTaskKeys = [];
        $this->systemTaskKeys = [];
    }

    // Exit codes

    /**
     * An unknown task is a failure. A scheduler entry naming a task that was
     * renamed or deleted must make the unit fail, not report success while the
     * work stops happening.
     */
    public function testAnUnknownTaskIsAFailure(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];

        self::assertSame(1, $this->runCli('--run', 'find-hgih-bitrate'));
        self::assertStringContainsString('Unknown task: find-hgih-bitrate', $this->echoedText());
    }

    /**
     * `--run` with its value missing is a failure too. It parses away to nothing,
     * so falling through to the help text would exit 0. A truncated cron line
     * reporting success forever.
     */
    public function testRunWithNoTaskNameIsAFailureRatherThanSilentHelp(): void
    {
        self::assertSame(1, $this->runCli('--run'));
        self::assertStringContainsString('--run needs a task handle or key', $this->echoedText());
    }

    /**
 * ...but an explicit `--help` or `--list` BEFORE it still wins, so the check cannot
 * turn a genuine help request into an error.
 */
    public function testAnExplicitHelpOrListStillWinsOverTheMissingValueCheck(): void
    {
        self::assertSame(0, $this->runCli('--help', '--run'));
        self::assertSame(0, $this->runCli('--list', '--run'));
    }

    /**
     * `--run --help` is a help request. A value is never read from a token that begins with
     * a dash, which is the grammar the bootstrap's CliArgsParser reads the same line with,
     * and that parser has already shown help for `--help` anywhere on it.
     */
    public function testRunFollowedByHelpIsAHelpRequest(): void
    {
        self::assertSame(0, $this->runCli('--run', '--help'));
        self::assertStringContainsString('Usage:', $this->echoedText());
        self::assertStringNotContainsString('Unknown task', $this->echoedText());
    }

    /** `--run=` names no task, so it is refused the way a bare `--run` is. */
    public function testRunWithAnEmptyValueIsAFailure(): void
    {
        self::assertSame(1, $this->runCli('--run='));
        self::assertStringContainsString('--run needs a task handle or key', $this->echoedText());
    }

    /** No arguments at all is a help request, and help is a success. */
    public function testNoArgumentsPrintsHelpAndSucceeds(): void
    {
        self::assertSame(0, $this->runCli());
        self::assertStringContainsString('Usage:', $this->echoedText());
    }

    public function testVersionPrintsAVersionAndSucceeds(): void
    {
        self::assertSame(0, $this->runCli('--version'));
        self::assertMatchesRegularExpression('/\d+\.\d+\.\d+/', $this->echoedText());
    }

    /** `--version` is answered before anything else, even alongside a task. */
    public function testVersionShortCircuitsBeforeAnyTaskIsResolved(): void
    {
        self::assertSame(0, $this->runCli('--version', '--run', 'no-such-task'));
        self::assertStringNotContainsString('Unknown task', $this->echoedText());
    }

    // Listing and suggestions

    /** The list prints each task's label, handle and key, user tasks before system tasks. */
    public function testTheListSeparatesUserTasksFromSystemTasks(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class), TaskKeys::of(Remux::class)];
        $this->systemTaskKeys = [TaskKeys::scan('scan')];

        self::assertSame(0, $this->runCli('--list'));

        [$user, $system] = explode('System tasks:', $this->echoedText()) + ['', ''];
        self::assertMatchesRegularExpression('/Find Tracks Longer Than Video\s+find-tracks-longer-than-video\s+' . TaskKeys::of(FindTracksLongerThanVideo::class) . '/', $user);
        self::assertMatchesRegularExpression('/Remux\s+remux\s+' . TaskKeys::of(Remux::class) . '/', $user);
        self::assertStringNotContainsString(TaskKeys::scan('scan'), $user);
        self::assertMatchesRegularExpression('/Library Scan\s+library-scan\s+' . TaskKeys::scan('scan') . '/', $system);
    }

    /** A task runs by its handle or by its key, and both name the same task. */
    public function testATaskRunsByItsHandleOrItsKey(): void
    {
        $this->userTaskKeys = [TaskKeys::of(ConvertToMkv::class)];
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        self::assertSame(1, $this->runCli('--run', 'convert-to-mkv'));
        self::assertStringContainsString('Convert to MKV cannot run', $this->echoedText());
        self::assertSame(1, $this->runCli('--run', TaskKeys::of(ConvertToMkv::class)));
        self::assertSame(2, substr_count($this->echoedText(), 'Convert to MKV cannot run'));
        self::assertStringNotContainsString('Unknown task', $this->echoedText());
    }

    /** A typo gets the handles that share the first dash-segment of what was typed. */
    public function testATypoSuggestsTasksSharingItsFirstSegment(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class), TaskKeys::of(CheckVideoTruncation::class), TaskKeys::of(Remux::class)];

        self::assertSame(1, $this->runCli('--run', 'find-hgih-bitrate'));

        $out = $this->echoedText();
        self::assertStringContainsString('Did you mean one of:', $out);
        self::assertStringContainsString('  find-tracks-longer-than-video', $out);
        self::assertStringNotContainsString('check-video-truncation', $out, 'check-video-truncation shares no prefix with find-*');
        self::assertStringNotContainsString('remux', $out, 'remux shares no prefix with find-*');
    }

    /** With nothing similar to suggest it points at --list instead of an empty list. */
    public function testAnUnrecognizableTaskPointsAtTheListing(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];

        self::assertSame(1, $this->runCli('--run', 'zzz-nothing-like-this'));
        self::assertStringContainsString('Run --list', $this->echoedText());
        self::assertStringNotContainsString('Did you mean', $this->echoedText());
    }

    // --option plumbing

    /**
 * A malformed `--option` warns rather than being swallowed. Without the warning a
 * mistyped option looks exactly like a correct one: the run succeeds and the knob
 * simply never applies.
 */
    public function testAMalformedOptionIsWarnedAboutRatherThanSwallowed(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];

        // The task is unknown so nothing executes; the option parse still happened.
        $this->runCli('--run', 'nope', '--option', 'bitrate_threshold_kbps');

        self::assertStringContainsString(
            'Ignoring malformed --option',
            $this->loggedAtAnyLevel(),
            'A --option with no "=" must be reported, not dropped silently.',
        );
    }

    /**
     * An `--option` after `--file <path>` is still read. A getopt-style parse ended at the
     * path, so every option behind it vanished with no warning and the task ran without it.
     */
    public function testAnOptionAfterAFilePathIsStillRead(): void
    {
        $this->runCli('--run', 'nope', '--file', 'C:/media/Show/ep.en.srt', '--option', 'bitrate_threshold_kbps');

        self::assertStringContainsString('Ignoring malformed --option', $this->loggedAtAnyLevel());
    }

    /**
     * An `--option` after `--file <path>` reaches routing as the key it is, rather than
     * vanishing and leaving the run without it.
     */
    public function testAnOptionAfterAFilePathReachesRouting(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);

        $logged = $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--file', 'C:/media/Show/ep.en.srt', '--option', 'skip_processed=false');

        self::assertStringContainsString('options=skip_processed', $logged);
        self::assertStringContainsString('past the gate', $logged);
    }

    /** One dry run stays, the flag. `--option dry_run=true` is refused before anything happens. */
    public function testADryRunAsAnOptionIsRefusedForTheFlag(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);

        $logged = $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--file', 'C:/media/Show/ep.en.srt', '--option', 'dry_run=true');

        self::assertStringContainsString('A dry run is --dry-run, not --option dry_run. Nothing ran.', $logged);
        self::assertStringNotContainsString('past the gate', $logged);
    }

    /** A system task with no dry run refuses `--dry-run` rather than running for real. */
    public function testADryRunOfASystemTaskWithoutOneIsRefused(): void
    {
        $this->systemTaskKeys = [TaskKeys::scan('scan')];
        $this->registry = $this->registryWith(TaskKeys::scan('scan'), label: 'Library Scan', writesFiles: false, isSystemTask: true);
        $this->runOptions = new \App\Config\Cli\RunOptions(['dry-run' => true]);

        $logged = $this->textAfterRunning(TaskKeys::scan('scan'));

        self::assertStringContainsString('Library Scan has no dry run. Nothing ran.', $logged);
    }

    /**
     * An option the task does not declare refuses the run before anything happens. Dropped
     * with a warning, `--option dry-run=true` would run the task for real.
     */
    public function testAnUndeclaredOptionRefusesTheRunBeforeAnythingHappens(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);

        $logged = $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--file', 'C:/media/Show/ep.en.srt', '--option', 'dry-run=true');

        self::assertStringContainsString('Clean Subtitle Files does not take --option dry-run. Nothing ran.', $logged);
        self::assertStringContainsString('dry_run', $logged, 'The refusal names the options the task takes.');
        self::assertStringNotContainsString('past the gate', $logged);
        self::assertSame(1, $this->runCli('--run', TaskKeys::of(CleanSubtitleFiles::class), '--option', 'dry-run=true'));
    }

    /** A retired task's handle or key names the task it was, and starts nothing. */
    public function testARetiredTaskSaysItIsNoLongerATask(): void
    {
        $this->registry = new TaskRegistry();
        $key = array_key_last(TaskRegistry::RETIRED_KEYS);
        $name = TaskRegistry::RETIRED_KEYS[$key];

        foreach ([TaskDefinition::handleOf($name), $key] as $asked) {
            self::assertSame(1, $this->runnerWith($this->catalog())->run(['run.php', '--run', $asked]));
            self::assertStringContainsString($name . ' is no longer a task.', $this->echoedText(), $asked);
            self::assertStringNotContainsString('past the gate', $this->echoedText());
        }
    }

    /** A well-formed option produces no such warning. */
    public function testAWellFormedOptionDoesNotWarn(): void
    {
        $this->runCli('--run', 'nope', '--option', 'bitrate_threshold_kbps=8000');

        self::assertStringNotContainsString('Ignoring malformed --option', $this->loggedAtAnyLevel());
    }

    // Failure containment

    /**
 * A throwing collaborator becomes exit 1, not an uncaught fatal. The catch is what
 * lets the failure reach the log at all; without it the process dies before the
 * runner can say which task it died on.
 */
    public function testAThrowingCollaboratorBecomesExitOneRatherThanAFatal(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];
        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willThrowException(new \RuntimeException('app_settings unreadable'));

        $exitCode = $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', TaskKeys::of(FindTracksLongerThanVideo::class)]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Unhandled exception', $this->loggedAtAnyLevel());
        self::assertStringContainsString('app_settings unreadable', $this->loggedAtAnyLevel());
    }

    // Library access

    /**
     * `bin/run.php --run` reaches an executor directly, so this is the one door with no
     * launch behind it. A cron line that ran a writing task every night must stop and say
     * why, rather than running and skipping every file it found while exiting 0.
     */
    public function testAWritingTaskExitsNonZeroWhileTheInstallIsReadOnly(): void
    {
        $this->userTaskKeys = [TaskKeys::of(ConvertToMkv::class)];
        $this->registry = $this->registryWith(TaskKeys::of(ConvertToMkv::class), label: 'Convert to MKV', writesFiles: true);
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        $exitCode = $this->runCli('--run', TaskKeys::of(ConvertToMkv::class));

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Convert to MKV cannot run', $this->echoedText());
        self::assertStringContainsString(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $this->echoedText());
    }

    /**
     * A task that takes files out of the library names its titles, so `--run-all` is refused
     * before anything moves, as the app refuses a folder that holds a library.
     */
    public function testATaskThatTakesFilesOutRefusesARunOverEveryLibrary(): void
    {
        $taskKey = TaskKeys::of(\App\Tasks\User\Manage\MoveToTrash::class);
        $this->userTaskKeys = [$taskKey];
        $this->registry = new TaskRegistry();
        $this->runOptions = new \App\Config\Cli\RunOptions(['run-all' => true]);

        $exitCode = $this->runCli('--run', $taskKey);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('a run over every library takes every title', $this->echoedText());
    }

    /**
     * A task that declares MediaInfo is refused before a job exists when the tool is missing,
     * with the sentence the app and the API give, rather than starting and failing per file.
     */
    public function testATaskWhoseDeclaredToolIsMissingIsRefusedBeforeItStarts(): void
    {
        $taskKey = TaskKeys::of(RereadMediaInfoSystemTask::class);
        $this->systemTaskKeys = [$taskKey];
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cli-runner-missing-mediainfo-' . bin2hex(random_bytes(4));
        $this->toolPreflight = new TaskToolPreflight(ToolAvailabilityFactory::configured(['mediainfo' => $missing]));
        $hydrator = $this->createMock(ConfigSettingsHydrator::class);
        $hydrator->expects(self::never())->method('hydrate');

        $exitCode = $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', 're-read-mediainfo']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(
            'Re-read MediaInfo cannot run: No executable exists at the path configured for MediaInfo (' . $missing . '). '
                . ToolAvailability::FIX_HINT,
            $this->echoedText(),
        );
    }

    /** A task whose media manager is not connected is refused with the sentence the app gives. */
    public function testATaskWhoseConnectionIsMissingIsRefusedBeforeItStarts(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];
        $this->registry = $this->registryWith(TaskKeys::of(FindTracksLongerThanVideo::class), label: 'Find Tracks Longer Than Video', writesFiles: false, requiredConnections: [ConnectionRole::MediaManager]);
        $this->connectionPreflight = new TaskConnectionPreflight(StubConnectionRegistry::empty()->providers());
        $hydrator = $this->createMock(ConfigSettingsHydrator::class);
        $hydrator->expects(self::never())->method('hydrate');

        self::assertSame(1, $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', TaskKeys::of(FindTracksLongerThanVideo::class)]));
        self::assertStringContainsString(
            'Find Tracks Longer Than Video cannot run: no Radarr, Sonarr, or Lidarr is connected. ' . TaskConnectionPreflight::FIX_HINT,
            $this->echoedText(),
        );
    }

    /**
     * While Allow Tabularr to Write NFO Files is off, a run of Write NFO Files from the command line is
     * refused with the sentence Run Task shows, before anything is read or written.
     */
    public function testWriteNfoFilesIsRefusedWhileTheNfoSwitchIsOff(): void
    {
        $this->userTaskKeys = [TaskKeys::of(WriteNfoFiles::class)];
        $hydrator = $this->createMock(ConfigSettingsHydrator::class);
        $hydrator->expects(self::never())->method('hydrate');

        self::assertSame(1, $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', TaskKeys::of(WriteNfoFiles::class)]));
        self::assertStringContainsString(NfoWriteGate::taskRefusal('Write NFO Files'), $this->echoedText());
    }

    /**
     * A run naming a protected file or title folder is refused before a job exists, as the web
     * door refuses it. One over the library holding it starts, and its loop skips the file.
     */
    public function testARunNamingAProtectedFileIsRefused(): void
    {
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect('/media/Movies/Kept/Kept.mkv', titlePath: '/media/Movies/Kept');
        $this->titleTagPolicies = $fixture->service;
        $this->libraryRoots = ['/media/Movies'];
        $this->userTaskKeys = [TaskKeys::of(ConvertToMkv::class)];
        $this->registry = $this->registryWith(TaskKeys::of(ConvertToMkv::class), label: 'Convert to MKV', writesFiles: true);

        foreach (['files' => '/media/Movies/Kept/Kept.mkv', 'directories' => '/media/Movies/Kept'] as $kind => $target) {
            $this->runOptions = RunOptionsFactory::with([$kind => [$target]]);
            self::assertStringNotContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(ConvertToMkv::class)));
            self::assertStringContainsString('Convert to MKV cannot run: the safety policy "Keep it" protects ' . basename($target) . '.', $this->echoedText());
        }

        $this->runOptions = RunOptionsFactory::with(['directories' => ['/media/Movies']]);
        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(ConvertToMkv::class)));
    }

    /** A library whose first scan has not finished prints the browser's warning, and the run goes ahead. */
    public function testALibraryBeforeItsFirstScanPrintsTheWarningAndRuns(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];
        $this->registry = $this->registryWith(TaskKeys::of(FindTracksLongerThanVideo::class), label: 'Find Tracks Longer Than Video', writesFiles: false);
        $this->firstScans = InMemoryLibraryFirstScans::pending([['id' => 3, 'name' => 'Movies', 'path' => '/media/Movies']]);
        $this->libraryRoots = ['/media/Movies'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/media/Movies']]);

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(FindTracksLongerThanVideo::class)));
        self::assertStringContainsString(
            'The first scan of Movies has not finished. This task reads each file first, so it runs slower, and it finds no Sonarr, Radarr, Lidarr, or media server IDs.',
            $this->echoedText(),
        );
    }

    /** A finder writes none of the user's files, so read only never stops it. */
    public function testAFinderStillRunsWhileTheInstallIsReadOnly(): void
    {
        $this->userTaskKeys = [TaskKeys::of(FindTracksLongerThanVideo::class)];
        $this->registry = $this->registryWith(TaskKeys::of(FindTracksLongerThanVideo::class), label: 'Find Tracks Longer Than Video', writesFiles: false);
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(FindTracksLongerThanVideo::class)));
    }

    /** The same writing task on a writable install routes to its executor as before. */
    public function testAWritingTaskRunsWhileTheInstallIsWritable(): void
    {
        $this->userTaskKeys = [TaskKeys::of(ConvertToMkv::class)];
        $this->registry = $this->registryWith(TaskKeys::of(ConvertToMkv::class), label: 'Convert to MKV', writesFiles: true);

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(ConvertToMkv::class)));
    }

    // Library containment

    /**
     * A `--dir` outside every library is refused before the hydrate, so no job exists and no
     * file is registered. It is the check TaskHandler makes for the browser, the API and the
     * webhook, with the same sentence, and the run exits non-zero for an unattended caller.
     */
    public function testADirectoryOutsideEveryLibraryIsRefusedBeforeAnyJobExists(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/downloads/corpus']]);
        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willThrowException(new \RuntimeException('past the gate'));

        $exitCode = $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', TaskKeys::of(CleanSubtitleFiles::class)]);

        self::assertSame(1, $exitCode);
        self::assertStringNotContainsString('past the gate', $this->loggedAtAnyLevel());
        self::assertStringContainsString(
            LibraryPathGuard::outsideLibraryRefusal('/downloads/corpus', CliTaskRunner::OUTSIDE_LIBRARY_FLAG),
            $this->echoedText(),
        );
    }

    /**
     * With `--outside-library` the folder becomes a work folder before the hydrate, so the
     * run that follows registers every file under it.
     */
    public function testTheFlagTurnsAnOutsideDirectoryIntoAWorkFolderBeforeTheRun(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/downloads/corpus']]);
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::once())->method('foldersToCreate')
            ->with(['/downloads/corpus'])
            ->willReturn(Result::successWithArray(['/downloads/corpus']));
        $workFolders->expects(self::once())->method('create')
            ->with(['/downloads/corpus'])
            ->willReturn(Result::successWithArray([]));
        $this->workFolderService = $workFolders;

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--outside-library'));
    }

    /** A target the work folder rules refuse ends the run before anything is written. */
    public function testARefusedWorkFolderEndsTheRunWithItsSentence(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/etc']]);
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->method('foldersToCreate')->willReturn(Result::invalidArgumentFailure('A task cannot run on /etc.'));
        $workFolders->expects(self::never())->method('create');
        $this->workFolderService = $workFolders;

        self::assertStringNotContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--outside-library'));
        self::assertStringContainsString('A task cannot run on /etc.', $this->echoedText());
    }

    /** An undeclared option refuses the run after the plan and before any work folder exists. */
    public function testAnUndeclaredOptionRefusesTheRunBeforeAWorkFolderExists(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/downloads/corpus']]);
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->method('foldersToCreate')->willReturn(Result::successWithArray(['/downloads/corpus']));
        $workFolders->expects(self::never())->method('create');
        $this->workFolderService = $workFolders;

        $text = $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--outside-library', '--option', 'no_such_key=1');

        self::assertStringNotContainsString('past the gate', $text);
        self::assertStringContainsString('does not take --option no_such_key', $this->echoedText());
    }

    /**
     * A work folder counts as inside with or without the flag. The flag allows creating a
     * work folder, and running in one the user already has needs no permission.
     */
    public function testAWorkFolderIsInsideWithOrWithoutTheFlag(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->workFolderRoots = ['/downloads/corpus'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/downloads/corpus/dirty']]);
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');
        $workFolders->method('create')->willReturn(Result::successWithArray([]));
        $this->workFolderService = $workFolders;

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class)));
        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class), '--outside-library'));
    }

    /**
     * The containment check reads `library_paths`, so config.json is synced into it first.
     * A data root the web never booted would otherwise read every library as outside.
     */
    public function testLibrariesAreSyncedBeforeATargetedRunIsChecked(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/media/Series/Show']]);
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::once())->method('syncFromConfigIfNeeded')->willReturn(Result::noOp('in sync'));
        $this->librarySync = $sync;

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    /**
     * A run naming no folder syncs too, because a scan of every library on a data root the web
     * never booted reads its libraries from the rows the sync writes.
     */
    public function testARunWithoutTargetsSyncsTheLibrariesToo(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::once())->method('syncFromConfigIfNeeded')->willReturn(Result::noOp('in sync'));
        $this->librarySync = $sync;

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    public function testTheHelpNamesTheFlag(): void
    {
        self::assertSame(0, $this->runCli());
        self::assertStringContainsString(CliTaskRunner::OUTSIDE_LIBRARY_FLAG, $this->echoedText());
    }

    /** A `--file` target is checked through the folder that holds it. */
    public function testAFileOutsideEveryLibraryIsRefused(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['files' => ['/downloads/corpus/a.srt']]);

        self::assertStringNotContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class)));
        self::assertStringContainsString('/downloads/corpus is not in it', $this->echoedText());
    }

    public function testADirectoryInsideALibraryPassesTheGate(): void
    {
        $this->userTaskKeys = [TaskKeys::of(CleanSubtitleFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(CleanSubtitleFiles::class), label: 'Clean Subtitle Files', writesFiles: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/media/Series/Show']]);

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(CleanSubtitleFiles::class)));
    }

    /** A task that declares acceptsOutsideLibraryPaths is meant to reach outside. */
    public function testATaskThatAcceptsOutsidePathsPassesTheGate(): void
    {
        $this->userTaskKeys = [TaskKeys::of(ImportFiles::class)];
        $this->registry = $this->registryWith(TaskKeys::of(ImportFiles::class), label: 'Import Files', writesFiles: true, acceptsOutsideLibraryPaths: true);
        $this->libraryRoots = ['/media/Series'];
        $this->runOptions = RunOptionsFactory::with(['directories' => ['/downloads/incoming']]);

        self::assertStringContainsString('past the gate', $this->textAfterRunning(TaskKeys::of(ImportFiles::class)));
    }

    // Helpers

    /**
     * Run one task and return everything logged.
     *
     * The gate is followed by the hydrate call, and this hydrator throws a marker there, so
     * a run that was not refused says so in the log. The executors this harness hands the
     * runner are built without their constructors and cannot be run, which is why the exit
     * code alone cannot tell a refusal from a routed run.
     */
    private function textAfterRunning(string $taskKey, string ...$extraArgs): string
    {
        $hydrator = self::createStub(ConfigSettingsHydrator::class);
        $hydrator->method('hydrate')->willThrowException(new \RuntimeException('past the gate'));

        $this->runnerWith($this->catalog(), $hydrator)->run(['run.php', '--run', $taskKey, ...$extraArgs]);

        return $this->loggedAtAnyLevel();
    }

    /**
     * A registry answering for one task, which is all the refusals ask about. The task
     * declares the real master options, `dry_run` among them.
     */
    /** @param list<ConnectionRole> $requiredConnections */
    private function registryWith(string $taskKey, string $label, bool $writesFiles, bool $acceptsOutsideLibraryPaths = false, array $requiredConnections = [], bool $isSystemTask = false): TaskRegistry
    {
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('isSystemTask')->willReturn($isSystemTask);
        $definition->method('getKey')->willReturn($taskKey);
        $definition->method('handle')->willReturn(TaskDefinition::handleOf($label));
        $definition->method('getLabel')->willReturn($label);
        $definition->method('writesFiles')->willReturn($writesFiles);
        $definition->method('runsDry')->willReturnCallback(static fn(array $options): bool => ($options['dry_run'] ?? false) === true);
        $definition->method('runEffect')->willReturnCallback(static fn(bool $dryRun): TitleTagRunEffect => new TitleTagRunEffect(changesFiles: $writesFiles, dryRun: $dryRun));
        $definition->method('acceptsOutsideLibraryPaths')->willReturn($acceptsOutsideLibraryPaths);
        $definition->method('getOptionsSchema')->willReturn([]);
        $definition->method('getMasterOptionsSchema')->willReturn($isSystemTask ? [] : MasterOptions::schemaFor([]));
        $definition->method('getRequiredConnections')->willReturn($requiredConnections);

        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturnCallback(
            static fn(string $key): ?TaskDefinition => $key === $taskKey ? $definition : null,
        );
        $registry->method('forHandle')->willReturn(null);

        return $registry;
    }

    /** Runs the entry point with the given arguments and returns its exit code. */
    private function runCli(string ...$args): int
    {
        return $this->runnerWith($this->catalog())->run(['run.php', ...$args]);
    }

    /** The registry the read-only refusal reads, when a test cares about it. */
    private ?TaskRegistry $registry = null;

    /** The access policy the refusal reads. Read and write unless a test says otherwise. */
    private ?WritePolicy $writePolicy = null;

    /** The run's `--dir` and `--file` targets. None unless a test says otherwise. */
    private ?RunOptions $runOptions = null;

    /** @var list<string> The configured library roots the containment check reads. */
    private array $libraryRoots = [];

    /** @var list<string> The work folder roots, listed only when work folders are asked for. */
    private array $workFolderRoots = [];

    /** The safety policies, when a test has one. */
    private ?TitleTagPolicyService $titleTagPolicies = null;

    /** The work folder service, when a test cares about it. */
    private ?WorkFolderService $workFolderService = null;

    /** The tool check, when a test cares about it. Every tool resolves off `PATH` otherwise. */
    private ?TaskToolPreflight $toolPreflight = null;

    /** The connection check, when a test cares about it. Every scan provider is connected otherwise. */
    private ?TaskConnectionPreflight $connectionPreflight = null;

    /** The config sync the containment check runs first, when a test cares about it. */
    private ?LibraryConfigSyncService $librarySync = null;

    /** The libraries whose first scan has not finished. Every one has finished otherwise. */
    private ?InMemoryLibraryFirstScans $firstScans = null;

    private function runnerWith(CliTaskCatalog $catalog, ?ConfigSettingsHydrator $hydrator = null): CliTaskRunner
    {
        $config = self::createStub(Config::class);
        $hydrator ??= self::createStub(ConfigSettingsHydrator::class);

        return new CliTaskRunner(
            $catalog,
            // Never invoked on any path under test. Every one of these returns before
            // routing. But the constructor is typed against the concrete final classes,
            // so they are built without running their constructors rather than mocked.
            $this->bare(SystemTaskCliExecutor::class),
            $this->bare(BatchTaskCliExecutor::class),
            $config,
            $this->runOptions ?? RunOptionsFactory::with([]),
            $hydrator,
            $this->logger,
            new \App\Core\Utils\ResultHandler($this->logger),
            $this->bare(MercureSettings::class),
            new TaskOptionArgParser(),
            $this->registry ?? new TaskRegistry(),
            $this->writePolicy ?? FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($this->logger),
            $this->libraryPathGuard(),
            $this->workFolderService ?? $this->inertWorkFolderService(),
            $this->librarySync ?? $this->inertLibrarySync(),
            DetachedLoggerFactory::create($config, $this->runOptions ?? RunOptionsFactory::with([])),
            $this->toolPreflight ?? new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            $this->connectionPreflight ?? new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::over($this->firstScans ?? InMemoryLibraryFirstScans::none()),
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), []),
        );
    }

    /** A work folder service that plans and creates nothing. */
    private function inertWorkFolderService(): WorkFolderService
    {
        $service = self::createStub(WorkFolderService::class);
        $service->method('foldersToCreate')->willReturn(Result::successWithArray([]));
        $service->method('create')->willReturn(Result::successWithArray([]));

        return $service;
    }

    /** A config sync that finds nothing to do. */
    private function inertLibrarySync(): LibraryConfigSyncService
    {
        $sync = self::createStub(LibraryConfigSyncService::class);
        $sync->method('syncFromConfigIfNeeded')->willReturn(Result::noOp('in sync'));

        return $sync;
    }

    /** A real guard over the configured roots this test names. */
    private function libraryPathGuard(): LibraryPathGuard
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listPathStrings')->willReturnCallback(
            fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [...$this->libraryRoots, ...$this->workFolderRoots] : $this->libraryRoots,
            ),
        );

        return new LibraryPathGuard(
            $repository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    /**
     * A real CliTaskCatalog over a registry holding only the tasks this test names, as the
     * real registry defines them, so the suggestion and listing logic under test is the real
     * thing.
     */
    private function catalog(): CliTaskCatalog
    {
        $registry = new TaskRegistry();
        $definitions = array_values(array_intersect_key($registry->all(), array_flip([...$this->userTaskKeys, ...$this->systemTaskKeys])));

        return new CliTaskCatalog($this->registryOf(...$definitions));
    }

    /**
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
    private function bare(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /** Everything the runner echoed to the terminal. */
    private function echoedText(): string
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            if ($entry['level'] !== \App\Core\Models\LogLevel::Echo) {
                continue;
            }
            $lines[] = is_array($entry['message']) ? implode("\n", $entry['message']) : $entry['message'];
        }

        return implode("\n", $lines);
    }

    /** Everything logged, at any level. */
    private function loggedAtAnyLevel(): string
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $lines[] = is_array($entry['message']) ? implode("\n", $entry['message']) : $entry['message'];
        }

        return implode("\n", $lines);
    }
}
