<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationProcessRun;
use App\Notifications\NotificationRetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every branch of the retry rules: delivered, failed at once, retried on the schedule or after
 * `Retry-After`, failed once the schedule is spent, and expired.
 */
final class NotificationRetryPolicyTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    public function testA2xxIsDelivered(): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer(204), 12, self::NOW);

        self::assertSame(NotificationDeliveryState::Delivered, $attempt->state);
        self::assertSame(204, $attempt->status);
        self::assertSame(12, $attempt->durationMs);
        self::assertSame(DbClock::fromTimestamp(self::NOW), $attempt->finishedAt);
        self::assertNull($attempt->error);
    }

    /** @return iterable<string, array{int}> */
    public static function permanentClientErrors(): iterable
    {
        foreach ([400, 401, 403, 404, 410, 413, 422] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('permanentClientErrors')]
    public function testAClientErrorARetryCannotFixFailsAtOnce(int $status): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer($status), 5, self::NOW);

        self::assertSame(NotificationDeliveryState::Failed, $attempt->state);
        self::assertSame('The receiver answered HTTP ' . $status . '.', $attempt->error);
        self::assertTrue($attempt->counted);
    }

    /** @return iterable<string, array{int}> */
    public static function retriedAnswers(): iterable
    {
        foreach ([408, 425, 429, 500, 502, 503, 504, 302] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('retriedAnswers')]
    public function testOtherAnswersRetryOnTheSchedule(int $status): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer($status), 5, self::NOW);

        self::assertSame(NotificationDeliveryState::Pending, $attempt->state);
        self::assertSame(DbClock::fromTimestamp(self::NOW + 60), $attempt->nextAttemptAt);
        self::assertSame($status, $attempt->status);
        self::assertNull($attempt->finishedAt);
    }

    public function testEachRetryWaitsTheNextDelayAndTheSixthFailureIsFinal(): void
    {
        foreach (SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS as $index => $delay) {
            $attempt = NotificationRetryPolicy::outcome($this->delivery($index), $this->answer(500), 5, self::NOW);
            self::assertSame(NotificationDeliveryState::Pending, $attempt->state, 'attempt ' . ($index + 1));
            self::assertSame(DbClock::fromTimestamp(self::NOW + $delay), $attempt->nextAttemptAt);
        }
        self::assertSame([60, 300, 1800, 7200, 21600], SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS);

        $last = NotificationRetryPolicy::outcome($this->delivery(5), $this->answer(500), 5, self::NOW);
        self::assertSame(NotificationDeliveryState::Failed, $last->state);
        self::assertSame('The receiver answered HTTP 500. It failed 6 times.', $last->error);
    }

    public function testATransportFailureRetriesWithItsError(): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(1), $this->unanswered('Connection refused'), 3, self::NOW);

        self::assertSame(NotificationDeliveryState::Pending, $attempt->state);
        self::assertSame(DbClock::fromTimestamp(self::NOW + 300), $attempt->nextAttemptAt);
        self::assertNull($attempt->status);
        self::assertSame('The receiver did not answer: Connection refused.', $attempt->error);
    }

    public function testRetryAfterInSecondsSetsTheWaitFor429And503(): void
    {
        foreach ([429, 503] as $status) {
            $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer($status, ['retry-after' => '120']), 5, self::NOW);
            self::assertSame(DbClock::fromTimestamp(self::NOW + 121), $attempt->nextAttemptAt, (string) $status);
        }
    }

    public function testRetryAfterWithAFractionRoundsUpAndGainsTheSecondNowDropped(): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer(429, ['retry-after' => '1.5']), 5, self::NOW);

        self::assertSame(DbClock::fromTimestamp(self::NOW + 3), $attempt->nextAttemptAt);
    }

    public function testRetryAfterAsADateSetsTheWait(): void
    {
        $at = gmdate('D, d M Y H:i:s', self::NOW + 900) . ' GMT';

        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer(503, ['retry-after' => $at]), 5, self::NOW);

        self::assertSame(DbClock::fromTimestamp(self::NOW + 900), $attempt->nextAttemptAt);
    }

    public function testRetryAfterIsCappedAtAnHour(): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer(429, ['retry-after' => '86400']), 5, self::NOW);

        self::assertSame(DbClock::fromTimestamp(self::NOW + SettingsRegistry::NOTIFICATIONS_RETRY_AFTER_CAP_SECONDS), $attempt->nextAttemptAt);
    }

    public function testRetryAfterOnAnotherStatusIsIgnored(): void
    {
        $attempt = NotificationRetryPolicy::outcome($this->delivery(0), $this->answer(500, ['retry-after' => '5']), 5, self::NOW);

        self::assertSame(DbClock::fromTimestamp(self::NOW + 60), $attempt->nextAttemptAt);
    }

    public function testADeliveryIsExpiredOnlyPastADay(): void
    {
        self::assertFalse(NotificationRetryPolicy::isExpired($this->delivery(0, self::NOW - SettingsRegistry::NOTIFICATIONS_EXPIRY_SECONDS), self::NOW));
        self::assertTrue(NotificationRetryPolicy::isExpired($this->delivery(0, self::NOW - SettingsRegistry::NOTIFICATIONS_EXPIRY_SECONDS - 1), self::NOW));
    }

    public function testAProgramThatExitsWithZeroIsDeliveredWithItsCodeAsTheStatus(): void
    {
        $attempt = NotificationRetryPolicy::processOutcome($this->delivery(0), new NotificationProcessRun(0, '', 40), self::NOW);

        self::assertSame(NotificationDeliveryState::Delivered, $attempt->state);
        self::assertSame(0, $attempt->status);
        self::assertSame(40, $attempt->durationMs);
        self::assertNull($attempt->error);
    }

    public function testAProgramThatFailsRetriesOnTheScheduleAndFailsOnceItIsSpent(): void
    {
        $run = new NotificationProcessRun(3, 'notify.sh failed with exit code 3.', 15);

        $first = NotificationRetryPolicy::processOutcome($this->delivery(0), $run, self::NOW);
        self::assertSame(NotificationDeliveryState::Pending, $first->state);
        self::assertSame(DbClock::fromTimestamp(self::NOW + SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS[0]), $first->nextAttemptAt);
        self::assertSame(3, $first->status);
        self::assertSame('notify.sh failed with exit code 3.', $first->error);

        $last = NotificationRetryPolicy::processOutcome($this->delivery(count(SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS)), $run, self::NOW);
        self::assertSame(NotificationDeliveryState::Failed, $last->state);
        self::assertSame('notify.sh failed with exit code 3. It failed 6 times.', $last->error);
    }

    public function testAProgramEndedAtItsLimitRetriesWithNoStatus(): void
    {
        $attempt = NotificationRetryPolicy::processOutcome($this->delivery(1), new NotificationProcessRun(null, 'notify.sh ran past its time limit of 60 s and was ended.', 60_000), self::NOW);

        self::assertSame(NotificationDeliveryState::Pending, $attempt->state);
        self::assertNull($attempt->status);
        self::assertSame(DbClock::fromTimestamp(self::NOW + SettingsRegistry::NOTIFICATIONS_RETRY_DELAYS_SECONDS[1]), $attempt->nextAttemptAt);
    }

    private function delivery(int $attempts, int $createdAt = self::NOW): NotificationDelivery
    {
        return new NotificationDelivery(1, 'event', 'test', 1, '{}', NotificationDeliveryState::Claimed, $attempts, null, null, null, null, DbClock::fromTimestamp($createdAt), null);
    }

    /**
     * @param array<string, string> $headers
     * @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string, headers: array<string, string>}
     */
    private function answer(int $status, array $headers = []): array
    {
        return ['ok' => $status < 400, 'status' => $status, 'body' => '', 'error' => null, 'errno' => 0, 'content_type' => '', 'headers' => $headers];
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private function unanswered(string $error): array
    {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $error, 'errno' => 7, 'content_type' => ''];
    }
}
