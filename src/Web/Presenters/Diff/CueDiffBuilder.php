<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\FileNameDiff;
use App\Web\Presenters\SubtitlePreviewPresenter;

/**
 * Turns two cue lists and a feature's groups into the one row shape every subtitle diff
 * draws.
 *
 * A feature decides only which Before cues go with which After cues and what to say about
 * them. The builder formats every cue once, finds the timing of each After cue, folds the
 * unchanged rows into runs and counts the kinds.
 *
 * With `$timing` on, an After cue's timing is measured against `$reference` at the same
 * offset when a feature gives one, as Cover measures a box against the fixed cue it covers.
 * Otherwise a row of one cue on each side with the same markup is measured against its Before
 * cue. A row is timing only when its timing changed and nothing else did.
 *
 * With `$markEmpty` on, a cue a player shows nothing of is marked empty on either side, so its
 * cell writes Empty instead of standing blank, as Fix asks for a cue it removes and for a cue
 * that shows nothing before and after the fix.
 */
final class CueDiffBuilder
{
    /**
     * @param list<CueDiffGroup> $groups in row order
     * @param list<DiffKind> $kinds in chip order
     * @param bool $markup draw each cue's text as the file writes it, tags set apart
     * @param bool $timing measure each After cue's start and end against its source
     * @param bool $seekAfter seek a row to its first After cue, as Cover seeks to where a box
     *        appears, rather than to its first Before cue
     * @param bool $markEmpty mark each cue that shows nothing, which its cell writes as Empty
     */
    public static function build(CueList $before, CueList $after, array $groups, array $kinds, bool $markup = false, bool $timing = false, ?CueList $reference = null, bool $seekAfter = false, bool $markEmpty = false): CueDiff
    {
        $byKey = [];
        foreach ($kinds as $kind) {
            $byKey[$kind->key] = $kind;
        }

        $rows = [];
        $counts = [];
        $sameCount = 0;
        $timingOnlyCount = 0;
        $run = 0;
        $inRun = false;
        foreach ($groups as $pos => $group) {
            $sameText = count($group->before) === 1 && count($group->after) === 1
                && isset($before->cues[$group->before[0]], $after->cues[$group->after[0]])
                && $before->cues[$group->before[0]]->markup === $after->cues[$group->after[0]]->markup;
            $groupMarkup = $markup || $group->markup;
            $words = ['before' => [], 'after' => []];
            if ($group->markWords && count($group->before) === 1 && count($group->after) === 1
                && isset($before->cues[$group->before[0]], $after->cues[$group->after[0]])) {
                $words = self::words(self::shown($before->cues[$group->before[0]], $groupMarkup), self::shown($after->cues[$group->after[0]], $groupMarkup));
            }
            $beforeCues = [];
            foreach ($group->before as $offset) {
                if (isset($before->cues[$offset])) {
                    $beforeCues[] = self::cue($before->cues[$offset], $groupMarkup, words: $words['before'], empty: $markEmpty && self::showsNothing($before->cues[$offset]));
                }
            }
            $afterCues = [];
            foreach ($group->after as $offset) {
                if (!isset($after->cues[$offset])) {
                    continue;
                }
                $against = match (true) {
                    !$timing => null,
                    $reference !== null => $reference->cues[$offset] ?? null,
                    default => $sameText ? $before->cues[$group->before[0]] : null,
                };
                $afterCues[] = self::cue($after->cues[$offset], $groupMarkup, $against, $group->afterMarks[$offset] ?? '', $words['after'], $markEmpty && self::showsNothing($after->cues[$offset]));
            }

            $kindKeys = array_values(array_unique($group->kinds));
            $changed = $kindKeys !== [];
            $retimed = array_filter($afterCues, static fn(CueDiffCue $cue): bool => $cue->startDeltaMs !== 0 || $cue->endDeltaMs !== 0) !== [];
            $timingOnly = $retimed && (!$changed || ($reference === null && $sameText));
            if ($changed) {
                $inRun = false;
                foreach ($kindKeys as $key) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            } else {
                $run += $inRun ? 0 : 1;
                $inRun = true;
                $sameCount++;
                $timingOnlyCount += $timingOnly ? 1 : 0;
            }

            $primary = $changed ? ($byKey[$kindKeys[0]] ?? new DiffKind($kindKeys[0], $kindKeys[0], DiffTone::None)) : null;
            $labels = array_map(static fn(string $key): string => ($byKey[$key] ?? null)->label ?? $key, $kindKeys);
            $first = $beforeCues[0] ?? $afterCues[0] ?? null;
            $rows[] = new CueDiffRow(
                pos: $pos,
                kind: $primary->key ?? CueDiffRow::SAME,
                kinds: $kindKeys,
                tone: $primary->tone ?? DiffTone::None,
                dashed: $primary->dashed ?? false,
                run: $changed ? 0 : $run,
                before: $beforeCues,
                after: $afterCues,
                iconHtml: $primary->iconHtml ?? '',
                label: $group->label !== '' ? $group->label : implode(', ', $labels),
                reason: $group->reason,
                notes: $group->notes,
                choice: $group->choice,
                startMs: ($seekAfter ? ($afterCues[0] ?? $first) : $first)->startMs ?? 0,
                jumpMs: $first === null ? 0 : intdiv($first->startMs + $first->endMs, 2),
                top: ($afterCues[0] ?? $first)->top ?? false,
                timingOnly: $timingOnly,
                labelTooltip: $changed ? $group->labelTooltip : '',
                edit: $group->edit,
                teach: $group->teach,
            );
        }

        return new CueDiff($rows, $kinds, $counts, $sameCount, $timingOnlyCount, $before->count(), $after->count());
    }

