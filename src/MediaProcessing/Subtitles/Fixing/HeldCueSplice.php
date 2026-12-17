<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Keeps the cues a person settled by hand out of a Fix run and puts them back in its output, so the
 * clean and the fixer never change them.
 *
 * {@see held()} names the source cues the holds take, {@see restText()} writes the other cues as
 * the SRT the run reads, and {@see combine()} puts each held cue back into the run's output at its
 * own time, with the person's text when the person edited it, and the cues of one change left
 * out trace to each other, so the preview shows them as one row. A fixed cue the run lengthened into
 * a held cue is cut back to where the held cue starts or ends, though never past where its own
 * source stood, so an overlap the source already had stays and an overlap the fix made goes. The
 * combined provenance traces each held cue to itself, so the preview pairs it with its Before cue
 * as it pairs every other cue.
 */
final class HeldCueSplice
{
    /**
     * The held cues of `$before`, by offset, each with the text the output writes for it, or null
     * to keep its own. A cue whose identity another cue shares is never held, because a hold that
     * names two cues names neither for sure.
     *
     * @return array<int, string|null>
     */
    public static function held(CueList $before, CueHolds $holds): array
    {
        $wanted = $holds->held();
        if ($wanted === []) {
            return [];
        }
        $count = [];
        foreach ($before->cues as $cue) {
            $identity = CueHolds::identity($cue);
            $count[$identity] = ($count[$identity] ?? 0) + 1;
        }
        $held = [];
        foreach ($before->cues as $offset => $cue) {
            $identity = CueHolds::identity($cue);
            if (array_key_exists($identity, $wanted) && $count[$identity] === 1) {
                $held[$offset] = $wanted[$identity];
            }
        }

        return $held;
    }

    /**
     * The SRT text of the cues no hold takes, in source order.
     *
     * @param array<int, string|null> $held
     */
    public static function restText(CueList $before, array $held): string
    {
        $blocks = [];
        $index = 0;
        foreach ($before->cues as $offset => $cue) {
            if (!array_key_exists($offset, $held)) {
                $blocks[] = self::block(++$index, $cue->startMs, $cue->endMs, $cue->markup);
            }
        }

        return implode('', $blocks);
    }

    /**
     * The run's provenance with every held cue put back: as a source cue that traces to itself,
     * and as an output cue at its own time, with the person's text when the person edited it.
     *
     * @param array<int, string|null> $held
     */
    public static function combine(FixProvenance $rest, CueList $before, array $held, CueHolds $holds): FixProvenance
    {
        $changeOf = [];
        foreach ($holds->undone as $number => $change) {
            foreach ($change as $identity) {
                $changeOf[$identity] = $number;
            }
        }
        $heldCues = [];
        foreach ($held as $offset => $text) {
            $cue = $before->cues[$offset];
            $identity = CueHolds::identity($cue);
            $heldCues[] = ['cue' => $cue, 'text' => $text ?? $cue->markup, 'change' => $text === null ? ($changeOf[$identity] ?? -1 - $offset) : -1 - $offset];
        }
        usort($heldCues, static fn(array $a, array $b): int => $a['cue']->startMs <=> $b['cue']->startMs);

        // The sources, the held ones among the others by start, numbered again from one.
        $sources = [];
        $renumber = [];
        $heldAt = [];
        $pending = $heldCues;
        foreach ($rest->sourceCues as $source) {
            while ($pending !== [] && $pending[0]['cue']->startMs < $source->startMs) {
                $heldAt[] = count($sources) + 1;
                $sources[] = self::heldSource(count($sources) + 1, array_shift($pending)['cue']);
            }
            $renumber[$source->index] = count($sources) + 1;
            $sources[] = new TracedCue(count($sources) + 1, $source->startMs, $source->endMs, $source->text, [count($sources) + 1], []);
        }
        foreach ($pending as $entry) {
            $heldAt[] = count($sources) + 1;
            $sources[] = self::heldSource(count($sources) + 1, $entry['cue']);
        }

        $outputs = [];
        foreach ($rest->outputCues as $output) {
            $outputs[] = self::clamped(self::renumbered($output, $renumber), $rest, $output, $heldCues);
        }
        $sourcesOfChange = [];
        foreach ($heldCues as $position => $entry) {
            $sourcesOfChange[$entry['change']][] = $heldAt[$position];
        }
        foreach ($heldCues as $entry) {
            $cue = $entry['cue'];
            $outputs[] = new TracedCue(0, $cue->startMs, $cue->endMs, $entry['text'], $sourcesOfChange[$entry['change']], []);
        }
        usort($outputs, static fn(TracedCue $a, TracedCue $b): int => [$a->startMs, $a->endMs] <=> [$b->startMs, $b->endMs]);
        $outputs = array_map(
            static fn(TracedCue $cue, int $position): TracedCue => new TracedCue($position + 1, $cue->startMs, $cue->endMs, $cue->text, $cue->sourceIndexes, $cue->steps, $cue->rules),
            $outputs,
            array_keys($outputs),
        );
        $dropped = array_map(static fn(TracedCue $cue): TracedCue => self::renumbered($cue, $renumber), $rest->droppedCues);

        return new FixProvenance($sources, $outputs, $dropped);
    }

