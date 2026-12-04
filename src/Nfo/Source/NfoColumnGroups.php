<?php

declare(strict_types=1);

namespace App\Nfo\Source;

/**
 * The single owner of the catalog's NFO column groups.
 *
 * The file group says what became of a video's or an album's NFO file, and the title, season, and episode
 * groups hold what the file that speaks for the title, the season, or the episode says. See
 * {@see NfoWinningRow}. It is a fold over compile-time constants, which the memoized catalogs consume.
 */
final class NfoColumnGroups
{
    public const string FILE = 'nfo_file';
    public const string TITLE = 'nfo_title';
    public const string VOLUME = 'nfo_volume';
    public const string ENTRY = 'nfo_entry';

    /** @var array<string, array{table: string, label: string, alias: string, grain: string}> */
    private const array GROUPS = [
        self::FILE   => ['table' => 'nfo_files',   'label' => 'NFO File',    'alias' => 'nfof', 'grain' => 'file'],
        self::TITLE  => ['table' => 'nfo_titles',  'label' => 'NFO Title',   'alias' => 'nfot', 'grain' => 'title'],
        self::VOLUME => ['table' => 'nfo_volumes', 'label' => 'NFO Season',  'alias' => 'nfov', 'grain' => 'volume'],
        self::ENTRY  => ['table' => 'nfo_entries', 'label' => 'NFO Episode', 'alias' => 'nfoe', 'grain' => 'entry'],
    ];

    /**
     * The field keys of each group. A field reads the column
     * {@see \App\MediaTable\Fields\MediaFieldColumns} names for the group's table.
     *
     * @var array<string, list<string>>
     */
    private const array COLUMNS = [
        self::FILE => ['state', 'file_name'],
        self::TITLE => [
            'title', 'original_title', 'english_title', 'local_title', 'title_sort', 'year', 'release_date', 'status',
            'duration', 'genres', 'studio', 'countries', 'tags', 'languages', 'collection', 'tagline', 'summary',
            'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'rating_metacritic',
            'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'id_conflict', 'episode_order', 'edition', 'release_source',
            'original_file_name', 'user_note', 'artist', 'album_type', 'record_label', 'styles',
            'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
        ],
        self::VOLUME => ['season_number', 'title', 'summary'],
        self::ENTRY => [
            'season_number', 'episode_number', 'display_season', 'display_episode', 'title', 'original_title',
            'release_date', 'duration', 'summary', 'rating_imdb', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id',
            'release_source', 'original_file_name', 'user_note',
        ],
    ];

    /**
     * The name of each state a file's column can hold. Locked stands beside another.
     *
     * @return array<string, string>
     */
    public static function stateLabels(): array
    {
        return [
            'read'           => 'Read',
            'written'        => 'Written by Tabularr',
            'numbers_differ' => 'Numbers Differ',
            'unreadable'     => 'Unreadable',
            'not_nfo'        => 'Not an NFO',
            'locked'         => 'Locked',
        ];
    }

    /** @return list<string> Every group key, in catalog order. */
    public static function groups(): array
    {
        return array_keys(self::GROUPS);
    }

    public static function isGroup(string $group): bool
    {
        return isset(self::GROUPS[$group]);
    }

    /** @return list<string> */
    public static function columnsFor(string $group): array
    {
        return self::COLUMNS[$group] ?? [];
    }

    public static function tableFor(string $group): string
    {
        return self::GROUPS[$group]['table'] ?? '';
    }

    /** The SQL alias of the group's row in the media table. */
    public static function alias(string $group): string
    {
        return self::GROUPS[$group]['alias'] ?? '';
    }

    /** The group heading both builders show. */
    public static function label(string $group): string
    {
        return self::GROUPS[$group]['label'] ?? '';
    }

    /** The grain, `file`, `title`, `volume`, or `entry`, whose header tag the group's takes. */
    public static function grain(string $group): string
    {
        return self::GROUPS[$group]['grain'] ?? '';
    }
}
