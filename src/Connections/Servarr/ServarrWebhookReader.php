<?php

declare(strict_types=1);

namespace App\Connections\Servarr;

use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWebhookReader;

/**
 * Reads the current file paths in Servarr import, upgrade and rename payloads, and the files a
 * Sonarr or Radarr file delete payload reports missing from disk.
 */
final class ServarrWebhookReader implements MediaManagerWebhookReader
{
    /** The file delete events, which name a file the media manager no longer tracks. */
    private const array FILE_DELETE_EVENTS = ['episodefiledelete', 'moviefiledelete'];

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    /**
     * Reads the old paths a completed Sonarr or Radarr upgrade replaced, each with the id
     * Sonarr or Radarr gave the file it deleted, which names the same file in its own
     * mediamanager_files row once the rename that preceded the upgrade carried that row
     * forward.
     * @param array<string, mixed> $body
     * @return list<array{file: string, title: string, upgrade: string, id: string}>
     */
    public function upgrades(string $type, array $body): array
    {
        if (!in_array($type, ['sonarr', 'radarr'], true)
            || strtolower(Cast::toString($body['eventType'] ?? null)) !== 'download'
            || ($body['isUpgrade'] ?? false) !== true) {
            return [];
        }
        [$titleKey, $titleField, $fileKey] = $type === 'sonarr'
            ? ['series', 'path', 'episodeFile'] : ['movie', 'folderPath', 'movieFile'];
        $title = $body[$titleKey] ?? null;
        $file = $body[$fileKey] ?? null;
        $deleted = $body['deletedFiles'] ?? null;
        if (!is_array($title) || !is_array($file) || !is_array($deleted)) {
            return [];
        }
        $titlePath = Cast::toString($title[$titleField] ?? null);
        $currentPath = Cast::toString($file['path'] ?? null);
        if ($titlePath === '' || $currentPath === '') {
            return [];
        }
        $upgrades = [];
        foreach ($deleted as $old) {
            $path = is_array($old) ? Cast::toString($old['path'] ?? null) : '';
            if ($path !== '') {
                $deletedId = is_array($old) ? Cast::toString($old['id'] ?? null) : '';
                $upgrades[$path] = ['file' => $path, 'title' => $titlePath, 'upgrade' => $currentPath, 'id' => $deletedId];
            }
        }
        return array_values($upgrades);
    }

    /** Names the events a task trigger's webhook checks, the ones Setup checks itself without the rename event. */
    public function eventNames(string $type): array
    {
        $checked = ServarrWebhookSetup::CHECKED[$type] ?? ServarrWebhookSetup::CHECKED['sonarr'];
        unset($checked[ServarrWebhookSetup::RENAME]);

        return array_values($checked);
    }

    public function renameEventName(string $type): string
    {
        return (ServarrWebhookSetup::CHECKED[$type] ?? ServarrWebhookSetup::CHECKED['sonarr'])[ServarrWebhookSetup::RENAME];
    }

    public function missingFileEventName(string $type): string
    {
        return match ($type) {
            'sonarr' => 'On Episode File Delete',
            'radarr' => 'On Movie File Delete',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $body
     * @return list<string>
     */
    public function filePaths(string $type, array $body): array
    {
        $fileKeys = ['episodeFile', 'movieFile'];
        $listKeys = ['renamedEpisodeFiles', 'renamedMovieFiles'];
        $event = strtolower(Cast::toString($body['eventType'] ?? ''));
        if (in_array($event, self::FILE_DELETE_EVENTS, true)) {
            return [];
        }
        if ($type === 'lidarr') {
            if (!in_array($event, ['download', 'rename'], true)) {
                return [];
            }
            $fileKeys = [];
            $listKeys = $event === 'download' ? ['trackFiles'] : ['renamedTrackFiles'];
        }
        $paths = [];

        foreach ($fileKeys as $fileKey) {
            $file = $body[$fileKey] ?? null;
            if (is_array($file)) {
                $path = ltrim(Cast::toString($file['path'] ?? ''));
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }

        foreach ($listKeys as $listKey) {
            $list = $body[$listKey] ?? null;
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $path = ltrim(Cast::toString($entry['path'] ?? ''));
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Reads a file delete whose reason is `missingFromDisk`. Sonarr names the series folder in
     * `series.path` and Radarr the movie folder in `movie.folderPath`. Lidarr is not read.
     *
     * @param array<string, mixed> $body
     * @return list<array{file: string, title: string}>
     */
    public function missingFiles(string $type, array $body): array
    {
        [$event, $fileKey, $titleKey, $titleField] = match ($type) {
            'sonarr' => ['episodefiledelete', 'episodeFile', 'series', 'path'],
            'radarr' => ['moviefiledelete', 'movieFile', 'movie', 'folderPath'],
            default => ['', '', '', ''],
        };
        if ($event === ''
            || strtolower(Cast::toString($body['eventType'] ?? '')) !== $event
            || strtolower(Cast::toString($body['deleteReason'] ?? '')) !== 'missingfromdisk') {
            return [];
        }

        $file = $body[$fileKey] ?? null;
        $title = $body[$titleKey] ?? null;
        $filePath = is_array($file) ? ltrim(Cast::toString($file['path'] ?? '')) : '';
        $titlePath = is_array($title) ? ltrim(Cast::toString($title[$titleField] ?? '')) : '';

        return $filePath === '' || $titlePath === '' ? [] : [['file' => $filePath, 'title' => $titlePath]];
    }
}