    /** The SRT text of a provenance's output cues, as the fixer writes its own. */
    public static function srtText(FixProvenance $provenance): string
    {
        $text = '';
        foreach ($provenance->outputCues as $position => $cue) {
            $text .= self::block($position + 1, $cue->startMs, $cue->endMs, $cue->text);
        }

        return $text;
    }

    private static function heldSource(int $index, Cue $cue): TracedCue
    {
        return new TracedCue($index, $cue->startMs, $cue->endMs, $cue->markup, [$index], []);
    }

    /** @param array<int, int> $renumber */
    private static function renumbered(TracedCue $cue, array $renumber): TracedCue
    {
        return new TracedCue(
            $cue->index,
            $cue->startMs,
            $cue->endMs,
            $cue->text,
            array_values(array_filter(array_map(static fn(int $source): ?int => $renumber[$source] ?? null, $cue->sourceIndexes), static fn(?int $source): bool => $source !== null)),
            $cue->steps,
            $cue->rules,
        );
    }

    /**
     * A fixed cue cut back out of each held cue it runs into, though never past where its own
     * source cues stood. A cut that would leave the cue no time leaves it as the run wrote it.
     *
     * @param list<array{cue: Cue, text: string, change: int}> $heldCues
     */
    private static function clamped(TracedCue $output, FixProvenance $rest, TracedCue $original, array $heldCues): TracedCue
    {
        $sourceStarts = [];
        $sourceEnds = [];
        foreach ($original->sourceIndexes as $index) {
            $source = $rest->sourceCues[$index - 1] ?? null;
            if ($source !== null) {
                $sourceStarts[] = $source->startMs;
                $sourceEnds[] = $source->endMs;
            }
        }
        if ($sourceStarts === [] || $sourceEnds === []) {
            return $output;
        }
        $sourceStart = min($sourceStarts);
        $sourceEnd = max($sourceEnds);
        $start = $output->startMs;
        $end = $output->endMs;
        foreach ($heldCues as $entry) {
            $cue = $entry['cue'];
            if ($start >= $cue->endMs || $end <= $cue->startMs) {
                continue;
            }
            if ($start < $cue->startMs) {
                $end = min($end, max($cue->startMs, $sourceEnd));
            } else {
                $start = max($start, min($cue->endMs, $sourceStart));
            }
        }
        if ($end <= $start || ($start === $output->startMs && $end === $output->endMs)) {
            return $output;
        }

        return new TracedCue($output->index, $start, $end, $output->text, $output->sourceIndexes, $output->steps, $output->rules);
    }

    private static function block(int $index, int $startMs, int $endMs, string $text): string
    {
        return $index . "\n" . self::time($startMs) . ' --> ' . self::time($endMs) . "\n" . $text . "\n\n";
    }

    private static function time(int $ms): string
    {
        $ms = max(0, $ms);

        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
