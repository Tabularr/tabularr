<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundRunner;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Files\TempDirectoryNames;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderRule;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Libraries\LibraryFirstScans;
use App\Library\Scanner\FollowedLinkRecord;
use App\Library\Watch\InotifyWaitProcess;
use App\Library\Watch\InProcessWatchScopeCounter;
use App\Library\Watch\WatchBackend;
use App\Library\Watch\WatchBackendFactory;
use App\Library\Watch\WatchDebouncer;
use App\Library\Watch\WatchDuty;
use App\Library\Watch\WatcherCapability;
use App\Library\Watch\WatchPathState;
use App\Library\Watch\WatchScopeCounter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Convert\CleanTrackTitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FakeFilePermissions;
use Tests\Support\Files\HeldPathAnswerPoller;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Watch\InMemoryWatchScopeRecord;
use Tests\Support\Watch\InotifyProcessBoundary;

/**
 * Proves WatchDuty's in-loop decisions. The runner is a while (true) loop, so these tests
 * do not drive it end to end.
 *
 * When those decisions break, the watcher keeps running and looks healthy while doing nothing.
 * The library stops picking up file changes until someone looks. Fenced here: the stderr
 * classifier, the event-line format, the watched-path fingerprint, storm coalescing, the
 * watch-triggered scan payload, and the lease timing constants.
 */
