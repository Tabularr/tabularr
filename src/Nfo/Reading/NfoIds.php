<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** The ids one block, or one file of addresses, names. */
final readonly class NfoIds
{
    public function __construct(
        public ?string $imdb = null,
        public ?int $tmdb = null,
        public ?int $tvdb = null,
        public ?int $tvmaze = null,
    ) {}

    /**
     * These ids and the others. Two of one kind that differ drop the kind, because nothing says
     * which is right.
     */
    public function combinedWith(self $other): self
    {
        $one = static fn(string|int|null $a, string|int|null $b): string|int|null => $a === null || $b === null || $a === $b ? $a ?? $b : null;
        $imdb = $one($this->imdb, $other->imdb);
        $tmdb = $one($this->tmdb, $other->tmdb);
        $tvdb = $one($this->tvdb, $other->tvdb);
        $tvmaze = $one($this->tvmaze, $other->tvmaze);

        return new self(
            is_string($imdb) ? $imdb : null,
            is_int($tmdb) ? $tmdb : null,
            is_int($tvdb) ? $tvdb : null,
            is_int($tvmaze) ? $tvmaze : null,
        );
    }

    public function isEmpty(): bool
    {
        return $this->imdb === null && $this->tmdb === null && $this->tvdb === null && $this->tvmaze === null;
    }
}
