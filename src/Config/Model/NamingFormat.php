<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * One of the naming formats on the File Naming page's Naming Formats section, each the twin of a
 * Sonarr or Radarr setting of the same name.
 *
 * Every format has two settings: its text, and its source, which is `automatic` while Tabularr
 * copies it from Sonarr or Radarr and `manual` once a person typed it. The episode and movie
 * formats name a file, and the folder formats name a series, season, or movie folder. Rename from
 * Template and Rename Title Folders from Template build names with them, and the version tag and
 * Long Name Handling find the parts of a file's name by its format. An episode has the format of the
 * type Sonarr gives its series, which {@see SonarrSeriesType::episodeFormat()} decides.
 *
 * {@see builtIn()} is the format a new install without Sonarr or Radarr starts from, which is its
 * setting's default. The Standard Episode Format and the Standard Movie Format start empty, because
 * the version tag and Long Name Handling read them and a format there would change where the tag
 * goes and what a long name loses, and Rename from Template uses {@see fallback()} while they are.
 * The built-in episode and movie formats are the layouts of trash-guides.info, which the four
 * built-in Template presets carry too, and the folder formats are that guide's Plex formats, so
 * each folder name holds an ID tag Plex reads.
 */
enum NamingFormat: string
{
    case StandardEpisode = 'standard_episode';
    case DailyEpisode = 'daily_episode';
    case AnimeEpisode = 'anime_episode';
    case SeriesFolder = 'series_folder';
    case SeasonFolder = 'season_folder';
    case StandardMovie = 'standard_movie';
    case MovieFolder = 'movie_folder';

    /**
     * The four layouts from trash-guides.info, copied verbatim.
     *
     * Standard, Daily and Anime are the Sonarr page's Episode Format tabs. Movie is the Radarr
     * page's Plex (IMDb) tab rather than its Standard tab, because Standard writes the edition as
     * `{{Edition Tags}}`, a pair of escaped braces this engine renders as the literal text. The
     * Plex form spells the same field `{edition-{Edition Tags}}`, which the engine resolves.
     *
     * `{[Custom Formats]}{[Quality Full]}` is two separately wrapped tokens on purpose. An install
     * with no Servarr-included custom formats drops the whole first wrap, where a shared
     * `[{Custom Formats} {Quality Full}]` bracket would keep it and leave the leading space inside:
     * `[ WEBDL-1080p]`.
     *
     * Retrieved 2026-09-19. The guide revises these, so a copy is dated rather than assumed current.
     */
    public const string TRASH_STANDARD = '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    public const string TRASH_DAILY = '{Series CleanTitleWithoutYear} {(Series Year)} - {Air-Date} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    public const string TRASH_ANIME = '{Series CleanTitleWithoutYear} {(Series Year)} - S{season:00}E{episode:00} - {absolute:000} - {Episode CleanTitle:90} {[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{MediaInfo AudioLanguages}{[MediaInfo VideoDynamicRangeType]}[{Mediainfo VideoCodec }{MediaInfo VideoBitDepth}bit]{-Release Group}';

    public const string TRASH_MOVIE = '{Movie CleanTitle} {(Release Year)} {imdb-{ImdbId}} - {edition-{Edition Tags}} {[MediaInfo 3D]}{[Custom Formats]}{[Quality Full]}{[Mediainfo AudioCodec}{ Mediainfo AudioChannels]}{[MediaInfo VideoDynamicRangeType]}{[Mediainfo VideoCodec]}{-Release Group}';

    /** The Plex series folder of trash-guides.info, with the TVDB ID tag Plex reads. */
    public const string TRASH_SERIES_FOLDER = '{Series TitleYear} {tvdb-{TvdbId}}';

    /** The season folder of trash-guides.info, which is Sonarr's own default too. */
    public const string TRASH_SEASON_FOLDER = 'Season {season:00}';

    /** The Plex (IMDb) movie folder of trash-guides.info, with the IMDb ID tag Plex reads. */
    public const string TRASH_MOVIE_FOLDER = '{Movie CleanTitle} ({Release Year}) {imdb-{ImdbId}}';

