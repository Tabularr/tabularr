<?php

declare(strict_types=1);

namespace Site\View;

use Site\Menu\MenuGroup;
use Site\Menu\MenuPage;

/**
 * The pieces of the section menu that `docs-nav.php` prints: a page's link, a group's head, a
 * task category's link and the chevron of a fold, each marking the current page.
 *
 * The task groups stand under one heading as links to their own pages, and their pages stay out
 * of the menu. A task page marks its category's link.
 */
final readonly class DocsNav
{
    /** The heading over the task categories. */
    public const string CATEGORIES = 'Task categories';

    /**
     * The glyph before the Task categories heading, which stands in the icon column every other
     * group heading fills, so the heading lines up with them. `SiteIcons::glyphs()` keeps it in the
     * site's icon font.
     */
    public const string CATEGORIES_GLYPH = 'fa-layer-group';

    private const string CHEVRON = '<svg class="docs-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';

    /**
     * @param MenuPage $current The page on screen.
     */
    public function __construct(
        private MenuPage $current,
    ) {}

    /**
     * The groups in menu order, with each run of task groups gathered into one list.
     *
     * @param list<MenuGroup> $groups
     * @return list<MenuGroup|list<MenuGroup>>
     */
    public static function entries(array $groups): array
    {
        $entries = [];
        $run     = [];
        foreach ($groups as $group) {
            if ($group->isTaskCategory()) {
                $run[] = $group;
                continue;
            }
            if ($run !== []) {
                $entries[] = $run;
                $run       = [];
            }
            $entries[] = $group;
        }
        if ($run !== []) {
            $entries[] = $run;
        }

        return $entries;
    }

    /**
     * The class of the menu's headings, which stand as one set: `caps` when every group title and
     * the heading over the task categories is a word or a name, so one menu never mixes capitals
     * with sentence case.
     *
     * @param list<MenuGroup|list<MenuGroup>> $entries The entries `entries()` gives.
     */
    public static function headingClass(array $entries): string
    {
        $headings = array_map(static fn(MenuGroup|array $entry): string => is_array($entry) ? self::CATEGORIES : $entry->title, $entries);

        return SmallCaps::classes('', $headings);
    }

    /**
     * A task category's link, with its icon, to its group's page. It is current on that page, and
     * marked on each task page of the group.
     */
    public function categoryLinkHtml(MenuGroup $group): string
    {
        $icon    = $group->glyph === '' ? '' : '<i class="fa-solid ' . Html::e($group->glyph) . ' docs-nav-icon" aria-hidden="true"></i>';
        $current = match (true) {
            $group->page()->file === $this->current->file => ' aria-current="page"',
            $group->holds($this->current)                 => ' aria-current="true"',
            default                                       => '',
        };

        return '<a class="docs-nav-category" href="' . Html::e($group->page()->url()) . '"' . $current . '>' . $icon . Html::e($group->title) . '</a>';
    }

    public function chevronHtml(): string
    {
        return self::CHEVRON;
    }

    /**
     * A page's link. An API operation shows its method as a badge.
     */
    public function linkHtml(MenuPage $page): string
    {
        $title = Html::e($page->title);
        if ($page->method !== '') {
            $title = '<span class="verb ' . Html::e(strtolower($page->method)) . '">' . Html::e($page->method) . '</span>' . $title;
        }

        return '<a' . ($page->method !== '' ? ' class="ep"' : '') . ' href="' . Html::e($page->url()) . '"' . $this->currentAttribute($page) . '>' . $title . '</a>';
    }

    /**
     * A group's head: its icon and title, which open the group's own page, and for a group that
     * folds, its page count and the chevron.
     */
    public function groupHeadHtml(MenuGroup $group, string $headingClass = ''): string
    {
        $icon  = $group->glyph === '' ? '' : '<i class="fa-solid ' . Html::e($group->glyph) . ' docs-nav-icon" aria-hidden="true"></i>';
        $class = $headingClass === '' ? '' : ' class="' . Html::e($headingClass) . '"';
        $link  = '<a href="' . Html::e($group->page()->url()) . '"' . $class . $this->currentAttribute($group->page()) . '>' . $icon . Html::e($group->title) . '</a>';

        return $group->folds()
            ? '<summary class="docs-nav-head">' . $link . '<span class="docs-nav-count">' . count($group->pages) . '</span>' . self::CHEVRON . '</summary>'
            : '<div class="docs-nav-head">' . $link . '</div>';
    }

    /**
     * Whether a group starts open: it does not fold, or it holds the page on screen.
     */
    public function groupOpen(MenuGroup $group): bool
    {
        return !$group->folds() || $group->holds($this->current);
    }

    /**
     * Whether a page's fold starts open: the page on screen is that page or one under it.
     */
    public function branchOpen(MenuGroup $group, MenuPage $parent): bool
    {
        return $this->current->file === $parent->file
            || ($group->holds($this->current) && $this->current->parent === $parent->slug);
    }

    private function currentAttribute(MenuPage $page): string
    {
        return $page->file === $this->current->file ? ' aria-current="page"' : '';
    }
}
