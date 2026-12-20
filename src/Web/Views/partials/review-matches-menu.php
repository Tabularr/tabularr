<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\TopbarPagesNotifier;

/**
 * The Matches list in the sidebar of every Metadata Matches page: Overview first, then each area's
 * name over its views as a group of its own, each view with its count, and Hidden as a link at
 * the end. The space between the groups parts them, so the list reads as groups. In an area, the
 * views that wait for a person come first, which {@see MatchesMenu} orders, and every row sits at the
 * same spacing under the area's heading. No Match, the page to start with in an area, carries the
 * icon of the Needs a Match band before its name, and no other view has an icon, so below 960 pixels the sidebar gives way to the tabs that partials/review-matches-tabs.php
 * draws above the page, rather than to the settings pages' rail of icons.
 *
 * The list fetches itself again on the events that change the top bar's Matches count, and once
 * more each time the page's live updates open, because a decision made in another tab while the
 * connection was down sends nothing this tab hears. It takes the tabs from the same answer, so the counts of both follow a decision or a scan while the page
 * keeps its rows. The controller renders it with `$withTabs` for that answer. On the overview the
 * same answer brings the cards, which partials/review-matches-overview.php draws, so one request
 * counts for the list and the cards.
 *
 * @var MatchesMenu|null $menu The list, or null when its counts cannot be read.
 * @var bool $withTabs Whether the tabs follow the list in this answer.
 * @var string|null $suggestionHtml The Suggested line, as HTML, of the area this answer refreshes, or null on the overview and in the page.
 * @var bool $withOverview Whether the overview's cards follow the list in this answer.
 * @var array{figures: \App\Web\Presenters\MatchesFigures, overview: \App\Web\Presenters\MatchesOverviewModel, menu: MatchesMenu}|null $matches What the cards draw, when they follow.
 */

$withTabs = (bool) ($withTabs ?? false);
$suggestionHtml ??= null;
$withOverview = (bool) ($withOverview ?? false);
$matches ??= null;
$alongside = $menu !== null && !$menu->overview ? '#matches-tabs,#review-matches-suggestion' : '#matches-tabs,#matches-overview';
?>
<div id="matches-menu" class="pm-nav"<?php if ($menu !== null): ?>
     hx-get="<?= ViewEscape::escape($menu->refreshUrl()) ?>"
     hx-trigger="<?= ViewEscape::escape(AppDestination::ReviewMatches->countEvents() . ', ' . TopbarPagesNotifier::TRIGGER . ', live-updates-opened from:body') ?>"
     hx-select="#matches-menu" hx-select-oob="<?= ViewEscape::escape($alongside) ?>" hx-target="this" hx-swap="outerHTML" hx-sync="this:replace" hx-disinherit="*" data-live-morph<?php endif; ?>>
    <div class="sidebar-settings-header">
        <i class="<?= ViewEscape::escape(Icon::ReviewMatches->classes()) ?>" aria-hidden="true"></i>
        <span><?= ViewEscape::escape(AppDestination::ReviewMatches->label()) ?></span>
    </div>
    <nav class="pm-nav__list" aria-label="<?= ViewEscape::escape(AppDestination::ReviewMatches->label()) ?>">
        <a class="nav-link nav-link--sm<?= $menu === null || $menu->overview ? ' is-active' : '' ?>"
           href="<?= ViewEscape::escape(AppDestination::ReviewMatches->value) ?>"<?= $menu === null || $menu->overview ? ' aria-current="page"' : '' ?>><span class="pm-nav__label">Overview</span></a>
        <?php foreach ($menu->areas ?? [] as $area): ?>
            <div class="pm-nav__group">
                <div class="pm-nav__heading"><?= ViewEscape::escape($area['area']->label()) ?></div>
                <?php foreach ($area['views'] as $view): ?>
                    <a class="nav-link nav-link--sm<?= $view['current'] ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($view['url']) ?>"<?= $view['current'] ? ' aria-current="page"' : '' ?>>
                        <span class="pm-nav__label"><?= $view['start'] ? Icon::MatchesToDecide->html('pm-nav__icon') : '' ?><?= ViewEscape::escape($view['label']) ?></span>
                        <span class="pm-nav__count <?= ViewEscape::escape($view['tone']->stateClass()) ?>"><?= ViewEscape::escape(CountFormatter::format($view['count'])) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($menu !== null): ?>
            <a class="pm-nav__hidden<?= $menu->hiddenCurrent ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($menu->hiddenUrl()) ?>"<?= $menu->hiddenCurrent ? ' aria-current="page"' : '' ?>>
                <?= Icon::HideHidden->html() ?> <?= ViewEscape::escape($menu->hidden === 0 ? 'None hidden' : CountFormatter::format($menu->hidden) . ' hidden') ?>
            </a>
        <?php endif; ?>
    </nav>
</div>
<?php if ($withTabs): ?>
    <?php require __DIR__ . '/review-matches-tabs.php'; ?>
<?php endif; ?>
<?php if ($suggestionHtml !== null): ?>
    <?php require __DIR__ . '/review-matches-suggestion.php'; ?>
<?php endif; ?>
<?php if ($withOverview): ?>
    <?php require __DIR__ . '/review-matches-overview.php'; ?>
<?php endif; ?>
