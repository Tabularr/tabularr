<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

/**
 * Where the watch marks of a show's files go in an order change.
 *
 * Plex keeps a mark by GUID and changes a show season by season, lowest first. A file that takes a
 * GUID which a file of a later season still holds puts its marks on it, and the later file carries
 * both along. Measured on Plex 1.43.3: 9 order changes of 3 shows, every changed mark among those this
 * names.
 */
final class WatchMarkMoves
{
    /**
     * @param list<ServerEpisode> $episodes One library's episodes as the server shows them.
     * @param array<array-key, string> $then Each item's GUID afterward, by the server's id of the item.
     * @return array<array-key, list<string>> by item, the items whose marks it has afterward
     */
    public static function origins(array $episodes, array $then): array
    {
        $rows = [];
        $seasons = [];
        foreach ($episodes as $episode) {
            $rows[$episode->guid][$episode->remoteId] = true;
            $seasons[$episode->season][] = $episode;
        }
        ksort($seasons);
        foreach ($seasons as $season) {
            $moved = [];
            foreach ($season as $episode) {
                $guid = $then[$episode->remoteId] ?? $episode->guid;
                if ($guid !== $episode->guid) {
                    $moved[$guid] = ($moved[$guid] ?? []) + ($rows[$episode->guid] ?? []);
                    unset($rows[$episode->guid]);
                }
            }
            foreach ($moved as $guid => $origins) {
                $rows[$guid] = ($rows[$guid] ?? []) + $origins;
            }
        }
        $origins = [];
        foreach ($episodes as $episode) {
            $origins[$episode->remoteId] = array_map(strval(...), array_keys($rows[$then[$episode->remoteId] ?? $episode->guid] ?? []));
        }

        return $origins;
    }
}
