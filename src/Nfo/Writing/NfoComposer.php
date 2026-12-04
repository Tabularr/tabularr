<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Utils\CountryNames;
use App\Library\Merge\PickedRow;
use App\Nfo\Reading\NfoElement;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoRoot;

/**
 * Turns a title's values into the fields of its NFO files, in the order Kodi's templates have them.
 *
 * Only tags Plex, Jellyfin, Emby, or Kodi reads are written, and an id never names a kind it is not of.
 */
final class NfoComposer
{
    private const int SECONDS_PER_MINUTE = 60;

    /** The order the kinds of id stand in, where nothing else says which goes first. */
    private const array ID_FIELDS = ['tvdb' => 'tvdb_id', 'tmdb' => 'tmdb_id', 'imdb' => 'imdb_id', 'tvmaze' => 'tvmaze_id'];

    private const array MOVIE_IDS_FIRST = ['tmdb', 'imdb', 'tvdb', 'tvmaze'];

    /** Each rating's site as Kodi names it, and the top of its scale. */
    private const array RATINGS = [
        'rating_imdb'        => 'imdb 10',
        'rating_tmdb'        => 'themoviedb 10',
        'rating_rt_critic'   => 'tomatometerallcritics 100',
        'rating_rt_audience' => 'tomatometerallaudience 100',
        'rating_metacritic'  => 'metacritic 100',
    ];

    private const array STATUSES = ['continuing' => 'Continuing', 'ended' => 'Ended', 'upcoming' => 'Upcoming'];

    /** @var array<string, NfoField> */
    private array $fields = [];

    private function __construct(private readonly NfoSheet $sheet) {}

    /** @return array<string, NfoField> the fields of `tvshow.nfo` or of a movie's file, by name */
    public static function title(NfoSheet $sheet, NfoRoot $root): array
    {
        $composer = new self($sheet);
        $row = $sheet->picked->title;
        $composer->text('title', $row, 'title');
        $composer->text('originaltitle', $row, 'original_title');
        foreach (self::RATINGS as $field => $scale) {
            $composer->rating($row, $field, ...explode(' ', $scale));
        }
        $composer->plot($row);
        $composer->text('tagline', $row, 'tagline');
        $minutes = (int) round(($row->number('duration') ?? 0.0) / self::SECONDS_PER_MINUTE);
        $composer->add('runtime', $minutes > 0 ? (string) $minutes : '', $row->source('duration'));
        $composer->text('mpaa', $row, 'certification');
        foreach ($root === NfoRoot::Movie ? self::MOVIE_IDS_FIRST : array_keys(self::ID_FIELDS) as $kind) {
            $composer->id($kind, $row->text(self::ID_FIELDS[$kind]), $row->source(self::ID_FIELDS[$kind]));
        }
        $composer->texts('genre', $row, 'genres_json');
        $composer->countries($row);
        if ($root === NfoRoot::Movie && $row->text('collection') !== '') {
            $composer->put('set', [NfoXml::element('set', children: [NfoXml::element('name', $row->text('collection'))])], $row->source('collection'));
        }
        $composer->credits('writer', 'credits');
        $composer->credits('director', 'director');
        $composer->credits('producer', 'producer');
        $composer->date('premiered', $row);
        $composer->text('year', $row, 'release_year');
        if ($root === NfoRoot::Show) {
            $composer->add('status', self::STATUSES[$row->text('status')] ?? '', $row->source('status'));
            $composer->seasons();
        }
        $composer->text('studio', $row, 'studio');
        $composer->actors();
        $composer->titlePosters($root);

        return $composer->fields;
    }

    /** @return array<string, NfoField> the fields of one episode, by name */
    public static function episode(NfoSheet $sheet, int $entryId, int $season, int $episode): array
    {
        $composer = new self($sheet);
        $row = $sheet->picked->entries[$entryId] ?? new PickedRow([], []);
        $composer->text('title', $row, 'name');
        $composer->add('season', (string) $season, '');
        $composer->add('episode', (string) $episode, '');
        $composer->plot($row);
        $minutes = (int) round(($row->number('duration') ?? 0.0) / self::SECONDS_PER_MINUTE);
        $composer->add('runtime', $minutes > 0 ? (string) $minutes : '', $row->source('duration'));
        foreach (array_keys(self::ID_FIELDS) as $kind) {
            $held = $sheet->entryIds[$entryId][$kind] ?? null;
            $composer->id($kind, $held['id'] ?? '', $held['source'] ?? '');
        }
        $crew = $sheet->crews[$entryId] ?? null;
        $composer->names('credits', $crew['writers'] ?? [], $crew['source'] ?? '');
        $composer->names('director', $crew['directors'] ?? [], $crew['source'] ?? '');
        $composer->date('aired', $row);
        $still = $sheet->posters->entries[$entryId] ?? null;
        if ($still !== null) {
            $composer->put('thumb', [NfoXml::element('thumb', $still['address'])], $still['source']);
        }

        return $composer->fields;
    }

