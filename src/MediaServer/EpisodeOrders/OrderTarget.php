<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/** A series of the app on a media server: what the server calls its items, and which TMDB order fits it best. */
final readonly class OrderTarget
{
    /**
     * @param list<string> $remoteIds The server's ids of its items in the libraries the app syncs.
     * @param string $bestOrder The TMDB order that fits best: an episode group's id, `aired`, or '' where none is counted.
     */
    public function __construct(
        public int $titleId,
        public string $name,
        public array $remoteIds,
        public string $bestOrder = '',
    ) {}

    /**
     * The key the Set Episode Order in Media Servers dialog keeps its summary of the series under for a
     * wish. A summary of the best fit names the order that fitted best when it was drawn, so its
     * key holds that order, and a summary drawn before Tabularr counted another order as the best
     * fit is never found, because the dialog would send the order it names.
     */
    public function summaryKey(string $wish): string
    {
        return $wish === OrderWishKind::Best->value ? $wish . ':' . $this->bestOrder : $wish;
    }
}
