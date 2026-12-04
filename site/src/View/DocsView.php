<?php

declare(strict_types=1);

namespace Site\View;

use Site\Markdown\NavigationPaths;
use Site\Markdown\RenderedPage;
use Site\Menu\Menu;
use Site\Menu\MenuGroup;
use Site\Menu\MenuPage;

/**
 * What `docs.php` shows: the section menu, the page, its contents column and its pager.
 */
final readonly class DocsView
{
    public ?MenuPage $previous;

    public ?MenuPage $next;

    public string $bodyHtml;

    public function __construct(
        public Menu $menu,
        public MenuPage $page,
        public MenuGroup $group,
        public RenderedPage $rendered,
    ) {
        [$this->previous, $this->next] = $menu->neighbors($page);
        $this->bodyHtml = $rendered->bodyHtml;
    }

    public function sectionTitle(): string
    {
        return Menu::SECTIONS[$this->page->section] ?? '';
    }

    /**
     * The groups the menu shows: those with at least one page.
     *
     * @return list<MenuGroup>
     */
    public function groups(): array
    {
        return array_values(array_filter(
            $this->menu->groups($this->page->section),
            static fn(MenuGroup $group): bool => $group->pages !== [],
        ));
    }

    /**
     * The pages between the section and this page: the group's own page, then the parent.
     *
     * @return list<MenuPage>
     */
    public function crumbs(): array
    {
        if ($this->page->isGroupPage()) {
            return [];
        }
        $crumbs = [$this->group->page()];
        foreach ($this->group->pages as $candidate) {
            if ($candidate->slug === $this->page->parent) {
                $crumbs[] = $candidate;
            }
        }

        return $crumbs;
    }

    /**
     * The page's description under its title, with each Settings path in it held on one line as
     * the page's text holds it.
     */
    public function lede(): string
    {
        return NavigationPaths::held($this->page->description);
    }

    /**
     * The line under the title: the places the page covers, or its reading time.
     *
     * @return list<string>
     */
    public function meta(): array
    {
        if ($this->page->where !== []) {
            return [NavigationPaths::held(implode(', ', $this->page->where))];
        }

        $minutes = $this->rendered->minutesToRead();

        return [$minutes === 1 ? '1 minute to read' : $minutes . ' minutes to read'];
    }
}
