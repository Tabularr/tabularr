<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

/**
 * A track as one side of the track map names it: the label, the details after it, such as
 * `AAC 5.1` and `132 kb/s`, and the flags drawn as badges.
 */
final readonly class CompareLine
{
    /**
     * @param list<string> $details
     * @param list<string> $flags
     */
    public function __construct(
        public string $label,
        public array  $details = [],
        public array  $flags = [],
    ) {}
}
