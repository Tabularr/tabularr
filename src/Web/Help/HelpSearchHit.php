<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * One page a search found, with the line that says why.
 */
final readonly class HelpSearchHit
{
    /**
     * @param string $text The page's description, or the part of its text that holds the words its header lacks.
     */
    public function __construct(
        public HelpPageEntry $page,
        public string $text,
    ) {}
}
