<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/** One title's poster as {@see TitlePosterSaver::save()} left it. */
final readonly class PosterSave
{
    /**
     * @param int $bytes The size of the poster that was saved.
     * @param int|null $connection The row id of the connection that is asked first, or null for an album's own folder.
     * @param array<string, bool> $unanswered The connections that gave no answer, by their ids in the configuration, each with whether it reached nothing at all.
     */
    public function __construct(
        public PosterSaveOutcome $outcome,
        public int $bytes = 0,
        public ?int $connection = null,
        public array $unanswered = [],
    ) {}
}
