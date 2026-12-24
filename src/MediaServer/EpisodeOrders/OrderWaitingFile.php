<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * One file a media server did not show yet as its list of the new order gives it: the server's item
 * that plays it, the episode the list gives it, and the words that name the file to a person.
 */
final readonly class OrderWaitingFile
{
    /**
     * @param string $remoteId The server's id of the item that plays the file.
     * @param ServerEpisode $then The episode the server's list of the order gives the file, with the
     *                            IDs of the episode the file holds where it is that episode.
     * @param string $label The file's season, episode, and title, such as "S01E11 Secrets and Lies".
     */
    public function __construct(
        public string $remoteId,
        public ServerEpisode $then,
        public string $label,
    ) {}

    /** The file of a planned episode, or null for one the order gives no episode. */
    public static function of(PlannedEpisode $planned): ?self
    {
        return $planned->then === null ? null : new self($planned->now->remoteId, $planned->then->withIdsOf($planned->held), self::labelOf($planned));
    }

    /**
     * A file's season and episode with the title of the episode it holds where that is known, else
     * the title the server shows for it now, such as "S01E11 Secrets and Lies".
     */
    public static function labelOf(PlannedEpisode $planned): string
    {
        $name = $planned->held !== null && $planned->held->name !== '' ? $planned->held->name : $planned->now->title;

        return trim($planned->now->fileCode() . ' ' . $name);
    }

    /** Whether the server shows the file as its list gives it in what it answered. */
    public function shownIn(ServerEpisode $shown): bool
    {
        return $shown->isSameAs($this->then);
    }
}
