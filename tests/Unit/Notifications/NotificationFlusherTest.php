<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Notifications\ChatFact;
use App\Notifications\ChatNotification;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryWrite;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationFlusher;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationSenderLauncher;
use App\Notifications\NotificationSubscription;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Notifications\FixedPosters;

/**
 * The flusher reports what the outbox dropped, writes nothing for an empty outbox, starts the
 * sender only after it wrote a delivery, and sends a chat target one summary per run.
 */
final class NotificationFlusherTest extends TestCase
{
    private const int WEBHOOK = 1;
    private const int DISCORD = 2;

    /** @var list<list<NotificationDeliveryDraft>> the drafts of each write, in order */
    private array $writes = [];

    /** @var list<array<mixed>> the file ids of each title read, in order */
    private array $titleReads = [];

    /** The title {@see NotificationPayloads::titlesOf()} answers, or null for files of several titles. */
    private ?int $title = null;

    /** How many deliveries each write drops. */
    private int $dropped = 0;

    private bool $writeFails = false;

    /** Whether a render fails, as it does once the file row a change names is gone. */
    private bool $renderFails = false;

    private string $titlePath = '';

    public function testAChatTargetReceivesARunsFileChangesAsOneSummary(): void
    {
        [$outbox, $flusher] = $this->flusher();
        foreach (['a.mkv', 'b.mkv'] as $name) {
            $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Replace Special Characters in Filenames', $name, 1, [2]));
        }
        $flusher->flushDuringRun();
        foreach (['c.mkv' => 'renamed', 'd.mkv' => 'moved', 'e.mkv' => 'renamed'] as $name => $change) {
            $outbox->raise(NotificationEvent::fileChanged($change, 7, 'f00d', 'Replace Special Characters in Filenames', $name, 1, [2]));
        }
        $flusher->flushDuringRun();

        self::assertSame([[self::WEBHOOK, self::WEBHOOK], [self::WEBHOOK, self::WEBHOOK, self::WEBHOOK]], $this->targetsOfEachWrite());

        $outbox->raise(NotificationEvent::taskFinished(7, 'Replace Special Characters in Filenames'));
        $flusher->flush();

        $end = $this->writes[2];
        self::assertSame([self::DISCORD, self::WEBHOOK, self::DISCORD], array_map(static fn(NotificationDeliveryDraft $draft): int => $draft->targetId, $end));
        $summary = Json::decodeObjectOrEmpty($end[0]->body);
        self::assertSame("'Replace Special Characters in Filenames' changed 5 files: a.mkv, b.mkv, c.mkv, and 2 more.", $summary['message'] ?? null);
        self::assertSame(['files' => 5, 'fileNames' => ['a.mkv', 'b.mkv', 'c.mkv'], 'changes' => ['renamed' => 4, 'moved' => 1]], self::data($end[0])['summary'] ?? null);

        $chat = ChatNotification::fromEnvelope($end[0]->body, new AppAddress(self::createStub(Config::class)));
        self::assertNotNull($chat);
        self::assertSame('Files Changed by Task: Replace Special Characters in Filenames', $chat->title);
        self::assertEquals([new ChatFact('Change', '4 renamed, 1 moved')], $chat->facts);

        $flusher->flush();
        self::assertCount(3, $this->writes, 'A run sends its summary once.');
    }

    /** What a raise site records as named has to be kept first, and kept once. */
    public function testAnEventIsKeptAtOnceAndOnlyWhenEveryTargetHasIt(): void
    {
        [$outbox, $flusher] = $this->flusher();
        $outbox->raise(NotificationEvent::taskFinished(7, 'Replace Special Characters in Filenames'));
        $event = NotificationEvent::taskFinished(8, 'Replace Special Characters in Filenames');

        self::assertTrue($flusher->keep($event));
        self::assertSame([[self::WEBHOOK, self::DISCORD]], $this->targetsOfEachWrite(), 'What the outbox holds waits for its flush.');
        self::assertSame($event->id, $this->writes[0][0]->eventId);

        $this->renderFails = true;
        self::assertFalse($flusher->keep($event), 'A target would miss it.');
        $this->renderFails = false;
        $this->dropped = 1;
        self::assertFalse($flusher->keep($event), 'A target holds too many already.');
        $this->dropped = 0;
        $this->writeFails = true;
        self::assertFalse($flusher->keep($event));
        $this->writeFails = false;

        putenv('APP_DISABLE_JOBS=1');
        try {
            self::assertFalse($flusher->keep($event), 'A preview writes none.');
        } finally {
            putenv('APP_DISABLE_JOBS');
        }
    }

