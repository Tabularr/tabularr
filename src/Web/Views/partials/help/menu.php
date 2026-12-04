<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Help\HelpGroup;
use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPageEntry;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * The help's own menu, in the sidebar of every help page: a search, and the pages by section and
 * group in the website's order.
 *
 * Only the group of the page on screen is open, and a page under another shows while either of
 * them is on screen. The search box sends its words to the Help page, whose own box stands in for
 * it there. docs/HELP_PAGES.md.
 *
 * @var HelpIndex|null $index Every page, or null when none can be read.
 * @var string $current The path of the page on screen, or empty on the Help page and for an address no page has.
 * @var bool $searches Whether the menu holds the search box.
 */

$currentParent = '';
foreach ($index?->pages() ?? [] as $candidate) {
    if ($candidate->path === $current) {
        $currentParent = $candidate->parent;
    }
}

/** One page's link, marked on the page itself and indented under its parent. */
$link = static function (HelpPageEntry $page, string $label) use ($current): string {
    $here = $page->path === $current;

    return '<a class="nav-link nav-link--sm' . ($page->parent === '' ? '' : ' nav-link--child') . ($here ? ' is-active' : '') . '"'
        . ($here ? ' aria-current="page"' : '') . ' href="' . ViewEscape::escape($page->url()) . '">' . ViewEscape::escape($label) . '</a>';
};

/** Whether the page on screen is the group's own page or one of its pages. */
$holdsCurrent = static function (HelpGroup $group) use ($current): bool {
    if ($group->overview?->path === $current) {
        return true;
    }
    foreach ($group->pages as $page) {
        if ($page->path === $current) {
            return true;
        }
    }

    return false;
};

/** Whether a page under another shows: its parent or one of its siblings is on screen. */
$shows = static fn(HelpPageEntry $page, bool $inGroup): bool => $page->parent === ''
    || ($inGroup && ($page->parent === $currentParent || str_ends_with($current, '/' . $page->parent)));
?>
<div class="sidebar-settings-header">
    <i class="<?= Icon::Help->classes() ?>" aria-hidden="true"></i>
    <a class="sidebar-header-link" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>"><?= ViewEscape::escape(AppDestination::Help->label()) ?></a>
</div>
<?php if ($searches): ?>
    <form class="sidebar-search" role="search" action="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>">
        <?= SearchField::open(fill: true) ?>
            <input class="search-field-input" type="search" name="q" placeholder="Search help" aria-label="Search the help pages" autocomplete="off">
        <?= SearchField::close() ?>
    </form>
<?php endif; ?>
<nav class="sidebar-pages" aria-label="Help pages" data-help-menu>
    <?php foreach ($index !== null ? $index->sections : [] as $section): ?>
        <div class="sidebar-nav-heading"><?= ViewEscape::escape($section->title) ?></div>
        <?php foreach ($section->groups as $group): ?>
            <?php $open = $holdsCurrent($group); ?>
            <details class="sidebar-nav-group sidebar-nav-group--titles"<?= $open ? ' open' : '' ?>>
                <summary class="sidebar-nav-group-summary"><?= Icon::ExpandRow->html() ?><span><?= ViewEscape::escape($group->title) ?></span></summary>
                <div class="sidebar-nav-group-links">
                    <?php if ($group->overview !== null): ?>
                        <?= $link($group->overview, 'Overview') ?>
                    <?php endif; ?>
                    <?php foreach ($group->pages as $page): ?>
                        <?php if ($shows($page, $open)): ?>
                            <?= $link($page, $page->title) ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endforeach; ?>
    <?php endforeach; ?>
</nav>
