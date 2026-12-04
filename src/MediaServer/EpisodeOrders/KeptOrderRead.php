<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\Json;

/**
 * What the Set Episode Order in Plex dialog read from a media server about one series, kept in
 * runtime.db so a later open shows it without asking again. The dialog compares the fingerprint of
 * its shows with what the server answers now, and reads a series again when it changed. A run that
 * sets an order never reads it, because it reads the series from the server again before it writes.
 */
final readonly class KeptOrderRead
{
    /**
     * @param string $serverId The server's own id, which another server at the address does not share.
     * @param int $readAt When the server was asked, as a Unix time.
     * @param non-empty-list<ServerShow> $shows The series in each library, as {@see EpisodeOrderPlanner::shows()} read it.
     * @param array<array-key, list<ServerEpisode>> $episodes The episodes of each show that were read, by the server's id of the show.
     * @param OrderMarks|null $marks The watch marks, null when they were not read.
     * @param string|null $accounts The ids of the accounts the marks were read for, joined by commas, null with no marks.
     */
    public function __construct(
        public string $serverId,
        public int $readAt,
        public array $shows,
        public array $episodes,
        public ?OrderMarks $marks,
        public ?string $accounts,
    ) {}

    /** The fingerprint of the series, which changes when the server's answer about any of its shows does. */
    public function fingerprint(): string
    {
        $byRemoteId = [];
        foreach ($this->shows as $show) {
            $byRemoteId[$show->remoteId] = $show->fingerprint;
        }

        return self::fingerprintOf($byRemoteId);
    }

    /** @return list<string> the server's ids of its shows */
    public function remoteIds(): array
    {
        return array_map(static fn(ServerShow $show): string => $show->remoteId, $this->shows);
    }

    /**
     * The fingerprint of a series from the fingerprints of its shows, whatever their order.
     *
     * @param array<array-key, string> $byRemoteId
     */
    public static function fingerprintOf(array $byRemoteId): string
    {
        $byRemoteId = array_map(strval(...), $byRemoteId);
        ksort($byRemoteId, SORT_STRING);

        return hash('sha256', (string) Json::encodeValue(array_map(null, array_map(strval(...), array_keys($byRemoteId)), array_values($byRemoteId))));
    }
}
