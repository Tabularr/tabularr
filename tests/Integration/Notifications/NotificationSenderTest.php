<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppAddress;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationAttempt;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryDraft;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationSender;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use App\Realtime\Mercure\Events\NotificationDeliveredEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;
use Tests\Support\Notifications\LongLimitTargetModule;
use Tests\Support\Notifications\LongLimitTargetSender;
use Tests\Support\Notifications\ScriptedPostClient;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The sender against the real tables, with an HTTP client that answers from a script: the
 * order per target, the round's concurrency, the claims and their per-target cutoff, the
 * failures that never send, pruning and the pending cap.
 */
final class NotificationSenderTest extends ControllerDatabaseTest
{
    use BuildsDestinationPolicy;

    private const string DISCORD = 'https://discord.com/api/webhooks/123456789012345678/AbC-dEf_123';

    private int $now = 0;

    /** The last event number {@see queue()} gave out, so every draft has its own event id. */
    private int $sequence = 0;

    private SpyLogger $logger;

    private ScriptedPostClient $http;

    /** The posters the chat senders ask, or null for one PNG for every title. */
    private ?FixedPosters $posters = null;

    /** @var list<array<string, mixed>> every event the sender published, as its payload */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A minute ahead, because the flush stamps rows with the real clock, and a test that
        // crosses a second under load would otherwise find its own rows not yet due.
        $this->now = time() + 60;
        $this->logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);
        $this->http = new ScriptedPostClient($this->logger, new TlsVerificationPolicy($config), self::destinationPolicy());
    }

    public function testEachTargetReceivesItsDeliveriesInOrderOneAtATime(): void
    {
        $first = $this->webhook('First');
        $second = $this->webhook('Second');
        $a = $this->queue($first, 3);
        $b = $this->queue($second, 2);

        $this->send();

        self::assertSame([[$a[0], $b[0]], [$a[1], $b[1]], [$a[2]]], $this->http->deliveryIdsByRound());
        foreach ([...$a, ...$b] as $id) {
            self::assertSame(NotificationDeliveryState::Delivered, $this->row($id)->state);
        }
    }

    /** Each written result reaches the page, a failure that never sent included, and no address does. */
    public function testEachWrittenResultIsPublishedWithoutTheAddress(): void
    {
        $healthy = $this->webhook('Healthy');
        $off = $this->webhook('Switched Off');
        $sent = $this->queue($healthy, 1);
        $unsent = $this->queue($off, 1);
        self::assertTrue($this->service(NotificationTargetRepository::class)->setEnabled($off, false)->isSuccess());

        $this->send();

        $byDelivery = array_column($this->published, null, 'delivery_id');
        ksort($byDelivery);
        self::assertSame([$sent[0], $unsent[0]], array_keys($byDelivery));
        self::assertSame(['delivered', 'failed'], array_column($byDelivery, 'state'));
        self::assertSame([$healthy, $off], array_column($byDelivery, 'target_id'));
        self::assertNull($byDelivery[$unsent[0]]['status']);
        self::assertSame(MercureEvents::NOTIFICATION_DELIVERED, $this->published[0]['event_type']);
        self::assertStringNotContainsString('hooks.example.test', (string) json_encode($this->published));
    }

    public function testAFailedDeliveryHoldsBackItsTargetsLaterOnes(): void
    {
        $failing = $this->webhook('Failing', 'https://failing.example.test/in');
        $healthy = $this->webhook('Healthy');
        $held = $this->queue($failing, 2);
        $sent = $this->queue($healthy, 2);
        $this->http->answerWith(static fn(string $url): int => str_contains($url, 'failing') ? 500 : 204);

        $this->send();

        $head = $this->row($held[0]);
        self::assertSame(NotificationDeliveryState::Pending, $head->state);
        self::assertSame(1, $head->attempts);
        self::assertSame(DbClock::fromTimestamp($this->now + 60), $head->nextAttemptAt);
        self::assertSame(500, $head->lastStatus);
        self::assertSame('The receiver answered HTTP 500.', $head->lastError);
        self::assertSame(0, $this->row($held[1])->attempts, 'A later delivery overtook a failed one.');
        self::assertSame(NotificationDeliveryState::Delivered, $this->row($sent[1])->state);
        self::assertContains(
            'The task.finished notification to Failing failed and is tried again at ' . DbClock::fromTimestamp($this->now + 60) . ' UTC. The receiver answered HTTP 500.',
            $this->logger->messagesAt(LogLevel::Notice),
        );
        foreach ($this->logger->messagesAt(LogLevel::Notice) as $line) {
            self::assertStringNotContainsString('example.test', $line, 'A log line named a target address.');
        }
    }

    /**
     * A test waits behind nothing, and its success makes the target's waiting events due at
     * once, so they leave in order in the rounds that follow rather than after the retry wait.
     */
    public function testATestSkipsARetryingEventAndItsSuccessReleasesTheQueue(): void
    {
        $target = $this->webhook('Recovered');
        $events = $this->queue($target, 2);
        $this->db->exec("UPDATE runtime.notification_deliveries
            SET attempts = 4, last_status = 503, next_attempt_at = '" . DbClock::fromTimestamp($this->now + 7200) . "',
                failing_since = '" . DbClock::fromTimestamp($this->now - 2160) . "'
            WHERE id = " . $events[0]);
        $test = $this->queue($target, 1, NotificationEventType::Test)[0];

        $this->send();

        self::assertSame([[$test], [$events[0]], [$events[1]]], $this->http->deliveryIdsByRound());
        foreach ([$test, ...$events] as $id) {
            self::assertSame(NotificationDeliveryState::Delivered, $this->row($id)->state);
        }
        self::assertSame(5, $this->row($events[0])->attempts);
    }

    /** A waiting event is released by a success, its failing time cleared, and a delivery in flight is left alone. */
    public function testASuccessReleasesOnlyTheTargetsWaitingDeliveries(): void
    {
        $target = $this->webhook('Back');
        $other = $this->webhook('Other');
        $waiting = $this->queue($target, 2);
        $elsewhere = $this->queue($other, 1)[0];
        $later = DbClock::fromTimestamp($this->now + 1800);
        $this->db->exec("UPDATE runtime.notification_deliveries SET next_attempt_at = '" . $later . "', failing_since = '" . DbClock::fromTimestamp($this->now - 60) . "'");
        $this->db->exec("UPDATE runtime.notification_deliveries SET state = 'claimed' WHERE id = " . $waiting[1]);

        $released = $this->service(NotificationDeliveryRepository::class)->releaseWaiting($target, DbClock::fromTimestamp($this->now));

        self::assertTrue($released->isSuccess(), $released->getMessage());
        self::assertSame(1, $released->getValue());
        self::assertSame(DbClock::fromTimestamp($this->now), $this->row($waiting[0])->nextAttemptAt);
        self::assertNull($this->row($waiting[0])->failingSince);
        self::assertSame($later, $this->row($waiting[1])->nextAttemptAt);
        self::assertSame($later, $this->row($elsewhere)->nextAttemptAt);
    }

    /**
     * The first failed attempt dates the delivery, and when it fails for good the next one in
     * line takes that date, so the target's failing time survives the hand-over.
     */
    public function testAFailingTimeIsKeptAndHandedOnWhenADeliveryFailsForGood(): void
    {
        $target = $this->webhook('Down', 'https://down.example.test/in');
        $queued = $this->queue($target, 2);
        $this->http->answerWith(static fn(): int => 500);

        $this->send();
        $first = DbClock::fromTimestamp($this->now);
        self::assertSame($first, $this->row($queued[0])->failingSince);
        self::assertNull($this->row($queued[1])->failingSince);

        $this->now += 30000;
        $this->db->exec("UPDATE runtime.notification_deliveries
            SET attempts = 5, next_attempt_at = '" . DbClock::fromTimestamp($this->now) . "', created_at = '" . DbClock::fromTimestamp($this->now - 30000) . "'
            WHERE id = " . $queued[0]);
        $this->db->exec("UPDATE runtime.notification_deliveries SET created_at = '" . DbClock::fromTimestamp($this->now) . "', next_attempt_at = '" . DbClock::fromTimestamp($this->now + 1) . "' WHERE id = " . $queued[1]);
        $this->send();

        self::assertSame(NotificationDeliveryState::Failed, $this->row($queued[0])->state);
        self::assertSame($first, $this->row($queued[1])->failingSince);
    }

    public function testARoundSendsToAtMostFourTargets(): void
    {
        $ids = [];
        for ($index = 1; $index <= 6; $index++) {
            $ids[] = $this->queue($this->webhook('Target ' . $index), 1)[0];
        }

        $this->send();

        self::assertSame(SettingsRegistry::NOTIFICATIONS_WEBHOOK_CONCURRENCY, 4);
        self::assertSame([array_slice($ids, 0, 4), array_slice($ids, 4)], $this->http->deliveryIdsByRound());
    }

    /**
     * Both claims are 100 seconds old. That is past a webhook's 15-second limit and the
     * margin, so the webhook's delivery is claimed again and sent, and within the long
     * limit's 600 seconds, so that one stays with the sender that holds it.
     */
    public function testAClaimOldForAWebhookIsTakenBackButOneWithinALongerLimitIsNot(): void
    {
        $webhook = $this->webhook('Quick');
        $long = $this->created($this->service(NotificationTargetRepository::class)->create('Slow Script', LongLimitTargetModule::KIND, true, [], ['url' => 'https://slow.example.test/in']));
        $quickId = $this->queue($webhook, 1)[0];
        $slowId = $this->queue($long, 1)[0];
        foreach ([$quickId, $slowId] as $id) {
            $this->db->exec("UPDATE runtime.notification_deliveries
                SET state = 'claimed', claim_token = 'other-sender', claimed_pid = 4242,
                    claimed_at = '" . DbClock::fromTimestamp($this->now - 100) . "',
                    next_attempt_at = '" . DbClock::fromTimestamp($this->now - 1) . "'
                WHERE id = " . $id);
        }
        self::assertLessThan(100, SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS);
        self::assertGreaterThan(100, LongLimitTargetSender::TIME_LIMIT_SECONDS + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS);

        // The held delivery reads as due, so the sender looks again until its lifetime ends.
        self::assertTrue($this->sender()->run(1, 0)->isSuccess());

        self::assertSame([[$quickId]], $this->http->deliveryIdsByRound());
        self::assertSame(NotificationDeliveryState::Delivered, $this->row($quickId)->state);
        $slow = $this->row($slowId);
        self::assertSame(NotificationDeliveryState::Claimed, $slow->state);
        self::assertSame(4242, $slow->claimedPid);
        self::assertSame(DbClock::fromTimestamp($this->now - 100), $slow->claimedAt);
    }

    /**
     * A delivery and a claim set while the clock ran ahead lie farther ahead than any retry waits
     * or any claim holds. After the clock is set back the delivery is due, its claim is lapsed,
     * and the next due time is now rather than when the clock catches up.
     */
    public function testADeliveryHeldFartherAheadThanAnyWaitIsDueAfterTheClockIsSetBack(): void
    {
        $repository = $this->service(NotificationDeliveryRepository::class);
        [$pending, $claimed] = $this->queue($this->webhook('Ahead'), 2);
        $ahead = DbClock::fromTimestamp($this->now + 365 * 86400);
        $this->db->exec("UPDATE runtime.notification_deliveries SET next_attempt_at = '" . $ahead . "' WHERE id = " . $pending);
        $this->db->exec("UPDATE runtime.notification_deliveries SET state = 'claimed', claim_token = 't', claimed_pid = 1, claimed_at = '" . $ahead . "', next_attempt_at = '" . $ahead . "' WHERE id = " . $claimed);
        $now = DbClock::fromTimestamp($this->now);

        self::assertSame([$pending], array_map(static fn($delivery): int => $delivery->id, $repository->dueHeads($now, 10)->getValue()));
        self::assertSame($this->now, $repository->nextHeadDueAt($this->now)->getValue());
        self::assertTrue($repository->claim($claimed, 'second', 12, $now, DbClock::fromTimestamp($this->now - 75), DbClock::fromTimestamp($this->now + 75))->getValue());
    }

    public function testAClaimHoldsItsRowForItsTargetsLimitAndTheMargin(): void
    {
        $repository = $this->service(NotificationDeliveryRepository::class);
        $id = $this->queue($this->webhook('Quick'), 1)[0];
        $hold = SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS;
        $now = DbClock::fromTimestamp($this->now);

        self::assertTrue($repository->claim($id, 'first', 11, $now, DbClock::fromTimestamp($this->now - $hold), DbClock::fromTimestamp($this->now + $hold))->getValue());
        self::assertFalse($repository->claim($id, 'second', 12, $now, DbClock::fromTimestamp($this->now - $hold), DbClock::fromTimestamp($this->now + $hold))->getValue(), 'A fresh claim was taken.');
        self::assertSame(DbClock::fromTimestamp($this->now + $hold), $this->row($id)->nextAttemptAt);
        self::assertSame([], $repository->dueHeads($now, 10)->getValue(), 'A held claim reads as due.');

        $later = $this->now + $hold;
        self::assertTrue($repository->claim($id, 'second', 12, DbClock::fromTimestamp($later), DbClock::fromTimestamp($later - $hold), DbClock::fromTimestamp($later + $hold))->getValue());
        self::assertSame(12, $this->row($id)->claimedPid);
    }

    public function testALateResultFromALapsedClaimIsNotWritten(): void
    {
        $repository = $this->service(NotificationDeliveryRepository::class);
        $id = $this->queue($this->webhook('Quick'), 1)[0];
        $now = DbClock::fromTimestamp($this->now);
        self::assertTrue($repository->claim($id, 'first', 11, $now, $now, $now)->getValue());
        self::assertTrue($repository->claim($id, 'second', 12, $now, $now, DbClock::fromTimestamp($this->now + 75))->getValue());

        self::assertFalse($repository->finish($id, 'first', NotificationAttempt::failed(500, 'Late.', 1, $now))->getValue());
        self::assertSame(NotificationDeliveryState::Claimed, $this->row($id)->state);
        self::assertTrue($repository->finish($id, 'second', NotificationAttempt::delivered(204, 1, $now))->getValue());
        self::assertSame(NotificationDeliveryState::Delivered, $this->row($id)->state);
        self::assertSame(1, $this->row($id)->attempts);
    }

    public function testDeliveriesThatCannotBeSentFailWithoutAnAttempt(): void
    {
        $repository = $this->service(NotificationTargetRepository::class);
        $off = $this->webhook('Off');
        $noAddress = $this->created($repository->create('No Address', WebhookTargetModule::KIND, true, [], []));
        $unknown = $this->created($repository->create('Unknown Kind', 'carrierpigeon', true, [], []));
        $expired = $this->webhook('Old');
        $offId = $this->queue($off, 1)[0];
        $noAddressId = $this->queue($noAddress, 1)[0];
        $unknownId = $this->queue($unknown, 1)[0];
        $goneId = $this->queue(999, 1)[0];
        $expiredId = $this->queue($expired, 1)[0];
        $this->db->exec('UPDATE notification_targets SET is_enabled = 0 WHERE id = ' . $off);
        $this->db->exec("UPDATE runtime.notification_deliveries SET created_at = '" . DbClock::fromTimestamp($this->now - SettingsRegistry::NOTIFICATIONS_EXPIRY_SECONDS - 60) . "' WHERE id = " . $expiredId);

        $this->send();

        self::assertSame([], $this->http->rounds);
        $expected = [
            $offId       => 'Its target was switched off before it was sent.',
            $noAddressId => 'The webhook target "No Address" has no http or https address.',
            $unknownId   => 'No target type named "carrierpigeon" is installed.',
            $goneId      => 'Its target no longer exists.',
            $expiredId   => 'It expired after waiting a day to be sent.',
        ];
        foreach ($expected as $id => $error) {
            $row = $this->row($id);
            self::assertSame(NotificationDeliveryState::Failed, $row->state, $error);
            self::assertSame($error, $row->lastError);
            self::assertSame(0, $row->attempts);
        }
        $notDelivered = array_filter($this->logger->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'was not delivered.'));
        self::assertCount(5, $notDelivered, 'Each delivery that failed for good is one warning.');
    }

    public function testPruningKeepsAWeekAndEachTargetsNewestFiveHundred(): void
    {
        $busy = $this->webhook('Busy');
        $quiet = $this->webhook('Quiet');
        $recent = DbClock::fromTimestamp($this->now - 60);
        $old = DbClock::fromTimestamp($this->now - SettingsRegistry::NOTIFICATIONS_KEPT_SECONDS - 60);
        self::assertTrue($this->db->exec('BEGIN'));
        for ($index = 0; $index < SettingsRegistry::NOTIFICATIONS_KEPT_PER_TARGET + 2; $index++) {
            $this->seed($busy, 'busy-' . $index, 'delivered', $recent);
        }
        $this->seed($quiet, 'quiet-old', 'failed', $old);
        $this->seed($quiet, 'quiet-recent', 'delivered', $recent);
        $this->seed($quiet, 'quiet-open', 'pending', null, $old);
        self::assertTrue($this->db->exec('COMMIT'));

        $pruned = $this->sender()->prune();

        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(3, $pruned->getValue());
        self::assertSame(SettingsRegistry::NOTIFICATIONS_KEPT_PER_TARGET, $this->countRows('target_id = ' . $busy));
        self::assertSame(0, $this->countRows("event_id IN ('busy-0', 'busy-1', 'quiet-old')"));
        self::assertSame(2, $this->countRows("event_id IN ('quiet-recent', 'quiet-open')"));
    }

    public function testTheCapCountsClaimedDeliveries(): void
    {
        $target = $this->webhook('Busy');
        self::assertTrue($this->db->exec('BEGIN'));
        for ($index = 0; $index < SettingsRegistry::NOTIFICATIONS_PENDING_PER_TARGET_LIMIT; $index++) {
            $this->seed($target, 'held-' . $index, 'claimed', null, DbClock::fromTimestamp($this->now));
        }
        self::assertTrue($this->db->exec('COMMIT'));

        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts([
            new NotificationDeliveryDraft('one-more', NotificationEventType::Test, $target, 'Busy', '{}', null),
        ]);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(0, $written->getValue()->written);
        self::assertSame([$target => ['name' => 'Busy', 'dropped' => 1]], $written->getValue()->droppedByTarget);
    }

    /** A receiver that refuses the poster gets the same message without it at once, under one attempt. */
    public function testAReceiverThatRefusesThePosterGetsTheMessageWithoutIt(): void
    {
        $target = $this->created($this->service(NotificationTargetRepository::class)->create('Lab Discord', DiscordTargetModule::KIND, true, [], ['url' => self::DISCORD]));
        $delivery = $this->queueEnvelope($target, NotificationEventType::TitleAdded, $this->titleAdded());
        $this->http->answerWith(static fn(string $url, string $body): int => str_contains($body, 'payload_json') ? 413 : 204);

        $this->send();

        self::assertCount(2, $this->http->rounds);
        self::assertStringContainsString('attachment://poster.png', $this->http->rounds[0][$delivery]['body']);
        self::assertStringNotContainsString('attachment://', $this->http->rounds[1][$delivery]['body']);
        $row = $this->row($delivery);
        self::assertSame(NotificationDeliveryState::Delivered, $row->state);
        self::assertSame(1, $row->attempts);
        self::assertSame(204, $row->lastStatus);
        self::assertContains(
            'The title.added notification to Lab Discord was sent without its poster, because the receiver answered HTTP 413 to the poster.',
            $this->logger->messagesAt(LogLevel::Notice),
        );
    }

    /** A retry without the poster that the receiver also refuses says it was sent again, and the attempt carries the failure. */
    public function testARetryThatFailsIsNotLoggedAsSent(): void
    {
        $target = $this->created($this->service(NotificationTargetRepository::class)->create('Lab Discord', DiscordTargetModule::KIND, true, [], ['url' => self::DISCORD]));
        $delivery = $this->queueEnvelope($target, NotificationEventType::TitleAdded, $this->titleAdded());
        $this->http->answerWith(static fn(string $url, string $body): int => str_contains($body, 'payload_json') ? 413 : 500);

        $this->send();

        $notices = $this->logger->messagesAt(LogLevel::Notice);
        self::assertContains('The title.added notification to Lab Discord was sent again without its poster, because the receiver answered HTTP 413 to the poster.', $notices);
        self::assertSame([], array_filter($notices, static fn(string $line): bool => str_contains($line, 'was sent without its poster')));
        self::assertSame(500, $this->row($delivery)->lastStatus);
        self::assertNotSame(NotificationDeliveryState::Delivered, $this->row($delivery)->state);
    }

    /** Apprise's 424 means some of its services received the message, so it is never sent again without the poster. */
    public function testAnAnswerThatIsNoRefusalIsNotSentAgainWithoutThePoster(): void
    {
        $target = $this->created($this->service(NotificationTargetRepository::class)->create('Lab Apprise', AppriseTargetModule::KIND, true, [], ['url' => 'https://apprise.example.test/notify/lab']));
        $delivery = $this->queueEnvelope($target, NotificationEventType::TitleAdded, $this->titleAdded());
        $this->http->answerWith(static fn(): int => 424);

        $this->send();

        self::assertCount(1, $this->http->rounds);
        self::assertSame(NotificationDeliveryState::Failed, $this->row($delivery)->state);
        self::assertSame([], array_filter($this->logger->messagesAt(LogLevel::Notice), static fn(string $line): bool => str_contains($line, 'without its poster')));
    }

    /**
     * The round's poster budget runs from the round's start, and it and the request's limit
     * fit inside the chat target's claim, so a claim never lapses while a poster is found.
     */
    public function testThePosterBudgetEndsInsideTheChatTargetsClaim(): void
    {
        $target = $this->created($this->service(NotificationTargetRepository::class)->create('Lab Discord', DiscordTargetModule::KIND, true, [], ['url' => self::DISCORD]));
        $delivery = $this->queueEnvelope($target, NotificationEventType::TitleAdded, $this->titleAdded());
        $clock = new SettableMonotonicClock();
        $started = $clock->now;
        $posters = new FixedPosters();
        $this->posters = $posters;
        $held = null;
        $this->http->answerWith(function () use ($delivery, &$held): int {
            $held = $this->row($delivery)->nextAttemptAt;
            return 204;
        });

        $sent = $this->sender($clock)->run(60, 0);

        self::assertTrue($sent->isSuccess(), $sent->getMessage());

        self::assertSame([501], $posters->asked);
        $outOfTime = $posters->budgets[0] ?? null;
        self::assertNotNull($outOfTime);
        $clock->now = $started + SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS - 0.5;
        self::assertFalse($outOfTime());
        $clock->now = $started + SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS;
        self::assertTrue($outOfTime());
        $hold = SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS + SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS + SettingsRegistry::NOTIFICATIONS_CLAIM_MARGIN_SECONDS;
        self::assertSame(DbClock::fromTimestamp($this->now + $hold), $held, 'The claim holds for the budget, the request and the margin.');
    }

    private function send(): void
    {
        $sent = $this->sender()->run(60, 0);
        self::assertTrue($sent->isSuccess(), $sent->getMessage());
    }

    private function sender(?MonotonicClock $clock = null): NotificationSender
    {
        $types = new NotificationTargetTypes(
            [WebhookTargetModule::class, LongLimitTargetModule::class, DiscordTargetModule::class, AppriseTargetModule::class],
            [
                WebhookTargetSender::class   => new WebhookTargetSender(),
                LongLimitTargetSender::class => new LongLimitTargetSender(),
                DiscordTargetSender::class   => new DiscordTargetSender($this->address(), $this->posters ?? new FixedPosters(FixedPosters::png())),
                AppriseTargetSender::class   => new AppriseTargetSender($this->address(), $this->posters ?? new FixedPosters(FixedPosters::png())),
            ],
        );
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishNotificationDelivered')->willReturnCallback(function (NotificationDeliveredEvent $event): Result {
            $this->published[] = $event->toArray();
            return Result::noOp('Recorded.', LogLevel::Debug);
        });

        return new NotificationSender(
            $this->service(NotificationDeliveryRepository::class),
            $this->service(NotificationTargetRepository::class),
            $types,
            $this->http,
            $clock ?? new SystemMonotonicClock(),
            new ResultHandler($this->logger),
            $this->logger,
            $publisher,
            fn(): int => $this->now,
        );
    }

    private function address(): AppAddress
    {
        return ChatDeliveryFactory::address(self::createStub(Config::class));
    }

    /** @return array<string, mixed> */
    private function titleAdded(): array
    {
        return ChatDeliveryFactory::envelope('title.added', 'Lake George (2025) was added.', [
            'title' => ['id' => 501, 'kind' => 'movie', 'name' => 'Lake George', 'year' => 2025, 'externalIds' => []],
        ]);
    }

    /**
     * Queues one delivery of an envelope and returns its id.
     *
     * @param array<string, mixed> $envelope
     */
    private function queueEnvelope(int $targetId, NotificationEventType $type, array $envelope): int
    {
        $this->sequence++;
        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts([
            new NotificationDeliveryDraft('event-' . $this->sequence, $type, $targetId, 'Target ' . $targetId, (string) json_encode($envelope), null),
        ]);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $ids = array_map(static fn(NotificationDelivery $delivery): int => $delivery->id, $this->service(NotificationDeliveryRepository::class)->listForTarget($targetId, 1000)->getValue());

        return array_reduce($ids, static fn(int $highest, int $id): int => max($highest, $id), 0);
    }

    private function webhook(string $name, string $url = 'https://hooks.example.test/in'): int
    {
        return $this->created($this->service(NotificationTargetRepository::class)->create($name, WebhookTargetModule::KIND, true, [], ['url' => $url . '/' . rawurlencode($name)]));
    }

    /** @return list<int> the delivery ids, oldest first */
    private function queue(int $targetId, int $count, NotificationEventType $type = NotificationEventType::TaskFinished): array
    {
        $drafts = [];
        for ($index = 0; $index < $count; $index++) {
            $this->sequence++;
            $drafts[] = new NotificationDeliveryDraft('event-' . $this->sequence, $type, $targetId, 'Target ' . $targetId, '{"n":' . $this->sequence . '}', null);
        }
        $written = $this->service(NotificationDeliveryRepository::class)->insertDrafts($drafts);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $ids = array_map(static fn(NotificationDelivery $delivery): int => $delivery->id, $this->service(NotificationDeliveryRepository::class)->listForTarget($targetId, 1000)->getValue());
        sort($ids);

        return array_slice($ids, -$count);
    }

    private function seed(int $targetId, string $eventId, string $state, ?string $finishedAt, ?string $nextAttemptAt = null, int $attempts = 1, ?string $error = null): void
    {
        $this->insert('runtime.notification_deliveries', [
            'event_id' => $eventId, 'event_kind' => 'test', 'target_id' => $targetId, 'body_json' => '{}', 'state' => $state,
            'attempts' => $attempts, 'next_attempt_at' => $nextAttemptAt, 'last_error' => $error,
            'created_at' => $finishedAt ?? $nextAttemptAt ?? DbClock::fromTimestamp($this->now), 'finished_at' => $finishedAt,
        ]);
    }

    private function row(int $id): NotificationDelivery
    {
        $row = $this->db->querySingle('SELECT * FROM runtime.notification_deliveries WHERE id = ' . $id, true);
        self::assertIsArray($row, 'Delivery ' . $id . ' is gone.');
        /** @var array<string, mixed> $row an ASSOC row is keyed by column name */

        return NotificationDelivery::fromRow($row);
    }

    private function countRows(string $where): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.notification_deliveries WHERE ' . $where);
    }

    /** @param \App\Core\Models\Result<int> $created */
    private function created(\App\Core\Models\Result $created): int
    {
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }
}
