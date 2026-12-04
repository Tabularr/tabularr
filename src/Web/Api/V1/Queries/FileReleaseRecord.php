<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Utils\RowCast;

/**
 * The release a file's name describes, with the user's edits applied, as v1 reads it from
 * `media_file_releases`.
 */
final readonly class FileReleaseRecord
{
    public function __construct(
        public int $fileId,
        public ?string $source,
        public ?int $resolution,
        public ?string $qualityName,
        public ?string $streamingService,
        public ?string $releaseGroup,
        public ?string $edition,
        public bool $proper,
        public bool $repack,
        public ?string $version,
        public bool $edited,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            fileId: RowCast::int($row['media_file_id'] ?? null),
            source: self::text($row['source'] ?? null),
            resolution: RowCast::nullableInt($row['resolution'] ?? null),
            qualityName: self::text($row['quality_name'] ?? null),
            streamingService: self::text($row['streaming_service'] ?? null),
            releaseGroup: self::text($row['release_group'] ?? null),
            edition: self::text($row['edition'] ?? null),
            proper: RowCast::bool($row['proper'] ?? 0),
            repack: RowCast::bool($row['repack'] ?? 0),
            version: self::text($row['version'] ?? null),
            edited: RowCast::nullableString($row['edited_at'] ?? null) !== null,
        );
    }

    private static function text(mixed $value): ?string
    {
        $text = RowCast::nullableString($value);

        return $text === null || trim($text) === '' ? null : $text;
    }
}
