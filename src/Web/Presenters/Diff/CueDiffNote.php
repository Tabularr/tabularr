<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * A reason a row gives at the right end of its note line. One with an option key links to
 * the option that caused the change, where the context allows option links.
 */
final readonly class CueDiffNote
{
    public function __construct(
        public string $label,
        public ?string $option = null,
    ) {}
}
