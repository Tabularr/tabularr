<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** One episode as a media server shows it, or as its metadata service lists it in an order. */
final readonly class ServerEpisode
{
    /**
     * @param string $remoteId The server's id of the item, '' for one the metadata service lists.
     * @param string|null $date When it first aired, as YYYY-MM-DD.
     * @param array<string, list<string>> $ids Its provider ids by scheme, such as `tvdb`.
     * @param list<string> $paths The item's files as the server spells them.
     */
    public function __construct(
        public string $remoteId,
        public int $season,
        public int $number,
        public string $guid,
        public string $title,
        public ?string $date = null,
        public array $ids = [],
        public array $paths = [],
    ) {}

    /**
     * Whether the server knows which episode it is: Plex by a GUID of its own, and Jellyfin and Emby
     * by a provider's ID, which their GUID here names as `tmdb://` or `tvdb://` followed by the ID.
     */
    public function matched(): bool
    {
        return str_starts_with($this->guid, 'plex://') || str_starts_with($this->guid, 'tmdb://') || str_starts_with($this->guid, 'tvdb://');
    }

    /**
     * Whether two name one episode. The server may hold it under an older GUID than its metadata
     * service lists, and the provider ids are the same then.
     */
    public function isSameAs(?self $other): bool
    {
        if ($other === null || !$this->matched() || !$other->matched()) {
            return !$this->matched() && ($other === null || !$other->matched());
        }

        return $this->guid === $other->guid
            || array_any($this->ids, static fn(array $ids, string $scheme): bool => array_intersect($ids, $other->ids[$scheme] ?? []) !== []);
    }

    /**
     * What a person reads for it: its name, its number where the server or the stored order gives it
     * no name, and "Not matched" where the server does not know which episode it is.
     */
    public function shownName(): string
    {
        if (!$this->matched()) {
            return 'Not matched';
        }

        return $this->title !== '' ? $this->title : $this->code();
    }

    /** Its number, such as "S02E01". */
    public function code(): string
    {
        return sprintf('S%02dE%02d', $this->season, $this->number);
    }
}
