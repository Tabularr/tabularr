<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\RunsDueNow;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Services\FeatureSwitches;
use App\Web\Services\MatchesOverview;
use App\Web\Services\NewSubtitlesPage;
use App\Web\Services\TopbarCounts;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The top bar is complete in the first response, so nothing arrives later and shifts it.
 *
 * Mirrors: src/Web/Views/layout.php, src/Web/Views/partials/topbar-alerts.php,
 * src/Web/Views/partials/topbar-pages-rows.php.
 */
final class LayoutTopbarFirstPaintTest extends TestCase
{
    /** @var array<string, bool> Each feature switch's value, on unless a test turns it off. */
    private array $switches = [];

    /** @param array<string, mixed> $data */
    private function renderLayout(?TopbarCounts $counts, array $data = []): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');
            if ($counts !== null) {
                $renderer->setGlobal('topbarCounts', $counts);
            }

            return $renderer->render('layout.php', $data + [
                'activeNav'   => 'general',
                'contentHtml' => '',
                'csrfToken'   => 'test-token',
                'pageTitle'   => 'Top bar test',
                'theme'       => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    /**
     * The top bar's counts, where `$review` titles wait under Title Matching while matching is on. While
     * matching is off, no title waits there, and `$offSeries` series wait under Episode Matching, as
     * {@see MatchesOverview} answers then.
     */
    private function counts(int $staged, int $active, int $review = 0, int $subtitles = 0, int $offSeries = 0): TopbarCounts
    {
        $stagedOutputs = self::createStub(StagedOutputRepository::class);
        $stagedOutputs->method('countWaiting')->willReturn(Result::successWithInt($staged));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countRunsDueNow')->willReturn(Result::successWithObject(new RunsDueNow($active)));

        $waiting = match (true) {
            !($this->switches[Feature::TitleMatching->switches()[0]->key] ?? true) => ['count' => $offSeries, 'name' => $offSeries > 0 ? 'Metadata Matches, ' . $offSeries . ' series wait under Episode Matching' : 'Metadata Matches, nothing waits'],
            $review > 0 => ['count' => $review, 'name' => 'Metadata Matches, ' . number_format($review) . ' titles wait under Title Matching'],
            default => ['count' => 0, 'name' => 'Metadata Matches, nothing waits'],
        };
        $review = self::createConfiguredStub(MatchesOverview::class, ['waiting' => $waiting]);

        $newSubtitles = self::createConfiguredStub(NewSubtitlesPage::class, ['topbarCount' => $subtitles]);

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $this->switches[$key] ?? true);

        return new TopbarCounts($stagedOutputs, $jobs, $review, $newSubtitles, new FeatureSwitches($config), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function element(string $html, string $id): string
    {
        self::assertSame(1, preg_match('/<\w+\s[^>]*?\bid="' . $id . '"[^>]*>/', $html, $match), $id);

        return $match[0];
    }

    private function menu(string $html): string
    {
        self::assertSame(1, preg_match('~<div class="menu menu--end topbar-pages-menu".*?</div>\s*</div>~s', $html, $match));

        return $match[0] ?? '';
    }

    /**
     * The Pages menu lists only the pages that wait for a person. Setup, which a person uses
     * once, leads the Settings sidebar, and Help is the help button and the system menu's item,
     * so neither takes a row.
     */
    public function testThePagesMenuListsNeitherSetupNorHelp(): void
    {
        $html = $this->renderLayout($this->counts(2, 0, 7));

        self::assertSame(1, preg_match('~<div class="menu menu--end topbar-pages-menu".*?</div>\s*</div>~s', $html, $menu));
        foreach ([AppDestination::Setup, AppDestination::Help] as $page) {
            self::assertStringNotContainsString('href="' . $page->value . '"', $menu[0] ?? '', $page->label());
            self::assertStringNotContainsString('<span class="menu-item-label">' . $page->label() . '</span>', $menu[0] ?? '', $page->label());
        }
        self::assertStringNotContainsString('menu-sep', $menu[0] ?? '', 'Nothing follows the alert pages, so no separator does either.');
    }

    public function testEveryCountIsInTheFirstResponseWithItsSeparator(): void
    {
        $html = $this->renderLayout($this->counts(12, 3, 1284));

        self::assertStringContainsString('<span class="btn-count-badge topbar-alert-num">12</span>', $html);
        self::assertStringContainsString('<span class="btn-count-badge topbar-alert-num">1,284</span>', $html);
        self::assertStringNotContainsString('hidden', $this->element($html, 'topbar-alert-staged'));
        self::assertStringContainsString('aria-label="Metadata Matches, 1,284 titles wait under Title Matching"', $this->element($html, 'topbar-alert-review-matches'));
        self::assertStringContainsString('data-tooltip="Metadata Matches, 1,284 titles wait under Title Matching"', $this->element($html, 'topbar-alert-review-matches'), 'The tooltip is the name the overview gives, which says where the count waits, so a reader does not hear it again as a description.');
        self::assertStringContainsString('aria-label="3 active tasks"', $this->element($html, 'topbar-task-count'));
        self::assertStringNotContainsString('hidden', $this->element($html, 'topbar-task-count'));
    }

    /** The bar link keeps its short name, and the Pages menu names the page in full. */
    public function testAnAlertShowsItsShortNameAndTheMenuItsFullName(): void
    {
        $html = $this->renderLayout($this->counts(2, 0, 7));

        self::assertSame(1, preg_match('~<a id="topbar-alert-staged".*?</a>~s', $html, $staged));
        self::assertStringContainsString('<span class="topbar-btn-label">Staged</span>', $staged[0] ?? '');
        self::assertSame(1, preg_match('~<a id="topbar-alert-review-matches".*?</a>~s', $html, $review));
        self::assertStringContainsString('<span class="topbar-btn-label">Matches</span>', $review[0] ?? '');
        self::assertStringContainsString('<span class="menu-item-label">Staged Files</span>', $this->menu($html));
        self::assertStringContainsString('<span class="menu-item-label">Metadata Matches</span>', $this->menu($html));
    }

    /**
     * The three-dot button carries the sum of the counts and names each one for the step at which
     * every alert has folded into it. Until the bar folds an alert it is named More Pages alone,
     * and the script after the bar puts the folded names in place, because only it knows the step.
     */
    public function testTheMorePagesButtonSumsTheCountsAndNamesEachOne(): void
    {
        $html = $this->renderLayout($this->counts(12, 0, 1284));
        $button = $this->element($html, 'topbar-more-toggle');

        self::assertStringContainsString('<span class="btn-count-badge topbar-more-num">1,296</span>', $html);
        self::assertStringContainsString('data-name-all="More Pages: Staged Files, 12 waiting; Metadata Matches, 1,284 titles wait under Title Matching"', $button);
        self::assertStringContainsString("data-tooltip-all=\"More Pages\nStaged Files, 12 waiting\nMetadata Matches, 1,284 titles wait under Title Matching\"", $button);
        self::assertStringContainsString('aria-label="More Pages"', $button);
        self::assertStringContainsString('data-tooltip="More Pages"', $button);
        self::assertStringContainsString('class="topbar-more-btn"', $button);
        self::assertStringContainsString('aria-haspopup="menu"', $button);
        self::assertStringContainsString('aria-controls="topbar-pages-menu"', $button);
        self::assertSame(1, preg_match('#id="topbar-more-toggle"[^>]*>\s*<i class="fa-solid fa-ellipsis" aria-hidden="true"></i>#', $html), 'The button shows the three dots.');
    }

    /** The Pages button and its flag are gone, and nothing in the bar is named Pages. */
    public function testThereIsNoPagesButton(): void
    {
        $html = $this->renderLayout($this->counts(12, 0, 1284));

        self::assertStringNotContainsString('id="topbar-pages-toggle"', $html);
        self::assertStringNotContainsString('fa-flag', $html);
        self::assertStringNotContainsString('<span class="topbar-btn-label">Pages</span>', $html);
        self::assertSame(
            1,
            preg_match('~<div class="menu menu--end topbar-pages-menu" id="topbar-pages-menu" role="menu" aria-label="More Pages"~', $html),
            'The menu is named as its button is, so a screen reader hears More Pages in both.',
        );
    }

    /**
     * A page with nothing waiting shows its icon alone, named and titled by its page and "none
     * waiting", and the class `is-idle` lets the bar fold it into the three-dot button first.
     */
    public function testAPageWithNothingWaitingShowsItsIconAlone(): void
    {
        $html = $this->renderLayout($this->counts(0, 0));

        foreach (['staged' => 'Staged Files, none waiting', 'new-subtitles' => 'New Subtitles, none waiting'] as $id => $name) {
            $alert = $this->element($html, 'topbar-alert-' . $id);
            self::assertStringNotContainsString(' hidden', $alert, $id);
            self::assertStringContainsString('class="topbar-alert is-idle"', $alert, $id);
            self::assertStringContainsString('aria-label="' . $name . '"', $alert, $id);
            self::assertStringContainsString('data-tooltip="' . $name . '"', $alert, $id);
        }
        self::assertStringContainsString('<span class="btn-count-badge topbar-alert-num" hidden></span>', $html);
        self::assertStringContainsString('hidden', $this->element($html, 'topbar-task-count'));
        self::assertStringContainsString('<span class="btn-count-badge topbar-more-num"></span>', $html);
        self::assertStringContainsString("data-tooltip-all=\"More Pages\"", $this->element($html, 'topbar-more-toggle'));
    }

    /**
     * Tasks is named Tasks and described by its count, and the count comes before the name in the
     * markup, so layout.css shows the icon alone while the count is hidden and the name while a
     * task runs. Tasks never folds into the three-dot button.
     */
    public function testTasksIsNamedTasksAndDescribedByItsCount(): void
    {
        $html = $this->renderLayout($this->counts(0, 3));

        self::assertSame(1, preg_match('~<a href="/tasks" class="topbar-tasks-btn"[^>]*>(.*?)</a>~s', $html, $tasks));
        self::assertStringContainsString('aria-label="Tasks"', $tasks[0] ?? '');
        self::assertStringContainsString('aria-describedby="topbar-task-count"', $tasks[0] ?? '');
        self::assertLessThan(strpos($tasks[1] ?? '', 'topbar-btn-label'), (int) strpos($tasks[1] ?? '', 'id="topbar-task-count"'), 'The count comes before the name.');
        self::assertStringNotContainsString('topbar-tasks-btn', $this->menu($html));
    }

    /** The region is marked while any alert is idle, so the first step shows the button only when it folds something. */
    public function testTheRegionIsMarkedWhileAnyAlertIsIdle(): void
    {
        self::assertStringContainsString('class="topbar-alerts has-idle"', $this->element($this->renderLayout($this->counts(2, 0)), 'topbar-alerts'));
        self::assertStringContainsString('class="topbar-alerts"', $this->element($this->renderLayout($this->counts(2, 0, 5, 4)), 'topbar-alerts'));
    }

    /** A page where something waits is no idle alert, so it folds last. */
    public function testAPageWhereSomethingWaitsIsNotIdle(): void
    {
        $html = $this->renderLayout($this->counts(3, 0));

        self::assertStringContainsString('class="topbar-alert"', $this->element($html, 'topbar-alert-staged'));
        self::assertStringContainsString('class="topbar-alert is-idle"', $this->element($html, 'topbar-alert-new-subtitles'));
        self::assertStringContainsString('class="menu-item topbar-pages-item is-idle"', $this->menu($html));
        self::assertSame(1, substr_count($this->menu($html), 'class="menu-item topbar-pages-item"'), 'Only the Staged Files row waits.');
    }

    /** Every page of Tabularr's own is a row of the menu at any count, so it is two clicks away. */
    public function testThePagesMenuListsEveryPageAtAnyCount(): void
    {
        $menu = $this->menu($this->renderLayout($this->counts(0, 0, 37)));

        self::assertStringContainsString('aria-label="Staged Files, none waiting"', $menu);
        self::assertStringContainsString('<span class="menu-item-meta">None waiting</span>', $menu);
        self::assertStringContainsString('aria-label="Metadata Matches, 37 titles wait under Title Matching"', $menu);
        self::assertStringContainsString('<span class="menu-item-meta btn-count-badge topbar-pages-count">37</span>', $menu);
        foreach (['/staged', '/metadata-matches', '/new-subtitles'] as $href) {
            self::assertStringContainsString('href="' . $href . '"', $menu, $href);
        }
        self::assertSame(3, substr_count($menu, 'role="menuitem"'));
    }

    /**
     * A feature that is off shows no link of its own in the bar, no count, and no row in the
     * Pages menu, whatever waits in its page, and the other pages are listed as before.
     */
    public function testAFeatureThatIsOffHasNoLinkNoCountAndNoMenuRow(): void
    {
        foreach (Feature::withPages() as $feature) {
            $this->switches = [$feature->switches()[0]->key => false];
            $html = $this->renderLayout($this->counts(2, 0, 37, 4));
            $menu = $this->menu($html);
            $page = $feature->page();
            self::assertNotNull($page);

            self::assertStringNotContainsString('id="topbar-alert-' . $page->pageId() . '"', $html, $feature->label());
            self::assertStringNotContainsString('href="' . $page->value . '"', $menu, $feature->label());
            self::assertStringNotContainsString($page->label(), $this->element($html, 'topbar-more-toggle'), $feature->label());
            self::assertSame(2, substr_count($menu, 'role="menuitem"'), $feature->label());
            self::assertStringContainsString('href="/staged"', $menu);
        }
    }

    /**
     * While matching is off, Metadata Matches is back in the bar and the menu as soon as something
     * waits in another area, with the count and the name of the area the overview suggests and a
     * link to the overview, and the 37 titles an earlier search left are never counted.
     */
    public function testReviewMatchesStaysWhileMatchingIsOffAndSomethingWaitsElsewhere(): void
    {
        $this->switches = [Feature::TitleMatching->switches()[0]->key => false];

        $html = $this->renderLayout($this->counts(0, 0, 37, offSeries: 5));
        $alert = $this->element($html, 'topbar-alert-review-matches');
        $menu = $this->menu($html);

        self::assertStringNotContainsString('hidden', $alert);
        self::assertStringContainsString('href="/metadata-matches"', $alert);
        self::assertStringContainsString('aria-label="Metadata Matches, 5 series wait under Episode Matching"', $alert);
        self::assertStringContainsString('href="/metadata-matches"', $menu);
        self::assertStringContainsString('aria-label="Metadata Matches, 5 series wait under Episode Matching"', $menu);
        self::assertStringContainsString('data-name-all="More Pages: Metadata Matches, 5 series wait under Episode Matching"', $this->element($html, 'topbar-more-toggle'));
        self::assertStringNotContainsString('37', $menu);
    }

    /**
     * While matching is off and nothing waits, Metadata Matches is in neither the bar nor the menu,
     * but the region still follows its events, so the bar shows it once a scan finds a moved title.
     */
    public function testWhileMatchingIsOffAndNothingWaitsTheBarStillFollowsReviewMatches(): void
    {
        $this->switches = [Feature::TitleMatching->switches()[0]->key => false, Feature::NewSubtitles->switches()[0]->key => false];

        $html = $this->renderLayout($this->counts(0, 0, 37));

        self::assertStringNotContainsString('id="topbar-alert-review-matches"', $html);
        self::assertStringNotContainsString('/metadata-matches', $this->menu($html));
        self::assertStringContainsString('hx-trigger="staged-outputs-changed from:body delay:150ms, provider-matches-changed from:body delay:150ms, scan-state-changed from:body delay:500ms, topbar-pages-changed from:body delay:150ms, live-updates-opened from:body"', $this->element($html, 'topbar-alerts'));
    }

    /** The region lists an event two alert pages share once, so a scan's end refreshes it once. */
    public function testNoCountIsFetchedOnLoad(): void
    {
        $html = $this->renderLayout($this->counts(12, 3));

        self::assertStringContainsString(
            'hx-trigger="staged-outputs-changed from:body delay:150ms, provider-matches-changed from:body delay:150ms, scan-state-changed from:body delay:500ms, new-subtitles-changed from:body delay:150ms, topbar-pages-changed from:body delay:150ms, live-updates-opened from:body"',
            $this->element($html, 'topbar-alerts'),
        );
        self::assertStringContainsString('hx-trigger="active-task-count-changed from:body delay:150ms, live-updates-opened from:body, run-start-time-came"', $this->element($html, 'topbar-task-count'));
    }

    /** The alerts' refresh patches the menu's rows too, which sit outside it so an open menu stays open. */
    public function testTheAlertsRefreshTheMenuRows(): void
    {
        $html = $this->renderLayout($this->counts(1, 0));

        self::assertStringContainsString('hx-select-oob="#topbar-pages-rows"', $this->element($html, 'topbar-alerts'));
        self::assertStringContainsString('data-live-morph', $this->element($html, 'topbar-alerts'));
        $regionEnd = strpos($html, '</div>', (int) strpos($html, 'id="topbar-more-toggle"'));
        self::assertLessThan(strpos($html, 'id="topbar-pages-menu"'), $regionEnd);
    }

    /**
     * New Subtitles is an alert beside Matches with its count in the first response, and the
     * region refreshes after a mark, a task, or a scan.
     */
    public function testTheNewSubtitlesAlertIsInTheFirstResponse(): void
    {
        $html = $this->renderLayout($this->counts(0, 0, 1, 4));
        $alert = $this->element($html, 'topbar-alert-new-subtitles');

        self::assertStringNotContainsString('hidden', $alert);
        self::assertStringContainsString('aria-label="New Subtitles, 4 waiting"', $alert);
        self::assertLessThan(strpos($html, 'id="topbar-alert-new-subtitles"'), (int) strpos($html, 'id="topbar-alert-review-matches"'), 'Subtitles sits after Matches.');
        self::assertStringContainsString('new-subtitles-changed from:body delay:150ms', $this->element($html, 'topbar-alerts'));
        self::assertStringContainsString('is-idle', $this->element($this->renderLayout($this->counts(0, 0)), 'topbar-alert-new-subtitles'), 'The alert shows its icon alone while nothing waits.');
    }

    /** The 404 path renders the layout before any per-request global is set, with every page idle. */
    public function testAMissingGlobalRendersEveryPageIdle(): void
    {
        $html = $this->renderLayout(null);

        self::assertStringContainsString('is-idle', $this->element($html, 'topbar-alert-staged'));
        self::assertStringContainsString('hidden', $this->element($html, 'topbar-task-count'));
        self::assertStringContainsString('aria-label="More Pages"', $this->element($html, 'topbar-more-toggle'));
    }

    /** The refetch asks to keep the mark only on the alert's own page. */
    public function testAnAlertKeepsItsMarkOnlyOnItsOwnPage(): void
    {
        $counts = $this->counts(2, 0);

        $onPage = $this->renderLayout($counts, ['activeNav' => 'staged']);
        self::assertStringContainsString('is-active', $this->element($onPage, 'topbar-alert-staged'));
        self::assertStringContainsString('hx-get="/partials/topbar-alerts?active=staged"', $this->element($onPage, 'topbar-alerts'));

        $elsewhere = $this->renderLayout($counts);
        self::assertStringNotContainsString('is-active', $this->element($elsewhere, 'topbar-alert-staged'));
        self::assertStringContainsString('hx-get="/partials/topbar-alerts"', $this->element($elsewhere, 'topbar-alerts'));
    }

    /** The memory widget is one button with no chevron, and its panel is the button's sibling. */
    public function testTheMemoryWidgetIsOneButton(): void
    {
        $html = $this->renderLayout(null);
        self::assertSame(1, preg_match('~<div class="mem-widget" id="mem-widget">(.*?)<div class="popover~s', $html, $widget));
        $button = $widget[1] ?? '';

        self::assertStringNotContainsString('fa-chevron-down', $html);
        self::assertSame(1, substr_count($button, '<button'));
        self::assertStringContainsString('id="mem-summary"', $button, 'The figure is inside the button, so a press on it opens the panel.');
        self::assertStringContainsString('<span class="sr-only">Tabularr Memory</span>', $button);
        self::assertStringContainsString('aria-controls="mem-panel"', $button);
    }

    /**
     * A control whose name the bar drops when it is short of room keeps that name for a screen
     * reader, so its icon is hidden from the reader and its name leaves the screen without
     * leaving the page, where `display: none` would take it away.
     */
    public function testEveryControlKeepsItsNameWhenTheBarDropsIt(): void
    {
        $html = $this->renderLayout(null);
        foreach (['topbar-tasks-btn', 'topbar-settings-btn'] as $class) {
            self::assertSame(1, preg_match('~<a [^>]*class="' . $class . '[^"]*"[^>]*>\s*<i class="[^"]*" aria-hidden="true"></i>~', $html), $class . ' hides its icon from a screen reader.');
        }
        self::assertSame(1, preg_match('~id="system-menu-toggle"[^>]*>\s*<i class="[^"]*" aria-hidden="true"></i>~', $html), 'The System button hides its icon from a screen reader.');

        $css = (string) file_get_contents(__DIR__ . '/../../../../web/assets/css/app/layout.css');
        self::assertSame(1, preg_match('#\.topbar\[data-fit-steps~="control-icons"\][^{]*\.topbar-btn-label\s*\{([^}]*)\}#', $css, $rule), 'The step that drops the names has a rule of its own.');
        self::assertStringNotContainsString('display: none', $rule[1] ?? '');
        self::assertStringContainsString('clip-path: inset(50%)', $rule[1] ?? '');
    }

    /** The bar is fitted before the first paint by a script right after it, which carries the nonce. */
    public function testTheFitScriptFollowsTheBar(): void
    {
        $html = $this->renderLayout(null, ['cspNonce' => 'n0nce']);
        $after = substr($html, (int) strpos($html, '</header>'));

        self::assertMatchesRegularExpression('~^</header>\s*<script nonce="n0nce" data-topbar-fit>~', $after);
    }

    /** An icon takes its width from this font, so it starts downloading with the stylesheets. */
    public function testTheIconFontIsPreloaded(): void
    {
        self::assertStringContainsString(
            '<link rel="preload" as="font" type="font/woff2" href="/assets/fontawesome/webfonts/fa-solid-900.woff2" crossorigin>',
            $this->renderLayout(null),
        );
    }

    /** The desktop app's history buttons are revealed in the head, before the first paint. */
    public function testTheDesktopClassIsSetBeforeTheBodyIsParsed(): void
    {
        $html = $this->renderLayout(null);
        $class = strpos($html, 'document.documentElement.classList.add("is-desktop-shell")');

        self::assertIsInt($class);
        self::assertLessThan(strpos($html, '</head>'), $class);
    }

    /**
     * The window buttons are in the first paint, from the mode the shell stored after the last
     * page. desktop/src/title_bar.rs writes the key this script reads, and a rename on one side
     * alone shows the buttons in every mode or in none.
     */
    public function testTheTitleBarModeIsReadBeforeTheBodyIsParsed(): void
    {
        $html = $this->renderLayout(null);
        $head = substr($html, 0, (int) strpos($html, '</head>'));

        self::assertStringContainsString('window.localStorage.getItem("tabularr.title-bar")', $head);
        self::assertStringContainsString('document.documentElement.classList.add("has-app-title-bar")', $head);

        $rust = (string) file_get_contents(dirname(__DIR__, 4) . '/desktop/src/title_bar.rs');
        self::assertStringContainsString('pub const STORAGE_KEY: &str = "tabularr.title-bar";', $rust);
    }

    /** The shell hides the system's title bar only for a page carrying this marker. */
    public function testTheTopBarCarriesTheWindowButtons(): void
    {
        $html = $this->renderLayout(null);
        $header = substr($html, (int) strpos($html, '<header class="topbar">'));
        $header = substr($header, 0, (int) strpos($header, '</header>'));

        self::assertStringContainsString('data-window-controls', $header);
        foreach (['minimize', 'maximize', 'close'] as $action) {
            self::assertStringContainsString('data-window-action="' . $action . '"', $header);
        }
        self::assertStringContainsString(
            '[data-window-controls]',
            (string) file_get_contents(dirname(__DIR__, 4) . '/desktop/src/title_bar.rs'),
        );
    }

    /** The top bar's button is short, and the page it opens keeps its full name. */
    public function testTheTasksButtonUsesTheShortName(): void
    {
        $html = $this->renderLayout(null);

        self::assertStringContainsString('<span class="topbar-btn-label">Tasks</span>', $html);
        self::assertStringContainsString('data-tooltip="Task Dashboard"', $html);
    }
}
