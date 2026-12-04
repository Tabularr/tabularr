<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure\Presence;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Realtime\Mercure\Presence\PresencePolicy;
use App\Realtime\Mercure\Presence\PresenceState;
use App\Realtime\Mercure\Presence\PresenceTopicClass;
use PHPUnit\Framework\TestCase;

/**
 * Behavior of the TTL-cached presence gate with a fake probe and fake clock.
 * No hub, no sleeps. Exercises the required cases: cache hits, cache
 * expiry, exact-topic keying, authorization/transport failures mapped to
 * unknown, fail-open vs fail-closed delivery, and monitor-opened-after-start
 * hydration.
 */
final class CachedMercurePresenceTest extends TestCase
{
    private function topic(): string
    {
        return MercureTopics::taskFiles(42);
    }

    public function testCacheHitAmortizesRepeatedCallsWithinTtl(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock();
        $presence = $this->presence($probe, $clock);

        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));
        }

        // One probe amortised over five publish decisions.
        self::assertSame([$this->topic()], $probe->queriedTopics);
        $metrics = $presence->metricsSnapshot();
        self::assertSame(1, $metrics['queries']);
        self::assertSame(1, $metrics['cache_misses']);
        self::assertSame(4, $metrics['cache_hits']);
        self::assertSame(5, $metrics['published']);
        self::assertSame(0, $metrics['suppressed']);
    }

    public function testCacheExpiresAfterTtlAndRequeries(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock();
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(0.4); // still inside the 0.5s job-monitor window
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(0.2); // now 0.6s since first probe → expired
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);

        self::assertSame(2, $presence->metricsSnapshot()['queries']);
        self::assertSame(1, $presence->metricsSnapshot()['cache_hits']);
    }

    public function testBrowserClassUsesLongerTtl(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock();
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::Browser);
        $clock->advance(0.6); // would have expired a job-monitor window, but browser TTL is 1s
        $presence->presenceOf($this->topic(), PresenceTopicClass::Browser);

        self::assertSame(1, $presence->metricsSnapshot()['queries']);
    }

    public function testExactTopicKeyingQueriesEachTopicSeparately(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        $topicOne = MercureTopics::taskFiles(1);
        $topicTwo = MercureTopics::taskFiles(2);
        $presence->presenceOf($topicOne, PresenceTopicClass::JobMonitor);
        $presence->presenceOf($topicTwo, PresenceTopicClass::JobMonitor);
        $presence->presenceOf($topicOne, PresenceTopicClass::JobMonitor);

        self::assertSame([$topicOne, $topicTwo], $probe->queriedTopics);
        self::assertSame(2, $presence->metricsSnapshot()['queries']);
    }

    public function testKnownPresentPublishesUnderBothPolicies(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        self::assertSame(PresenceState::Present, $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor));
        self::assertTrue($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));
        self::assertTrue($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailClosed));
    }

    public function testKnownAbsentSuppressesUnderBothPolicies(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(false));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        self::assertSame(PresenceState::Absent, $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor));
        self::assertFalse($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));
        self::assertFalse($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailClosed));
        // Known-absent is the case that yields zero per-file POSTs. The whole point.
        self::assertSame(2, $presence->metricsSnapshot()['suppressed']);
    }

    public function testFailureMapsToUnknownFailOpenPublishesFailClosedSuppresses(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::runtimeFailure('hub unreachable'));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        self::assertSame(PresenceState::Unknown, $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor));
        // required delivery fails open; optional decoration fails closed.
        self::assertTrue($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));
        self::assertFalse($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailClosed));
        self::assertSame(1, $presence->metricsSnapshot()['failures']);
        // Unknown is cached, so a dead hub does not re-probe on every event.
        self::assertSame(1, $presence->metricsSnapshot()['queries']);
    }

    /**
     * A hub that does not answer is asked once per topic per failure window. The job-monitor
     * TTL is half a second, so without the window every event after the first half second
     * paid another timed-out probe and logged another Warning.
     */
    public function testAFailedProbeIsNotRepeatedWithinTheFailureWindow(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::runtimeFailure('hub unreachable'));
        $clock = new FakeMonotonicClock(1_000.0);
        $presence = $this->presence($probe, $clock);
        $window = (float) SettingsRegistry::MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS;

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance($window - 0.1);
        self::assertSame(PresenceState::Unknown, $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor));
        self::assertSame(1, $presence->metricsSnapshot()['queries']);

        $clock->advance(0.1);
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        self::assertSame(2, $presence->metricsSnapshot()['queries'], 'The window ends and the hub is asked again.');
    }

    /**
     * The window starts when the failed probe returns. A probe that waited out its connect
     * timeout and was stamped before it started would lose that wait from its window.
     */
    public function testTheFailureWindowStartsWhenTheProbeReturns(): void
    {
        $clock = new FakeMonotonicClock(1_000.0);
        $probe = new FakePresenceProbe(static function () use ($clock): Result {
            $clock->advance(0.5);
            return Result::runtimeFailure('Connection timed out after 500 milliseconds');
        });
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(SettingsRegistry::MERCURE_PRESENCE_FAILURE_WINDOW_SECONDS - 0.2);
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);

        self::assertSame(1, $presence->metricsSnapshot()['queries']);
    }

    /** An answered probe keeps its topic class TTL, so a monitor opened mid-run is seen quickly. */
    public function testAnAnsweredProbeKeepsTheTopicClassTtl(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(false));
        $clock = new FakeMonotonicClock(1_000.0);
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(PresenceTopicClass::JobMonitor->ttlSeconds());
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);

        self::assertSame(2, $presence->metricsSnapshot()['queries']);
    }

    public function testMonitorOpenedAfterJobStartHydratesWithinTtl(): void
    {
        $subscriberPresent = false;
        $probe = new FakePresenceProbe(static function () use (&$subscriberPresent): Result {
            return Result::successWithBool($subscriberPresent);
        });
        $clock = new FakeMonotonicClock();
        $presence = $this->presence($probe, $clock);

        // Job starts before the monitor is open → suppressed.
        self::assertFalse($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));

        // Operator opens the monitor; the cached absent snapshot expires within the TTL.
        $subscriberPresent = true;
        $clock->advance(0.6);

        // The next tick re-probes and now delivers.
        self::assertTrue($presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen));
        self::assertSame(2, $presence->metricsSnapshot()['queries']);
    }

    public function testResetForRunClearsCacheAndMetrics(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        $presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen);
        $presence->resetForRun();

        self::assertSame(
            ['cache_hits' => 0, 'cache_misses' => 0, 'queries' => 0, 'failures' => 0, 'published' => 0, 'suppressed' => 0],
            $presence->metricsSnapshot(),
        );

        // Cache cleared → the same topic re-probes rather than returning a stale snapshot.
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        self::assertSame(2, count($probe->queriedTopics));
    }

    public function testFlushMetricsEmitsOneLineAndResetsCountersButKeepsCache(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')
            ->with(self::stringContains('Metrics (run '));

        $presence = $this->presence($probe, $clock, $logger);
        $presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen);

        $presence->flushMetrics('run 42');

        // Counters reset...
        self::assertSame(0, $presence->metricsSnapshot()['queries']);
        // ...but the cache survives, so the next call within TTL is a hit (no new probe).
        $presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen);
        self::assertSame([$this->topic()], $probe->queriedTopics);
        self::assertSame(1, $presence->metricsSnapshot()['cache_hits']);
    }

    public function testFlushMetricsIsSilentWhenNothingHappened(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('debug');

        $presence = $this->presence($probe, new FakeMonotonicClock(), $logger);
        $presence->flushMetrics();
    }

    private function presence(
        MercurePresenceProbe $probe,
        MonotonicClock $clock,
        ?LoggerInterface $logger = null,
    ): CachedMercurePresence {
        return new CachedMercurePresence(
            $probe,
            $clock,
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
        );
    }

    /**
     * THE TTL IS AN AGE, AND THE CLOCK DOES NOT START AT ZERO IN PRODUCTION.
     *
     * `$now - $entry['at']` is the entry's age; every test above runs on a clock that
     * begins at 0.0, where `$now + $entry['at']` is the same number and the subtraction
     * cannot be seen. On a real monotonic clock, seconds since boot, a sum is
     * instantly past any TTL, so every lookup misses, every publish re-probes the hub,
     * and the cache that exists to amortise a network round trip does nothing.
     *
     * Kills `CachedMercurePresence.php:79:Minus`.
     */
    public function testTheTtlComparesAnAgeAndNotASumOfTimestamps(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock(86_400.0);
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(0.1);
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);

        self::assertSame(1, $presence->metricsSnapshot()['queries'], 'The second lookup must be a cache hit.');
    }

    /**
     * The boundary itself: an entry exactly TTL seconds old is EXPIRED. `<` and `<=`
     * differ only there, and only a fake clock can stand on it.
     *
     * Kills `CachedMercurePresence.php:79:LessThan`.
     */
    public function testAnEntryExactlyTtlSecondsOldIsAlreadyExpired(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::successWithBool(true));
        $clock = new FakeMonotonicClock(1_000.0);
        $presence = $this->presence($probe, $clock);

        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);
        $clock->advance(PresenceTopicClass::JobMonitor->ttlSeconds());
        $presence->presenceOf($this->topic(), PresenceTopicClass::JobMonitor);

        self::assertSame(2, $presence->metricsSnapshot()['queries']);
    }

    /**
     * `flushMetrics()` reports the counters and zeroes them. Zeroing them to anything
     * else makes the NEXT summary read as negative work done, and `array_sum() === 0`,
     * the guard that keeps a quiet run from logging at all. Never fires again.
     *
     * Kills the four `CachedMercurePresence.php:148`-`:152:DecrementInteger` mutants.
     */
    public function testFlushingTheMetricsZeroesEveryCounter(): void
    {
        $probe = new FakePresenceProbe(static fn(): Result => Result::runtimeFailure('hub down'));
        $presence = $this->presence($probe, new FakeMonotonicClock());

        $presence->shouldPublish($this->topic(), PresenceTopicClass::JobMonitor, PresencePolicy::FailOpen);
        $presence->shouldPublish($this->topic(), PresenceTopicClass::Browser, PresencePolicy::FailClosed);
        self::assertNotSame(0, array_sum($presence->metricsSnapshot()));

        $presence->flushMetrics('run boundary');

        self::assertSame(
            ['cache_hits' => 0, 'cache_misses' => 0, 'queries' => 0, 'failures' => 0, 'published' => 0, 'suppressed' => 0],
            $presence->metricsSnapshot(),
        );
    }

}

/**
 * Deterministic monotonic clock for TTL tests.
 */
final class FakeMonotonicClock implements MonotonicClock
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

/**
 * Scripted presence probe that records the topics it was asked about.
 */
final class FakePresenceProbe implements MercurePresenceProbe
{
    public int $closed = 0;

    public function closeConnection(): void
    {
        $this->closed++;
    }

    /** @var callable(string): Result<bool> */
    private $responder;

    /** @var list<string> */
    public array $queriedTopics = [];

    /**
     * @param callable(string): Result<bool> $responder
     */
    public function __construct(callable $responder)
    {
        $this->responder = $responder;
    }

    public function hasSubscribers(string $topic): Result
    {
        $this->queriedTopics[] = $topic;
        return ($this->responder)($topic);
    }
}
