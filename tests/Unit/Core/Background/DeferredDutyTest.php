<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DeferredDuty;
use App\Core\Background\DeferredService;
use App\Core\Background\DutyServiceNotMade;
use App\Core\Background\DutyThatRecyclesTheRunner;
use App\Core\Background\DutyWithBacklog;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ThrowingOperation;

/** Mirrors: src/Core/Background/DeferredDuty.php and src/Core/Background/DeferredService.php */
final class DeferredDutyTest extends TestCase
{
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock(1_000.0);
    }

    /** The duty is made at its first tick, and from then on it is asked at every pass and names its own next tick. */
    public function testADutyIsMadeAtItsFirstTickAndRunsAsOftenAsItAsks(): void
    {
        $inner = new BacklogAndRecycleDuty(nextTick: 7);
        $made = 0;
        $duty = new DeferredDuty('counting', static function () use ($inner, &$made): BackgroundDuty {
            $made++;

            return $inner;
        }, $this->clock);

        self::assertNull($duty->made());
        self::assertSame(0, $duty->secondsUntilNextTick(), 'A duty that is not made yet is due at once.');

        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame([1, 2, 7], [$made, $inner->ticks, $duty->secondsUntilNextTick()]);
        self::assertTrue($duty->hasBacklog());
        self::assertSame('it asks', $duty->recycleReason());
        $duty->shutdown();
        self::assertSame(1, $inner->shutdowns);
    }

    /** A duty that cannot be made fails alone, is tried again a minute later, and logs a reason that repeats once. */
    public function testADutyThatCannotBeMadeIsTriedAgainAMinuteLater(): void
    {
        $attempts = 0;
        $duty = new DeferredDuty('broken', static function () use (&$attempts): BackgroundDuty {
            if (++$attempts < 3) {
                (new ThrowingOperation())();
            }

            return new BacklogAndRecycleDuty();
        }, $this->clock);

        $failed = $duty->tick();
        self::assertTrue($failed->isFailure());
        self::assertSame('The background duty "broken" could not start, so Tabularr tries it again every minute while its other background work goes on: offline', $failed->getMessage());
        self::assertSame(SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS, $duty->secondsUntilNextTick());
        self::assertSame(0, $duty->tick()->isFailure() ? 1 : 0);
        self::assertSame(1, $attempts, 'It is not made at every pass.');

        $this->clock->advance(SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS);
        self::assertTrue($duty->tick()->isNoOp(), 'The same reason is not logged a second time.');
        $this->clock->advance(SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(3, $attempts);
        self::assertSame(0, $duty->secondsUntilNextTick());
    }

    /**
     * A service the duty deferred is made at its first use. One that cannot be made lets go of the
     * duty with what it holds, so a duty that looks only once after the start looks again.
     */
    public function testADutyWhoseServiceCannotBeMadeStartsAfresh(): void
    {
        $attempts = 0;
        $service = DeferredService::of(CountedService::class, static function () use (&$attempts): CountedService {
            if (++$attempts < 2) {
                (new ThrowingOperation())();
            }

            return new CountedService();
        });
        /** @var list<OneLookDuty> $made */
        $made = [];
        $duty = new DeferredDuty('one-look', static function () use ($service, &$made): BackgroundDuty {
            return $made[] = new OneLookDuty($service);
        }, $this->clock);

        self::assertTrue($duty->tick()->isFailure());
        self::assertSame(1, $made[0]->shutdowns, 'What the duty held is let go.');
        $this->clock->advance(SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isNoOp());

        self::assertCount(2, $made);
        self::assertSame([2, 1], [$attempts, $service->uses]);
    }

    /** An error of the duty's own work reaches the runner as before, which logs it, and the duty stays. */
    public function testAnErrorOfTheDutysOwnWorkIsNotAFailureToMakeIt(): void
    {
        $inner = new BacklogAndRecycleDuty(throws: true);
        $duty = new DeferredDuty('throwing', static fn(): BackgroundDuty => $inner, $this->clock);

        $heard = null;
        try {
            $duty->tick()->log(new ResultHandler(new SpyLogger()), __METHOD__);
            // @phpstan-ignore catch.swallowedException (the test reads the error it caught)
        } catch (RuntimeException $error) {
            $heard = $error;
            self::assertNotInstanceOf(DutyServiceNotMade::class, $error);
        }
        self::assertSame('offline', $heard?->getMessage(), "The error is the runner's to log.");
        self::assertSame($inner, $duty->made());
    }

    /** Making a service that is made already, or that never was deferred, does nothing. */
    public function testMakingAServiceTwiceMakesItOnce(): void
    {
        $attempts = 0;
        $service = DeferredService::of(CountedService::class, static function () use (&$attempts): CountedService {
            $attempts++;

            return new CountedService();
        });
        self::assertSame(0, $attempts);

        DeferredService::make($service, new CountedService());
        DeferredService::make($service);

        self::assertSame(1, $attempts);
    }
}

class CountedService
{
    public int $uses = 0;

    public function use(): void
    {
        $this->uses++;
    }
}

final class OneLookDuty implements BackgroundDuty
{
    public int $shutdowns = 0;

    private bool $looked = false;

    public function __construct(private readonly CountedService $service) {}

    #[Override]
    public function name(): string
    {
        return 'one-look';
    }

    #[Override]
    public function tick(): Result
    {
        if ($this->looked) {
            return Result::noOp();
        }
        $this->looked = true;
        $this->service->use();

        return Result::success();
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return 30;
    }

    #[Override]
    public function shutdown(): void
    {
        $this->shutdowns++;
    }
}

final class BacklogAndRecycleDuty implements BackgroundDuty, DutyWithBacklog, DutyThatRecyclesTheRunner
{
    public int $ticks = 0;

    public int $shutdowns = 0;

    public function __construct(private readonly int $nextTick = 0, private readonly bool $throws = false) {}

    #[Override]
    public function name(): string
    {
        return 'counting';
    }

    #[Override]
    public function tick(): Result
    {
        $this->ticks++;
        if ($this->throws) {
            (new ThrowingOperation())();
        }

        return Result::success();
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->nextTick;
    }

    #[Override]
    public function hasBacklog(): bool
    {
        return true;
    }

    #[Override]
    public function recycleReason(): string
    {
        return 'it asks';
    }

    #[Override]
    public function shutdown(): void
    {
        $this->shutdowns++;
    }
}
