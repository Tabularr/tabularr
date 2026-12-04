<?php

declare(strict_types=1);

namespace Site\View;

/**
 * What another website shows of a link to a page: its title, its description, its whole address, and a
 * picture. The preset website alone gives its pages one.
 */
final readonly class ShareCard
{
    /** The size of every picture. */
    public const int WIDTH = 1200;
    public const int HEIGHT = 630;

    /**
     * @param string $url     The page's whole address, as it is when every other form of it leads there.
     * @param string $picture The whole address of its picture, or empty for a page without one.
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $url,
        public string $picture = '',
    ) {}
}
