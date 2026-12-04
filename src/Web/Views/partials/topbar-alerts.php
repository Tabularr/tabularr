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
 * The top bar's alerts and its Pages button, which is one live region that fetches itself again
 * when any alert page's count may have changed.
 *
 * An alert is a link to a page of Tabularr's own with its count, and it shows only while the
 * count is above zero, so a hidden link is still rendered for the region to patch. The Pages
 * button always shows. Its count is the sum of every alert's, which layout.css shows only once
 * the bar is so short of room that the alerts fold into the button, so no count shows twice. An
 * alert's name and tooltip are its page's name and its count, such as "Metadata Matches, 37
 * waiting", so a screen reader hears the page once. The Pages button's tooltip lists those names
 * on a line each, and its accessible name gives them after "Pages:", parted by semicolons because
 * each holds a comma. The region names the menu's rows in `hx-select-oob`, so a refresh patches the rows
 * of the Pages menu, which lies outside the region because the region's patch would close it.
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
$pagesTitle = implode("\n", ['Pages', ...$waiting]);
$pagesName = $waiting === [] ? 'Pages' : 'Pages: ' . implode('; ', $waiting);
?>
<div id="topbar-alerts"
     class="topbar-alerts"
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
        ?>
        <a id="topbar-alert-<?= ViewEscape::escape($page->pageId()) ?>"
           href="<?= ViewEscape::escape(Cast::toString(is_array($alertLinks ?? null) ? ($alertLinks[$page->pageId()] ?? AppLink::url($page)) : AppLink::url($page))) ?>"
           class="topbar-alert<?= $activeAlert === $page->pageId() ? ' is-active' : '' ?>"
           data-tooltip="<?= ViewEscape::escape($alertName) ?>"
           aria-label="<?= ViewEscape::escape($alertName) ?>"
           <?= $count === 0 ? 'hidden' : '' ?>>
            <i class="<?= ViewEscape::escape($page->icon()->classes()) ?>" aria-hidden="true"></i>
            <span class="topbar-btn-label"><?= ViewEscape::escape($page->shortLabel()) ?></span>
            <span class="btn-count-badge topbar-alert-num"><?= $count > 0 ? ViewEscape::escape(CountFormatter::format($count)) : '' ?></span>
        </a>
    <?php endforeach; ?>
    <button type="button"
            id="topbar-pages-toggle"
            class="topbar-pages-btn"
            aria-haspopup="menu"
            aria-expanded="false"
            aria-controls="topbar-pages-menu"
            data-tooltip="<?= ViewEscape::escape($pagesTitle) ?>"
            aria-label="<?= ViewEscape::escape($pagesName) ?>">
        <i class="<?= ViewEscape::escape(Icon::Pages->classes()) ?>" aria-hidden="true"></i>
        <span class="topbar-btn-label">Pages</span>
        <span class="btn-count-badge topbar-pages-num"><?= $sum > 0 ? ViewEscape::escape(CountFormatter::format($sum)) : '' ?></span>
    </button>
</div>
<?php if (!empty($withMenuRows)): ?>
    <?php require __DIR__ . '/topbar-pages-rows.php'; ?>
<?php endif; ?>
