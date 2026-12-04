<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\ListWords;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\CueDiffBuilder;
use App\Web\Presenters\Diff\CueDiffGroup;

/**
 * Pairs a Convert preview's cues for the shared diff: every source cue in file order with its
 * markup, what the conversion kept and dropped, and the cue it became.
 *
 * The converter drops comments, drawings and repeated cues, and the SRT formatter sorts by
 * start time, so a source cue is paired with the converted cue that starts within
 * {@see START_TOLERANCE_MS}, in order. ASS times are hundredths, so SRT to ASS rounds a start
 * by up to 9 ms. An embedded track that is cleaned after it converts is paired a second
 * time, and a cue the cleaner removed says so.
 *
 * @phpstan-import-type Converted from SubtitleConvertPreview
 * @phpstan-import-type Cleaned from SubtitleConvertPreview
 */
final class SubtitleConvertDiff
{
    private const int START_TOLERANCE_MS = 10;

    /**
     * @param Converted $converted
     * @param Cleaned|null $cleaned the clean an embedded track's task runs after converting it
     */
    public static function rows(array $converted, ?array $cleaned): CueDiff
    {
        $before = $converted['before'];
        $convertedCues = $converted['after'];
        $cleans = $cleaned !== null && $cleaned['wouldWrite'];
        $final = $cleans ? $cleaned['after'] : $convertedCues;

        $toConverted = self::pair($before, $convertedCues, self::START_TOLERANCE_MS);
        $toFinal = $cleans ? self::pair($convertedCues, $final, 0) : array_keys($convertedCues->cues);
        $cleanReasons = [];
        foreach ($cleaned['changes'] ?? [] as $change) {
            if ($change['kind'] === 'removed') {
                $cleanReasons[$change['identity']] = $change['reason'];
            }
        }
        $changes = [];
        $corrected = [];
        foreach ($converted['changes'] as $change) {
            $changes[$change['index']] = $change['kind'];
            if ($change['kind'] === 'corrected') {
                $corrected[$change['index']] = $change['reason'];
            }
        }

        $groups = [];
        $previous = null;
        foreach ($before->cues as $pos => $cue) {
            $convertedAt = $toConverted[$pos] ?? null;
            $finalAt = $convertedAt === null ? null : ($toFinal[$convertedAt] ?? null);
            $after = $finalAt === null ? null : ($final->cues[$finalAt] ?? null);
            [$kind, $reason] = match (true) {
                $convertedAt === null => ['dropped', self::droppedReason($cue, $previous)],
                $after === null => ['removed', 'Clean removed it. ' . ($cleanReasons[SubtitleCleanDiff::identity($convertedCues->cues[$convertedAt])] ?? '')],
                isset($corrected[$cue->index]) => ['corrected', $corrected[$cue->index]],
                default => self::change($changes[$cue->index] ?? '', $cue, $after),
            };
            $groups[] = new CueDiffGroup(
                before: [$pos],
                after: $after === null || $finalAt === null ? [] : [$finalAt],
                kinds: $kind === 'same' ? [] : [$kind],
                reason: trim($reason),
            );
            $previous = $cue;
        }

        return CueDiffBuilder::build($before, $final, $groups, SubtitleDiffKinds::convert(), markup: true);
    }

    /**
     * Pairs each cue of `$from` with the first unpaired cue of `$to` that starts within the
     * tolerance, nearest first.
     *
     * @return array<int, int> the position in `$to` of each paired position in `$from`
     */
    private static function pair(CueList $from, CueList $to, int $tolerance): array
    {
        $byStart = [];
        foreach ($to->cues as $index => $cue) {
            $byStart[$cue->startMs][] = $index;
        }
        $offsets = [0];
        for ($shift = 1; $shift <= $tolerance; $shift++) {
            $offsets[] = -$shift;
            $offsets[] = $shift;
        }

        $paired = [];
        foreach ($from->cues as $pos => $cue) {
            foreach ($offsets as $offset) {
                $start = $cue->startMs + $offset;
                if (($byStart[$start] ?? []) !== []) {
                    $paired[$pos] = array_shift($byStart[$start]);
                    break;
                }
            }
        }

        return $paired;
    }

    /**
     * The kind the converter gave a cue it kept, and what it kept or dropped, named from the
     * cue's markup before and after.
     *
     * @return array{string, string}
     */
    private static function change(string $kind, Cue $before, Cue $after): array
    {
        return match ($kind) {
            'effects_dropped' => ['effects_dropped', self::sentence(self::effectsOf($before->markup), 'dropped')
                . (in_array('top position', self::tagsOf($after->markup), true) ? ' Top position kept.' : '')],
            'position_kept' => ['position_kept', 'Drawn at the top of the picture in both formats.'],
            'tags_converted' => ['tags_converted', self::sentence(self::tagsOf($before->markup . ' ' . $after->markup, true), 'converted')],
            default => ['same', ''],
        };
    }

    /** Why the converter left no cue for this source cue. */
    private static function droppedReason(Cue $cue, ?Cue $previous): string
    {
        return match (true) {
            preg_match('/\\\\p[1-9]/', $cue->markup) === 1 || trim($cue->text) === '' => 'A drawing or an empty cue, which has no text to keep.',
            $previous !== null && $previous->text === $cue->text && abs($previous->endMs - $cue->startMs) <= self::START_TOLERANCE_MS => 'Joined to the cue before it, which shows the same text.',
            default => 'A comment, which no player shows.',
        };
    }

    /**
     * The ASS effects SRT has no form for, as the converter looks for them.
     *
     * @return list<string>
     */
    private static function effectsOf(string $markup): array
    {
        $found = [
            'font' => str_contains($markup, '\\fn'),
            'color' => preg_match('/\\\\[1-4]?c&H/i', $markup) === 1,
            'karaoke timing' => preg_match('/\\\\[kK][fo]?\\d/', $markup) === 1,
            'free position' => str_contains($markup, '\\pos(') || str_contains($markup, '\\move('),
            'drawing' => preg_match('/\\\\p[1-9]/', $markup) === 1,
        ];
        $names = array_keys(array_filter($found));

        return $names === [] ? ['styling'] : $names;
    }

    /**
     * The text tags a cue carries in either format, and a line break when `$withBreak`.
     *
     * @return list<string>
     */
    private static function tagsOf(string $markup, bool $withBreak = false): array
    {
        $found = [
            'italics' => preg_match('/<i>|\\\\i1/i', $markup) === 1,
            'bold' => preg_match('/<b>|\\\\b1/i', $markup) === 1,
            'underline' => preg_match('/<u>|\\\\u1/i', $markup) === 1,
            'top position' => str_contains($markup, '\\an8'),
            'line break' => $withBreak && str_contains($markup, '\\N'),
        ];
        $names = array_keys(array_filter($found));

        return $names === [] ? ['tags'] : $names;
    }

    /** @param list<string> $names */
    private static function sentence(array $names, string $verb): string
    {
        return ucfirst(ListWords::joined($names)) . ' ' . $verb . '.';
    }
}
