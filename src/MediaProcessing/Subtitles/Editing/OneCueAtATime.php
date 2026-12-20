<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Cues\JoinedCueText;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;

/**
 * A person's cues for a video that shows one cue at a time, as the text track of an MP4, M4V, or MOV
 * does. The container gives a cue no end of its own past the start of the next one, and it gives the
 * first of two cues with one start no time at all, so a save would lose them without a word.
 *
 * Cues that start at the same time become one cue that holds their texts, and a cue that would still
 * show when the next one starts ends there. The Edit step warns of both before a save, by the same
 * rules in app/subtitle-step-edit.
 */
final readonly class OneCueAtATime
{
    /**
     * @param list<EditedCue> $cues In the order they start.
     * @param int $shortened How many cues end earlier than the person set.
     * @param int $joined How many cues became a part of the cue they start with.
     */
    private function __construct(
        public array $cues,
        public int   $shortened = 0,
        public int   $joined = 0,
    ) {}

    /** Whether a video of this extension shows one cue at a time. */
    public static function isShownBy(string $extension): bool
    {
        return ContainerFormat::fromExtension($extension) === ContainerFormat::Mp4;
    }

    /** @param list<EditedCue> $edited */
    public static function of(array $edited): self
    {
        $edited = array_values(array_filter($edited, static fn(EditedCue $cue): bool => trim($cue->text) !== ''));
        usort($edited, static fn(EditedCue $a, EditedCue $b): int => $a->startMs <=> $b->startMs);
        /** @var list<EditedCue> $cues */
        $cues = [];
        $joined = 0;
        foreach ($edited as $cue) {
            $last = array_last($cues);
            if ($last === null || $last->startMs !== $cue->startMs) {
                $cues[] = $cue;
                continue;
            }
            $cues[count($cues) - 1] = new EditedCue($last->startMs, max($last->endMs, $cue->endMs), JoinedCueText::of($last->text, $cue->text), $last->from);
            $joined++;
        }
        $shortened = 0;
        foreach ($cues as $index => $cue) {
            $next = $cues[$index + 1] ?? null;
            if ($next !== null && $cue->endMs > $next->startMs) {
                $cues[$index] = new EditedCue($cue->startMs, $next->startMs, $cue->text, $cue->from);
                $shortened++;
            }
        }

        return new self(array_values($cues), $shortened, $joined);
    }
}
