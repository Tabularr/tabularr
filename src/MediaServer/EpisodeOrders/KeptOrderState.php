<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * What runtime.db says of one kept read without its shows and episodes: enough to tell whether it
 * still holds, how old it is, and what the dialog counted of it.
 */
final readonly class KeptOrderState
{
    /**
     * @param list<string> $remoteIds The server's ids of the series' shows.
     * @param string|null $accounts The accounts its marks were read for, null with no marks.
     * @param array<string, KeptOrderSummary> $summaries By the order the dialog asked for, see {@see OrderTarget::summaryKey()}.
     */
    public function __construct(
        public int $titleId,
        public string $serverId,
        public string $fingerprint,
        public array $remoteIds,
        public ?string $accounts,
        public int $readAt,
        public array $summaries,
    ) {}
}
