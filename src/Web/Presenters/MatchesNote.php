<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\SettingsDestination;

/**
 * A note on a card of the Metadata Matches overview, which says why the card counts less than it
 * could and where to change that. The overview's partial draws each as a small callout whose last
 * sentence links to the page named here.
 */
enum MatchesNote: string
{
    case MatchingOff = 'matching-off';
    case TmdbOff = 'tmdb-off';
    /** Episode Matching is off, because neither TMDB nor TVDB has a usable connection. */
    case EpisodesNeedTmdb = 'episodes-need-tmdb';
    case EpisodesWithoutServer = 'episodes-without-server';
    case NoServer = 'no-server';
    case ServerNotRead = 'server-not-read';
    case CompareNeedsBoth = 'compare-needs-both';

    /** The note's sentences before its link, with the setting and the areas they name marked. */
    public function matchesNoteHtml(): string
    {
        return match ($this) {
            self::MatchingOff => OptionName::html('Match Titles by Name') . ' is off, so a title gets its match only from Sonarr, Radarr, a media server, or its folder name.',
            self::TmdbOff => 'TMDB is turned off, so ' . OptionName::html(MatchesArea::Titles->label()) . ' lists only the matches on TVDB.',
            self::EpisodesNeedTmdb => OptionName::html(MatchesArea::Episodes->label()) . ' needs TMDB or TVDB, and both are turned off.',
            self::EpisodesWithoutServer => 'Without a media server, ' . OptionName::html(MatchesArea::Episodes->label()) . ' compares your files with the episode orders of TMDB and TVDB, and it cannot check which episode a media server shows for each file.',
            self::NoServer => 'No media server is connected.',
            self::ServerNotRead => 'A media server is connected, but Tabularr has not read its series yet. ' . OptionName::html(MatchesArea::Servers->label()) . ' counts the episodes it shows once its first sync ends.',
            self::CompareNeedsBoth => OptionName::html(MatchesArea::Compare->label()) . ' needs both TMDB and TVDB turned on.',
        };
    }

    /** The words of the note's link, or '' for a note with none. */
    public function linkText(): string
    {
        return match ($this) {
            self::MatchingOff => 'Turn it on in the Title Matching section of the Metadata page of Settings',
            self::TmdbOff => 'Turn on TMDB on the Connections page of Settings',
            self::EpisodesNeedTmdb => 'Turn on TMDB or TVDB on the Connections page of Settings',
            self::EpisodesWithoutServer, self::ServerNotRead => '',
            self::NoServer => 'Connect Plex, Jellyfin, or Emby on the Connections page of Settings',
            self::CompareNeedsBoth => 'Turn on TMDB and TVDB on the Connections page of Settings',
        };
    }

    /** The address the note's link opens, or '' for a note with none. */
    public function linkUrl(): string
    {
        return match ($this) {
            self::MatchingOff => AppLink::url(SettingsDestination::Metadata, setting: 'metadata.match_titles', section: 'title-matching'),
            self::TmdbOff, self::EpisodesNeedTmdb, self::NoServer, self::CompareNeedsBoth => AppLink::url(SettingsDestination::Connections),
            self::EpisodesWithoutServer, self::ServerNotRead => '',
        };
    }
}
