<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * The episodes a video of a series was on before its file was renamed, and the ones it is on now, each
 * in the file's order, by which {@see \App\MetadataProvider\EpisodeMap\RenumberedFileAnswers} takes a
 * person's choice of an episode along with the file.
 */
final readonly class MovedEpisodes
{
    /**
     * @param list<int> $before
     * @param list<int> $after
     */
    public function __construct(
        public int $titleId,
        public array $before,
        public array $after,
    ) {}
}
