<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * One kept check of a subtitle against the speech: its subject, the audio track and the speeds a
 * person asked for, whether a person asked, and what it found, which is
 * {@see SpeechCheck::waiting()} while Read Audio for Subtitle Checks has not run it, with the video's path
 * while the video is in the library.
 */
final readonly class SpeechCheckRow
{
    /**
     * @param list<SubtitleSpeed>|null $speeds The speeds a person asked the check to try, or null when the aligner chooses them.
     */
    public function __construct(
        public string $key,
        public SpeechCheckSubject $subject,
        public ?int $audioStream,
        public bool $askedByPerson,
        public string $askedAt,
        public SpeechCheck $check,
        public ?string $videoPath = null,
        public ?array $speeds = null,
    ) {}

    /**
     * What `result_json` holds while a check waits: the speeds a person asked it to try, or null
     * when the aligner chooses them.
     *
     * @param list<SubtitleSpeed>|null $speeds
     */
    public static function askedJson(?array $speeds): ?string
    {
        return $speeds === null ? null : Json::encodeValue(['asked' => true, 'speeds' => array_map(static fn(SubtitleSpeed $speed): string => $speed->value, $speeds)]);
    }

    /**
     * The speeds a waiting check's `result_json` asks for, or null when it asks for none.
     *
     * @return list<SubtitleSpeed>|null
     */
    private static function askedSpeeds(?string $json): ?array
    {
        $data = $json === null ? [] : Json::decodeArrayOrEmpty($json);
        if (($data['asked'] ?? false) !== true || !is_array($data['speeds'] ?? null)) {
            return null;
        }
        $speeds = [];
        foreach ($data['speeds'] as $value) {
            $speed = SubtitleSpeed::tryFrom(RowCast::string($value));
            if ($speed !== null) {
                $speeds[] = $speed;
            }
        }

        return $speeds;
    }

    /**
     * The subtitle file's size and modified time in a file's key, which ends with them and then
     * the video's, see {@see SpeechCheckSubject::key()}. It is read from the end, because neither
     * stamp holds a bar and a path can.
     */
    private static function fileStampOf(string $key): string
    {
        $videoBar = strrpos($key, '|');
        $fileBar = $videoBar === false ? false : strrpos(substr($key, 0, $videoBar), '|');

        return $videoBar === false || $fileBar === false ? '' : substr($key, $fileBar + 1, $videoBar - $fileBar - 1);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $json = RowCast::nullableString($row['result_json'] ?? null);
        $waits = RowCast::nullableString($row['checked_at'] ?? null) === null;
        $check = $json === null || $waits ? null : SpeechCheck::fromJson($json);
        $path = RowCast::nullableString($row['subtitle_path'] ?? null);
        $key = RowCast::string($row['subject_key']);

        return new self(
            $key,
            new SpeechCheckSubject(
                RowCast::int($row['media_file_id']),
                RowCast::string($row['video_stamp']),
                RowCast::nullableString($row['subtitle_language'] ?? null) ?? '',
                $path,
                $path === null ? '' : self::fileStampOf($key),
                RowCast::nullableInt($row['stream_order'] ?? null),
                RowCast::nullableString($row['unique_id'] ?? null),
                RowCast::nullableInt($row['new_subtitle_id'] ?? null),
            ),
            RowCast::nullableInt($row['audio_stream'] ?? null),
            RowCast::bool($row['asked_by_person'] ?? 0),
            RowCast::string($row['asked_at']),
            $check ?? SpeechCheck::waiting(),
            RowCast::nullableString($row['video_path'] ?? null),
            $waits ? self::askedSpeeds($json) : null,
        );
    }
}
