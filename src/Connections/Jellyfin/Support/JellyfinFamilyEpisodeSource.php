<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Support;

use App\Core\Utils\Cast;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The provider a Jellyfin or Emby library reads its episodes from, by the server's own answers: the
 * sources it has installed for an episode, and the ones the library uses, in their order. The first the
 * library uses that is installed is the one, because a library can go on naming a source whose plugin was
 * removed. {@see \App\MediaServer\EpisodeOrders\LibraryEpisodeProvider} says why the IDs on the episodes
 * do not tell it.
 */
final class JellyfinFamilyEpisodeSource
{
    /** The names both servers give the two sources in a library's options. */
    private const array SOURCES = [
        'TheMovieDb' => ExternalIdScheme::Tmdb,
        'TheTVDB'    => ExternalIdScheme::Tvdb,
    ];

    /**
     * @param array<array-key, mixed> $virtualFolder One library of `/Library/VirtualFolders`.
     * @param array<string, bool> $installed Each episode source the server has installed, in its order, and
     *     whether a library that chooses none uses it.
     */
    public static function of(array $virtualFolder, array $installed): ?ExternalIdScheme
    {
        $options = $virtualFolder['LibraryOptions'] ?? null;
        $types = is_array($options) && is_array($options['TypeOptions'] ?? null) ? $options['TypeOptions'] : [];
        $chosen = array_find($types, static fn(mixed $type): bool => is_array($type) && ($type['Type'] ?? '') === 'Episode');
        if (is_array($chosen)) {
            $enabled = self::names($chosen['MetadataFetchers'] ?? null);
            $ordered = array_values(array_intersect(self::names($chosen['MetadataFetcherOrder'] ?? null), $enabled));
            $sources = array_filter([...$ordered, ...array_diff($enabled, $ordered)], static fn(string $name): bool => isset($installed[$name]));
        } else {
            $sources = array_keys(array_filter($installed));
        }
        $first = array_find($sources, static fn(string $name): bool => isset(self::SOURCES[$name]));

        return $first === null ? null : self::SOURCES[$first];
    }

    /** @return list<string> */
    private static function names(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter(array_map(Cast::toString(...), $list), static fn(string $name): bool => $name !== '')) : [];
    }
}
