<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * One subtitle that New Subtitles compares with the subtitle tracks inside its video. The subtitle
 * itself is a subtitle file beside the video, or a track inside it.
 *
 * `subtitleKey` is the row's subtitle key in the store of checks, which changes when the
 * subtitle's content does. `videoStamp` is the video's size and modified time as the library
 * holds them, so a comparison kept for an older copy of the video is not read back.
 * `languageCode` is the subtitle's language as its row shows it, or empty, and a track in the
 * same language is compared with first.
 */
final readonly class SubtitleComparisonRequest
{
    /**
     * @param string|null $filePath the subtitle file, or null for a track inside the video
     * @param int|null $streamOrder the track's place in the video, or null for a file
     * @param string|null $uniqueId the track's Matroska UID, or null
     */
    public function __construct(
        public string $subtitleKey,
        public int $videoId,
        public string $videoStamp,
        public string $languageCode,
        public ?string $filePath,
        public ?int $streamOrder = null,
        public ?string $uniqueId = null,
    ) {}

    /** The video's stamp from the size and modified time the library holds for it. */
    public static function stamp(?int $size, ?int $mtime): string
    {
        return ($size ?? 0) . ':' . ($mtime ?? 0);
    }

    /** The key a kept comparison is found by. */
    public function key(): string
    {
        return $this->subtitleKey . '|' . $this->videoId;
    }

    public function isTrack(): bool
    {
        return $this->filePath === null;
    }

    /** The key Edit Tracks' analysis keeps a track under, as {@see self::trackKey()} builds it. */
    public function trackKey(): string
    {
        return self::trackKeyOf($this->uniqueId, $this->streamOrder ?? -1);
    }

    /** The key Edit Tracks' analysis keeps a track under: its UID when it has one, else its place. */
    public static function trackKeyOf(?string $uniqueId, int $streamOrder): string
    {
        return 'text:' . ($uniqueId !== null && $uniqueId !== '' ? 'uid:' . $uniqueId : 'order:' . $streamOrder);
    }
}
