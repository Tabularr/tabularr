<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueAligner;
use App\MediaProcessing\Subtitles\Cues\CueAlignment;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Config\Icon;

/**
 * The cue diff of two versions of one subtitle, for the subtitle compare and /staged.
 *
 * {@see CueAligner} pairs the cues, and each pair is named by what differs: its words, its
 * times, or only its tags and line breaks. A row says what happened and never why, because
 * the reasons belonged to a run that is not stored. Changed words are marked, and each After
 * cue shows how far its start and end moved.
 */
final class SubtitleCompareDiff
{
    public const string REMOVED = 'removed';
    public const string ADDED = 'added';
    public const string TEXT = 'text';
    public const string RETIMED = 'retimed';
    public const string RESTYLED = 'restyled';
    public const string SPLIT = 'split';
    public const string MERGED = 'merged';

    public static function build(CueList $before, CueList $after): CueDiff
    {
        $groups = [];
        /** @var array<int, Cue> $reference Each After cue's source, by its offset. */
        $reference = $after->cues;
        foreach (CueAligner::align($before, $after) as $alignment) {
            $groups[] = self::group($alignment, $before, $after);
            if ($alignment->isPair()) {
                $reference[$alignment->after[0]] = $before->cues[$alignment->before[0]];
            }
        }

        return CueDiffBuilder::build($before, $after, $groups, self::kinds(), timing: true, reference: new CueList(array_values($reference)));
    }

    /** @return list<DiffKind> in chip order */
    public static function kinds(): array
    {
        return [
            new DiffKind(self::REMOVED, 'Removed', DiffTone::Danger, Icon::DeleteItem->html(), 'Only in the Before file'),
            new DiffKind(self::ADDED, 'Added', DiffTone::Success, Icon::AddedItem->html(), 'Only in the After file'),
            new DiffKind(self::TEXT, 'Text changed', DiffTone::Accent, '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>', 'The words differ, marked in each file'),
            new DiffKind(self::RETIMED, 'Retimed', DiffTone::Accent, '<i class="fa-solid fa-stopwatch" aria-hidden="true"></i>', 'Starts or ends at another time'),
            new DiffKind(self::RESTYLED, 'Restyled', DiffTone::Accent, '<i class="fa-solid fa-italic" aria-hidden="true"></i>', 'The same words with other tags or line breaks'),
            new DiffKind(self::SPLIT, 'Split', DiffTone::Accent, '<i class="fa-solid fa-code-fork" aria-hidden="true"></i>', 'One cue became several'),
            new DiffKind(self::MERGED, 'Merged', DiffTone::Accent, '<i class="fa-solid fa-code-merge" aria-hidden="true"></i>', 'Several cues became one'),
        ];
    }

    private static function group(CueAlignment $alignment, CueList $before, CueList $after): CueDiffGroup
    {
        $count = max(count($alignment->before), count($alignment->after));

        return match (true) {
            $alignment->isRemoved() => new CueDiffGroup($alignment->before, [], [self::REMOVED]),
            $alignment->isAdded() => new CueDiffGroup([], $alignment->after, [self::ADDED]),
            $alignment->isSplit() => new CueDiffGroup($alignment->before, $alignment->after, [self::SPLIT], reason: 'into ' . $count . ' cues'),
            $alignment->isMerged() => new CueDiffGroup($alignment->before, $alignment->after, [self::MERGED], reason: $count . ' cues into one'),
            default => self::pair($alignment, $before->cues[$alignment->before[0]], $after->cues[$alignment->after[0]]),
        };
    }

    /** A kept cue, named by what differs: its words, its times, or its tags and line breaks. */
    private static function pair(CueAlignment $alignment, Cue $before, Cue $after): CueDiffGroup
    {
        $textChanged = self::words($before->text) !== self::words($after->text);
        $restyled = !$textChanged && ($before->text !== $after->text || $before->markup !== $after->markup);
        $retimed = $before->startMs !== $after->startMs || $before->endMs !== $after->endMs;

        $kinds = array_keys(array_filter([self::TEXT => $textChanged, self::RETIMED => $retimed, self::RESTYLED => $restyled]));
        $reasons = array_filter([$retimed ? self::shift($after->startMs - $before->startMs, $after->endMs - $before->endMs) : '', $restyled ? self::restyle($before, $after) : '']);

        return new CueDiffGroup(
            $alignment->before,
            $alignment->after,
            $kinds,
            reason: implode(', ', $reasons),
            markWords: $textChanged,
            markup: $restyled && self::words($before->markup) !== self::words($after->markup),
        );
    }

    /** The words a viewer reads, whatever the line breaks. */
    private static function words(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** How a cue's times moved, such as "starts 1.2 s later" or "ends 420 ms earlier". */
    private static function shift(int $startDeltaMs, int $endDeltaMs): string
    {
        if ($startDeltaMs === $endDeltaMs) {
            return 'moved ' . self::amount($startDeltaMs);
        }
        $parts = [];
        if ($startDeltaMs !== 0) {
            $parts[] = 'starts ' . self::amount($startDeltaMs);
        }
        if ($endDeltaMs !== 0) {
            $parts[] = 'ends ' . self::amount($endDeltaMs);
        }

        return implode(' and ', $parts);
    }

    /** "420 ms later" or "1.2 s earlier". */
    private static function amount(int $deltaMs): string
    {
        $size = abs($deltaMs);
        $text = $size < 1000 ? $size . ' ms' : rtrim(rtrim(number_format($size / 1000, 1, '.', ''), '0'), '.') . ' s';

        return $text . ($deltaMs > 0 ? ' later' : ' earlier');
    }

    /** What changed about a cue whose words are the same. */
    private static function restyle(Cue $before, Cue $after): string
    {
        return match (true) {
            $before->italic && !$after->italic => 'italics removed',
            !$before->italic && $after->italic => 'italics added',
            $before->markup === $after->markup || self::words($before->markup) === self::words($after->markup) => 'line breaks changed',
            default => 'tags changed',
        };
    }
}