    /** A preview's events are dropped, so none waits in the shared data root for a later server. */
    public function testAServerThatRunsNoJobsWritesNoDelivery(): void
    {
        [$outbox, $flusher] = $this->flusher();
        $outbox->raise(NotificationEvent::taskFinished(7, 'Replace Special Characters in Filenames'));

        putenv('APP_DISABLE_JOBS=1');
        try {
            $flusher->flush();
        } finally {
            putenv('APP_DISABLE_JOBS');
        }
        self::assertSame([], $this->writes);

        $flusher->flush();
        self::assertSame([], $this->writes, 'The dropped event is not written later either.');
    }

    public function testARunThatChangedOneFileSendsThatFilesOwnEvent(): void
    {
        [$outbox, $flusher] = $this->flusher();
        $change = NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Replace Special Characters in Filenames', 'a.mkv', 1, [2]);
        $outbox->raise($change);
        $flusher->flushDuringRun();
        $flusher->flush();

        self::assertSame([[self::WEBHOOK], [self::DISCORD]], $this->targetsOfEachWrite());
        self::assertSame($change->id, $this->writes[1][0]->eventId);
        self::assertSame("'Replace Special Characters in Filenames' renamed a.mkv.", Json::decodeObjectOrEmpty($this->writes[1][0]->body)['message'] ?? null);
    }

    /**
     * A summary whose files all belong to one title names it, read once for the run's files,
     * so the message carries that title's poster. Files of several titles name none.
     */
    public function testASummaryOfOneTitlesFilesCarriesItsPoster(): void
    {
        $this->title = 501;
        [$outbox, $flusher] = $this->flusher();
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Replace Special Characters in Filenames', 'a.mkv', 1, [2]));
        $outbox->raise(NotificationEvent::fileChanged('trashed', 7, 'f00d', 'Replace Special Characters in Filenames', 'b.mkv', 3, []));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Replace Special Characters in Filenames', 'c.mkv', 4, [2]));
        $flusher->flush();

        self::assertSame([[2, 3]], $this->titleReads, 'One read for the produced and the trashed files.');
        $summary = $this->writes[0][0];
        self::assertSame(['id' => 501], self::data($summary)['title'] ?? null);
        $posters = new FixedPosters(FixedPosters::png());
        $chat = ChatNotification::fromEnvelope($summary->body, new AppAddress(self::createStub(Config::class)), $posters);
        self::assertSame([501], $posters->asked);
        self::assertNotNull($chat?->poster);

        $this->title = null;
        $outbox->raise(NotificationEvent::fileChanged('renamed', 8, 'f00d', 'Replace Special Characters in Filenames', 'a.mkv', 1, [2]));
        $outbox->raise(NotificationEvent::fileChanged('renamed', 8, 'f00d', 'Replace Special Characters in Filenames', 'd.mkv', 5, [6]));
        $flusher->flush();

        self::assertArrayNotHasKey('title', self::data($this->writes[1][0]), 'Files of several titles send no poster.');
    }

    /**
     * The titles of a long run are read a batch at a time as the batches fill, and the summary
     * names a title only when every batch found that one title.
     */
    public function testALongRunsTitleIsReadABatchAtATime(): void
    {
        $this->title = 501;
        [$outbox, $flusher] = $this->flusher([self::DISCORD]);
        $batch = SettingsRegistry::NOTIFICATION_SUMMARY_TITLE_BATCH;
        for ($file = 1; $file <= $batch + 2; $file++) {
            $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Rename Files', 'f' . $file . '.mkv', $file, [100_000 + $file]));
            if ($file === $batch) {
                $flusher->flushDuringRun();
                self::assertSame([$batch], array_map(count(...), $this->titleReads), 'A full batch is read at the flush that fills it.');
                $this->title = 502;
            }
        }
        $flusher->flush();
        self::assertSame([$batch, 2], array_map(count(...), $this->titleReads), 'The rest is read when the run ends.');
        $summary = array_values(array_filter(end($this->writes) ?: [], static fn(NotificationDeliveryDraft $draft): bool => $draft->targetId === self::DISCORD))[0];
        $counts = self::data($summary)['summary'] ?? null;
        self::assertIsArray($counts);
        self::assertSame($batch + 2, $counts['files'] ?? null);
        self::assertArrayNotHasKey('title', self::data($summary), 'Files of two titles name none.');
    }

