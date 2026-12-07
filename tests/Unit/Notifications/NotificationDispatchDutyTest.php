<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationDeliveryRepository;
use App\Notifications\NotificationDispatchDuty;
use App\Notifications\NotificationSenderLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/**
 * The duty starts a sender when the earliest head is due or the log is old enough to prune,
 * and otherwise starts nothing. It reads once per interval.
 */
final class NotificationDispatchDutyTest extends TestCase
{
    use AssertsResults;

    private const int NOW = 1_800_000_000;

    private float $monotonic = 1000.0;

    public function testADueHeadStartsTheSender(): void
    {
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::once())->method('startIfIdle')->willReturn(Result::successWithBool(true));

        self::assertFalse($this->duty($this->deliveries(self::NOW, false), $launcher)->tick()->isFailure());
    }

    public function testAHeadDueLaterStartsNothing(): void
    {
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::never())->method('startIfIdle');

        self::assertFalse($this->duty($this->deliveries(self::NOW + 30, false), $launcher)->tick()->isFailure());
    }

    public function testAnEmptyQueueStartsNothing(): void
    {
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::never())->method('startIfIdle');

        self::assertFalse($this->duty($this->deliveries(null, false), $launcher)->tick()->isFailure());
    }

    public function testAnOldLogStartsASenderOnceADay(): void
    {
        $launcher = $this->createMock(NotificationSenderLauncher::class);
        $launcher->expects(self::exactly(2))->method('startIfIdle')->willReturn(Result::successWithBool(true));
        $duty = $this->duty($this->deliveries(null, true), $launcher);

        self::assertNotFailed($duty->tick());
        $this->monotonic += SettingsRegistry::NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS;
        self::assertNotFailed($duty->tick());
        $this->monotonic += SettingsRegistry::NOTIFICATIONS_PRUNE_INTERVAL_SECONDS;
        self::assertNotFailed($duty->tick());
    }

    public function testItReadsOncePerInterval(): void
    {
        $deliveries = $this->createMock(NotificationDeliveryRepository::class);
        $deliveries->expects(self::exactly(2))->method('nextHeadDueAt')->willReturn(Result::successWithNullableInt(null));
        $deliveries->method('hasFinishedBefore')->willReturn(Result::successWithBool(false));
        $duty = $this->duty($deliveries, self::createStub(NotificationSenderLauncher::class));

        self::assertNotFailed($duty->tick());
        self::assertSame(SettingsRegistry::NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS, $duty->secondsUntilNextTick());
        self::assertNotFailed($duty->tick());
        $this->monotonic += SettingsRegistry::NOTIFICATIONS_DISPATCH_INTERVAL_SECONDS;
        self::assertNotFailed($duty->tick());
    }

    private function deliveries(?int $nextDueAt, bool $old): NotificationDeliveryRepository
    {
        $deliveries = self::createStub(NotificationDeliveryRepository::class);
        $deliveries->method('nextHeadDueAt')->willReturn(Result::successWithNullableInt($nextDueAt));
        $deliveries->method('hasFinishedBefore')->willReturn(Result::successWithBool($old));

        return $deliveries;
    }

    private function duty(NotificationDeliveryRepository $deliveries, NotificationSenderLauncher $launcher): NotificationDispatchDuty
    {
        $clock = new class ($this) implements MonotonicClock {
            public function __construct(private readonly NotificationDispatchDutyTest $test) {}

            public function now(): float
            {
                return $this->test->monotonicNow();
            }
        };
        $logger = new SpyLogger();

        return new NotificationDispatchDuty($deliveries, $launcher, $clock, new ResultHandler($logger), static fn(): int => self::NOW);
    }

    public function monotonicNow(): float
    {
        return $this->monotonic;
    }
}
