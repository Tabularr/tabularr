<?php

declare(strict_types=1);

namespace PresetSite\View;

/**
 * The pages of a long list, as links.
 */
final readonly class Pager
{
    /** How many pages before and after the one shown have a link, beside the first and the last. */
    public const int AROUND = 3;

    public function __construct(
        private string $path,
        private int $page,
        private int $found,
        private int $perPage,
    ) {}

    /**
     * Of many pages, the first, the last, and those around the one shown.
     *
     * @return list<array{url: string, label: string, current: bool}> None when one page holds everything.
     */
    public function links(): array
    {
        $links = [];
        $pages = (int) ceil($this->found / $this->perPage);
        for ($page = 1; $page <= $pages; $page++) {
            if ($page === 1 || $page === $pages || abs($page - $this->page) <= self::AROUND) {
                $links[] = ['url' => $this->path . ($page === 1 ? '' : '?page=' . $page), 'label' => (string) $page, 'current' => $page === $this->page];
            }
        }

        return count($links) > 1 ? $links : [];
    }
}
