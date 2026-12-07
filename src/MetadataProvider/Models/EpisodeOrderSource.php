<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * The step of the episode order chain that answered for a title, first answer wins. See
 * docs/METADATA_PROVIDERS.md "Episode orders".
 */
enum EpisodeOrderSource: string
{
    /** The order a person chose for the title in the detail panel. */
    case User = 'user';
    /** The media manager's order, because Sonarr names the files on disk in it. */
    case MediaManager = 'media_manager';
    /** The order a media server sets for the show itself, not its library default. */
    case MediaServer = 'media_server';
    /** The active group of the title's NFO file, which says what its files are numbered in. */
    case NfoFile = 'nfo_file';
    /** The order chosen for the title's library path. */
    case Library = 'library';
    /** Aired, when no step answers. */
    case Default = 'default';

    /**
     * The words that follow the order's name in parentheses, as in "Tabularr numbers this series
     * by TMDB Aired (matches Sonarr)." A media manager, a media server, or an NFO file that named only a kind of order,
     * such as Sonarr's series type, says "matches", because the provider's order was chosen to
     * match that kind, and only a source that named the provider's order itself by its id, as a
     * media server names a TMDB episode group, says "from".
     *
     * @param bool $namedTheOrder Whether the source named the provider's order by its id.
     * @param string $managedBy The name of the media manager, such as Sonarr, or '' when it is not known.
     * @param string $servedBy The name of the media server, such as Plex, or '' when it is not known.
     */
    public function tag(bool $namedTheOrder = false, string $managedBy = '', string $servedBy = ''): string
    {
        $word = $namedTheOrder ? 'from ' : 'matches ';

        return match ($this) {
            self::User         => 'your choice',
            self::MediaManager => $word . ($managedBy !== '' ? $managedBy : 'the media manager'),
            self::MediaServer  => $word . ($servedBy !== '' ? $servedBy : 'the media server'),
            self::NfoFile      => 'matches the NFO file',
            self::Library      => "the library's default",
            self::Default      => 'the default',
        };
    }

    /**
     * Whether a stored `episode_order_request` names the provider's order by its id, as
     * {@see ResolvedEpisodeOrder::requestKey()} writes it, and the episodes were fetched in that
     * order rather than in the one the rest of the chain resolves when the provider lacks it.
     */
    public static function requestNamesTheOrder(string $request, bool $fellBack): bool
    {
        return !$fellBack && str_starts_with($request, 'id:') && $request !== 'id:';
    }
}
