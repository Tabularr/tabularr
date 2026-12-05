<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;

/**
 * The rows of the top bar's More Pages menu: every alert page with its count, or "None waiting" at
 * zero. A page whose feature is off has no row. layout.css draws only the rows of the alerts that
 * have folded into the button, which are the rows marked `is-idle` once the idle alerts fold and
 * every row once all of them do, so the menu holds what the bar no longer shows.
 *
 * The layout renders the rows inside the menu, and partials/topbar-alerts.php renders them again
 * after the region whenever a count may have changed, which the region patches in place. Each row
 * is a menu item whose accessible name is its page's name and its count, such as "New Subtitles,
 * 16 waiting", so a screen reader hears the page once.
 *
 * @param array<string, int>    $alertCounts Every alert page's count, keyed by its page id.
 * @param list<AppDestination> $alertPages  The alert pages the menu lists, which leaves out each
 *                                          page whose feature is off. Every alert page when none is passed.
 * @param array<string, string> $alertLinks The address each row opens, keyed by its page id, which
 *                                          is the page itself when none is passed.
 * @param array<string, string> $alertNames The name a page gives its own row, keyed by its page id,
 *                                          which is its waiting name when none is passed.
 * @param string               $activeNav   The current page's nav key, which marks its row.
 */

$rowsActiveNav = Cast::toString($activeNav ?? '');
/** @var list<AppDestination> $rowPages */
$rowPages = is_array($alertPages ?? null) ? array_values(array_filter($alertPages, static fn(mixed $page): bool => $page instanceof AppDestination)) : AppDestination::alertPages();
?>
<div id="topbar-pages-rows" class="topbar-pages-rows" role="none">
    <?php foreach ($rowPages as $rowPage): ?>
        <?php
        $rowCount = max(0, Cast::toInt(is_array($alertCounts ?? null) ? ($alertCounts[$rowPage->pageId()] ?? 0) : 0));
        $rowName = Cast::toString(is_array($alertNames ?? null) ? ($alertNames[$rowPage->pageId()] ?? $rowPage->waitingName($rowCount)) : $rowPage->waitingName($rowCount));
        ?>
        <a class="menu-item topbar-pages-item<?= $rowCount === 0 ? ' is-idle' : '' ?>" role="menuitem"
           href="<?= ViewEscape::escape(Cast::toString(is_array($alertLinks ?? null) ? ($alertLinks[$rowPage->pageId()] ?? AppLink::url($rowPage)) : AppLink::url($rowPage))) ?>"
           aria-label="<?= ViewEscape::escape($rowName) ?>"
           <?= $rowsActiveNav === $rowPage->pageId() ? 'aria-current="page"' : '' ?>>
            <i class="<?= ViewEscape::escape($rowPage->icon()->classes()) ?>" aria-hidden="true"></i>
            <span class="menu-item-label"><?= ViewEscape::escape($rowPage->label()) ?></span>
            <?php if ($rowCount > 0): ?>
                <span class="menu-item-meta btn-count-badge topbar-pages-count"><?= ViewEscape::escape(CountFormatter::format($rowCount)) ?></span>
            <?php else: ?>
                <span class="menu-item-meta">None waiting</span>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>
