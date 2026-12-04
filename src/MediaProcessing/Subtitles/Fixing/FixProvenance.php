<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Where every output cue of one fixed subtitle came from.
 *
 * Every source cue is named by at least one output or dropped cue, because a merge hands
 * its sources to the cue it merges into and only the finalizer drops a cue. A parse that
 * found no cues leaves all three lists empty.
 */
final readonly class FixProvenance
{
    /**
     * @param list<TracedCue> $sourceCues The cues as the fixer parsed its input, before any change.
     * @param list<TracedCue> $outputCues The cues the fixer writes, in output order.
     * @param list<TracedCue> $droppedCues The cues the finalizer removed as empty.
     */
    public function __construct(
        public array $sourceCues = [],
        public array $outputCues = [],
        public array $droppedCues = [],
    ) {}

    /**
     * Whether the fixer writes every cue it read, in the same order, with the same times and
     * text, from a file that is already UTF-8. The line endings and the blanks around a cue's
     * text are layout, so two cues that differ only there are the same, which leaves a subtitle
     * with Windows line endings or a byte order mark as it is. A file in another encoding, or
     * with a byte of a legacy code page among its UTF-8, is written as UTF-8, because a player
     * shows such a byte wrongly however its cues read.
     *
     * @param string $sourceBytes The file as it is on disk.
     */
    public function changesNoCue(string $sourceBytes): bool
    {
        $body = str_starts_with($sourceBytes, "\xEF\xBB\xBF") ? substr($sourceBytes, 3) : $sourceBytes;
        if (!mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            return false;
        }
        if (count($this->sourceCues) !== count($this->outputCues)) {
            return false;
        }
        foreach ($this->sourceCues as $position => $source) {
            $output = $this->outputCues[$position];
            if ($source->startMs !== $output->startMs || $source->endMs !== $output->endMs
                || self::layoutFree($source->text) !== self::layoutFree($output->text)) {
                return false;
            }
        }

        return true;
    }

    private static function layoutFree(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
