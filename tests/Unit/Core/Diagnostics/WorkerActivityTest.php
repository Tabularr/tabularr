<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Config\Deployment\MercureHubIdentity;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\TestCase;

/**
 * The worker-side half of the idle-release decision, driven with a fake clock so the
 * boundaries are exact rather than approximately-after-a-sleep.
 */
final class WorkerActivityTest extends TestCase
{
    public function testAWorkerThatHasServedNothingIsIdleSinceItStarted(): void
    {
        $clock = new WorkerActivityFakeClock(100.0);
        $activity = new WorkerActivity($clock);

        $clock->advance(45.0);

        // Not zero: a pool member that never gets routed to has genuinely been idle,
        // and reporting otherwise would exclude it from reclamation forever.
        self::assertSame(45.0, $activity->idleSeconds());
    }

    public function testServingARequestResetsTheIdleClock(): void
    {
        $clock = new WorkerActivityFakeClock();
        $activity = new WorkerActivity($clock);

        $clock->advance(600.0);
        $activity->stampRequest();
        $clock->advance(12.0);

        self::assertSame(12.0, $activity->idleSeconds());
    }

    /**
     * A worker asked the instant it started has been idle for zero seconds, not one.
     *
     * The floor is there for a clock that goes backwards, and its value is load-bearing:
     * the idle threshold is compared against this figure, so a floor of one second
     * quietly ages every brand-new worker into the reclaimable band the moment the pool
     * comes up, which is precisely when there is nothing to give back.
     */
    public function testAWorkerAskedAtTheInstantItStartedIsIdleForZeroSeconds(): void
    {
        $activity = new WorkerActivity(new WorkerActivityFakeClock(100.0));

        self::assertSame(0.0, $activity->idleSeconds());
    }

    public function testWorkerIdIsStableAcrossCallsAndDistinctBetweenWorkers(): void
    {
        $first = new WorkerActivity(new WorkerActivityFakeClock());
        $second = new WorkerActivity(new WorkerActivityFakeClock());

        self::assertSame($first->workerId(), $first->workerId());
        self::assertNotSame($first->workerId(), $second->workerId());
        self::assertNotSame('', $first->workerId());
    }

    /**
     * A worker that has served nothing holds only what its start built, which a release or a
     * restart would build again, so it counts as released until it serves a page.
     */
    public function testAFreshWorkerHasNothingToRelease(): void
    {
        $activity = new WorkerActivity(new WorkerActivityFakeClock());

        self::assertTrue($activity->hasReleasedSinceLastRequest());
    }

    public function testAReleaseWithNoTrafficSinceCountsAsAlreadyReleased(): void
    {
        $clock = new WorkerActivityFakeClock();
        $activity = new WorkerActivity($clock);

        $activity->stampRequest();
        $clock->advance(1800.0);
        $activity->markReleased();
        $clock->advance(1800.0);

        // This is what stops a caller polling every 30s from re-trimming an empty
        // worker for the whole night.
        self::assertTrue($activity->hasReleasedSinceLastRequest());
    }

    public function testTrafficAfterAReleaseMakesTheWorkerReleasableAgain(): void
    {
        $clock = new WorkerActivityFakeClock();
        $activity = new WorkerActivity($clock);

        $activity->markReleased();
        $clock->advance(10.0);
        $activity->stampRequest();

        // The request may well have refilled the cache, which is exactly the state a
        // second release exists for.
        self::assertFalse($activity->hasReleasedSinceLastRequest());
    }

    /**
     * The two events can land in the same clock reading. A release triggered by a
     * scheduler tick that coincides with a request, or any fake clock in a test. Order
     * is what decides, and it must decide the same way at equal timestamps.
     */
    public function testOrderDecidesWhenBothEventsShareAnInstant(): void
    {
        $servedThenReleased = new WorkerActivity(new WorkerActivityFakeClock());
        $servedThenReleased->stampRequest();
        $servedThenReleased->markReleased();
        self::assertTrue($servedThenReleased->hasReleasedSinceLastRequest());

        $releasedThenServed = new WorkerActivity(new WorkerActivityFakeClock());
        $releasedThenServed->markReleased();
        $releasedThenServed->stampRequest();
        self::assertFalse($releasedThenServed->hasReleasedSinceLastRequest());
    }

    public function testOrdinaryPageAndPartialTrafficCountsAsActivity(): void
    {
        self::assertTrue(WorkerActivity::countsAsActivity('/', null, null));
        self::assertTrue(WorkerActivity::countsAsActivity('/folders', null, null));
        // Session-authed /ui/* endpoints (widget polls, HTMX partials) are browser
        // traffic. Someone has a tab open, so the worker really is in use.
        self::assertTrue(WorkerActivity::countsAsActivity('/ui/settings/memory', null, null));
        self::assertTrue(WorkerActivity::countsAsActivity('/login', null, null));
    }

    public function testTheReleaseProbeItselfDoesNotCountAsActivity(): void
    {
        // Otherwise the first call of a fanout marks the answering worker busy and no
        // second worker could ever be released.
        self::assertFalse(WorkerActivity::countsAsActivity(WorkerActivity::RELEASE_PROBE_PATH, null, null));
        self::assertFalse(WorkerActivity::countsAsActivity('/ui/system/memory/idle-release', null, null));
    }

    public function testScriptsAndWebhooksDoNotCountAsActivity(): void
    {
        // Their work runs in task subprocesses rather than in this worker's caches.
        self::assertFalse(WorkerActivity::countsAsActivity('/api/v1/jobs', null, null));
        self::assertFalse(WorkerActivity::countsAsActivity('/hooks/triggers/12', null, null));
        self::assertFalse(WorkerActivity::countsAsActivity('/hooks/stats', null, null));
    }

    public function testTheUptimeProbeDoesNotCountAsActivity(): void
    {
        // /api/health exists to be polled by a monitor around the clock. If polling it
        // stamped the worker, a 30-second uptime check would keep every worker
        // permanently "active" and the idle release would never fire at all.
        self::assertFalse(WorkerActivity::countsAsActivity('/api/health', null, null));
        // ...but only that exact path: a hypothetical sibling is not the probe.
        self::assertTrue(WorkerActivity::countsAsActivity('/api/healthcheck', null, null));
    }

    public function testTheTrayPollDoesNotCountAsActivity(): void
    {
        // The Windows tray asks every few seconds for as long as it runs, so counting it would
        // keep the idle release from ever firing on a machine with the tray open.
        self::assertFalse(WorkerActivity::countsAsActivity('/ui/system/tray-activity', null, null));
    }

    public function testThePageRenewingItsLiveUpdatesTokenDoesNotCountAsActivity(): void
    {
        // An open page renews its hub cookie every 20 minutes whether anybody looks at it, so
        // counting it would keep every worker active for as long as a tab stays open.
        self::assertFalse(WorkerActivity::countsAsActivity(MercureHubIdentity::RENEW_PATH, null, null));
        self::assertFalse(WorkerActivity::countsAsActivity('/ui/session/live-updates-token', null, null));
        self::assertTrue(WorkerActivity::countsAsActivity('/ui/session/csrf-token', null, null));
    }
}

/**
 * Monotonic clock the test drives by hand. Named for this file so it cannot collide
 * with the identically-shaped fakes in the presence tests (PHPUnit shares one global
 * class namespace across the suite).
 */
final class WorkerActivityFakeClock implements MonotonicClock
{
    public function __construct(private float $t = 0.0) {}

    public function now(): float
    {
        return $this->t;
    }

    public function advance(float $seconds): void
    {
        $this->t += $seconds;
    }
}
