<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * A volume, the season of a series or the disc of an album, as v1 reads it. A null number is
 * the title's volume of files whose season or disc is unknown. The release, stored as the disc's
 * edition, tells two discs of one number apart, and is null for the album's own release and for
 * every season.
 */
final readonly class VolumeRecord
{
    public const string COLUMNS = 'v.id, v.media_title_id, v.number, v.edition, v.name, v.created_at, v.updated_at,
        (SELECT COUNT(*) FROM media_entries e WHERE e.media_volume_id = v.id) AS entry_count,
        (SELECT s.value FROM shared_strings s WHERE s.id = v.summary_id) AS summary';

    public function __construct(
        public int $id,
        public int $titleId,
        public ?int $number,
        public ?string $release,
        public ?string $name,
        public ?string $summary,
        public int $entryCount,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $name = RowCast::nullableString($row['name'] ?? null);
        $release = RowCast::nullableString($row['edition'] ?? null);
        $summary = RowCast::nullableString($row['summary'] ?? null);

        return new self(
            id: RowCast::int($row['id'] ?? null),
            titleId: RowCast::int($row['media_title_id'] ?? null),
            number: RowCast::nullableInt($row['number'] ?? null),
            release: $release === null || $release === '' ? null : $release,
            name: $name === null || trim($name) === '' ? null : $name,
            summary: $summary === null || trim($summary) === '' ? null : $summary,
            entryCount: RowCast::int($row['entry_count'] ?? 0),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
        );
    }
}