    /**
     * A one-file run's message is rendered when it is held, so a later step of the run that
     * removes the file's row cannot drop it, and it names what was true at the change.
     */
    public function testAOneFileRunIsRenderedWhenItIsHeld(): void
    {
        [$outbox, $flusher] = $this->flusher();
        $outbox->raise(NotificationEvent::fileChanged('renamed', 7, 'f00d', 'Replace Special Characters in Filenames', 'a.mkv', 1, [2]));
        $flusher->flushDuringRun();
        $this->renderFails = true;
        $flusher->flush();

        self::assertSame([[self::WEBHOOK], [self::DISCORD]], $this->targetsOfEachWrite());
        self::assertSame(['id' => 501], self::data($this->writes[1][0])['title'] ?? null);
    }

    public function testEachRunAndEachChatTargetGetsItsOwnSummary(): void
    {
        [$outbox, $flusher] = $this->flusher([self::DISCORD, 3]);
        foreach ([7, 7, 8, 8, 8] as $jobId) {
            $outbox->raise(NotificationEvent::fileChanged('renamed', $jobId, 'f00d', 'Replace Special Characters in Filenames', 'a.mkv', 1, [2]));
        }
        $flusher->flush();

        $messages = array_map(static fn(NotificationDeliveryDraft $draft): string => $draft->targetId . ' ' . Cast::toInt(self::data($draft)['jobId'] ?? 0), $this->writes[0]);
        self::assertSame(['2 7', '3 7', '2 8', '3 8', '1 7', '1 7', '1 8', '1 8', '1 8'], $messages, 'The summaries go ahead of the webhook events of the same flush.');
    }

