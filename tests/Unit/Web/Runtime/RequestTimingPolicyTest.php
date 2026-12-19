<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Runtime;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\WorkerActivity;
use App\Core\Utils\NameMark;
use App\Web\Runtime\RequestTimingPolicy;
use PHPUnit\Framework\TestCase;

final class RequestTimingPolicyTest extends TestCase
{
    /**
     * The Events row names no route, so the line beside it is the only record of the page and
     * its time. It is kept at the default Minimum Log Level and stays below the Events rows.
     */
    public function testTheSlowPageDetailIsKeptAtTheDefaultLevelAndMakesNoEventsRow(): void
    {
        $default = \App\Core\Logging\LogThreshold::tryFromName(SettingsRegistry::defaultFor('minimum_log_level'));

        self::assertNotNull($default);
        self::assertTrue($default->allows(RequestTimingPolicy::detailLevel()), 'the default log keeps the route and time');
        self::assertFalse(\App\Core\Logging\LogThreshold::Warning->allows(RequestTimingPolicy::detailLevel()), 'one Events row a slow page, not two');
    }

    public function testSettingsAndOtherRoutesHaveDistinctHealthMessages(): void
    {
        self::assertSame(NameMark::fromStars('A *Settings* page took longer than expected to respond.'), RequestTimingPolicy::eventMessage('/settings/security'));
        self::assertSame('A page took longer than expected to respond.', RequestTimingPolicy::eventMessage('/api/fake'));
    }

    public function testExpectedMediaTableCostHasAnEndpointSpecificThreshold(): void
    {
        self::assertSame(
            SettingsRegistry::SLOW_MEDIA_REQUEST_THRESHOLD_MS,
            RequestTimingPolicy::thresholdMs('/media'),
        );
        self::assertGreaterThan(
            RequestTimingPolicy::thresholdMs('/settings/events'),
            RequestTimingPolicy::thresholdMs('/media'),
        );
    }

    /** A group reads one series after another, and each would be a slow-page row on Settings, Events. */
    public function testASeriesOfTheEpisodeOrderDialogMayWaitForPlex(): void
    {
        foreach (['/partials/title/12/set-episode-order', '/partials/set-episode-order/accounts', '/ui/title/12/set-episode-order.csv'] as $path) {
            self::assertGreaterThanOrEqual(10_000, RequestTimingPolicy::thresholdMs($path), $path);
        }
        self::assertSame(SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS, RequestTimingPolicy::thresholdMs('/partials/title/12/tags'));
    }

    public function testTheHealthSentenceIsStableAcrossTimingAndQueryVariations(): void
    {
        self::assertSame(
            NameMark::fromStars('The *Media Table* took longer than expected to respond.'),
            RequestTimingPolicy::eventMessage('/media'),
        );
        self::assertStringNotContainsString('ms', RequestTimingPolicy::eventMessage('/media'));
    }

    /**
     * A worker's first minute compiles code and builds its container, so a slow page then is a
     * notice and stays off the Events page. A warm worker's slow page is a warning.
     */
    public function testASlowPageWarnsOnlyOnceTheWorkerHasWarmedUp(): void
    {
        self::assertSame(
            [\App\Core\Models\LogLevel::Notice, \App\Core\Models\LogLevel::Notice, \App\Core\Models\LogLevel::Warning],
            [
                RequestTimingPolicy::eventLevel('/media', 0.0),
                RequestTimingPolicy::eventLevel('/media', SettingsRegistry::SLOW_REQUEST_WARM_UP_SECONDS - 0.5),
                RequestTimingPolicy::eventLevel('/media', SettingsRegistry::SLOW_REQUEST_WARM_UP_SECONDS),
            ],
        );
    }

    /**
     * Tabularr's own calls, the background runner's memory release and the Windows tray's
     * activity poll, are no page a person waited for, so a slow one is a notice and stays off
     * the Events page. The sixth purge's Events page held four warnings for the release.
     */
    public function testTabularrsOwnCallsNeverWarnThatAPageWasSlow(): void
    {
        $warm = SettingsRegistry::SLOW_REQUEST_WARM_UP_SECONDS + 60.0;

        self::assertSame(\App\Core\Models\LogLevel::Notice, RequestTimingPolicy::eventLevel(WorkerActivity::RELEASE_PROBE_PATH, $warm));
        self::assertSame(\App\Core\Models\LogLevel::Notice, RequestTimingPolicy::eventLevel('/ui/system/tray-activity', $warm));
        self::assertSame(\App\Core\Models\LogLevel::Warning, RequestTimingPolicy::eventLevel('/ui/system/memory/release', $warm), 'The button a person presses still warns.');
    }

