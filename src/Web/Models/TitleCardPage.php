<?php

declare(strict_types=1);

namespace App\Web\Models;

/** One block of the Posters view and the totals of the whole view. */
final readonly class TitleCardPage
{
    /** @param list<TitleCard> $cards */
    public function __construct(
        public array $cards,
        public int $totalTitles,
        /** The files the titles match with. */
        public int $totalMatches,
        /** The matching files that belong to no title, which no card shows. */
        public int $untitledFiles,
        /** Whether every title is an album, whose cards are squares. */
        public bool $albumsOnly,
    ) {}
}
