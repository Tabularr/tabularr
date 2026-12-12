<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Reads a cue list out of a parsed `SubtitleFile`.
 *
 * `SubtitleFile` holds times in seconds, and they become milliseconds here. Each cue keeps
 * the index the file gives it, so a list read before an engine runs and one read after it
 * can be compared by index.
 */
final readonly class CueListAdapter
{
    public function __construct(
        private CueFactory $cueFactory,
    ) {}

    /** The current lines of a parsed `SubtitleFile`, as the cleaner and converters see them. */
    public function fromSubtitleFile(SubtitleFile $file): CueList
    {
        return $this->fromSubtitleLines($file->getLines());
    }

    /** The lines a `SubtitleFile` held when it was parsed, before any engine changed it. */
    public function fromOriginalLines(SubtitleFile $file): CueList
    {
        return $this->fromSubtitleLines($file->getOriginalLines());
    }

    /** @param array<array-key, SubtitleLine> $lines */
    private function fromSubtitleLines(array $lines): CueList
    {
        $cues = [];
        foreach ($lines as $line) {
            $cue = $this->cueFactory->create(
                $line->getIndex(),
                self::toMs($line->getStartTime()),
                self::toMs($line->getEndTime()),
                $line->getText(),
            );
            $cues[] = str_starts_with(ltrim($line->getFullLine()), 'Comment:') ? $cue->asComment() : $cue;
        }

        return new CueList($cues);
    }

    /** A parser that could not read a time leaves null, which reads as the start of the file. */
    private static function toMs(?float $seconds): int
    {
        return $seconds === null ? 0 : (int) round($seconds * 1000);
    }
}