    /**
     * An icon request waits on a third party, so it is slow only past the proxy's own bounds.
     *
     * Every icon that waited out the catalog's connect timeout on an install with no internet
     * raised a slow-page row on Settings, Events (offline finding 1 of 2026-10-19).
     */
    public function testAnIconRequestIsSlowOnlyPastTheCatalogsOwnTimeout(): void
    {
        $threshold = RequestTimingPolicy::thresholdMs('/ui/icons/iconify/mdi/movie');

        self::assertSame($threshold, RequestTimingPolicy::thresholdMs('/ui/icons/search'));
        self::assertGreaterThan(
            SettingsRegistry::ICON_PROXY_PROBE_WAIT_MILLISECONDS + SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS * 1000,
            $threshold,
        );
        self::assertSame(SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS, RequestTimingPolicy::thresholdMs('/api/iconsets'));
    }

    public function testUnknownRoutesKeepTheConservativeDefault(): void
    {
        self::assertSame(
            SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS,
            RequestTimingPolicy::thresholdMs('/api/health'),
        );
    }

    /**
     * A slow request's line names how long it waited for a busy worker, the worker, how long it
     * sat idle before, and the kept values it counted again, so the line alone tells a request
     * that waited behind others from one a cold worker served and one that counted again.
     */
    public function testTheSlowRequestLineSaysHowLongItWaitedWhoServedItAndWhatItCountedAgain(): void
    {
        self::assertSame(
            'Slow request detail: 2350ms GET /media (status=200) waited=412ms worker=4f2a idle=312.5s recounts=3 (2104ms)',
            RequestTimingPolicy::detailMessage(2350.2, 'GET', '/media', 200, 411.6, '4f2a', 312.46, 3, 2104.4),
        );
        self::assertSame(
            'Slow request detail: 600ms POST /x (status=303) waited=unknown worker=4f2a idle=first recounts=0 (0ms)',
            RequestTimingPolicy::detailMessage(600.0, 'POST', '/x', 303, null, '4f2a', null, 0, 0.0),
        );
    }

    /**
     * The wait is the time between the arrival Caddy stamped, in milliseconds, and the moment a
     * worker took the request, in seconds. A header that is missing or holds no time, or a wait
     * past the limit, reads as unknown, and the clock's precision never makes a wait negative.
     *
     * @param ?float $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('arrivals')]
    public function testTheWaitIsReadFromTheArrivalTimeCaddyStamped(?string $arrived, float $startedAt, ?float $expected): void
    {
        $waited = RequestTimingPolicy::waitedMs($arrived, $startedAt);

        if ($expected === null) {
            self::assertNull($waited);

            return;
        }
        self::assertNotNull($waited);
        self::assertEqualsWithDelta($expected, $waited, 0.01);
    }

    /** @return iterable<string, array{?string, float, ?float}> */
    public static function arrivals(): iterable
    {
        yield 'a request that waited 580 ms' => ['1764806400000', 1764806400.58, 580.0];
        yield 'a request a worker took at once' => ['1764806400000', 1764806400.0, 0.0];
        yield "an arrival a little after the start, from the clock's precision" => ['1764806400001', 1764806400.0, 0.0];
        yield 'surrounding blanks' => [' 1764806400000 ', 1764806400.25, 250.0];
        yield "no header, as behind PHP's own server" => [null, 1764806400.0, null];
        yield 'an empty header' => ['', 1764806400.0, null];
        yield 'a time with a fraction' => ['1764806400000.5', 1764806400.0, null];
        yield 'a negative time' => ['-5', 1764806400.0, null];
        yield 'text' => ['soon', 1764806400.0, null];
        yield 'a wait past the limit' => ['1764806400000', 1764806400.0 + (SettingsRegistry::ARRIVAL_WAIT_LIMIT_MS + 1) / 1000, null];
        yield 'a wait at the limit' => ['1764806400000', 1764806400.0 + SettingsRegistry::ARRIVAL_WAIT_LIMIT_MS / 1000, (float) SettingsRegistry::ARRIVAL_WAIT_LIMIT_MS];
    }

    /** A request is slow when its wait for a worker and its own time together pass the threshold. */
    public function testTheWaitCountsTowardsTheSlowThreshold(): void
    {
        $threshold = (float) SettingsRegistry::SLOW_REQUEST_THRESHOLD_MS;

        self::assertFalse(RequestTimingPolicy::isSlow('/api/health', $threshold, null));
        self::assertFalse(RequestTimingPolicy::isSlow('/api/health', $threshold - 100, 100.0));
        self::assertTrue(RequestTimingPolicy::isSlow('/api/health', $threshold - 100, 100.5));
        self::assertTrue(RequestTimingPolicy::isSlow('/api/health', $threshold + 0.5, null));
    }
}