    /** The title's poster, and in `tvshow.nfo` each season's, as Kodi names them. */
    private function titlePosters(NfoRoot $root): void
    {
        $posters = $this->sheet->posters;
        $elements = [];
        if ($posters->title !== null) {
            $elements[] = NfoXml::element('thumb', $posters->title['address'], ['aspect' => 'poster']);
        }
        $seasons = $root === NfoRoot::Show ? $posters->seasons : [];
        ksort($seasons);
        foreach ($seasons as $number => $poster) {
            $elements[] = NfoXml::element('thumb', $poster['address'], ['aspect' => 'poster', 'type' => 'season', 'season' => (string) $number]);
        }
        $this->put('thumb', $elements, $posters->title['source'] ?? ($seasons === [] ? '' : array_values($seasons)[0]['source']));
    }

    /**
     * The fields of an `album.nfo`, by name, in the tags Kodi writes and the ones Jellyfin reads where
     * they differ: `label` for Kodi and `studio` for Jellyfin, and the artist's ID in Kodi's credit and
     * as `musicbrainzartistid`. Jellyfin takes the plot from `review`.
     *
     * @return array<string, NfoField>
     */
    public static function album(NfoSheet $sheet): array
    {
        $composer = new self($sheet);
        $row = $sheet->picked->title;
        // The tags are those of the album's first track, whose album may name its disc.
        $title = $row->source('title') === MetadataSource::MEDIAINFO ? NfoTargets::withoutDisc($row->text('title')) : $row->text('title');
        $composer->add('title', $title, $row->source('title'));
        $composer->albumArtists($row);
        $composer->texts('genre', $row, 'genres_json');
        $composer->text('type', $row, 'release_kind');
        $composer->add('review', $sheet->plot($row), $row->source('summary_id'));
        $composer->date('releasedate', $row);
        $composer->text('year', $row, 'release_year');
        $composer->text('label', $row, 'studio');
        $composer->text('studio', $row, 'studio');
        $composer->musicBrainzId('musicbrainzalbumid', $row, 'musicbrainz_release_id');
        $composer->musicBrainzId('musicbrainzreleasegroupid', $row, 'musicbrainz_release_group_id');

        return $composer->fields;
    }

    /** The root of a title's own file, or null for a kind that has none. */
    public static function rootOf(string $titleKind): ?NfoRoot
    {
        return match (MediaKind::fromTitleKind($titleKind)) {
            MediaKind::Movie  => NfoRoot::Movie,
            MediaKind::Series => NfoRoot::Show,
            MediaKind::Music  => NfoRoot::Album,
            default           => null,
        };
    }

    /**
     * Kodi's credit of each artist, which the merge joins with ` / ` as tags do. The ID is the one
     * artist's alone, because the reader gives several artists none.
     */
    private function albumArtists(PickedRow $row): void
    {
        $names = array_values(array_filter(array_map(trim(...), explode(' / ', $row->text('artist'))), static fn(string $name): bool => $name !== ''));
        $id = count($names) === 1 ? self::musicBrainz($row->text('musicbrainz_artist_id')) : '';
        $credits = array_map(static fn(string $name): NfoElement => NfoXml::element('albumArtistCredits', children: [
            NfoXml::element('artist', $name),
            ...($id === '' ? [] : [NfoXml::element('musicBrainzArtistID', $id)]),
        ]), array_slice($names, 0, NfoLimits::LIST_ENTRIES));
        $this->put('albumArtistCredits', $credits, $row->source('artist'));
        if ($id !== '') {
            $this->put('musicbrainzartistid', [NfoXml::element('musicbrainzartistid', $id)], $row->source('musicbrainz_artist_id'));
        }
    }

    private function musicBrainzId(string $tag, PickedRow $row, string $field): void
    {
        $this->add($tag, self::musicBrainz($row->text($field)), $row->source($field));
    }

