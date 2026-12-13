<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\Support;

use App\Connections\Plex\Support\PlexItemMapper;
use App\Library\Models\ArtworkFlags;
use PHPUnit\Framework\TestCase;

/**
 * Every field the two Plex title mappers emit, pinned by value.
 *
 * `PlexItemMapper::titleData()` (movie/show) and `albumTitleData()` (album) build the
 * `mediaserver_titles` row for Plex, and they are the only place a Plex listing becomes
 * a column. Downstream nothing re-derives them: the merge reads the row, the detail panel
 * reads the row, and a field that stops being mapped becomes a column that is simply
 * always null. Indistinguishable from "Plex does not have that for this title".
 *
 * This is the Plex half of what
 * {@see \Tests\Unit\Connections\Servarr\Services\ServarrSyncServiceTest::testEveryColumnTheSonarrRadarrMappersEmitIsPinnedByValue}
 * does for Sonarr/Radarr, and it did not exist: the one mapper test beside it asserts
 * `artwork_flags` and nothing else, so all 33 field mutants of the two mappers escaped.
 * Every `?? ''` default, every `!== ''` ternary, and every `=>` that `ArrayItem` turns
 * into a `>` comparison, renaming the key to a numeric one.
 *
 * Two cases per mapper, and both are needed. A fully-populated item catches a field that
 * stops being read; an empty one catches a field whose "absent" answer degrades to `0`,
 * `''` or `false` instead of `null`. The difference between a column that says "Plex has
 * no tagline for this" and one that says "the tagline is empty", which the precedence
 * merge treats very differently.
 */
final class PlexTitleMapperFieldsTest extends TestCase
{
    /** A movie listing with every attribute the mapper reads populated distinctly. */
    public function testTheMovieMapperCarriesEveryListingFieldToItsOwnColumn(): void
    {
        $row = $this->mapTitle([
            'ratingKey'               => 1234,
            'guid'                    => 'plex://movie/5d776b59ad5437001f79c369',
            'slug'                    => 'the-thing-1982',
            'type'                    => 'movie',
            'title'                   => 'The Thing',
            'titleSort'               => 'Thing, The',
            'originalTitle'           => 'La Cosa',
            'studio'                  => 'Universal Pictures',
            'contentRating'           => 'R',
            'year'                    => 1982,
            'originallyAvailableAt'   => '1982-06-25',
            'summary'                 => 'A crew in Antarctica.',
            'tagline'                 => 'Man is the warmest place to hide.',
            'rating'                  => 8.2,
            'audienceRating'          => 9.1,
            'leafCount'               => 12,
            'childCount'              => 3,
            'primaryExtraKey'         => '/library/metadata/1234/extras/1',
            'addedAt'                 => 1_600_000_000,
            'updatedAt'               => 1_700_000_000,
            'Genre'                   => [['tag' => 'Horror'], ['tag' => 'Sci-Fi']],
            'Label'                   => [['tag' => 'Favorites']],
            'Collection'              => [['tag' => 'Carpenter']],
        ]);

        self::assertSame('1234', $row['remote_id'], 'remote_id is stored as TEXT.');
        self::assertSame('plex://movie/5d776b59ad5437001f79c369', $row['guid']);
        self::assertSame('the-thing-1982', $row['slug']);
        self::assertSame('7', $row['remote_library_id'], 'remote_library_id comes from the section context.');
        self::assertSame('movie', $row['library_type']);
        self::assertSame('The Thing', $row['title']);
        self::assertSame('Thing, The', $row['title_sort']);
        self::assertSame('La Cosa', $row['original_title']);
        self::assertSame('Universal Pictures', $row['studio']);
        self::assertSame('R', $row['content_rating']);
        self::assertSame(1982, $row['year']);
        self::assertSame('1982-06-25', $row['originally_available_at']);
        self::assertSame('A crew in Antarctica.', $row['summary']);
        self::assertSame('Man is the warmest place to hide.', $row['tagline']);
        self::assertSame(8.2, $row['rating_critic']);
        self::assertSame(9.1, $row['rating_audience']);
        self::assertSame(12, $row['leaf_count']);
        self::assertSame(3, $row['child_count']);
        self::assertTrue($row['has_trailer'], 'primaryExtraKey present means a trailer is known.');
        self::assertSame(['Horror', 'Sci-Fi'], $row['genres']);
        self::assertSame(['Favorites'], $row['labels']);
        self::assertSame(['Carpenter'], $row['collections']);
        self::assertNotNull($row['remote_added_at']);
        self::assertNotNull($row['remote_updated_at']);
        self::assertNotSame(
            $row['remote_added_at'],
            $row['remote_updated_at'],
            'addedAt and updatedAt are separate attributes and must not share one source.',
        );
    }

