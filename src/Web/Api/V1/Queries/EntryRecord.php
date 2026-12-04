<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * An entry, the episode of a series or the track of an album, as v1 reads it.
 */
final readonly class EntryRecord
{
    public const string COLUMNS = 'e.id, e.media_volume_id, e.media_title_id, e.number, e.absolute_number, e.name,
        e.duration, e.release_date, e.musicbrainz_recording_id, e.musicbrainz_track_id, e.musicbrainz_work_id,
        e.created_at, e.updated_at, (SELECT s.value FROM shared_strings s WHERE s.id = e.summary_id) AS summary';

    public function __construct(
        public int $id,
        public int $volumeId,
        public int $titleId,
        public int $number,
        public ?int $absoluteNumber,
        public ?string $name,
        public ?string $summary,
        public ?float $durationSeconds,
        public ?string $releaseDate,
        public ?string $musicbrainzRecordingId,
        public ?string $musicbrainzTrackId,
        public ?string $musicbrainzWorkId,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            volumeId: RowCast::int($row['media_volume_id'] ?? null),
            titleId: RowCast::int($row['media_title_id'] ?? null),
            number: RowCast::int($row['number'] ?? null),
            absoluteNumber: RowCast::nullableInt($row['absolute_number'] ?? null),
            name: self::text($row['name'] ?? null),
            summary: self::text($row['summary'] ?? null),
            durationSeconds: RowCast::nullableFloat($row['duration'] ?? null),
            releaseDate: self::text($row['release_date'] ?? null),
            musicbrainzRecordingId: self::text($row['musicbrainz_recording_id'] ?? null),
            musicbrainzTrackId: self::text($row['musicbrainz_track_id'] ?? null),
            musicbrainzWorkId: self::text($row['musicbrainz_work_id'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
        );
    }

    private static function text(mixed $value): ?string
    {
        $text = RowCast::nullableString($value);

        return $text === null || trim($text) === '' ? null : $text;
    }
}
