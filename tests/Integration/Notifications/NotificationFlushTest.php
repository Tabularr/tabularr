<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Events\EventFlusher;
use App\Core\Events\OutboxFlush;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\SettingsPath;
use App\Notifications\NotificationConditions;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationScanCounts;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\User\Convert\Remux;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * Raises every event type through the real container, flushes it at the point the Events page
 * flushes, and reads deliveries whose bodies match the `webhooks` section of `api/openapi.yaml`.
 */
final class NotificationFlushTest extends ControllerDatabaseTest
{
    private int $webhookId = 0;
    private int $scriptId = 0;
    private int $offId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // A flush that writes a delivery starts the sender, which would send these rows while
        // the test reads them.
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(\App\Core\Models\Result::successWithBool(false));
        $this->replaceService(NotificationSenderLauncher::class, $launcher);
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'completed']);
        $this->insert('jobs', ['id' => 8, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'failed', 'error_message' => 'The disk is full.']);

        $targets = $this->service(NotificationTargetRepository::class);
        $this->webhookId = $this->created($targets->create('Home Automation', 'webhook', true, [], ['url' => 'https://hooks.invalid/abc'], [['remote' => '/data', 'local' => $this->libraryPath]]));
        $this->scriptId = $this->created($targets->create('Archive Script', 'script', true, [], [], [], 'archive.sh', str_repeat('a', 64)));
        $this->offId = $this->created($targets->create('Switched Off', 'webhook', false, [], []));
        $every = array_fill_keys(array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::subscribable()), []);
        foreach ([$this->webhookId, $this->scriptId, $this->offId] as $id) {
            self::assertTrue($targets->replaceSubscriptions($id, $every)->isSuccess());
        }
    }

    public function testEveryTypeFlushesToADeliveryItsSchemaAccepts(): void
    {
        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));
        $outbox->raise(NotificationEvent::taskFailed(8, 'Remux'));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, TaskKeys::of(Remux::class), 'Remux', 'old.mkv', 2, [1]));
        $outbox->raise(NotificationEvent::titleAdded(1, 'Example & Friends', 'Small library'));
        $outbox->raise(NotificationEvent::scanFinished(7, 'Library Scan', [1], new NotificationScanCounts(3, 1, 0, 0, 0, 1, 1, 0)));
        $outbox->raise(NotificationEvent::healthAlert(new HealthIssue('tool.ffmpeg', HealthSeverity::Error, 'FFmpeg is missing', 'Install FFmpeg.')));
        $outbox->raise(NotificationEvent::episodeMismatch('01KB0000000000000000000000', 'Plex', 2, 1, 1, ['Some Show S01E02']));
        $outbox->raise(NotificationEvent::updateAvailable('0.1.0.9177-beta', '0.1.0.9205-beta', 'beta', null));
        $outbox->raise(NotificationEvent::test($this->webhookId, 'Home Automation'));

        $this->service(EventFlusher::class)->flush();

        $webhook = $this->deliveries($this->webhookId);
        $script = $this->deliveries($this->scriptId);
        self::assertSame(array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::cases()), array_keys($webhook));
        self::assertSame(array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::subscribable()), array_keys($script));
        self::assertSame([], $this->deliveries($this->offId), 'A switched-off target received a notification.');

        foreach ([...array_values($webhook), ...array_values($script)] as $delivery) {
            self::assertSame(NotificationDeliveryState::Pending, $delivery->state);
            self::assertNotNull($delivery->nextAttemptAt);
            $errors = OpenApiResponseValidator::schemaErrors(
                json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR),
                '/webhooks/' . $delivery->eventKind . '/post/requestBody/content/application~1json/schema',
            );
            self::assertSame([], $errors, $delivery->eventKind . " does not match its schema:\n  " . implode("\n  ", $errors) . "\n" . $delivery->body);
        }
        self::assertSame($webhook['task.failed']->eventId, $script['task.failed']->eventId, 'One event has one id across its targets.');
        self::assertSame('The disk is full.', $this->field($webhook['task.failed'], 'data', 'job', 'errorMessage'));
        self::assertSame('v1', $this->field($webhook['test'], 'apiVersion'));
    }

    /**
     * The flush writes the names a message shows beside the ids, as they are when it writes,
     * and a task's target paths as they are after the run. Every body still matches its schema.
     */
    public function testTheEnvelopeCarriesTheNamesAndTheAfterRunPaths(): void
    {
        $old = $this->libraryPath . '/Example/old.mkv';
        $this->db->exec('UPDATE media_files SET library_id = 1');
        StoredRuns::open($this->db);
        $this->insert('stored_runs', ['id' => 9, 'task_key' => TaskKeys::of(Remux::class), 'status' => 'completed', 'target_paths_json' => (string) json_encode([$old, $this->libraryPath . '/Other'])]);
        $this->db->exec('INSERT INTO "runtime"."job_files" (job_id, media_file_id, file_path, new_media_file_id, status) VALUES (9, 2, ' . "'" . $old . "'" . ", 1, 'completed')");
        $this->insert('media_volumes', ['id' => 3, 'media_title_id' => 1, 'number' => 1, 'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00']);
        $this->insert('media_entries', ['id' => 4, 'media_volume_id' => 3, 'media_title_id' => 1, 'number' => 26, 'name' => 'Footsteps', 'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00']);
        $this->insert('media_entry_items', ['media_item_id' => 10, 'media_entry_id' => 4, 'media_title_id' => 1, 'position' => 1, 'created_at' => '2026-08-31 00:00:00']);
        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::taskFinished(9, 'Remux'));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 9, TaskKeys::of(Remux::class), 'Remux', 'old.mkv', 2, [1]));
        $outbox->raise(NotificationEvent::titleAdded(1, 'Example & Friends', 'Small library'));
        $outbox->raise(NotificationEvent::scanFinished(7, 'Library Scan', [1, 99], new NotificationScanCounts(3, 1, 0, 0, 0, 1, 1, 0)));

        $this->service(EventFlusher::class)->flush();

        $webhook = $this->deliveries($this->webhookId);
        self::assertSame([$this->libraryPath . '/Example/episode.mkv', $this->libraryPath . '/Other'], $this->field($webhook['task.finished'], 'data', 'targetPathsAfterRun'));
        self::assertSame('Remux', $this->field($webhook['file.changed'], 'data', 'taskName'));
        self::assertSame(['id' => 1, 'kind' => 'series', 'name' => 'Example & Friends', 'year' => 2026], $this->field($webhook['file.changed'], 'data', 'title'));
        self::assertSame([['id' => 4, 'volumeNumber' => 1, 'volumeRelease' => null, 'number' => 26, 'name' => 'Footsteps']], $this->field($webhook['file.changed'], 'data', 'entries'));
        self::assertSame(['key' => 'small', 'name' => 'Small library'], $this->field($webhook['file.changed'], 'data', 'library'));
        self::assertSame(['key' => 'small', 'name' => 'Small library'], $this->field($webhook['title.added'], 'data', 'library'));
        self::assertSame([['key' => 'small', 'name' => 'Small library']], $this->field($webhook['scan.finished'], 'data', 'libraries'), 'A library that is gone is left out.');
        foreach ($webhook as $delivery) {
            $errors = OpenApiResponseValidator::schemaErrors(
                json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR),
                '/webhooks/' . $delivery->eventKind . '/post/requestBody/content/application~1json/schema',
            );
            self::assertSame([], $errors, $delivery->eventKind . " does not match its schema:\n  " . implode("\n  ", $errors));
        }
    }

    /** A song on another release's disc names that release, because the album holds that disc number twice. */
    public function testAChangedSongNamesTheReleaseOfItsDisc(): void
    {
        $now = '2026-08-31 00:00:00';
        $this->insert('media_volumes', ['id' => 3, 'media_title_id' => 1, 'number' => 1, 'edition' => '', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_volumes', ['id' => 5, 'media_title_id' => 1, 'number' => 1, 'edition' => 'Deluxe Edition', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entries', ['id' => 4, 'media_volume_id' => 5, 'media_title_id' => 1, 'number' => 2, 'name' => 'Footsteps', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_entry_items', ['media_item_id' => 10, 'media_entry_id' => 4, 'media_title_id' => 1, 'position' => 1, 'created_at' => $now]);
        $this->service(NotificationOutbox::class)->raise(NotificationEvent::fileChanged('renamed', 7, TaskKeys::of(Remux::class), 'Remux', 'old.flac', 2, [1]));

        $this->service(EventFlusher::class)->flush();

        $delivery = $this->deliveries($this->webhookId)['file.changed'];
        self::assertSame(
            [['id' => 4, 'volumeNumber' => 1, 'volumeRelease' => 'Deluxe Edition', 'number' => 2, 'name' => 'Footsteps']],
            $this->field($delivery, 'data', 'entries'),
        );
        self::assertSame([], OpenApiResponseValidator::schemaErrors(
            json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR),
            '/webhooks/file.changed/post/requestBody/content/application~1json/schema',
        ));
    }

    /** A script runs on the server and reads its paths, and a webhook reads them through its own rules. */
    public function testEachTargetReadsPathsInItsOwnDialect(): void
    {
        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, TaskKeys::of(Remux::class), 'Remux', 'old.mkv', 2, [1]));
        $outbox->raise(NotificationEvent::titleAdded(1, 'Example & Friends', 'Small library'));

        $this->service(EventFlusher::class)->flush();

        $webhook = $this->deliveries($this->webhookId);
        $script = $this->deliveries($this->scriptId);
        self::assertSame('/data/Example/episode.mkv', $this->field($webhook['file.changed'], 'data', 'files', 0, 'path'));
        self::assertSame($this->libraryPath . '/Example/episode.mkv', $this->field($script['file.changed'], 'data', 'files', 0, 'path'));
        self::assertSame('/data/Example', $this->field($webhook['title.added'], 'data', 'title', 'path'));
        self::assertSame($this->libraryPath . '/Example', $this->field($script['title.added'], 'data', 'title', 'path'));
    }

    public function testATargetPastItsPendingLimitDropsAndWarnsOnce(): void
    {
        $this->seedPending($this->webhookId, SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT);
        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));

        $this->service(EventFlusher::class)->flush();

        self::assertSame([], $this->rows($this->webhookId));
        self::assertCount(2, $this->rows($this->scriptId));
        self::assertContains('Dropped 2 notifications for Home Automation because 1,000 are waiting.', $this->warnings());
    }

    /**
     * A run that writes batch by batch reports its drops once per target at its end, with the
     * run's total, rather than once per batch.
     */
    public function testMidRunDropsAreOneWarningAtTheNextFullFlush(): void
    {
        $this->seedPending($this->webhookId, SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT);
        $outbox = $this->service(NotificationOutbox::class);
        $flush = $this->service(OutboxFlush::class);
        foreach ([2, 1] as $batch) {
            for ($i = 0; $i < $batch; $i++) {
                $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));
            }
            $flush->flushDuringRun();
        }

        self::assertCount(3, $this->rows($this->scriptId), 'A mid-run flush wrote nothing.');
        self::assertSame([], $this->dropWarnings(), 'A mid-run flush reported its drops.');

        $this->service(EventFlusher::class)->flush();

        self::assertSame(['Dropped 3 notifications for Home Automation because 1,000 are waiting.'], $this->dropWarnings());
    }

    public function testEveryTargetPastThePendingLimitDropsAndWarnsOnce(): void
    {
        $this->seedPending(99, SettingsRegistry::NOTIFICATIONS_PENDING_TOTAL_LIMIT);
        $this->service(NotificationOutbox::class)->raise(NotificationEvent::taskFinished(7, 'Remux'));

        $this->service(EventFlusher::class)->flush();

        self::assertSame([], $this->rows($this->webhookId));
        self::assertSame([], $this->rows($this->scriptId));
        self::assertContains('Dropped 2 notifications because 10,000 are waiting across every target.', $this->warnings());
    }

    /** A body past the limit is stored as failed with its reason and no data, and nothing waits to send it. */
    public function testABodyPastTheSizeLimitIsStoredAsFailed(): void
    {
        $this->db->exec("UPDATE media_titles SET title = '" . str_repeat('x', SettingsRegistry::NOTIFICATIONS_BODY_LIMIT_BYTES) . "' WHERE id = 1");
        $this->service(NotificationOutbox::class)->raise(NotificationEvent::titleAdded(1, 'A long name', 'Small library'));

        $this->service(EventFlusher::class)->flush();

        $delivery = $this->deliveries($this->webhookId)['title.added'];
        self::assertSame(NotificationDeliveryState::Failed, $delivery->state);
        self::assertNull($delivery->nextAttemptAt);
        self::assertSame('The body is 257 KB, over the 256 KB limit.', $delivery->lastError);
        self::assertSame([], OpenApiResponseValidator::schemaErrors(json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR), '/components/schemas/NotificationEnvelope'));
    }

    /** Each subscription's conditions decide at the flush which of its events become deliveries. */
    public function testConditionsKeepTheEventsThatMeetThemAndDropTheRest(): void
    {
        $remux = TaskKeys::of(Remux::class);
        self::assertTrue($this->service(NotificationTargetRepository::class)->replaceSubscriptions($this->webhookId, [
            'task.finished' => [NotificationConditions::TASKS => [$remux], NotificationConditions::STARTED_BY => NotificationConditions::STARTED_BY_PERSON, NotificationConditions::CHANGED_ONLY => true],
            'file.changed'  => [NotificationConditions::LIBRARIES => [2], NotificationConditions::CHANGES => ['renamed']],
            'scan.finished' => [NotificationConditions::CHANGED_ONLY => true],
            'health.alert'  => [NotificationConditions::SEVERITY => HealthSeverity::Error->value],
        ])->isSuccess());

        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux', 'held', $remux, true, true));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux', 'started by the app', $remux, false, true));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux', 'changed nothing', $remux, true, false));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux', 'another task', 'f00dcafe', true, true));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux', 'unknown change', $remux, true, null));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, $remux, 'Remux', 'held.mkv', 2, [1], 2));
        $outbox->raise(NotificationEvent::fileChanged('moved', 7, $remux, 'Remux', 'moved.mkv', 2, [1], 2));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, $remux, 'Remux', 'elsewhere.mkv', 2, [1], 3));
        $outbox->raise(NotificationEvent::scanFinished(7, 'Library Scan', [1], new NotificationScanCounts(3, 1, 0, 0, 0, 0, 0, 0), 'found something'));
        $outbox->raise(NotificationEvent::scanFinished(7, 'Library Scan', [1], new NotificationScanCounts(3, 0, 0, 0, 0, 0, 0, 0), 'found nothing'));
        $outbox->raise(NotificationEvent::healthAlert(new HealthIssue('tool.ffmpeg', HealthSeverity::Error, 'FFmpeg is missing', 'Install FFmpeg.')));
        $outbox->raise(NotificationEvent::healthAlert(new HealthIssue('disk.low', HealthSeverity::Warning, 'Disk space is low', 'Free some space.')));

        $this->service(EventFlusher::class)->flush();

        $kept = array_map(fn(NotificationDelivery $d): string => $d->eventKind . ': ' . $this->message($d), $this->rows($this->webhookId));
        sort($kept);
        self::assertSame([
            "file.changed: 'Remux' renamed held.mkv.",
            'health.alert: ' . SettingsPath::Status->value . ' lists an issue: FFmpeg is missing.',
            'scan.finished: found something',
            'task.finished: held',
            'task.finished: unknown change',
        ], $kept);
        // The script target stores no conditions, so it takes the defaults, which skip the run
        // and the scan that changed nothing.
        self::assertCount(10, $this->rows($this->scriptId));
    }

    /** A subject the readers cannot find is skipped, and the flush still writes the rest. */
    public function testAMissingSubjectIsSkipped(): void
    {
        $outbox = $this->service(NotificationOutbox::class);
        $outbox->raise(NotificationEvent::titleAdded(999, 'A title that is gone', 'Small library'));
        $outbox->raise(NotificationEvent::taskFinished(7, 'Remux'));

        $this->service(EventFlusher::class)->flush();

        self::assertSame(['task.finished'], array_keys($this->deliveries($this->webhookId)));
    }

    /**
     * A run's summary names its title only when every file belongs to it: a file in no title
     * or another title's file names none. The query takes a run of any size in one statement.
     */
    public function testTheFilesOfOneTitleNameIt(): void
    {
        $this->seedTitle(2, 'Another Title', $this->libraryPath . '/Another');
        $this->seedFile(4, 2, $this->libraryPath . '/Another/a.mkv');
        $this->insert('media_files', ['id' => 5, 'media_item_id' => null, 'file_path' => $this->libraryPath . '/loose.mkv', 'filename' => 'loose.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => '2026-08-31 00:00:00']);
        $payloads = $this->service(NotificationPayloads::class);

        self::assertSame([1], $payloads->titlesOf([1, 2, 3])->getValue(), 'A trashed version still names its title.');
        self::assertSame([1], $payloads->titlesOf([...range(1, 3), ...range(100, 40_100)])->getValue(), 'Ids no file has are no title.');
        self::assertSame([1, 2], self::sorted($payloads->titlesOf([1, 4])->getValue()));
        self::assertSame([null, 1], self::sorted($payloads->titlesOf([1, 5])->getValue()));
        self::assertSame([], $payloads->titlesOf([])->getValue());
        self::assertCount(2, $payloads->titlesOf([1, 4, 5])->getValue(), 'Two titles are as many as a summary needs.');
    }

    /**
     * @param list<int|null> $titles
     * @return list<int|null>
     */
    private static function sorted(array $titles): array
    {
        sort($titles);

        return $titles;
    }

    /** @param \App\Core\Models\Result<int> $created */
    private function created(\App\Core\Models\Result $created): int
    {
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    /** @return array<string, NotificationDelivery> event kind => delivery */
    private function deliveries(int $targetId): array
    {
        $byKind = [];
        foreach (array_reverse($this->rows($targetId)) as $delivery) {
            $byKind[$delivery->eventKind] = $delivery;
        }

        return $byKind;
    }

    /** @return list<NotificationDelivery> newest first */
    private function rows(int $targetId): array
    {
        $listed = $this->service(NotificationDeliveryRepository::class)->listForTarget($targetId, 2000);
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        return array_values(array_filter($listed->getValue(), static fn(NotificationDelivery $d): bool => !str_starts_with($d->eventId, 'seeded-')));
    }

    private function seedPending(int $targetId, int $count): void
    {
        self::assertTrue($this->db->exec('BEGIN'));
        for ($i = 0; $i < $count; $i++) {
            $this->insert('runtime.notification_deliveries', [
                'event_id' => 'seeded-' . $targetId . '-' . $i, 'event_kind' => 'task.finished', 'target_id' => $targetId,
                'body_json' => '{}', 'state' => 'pending', 'created_at' => '2026-11-03 00:00:00',
            ]);
        }
        self::assertTrue($this->db->exec('COMMIT'));
    }

    private function message(NotificationDelivery $delivery): string
    {
        $message = $this->field($delivery, 'message');
        self::assertIsString($message);

        return $message;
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

    /** @return list<string> */
    private function dropWarnings(): array
    {
        return array_values(array_filter($this->warnings(), static fn(string $message): bool => str_starts_with($message, 'Dropped ')));
    }

    /** @return list<string> */
    private function warnings(): array
    {
        $logger = $this->service(LoggerInterface::class);
        self::assertInstanceOf(SpyLogger::class, $logger);

        return $logger->messagesAt(LogLevel::Warning);
    }
}
