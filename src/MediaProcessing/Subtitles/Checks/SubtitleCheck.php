<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\RowCast;

/** One row of `media_subtitle_checks`: a subtitle's content checked on a video's content. */
final readonly class SubtitleCheck
{
    public function __construct(
        public int $id,
        public int $mediaItemId,
        public bool $isTrack,
        public string $subtitleHash,
        public string $videoEdgeHash,
        public int $videoSize,
        public SubtitleCheckKind $kind,
        public string $checkedAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $videoEdgeHash = $row['video_edge_hash'] ?? null;

        return new self(
            id: RowCast::int($row['id'] ?? null),
            mediaItemId: RowCast::int($row['media_item_id'] ?? null),
            isTrack: RowCast::string($row['subtitle_kind'] ?? null) === SubtitleCheckRepository::KIND_TRACK,
            subtitleHash: RowCast::string($row['subtitle_hash'] ?? null),
            videoEdgeHash: is_string($videoEdgeHash) ? $videoEdgeHash : '',
            videoSize: RowCast::int($row['video_size'] ?? null),
            kind: SubtitleCheckKind::tryFrom(RowCast::string($row['check_kind'] ?? null)) ?? SubtitleCheckKind::Marked,
            checkedAt: RowCast::string($row['checked_at'] ?? null),
        );
    }

    /** Whether this check was made on the video whose edge hash and size are these. */
    public function isOn(CheckedFile $video): bool
    {
        return $video->edgeHash !== null && $this->videoEdgeHash === $video->edgeHash && $this->videoSize === $video->size;
    }
}
