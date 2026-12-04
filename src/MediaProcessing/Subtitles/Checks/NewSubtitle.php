<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\RowCast;

/**
 * One row of the New Subtitles page, from `media_new_subtitles`, with the path and state of the
 * `media_files` row it names.
 */
final readonly class NewSubtitle
{
    public function __construct(
        public int $id,
        public int $mediaItemId,
        public int $mediaFileId,
        public ?int $trackNumber,
        public string $subtitleHash,
        public NewSubtitleSource $source,
        public NewSubtitleReason $reason,
        public string $listedAt,
        public ?string $checkedAt,
        public ?int $checkId,
        public string $filePath,
        public bool $fileLive,
        public ?string $language = null,
        public ?string $ignoredAt = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            mediaItemId: RowCast::int($row['media_item_id'] ?? null),
            mediaFileId: RowCast::int($row['media_file_id'] ?? null),
            trackNumber: RowCast::nullableInt($row['track_number'] ?? null),
            subtitleHash: RowCast::string($row['subtitle_hash'] ?? null),
            source: NewSubtitleSource::tryFrom(RowCast::string($row['source_kind'] ?? null)) ?? NewSubtitleSource::Scan,
            reason: NewSubtitleReason::tryFrom(RowCast::string($row['reason_kind'] ?? null)) ?? NewSubtitleReason::New,
            listedAt: RowCast::string($row['listed_at'] ?? null),
            checkedAt: RowCast::nullableString($row['checked_at'] ?? null),
            checkId: RowCast::nullableInt($row['media_subtitle_check_id'] ?? null),
            filePath: RowCast::string($row['file_path'] ?? null),
            fileLive: ($row['file_deleted_at'] ?? null) === null,
            language: RowCast::nullableString($row['language'] ?? null),
            ignoredAt: RowCast::nullableString($row['ignored_at'] ?? null),
        );
    }

    /** Whether nobody has checked the subtitle, whether or not a person ignored it. */
    public function isWaiting(): bool
    {
        return $this->checkedAt === null;
    }

    public function status(): NewSubtitleStatus
    {
        return NewSubtitleStatus::of($this->checkedAt, $this->ignoredAt);
    }

    public function isTrack(): bool
    {
        return $this->trackNumber !== null;
    }
}
