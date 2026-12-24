<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileExtension;
use App\MediaProcessing\Pipeline\Services\PartTimecode;

/**
 * What a file to split holds besides the streams FFmpeg's segment muxer copies into every part.
 *
 * A cover is a picture stream. `file` is the copy of it that a Matroska part attaches, and null for
 * an MP4, whose parts take the stream from the file itself.
 *
 * @phpstan-type SplitCover array{index: int, file: ?string, name: string, mime: string, description: string}
 * @phpstan-type SplitChapter array{start: float, title: string}
 */
final readonly class SplitSource
{
    /** The shortest piece of a chapter a part holds, in seconds. */
    private const float SHORTEST_PIECE = 0.5;

    /**
     * @param list<SplitCover> $covers
     * @param list<SplitChapter> $chapters in order, counted from the start of the file
     * @param array<int, list<string>> $statistics the tags of each stream that measure the whole file
     * @param int $attachments the attachments that are no picture, which the muxer copies
     * @param bool $hidesFirstFrames whether the file's edit list hides the frames before its first picture
     * @param string $disposition the flags of the first stream that is copied, as FFmpeg names them
     * @param float $videoStart how far after the start of the file its video starts, in seconds, which a cut counts from
     * @param PartTimecode|null $timecode the timecode of the file's own track, which FFmpeg copies into the first part of a MOV alone and into no part of an MP4
     * @param string|null $exactTag the tag of an H.265 video, which an exact part in an MP4 is given back as {@see ExactCutter::partCommand()} says, or null for a file without one
     */
    public function __construct(
        public string $path,
        public float $durationSeconds,
        public array $covers,
        public array $chapters,
        public array $statistics,
        public int $attachments,
        public string $disposition,
        public bool $isMp4,
        public bool $hidesFirstFrames = false,
        public float $videoStart = 0.0,
        public ?PartTimecode $timecode = null,
        public ?string $exactTag = null,
    ) {}

    /** Whether FFmpeg copies the file's timecode into the first part, as it does in a MOV. */
    public function keepsItsTimecodeInTheFirstPart(): bool
    {
        return strtolower(FileExtension::of($this->path)) === 'mov';
    }

    /** Whether each part is written a second time, because the segment muxer cannot give it all. */
    public function needsASecondPass(): bool
    {
        return $this->chapters !== [] || ($this->isMp4 && $this->covers !== []);
    }

    /**
     * The chapters a part holds, from its own start. A remainder of less than half a second beside
     * a cut belongs to the other part. Both times count from the start of the file.
     *
     * @return list<array{start: float, end: float, title: string}>
     */
    public function chaptersBetween(float $from, float $to): array
    {
        $within = [];
        foreach ($this->chapters as $position => $chapter) {
            $start = max($from, $chapter['start']);
            $end = min($to, $this->chapters[$position + 1]['start'] ?? max($to, $this->durationSeconds));
            if ($end - $start >= self::SHORTEST_PIECE) {
                $within[] = ['start' => $start - $from, 'end' => $end - $from, 'title' => $chapter['title']];
            }
        }
        if ($within !== []) {
            // A remainder left out of the front would leave the part's first moment in no chapter.
            $within[0]['start'] = $within[0]['start'] < self::SHORTEST_PIECE ? 0.0 : $within[0]['start'];
        }

        return $within;
    }
}
