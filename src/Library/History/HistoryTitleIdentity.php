<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Config\Model\MediaKind;
use App\Core\Utils\RowCast;

/**
 * A title's name and external ids as the history lists them, which are today's values.
 *
 * The identity chain keeps a removed title's row, so its ids survive the removal of its files.
 * A rebuild adds the title again by these ids.
 */
final readonly class HistoryTitleIdentity
{
    public function __construct(
        public int $id,
        public ?MediaKind $kind,
        public string $title,
        public ?int $year,
        public string $titlePath,
        public ?int $tvdbId,
        public ?int $tmdbId,
        public ?string $imdbId,
        public ?string $musicbrainzArtistId,
        public ?string $musicbrainzReleaseGroupId,
    ) {}

    /**
     * Reads the `title_*` columns of a history row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['title_id'] ?? null),
            MediaKind::fromTitleKind(RowCast::nullableString($row['title_kind'] ?? null)),
            RowCast::string($row['title_name'] ?? null),
            RowCast::nullableInt($row['title_year'] ?? null),
            RowCast::string($row['title_path'] ?? null),
            RowCast::nullableInt($row['title_tvdb_id'] ?? null),
            RowCast::nullableInt($row['title_tmdb_id'] ?? null),
            RowCast::nullableString($row['title_imdb_id'] ?? null),
            RowCast::nullableString($row['title_musicbrainz_artist_id'] ?? null),
            RowCast::nullableString($row['title_musicbrainz_release_group_id'] ?? null),
        );
    }
}
