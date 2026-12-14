<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\EpisodeCode;

/** One item of a media server as its own page shows it now. */
final readonly class LockItem
{
    /**
     * @param list<LockField> $locked The fields that are locked.
     * @param string $seasonId The server's id of an episode's season, '' for any other item.
     * @param string $showId The server's id of the series, its own for a series.
     * @param list<string> $paths An episode's files as the server spells them.
     * @param int $episodes How many episodes a season or a series has there.
     * @param bool $known Whether the server knows what the item is, as its own match says. Each
     *        server's adapter says it, because each tells a match its own way.
     */
    public function __construct(
        public string $remoteId,
        public LockItemKind $kind,
        public string $libraryId,
        public string $guid,
        public string $title,
        public string $summary,
        public array $locked,
        public string $seasonId = '',
        public string $showId = '',
        public array $paths = [],
        public int $season = 0,
        public int $number = 0,
        public int $episodes = 0,
        public bool $known = true,
    ) {}

    public function text(LockField $field): string
    {
        return match ($field) {
            LockField::Title   => $this->title,
            LockField::Summary => $this->summary,
        };
    }

    /** What tells a text from another one. */
    public function textHash(LockField $field): string
    {
        return hash('sha256', $this->text($field));
    }

    public function isLocked(LockField $field): bool
    {
        return in_array($field, $this->locked, true);
    }

    /** Whether the server knows what it is. */
    public function matched(): bool
    {
        return $this->known;
    }

    /** An episode's number, such as "S02E01". */
    public function code(): string
    {
        return EpisodeCode::episode($this->season, $this->number);
    }

    /** What the item is and shows, so that a later run knows it again. */
    public function signature(): string
    {
        return hash('sha256', implode("\0", [$this->kind->value, $this->guid, $this->title, $this->summary]));
    }
}
