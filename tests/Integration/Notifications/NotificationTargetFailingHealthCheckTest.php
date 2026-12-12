<?php

declare(strict_types=1);

namespace Tests\Integration\Notifications;

use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationTargetFailingHealthCheck;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Webhook\WebhookTargetModule;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The warning fires when one of a target's unsent deliveries has been failing for an hour, or
 * its newest three sent deliveries all failed, stays quiet for a delivery refused at the flush
 * or a switched-off target, and clears on the next success.
 */
final class NotificationTargetFailingHealthCheckTest extends ControllerDatabaseTest
{
    use AssertsNotChecked;

    private NotificationTargetFailingHealthCheck $check;

    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $this->check = new NotificationTargetFailingHealthCheck($this->service(NotificationDeliveryRepository::class), new ResultHandler(new SpyLogger()), fn(): int => $this->now);
    }

    /** One delivery that keeps failing raises the warning an hour after its first failure, long before its retries run out. */
    public function testAnUnsentDeliveryFailingForAnHourRaisesTheWarning(): void
    {
        $target = $this->webhook('Down');
        $this->insert('runtime.notification_deliveries', [
            'event_id' => 'waiting', 'event_kind' => 'task.failed', 'target_id' => $target, 'body_json' => '{}', 'state' => 'pending',
            'attempts' => 4, 'last_error' => 'The receiver answered HTTP 503.', 'created_at' => DbClock::fromTimestamp($this->now - 3700),
            'next_attempt_at' => DbClock::fromTimestamp($this->now + 5600), 'failing_since' => DbClock::fromTimestamp($this->now - 3599),
        ]);
        self::assertCount(0, $this->check->issues(), 'The warning came before the hour.');

        $this->now += 2;
        $issues = $this->check->issues();
        self::assertCount(1, $issues);
        self::assertSame('Notifications to Down are failing', $issues[0]->title);
        self::assertSame('Notifications to Down have been failing for over an hour. The receiver answered HTTP 503.', $issues[0]->message);

        $this->db->exec('UPDATE notification_targets SET is_enabled = 0 WHERE id = ' . $target);
        self::assertSame([], $this->check->issues());
    }

    public function testThreeFailuresInARowRaiseTheWarningAndASuccessClearsIt(): void
    {
        $target = $this->webhook('Flaky');
        $this->seed($target, 'refused', 'failed', 0);
        $this->seed($target, 'fail-1', 'failed');
        $this->seed($target, 'fail-2', 'failed');
        self::assertSame([], $this->check->issues(), 'A delivery refused at the flush counted as a failure.');

        $this->seed($target, 'fail-3', 'failed', 1, 'The receiver answered HTTP 502.');
        $issues = $this->check->issues();
        self::assertCount(1, $issues);
        self::assertSame(NotificationTargetFailingHealthCheck::KEY, $issues[0]->key);
        self::assertSame('Notifications to Flaky are failing', $issues[0]->title);
        self::assertSame('The last 3 notifications to Flaky failed. The receiver answered HTTP 502.', $issues[0]->message);

        $this->seed($target, 'success', 'delivered');
        self::assertSame([], $this->check->issues());
    }

    public function testTwoFailingTargetsShareOneWarning(): void
    {
        foreach (['Alpha', 'Beta'] as $name) {
            $target = $this->webhook($name);
            for ($index = 1; $index <= 3; $index++) {
                $this->seed($target, $name . '-' . $index, 'failed', 1, 'The receiver answered HTTP 500.');
            }
        }

        $issues = $this->check->issues();

        self::assertCount(1, $issues);
        self::assertSame('Notifications to 2 targets are failing', $issues[0]->title);
        self::assertSame('Notifications to each of Alpha and Beta are failing. Alpha: The receiver answered HTTP 500.', $issues[0]->message);
    }

    public function testASwitchedOffTargetRaisesNothing(): void
    {
        $target = $this->webhook('Off');
        for ($index = 1; $index <= 3; $index++) {
            $this->seed($target, 'off-' . $index, 'failed');
        }
        $this->db->exec('UPDATE notification_targets SET is_enabled = 0 WHERE id = ' . $target);

        self::assertSame([], $this->check->issues());
    }

    /** A record of the deliveries that cannot be read gives the muted row, because a target may be failing. */
    public function testAnUnreadableRecordSaysTheNotificationsWereNotChecked(): void
    {
        $deliveries = self::createStub(NotificationDeliveryRepository::class);
        $deliveries->method('failingTargets')->willReturn(Result::databaseFailure('runtime.db is locked'));
        $check = new NotificationTargetFailingHealthCheck($deliveries, new ResultHandler(new SpyLogger()), fn(): int => $this->now);

        self::assertNotChecked($check->issues(), NotificationTargetFailingHealthCheck::KEY);
    }

    private function webhook(string $name): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, WebhookTargetModule::KIND, true, [], ['url' => 'https://hooks.example.test/in']);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    private function seed(int $targetId, string $eventId, string $state, int $attempts = 1, ?string $error = null): void
    {
        $now = DbClock::now();
        $this->insert('runtime.notification_deliveries', [
            'event_id' => $eventId, 'event_kind' => 'test', 'target_id' => $targetId, 'body_json' => '{}', 'state' => $state,
            'attempts' => $attempts, 'last_error' => $error, 'created_at' => $now, 'finished_at' => $now,
        ]);
    }
}
