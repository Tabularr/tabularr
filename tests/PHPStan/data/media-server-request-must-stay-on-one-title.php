<?php

declare(strict_types=1);

namespace Tests\PHPStan\data\MediaServerRequests;

/** Each form of a request that could reach beyond one title, and the requests that stay allowed. */
final class Requests
{
    public function forcedQueryString(string $key, string $path): string
    {
        return '/library/sections/' . $key . '/refresh?path=' . rawurlencode($path) . '&force=1';
    }

    /** @return array<string, string> */
    public function forcedQueryArray(): array
    {
        return ['force' => '1'];
    }

    public function forcedQueryBuilt(string $path): string
    {
        return http_build_query(['path' => $path, 'force' => 1]);
    }

    public function analyze(string $id): string
    {
        return '/library/metadata/' . $id . '/analyze';
    }

    public function everySection(): string
    {
        return '/library/sections/all/refresh';
    }

    public function forcedInAnotherSpelling(): string
    {
        return '?FORCE=true';
    }

    /** @return array<string, string> A metadata refresh of every series Sonarr holds. */
    public function servarrRefreshCommand(): array
    {
        return ['name' => 'RefreshSeries'];
    }

    /** @return array<string, mixed> The refresh command a Sonarr, Radarr, or Lidarr type holds, sent. */
    public function servarrRefreshCommandOfAType(object $meta, int $id): array
    {
        return ['name' => $meta->refreshCommand, 'movieId' => $id];
    }

    public function jellyfinReplaceAll(string $id): string
    {
        return '/Items/' . $id . '/Refresh?' . http_build_query(['MetadataRefreshMode' => 'FullRefresh', 'ReplaceAllMetadata' => 'true', 'ReplaceAllImages' => true]);
    }

    public function jellyfinEveryLibrary(): string
    {
        return '/Library/Refresh';
    }

    public function jellyfinScheduledTask(string $task): string
    {
        return '/ScheduledTasks/Running/' . $task;
    }

    /** @return array<string, mixed> Allowed: a rescan of one series, which reads only the disk. */
    public function servarrRescanOfOneTitle(int $id): array
    {
        return ['name' => 'RescanSeries', 'seriesId' => $id];
    }

    /** @return array<string, string> Allowed: the name of a refresh command read from the command queue. */
    public function servarrRefreshNameRead(): array
    {
        return ['refreshCommand' => 'RefreshMovie'];
    }

    /** Allowed: a refresh of one Jellyfin item that fills in what is missing and replaces nothing. */
    public function jellyfinOneItem(string $id): string
    {
        return '/Items/' . $id . '/Refresh?' . http_build_query(['MetadataRefreshMode' => 'FullRefresh', 'ReplaceAllMetadata' => 'false', 'ReplaceAllImages' => 'false']);
    }

    /** Allowed: the metadata refresh of one item by its rating key. */
    public function oneItem(string $ratingKey): string
    {
        return '/library/metadata/' . $ratingKey . '/refresh';
    }

    /** Allowed: a library scan of one folder, and of one section. */
    public function libraryScans(string $key, string $path): string
    {
        return '/library/sections/' . $key . '/refresh' . '?' . http_build_query(['path' => $path]);
    }
}
