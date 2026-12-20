<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TopbarPagesNotifier;

/**
 * The top bar's alerts and its three-dot More Pages button, which is one live region that fetches
 * itself again when any alert page's count may have changed.
 *
 * An alert is a link to a page of Tabularr's own, and it shows at every count: its icon alone,
 * marked `is-idle`, while nothing waits there, and its icon, short name, and count while something
 * does. Its name and tooltip are its page's name and its count, such as "Metadata Matches, 37
 * waiting" or "Staged Files, none waiting", so a screen reader hears the page once, and the icon
 * alone keeps both.
 *
 * The More Pages button shows only once the bar is short of room and alerts fold into it, the
 * idle ones first and the ones where something waits last, which layout.css draws from the bar's
 * fit steps. The region is marked `has-idle` while any alert is idle, so the button shows at the
 * first step only when that step folds something. Its count is the sum of every alert's, which shows only once every alert has folded,
 * because until then the alerts that hold a count are still in the bar and no count shows twice.
 * Only the script after the bar knows which alerts folded, so this renders both of the button's
 * names and the script puts the right one in its tooltip and its accessible name: More Pages
 * alone while only idle alerts fold, and More Pages with what waits on a line each once every
 * alert does, given after "More Pages:" in the accessible name and parted by semicolons, because
 * each holds a comma.
 *
 * The region names the menu's rows in `hx-select-oob`, so a refresh patches the rows of the More
 * Pages menu, which lies outside the region because the region's patch would close it.
 *
 * The layout renders it with the counts already read, so the bar is settled in the first paint,
 * and App\Web\Controllers\TopbarController renders it again with the rows after them.
 *
 * @param array<string, int>    $alertCounts Every alert page's count, keyed by its page id.
 * @param list<AppDestination> $alertPages  The alert pages the bar shows, which leaves out each
 *                                          page whose feature is off. Every alert page when none is passed.
 * @param array<string, string> $alertLinks The address each page's link opens, keyed by its page
 *                                          id, which is the page itself when none is passed.
 * @param array<string, string> $alertNames The name and tooltip a page gives its own link, keyed
 *                                          by its page id, which is its waiting name when none is passed.
 * @param list<AppDestination> $alertWatched The pages whose count events refresh the region, which
 *                                          adds to the pages shown one that may come back, such
 *                                          as Metadata Matches while matching is off and nothing
 *                                          waits. The pages shown when none is passed.
 * @param string               $activeNav   The current page's nav key, which marks its link.
 */

/** @var list<AppDestination> $shownPages */
$shownPages = is_array($alertPages ?? null) ? array_values(array_filter($alertPages, static fn(mixed $page): bool => $page instanceof AppDestination)) : AppDestination::alertPages();

/** @var array<string, int> $counts */
$counts = [];
foreach ($shownPages as $page) {
    $counts[$page->pageId()] = max(0, Cast::toInt(is_array($alertCounts ?? null) ? ($alertCounts[$page->pageId()] ?? 0) : 0));
}
$activeNav = Cast::toString($activeNav ?? '');
$activeAlert = array_key_exists($activeNav, $counts) ? $activeNav : '';
/** @var list<AppDestination> $watchedPages */
$watchedPages = is_array($alertWatched ?? null) ? array_values(array_filter($alertWatched, static fn(mixed $page): bool => $page instanceof AppDestination)) : $shownPages;
// An event two pages share, such as a scan's end, is listed once, so it refreshes the region once.
// A feature switch that changes which pages show refreshes it too, whatever pages show now.
$events = array_merge(...array_map(
    static fn(AppDestination $page): array => explode(', ', $page->countEvents()),
    $watchedPages,
));
$events[] = TopbarPagesNotifier::TRIGGER;
// The hub replays nothing sent while the connection was down, so the counts are read again when it opens.
$events[] = 'live-updates-opened from:body';
$triggers = implode(', ', array_unique($events));

/** The name and tooltip of a page's link, which the page gives or its waiting name says. */
$givenNames = is_array($alertNames ?? null) ? $alertNames : [];
$nameOf = static fn(AppDestination $page): string => Cast::toString($givenNames[$page->pageId()] ?? $page->waitingName($counts[$page->pageId()]));
$waiting = [];
foreach ($shownPages as $page) {
    if ($counts[$page->pageId()] > 0) {
        $waiting[] = $nameOf($page);
    }
}
$sum = array_sum($counts);
$moreLabel = 'More Pages';
$moreTitle = implode("\n", [$moreLabel, ...$waiting]);
$moreName = $waiting === [] ? $moreLabel : $moreLabel . ': ' . implode('; ', $waiting);
?>
<div id="topbar-alerts"
     class="topbar-alerts<?= in_array(0, $counts, true) ? ' has-idle' : '' ?>"
     hx-get="/partials/topbar-alerts<?= $activeAlert !== '' ? '?active=' . ViewEscape::escape($activeAlert) : '' ?>"
     hx-trigger="<?= ViewEscape::escape($triggers) ?>"
     hx-target="this"
     hx-swap="outerHTML"
     hx-sync="this:replace"
     hx-select-oob="#topbar-pages-rows"
     data-live-morph>
    <?php foreach ($shownPages as $page): ?>
        <?php
        $count = $counts[$page->pageId()];
        $alertName = $nameOf($page);
        $alertClasses = 'topbar-alert' . ($count === 0 ? ' is-idle' : '') . ($activeAlert === $page->pageId() ? ' is-active' : '');
        ?>
        <a id="topbar-alert-<?= ViewEscape::escape($page->pageId()) ?>"
           href="<?= ViewEscape::escape(Cast::toString(is_array($alertLinks ?? null) ? ($alertLinks[$page->pageId()] ?? AppLink::url($page)) : AppLink::url($page))) ?>"
           class="<?= ViewEscape::escape($alertClasses) ?>"
           data-tooltip="<?= ViewEscape::escape($alertName) ?>"
           aria-label="<?= ViewEscape::escape($alertName) ?>">
            <i class="<?= ViewEscape::escape($page->icon()->classes()) ?>" aria-hidden="true"></i>
            <span class="topbar-btn-label"><?= ViewEscape::escape($page->shortLabel()) ?></span>
            <span class="btn-count-badge topbar-alert-num"<?= $count === 0 ? ' hidden' : '' ?>><?= $count > 0 ? ViewEscape::escape(CountFormatter::format($count)) : '' ?></span>
        </a>
    <?php endforeach; ?>
    <?php if ($shownPages !== []): ?>
        <button type="button"
                id="topbar-more-toggle"
                class="topbar-more-btn"
                aria-haspopup="menu"
                aria-expanded="false"
                aria-controls="topbar-pages-menu"
                data-tooltip="<?= ViewEscape::escape($moreLabel) ?>"
                aria-label="<?= ViewEscape::escape($moreLabel) ?>"
                data-tooltip-idle="<?= ViewEscape::escape($moreLabel) ?>"
                data-name-idle="<?= ViewEscape::escape($moreLabel) ?>"
                data-tooltip-all="<?= ViewEscape::escape($moreTitle) ?>"
                data-name-all="<?= ViewEscape::escape($moreName) ?>">
            <i class="<?= ViewEscape::escape(Icon::MorePages->classes()) ?>" aria-hidden="true"></i>
            <span class="btn-count-badge topbar-more-num"><?= $sum > 0 ? ViewEscape::escape(CountFormatter::format($sum)) : '' ?></span>
        </button>
    <?php endif; ?>
</div>
<?php if (!empty($withMenuRows)): ?>
    <?php require __DIR__ . '/topbar-pages-rows.php'; ?>
<?php endif; ?>
