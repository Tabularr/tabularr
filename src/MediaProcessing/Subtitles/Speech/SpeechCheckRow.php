<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\RowCast;

/**
 * One kept check of a subtitle against the speech: its subject, the audio track a person asked
 * for, whether a person asked, and what it found, which is {@see SpeechCheck::waiting()} while
 * Read Speech Profiles has not run it, with the video's path while the video is in the library.
 */
final readonly class SpeechCheckRow
{
    public function __construct(
        public string $key,
        public SpeechCheckSubject $subject,
        public ?int $audioStream,
        public bool $askedByPerson,
        public string $askedAt,
        public SpeechCheck $check,
        public ?string $videoPath = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $json = RowCast::nullableString($row['result_json'] ?? null);
        $check = $json === null || RowCast::nullableString($row['checked_at'] ?? null) === null ? null : SpeechCheck::fromJson($json);
        $path = RowCast::nullableString($row['subtitle_path'] ?? null);
        $key = RowCast::string($row['subject_key']);

        return new self(
            $key,
            new SpeechCheckSubject(
                RowCast::int($row['media_file_id']),
                RowCast::string($row['video_stamp']),
                RowCast::nullableString($row['subtitle_language'] ?? null) ?? '',
                $path,
                $path === null ? '' : (string) substr($key, (int) strrpos($key, '|') + 1),
                RowCast::nullableInt($row['stream_order'] ?? null),
                RowCast::nullableString($row['unique_id'] ?? null),
                RowCast::nullableInt($row['new_subtitle_id'] ?? null),
            ),
            RowCast::nullableInt($row['audio_stream'] ?? null),
            RowCast::bool($row['asked_by_person'] ?? 0),
            RowCast::string($row['asked_at']),
            $check ?? SpeechCheck::waiting(),
            RowCast::nullableString($row['video_path'] ?? null),
        );
    }
}
