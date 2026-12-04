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

    /** The phrase the detail panel shows after the order's name. */
    public function label(): string
    {
        return match ($this) {
            self::User         => 'chosen for this series',
            self::MediaManager => 'from the media manager',
            self::MediaServer  => 'from the media server',
            self::NfoFile      => 'from the NFO file',
            self::Library      => 'from the library path',
            self::Default      => 'the default',
        };
    }
}
