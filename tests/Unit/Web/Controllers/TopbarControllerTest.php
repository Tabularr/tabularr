<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Controllers\TopbarController;
use App\Web\Http\Request;
use App\Web\Services\FeatureSwitches;
use App\Web\Services\MatchesOverview;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Services\TopbarCounts;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The top bar's alerts answer a count's change with the alerts, the Pages button, and the rows of
 * the Pages menu, so a count that the server pushes reaches all three without a reload.
 *
 * Mirrors: src/Web/Controllers/TopbarController.php
 */
final class TopbarControllerTest extends TestCase
{
    private function controller(int $staged, int $review, bool $stagedFails = false): TopbarController
    {
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('countWaiting')->willReturn($stagedFails ? Result::databaseFailure('Count unavailable.') : Result::successWithInt($staged));
        $counts = new TopbarCounts(
            $stagedOutputs,
            self::createStub(TaskJobRepository::class),
            self::createConfiguredStub(MatchesOverview::class, ['waiting' => ['count' => $review, 'name' => $review > 0 ? 'Metadata Matches, ' . $review . ' titles wait under Title Matching' : 'Metadata Matches, nothing waits']]),
            self::createStub(NewSubtitlesPage::class),
            new FeatureSwitches(self::createConfiguredStub(Config::class, ['settingBool' => true])),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        return new TopbarController($counts, new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'));
    }

    public function testACountReachesTheAlertThePagesButtonAndTheMenu(): void
    {
        $body = $this->controller(1284, 0)->alerts(new Request('GET', '/partials/topbar-alerts'))->getBody();

        self::assertStringContainsString('<span class="btn-count-badge topbar-alert-num">1,284</span>', $body);
        self::assertStringContainsString('<span class="btn-count-badge topbar-pages-num">1,284</span>', $body);
        self::assertStringContainsString('aria-label="Pages: Staged Files, 1,284 waiting"', $body);
        self::assertStringContainsString('<div id="topbar-pages-rows"', $body);
        self::assertStringContainsString('aria-label="Staged Files, 1,284 waiting"', $body);
        self::assertStringContainsString('aria-label="Metadata Matches, nothing waits"', $body);
    }

    /** A failed read hides the alert until the next change, as the first paint does. */
    public function testAFailedReadHidesTheAlert(): void
    {
        $body = $this->controller(0, 3, stagedFails: true)->alerts(new Request('GET', '/partials/topbar-alerts'))->getBody();

        self::assertSame(1, preg_match('~<a id="topbar-alert-staged"[^>]*>~', $body, $staged));
        self::assertStringContainsString('hidden', $staged[0] ?? '');
        self::assertStringContainsString('<span class="btn-count-badge topbar-pages-num">3</span>', $body);
    }

    /** The page that asked keeps its alert's mark and its row's current page. */
    public function testThePageThatAskedKeepsItsMark(): void
    {
        $body = $this->controller(0, 5)->alerts(new Request('GET', '/partials/topbar-alerts', ['active' => 'review-matches']))->getBody();

        self::assertSame(1, preg_match('~<a id="topbar-alert-review-matches"[^>]*>~', $body, $link));
        self::assertStringContainsString('is-active', $link[0] ?? '');
        self::assertStringContainsString('hx-get="/partials/topbar-alerts?active=review-matches"', $body);
        self::assertStringContainsString('aria-current="page"', $body);
    }

    /** A page id that is not an alert page asks for no mark, so nothing foreign reaches the address. */
    public function testAnUnknownPageIsNoMark(): void
    {
        $body = $this->controller(1, 1)->alerts(new Request('GET', '/partials/topbar-alerts', ['active' => '"><x']))->getBody();

        self::assertStringContainsString('hx-get="/partials/topbar-alerts"', $body);
        self::assertStringNotContainsString('is-active', $body);
        self::assertStringNotContainsString('<x', $body);
    }
}
