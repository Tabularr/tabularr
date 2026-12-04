<?php

declare(strict_types=1);

namespace App\Web\Help;

/**
 * One help page with the body the build rendered, ready to print as it is.
 */
final readonly class HelpPage
{
    public function __construct(
        public HelpPageEntry $entry,
        public string $bodyHtml,
    ) {}
}