    /**
     * One cue formatted for a cell, with its timing against `$against` when there is one.
     *
     * @param list<array{text: string, changed: bool}> $words
     */
    private static function cue(Cue $cue, bool $markup, ?Cue $against = null, string $mark = '', array $words = [], bool $empty = false): CueDiffCue
    {
        $text = self::shown($cue, $markup);
        if ($markup) {
            $class = '';
            $top = false;
        } else {
            $class = implode(' ', array_keys(array_filter([
                'is-italic' => $cue->italic,
                'is-sound' => $cue->soundDescription,
                'is-lyrics' => $cue->lyrics,
            ])));
            $top = preg_match('/\{\\\\an[4-9]\}/', $cue->markup) === 1;
        }

        return new CueDiffCue(
            n: $cue->index,
            time: SubtitlePreviewPresenter::cueTime($cue->startMs),
            startMs: $cue->startMs,
            endMs: $cue->endMs,
            lines: $text === '' ? [] : explode("\n", $text),
            class: $class,
            top: $top,
            markup: $markup,
            startDeltaMs: $against === null ? 0 : $cue->startMs - $against->startMs,
            endDeltaMs: $against === null ? 0 : $cue->endMs - $against->endMs,
            mark: $mark,
            words: $words,
            empty: $empty,
        );
    }

    /** Whether a player shows nothing of the cue. */
    private static function showsNothing(Cue $cue): bool
    {
        return preg_match('/\S/u', $cue->text) !== 1;
    }

    /** The text a cell draws: as the file writes it with `$markup`, else as a viewer sees it. */
    private static function shown(Cue $cue, bool $markup): string
    {
        return $markup ? str_replace(['\\N', '\\n', "\r\n"], "\n", $cue->markup) : $cue->text;
    }

    /**
     * The two texts in runs, each run marked where only that side has it.
     *
     * @return array{before: list<array{text: string, changed: bool}>, after: list<array{text: string, changed: bool}>}
     */
    private static function words(string $before, string $after): array
    {
        $words = ['before' => [], 'after' => []];
        foreach (FileNameDiff::segments($before, $after) as $segment) {
            if ($segment['kind'] !== FileNameDiff::ADDED) {
                $words['before'][] = ['text' => $segment['text'], 'changed' => $segment['kind'] === FileNameDiff::REMOVED];
            }
            if ($segment['kind'] !== FileNameDiff::REMOVED) {
                $words['after'][] = ['text' => $segment['text'], 'changed' => $segment['kind'] === FileNameDiff::ADDED];
            }
        }

        return $words;
    }
}
