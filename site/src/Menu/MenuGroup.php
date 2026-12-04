<?php

declare(strict_types=1);

namespace Site\Menu;

/**
 * One group folder of a section, such as `manual/settings`, with its pages in order.
 *
 * @phpstan-import-type PageArray from MenuPage
 * @phpstan-type GroupArray array{slug: string, title: string, order: int, description?: string, icon?: string, glyph?: string, category?: string, pages: list<PageArray>}
 */
final readonly class MenuGroup
{
    /** The most pages a group shows with no fold, counting only pages with no parent. A longer one starts closed in the menu. */
    public const int FOLD_ABOVE = 8;

    public const string GROUP_FILE = '_group.md';

    /**
     * @param list<MenuPage> $pages In reading order, each page followed by the pages under it.
     * @param string $glyph The glyph of the group's icon, such as `fa-plug`, or empty.
     * @param string $taskCategory The task category the group holds, such as `subtitles`, or empty.
     */
    public function __construct(
        public string $section,
        public string $slug,
        public string $title,
        public int $order,
        public array $pages,
        public string $description = '',
        public string $glyph = '',
        public string $taskCategory = '',
    ) {}

    /**
     * @param GroupArray $data
     */
    public static function fromArray(string $section, array $data): self
    {
        return new self(
            $section,
            $data['slug'],
            $data['title'],
            $data['order'],
            array_map(
                static fn(array $page): MenuPage => MenuPage::fromArray($section, $data['slug'], $page),
                $data['pages'],
            ),
            $data['description'] ?? '',
            $data['glyph'] ?? '',
            $data['category'] ?? '',
        );
    }

    /**
     * The group's own page, which lists its pages. Its address is the group's.
     */
    public function page(): MenuPage
    {
        return new MenuPage(
            $this->section,
            $this->slug,
            '',
            $this->title,
            $this->description,
            0,
            false,
            [],
            $this->section . '/' . $this->slug . '/' . self::GROUP_FILE,
        );
    }

    /**
     * Whether the group holds a task category, which the menu lists by its name alone.
     */
    public function isTaskCategory(): bool
    {
        return $this->taskCategory !== '';
    }

    /**
     * Whether the menu folds this group, because it holds too many pages to stay open.
     */
    public function folds(): bool
    {
        return count($this->topPages()) > self::FOLD_ABOVE;
    }

    /**
     * Whether a page is this group's own page or one of its pages.
     */
    public function holds(MenuPage $page): bool
    {
        return $page->section === $this->section && $page->group === $this->slug;
    }

    /**
     * The pages with no parent, in order.
     *
     * @return list<MenuPage>
     */
    public function topPages(): array
    {
        return array_values(array_filter($this->pages, static fn(MenuPage $page): bool => $page->parent === ''));
    }

    /**
     * The pages under a page, in order. A group's own page holds its top pages.
     *
     * @return list<MenuPage>
     */
    public function childrenOf(MenuPage $parent): array
    {
        if ($parent->isGroupPage()) {
            return $this->topPages();
        }

        return array_values(array_filter($this->pages, static fn(MenuPage $page): bool => $page->parent === $parent->slug));
    }
}
