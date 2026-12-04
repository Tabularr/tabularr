<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

/**
 * Reads the episode order and metadata language Sonarr 5 answers on a series. Each answers
 * null on Sonarr 4 and on Radarr, which carry neither field.
 *
 * `seasonType` is the order's code, `official`, `dvd` or `alternate`, and `seasonTypes` lists
 * the orders TVDB offers as `{name, type, seasonNumbers, episodeCount}`. The code says little
 * on its own, so the name is read from the list: Haruhi's `alternate` order is "2009 Series".
 * See docs/MEDIA_MANAGERS.md "API versions".
 */
final class SonarrSeriesFields
{
    /** @param array<string, mixed> $apiItem */
    public static function episodeOrder(array $apiItem): ?string
    {
        return self::text($apiItem['seasonType'] ?? null);
    }

    /**
     * The name TVDB gives the series' episode order, or null when `seasonTypes` does not list
     * it. Sonarr 5 fills the list on its first refresh of a series.
     *
     * @param array<string, mixed> $apiItem
     */
    public static function episodeOrderName(array $apiItem): ?string
    {
        $order = self::episodeOrder($apiItem);
        $orders = $apiItem['seasonTypes'] ?? null;
        if ($order === null || !is_array($orders)) {
            return null;
        }
        foreach ($orders as $entry) {
            if (is_array($entry) && self::text($entry['type'] ?? null) === $order) {
                return self::text($entry['name'] ?? null);
            }
        }

        return null;
    }

    /**
     * The name of the language Sonarr fetches the series' titles and overviews in.
     *
     * @param array<string, mixed> $apiItem
     */
    public static function metadataLanguage(array $apiItem): ?string
    {
        $language = $apiItem['language'] ?? null;

        return self::text(is_array($language) ? ($language['name'] ?? null) : null);
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}
