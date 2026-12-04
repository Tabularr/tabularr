<?php

declare(strict_types=1);

namespace Site\View;

use Site\Content\Credits;

/**
 * The About page's view: the open source projects the app thanks and learned from.
 */
final readonly class AboutView
{
    public function __construct(
        public Credits $credits,
    ) {}
}
