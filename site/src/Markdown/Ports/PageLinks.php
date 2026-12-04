<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

use Site\Menu\MenuPage;

/**
 * Answers the address a link from one page to another renders with.
 *
 * A null address renders the link's text alone, for a page the reader's copy does not carry.
 */
interface PageLinks
{
    /**
     * The address of a page of the menu, with an anchor of that page or none.
     */
    public function page(MenuPage $page, string $anchor): ?string;

    /**
     * The address of a link written as a path of the website, such as `/api/library/scan-library`.
     */
    public function path(string $path): ?string;
}
