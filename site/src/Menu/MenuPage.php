<?php

declare(strict_types=1);

namespace Site\Menu;

/**
 * One page in the menu, with its header and the content file it renders from.
 *
 * An API operation's page has no content file. Its `file` is `openapi:<operationId>` and its
 * `method` is the operation's, which the menu shows as a badge.
 *
 * A page may name a `parent`, the slug of another page in its group, and the menu then folds it
 * under that page. A group's own page, the list of its pages, has an empty `slug`. Its address
 * is the group's and its content file is the group's `_group.md`.
 *
 * @phpstan-type PageArray array{slug: string, title: string, description: string, order: int, steps: bool, where: list<string>, file: string, method?: string, task?: string, parent?: string, facts?: array<string, string>, minutes?: int, buttons?: list<string>, moved_from?: list<string>}
 */
final readonly class MenuPage
{
    /**
     * @param list<string> $where
     * @param string $file The page's path under `site/content/`, such as `guides/getting-started/your-first-hour.md`.
     * @param string $parent The slug of the page this one sits under in the menu, or empty.
     * @param array<string, string> $facts The labels and values its header gives for a list of pages.
     * @param int $minutes Its written text's reading time, which a list of pages shows.
     * @param list<string> $buttons The names its `buttons` header means as the app's buttons.
     * @param list<string> $movedFrom The addresses it had before it moved, which send a person to {@see url()}.
     */
    public function __construct(
        public string $section,
        public string $group,
        public string $slug,
        public string $title,
        public string $description,
        public int $order,
        public bool $steps,
        public array $where,
        public string $file,
        public string $method = '',
        public string $task = '',
        public string $parent = '',
        public array $facts = [],
        public int $minutes = 1,
        public array $buttons = [],
        public array $movedFrom = [],
    ) {}

    public function url(): string
    {
        return '/' . $this->section . '/' . $this->group . ($this->slug === '' ? '' : '/' . $this->slug);
    }

    /**
     * Whether this is a group's own page rather than a page of the group.
     */
    public function isGroupPage(): bool
    {
        return $this->slug === '';
    }

    /**
     * @param PageArray $data
     */
    public static function fromArray(string $section, string $group, array $data): self
    {
        return new self(
            $section,
            $group,
            $data['slug'],
            $data['title'],
            $data['description'],
            $data['order'],
            $data['steps'],
            $data['where'],
            $data['file'],
            $data['method'] ?? '',
            $data['task'] ?? '',
            $data['parent'] ?? '',
            $data['facts'] ?? [],
            $data['minutes'] ?? 1,
            $data['buttons'] ?? [],
            $data['moved_from'] ?? [],
        );
    }
}
