<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Utils\RowCast;

/**
 * One title's facts and the totals across its live files, for the detail panel's title panel.
 *
 * `addedAt` is when the title joined the library by its sources, as
 * {@see \App\Library\Statistics\LibraryAddedDates} dates it, or null when no source
 * holds a date. Each breakdown maps a short format label, such as `HEVC 1080p` or `EAC3`, or a language
 * code, to the number of files that carry at least one such track, largest first.
 *
 * `heldAt` is the folder of the title holding this title's media manager item, with the
 * manager's name in `heldBy`, when the manager keeps one item for both. `unlisted` maps a
 * media manager's name to its unlisted file counts by reason, '' counting files with no
 * reason. `owedRead` says the owed reads still read the title, so those files may yet be
 * listed, and without it the media manager does not list them.
 *
 * `originalTitle` is empty when it is the title, and `countries` holds ISO 3166-1 alpha-2 codes.
 */
final readonly class TitleDetailsSummary
{
    /**
     * @param array<string, int> $videoFormats
     * @param array<string, int> $audioFormats
     * @param array<string, int> $subtitleFormats
     * @param array<string, int> $audioLanguages
     * @param array<string, int> $subtitleLanguages
     * @param array<string, array<string, int>> $unlisted
     * @param list<string> $countries
     */
    public function __construct(
        public int $id,
        public string $kind,
        public string $releaseYear,
        public string $createdAt,
        public string $status,
        public string $releaseDate,
        public string $originalLanguage,
        public string $certification,
        public float $runtime,
        public string $studio,
        public string $musicLabel,
        public int $fileCount,
        public int $totalSize,
        public float $totalDuration,
        public int $groupCount,
        public int $memberCount,
        public array $videoFormats,
        public array $audioFormats,
        public array $subtitleFormats,
        public array $audioLanguages,
        public array $subtitleLanguages,
        public ?int $addedAt = null,
        public string $heldAt = '',
        public string $heldBy = '',
        public array $unlisted = [],
        public bool $owedRead = false,
        public string $originalTitle = '',
        public array $countries = [],
        public string $collection = '',
        public string $tagline = '',
    ) {}

    /**
     * The title row and the totals row as the repository reads them, plus the breakdowns.
     *
     * @param array<string, mixed> $row
     * @param array<string, array<string, int>> $breakdowns keyed by the constructor's breakdown names
     * @param array<string, array<string, int>> $unlisted
     */
    public static function fromRow(array $row, array $breakdowns, array $unlisted = [], bool $owedRead = false): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            kind: RowCast::string($row['kind'] ?? null),
            releaseYear: RowCast::string($row['release_year'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            status: RowCast::string($row['status'] ?? null),
            releaseDate: RowCast::string($row['release_date'] ?? null),
            originalLanguage: RowCast::string($row['original_language'] ?? null),
            certification: RowCast::string($row['certification'] ?? null),
            runtime: RowCast::float($row['runtime'] ?? null),
            studio: RowCast::string($row['studio'] ?? null),
            musicLabel: RowCast::string($row['music_label'] ?? null),
            fileCount: RowCast::int($row['file_count'] ?? null),
            totalSize: RowCast::int($row['total_size'] ?? null),
            totalDuration: RowCast::float($row['total_duration'] ?? null),
            groupCount: RowCast::int($row['group_count'] ?? null),
            memberCount: RowCast::int($row['member_count'] ?? null),
            videoFormats: $breakdowns['videoFormats'] ?? [],
            audioFormats: $breakdowns['audioFormats'] ?? [],
            subtitleFormats: $breakdowns['subtitleFormats'] ?? [],
            audioLanguages: $breakdowns['audioLanguages'] ?? [],
            subtitleLanguages: $breakdowns['subtitleLanguages'] ?? [],
            addedAt: isset($row['added_at']) ? RowCast::int($row['added_at']) : null,
            heldAt: RowCast::string($row['held_at'] ?? null),
            heldBy: RowCast::string($row['held_by'] ?? null),
            unlisted: $unlisted,
            owedRead: $owedRead,
            originalTitle: RowCast::string($row['original_title'] ?? null),
            countries: array_values(array_filter(RowCast::jsonToMap($row['countries_json'] ?? null, $problem), is_string(...))),
            collection: RowCast::string($row['collection'] ?? null),
            tagline: RowCast::string($row['tagline'] ?? null),
        );
    }
}
