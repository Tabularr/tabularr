<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Holds the two rules that keep an automatic library-statistics run off the page load it
 * would compete with. And, just as importantly, keep it happening at all.
 *
 * Statistics is the heaviest thing the app starts on its own, and the stale panel is what
 * starts it. Unbraked that POST goes out on `load`, during the first page view. The wait
 * has to sit on this trigger: the web tier's only clock is process age, and a hold
 * anchored there was hours stale on a running worker and skipped outright under the
 * built-in dev server, so it never declined anything a person would notice.
 */
final class LibraryStatsPanelStaleComputeTest extends TestCase
{
    /**
     * @param bool $statsRunActive Whether a statistics run is queued or running right now
     *        The ONLY thing the spinner may be drawn from.
     */
    private function renderStalePanel(bool $statsRunActive = false): string
    {
        $libraryId = 7;
        $libraryName = 'Test Library';
        $libraryMediaType = 'unknown';
        $isAllLibraries = false;
        $isStale = true;
        $headerBackground = 'banner';
        $stats = [];

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** The compute POST waits out the page load instead of joining it. */
    public function testTheStaleComputePostIsDelayedRatherThanFiringOnLoad(): void
    {
        $html = $this->renderStalePanel();

        self::assertStringContainsString(
            'hx-trigger="load delay:' . SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS . 's"',
            $html,
            'The stale panel must hold its compute POST back from the page load.',
        );
        self::assertStringNotContainsString(
            'hx-trigger="load"',
            $html,
            'An undelayed load trigger starts the statistics task during the first page view.',
        );
    }

    /**
     * The regression this file exists for. The spinner's re-fetch swaps the panel, which
     * replaces the delayed element and restarts its timer. So a poll at or below the delay
     * pre-empts the compute on every cycle and the statistics never run at all. That failure
     * mode is why a client-side delay was once rejected outright; the ordering is what makes
     * it safe, so it is asserted rather than left to the reader of two constants.
     */
    public function testTheStalePollCannotPreemptTheDelayedCompute(): void
    {
        self::assertGreaterThan(
            SettingsRegistry::LIBRARY_STATS_AUTO_LAUNCH_DELAY_SECONDS,
            SettingsRegistry::LIBRARY_STATS_STALE_POLL_SECONDS,
            'A stale poll at or below the compute delay restarts the timer forever.',
        );

        self::assertStringContainsString(
            'hx-trigger="libraryStatsReady consume, every ' . SettingsRegistry::LIBRARY_STATS_STALE_POLL_SECONDS . 's, live-updates-opened from:body"',
            $this->renderStalePanel(),
        );
    }

    /**
     * The compute URL names no library: the run behind "Analyzing Libraries" is every
     * library, so the request that starts it must not carry a scope for the panel to
     * narrow it to. See LibraryStatsController::libraryPanelCompute().
     */
    public function testTheComputeRequestCarriesNoLibraryScope(): void
    {
        $html = $this->renderStalePanel();

        $matched = preg_match('/hx-post="([^"]+)"/', $html, $matches);
        if ($matched !== 1 || !isset($matches[1])) {
            self::fail('The stale panel must post to the compute endpoint.');
        }

        self::assertSame('/partials/library-panel/compute', $matches[1]);
    }

    /**
     * The regression this suite gained on 2026-08-25. "Analyzing Libraries" is a claim
     * about right now, and staleness is not that claim: the panel goes stale the instant
     * the TTL lapses, but the run does not begin until the delayed trigger fires a minute
     * later. Keyed on staleness, the spinner spent that whole minute asserting work that
     * did not exist.
     */
    public function testAStalePanelWithNoRunUnderWayDoesNotClaimToBeAnalyzing(): void
    {
        $html = $this->renderStalePanel(statsRunActive: false);

        self::assertStringNotContainsString('Analyzing Libraries', $html);
        self::assertStringNotContainsString('fa-spin', $html);
        self::assertStringContainsString('library-stats-activity--idle', $html);
    }

    /** Once the run really is under way, the panel says so. */
    public function testTheSpinnerAppearsWhileARunIsActuallyUnderWay(): void
    {
        $html = $this->renderStalePanel(statsRunActive: true);

        self::assertStringContainsString('Analyzing Libraries', $html);
        self::assertStringContainsString('fa-spin', $html);
        self::assertStringNotContainsString('library-stats-activity--idle', $html);
    }

    /**
     * The watcher outlives the spinner. It carries the Mercure listener and the fallback
     * poll, so hiding it along with the spinner would strand a stale panel with no way to
     * discover that the figures are ready. The panel would sit on old numbers until the
     * page was reloaded by hand.
     */
    public function testTheRefreshWatcherIsPresentEvenWithNoRunUnderWay(): void
    {
        $html = $this->renderStalePanel(statsRunActive: false);

        self::assertStringContainsString('id="library-stats-watcher"', $html);
        self::assertStringContainsString(
            'hx-trigger="libraryStatsReady consume, every ' . SettingsRegistry::LIBRARY_STATS_STALE_POLL_SECONDS . 's, live-updates-opened from:body"',
            $html,
        );
    }

    /**
     * A second run must not be queueable from a panel that is already watching one, and
     * the launch that does happen has to turn the spinner on when it happens rather than
     * up to a poll interval later.
     */
    public function testAnActiveRunWithdrawsTheComputeTriggerAndAnIdleOneRefreshesOnLaunch(): void
    {
        self::assertStringNotContainsString(
            'hx-post',
            $this->renderStalePanel(statsRunActive: true),
            'A panel watching a live run must not be able to queue another.',
        );

        $idle = $this->renderStalePanel(statsRunActive: false);
        self::assertStringContainsString('data-hx-after-request="htmx.trigger-after"', $idle);
        self::assertStringContainsString('data-trigger-target="#library-stats-watcher"', $idle);
        self::assertStringContainsString(
            'data-trigger-event="libraryStatsReady"',
            $idle,
            'The launch must re-render the panel so the spinner starts with the work.',
        );
    }

    /**
     * A fresh panel has nothing to launch, so it must not carry the trigger at all.
     * otherwise every render of every library page queues another statistics run.
     */
    public function testAFreshPanelAsksForNothing(): void
    {
        $libraryId = 7;
        $libraryName = 'Test Library';
        $libraryMediaType = 'unknown';
        $isAllLibraries = false;
        $isStale = false;
        $statsRunActive = false;
        $headerBackground = 'banner';
        $stats = [];

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/library-stats-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringNotContainsString('/partials/library-panel/compute', $html);
    }
}