    /**
     * An empty listing maps to nulls, not to zeroes, blanks or `false`.
     *
     * Every one of these columns is nullable on purpose. `remote_id` is the exception and
     * says so: it is the row's identity and stays a string.
     */
    public function testAnEmptyMovieListingMapsToNullsRatherThanZeroesOrBlanks(): void
    {
        $row = $this->mapTitle([]);

        foreach ([
            'guid', 'slug', 'library_type', 'title', 'title_sort', 'original_title',
            'studio', 'content_rating', 'year', 'originally_available_at', 'summary',
            'tagline', 'rating_critic', 'rating_audience', 'leaf_count', 'child_count',
            'has_trailer', 'remote_added_at', 'remote_updated_at',
        ] as $column) {
            self::assertNull($row[$column], "{$column} must be null when Plex sent nothing.");
        }

        self::assertSame('0', $row['remote_id']);
        self::assertSame([], $row['genres']);
        self::assertSame([], $row['labels']);
        self::assertSame([], $row['collections']);
    }

    /** An album's labels are its row's labels, as a movie's are, so a label set in Plex reaches the album here. */
    public function testAnAlbumsLabelsAreItsRowsLabels(): void
    {
        $row = $this->mapMusicTitle(['ratingKey' => 9, 'type' => 'album', 'Label' => [['tag' => 'Road Trip'], ['tag' => 'Vinyl'], ['tag' => 'Road Trip']]], []);

        self::assertSame(['Road Trip', 'Vinyl'], $row['labels']);
    }

    /**
     * A present-but-empty string is "absent", not an empty value.
     *
     * Plex sends `""` for attributes it has no answer for as readily as it omits them, so
     * the `!== ''` half of each ternary is the half that does the work in practice. With
     * the arms swapped, a real title maps to null and an absent one maps to `''`.
     */
    public function testAnEmptyStringAttributeIsTreatedAsAbsent(): void
    {
        $row = $this->mapTitle([
            'ratingKey' => 5,
            'guid'      => '',
            'slug'      => '',
            'type'      => '',
            'title'     => '',
            'titleSort' => '',
            'studio'    => '',
            'summary'   => '',
            'tagline'   => '',
        ]);

        foreach (['guid', 'slug', 'library_type', 'title', 'title_sort', 'studio', 'summary', 'tagline'] as $column) {
            self::assertNull($row[$column], "An empty {$column} must map to null, not to ''.");
        }
    }

    /** A listing with no `primaryExtraKey` says "unknown", not "no trailer". */
    public function testAMissingTrailerKeyIsUnknownRatherThanFalse(): void
    {
        self::assertNull($this->mapTitle(['ratingKey' => 5])['has_trailer']);
        self::assertTrue($this->mapTitle(['ratingKey' => 5, 'primaryExtraKey' => '/x'])['has_trailer']);
    }

    /**
     * The album mapper carries what an album has, and hard-nulls what it cannot have.
     *
     * The nulls matter as much as the values: an album listing has no tmdb/tvdb/imdb
     * id, no critic or audience rating and no Label/Collection arrays, and the mapper
     * says so explicitly rather than leaving the keys out. So the satellite write has
     * one shape for every service.
     */
    public function testTheAlbumMapperCarriesAlbumFieldsAndHardNullsTheRest(): void
    {
        $row = $this->mapMusicTitle([
            'ratingKey'             => 4321,
            'guid'                  => 'plex://album/5d07',
            'type'                  => 'album',
            'title'                 => 'Kid A',
            'titleSort'             => 'Kid A',
            'studio'                => 'Parlophone',
            'year'                  => 2000,
            'originallyAvailableAt' => '2000-10-02',
            'summary'               => 'The fourth album.',
            'leafCount'             => 10,
        ], ['Alternative', 'Electronic']);

        self::assertSame('4321', $row['remote_id']);
        self::assertSame('plex://album/5d07', $row['guid']);
        self::assertSame('7', $row['remote_library_id']);
        self::assertSame('album', $row['library_type']);
        self::assertSame('Kid A', $row['title']);
        self::assertSame('Kid A', $row['title_sort']);
        self::assertSame('Parlophone', $row['studio']);
        self::assertSame(2000, $row['year']);
        self::assertSame('2000-10-02', $row['originally_available_at']);
        self::assertSame('The fourth album.', $row['summary']);
        self::assertSame(10, $row['leaf_count']);

        // Genres come from the artist level, because album listings omit Genre[].
        self::assertSame(['Alternative', 'Electronic'], $row['genres']);

        foreach ([
            'slug', 'tmdb_id', 'tvdb_id', 'imdb_id', 'original_title', 'content_rating',
            'tagline', 'rating_critic', 'rating_audience', 'rating_imdb', 'rating_tmdb',
            'rating_rt_critic', 'rating_rt_audience', 'child_count', 'has_trailer',
        ] as $column) {
            self::assertNull($row[$column], "{$column} is not something an album listing carries.");
        }

        self::assertSame([], $row['labels']);
        self::assertSame([], $row['collections']);
    }