    /** The setting that holds the format's text. */
    public function key(): string
    {
        return match ($this) {
            self::StandardEpisode => 'library.sonarr_episode_filename_layout',
            self::DailyEpisode    => 'library.sonarr_daily_episode_format',
            self::AnimeEpisode    => 'library.sonarr_anime_episode_format',
            self::SeriesFolder    => 'library.sonarr_series_folder_format',
            self::SeasonFolder    => 'library.sonarr_season_folder_format',
            self::StandardMovie   => 'library.radarr_movie_filename_layout',
            self::MovieFolder     => 'library.radarr_movie_folder_format',
        };
    }

    /** The setting that says whether the format follows Sonarr or Radarr, `automatic`, or a person, `manual`. */
    public function sourceKey(): string
    {
        return match ($this) {
            self::StandardEpisode => 'library.sonarr_layout_source',
            self::StandardMovie   => 'library.radarr_layout_source',
            default               => $this->key() . '_source',
        };
    }

    /** The kind of title the format names, which says the media manager that has it: Sonarr for a series, Radarr for a movie. */
    public function kind(): MediaKind
    {
        return match ($this) {
            self::StandardMovie, self::MovieFolder => MediaKind::Movie,
            default                                => MediaKind::Series,
        };
    }

    /** The field of `GET /api/v3/config/naming` that answers the format. */
    public function apiField(): string
    {
        return match ($this) {
            self::StandardEpisode => 'standardEpisodeFormat',
            self::DailyEpisode    => 'dailyEpisodeFormat',
            self::AnimeEpisode    => 'animeEpisodeFormat',
            self::SeriesFolder    => 'seriesFolderFormat',
            self::SeasonFolder    => 'seasonFolderFormat',
            self::StandardMovie   => 'standardMovieFormat',
            self::MovieFolder     => 'movieFolderFormat',
        };
    }

    /** The format's name, which is the name of its setting in Sonarr or Radarr. */
    public function label(): string
    {
        return match ($this) {
            self::StandardEpisode => 'Standard Episode Format',
            self::DailyEpisode    => 'Daily Episode Format',
            self::AnimeEpisode    => 'Anime Episode Format',
            self::SeriesFolder    => 'Series Folder Format',
            self::SeasonFolder    => 'Season Folder Format',
            self::StandardMovie   => 'Standard Movie Format',
            self::MovieFolder     => 'Movie Folder Format',
        };
    }

    /** Whether the format names a folder rather than a file. */
    public function namesAFolder(): bool
    {
        return $this === self::SeriesFolder || $this === self::SeasonFolder || $this === self::MovieFolder;
    }

    /**
     * The format the setting starts with, which is its default: empty for the two Standard formats,
     * which the version tag and Long Name Handling read for a file without a media manager too,
     * and the built-in format for every other.
     */
    public function builtIn(): string
    {
        return match ($this) {
            self::StandardEpisode, self::StandardMovie => '',
            default                                    => $this->fallback(),
        };
    }

    /** The built-in format a rename uses while the setting is empty. */
    public function fallback(): string
    {
        return match ($this) {
            self::StandardEpisode => self::TRASH_STANDARD,
            self::DailyEpisode    => self::TRASH_DAILY,
            self::AnimeEpisode    => self::TRASH_ANIME,
            self::SeriesFolder    => self::TRASH_SERIES_FOLDER,
            self::SeasonFolder    => self::TRASH_SEASON_FOLDER,
            self::StandardMovie   => self::TRASH_MOVIE,
            self::MovieFolder     => self::TRASH_MOVIE_FOLDER,
        };
    }

    /**
     * The formats of one kind of title, in the order the page lists them.
     *
     * @return list<self>
     */
    public static function ofKind(MediaKind $kind): array
    {
        return array_values(array_filter(self::cases(), static fn(self $format): bool => $format->kind() === $kind));
    }
}
