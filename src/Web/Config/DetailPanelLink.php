<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * The external sites the detail panel links a title to, in the order the panel draws them.
 *
 * TVDB, TMDB and IMDb are chips of their own on the band, and every site is a row in the
 * sheet's Links pane. A site with no id of its own, such as Trakt or MDBList, builds its URL
 * from the ids the title does carry, the way Sonarr and Radarr build their Links menus, and
 * says which one it used.
 *
 * Each site's logo is a {@see \App\Web\Presenters\Logo} key, which the Links pane draws. The
 * band names a site in text, since a logo at its size does not read.
 */
enum DetailPanelLink: string
{
    case Tvdb = 'tvdb';
    case Tmdb = 'tmdb';
    case Imdb = 'imdb';
    case TvMaze = 'tvmaze';
    case Trakt = 'trakt';
    case MdbList = 'mdblist';
    case Letterboxd = 'letterboxd';

    /** MusicBrainz links come from the album's own ids rather than from this list, with this logo. */
    public const string MUSICBRAINZ_LOGO = 'musicbrainz';

    /** Each MusicBrainz entity an album or a track links to, and its path on the site. */
    public const array MUSICBRAINZ_PATHS = [
        'artist' => 'artist',
        'release_group' => 'release-group',
        'release' => 'release',
        'recording' => 'recording',
        'work' => 'work',
        'track' => 'track',
    ];

    public function label(): string
    {
        return match ($this) {
            self::Tvdb => 'TVDB',
            self::Tmdb => 'TMDB',
            self::Imdb => 'IMDb',
            self::TvMaze => 'TVmaze',
            self::Trakt => 'Trakt',
            self::MdbList => 'MDBList',
            self::Letterboxd => 'Letterboxd',
        };
    }

    /** The site's logo key, which the Links pane draws. */
    public function logo(): string
    {
        return $this->value;
    }

    /** Whether the link sits inside the Links chip rather than in a chip of its own. */
    public function inLinksChip(): bool
    {
        return !in_array($this, [self::Tvdb, self::Tmdb, self::Imdb], true);
    }

    /**
     * The id this link shows beside its name, or '' for a site that has no id of its own.
     *
     * @param array<string, string> $ids external ids keyed by column, such as `tvdb_id`
     */
    public function shownId(array $ids): string
    {
        return match ($this) {
            self::Tvdb => self::id($ids, 'tvdb_id'),
            self::Tmdb => self::id($ids, 'tmdb_id'),
            self::Imdb => self::id($ids, 'imdb_id'),
            self::TvMaze => self::id($ids, 'tvmaze_id'),
            self::Trakt, self::MdbList, self::Letterboxd => '',
        };
    }

    /**
     * The page for this title on this site, or '' when the title lacks the id the site
     * needs. A movie and a series reach different pages on TVDB, TMDB, Trakt and MDBList.
     *
     * @param array<string, string> $ids external ids keyed by column, such as `tvdb_id`
     */
    public function url(array $ids, bool $isMovie): string
    {
        $tvdb = rawurlencode(self::id($ids, 'tvdb_id'));
        $tmdb = rawurlencode(self::id($ids, 'tmdb_id'));
        $imdb = rawurlencode(self::id($ids, 'imdb_id'));
        $tvmaze = rawurlencode(self::id($ids, 'tvmaze_id'));
        $type = $isMovie ? 'movie' : 'show';

        return match ($this) {
            self::Tvdb => $tvdb === '' ? '' : 'https://thetvdb.com/dereferrer/' . ($isMovie ? 'movie' : 'series') . '/' . $tvdb,
            self::Tmdb => $tmdb === '' ? '' : 'https://www.themoviedb.org/' . ($isMovie ? 'movie' : 'tv') . '/' . $tmdb,
            self::Imdb => $imdb === '' ? '' : 'https://www.imdb.com/title/' . $imdb . '/',
            self::TvMaze => $tvmaze === '' || $isMovie ? '' : 'https://www.tvmaze.com/shows/' . $tvmaze,
            self::Trakt => match (true) {
                !$isMovie && $tvdb !== '' => 'https://trakt.tv/search/tvdb/' . $tvdb . '?id_type=show',
                $imdb !== '' => 'https://trakt.tv/search/imdb/' . $imdb . '?id_type=' . $type,
                $tmdb !== '' => 'https://trakt.tv/search/tmdb/' . $tmdb . '?id_type=' . $type,
                default => '',
            },
            self::MdbList => $imdb === '' ? '' : 'https://mdblist.com/' . $type . '/' . $imdb,
            self::Letterboxd => $tmdb === '' || !$isMovie ? '' : 'https://letterboxd.com/tmdb/' . $tmdb,
        };
    }

    /**
     * The id a site with none of its own was found by, such as `IMDb`, or '' for a site that
     * has its own. It follows the order {@see url()} tries the ids in.
     *
     * @param array<string, string> $ids external ids keyed by column, such as `tvdb_id`
     */
    public function foundBy(array $ids, bool $isMovie): string
    {
        return match ($this) {
            self::Trakt => match (true) {
                !$isMovie && self::id($ids, 'tvdb_id') !== '' => self::Tvdb->label(),
                self::id($ids, 'imdb_id') !== '' => self::Imdb->label(),
                self::id($ids, 'tmdb_id') !== '' => self::Tmdb->label(),
                default => '',
            },
            self::MdbList => self::Imdb->label(),
            self::Letterboxd => self::Tmdb->label(),
            default => '',
        };
    }

    /**
     * The MusicBrainz page of an entity, such as `https://musicbrainz.org/release/<mbid>`, or ''
     * when the id is empty or the entity has no page. A track's page is the release with that
     * track picked out.
     */
    public static function musicBrainzUrl(string $entity, string $id): string
    {
        $id = trim($id);
        $path = self::MUSICBRAINZ_PATHS[$entity] ?? '';

        return $id === '' || $path === '' ? '' : 'https://musicbrainz.org/' . $path . '/' . rawurlencode($id);
    }

    /**
     * Every link this title can reach, in panel order, skipping a site the title lacks the
     * id for.
     *
     * @param array<string, string> $ids external ids keyed by column, such as `tvdb_id`
     * @return list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, logo: string, found_by: string}>
     */
    public static function linksFor(array $ids, bool $isMovie): array
    {
        $links = [];
        foreach (self::cases() as $link) {
            $url = $link->url($ids, $isMovie);
            if ($url === '') {
                continue;
            }
            $links[] = [
                'key'           => $link->value,
                'label'         => $link->label(),
                'id'            => $link->shownId($ids),
                'url'           => $url,
                'in_links_chip' => $link->inLinksChip(),
                'logo'          => $link->logo(),
                'found_by'      => $link->foundBy($ids, $isMovie),
            ];
        }

        return $links;
    }

    /**
     * A trimmed id, with a 0 treated as absent because Sonarr answers 0 for a missing id.
     *
     * @param array<string, string> $ids
     */
    private static function id(array $ids, string $column): string
    {
        $value = trim($ids[$column] ?? '');

        return $value === '0' ? '' : $value;
    }
}
