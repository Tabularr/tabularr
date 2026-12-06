<?php

declare(strict_types=1);

namespace Site\Menu;

/**
 * The menu of the documentation sections, built from the pages' own headers.
 *
 * Each section lists its groups by `order`, and each group its pages by `order`. A group
 * with no page yet is kept here and left out of the rendered menu.
 *
 * @phpstan-import-type GroupArray from MenuGroup
 * @phpstan-type MenuArray array<string, list<GroupArray>>
 */
final readonly class Menu
{
    /** The documentation sections, in menu order, with their titles. */
    public const array SECTIONS = [
        'guides' => 'Guides',
        'manual' => 'Manual',
        'api'    => 'API',
    ];

    /**
     * @param array<string, list<MenuGroup>> $sections
     */
    public function __construct(
        public array $sections,
    ) {}

    /**
     * @param MenuArray $data
     */
    public static function fromArray(array $data): self
    {
        $sections = [];
        foreach ($data as $section => $groups) {
            $sections[$section] = array_map(
                static fn(array $group): MenuGroup => MenuGroup::fromArray($section, $group),
                $groups,
            );
        }

        return new self($sections);
    }

    /**
     * @return list<MenuGroup>
     */
    public function groups(string $section): array
    {
        return $this->sections[$section] ?? [];
    }

    /**
     * Every page of a section in reading order, across its groups.
     *
     * @return list<MenuPage>
     */
    public function pages(string $section): array
    {
        $pages = [];
        foreach ($this->groups($section) as $group) {
            array_push($pages, ...$group->pages);
        }

        return $pages;
    }

    /**
     * The sections that hold at least one page, in menu order. A link to any other answers 404.
     *
     * @return list<string>
     */
    public function openSections(): array
    {
        return array_values(array_filter(
            array_keys(self::SECTIONS),
            fn(string $section): bool => $this->pages($section) !== [],
        ));
    }

    /**
     * Every page of every section.
     *
     * @return list<MenuPage>
     */
    public function allPages(): array
    {
        $pages = [];
        foreach (array_keys($this->sections) as $section) {
            array_push($pages, ...$this->pages($section));
        }

        return $pages;
    }

    public function find(string $section, string $group, string $slug): ?MenuPage
    {
        foreach ($this->pages($section) as $page) {
            if ($page->group === $group && $page->slug === $slug) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The page that had `$path` as its address before it moved, which its `moved_from` header
     * names, or null.
     */
    public function findMoved(string $path): ?MenuPage
    {
        foreach ($this->allPages() as $page) {
            if (in_array($path, $page->movedFrom, true)) {
                return $page;
            }
        }

        return null;
    }

    public function findGroup(string $section, string $slug): ?MenuGroup
    {
        foreach ($this->groups($section) as $group) {
            if ($group->slug === $slug) {
                return $group;
            }
        }

        return null;
    }

    /**
     * The page whose content file is `$file`, a path under `site/content/`. A group's
     * `_group.md` is the group's own page.
     */
    public function findFile(string $file): ?MenuPage
    {
        foreach ([...$this->allPages(), ...$this->groupPages()] as $page) {
            if ($page->file === $file) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The own page of every group that holds a page, in every section.
     *
     * @return list<MenuPage>
     */
    public function groupPages(): array
    {
        $pages = [];
        foreach ($this->sections as $groups) {
            foreach ($groups as $group) {
                if ($group->pages !== []) {
                    $pages[] = $group->page();
                }
            }
        }

        return $pages;
    }

    /**
     * The manual page of the task whose key is `$key`, or null when no page claims it.
     */
    public function findTask(string $key): ?MenuPage
    {
        foreach ($this->allPages() as $page) {
            if ($page->task === $key) {
                return $page;
            }
        }

        return null;
    }

    /**
     * The pages before and after `$page` in its section's reading order.
     *
     * @return array{0: ?MenuPage, 1: ?MenuPage}
     */
    public function neighbors(MenuPage $page): array
    {
        $pages = $this->pages($page->section);
        foreach ($pages as $i => $candidate) {
            if ($candidate->file === $page->file) {
                return [$pages[$i - 1] ?? null, $pages[$i + 1] ?? null];
            }
        }

        return [null, null];
    }
}
