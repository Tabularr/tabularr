<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionAvailabilityHealthCheck;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Events\EventFlusher;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Health\SystemHealthService;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Models\ScanStats;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Notifications\HealthNotificationDuty;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationSeenHealthIssueRepository;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\TaskFileChangeNotifier;
use App\Tasks\Batch\Results\MediaMutationFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\System\ScanNotifier;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * Drives each raise site through the real container and reads the deliveries it leaves,
 * each body checked against the `webhooks` section of `api/openapi.yaml`.
 */
final class NotificationRaiseSitesTest extends ControllerDatabaseTest
{
    private int $targetId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A flush that writes a delivery starts the sender, which would send these rows while
        // the test reads them.
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(\App\Core\Models\Result::successWithBool(false));
        $this->replaceService(NotificationSenderLauncher::class, $launcher);
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'running', 'trigger_source' => 'manual']);

        $targets = $this->service(NotificationTargetRepository::class);
        $created = $targets->create('Home Automation', 'webhook', true, [], ['url' => 'https://hooks.invalid/abc']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $this->targetId = $created->getValue();
        // Nothing narrows these subscriptions, so each raise site's delivery is written whatever
        // its run or scan changed.
        $every = [];
        foreach (NotificationEventType::subscribable() as $type) {
            $every[$type->value] = array_key_exists(NotificationConditions::CHANGED_ONLY, NotificationConditions::defaults($type))
                ? [NotificationConditions::CHANGED_ONLY => false]
                : [];
        }
        self::assertTrue($targets->replaceSubscriptions($this->targetId, $every)->isSuccess());
    }

    /** The write that wins raises once, and the run's recorder gives it the Events page sentence. */
    public function testATaskRaisesOnceAtItsFirstTerminalWriteWithTheEventsSentence(): void
    {
        $lifecycle = $this->service(TaskJobLifecycleRepository::class);
        self::assertTrue($lifecycle->markFinished(7, 'completed')->isSuccess());
        $this->service(TaskRunEventRecorder::class)->finished(7, 'manual', $this->remux(), 'completed', 'Remuxed 3 files.', null);
        self::assertTrue($lifecycle->markFinished(7, 'failed', 'Too late.')->isSuccess());

        $this->service(EventFlusher::class)->flush();

        $deliveries = $this->deliveries();
        self::assertSame(['task.finished'], array_map(static fn(NotificationDelivery $d): string => $d->eventKind, $deliveries));
        self::assertSame('Remuxed 3 files.', $this->field($deliveries[0], 'message'));
        self::assertSame('completed', $this->field($deliveries[0], 'data', 'job', 'status'));
    }

    /** A path that ends a job without the recorder, such as the time limit, keeps the fallback. */
    public function testAFailureWithoutTheRecorderNamesTheTask(): void
    {
        self::assertTrue($this->service(TaskJobLifecycleRepository::class)->markFinished(7, 'failed', 'The task reached its time limit.')->isSuccess());

        $this->service(EventFlusher::class)->flush();

        $deliveries = $this->deliveries();
        self::assertSame(['task.failed'], array_map(static fn(NotificationDelivery $d): string => $d->eventKind, $deliveries));
        self::assertSame("'Remux' failed.", $this->field($deliveries[0], 'message'));
    }

    /** A cancel raises nothing, and the worker's late `completed` loses to it. */
    public function testACanceledTaskRaisesNothing(): void
    {
        $lifecycle = $this->service(TaskJobLifecycleRepository::class);
        self::assertTrue($lifecycle->markFinished(7, 'canceled', 'Canceled by user.')->isSuccess());
        self::assertTrue($lifecycle->markFinished(7, 'completed')->isSuccess());
        $this->service(TaskRunEventRecorder::class)->finished(7, 'manual', $this->remux(), 'completed', 'Remuxed 3 files.', null);

        $this->service(EventFlusher::class)->flush();

        self::assertSame([], $this->deliveries());
    }

    /** Each batch's facts are deliveries before the run ends, with no flush of the run's own. */
    public function testFileEventsReachTheDeliveriesBatchByBatch(): void
    {
        $notifier = $this->service(TaskFileChangeNotifier::class);

        $notifier->notify(7, [MediaMutationFact::renamed(2, 1)]);
        self::assertCount(1, $this->deliveries());

        $notifier->notify(7, [MediaMutationFact::trashed(3)]);
        $deliveries = $this->deliveries();
        self::assertCount(2, $deliveries);
        self::assertSame("'Remux' renamed old.mkv to episode.mkv.", $this->field($deliveries[0], 'message'), 'A rename names the file before and after the run.');
        self::assertSame('episode.mkv', $this->field($deliveries[0], 'data', 'fileName'));
        self::assertSame('renamed', $this->field($deliveries[0], 'data', 'change'));
        self::assertSame(2, $this->field($deliveries[0], 'data', 'previousFileId'));
        self::assertSame("'Remux' moved unscanned.mkv to the trash.", $this->field($deliveries[1], 'message'));
        self::assertSame([], $this->field($deliveries[1], 'data', 'files'));
    }

    /**
     * A split names the file that was split, which its parts replace, rather than its first part,
     * and still lists every part it made, so the message and a run's summary say what was split.
     */
    public function testASplitNamesTheFileThatWasSplit(): void
    {
        $this->service(TaskFileChangeNotifier::class)->notify(7, [MediaMutationFact::splitIntoIndependent(2, [1, 3])]);

        $deliveries = $this->deliveries();
        self::assertCount(1, $deliveries);
        self::assertSame("'Remux' split old.mkv.", $this->field($deliveries[0], 'message'));
        self::assertSame('old.mkv', $this->field($deliveries[0], 'data', 'fileName'));
        self::assertSame(2, $this->field($deliveries[0], 'data', 'previousFileId'));
    }

    /**
     * A dry run installs nothing, so the facts the reconciler finds for its batch raise
     * nothing. The same batch run for real installs the new version and raises its change,
     * which shows the list the notifier reads comes from the batch.
     *
     * @param list<string> $expected
     */
    #[DataProvider('runs')]
    public function testADryRunBatchRaisesNothing(bool $dryRun, array $expected): void
    {
        $this->service(RunOptions::class)->setScriptDefaults(['dry_run' => $dryRun]);
        $output = $this->root . '/output.mkv';
        file_put_contents($output, 'processed');
        $item = new TaskRunFile($this->libraryPath . '/Example/episode.mkv');
        // The install runs as a batch run of Remux does, which names the trash folder.
        $this->service(\App\Core\Process\RuntimeProcessContext::class)->setMainProcessName('Remux');
        $installed = $this->service(FileInstaller::class)->installNewVersion($item, $output);
        self::assertSame(!$dryRun, $installed->isSuccess(), $installed->getMessage());
        $batch = new BatchContext([$item]);
        $batch->setOutcome($item, $dryRun ? ProcessOutcome::wouldChange() : ProcessOutcome::changed());
        $ids = [spl_object_id($item) => ['inputId' => 1, 'outputId' => null]];
        $facts = [];

        $this->service(OutputFileReconciler::class)->reconcile([$item], $batch, $ids, $facts);
        $this->service(TaskFileChangeNotifier::class)->notify(7, $facts);
        $this->service(EventFlusher::class)->flush();

        self::assertSame($expected, array_map(static fn(NotificationDelivery $d): string => $d->eventKind, $this->deliveries()));
    }

    /** @return array<string, array{bool, list<string>}> */
    public static function runs(): array
    {
        return ['dry run' => [true, []], 'real run' => [false, ['file.changed']]];
    }

    /**
     * A library that held titles announces the new one, a library scanned for the first time
     * announces none, and a title another scan added or one that rolled back is not counted.
     */
    public function testAScanAnnouncesItsTitlesUnderTheFirstScanRule(): void
    {
        $this->insert('libraries', ['id' => 2, 'config_key' => 'new', 'name' => 'New library']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/New']);
        $scans = $this->service(ScanNotifier::class);
        $start = $scans->begin();
        self::assertSame(1, $start);

        $this->seedAddedTitle(2, 'Second Show', $this->libraryPath . '/Second', 1);
        $this->seedAddedTitle(3, 'First Show', $this->root . '/New/First', 2);
        $this->seedAddedTitle(4, 'Another Scan', $this->libraryPath . '/Another', 1);
        self::assertTrue($this->db->exec('BEGIN'));
        $this->seedAddedTitle(5, 'Rolled Back', $this->libraryPath . '/Rolled', 1);
        self::assertTrue($this->db->exec('ROLLBACK'));

        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->addMissing(1);
        $scans->finished(7, 'Library Scan', $start, $stats, [$this->libraryPath . '/Second', $this->root . '/New/First', $this->libraryPath . '/Rolled'], [1, 2], [], 'Scanned 1 file and added 1.');
        $this->service(EventFlusher::class)->flush();

        $deliveries = $this->deliveries();
        self::assertSame(['title.added', 'scan.finished'], array_map(static fn(NotificationDelivery $d): string => $d->eventKind, $deliveries));
        self::assertSame('Added Second Show to Small library.', $this->field($deliveries[0], 'message'));
        self::assertSame(2, $this->field($deliveries[0], 'data', 'title', 'id'));
        self::assertSame('Scanned 1 file and added 1.', $this->field($deliveries[1], 'message'));
        self::assertSame(['small', 'new'], $this->field($deliveries[1], 'data', 'libraryKeys'));
        self::assertSame(
            ['filesScanned' => 1, 'filesAdded' => 1, 'filesChanged' => 0, 'filesRenamed' => 0, 'filesMoved' => 0, 'filesMissing' => 1, 'titlesAdded' => 2, 'titlesNotAnnounced' => 1],
            $this->field($deliveries[1], 'data', 'counts'),
        );
    }

    /** A scan past the cap announces the first titles by id and counts the rest. */
    public function testAScanAnnouncesNoMoreThanTheCap(): void
    {
        $scans = $this->service(ScanNotifier::class);
        $start = $scans->begin();
        self::assertNotNull($start);
        $limit = SettingsRegistry::NOTIFICATIONS_TITLES_PER_SCAN_LIMIT;
        $ledger = [];
        self::assertTrue($this->db->exec('BEGIN'));
        for ($id = 2; $id <= $limit + 3; $id++) {
            $this->seedAddedTitle($id, 'Show ' . $id, $this->libraryPath . '/Show ' . $id, 1);
            $ledger[] = $this->libraryPath . '/Show ' . $id;
        }
        self::assertTrue($this->db->exec('COMMIT'));

        $scans->finished(7, 'Library Scan', $start, new ScanStats(), $ledger, [], [], '');
        $this->service(EventFlusher::class)->flush();

        $deliveries = $this->deliveries();
        $titles = array_values(array_filter($deliveries, static fn(NotificationDelivery $d): bool => $d->eventKind === 'title.added'));
        self::assertCount($limit, $titles);
        self::assertSame(2, $this->field($titles[0], 'data', 'title', 'id'));
        self::assertSame($limit + 1, $this->field($titles[$limit - 1], 'data', 'title', 'id'));
        $scan = array_pop($deliveries);
        self::assertNotNull($scan);
        self::assertSame('scan.finished', $scan->eventKind);
        self::assertSame("'Library Scan' finished.", $this->field($scan, 'message'));
        self::assertSame(['small'], $this->field($scan, 'data', 'libraryKeys'));
        self::assertSame($limit + 2, $this->field($scan, 'data', 'counts', 'titlesAdded'));
        self::assertSame(2, $this->field($scan, 'data', 'counts', 'titlesNotAnnounced'));
    }

    /**
     * An issue is announced when it appears and again when its fingerprint moves, never on a
     * pass that finds it unchanged, and a dismissed one stays quiet.
     */
    public function testTheHealthDutyAnnouncesEachNewIssueOnce(): void
    {
        $check = new class implements HealthCheck {
            /** @var list<HealthIssue> */
            public array $issues = [];

            public function issues(): array
            {
                return $this->issues;
            }
        };
        $notices = new InMemoryNoticeRepository();
        $clock = new SettableMonotonicClock();
        $duty = new HealthNotificationDuty(
            $clock,
            new SystemHealthService([$check], $notices, $this->service(ResultHandler::class)),
            $this->service(NotificationSeenHealthIssueRepository::class),
            $this->service(NotificationOutbox::class),
            $this->service(\App\Config\Loading\ConfigSettingsHydrator::class),
            $this->config,
            $this->service(ResultHandler::class),
        );
        $pass = function () use ($duty, $clock): void {
            self::assertTrue($duty->tick()->isSuccess());
            $this->service(EventFlusher::class)->flush();
            self::assertSame(SettingsRegistry::NOTIFICATIONS_HEALTH_INTERVAL_SECONDS, $duty->secondsUntilNextTick());
            $clock->advance(SettingsRegistry::NOTIFICATIONS_HEALTH_INTERVAL_SECONDS);
        };

        $check->issues = [
            new HealthIssue('tool.ffmpeg', HealthSeverity::Error, 'FFmpeg is missing', 'Install FFmpeg.'),
            new HealthIssue('tasks.failed', HealthSeverity::Warning, 'A task failed', 'Open the task.', dismissable: true, fingerprint: '41'),
        ];
        $pass();
        $pass();
        $check->issues = [$check->issues[0], new HealthIssue('tasks.failed', HealthSeverity::Warning, 'A task failed', 'Open the task.', dismissable: true, fingerprint: '42')];
        $pass();
        $notices->seed(NoticeKind::Health, 'tasks.failed', '43');
        $check->issues = [$check->issues[0], new HealthIssue('tasks.failed', HealthSeverity::Warning, 'A task failed', 'Open the task.', dismissable: true, fingerprint: '43')];
        $pass();

        $deliveries = $this->deliveries();
        self::assertSame(
            ['tool.ffmpeg', 'tasks.failed', 'tasks.failed'],
            array_map(fn(NotificationDelivery $d): mixed => $this->field($d, 'data', 'issue', 'key'), $deliveries),
        );

        // The newest run left the count, as one does once Status names the connection it met, and nothing new failed.
        $runs = static fn(string $newest): array => [new HealthIssue('tasks.failed', HealthSeverity::Warning, 'A task failed', 'Open the task.', dismissable: true, fingerprint: $newest, newestNumber: true)];
        foreach (['100', '99', '100'] as $newest) {
            $check->issues = $runs($newest);
            $pass();
        }
        self::assertCount(4, $this->deliveries(), 'Run 100 alone is new.');
        $check->issues = $runs('101');
        $pass();
        self::assertCount(5, $this->deliveries());
        self::assertSame(SettingsPath::Status->value . ' lists an issue: FFmpeg is missing.', $this->field($deliveries[0], 'message'));
    }

    /**
     * An unavailable connection is announced by itself, once per outage: not again beside a second
     * one, nor when another comes back, nor after a restart, a rename, or a check that could not
     * read, and again when it goes down anew.
     */
    public function testEachConnectionThatBecomesUnavailableIsAnnouncedOnce(): void
    {
        [$down, $up, $pass, $names] = $this->connectionAlerts();

        $down('lidarr_main', '2026-12-20 04:00:00');
        self::assertSame(['Lidarr is unavailable'], $pass());
        self::assertSame([], $pass(), 'The same outage.');
        self::assertSame([], $pass(true), 'A restart.');

        $down('bazarr_main', '2026-12-20 04:10:00');
        self::assertSame(['Bazarr is unavailable'], $pass());
        $names['bazarr_main'] = 'Subtitles';
        self::assertSame([], $pass(true), 'A rename.');

        self::assertTrue($this->db->exec('ALTER TABLE "runtime"."connection_health_states" RENAME TO "kept"'));
        self::assertSame([], $pass(), 'A row that could not be read is no problem.');
        self::assertTrue($this->db->exec('ALTER TABLE "runtime"."kept" RENAME TO "connection_health_states"'));
        self::assertSame([], $pass(), 'The check reads again.');

        $up('lidarr_main', '2026-12-20 04:20:00');
        self::assertSame([], $pass(), 'One came back.');
        $down('lidarr_main', '2026-12-20 04:30:00');
        self::assertSame(['Lidarr is unavailable'], $pass(), 'A new outage.');

        $up('lidarr_main', '2026-12-20 04:40:00');
        $up('bazarr_main', '2026-12-20 04:40:00');
        self::assertSame([], $pass());
        $down('lidarr_main', '2026-12-20 04:50:00');
        $down('bazarr_main', '2026-12-20 04:50:10');
        self::assertSame(['Lidarr and Subtitles are unavailable'], $pass(), 'Two in one pass share one alert.');
        $down('7', '2026-12-20 04:55:00');
        self::assertSame(['Seven is unavailable'], $pass(), 'A key that is a number.');
    }

    /** The version before this one kept only that it had announced the issue, so what began by then is not sent again. */
    public function testAnUpdateAnnouncesOnlyAConnectionThatWentDownSinceTheLastAlert(): void
    {
        [$down, , $pass] = $this->connectionAlerts();
        $down('lidarr_main', '2026-12-20 04:00:00');
        $this->insert('runtime.notification_seen_health_issues', ['issue_key' => 'connections.unavailable', 'fingerprint' => '', 'seen_at' => '2026-12-20 04:00:40']);
        $down('bazarr_main', '2026-12-20 04:10:00');

        self::assertSame(['Bazarr is unavailable'], $pass());
        self::assertSame([], $pass());
    }

    /**
     * The duty over the real check and the real ledger, with three connections and their names. The
     * third closure makes one pass, with true after a restart, and returns the titles it sent.
     *
     * @return array{\Closure(string, string): void, \Closure(string, string): void, \Closure(bool=): list<mixed>, \ArrayObject<array-key, string>}
     */
    private function connectionAlerts(): array
    {
        $names = new \ArrayObject(['lidarr_main' => 'Lidarr', 'bazarr_main' => 'Bazarr', '7' => 'Seven']);
        $connections = static fn(): array => array_map(
            static fn(int|string $id, string $name): Connection => new Connection((string) $id, $name, $id === 'bazarr_main' ? 'bazarr' : 'lidarr', true, 'host', 80, false, '', 'key', ''),
            array_keys($names->getArrayCopy()),
            $names->getArrayCopy(),
        );
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback($connections);
        $ledger = $this->service(ConnectionHealthLedger::class);
        $observe = static function (string $id, ?string $failure, string $at) use ($ledger, $connections): void {
            $connection = array_find($connections(), static fn(Connection $connection): bool => $connection->id === $id);
            self::assertNotNull($connection);
            self::assertTrue($ledger->observe($id, ConnectionHealthLedger::fingerprint($connection), $failure, $at, 1)->isSuccess());
        };
        $clock = new SettableMonotonicClock();
        $make = fn(): HealthNotificationDuty => new HealthNotificationDuty(
            $clock,
            new SystemHealthService([new ConnectionAvailabilityHealthCheck($registry, $ledger, $this->service(DateFormatterFactory::class), $this->service(ResultHandler::class))], new InMemoryNoticeRepository(), $this->service(ResultHandler::class)),
            $this->service(NotificationSeenHealthIssueRepository::class),
            $this->service(NotificationOutbox::class),
            $this->service(\App\Config\Loading\ConfigSettingsHydrator::class),
            $this->config,
            $this->service(ResultHandler::class),
        );
        $duty = $make();
        $told = 0;

        return [
            static function (string $id, string $at) use ($observe): void {
                $observe($id, null, substr($at, 0, -2) . '00');
                $observe($id, 'The service refused its API key.', $at);
            },
            static fn(string $id, string $at) => $observe($id, null, $at),
            function (bool $restarted = false) use (&$duty, &$told, $make, $clock): array {
                $duty = $restarted ? $make() : $duty;
                self::assertTrue($duty->tick()->isSuccess());
                $this->service(EventFlusher::class)->flush();
                $clock->advance(SettingsRegistry::NOTIFICATIONS_HEALTH_INTERVAL_SECONDS);
                $titles = array_map(fn(NotificationDelivery $d): mixed => $this->field($d, 'data', 'issue', 'title'), $this->deliveries());
                $new = array_slice($titles, $told);
                $told = count($titles);

                return $new;
            },
            $names,
        ];
    }

    private function remux(): \App\Tasks\Execution\Models\TaskDefinition
    {
        $definition = $this->service(TaskRegistry::class)->get(TaskKeys::of(Remux::class));
        self::assertNotNull($definition);

        return $definition;
    }

    private function seedAddedTitle(int $id, string $title, string $path, int $libraryId): void
    {
        $this->insert('media_titles', ['id' => $id, 'title' => $title, 'title_path' => $path, 'created_at' => '2026-11-03 00:00:00', 'updated_at' => '2026-11-03 00:00:00']);
        $this->insert('media_items', ['id' => $id * 10, 'media_title_id' => $id, 'created_at' => '2026-11-03 00:00:00', 'updated_at' => '2026-11-03 00:00:00']);
        $this->insert('media_files', [
            'id' => $id * 100, 'media_item_id' => $id * 10, 'library_id' => $libraryId, 'file_path' => $path . '/episode.mkv',
            'filename' => 'episode.mkv', 'file_extension' => 'mkv', 'file_size' => 1024, 'file_mtime' => 1, 'created_at' => '2026-11-03 00:00:00',
        ]);
    }

    /**
     * The target's deliveries oldest first, each body checked against its schema.
     *
     * @return list<NotificationDelivery>
     */
    private function deliveries(): array
    {
        $listed = $this->service(NotificationDeliveryRepository::class)->listForTarget($this->targetId, 2000);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        $deliveries = array_reverse($listed->getValue());
        foreach ($deliveries as $delivery) {
            $errors = OpenApiResponseValidator::schemaErrors(
                json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR),
                '/webhooks/' . $delivery->eventKind . '/post/requestBody/content/application~1json/schema',
            );
            self::assertSame([], $errors, $delivery->eventKind . " does not match its schema:\n  " . implode("\n  ", $errors) . "\n" . $delivery->body);
        }

        return $deliveries;
    }

    private function field(NotificationDelivery $delivery, string|int ...$path): mixed
    {
        $value = json_decode($delivery->body, true, 512, JSON_THROW_ON_ERROR);
        foreach ($path as $segment) {
            self::assertIsArray($value);
            self::assertArrayHasKey($segment, $value);
            $value = $value[$segment];
        }

        return $value;
    }
}