    /**
     * The album mapper emits the movie mapper's whole column set, plus the two artist
     * columns and nothing else.
     *
     * Both write `mediaserver_titles`, so a column present in one and absent from the
     * other produces satellite rows whose shape depends on which section walked them,
     * and the satellite write binds by name, so the missing one is simply never set.
     *
     * The two extras are the album mapper's reason for existing: an album's artist rides
     * on `parentTitle`/`parentRatingKey` and is denormalized here so the precedence merge
     * can source `media_titles.artist` without a separate artist row.
     */
    public function testTheAlbumMapperEmitsTheMovieColumnsPlusTheArtistPair(): void
    {
        $movie = array_keys($this->mapTitle(['ratingKey' => 1]));
        $album = array_keys($this->mapMusicTitle(['ratingKey' => 2], []));

        self::assertSame(
            [],
            array_values(array_diff($movie, $album)),
            'The album mapper is missing a column the movie mapper writes.',
        );

        self::assertSame(
            ['artist_title', 'artist_remote_id'],
            array_values(array_diff($album, $movie)),
            'The album mapper gained or lost an artist column.',
        );
    }

    /**
     * Tag arrays are trimmed, de-duplicated and stripped of empties; anything that is not
     * a tag list at all becomes an empty list rather than an error.
     */
    public function testTagNamesAreTrimmedDedupedAndStrippedOfEmpties(): void
    {
        $row = $this->mapTitle([
            'ratingKey' => 1,
            'Genre'     => [
                ['tag' => '  Horror '],
                ['tag' => 'Horror'],
                ['tag' => ''],
                ['tag' => '   '],
                ['nottag' => 'Sci-Fi'],
                'not-an-array',
                ['tag' => 'Thriller'],
            ],
            'Label'      => 'not a list at all',
            'Collection' => [],
        ]);

        self::assertSame(['Horror', 'Thriller'], $row['genres']);
        self::assertSame([], $row['labels']);
        self::assertSame([], $row['collections']);
    }

    /** The listing's thumb, art and banner attributes each map to their flag. */
    public function testTitleMappersCaptureListingArtwork(): void
    {
        $title = $this->mapTitle([
            'ratingKey' => 10,
            'type' => 'movie',
            'thumb' => '/library/metadata/10/thumb/1',
            'art' => '/library/metadata/10/art/1',
        ]);
        self::assertSame(ArtworkFlags::POSTER | ArtworkFlags::FANART, $title['artwork_flags']);

        $show = $this->mapTitle([
            'ratingKey' => 11,
            'type' => 'show',
            'thumb' => '/library/metadata/11/thumb/1',
            'banner' => '/library/metadata/11/banner/1',
        ]);
        self::assertSame(ArtworkFlags::POSTER | ArtworkFlags::BANNER, $show['artwork_flags']);

        $album = $this->mapMusicTitle(['ratingKey' => 20, 'type' => 'album'], []);
        self::assertSame(0, $album['artwork_flags'], 'An album with none of the attributes holds none of the art.');
    }

    /**
     * @param array<array-key, mixed> $item
     * @return array<string, mixed>
     */
    private function mapTitle(array $item): array
    {
        // Library id 7, distinct from every other number in these fixtures, so a mapper
        // sourcing it from the item instead of its argument cannot coincide with it.
        return PlexItemMapper::titleData($item, '7');
    }

    /**
     * @param array<array-key, mixed> $album
     * @param list<string>            $genres
     * @return array<string, mixed>
     */
    private function mapMusicTitle(array $album, array $genres): array
    {
        return PlexItemMapper::albumTitleData($album, $genres, '7');
    }
}
