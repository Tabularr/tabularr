<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;

/**
 * The library files one history record of Sonarr, Radarr or Lidarr names, read the same way by
 * the change feed and by a scan that looks a new title up in the history.
 *
 * An import names the file it wrote in `data.importedPath`, a rename the new name in
 * `data.path` and the old in `data.sourcePath`, a deletion the deleted file in `sourceTitle`,
 * and a Lidarr retag the retagged file there. A grab or a failed download names no library
 * file, because its `sourceTitle` is a release name and not a path.
 */
final class ServarrHistoryRecord
{
    /** The events whose `sourceTitle` is a file the event took away. */
    private const array DELETED_EVENTS = ['episodeFileDeleted', 'movieFileDeleted', 'trackFileDeleted'];

    /** The events whose `sourceTitle` is a file the event changed in place. */
    private const array CHANGED_IN_PLACE_EVENTS = ['trackFileRetagged'];

    /**
     * The files the record says are in the library after the event.
     *
     * @param array<array-key, mixed> $record
     * @return list<string>
     */
    public static function presentPaths(array $record): array
    {
        $data = self::data($record);
        $present = [Cast::toString($data['importedPath'] ?? ''), Cast::toString($data['path'] ?? '')];
        if (in_array(Cast::toString($record['eventType'] ?? ''), self::CHANGED_IN_PLACE_EVENTS, true)) {
            $present[] = Cast::toString($record['sourceTitle'] ?? '');
        }

        return self::absolutePaths($present);
    }

    /**
     * The files the record says left the library or its old name.
     *
     * @param array<array-key, mixed> $record
     * @return list<string>
     */
    public static function gonePaths(array $record): array
    {
        $gone = [Cast::toString(self::data($record)['sourcePath'] ?? '')];
        if (in_array(Cast::toString($record['eventType'] ?? ''), self::DELETED_EVENTS, true)) {
            $gone[] = Cast::toString($record['sourceTitle'] ?? '');
        }

        return self::absolutePaths($gone);
    }

    /**
     * @param array<array-key, mixed> $record
     * @return array<array-key, mixed>
     */
    private static function data(array $record): array
    {
        return is_array($record['data'] ?? null) ? $record['data'] : [];
    }

    /**
     * @param list<string> $paths
     * @return list<string> the paths that name a place on disk, as a release name never does
     */
    private static function absolutePaths(array $paths): array
    {
        return array_values(array_unique(array_filter(
            $paths,
            static fn(string $path): bool => preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $path) === 1,
        )));
    }
}
