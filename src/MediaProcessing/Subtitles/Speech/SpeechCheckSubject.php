<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;

/**
 * One subtitle a check against the speech is about: a subtitle file beside a video, or a text
 * track inside it, as it is now.
 *
 * Its {@see key()} holds the video's size and modified time, and a file's own too, so a subtitle
 * or a video that changed is a new subject and is checked again rather than shown with what its
 * old version held.
 */
final readonly class SpeechCheckSubject
{
    /**
     * @param int $videoId The video's media file.
     * @param string $videoStamp The video's size and modified time, as {@see SubtitleComparisonRequest::stamp()} joins them.
     * @param string $languageCode The subtitle's language, which chooses the audio track when the film's original language is not known.
     * @param string|null $filePath The subtitle file, or null for a track.
     * @param string $fileStamp The subtitle file's size and modified time, or empty for a track.
     * @param int|null $newSubtitleId The row of New Subtitles the subtitle has, whose alerts are drawn again when its check ends.
     */
    public function __construct(
        public int $videoId,
        public string $videoStamp,
        public string $languageCode,
        public ?string $filePath,
        public string $fileStamp = '',
        public ?int $streamOrder = null,
        public ?string $uniqueId = null,
        public ?int $newSubtitleId = null,
    ) {}

    /**
     * The subject of the subtitle a timing comparison is about. A file's size and modified time
     * are looked up now, which is one look at the file and no read of it.
     */
    public static function ofComparison(SubtitleComparisonRequest $request, ?int $newSubtitleId = null): self
    {
        return new self(
            $request->videoId,
            $request->videoStamp,
            $request->languageCode,
            $request->filePath,
            $request->filePath === null ? '' : SubtitleComparisonService::fileStamp($request->filePath),
            $request->streamOrder,
            $request->uniqueId,
            $newSubtitleId,
        );
    }

    public function isTrack(): bool
    {
        return $this->filePath === null;
    }

    /** The key the check is kept by. */
    public function key(): string
    {
        return $this->filePath === null
            ? 'track:' . $this->videoId . ':' . SubtitleComparisonRequest::trackKeyOf($this->uniqueId, $this->streamOrder ?? -1) . '|' . $this->videoStamp
            : 'file:' . $this->filePath . '|' . $this->fileStamp . '|' . $this->videoStamp;
    }
}