    public function testWhatTheOutboxDroppedIsOneWarning(): void
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('isWanted')->willReturn(true);
        $targets->method('all')->willReturn(Result::successWithArray([]));
        $targets->method('enabledSubscriptions')->willReturn(Result::successWithArray([]));
        $deliveries = $this->createMock(NotificationDeliveryRepository::class);
        $deliveries->expects(self::once())->method('insertDrafts')->with([])
            ->willReturn(Result::successWithObject(new NotificationDeliveryWrite(0, [], 0)));
        $outbox = new NotificationOutbox($targets);
        for ($i = 0; $i < SettingsRegistry::NOTIFICATIONS_OUTBOX_LIMIT + 2; $i++) {
            $outbox->raise(NotificationEvent::taskFinished(1, 'Remux'));
        }
        $logger = new SpyLogger();
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::never())->method('startIfIdle');

        (new NotificationFlusher($outbox, $targets, $deliveries, self::createStub(NotificationPayloads::class), $launcher, new NotificationTargetTypes([], []), new ResultHandler($logger), $logger))->flush();

        self::assertSame(['Dropped 2 notifications because 1,000 were raised before they could be written.'], $logger->messagesAt(LogLevel::Warning));
    }

    public function testAnEmptyOutboxReadsAndWritesNothing(): void
    {
        $targets = $this->createMock(NotificationTargetRepository::class);
        $targets->expects(self::never())->method('all');
        $deliveries = $this->createMock(NotificationDeliveryRepository::class);
        $deliveries->expects(self::never())->method('insertDrafts');
        $logger = new SpyLogger();

        (new NotificationFlusher(new NotificationOutbox($targets), $targets, $deliveries, self::createStub(NotificationPayloads::class), self::createStub(NotificationSenderLauncher::class), new NotificationTargetTypes([], []), new ResultHandler($logger), $logger))->flush();

        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
    }

    public function testAFlushThatWroteADeliveryStartsTheSender(): void
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('isWanted')->willReturn(true);
        $targets->method('all')->willReturn(Result::successWithArray([]));
        $targets->method('enabledSubscriptions')->willReturn(Result::successWithArray([]));
        $deliveries = self::createStub(NotificationDeliveryRepository::class);
        $deliveries->method('insertDrafts')->willReturn(Result::successWithObject(new NotificationDeliveryWrite(1, [], 0)));
        $outbox = new NotificationOutbox($targets);
        $outbox->raise(NotificationEvent::taskFinished(1, 'Remux'));
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::once())->method('startIfIdle')->willReturn(Result::successWithBool(true));
        $logger = new SpyLogger();

        (new NotificationFlusher($outbox, $targets, $deliveries, self::createStub(NotificationPayloads::class), $launcher, new NotificationTargetTypes([], []), new ResultHandler($logger), $logger))->flush();
    }

    /**
     * An outbox and a flusher whose webhook and Discord targets, and any other Discord ids
     * named, receive every file change and task end, writing into {@see $writes}.
     *
     * @param list<int> $discordIds
     * @return array{0: NotificationOutbox, 1: NotificationFlusher}
     */
    private function flusher(array $discordIds = [self::DISCORD]): array
    {
        $targets = [new NotificationTarget(self::WEBHOOK, 'Hook', WebhookTargetModule::KIND, true, [], [], [], null, null, '', '')];
        foreach ($discordIds as $id) {
            $targets[] = new NotificationTarget($id, 'Discord ' . $id, DiscordTargetModule::KIND, true, [], [], [], null, null, '', '');
        }
        $subscriptions = [];
        foreach ($targets as $target) {
            $subscriptions[] = new NotificationSubscription($target->id, 'file.changed', []);
            $subscriptions[] = new NotificationSubscription($target->id, 'task.finished', ['changedOnly' => false]);
        }
        $repository = self::createStub(NotificationTargetRepository::class);
        $repository->method('isWanted')->willReturn(true);
        $repository->method('all')->willReturn(Result::successWithArray($targets));
        $repository->method('enabledSubscriptions')->willReturn(Result::successWithArray($subscriptions));
        $deliveries = self::createStub(NotificationDeliveryRepository::class);
        $deliveries->method('insertDrafts')->willReturnCallback(function (array $drafts): Result {
            $this->writes[] = array_values(array_filter($drafts, static fn(mixed $draft): bool => $draft instanceof NotificationDeliveryDraft));
            return $this->writeFails ? Result::databaseFailure('Locked.') : Result::successWithObject(new NotificationDeliveryWrite(count($drafts), [], $this->dropped));
        });
        $payloads = self::createStub(NotificationPayloads::class);
        $payloads->method('render')->willReturnCallback(fn(NotificationEvent $event): Result => $this->renderFails
            ? Result::fileNotFoundFailure('No file has the ID 2.')
            : Result::successWithArray(['jobId' => $event->subject['jobId'] ?? null, 'title' => ['id' => 501, ...($this->titlePath === '' ? [] : ['path' => $this->titlePath])]]));
        $payloads->method('titlesOf')->willReturnCallback(function (array $fileIds): Result {
            $this->titleReads[] = $fileIds;
            return Result::successWithArray($this->title === null ? [1, 2] : [$this->title]);
        });
        $launcher = self::createStub(NotificationSenderLauncher::class);
        $launcher->method('startIfIdle')->willReturn(Result::successWithBool(true));
        $types = new NotificationTargetTypes(
            [WebhookTargetModule::class, DiscordTargetModule::class],
            [WebhookTargetSender::class => new WebhookTargetSender(), DiscordTargetSender::class => new DiscordTargetSender(new AppAddress(self::createStub(Config::class)), new FixedPosters())],
        );
        $logger = new SpyLogger();
        $outbox = new NotificationOutbox($repository);

        return [$outbox, new NotificationFlusher($outbox, $repository, $deliveries, $payloads, $launcher, $types, new ResultHandler($logger), $logger)];
    }

    /** @return array<mixed> the `data` of a draft's envelope */
    private static function data(NotificationDeliveryDraft $draft): array
    {
        $data = Json::decodeObjectOrEmpty($draft->body)['data'] ?? null;
        self::assertIsArray($data);

        return $data;
    }

    /** @return list<list<int>> */
    private function targetsOfEachWrite(): array
    {
        return array_map(static fn(array $drafts): array => array_map(static fn(NotificationDeliveryDraft $draft): int => $draft->targetId, $drafts), $this->writes);
    }

    /** A file name that is not UTF-8 reaches the receiver with U+FFFD in it, and drops nothing. */
    public function testANameThatIsNotUtf8IsSentCleaned(): void
    {
        $this->titlePath = "/media/Am\xE9lie";
        [$outbox, $flusher] = $this->flusher();
        $outbox->raise(NotificationEvent::taskFinished(7, "Renamed Film \xE9.mkv"));

        $flusher->flush();

        self::assertNotSame([], $this->writes);
        $title = self::data($this->writes[0][0])['title'];
        self::assertSame(['id' => 501, 'path' => "/media/Am\u{FFFD}lie"], $title);
    }
}
