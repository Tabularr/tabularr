<?php

declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\ViewEscape;

/**
 * The Matches list as two rows of tabs above a Metadata Matches page, which show below 960 pixels in
 * place of the sidebar: the overview and the areas, each area with what waits in it, then the
 * current area's views with their counts and Hidden as a link. No Match, the page to start with in
 * an area, carries the icon of the Needs a Match band before its name, as in the sidebar. One row of every view would wrap
 * into four lines at 720 pixels, and the row of areas keeps each view's place in the list. Each
 * row stays on one line and scrolls sideways when its tabs do not fit, so the area names, which
 * are longer than the tabs' room at 720 pixels, never leave one tab alone on a second line.
 *
 * The Matches list's refresh brings these tabs along, so they keep the same counts.
 *
 * @var MatchesMenu|null $menu
 */

$current = $menu?->currentArea();
?>
<nav class="pm-switcher" id="matches-tabs" aria-label="<?= ViewEscape::escape(AppDestination::ReviewMatches->label()) ?>">
    <?php if ($menu !== null): ?>
        <div class="tabs tabs--page tabs--scroll">
            <a class="tabs__tab<?= $menu->overview ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($menu->overviewUrl()) ?>"<?= $menu->overview ? ' aria-current="page"' : '' ?>>Overview</a>
            <?php foreach ($menu->areas as $area): ?>
                <?php $here = $area['area'] === $current; ?>
                <a class="tabs__tab<?= $here ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($area['url']) ?>"<?= $here ? ' aria-current="true"' : '' ?>>
                    <?= ViewEscape::escape($area['area']->label()) ?><?php if ($area['waiting'] > 0): ?> <span class="pm-count <?= ViewEscape::escape($area['tone']->stateClass()) ?>"><?= ViewEscape::escape(CountFormatter::format($area['waiting'])) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
        <?php foreach ($menu->areas as $area): ?>
            <?php if ($area['area'] !== $current) {
                continue;
            } ?>
            <div class="pm-switcher__views">
                <div class="tabs tabs--scroll">
                    <?php foreach ($area['views'] as $view): ?>
                        <a class="tabs__tab<?= $view['current'] ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($view['url']) ?>"<?= $view['current'] ? ' aria-current="page"' : '' ?>>
                            <?= $view['start'] ? Icon::MatchesToDecide->html('pm-nav__icon') : '' ?><?= ViewEscape::escape($view['label']) ?> <span class="pm-count <?= ViewEscape::escape($view['tone']->stateClass()) ?>"><?= ViewEscape::escape(CountFormatter::format($view['count'])) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <?php if ($area['area'] === MatchesArea::Titles): ?>
                    <a class="pm-hidden-link<?= $menu->hiddenCurrent ? ' is-active' : '' ?>" href="<?= ViewEscape::escape($menu->hiddenUrl()) ?>"<?= $menu->hiddenCurrent ? ' aria-current="page"' : '' ?>><?= Icon::HideHidden->html() ?> <?= ViewEscape::escape($menu->hidden === 0 ? 'None hidden' : CountFormatter::format($menu->hidden) . ' hidden') ?></a>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</nav>
