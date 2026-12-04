<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * A title with its resolved details, as v1 reads it from `media_titles` and
 * `media_title_details`. A title the metadata merge has not reached has null details.
 */
final readonly class TitleRecord
{
    /** The columns {@see fromRow()} reads, with `t` for the title and `d` for its details. */
    public const string COLUMNS = 't.id, t.kind, t.title, t.release_year, t.artist, t.title_path,
        t.tvdb_id, t.tmdb_id, t.imdb_id, t.tvmaze_id,
        t.musicbrainz_artist_id, t.musicbrainz_release_group_id, t.musicbrainz_release_id,
        t.added_at, t.created_at, t.updated_at,
        d.release_date, d.release_kind, d.status, d.duration, d.certification, d.genres_json, d.studio,
        d.original_language, d.rating_imdb, d.rating_tmdb, d.rating_rt_critic, d.rating_rt_audience,
        d.rating_metacritic, d.original_title, d.tagline, d.countries_json, d.collection, d.first_source, d.metadata_choices_json,
        (SELECT s.value FROM shared_strings s WHERE s.id = d.summary_id) AS summary';

    /** The FROM clause {@see COLUMNS} reads. */
    public const string FROM = 'media_titles t LEFT JOIN media_title_details d ON d.media_title_id = t.id';

    /**
     * @param list<string> $genres
     * @param list<string> $countries
     * @param list<string> $metadataChoices
     */
    public function __construct(
        public int $id,
        public ?string $kind,
        public ?string $name,
        public ?int $year,
        public ?string $artist,
        public string $path,
        public ?int $tvdbId,
        public ?int $tmdbId,
        public ?string $imdbId,
        public ?int $tvmazeId,
        public ?string $musicbrainzArtistId,
        public ?string $musicbrainzReleaseGroupId,
        public ?string $musicbrainzReleaseId,
        public ?int $addedAt,
        public string $createdAt,
        public string $updatedAt,
        public ?string $releaseDate,
        public ?string $releaseKind,
        public ?string $status,
        public ?float $durationSeconds,
        public ?string $certification,
        public array $genres,
        public ?string $studio,
        public ?string $originalLanguage,
        public ?float $ratingImdb,
        public ?float $ratingTmdb,
        public ?int $ratingRottenTomatoesCritic,
        public ?int $ratingRottenTomatoesAudience,
        public ?int $ratingMetacritic,
        public ?string $originalTitle,
        public ?string $tagline,
        public ?string $summary,
        public array $countries,
        public ?string $collection,
        public ?string $firstSource,
        public array $metadataChoices,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            kind: self::text($row['kind'] ?? null),
            name: self::text($row['title'] ?? null),
            year: RowCast::nullableInt($row['release_year'] ?? null),
            artist: self::text($row['artist'] ?? null),
            path: RowCast::string($row['title_path'] ?? null),
            tvdbId: RowCast::nullableInt($row['tvdb_id'] ?? null),
            tmdbId: RowCast::nullableInt($row['tmdb_id'] ?? null),
            imdbId: self::text($row['imdb_id'] ?? null),
            tvmazeId: RowCast::nullableInt($row['tvmaze_id'] ?? null),
            musicbrainzArtistId: self::text($row['musicbrainz_artist_id'] ?? null),
            musicbrainzReleaseGroupId: self::text($row['musicbrainz_release_group_id'] ?? null),
            musicbrainzReleaseId: self::text($row['musicbrainz_release_id'] ?? null),
            addedAt: RowCast::nullableInt($row['added_at'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
            releaseDate: self::text($row['release_date'] ?? null),
            releaseKind: self::text($row['release_kind'] ?? null),
            status: self::text($row['status'] ?? null),
            durationSeconds: RowCast::nullableFloat($row['duration'] ?? null),
            certification: self::text($row['certification'] ?? null),
            genres: self::texts($row['genres_json'] ?? null),
            studio: self::text($row['studio'] ?? null),
            originalLanguage: self::text($row['original_language'] ?? null),
            ratingImdb: RowCast::nullableFloat($row['rating_imdb'] ?? null),
            ratingTmdb: RowCast::nullableFloat($row['rating_tmdb'] ?? null),
            ratingRottenTomatoesCritic: RowCast::nullableInt($row['rating_rt_critic'] ?? null),
            ratingRottenTomatoesAudience: RowCast::nullableInt($row['rating_rt_audience'] ?? null),
            ratingMetacritic: RowCast::nullableInt($row['rating_metacritic'] ?? null),
            originalTitle: self::text($row['original_title'] ?? null),
            tagline: self::text($row['tagline'] ?? null),
            summary: self::text($row['summary'] ?? null),
            countries: self::texts($row['countries_json'] ?? null),
            collection: self::text($row['collection'] ?? null),
            firstSource: self::text($row['first_source'] ?? null),
            metadataChoices: self::texts($row['metadata_choices_json'] ?? null),
        );
    }

    /** A text column, with an empty string read as absent. */
    private static function text(mixed $value): ?string
    {
        $text = RowCast::nullableString($value);

        return $text === null || trim($text) === '' ? null : $text;
    }

    /** @return list<string> */
    private static function texts(mixed $json): array
    {
        $map = RowCast::jsonToMap($json, $problem);
        $texts = [];
        foreach ($map as $text) {
            if (is_string($text) && trim($text) !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }
}
