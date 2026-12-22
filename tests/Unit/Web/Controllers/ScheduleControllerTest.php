<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Automatic\AutomaticValue;
use App\Config\Config;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Scheduling\AutomaticScheduleInterval;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduledTaskLauncher;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\TitleTagSyncScheduleSkips;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Controllers\ScheduleController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;

/**
 * Settings to Schedules mutations. The load-bearing rules pinned here: every mutation
 * is CSRF-gated and re-renders the list partial (never a raw error), a system
 * schedule only exposes cadence + enabled (name/task/presets are immutable), a
 * mixed-task preset selection is rejected, only Edit Tracks may carry more than one
 * preset, and runNow() stamps a fired run vs merely advancing next_due depending on
 * whether the launcher actually queued a job.
 *
 * Every repository/service is a plain class (mockable); the error text is read out of
 * the captured list-partial view data rather than the rendered HTML.
 */
#[AllowMockObjectsWithoutExpectations]
final class ScheduleControllerTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private ScheduleRepository&MockObject $scheduleRepository;
    private ScheduleSeeder&MockObject $scheduleSeeder;
    private ScheduledTaskLauncher&Stub $scheduleLauncher;
    private ProcessLeaseRepository&Stub $leaseRepository;
    private TaskRegistry&Stub $taskRegistry;
    private TaskPresetRepository&Stub $taskPresetRepository;
    private ViewRenderer&Stub $viewRenderer;
    private CsrfService&Stub $csrf;

    /**
     * The floor the controller reads from `schedules.minimum_interval_minutes`. It starts
     * at the registry default, so every other test here saves against the real shape
     * rather than against a zero a bare Config stub would answer.
     */
    private int $minimumIntervalMinutes = 15;

    /** @var array<array-key, mixed>|null */
    private ?array $listData = null;

    /** @var array<array-key, mixed>|null The data the Schedules page itself was rendered with. */
    private ?array $pageData = null;

    /** The registry the controller reads instead of the stub, for a test of what a task answers. */
    private ?TaskRegistry $realRegistry = null;

    /** The usable connections the schedules' needs are read against, every media manager and server unless a test says otherwise. */
    private ?\App\Config\Registry\ProviderAvailability $connections = null;

    /** @var array<array-key, mixed>|null */
    private ?array $backupCardData = null;

    /** @var list<string> Event sentences the controller recorded, in order. */
    private array $recordedEvents = [];

    /** The connections a tag sync schedule's skip is read from. */
    private SqliteConnection $connectionsDb;

    /** @var list<Schedule> The tag sync rows the repository lists. */
    private array $tagSyncRows = [];

    private FixedBackgroundRoom $room;

    protected function setUp(): void
    {
        $this->room = new FixedBackgroundRoom();
        $this->scheduleRepository = $this->createMock(ScheduleRepository::class);
        $this->scheduleSeeder = $this->createMock(ScheduleSeeder::class);
        $this->scheduleLauncher = self::createStub(ScheduledTaskLauncher::class);
        $this->leaseRepository = self::createStub(ProcessLeaseRepository::class);
        $this->taskRegistry = self::createStub(TaskRegistry::class);
        $this->taskPresetRepository = self::createStub(TaskPresetRepository::class);
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->csrf = self::createStub(CsrfService::class);
        $this->recordedEvents = [];
        $this->minimumIntervalMinutes = 15;

        // Neutral defaults so both renderList() and errorList() can always run.
        $this->csrf->method('ensureSessionToken')->willReturn('tok');
        $this->taskRegistry->method('all')->willReturn([]);
        $this->taskPresetRepository->method('listAll')->willReturn(Result::successWithArray([]));
        $this->leaseRepository->method('read')->willReturn(Result::success());
        $this->listedSchedules = [];
        $this->scheduleRepository->method('listAll')->willReturnCallback(fn(): Result => Result::successWithArray($this->listedSchedules));
        $this->tagSyncRows = [];
        $this->scheduleRepository->method('listBySystemKeyPrefix')->willReturnCallback(fn(): Result => Result::successWithArray($this->tagSyncRows));
        $this->connectionsDb = new SqliteConnection(':memory:');
        $this->connectionsDb->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, name TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');

        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                if ($template === 'partials/settings/schedules/schedule-list.php') {
                    $this->listData = $data;
                }
                if ($template === 'pages/settings/schedules.php') {
                    $this->pageData = $data;
                }
                if ($template === 'partials/backup-schedule-card.php') {
                    $this->backupCardData = $data;
                }
                return 'RENDERED:' . $template;
            },
        );
    }

    /** @var list<Schedule> What the repository's listAll() answers, which the list renders. */
    private array $listedSchedules = [];

    private function controller(): ScheduleController
    {
        $registry = $this->realRegistry ?? $this->taskRegistry;

        return new ScheduleController(
            $this->scheduleRepository,
            $this->scheduleSeeder,
            $this->scheduleLauncher,
            $this->leaseRepository,
            $registry,
            $this->taskPresetRepository,
            $this->viewRenderer,
            $this->csrf,
            $this->configStub(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            // final value object. Index() is not under test, so a bare instance suffices.
            new MercureSettings('', null, null, false),
            $this->spyRecorder(),
            new TitleTagSyncScheduleSkips($this->scheduleRepository, $this->connectionRepository()),
            $this->automaticInterval(),
            \Tests\Support\Clock\ZonedScheduleClock::in(),
            new \App\Scheduling\UnschedulableTaskSchedules($registry, $this->taskPresetRepository, self::createStub(ResultHandler::class), $this->connections ?? \Tests\Support\StubConnectionRegistry::allScanProviders()->providers()),
            $this->room,
        );
    }

    private function automaticInterval(): AutomaticScheduleInterval
    {
        $resolver = self::createStub(AutomaticScheduleInterval::class);
        $resolver->method('isEligible')->willReturnCallback(static fn(Schedule $s): bool => $s->isSystem() && in_array($s->systemKey, ['scan-and-update', 'deep-scan-and-update'], true));
        $resolver->method('resolve')->willReturn(Result::successWithObject(new AutomaticValue('3', 'Library size selects 3 days.')));
        $resolver->method('resolveEligible')->willReturnCallback(static function (array $schedules): array {
            $values = [];
            foreach ($schedules as $schedule) {
                if ($schedule instanceof Schedule && $schedule->isSystem() && in_array($schedule->systemKey, ['scan-and-update', 'deep-scan-and-update'], true)) {
                    $values[$schedule->id] = new AutomaticValue('3', 'Library size selects 3 days.');
                }
            }
            return $values;
        });
        return $resolver;
    }

    public function testAutomaticSaveDerivesCadenceAndKeepsReferenceTime(): void
    {
        $schedule = self::assertSucceeded(Schedule::fromRow(['id' => 7, 'kind' => 'system', 'system_key' => 'scan-and-update', 'task_key' => TaskKeys::scan('scan-and-update')]));
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($schedule));
        $this->scheduleRepository->expects(self::once())->method('updateSystemCadence')
            ->with(7, self::callback(static fn(\App\Scheduling\Models\ScheduleCadence $c): bool => $c->intervalValue === 3 && $c->intervalUnit === 'days' && $c->anchorTime === '04:15'), true, self::anything(), 'automatic')
            ->willReturn(Result::success());
        $this->controller()->upsert($this->post(['id' => '7', 'interval_mode' => 'automatic', 'interval_value' => '999', 'interval_unit' => 'minutes', 'anchor_time' => '04:15']));
        self::assertSame('', $this->listData['error'] ?? null);
    }

    public function testAutomaticIsRefusedForUserAndIneligibleSystemSchedules(): void
    {
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->schedule(7, Schedule::KIND_USER)));
        $this->scheduleRepository->expects(self::never())->method('updateUserSchedule');
        $response = $this->controller()->upsert($this->post(['id' => '7', 'interval_mode' => 'automatic']));
        $error = $this->listError($response);
        self::assertStringContainsString('Automatic is available only', $error);
    }

    private function connectionRepository(): ConnectionRepository
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connectionsDb);

        return new ConnectionRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ConnectionTypeChangePurge::class), new \App\Connections\Registry\ConnectionDataClearRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    /** A Config answering the one key this controller reads while saving a cadence. */
    private function configStub(): Config&Stub
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(
            fn(string $key): int => $key === 'schedules.minimum_interval_minutes'
                ? $this->minimumIntervalMinutes
                : 0,
        );

        return $config;
    }

    /** Captures what a mutation recorded, so "named by the schedule" is testable. */
    private function spyRecorder(): \App\Core\Events\EventRecorder
    {
        $recorder = self::createStub(\App\Core\Events\EventRecorder::class);
        $recorder->method('record')->willReturnCallback(
            function (\App\Core\Events\EventType $type, string $message): void {
                self::assertSame(\App\Core\Events\EventType::ScheduleChanged, $type);
                $this->recordedEvents[] = $message;
            },
        );

        return $recorder;
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/settings/schedules', [], [], $body, []);
    }

    /** The reason a row action was refused, shown above the list it renders again. */
    private function rowError(Response $response): string
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->listData, 'expected the list partial to be rendered');
        $error = $this->listData['error'] ?? null;
        self::assertIsString($error);
        return $error;
    }

    private function listError(Response $response): string
    {
        self::assertSame(400, $response->getStatusCode());
        self::assertNull($this->listData);
        $payload = json_decode($response->getBody(), true);
        self::assertIsArray($payload);
        self::assertFalse($payload['ok']);
        $error = $payload['error'];
        self::assertIsString($error);
        return $error;
    }

    private function preset(int $id, string $taskKey): TaskPreset
    {
        return new TaskPreset(
            id: $id,
            presetName: 'P' . $id,
            taskKey: $taskKey,
            description: '',
            options: [],
            createdAt: '',
            updatedAt: '',
            lastRunStatus: null,
            lastRunAt: null,
        );
    }

    private function schedule(int $id, string $kind): Schedule
    {
        return new Schedule(
            id: $id,
            scheduleName: 'Nightly',
            kind: $kind,
            systemKey: $kind === Schedule::KIND_SYSTEM ? 'sys.key' : null,
            taskKey: 'library-scan',
            presetIds: [],
            options: [],
            targetPaths: [],
            intervalValue: 1,
            intervalUnit: 'days',
            anchorTime: null,
            enabled: true,
            nextDueAt: '2026-01-01 00:00:00',
            lastRunAt: null,
            lastJobId: null,
            createdAt: '',
            updatedAt: '',
        );
    }

    /** A person's own schedule of the task with this key. */
    /** @param list<int> $presetIds */
    private function scheduleOf(int $id, string $taskKey, array $presetIds = []): Schedule
    {
        $base = $this->schedule($id, Schedule::KIND_USER);

        return new Schedule(
            id: $base->id,
            scheduleName: $base->scheduleName,
            kind: $base->kind,
            systemKey: null,
            taskKey: $taskKey,
            presetIds: $presetIds,
            options: [],
            targetPaths: ['/media/series'],
            intervalValue: 1,
            intervalUnit: 'days',
            anchorTime: null,
            enabled: false,
            nextDueAt: '2026-01-01 00:00:00',
            lastRunAt: null,
            lastJobId: null,
            createdAt: '',
            updatedAt: '',
        );
    }

    /** The same fixture with a caller-chosen due time. */
    private function scheduleDueAt(string $nextDueAt): Schedule
    {
        $base = $this->schedule(7, Schedule::KIND_SYSTEM);

        return new Schedule(
            id: $base->id,
            scheduleName: $base->scheduleName,
            kind: $base->kind,
            systemKey: $base->systemKey,
            taskKey: $base->taskKey,
            presetIds: $base->presetIds,
            options: $base->options,
            targetPaths: $base->targetPaths,
            intervalValue: $base->intervalValue,
            intervalUnit: $base->intervalUnit,
            anchorTime: $base->anchorTime,
            enabled: $base->enabled,
            nextDueAt: $nextDueAt,
            lastRunAt: $base->lastRunAt,
            lastJobId: $base->lastJobId,
            createdAt: $base->createdAt,
            updatedAt: $base->updatedAt,
        );
    }

    // upsert

    /** The list hands each skipped tag sync row its sentence. */
    public function testTheListCarriesWhyATagSyncRowIsSkipped(): void
    {
        $this->connectionsDb->exec("INSERT INTO connections (id, name, enabled) VALUES (7, 'Sonarr 4K', 0), (8, 'Sonarr A', 1)");
        $this->tagSyncRows = [
            self::assertSucceeded(Schedule::fromRow(['id' => 31, 'schedule_name' => 'Sync Title Tags: Sonarr 4K', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => 'title-tag-sync:7', 'task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class), 'next_due_at' => '2026-09-28 19:00:00'])),
            self::assertSucceeded(Schedule::fromRow(['id' => 32, 'schedule_name' => 'Sync Title Tags: Sonarr A', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => 'title-tag-sync:8', 'task_key' => TaskKeys::of(SyncTitleTagsSystemTask::class), 'next_due_at' => '2026-09-28 19:00:00'])),
        ];

        $this->controller()->listPartial(new Request('GET', '/settings/schedules/list'));

        self::assertSame([31 => 'Skipped while Sonarr 4K is disabled.'], $this->listData['skipNotes'] ?? null);
    }

    /** On a server whose memory holds one task, the row of the detailed read says what it waits for. */
    public function testTheListSaysThatTheDetailedReadWaitsForMemory(): void
    {
        $this->room->waits = true;
        $this->listedSchedules = [
            self::assertSucceeded(Schedule::fromRow(['id' => 51, 'schedule_name' => 'Read Detailed MediaInfo', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => \App\Scheduling\ScheduleSeeder::READ_DETAILED_MEDIAINFO, 'task_key' => 'a1b2c3d4', 'enabled' => 1, 'next_due_at' => '2026-09-28 19:00:00'])),
            self::assertSucceeded(Schedule::fromRow(['id' => 52, 'schedule_name' => 'Back Up Database', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => 'database-backup', 'task_key' => 'b1b2c3d4', 'enabled' => 1, 'next_due_at' => '2026-09-28 19:00:00'])),
        ];

        $this->controller()->listPartial(new Request('GET', '/settings/system-schedules/list'));

        self::assertSame([51 => 'Waits until another task leaves enough memory for it.'], $this->listData['skipNotes'] ?? null);
    }

    /**
     * With only TMDB and TheTVDB, the Get Recent Changes from Managers and Servers row says what it
     * needs, and the list draws that under its name with a dash for its next run.
     */
    public function testTheListSaysWhatAScheduleNeedsWhileNoConnectionServesIt(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->connections = \Tests\Support\StubConnectionRegistry::withTypes('tmdb', 'tvdb')->providers();
        $recent = self::assertSucceeded(Schedule::fromRow(['id' => 41, 'schedule_name' => 'Get Recent Changes from Managers and Servers', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => 'recent-changes', 'task_key' => TaskKeys::of(\App\Tasks\System\RecentChangesSyncSystemTask::class), 'enabled' => 1, 'next_due_at' => '2026-09-28 19:00:00']));
        $backup = self::assertSucceeded(Schedule::fromRow(['id' => 42, 'schedule_name' => 'Back Up Database', 'kind' => Schedule::KIND_SYSTEM, 'system_key' => 'database-backup', 'task_key' => TaskKeys::of(\App\Tasks\System\BackUpDatabaseSystemTask::class), 'enabled' => 1, 'next_due_at' => '2026-09-28 19:00:00']));
        $this->listedSchedules = [$recent, $backup];

        $this->controller()->listPartial(new Request('GET', '/settings/system-schedules/list'));

        self::assertSame([41 => 'Needs a media manager or media server'], $this->listData['needNotes'] ?? null);
        self::assertSame([], $this->listData['skipNotes'] ?? null, 'The need is said once, from needNotes.');
    }

    public function testAddScheduleOffersOnlyTheTasksAScheduleMayRun(): void
    {
        $this->realRegistry = new TaskRegistry();

        $this->controller()->index(new Request('GET', '/settings/schedules'));

        $offered = [];
        $kinds = $this->pageData['taskKinds'] ?? null;
        self::assertIsArray($kinds);
        foreach ($kinds as $kind) {
            self::assertIsArray($kind);
            self::assertIsArray($kind['services']);
            foreach ($kind['services'] as $service) {
                self::assertIsArray($service);
                $offered[] = $service['label'];
            }
        }
        self::assertContains('Convert to MKV', $offered);
        self::assertContains('Library Scan', $offered);
        self::assertContains('Back Up Database', $offered);
        foreach (['Remux', 'Retime Subtitle Files', 'Move Files', 'Move to Trash', 'Install External Tools', 'Export Table View as CSV', 'Clean Up After Media Manager Upgrades'] as $refused) {
            self::assertNotContains($refused, $offered);
        }
        self::assertContains('Find Mixed Streaming Platforms', $offered);
        self::assertContains('Read Detailed MediaInfo', $offered, 'A person may schedule the detailed read of folders they choose, beside the schedule Tabularr keeps.');
        self::assertContains('Add SRT Tracks from ASS or VTT Subtitles', $offered);
        self::assertContains('Add SRT Tracks from Image-Based Subtitles', $offered);
        $allowed = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->schedulable()?->allowsSchedule() === true) {
                $allowed[] = $definition->getLabel();
            }
        }
        self::assertEqualsCanonicalizing($allowed, $offered, 'Add Schedule offers each task a schedule may run once, and no other.');
        self::assertNotContains('export', array_column($kinds, 'key'), 'Export Table View as CSV is the only export task, and it cannot run on a schedule.');
    }

    public function testSavingAScheduleOfATaskThatCannotRunOnOneIsRefusedWithItsReason(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'Nightly Remux', 'task_key' => '48523bc2', 'interval_value' => '1', 'interval_unit' => 'days',
        ]));

        self::assertSame(
            'Remux cannot run on a schedule, because it does the same work on every file at each run, so each run would change the files the last run already changed.',
            $this->listError($response),
        );
    }

    public function testSavingAScheduleWhosePresetRepeatsItsChangeIsRefused(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $preset = new TaskPreset(4, 'Replace', 'df956d14', '', ['overwrite_existing' => true], '', '', null, null);
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([$preset]));
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'Nightly Extract', 'task_key' => 'df956d14', 'preset_ids' => ['4'], 'interval_value' => '1', 'interval_unit' => 'days',
        ]));

        self::assertSame(
            NameMark::fromStars('*Extract Subtitles* cannot run on a schedule with *Replace Existing Output Files* on, because each run extracts every subtitle again and moves the last copy to the trash.'),
            $this->listError($response),
        );
    }

    public function testEditingAScheduleOfATaskThatCanNoLongerRunOnOneIsRefused(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->scheduleOf(12, 'e4fe9391')));
        $this->scheduleRepository->expects(self::never())->method('updateUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'id' => '12', 'schedule_name' => 'Retime', 'task_key' => 'e4fe9391', 'interval_value' => '1', 'interval_unit' => 'days',
        ]));

        self::assertStringStartsWith('Retime Subtitle Files cannot run on a schedule, because', $this->listError($response));
    }

    public function testAScheduleOfATaskThatCanNoLongerRunOnOneCannotBeTurnedOnAgain(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->scheduleOf(12, 'e4fe9391')));
        $this->scheduleRepository->expects(self::never())->method('setEnabled');

        $response = $this->controller()->toggle($this->post(['id' => '12', 'enabled' => '1']));

        self::assertStringStartsWith('Retime Subtitle Files cannot run on a schedule, because', $this->rowError($response));
        $labels = $this->listData['taskLabels'] ?? null;
        self::assertIsArray($labels);
        self::assertSame('Retime Subtitle Files', $labels['e4fe9391'] ?? null, 'The list names the task an edit opens on, though Add Schedule no longer offers it.');
    }

    /**
     * A schedule of a task that no longer exists shows as off with its reason and cannot be
     * turned on again, as a schedule of a task that refuses a schedule cannot, and its row
     * carries no second sentence that says it will not run.
     */
    public function testAScheduleOfARetiredTaskShowsAsOffAndCannotBeTurnedOn(): void
    {
        $this->realRegistry = new TaskRegistry();
        $retiredKey = array_key_last(TaskRegistry::RETIRED_KEYS);
        $name = TaskRegistry::RETIRED_KEYS[$retiredKey];
        $this->csrf->method('validateRequest')->willReturn(true);
        $schedule = $this->scheduleOf(12, $retiredKey);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($schedule));
        $this->listedSchedules = [$schedule];
        $this->scheduleRepository->expects(self::never())->method('setEnabled');

        $response = $this->controller()->toggle($this->post(['id' => '12', 'enabled' => '1']));

        self::assertSame($name . ' is no longer a task.', $this->rowError($response));
        self::assertSame([12 => $name . ' is no longer a task. The schedule stays off, and you can change its task or delete it.'], $this->listData['offNotes'] ?? null);
        self::assertSame([], $this->listData['skipNotes'] ?? null);
    }

    /**
     * The second preset of an Edit Tracks chain removes the audio track marked Default while it
     * marks the first audio track as the default, which a schedule saves, because a run that a
     * schedule starts changes a file whose presets never settle only once.
     */
    public function testSavingAnEditTracksScheduleWithARuleByAMovedDefaultMarkIsAllowed(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(4, 'French audio', 'c89a360c', '', ['track_recipe' => self::removeRecipe('language', 'fre')], '', '', null, null),
            new TaskPreset(5, 'Default audio', 'c89a360c', '', ['track_recipe' => self::removeDefaultWhileMarkingTheFirstRecipe()], '', '', null, null),
        ]));
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')->willReturn(Result::successWithInt(9));

        $this->controller()->upsert($this->post([
            'schedule_name' => 'Nightly tracks', 'task_key' => 'c89a360c', 'preset_ids' => ['4', '5'], 'interval_value' => '1', 'interval_unit' => 'days',
        ]));
    }

    /**
     * A rule that removes the second audio track is saved, because a run that a schedule starts
     * changes a file whose presets never settle only once.
     */
    public function testSavingAnEditTracksScheduleWithARuleByPositionIsAllowed(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(5, 'Second audio', 'c89a360c', '', ['track_recipe' => self::removeRecipe('stream_kind_order', 1)], '', '', null, null),
        ]));
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')->willReturn(Result::successWithInt(9));

        $this->controller()->upsert($this->post([
            'schedule_name' => 'Nightly tracks', 'task_key' => 'c89a360c', 'preset_ids' => ['5'], 'interval_value' => '1', 'interval_unit' => 'days',
        ]));
    }

    public function testSavingAnEditTracksScheduleWithARuleByLanguageIsAllowed(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(4, 'French audio', 'c89a360c', '', ['track_recipe' => self::removeRecipe('language', 'fre')], '', '', null, null),
        ]));
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')->willReturn(Result::successWithInt(9));

        $this->controller()->upsert($this->post([
            'schedule_name' => 'Nightly tracks', 'task_key' => 'c89a360c', 'preset_ids' => ['4'], 'interval_value' => '1', 'interval_unit' => 'days',
        ]));
    }

    /** A schedule whose preset its task refuses on a schedule stays off when a person turns it on. */
    public function testAScheduleWhosePresetIsRefusedCannotBeTurnedOn(): void
    {
        $this->realRegistry = new TaskRegistry();
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->scheduleOf(12, '4c0462e8', [5])));
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            new TaskPreset(5, 'MKV again', '4c0462e8', '', ['include_extensions' => ['mkv']], '', '', null, null),
        ]));
        $this->scheduleRepository->expects(self::never())->method('setEnabled');

        $response = $this->controller()->toggle($this->post(['id' => '12', 'enabled' => '1']));

        self::assertStringStartsWith(NameMark::of('Convert to MKV') . ' cannot run on a schedule with mkv in ' . NameMark::of('Required Extensions'), $this->rowError($response));
    }

    /** @return array<string, mixed> An Edit Tracks recipe that removes the audio track marked Default and marks the first audio track as the default. */
    private static function removeDefaultWhileMarkingTheFirstRecipe(): array
    {
        return ['version' => 2, 'audio' => ['default' => ['mode' => 'position', 'position' => 1]], 'custom_rules' => [[
            'id' => '6f1c2b9e-3d4a-4b5c-8d6e-7f8091a2b3c5',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                ['kind' => 'condition', 'field' => 'default', 'operator' => 'is_true'],
            ]],
            'edits' => ['disposition' => 'remove'],
        ]]];
    }

    /** @return array<string, mixed> An Edit Tracks recipe of one custom rule that removes the tracks whose $field equals $value. */
    private static function removeRecipe(string $field, mixed $value): array
    {
        return ['version' => 2, 'custom_rules' => [[
            'id' => '6f1c2b9e-3d4a-4b5c-8d6e-7f8091a2b3c4',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [['kind' => 'condition', 'field' => $field, 'operator' => 'equals', 'value' => $value]]],
            'edits' => ['disposition' => 'remove'],
        ]]];
    }

    public function testUpsertRejectsAMixedTaskPresetSelection(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            $this->preset(1, TaskKeys::of(EditTracks::class)),
            $this->preset(2, 'convert'),
        ]));
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'X', 'task_key' => '', 'preset_ids' => ['1', '2'],
        ]));

        self::assertSame('All selected presets must belong to the same task.', $this->listError($response));
    }

    public function testUpsertRejectsMultiplePresetsForANonEditTracksTask(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // Two presets, same task, but that task is not edit-tracks to not allowed.
        $this->taskPresetRepository->method('getByIdsOrdered')->willReturn(Result::successWithArray([
            $this->preset(1, 'convert'),
            $this->preset(2, 'convert'),
        ]));
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'X', 'task_key' => '', 'preset_ids' => ['1', '2'],
        ]));

        self::assertSame(NameMark::fromStars('Only *Edit Tracks* schedules may use multiple presets.'), $this->listError($response));
    }

    public function testUpsertRequiresNameAndTaskForANewSchedule(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post(['schedule_name' => '  ', 'task_key' => '']));

        self::assertSame('Name and task are required.', $this->listError($response));
    }

    public function testUpsertUpdatesOnlyCadenceForASystemSchedule(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->schedule(9, Schedule::KIND_SYSTEM)));
        // A system row is cadence/enabled only. The user-schedule updater must not fire.
        $this->scheduleRepository->expects(self::once())->method('updateSystemCadence')->willReturn(Result::success());
        $this->scheduleRepository->expects(self::never())->method('updateUserSchedule');

        // Even with a blank name (which a user row would reject) the system path succeeds.
        $response = $this->controller()->upsert($this->post([
            'id' => '9', 'schedule_name' => '', 'task_key' => '', 'interval_value' => '2', 'interval_unit' => 'hours',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUpsertInsertsANewUserSchedule(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')->willReturn(Result::successWithInt(3));

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'My Scan', 'task_key' => 'library-scan', 'interval_value' => '1', 'interval_unit' => 'days',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    // the minimum-interval floor

    /**
     * The floor stops a cadence nothing can keep up with from being saved at all, so the
     * refusal has to happen before the insert rather than be corrected after it.
     */
    public function testUpsertRefusesACadenceBelowTheMinimumInterval(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'Too often', 'task_key' => 'library-scan',
            'interval_value' => '5', 'interval_unit' => 'minutes',
        ]));

        self::assertStringContainsString('every 15 minutes', $this->listError($response));
    }

    /** The floor is a floor rather than a ceiling: a cadence exactly on it saves. */
    public function testUpsertAcceptsACadenceExactlyAtTheMinimumInterval(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')
            ->willReturn(Result::successWithInt(3));

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'On the floor', 'task_key' => 'library-scan',
            'interval_value' => '15', 'interval_unit' => 'minutes',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * The floor is measured in minutes, so an hours or days cadence clears any value the
     * setting accepts. A floor compared against the raw interval number would refuse
     * "every 5 days" under a 15-minute floor.
     */
    public function testUpsertMeasuresTheFloorAgainstTheWholeCadence(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::once())->method('insertUserSchedule')
            ->willReturn(Result::successWithInt(3));

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'Every five days', 'task_key' => 'library-scan',
            'interval_value' => '5', 'interval_unit' => 'days',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    /** The backup card saves a cadence through the same controller, so it meets the same floor. */
    public function testSaveBackupScheduleRefusesACadenceBelowTheMinimumInterval(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getBySystemKey')
            ->willReturn(Result::successWithObject($this->schedule(5, Schedule::KIND_SYSTEM)));
        $this->scheduleRepository->expects(self::never())->method('updateSystemCadence');

        $response = $this->controller()->saveBackupSchedule($this->post([
            'interval_value' => '10', 'interval_unit' => 'minutes',
        ]));

        self::assertStringContainsString('every 15 minutes', $this->backupCardError($response));
    }

    /** The floor is configured rather than fixed, so the refusal follows the setting. */
    public function testTheFloorFollowsTheConfiguredSetting(): void
    {
        $this->minimumIntervalMinutes = 120;
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::never())->method('insertUserSchedule');

        $response = $this->controller()->upsert($this->post([
            'schedule_name' => 'Hourly', 'task_key' => 'library-scan',
            'interval_value' => '1', 'interval_unit' => 'hours',
        ]));

        self::assertStringContainsString('every 120 minutes', $this->listError($response));
    }

    // the events a schedule change records

    /** A new schedule is a configuration change, named by the name the user typed. */
    public function testCreatingAScheduleRecordsItByName(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('insertUserSchedule')->willReturn(Result::successWithInt(3));

        $this->controller()->upsert($this->post([
            'schedule_name' => 'My Scan', 'task_key' => 'library-scan', 'interval_value' => '1', 'interval_unit' => 'days',
        ]));

        self::assertSame(['Added the schedule "My Scan".'], $this->recordedEvents);
    }

    /**
     * Editing one is a change too. Kills: a schedule whose cadence, task or name was
     * rewritten leaving no trace, while turning the same row on and off did.
     */
    public function testEditingAUserScheduleRecordsIt(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->schedule(9, Schedule::KIND_USER)));
        $this->scheduleRepository->method('updateUserSchedule')->willReturn(Result::success());

        $this->controller()->upsert($this->post([
            'id' => '9', 'schedule_name' => 'Renamed', 'task_key' => 'library-scan',
            'interval_value' => '2', 'interval_unit' => 'hours',
        ]));

        // Named from the saved row, which is what a rename should read as.
        self::assertSame(['Schedule "Nightly" was changed.'], $this->recordedEvents);
    }

    /** A system schedule exposes only its cadence, and changing that still records. */
    public function testRetimingASystemScheduleRecordsIt(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->schedule(9, Schedule::KIND_SYSTEM)));
        $this->scheduleRepository->method('updateSystemCadence')->willReturn(Result::success());

        $this->controller()->upsert($this->post([
            'id' => '9', 'schedule_name' => '', 'task_key' => '', 'interval_value' => '2', 'interval_unit' => 'hours',
        ]));

        self::assertSame(['Schedule "Nightly" was changed.'], $this->recordedEvents);
    }

    /** A save that failed changed nothing, so it has nothing to tell a history page. */
    public function testAFailedEditRecordsNothing(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->schedule(9, Schedule::KIND_USER)));
        $this->scheduleRepository->method('updateUserSchedule')->willReturn(Result::databaseFailure('nope'));

        $this->controller()->upsert($this->post([
            'id' => '9', 'schedule_name' => 'Renamed', 'task_key' => 'library-scan',
            'interval_value' => '2', 'interval_unit' => 'hours',
        ]));

        self::assertSame([], $this->recordedEvents);
    }

    // backup schedule card (Settings to Database)

    private function backupCardError(Response $response): string
    {
        self::assertNull($this->backupCardData);
        return $this->listError($response);
    }

    public function testBackupScheduleCardSeedsThenRendersTheResolvedSchedule(): void
    {
        // The card GET seeds first (same safety net as the Schedules page) so it
        // is never empty on a cold DB, then renders the resolved backup schedule.
        $this->scheduleSeeder->expects(self::once())->method('ensureSystemSchedules')->willReturn(Result::success());
        $this->scheduleRepository->expects(self::atLeastOnce())->method('getBySystemKey')
            ->with('database-backup')
            ->willReturn(Result::successWithObject($this->schedule(5, Schedule::KIND_SYSTEM)));

        $response = $this->controller()->backupScheduleCard($this->post([]));

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->backupCardData);
        self::assertSame('', $this->backupCardData['error']);
        self::assertInstanceOf(Schedule::class, $this->backupCardData['schedule']);
    }

    public function testSaveBackupScheduleUpdatesCadenceOfTheScheduleResolvedBySystemKey(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        // The target row is resolved by its stable system_key. A forged id in the
        // body can never redirect the write at another schedule.
        $this->scheduleRepository->expects(self::atLeastOnce())->method('getBySystemKey')
            ->with('database-backup')
            ->willReturn(Result::successWithObject($this->schedule(5, Schedule::KIND_SYSTEM)));
        $this->scheduleRepository->expects(self::once())->method('updateSystemCadence')
            ->with(5, self::anything(), false, self::anything())
            ->willReturn(Result::success());
        // The save records the change, and the event names the row it read back.
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->schedule(5, Schedule::KIND_SYSTEM)));

        $response = $this->controller()->saveBackupSchedule($this->post([
            'id' => '999', 'interval_value' => '4', 'interval_unit' => 'days', 'anchor_time' => '02:30', 'enabled' => '0',
        ]));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testSaveBackupScheduleReportsALookupFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getBySystemKey')
            ->willReturn(Result::fileNotFoundFailure('missing'));
        $this->scheduleRepository->expects(self::never())->method('updateSystemCadence');

        $response = $this->controller()->saveBackupSchedule($this->post(['interval_value' => '2']));

        self::assertSame('This schedule no longer exists.', $this->backupCardError($response));
    }

    /** A schedule that could not be read may still exist, so the refusal says so. */
    public function testAnUnreadableScheduleIsNotCalledMissing(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getBySystemKey')->willReturn(Result::databaseFailure('locked'));

        $response = $this->controller()->saveBackupSchedule($this->post(['interval_value' => '2']));

        self::assertSame('The schedule could not be read. The log has the reason.', $this->backupCardError($response));
    }

    // toggle / delete guards

    public function testToggleRejectsAnInvalidId(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->expects(self::never())->method('setEnabled');

        $response = $this->controller()->toggle($this->post(['id' => '0']));

        self::assertSame('Invalid schedule ID.', $this->rowError($response));
    }

    /**
     * `enabled` and `next_due_at` are independent columns, so a schedule switched off for
     * a week comes back a week overdue. Left alone that fires on the next tick. A full
     * library scan as the immediate consequence of flicking a switch. And the scheduler
     * would read it as missed "while the app was down" when the app was up throughout.
     */
    public function testEnablingAnOverdueScheduleRestartsItsCadenceFromNow(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('setEnabled')->willReturn(Result::success());
        // nextDueAt of the fixture is 2026-01-01. Long past.
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->schedule(7, Schedule::KIND_SYSTEM)));

        $advancedTo = null;
        $this->scheduleRepository->expects(self::once())
            ->method('advanceNextDue')
            ->willReturnCallback(function (int $id, string $nextDue) use (&$advancedTo): Result {
                $advancedTo = $nextDue;
                return Result::success();
            });

        $this->controller()->toggle($this->post(['id' => '7', 'enabled' => '1']));

        self::assertIsString($advancedTo);
        self::assertGreaterThan(
            time() - 5,
            (int) strtotime($advancedTo . ' UTC'),
            'A re-enabled schedule must be re-timed into the future, not left overdue.',
        );
    }

    /** Disabling touches the timing of nothing. There is no run to re-time. */
    public function testDisablingAScheduleDoesNotRetimeIt(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('setEnabled')->willReturn(Result::success());
        // Read once, by the event that names the schedule that was switched off. Not
        // by the cadence restart, which is the thing this test is about.
        $this->scheduleRepository->method('getById')->willReturn(Result::databaseFailure('not needed'));
        $this->scheduleRepository->expects(self::never())->method('advanceNextDue');

        $this->controller()->toggle($this->post(['id' => '7', 'enabled' => '0']));
    }

    /**
     * The control. A schedule already waiting for a future run keeps the timing the user
     * chose. Re-enabling must not silently push a 02:00 run to whenever "now" happens
     * to be.
     */
    public function testEnablingAScheduleThatIsNotOverdueLeavesItsTimingAlone(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('setEnabled')->willReturn(Result::success());
        $this->scheduleRepository->method('getById')
            ->willReturn(Result::successWithObject($this->scheduleDueAt(
                \App\Core\Utils\DbClock::fromTimestamp(time() + 7200),
            )));
        $this->scheduleRepository->expects(self::never())->method('advanceNextDue');

        $this->controller()->toggle($this->post(['id' => '7', 'enabled' => '1']));
    }

    // runNow. Fired vs advance

    public function testRunNowMarksFiredWhenAJobWasLaunched(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->schedule(7, Schedule::KIND_USER)));
        // Launcher queued job #42 to a real run was fired.
        $this->scheduleLauncher->method('launch')->willReturn(Result::successWithInt(42));
        $this->scheduleRepository->expects(self::once())->method('markFired')->willReturn(Result::success());
        $this->scheduleRepository->expects(self::never())->method('advanceNextDue');

        $response = $this->controller()->runNow($this->post(['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRunNowAdvancesNextDueWhenNoJobWasLaunched(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->schedule(7, Schedule::KIND_USER)));
        // Launcher returned 0 to nothing queued (e.g. deduped) to only advance next_due.
        $this->scheduleLauncher->method('launch')->willReturn(Result::successWithInt(0));
        $this->scheduleRepository->expects(self::once())->method('advanceNextDue')->willReturn(Result::success());
        $this->scheduleRepository->expects(self::never())->method('markFired');

        $response = $this->controller()->runNow($this->post(['id' => '7']));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testRunNowSurfacesALaunchFailure(): void
    {
        $this->csrf->method('validateRequest')->willReturn(true);
        $this->scheduleRepository->method('getById')->willReturn(Result::successWithObject($this->schedule(7, Schedule::KIND_USER)));
        $this->scheduleLauncher->method('launch')->willReturn(Result::databaseFailure('boom'));
        $this->scheduleRepository->expects(self::never())->method('markFired');

        $response = $this->controller()->runNow($this->post(['id' => '7']));

        self::assertStringContainsString('Failed to run schedule', $this->rowError($response));
    }
}
