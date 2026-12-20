<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\Core\Utils\Cast;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;

/**
 * A record that Sonarr or Radarr no longer has, as its history holds it. A library scan drops the record of a
 * path that is gone, and writes one row for each episode the file was on.
 */
final class DroppedFileRecord
{
    /** How far apart the rows of one dropped record can be, because each takes the time it is written at. */
    private const int SECONDS_APART = 5;

    /**
     * The record last dropped at the path that `$isPath` knows, or null when the history names none.
     *
     * @param list<array<string, mixed>> $rows The newest first.
     * @param array{id: int, edition: string, ...} $known What Tabularr last read of the record, for its ID and its edition, which no history holds.
     * @param \Closure(string): bool $isPath Whether a path as the media manager names it is the file's.
     * @param int $movieId The movie's ID in Radarr, or 0 in Sonarr.
     */
    public static function of(array $rows, array $known, \Closure $isPath, int $movieId): ?ManagedFileRecord
    {
        $last = null;
        $on = [];
        foreach ($rows as $row) {
            if (!$isPath(Cast::toString($row['sourceTitle'] ?? ''))) {
                continue;
            }
            $last ??= $row;
            if (abs(self::time($last) - self::time($row)) > self::SECONDS_APART) {
                break;
            }
            $on[] = $movieId > 0 ? $movieId : Cast::toInt($row['episodeId'] ?? 0);
        }
        if ($last === null) {
            return null;
        }
        $on = array_values(array_unique($on));
        sort($on);
        $data = is_array($last['data'] ?? null) ? Cast::toStringKeyedArray($last['data']) : [];

        return new ManagedFileRecord($known['id'], $on, FileRecordDetails::from([
            'quality'      => $last['quality'] ?? null,
            'languages'    => $last['languages'] ?? null,
            'releaseGroup' => $data['releaseGroup'] ?? '',
            'edition'      => $known['edition'],
            'indexerFlags' => $data['indexerFlags'] ?? 0,
            'releaseType'  => lcfirst(Cast::toString($data['releaseType'] ?? '')),
        ]), size: Cast::toInt($data['size'] ?? 0));
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row): int
    {
        return (int) strtotime(Cast::toString($row['date'] ?? ''));
    }
}
