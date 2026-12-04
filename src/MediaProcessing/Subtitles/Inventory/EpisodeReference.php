<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * One episode a file name names, with the text that named it, such as `S01E04` or `ep 5`.
 *
 * `season` is null for a notation that does not carry one. A multi-episode token such as
 * `S01E06E07` yields one reference per episode, each with the whole token as its text.
 */
final readonly class EpisodeReference
{
    public function __construct(
        public EpisodeNotation $notation,
        public ?int $season,
        public int $episode,
        public string $text,
    ) {}
}
