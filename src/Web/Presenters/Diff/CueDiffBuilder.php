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
final readonly class CueDiffBuilder
{
    /**
     * @param array<CueDiffGroup>|\Closure(): iterable<CueDiffGroup> $groups
     * @param array<string, DiffKind> $kinds by their keys
     */
    private function __construct(
        private CueList $before,
        private CueList $after,
        private array|\Closure $groups,
        private array $kinds,
        private bool $markup,
        private bool $timing,
        private ?CueList $reference,
        private bool $seekAfter,
        private bool $markEmpty,
    ) {}

    /**
     * The rows are built one at a time each time the diff's `each()` is read, because those of a
     * long subtitle together take far more memory than its cues do.
     *
     * @param array<CueDiffGroup>|\Closure(): iterable<CueDiffGroup> $groups in row order, or what
     *        gives them again each time, as a step of a long subtitle passes them
     * @param list<DiffKind> $kinds in chip order
     * @param bool $markup draw each cue's text as the file writes it, tags set apart
     * @param bool $timing measure each After cue's start and end against its source
     * @param bool $seekAfter seek a row to its first After cue, as Cover seeks to where a box
     *        appears, rather than to its first Before cue
     * @param bool $markEmpty mark each cue that shows nothing, which its cell writes as Empty
     */
    public static function build(CueList $before, CueList $after, array|\Closure $groups, array $kinds, bool $markup = false, bool $timing = false, ?CueList $reference = null, bool $seekAfter = false, bool $markEmpty = false): CueDiff
    {
        $byKey = [];
        foreach ($kinds as $kind) {
            $byKey[$kind->key] = $kind;
        }
        $builder = new self($before, $after, $groups, $byKey, $markup, $timing, $reference, $seekAfter, $markEmpty);

        $counts = [];
        $rowCount = 0;
        $sameCount = 0;
        $timingOnlyCount = 0;
        foreach ($builder->groups() as $group) {
            $rowCount++;
            foreach (array_unique($group->kinds) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            if ($group->kinds === []) {
                $sameCount++;
                $timingOnlyCount += array_any($group->after, fn(int $offset): bool => $builder->isRetimed($group, $offset)) ? 1 : 0;
            }
        }

        return new CueDiff($builder->rows(...), $kinds, $counts, $rowCount, $sameCount, $timingOnlyCount, $before->count(), $after->count());
    }

    /** @return iterable<CueDiffGroup> */
    private function groups(): iterable
    {
        return $this->groups instanceof \Closure ? ($this->groups)() : $this->groups;
    }

    /** @return \Generator<int, CueDiffRow> */
    private function rows(): \Generator
    {
        $run = 0;
        $inRun = false;
        $pos = 0;
        foreach ($this->groups() as $group) {
            $changed = $group->kinds !== [];
            $run += $changed || $inRun ? 0 : 1;
            $inRun = !$changed;
            yield $pos => $this->row($group, $pos, $changed ? 0 : $run);
            $pos++;
        }
    }

    private function row(CueDiffGroup $group, int $pos, int $run): CueDiffRow
    {
        $markup = $this->markup || $group->markup;
        $isOneToOne = $this->isOneToOne($group);
        $words = $group->markWords && $isOneToOne
            ? self::words(self::shown($this->before->cues[$group->before[0]], $markup), self::shown($this->after->cues[$group->after[0]], $markup))
            : ['before' => [], 'after' => []];
        $beforeCues = [];
        foreach ($group->before as $offset) {
            if (isset($this->before->cues[$offset])) {
                $beforeCues[] = self::cue($this->before->cues[$offset], $markup, words: $words['before'], empty: $this->markEmpty && self::showsNothing($this->before->cues[$offset]));
            }
        }
        $afterCues = [];
        foreach ($group->after as $offset) {
            if (isset($this->after->cues[$offset])) {
                $afterCues[] = self::cue($this->after->cues[$offset], $markup, $this->against($group, $offset), $group->afterMarks[$offset] ?? '', $words['after'], $this->markEmpty && self::showsNothing($this->after->cues[$offset]));
            }
        }

        $kindKeys = array_values(array_unique($group->kinds));
        $changed = $kindKeys !== [];
        $primary = $changed ? ($this->kinds[$kindKeys[0]] ?? new DiffKind($kindKeys[0], $kindKeys[0], DiffTone::None)) : null;
        $labels = array_map(fn(string $key): string => ($this->kinds[$key] ?? null)->label ?? $key, $kindKeys);
        $first = $beforeCues[0] ?? $afterCues[0] ?? null;

        return new CueDiffRow(
            pos: $pos,
            kind: $primary->key ?? CueDiffRow::SAME,
            kinds: $kindKeys,
            tone: $primary->tone ?? DiffTone::None,
            dashed: $primary->dashed ?? false,
            run: $run,
            before: $beforeCues,
            after: $afterCues,
            iconHtml: $primary->iconHtml ?? '',
            label: $group->label !== '' ? $group->label : implode(', ', $labels),
            reason: $group->reason,
            notes: $group->notes,
            choice: $group->choice,
            startMs: ($this->seekAfter ? ($afterCues[0] ?? $first) : $first)->startMs ?? 0,
            jumpMs: $first === null ? 0 : intdiv($first->startMs + $first->endMs, 2),
            top: ($afterCues[0] ?? $first)->top ?? false,
            timingOnly: (!$changed || ($this->reference === null && $isOneToOne && $this->readsTheSame($group)))
                && array_any($group->after, fn(int $offset): bool => $this->isRetimed($group, $offset)),
            labelTooltip: $changed ? $group->labelTooltip : '',
            edit: $group->edit,
            teach: $group->teach,
        );
    }

    /** Whether the group holds one cue on each side. */
    private function isOneToOne(CueDiffGroup $group): bool
    {
        return count($group->before) === 1 && count($group->after) === 1
            && isset($this->before->cues[$group->before[0]], $this->after->cues[$group->after[0]]);
    }

    /** Whether the one cue on each side of the group has the same markup. */
    private function readsTheSame(CueDiffGroup $group): bool
    {
        return $this->before->cues[$group->before[0]]->markup === $this->after->cues[$group->after[0]]->markup;
    }

    /** The cue an After cue's timing is measured against, or null when it is measured against none. */
    private function against(CueDiffGroup $group, int $offset): ?Cue
    {
        return match (true) {
            !$this->timing => null,
            $this->reference !== null => $this->reference->cues[$offset] ?? null,
            default => $this->isOneToOne($group) && $this->readsTheSame($group) ? $this->before->cues[$group->before[0]] : null,
        };
    }

    private function isRetimed(CueDiffGroup $group, int $offset): bool
    {
        $cue = $this->after->cues[$offset] ?? null;
        $against = $cue === null ? null : $this->against($group, $offset);

        return $against !== null && ($cue->startMs !== $against->startMs || $cue->endMs !== $against->endMs);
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
