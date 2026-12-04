<?php

declare(strict_types=1);

namespace App\Web\Models;

/**
 * One title of the Posters view. `matches` counts its files the table's filter, search, and
 * scopes match, and `files` every live file it has.
 */
final readonly class TitleCard
{
    public function __construct(
        public int $id,
        public string $title,
        public string $path,
        public string $kind,
        public ?int $year,
        public string $artist,
        public int $matches,
        public int $files,
        public int $size,
        /** @var list<string> The folders of the other titles that carry one of its ids. */
        public array $alsoIn,
        /** Whether a media manager or media server may hold a poster. */
        public bool $sourceMayHoldPoster,
        /** Whether the title is one loose file, which its path names. */
        public bool $isLoose,
    ) {}

    /** The name a card shows, which is the folder's for a title no source named. */
    public function name(): string
    {
        return $this->title !== '' ? $this->title : basename($this->path);
    }
}