#[AllowMockObjectsWithoutExpectations]
final class WatchDutyTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private LibraryRegistry&Stub $libraries;
    private TaskHandler&MockObject $tasks;
    private TaskQueueRepository&MockObject $queue;
    private ScanFoldersOwedRepository&MockObject $owed;
    private TaskRegistry&MockObject $taskRegistry;
    private WatcherCapability&MockObject $capability;
    private ScanExclusionPolicyFactory&Stub $exclusions;
    private SpyLogger $logger;
    private FakeFilePermissions $permissions;
    private bool $linuxPackage = false;
    private HeldPathAnswerPoller $poller;
    private InMemoryWatchScopeRecord $scopeRecord;
    /** @var list<array{library_id: int, name: string, path: string}> The library paths whose first scan has not started. */
    private array $notStarted = [];
    private WatchDuty $duty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->libraries = self::createStub(LibraryRegistry::class);
        $this->tasks = $this->createMock(TaskHandler::class);
        $this->queue = $this->createMock(TaskQueueRepository::class);
        $this->owed = $this->createMock(ScanFoldersOwedRepository::class);
        $this->taskRegistry = $this->createMock(TaskRegistry::class);
        // No mutating task ids by default: the deferral check short-circuits, so every
        // test that predates it keeps firing scans exactly as before.
        $this->taskRegistry->method('mutatingTaskKeys')->willReturn([]);
        $this->taskRegistry->method('scanKeyFor')->willReturnCallback(static fn(string $preset): string => TaskKeys::scan($preset));
        $this->capability = $this->createMock(WatcherCapability::class);
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(ScanExclusionPolicy::none());
        $this->logger = new SpyLogger();
        $this->permissions = new FakeFilePermissions();
        $this->poller = new HeldPathAnswerPoller();
        $this->scopeRecord = new InMemoryWatchScopeRecord();

        $this->duty = $this->makeDuty();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeTree($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($dir);
    }

    /** The duty as every test but the exclusion ones needs it: no rules configured. */
    private function makeDuty(
        ?LibraryRegistry $libraries = null,
        ?WatchBackendFactory $factory = null,
        ?WatchScopeCounter $counter = null,
        ?MonotonicClock $clock = null,
        ?FollowedLinkRecord $links = null,
    ): WatchDuty {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(SettingsRegistry::WATCH_DEBOUNCE_SECONDS);

        return new WatchDuty(
            $clock ?? new \App\Core\Utils\SystemMonotonicClock(),
            $libraries ?? $this->libraries,
            $this->tasks,
            $this->queue,
            $this->taskRegistry,
            $this->exclusions,
            $this->capability,
            new ResultHandler($this->logger),
            $this->logger,
            $config,
            $this->permissions,
            new FolderAccessAdvice($this->permissions, $this->linuxPackage),
            $this->poller,
            $counter ?? new InProcessWatchScopeCounter(),
            $factory ?? new WatchBackendFactory(HostPlatform::Linux),
            $links ?? self::recordedLinks([]),
            $this->scopeRecord,
            $this->firstScanHold(),
            $this->owed,
        );
    }

    /** The hold, reading {@see $notStarted} and no running scan. */
    private function firstScanHold(): FirstScanHold
    {
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('notStartedPaths')->willReturnCallback(fn(): Result => Result::successWithArray($this->notStarted));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobsNotTriggeredBy')->willReturn(Result::successWithArray([]));

        return new FirstScanHold($firstScans, $jobs, new TaskRegistry(), new ResultHandler($this->logger), $this->logger);
    }

    /** @return iterable<string, array{bool}> */
    public static function newDirectoryCoverage(): iterable
    {
        yield 'subtree watch' => [true];
        yield 'periodic restart' => [false];
    }

    /** Only a backend that needs new-directory coverage restarts after an active interval. */
    #[DataProvider('newDirectoryCoverage')]
    public function testPeriodicRestartDependsOnNewDirectoryCoverage(bool $coversNewDirectories): void
    {
        $root = $this->createTemporaryDirectory('watch-backend-restart');
        $this->watchPaths([$root]);
        $clock = new SettableMonotonicClock();
        $backend = $this->createMock(WatchBackend::class);
        $backend->method('name')->willReturn('test-watcher');
        $backend->method('watchesNewDirectories')->willReturn($coversNewDirectories);
        $backend->method('hasWatchLimit')->willReturn(false);
        $backend->method('isRunning')->willReturn(true);
        $backend->method('readLines')->willReturn(['events' => ['CREATE|/outside-the-library/file.mkv'], 'errors' => []]);
        $backend->expects(self::exactly($coversNewDirectories ? 1 : 2))->method('start')->willReturn(Result::success());
        $backend->expects(self::exactly($coversNewDirectories ? 1 : 2))->method('stop');
        $factory = self::createStub(WatchBackendFactory::class);
        $factory->method('forPaths')->willReturn($backend);
        $this->duty = $this->makeDuty(factory: $factory, clock: $clock);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $clock->advance(3601);
            self::assertTrue($this->duty->tick()->isSuccess());
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A backend without a watch limit never reads that limit or walks either scope. */
    public function testABackendWithoutAWatchLimitSkipsScopeCountingAcrossScopeChanges(): void
    {
        $first = $this->createTemporaryDirectory('watch-backend-scope-first');
        $second = $this->createTemporaryDirectory('watch-backend-scope-second');
        $this->libraries->method('getInotifyEnabledPaths')->willReturnOnConsecutiveCalls(
            [['path' => $first, 'title_depth' => 1, 'title_folder_exceptions' => []]],
            [['path' => $second, 'title_depth' => 1, 'title_folder_exceptions' => []]],
        );
        $this->capability->method('isSupported')->willReturn(true);
        $this->capability->expects(self::never())->method('maxUserWatches');
        $counter = $this->createMock(WatchScopeCounter::class);
        $counter->expects(self::never())->method('count');
        $backend = $this->backendWithoutWatchLimit();
        $backend->method('start')->willReturn(Result::success());
        $backend->method('readLines')->willReturn(['events' => [], 'errors' => []]);
        $factory = $this->createMock(WatchBackendFactory::class);
        $createdPaths = [];
        $factory->expects(self::exactly(2))->method('forPaths')->willReturnCallback(
            static function (array $paths) use (&$createdPaths, $backend): WatchBackend {
                $createdPaths[] = $paths;
                return $backend;
            },
        );
        $this->duty = $this->makeDuty(factory: $factory, counter: $counter);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([[$first], [$second]], $createdPaths);
            self::assertSame('Watching 1 path: ' . $second, $this->lastScopeLine());
            self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
            self::assertSame(
                ['The watched folders changed, so test-watcher restarts with the new set.'],
                $this->logger->messagesAt(LogLevel::Verbose),
            );
        } finally {
            $this->duty->shutdown();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function backendExitStates(): iterable
    {
        yield 'running backend' => [true];
        yield 'exited backend' => [false];
    }

    /** Inotify limit text cannot trigger limit dormancy for another backend. */
    #[DataProvider('backendExitStates')]
    public function testABackendWithoutAWatchLimitDoesNotApplyInotifyErrorHandling(bool $running): void
    {
        $root = $this->createTemporaryDirectory('watch-backend-errors');
        $this->watchPaths([$root]);
        $backend = $this->backendWithoutWatchLimit($running);
        $backend->method('start')->willReturn(Result::success());
        $backend->method('readLines')->willReturn(['events' => [], 'errors' => ['upper limit on inotify watches reached']]);
        $factory = self::createStub(WatchBackendFactory::class);
        $factory->method('forPaths')->willReturn($backend);
        $this->duty = $this->makeDuty(factory: $factory);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $result = $this->duty->tick();
            self::assertTrue($result->isSuccess());
            self::assertStringNotContainsString('kernel inotify watch limit', $result->getMessage());
            if (!$running) {
                self::assertStringContainsString('test-watcher exited', $result->getMessage());
            }
            self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
            $diagnostics = array_values(array_filter(
                $this->logger->entries,
                static fn(array $entry): bool => $entry['message'] === 'upper limit on inotify watches reached',
            ));
            self::assertCount(2, $diagnostics, 'Each pass reads the line once.');
            foreach ($diagnostics as $diagnostic) {
                self::assertSame(LogLevel::Warning, $diagnostic['level']);
                self::assertSame('test-watcher', $diagnostic['category'], 'A diagnostic line logs under its backend name.');
            }
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A failed start is stopped, and the retry warning still names the backend. */
    public function testAFailedStartIsStoppedAndNamesTheSelectedBackend(): void
    {
        $root = $this->createTemporaryDirectory('watch-backend-failure');
        $this->watchPaths([$root]);
        $backend = $this->createMock(WatchBackend::class);
        $backend->method('name')->willReturn('test-watcher');
        $backend->method('start')->willReturn(Result::commandFailure('Test watch start failed.'));
        $backend->expects(self::once())->method('stop');
        $factory = self::createStub(WatchBackendFactory::class);
        $factory->method('forPaths')->willReturn($backend);
        $this->duty = $this->makeDuty(factory: $factory);

        $result = $this->duty->tick();

        self::assertTrue($result->isSuccess());
        self::assertSame('Not watching: test-watcher could not be started. Retrying in 30 s.', $result->getMessage());
        self::assertCount(1, $this->logLines(LogLevel::Warning, 'test-watcher could not be started'));
        $this->duty->shutdown();
    }

    /** Supplies backend capabilities while each test configures its start and output. */
    private function backendWithoutWatchLimit(bool $running = true): WatchBackend&Stub
    {
        $backend = self::createStub(WatchBackend::class);
        $backend->method('name')->willReturn('test-watcher');
        $backend->method('hasWatchLimit')->willReturn(false);
        $backend->method('watchesNewDirectories')->willReturn(true);
        $backend->method('isRunning')->willReturn($running);
        return $backend;
    }

    /** An active watcher folds a due folder into the queued scan and stops once. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnActiveChildDebouncesItsEventsAndAbsorbsTheDueScan(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-process');
        $folder = $root . '/Show';
        mkdir($folder);
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([
            ['path' => $root, 'title_depth' => 1, 'title_folder_exceptions' => []],
        ]);
        $this->capability->method('isSupported')->willReturn(true);
        $this->capability->method('maxUserWatches')->willReturn(null);
        InotifyProcessBoundary::$events = 'CREATE|' . $folder . "/episode.mkv\n";
        $this->tasks->expects(self::never())->method('launch');
        $this->owed->expects(self::once())->method('addAutomaticFolders')
            ->with([$folder])->willReturn(Result::successWithInt(41));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$root], array_slice(InotifyProcessBoundary::$commands[0], -1));
            $debouncer = $this->dutyDebouncer();
            self::assertSame([$folder], $debouncer->pendingUnder($root));
            $pendingProperty = new ReflectionProperty(WatchDebouncer::class, 'pending');
            /** @var array<string, float> $pending */
            $pending = $pendingProperty->getValue($debouncer);
            $pendingProperty->setValue($debouncer, array_map(static fn(float $due): float => $due - 3600, $pending));

            $this->duty->tick()->log(new ResultHandler($this->logger), __METHOD__);

            self::assertSame(['Added 1 folder to waiting library scan #41.'], $this->logLines(LogLevel::Verbose, 'waiting library scan #41'));
            $this->duty->shutdown();
            $this->duty->shutdown();
            self::assertSame(1, InotifyProcessBoundary::$stops);
        } finally {
            $this->duty->shutdown();
        }
    }

    /** An active watcher stops and backs off when its process reports the watch limit. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnActiveChildReportingTheWatchLimitStopsAndBacksOff(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-process-limit');
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([
            ['path' => $root, 'title_depth' => 1, 'title_folder_exceptions' => []],
        ]);
        $this->capability->method('isSupported')->willReturn(true);
        $this->capability->method('maxUserWatches')->willReturn(null);
        InotifyProcessBoundary::$errors = "upper limit on inotify watches reached\n";

        try {
            $result = $this->duty->tick()->log(new ResultHandler($this->logger), __METHOD__);

            self::assertTrue($result->isSuccess());
            self::assertSame(
                'Not watching: the kernel inotify watch limit was reached (re-checking in 900s).',
                $result->getMessage(),
            );
            self::assertSame(1, InotifyProcessBoundary::$stops);
        } finally {
            $this->duty->shutdown();
        }
    }

    // Missing targets and failed starts

    /**
     * A folder missing at start stays out of inotifywait's argv and is reported once.
     *
     * inotifywait exits at once on a missing target, so a missing folder in its argv would
     * end every child the duty starts.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATargetMissingAtStartIsLeftOutAndReportedOnce(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-present');
        $missing = $this->createTemporaryDirectory('watch-missing') . '/gone';
        $this->watchPaths([$present, $missing]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands, 'An unchanged scope must not respawn the child.');
            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));
            $warnings = $this->logLines(LogLevel::Warning, $missing);
            self::assertCount(1, $warnings, 'A folder that stays missing is one Events row, not one per check.');
            self::assertStringContainsString('other library folders', $warnings[0], 'The row says what the watcher does about it.');
            self::assertSame(0, $this->duty->secondsUntilNextTick(), 'The present folder keeps the duty active.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A folder that disappears while watched leaves the scope at the next presence check. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATargetThatDisappearsWhileWatchedLeavesTheScope(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $kept = $this->createTemporaryDirectory('watch-kept');
        $leaving = $this->createTemporaryDirectory('watch-leaving');
        $this->watchPaths([$kept, $leaving]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$kept, $leaving], array_slice(InotifyProcessBoundary::$commands[0], -2));

            rmdir($leaving);
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands, 'Presence is re-read on its own cadence, not every pass.');

            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$kept], array_slice(InotifyProcessBoundary::$commands[1], -1));
            self::assertCount(1, $this->logLines(LogLevel::Warning, $leaving));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A missing folder that comes back rejoins the scope with no restart of the app. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATargetThatComesBackRejoinsTheScope(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-steady');
        $returning = $this->createTemporaryDirectory('watch-returning') . '/share';
        $this->watchPaths([$present, $returning]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));

            mkdir($returning);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$present, $returning], array_slice(InotifyProcessBoundary::$commands[1], -2));
            self::assertCount(1, $this->logLines(LogLevel::Info, $returning . ' exists again'));
            self::assertCount(1, $this->logLines(LogLevel::Warning, $returning), 'Coming back is not a second warning.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A target that changes filesystem restarts the child, because an unmount leaves the mount
     * point behind as an empty directory and a remount raises no inotify event.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATargetOnADifferentFilesystemRestartsTheChild(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $share = $this->createTemporaryDirectory('watch-mount-point');
        $this->watchPaths([$share]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands, 'The same filesystem is no reason to restart.');

            // The device the mount point had before the share was mounted on it.
            $this->setDutyState('targetDevices', [$share => -1]);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands, 'One restart per change, not one per pass.');
            self::assertSame([$share], array_slice(InotifyProcessBoundary::$commands[1], -1));
            self::assertCount(1, $this->logLines(LogLevel::Info, 'different filesystem'));
            self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** With every folder missing the duty spawns nothing and re-checks on the presence cadence. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryTargetMissingSpawnsNothingAndStandsDown(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $parent = $this->createTemporaryDirectory('watch-all-missing');
        $this->watchPaths([$parent . '/tv', $parent . '/movies']);

        try {
            for ($pass = 0; $pass < 3; $pass++) {
                self::assertTrue($this->duty->tick()->isSuccess());
                self::assertGreaterThan(0, $this->duty->secondsUntilNextTick());
                self::assertLessThanOrEqual($this->constant('PRESENCE_RECHECK_SECONDS'), $this->duty->secondsUntilNextTick());
                $this->expireDormancy();
                $this->forcePresenceRecheck();
            }

            self::assertSame([], InotifyProcessBoundary::$commands);
            self::assertCount(2, $this->logger->messagesAt(LogLevel::Warning), 'One warning per folder, once.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A root the app cannot read leaves the scope the way a missing one does, so the readable
     * library beside it stays watched. On a Linux package its one warning names the owning account and
     * group and the commands that join the group, and it rejoins once it is readable.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnUnreadableRootIsLeftOutWhileTheReadableOneStaysWatched(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $readable = $this->createTemporaryDirectory('watch-readable');
        $locked = $this->createTemporaryDirectory('watch-locked');
        $this->permissions->name(1001, 'sonarr', 'sonarr')->name(1500, 'sonarr', 'media')
            ->set($locked, 02770, 1001, 1500)
            ->makeUnreadable($locked);
        $this->linuxPackage = true;
        $this->duty = $this->makeDuty();
        $this->watchPaths([$readable, $locked]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands);
            self::assertSame([$readable], array_slice(InotifyProcessBoundary::$commands[0], -1));
            $warnings = $this->logLines(LogLevel::Warning, $locked);
            self::assertCount(1, $warnings, 'A folder that stays unreadable is one Events row.');
            self::assertSame(
                'Not watching ' . PathNormalizer::forDisplay($locked) . ', because Tabularr cannot read it. It belongs to sonarr and group media.'
                . ' Run "sudo usermod -aG media tabularr" and then "sudo systemctl restart tabularr".'
                . ' The watcher keeps watching any other library folders and adds this one when it can read it.',
                $warnings[0],
            );

            $this->permissions->makeUnreadable($locked, false);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$readable, $locked], array_slice(InotifyProcessBoundary::$commands[1], -2));
            self::assertCount(1, $this->logLines(LogLevel::Info, 'Tabularr can read ' . $locked . ' again'));
            self::assertCount(1, $this->logLines(LogLevel::Warning, $locked), 'Coming back is not a second warning.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /** Off a Linux package the warning names no command, because the account is not known. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnUnreadableRootOffAPackageAsksForOwnershipAndPermissions(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $readable = $this->createTemporaryDirectory('watch-readable-tree');
        $locked = $this->createTemporaryDirectory('watch-locked-tree');
        $this->permissions->makeUnreadable($locked);
        $this->watchPaths([$readable, $locked]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());

            $warnings = $this->logLines(LogLevel::Warning, $locked);
            self::assertCount(1, $warnings);
            self::assertStringContainsString('Check its ownership and permissions.', $warnings[0]);
            self::assertStringNotContainsString('usermod', $warnings[0]);
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A child that dies because a root just became unreadable restarts at once without that
     * root, rather than leaving every library unwatched for a backoff.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildThatDiesOnARootThatJustBecameUnreadableRestartsWithoutIt(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $kept = $this->createTemporaryDirectory('watch-kept-readable');
        $locked = $this->createTemporaryDirectory('watch-becomes-locked');
        $this->watchPaths([$kept, $locked]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$kept, $locked], array_slice(InotifyProcessBoundary::$commands[0], -2));

            $this->permissions->makeUnreadable($locked);
            InotifyProcessBoundary::$errors = "Couldn't watch " . $locked . ": Permission denied\n";
            InotifyProcessBoundary::$running = false;
            self::assertTrue($this->duty->tick()->isSuccess());
            InotifyProcessBoundary::$running = true;

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$kept], array_slice(InotifyProcessBoundary::$commands[1], -1));
            self::assertSame(0, $this->dutyInt('consecutiveChildFailures'), 'A changed scope is not a failed start.');
            self::assertSame(0, $this->duty->secondsUntilNextTick(), 'No backoff stands between the libraries and the watcher.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A child that exits at once for any reason is retried after a doubling backoff, and only
     * the first failure of the streak warns.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildThatExitsAtOnceIsRetriedWithABackoff(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-quick-exit');
        $this->watchPaths([$root]);
        InotifyProcessBoundary::$errors = "Couldn't watch " . $root . ": Permission denied\n";
        InotifyProcessBoundary::$running = false;

        try {
            $waits = [];
            for ($attempt = 0; $attempt < 3; $attempt++) {
                self::assertTrue($this->duty->tick()->isSuccess(), 'The start itself succeeds.');
                self::assertSame(0, $this->duty->secondsUntilNextTick());
                self::assertTrue($this->duty->tick()->isSuccess(), 'The exit is a stand-down, not a failed pass.');
                $waits[] = $this->duty->secondsUntilNextTick();
                self::assertTrue($this->duty->tick()->isSuccess());
                self::assertCount($attempt + 1, InotifyProcessBoundary::$commands, 'No start happens inside the backoff.');
                $this->expireDormancy();
            }

            self::assertEqualsWithDelta(30, $waits[0], 1);
            self::assertEqualsWithDelta(60, $waits[1], 1);
            self::assertEqualsWithDelta(120, $waits[2], 1);
            $streak = $this->logLines(LogLevel::Warning, 'retries in 30 s');
            self::assertCount(1, $streak);
            self::assertStringStartsWith('Not watching, because inotifywait exited', $streak[0], 'The program name keeps its case.');
            self::assertCount(1, $this->logLines(LogLevel::Warning, 'Permission denied'), 'The cause warns once per streak.');
            self::assertCount(2, $this->logger->messagesAt(LogLevel::Warning));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A child that stays up ends the streak, so the next failure starts from the short wait. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildThatStaysUpEndsTheStreak(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-recovers');
        $this->watchPaths([$root]);
        InotifyProcessBoundary::$running = false;

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->expireDormancy();
            InotifyProcessBoundary::$running = true;
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame(1, $this->dutyInt('consecutiveChildFailures'), 'A child seconds old has not proved anything.');

            $this->setDutyState('childStartedAt', (hrtime(true) / 1_000_000_000) - $this->constant('QUICK_EXIT_SECONDS'));
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertSame(0, $this->dutyInt('consecutiveChildFailures'));
            self::assertCount(1, $this->logLines(LogLevel::Info, 'Watching normally again'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A child that ran for a long time and then died is restarted in the same pass. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAChildThatRanLongIsRestartedAtOnce(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-long-run');
        $this->watchPaths([$root]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->setDutyState('childStartedAt', (hrtime(true) / 1_000_000_000) - 3600);
            InotifyProcessBoundary::$running = false;
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame(0, $this->dutyInt('consecutiveChildFailures'));
            self::assertCount(1, $this->logLines(LogLevel::Warning, 'after running for'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** The backoff doubles from the routine re-check and stops at the fatal one. */
    public function testTheRetryBackoffDoublesUpToTheFatalBackoff(): void
    {
        $waits = array_map(
            fn(int $failures): mixed => $this->method('retryBackoffSeconds')->invoke(null, $failures),
            range(1, 8),
        );

        self::assertSame([30, 60, 120, 240, 480, 900, 900, 900], $waits);
    }

    // stderr classification

    /**
     * The single most dangerous line in this class. When the kernel runs out of
     * inotify watch slots, `inotifywait` reports it on stderr and then watches
     * *nothing*. The process stays alive, the loop keeps spinning, and no file
     * change is ever seen again. Returning true here is what converts that into a
     * non-zero exit plus an actionable log line. If this match ever stops working,
     * the watcher degrades into a silent no-op that looks perfectly healthy.
     */
    public function testTheWatchLimitFailureIsClassifiedAsFatal(): void
    {
        $fatal = $this->handleErrorLines([
            'Failed to watch /media/Movies; upper limit on inotify watches reached!',
        ]);

        self::assertTrue($fatal, 'A watch-limit failure must stop the process, not be logged and ignored.');
        self::assertNotSame([], $this->logLines(LogLevel::Notice, 'The kernel refused an inotify watch'));
        self::assertSame(
            [],
            $this->logLines(LogLevel::Error, 'inotify'),
            'The path left out is warned about by name, and Settings → Status carries the fix, so the refusal itself is no error.',
        );
    }

    /** The startup confirmation is informational. It must never stop the watcher. */
    public function testWatchesEstablishedIsPositiveConfirmationNotAFailure(): void
    {
        $fatal = $this->handleErrorLines(['Watches established.']);

        self::assertFalse($fatal);
        self::assertSame(['Watches established.'], $this->logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Info));
    }

    /** The routine recursive-watch setup notice stays out of Health on every boot. */
    public function testTheExpectedSetupNoticeIsDebugOnly(): void
    {
        $fatal = $this->handleErrorLines(['Setting up watches.  Beware: may take a while!']);

        self::assertFalse($fatal);
        self::assertSame([], $this->logLines(LogLevel::Warning, 'inotifywait'));
        self::assertNotSame([], $this->logLines(LogLevel::Debug, 'Setting up watches'));
    }

    /**
     * inotifywait 4.26, which Arch Linux ships, names each folder it adds a watch for, so a warning
     * for each would fill the Events page with a row for every new title.
     */
    public function testAFolderAddedToTheWatchIsDebugOnly(): void
    {
        $line = 'Watching new directory /media/TV/Silver Bay (2022)/';

        $fatal = $this->handleErrorLines([$line]);

        self::assertFalse($fatal);
        self::assertSame([$line], $this->logger->messagesAt(LogLevel::Debug));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A new folder inotifywait could not watch gets no event, so that line stays a warning. */
    public function testANewFolderThatCouldNotBeWatchedStillWarns(): void
    {
        $line = "Couldn't watch new directory /media/TV/Closed (2022)/: Permission denied";

        $fatal = $this->handleErrorLines([$line]);

        self::assertFalse($fatal);
        self::assertSame([$line], $this->logger->messagesAt(LogLevel::Warning));
    }

    /**
     * A real unrecognized stderr condition is still a warning, not a kill. Treating
     * it as fatal would make the watcher exit-loop on one unreadable path.
     */
    public function testAnUnrecognizedStderrLineWarnsButKeepsRunning(): void
    {
        $fatal = $this->handleErrorLines(['Could not open /media/Series/Unreadable.']);

        self::assertFalse($fatal);
        self::assertNotSame([], $this->logLines(LogLevel::Warning, 'inotifywait'));
    }

    /** One fatal line among many still stops the process. The flag must not be reset. */
    public function testAFatalLineIsNotLostAmongOtherOutput(): void
    {
        $fatal = $this->handleErrorLines([
            'Setting up watches.',
            'Failed to watch /media/TV; upper limit on inotify watches reached!',
            'Watches established.',
        ]);

        self::assertTrue($fatal, 'A later benign line must not clear an earlier fatal one.');
    }

    // the event-line format contract (spans two files)

    /**
     * `InotifyWaitProcess` formats event lines as `%e|%w%f` and the runner splits on
     * the FIRST pipe to recover the path. That is a contract across two files with
     * nothing linking them, so this pins both ends at once: change the format and
     * this fails, rather than the watcher quietly mapping garbage paths.
     *
     * Splitting on the first pipe (not the last, not explode-with-limit-2-on-all) is
     * what keeps a filename legitimately containing "|" intact.
     */
    public function testTheEventFormatMatchesWhatTheRunnerParses(): void
    {
        $format = (new ReflectionClass(\App\Library\Watch\InotifyWaitProcess::class))
            ->getConstant('FORMAT');

        self::assertSame('%e|%w%f', $format, 'The runner splits event lines on the first pipe.');

        $targets = [['path' => '/media/Movies', 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CREATE|/media/Movies/Film (2020)/film.mkv'],
            $targets,
            $debouncer,
            1000,
        );

        self::assertSame(['/media/Movies/Film (2020)'], $debouncer->due(1000));
    }

    /**
     * A film saved straight into a movie library's root scans that file, whatever kind the
     * backend reports, because the film is its own title path and the root holds the whole
     * library. A new title folder there scans that folder.
     */
    public function testAFileAtTheLibraryRootScansTheFileAndNeverTheRoot(): void
    {
        $targets = [['path' => '/media/Movies', 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            [
                'CREATE|/media/Movies/Loose (2010).mkv',
                'DELETE|/media/Movies/Gone (2011).mkv',
                'CLOSE_WRITE,KIND_UNKNOWN|/media/Movies/Shared (2012).mkv',
                'CREATE,ISDIR|/media/Movies/New (2020)',
            ],
            $targets,
            $debouncer,
            1000,
        );

        $due = $debouncer->due(1000);
        sort($due);
        self::assertSame([
            '/media/Movies/Gone (2011).mkv',
            '/media/Movies/Loose (2010).mkv',
            '/media/Movies/New (2020)',
            '/media/Movies/Shared (2012).mkv',
        ], $due);
    }

    /** A path containing a pipe still resolves. Only the first separator is special. */
    public function testAPathContainingAPipeIsNotTruncated(): void
    {
        $targets = [['path' => '/media/Movies', 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines(
            ['CLOSE_WRITE,CLOSE|/media/Movies/AC|DC Live/track.mkv'],
            $targets,
            $debouncer,
            1000,
        );

        self::assertSame(['/media/Movies/AC|DC Live'], $debouncer->due(1000));
    }

    /**
     * A Tier-A exclusion means the file is never indexed, so a scan fired for it walks the
     * title folder and discovers nothing. An `@image` rule on a music library turns every
     * embedded-cover write into one of those, which is why the event is dropped here
     * rather than debounced into a no-op scan.
     */
    public function testAnEventOnAnExcludedPathNeverBecomesAScan(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists(['jpg'], [], [], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CLOSE_WRITE,CLOSE|/media/Music/Artist/Album/cover.jpg'],
            [['path' => '/media/Music', 'title_depth' => 2]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    /**
     * A scan reads an NFO file for its values whatever Files to Skip says of its extension, so its
     * change is one to look at, and only where a library path reads NFO files.
     */
    public function testASkippedNfoFileStartsAScanOnlyWhereItIsRead(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists(['nfo', 'jpg'], [], [], []),
        );
        $this->duty = $this->makeDuty(FixedLibraryRegistry::withPaths([
            new LibraryPath('/media/Movies', 'movie', 1, null, true, readNfo: true),
            new LibraryPath('/media/TV', 'series', 1, null, true),
        ]));

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            [
                'CLOSE_WRITE,CLOSE|/media/Movies/Alien (1979)/Alien (1979).nfo',
                'CLOSE_WRITE,CLOSE|/media/Movies/Brazil (1985)/poster.jpg',
                'CLOSE_WRITE,CLOSE|/media/TV/Firefly/tvshow.nfo',
            ],
            [['path' => '/media/Movies', 'title_depth' => 1], ['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame(['/media/Movies/Alien (1979)'], $debouncer->due(1000));
    }

    /**
     *  The drop is judged on the EVENT path, never on the folder it maps to. A folder
     * holding one excluded file and one real one must still scan when the real one
     * changes. Otherwise one `cover.jpg` rule would silently stop a whole album being
     * indexed, which is a data-loss-shaped bug rather than a saved scan.
     */
    public function testAnExcludedSiblingDoesNotSuppressTheFolderScan(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists(['jpg'], [], [], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            [
                'CLOSE_WRITE,CLOSE|/media/Music/Artist/Album/cover.jpg',
                'CLOSE_WRITE,CLOSE|/media/Music/Artist/Album/01 - Track.flac',
            ],
            [['path' => '/media/Music', 'title_depth' => 2]],
            $debouncer,
            1000,
        );

        self::assertSame(['/media/Music/Artist/Album'], $debouncer->due(1000));
    }

    /**
     * Tier B is deliberately NOT a reason to drop an event: a no-enrich file is still
     * indexed, so its event still has real discovery work behind it.
     */
    public function testANoEnrichPathStillFiresItsScan(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], [], ['mkv'], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CREATE|/media/Movies/Film (2020)/film.mkv'],
            [['path' => '/media/Movies', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame(['/media/Movies/Film (2020)'], $debouncer->due(1000));
    }

    /**
     *  A directory event must survive a Tier-A only-list.
     *
     * `mv /downloads/Show.S01 /media/TV/` raises exactly ONE inotify event. `MOVED_TO`
     * with `ISDIR` on the folder, and no per-file events at all, because the files inside
     * were never created under a watch. A folder name has no extension, so judging that
     * line with {@see ScanExclusionPolicy::isIgnored()} under an only-list of `@video`
     * drops it, the debounce never arms, and the whole season is never scanned. The user
     * sees a library that simply stops picking things up, with one `debug` line to say so.
     *
     * Mutation check: swap `isIgnoredDirectory()` back to `isIgnored()` in
     * `WatchDuty::eventIsIgnored()` and this fails.
     */
    public function testADirectoryEventSurvivesATierAOnlyList(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['MOVED_TO,ISDIR|/media/TV/Show.S01'],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame(['/media/TV/Show.S01'], $debouncer->due(1000));
    }

    /**
     * The same line without ISDIR is a file, and the only-list still settles it. Otherwise
     * the fix above would have quietly turned the whole Tier-A drop off.
     */
    public function testAFileEventIsStillJudgedByTheOnlyList(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CLOSE_WRITE,CLOSE|/media/TV/Show.S01/readme.txt'],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    /** A path glob is the one Tier-A rule that still speaks about a folder, and it holds. */
    public function testAPathGlobStillDropsADirectoryEvent(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], []),
        );
        $this->duty = $this->makeDuty();

        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CREATE,ISDIR|/media/Movies/Heat/Extras/Deleted Scenes'],
            [['path' => '/media/Movies', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    /**
     * A write probe's own events never become a scan, on an install with no exclusion rules.
     *
     * Saving a library path probes its root, and the probe's file sits in the watched tree.
     * Mapped, the file names itself as a title folder that is gone by the time the scan runs,
     * and the scan walks nothing for the probe it was sent after.
     */
    public function testAWriteProbeInALibraryRootNeverBecomesAScan(): void
    {
        $probe = '/media/Series/ANIME/' . TempDirectoryNames::WRITE_PROBE_PREFIX . '1093034-360c10d5';
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines(
            ['CREATE|' . $probe, 'CLOSE_WRITE,CLOSE|' . $probe, 'DELETE|' . $probe],
            [['path' => '/media/Series/ANIME', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    /** Events outside every watched root are dropped rather than scanned blindly. */
    public function testAnEventOutsideEveryWatchedPathIsIgnored(): void
    {
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines(
            ['CREATE|/somewhere/else/file.mkv'],
            [['path' => '/media/Movies', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    // watched-path fingerprint

    /**
     * The signature decides whether to tear down and re-exec `inotifywait`. It must
     * be order-independent: the registry does not promise a stable order, and a
     * signature that flipped with ordering would restart the child on *every* loop
     * pass. An endless respawn that still looks like a running watcher.
     */
    public function testTheSignatureIsIndependentOfPathOrder(): void
    {
        $a = [['path' => '/media/Movies', 'title_depth' => 1], ['path' => '/media/TV', 'title_depth' => 2]];
        $b = [['path' => '/media/TV', 'title_depth' => 2], ['path' => '/media/Movies', 'title_depth' => 1]];

        self::assertSame($this->signature($a), $this->signature($b));
    }

    /**
     * …but it must still notice a depth change. `title_depth` is what maps an event
     * back to its title folder, so a depth edit that did not restart the child would
     * leave the watcher mapping events with the old depth indefinitely.
     */
    public function testTheSignatureChangesWhenOnlyTheTitleDepthChanges(): void
    {
        $before = [['path' => '/media/Movies', 'title_depth' => 1]];
        $after = [['path' => '/media/Movies', 'title_depth' => 2]];

        self::assertNotSame($this->signature($before), $this->signature($after));
    }

    public function testTheSignatureChangesWhenAPathIsAdded(): void
    {
        $before = [['path' => '/media/Movies', 'title_depth' => 1]];
        $after = [
            ['path' => '/media/Movies', 'title_depth' => 1],
            ['path' => '/media/TV', 'title_depth' => 2],
        ];

        self::assertNotSame($this->signature($before), $this->signature($after));
    }

    /** An overflow replaces title scans with one root scan after a fresh quiet period. */
    public function testOverflowDebouncesOnlyItsWatchedRoot(): void
    {
        $targets = [
            ['path' => '/media/Movies', 'title_depth' => 2],
            ['path' => '/media/TV', 'title_depth' => 1],
        ];
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []),
        );
        $this->duty = $this->makeDuty();
        $debouncer = new WatchDebouncer(5);
        $debouncer->touch('/media/Movies/Old/Title', 1000);
        $debouncer->touch('/media/TV/Show', 1000);

        $this->handleEventLines(['OVERFLOW|/media/Movies', 'OVERFLOW|/media/Movies'], $targets, $debouncer, 1001);

        self::assertSame(['/media/Movies'], $debouncer->pendingUnder('/media/Movies'));
        self::assertSame(['/media/TV/Show'], $debouncer->due(1005));
        self::assertSame(['/media/Movies'], $debouncer->due(1006));
        self::assertSame([], $debouncer->due(1007));
        self::assertCount(1, $this->logLines(LogLevel::Verbose, '/media/Movies'));
        self::assertSame([], $this->logLines(LogLevel::Warning, ''));
    }

    /** A Linux overflow has no path and schedules every watched root. */
    public function testAnEmptyOverflowPathDebouncesEveryRoot(): void
    {
        $targets = [
            ['path' => '/media/Movies', 'title_depth' => 1],
            ['path' => '/media/TV', 'title_depth' => 2],
        ];
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines(['OVERFLOW|'], $targets, $debouncer, 1000);

        self::assertSame(['/media/Movies', '/media/TV'], $debouncer->due(1000));
        self::assertCount(2, $this->logLines(LogLevel::Verbose, 'overflow'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function overflowStormOrders(): iterable
    {
        yield 'overflow before storm events' => [true, false];
        yield 'overflow after storm events' => [false, false];
        yield 'overflow before events after coalescing' => [true, true];
        yield 'overflow after events after coalescing' => [false, true];
    }

    /** An overflow and a storm leave one pending root regardless of event order. */
    #[DataProvider('overflowStormOrders')]
    public function testOverflowDuringAStormLeavesOnePendingRoot(bool $overflowFirst, bool $alreadyCoalesced): void
    {
        $root = '/media/Movies';
        $targets = [['path' => $root, 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);
        for ($i = 0; $i <= SettingsRegistry::WATCHER_STORM_THRESHOLD; $i++) {
            $debouncer->touch($root . '/Title ' . $i, 999);
        }
        if ($alreadyCoalesced) {
            $this->coalesceStorms($targets, $debouncer, 999);
        }
        $overflow = 'OVERFLOW|' . $root;
        $event = 'CREATE|' . $root . '/Another/a.mkv';

        $this->handleEventLines($overflowFirst ? [$overflow, $event] : [$event, $overflow], $targets, $debouncer, 1000);
        $this->coalesceStorms($targets, $debouncer, 1000);

        self::assertSame([$root], $debouncer->pendingUnder($root));
        self::assertSame([$root], $debouncer->due(1000));
    }

    /** Only a watched root can be named by a scoped overflow. */
    public function testAnOverflowOutsideTheWatchedRootsSchedulesNothing(): void
    {
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['OVERFLOW|/media/Movies-old', 'OVERFLOW|/media/Movies/Title'],
            [['path' => '/media/Movies', 'title_depth' => 1]],
            $debouncer,
            1000,
        );

        self::assertSame([], $debouncer->due(1000));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function eventKindTokens(): iterable
    {
        yield 'unknown deleted season' => ['DELETE,KIND_UNKNOWN|/media/TV/Show/Season 01', ['/media/TV/Show']];
        yield 'unknown moved season' => ['KIND_UNKNOWN,MOVED_FROM|/media/TV/Show/Season 01', ['/media/TV/Show']];
        yield 'known folder' => ['DELETE,ISDIR|/media/TV/Show/Season 01', ['/media/TV/Show']];
        yield 'partial unknown token' => ['DELETE,NOT_KIND_UNKNOWN|/media/TV/Show/Season 01', []];
        yield 'partial folder token' => ['DELETE,NOT_ISDIR|/media/TV/Show/Season 01', []];
        yield 'tokens in path' => ['DELETE|/media/TV/Show/KIND_UNKNOWN|ISDIR|OVERFLOW.txt', []];
    }

    /**
     * Kind tokens preserve removed directories under an extension allowlist.
     *
     * @param list<string> $expected
     */
    #[DataProvider('eventKindTokens')]
    public function testEventKindsUseExactTokensUnderAnOnlyList(string $line, array $expected): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []),
        );
        $this->duty = $this->makeDuty();
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines([$line], [['path' => '/media/TV', 'title_depth' => 1]], $debouncer, 1000);

        self::assertSame($expected, $debouncer->due(1000));
    }

    /** Unknown kinds still obey directory exclusions for globs and internal folders. */
    public function testUnknownKindsKeepDirectoryExclusions(): void
    {
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(
            ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], []),
        );
        $this->duty = $this->makeDuty();
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines([
            'DELETE,KIND_UNKNOWN|/media/Movies/Title/Extras/Scenes',
            'DELETE,KIND_UNKNOWN|/media/Movies/Title/' . TempDirectoryNames::OUTPUT . '/a.mkv',
            'DELETE,KIND_UNKNOWN|/media/Movies/.trash/a.mkv',
        ], [['path' => '/media/Movies', 'title_depth' => 1]], $debouncer, 1000);

        self::assertSame([], $debouncer->due(1000));
    }

    // storm coalescing

    /**
     * A mass copy produces thousands of pending folders; the runner collapses them
     * into one scan of the watched root. The documented termination argument is that
     * afterwards exactly one entry (`$root`) is pending, which is ≤ the threshold, so
     * the next pass cannot coalesce again. Assert that directly, if a change left
     * the collapsed entries in place, `coalesceStorms` would re-fire every pass and
     * the loop would never make progress.
     */
    public function testAStormCollapsesToASingleScanOfTheWatchedRoot(): void
    {
        $root = '/media/Movies';
        $targets = [['path' => $root, 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);
        for ($i = 0; $i <= SettingsRegistry::WATCHER_STORM_THRESHOLD; $i++) {
            $debouncer->touch($root . '/Title ' . $i, 1000);
        }

        $this->coalesceStorms($targets, $debouncer, 1000);

        self::assertSame([$root], $debouncer->pendingUnder($root), 'Only the root should remain pending.');
    }

    /** Re-running it is a no-op. The termination property, asserted as such. */
    public function testCoalescingIsStableOnASecondPass(): void
    {
        $root = '/media/Movies';
        $targets = [['path' => $root, 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(0);
        for ($i = 0; $i <= SettingsRegistry::WATCHER_STORM_THRESHOLD; $i++) {
            $debouncer->touch($root . '/Title ' . $i, 1000);
        }

        $this->coalesceStorms($targets, $debouncer, 1000);
        $this->coalesceStorms($targets, $debouncer, 1000);

        self::assertSame([$root], $debouncer->pendingUnder($root));
    }

    /**
     * The tail of a mass copy read in a later pass folds into the pending root scan and
     * re-arms it, so the job's targets hold the root alone.
     */
    public function testAFolderUnderAPendingRootFoldsIntoItsScan(): void
    {
        $root = '/media/Movies';
        $targets = [['path' => $root, 'title_depth' => 1]];
        $debouncer = new WatchDebouncer(5);
        for ($i = 0; $i <= SettingsRegistry::WATCHER_STORM_THRESHOLD; $i++) {
            $debouncer->touch($root . '/Title ' . $i, 1000);
        }
        $this->coalesceStorms($targets, $debouncer, 1000);

        $debouncer->touch($root . '/Late One', 1002);
        $debouncer->touch($root . '/Late Two', 1002);
        $debouncer->touch('/media/TV/Show', 1001);
        $this->coalesceStorms($targets, $debouncer, 1002);

        self::assertSame([$root], $debouncer->pendingUnder($root));
        self::assertSame(['/media/TV/Show'], $debouncer->due(1006));
        self::assertSame([$root], $debouncer->due(1007));
    }

    /** Below the threshold every folder keeps its own targeted scan. */
    public function testBelowTheThresholdFoldersAreLeftAlone(): void
    {
        $root = '/media/Movies';
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($root . '/One', 1000);
        $debouncer->touch($root . '/Two', 1000);

        $this->coalesceStorms([['path' => $root, 'title_depth' => 1]], $debouncer, 1000);

        self::assertCount(2, $debouncer->pendingUnder($root));
    }

    // the enqueued scan payload

    /**
     * The exact payload a watch-triggered scan enqueues. Every key is load-bearing:
     * `target_paths` scopes it (losing it turns each file change into a full-library
     * scan), `scan_gates => 'scan'` keeps it discovery-only per the library-scan
     * contract, and `trigger_source => 'watch'` is how these runs are attributed
     * apart from scheduled and manual ones.
     */
    public function testAWatchTriggeredScanEnqueuesADiscoveryOnlyScanScopedToTheFolder(): void
    {
        $captured = null;
        $this->tasks->expects($this->once())
            ->method('launch')
            ->willReturnCallback(function (array $payload) use (&$captured): Result {
                $captured = $payload;

                return Result::successWithInt(42, 'queued');
            });

        $this->fireScan(['/media/Movies/Film (2020)']);

        self::assertSame(TaskKeys::scan('scan'), $captured['task_key'] ?? null);
        self::assertSame(['/media/Movies/Film (2020)'], $captured['target_paths'] ?? null);
        self::assertSame('watch', $captured['trigger_source'] ?? null);
        self::assertSame('scan', $captured['scan_gates'] ?? null);
    }

    /**
     * Several folders becoming due on the same tick are one job, not one job
     * apiece. Each extra job would re-enter the media-server phases (and
     * sometimes walk Jellyfin/Emby) for work that already shares a scan.
     *
     * Real directories, because a folder that has vanished takes the deletion route
     * below instead. This is the ordinary case, where both are still there.
     */
    public function testDueFoldersOnTheSameTickLaunchAsOneScan(): void
    {
        $captured = null;
        $this->owed->method('addAutomaticFolders')->willReturn(Result::successWithInt(0));
        $this->tasks->expects($this->once())
            ->method('launch')
            ->willReturnCallback(function (array $payload) use (&$captured): Result {
                $captured = $payload;

                return Result::successWithInt(42, 'queued');
            });

        $root = $this->makeTree(2);
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($root . '/title-0', 1000);
        $debouncer->touch($root . '/title-1', 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame(
            [$root . '/title-0', $root . '/title-1'],
            $captured['target_paths'] ?? null,
        );
        self::assertSame('watch', $captured['trigger_source'] ?? null);
        self::assertSame('scan', $captured['scan_gates'] ?? null);
    }

    /**
     * A watch scan already waiting takes the new folders onto its own path list.
     * Launching another job is how the dashboard filled with one-folder scans.
     *
     * A real directory for the same reason as above: what gets absorbed is the resolved
     * path, so a fixture that does not exist would be testing the deletion route.
     */
    public function testDueFoldersFoldIntoAQueuedWatchScanInsteadOfLaunching(): void
    {
        $root = $this->makeTree(1);
        $this->owed->expects($this->once())
            ->method('addAutomaticFolders')
            ->with([$root . '/title-0'])
            ->willReturn(Result::successWithInt(77));
        $this->tasks->expects($this->never())->method('launch');

        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($root . '/title-0', 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame(['Added 1 folder to waiting library scan #77.'], $this->logLines(LogLevel::Verbose, 'waiting library scan #77'));
    }

    /**
     * A person who chose Later on Setup's First Scan step expects nothing to scan, so a change
     * in a library whose first scan has not started queues nothing, and joins no queued scan
     * either. A change in a library that has started is scanned in the same tick.
     */
    public function testAFolderOfALibraryWhoseFirstScanHasNotStartedQueuesNoScan(): void
    {
        $root = $this->makeTree(2);
        $this->notStarted = [['library_id' => 3, 'name' => 'Movies', 'path' => $root . '/title-0']];
        $this->duty = $this->makeDuty();
        $absorbed = [];
        $this->owed->method('addAutomaticFolders')->willReturnCallback(static function (array $paths) use (&$absorbed): Result {
            $absorbed[] = $paths;

            return Result::successWithInt(0);
        });
        $launched = [];
        $this->tasks->method('launch')->willReturnCallback(static function (array $payload) use (&$launched): Result {
            $launched[] = $payload['target_paths'];

            return Result::successWithInt(42, 'queued');
        });

        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($root . '/title-0', 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);
        self::assertSame([], $absorbed, 'No queued scan takes in a folder whose first scan has not started.');
        self::assertSame([], $launched);
        self::assertSame([], $debouncer->pendingUnder($root), 'The held folder is not retried every tick.');

        $debouncer->touch($root . '/title-0', 1001);
        $debouncer->touch($root . '/title-1', 1001);
        $this->invoke('fireDueScans', [$debouncer, 1001]);
        self::assertSame([[$root . '/title-1']], $absorbed);
        self::assertSame([[$root . '/title-1']], $launched);
    }

    // Folders that no longer exist

    /**
     * The failure this whole path exists for. A `delete` event maps to the very folder
     * that has just stopped existing, and the scanner used to refuse a scope directory
     * that was not on disk. So deleting a title ended as a red
     * `Nothing to scan. None of these paths could be opened` job, *and* left the rows
     * it removed live until the next library-wide scan swept them.
     *
     *  The folder is handed over EXACTLY as it arrived. It is easy to read the fix as
     * "find something that does exist", and an earlier version of it did just that.
     * Escalating to the deepest surviving ancestor, which on a `title_depth 1` library
     * is the library itself. Reconciling the deletion never needed the wider walk;
     * {@see \App\Library\Scanner\ScanScopeResolver} keeps the missing folder in
     * scope on the strength of its library path being present, and the same rows are
     * soft-deleted either way. This asserts the narrow target, so a re-introduced
     * escalation fails here rather than quietly costing minutes a deletion at a time.
     */
    public function testADeletedFolderIsHandedToTheScanUnchangedRatherThanEscalated(): void
    {
        $root = $this->makeTree(0);
        mkdir($root . '/CHINESE');
        $this->watch($root, 2);
        $folder = $root . '/CHINESE/Second Time is a Charm (2019)';

        self::assertSame([$folder], $this->reachableScanTargets([$folder]));
        self::assertSame([PathNormalizer::forDisplay($folder) . ' no longer exists — scanning it anyway so the files indexed under it are reconciled as deleted.'], $this->logLines(LogLevel::Verbose, 'no longer exists — scanning it anyway'));
    }

    /**
     * The ordinary case must stay untouched, spelling included: everything downstream
     * compares the scope against STORED paths byte-wise, so a folder that is perfectly
     * fine is passed through exactly as it arrived, and says nothing about deletions.
     */
    public function testAFolderStillOnDiskIsEnqueuedUnchangedAndSaysNothing(): void
    {
        $root = $this->makeTree(1);
        $this->watch($root, 1);

        self::assertSame([$root . '/title-0'], $this->reachableScanTargets([$root . '/title-0']));
        self::assertSame([], $this->logLines(LogLevel::Verbose, 'no longer exists'));
    }

    /** A loose film still on disk is its own target, passed through and not called deleted. */
    public function testALooseFileStillOnDiskIsEnqueuedUnchangedAndSaysNothing(): void
    {
        $root = $this->makeTree(1);
        $this->watch($root, 1);
        file_put_contents($root . '/Loose (2010).mkv', 'x');

        self::assertSame([$root . '/Loose (2010).mkv'], $this->reachableScanTargets([$root . '/Loose (2010).mkv']));
        self::assertSame([], $this->logLines(LogLevel::Verbose, 'no longer exists'));
    }

    /**
     *  The one that must never become a scan. A folder missing because the mount under
     * it died looks identical to a deleted one, and the watched path being gone too is
     * the tell. The scanner's own library-path check would refuse this as well; stopping
     * here is what keeps a dead mount from minting a job per event just to have each one
     * fail.
     */
    public function testAVanishedWatchedRootIsUnreachableStorageRatherThanADeletion(): void
    {
        $root = $this->makeTree(0);
        $this->removeTree($root);
        $this->watch($root, 1);

        self::assertSame([], $this->reachableScanTargets([$root . '/Title (2019)']));
        self::assertNotSame([], $this->logLines(LogLevel::Warning, 'unreachable storage'));
    }

    /**
     * Monitoring turned off on a path while one of its folders sat out the debounce
     * window: the folder is gone and nothing watches it any more, so there is no root to
     * anchor the deletion against and nothing safe to conclude.
     */
    public function testAVanishedFolderNoWatchedPathCoversIsDropped(): void
    {
        $root = $this->makeTree(0);
        $this->watch($root, 1);

        self::assertSame([], $this->reachableScanTargets(['/somewhere/else/Title (2019)']));
    }

    /**
     * A no-op launch means a scan is already queued for that path. Normal
     * contention, not an error. Logging it as a failure would fill the log with
     * false alarms during any busy copy.
     */
    public function testAnAlreadyQueuedScanIsNotReportedAsAFailure(): void
    {
        $this->tasks->method('launch')->willReturn(Result::noOp('already queued'));

        $this->fireScan(['/media/Movies/Film (2020)']);

        self::assertSame([], $this->logLines(LogLevel::Warning, 'Scan launch failed'));
        self::assertNotSame([], $this->logLines(LogLevel::Debug, 'already active'));
    }

    /** A real failure is surfaced as a warning and never retried. */
    public function testAFailedLaunchIsWarnedAbout(): void
    {
        $this->tasks->method('launch')->willReturn(Result::databaseFailure('queue table is gone'));

        $this->fireScan(['/media/Movies/Film (2020)']);

        self::assertNotSame([], $this->logLines(LogLevel::Warning, 'Scan launch failed'));
    }

    // dormancy (what used to be a process exit)

    /**
     *  With no inotify-enabled path there is nothing to watch, and the duty must go
     * DORMANT rather than end anything.
     *
     * As its own process the watcher exited here, correctly, releasing its lease. Inside
     * the shared background runner that same exit would take scheduling down with it, so
     * the answer had to change: stand down, name a re-check, let the host carry on. This
     * is the single most important behavioral difference introduced by the merge, and
     * the one a future refactor is most likely to undo by "restoring" an exit.
     */
    public function testAnEmptyWatchScopeGoesDormantInsteadOfEnding(): void
    {
        $this->capability->method('isSupported')->willReturn(true);
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([]);

        $result = $this->duty->tick();

        self::assertTrue($result->isSuccess(), 'Nothing to watch is a quiet no-op, not a failure.');
        self::assertGreaterThan(0, $this->duty->secondsUntilNextTick(), 'A dormant duty must name a backoff.');
    }

    /** A work folder marked for watching is not watched, so the duty has nothing to do. */
    public function testAWatchedWorkFolderLeavesTheDutyIdle(): void
    {
        $this->capability->method('isSupported')->willReturn(true);
        $duty = $this->makeDuty(FixedLibraryRegistry::of([
            new Library('downloads', 'Downloads', '', [
                new LibraryPath('/srv/downloads', 'unknown', 1, null, true),
            ], LibraryKind::WorkFolder),
        ]));

        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->logLines(LogLevel::Info, 'monitoring is idle'));
    }

    /** Dormancy is temporary: the backoff is short enough to notice a newly-enabled path. */
    public function testTheNoPathsDormancyIsRecheckedPromptly(): void
    {
        self::assertLessThanOrEqual(
            60,
            $this->constant('DORMANT_RECHECK_SECONDS'),
            'A library path gaining monitoring must start being watched within about a minute.',
        );
    }

    /**
     * An idle watch duty says so, once, because the runner's banner claims otherwise.
     *
     *  The banner names every duty the process hosts (`duties=scheduling,connections,watch`) before
     * any of them has ticked. While the watcher was its own process, "nothing is being
     * watched" needed no announcement: no `library-watcher.php` was in `ps`. Merging the
     * daemons removed that signal, so an install with monitoring switched off everywhere
     * now presents exactly like a working one. A healthy-looking banner over a duty that
     * is doing nothing. Measured on a Debian 13 guest: with no watched path, the log
     * carried the banner and then nothing at all.
     */
    public function testTheIdleNoticeIsLoggedOnceRatherThanOnEveryRecheck(): void
    {
        $this->capability->method('isSupported')->willReturn(true);
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([]);

        // Ticking three times in a row proves nothing: the first pass arms the backoff
        // and the next two return at the dormancy guard without re-reading anything. Each
        // pass has to be given an elapsed recheck window to be a pass at all.
        for ($pass = 0; $pass < 3; $pass++) {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->expireDormancy();
        }

        $lines = $this->logLines(LogLevel::Info, 'monitoring is idle');
        self::assertCount(1, $lines, 'The recheck runs every 30s — a line per pass would bury the log.');
        self::assertStringContainsString(
            'Settings',
            $lines[0],
            'An idle notice the reader cannot act on just moves the puzzle.',
        );
    }

    /**
     * ...and stops saying so once monitoring comes back, or the notice outlives its truth.
     *
     * A latch that only ever sets leaves the last word on the subject reading "idle" for
     * the life of the process, which is worse than never having said it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMonitoringResumingIsAnnouncedSoTheIdleNoticeIsNotTheLastWord(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        InotifyProcessBoundary::$openFails = true;

        $this->capability->method('isSupported')->willReturn(true);
        $this->libraries->method('getInotifyEnabledPaths')
            ->willReturnOnConsecutiveCalls([], [], [[
                'library_id'   => 'lib-series',
                'library_name' => 'Series',
                'path'         => '/srv/media/Series',
                'title_depth'  => 1,
                'title_folder_exceptions' => [],
            ]]);

        // Twice idle, then a path gains monitoring. The launcher failure stub refuses the
        // child that follows. The notice is about the state having changed, and must not be
        // conditional on the spawn succeeding.
        self::assertTrue($this->duty->tick()->isSuccess());
        $this->expireDormancy();
        self::assertTrue($this->duty->tick()->isSuccess());
        $this->expireDormancy();
        self::assertTrue(
            $this->duty->tick()->isSuccess(),
            'A child that cannot spawn is a dormancy, not a failed pass.',
        );

        self::assertCount(1, $this->logLines(LogLevel::Info, 'monitoring is idle'));
        self::assertCount(
            1,
            $this->logLines(LogLevel::Info, 'monitoring re-enabled'),
            'A path gaining monitoring has to retract the idle notice.',
        );
    }

    /**
     * ...and the retraction claims only the state change, never that watching is live.
     *
     * It is logged BEFORE the child is spawned, and this test drives the case where that
     * spawn then fails. A line reading "monitoring resumed" would be flatly contradicted
     * by the failure that follows it two lines later, and this notice exists solely to
     * keep the log honest, so it is the last place that can afford to overclaim.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheRetractionDoesNotClaimWatchingIsLiveBeforeTheChildStarts(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        InotifyProcessBoundary::$openFails = true;

        $this->capability->method('isSupported')->willReturn(true);
        $this->libraries->method('getInotifyEnabledPaths')
            ->willReturnOnConsecutiveCalls([], [[
                'library_id'   => 'lib-series',
                'library_name' => 'Series',
                'path'         => '/srv/media/Series',
                'title_depth'  => 1,
                'title_folder_exceptions' => [],
            ]]);

        self::assertTrue($this->duty->tick()->isSuccess());
        $this->expireDormancy();
        self::assertTrue($this->duty->tick()->isSuccess());

        $retraction = $this->logLines(LogLevel::Info, 'monitoring re-enabled');
        self::assertCount(1, $retraction);
        self::assertStringNotContainsString(
            'resumed',
            $retraction[0],
            'The spawn has not happened yet — this line cannot promise that it worked.',
        );
    }

    /**
     *  A child that died must not cost the events it had already seen.
     *
     * The debounce map is the only surviving record that a folder changed: inotify's
     * events are consumed from the pipe as they are read, so a folder dropped from the
     * pending set before its quiet window elapsed is never scanned by anything, and the
     * change sits in the library unnoticed until some later full scan finds it.
     *
     * {@see WatchDuty::noteChildFailure()} stands down for 30s WITHOUT clearing that
     * state, which only helps if the retry reuses it. Re-establishing the child used to
     * mint a fresh debouncer unconditionally, throwing the pending folders away in
     * exactly the situation, a spawn that failed once, where the events cannot be
     * observed a second time.
     *
     * Giving up for real is a different path on purpose: {@see WatchDuty::goDormant()}
     * nulls the debouncer, and the next activation is entitled to start clean.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFailedChildRestartKeepsFoldersStillWaitingOutTheirWindow(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        InotifyProcessBoundary::$openFails = true;

        // On disk, because a missing folder never reaches the spawn this test is about.
        $series = $this->createTemporaryDirectory('watch-failed-restart');
        $this->capability->method('isSupported')->willReturn(true);
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([[
            'library_id'   => 'lib-series',
            'library_name' => 'Series',
            'path'         => $series,
            'title_depth'  => 1,
            'title_folder_exceptions' => [],
        ]]);

        // The state a live duty is in the moment its child has died: the scope is known,
        // a folder was touched seconds ago and is still inside its quiet window, and
        // there is no child left to read from.
        $armed = new WatchDebouncer(SettingsRegistry::WATCH_DEBOUNCE_SECONDS);
        $armed->touch($series . '/Test Show', time());
        $this->setDutyState('debouncer', $armed);
        $this->setDutyState('targets', [['path' => $series, 'title_depth' => 1]]);

        // The respawn fails through the launcher stub, which is a stand-down, not a
        // reset, and is reported as a quiet success exactly like the dormancy paths.
        self::assertTrue($this->duty->tick()->isSuccess());

        $kept = $this->dutyDebouncer();
        self::assertSame(
            1,
            count($kept->pendingUnder($series)),
            'The events behind this folder are gone from the pipe; dropping it loses the change for good.',
        );
        self::assertSame($armed, $kept, 'The retry has to continue the pending set, not replace it.');
    }

    /**
     * A host that cannot watch at all stands down and says WHY, once.
     *
     * The reason matters more than the verdict: "Host does not support inotify" read as
     * a kernel fault when the truth is an uninstalled inotify-tools package. It is also
     * logged exactly once. This duty is now ticked forever rather than exiting, so a
     * per-tick line would fill the log of every Windows install.
     */
    public function testAnIncapableHostIsReportedOnceWithTheActionableReason(): void
    {
        $this->capability->method('isSupported')->willReturn(false);
        $this->capability->method('unsupportedReason')
            ->willReturn('the inotifywait binary is not on PATH - install inotify-tools');

        // Every pass is a quiet success: an incapable host is a fact about the box, not
        // a failure of this duty, and reporting it as one would make the runner's log
        // shout once a pass forever on every Windows install.
        for ($pass = 0; $pass < 3; $pass++) {
            self::assertTrue($this->duty->tick()->isSuccess());
        }

        $lines = $this->logLines(LogLevel::Info, 'inotify-tools');
        self::assertCount(1, $lines, 'The unsupported reason must be logged once per process, not per tick.');
    }

    /**
     * An incapable host is asked again after a while and not on every tick, and watching starts by
     * itself once the person installed the tool the log names. A tool that goes missing later is
     * reported again.
     */
    public function testAHostThatGainsTheToolStartsWatchingWithoutARestart(): void
    {
        $clock = new SettableMonotonicClock();
        $duty = $this->makeDuty(clock: $clock);
        $this->libraries->method('getInotifyEnabledPaths')->willReturn([]);
        $answers = [false, false, true, false];
        $asked = 0;
        $this->capability->method('isSupported')->willReturnCallback(static function () use (&$answers, &$asked): bool {
            $asked++;

            return array_shift($answers) ?? false;
        });
        $this->capability->method('unsupportedReason')->willReturn('no inotifywait');
        $wait = $this->constant('UNSUPPORTED_RECHECK_SECONDS');

        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(1, $asked);
        self::assertSame($wait, $duty->secondsUntilNextTick());

        $clock->advance($wait);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(2, $asked);
        self::assertCount(1, $this->logLines(LogLevel::Info, 'inactive on this host'));

        $clock->advance($wait);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(1, $this->logLines(LogLevel::Info, 'Filesystem monitoring is idle'), 'The duty went on to its library paths.');

        $clock->advance($this->constant('DORMANT_RECHECK_SECONDS'));
        self::assertTrue($duty->tick()->isSuccess());
        self::assertCount(2, $this->logLines(LogLevel::Info, 'inactive on this host'));
    }

    /**
     * A watch-limit failure backs off long, rather than retrying every pass.
     *
     * The old process exited and let the supervisor relaunch it ~90s later, which
     * retried the identical failure and logged the identical error all day. The error
     * has to stay findable, which means not burying it under copies of itself.
     */
    public function testTheFatalBackoffIsFarLongerThanTheRoutineOne(): void
    {
        self::assertGreaterThan(
            $this->constant('DORMANT_RECHECK_SECONDS') * 10,
            $this->constant('DORMANT_FATAL_BACKOFF_SECONDS'),
        );
    }

    /** The periodic re-exec has to be rarer than lease renewal, or it dominates the loop. */
    public function testThePeriodicReExecIsRarerThanLeaseRenewal(): void
    {
        $renew = (new ReflectionClass(BackgroundRunner::class))->getConstant('LEASE_RENEW_SECONDS');
        self::assertIsInt($renew);

        self::assertGreaterThan($renew, $this->constant('PERIODIC_REEXEC_SECONDS'));
    }

    // watch-limit fill

    /**
     * Counting walks the library tree, about 15 s on a 90k-folder library, so a fill reuses a
     * path's count until its scope changes. Proven by changing the tree between two fills: a
     * second walk would report the new count.
     */
    public function testAFillReusesAPathsCountUntilItsScopeChanges(): void
    {
        $root = $this->makeTree(3);
        $this->capability->method('maxUserWatches')->willReturn(100000);

        $this->fill([$root]);
        $this->invoke('logWatchScope', [[$root]]);
        // 3 children plus the root itself.
        self::assertSame('Watching 1 path, ~4 folders (limit 100000): ' . $root, $this->lastScopeLine());

        mkdir($root . '/added-after-the-count');
        $this->setDutyState('fillSignature', '');
        $this->fill([$root]);
        $this->invoke('logWatchScope', [[$root]]);

        self::assertSame('Watching 1 path, ~4 folders (limit 100000): ' . $root, $this->lastScopeLine());
    }

    /** A path new to the scope is counted, and the paths already counted keep their counts. */
    public function testANewPathIsCountedBesideTheCountedOnes(): void
    {
        $root = $this->makeTree(3);
        $other = $this->makeTree(1);
        $this->capability->method('maxUserWatches')->willReturn(100000);

        $this->fill([$root]);
        mkdir($root . '/added-after-the-count');
        $this->fill([$root, $other]);
        $this->invoke('logWatchScope', [[$root, $other]]);

        self::assertSame('Watching 2 paths, ~6 folders (limit 100000): ' . $root . ', ' . $other, $this->lastScopeLine());
        self::assertSame(4, $this->scopeRecord->rows[$root]->directories);
        self::assertSame(2, $this->scopeRecord->rows[$other]->directories);
    }

    /** A scope that uses most of the limit is warned about when it is filled. */
    public function testAScopeNearTheLimitWarnsWhenFilled(): void
    {
        // 4 directories against a limit of 4 is 100%, well past the 80% trigger.
        $this->capability->method('maxUserWatches')->willReturn(4);

        $this->fill([$this->makeTree(3)]);

        $warnings = implode(' | ', $this->logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString('max_user_watches', $warnings);
    }

    /** Far below the limit there is nothing to say, and saying it daily is noise. */
    public function testAScopeFarBelowTheLimitDoesNotWarn(): void
    {
        $this->capability->method('maxUserWatches')->willReturn(100000);

        $this->fill([$this->makeTree(3)]);

        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** No readable kernel limit means no count, no record and no number in the line. */
    public function testAnUnknownWatchLimitKeepsEveryPathAndCountsNothing(): void
    {
        $this->capability->method('maxUserWatches')->willReturn(null);
        $counter = $this->createMock(WatchScopeCounter::class);
        $counter->expects(self::never())->method('count');
        $this->duty = $this->makeDuty(counter: $counter);

        self::assertSame(['/media/Movies'], $this->fill(['/media/Movies']));
        $this->invoke('logWatchScope', [['/media/Movies']]);

        self::assertSame('Watching 1 path: /media/Movies', $this->lastScopeLine());
        self::assertSame(0, $this->scopeRecord->records);
    }

    /**
     * One `inotifywait` that meets the limit watches nothing, so a path that would pass it is
     * left out, recorded as limit reached and warned about once, and the paths before it stay.
     */
    public function testAPathPastTheLimitIsLeftOutAndTheOthersStay(): void
    {
        $first = $this->makeTree(3);
        $second = $this->makeTree(1);
        $this->capability->method('maxUserWatches')->willReturn(5);

        self::assertSame([$first], $this->fill([$first, $second]));
        $this->setDutyState('fillSignature', '');
        self::assertSame([$first], $this->fill([$first, $second]));

        self::assertSame(WatchPathState::Watched, $this->scopeRecord->stateOf($first));
        self::assertSame(WatchPathState::LimitReached, $this->scopeRecord->stateOf($second));
        self::assertSame(5, $this->scopeRecord->rows[$second]->limit);
        $warnings = $this->logLines(LogLevel::Warning, 'Not watching ' . $second);
        self::assertCount(1, $warnings, 'A path left out is warned about once, not on every fill.');
        self::assertStringContainsString('its 2 folders would pass the inotify watch limit of 5', $warnings[0]);
    }

    /** A path that does not fit is skipped, and a smaller one after it still fits. */
    public function testASmallerPathAfterOneThatDoesNotFitIsWatched(): void
    {
        $large = $this->makeTree(9);
        $small = $this->makeTree(1);
        $this->capability->method('maxUserWatches')->willReturn(5);

        self::assertSame([$small], $this->fill([$large, $small]));
        self::assertSame(WatchPathState::LimitReached, $this->scopeRecord->stateOf($large));
        self::assertFalse($this->scopeRecord->rows[$large]->complete, 'The count stops just past the limit.');
    }

    /** A raised limit fits the path on the next fill, which notes it and records it watched. */
    public function testARaisedLimitWatchesThePathAgain(): void
    {
        $first = $this->makeTree(3);
        $second = $this->makeTree(1);
        $limit = 5;
        $this->capability->method('maxUserWatches')->willReturnCallback(static function () use (&$limit): int {
            return $limit;
        });

        self::assertSame([$first], $this->fill([$first, $second]));
        $limit = 65536;
        self::assertSame([$first, $second], $this->fill([$first, $second]));

        self::assertSame(WatchPathState::Watched, $this->scopeRecord->stateOf($second));
        self::assertCount(1, $this->logLines(LogLevel::Info, $second . ' fits under the inotify watch limit again'));
    }

    /** With nothing to watch the record says so once, so the Status row and the Watch column clear. */
    public function testNothingToWatchRecordsEveryPathOffOnce(): void
    {
        $root = $this->makeTree(1);
        $this->capability->method('maxUserWatches')->willReturn(100000);
        $this->duty = $this->makeDuty(libraries: FixedLibraryRegistry::withPaths([new LibraryPath($root, 'movies', 1, null, true)]));
        $this->fill([$root]);

        $this->invoke('recordNothingWatched', []);
        $this->invoke('recordNothingWatched', []);

        self::assertSame(WatchPathState::Off, $this->scopeRecord->stateOf($root));
        self::assertSame(2, $this->scopeRecord->records, 'The fill, then one record of nothing watched.');
    }

    /**
     * The kernel limit counts every watch the account holds, so a refusal after a fill that fit
     * leaves out the last path kept and fills again without it, rather than watching nothing.
     */
    public function testAKernelRefusalLeavesOutTheLastPathKept(): void
    {
        $first = $this->makeTree(1);
        $second = $this->makeTree(1);
        $this->capability->method('maxUserWatches')->willReturn(100);
        $this->fill([$first, $second]);

        $result = $this->invoke('leaveOutAfterLimitRefusal', []);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame('Not watching ' . $second . ' after the kernel refused a watch. Restarting with the other paths.', $result->getMessage());
        self::assertSame([$first], $this->fill([$first, $second]));
        self::assertSame(WatchPathState::LimitReached, $this->scopeRecord->stateOf($second));
        self::assertCount(1, $this->logLines(LogLevel::Warning, 'the kernel refused a watch'));
    }

    /**
     * `while (true)` around a `new`-ed final child process cannot be driven from a test, so the
     * loop's own wiring is fenced at the source level instead: the fill runs before the first
     * spawn, and no spawn walks the tree.
     */
    public function testTheFillRunsBeforeAnySpawnAndNoSpawnWalks(): void
    {
        $source = $this->tickSource();

        $fillAt = strpos($source, 'fitToWatchLimit(');
        $spawnAt = strpos($source, 'startChild(');
        self::assertIsInt($fillAt);
        self::assertIsInt($spawnAt);
        self::assertLessThan($spawnAt, $fillAt, 'The watcher fills the limit before it starts a child.');
        self::assertStringNotContainsString('scopeCounter', $source);
        self::assertStringNotContainsString('scopeCounter', $this->methodSource('startChild'));
    }

    /**
     * The quiet-skip. Watches cover every directory that existed at spawn time, so the
     * topmost ancestor of anything created since was itself created inside a watched
     * directory and raised an event. Zero events therefore means zero unwatched
     * subtrees, and re-execing would rebuild every watch to discover nothing.
     */
    public function testAQuietIntervalSkipsTheReExec(): void
    {
        self::assertMatchesRegularExpression(
            '/PERIODIC_REEXEC_SECONDS\)\s*\{.*?if\s*\(!\$this->eventsSinceSpawn\)/s',
            $this->tickSource(),
            'The periodic re-exec must be gated on whether anything actually happened.',
        );
    }

    /**
     * The flag has to be set from the RAW drained lines, before the exclusion and
     * mapping filters. A library whose every event is excluded still has a tree that
     * changed, and judging the re-exec on the filtered result would skip forever.
     */
    public function testTheEventFlagIsSetBeforeAnyFiltering(): void
    {
        $source = $this->tickSource();

        $flagAt = strpos($source, '$this->eventsSinceSpawn = true;');
        $filterAt = strpos($source, 'handleEventLines(');
        self::assertIsInt($flagAt);
        self::assertIsInt($filterAt);
        self::assertLessThan(
            $filterAt,
            $flagAt,
            'The raw-event flag must be recorded before events are filtered or mapped.',
        );
    }

    /** Hourly. Rare enough that the walk it no longer does would not have mattered. */
    public function testTheReExecIntervalIsHourly(): void
    {
        self::assertSame(3600, $this->constant('PERIODIC_REEXEC_SECONDS'));
    }

    // Helpers

    /**
     * A temp directory holding $children subdirectories. Removed on tearDown.
     *
     * Normalized, because every folder this duty handles is: they reach the debouncer
     * from {@see \App\Library\Watch\WatchEventMapper}, which normalizes, and the
     * watched paths come from config, which is normalized on load. A raw
     * sys_get_temp_dir() carries Windows separators and would make the fixture the only
     * place in the app where a half-normalized path exists.
     */
    private function makeTree(int $children): string
    {
        $root = $this->createTemporaryDirectory('watch-scope');
        for ($i = 0; $i < $children; $i++) {
            mkdir($root . '/title-' . $i);
        }
        return $root;
    }

    /** @param list<mixed> $args */
    private function invoke(string $name, array $args): mixed
    {
        return $this->method($name)->invokeArgs($this->duty, $args);
    }

    /** The most recent "[WatchDuty] Watching ..." info line. */
    private function lastScopeLine(): string
    {
        $lines = array_values(array_filter(
            $this->logger->messagesAt(LogLevel::Debug),
            static fn(string $m): bool => str_contains($m, 'Watching '),
        ));
        self::assertNotEmpty($lines, 'Expected a watch-scope line to have been logged.');

        return (string) end($lines);
    }

    /**
     * Fills the limit for these paths at title depth 1, as a pass with every path present would,
     * and returns the paths the fill kept.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function fill(array $paths): array
    {
        $targets = array_map(static fn(string $path): array => ['path' => $path, 'title_depth' => 1, 'title_folder_exceptions' => []], $paths);
        $kept = $this->invoke('fitToWatchLimit', [$targets, []]);
        self::assertIsArray($kept);
        self::assertIsArray($kept[0]);
        $paths = [];
        foreach ($kept[0] as $target) {
            self::assertIsArray($target);
            self::assertIsString($target['path']);
            $paths[] = $target['path'];
        }

        return $paths;
    }

    /** The source of one of the duty's methods, for the structural assertions. */
    private function methodSource(string $name): string
    {
        $method = $this->method($name);
        $file = $method->getFileName();
        self::assertIsString($file);
        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }

    /** The body of tick(), for the structural assertions above. */
    private function tickSource(): string
    {
        $method = $this->method('tick');
        $file = $method->getFileName();
        self::assertIsString($file);
        $lines = file($file);
        self::assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
    }

    // Deferring the folders a running task is writing into

    // A file-mutating task IS an event source: its own writes look exactly like a user
    // dropping in new files, so without this the watcher scans folders whose changes the
    // task already recorded, while the task still holds the database.

    public function testAFolderARunningTaskIsWritingIsDeferredNotScanned(): void
    {
        $this->dutyWithMutatingTasks(TaskKeys::of(CleanTrackTitles::class));
        $this->queue->method('hasActiveJobForPath')
            ->willReturn(Result::successWithBool(true, '', LogLevel::Debug)->withCategory('test'));

        $debouncer = new WatchDebouncer(30);
        $kept = $this->deferFoldersATaskIsWriting(['/lib/Show'], $debouncer, 1_000);

        self::assertSame([], $kept, 'The folder must not reach the scan.');
        self::assertSame(1, count($debouncer->pendingUnder('/lib')), 'It must be re-armed, never dropped.');
        self::assertSame(
            [],
            $debouncer->due(1_000),
            'Re-arming has to push it past now, or the next tick fires it straight back.',
        );
        self::assertSame(['/lib/Show'], $debouncer->due(1_030), 'It fires once the window elapses again.');
    }

    /**
     * The counterpart, and the reason this is a deferral rather than a drop: once the
     * task is gone the folder is scanned like any other.
     */
    public function testTheDeferredFolderIsScannedOnceNoTaskIsRunning(): void
    {
        $this->dutyWithMutatingTasks(TaskKeys::of(CleanTrackTitles::class));
        $this->queue->method('hasActiveJobForPath')
            ->willReturn(Result::successWithBool(false, '', LogLevel::Debug)->withCategory('test'));

        $debouncer = new WatchDebouncer(30);
        $kept = $this->deferFoldersATaskIsWriting(['/lib/Show'], $debouncer, 1_000);

        self::assertSame(['/lib/Show'], $kept);
        self::assertSame(0, count($debouncer->pendingUnder('/lib')), 'Nothing re-armed when nothing is running.');
    }

    /** Only the covered folder waits; an unrelated one in the same batch still fires. */
    public function testOnlyTheCoveredFolderIsHeldBack(): void
    {
        $this->dutyWithMutatingTasks(TaskKeys::of(CleanTrackTitles::class));
        $this->queue->method('hasActiveJobForPath')->willReturnCallback(
            static fn(string $path): Result => Result::successWithBool($path === '/lib/Busy', '', LogLevel::Debug)->withCategory('test'),
        );

        $debouncer = new WatchDebouncer(30);
        $kept = $this->deferFoldersATaskIsWriting(['/lib/Busy', '/lib/Quiet'], $debouncer, 1_000);

        self::assertSame(['/lib/Quiet'], $kept);
        self::assertSame(['/lib/Busy'], $debouncer->due(1_030));
    }

    /**
     * Scan-family system tasks must never gate. A running library scan can be scoped to
     * a whole library, and deferring on it would stall the watcher wholesale. They are
     * excluded structurally: TaskDefinition::mutatesFiles() answers false for any system
     * task, so they never appear in mutatingTaskKeys() and the queue is never even asked.
     */
    public function testNoMutatingTasksMeansTheQueueIsNotConsulted(): void
    {
        // The default registry mock reports no mutating ids, as a system-task-only
        // install effectively does.
        $this->queue->expects(self::never())->method('hasActiveJobForPath');

        $debouncer = new WatchDebouncer(30);
        $kept = $this->deferFoldersATaskIsWriting(['/lib/Show'], $debouncer, 1_000);

        self::assertSame(['/lib/Show'], $kept);
    }

    /** Wrong in the cheap direction: a failed lookup scans rather than skips. */
    public function testAFailedLookupStillScans(): void
    {
        $this->dutyWithMutatingTasks(TaskKeys::of(CleanTrackTitles::class));
        $this->queue->method('hasActiveJobForPath')
            ->willReturn(Result::databaseFailure('no')->withCategory('test'));

        $debouncer = new WatchDebouncer(30);
        $kept = $this->deferFoldersATaskIsWriting(['/lib/Show'], $debouncer, 1_000);

        self::assertSame(['/lib/Show'], $kept, 'A scan is idempotent; a skipped one leaves the library stale.');
    }

    /** Only RUNNING jobs gate. A queued one has not started writing. */
    public function testTheDeferralAsksOnlyAboutRunningMutatingJobs(): void
    {
        $this->dutyWithMutatingTasks(TaskKeys::of(CleanTrackTitles::class), TaskKeys::of(EmbedSubtitles::class));
        $this->queue->expects(self::once())
            ->method('hasActiveJobForPath')
            ->with(
                '/lib/Show',
                [TaskKeys::of(CleanTrackTitles::class), TaskKeys::of(EmbedSubtitles::class)],
                null,
                true,
            )
            ->willReturn(Result::successWithBool(false, '', LogLevel::Debug)->withCategory('test'));

        $this->deferFoldersATaskIsWriting(['/lib/Show'], new WatchDebouncer(30), 1_000);
    }

    public function testTheMutatingTaskKeyLookupIsMemoized(): void
    {
        // TaskRegistry::all() re-scans the task directory and re-reads every #[Task]
        // attribute, so asking it per due batch would be a real cost in the loop.
        $this->taskRegistry = $this->createMock(TaskRegistry::class);
        $this->taskRegistry->expects(self::once())->method('mutatingTaskKeys')->willReturn([TaskKeys::of(CleanTrackTitles::class)]);
        $this->duty = $this->makeDuty();

        $this->queue->method('hasActiveJobForPath')
            ->willReturn(Result::successWithBool(false, '', LogLevel::Debug)->withCategory('test'));

        $debouncer = new WatchDebouncer(30);
        $this->deferFoldersATaskIsWriting(['/lib/A'], $debouncer, 1_000);
        $this->deferFoldersATaskIsWriting(['/lib/B'], $debouncer, 1_100);
    }

    private function constant(string $name): int
    {
        $value = (new ReflectionClass(WatchDuty::class))->getConstant($name);
        self::assertIsInt($value, $name . ' should be an int constant.');

        return $value;
    }

    private function method(string $name): ReflectionMethod
    {
        return new ReflectionMethod(WatchDuty::class, $name);
    }

    /** @param list<string> $errors */
    private function handleErrorLines(array $errors): bool
    {
        $result = $this->method('handleErrorLines')->invoke($this->duty, $errors, new InotifyWaitProcess([]));
        self::assertIsBool($result);

        return $result;
    }

    /**
     * @param list<string> $events
     * @param list<array{path: string, title_depth: int}> $targets
     */
    private function handleEventLines(array $events, array $targets, WatchDebouncer $debouncer, int $now): void
    {
        $this->method('handleEventLines')->invoke($this->duty, $events, $targets, $debouncer, $now);
    }

    /** @param list<array{path: string, title_depth: int}> $targets */
    private function coalesceStorms(array $targets, WatchDebouncer $debouncer, int $now): void
    {
        $this->method('coalesceStorms')->invoke($this->duty, $targets, $debouncer, $now);
    }

    /** @param list<array{path: string, title_depth: int}> $targets */
    private function signature(array $targets): string
    {
        $result = $this->method('signature')->invoke($this->duty, $targets);
        self::assertIsString($result);

        return $result;
    }

    /** Point the duty's watch scope at one path, as a live tick's readTargets() would. */
    private function watch(string $path, int $titleDepth): void
    {
        $this->setDutyState('targets', [['path' => $path, 'title_depth' => $titleDepth]]);
    }

    /**
     * The folders a tick would really enqueue for these due folders. After the ones on
     * storage this machine cannot reach have been dropped.
     *
     * @param list<string> $folders
     * @return array<mixed>
     */
    private function reachableScanTargets(array $folders): array
    {
        $targets = $this->method('reachableScanTargets')->invoke($this->duty, $folders);
        self::assertIsArray($targets);

        return $targets;
    }

    /** @param list<string> $folders */
    private function fireScan(array $folders): void
    {
        $this->method('fireScan')->invoke($this->duty, $folders);
    }

    /**
     * The due folders a tick would keep after the running-task deferral, with the ones
     * it held back re-armed on $debouncer.
     *
     * @param list<string> $due
     * @return array<mixed>
     */
    private function deferFoldersATaskIsWriting(array $due, WatchDebouncer $debouncer, int $now): array
    {
        $kept = $this->method('deferFoldersATaskIsWriting')->invoke($this->duty, $due, $debouncer, $now);
        self::assertIsArray($kept);

        return $kept;
    }

    /** A duty whose registry reports these ids as file-mutating tasks. */
    private function dutyWithMutatingTasks(string ...$taskKeys): void
    {
        $this->taskRegistry = $this->createMock(TaskRegistry::class);
        $this->taskRegistry->method('mutatingTaskKeys')->willReturn(array_values($taskKeys));
        $this->duty = $this->makeDuty();
    }

    /**
     * Let the dormancy backoff elapse, as DORMANT_RECHECK_SECONDS passing does.
     *
     * Without this a test that ticks repeatedly measures the dormancy guard, not the
     * branch it means to reach.
     */
    private function expireDormancy(): void
    {
        $this->setDutyState('dormantUntil', 0);
    }

    /** Let PRESENCE_RECHECK_SECONDS elapse, so the next pass stats the targets again. */
    private function forcePresenceRecheck(): void
    {
        $this->setDutyState('presenceCheckedAt', 0);
    }

    /**
     * A capable host watching these paths at title depth 1, with no kernel limit to measure.
     *
     * @param list<string> $paths
     */
    private function watchPaths(array $paths): void
    {
        $this->libraries->method('getInotifyEnabledPaths')->willReturn(array_map(
            static fn(string $path): array => ['path' => $path, 'title_depth' => 1, 'title_folder_exceptions' => []],
            $paths,
        ));
        $this->capability->method('isSupported')->willReturn(true);
        $this->capability->method('maxUserWatches')->willReturn(null);
    }

    /** An integer property of the duty, read for the streak assertions. */
    private function dutyInt(string $property): int
    {
        $value = (new ReflectionProperty(WatchDuty::class, $property))->getValue($this->duty);
        self::assertIsInt($value);

        return $value;
    }

    /**
     * Put the duty into a state a live tick would have reached, for the cases that begin
     * partway through a run. A child that has already died, a debouncer already armed.
     */
    private function setDutyState(string $property, mixed $value): void
    {
        (new ReflectionProperty(WatchDuty::class, $property))->setValue($this->duty, $value);
    }

    /** The debouncer the duty is holding right now; fails the test when it holds none. */
    private function dutyDebouncer(): WatchDebouncer
    {
        $debouncer = (new ReflectionProperty(WatchDuty::class, 'debouncer'))->getValue($this->duty);
        self::assertInstanceOf(
            WatchDebouncer::class,
            $debouncer,
            'A duty that is not dormant must be holding a debouncer.',
        );

        return $debouncer;
    }

    /** @return list<string> */
    private function logLines(LogLevel $level, string $needle): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $message = $entry['message'];
            $text = is_string($message) ? $message : implode(' ', $message);
            if ($entry['level'] === $level && (($entry['category'] ?? '') === $needle || str_contains(str_replace('\\', '/', $text), str_replace('\\', '/', $needle)))) {
                $lines[] = $text;
            }
        }

        return $lines;
    }
    public function testTrashEventsNeverScheduleAScan(): void
    {
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CREATE|/media/TV/.trash/task/a.mkv', 'CREATE,ISDIR|/media/TV/.trash'],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );
        self::assertSame([], $debouncer->due(1000));
    }

    /**
     * A change inside a NAS recycle bin or snapshot schedules no scan, because the walk never
     * descends one. Mapped, it names `#recycle` as a title folder.
     */
    public function testAnEventInsideASystemFolderSchedulesNoScan(): void
    {
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            [
                'MOVED_TO|/media/TV/#recycle/Show/ep.mkv',
                'CREATE,ISDIR|/media/TV/@eaDir',
                'CLOSE_WRITE,CLOSE|/media/TV/Show/@eaDir/ep.mkv/SYNOVIDEO_VIDEO_SCREENSHOT.jpg',
                'DELETE,KIND_UNKNOWN|/media/TV/$RECYCLE.BIN/S-1-5-21/ep.mkv',
            ],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );
        self::assertSame([], $debouncer->due(1000));
    }

    /** The built-in names are dropped by name, and a folder of another name by the setting. */
    public function testAnEventInsideAChosenTrashOrTempFolderSchedulesNoScan(): void
    {
        $rule = AppFolderRule::of([
            AppFolder::Trash->value => new AppFolderPlace(['/media/TV/Deleted Files']),
            AppFolder::Temp->value => new AppFolderPlace(['/media/TV/Work']),
        ], ['/media/TV']);
        $this->exclusions = self::createStub(ScanExclusionPolicyFactory::class);
        $this->exclusions->method('current')->willReturn(ScanExclusionPolicy::none()->withAppFolders($rule));
        $this->duty = $this->makeDuty();
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            [
                'MOVED_TO|/media/TV/Deleted Files/task/Show/ep.mkv.trashed',
                'CREATE,ISDIR|/media/TV/Work',
                'CLOSE_WRITE,CLOSE|/media/TV/Work/ep.a1b2c3d4.mkv',
                'CLOSE_WRITE,CLOSE|/media/TV/Show/ep.mkv',
            ],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );
        self::assertSame(['/media/TV/Show'], $debouncer->due(1000));
    }

    /** A title whose name starts with a dot is scanned when it changes, as the walk indexes it. */
    public function testAnEventInADotNamedTitleSchedulesItsScan(): void
    {
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(
            ['CLOSE_WRITE,CLOSE|/media/TV/.hack SIGN/Season 01/ep.mkv'],
            [['path' => '/media/TV', 'title_depth' => 1]],
            $debouncer,
            1000,
        );
        self::assertSame(['/media/TV/.hack SIGN'], $debouncer->due(1000));
    }

    /**
     * The inotify child runs on past an hour of events, because it watches new folders itself
     * and a restart would watch nothing while its watches are set up again.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheInotifyChildIsNotRestartedAfterAnHourOfEvents(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-periodic');
        $this->watchPaths([$root]);
        InotifyProcessBoundary::$events = 'CREATE|' . $root . "/Title/a.mkv
";

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            InotifyProcessBoundary::$events = 'CREATE|' . $root . "/Title/b.mkv
";
            $this->setDutyState('lastReExecAt', (hrtime(true) / 1_000_000_000) - 3601);
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands);
            self::assertSame(0, InotifyProcessBoundary::$stops);
        } finally {
            $this->duty->shutdown();
        }
        self::assertSame(1, InotifyProcessBoundary::$stops);
    }

    /** A restart for a remounted folder that fails to start keeps the pending scans and backs off. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFailedRestartKeepsPendingFoldersAndBacksOff(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $root = $this->createTemporaryDirectory('watch-periodic-failure');
        $this->watchPaths([$root]);
        InotifyProcessBoundary::$events = 'CREATE|' . $root . "/Title/a.mkv
";

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $pending = $this->dutyDebouncer();
            InotifyProcessBoundary::$openFails = true;
            $this->setDutyState('targetDeviceChanged', true);

            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame(1, InotifyProcessBoundary::$stops);
            self::assertSame($pending, $this->dutyDebouncer());
            self::assertSame([$root . '/Title'], $pending->pendingUnder($root));
            self::assertSame(1, $this->dutyInt('consecutiveChildFailures'));
            self::assertGreaterThan(0, $this->duty->secondsUntilNextTick());
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A burst at the storm threshold retains individual pending title scans. */
    public function testStormThresholdLeavesTheExactBoundaryPending(): void
    {
        $debouncer = new WatchDebouncer(5);
        $folders = [];
        for ($index = 0; $index < SettingsRegistry::WATCHER_STORM_THRESHOLD; $index++) {
            $folder = '/media/Movies/Title' . $index;
            $folders[] = $folder;
            $debouncer->touch($folder, 100);
        }
        $this->method('coalesceStorms')->invoke($this->duty, [['path' => '/media/Movies', 'title_depth' => 1]], $debouncer, 100);
        self::assertSame($folders, $debouncer->pendingUnder('/media/Movies'));
    }

    // A watched folder whose share does not answer

    /**
     * A folder whose share does not answer leaves the scope with one notice, and the duty
     * never asks about it from its own process. The poller keeps its one question open, so
     * later checks start no second child, and nothing about it becomes an Events row.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASilentTargetIsLeftOutWithOneNoticeAndOneQuestion(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-present');
        $silent = $this->createTemporaryDirectory('watch-silent-share') . '/gone';
        $this->poller->hold($silent);
        $this->watchPaths([$present, $silent]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands, 'An unchanged scope must not respawn the child.');
            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));
            self::assertSame(1, $this->poller->opened[$silent], 'one question for as long as the folder is silent');
            $presenceChecks = array_filter(
                $this->poller->calls,
                static fn(array $call): bool => $call['wait'] === SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
            );
            self::assertCount(3, $presenceChecks);
            foreach ($this->poller->calls as $call) {
                self::assertContains($call['wait'], [SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS, 0.0], 'a pass never waits on a question already open');
            }
            $notices = $this->logLines(LogLevel::Notice, $silent);
            self::assertCount(1, $notices);
            self::assertStringContainsString('has not answered for 3 s', $notices[0]);
            self::assertSame([], $this->logLines(LogLevel::Warning, $silent), 'the folder does not exist, but nobody asked it');
            self::assertSame(0, $this->duty->secondsUntilNextTick(), 'The answering folder keeps the duty active.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A silent folder that answers rejoins the scope on the next pass with one notice, without
     * waiting out the presence cadence, and is then checked as usual. The files a waiting task
     * or another program writes arrive right after the share answers.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASilentTargetThatAnswersRejoinsTheScopeOnTheNextPass(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-steady');
        $returning = $this->createTemporaryDirectory('watch-returning-share');
        $this->poller->hold($returning);
        $this->watchPaths([$present, $returning]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands, 'a folder still silent changes nothing');

            $this->poller->release($returning);
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$present, $returning], array_slice(InotifyProcessBoundary::$commands[1], -2));
            self::assertCount(1, $this->logLines(LogLevel::Notice, $returning . ' answers again'));
            self::assertCount(1, $this->logLines(LogLevel::Notice, 'has not answered'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A folder found missing before its share went silent keeps that verdict while silent, so
     * answering in the same state is not a second warning.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAMissingTargetThatGoesSilentAndAnswersIsNotWarnedAgain(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-steady');
        $missing = $this->createTemporaryDirectory('watch-flapping') . '/gone';
        $this->watchPaths([$present, $missing]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->poller->hold($missing);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->poller->release($missing);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, $this->logLines(LogLevel::Warning, $missing));
            self::assertCount(1, InotifyProcessBoundary::$commands);
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * Every folder silent spawns nothing and stands down, as every folder missing does, but for
     * a few seconds rather than the presence cadence, so the share answering is seen at once.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryTargetSilentSpawnsNothingAndStandsDownBriefly(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $silent = $this->createTemporaryDirectory('watch-all-silent');
        $this->poller->hold($silent);
        $this->watchPaths([$silent]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertSame([], InotifyProcessBoundary::$commands);
            self::assertGreaterThan(0, $this->duty->secondsUntilNextTick());
            self::assertLessThanOrEqual(5, $this->duty->secondsUntilNextTick());
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A due folder whose watched root does not answer is held back rather than checked from
     * this process, and fires once the root answers.
     */
    public function testADueFolderOnASilentShareWaitsAndFiresOnceItAnswers(): void
    {
        $root = $this->makeTree(1);
        $folder = $root . '/title-0';
        $this->setDutyState('targets', [['path' => $root, 'title_depth' => 1]]);
        $this->owed->method('addAutomaticFolders')->willReturn(Result::successWithInt(0));
        $launched = [];
        $this->tasks->method('launch')->willReturnCallback(function (array $payload) use (&$launched): Result {
            $launched[] = $payload['target_paths'] ?? null;

            return Result::successWithInt(42, 'queued');
        });
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($folder, 1000);

        $this->poller->hold($root);
        $this->invoke('fireDueScans', [$debouncer, 1000]);
        $this->invoke('fireDueScans', [$debouncer, 1001]);

        self::assertSame([], $launched);
        self::assertSame([$folder], $debouncer->pendingUnder($root), 'the folder is kept, not dropped');

        $this->poller->release($root);
        $this->invoke('fireDueScans', [$debouncer, 1002]);

        self::assertSame([[$folder]], $launched);
        self::assertSame(1, $this->poller->opened[$root], 'one question while the root was silent');
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function waysAFolderComesBack(): iterable
    {
        yield 'it exists again' => ['missingPaths', true];
        yield 'Tabularr can read it again' => ['unreadablePaths', true];
        yield 'another filesystem is mounted on it' => ['targetDevices', -1];
    }

    /** A watched folder that comes back queues one watch scan of itself, because a change made while it was away raised no event. */
    #[DataProvider('waysAFolderComesBack')]
    public function testAFolderThatComesBackQueuesOneWatchScanOfIt(string $state, mixed $before): void
    {
        $root = $this->makeTree(1);
        $steady = $this->makeTree(1);
        $targets = [['path' => $root, 'title_depth' => 1], ['path' => $steady, 'title_depth' => 1]];
        $this->setDutyState('targets', $targets);
        $this->invoke('recheckPresence', [$targets, []]);
        $this->setDutyState($state, [$root => $before]);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);

        $this->invoke('recheckPresence', [$targets, []]);
        $this->invoke('scanWhatCameBack', [$debouncer, 1000]);
        $this->invoke('fireDueScans', [$debouncer, 1000]);
        $this->invoke('recheckPresence', [$targets, []]);
        $this->invoke('scanWhatCameBack', [$debouncer, 1001]);
        $this->invoke('fireDueScans', [$debouncer, 1001]);

        self::assertSame([[$root]], $launched, 'One scan of the folder that came back, and none of the steady one.');
    }

    /** A watch scan names the files its events named, which it reads the edge hash of. */
    public function testAWatchScanNamesTheFilesItsEventsNamed(): void
    {
        $root = $this->makeTree(1);
        $folder = $root . '/title-0';
        file_put_contents($folder . '/episode.mkv', 'bytes');
        $targets = [['path' => $root, 'title_depth' => 1]];
        $this->setDutyState('targets', $targets);
        $this->owed->method('addAutomaticFolders')->willReturn(Result::successWithInt(0));
        $payloads = [];
        $this->tasks->method('launch')->willReturnCallback(static function (array $payload) use (&$payloads): Result {
            $payloads[] = $payload;

            return Result::successWithInt(42, 'queued');
        });
        $debouncer = new WatchDebouncer(0);

        $this->invoke('handleEventLines', [['CLOSE_WRITE,CLOSE|' . $folder . '/episode.mkv'], $targets, $debouncer, 1000.0]);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertCount(1, $payloads);
        self::assertSame([$folder], $payloads[0]['target_paths']);
        self::assertSame([$folder . '/episode.mkv'], $payloads[0][TaskHandler::WATCHED_FILES_INPUT]);
    }

    /**
     * A due folder whose root's child did not start is held back as a silent one is, rather
     * than checked from this process, and fires once the root answers.
     */
    public function testADueFolderWhoseRootsChildDidNotStartWaitsAndFiresOnceItAnswers(): void
    {
        $root = $this->makeTree(1);
        $folder = $root . '/title-0';
        $this->setDutyState('targets', [['path' => $root, 'title_depth' => 1]]);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($folder, 1000);

        $this->poller->leaveUnstarted($root);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame([], $launched);
        self::assertSame([$folder], $debouncer->pendingUnder($root), 'the folder is kept, not dropped');
        self::assertSame([], $this->logLines(LogLevel::Notice, $root), 'a slow start blames no folder');

        $this->poller->release($root);
        $this->invoke('fireDueScans', [$debouncer, 1001]);

        self::assertSame([[$folder]], $launched);
    }

    /**
     * A silent target whose next child does not start stays out of the scope with no second
     * notice and no "answers again", because a slow start says nothing about it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASilentTargetWhoseChildDidNotStartStaysOutWithoutANewNotice(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-steady');
        $silent = $this->createTemporaryDirectory('watch-slow-start-share');
        $this->poller->hold($silent);
        $this->watchPaths([$present, $silent]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->poller->release($silent);
            $this->poller->leaveUnstarted($silent);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands, 'the scope does not change on a slow start');
            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));
            self::assertCount(1, $this->logLines(LogLevel::Notice, $silent));
            self::assertSame([], $this->logLines(LogLevel::Notice, 'answers again'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A folder whose question ends only after the pass that asked stopped waiting stays as the
     * last check knew it until a question answers in time, because the late end may be a stat
     * that failed after 10.24 s on a share a Linux CIFS client has marked down, and a stat of it
     * in the runner would wait as long again.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFolderThatAnswersOnlyLateIsNotStatedUntilItAnswersInTime(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-steady');
        $late = $this->createTemporaryDirectory('watch-late-share');
        $this->poller->hold($late);
        $this->watchPaths([$present, $late]);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->poller->answerLate($late);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands, 'a late answer does not add the folder');
            self::assertSame([], $this->logLines(LogLevel::Notice, 'answers again'));

            $this->poller->release($late);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands, 'an answer in time adds it');
            self::assertSame([$present, $late], array_slice(InotifyProcessBoundary::$commands[1], -2));
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A due folder under a watched root is never asked about itself, because a question open
     * on such a folder of a silent share held the root's `CloseHandle` until the share answered.
     */
    public function testADueFolderUnderAWatchedRootAsksAboutTheRootAlone(): void
    {
        $root = $this->makeTree(1);
        $folder = $root . '/title-0';
        $this->setDutyState('targets', [['path' => $root, 'title_depth' => 1]]);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($folder, 1000);

        $this->poller->hold($folder);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame([['paths' => [$root], 'wait' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $this->poller->calls);
        self::assertArrayNotHasKey($folder, $this->poller->opened, 'no question about the folder under the root');
        self::assertSame([[$folder]], $launched, 'the root answered, so the folder fires');
    }

    /**
     * A due folder whose root left the watched set, as a silent share root does, is asked
     * about itself, because no watched root's handle can wait on its question.
     */
    public function testADueFolderWhoseRootIsNoLongerWatchedAsksAboutItself(): void
    {
        $root = $this->makeTree(1);
        $folder = $root . '/title-0';
        $this->setDutyState('targets', []);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($folder, 1000);

        $this->poller->hold($folder);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame([['paths' => [$folder], 'wait' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $this->poller->calls);
        self::assertSame([], $launched);
        self::assertCount(1, $this->logLines(LogLevel::Debug, $folder . ' does not answer, so its scan waits until it does.'));
    }

    /** Shutting the duty down ends the questions still open about its folders. */
    public function testShutdownEndsTheOpenQuestions(): void
    {
        $this->duty->shutdown();

        self::assertSame(1, $this->poller->closes);
    }

    // The look that follows a watch scan

    /**
     * A file still growing after its watch scan is looked at again, and the folder scans again
     * once a look finds it stopped. That second scan is the one that stores the full size on a
     * share that never reports the write's close.
     */
    public function testAFileThatGrowsAfterItsScanIsScannedAgainOnceItStops(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-growing');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);

        $this->invoke('fireDueScans', [$debouncer, 1000]);
        file_put_contents($file, str_repeat('x', 2048), FILE_APPEND);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        self::assertSame([[$folder]], $launched, 'a look that sees a change looks again');
        self::assertCount(1, $this->logLines(LogLevel::Debug, 'changed since the last look'));

        $this->invoke('fireDueScans', [$debouncer, 1030]);
        self::assertSame([[$folder], [$folder]], $launched);
        self::assertCount(1, $this->logLines(LogLevel::Debug, 'stopped changing'));

        $this->invoke('fireDueScans', [$debouncer, 1045]);
        $this->invoke('fireDueScans', [$debouncer, 1200]);
        self::assertCount(2, $launched, 'the rescan looks find nothing changed and scan nothing');
    }

    /**
     * A write that pauses past the rescan's first looks and then resumes is seen by a tail look,
     * and the folder scans again once it stops. This is the write through Samba that pauses
     * longer than two look gaps.
     */
    public function testAFileThatStaysStillThroughTwoTailLooksAndThenGrowsIsRescannedAfterItStops(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-tail-resumes');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);
        file_put_contents($file, 'more', FILE_APPEND);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        $this->invoke('fireDueScans', [$debouncer, 1030]);
        self::assertCount(2, $launched, 'the settle rescan');

        $this->invoke('fireDueScans', [$debouncer, 1045]);
        $this->invoke('fireDueScans', [$debouncer, 1075]);
        self::assertCount(2, $launched, 'two tail looks that find the file still');

        file_put_contents($file, 'resumed', FILE_APPEND);
        $this->invoke('fireDueScans', [$debouncer, 1134]);
        self::assertCount(1, $this->logLines(LogLevel::Debug, 'changed since the last look'), 'the third tail look waits 60 s');
        $this->invoke('fireDueScans', [$debouncer, 1135]);
        self::assertCount(2, $this->logLines(LogLevel::Debug, 'changed since the last look'));
        $this->invoke('fireDueScans', [$debouncer, 1150]);

        self::assertSame([[$folder], [$folder], [$folder]], $launched);
        self::assertCount(2, $this->logLines(LogLevel::Debug, 'stopped changing'));
    }

    /** A rescan's files that stay still through the tail end the check with one debug line. */
    public function testAFileThatStaysStillThroughTheTailEndsTheCheckWithOneLine(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-tail-still');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);
        file_put_contents($file, 'more', FILE_APPEND);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        $this->invoke('fireDueScans', [$debouncer, 1030]);

        foreach ([1045, 1075, 1135, 1255] as $now) {
            $this->invoke('fireDueScans', [$debouncer, $now]);
        }
        self::assertSame([], $this->logLines(LogLevel::Debug, 'stayed unchanged after their rescan'));
        $this->invoke('fireDueScans', [$debouncer, 1495]);
        $asked = count($this->poller->calls);
        $this->invoke('fireDueScans', [$debouncer, 9000]);

        self::assertSame([[$folder], [$folder]], $launched);
        self::assertSame(
            ['The files under ' . PathNormalizer::forDisplay($folder) . ' stayed unchanged after their rescan, so the watcher stops looking at them.'],
            $this->logLines(LogLevel::Debug, 'stayed unchanged after their rescan'),
        );
        self::assertSame($asked, count($this->poller->calls), 'an ended tail asks the poller nothing more');
    }

    /**
     * Windows reports a folder as modified over a share when a scan opens it after a file was
     * added inside, and a share line carries no kind. A folder an event already named a file under
     * is a folder, so that line starts no second scan, as a modified folder on a local disk does
     * not, while a file added to the folder later still starts its own.
     */
    public function testANewFolderWithItsFileOnAShareStartsOneScan(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-share-new-folder');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $targets = [['path' => $root, 'title_depth' => 1]];
        $this->handleEventLines(['CREATE,KIND_UNKNOWN|' . $folder, 'CREATE,KIND_UNKNOWN|' . $file, 'CLOSE_WRITE,KIND_UNKNOWN|' . $file], $targets, $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        $this->handleEventLines(['CLOSE_WRITE,KIND_UNKNOWN|' . $folder], $targets, $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1001]);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        self::assertSame([[$folder]], $launched, 'the folder modified by the scan opening it is not scanned again');

        $later = $folder . '/episode.en.srt';
        file_put_contents($later, 'subtitle');
        $this->handleEventLines(['CREATE,KIND_UNKNOWN|' . $later, 'CLOSE_WRITE,KIND_UNKNOWN|' . $later], $targets, $debouncer, 1060);
        $this->invoke('fireDueScans', [$debouncer, 1060]);
        self::assertSame([[$folder], [$folder]], $launched, 'a file added a minute later starts its own scan');
    }

    /** A season folder modified after a new episode in it is a folder too, so it starts no second scan. */
    public function testASeasonFolderModifiedAfterANewEpisodeOnAShareStartsNoSecondScan(): void
    {
        $root = $this->createTemporaryDirectory('watch-share-new-episode');
        $season = $root . '/Show/Season 01';
        mkdir($season, 0777, true);
        $file = $season . '/Show - S01E02.mkv';
        file_put_contents($file, str_repeat('x', 1024));
        $this->watch($root, 1);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $targets = [['path' => $root, 'title_depth' => 1]];
        $this->handleEventLines(['CREATE,KIND_UNKNOWN|' . $file, 'CLOSE_WRITE,KIND_UNKNOWN|' . $file], $targets, $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        $this->handleEventLines(['CLOSE_WRITE,KIND_UNKNOWN|' . $season], $targets, $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1001]);

        self::assertSame([[$root . '/Show']], $launched);
    }

    /**
     * A modified line of unknown kind that no event showed to be a folder still scans, because it
     * may name a film file straight in the library folder.
     */
    public function testAModifiedLineOfUnknownKindNoEventShowedToBeAFolderStillScans(): void
    {
        $root = $this->createTemporaryDirectory('watch-share-loose-file');
        $film = $root . '/Film (2001).mkv';
        file_put_contents($film, 'film');
        $this->watch($root, 1);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CLOSE_WRITE,KIND_UNKNOWN|' . $film], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertCount(1, $launched);
    }

    /** A file that is whole when its scan is queued costs one look and nothing more. */
    public function testAFileThatDoesNotChangeEndsItsCheckAtTheFirstLook(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-still');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);

        $this->invoke('fireDueScans', [$debouncer, 1000]);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        $asked = count($this->poller->calls);
        $this->invoke('fireDueScans', [$debouncer, 1030]);
        $this->invoke('fireDueScans', [$debouncer, 1200]);

        self::assertSame([[$folder]], $launched);
        self::assertSame($asked, count($this->poller->calls), 'an ended check asks the poller nothing more');
        self::assertSame([], $this->logLines(LogLevel::Debug, 'changed since the last look'));
    }

    /** A folder absorbed into a queued watch scan is checked as one that launched. */
    public function testAFolderAbsorbedIntoAQueuedScanIsCheckedToo(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-absorbed');
        $absorbed = 0;
        $this->owed->method('addAutomaticFolders')->willReturnCallback(static function () use (&$absorbed): Result {
            $absorbed++;

            return Result::successWithInt(77);
        });
        $this->tasks->expects(self::never())->method('launch');
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);

        $this->invoke('fireDueScans', [$debouncer, 1000]);
        file_put_contents($file, 'more', FILE_APPEND);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        $this->invoke('fireDueScans', [$debouncer, 1030]);

        self::assertSame(2, $absorbed);
    }

    /** A scan that failed to launch reads nothing, because no scan follows for the look to correct. */
    public function testAFolderWhoseLaunchFailedIsNotChecked(): void
    {
        [$root, , $file] = $this->watchedFile('watch-settle-failed');
        $this->owed->method('addAutomaticFolders')->willReturn(Result::successWithInt(0));
        $this->tasks->method('launch')->willReturn(Result::databaseFailure('queue table is gone'));
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);

        $this->invoke('fireDueScans', [$debouncer, 1000]);
        $asked = count($this->poller->calls);
        $this->invoke('fireDueScans', [$debouncer, 1015]);

        self::assertSame($asked, count($this->poller->calls), 'no check, so nothing to ask about');
    }

    /**
     * A look whose watched root does not answer reads nothing from the runner, keeps the values
     * recorded before it, and comes back one gap later. The rescan therefore waits for two looks
     * after the root answers, where a look that read the silent share would have fired a gap
     * sooner.
     */
    public function testALookUnderASilentRootReadsNothingAndWaitsForIt(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-silent');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        file_put_contents($file, 'more', FILE_APPEND);
        $this->poller->hold($root);
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        self::assertCount(1, $this->logLines(LogLevel::Debug, $folder . ' does not answer, so the look at its files waits'));
        self::assertSame(
            ['paths' => [$root], 'wait' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS],
            end($this->poller->calls),
            'one question, about the root and never the folder under it',
        );

        // The question that was open answers only after the pass that asked stopped waiting,
        // which may be a stat that failed after a long wait, so the look waits once more.
        $this->poller->release($root);
        $this->invoke('fireDueScans', [$debouncer, 1030]);
        self::assertCount(2, $this->logLines(LogLevel::Debug, $folder . ' '));
        $this->invoke('fireDueScans', [$debouncer, 1045]);
        self::assertCount(1, $launched, 'the first look after an answer in time sees the change');
        $this->invoke('fireDueScans', [$debouncer, 1060]);
        self::assertSame([[$folder], [$folder]], $launched);
    }

    /**
     * A read slower than the patience stops the folder's list at that path. The look keeps the
     * values recorded before it and comes back one gap later, so the change in the path it did
     * not read is seen a look later than an unstopped look would see it.
     */
    public function testAReadSlowerThanThePatienceStopsTheFolderList(): void
    {
        // Each reading moves the clock by the next step, so a step between two readings makes
        // the read between them slow.
        $clock = new class implements MonotonicClock {
            /** @var list<float> */
            public array $steps = [];

            private float $now = 1_000.0;

            #[\Override]
            public function now(): float
            {
                $this->now += array_shift($this->steps) ?? 0.0;

                return $this->now;
            }
        };
        $this->duty = $this->makeDuty(clock: $clock);
        [$root, $folder, $first] = $this->watchedFile('watch-settle-slow');
        $second = $folder . '/episode-2.mkv';
        file_put_contents($second, 'abc');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $first, 'CREATE|' . $second], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        file_put_contents($second, 'more', FILE_APPEND);
        $clock->steps = [0.0, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS + 1];
        $this->invoke('fireDueScans', [$debouncer, 1015]);
        self::assertCount(1, $this->logLines(LogLevel::Debug, 'Reading ' . $first . ' took longer than'));

        $this->invoke('fireDueScans', [$debouncer, 1030]);
        self::assertCount(1, $launched, 'the stopped look neither ended the check nor fired a scan');
        $this->invoke('fireDueScans', [$debouncer, 1045]);
        self::assertSame([[$folder], [$folder]], $launched);
    }

    /**
     * A folder whose root left the watched set, as a silent share root does, is asked about
     * itself, because no watched root's handle can wait on its question.
     */
    public function testALookWhoseRootIsNoLongerWatchedAsksAboutTheFolder(): void
    {
        [$root, $folder, $file] = $this->watchedFile('watch-settle-unwatched-root');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->invoke('fireDueScans', [$debouncer, 1000]);

        $this->setDutyState('targets', []);
        $this->poller->hold($folder);
        $this->invoke('fireDueScans', [$debouncer, 1015]);

        self::assertSame(['paths' => [$folder], 'wait' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS], end($this->poller->calls));
        self::assertCount(1, $this->logLines(LogLevel::Debug, $folder . ' does not answer, so the look at its files waits'));
    }

    /**
     * A look opens each file, and a file that refuses the open is read with `stat()`, so a
     * local copy that denies read sharing is still checked. Windows denies the read through an
     * ACL and other hosts through the mode bits.
     */
    public function testAFileThatRefusesTheOpenIsReadWithStat(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root bypasses the mode bits this test depends on');
        }
        [$root, $folder, $file] = $this->watchedFile('watch-settle-refused');
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $this->handleEventLines(['CREATE|' . $file], [['path' => $root, 'title_depth' => 1]], $debouncer, 1000);
        $this->denyReading($file);
        try {
            self::assertFalse(@fopen($file, 'rb'), 'the file refuses a read open');

            $this->invoke('fireDueScans', [$debouncer, 1000]);
            file_put_contents($file, 'more', FILE_APPEND);
            $this->invoke('fireDueScans', [$debouncer, 1015]);
            $this->invoke('fireDueScans', [$debouncer, 1030]);
        } finally {
            $this->allowReading($file);
        }

        self::assertSame([[$folder], [$folder]], $launched, 'stat saw the file grow, so it scanned again');
    }

    /** Refuses this account a read open of the file, while its size stays readable. */
    private function denyReading(string $file): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->icacls($file, '/deny', getenv('USERNAME') . ':(RD)');

            return;
        }
        chmod($file, 0200);
    }

    private function allowReading(string $file): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->icacls($file, '/remove:d', (string) getenv('USERNAME'));

            return;
        }
        chmod($file, 0644);
    }

    private function icacls(string $path, string $verb, string $argument): void
    {
        $process = proc_open(['icacls', str_replace('/', '\\', $path), $verb, $argument], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'icacls ' . $verb . ' failed: ' . $output);
    }

    /**
     * A watched root with one title folder holding one file, scoped on the duty.
     *
     * @return array{string, string, string} the root, the folder and the file
     */
    private function watchedFile(string $name): array
    {
        $root = $this->createTemporaryDirectory($name);
        $folder = $root . '/Show';
        mkdir($folder);
        $file = $folder . '/episode.mkv';
        file_put_contents($file, str_repeat('x', 1024));
        $this->watch($root, 1);

        return [$root, $folder, $file];
    }

    /**
     * Launches that queue, each job's target paths appended to `$launched`, with no queued scan
     * to absorb into.
     *
     * @param list<mixed> $launched
     */
    private function recordLaunches(array &$launched): void
    {
        $this->owed->method('addAutomaticFolders')->willReturn(Result::successWithInt(0));
        $this->tasks->method('launch')->willReturnCallback(static function (array $payload) use (&$launched): Result {
            $launched[] = $payload['target_paths'] ?? null;

            return Result::successWithInt(42, 'queued');
        });
    }

    /** A changed title folder exception restarts the child as a changed depth does. */
    public function testTheSignatureChangesWhenOnlyATitleFolderExceptionChanges(): void
    {
        $none = [['path' => '/media/TV', 'title_depth' => 1]];
        $kids = [['path' => '/media/TV', 'title_depth' => 1, 'title_folder_exceptions' => [new TitleFolderException('Kids', 1)]]];
        $deeper = [['path' => '/media/TV', 'title_depth' => 1, 'title_folder_exceptions' => [new TitleFolderException('Kids', 2)]]];

        self::assertSame($this->signature($none), $this->signature([['path' => '/media/TV', 'title_depth' => 1, 'title_folder_exceptions' => []]]));
        self::assertNotSame($this->signature($none), $this->signature($kids));
        self::assertNotSame($this->signature($kids), $this->signature($deeper));
    }

    // Linked folders

    /**
     * A recorded link under a watched path reaches the backend as a root of its own, and the
     * mapper keeps the configured path alone, so an event below the link maps through it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALinkRootReachesTheBackendAndNotTheMapper(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $library = $this->createTemporaryDirectory('watch-linked-library');
        $link = $library . '/Linked Show (2020)';
        mkdir($link);
        $this->watchPaths([$library]);
        $this->duty = $this->makeDuty(links: self::recordedLinks([$link]));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(1, InotifyProcessBoundary::$commands);
            self::assertSame([$library, $link], array_slice(InotifyProcessBoundary::$commands[0], -2));
            self::assertSame(
                [['path' => $library, 'title_depth' => 1, 'title_folder_exceptions' => []]],
                (new ReflectionProperty(WatchDuty::class, 'targets'))->getValue($this->duty),
            );
            self::assertSame('Watching 1 path and 1 linked folder: ' . $library . ', ' . $link, $this->lastScopeLine());

            $debouncer = new WatchDebouncer(0);
            $this->handleEventLines(['CREATE|' . $link . '/Season 1/episode.mkv'], [['path' => $library, 'title_depth' => 1]], $debouncer, 1000);
            self::assertSame([$link], $debouncer->due(1000));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A link a scan records after the backend started restarts it with the link, once. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testANewRecordedLinkRestartsTheBackendWithIt(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $library = $this->createTemporaryDirectory('watch-new-link');
        $link = $library . '/Linked Show (2020)';
        mkdir($link);
        $this->watchPaths([$library]);
        $links = self::createStub(FollowedLinkRecord::class);
        $links->method('linksUnder')->willReturnOnConsecutiveCalls(
            Result::successWithArray([]),
            Result::successWithArray([$link]),
            Result::successWithArray([$link]),
        );
        $this->duty = $this->makeDuty(links: $links);

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands, 'The record is re-read on the presence cadence, not every pass.');

            $this->setDutyState('linksReadAt', 0.0);
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->setDutyState('linksReadAt', 0.0);
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands, 'One restart per new link, not one per read.');
            self::assertSame([$library, $link], array_slice(InotifyProcessBoundary::$commands[1], -2));
            self::assertCount(1, $this->logLines(LogLevel::Verbose, 'The watched folders changed'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** The scope count walks each linked folder beside the watched paths. */
    public function testTheScopeCountIncludesALinkRoot(): void
    {
        $library = $this->createTemporaryDirectory('watch-count-link');
        $link = $library . '/Linked Show (2020)';
        mkdir($link);
        $this->watchPaths([$library]);
        $this->capability = $this->createMock(WatcherCapability::class);
        $this->capability->method('isSupported')->willReturn(true);
        $this->capability->method('maxUserWatches')->willReturn(1000);
        $counter = $this->createMock(WatchScopeCounter::class);
        $counter->expects(self::once())->method('count')->with([$library, $link], 1001)
            ->willReturn(new \App\Library\Watch\WatchScopeCount(2, true));
        $backend = $this->createMock(WatchBackend::class);
        $backend->method('name')->willReturn('test-watcher');
        $backend->method('hasWatchLimit')->willReturn(true);
        $backend->method('isRunning')->willReturn(true);
        $backend->method('start')->willReturn(Result::success());
        $backend->method('readLines')->willReturn(['events' => [], 'errors' => []]);
        $factory = $this->createMock(WatchBackendFactory::class);
        $factory->method('limitsWatches')->willReturn(true);
        $factory->expects(self::once())->method('forPaths')->with([$library, $link])->willReturn($backend);
        $this->duty = $this->makeDuty(factory: $factory, counter: $counter, links: self::recordedLinks([$link]));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame(
                'Watching 1 path and 1 linked folder, ~2 folders (limit 1000): ' . $library . ', ' . $link,
                $this->lastScopeLine(),
            );
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A link whose target is gone leaves the backend's roots with one notice and no warning,
     * because inotifywait exits at start on such a root and the Windows backend fails its
     * open. It rejoins when the target opens, with no scan.
     */
    #[DataProvider('directoryLinkKinds')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALinkWhoseTargetIsGoneLeavesTheScopeAndRejoinsWhenItOpens(string $kind): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $library = $this->createTemporaryDirectory('watch-dangling-library');
        $target = $this->createTemporaryDirectory('watch-dangling-target') . '/Show (2020)';
        mkdir($target);
        $link = $library . '/Linked Show (2020)';
        $this->createDirectoryLink($kind, $target, $link);
        $this->watchPaths([$library]);
        $this->duty = $this->makeDuty(links: self::recordedLinks([$link]));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertSame([$library, $link], array_slice(InotifyProcessBoundary::$commands[0], -2));

            rmdir($target);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands);
            self::assertSame([$library], array_slice(InotifyProcessBoundary::$commands[1], -1));
            self::assertCount(1, $this->logLines(LogLevel::Notice, 'Not watching the linked folder ' . $link));
            self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'The scan that meets the link warns, not the watcher.');

            mkdir($target);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(3, InotifyProcessBoundary::$commands);
            self::assertSame([$library, $link], array_slice(InotifyProcessBoundary::$commands[2], -2));
            self::assertCount(1, $this->logLines(LogLevel::Info, $link . ' exists again'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * A link that leads to another folder than at the last check restarts the backend,
     * because its open watch stays on the folder it opened. Neither backend reports a target
     * deleted and made again inside one presence window.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALinkThatLeadsToAnotherFolderRestartsTheBackend(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $library = $this->createTemporaryDirectory('watch-relinked-library');
        $link = $library . '/Linked Show (2020)';
        mkdir($link);
        $this->watchPaths([$library]);
        $this->duty = $this->makeDuty(links: self::recordedLinks([$link]));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertCount(1, InotifyProcessBoundary::$commands, 'The same folder is no reason to restart.');

            $this->setDutyState('linkRootIdentities', [$link => '-1:-1']);
            $this->forcePresenceRecheck();
            self::assertTrue($this->duty->tick()->isSuccess());
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertCount(2, InotifyProcessBoundary::$commands, 'One restart per change, not one per pass.');
            self::assertSame([$library, $link], array_slice(InotifyProcessBoundary::$commands[1], -2));
            self::assertCount(1, $this->logLines(LogLevel::Info, 'leads to another folder'));
        } finally {
            $this->duty->shutdown();
        }
    }

    /** A link under a watched path that is gone is never handed to the backend. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALinkUnderAMissingWatchedPathIsLeftOutWithIt(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Watch/InotifyProcessBoundary.php';
        $present = $this->createTemporaryDirectory('watch-link-present');
        $missing = $this->createTemporaryDirectory('watch-link-missing') . '/gone';
        $this->watchPaths([$present, $missing]);
        $this->duty = $this->makeDuty(links: self::recordedLinks([$missing . '/Linked Show (2020)']));

        try {
            self::assertTrue($this->duty->tick()->isSuccess());

            self::assertSame([$present], array_slice(InotifyProcessBoundary::$commands[0], -1));
            self::assertCount(1, $this->logLines(LogLevel::Warning, $missing), 'The watched path warns, the link below it does not.');
        } finally {
            $this->duty->shutdown();
        }
    }

    /**
     * The Windows backend names an overflow on a linked folder by the link, which is no
     * watched path, so the folder the link maps to is scanned rather than nothing.
     */
    public function testAnOverflowOnALinkRootScansTheFolderItMapsTo(): void
    {
        $targets = [['path' => '/media/TV', 'title_depth' => 1]];
        $this->setDutyState('linkRoots', ['/media/TV/Linked Show (2020)', '/media/TV/Other/Season 1']);
        $debouncer = new WatchDebouncer(0);

        $this->handleEventLines(['OVERFLOW|/media/TV/Linked Show (2020)', 'OVERFLOW|/media/TV/Other/Season 1'], $targets, $debouncer, 1000);

        self::assertSame(['/media/TV/Linked Show (2020)', '/media/TV/Other'], $debouncer->due(1000));
        self::assertSame([], $debouncer->pendingUnder('/media/TV/Unlinked'), 'The library itself is not scanned.');
    }

    /**
     * A due folder below a linked folder asks the poller about the link, whose target can sit
     * on another share than its library.
     */
    public function testADueFolderBelowALinkAsksAboutTheLink(): void
    {
        $root = $this->makeTree(1);
        $link = $root . '/title-0';
        $folder = $link . '/season';
        mkdir($folder);
        $this->setDutyState('targets', [['path' => $root, 'title_depth' => 2]]);
        $this->setDutyState('linkRoots', [$link]);
        $launched = [];
        $this->recordLaunches($launched);
        $debouncer = new WatchDebouncer(0);
        $debouncer->touch($folder, 1000);

        $this->invoke('fireDueScans', [$debouncer, 1000]);

        self::assertSame([['paths' => [$link], 'wait' => SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS]], $this->poller->calls);
        self::assertSame([[$folder]], $launched);
    }

    /** @param list<string> $links */
    private static function recordedLinks(array $links): FollowedLinkRecord
    {
        $record = self::createStub(FollowedLinkRecord::class);
        $record->method('linksUnder')->willReturn(Result::successWithArray($links));

        return $record;
    }
}
