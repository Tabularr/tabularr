<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\RowCast;

/**
 * One video whose speech profile something asked for, with the file as the last library scan
 * recorded it, or with no path when its row is gone or deleted.
 */
final readonly class SpeechProfileAsk
{
    /**
     * @param string|null $subtitleLanguage The language of the subtitle the profile is for, as a two-letter code.
     * @param int|null $audioStream The audio track a person asked for, by its place among the file's audio tracks.
     * @param string|null $filePath The file's path, or null when the file is gone.
     */
    public function __construct(
        public int $mediaFileId,
        public ?string $subtitleLanguage,
        public ?int $audioStream,
        public string $askedAt,
        public ?string $filePath,
        public int $fileSize,
        public int $fileMtime,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['media_file_id']),
            RowCast::nullableString($row['subtitle_language']),
            RowCast::nullableInt($row['audio_stream']),
            RowCast::string($row['asked_at']),
            RowCast::nullableString($row['file_path']),
            RowCast::int($row['file_size'] ?? 0),
            RowCast::int($row['file_mtime'] ?? 0),
        );
    }
}
