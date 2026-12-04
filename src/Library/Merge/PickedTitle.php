<?php

declare(strict_types=1);

namespace App\Library\Merge;

/** What a merge picks for a title, its seasons, and its episodes, with the source of every value. */
final readonly class PickedTitle
{
    /**
     * @param string $mediaManager The media manager's type, such as `sonarr`, or '' without one. Its values have the source `servarr`.
     * @param list<string> $order The title's sources, highest first, without the ones left out.
     * @param array<int, PickedRow> $volumes By season number.
     * @param array<int, PickedRow> $entries By media entry id.
     */
    public function __construct(
        public int $titleId,
        public string $kind,
        public string $mediaManager,
        public array $order,
        public PickedRow $title,
        public array $volumes,
        public array $entries,
    ) {}
}