    /** A MusicBrainz ID in lower case, or '' for a value that is no single one. */
    private static function musicBrainz(string $id): string
    {
        $id = strtolower(trim($id));

        return preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $id) === 1 ? $id : '';
    }

    private function text(string $name, PickedRow $row, string $field): void
    {
        $this->add($name, $row->text($field), $row->source($field));
    }

    /** A day, which is all these tags hold. Jellyfin and Emby give a time with it. */
    private function date(string $name, PickedRow $row): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?!\d)/', $row->text('release_date'), $day) === 1) {
            $this->add($name, $day[0], $row->source('release_date'));
        }
    }

    private function plot(PickedRow $row): void
    {
        $this->add('plot', $this->sheet->plot($row), $row->source('summary_id'));
    }

    private function add(string $name, string $text, string $source): void
    {
        $text = trim($text);
        if ($text !== '') {
            $this->put($name, [NfoXml::element($name, $text)], $source);
        }
    }

    /** @param list<NfoElement> $elements */
    private function put(string $name, array $elements, string $source): void
    {
        if ($elements !== []) {
            $this->fields[$name] = new NfoField($name, $elements, $source);
        }
    }

    private function rating(PickedRow $row, string $field, string $site, string $max): void
    {
        $value = $row->number($field);
        if ($value !== null && $value > 0) {
            $shown = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
            $default = array_any(array_keys($this->fields), static fn(string $name): bool => str_starts_with($name, 'rating:')) ? [] : ['default' => 'true'];
            $this->put('rating:' . $site, [NfoXml::element('rating', attributes: ['name' => $site, 'max' => $max] + $default, children: [NfoXml::element('value', $shown)])], $row->source($field));
        }
    }

    private function id(string $kind, string $id, string $source): void
    {
        if ($id !== '' && $id !== '0') {
            $this->put('uniqueid:' . $kind, [NfoXml::element('uniqueid', $id, ['type' => $kind])], $source);
        }
    }

    private function texts(string $name, PickedRow $row, string $field): void
    {
        $this->put($name, array_map(static fn(string $text): NfoElement => NfoXml::element($name, $text), array_slice($row->texts($field), 0, NfoLimits::LIST_ENTRIES)), $row->source($field));
    }

    private function countries(PickedRow $row): void
    {
        $names = array_map(static fn(string $code): string => CountryNames::name($code) ?? $code, $row->texts('countries_json'));
        $this->put('country', array_map(static fn(string $name): NfoElement => NfoXml::element('country', $name), $names), $row->source('countries_json'));
    }

    /** @param list<string> $names */
    private function names(string $tag, array $names, string $source): void
    {
        $this->put($tag, array_map(static fn(string $name): NfoElement => NfoXml::element($tag, $name), $names), $source);
    }

    private function credits(string $role, string $tag): void
    {
        $held = array_values(array_filter($this->sheet->credits, static fn(array $credit): bool => $credit['role'] === $role));
        $this->names($tag, array_values(array_unique(array_column($held, 'name'))), $held[0]['source'] ?? '');
    }

    private function actors(): void
    {
        $actors = [];
        $source = '';
        foreach ($this->sheet->credits as $credit) {
            if ($credit['role'] !== 'actor' || count($actors) === NfoLimits::PEOPLE) {
                continue;
            }
            $source = $source === '' ? $credit['source'] : $source;
            $children = [NfoXml::element('name', $credit['name'])];
            if ($credit['character'] !== '') {
                $children[] = NfoXml::element('role', $credit['character']);
            }
            $children[] = NfoXml::element('order', (string) count($actors));
            $actors[] = NfoXml::element('actor', children: $children);
        }
        $this->put('actor', $actors, $source);
    }

    /** The seasons' names and plots, without a name that only counts them. */
    private function seasons(): void
    {
        $volumes = $this->sheet->picked->volumes;
        ksort($volumes);
        foreach (['namedseason', 'seasonplot'] as $tag) {
            foreach ($volumes as $number => $row) {
                $isName = $tag === 'namedseason';
                $text = $isName ? $row->text('name') : $this->sheet->plot($row);
                if ($text === '' || ($isName && preg_match('/^(?:season|series|staffel|saison|temporada|stagione)\s*0*\d+$|^specials?$/iu', $text) === 1)) {
                    continue;
                }
                $this->put($tag . ':' . $number, [NfoXml::element($tag, $text, ['number' => (string) $number])], $row->source($isName ? 'name' : 'summary_id'));
            }
        }
    }
}
