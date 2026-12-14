<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\EpisodeCode;

/** One episode or movie of a media server, with what one account has watched of it. */
final readonly class WatchItem
{
    /**
     * @param string $remoteId The server's id of the item.
     * @param string $stateKey What the server keeps the state under. Two items with one key share
     *                         one state, so a change of either is a change of both.
     * @param string $title The series or movie name.
     * @param string $name The episode name, '' for a movie.
     * @param list<string> $paths The item's files as the server spells them.
     * @param string $libraryId The server's id of its library, '' where the answer did not say.
     */
    public function __construct(
        public string $remoteId,
        public string $stateKey,
        public string $title,
        public string $name,
        public ?int $season,
        public ?int $episode,
        public array $paths,
        public WatchState $state,
        public string $libraryId = '',
    ) {}

    /** The item as a person reads it, such as "Lanternfish S02E01 Deep Water". */
    public function label(): string
    {
        $number = $this->season !== null && $this->episode !== null ? EpisodeCode::episode($this->season, $this->episode) : '';

        return implode(' ', array_filter([$this->title, $number, $this->name], static fn(string $part): bool => $part !== ''));
    }
}
